<?php
/**
 * 站內付查單：綠界說已付款，商店代號、訂單編號、金額或交易編號卻核對不過——照舊不入帳，另把付款事實交給核心（YS CART 3.0.6 的
 * YSPaymentReconcileResult::with_observation()），核心才不會當成沒有查到結果而開放重新付款，並通知店家。
 * 核對都通過、綠界明確說還沒付款時，附上「還沒付款」。其他查單結果不附；核心沒有 with_observation() 時照舊。
 * 真實查單客戶端與對帳器，只有 HTTP 與設定是替身。
 *
 * Run: php tests/regression/v110_ecpg_paid_unverified_observation_behavior.php [--legacy-result]
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce\DTOs {
	final class YSPaymentDetailDTO {
		public function __construct( public array $fields ) {}
		public static function from_legacy_array( array $fields, string $gateway = '' ): self { return new self( $fields + [ 'gateway' => $gateway ] ); }
	}
}
namespace YangSheep\Ecommerce\Services\Payment {
	interface YSPaymentReconcilerInterface { public function supports( object $order ): bool; public function reconcile( object $order ): YSPaymentReconcileResult; }
	class V110ResultBase {
		public function __construct( public string $action, public ?object $detail = null, public string $message = '', public array $raw = [] ) {}
		public static function unsupported( string $message = '' ): static { return new static( 'unsupported', null, $message ); }
		public static function paid( object $detail, string $message = '', array $raw = [] ): static { return new static( 'paid', $detail, $message, $raw ); }
		public static function hold( string $message = '', ?object $detail = null, array $raw = [] ): static { return new static( 'hold', $detail, $message, $raw ); }
		public static function error( string $message = '', ?object $detail = null, array $raw = [] ): static { return new static( 'error', $detail, $message, $raw ); }
	}
	if ( in_array( '--legacy-result', $GLOBALS['argv'], true ) ) {
		final class YSPaymentReconcileResult extends V110ResultBase {}
	} else {
		final class YSPaymentReconcileResult extends V110ResultBase {
			private array $observation = [];
			public function with_observation( array $observation ): self { $copy = clone $this; $copy->observation = $observation; return $copy; }
			public function get_observation(): array { return $this->observation; }
		}
	}
}
namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		public static array $credentials = [];
		public static function payment_credentials(): array { return self::$credentials; }
	}
	final class ProviderMaintenanceLock {
		public static bool $ready = true;
		public static function reader_lease(): ?object { return self::$ready ? (object) [ 'token' => 'fixture-reader' ] : null; }
		public static function reader_fence( string $token ): bool { return self::$ready && 'fixture-reader' === $token; }
	}
}
namespace YangSheep\YSCartEcpay\Ecpg {
	final class EcpgOrderContext { public const GATEWAY_ID = 'ys_ec_ecpay_ecpg_credit'; }
}
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	use YangSheep\YSCartEcpay\Ecpg\EcpgAesCodec;
	use YangSheep\YSCartEcpay\Payment\EcpgPaymentReconciler;
	use YangSheep\YSCartEcpay\Support\Settings;

	final class V110Error { public function get_error_message(): string { return 'fixture timeout'; } }
	function is_wp_error( mixed $value ): bool { return $value instanceof V110Error; }
	function wp_remote_retrieve_response_code( array $response ): int { return $response['code']; }
	function wp_remote_retrieve_body( array $response ): string { return $response['body']; }
	function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
	function wp_remote_post( string $url, array $args ): array|V110Error {
		unset( $url, $args );
		if ( 'timeout' === $GLOBALS['v110_transport'] ) { return new V110Error(); }
		$cipher = 'unreadable' === $GLOBALS['v110_transport'] ? 'invalid-cipher' : EcpgAesCodec::encrypt( $GLOBALS['v110_response'], Settings::$credentials['hash_key'], Settings::$credentials['hash_iv'] );
		return [ 'code' => 200, 'body' => json_encode( [ 'TransCode' => 1, 'Data' => $cipher ] ) ];
	}

	$root = dirname( __DIR__, 2 );
	foreach ( [ 'Support/EcpayAmount.php', 'Support/HttpFormClient.php', 'Ecpg/EcpgAesCodec.php', 'Ecpg/EcpgClient.php', 'Payment/EcpgPaymentReconciler.php' ] as $file ) { require_once $root . '/src/' . $file; }
	// 固定 16-byte 合成密碼材料；不讀環境、檔案或真實設定。
	Settings::$credentials = [ 'merchant_id' => '3002607', 'test_mode' => true, 'hash_key' => '0123456789abcdef', 'hash_iv' => 'fedcba9876543210' ];

	$legacy = in_array( '--legacy-result', $argv, true );
	$pass   = 0;
	$fail   = 0;
	$check  = static function ( string $label, bool $ok, mixed $diag = null ) use ( &$pass, &$fail ): void {
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' ' . json_encode( $diag, JSON_UNESCAPED_UNICODE ) ) . "\n";
		$ok ? ++$pass : ++$fail;
	};
	/** 查一次。$patch：RtnCode、MerchantID 在外層，其餘在 OrderInfo。回 [ action, 說明, 核心讀得到的觀察值 ]。 */
	$query = static function ( array $patch, string $transport = '' ): array {
		$data = array_replace( [ 'MerchantID' => '3002607', 'RtnCode' => 1, 'MerchantTradeNo' => 'YSFIXTURE501', 'TradeNo' => 'PROVIDER501', 'TradeAmt' => 100, 'TradeStatus' => '1' ], $patch );
		$GLOBALS['v110_transport'] = $transport;
		$GLOBALS['v110_response']  = array_intersect_key( $data, [ 'MerchantID' => 1, 'RtnCode' => 1 ] ) + [ 'OrderInfo' => array_diff_key( $data, [ 'MerchantID' => 1, 'RtnCode' => 1 ] ) ];
		$detail = [ 'ecpay_merchant_id' => '3002607', 'ecpay_environment' => 'stage', 'ecpay_merchant_trade_no' => 'YSFIXTURE501', 'mer_trade_no' => 'YSFIXTURE501', 'ecpay_charged_amount' => 100 ];
		$result = ( new EcpgPaymentReconciler() )->reconcile( (object) [ 'id' => 501, 'status' => 'pending', 'total' => '100.00', 'gateway_id' => 'ys_ec_ecpay_ecpg_credit', 'payment_detail' => json_encode( $detail ) ] );
		return [ $result->action, $result->message, method_exists( $result, 'get_observation' ) ? $result->get_observation() : null ];
	};
	$facts = static fn ( string $trade_no, string $amount ): array => [
		'queried'         => true,
		'return_state'    => 'paid',
		'blocked_payment' => [ 'provider_name' => '綠界', 'trade_no' => $trade_no, 'mer_trade_no' => 'YSFIXTURE501', 'paid_amount_raw' => $amount, 'currency' => 'TWD' ],
	];

	foreach ( [
		'the amount differs'                    => [ [ 'TradeAmt' => 101 ], $facts( 'PROVIDER501', '101' ), '金額' ],
		'the amount cannot be read'             => [ [ 'TradeAmt' => [ 'x' ] ], $facts( 'PROVIDER501', '' ), '金額' ],
		'the reply is about another order number' => [ [ 'MerchantTradeNo' => 'OTHER501' ], $facts( 'PROVIDER501', '100' ), '訂單編號' ],
		'the reply is from another merchant'    => [ [ 'MerchantID' => 'OTHER' ], $facts( 'PROVIDER501', '100' ), '商店代號' ],
		'there is no trade number'              => [ [ 'TradeNo' => '' ], $facts( '', '100' ), '交易編號' ],
		'the status is an integer'              => [ [ 'TradeStatus' => 1, 'TradeAmt' => 101 ], $facts( 'PROVIDER501', '101' ), '金額' ],
	] as $name => [ $patch, $expected, $words ] ) {
		[ $action, $message, $observation ] = $query( $patch );
		$check( "P {$name}: not credited, and Core is told that ECPay reported a payment", 'error' === $action && str_contains( $message, $words ) && ( $legacy ? null : $expected ) === $observation, [ $action, $message, $observation ] );
	}
	// 核心把這份事實寫進訂單備註與店家信；沒有名稱時核心只寫「金流」。
	$named = $query( [ 'TradeAmt' => 101 ] )[2]['blocked_payment']['provider_name'] ?? null;
	$check( 'P the order note and the store email can name ECPay', ( $legacy ? null : '綠界' ) === $named, $named );
	foreach ( [
		'not paid yet, amount differs'      => [ [ 'TradeStatus' => '0', 'TradeAmt' => 101 ], '', 'error' ],
		'not paid yet, another order number' => [ [ 'TradeStatus' => '0', 'MerchantTradeNo' => 'OTHER501' ], '', 'error' ],
		'no status, amount differs'         => [ [ 'TradeStatus' => '', 'TradeAmt' => 101 ], '', 'error' ],
		'a status that is not a number'     => [ [ 'TradeStatus' => [ '1' ], 'TradeAmt' => 101 ], '', 'error' ],
		'a status without a meaning'        => [ [ 'TradeStatus' => '2' ], '', 'hold' ],
		'no status'                         => [ [ 'TradeStatus' => '' ], '', 'hold' ],
		'paid and verified'                => [ [], '', 'paid' ],
		'ECPay refused the query'           => [ [ 'RtnCode' => 100101, 'TradeAmt' => 101 ], '', 'error' ],
		'connection timeout'                => [ [ 'TradeAmt' => 101 ], 'timeout', 'hold' ],
		'an unreadable reply'               => [ [ 'TradeAmt' => 101 ], 'unreadable', 'hold' ],
	] as $name => [ $patch, $transport, $expected ] ) {
		[ $action, $message, $observation ] = $query( $patch, $transport );
		$check( "N {$name}: nothing is added", $expected === $action && ( $legacy ? null : [] ) === $observation, [ $action, $message, $observation ] );
	}
	// 商店、編號、金額都對得上，綠界明確說還沒付款：照舊不改訂單，另外告訴核心這是「還沒付款」，不是沒有查到結果。
	foreach ( [ 'text' => '0', 'integer' => 0 ] as $shape => $status ) {
		[ $action, $message, $observation ] = $query( [ 'TradeStatus' => $status ] );
		$check( "U not paid yet ({$shape} status): still on hold, and Core is told that ECPay says it is unpaid", 'hold' === $action && str_contains( $message, '還沒有付款' ) && ( $legacy ? null : [ 'queried' => true, 'return_state' => 'unpaid' ] ) === $observation, [ $action, $message, $observation ] );
	}

	echo "v110 ECPG paid but unverified PASS={$pass} FAIL={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
