<?php
/**
 * v113：綠界超商條碼的取號通知，經真的控制器、付款嘗試與核心付款生命週期，到會員訂單明細與信件看得到。
 *
 * 期望（全部手寫）：
 *   P1 取號通知（RtnCode 10100073、BARCODE_BARCODE）：訂單改成等候付款，付款明細存三段條碼與期限，回 200。
 *   P2 會員訂單明細有三張掃得到的條碼，櫃檯說明只有一句；等候付款信有三段文字與期限。
 *   P3 同一份通知重送：回 200，沒有第二次狀態轉換（信只在狀態轉換時寄），代碼不變。
 *   P4 已付款的訂單（綠界通知付款，或店家自己改成處理中）再收到取號通知：回 200，訂單列一字不動。
 *
 * 訂單表、付款明細儲存與信件邊界用核心的測試夾具；沒有資料庫、網路或寄信。
 *
 * Run: YS_CORE_ROOT=<YS CART 3.0.6 以上> php tests/regression/v113_barcode_payment_info_core_pair.php
 */
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		public static function payment_credentials(): array {
			return [ 'merchant_id' => '3002607', 'hash_key' => 'fixture-key', 'hash_iv' => 'fixture-iv', 'test_mode' => true ];
		}
	}
	final class ProviderMaintenanceLock {
		public static function reader_lease(): object { return (object) [ 'token' => 'fixture-lease' ]; }
		public static function reader_fence( string $token ): bool { return 'fixture-lease' === $token; }
	}
	final class InboundVerification {
		public const INVALID = 'invalid';
		public static function rejection( mixed ...$args ): null { return null; }
	}
}

namespace YangSheep\YSCartEcpay\Payment {
	/** 用編號找訂單不是這支要測的：固定交回這張訂單。 */
	final class EcpayPaymentOrderLookup {
		public static function find( string $merchant_trade_no, bool $include_history = true ): ?object {
			unset( $include_history );
			return 'YS7TBARCODE01' === $merchant_trade_no ? \YangSheep\Ecommerce\Models\YSOrder::find( 7 ) : null;
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	/** 付款後動作的收據：核心只在付款成功時規劃，取號沒有。 */
	final class YSPaymentEffects {
		public const KEY = 'ys_payment_effects';
		public static function receipt_id( int $order_id, string $target_status, array $detail ): string { return ''; }
	}
}

namespace {
	use YangSheep\Ecommerce\Email\YSEmailRenderer;
	use YangSheep\Ecommerce\Models\YSOrder as O;
	use YangSheep\Ecommerce\Services\Payment\YSOfflinePaymentInfo as Info;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt as Attempt;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch as Dispatch;
	use YangSheep\YSCartEcpay\Api\EcpayPaymentController;
	use YangSheep\YSCartEcpay\Payment\EcpayBarcodeDisplay as Barcode;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;

	$core = rtrim( str_replace( '\\', '/', (string) getenv( 'YS_CORE_ROOT' ) ), '/' );
	if ( '' === $core || ! is_file( $core . '/tests/regression/_v26999_payment_settlement_fixture.php' ) ) {
		fwrite( STDERR, "YS_CORE_ROOT must name a YS CART 3.0.6 or later source tree.\n" );
		exit( 2 );
	}
	define( 'P_REAL_LIFECYCLE', true );
	require_once $core . '/tests/Support/src-autoload.php';
	require_once $core . '/tests/regression/_v26999_payment_settlement_fixture.php';
	foreach ( [ 'Utils/YSPriceHelper.php', 'Enums/YSOrderStatus.php', 'Services/Payment/YSPaymentLifecycleService.php', 'Email/YSEmailRenderer.php' ] as $file ) {
		require_once $core . '/src/' . $file;
	}
	$plugin = dirname( __DIR__, 2 );
	spl_autoload_register( static function ( string $class ) use ( $plugin ): void {
		$prefix = 'YangSheep\\YSCartEcpay\\';
		$file   = $plugin . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) {
			require_once $file;
		}
	} );

	function esc_attr( mixed $value ): string { return esc_html( $value ); }
	function absint( mixed $value ): int { return abs( (int) $value ); }
	function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
	/** 控制器送出回應就 exit；在它之前丟出狀態碼，測試才能接著跑。 */
	final class BarcodePairResponse extends RuntimeException {}
	function status_header( int $status ): never { throw new BarcodePairResponse( '', $status ); }
	final class WP_REST_Request {
		public function __construct( private array $fields ) {}
		public function get_body_params(): array { return $this->fields; }
	}
	/** 只答核心推進狀態前讀訂單列的那一句。 */
	final class BarcodePairWpdb {
		public string $prefix     = 'wp_';
		public string $last_error = '';
		public function prepare( string $sql, mixed ...$args ): string { return str_replace( '%d', (string) $args[0], $sql ); }
		public function get_row( string $sql ): object {
			if ( 1 !== preg_match( '/^SELECT ([a-z_, ]+) FROM wp_ys_ec_orders WHERE id = 7$/D', $sql, $match ) ) {
				throw new LogicException( 'unexpected query: ' . $sql );
			}
			return (object) array_intersect_key( O::$rows[7], array_flip( explode( ', ', $match[1] ) ) );
		}
	}

	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label, mixed $context = null ) use ( &$pass, &$fail ): void {
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' -- ' . json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n";
		$ok ? ++$pass : ++$fail;
	};

