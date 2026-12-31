<?php
/**
 * Local route and callback wiring against a fixed Core's real inbound guard.
 * Run separately with --mode=old|base|new|core305 --guard=/path/to/YSInboundPermission.php.
 * WordPress, the limiter store, the order/lease stores and AES are test doubles.
 * 整合時由 v063 改號為 v090（與候選的 v063_attempt_callback_seam_pair 撞號）；內容只多 I-4 替身。
 */
declare(strict_types=1);

namespace {
	final class FixtureResponse extends \RuntimeException {
		public function __construct( public int $status, public string $kind, string $message = '' ) {
			parent::__construct( $message );
		}
	}

	final class WP_Error {
		public function __construct( private string $code, private string $message, private array $data ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): array { return $this->data; }
	}

	final class WP_REST_Response {
		public function __construct( public mixed $data = null, public int $status = 200 ) {}
		public function get_status(): int { return $this->status; }
	}

	final class WP_REST_Request {
		private array $attributes = [];

		public function __construct(
			private array $params,
			private string $body,
			private string $media,
			private string $method
		) {}

		public function get_params(): array { return $this->params; }
		public function get_body_params(): array { return 'GET' === $this->method ? [] : $this->params; }
		public function get_query_params(): array { return 'GET' === $this->method ? $this->params : []; }
		public function get_json_params(): ?array { return 'application/json' === $this->media ? $this->params : null; }
		public function get_param( string $name ): mixed { return $this->params[ $name ] ?? null; }
		public function get_body(): string { return $this->body; }
		public function get_content_type(): ?array { return '' === $this->media ? null : [ 'value' => $this->media ]; }
		public function get_header( string $name ): string { return 'content-type' === strtolower( $name ) ? $this->media : ''; }
		public function get_attributes(): array { return $this->attributes; }
		public function set_attributes( array $attributes ): void { $this->attributes = $attributes; }
		public function get_method(): string { return $this->method; }
	}

	final class FixtureDb {
		public string $prefix = 'test_';
		public string $last_error = '';

		public function prepare( string $sql, mixed ...$args ): array { return [ $sql, $args ]; }
		public function get_var( array $prepared ): mixed {
			++FixtureState::$reads;
			if ( str_starts_with( $prepared[0], 'SHOW TABLES' ) ) {
				$this->last_error = FixtureState::$storage ? '' : 'fixture unavailable';
				return FixtureState::$storage ? $prepared[1][0] : null;
			}
			return null;
		}
		public function get_row( array $prepared ): ?object { return FixtureState::read_order(); }
	}

	final class FixtureState {
		public static array $routes = [];
		public static array $rate_calls = [];
		public static array $buckets = [];
		public static array $transients = [];
		public static array $logs = [];
		public static bool $lease = true;
		public static bool $fence = true;
		public static bool $credentials = true;
		public static bool $storage = true;
		public static bool $order = true;
		public static bool $method_enabled = true;
		public static bool $ip_allowed = true;
		public static int $user = 41;
		public static int $reads = 0;
		public static int $claims = 0;
		public static int $settlements = 0;

		public static function reset(): void {
			self::$rate_calls = self::$buckets = self::$logs = [];
			self::$lease = self::$fence = self::$credentials = self::$storage = self::$order = self::$method_enabled = self::$ip_allowed = true;
			self::$user = 41;
			self::$reads = self::$claims = self::$settlements = 0;
			self::$transients = [
				'ys_ec_ecpay_map_local-map' => [
					'user_id' => 41, 'actor' => 'test-principal', 'shipping_id' => 'ys_ec_ecpay_ship_unimart',
					'merchant_trade_no' => 'TEST-MAP-TRADE', 'logistics_subtype' => 'UNIMART',
				],
			];
			$GLOBALS['wpdb']->last_error = '';
		}

		public static function read_order(): ?object {
			++self::$reads;
			return self::$order ? (object) [
				'id' => 42, 'status' => 'pending', 'order_key' => 'test-order-key',
				'payment_detail' => '{"mer_trade_no":"TEST-ORDER-TRADE"}',
			] : null;
		}
	}

