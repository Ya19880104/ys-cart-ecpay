<?php
/**
 * v114：訂單重新付款後，顧客才把先前那個綠界付款頁付完，瀏覽器帶著先前的編號回來。
 *
 * 期望（全部手寫）：
 *   A 先前那次的編號：回到同一張訂單的感謝頁；不發新的瀏覽憑證（能不能看訂單照核心原本的訪客憑證與登入規則）。
 *     信用卡、ATM、超商代碼、條碼、訂單後來改用別家金流都一樣。
 *   B 目前這次的編號：環境、商店代號、金額和建單時相同，照舊發瀏覽憑證並回到感謝頁，測試環境與正式環境都一樣；
 *     很舊的訂單沒有記下這三項，照舊。有一項不同或付款明細讀不到，到訂單查詢頁，不發瀏覽憑證、不帶訂單資料。
 *   C 先前那次的金額、商店代號或環境和建單時不同、付款明細讀不到、編號查不到訂單、驗章不過、沒帶資料：
 *     到訂單查詢頁，不發瀏覽憑證，不帶任何訂單資料；不送去結帳頁（購物車是空的）。
 *   D 驗章失敗次數太多：照舊顯示文字頁。
 * 控制器、付款嘗試歸屬、訂單查找，以及核心的付款嘗試歷史與付款編號紀錄都是真的；訂單表、頁面與轉址是替身。
 *
 * Run: YS_CORE_ROOT=<YS CART 原始碼> php tests/regression/v114_earlier_payment_return_behavior.php [--no-resolver]
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		/** @var array<int,array<string,mixed>> */
		public static array $rows = [];
		/** @var list<int> */
		public static array $tokens = [];
		public static function forget( int $id ): void { unset( $id ); }
		public static function find( int $id ): ?object { return isset( self::$rows[ $id ] ) ? (object) self::$rows[ $id ] : null; }
		public static function generate_order_key( int $id, string $number ): string { return 'key-' . $id . '-' . $number; }
		public static function issue_tks_token( int $id ): void { self::$tokens[] = $id; }
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger { public static function __callStatic( string $level, array $args ): void { unset( $level, $args ); } }
}

namespace YangSheep\Ecommerce\Services\Setup {
	if ( ! in_array( '--no-resolver', $GLOBALS['argv'], true ) ) {
		final class YSPageResolver {
			public static function url( string $slug, string $fallback = '/' ): string {
				return [ 'thankyou' => 'https://shop.example/my-thanks/', 'order_lookup' => 'https://shop.example/my-order-lookup/', 'checkout' => 'https://shop.example/my-checkout/' ][ $slug ]
					?? 'https://shop.example/' . ltrim( $fallback, '/' );
			}
			public static function order_lookup_url( array $args = [] ): string { unset( $args ); return self::url( 'order_lookup', 'order-lookup/' ); }
		}
	}
}

namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		public static bool $test_mode = true;
		public static function payment_credentials(): array {
			return [ 'merchant_id' => 'SHOP', 'hash_key' => 'fixture-key', 'hash_iv' => 'fixture-iv', 'test_mode' => self::$test_mode ];
		}
	}
	final class ProviderMaintenanceLock {
		public static function reader_lease(): object { return (object) [ 'token' => 'reader' ]; }
		public static function reader_fence( string $token ): bool { return 'reader' === $token; }
	}
	final class InboundVerification {
		public const INVALID = 'invalid';
		public static bool $limited = false;
		public static function rejection( mixed ...$args ): ?object { unset( $args ); return self::$limited ? (object) [] : null; }
		public static function error_status( object $error ): int { unset( $error ); return 429; }
	}
	final class OrderPaymentDetail {
		public static bool $readable = true;
		public static function read( int $order_id ): ?array {
			$row = \YangSheep\Ecommerce\Models\YSOrder::$rows[ $order_id ] ?? null;
			return self::$readable && null !== $row ? json_decode( $row['payment_detail'], true ) : null;
		}
	}
}