	$gateway = 'ys_ec_ecpay_barcode';
	$mtn     = 'YS7TBARCODE01';
	$pay_no  = '151230690|0306250000000018|122900000000419';
	p_reset();
	$GLOBALS['wpdb'] = new BarcodePairWpdb();
	$detail = Attempt::begin( [], 'ecpay', $gateway, [], $mtn );
	$made   = Dispatch::make( 7, Attempt::current( $detail ), $gateway );
	$detail[ Dispatch::KEY ] = [ 'state' => Dispatch::STATE_SUBMITTED, 'submitted_at' => $made['record']['started_at'] ] + $made['record'];
	$detail += [
		'mer_trade_no' => $mtn, 'ecpay_merchant_trade_no' => $mtn, 'ecpay_operation_key' => $made['operation_key'], 'ecpay_charged_amount' => 419,
		'ecpay_environment' => 'stage', 'ecpay_merchant_id' => '3002607', 'payment_provider' => 'ecpay', 'payment_method' => $gateway,
	];
	p_seed( 7, $detail, [ 'total' => '419.00', 'currency' => 'TWD', 'gateway_id' => $gateway, 'payment_method' => $gateway, 'gateway_trade_no' => '' ] );

	/** 綠界取號通知（超商條碼）：PaymentNo 空白，三段在 Barcode1～3。 */
	$notify = static function () use ( $mtn ): int {
		$payload = [
			'MerchantID' => '3002607', 'MerchantTradeNo' => $mtn, 'StoreID' => '', 'RtnCode' => '10100073', 'RtnMsg' => 'Get CVS Code Succeeded.',
			'TradeNo' => '2612231200000007', 'TradeAmt' => '419', 'PaymentType' => 'BARCODE_BARCODE', 'TradeDate' => '2026/12/23 12:00:00',
			'PaymentNo' => '', 'Barcode1' => '151230690', 'Barcode2' => '0306250000000018', 'Barcode3' => '122900000000419', 'ExpireDate' => '2026/12/30 23:59:59',
		];
		$payload['CheckMacValue'] = CheckMacValue::generate( $payload, 'fixture-key', 'fixture-iv', 'sha256' );
		try {
			( new EcpayPaymentController() )->payment_info( new WP_REST_Request( $payload ) );
		} catch ( BarcodePairResponse $response ) {
			return $response->getCode();
		}
		throw new LogicException( 'The callback must send an HTTP response.' );
	};

	$status = $notify();
	$stored = p_detail_of( 7 );
	$check( 200 === $status && 'offline_payment' === O::$rows[7]['status'] && 1 === count( O::$transitions )
		&& $pay_no === ( $stored['pay_no'] ?? null ) && '2026/12/30 23:59:59' === ( $stored['expire_date'] ?? null ) && 'BARCODE_BARCODE' === ( $stored['ecpay_payment_type'] ?? null ),
		'P1 the issued barcode moves the order to waiting for payment and is stored with its deadline', [ $status, O::$rows[7]['status'], $stored['pay_no'] ?? null, $stored['expire_date'] ?? null ] );

	$order = O::find( 7 );
	$_GET  = [ 'view' => '7' ];
	$page  = Info::render_section( $order );
	$page  = class_exists( Barcode::class ) ? (string) Barcode::append_to_shortcode( $page, 'ys_ec_dashboard' ) : $page;
	$mail  = ( new YSEmailRenderer() )->render_offline_payment_info( Info::from_order( $order ), 'TWD', $order );
	$check( 3 === substr_count( $page, 'aria-label="繳費條碼 ' ) && 1 === substr_count( $page, '依序掃描' ),
		'P2 the member order page shows three scannable barcodes and one counter instruction', $page );
	$missing = array_filter( [ ...explode( '|', $pay_no ), '2026/12/30 23:59:59' ], static fn( string $text ): bool => ! str_contains( $mail, $text ) );
	$check( [] === $missing, 'P2 the waiting-for-payment mail carries the three segments and the deadline', array_values( $missing ) );

	$status = $notify();
	$check( 200 === $status && 1 === count( O::$transitions ) && 'offline_payment' === O::$rows[7]['status'] && $pay_no === ( p_detail_of( 7 )['pay_no'] ?? null ),
		'P3 the same notice sent again is acknowledged without a second status change', [ $status, O::$transitions ] );

	$settled = p_detail_of( 7 );
	foreach ( [
		'paid by ECPay'             => [ 'state' => Dispatch::STATE_TERMINAL, 'result' => 'success', 'ended_at' => 1791936000 ],
		'marked paid by the store'  => [],
	] as $label => $dispatch ) {
		O::$rows[7]['status']         = 'processing';
		O::$rows[7]['payment_detail'] = json_encode( [ Dispatch::KEY => $dispatch + $settled[ Dispatch::KEY ] ] + $settled, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$before = O::$rows[7];
		$status = $notify();
		$check( 200 === $status && $before === O::$rows[7] && 1 === count( O::$transitions ), 'P4 an order ' . $label . ' is acknowledged and left untouched', [ $status, O::$rows[7]['status'] ] );
	}

	echo "v113_barcode_payment_info_core_pair: {$pass} PASS / {$fail} FAIL\n";
	exit( $fail > 0 ? 1 : 0 );
}