	function register_rest_route( string $namespace, string $path, array $definition ): void {
		FixtureState::$routes[ $path ][] = [ $namespace, $definition ];
	}
	function __( string $s, string $domain = '' ): string { return $s; }
	function sanitize_key( string $s ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $s ) ) ?? ''; }
	function sanitize_text_field( string $s ): string { return trim( $s ); }
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function wp_unslash( string $s ): string { return $s; }
	function home_url( string $path = '' ): string { return 'http://fixture.invalid' . $path; }
	function wp_safe_redirect( string $url, int $status = 302 ): never { throw new FixtureResponse( $status, 'redirect', $url ); }
	function wp_die( mixed $message, string $title = '', array $args = [] ): never {
		throw new FixtureResponse( (int) ( $args['response'] ?? 500 ), 'die', (string) $message );
	}
	function status_header( int $status ): never { throw new FixtureResponse( $status, 'status' ); }
	function get_bloginfo( string $show ): string { return 'Fixture'; }
	function wp_specialchars_decode( string $s, int $flags ): string { return $s; }
	function esc_url_raw( string $s ): string { return $s; }
	function wp_parse_url( string $s, int $component = -1 ): mixed { return parse_url( $s, $component ); }
	function add_query_arg( array $params, string $url ): string { return $url . '?' . http_build_query( $params ); }
	function get_current_user_id(): int { return FixtureState::$user; }
	function current_time( string $kind ): int|string { return 'timestamp' === $kind ? 1700000000 : '2023-11-14 00:00:00'; }
	function wp_generate_password( int $length, bool $special = true, bool $extra = false ): string { return str_repeat( 'Q', $length ); }
	function get_transient( string $name ): mixed { return FixtureState::$transients[ $name ] ?? false; }
	function set_transient( string $name, mixed $value, int $seconds ): bool { FixtureState::$transients[ $name ] = $value; return true; }
	function delete_transient( string $name ): bool {
		if ( ! array_key_exists( $name, FixtureState::$transients ) ) {
			return false;
		}
		++FixtureState::$claims;
		unset( FixtureState::$transients[ $name ] );
		return true;
	}
	function wp_remote_post( mixed ...$args ): never { throw new \LogicException( 'External transport forbidden' ); }
	function wp_remote_get( mixed ...$args ): never { throw new \LogicException( 'External transport forbidden' ); }
	function wp_remote_request( mixed ...$args ): never { throw new \LogicException( 'External transport forbidden' ); }

	// The test uses PHP -n. Make availability checks work on a binary with no OpenSSL
	// loaded. Only the ECPG namespace below can supply an actual synthetic result.
	if ( ! defined( 'OPENSSL_RAW_DATA' ) ) {
		define( 'OPENSSL_RAW_DATA', 1 );
	}
	if ( ! function_exists( 'openssl_decrypt' ) ) {
		function openssl_decrypt( mixed ...$args ): never { throw new \LogicException( 'Unscoped AES call in fixture' ); }
	}
}

namespace YangSheep\Ecommerce\Security {
	final class YSRateLimiter {
		public static function check( string $action, int $limit, int $window ): bool {
			\FixtureState::$rate_calls[] = [ $action, $limit, $window ];
			\FixtureState::$buckets[ $action ] = ( \FixtureState::$buckets[ $action ] ?? 0 ) + 1;
			return \FixtureState::$buckets[ $action ] <= $limit;
		}
	}
	final class YSWebhookGuard {
		public static function verify_ip( string $context ): bool { return \FixtureState::$ip_allowed; }
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static function warning( mixed ...$args ): void { \FixtureState::$logs[] = $args; }
		public static function info( mixed ...$args ): void {}
		public static function error( mixed ...$args ): void {}
	}
}

namespace YangSheep\Ecommerce\Core\Provider {
	final class YSProviderLifecycleState {
		public static function is_capability_enabled( mixed ...$args ): bool { return true; }
		public static function is_method_enabled( mixed ...$args ): bool { return true; }
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	final class YSPaymentEffects {
		public static function enroll(): void {}
		public static function run(): void {}
		public static function receipt_id(): void {}
		public static function receipt(): void {}
	}
}

namespace YangSheep\Ecommerce\Models {
	final class YSSubscription {
		public static function bind_initial_order_card(): void {}
	}
	final class YSOrder {
		public static function forget( int $id ): void {}
		public static function find( int $id ): ?object { return \FixtureState::read_order(); }
		public static function issue_tks_token( int $id ): void {}
	}
}

namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		public static function payment_credentials( mixed ...$args ): array {
			return [
				'merchant_id' => \FixtureState::$credentials ? 'TEST-MERCHANT' : '',
				'hash_key' => str_repeat( 'K', 16 ), 'hash_iv' => str_repeat( 'I', 16 ), 'test_mode' => true,
			];
		}

