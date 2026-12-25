<?php
declare(strict_types=1);

/**
 * 開門市地圖時能不能帶訂單編號。
 *
 * 後台替訂單重選門市可以帶，而且要核對管理員權限、訂單存在、訂單的物流方式；其他情境帶了一律拒收。
 * 後台沒有帶的時候維持原本的做法（看操作者自己的購物車）；從按下去的訂單頁網址取得的編號只給選完回來的視窗核對，
 * 不讀訂單，也不當成帶了訂單編號。
 *
 * 真的：Plugin::ecpay_map_url()、EcpayStoreSelector::build_map_form_data()、CartScope、型錄，以及核心的
 * YSShippingRegistry::is_method_allowed_for_cart()。其餘是有限替身，不連線、不開資料庫。
 *
 * Run: YS_CORE_ROOT=<核心> php tests/regression/v102_admin_map_order_contract_behavior.php
 */

namespace YangSheep\Ecommerce\Models {
	final class YSProduct {
		/** @var array<int,object> */
		public static array $rows = [];
		public static function find( int $id ): ?object { return self::$rows[ $id ] ?? null; }
	}
	final class YSOrder {
		/** @var array<int,object> */
		public static array $rows = [];
		public static int $reads = 0;
		public static bool $throw = false;
		public static function find( int $id ): ?object {
			++self::$reads;
			if ( self::$throw ) {
				throw new \RuntimeException( 'read failed' );
			}
			return self::$rows[ $id ] ?? null;
		}
	}
}

namespace YangSheep\Ecommerce\Handlers {
	final class YSCartHandler {
		public static ?array $items = [];
		public static function get_instance(): self { return new self(); }
		public function try_get_items_raw(): ?array { return self::$items; }
	}
}

namespace YangSheep\Ecommerce\Gateways {
	final class YSGatewayRegistry {
		public static function get( string $id ): ?object { return 'ys_ec_cod' === $id ? (object) [ 'id' => $id ] : null; }
	}
}

namespace YangSheep\Ecommerce\Security {
	final class YSRateLimiter {
		public static function check( string $action, int $max = 30, int $window = 60 ): bool { return true; }
	}
}