namespace {
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
	use YangSheep\YSCartEcpay\Api\EcpayPaymentController;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;
	use YangSheep\YSCartEcpay\Support\InboundVerification;
	use YangSheep\YSCartEcpay\Support\OrderPaymentDetail;
	use YangSheep\YSCartEcpay\Support\Settings;

	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );

	/** 控制器轉址或送出文字後就 exit；在它之前丟出結果，測試才能接著跑。 */
	final class V114Response extends RuntimeException {}
	final class WP_REST_Request {
		public function __construct( private array $fields ) {}
		public function get_body_params(): array { return $this->fields; }
		public function get_query_params(): array { return []; }
	}
	function current_time( string $type ): string { unset( $type ); return gmdate( 'Y-m-d H:i:s' ); }
	function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
	function home_url( string $path = '' ): string { return 'https://shop.example' . $path; }
	function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
	function wp_safe_redirect( string $url, int $status = 302 ): never { throw new V114Response( $url, $status ); }
	function status_header( int $status ): never { throw new V114Response( 'text', $status ); }

	/** 記憶體訂單表：付款編號對照（新核心）與付款明細查找（舊核心）各照原 SQL 的條件回答。 */
	final class V114Wpdb {
		public string $prefix     = 'wp_';
		public string $last_error = '';
		public function prepare( string $sql, mixed ...$args ): string { return json_encode( [ $sql, $args ] ); }
		private static function detail( array $row ): array { return json_decode( $row['payment_detail'], true ); }
		public function get_results( string $query ): array {
			[ $sql, $args ] = json_decode( $query, true );
			if ( ! str_contains( $sql, 'order_payment_reference_index' ) ) { throw new LogicException( 'unexpected query: ' . $sql ); }
			$rows = [];
			foreach ( YSOrder::$rows as $row ) {
				foreach ( self::detail( $row )['_ys_payment_refs'] ?? [] as $ref ) {
					if ( [ $ref['provider'], $ref['number'] ] === $args ) { $rows[] = (object) $row; }
				}
			}
			return $rows;
		}
		/** 舊核心：用付款明細裡的編號找。 */
		public function get_row( string $query ): ?object {
			[ $sql, $args ] = json_decode( $query, true );
			$ids = self::matching( $args[0], str_contains( $sql, 'ys_payment_attempt_history' ) );
			return [] === $ids ? null : YSOrder::find( max( $ids ) );
		}
		public function get_var( string $sql ): ?int { unset( $sql ); return [] === YSOrder::$rows ? null : max( array_keys( YSOrder::$rows ) ); }
		public function get_col( string $query ): array {
			[ $sql, $args ] = json_decode( $query, true );
			return self::matching( $args[1], str_contains( $sql, 'ys_payment_attempt_history' ) );
		}
		private static function matching( string $number, bool $history ): array {
			$ids = [];
			foreach ( YSOrder::$rows as $id => $row ) {
				$detail = self::detail( $row );
				$places = [ $detail ];
				if ( $history ) { $places = array_merge( $places, array_column( $detail['ys_payment_attempt_history'] ?? [], 'fields' ) ); }
				foreach ( $places as $fields ) {
					if ( $number === ( $fields['mer_trade_no'] ?? null ) || $number === ( $fields['ecpay_merchant_trade_no'] ?? null ) ) { $ids[ $id ] = $id; }
				}
			}
			return array_values( $ids );
		}
	}

	$core = rtrim( str_replace( '\\', '/', (string) getenv( 'YS_CORE_ROOT' ) ), '/' );
	if ( ! is_file( $core . '/src/Services/Payment/YSPaymentAttempt.php' ) ) {
		fwrite( STDERR, "YS_CORE_ROOT must name a YS CART source tree.\n" );
		exit( 2 );
	}
	foreach ( [ 'YSPaymentAttempt', 'YSPaymentDispatch', 'YSPaymentDetailJson', 'YSPaymentMerchantTradeNo' ] as $class ) {
		if ( is_file( $core . '/src/Services/Payment/' . $class . '.php' ) ) { require_once $core . '/src/Services/Payment/' . $class . '.php'; }
	}
	$plugin = dirname( __DIR__, 2 );
	foreach ( [ 'Support/EcpayAmount.php', 'Support/CheckMacValue.php', 'Ecpg/EcpgOrderContext.php', 'Payment/EcpayPaymentAttempt.php', 'Payment/EcpayPaymentOrderLookup.php', 'Api/EcpayPaymentController.php' ] as $file ) {
		require_once $plugin . '/src/' . $file;
	}
	$indexed = class_exists( YSPaymentMerchantTradeNo::class );

	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label, mixed $context = null ) use ( &$pass, &$fail ): void {
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' -- ' . json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n";
		$ok ? ++$pass : ++$fail;
	};

	/** 開一次付款：先前那次由核心歸檔，欄位名單由外掛提供。 */
	$pay = static function ( array $detail, string $provider, string $gateway, string $number, array $fields ) use ( $indexed ): array {
		$previous = (string) ( YSPaymentAttempt::current( $detail )['gateway_id'] ?? '' );
		$detail   = YSPaymentAttempt::begin( $detail, $provider, $gateway, EcpayPaymentAttempt::contribute_history_keys( [ 'mer_trade_no', 'payment_method' ], $previous ), $number );
		if ( $indexed ) {
			$operation = YSPaymentDispatch::operation_key( 7, YSPaymentAttempt::current( $detail ) );
			if ( ! YSPaymentMerchantTradeNo::remember( $detail, $provider, $operation, $number ) ) { throw new LogicException( 'The fixture number was not recorded.' ); }
		}
		return [ 'mer_trade_no' => $number, 'payment_method' => $gateway ] + $fields + $detail;
	};
	$ecpay = static fn ( string $number, array $patch = [] ): array => $patch + [
		'ecpay_merchant_trade_no' => $number, 'ecpay_charged_amount' => 419, 'ecpay_environment' => 'stage', 'ecpay_merchant_id' => 'SHOP', 'payment_provider' => 'ecpay',
	];
	/** 新核心照訂單編號給付款編號；舊核心是 YS 加 18 碼。先前＝第一次付款，目前＝重新付款。 */
	$earlier = $indexed ? 'A2612230007' : 'YS0123456789ABCDEF01';
	$now     = $indexed ? 'A2612230007S1' : 'YS0123456789ABCDEF02';
	/** 一張付過一次又重新付款的訂單。 */
	$seed = static function ( string $first_gateway = 'ys_ec_ecpay_credit', array $first = [], ?array $second = null ) use ( $pay, $ecpay, $earlier, $now ): void {
		$detail = $pay( [], 'ecpay', $first_gateway, $earlier, $ecpay( $earlier, $first ) );
		$second ??= [ 'ecpay', 'ys_ec_ecpay_credit', $now, $ecpay( $now ) ];
		$detail = $pay( $detail, ...$second );
		YSOrder::$rows = [ 7 => [
			'id' => 7, 'order_number' => 'A2612230007', 'status' => 'pending', 'total' => '419.00', 'gateway_id' => $second[1], 'payment_method' => $second[1],
			'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ), 'payment_detail' => json_encode( $detail ),
		] ];
		YSOrder::$tokens                = [];
		InboundVerification::$limited   = false;
		OrderPaymentDetail::$readable   = true;
		$GLOBALS['wpdb']                = new V114Wpdb();
	};
	/** 瀏覽器帶著綠界的結果回來。回 [ 去處或 'text', HTTP 狀態, 發了憑證的訂單 ]，並確認訂單沒有被改。 */
	$back = static function ( string $number, array $patch = [], bool $signed = true ): array {
		$fields = array_filter( $patch + [ 'MerchantID' => 'SHOP', 'MerchantTradeNo' => $number, 'TradeNo' => '2612230000000007', 'TradeAmt' => '419', 'RtnCode' => '1', 'PaymentType' => 'Credit_CreditCard' ], static fn ( mixed $value ): bool => null !== $value );
		if ( [] !== $fields ) { $fields['CheckMacValue'] = $signed ? CheckMacValue::generate( $fields, 'fixture-key', 'fixture-iv', 'sha256' ) : 'INVALID'; }
		$rows = YSOrder::$rows;
		try {
			( new EcpayPaymentController() )->return_page( new WP_REST_Request( $fields ) );
		} catch ( V114Response $response ) {
			if ( $rows !== YSOrder::$rows ) { throw new LogicException( 'The browser return must not change the order.' ); }
			return [ $response->getMessage(), $response->getCode(), YSOrder::$tokens ];
		}
		throw new LogicException( 'The browser return must send a response.' );
	};

	$resolver = ! in_array( '--no-resolver', $argv, true );
	$thanks   = ( $resolver ? 'https://shop.example/my-thanks/' : 'https://shop.example/thankyou/' ) . '?order=7&key=key-7-A2612230007';
	$lookup   = $resolver ? 'https://shop.example/my-order-lookup/' : 'https://shop.example/order-lookup/';

	foreach ( [
		'credit card'    => [ 'ys_ec_ecpay_credit', 'Credit_CreditCard' ],
		'bank transfer'  => [ 'ys_ec_ecpay_atm', 'ATM_TAISHIN' ],
		'store code'     => [ 'ys_ec_ecpay_cvs', 'CVS_CVS' ],
		'store barcode'  => [ 'ys_ec_ecpay_barcode', 'BARCODE_BARCODE' ],
	] as $label => [ $gateway, $type ] ) {
		$seed( $gateway );
		$got = $back( $earlier, [ 'PaymentType' => $type ] );
		$check( [ $thanks, 302, [] ] === $got, "A an earlier {$label} payment returns to its own order without a new viewing token", $got );
	}
	$seed( 'ys_ec_ecpay_credit', [], [ 'payuni', 'ys_ec_payuni_credit', 'OTHERPAY0007', [] ] );
	$got = $back( $earlier );
	$check( [ $thanks, 302, [] ] === $got, 'A the order is now paid through another provider: the earlier ECPay payment still returns to it', $got );
	$seed();
	$got = $back( $earlier, [ 'RtnCode' => '10100058' ] );
	$check( [ $thanks, 302, [] ] === $got, 'A an earlier payment that failed returns to its own order', $got );

	$seed();
	$got = $back( $now );
	$check( [ $thanks, 302, [ 7 ] ] === $got, 'B the current payment still issues the viewing token and returns to the order', $got );
	/** 目前這次付款，付款明細記的是 $stored。 */
	$current = static function ( array $stored = [] ) use ( $seed, $ecpay, $now ): void {
		$seed( 'ys_ec_ecpay_credit', [], [ 'ecpay', 'ys_ec_ecpay_credit', $now, $ecpay( $now, $stored ) ] );
	};
	Settings::$test_mode = false;
	$current( [ 'ecpay_environment' => 'live' ] );
	$got = $back( $now );
	$check( [ $thanks, 302, [ 7 ] ] === $got, 'B a live payment on a live site: the viewing token is issued and the customer returns to the order', $got );
	$current( [ 'ecpay_environment' => 'stage' ] );
	$got = $back( $now );
	$check( [ $lookup, 302, [] ] === $got, 'B a test payment, the site now runs in live mode: the order lookup page, no viewing token', $got );
	Settings::$test_mode = true;
	foreach ( [
		'it was a live payment, the site now runs in test mode' => [ [ 'ecpay_environment' => 'live' ], [] ],
		'it was made under another merchant'                    => [ [ 'ecpay_merchant_id' => 'OTHER' ], [] ],
		'the amount differs'                                    => [ [], [ 'TradeAmt' => '418' ] ],
		'there is no amount'                                    => [ [], [ 'TradeAmt' => null ] ],
		'the record belongs to another provider'                => [ [ 'payment_provider' => 'payuni' ], [] ],
	] as $label => [ $stored, $patch ] ) {
		$current( $stored );
		$got = $back( $now, $patch );
		$check( [ $lookup, 302, [] ] === $got, "B the current payment, {$label}: the order lookup page, no viewing token", $got );
	}
	$current();
	OrderPaymentDetail::$readable = false;
	$got = $back( $now );
	$check( [ $lookup, 302, [] ] === $got, 'B the current payment, the payment record cannot be read: the order lookup page, no viewing token', $got );
	/** 很舊的訂單：付款明細只有編號。 */
	$old = static function ( string $total = '419.00' ) use ( $current, $now ): void {
		$current();
		$detail = json_decode( YSOrder::$rows[7]['payment_detail'], true );
		foreach ( [ 'ecpay_merchant_trade_no', 'ecpay_charged_amount', 'ecpay_environment', 'ecpay_merchant_id', 'payment_provider' ] as $key ) { unset( $detail[ $key ] ); }
		YSOrder::$rows[7] = [ 'total' => $total, 'payment_detail' => json_encode( $detail ) ] + YSOrder::$rows[7];
	};
	$old();
	$got = $back( $now );
	$check( [ $thanks, 302, [ 7 ] ] === $got, 'B an old order that only recorded the number: the viewing token is issued and the customer returns to the order', $got );
	$old();
	$got = $back( $now, [ 'TradeAmt' => '418' ] );
	$check( [ $lookup, 302, [] ] === $got, 'B an old order, the amount is not the order total: the order lookup page', $got );
	$old( '0.00' );
	$got = $back( $now, [ 'TradeAmt' => null ] );
	$check( [ $lookup, 302, [] ] === $got, 'B an old order without a readable total, no amount was sent: the order lookup page', $got );

	foreach ( [
		'the amount differs'                       => [ [], [ 'TradeAmt' => '418' ] ],
		'there is no amount'                       => [ [], [ 'TradeAmt' => null ] ],
		'it was made under another merchant'       => [ [ 'ecpay_merchant_id' => 'OTHER' ], [] ],
		'it was a live payment, the site now runs in test mode' => [ [ 'ecpay_environment' => 'live' ], [] ],
	] as $label => [ $stored, $patch ] ) {
		$seed( 'ys_ec_ecpay_credit', $stored );
		$got = $back( $earlier, $patch );
		$check( [ $lookup, 302, [] ] === $got, "C an earlier payment, {$label}: the order lookup page", $got );
	}
	$seed();
	OrderPaymentDetail::$readable = false;
	$got = $back( $earlier );
	$check( [ $lookup, 302, [] ] === $got, 'C an earlier payment, the payment record cannot be read: the order lookup page', $got );
	$seed();
	$got = $back( $indexed ? 'A2612239999' : 'YS0123456789ABCDEF99' );
	$check( [ $lookup, 302, [] ] === $got, 'C no order has this number: the order lookup page', $got );
	$got = $back( $earlier, [], false );
	$check( [ $lookup, 302, [] ] === $got, 'C the signature is wrong, an earlier number: the order lookup page', $got );
	$got = $back( $now, [], false );
	$check( [ $lookup, 302, [] ] === $got, 'C the signature is wrong, the current number: the order lookup page', $got );
	$got = $back( $now, array_fill_keys( [ 'MerchantID', 'MerchantTradeNo', 'TradeNo', 'TradeAmt', 'RtnCode', 'PaymentType' ], null ) );
	$check( [ $lookup, 302, [] ] === $got, 'C nothing was sent: the order lookup page', $got );

	InboundVerification::$limited = true;
	$got = $back( $earlier, [], false );
	$check( [ 'text', 429, [] ] === $got, 'D too many failed checks: still the plain text page', $got );

	echo 'v114 earlier payment return (' . ( $indexed ? 'reference index' : 'payment record lookup' ) . ( $resolver ? '' : ', no page resolver' ) . ") PASS={$pass} FAIL={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