		public static function has_payment_credentials(): bool { return true; }
		/** O-2：物流通知路由只在任一物流憑證已設時註冊；本檔要接物流通知，視為已設。 */
		public static function has_any_logistics_credentials(): bool { return true; }
		public static function logistics_credentials_for_method( string $method ): array { return self::payment_credentials(); }
		public static function logistics_credentials_for_subtype( string $subtype ): array { return self::payment_credentials(); }
	}

	final class ProviderMaintenanceLock {
		public static function reader_lease(): ?object { return \FixtureState::$lease ? (object) [ 'token' => 'fixture-lease' ] : null; }
		public static function reader_fence( string $token ): bool { return \FixtureState::$fence; }
	}

	final class OrderPaymentDetail {
		public static function read( int $id ): ?array { return \FixtureState::$storage ? [ 'ecpay_charged_amount' => 100 ] : null; }
	}

	final class ShippingMethodOperability {
		public static function has_operable_method(): bool { return true; }
		public static function is_operable( string $method ): bool { return \FixtureState::$method_enabled; }
	}
}

namespace YangSheep\YSCartEcpay\Payment {
	final class EcpayPaymentAttempt {
		public const ACTION_SUCCESS = 'success';
		public const ACTION_FAILURE = 'failure';
		public const ACTION_PAYMENT_INFO = 'payment_info';
		public const LATE_CALLBACK_NOT_LATE = 'not_late';

		public static function identity_is_discoverable( array $detail, string $merchant_trade_no, int $id ): bool {
			return ( $detail['mer_trade_no'] ?? null ) === $merchant_trade_no;
		}
		public static function record_historical_callback( mixed ...$args ): string { return self::LATE_CALLBACK_NOT_LATE; }
		public static function historical_callback_matches( mixed ...$args ): bool { return false; }
		/** 核對的規則由 v114 守；這裡只看控制器有沒有把這次的編號、金額、商店代號交進來。 */
		public static function current_return_matches( mixed ...$args ): bool { return [ 'TEST-ORDER-TRADE', 100, 'TEST-MERCHANT' ] === array_slice( $args, 2, 3 ); }
		public static function callback_claim( mixed ...$args ): ?array { return null; }
	}
}

namespace YangSheep\YSCartEcpay\Shipping\Ecpay {
	final class EcpayStoreDirectory {
		public static function lookup( string $subtype, string $store ): array { return [ 'name' => 'Fixture Store' ]; }
	}
}

namespace YangSheep\YSCartEcpay\Ecpg {
	function openssl_decrypt( string $raw, mixed ...$args ): string|false {
		if ( str_repeat( 'V', 16 ) !== $raw ) {
			return false;
		}
		return urlencode( json_encode( [
			'RtnCode' => 1, 'MerchantID' => 'TEST-MERCHANT',
			'OrderInfo' => [ 'MerchantTradeNo' => 'TEST-ORDER-TRADE', 'MerchantID' => 'TEST-MERCHANT' ],
		], JSON_THROW_ON_ERROR ) );
	}

	final class EcpgOrderContext {
		public const GATEWAY_ID = 'ys_ec_ecpay_ecpg';
		public static function thank_you_url( object $order ): string { return \home_url( '/checkout/thankyou/' ); }
	}
	final class EcpgSettlement {
		public const STATUS_PAID = 'paid';
		public const STATUS_ALREADY_PAID = 'already-paid';
		public const STATUS_PERSIST_FAILED = 'failed-to-persist';
		public const STATUS_REJECTED = 'rejected';
		public const STATUS_UNVERIFIED = 'unverified';
		public const STATUS_FAILED = 'failed';
		// 整合（d416b9ca，M05／K01）：ReturnURL 的 ACK 判斷與結果頁會用到下面三個狀態與 reports_paid()。
		public const STATUS_PENDING = 'pending';
		public const STATUS_PAID_AFTER_CLOSE = 'paid-after-close';
		public const STATUS_RECORDED = 'recorded';
		public const VAULT_FAILED = 'vault-failed';
		public static function reports_paid( array $data ): bool {
			return 1 === ( is_numeric( $data['RtnCode'] ?? null ) ? (int) $data['RtnCode'] : null );
		}
		public static function find_order_by_merchant_trade_no( string $trade ): ?object { return \FixtureState::read_order(); }
		public static function apply( mixed ...$args ): array {
			++\FixtureState::$settlements;
			return [ 'status' => self::STATUS_PAID, 'vault' => 'stored' ];
		}
	}
}