namespace YangSheep\Ecommerce\Api\Storefront {
	final class YSRequestParser {
		public static function params( \WP_REST_Request $request ): array { return $request->get_json_params(); }
	}
	final class YSRestResponder {
		public static function error( string $code, string $message, int $status = 400 ): \WP_REST_Response {
			return new \WP_REST_Response( [ 'success' => false, 'code' => $code, 'message' => $message ], $status );
		}
		public static function success( string $code, string $message, array $data = [] ): \WP_REST_Response {
			return new \WP_REST_Response( [ 'success' => true, 'code' => $code, 'data' => $data ], 200 );
		}
	}
	final class YSRestAuth {}
}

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
		public static function is_operable( string $method ): bool { return true; }
		public static function has_operable_method(): bool { return true; }
		public static function has_operable_store_method( string $subtype = '' ): bool { return true; }
		public static function store_channel( string $subtype ): string { return ''; }
	}
	final class ProviderMaintenanceLock {
		public static function reader_lease(): object { return (object) [ 'token' => 'fixture' ]; }
		public static function reader_fence( string $token ): bool { return 'fixture' === $token; }
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );

	$GLOBALS['v102_filters']    = [];
	$GLOBALS['v102_transients'] = [];
	$GLOBALS['v102_admin']      = true;
	function add_filter( string $tag, callable $callback, int $priority = 10, int $args = 1 ): void { $GLOBALS['v102_filters'][ $tag ][] = $callback; }
	function remove_filter( string $tag, callable $callback, int $priority = 10 ): bool { unset( $GLOBALS['v102_filters'][ $tag ] ); return true; }
	function apply_filters( string $tag, $value, ...$args ) {
		foreach ( $GLOBALS['v102_filters'][ $tag ] ?? [] as $callback ) {
			$value = $callback( $value, ...$args );
		}
		return $value;
	}
	function do_action( string $tag, ...$args ): void {}
	function get_current_user_id(): int { return 7; }
	function is_user_logged_in(): bool { return true; }
	function current_user_can( string $cap ): bool { return 'manage_options' === $cap && $GLOBALS['v102_admin']; }
	function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
	function sanitize_key( mixed $value ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
	function absint( mixed $value ): int { return abs( (int) $value ); }
	function esc_url_raw( string $url ): string { return $url; }
	function wp_parse_url( string $url, int $component = -1 ): mixed { return parse_url( $url, $component ); }
	function wp_validate_redirect( string $url, string $default = '' ): string { return $url; }
	function home_url( string $path = '' ): string { return 'https://fixture.invalid' . $path; }
	function rest_url( string $path = '' ): string { return 'https://fixture.invalid/wp-json/' . $path; }
	function wp_is_mobile(): bool { return false; }
	function current_time( string $type ): mixed { return 'timestamp' === $type ? 1767225600 : '2026/12/13 12:00:00'; }
	function wp_generate_password( int $n = 12, bool $special = true, bool $extra = false ): string {
		static $counter = 0;
		return substr( hash( 'sha256', 'v102-' . ++$counter ), 0, $n );
	}
	function set_transient( string $key, mixed $value, int $ttl = 0 ): bool { $GLOBALS['v102_transients'][ $key ] = $value; return true; }
	function get_transient( string $key ): mixed { return $GLOBALS['v102_transients'][ $key ] ?? false; }
	function __( string $text, string $domain = '' ): string { return $text; }

	class WP_REST_Request {
		public function __construct( private array $params = [], private string $referer = '' ) {}
		public function get_header( string $key ): ?string { return 'referer' === $key ? $this->referer : null; }
		public function get_param( string $key ): mixed { return $this->params[ $key ] ?? null; }
		public function get_json_params(): array { return $this->params; }
	}
	class WP_REST_Response {
		public function __construct( public array $data, private int $status ) {}
		public function get_status(): int { return $this->status; }
	}

	$core_root = (string) ( getenv( 'YS_CORE_ROOT' ) ?: dirname( __DIR__, 3 ) . '/ys-cart' );
	require_once $core_root . '/src/Services/Shipping/YSShippingIdentifier.php';
	require_once $core_root . '/src/Shipping/YSShippingInterface.php';
	require_once $core_root . '/src/Shipping/YSShippingRegistry.php';
	$addon = dirname( __DIR__, 2 );
	spl_autoload_register( static function ( string $class ) use ( $addon ): void {
		$prefix = 'YangSheep\\YSCartEcpay\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = $addon . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	} );

	use YangSheep\Ecommerce\Handlers\YSCartHandler;
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Models\YSProduct;
	use YangSheep\YSCartEcpay\Plugin;

	$passed = 0;
	$failed = 0;
	$check  = static function ( string $label, bool $ok, mixed $detail = null ) use ( &$passed, &$failed ): void {
		$ok ? ++$passed : ++$failed;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || null === $detail ? '' : ' ' . json_encode( $detail, JSON_UNESCAPED_UNICODE ) ) . "\n";
	};
	const V102_METHOD = 'ys_ec_ecpay_ship_unimart_c2c';

	/** 送一次開地圖，回狀態、代碼、訊息、讀訂單次數與存下來的選店紀錄。 */
	$open = static function ( array $params, string $referer = '' ): array {
		$GLOBALS['v102_transients'] = [];
		YSOrder::$reads             = 0;
		$response = ( new Plugin() )->ecpay_map_url( new WP_REST_Request(
			$params + [ 'shipping_id' => V102_METHOD, 'payment_method' => 'ys_ec_cod' ],
			$referer
		) );
		$sessions = array_values( array_filter(
			$GLOBALS['v102_transients'],
			static fn( string $key ): bool => str_starts_with( $key, 'ys_ec_ecpay_map_' ),
			ARRAY_FILTER_USE_KEY
		) );
		return [ 'status' => $response->get_status(), 'code' => $response->data['code'] ?? null, 'message' => (string) ( $response->data['message'] ?? '' ),
			'reads' => YSOrder::$reads, 'sessions' => $sessions ];
	};
	$reset = static function (): void {
		$GLOBALS['v102_admin'] = true;
		YSOrder::$throw        = false;
		YSOrder::$rows         = [
			42 => (object) [ 'id' => 42, 'shipping_method_id' => V102_METHOD ],
			43 => (object) [ 'id' => 43, 'shipping_method_id' => 'ys_ec_ecpay_ship_family' ],
		];
		YSProduct::$rows       = [ 501 => (object) [ 'id' => 501, 'allowed_shipping_methods' => '["ys_ec_ecpay_ship_hilife"]' ] ];
		YSCartHandler::$items  = [];
	};
	$refused = static fn( array $got, int $status, string $code ): bool => $status === $got['status'] && $code === $got['code'] && [] === $got['sessions'];

	$reset();
	YSCartHandler::$items = [ [ 'product_id' => 501 ] ];
	$got = $open( [ 'context' => 'admin', 'order_id' => 42 ] );
	$check( 'an administrator opens the map for an order and the server remembers which order, whatever is in their own cart',
		200 === $got['status'] && 1 === count( $got['sessions'] ) && 42 === ( $got['sessions'][0]['order_id'] ?? null ) && 'admin' === ( $got['sessions'][0]['context'] ?? null ), $got );

	$reset();
	$got = $open( [ 'context' => 'admin' ] );
	$check( 'the admin page without an order number keeps opening the map as before, without reading any order',
		200 === $got['status'] && 1 === count( $got['sessions'] ) && 0 === ( $got['sessions'][0]['order_id'] ?? null ) && 0 === $got['reads'], $got );

	$reset();
	YSCartHandler::$items = [ [ 'product_id' => 501 ] ];
	$got = $open( [ 'context' => 'admin' ] );
	$check( 'the admin page without an order number still follows the cart rule as before', $refused( $got, 400, 'shipping_method_not_allowed' ), $got );

	$order_page = 'https://fixture.invalid/wp-admin/admin.php?page=ys-ec-orders&action=view&id=42';
	$known      = static fn( array $got ): array => [ $got['sessions'][0]['order_id'] ?? null, $got['sessions'][0]['page_order_id'] ?? null, $got['reads'] ];
	$reset();
	$got = $open( [ 'context' => 'admin' ], $order_page );
	$check( 'without an order number the order page it was opened from is kept only for the returning window; no order is read', [ 0, 42, 0 ] === $known( $got ), $got );
	$reset();
	$got = $open( [ 'context' => 'admin', 'order_id' => 42 ], str_replace( 'id=42', 'id=43', $order_page ) );
	$check( 'an order number in the request is the one that counts', [ 42, 0, 1 ] === $known( $got ), $got );
	foreach ( [ 'another admin page' => str_replace( 'ys-ec-orders', 'ys-ec-products', $order_page ), 'the list of orders' => str_replace( '&action=view&id=42', '', $order_page ), 'an array' => str_replace( 'id=42', 'id[]=42', $order_page ), 'not a number' => str_replace( 'id=42', 'id=abc', $order_page ) ] as $label => $referer ) {
		$reset();
		$got = $open( [ 'context' => 'admin' ], $referer );
		$check( "opened from {$label}: the order is not known", [ 0, 0, 0 ] === $known( $got ), $got );
	}
	$reset();
	$got = $open( [ 'context' => 'checkout' ], $order_page );
	$check( 'a map opened from checkout keeps no order number', 200 === $got['status'] && [ 0, 0, 0 ] === $known( $got ), $got );

	foreach ( [ 'checkout' => [ 'context' => 'checkout' ], 'frontend_change' => [ 'context' => 'frontend_change' ], 'no context' => [] ] as $label => $params ) {
		$reset();
		$got = $open( $params + [ 'order_id' => 42 ] );
		$check( "an order number is refused outside the admin page ({$label}), even for an administrator",
			$refused( $got, 400, 'order_id_not_supported' ) && 0 === $got['reads'], $got );
	}

	$messages = [];
	$reset();
	$GLOBALS['v102_admin'] = false;
	$got = $open( [ 'context' => 'admin', 'order_id' => 42 ] );
	$messages[] = $got['message'];
	$check( 'someone who is not an administrator cannot use an order number, and the order is not read', $refused( $got, 403, 'admin_order_forbidden' ) && 0 === $got['reads'], $got );

	$reset();
	$got = $open( [ 'context' => 'admin', 'order_id' => 99 ] );
	$messages[] = $got['message'];
	$check( 'an order that does not exist is refused', $refused( $got, 404, 'admin_order_not_found' ), $got );

	$reset();
	YSOrder::$throw = true;
	$got = $open( [ 'context' => 'admin', 'order_id' => 42 ] );
	$messages[] = $got['message'];
	$check( 'an order that cannot be read is refused', $refused( $got, 503, 'admin_order_unavailable' ), $got );

	$reset();
	$got = $open( [ 'context' => 'admin', 'order_id' => 43 ] );
	$messages[] = $got['message'];
	$check( 'a map for another shipping method than the order uses is refused', $refused( $got, 409, 'admin_order_method_mismatch' ), $got );

	$reset();
	$got = $open( [ 'context' => 'admin', 'order_id' => [ 42 ] ] );
	$check( 'a malformed order number is refused before anything is read', $refused( $got, 400, 'invalid_map_request' ) && 0 === $got['reads'], $got );

	$bad = array_filter( $messages, static fn( string $message ): bool => '' === $message || 1 === preg_match( '/不確定|無法確認|待確認|稍後|等候|聯絡|聯繫/u', $message ) );
	$check( 'the refusals for an order state the fact and the next step', [] === $bad, $messages );

	echo "RESULT {$passed} PASS / {$failed} FAIL\n";
	exit( $failed > 0 ? 1 : 0 );
}
