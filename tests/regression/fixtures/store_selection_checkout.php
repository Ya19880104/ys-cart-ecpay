<?php
declare(strict_types=1);

/**
 * 前台選店到下單的共用替身（v116、v117）。
 *
 * 真的：本外掛的 EcpayStoreSelector（開地圖、回呼、憑證）、EcpayShippingCatalog、Plugin 的四個物流 filter 處理式；核心的 YSRestAuth。
 * 替身：設定值、物流方式開關、設定維護鎖、WordPress 函式。不連線、不開資料庫。需要環境變數 YS_CORE_SOURCE_ROOT。
 */
namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		public static function logistics_credentials_for_method( string $method ): array {
			return [ 'merchant_id' => '2000132', 'hash_key' => '1234567890123456', 'hash_iv' => '6543210987654321', 'test_mode' => true ];
		}
		public static function logistics_endpoint( string $path = '', string $method = '' ): string { return 'https://fixture.invalid' . $path; }
		public static function shipping_method_option( string $method, string $suffix, $default = '' ) { return $default; }
		public static function get( string $key, $default = '' ) { return $default; }
	}
	final class ShippingMethodOperability {
		public static bool $any = true;
		public static function is_operable( string $method ): bool { return true; }
		public static function has_operable_method(): bool { return self::$any; }
		public static function has_operable_store_method( string $subtype = '' ): bool { return true; }
		public static function store_channel( string $subtype ): string { return ''; }
	}
	final class ProviderMaintenanceLock {
		public static function reader_lease(): object { return (object) [ 'token' => 'fixture' ]; }
		public static function reader_fence( string $token ): bool { return 'fixture' === $token; }
	}
}

namespace {
	use YangSheep\YSCartEcpay\Plugin;
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayStoreSelector;