namespace {
	use YangSheep\YSCartEcpay\Plugin;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;

	function verify_case( string $label, bool $ok, mixed $observed = null ): void {
		$GLOBALS[ $ok ? 'pass' : 'fail' ]++;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label;
		if ( ! $ok && null !== $observed ) {
			echo ' [' . json_encode( $observed, JSON_UNESCAPED_SLASHES ) . ']';
		}
		echo PHP_EOL;
	}

	function invoke_entry( array $definition, WP_REST_Request $request, bool $run_handler = true, bool $repeat = false ): array {
		$permission = ( $definition['permission_callback'] )( $request );
		if ( $permission instanceof WP_Error ) {
			return [ $permission->get_error_data()['status'] ?? 0, 'permission', $permission->get_error_code() ];
		}
		if ( true !== $permission || ! $run_handler ) {
			return [ true === $permission ? 0 : 403, 'permission', '' ];
		}
		$result = [];
		for ( $i = 0; $i < ( $repeat ? 2 : 1 ); ++$i ) {
			try {
				$response = ( $definition['callback'] )( $request );
				$result = $response instanceof WP_REST_Response ? [ $response->get_status(), 'response', '' ] : [ -1, 'returned', '' ];
			} catch ( FixtureResponse $exit ) {
				$result = [ $exit->status, $exit->kind, $exit->getMessage() ];
			}
		}
		return $result;
	}

	/**
	 * Populate only provider fields and deterministic local test authorities.
	 * Authenticated scenarios use real CMV generation and verification.
	 */
	function provider_request( string $path, string $scenario, string $media, string $method ): WP_REST_Request {
		$is_ecpg = str_contains( $path, '/ecpg/' );
		$is_map = '/ecpay/store-callback' === $path;
		$is_logistics = '/ecpay/logistics-notify' === $path;
		$merchant = 'TEST-MERCHANT';
		$params = [
			'MerchantID' => $merchant, 'MerchantTradeNo' => 'TEST-ORDER-TRADE',
			'TradeAmt' => '100', 'RtnCode' => '1', 'SimulatePaid' => '1',
		];

		if ( $is_logistics ) {
			$params['AllPayLogisticsID'] = 'test-logistics-id';
			$params['LogisticsSubType'] = 'UNIMART';
		}
		if ( $is_map ) {
			$params = [
				'ExtraData' => 'local-map', 'MerchantID' => $merchant, 'MerchantTradeNo' => 'TEST-MAP-TRADE',
				'LogisticsSubType' => 'UNIMART', 'CVSStoreID' => '123456',
			];
			if ( 'invalid' === $scenario ) {
				$params['MerchantTradeNo'] = 'TEST-DIFFERENT-MAP';
			} elseif ( 'missing' === $scenario ) {
				unset( $params['MerchantTradeNo'] );
			} elseif ( 'business' === $scenario ) {
				unset( $params['CVSStoreID'] );
			} elseif ( 'wrong-cmv' === $scenario ) {
				$params['CheckMacValue'] = str_repeat( '0', 32 );
			} elseif ( 'wrong-owner' === $scenario ) {
				FixtureState::$user = 7;
			} elseif ( 'missing-session' === $scenario ) {
				FixtureState::$transients = [];
			}
		}
		if ( $is_ecpg ) {
			$params = [
				'TransCode' => 1, 'MerchantID' => $merchant,
				'Data' => base64_encode( str_repeat( 'invalid' === $scenario ? 'X' : 'V', 16 ) ),
			];
			if ( 'missing' === $scenario ) {
				unset( $params['Data'] );
			} elseif ( 'bad-block' === $scenario ) {
				$params['Data'] = base64_encode( 'X' );
			} elseif ( 'bad-base64' === $scenario ) {
				$params['Data'] = 'invalid!base64';
			}
			if ( '/ecpay/ecpg/result' === $path ) {
				$params = [ 'ResultData' => json_encode( $params, JSON_THROW_ON_ERROR ) ];
			}
		} elseif ( ! $is_map ) {
			if ( 'invalid' === $scenario ) {
				$params['verified'] = '1';
			}
			$params['CheckMacValue'] = CheckMacValue::generate( $params, str_repeat( 'K', 16 ), str_repeat( 'I', 16 ), $is_logistics ? 'md5' : 'sha256' );
			if ( 'invalid' === $scenario ) {
				$params['CheckMacValue'] = str_repeat( '0', $is_logistics ? 32 : 64 );
			} elseif ( 'missing' === $scenario ) {
				unset( $params['CheckMacValue'] );
			} elseif ( 'zero-mac' === $scenario ) {
				$params['CheckMacValue'] = '0';
			}
		}
		if ( 'authority' === $scenario ) {
			FixtureState::$lease = false;
		}
		if ( 'unavailable' === $scenario ) {
			FixtureState::$credentials = false;
		}
		if ( 'business' === $scenario && ! $is_map ) {
			FixtureState::$order = false;
			FixtureState::$storage = ! $is_logistics;
		}
		if ( 'GET' === $method ) {
			$body = '';
		} else {
			$body = 'application/json' === $media ? json_encode( $params, JSON_THROW_ON_ERROR ) : http_build_query( $params );
		}
		if ( 'oversize' === $scenario ) {
			$body = str_repeat( 'x', 65537 );
		}
		return new WP_REST_Request( $params, $body, $media, $method );
	}

