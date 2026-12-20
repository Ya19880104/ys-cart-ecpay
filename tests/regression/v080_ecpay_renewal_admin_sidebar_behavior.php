<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Payment {
	final class EcpayRenewalAdminResolution {
		public static array $calls = [];
		public static array $view = [];
		public static array $answer = [];
		public static function inspect( object $order, int $actor ): array { return self::$view; }
		public static function query( int $id, int $actor, string $token ): array {
			self::$calls[] = [ 'query', $id, $actor, $token ];
			return self::$answer;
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
	if ( in_array( 'without-feedback', $argv, true ) ) {
		// 沒有中央浮出通知與原位紅字的核心（3.0.0～3.0.2）：提示元件只有 render()。
		final class YSAdminNoticePartial { public static function render( array $a ): void { Calls::add( 'notice', $a ); } }
	} else {
		final class YSAdminNoticePartial {
			public static function render( array $a ): void { Calls::add( 'notice', $a ); }
			public static function feedback( array $a ): void { Calls::add( 'feedback', $a ); }
			public static function line( array $a, string $identity = '' ): void { Calls::add( 'line', $a ); }
		}
	}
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
		Service::$answer = [ 'ok' => true, 'code' => 'query_unpaid', 'message' => '已確認未付款。' ];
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
	// 兩種核心：有中央浮出通知與原位紅字（預設）／沒有（without-feedback，提示元件只有 render()，要跟原本逐字相同）。
	$central = method_exists( \YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial::class, 'feedback' );
	echo 'V080_MODE ' . ( $central ? 'feedback' : 'without-feedback' ) . "\n";
	$refresh_href = 'https://admin.invalid/wp-admin/admin.php?page=ys-ec-orders&action=view&id=501';
	$kinds = static fn ( array $rows ): array => array_map( static fn ( array $r ): string => $r[0], $rows );
	$of = static fn ( array $rows, string $kind ): array => array_values( array_filter( $rows, static fn ( array $r ): bool => $kind === $r[0] ) );
	$has_refresh = static fn ( array $rows ): bool => 1 === count( array_filter( $rows, static fn ( array $r ): bool => 'button' === $r[0] && $refresh_href === ( $r[1]['href'] ?? null ) ) );
	/** 查詢成功：有浮出通知的核心只交一則成功浮出通知（不帶網址鍵），沒有提示框也沒有紅字；沒有的核心照原本印成功提示框。兩種都保留重新開啟訂單頁的按鈕。 */
	$judge_success = static function ( array $rows, array $answer ) use ( $central, $of, $has_refresh ): bool {
		$expected = [ 'tone' => 'success', 'text' => $answer['message'], 'attrs' => [ 'data-ys-ecpay-renewal-result' => $answer['code'] ] ];
		$central_ok = [] === $of( $rows, 'notice' ) && [] === $of( $rows, 'line' ) && [ [ 'feedback', $expected ] ] === $of( $rows, 'feedback' );
		$fallback_ok = [] === $of( $rows, 'feedback' ) && [] === $of( $rows, 'line' ) && [ [ 'notice', $expected ] ] === $of( $rows, 'notice' );
		return ( $central ? $central_ok : $fallback_ok ) && $has_refresh( $rows ) && ( $central ? 'feedback' : 'notice' ) === ( $rows[0][0] ?? '' );
	};
	/** 查詢失敗：有浮出通知的核心交一則失敗浮出通知，再加一行同文字的紅字（續扣區塊還會畫就放在區塊最上方、說明文字前；不畫就留在原本提示框的位置）；沒有的核心照原本印警告提示框。都沒有重新開啟按鈕。 */
	$judge_failure = static function ( array $rows, array $answer, bool $open ) use ( $central, $of, $has_refresh, $kinds ): bool {
		$attrs = [ 'data-ys-ecpay-renewal-result' => $answer['code'] ];
		$order = $kinds( $rows );
		if ( $has_refresh( $rows ) ) { return false; }
		if ( ! $central ) {
			return [ [ 'notice', [ 'tone' => 'warning', 'text' => $answer['message'], 'attrs' => $attrs ] ] ] === $of( $rows, 'notice' ) && [] === $of( $rows, 'feedback' ) && [] === $of( $rows, 'line' )
				&& ( $open ? [ 'notice', 'section', 'text' ] === array_slice( $order, 0, 3 ) : [ 'notice' ] === $order );
		}
		return [] === $of( $rows, 'notice' ) && [ [ 'feedback', [ 'tone' => 'danger', 'text' => $answer['message'], 'attrs' => $attrs ] ] ] === $of( $rows, 'feedback' )
			&& [ [ 'line', [ 'text' => $answer['message'], 'tone' => 'danger' ] ] ] === $of( $rows, 'line' )
			&& ( $open ? [ 'feedback', 'section', 'line', 'text' ] === array_slice( $order, 0, 4 ) : [ 'feedback', 'line' ] === $order );
	};
	$reset(); $_POST = $valid(); EcpayRenewalAdmin::render( $GLOBALS['ui_order'], 501 );
	$success_rows = Calls::$rows; $success_answer = Service::$answer;
	$check( 'sidebar submits through guarded controller and central notice', 1 === count( Service::$calls ) && $judge_success( $success_rows, $success_answer ) );
	$refresh = array_values( array_filter( Calls::$rows, static fn ( array $r ): bool => 'button' === $r[0] && isset( $r[1]['href'] ) ) );
	$check( 'successful action offers a same-order GET link for the already-rendered Core status cards', 1 === count( $refresh )
		&& 'https://admin.invalid/wp-admin/admin.php?page=ys-ec-orders&action=view&id=501' === $refresh[0][1]['href'] );
	$failed = [ 'ok' => false, 'code' => 'query_unconfirmed', 'message' => '這次查詢沒有得到付款結果。' ];
	$reset(); Service::$answer = $failed; $_POST = $valid(); EcpayRenewalAdmin::render( $GLOBALS['ui_order'], 501 );
	$failure_rows = Calls::$rows;
	$check( 'failed query is a danger toast plus a red line at the top of the still-open query section (a warning box on Core without them)', 1 === count( Service::$calls ) && $judge_failure( $failure_rows, $failed, true ) );
	$reset(); Service::$answer = $failed; Service::$view['eligible'] = false; $_POST = $valid(); EcpayRenewalAdmin::render( $GLOBALS['ui_order'], 501 );
	$closed_rows = Calls::$rows;
	$check( 'failed query on an order that can no longer be queried keeps the red line where the notice was', $judge_failure( $closed_rows, $failed, false ) );
	$reset(); $_POST = array_replace( $valid(), [ '_ys_ecpay_renewal_nonce' => 'bad' ] ); EcpayRenewalAdmin::render( $GLOBALS['ui_order'], 501 );
	$check( 'refused submission is shown like a failed query without calling the query service', [] === Service::$calls
		&& $judge_failure( Calls::$rows, [ 'code' => 'nonce_invalid', 'message' => '操作驗證失敗，請重新開啟訂單再核對。' ], true ) );
	// 突變自證：原紀錄通過、突變真的改到紀錄、突變後判式不通過，三者都成立才算。
	$mutants = 0;
	$mutant = static function ( string $name, array $original, array $mutated, callable $judge ) use ( $check, &$mutants ): void {
		++$mutants;
		$check( 'mutation is caught: ' . $name, $judge( $original ) && $mutated !== $original && ! $judge( $mutated ) );
	};
	$tone = static function ( array $rows, string $kind, string $value ): array {
		foreach ( $rows as $i => $row ) { if ( $kind === $row[0] ) { $rows[ $i ][1]['tone'] = $value; } }
		return $rows;
	};
	$swap = static function ( array $rows, int $a, int $b ): array {
		if ( isset( $rows[ $a ], $rows[ $b ] ) ) { [ $rows[ $a ], $rows[ $b ] ] = [ $rows[ $b ], $rows[ $a ] ]; }
		return $rows;
	};
	$ok_judge = static fn ( array $rows ): bool => $judge_success( $rows, $success_answer );
	$bad_judge = static fn ( array $rows ): bool => $judge_failure( $rows, $failed, true );
	$closed_judge = static fn ( array $rows ): bool => $judge_failure( $rows, $failed, false );
	$result_kind = $central ? 'feedback' : 'notice';
	$mutant( 'success result changes tone', $success_rows, $tone( $success_rows, $result_kind, 'danger' ), $ok_judge );
	$mutant( 'success result drops the refresh button', $success_rows, array_values( array_filter( $success_rows, static fn ( array $r ): bool => ! isset( $r[1]['href'] ) ) ), $ok_judge );
	$mutant( 'success result gains a red line', $success_rows, array_merge( [ [ 'line', [ 'text' => 'x', 'tone' => 'danger' ] ] ], $success_rows ), $ok_judge );
	$mutant( 'success result gains a second box', $success_rows, array_merge( [ [ 'notice', [ 'tone' => 'success', 'text' => 'x' ] ] ], $success_rows ), $ok_judge );
	$mutant( 'failure result changes to success tone', $failure_rows, $tone( $failure_rows, $result_kind, 'success' ), $bad_judge );
	$mutant( 'failure result gains the refresh button', $failure_rows, array_merge( $failure_rows, [ [ 'button', [ 'href' => $refresh_href ] ] ] ), $bad_judge );
	$mutant( 'failure result gains a second box', $failure_rows, array_merge( [ [ 'notice', [ 'tone' => 'warning', 'text' => 'x' ] ] ], $failure_rows ), $bad_judge );
	if ( $central ) {
		$mutant( 'failure red line moves outside the query section', $failure_rows, $swap( $failure_rows, 1, 2 ), $bad_judge );
		$mutant( 'failure red line moves below the explanation', $failure_rows, $swap( $failure_rows, 2, 3 ), $bad_judge );
		$mutant( 'failure loses its red line', $failure_rows, array_values( array_filter( $failure_rows, static fn ( array $r ): bool => 'line' !== $r[0] ) ), $bad_judge );
		$mutant( 'failure red line is not danger', $failure_rows, $tone( $failure_rows, 'line', 'warning' ), $bad_judge );
		$mutant( 'closed order red line comes before the toast', $closed_rows, $swap( $closed_rows, 0, 1 ), $closed_judge );
	} else {
		$mutant( 'fallback box moves after the query section', $failure_rows, $swap( $failure_rows, 0, 1 ), $bad_judge );
		$mutant( 'fallback gains a toast', $closed_rows, array_merge( $closed_rows, [ [ 'feedback', [ 'tone' => 'danger', 'text' => 'x' ] ] ] ), $closed_judge );
	}
	echo "V080_MUTANTS {$mutants}\n";
	$source = file_get_contents( $file );
	$check( 'admin has no inline CSS or direct provider HTTP', ! str_contains( $source, '<style' ) && ! str_contains( $source, 'wp_remote_' ) && ! str_contains( $source, 'curl_' ) );
	$plugin = file_get_contents( $root . '/src/Plugin.php' );
	$check( 'plugin registers renewal sidebar controller', str_contains( $plugin, 'EcpayRenewalAdmin::register();' ) );
	echo "RESULT {$pass} PASS / {$fail} FAIL\n";
	exit( $fail > 0 ? 1 : 0 );
}
