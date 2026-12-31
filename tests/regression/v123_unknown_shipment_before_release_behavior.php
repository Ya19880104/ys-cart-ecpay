<?php
/**
 * 上一次建立綠界物流單沒有收到結果，按「重新建立物流單」（YS CART 3.0.5 以上是「重新取單」「重選超商」）時先向綠界查過再決定。
 *
 * 外掛接在 WordPress 的 rest_dispatch_request：YS CART 的權限檢查通過之後、端點執行之前。回 null 就交給 YS CART 照原本的放掉上一次；
 * 回錯誤狀態時訂單頁停下來顯示那一句，不會接著建立。綠界的回覆都是假的，攔在 wp_remote_post。
 * YS CART 的建單紀錄、記到訂單的那一步是替身；走真的 YS CART 的在 v098 最後一段。
 *
 * 官方文件（查詢物流訂單）寫明送出與回覆的欄位；查不到這張單時回什麼沒有寫，2026-12-26 在綠界測試環境查到的是 HTTP 500、內容「0|找不到訂單」、沒有檢查碼。
 *
 * 用法：php tests/regression/v123_unknown_shipment_before_release_behavior.php --core-root=YS CART 根目錄 [--old-core]
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce\Admin {
	class YSOrderAdmin { public static array $events = []; public static function log_order_event( int $id, string $action, array $data = [] ): void { self::$events[] = [ $id, $action, $data['message'] ?? '' ]; } }
}
namespace YangSheep\Ecommerce\Utils {
	class YSLogger { public static array $events = []; public static function __callStatic( $name, $args ) { self::$events[] = [ $name, $args ]; } }
}
namespace YangSheep\Ecommerce\Api\Admin { class YSOrdersAdminController { public function resolve_shipment_attempt( $request ) {} public function create_shipment( $request ) {} public function recreate_shipment( $request ) {} public function change_store( $request ) {} } }
namespace YangSheep\Ecommerce\Models {
	/** 訂單現在的付款方式與金額；和 YS CART 一樣，讀過的留在快取，忘掉以後才重讀。 */
	class YSOrder {
		public static ?object $row = null;
		private static array $cache = [];
		public static function find( int $id ): ?object { return self::$cache[ $id ] ??= null === self::$row ? null : clone self::$row; }
		public static function forget( int $id ): void { unset( self::$cache[ $id ] ); }
	}
}
namespace YangSheep\Ecommerce\Gateways { class YSGatewayRegistry { public static function resolve_order_gateway_id( object $order ): string { return '' !== $order->gateway_id ? $order->gateway_id : $order->payment_method; } } }
namespace YangSheep\Ecommerce\Services\Shipping {
	if ( in_array( '--old-core', $argv, true ) ) {
		/** 2.67～2.69：沒有「停住」的判斷，讀有效物流單的方法是私有的。 */
		class YSShippingDispatchAuthority {
			public const STATE_SUBMITTED = 'submitted';
			public const STATE_INDETERMINATE = 'indeterminate';
			public static ?object $attempt = null;
			public static ?int $active_label = 0;
			public static array $calls = [];
			public static function active_attempt( int $order_id, string $shipping_method = '' ): ?object { self::$calls[] = [ 'active_attempt', $order_id ]; return self::$attempt; }
			public static function mark_indeterminate( string $operation_key, string $note = '' ): bool { return true; }
			private static function newest_active_label_id( int $order_id ): ?int { return 0; }
		}
	} else {
		class YSShippingDispatchAuthority {
			public const STATE_RESERVED = 'reserved';
			public const STALLED_AFTER_SECONDS = 600;
			public const STATE_SUBMITTED = 'submitted';
			public const STATE_INDETERMINATE = 'indeterminate';
			public static ?object $attempt = null;
			public static ?int $active_label = 0;
			public static array $calls = [];
			public static function active_attempt( int $order_id, string $shipping_method = '' ): ?object { self::$calls[] = [ 'active_attempt', $order_id ]; return null === self::$attempt ? null : clone self::$attempt; }
			public static function attempt_stalled( object $attempt, ?string $now = null ): bool { return in_array( $attempt->state, [ self::STATE_RESERVED, self::STATE_SUBMITTED ], true ) && ( $attempt->minutes ?? 0 ) >= 10; }
			public static function newest_active_label_id( int $order_id ): ?int { return self::$active_label; }
			public static function mark_indeterminate( string $operation_key, string $note = '' ): bool { self::$calls[] = [ 'mark_indeterminate', $operation_key ]; self::$attempt->state = self::STATE_INDETERMINATE; return true; }
		}
	}
}
namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		public static array $credentials = [];
		public static function logistics_credentials_for_method( string $method ): array { return self::$credentials; }
		public static function has_logistics_credentials_for_method( string $method ): bool { return '' !== self::$credentials['merchant_id'] && '' !== self::$credentials['hash_key'] && '' !== self::$credentials['hash_iv']; }
		public static function logistics_endpoint( string $path, string $method = '' ): string { return 'https://logistics-stage.ecpay.com.tw' . $path . '#' . $method; }
	}
	final class ShippingMethodOperability { public static bool $on = true; public static function is_operable( string $method ): bool { return self::$on; } }
	final class ProviderMaintenanceLock {
		public static bool $lease = true;
		public static bool $fence = true;
		public static function reader_lease(): ?object { return self::$lease ? (object) [ 'token' => 'reader' ] : null; }
		public static function reader_fence( string $token ): bool { return self::$fence && 'reader' === $token; }
	}
}
namespace YangSheep\YSCartEcpay\Shipping\Ecpay {
	/** 向綠界再查一次、記到訂單；v098 用真的那一支。 */
	final class EcpayShippingRequester {
		public static array $calls = [];
		public static bool $works = true;
		public function __construct( private EcpayShipping $method ) {}
		public function resolve_created_operation( object $expected, string $provider_trade_no, string $note ): array {
			self::$calls[] = [ $this->method->get_id(), $expected->operation_key, \YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority::$attempt->state, $provider_trade_no, $note ];
			return self::$works ? [ 'success' => true, 'outcome' => 'pending_reconciliation', 'message' => '' ] : [ 'success' => false, 'outcome' => 'descriptor_not_committed', 'message' => '' ];
		}
	}
}
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$root = str_replace( '\\', '/', dirname( __DIR__, 2 ) );
	$core = '';
	foreach ( array_slice( $argv, 1 ) as $arg ) { if ( str_starts_with( $arg, '--core-root=' ) ) { $core = rtrim( str_replace( '\\', '/', substr( $arg, 12 ) ), '/' ); } }
	if ( ! is_file( $core . '/src/Api/Admin/YSAdminResponse.php' ) ) { fwrite( STDERR, "HARNESS_PREREQUISITE --core-root required\n" ); exit( 2 ); }
	spl_autoload_register( static function ( string $class ) use ( $root, $core ): void {
		foreach ( [ 'YangSheep\\YSCartEcpay\\' => $root, 'YangSheep\\Ecommerce\\' => $core ] as $prefix => $dir ) {
			if ( ! str_starts_with( $class, $prefix ) ) { continue; }
			$file = $dir . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) { require_once $file; }
			return;
		}
	} );
	class WP_Error { public function __construct( public string $code = '', public string $message = '' ) {} public function get_error_message() { return $this->message; } }
	class WP_REST_Request { public function __construct( public array $params ) {} public function get_param( $name ) { return $this->params[ $name ] ?? null; } }
	class WP_REST_Response { public function __construct( public $data = null, public int $status = 200, public array $headers = [] ) {} public function get_data() { return $this->data; } public function get_status() { return $this->status; } }
	function __( $text, $domain = '' ) { return $text; }
	function absint( $value ) { return abs( (int) $value ); }
	function current_time( $type ) { return $GLOBALS['site_time']; }
	function wp_timezone() { return new DateTimeZone( $GLOBALS['site_zone'] ); }
	function sanitize_text_field( $value ) { return trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( (string) $value ) ) ); }
	function wp_json_encode( $value ) { return json_encode( $value ); }
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function get_current_user_id() { return $GLOBALS['user_id']; }
	function wp_get_current_user() { return (object) [ 'ID' => $GLOBALS['user_id'], 'user_login' => 1 === $GLOBALS['user_id'] ? 'shop-admin' : 'shop-manager' ]; }
	function get_transient( $key ) { return $GLOBALS['transients'][ $key ][0] ?? false; }
	function set_transient( $key, $value, $ttl = 0 ) { $GLOBALS['transients'][ $key ] = [ $value, $ttl ]; return true; }
	function delete_transient( $key ) { unset( $GLOBALS['transients'][ $key ] ); return true; }
	function wp_remote_post( $url, $args ) { $GLOBALS['calls'][] = [ $url, $args ]; $reply = array_shift( $GLOBALS['responses'] ) ?? new WP_Error( 'no_stub', 'no stub' ); return $reply instanceof Closure ? $reply() : $reply; }
	function wp_remote_retrieve_body( $reply ) { return $reply['body'] ?? ''; }
	function wp_remote_retrieve_response_code( $reply ) { return $reply['response']['code'] ?? 0; }

	use YangSheep\Ecommerce\Admin\YSOrderAdmin as OrderLog;
	use YangSheep\Ecommerce\Api\Admin\YSOrdersAdminController as Controller;
	use YangSheep\Ecommerce\Models\YSOrder as Order;
	use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority as Authority;
	use YangSheep\Ecommerce\Utils\YSLogger as Log;
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingCatalog as Catalog;
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingRequester as Requester;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;
	use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock as Maintenance;
	use YangSheep\YSCartEcpay\Support\Settings;
	use YangSheep\YSCartEcpay\Support\ShippingMethodOperability as Operability;

	const GATE = 'YangSheep\\YSCartEcpay\\Shipping\\Ecpay\\EcpayUnknownShipment';
	const TRADE_NO = '20261229001';
	const KEY = 'operation-key-1';
	const FAMILY = 'ys_ec_ecpay_ship_family';
	const HASH_KEY = 'SyntheticKey1234';
	const HASH_IV = 'SyntheticIv56789';

	$pass = 0; $fail = 0;
	function check( string $name, bool $ok, string $detail = '' ): void { global $pass, $fail; echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : '  [' . $detail . ']' ) . "\n"; $ok ? ++$pass : ++$fail; }
	function show( $value ): string { return substr( (string) json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR ), 0, 600 ); }
	function resp( string $body, int $code = 200 ): array { return [ 'body' => $body, 'response' => [ 'code' => $code ] ]; }
	/** 官方文件「查詢物流訂單」的回覆欄位與範例值，檢查碼用官方算法簽。$raw 不簽名。 */
	function fields( array $override = [], string $method = FAMILY ): array {
		$spec = Catalog::get( $method );
		return array_replace( [
			'ActualWeight' => 'null', 'AllPayLogisticsID' => '900000003', 'BookingNote' => '', 'CollectionAllocateAmount' => '0', 'CollectionAllocateDate' => '',
			'CollectionAmount' => '0', 'CollectionChargeFee' => '0', 'CVSPaymentNo' => 'b2c' === $spec['channel'] || 'home' === $spec['channel'] ? '' : 'C9681067', 'CVSValidationNo' => 'UNIMARTC2C' === $spec['logistics_subtype'] ? '5217' : '',
			'GoodsAmount' => '500', 'GoodsName' => '測試商品', 'GoodsWeight' => 'null', 'HandlingCharge' => '52', 'LogisticsStatus' => '300', 'LogisticsType' => $spec['logistics_type'] . '_' . $spec['logistics_subtype'],
			'MerchantID' => '2000132', 'MerchantTradeNo' => TRADE_NO, 'ShipChargeDate' => '', 'ShipmentNo' => '', 'TradeDate' => '2026/12/29 10:01:02',
			'SenderName' => '王大明', 'SenderPhone' => '0222018909', 'SenderCellPhone' => '0987878787',
		], $override );
	}
	function signed( array $fields ): string { $fields['CheckMacValue'] = CheckMacValue::generate( $fields, HASH_KEY, HASH_IV, 'md5' ); return http_build_query( $fields, '', '&', PHP_QUERY_RFC3986 ); }
	function found( array $override = [], string $method = FAMILY ): array { return resp( signed( fields( $override, $method ) ) ); }
	function world( array $attempt = [] ): void {
		$GLOBALS['calls'] = []; $GLOBALS['responses'] = []; $GLOBALS['transients'] = []; $GLOBALS['user_id'] = 1; $GLOBALS['site_time'] = '2026-12-29 10:12:00'; $GLOBALS['site_zone'] = 'Asia/Taipei';
		OrderLog::$events = []; Log::$events = []; Authority::$calls = []; Authority::$active_label = 0; Requester::$calls = []; Requester::$works = true; order();
		Maintenance::$lease = true; Maintenance::$fence = true; Operability::$on = true;
		Settings::$credentials = [ 'merchant_id' => '2000132', 'hash_key' => HASH_KEY, 'hash_iv' => HASH_IV, 'test_mode' => true ];
		// 整數欄從資料庫讀出來是文字。
		Authority::$attempt = (object) array_replace( [ 'id' => '31', 'order_id' => '6', 'operation_key' => KEY, 'attempt' => '1', 'provider' => 'ecpay', 'shipping_method' => FAMILY, 'merchant_trade_no' => TRADE_NO, 'state' => 'indeterminate', 'note' => '', 'minutes' => 0, 'created_at' => '2026-12-29 10:01:00', 'updated_at' => '2026-12-29 10:01:30' ], $attempt );
	}
	function order( string $gateway = 'ys_ec_ecpay_credit', string $total = '500.00', string $title = '', array $paid_before = [] ): void { Order::forget( 6 ); Order::$row = (object) [ 'id' => '6', 'gateway_id' => $gateway, 'payment_method' => '' === $title ? $gateway : $title, 'total' => $total, 'payment_detail' => (string) json_encode( [ 'ys_payment_attempt' => [ 'gateway_id' => $gateway, 'started_at' => '2026-12-29 10:05:00' ] ] + ( [] === $paid_before ? [] : [ 'ys_payment_attempt_history' => array_map( static fn( $at, $was ) => [ 'attempt' => [ 'gateway_id' => $was ], 'fields' => [], 'retired_at' => $at ], array_keys( $paid_before ), $paid_before ) ] ) ) ]; }
	/** 按一次：回外掛給的回應；null 是交給 YS CART 照原本的放掉。 */
	function press( array $params = [], ?array $handler = null, $previous = null ) {
		if ( ! class_exists( GATE ) ) { return 'missing'; }
		return ( GATE )::check_before_release( $previous, new WP_REST_Request( array_replace( [ 'id' => 6, 'resolution' => 'not_created', 'note' => '' ], $params ) ), '/ys-ecommerce/v1/admin/orders/(?P<id>\d+)/shipment/resolve', $handler ?? [ 'callback' => [ new Controller(), 'resolve_shipment_attempt' ] ] );
	}
	/** 按 3.0.5 以上的「重新取單」或「重選超商」：頁面帶著原物流單資料，YS CART 收到就放掉上一次、接著建新的。 */
	function rebuild( string $button, array $params = [ 'rebuild_binding' => [ 'provider' => 'ecpay' ] ], $previous = null ) {
		return press( [ 'resolution' => null ] + $params, [ 'callback' => [ new Controller(), '重選超商' === $button ? 'change_store' : 'recreate_shipment' ] ], $previous );
	}
	function message( $response ): string { return $GLOBALS['sentences'][] = $response instanceof WP_REST_Response ? (string) ( $response->get_data()['message'] ?? '' ) : ''; }
	/** 訂單頁看 HTTP 狀態與 ok 決定停不停。 */
	function stopped( $response ): bool { return $response instanceof WP_REST_Response && 409 === $response->get_status() && false === ( $response->get_data()['ok'] ?? null ) && '' !== message( $response ); }
	/** 句子裡缺了哪些字。 */
	function lacks( string $text, array $parts ): array { return array_values( array_filter( $parts, static fn( $part ) => ! str_contains( $text, $part ) ) ); }
	const AGAIN = '10 分鐘內再按一次「重新建立物流單」';

	if ( in_array( '--old-core', $argv, true ) ) {
		foreach ( [ 'indeterminate', 'submitted' ] as $state ) {
			world( [ 'state' => $state ] );
			check( "舊版 YS CART（{$state}）：沒有要用的方法，不查綠界，交給 YS CART", null === press() && [] === $GLOBALS['calls'] );
		}
		printf( "%d passed, %d failed\n", $pass, $fail );
		exit( $fail > 0 ? 1 : 0 );
	}

	// ── 1. 綠界其實已經建好了 ──
	world(); $GLOBALS['responses'] = [ found() ];
	$response = press();
	check( '1a 查到上次那一張：記到訂單、停下來不重新建立', stopped( $response ) && 1 === count( Requester::$calls ) && [ FAMILY, KEY, 'indeterminate', '900000003' ] === array_slice( Requester::$calls[0], 0, 4 ), show( [ $response, Requester::$calls ] ) );
	check( '1b 店家看到物流編號與下一步', '綠界已經有這張訂單的物流單（900000003），已記到訂單，沒有重新建立。請重新整理訂單頁。' === message( $response ), message( $response ) );
	check( '1c 訂單紀錄寫一筆，帶編號與按的人；建單紀錄寫同一句', 1 === count( OrderLog::$events ) && [ 6, 'resolve_shipment_attempt' ] === array_slice( OrderLog::$events[0], 0, 2 ) && [] === lacks( OrderLog::$events[0][2], [ '900000003', 'shop-admin' ] ) && OrderLog::$events[0][2] === Requester::$calls[0][4], show( OrderLog::$events ) );
	[ $url, $args ] = $GLOBALS['calls'][0] ?? [ '', [ 'body' => [] ] ]; $sent = $args['body'];
	check( '1d 只查一次，照官方文件的網址與欄位：用上次送出的編號，不帶物流編號，檢查碼對', 1 === count( $GLOBALS['calls'] ) && 'https://logistics-stage.ecpay.com.tw/Helper/QueryLogisticsTradeInfo/V5#' . FAMILY === $url
		&& [ 'MerchantID', 'MerchantTradeNo', 'TimeStamp', 'PlatformID', 'CheckMacValue' ] === array_keys( $sent ) && '2000132' === $sent['MerchantID'] && TRADE_NO === $sent['MerchantTradeNo'] && abs( time() - (int) $sent['TimeStamp'] ) < 30 && CheckMacValue::verify( $sent, HASH_KEY, HASH_IV, 'md5' ), show( [ $url, $sent ] ) );
	check( '1d 最多等 15 秒：記到訂單時還要再查一次（30 秒），合計不超過一般主機 60 秒的上限', 15 === ( $args['timeout'] ?? 0 ), show( $args['timeout'] ?? 0 ) );
	world( [ 'state' => 'submitted', 'minutes' => 11 ] ); $GLOBALS['responses'] = [ found() ];
	check( '1e 停在「已送出」超過 10 分鐘的：先改成結果不明，再記到訂單', stopped( press() ) && [ 'mark_indeterminate', KEY ] === ( Authority::$calls[2] ?? null ) && 'indeterminate' === ( Requester::$calls[0][2] ?? '' ), show( Authority::$calls ) );
	foreach ( Catalog::ids() as $method ) {
		world( [ 'shipping_method' => $method ] ); $GLOBALS['responses'] = [ found( [], $method ) ];
		check( "1f {$method} 一樣", stopped( press() ) && [ $method, '900000003' ] === [ Requester::$calls[0][0] ?? '', Requester::$calls[0][3] ?? '' ] && str_ends_with( $GLOBALS['calls'][0][0], '#' . $method ), show( Requester::$calls ) );
	}
	foreach ( [ '已經在配送' => [ 'LogisticsStatus' => '3001' ], '名稱有加號' => [ 'GoodsName' => 'A+B' ] ] as $name => $override ) {
		world(); $GLOBALS['responses'] = [ found( $override ) ];
		check( "1g {$name}：一樣記到訂單", stopped( press() ) && 1 === count( Requester::$calls ) );
	}
	world( [ 'created_at' => '2026-12-29 10:11:30' ] ); $GLOBALS['responses'] = [ found( [ 'TradeDate' => '2026/12/29 10:11:31' ] ) ];
	check( '1h 送出未滿 10 分鐘就查到：直接記到訂單', stopped( press() ) && 1 === count( Requester::$calls ) );
	foreach ( [ '綠界回台灣時間' => '2026/12/29 23:01:02', '綠界回送出時寫的時間' => '2026/12/29 10:01:02' ] as $name => $date ) {
		world(); $GLOBALS['site_zone'] = 'America/New_York'; $GLOBALS['responses'] = [ found( [ 'TradeDate' => $date ] ) ];
		check( "1i 網站時區不是台灣、{$name}：認得是上次那一張", stopped( press() ) && 1 === count( Requester::$calls ) );
	}

	// ── 2. 查到了，但記不到訂單 ──
	world(); Requester::$works = false; $GLOBALS['responses'] = array_fill( 0, 3, found() );
	$response = press(); $text = message( $response );
	check( '2a 沒記成：停下來，寫出編號、沒有記到訂單、下一步', stopped( $response ) && '綠界已經有這張訂單的物流單（900000003），但這次沒有記到訂單，也沒有重新建立。請到綠界後台核對這一張，用這一張出貨。過幾分鐘再按一次「重新建立物流單」，會再記一次；還是沒有記到的話，請更新 YS CART。' === $text && [] === OrderLog::$events, $text );
	check( '2b 再按就再記一次；一直記不成也不放掉，不會多建一張', stopped( press() ) && stopped( press() ) && 3 === count( Requester::$calls ) && [] === $GLOBALS['transients'] );
	world(); Requester::$works = false; $GLOBALS['responses'] = array_fill( 0, 2, found() ); press(); Requester::$works = true;
	check( '2c 再按一次時記成了：不放掉', stopped( press() ) && 1 === count( OrderLog::$events ) );
	world(); Operability::$on = false; $GLOBALS['responses'] = array_fill( 0, 2, found() );
	$text = message( press() );
	check( '2d 物流方式關著：照樣查得到，寫出沒有啟用', [] === lacks( $text, [ '900000003', '沒有啟用', '沒有記到訂單', '沒有重新建立', '綠界後台' ] ) && [] === Requester::$calls && [] === array_filter( Authority::$calls, static fn( $call ) => 'active_attempt' !== $call[0] ), $text );
	check( '2e 物流方式關著：再按也不放掉', stopped( press() ) && [] === $GLOBALS['transients'] );
	Operability::$on = true; $GLOBALS['responses'] = [ found() ];
	check( '2i 啟用以後再按：記到訂單', stopped( press() ) && 1 === count( OrderLog::$events ) );
	foreach ( [ 'ys_ec_ecpay_ship_family_c2c' => 'CVSPaymentNo', 'ys_ec_ecpay_ship_hilife_c2c' => 'CVSPaymentNo', 'ys_ec_ecpay_ship_unimart_c2c' => 'CVSValidationNo' ] as $method => $field ) {
		foreach ( [ '空白' => '', '寫著 null' => 'null' ] as $name => $value ) {
			world( [ 'shipping_method' => $method ] ); $GLOBALS['responses'] = array_fill( 0, 2, found( [ $field => $value ], $method ) );
			$text = message( press() );
			check( "2f {$method} 的 {$field} {$name}：不記，寫出綠界沒有附上寄件編號", [] === lacks( $text, [ '900000003', '沒有附上寄件編號', '沒有記到訂單', AGAIN ] ) && [] === Requester::$calls, $text );
			check( "2g {$method} 的 {$field} {$name}：再按一次才放掉", null === press() );
		}
	}
	world( [ 'shipping_method' => 'ys_ec_ecpay_ship_family_c2c', 'created_at' => '2026-12-29 10:04:00' ] ); $GLOBALS['responses'] = [ found( [ 'CVSPaymentNo' => '', 'TradeDate' => '2026/12/29 10:04:01' ], 'ys_ec_ecpay_ship_family_c2c' ) ];
	check( '2h 送出不到 10 分鐘、寄件編號還沒有出來：先等，還不算按過一次', '綠界已經有這張訂單的物流單（900000003），還沒有附上寄件編號。上一次送出還不到 10 分鐘，沒有重新建立。請在 10:14 之後再按一次「重新建立物流單」。' === message( $response = press() ) && [] === $GLOBALS['transients'], message( $response ) );

	// ── 3. 查到的和上次要建的對不上 ──
	foreach ( [
		'別種物流方式' => [ 'LogisticsType' => 'HOME_TCAT' ], '成立時間早很多' => [ 'TradeDate' => '2026/12/28 09:00:00' ], '成立時間晚 10 分鐘' => [ 'TradeDate' => '2026/12/29 10:11:00' ],
		'沒有成立時間' => [ 'TradeDate' => '' ], '成立時間讀不懂' => [ 'TradeDate' => '2026-12-29T10:01:02' ],
	] as $name => $override ) {
		world(); $GLOBALS['responses'] = array_fill( 0, 3, found( $override ) );
		$response = press(); $text = message( $response );
		check( "3a {$name}：先停下來，寫出那一張", stopped( $response ) && [] === lacks( $text, [ TRADE_NO, '900000003', '物流方式或成立時間和上次要建的不同', '沒有重新建立', '綠界後台', AGAIN . '，會另外建一張新的' ] ) && [] === Requester::$calls, $text );
		check( "3b {$name}：再按一次才放掉，放過之後重新算", null === press() && stopped( press() ) && [] === Requester::$calls );
	}
	world(); $GLOBALS['responses'] = [ found( [ 'TradeDate' => '2026/12/29 10:10:59' ] ) ];
	check( '3c 成立時間差不到 10 分鐘：是上次那一張', stopped( press() ) && 1 === count( Requester::$calls ) );
	world( [ 'created_at' => '2026-12-29 10:04:00' ] ); $GLOBALS['responses'] = [ found( [ 'LogisticsType' => 'HOME_TCAT' ] ) ];
	check( '3d 送出不到 10 分鐘、查到的是別張：編號已經有別張物流單，不用等', str_contains( message( press() ), '900000003' ) && 1 === count( $GLOBALS['transients'] ) );

	// 貨到付款：綠界那一張代收的金額要和訂單現在要收的一樣，不然記進去、照著出貨，顧客會付錯錢。官方文件：代收金額 0＝不代收。
	$other = static fn( string $collect ): string => '綠界已經有這張訂單的物流單（900000003），但這一張代收 ' . $collect . ' 元，訂單現在要收 500 元，沒有記到訂單，也沒有重新建立。請先到綠界後台作廢這一張；10 分鐘內再按一次「重新建立物流單」，會另外建一張新的。';
	foreach ( [ '777', '499', '0' ] as $collect ) {
		world(); order( 'ys_ec_cod' ); $GLOBALS['responses'] = array_fill( 0, 3, found( [ 'CollectionAmount' => $collect ] ) );
		$response = press();
		check( "3e 貨到付款 500 元、綠界那一張代收 {$collect} 元：不記，寫出兩個金額", stopped( $response ) && $other( $collect ) === message( $response ) && [] === Requester::$calls && [] === OrderLog::$events, message( $response ) );
		check( "3f 綠界那一張代收 {$collect} 元：再按一次才放掉，放過之後重新算", null === press() && stopped( press() ) && [] === Requester::$calls );
	}
	world(); order( 'ys_ec_cod', '500.00', '貨到付款' ); $GLOBALS['responses'] = [ found( [ 'CollectionAmount' => '777' ] ) ];
	check( '3g 付款方式那一欄寫的是名稱：一樣認得是貨到付款', $other( '777' ) === message( press() ) );
	foreach ( [ '一樣' => [ '500', '500.00' ], '訂單有小數、送出時無條件捨去' => [ '499', '499.60' ], '訂單有小數、送出時無條件進位' => [ '500', '499.10' ], '綠界沒有附上代收金額' => [ '', '500.00' ], '代收金額寫著 null' => [ 'null', '500.00' ] ] as $name => [ $collect, $total ] ) {
		world(); order( 'ys_ec_cod', $total ); $GLOBALS['responses'] = [ found( [ 'CollectionAmount' => $collect ] ) ];
		check( "3h 貨到付款、{$name}：記到訂單", stopped( press() ) && 1 === count( Requester::$calls ) );
	}
	foreach ( [ '0' => '0', '0.4' => '0', '-5.00' => '-5' ] as $total => $now ) {
		world(); order( 'ys_ec_cod', (string) $total ); $GLOBALS['responses'] = [ found( [ 'CollectionAmount' => '500' ] ) ]; $text = message( press() );
		check( "3i 貨到付款的訂單變成 {$total} 元：寫明代收至少要 1 元、不能建立，不寫會另外建一張", '綠界已經有這張訂單的物流單（900000003），但這一張代收 500 元，訂單現在要收 ' . ( '0.4' === (string) $total ? '0.4' : $now ) . ' 元，沒有記到訂單，也沒有重新建立。請先到綠界後台作廢這一張。代收至少要 1 元，訂單現在的金額不能建立新的物流單。' === $text && [] === Requester::$calls, $text );
	}

	// 訂單已經不是貨到付款（例如改成刷卡付清），綠界那一張還要代收：記進去、照著出貨，顧客取貨時會再付一次。
	$not_cod = '綠界已經有這張訂單的物流單（900000003），但綠界寫這一張代收 500 元，訂單現在不是貨到付款，沒有記到訂單，也沒有重新建立。請先到綠界後台作廢這一張；10 分鐘內再按一次「重新建立物流單」，會另外建一張新的。';
	foreach ( Catalog::ids() as $method ) {
		$always = Catalog::get( $method )['requires_collection_amount']; // 7-ELEVEN 不代收也要送代收金額。
		foreach ( [
			'送出時還是貨到付款' => [ '2026-12-29 10:05:00' => 'ys_ec_cod' ], '送出時還是貨到付款、後來換過兩次' => [ '2026-12-29 10:03:00' => 'ys_ec_cod', '2026-12-29 10:05:00' => 'ys_ec_ecpay_atm' ],
			'送出前就不是貨到付款' => [ '2026-12-29 10:00:00' => 'ys_ec_cod' ], '從來不是貨到付款' => [ '2026-12-29 10:05:00' => 'ys_ec_ecpay_atm' ], '沒有換過付款方式' => [],
		] as $name => $before ) {
			$stops = ! $always || str_starts_with( $name, '送出時還是貨到付款' );
			world( [ 'shipping_method' => $method ] ); order( 'ys_ec_ecpay_credit', '500.00', '', $before ); $GLOBALS['responses'] = array_fill( 0, 2, found( [ 'CollectionAmount' => '500' ], $method ) );
			$text = message( press() );
			check( "3m {$method}、不是貨到付款、綠界寫代收 500 元、{$name}：" . ( $stops ? '不記，再按一次才放掉' : '記到訂單' ), $stops ? $not_cod === $text && [] === Requester::$calls && null === press() : 1 === count( Requester::$calls ), $text );
		}
		world( [ 'shipping_method' => $method ] ); order( 'ys_ec_ecpay_credit', '500.00', '', [ '2026-12-29 10:05:00' => 'ys_ec_cod' ] ); $GLOBALS['responses'] = [ found( [], $method ) ];
		check( "3n {$method}、不是貨到付款、綠界寫代收 0 元：記到訂單", stopped( press() ) && 1 === count( Requester::$calls ) );
	}
	world( [ 'shipping_method' => 'ys_ec_ecpay_ship_unimart_c2c' ] ); foreach ( [ null, '', '[]', '{', '{"ys_payment_attempt_history":[1,{"attempt":2},{"attempt":{"gateway_id":"ys_ec_cod"}}]}' ] as $broken ) {
		order(); Order::$row->payment_detail = $broken; Requester::$calls = []; $GLOBALS['responses'] = [ found( [ 'CollectionAmount' => '500' ], 'ys_ec_ecpay_ship_unimart_c2c' ) ];
		check( '3p 7-ELEVEN、付款歷程讀不懂：' . var_export( $broken, true ) . '：記到訂單', stopped( press() ) && 1 === count( Requester::$calls ) );
	}
	world(); order( '', '0.00' ); $GLOBALS['responses'] = [ found( [ 'CollectionAmount' => '500' ] ) ];
	check( '3o 0 元、沒有付款方式的訂單，綠界寫代收 500 元：不記', $not_cod === message( press() ) && [] === Requester::$calls );
	world(); order( 'ys_ec_cod' ); Order::find( 6 ); $GLOBALS['responses'] = [ static function (): array { Order::$row->total = '611.00'; return found( [ 'CollectionAmount' => '500' ] ); } ];
	check( '3j 查詢途中訂單金額變了：照查完當下的金額比', str_contains( message( press() ), '這一張代收 500 元，訂單現在要收 611 元' ) && [] === Requester::$calls );
	Order::$row->total = '700.00';
	check( '3k 比過之後不留快取，YS CART 接著讀到的是最新的訂單', '700.00' === Order::find( 6 )->total );
	world(); Order::$row = null; $GLOBALS['responses'] = [ found( [ 'CollectionAmount' => '500' ] ) ];
	check( '3l 讀不到訂單：不比，照查到的記', stopped( press() ) && 1 === count( Requester::$calls ) );

	// ── 4. 綠界有回覆，沒有可以用的物流單：寫出綠界回了什麼，10 分鐘內再按一次才放 ──
	$other_key = fields(); $other_key['CheckMacValue'] = str_repeat( 'A', 32 );
	$unclear = [
		'0|訊息' => [ resp( '0|查無此物流訂單' ), '綠界回覆「查無此物流訂單」' ],
		'錯誤代碼|訊息' => [ resp( '10500042|物流訂單不存在' ), '綠界回覆「物流訂單不存在」' ],
		'帶代碼與訊息的欄位' => [ resp( 'RtnCode=0&RtnMsg=' . rawurlencode( 'TimeStamp Error' ) ), '綠界回覆「TimeStamp Error」' ],
		'純文字' => [ resp( '查無資料' ), '綠界回覆「查無資料」' ],
		'網頁' => [ resp( "<html><head><title>系統維護中</title></head>\n<body><p>請見公告</p></body></html>" ), '系統維護中' ],
		'JSON' => [ resp( '{"RtnMsg":"busy"}' ), 'busy' ],
		'內容是空的' => [ resp( '' ), '綠界的回覆沒有可以讀的內容' ],
		'只有標籤的網頁' => [ resp( '<html></html>' ), '綠界的回覆沒有可以讀的內容' ],
		'HTTP 500 帶訊息' => [ resp( '0|CheckMacValue Error', 500 ), '綠界回覆「CheckMacValue Error」' ],
		'句子不完全一樣' => [ resp( '0|找不到訂單資料', 500 ), '綠界回覆「找不到訂單資料」' ], '代碼不一樣' => [ resp( '1|找不到訂單', 500 ), '綠界回覆「找不到訂單」' ], '沒有代碼' => [ resp( '找不到訂單' ), '綠界回覆「找不到訂單」' ],
		'同一句後面有換行' => [ resp( "0|找不到訂單\r\n", 500 ), '綠界回覆「找不到訂單」' ], '同一句前面有空白' => [ resp( ' 0|找不到訂單', 500 ), '綠界回覆「找不到訂單」' ],
		'綠界說少了欄位' => [ resp( '0|AllPayLogisticsID is null.' ), '綠界回覆「AllPayLogisticsID is null.」' ], 'HTTP 503 空白' => [ resp( '', 503 ), '綠界回覆 HTTP 503' ],
		'網頁裡有同一句' => [ resp( '<html><body>0|找不到訂單</body></html>', 500 ), '綠界回覆 HTTP 500' ],
		'HTTP 500' => [ resp( 'error', 500 ), '綠界回覆 HTTP 500' ], 'HTTP 404' => [ resp( '<html>404</html>', 404 ), '綠界回覆 HTTP 404' ],
		'檢查碼不對' => [ resp( http_build_query( $other_key, '', '&', PHP_QUERY_RFC3986 ) ), '綠界的回覆沒有通過檢查碼（CheckMacValue）核對' ],
		'沒有檢查碼' => [ resp( http_build_query( fields(), '', '&', PHP_QUERY_RFC3986 ) ), '綠界的回覆沒有通過檢查碼（CheckMacValue）核對' ],
		'物流編號是空的' => [ found( [ 'AllPayLogisticsID' => '' ] ), '綠界的回覆沒有物流編號' ], '物流編號寫著 null' => [ found( [ 'AllPayLogisticsID' => 'null' ] ), '綠界的回覆沒有物流編號' ],
		'有檢查碼、只有訊息' => [ resp( signed( [ 'MerchantID' => '2000132', 'RtnCode' => '0', 'RtnMsg' => '查無此物流訂單' ] ) ), '綠界回覆「查無此物流訂單」' ],
		'有檢查碼、每一欄都是空的' => [ found( array_fill_keys( [ 'AllPayLogisticsID', 'MerchantTradeNo', 'LogisticsType', 'LogisticsStatus', 'TradeDate' ], '' ) ), '綠界的回覆沒有物流編號' ],
		'回的是別的訂單編號' => [ found( [ 'MerchantTradeNo' => TRADE_NO . 'S1' ] ), '綠界回覆的是別張訂單' ], '回的是別的商店' => [ found( [ 'MerchantID' => '3002607' ] ), '綠界回覆的是別張訂單' ],
	];
	foreach ( $unclear as $name => [ $reply, $said ] ) {
		world(); $GLOBALS['responses'] = [ $reply, $reply, $reply ];
		$response = press(); $text = message( $response );
		check( "4a {$name}：第一次停下來，寫出綠界回了什麼與下一步", stopped( $response ) && [] === lacks( $text, [ $said, '沒有重新建立', '綠界後台', TRADE_NO, AGAIN ] ) && [] === Requester::$calls, $text );
		check( "4b {$name}：只記 10 分鐘", [ 600 ] === array_column( array_values( $GLOBALS['transients'] ), 1 ) );
		check( "4c {$name}：再按一次就放掉", null === press() && [] === Requester::$calls );
		check( "4d {$name}：放過一次之後重新算", stopped( press() ) );
		check( "4e {$name}：句子與記錄裡沒有寄件人資料", [] !== Log::$events && 0 === preg_match( '/王大明|0222018909|0987878787/u', $text . json_encode( Log::$events, JSON_UNESCAPED_UNICODE ) ) );
	}
	world(); $GLOBALS['responses'] = [ $unclear['0|訊息'][0] ];
	check( '4f 整句', '綠界回覆「查無此物流訂單」，沒有重新建立。請到綠界後台找訂單編號 ' . TRADE_NO . '；有物流單就用那一張出貨，沒有的話，10 分鐘內再按一次「重新建立物流單」。' === message( $response = press() ), message( $response ) );
	world(); $GLOBALS['responses'] = [ resp( str_repeat( '系統忙碌', 200 ) ) ];
	check( '4g 綠界回很長：只留前 100 個字', str_contains( $text = message( press() ), str_repeat( '系統忙碌', 25 ) . '」' ) && mb_strlen( $text ) < 220, $text );
	world(); Settings::$credentials['hash_iv'] = '';
	$text = message( $response = press() );
	check( '4h 沒有可以用的金鑰：不送出查詢，停下來請先填好', stopped( $response ) && [] === $GLOBALS['calls'] && '綠界設定裡沒有這個物流方式可以用的商店代號與金鑰，沒有重新建立。請先到綠界設定頁填好，再按一次「重新建立物流單」。' === $text, $text );
	check( '4i 沒有可以用的金鑰：再按也不放掉', stopped( press() ) && [] === $GLOBALS['transients'] );
	Settings::$credentials['hash_iv'] = HASH_IV; $GLOBALS['responses'] = [ found() ];
	check( '4m 填好以後再按：查到上次那一張，記到訂單', stopped( press() ) && 1 === count( Requester::$calls ) );

	// 送出還不到 10 分鐘，查不到不代表沒有建。
	foreach ( [ '9 分 59 秒' => [ '2026-12-29 10:02:01', '10:13' ], '3 分鐘' => [ '2026-12-29 10:09:00', '10:19' ], '1 秒' => [ '2026-12-29 10:11:59', '10:22' ] ] as $name => [ $at, $ready ] ) {
		world( [ 'created_at' => $at ] ); $GLOBALS['responses'] = array_fill( 0, 3, $unclear['0|訊息'][0] );
		$response = press();
		check( "4j 送出 {$name}：先不放掉，寫出綠界回了什麼、幾點之後再按，還不算按過一次", stopped( $response ) && "綠界回覆「查無此物流訂單」。上一次送出還不到 10 分鐘，沒有重新建立。請在 {$ready} 之後再按一次「重新建立物流單」。" === message( $response ) && [] === $GLOBALS['transients'], message( $response ) );
		$GLOBALS['site_time'] = '2026-12-29 ' . $ready . ':00';
		check( "4k 送出 {$name}：到了寫出來的時間，照一般的寫出綠界回了什麼，再按一次才放", str_contains( message( press() ), '查無此物流訂單' ) && null === press() );
	}
	foreach ( [ '滿 10 分鐘' => '2026-12-29 10:02:00', '沒有時間' => '', '時間讀不懂' => '0000-00-00 00:00:00', '時區改過' => '2026-12-29 18:05:00' ] as $name => $at ) {
		world( [ 'created_at' => $at ] ); $GLOBALS['responses'] = [ $unclear['0|訊息'][0] ];
		check( "4l {$name}：不用等", str_contains( message( press() ), '查無此物流訂單' ) );
	}

	// 綠界說找不到上次的訂單編號：上次沒有建，照 YS CART 原本的放掉、重新建立，不用按第二次。
	$none = resp( '0|找不到訂單', 500 );
	foreach ( [ 'HTTP 500（測試環境的回覆）' => $none, 'HTTP 200' => resp( '0|找不到訂單' ), 'HTTP 404' => resp( '0|找不到訂單', 404 ) ] as $name => $reply ) {
		world(); $GLOBALS['responses'] = [ $reply ];
		check( "4n 綠界說找不到、{$name}：按一次就交給 YS CART 重新建立", null === press() && 1 === count( $GLOBALS['calls'] ) && [] === Requester::$calls && [] === $GLOBALS['transients'] && str_contains( (string) json_encode( Log::$events, JSON_UNESCAPED_UNICODE ), '找不到訂單' ) );
	}
	world( [ 'created_at' => '2026-12-29 10:04:00' ] ); $GLOBALS['responses'] = [ $none, $none ];
	check( '4o 綠界說找不到、送出還不到 10 分鐘：先不放掉，寫出幾點之後再按', '綠界找不到這張訂單的物流單。上一次送出還不到 10 分鐘，沒有重新建立。請在 10:14 之後再按一次「重新建立物流單」。' === message( $response = press() ) && [] === $GLOBALS['transients'], message( $response ) );
	$GLOBALS['site_time'] = '2026-12-29 10:14:00';
	check( '4o 到了寫出來的時間：按一次就重新建立', null === press() );

	// ── 5. 沒有問到綠界：不放掉 ──
	world(); $GLOBALS['responses'] = array_fill( 0, 2, new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
	$response = press();
	check( '5a 沒有回應：停下來，請過幾分鐘再按', stopped( $response ) && '綠界沒有回應，沒有重新建立。請過幾分鐘再按一次「重新建立物流單」。' === message( $response ), message( $response ) );
	check( '5b 再按一次還是沒有回應：照樣不放掉', stopped( press() ) && 2 === count( $GLOBALS['calls'] ) && [] === $GLOBALS['transients'] );
	check( '5c 連線的錯誤寫在記錄裡', str_contains( (string) json_encode( Log::$events ), 'cURL error 28' ) );
	world(); $GLOBALS['responses'] = array_fill( 0, 2, resp( '<html>403 Forbidden</html>', 403 ) );
	$response = press();
	check( '5d HTTP 403（官方文件：呼叫太快，30 分鐘後恢復）：不放掉，請過 30 分鐘再按', stopped( $response ) && [] === lacks( message( $response ), [ 'HTTP 403', '30 分鐘' ] ) && stopped( press() ), message( $response ) );
	foreach ( [ '設定正在儲存' => 'lease', '送出前設定開始儲存' => 'fence' ] as $name => $switch ) {
		world(); Maintenance::$$switch = false;
		$response = press();
		check( "5e {$name}：不查、不放掉，寫去哪裡看", stopped( $response ) && [] === $GLOBALS['calls'] && [] === lacks( message( $response ), [ '綠界設定', '沒有重新建立' ] ) && stopped( press() ), message( $response ) );
	}

	// ── 6. 看過說明的那個人再按一次才放 ──
	foreach ( [ '沒有可以用的物流單' => $unclear['0|訊息'][0], '對不上' => found( [ 'LogisticsType' => 'HOME_TCAT' ] ) ] as $name => $reply ) {
		world(); $GLOBALS['responses'] = array_fill( 0, 4, $reply );
		$first = press(); $GLOBALS['user_id'] = 2; $second = press();
		check( "6a {$name}：甲看過說明，乙第一次按也先看到說明", stopped( $first ) && stopped( $second ) && message( $first ) === message( $second ) );
		$GLOBALS['user_id'] = 1; $first = press(); $GLOBALS['user_id'] = 2;
		check( "6b {$name}：各自再按一次才放掉", null === $first && null === press() );
		world(); $other = null;
		$GLOBALS['responses'] = [ static function () use ( &$other, $reply ): array { $other = press(); return $reply; }, $reply, $reply ];
		check( "6c {$name}：同時按兩次，後完成的也只是看到說明", stopped( press() ) && stopped( $other ) );
		check( "6d {$name}：看到說明後再按才放掉", null === press() );
	}
	world(); $GLOBALS['responses'] = [ found( [ 'LogisticsType' => 'HOME_TCAT' ] ), found( [ 'LogisticsType' => 'HOME_TCAT', 'AllPayLogisticsID' => '900000009' ] ), found() ];
	press();
	check( '6e 第二次查到的是另一張：再寫一次，不放掉', str_contains( message( press() ), '900000009' ) );
	check( '6f 第三次查到的就是上次那一張：記到訂單', stopped( press() ) && 1 === count( Requester::$calls ) );
	// 查詢要幾秒，這段時間別人可能已經放掉這一次、又建了一次；YS CART 放掉的是當下那一次。
	foreach ( [ '沒有可以用的物流單' => $unclear['0|訊息'][0], '找不到' => $none, '查到上次那一張' => found() ] as $name => $reply ) {
		world(); $GLOBALS['responses'] = [ static function () use ( $reply ): array { Authority::$attempt->operation_key = 'operation-key-2'; return $reply; } ];
		$response = press();
		check( "6g 查詢途中別人已經重新建立過（{$name}）：不放掉，也不記到訂單", stopped( $response ) && str_contains( message( $response ), '請重新整理訂單頁' ) && [] === Requester::$calls, message( $response ) );
	}
	world(); $GLOBALS['responses'] = [ static function () use ( $unclear ): array { Authority::$attempt = (object) [ 'state' => 'indeterminate', 'operation_key' => '', 'attempt' => 0 ]; return $unclear['0|訊息'][0]; } ];
	$response = press();
	check( '6h 查完讀不到建單紀錄：照實寫沒有讀到、再按一次', '這次沒有讀到這張訂單的建單紀錄，沒有重新建立。請再按一次「重新建立物流單」。' === message( $response ), message( $response ) );
	foreach ( [ '沒有可以用的物流單' => $unclear['0|訊息'][0], '查到上次那一張' => found(), '沒有回應' => new WP_Error( 'http_request_failed', 'timeout' ) ] as $name => $reply ) {
		world(); $GLOBALS['responses'] = [ static function () use ( $reply ) { Authority::$attempt = null; return $reply; } ];
		check( "6i 查詢途中上一次已經不擋著（{$name}）：馬上交給 YS CART 回答，不記到訂單", null === press() && [] === Requester::$calls && [] === $GLOBALS['transients'] );
	}

	// ── 7. 不是這種情況：不查綠界，交給 YS CART ──
	foreach ( [
		'別家物流' => [ 'provider' => 'paynow', 'shipping_method' => 'ys_ec_paynow_ship_711' ], '沒看過的綠界方式' => [ 'shipping_method' => 'ys_ec_ecpay_ship_old' ], '停在還沒送出' => [ 'state' => 'reserved', 'minutes' => 11 ],
		'剛送出還在等' => [ 'state' => 'submitted', 'minutes' => 3 ], '讀不到建單紀錄' => [ 'operation_key' => '' ], '沒有編號' => [ 'merchant_trade_no' => '' ],
	] as $name => $attempt ) {
		world( $attempt );
		check( "7a {$name}", null === press() && [] === $GLOBALS['calls'] && [] === Requester::$calls );
	}
	world(); Authority::$attempt = null;
	check( '7b 沒有擋著的建單', null === press() && [] === $GLOBALS['calls'] );
	foreach ( [ '已經有有效的物流單' => 9, '讀不到物流單' => null ] as $name => $label ) {
		world(); Authority::$active_label = $label;
		check( "7c {$name}", null === press() && [] === $GLOBALS['calls'] );
	}
	foreach ( [
		'店家回報已建立' => [ [ 'resolution' => 'created', 'provider_trade_no' => 'LN1' ], null ], 'resolution 不是文字' => [ [ 'resolution' => [ 'not_created' ] ], null ],
		'同一個類別的別支端點' => [ [], [ 'callback' => [ new Controller(), 'create_shipment' ] ] ], '函式名稱' => [ [], [ 'callback' => 'some_function' ] ],
		'別的外掛同名的方法' => [ [], [ 'callback' => [ new class() { public function resolve_shipment_attempt( $request ) {} }, 'resolve_shipment_attempt' ] ] ],
	] as $name => [ $params, $handler ] ) {
		world();
		check( "7d {$name}：不讀建單紀錄", null === press( $params, $handler ) && [] === $GLOBALS['calls'] && [] === Authority::$calls );
	}
	world(); $earlier = new WP_REST_Response( [ 'ok' => false ], 403 );
	check( '7e 前面已經有回應（例如被擋下）：原樣回去，不查', $earlier === press( [], null, $earlier ) && [] === $GLOBALS['calls'] && [] === Authority::$calls );

	// ── 8. 記錄與掛勾 ──
	world(); $GLOBALS['responses'] = [ found(), $unclear['0|訊息'][0] ]; press(); press();
	$text = (string) json_encode( Log::$events, JSON_UNESCAPED_UNICODE );
	check( '8a 每次查詢記一筆：訂單、編號、結果、綠界回了什麼', 2 === count( Log::$events ) && [ 'found', 'unclear' ] === array_map( static fn( $event ) => $event[1][2]['state'] ?? '', Log::$events ) && [] === lacks( $text, [ TRADE_NO, '900000003', '查無此物流訂單' ] ), $text );
	check( '8b 記錄裡沒有金鑰與寄件人資料', [] !== Log::$events && 0 === preg_match( '/Synthetic|王大明|0987878787/u', $text ), $text );
	$plugin = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( $root . '/src/Plugin.php' ) );
	check( '8c 外掛啟動時接上 rest_dispatch_request，收 4 個參數', str_contains( $plugin, "add_filter( 'rest_dispatch_request', [ Shipping\\Ecpay\\EcpayUnknownShipment::class, 'check_before_release' ], 10, 4 );" ) );

	// ── 9. YS CART 3.0.5 以上，訂單頁是「重新取單」「重選超商」：同一套查詢與占用規則，句子寫店家按的那一顆 ──
	foreach ( [ '重新取單' => [ '', '請重新整理訂單頁。' ], '重選超商' => [ '門市沒有變更。', '要換門市，請先到綠界後台作廢這一張，重新整理訂單頁，再按「重選超商」。' ] ] as $button => [ $lead, $next ] ) {
		world(); $GLOBALS['responses'] = [ found() ];
		$response = rebuild( $button );
		check( "9a {$button}、查到上次那一張：記到訂單，停下來", stopped( $response ) && 1 === count( Requester::$calls ) && 1 === count( OrderLog::$events ) && $lead . '綠界已經有這張訂單的物流單（900000003），已記到訂單，沒有重新建立。' . $next === message( $response ), message( $response ) );
		world(); Requester::$works = false; $GLOBALS['responses'] = array_fill( 0, 3, found() );
		$response = rebuild( $button );
		check( "9b {$button}、查到但記不到訂單：寫出編號與下一步", stopped( $response ) && $lead . "綠界已經有這張訂單的物流單（900000003），但這次沒有記到訂單，也沒有重新建立。請到綠界後台核對這一張，用這一張出貨。過幾分鐘再按一次「{$button}」，會再記一次；還是沒有記到的話，請更新 YS CART。" === message( $response ), message( $response ) );
		check( "9b {$button}、查到但記不到訂單：再按幾次都不放掉", stopped( rebuild( $button ) ) && stopped( rebuild( $button ) ) && 3 === count( Requester::$calls ) && [] === $GLOBALS['transients'] );
		world(); Operability::$on = false; $GLOBALS['responses'] = array_fill( 0, 2, found() );
		check( "9c {$button}、物流方式關著：寫出編號，再按也不放掉", [] === lacks( $text = message( rebuild( $button ) ), [ $lead, '900000003', '沒有啟用', "再按一次「{$button}」" ] ) && stopped( rebuild( $button ) ) && [] === $GLOBALS['transients'], $text );
		world(); $GLOBALS['responses'] = array_fill( 0, 2, new WP_Error( 'http_request_failed', 'timeout' ) );
		$response = rebuild( $button );
		check( "9d {$button}、綠界沒有回應：停下來，再按也不放掉", stopped( $response ) && $lead . "綠界沒有回應，沒有重新建立。請過幾分鐘再按一次「{$button}」。" === message( $response ) && stopped( rebuild( $button ) ) && [] === $GLOBALS['transients'], message( $response ) );
		foreach ( [ 'HTTP 403' => static function (): void { $GLOBALS['responses'] = array_fill( 0, 2, resp( '', 403 ) ); }, '設定儲存中' => static function (): void { Maintenance::$lease = false; }, '沒填金鑰' => static function (): void { Settings::$credentials['hash_key'] = ''; } ] as $name => $setup ) {
			world(); $setup();
			$first = rebuild( $button );
			check( "9d {$button}、{$name}：停下來，再按也不放掉", stopped( $first ) && [] === lacks( message( $first ), [ $lead, '沒有重新建立', "再按一次「{$button}」" ] ) && stopped( rebuild( $button ) ) && [] === $GLOBALS['transients'], message( $first ) );
		}
		foreach ( [ '沒有可以用的物流單' => $unclear['0|訊息'][0], '讀不懂' => resp( '<html></html>', 502 ), '對不上' => found( [ 'LogisticsType' => 'HOME_TCAT' ] ) ] as $name => $reply ) {
			world(); $GLOBALS['responses'] = array_fill( 0, 4, $reply );
			$first = rebuild( $button ); $GLOBALS['user_id'] = 2; $other = rebuild( $button ); $GLOBALS['user_id'] = 1;
			check( "9e {$button}、{$name}：兩個人第一次按都先看到說明", stopped( $first ) && stopped( $other ) && [] === lacks( message( $first ), [ $lead, '沒有重新建立', "10 分鐘內再按一次「{$button}」" ] ), message( $first ) );
			check( "9e {$button}、{$name}：看過的人再按一次，交給 YS CART 放掉重建", null === rebuild( $button ) && [] === Requester::$calls );
		}
		world(); $GLOBALS['responses'] = [ $none ];
		check( "9e {$button}、綠界說找不到：按一次就交給 YS CART 放掉重建", null === rebuild( $button ) && 1 === count( $GLOBALS['calls'] ) );
		world( [ 'created_at' => '2026-12-29 10:04:00' ] ); $GLOBALS['responses'] = [ $none ];
		check( "9f {$button}、綠界說找不到、送出還不到 10 分鐘：寫出幾點之後再按", $lead . "綠界找不到這張訂單的物流單。上一次送出還不到 10 分鐘，沒有重新建立。請在 10:14 之後再按一次「{$button}」。" === message( $response = rebuild( $button ) ) && [] === $GLOBALS['transients'], message( $response ) );
		// 還停在「已送出」、不到 10 分鐘：「重新建立物流單」由 YS CART 擋，這兩顆 YS CART 會直接放掉。
		world( [ 'state' => 'submitted', 'minutes' => 4, 'updated_at' => '2026-12-29 10:08:30' ] ); $GLOBALS['responses'] = [ found() ];
		$response = rebuild( $button );
		check( "9g {$button}、還在等綠界回覆：不查、不放掉，寫出幾點之後再按", stopped( $response ) && [] === $GLOBALS['calls'] && [] === Requester::$calls && $lead . "上一次送出還在等綠界回覆，沒有重新建立。請在 10:19 之後再按一次「{$button}」。" === message( $response ) && stopped( rebuild( $button ) ), message( $response ) );
		world( [ 'state' => 'submitted', 'minutes' => 11, 'updated_at' => '2026-12-29 10:01:30' ] ); $GLOBALS['site_time'] = '2026-12-29 10:12:00'; $GLOBALS['responses'] = [ found() ];
		check( "9g {$button}、停在「已送出」滿 10 分鐘：先查，查到就記到訂單", stopped( rebuild( $button ) ) && 1 === count( Requester::$calls ) );
		world( [ 'state' => 'submitted', 'updated_at' => '0000-00-00 00:00:00' ] ); $GLOBALS['responses'] = [ found() ];
		check( "9g {$button}、還在等綠界回覆但時間讀不懂：先查，不直接放掉", stopped( rebuild( $button ) ) && 1 === count( Requester::$calls ) );
		world(); $GLOBALS['responses'] = [ static function () use ( $unclear ): array { Authority::$attempt->operation_key = 'operation-key-2'; return $unclear['0|訊息'][0]; } ];
		check( "9h {$button}、查詢途中別人已經重新建立過：不放掉", stopped( $response = rebuild( $button ) ) && [] === lacks( message( $response ), [ $lead, '已經有人重新建立過', '請重新整理訂單頁' ] ), message( $response ) );
		world(); $GLOBALS['responses'] = [ static function (): array { Authority::$attempt = null; return found(); } ];
		check( "9h {$button}、查詢途中上一次已經有結果（例如通知進來）：交給 YS CART，不另外記", null === rebuild( $button ) && [] === Requester::$calls );
		foreach ( [ '沒有帶原物流單資料' => [], '原物流單是別家的' => [ 'rebuild_binding' => [ 'provider' => 'hct' ] ], '原物流單資料不是陣列' => [ 'rebuild_binding' => 'ecpay' ] ] as $name => $params ) {
			world(); check( "9i {$button}、{$name}：交給 YS CART", null === rebuild( $button, $params ) && [] === $GLOBALS['calls'] && [] === Authority::$calls );
		}
		foreach ( [ '已經有有效的物流單' => [ 'state' => 'created' ], '停在還沒送出' => [ 'state' => 'reserved' ], '別家物流' => [ 'provider' => 'paynow' ] ] as $name => $attempt ) {
			world( $attempt ); Authority::$active_label = 'created' === ( $attempt['state'] ?? '' ) ? 9 : 0;
			check( "9i {$button}、{$name}：照原本的，不查綠界", null === rebuild( $button ) && [] === $GLOBALS['calls'] );
		}
	}
	world(); $GLOBALS['responses'] = array_fill( 0, 2, $unclear['0|訊息'][0] ); rebuild( '重新取單' );
	check( '9j 同一個人看過說明以後改按另一顆：一樣算看過', null === rebuild( '重選超商' ) );
	world(); $GLOBALS['responses'] = [ found() ];
	check( '9k 句子裡沒有留下沒換掉的按鈕記號', ! str_contains( implode( '', $GLOBALS['sentences'] ), '{button' ) && count( $GLOBALS['sentences'] ) > 100 );

	printf( "%d passed, %d failed\n", $pass, $fail );
	exit( $fail > 0 ? 1 : 0 );
}
