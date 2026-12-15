<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Payment {
	final class EcpayRenewalAdminResolution {
		public static array $calls = [];
		public static array $view = [];
		public static function inspect( object $order, int $actor ): array { return self::$view; }
		public static function query( int $id, int $actor, string $token ): array {
			self::$calls[] = [ 'query', $id, $actor, $token ];
			return [ 'ok' => true, 'code' => 'query_unpaid', 'message' => '已確認未付款。' ];
		}
		public static function cancel( int $id, int $actor, string $token, string $query ): array {
			self::$calls[] = [ 'cancel', $id, $actor, $token, $query ];
			return [ 'ok' => true, 'code' => 'cancelled', 'message' => '本期續訂單已取消。' ];
		}
	}
}
namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		public static function forget( int $id ): void {}
		public static function find( int $id ): ?object { return $GLOBALS['ui_order']; }
	}
}
namespace YangSheep\Ecommerce\Admin\Partials {
	final class Calls {
		public static array $rows = [];
		public static function add( string $kind, array $args ): void { self::$rows[] = [ $kind, $args ]; }
	}
	final class YSAdminSectionPartial {
		public static function open( array $a ): void { Calls::add( 'section', $a ); }
		public static function close(): void {}
	}
	final class YSAdminTextPartial { public static function render( array $a ): void { Calls::add( 'text', $a ); } }
	final class YSAdminNoticePartial { public static function render( array $a ): void { Calls::add( 'notice', $a ); } }
	final class YSAdminButtonPartial { public static function render( array $a ): void { Calls::add( 'button', $a ); } }
	final class YSAdminFormPartial {
		public static function render( array $a ): void { Calls::add( 'form', [ 'hidden' => $a['hidden'] ?? [] ] ); ( $a['body'] )(); }
	}
	final class YSAdminFieldPartial {
		public static function open( array $a ): void { Calls::add( 'field', $a ); }
		public static function close(): void {}
	}
	final class YSAdminLayoutPartial {
		public static function stack_open( array $a = [] ): void {}
		public static function stack_close(): void {}
		public static function cluster_open( array $a = [] ): void {}
		public static function cluster_close(): void {}
	}
}
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['ui_allowed'] = true;
	$GLOBALS['ui_actor'] = 9;
	$GLOBALS['ui_order'] = (object) [ 'id' => 501, 'status' => 'pending' ];
	$GLOBALS['ui_hooks'] = [];
	function current_user_can( string $capability ): bool { return 'manage_options' === $capability && $GLOBALS['ui_allowed']; }
	function get_current_user_id(): int { return $GLOBALS['ui_actor']; }
	function wp_create_nonce( string $action ): string { return 'nonce:' . $action; }
	function wp_verify_nonce( string $nonce, string $action ): int|false { return hash_equals( 'nonce:' . $action, $nonce ) ? 1 : false; }
	function wp_unslash( mixed $value ): mixed { return $value; }
	function admin_url( string $path ): string { return 'https://admin.invalid/wp-admin/' . $path; }
	function add_action( string $name, mixed $callback, int $priority = 10, int $args = 1 ): void { $GLOBALS['ui_hooks'][] = [ $name, $callback, $priority, $args ]; }
	use YangSheep\YSCartEcpay\Admin\EcpayRenewalAdmin;
	use YangSheep\YSCartEcpay\Payment\EcpayRenewalAdminResolution as Service;
	use YangSheep\Ecommerce\Admin\Partials\Calls;
	$root = dirname( __DIR__, 2 );
	foreach ( $argv as $arg ) { if ( str_starts_with( $arg, '--addon-root=' ) ) { $root = substr( $arg, 13 ); } }
	$pass = 0; $fail = 0;
	$check = static function ( string $name, bool $ok ) use ( &$pass, &$fail ): void {
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n";
		$ok ? ++$pass : ++$fail;
	};
	$file = $root . '/src/Admin/EcpayRenewalAdmin.php';
	$check( 'sidebar controller exists', is_file( $file ) );
	if ( ! is_file( $file ) ) { echo "RESULT {$pass} PASS / {$fail} FAIL\n"; exit( 1 ); }
	require $file;
	$valid = static function ( string $action = 'query' ): array {
		return [ 'ys_ecpay_renewal_action' => $action, 'ys_ecpay_renewal_order_id' => '501',
			'_ys_ecpay_renewal_nonce' => 'nonce:ys_cart_ecpay_renewal_admin_501',
			'ys_ecpay_renewal_view' => str_repeat( 'a', 64 ), 'ys_ecpay_renewal_query' => str_repeat( 'b', 32 ),
			'ys_ecpay_renewal_ack' => '1' ];
	};
	$reset = static function (): void {
		Service::$calls = []; Calls::$rows = []; $_POST = [];
		$GLOBALS['ui_allowed'] = true; $GLOBALS['ui_actor'] = 9;
		$GLOBALS['ui_order'] = (object) [ 'id' => 501, 'status' => 'pending' ];
		Service::$view = [ 'eligible' => true, 'reason' => 'ok', 'view_token' => str_repeat( 'a', 64 ),
			'query_id' => str_repeat( 'b', 32 ), 'cancel_available' => false ];
	};
	$reset(); EcpayRenewalAdmin::register();
	$check( 'central sidebar hook receives order and id', in_array( [ 'ys_ec_admin_order_detail_sidebar_before_timeline', [ EcpayRenewalAdmin::class, 'render' ], 10, 2 ], $GLOBALS['ui_hooks'], true ) );
	foreach ( [
		'no management capability' => static function ( array $p ): array { $GLOBALS['ui_allowed'] = false; return $p; },
		'no actor' => static function ( array $p ): array { $GLOBALS['ui_actor'] = 0; return $p; },
		'bad nonce' => static function ( array $p ): array { $p['_ys_ecpay_renewal_nonce'] = 'bad'; return $p; },
		'nonce of another order' => static function ( array $p ): array { $p['_ys_ecpay_renewal_nonce'] = 'nonce:ys_cart_ecpay_renewal_admin_502'; return $p; },
		'cross order id' => static function ( array $p ): array { $p['ys_ecpay_renewal_order_id'] = '502'; return $p; },
		'array order id' => static function ( array $p ): array { $p['ys_ecpay_renewal_order_id'] = [ '501' ]; return $p; },
		'unknown action' => static function ( array $p ): array { $p['ys_ecpay_renewal_action'] = 'charge'; return $p; },
		'bad snapshot' => static function ( array $p ): array { $p['ys_ecpay_renewal_view'] = 'no'; return $p; },
	] as $name => $change ) {
		$reset(); $r = EcpayRenewalAdmin::handle_action( 501, $change( $valid() ) );
		$check( $name . ' refuses before invoking the query service', false === ( $r['ok'] ?? true ) && [] === Service::$calls );
	}
	$reset(); $r = EcpayRenewalAdmin::handle_action( 501, $valid() );
	$check( 'valid query passes exact order actor and frozen snapshot', true === $r['ok'] && [ [ 'query', 501, 9, str_repeat( 'a', 64 ) ] ] === Service::$calls );
	foreach ( [ 'legacy valid proof' => $valid( 'cancel' ), 'missing acknowledgement' => array_diff_key( $valid( 'cancel' ), [ 'ys_ecpay_renewal_ack' => true ] ), 'empty query identity' => array_replace( $valid( 'cancel' ), [ 'ys_ecpay_renewal_query' => '' ] ) ] as $name => $input ) {
		$reset(); $r = EcpayRenewalAdmin::handle_action( 501, $input );
		$check( 'retired cancel action ' . $name . ' is rejected before any service call', false === $r['ok'] && 'decision_invalid' === $r['code'] && [] === Service::$calls );
	}
	$reset(); EcpayRenewalAdmin::render( $GLOBALS['ui_order'], 501 );
	$buttons = array_values( array_filter( Calls::$rows, static fn ( array $r ): bool => 'button' === $r[0] ) );
	$forms = array_values( array_filter( Calls::$rows, static fn ( array $r ): bool => 'form' === $r[0] ) );
	$check( 'query renders through exactly one central button and form', 1 === count( $buttons ) && '向綠界查詢結果' === $buttons[0][1]['label'] && 1 === count( $forms ) );
	$check( 'no cancellation form or acknowledgement control is rendered', [] === array_filter( $forms, static fn( array $r ): bool => 'query' !== ( $r[1]['hidden']['ys_ecpay_renewal_action'] ?? null ) ) && [] === array_filter( Calls::$rows, static fn( array $r ): bool => 'field' === $r[0] ) );
	$check( 'query form carries no retired query-proof or acknowledgement payload', ! array_key_exists( 'ys_ecpay_renewal_query', $forms[0][1]['hidden'] ) && ! array_key_exists( 'ys_ecpay_renewal_ack', $forms[0][1]['hidden'] ) );
	$check( 'forms carry same-order nonce and snapshot', 'nonce:ys_cart_ecpay_renewal_admin_501' === $forms[0][1]['hidden']['_ys_ecpay_renewal_nonce'] && str_repeat( 'a', 64 ) === $forms[0][1]['hidden']['ys_ecpay_renewal_view'] );
	$reset(); Service::$view['cancel_available'] = true; EcpayRenewalAdmin::render( $GLOBALS['ui_order'], 501 );
	$buttons = array_values( array_filter( Calls::$rows, static fn( array $r ): bool => 'button' === $r[0] ) );
	$check( 'legacy cancellation-ready view cannot revive a retired button', 1 === count( $buttons ) && '向綠界查詢結果' === $buttons[0][1]['label'] );
	$texts = array_values( array_filter( Calls::$rows, static fn( array $r ): bool => 'text' === $r[0] ) );
	$check( 'query-only guidance contains no retired cancellation or no-restoration promise', [] === array_filter( $texts, static fn( array $r ): bool => str_contains( (string) ( $r[1]['text'] ?? '' ), '取消' ) || str_contains( (string) ( $r[1]['text'] ?? '' ), '不會自動恢復' ) ) );
	$reset(); $GLOBALS['ui_allowed'] = false; EcpayRenewalAdmin::render( $GLOBALS['ui_order'], 501 );
	$check( 'unauthorized page has no controls', [] === Calls::$rows && [] === Service::$calls );
	$reset(); Service::$view['eligible'] = false; EcpayRenewalAdmin::render( $GLOBALS['ui_order'], 501 );
	$check( 'unrelated or closed order has no controls', [] === Calls::$rows && [] === Service::$calls );
	$reset(); EcpayRenewalAdmin::render( $GLOBALS['ui_order'], 502 );
	$check( 'mismatched sidebar context has no controls', [] === Calls::$rows && [] === Service::$calls );
	$reset(); $_POST = $valid(); EcpayRenewalAdmin::render( $GLOBALS['ui_order'], 501 );
	$check( 'sidebar submits through guarded controller and central notice', 1 === count( Service::$calls ) && 1 === count( array_filter( Calls::$rows, static fn ( array $r ): bool => 'notice' === $r[0] ) ) );
	$refresh = array_values( array_filter( Calls::$rows, static fn ( array $r ): bool => 'button' === $r[0] && isset( $r[1]['href'] ) ) );
	$check( 'successful action offers a same-order GET link for the already-rendered Core status cards', 1 === count( $refresh )
		&& 'https://admin.invalid/wp-admin/admin.php?page=ys-ec-orders&action=view&id=501' === $refresh[0][1]['href'] );
	$source = file_get_contents( $file );
	$check( 'admin has no inline CSS or direct provider HTTP', ! str_contains( $source, '<style' ) && ! str_contains( $source, 'wp_remote_' ) && ! str_contains( $source, 'curl_' ) );
	$plugin = file_get_contents( $root . '/src/Plugin.php' );
	$check( 'plugin registers renewal sidebar controller', str_contains( $plugin, 'EcpayRenewalAdmin::register();' ) );
	echo "RESULT {$pass} PASS / {$fail} FAIL\n";
	exit( $fail > 0 ? 1 : 0 );
}