	$options = getopt( '', [ 'mode:', 'guard:', 'addon:' ] );
	$mode = $options['mode'] ?? '';
	$guards = [
		'old' => '6B528C3C177779656EBC07767AFA22D2302A410583821137B745C3CFDD4BD1E6',
		'base' => 'FD5A8D4637A7765AEBEE03CD3B6B369AC04875573143B24A81A90A12EA93EDEF',
		'new' => 'C0BC50EE8EE3A6A78E3579500C34ADA49124D44FEA6739204BF9D3CF979621BA',
		'core305' => '1A057BEEF7EF0BD15818D6858628C38395E8D55F17A03C0A947ADF588C8C4CA0',
	];
	$guard = $options['guard'] ?? '';
	$root = $options['addon'] ?? dirname( __DIR__, 2 );
	if ( ! isset( $guards[ $mode ] ) || ! is_file( $guard ) ) {
		fwrite( STDERR, "Usage: php -n -d sys_temp_dir=G:/tmp v090_inbound_verification_wiring_behavior.php --mode=old|base|new|core305 --guard=CORE_GUARD [--addon=ADDON_ROOT]\n" );
		exit( 2 );
	}
	$source = file_get_contents( $guard );
	if ( false === $source || $guards[ $mode ] !== strtoupper( hash( 'sha256', str_replace( "\r\n", "\n", $source ) ) ) ) {
		fwrite( STDERR, "Unexpected Core guard bytes for the selected mode.\n" );
		exit( 2 );
	}

	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_VERSION', '3.0.4' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	define( 'YS_CART_ECPAY_DIR', rtrim( $root, "/\\" ) . '/' );
	define( 'YS_CART_ECPAY_VERSION', '0.5.4' );
	define( 'YS_CART_ECPAY_BASENAME', 'ys-cart-ecpay/ys-cart-ecpay.php' );
	define( 'MINUTE_IN_SECONDS', 60 );
	$GLOBALS['wpdb'] = new FixtureDb();
	$GLOBALS['pass'] = $GLOBALS['fail'] = 0;
	spl_autoload_register( static function ( string $class ): void {
		$prefix = 'YangSheep\\YSCartEcpay\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = YS_CART_ECPAY_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	} );
	require $guard;

	$plugin = ( new \ReflectionClass( Plugin::class ) )->newInstanceWithoutConstructor();
	$plugin->register_public_routes();
	$form = 'application/x-www-form-urlencoded';
	$json = 'application/json';
	$providers = [
		'/ecpay/notify' => [ 'ecpay_notify', 300, $form, 'POST', 200 ],
		'/ecpay/payment-info' => [ 'ecpay_payment_info', 300, $form, 'POST', 200 ],
		'/ecpay/return' => [ 'ecpay_return', 600, '', 'GET', 302 ],
		'/ecpay/ecpg/return' => [ 'ecpay_ecpg_return', 300, $json, 'POST', 200 ],
		'/ecpay/ecpg/result' => [ 'ecpay_ecpg_result', 600, $form, 'POST', 302 ],
		'/ecpay/logistics-notify' => [ 'ecpay_logistics_notify', 300, $form, 'POST', 200 ],
		'/ecpay/store-callback' => [ 'ecpay_store_callback', 300, $form, 'POST', 200 ],
	];
	$customers = [
		'/ecpay/ecpg/pay' => [ 'ecpay_ecpg_page', 600, '', 'GET' ],
		'/ecpay/ecpg/token' => [ 'ecpay_ecpg_browser', 120, $json, 'POST' ],
		'/ecpay/ecpg/confirm' => [ 'ecpay_ecpg_browser', 120, $json, 'POST' ],
		'/ecpay/ecpg/charge-saved' => [ 'ecpay_ecpg_browser', 120, $json, 'POST' ],
	];
	$expected_paths = array_keys( $providers + $customers );
	sort( $expected_paths );
	$actual_paths = array_keys( FixtureState::$routes );
	sort( $actual_paths );
	verify_case( $mode . ' 登錄七條回呼與四條顧客入口', $actual_paths === $expected_paths, $actual_paths );
	// 三種核心（含 3.0.0／3.0.1 的 old）一律不在驗章前計次：合法通知零計次、滿桶照常到成功出口；
	// 只有明確驗章失敗才扣同一個 wh_in_<context> 桶，同一請求只扣一次。
	$ip_checked_paths = [ '/ecpay/notify', '/ecpay/payment-info', '/ecpay/ecpg/return', '/ecpay/logistics-notify' ];

	foreach ( $providers as $path => [ $ctx, $limit, $media, $method, $success ] ) {
		$label = "$mode $path";
		$registration = FixtureState::$routes[ $path ] ?? [];
		verify_case( "$label 保持原 HTTP 方法與 namespace", 1 === count( $registration )
			&& 'ys-ecommerce/v1' === $registration[0][0] && ( '/ecpay/return' === $path
				? [ 'GET', 'POST' ] === array_values( (array) $registration[0][1]['methods'] )
				: [ $method ] === array_values( (array) $registration[0][1]['methods'] ) ) );
		if ( [] === $registration ) {
			continue;
		}
		$definition = $registration[0][1];
		$action = 'wh_in_' . $ctx;
		$one = [ [ $action, $limit, 60 ] ];

		FixtureState::reset();
		$result = invoke_entry( $definition, provider_request( $path, 'valid', $media, $method ) );
		verify_case( "$label 合法請求到原成功出口", $success === $result[0]
			&& ( '/ecpay/return' !== $path || 'http://fixture.invalid/checkout/thankyou/' === $result[2] ), $result );
		verify_case( "$label 合法請求零計次", [] === FixtureState::$rate_calls, FixtureState::$rate_calls );

		FixtureState::reset();
		FixtureState::$buckets[ $action ] = $limit;
		$result = invoke_entry( $definition, provider_request( $path, 'valid', $media, $method ) );
		verify_case( "$label 滿桶時合法請求仍到原成功出口且不計次", $success === $result[0]
			&& ( '/ecpay/return' !== $path || 'http://fixture.invalid/checkout/thankyou/' === $result[2] )
			&& [] === FixtureState::$rate_calls, [ $result, FixtureState::$rate_calls ] );

		FixtureState::reset();
		$result = invoke_entry( $definition, provider_request( $path, 'invalid', $media, $method ), true, true );
		verify_case( "$label 明確驗證失敗同一請求只計一次且沿用原桶與配額", in_array( $result[0], [ 200, 302, 400 ], true )
			&& FixtureState::$rate_calls === $one && 0 === FixtureState::$claims && 0 === FixtureState::$settlements,
			[ $result, FixtureState::$rate_calls ] );
		if ( '/ecpay/ecpg/result' === $path ) {
			$result_logs = array_values( array_filter( FixtureState::$logs, static fn ( array $log ): bool =>
				'ecpay' === ( $log[0] ?? null ) && str_contains( (string) ( $log[1] ?? '' ), 'OrderResultURL' ) ) );
			verify_case( "$label 驗章失敗的結果頁留紀錄", 200 === $result[0] && [] !== $result_logs
				&& true === ( $result_logs[0][2]['verification_failed'] ?? null ), FixtureState::$logs );
			// 整合（入站修正審 O-3）：審者探針 rv063_probe.php 的 [RV] 格逐字併入。
			$rv_ctx = $result_logs[0][2] ?? null;
			$rv_keys = is_array( $rv_ctx ) ? array_keys( $rv_ctx ) : [];
			sort( $rv_keys );
			verify_case( "$label [RV] O-A7 紀錄只含兩個布林欄位", [ 'rate_limited', 'verification_failed' ] === $rv_keys
				&& is_bool( $rv_ctx['verification_failed'] ) && is_bool( $rv_ctx['rate_limited'] ), $rv_ctx );
			$rv_blob = (string) json_encode( FixtureState::$logs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			verify_case( "$label [RV] 驗章失敗紀錄不含密文、金鑰或原始資料", ! str_contains( $rv_blob, 'ResultData' )
				&& ! str_contains( $rv_blob, base64_encode( str_repeat( 'X', 16 ) ) )
				&& ! str_contains( $rv_blob, str_repeat( 'K', 16 ) ) && ! str_contains( $rv_blob, str_repeat( 'I', 16 ) ), $rv_blob );
		}

		FixtureState::reset();
		FixtureState::$buckets[ $action ] = $limit;
		$result = invoke_entry( $definition, provider_request( $path, 'invalid', $media, $method ), true, true );
		verify_case( "$label 第一次超量的明確失敗回 429 且同一請求只計一次", 429 === $result[0]
			&& FixtureState::$rate_calls === $one && 0 === FixtureState::$claims && 0 === FixtureState::$settlements,
			[ $result, FixtureState::$rate_calls ] );

		FixtureState::reset();
		for ( $rv_i = 0; $rv_i < $limit; ++$rv_i ) {
			invoke_entry( $definition, provider_request( $path, 'invalid', $media, $method ) );
		}
		$rv_after = invoke_entry( $definition, provider_request( $path, 'valid', $media, $method ) );
		verify_case( "$label [RV] 失驗打滿桶後下一份合法通知仍到原成功出口", $success === $rv_after[0]
			&& $limit === count( FixtureState::$rate_calls ), [ $rv_after, count( FixtureState::$rate_calls ) ] );
		FixtureState::reset();
		for ( $rv_i = 0; $rv_i < $limit; ++$rv_i ) {
			invoke_entry( $definition, provider_request( $path, 'invalid', $media, $method ) );
		}
		$rv_over = invoke_entry( $definition, provider_request( $path, 'invalid', $media, $method ) );
		verify_case( "$label [RV] 失驗打滿桶後再一份失驗回 429", 429 === $rv_over[0]
			&& $limit + 1 === count( FixtureState::$rate_calls ), [ $rv_over, count( FixtureState::$rate_calls ) ] );

		foreach ( [ 'missing', 'authority', 'unavailable', 'business' ] as $scenario ) {
			FixtureState::reset();
			$result = invoke_entry( $definition, provider_request( $path, $scenario, $media, $method ) );
			$expected_status = match ( $path ) {
				'/ecpay/return' => 302,
				'/ecpay/ecpg/result' => 200,
				'/ecpay/logistics-notify' => in_array( $scenario, [ 'authority', 'business' ], true ) ? 503 : 400,
				'/ecpay/store-callback' => 400,
				default => 'business' === $scenario ? 404 : 400,
			};
			verify_case( "$label $scenario 離線情形保留原出口且沒有計次",
				$expected_status === $result[0]
				&& [] === FixtureState::$rate_calls
				&& 0 === FixtureState::$claims && 0 === FixtureState::$settlements, [ $result, FixtureState::$rate_calls ] );
		}

		if ( '/ecpay/logistics-notify' === $path ) {
			FixtureState::reset();
			$result = invoke_entry( $definition, provider_request( $path, 'zero-mac', $media, $method ) );
			verify_case( "$label 字串 0 是可明確認定的 MAC 不符，不視作缺值", 400 === $result[0]
				&& FixtureState::$rate_calls === $one, [ $result, FixtureState::$rate_calls ] );
		}

		if ( str_contains( $path, '/ecpg/' ) ) {
			foreach ( [ 'bad-block', 'bad-base64' ] as $scenario ) {
				FixtureState::reset();
				$result = invoke_entry( $definition, provider_request( $path, $scenario, $media, $method ) );
				verify_case( "$label $scenario 缺可驗證的密文格式，保留原出口且不算解密失敗",
					( '/ecpay/ecpg/return' === $path ? 400 : 200 ) === $result[0]
					&& [] === FixtureState::$rate_calls
					&& 0 === FixtureState::$reads && 0 === FixtureState::$settlements, [ $result, FixtureState::$rate_calls ] );
			}
		}

		if ( '/ecpay/store-callback' === $path ) {
			foreach ( [ 'wrong-cmv' => 400, 'wrong-owner' => 403, 'missing-session' => 400 ] as $scenario => $status ) {
				FixtureState::reset();
				$result = invoke_entry( $definition, provider_request( $path, $scenario, $media, $method ) );
				verify_case( "$label $scenario 選店權威判定及原出口", $status === $result[0]
					&& FixtureState::$rate_calls === ( 'missing-session' !== $scenario ? $one : [] )
					&& 0 === FixtureState::$claims, [ $result, FixtureState::$rate_calls ] );
			}
		}

		if ( 'POST' === $method ) {
			FixtureState::reset();
			$large = invoke_entry( $definition, provider_request( $path, 'oversize', $media, $method ), false );
			verify_case( "$label 過大請求仍在進 handler 前回 413", [ 413, 'permission', 'ys_ec_body_too_large' ] === $large
				&& [] === FixtureState::$rate_calls && 0 === FixtureState::$reads, [ $large, FixtureState::$rate_calls ] );
			FixtureState::reset();
			$wrong_type = invoke_entry( $definition, provider_request( $path, 'valid', 'text/plain', $method ), false );
			verify_case( "$label 不支援格式仍在進 handler 前回 415", [ 415, 'permission', 'ys_ec_unsupported_media_type' ] === $wrong_type
				&& [] === FixtureState::$rate_calls && 0 === FixtureState::$reads, [ $wrong_type, FixtureState::$rate_calls ] );
			FixtureState::reset();
			$rv_edge = invoke_entry( $definition, new WP_REST_Request( [], str_repeat( 'x', 65536 ), $media, $method ), false );
			verify_case( "$label [RV] 剛好等於上限的本文不回 413 且不計次", 413 !== $rv_edge[0] && [] === FixtureState::$rate_calls,
				[ $rv_edge, FixtureState::$rate_calls ] );
		}

		FixtureState::reset();
		FixtureState::$ip_allowed = false;
		$blocked_ip = invoke_entry( $definition, provider_request( $path, 'valid', $media, $method ), false );
		verify_case( "$label 來源 IP 檢查維持原設定且不計次",
			( in_array( $path, $ip_checked_paths, true ) ? [ 403, 'permission', 'ys_ec_ip_blocked' ] : [ 0, 'permission', '' ] ) === $blocked_ip
			&& [] === FixtureState::$rate_calls && 0 === FixtureState::$reads, [ $blocked_ip, FixtureState::$rate_calls ] );
	}
	foreach ( $customers as $path => [ $ctx, $limit, $media, $method ] ) {
		$label = "$mode $path";
		$registration = FixtureState::$routes[ $path ] ?? [];
		verify_case( "$label 顧客入口只登錄一次且維持方法", 1 === count( $registration )
			&& 'ys-ecommerce/v1' === $registration[0][0] && in_array( $method, (array) $registration[0][1]['methods'], true ) );
		if ( [] === $registration ) {
			continue;
		}
		$definition = $registration[0][1];
		$action = 'wh_in_' . $ctx;
		$one = [ [ $action, $limit, 60 ] ];
		FixtureState::reset();
		$available = invoke_entry( $definition, new WP_REST_Request( [], '', $media, $method ), false );
		verify_case( "$label 只在 permission 用原配額計一次", 0 === $available[0] && FixtureState::$rate_calls === $one,
			[ $available, FixtureState::$rate_calls ] );
		FixtureState::reset();
		FixtureState::$buckets[ $action ] = $limit;
		$blocked = invoke_entry( $definition, new WP_REST_Request( [], '', $media, $method ), false );
		verify_case( "$label 達額度後保留 429", 429 === $blocked[0] && FixtureState::$rate_calls === $one,
			[ $blocked, FixtureState::$rate_calls ] );
	}

	echo 'ECPay inbound wiring ' . $mode . ': ' . $GLOBALS['pass'] . ' PASS / ' . $GLOBALS['fail'] . ' FAIL' . PHP_EOL;
	exit( 0 === $GLOBALS['fail'] ? 0 : 1 );
}