	$core  = getenv( 'YS_CORE_SOURCE_ROOT' );
	$addon = dirname( __DIR__, 3 );
	if ( ! is_string( $core ) || ! is_file( $core . '/src/Api/Storefront/YSRestAuth.php' ) ) {
		fwrite( STDERR, "HARNESS YS_CORE_SOURCE_ROOT must name a Core source tree\n" );
		exit( 2 );
	}
	define( 'ABSPATH', __DIR__ );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'YS_CART_ECPAY_VERSION', 'fixture' );
	define( 'YS_CART_ECPAY_DIR', $addon . '/' );
	define( 'YS_CART_ECPAY_URL', 'https://fixture.invalid/plugins/ys-cart-ecpay/' );

	/** 回呼頁要開始輸出時丟出來：到這一刻憑證已經存好。 */
	final class StoreCallbackDone extends RuntimeException {}

	final class StoreSelectionCheckout {
		public const SHIPPING = 'ys_ec_ecpay_ship_unimart_c2c';
		private const TOKEN   = 'ys_ec_ecpay_sel_';

		public static int $user         = 0;
		public static array $transients = [];
		public static array $actions    = [];
		public static array $enqueued   = [];
		public static array $scripts    = [];
		public static array $localized  = [];
		private static int $passed      = 0;
		private static int $failed      = 0;

		public static function check( string $label, bool $ok, mixed $detail = null ): void {
			$ok ? ++self::$passed : ++self::$failed;
			echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || null === $detail ? '' : ' ' . json_encode( $detail, JSON_UNESCAPED_UNICODE ) ) . "\n";
		}

		public static function finish(): never {
			echo 'RESULT ' . self::$passed . ' PASS / ' . self::$failed . " FAIL\n";
			exit( self::$failed > 0 ? 1 : 0 );
		}

		/** 開地圖、收綠界回呼，回結帳要送出的資料。 */
		public static function select_store( string $payment, string $scope = 'default' ): array {
			$form = EcpayStoreSelector::build_map_form_data( self::SHIPPING, 'checkout', 0, $scope, '', $payment );
			if ( ! is_array( $form ) ) {
				fwrite( STDERR, "HARNESS the map form was refused\n" );
				exit( 2 );
			}
			$before = array_keys( self::$transients );
			$level  = ob_get_level();
			ob_start();
			try {
				EcpayStoreSelector::handle_store_callback( new WP_REST_Request( [
					'MerchantID' => $form['fields']['MerchantID'], 'MerchantTradeNo' => $form['fields']['MerchantTradeNo'],
					'LogisticsSubType' => $form['fields']['LogisticsSubType'], 'ExtraData' => $form['temp_id'],
					'CVSStoreID' => '991122', 'CVSStoreName' => '測試門市', 'CVSAddress' => '測試門市地址', 'CVSTelephone' => '', 'CVSOutSide' => '0',
				] ) );
			} catch ( StoreCallbackDone $done ) {
				unset( $done );
			}
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			foreach ( array_diff( array_keys( self::$transients ), $before ) as $key ) {
				if ( str_starts_with( $key, self::TOKEN ) ) {
					return [
						'shipping_method' => self::SHIPPING, 'cart_scope' => $scope, 'cvs_store_id' => '991122',
						'ecpay_store_token' => substr( $key, strlen( self::TOKEN ) ), 'collection' => $form['collection_mode'],
						'billing_name' => '王小明', 'billing_phone' => '0912345678', 'billing_country' => 'TW',
					];
				}
			}
			fwrite( STDERR, "HARNESS the store callback issued no selection\n" );
			exit( 2 );
		}

		/** 憑證還在（沒有被用掉）。 */
		public static function held( array $data ): bool {
			return false !== get_transient( self::TOKEN . $data['ecpay_store_token'] );
		}

		/** 送出結帳時的欄位檢查，回錯誤清單。 */
		public static function validate( array $data, string $payment, string $shipping = self::SHIPPING ): array {
			return Plugin::instance()->validate_store_selection( [], $data, $shipping, $payment );
		}

		/** 核心建單的兩步：先解析收件資料，寫入訂單後認領。 */
		public static function order( array $data, string $payment ): array {
			$plugin   = Plugin::instance();
			$context  = [ 'method_id' => self::SHIPPING, 'payment_method' => $payment, 'cart_scope' => $data['cart_scope'], 'zero_payment_order' => false ];
			$resolved = $plugin->resolve_fulfillment_selection( [ 'handled' => false ], $data, $context );
			if ( true !== $resolved['ok'] ) {
				return $resolved;
			}
			$digest = hash( 'sha256', json_encode( $resolved['selection'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			$claim  = $plugin->claim_fulfillment_selection( [ 'handled' => false ], $resolved['claim'], $data, $context + [ 'selection_digest' => $digest ] );
			return $claim + [ 'service' => $resolved['selection']['service'], 'store' => $resolved['selection']['destination']['store_id'] ];
		}
	}

	function get_current_user_id(): int { return StoreSelectionCheckout::$user; }
	function wp_generate_password( int $n = 12, bool $special = true, bool $extra = false ): string {
		static $counter = 0;
		return substr( hash( 'sha256', 'store-selection-' . ++$counter ), 0, $n );
	}
	function set_transient( string $key, mixed $value, int $ttl = 0 ): bool { StoreSelectionCheckout::$transients[ $key ] = $value; return true; }
	function get_transient( string $key ): mixed { return StoreSelectionCheckout::$transients[ $key ] ?? false; }
	function delete_transient( string $key ): bool {
		$had = array_key_exists( $key, StoreSelectionCheckout::$transients );
		unset( StoreSelectionCheckout::$transients[ $key ] );
		return $had;
	}
	function current_time( string $type, bool $gmt = false ): int|string { return 'timestamp' === $type ? 1766448000 : '2026-12-23 08:00:00'; }
	function sanitize_key( string $key ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ); }
	function sanitize_text_field( mixed $value ): string { return trim( (string) $value ); }
	function wp_unslash( mixed $value ): mixed { return $value; }
	function wp_is_mobile(): bool { return false; }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function rest_url( string $path = '' ): string { return 'https://fixture.invalid/wp-json/' . $path; }
	function home_url( string $path = '' ): string { return 'https://fixture.invalid' . $path; }
	function esc_url_raw( string $url ): string { return $url; }
	function esc_url( string $url ): string { return $url; }
	function wp_parse_url( string $url, int $component = -1 ): mixed { return parse_url( $url, $component ); }
	function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
	function get_option( string $key, mixed $default = false ): mixed { return $default; }
	function wp_next_scheduled( string $hook, array $args = [] ): int { return 1; }
	function wp_die( mixed $message = '', mixed $title = '', mixed $args = [] ): never { throw new RuntimeException( 'wp_die: ' . $message ); }
	function status_header( int $code ): void { throw new StoreCallbackDone(); }
	function add_action( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): bool { StoreSelectionCheckout::$actions[ $hook ][] = [ $priority, $callback ]; return true; }
	function add_filter( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): bool { return add_action( $hook, $callback, $priority, $args ); }
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		return 'ys_ec_ecpay_store_lookup' === $hook ? [ 'name' => '測試門市', 'address' => '測試門市地址', 'phone' => '' ] : $value;
	}
	function wp_script_is( string $handle, string $list = 'enqueued' ): bool { return in_array( $handle, StoreSelectionCheckout::$enqueued, true ); }
	function wp_enqueue_script( string $handle, string $src = '', array $deps = [], mixed $ver = false, mixed $args = [] ): void {
		StoreSelectionCheckout::$enqueued[]         = $handle;
		StoreSelectionCheckout::$scripts[ $handle ] = [ $src, $deps ];
	}
	function wp_localize_script( string $handle, string $name, array $data ): bool { StoreSelectionCheckout::$localized[ $handle ] = [ $name, $data ]; return true; }
	class WP_REST_Request {
		public function __construct( private array $params = [] ) {}
		public function get_param( string $key ): mixed { return $this->params[ $key ] ?? null; }
		public function get_params(): array { return $this->params; }
		public function get_body_params(): array { return $this->params; }
	}

	spl_autoload_register( static function ( string $class ) use ( $addon ): void {
		$prefix = 'YangSheep\\YSCartEcpay\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = $addon . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	} );
	require_once $core . '/tests/Support/src-autoload.php';
	require_once $core . '/src/Api/Storefront/YSRestAuth.php';
}
