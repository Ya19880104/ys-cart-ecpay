<?php
declare(strict_types=1);

/**
 * 後台訂單頁更換門市，選完回來的那一頁：帶著訂單編號交回訂單頁，不寫進顧客的選店暫存。
 *
 * 真的：EcpayStoreSelector 印出來的那一頁（印完就 exit，所以每一種各用一個子行程）。視窗端的行為見
 * v121_admin_map_order_window_client.mjs。
 *
 * Run: php tests/regression/v121_admin_map_order_window_behavior.php
 */

if ( '--child' === ( $argv[1] ?? '' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_VERSION', $argv[3] );
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function home_url( string $path = '' ): string { return 'https://shop.test' . $path; }
	function esc_url( string $url ): string { return $url; }
	function esc_url_raw( string $url ): string { return $url; }
	function esc_attr( string $value ): string { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_html( string $value ): string { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
	function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
	function status_header( int $status ): void {}
	function nocache_headers(): void {}
	require_once dirname( __DIR__, 2 ) . '/src/Shipping/Ecpay/EcpayStoreSelector.php';
	$case = json_decode( $argv[2], true );
	( new ReflectionMethod( YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayStoreSelector::class, 'render_callback_page' ) )->invoke(
		null,
		[ 'context' => $case[0], 'order_id' => $case[1], 'store_id' => '991122', 'store_name' => '離線</script>門市', 'selection_token' => 'TOKEN', 'return_url' => 'https://shop.test/checkout/' ],
		'',
		$case[2]
	);
	exit( 0 );
}

$pass  = 0;
$fail  = 0;
$check = static function ( string $label, bool $ok, mixed $seen = null ) use ( &$pass, &$fail ): void {
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' ' . substr( (string) json_encode( $seen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 0, 500 ) ) . "\n";
};
/** 印出一頁：情境、訂單編號（經過核對的）、訂單頁網址上的編號。 */
$page = static function ( string $context, int $order_id, int $page_order_id, string $core = '3.0.7' ): string {
	$pipes   = [];
	$process = proc_open( [ PHP_BINARY, '-n', '-d', 'error_reporting=-1', '-d', 'display_errors=1', __FILE__, '--child', json_encode( [ $context, $order_id, $page_order_id ] ), $core ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
	$body    = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
	proc_close( $process );
	return $body;
};

$body = $page( 'admin', 42, 0 );
$check( 'the order number checked when the map was opened goes back with the store', str_contains( $body, '"order_id":42' ) && str_contains( $body, 'var orderId = 42;' ) && str_contains( $body, '"store_id":"991122"' ) && str_contains( $body, '"selection_token":"TOKEN"' ) && str_contains( $body, "provider: 'ecpay'" ), $body );
$check( 'nothing is saved for the buyer and the store name cannot end the script', ! str_contains( $body, 'ys_ec_selected_store' ) && 1 === substr_count( $body, '</script>' ), $body );
$check( 'YS CART 3.0.7 answers', str_contains( $body, 'var replies = true;' ), $body );
$body = $page( 'admin', 0, 42, '3.0.6' );
$check( 'older YS CART sends no order number: the one of the order page goes back, and no answer is waited for', str_contains( $body, '"order_id":42' ) && ! str_contains( $body, '"order_id":0' ) && str_contains( $body, 'var orderId = 42;' ) && str_contains( $body, 'var replies = false;' ), $body );
$body = $page( 'admin', 0, 0 );
$check( 'the order is not known: the store still goes back', str_contains( $body, 'var orderId = 0;' ) && str_contains( $body, '"store_id":"991122"' ), $body );
$body = $page( 'frontend_change', 0, 0 );
$check( 'a buyer changing the store of an order keeps the page as before', str_contains( $body, "action: 'ys_ec_store_selected'" ) && str_contains( $body, 'window.close(); }, 600' ) && ! str_contains( $body, 'ys-ec-store-result' ), $body );
$body = $page( 'checkout', 0, 0 );
$check( 'the page after checkout is as before', str_contains( $body, 'ys_ec_selected_store' ) && ! str_contains( $body, 'ys-ec-store-result' ), $body );

echo "RESULT {$pass} PASS / {$fail} FAIL\n";
exit( $fail > 0 ? 1 : 0 );
