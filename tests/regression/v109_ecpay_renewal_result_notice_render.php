<?php
/**
 * 訂單頁「向綠界查詢續扣」的結果提示：實際外掛控制器＋受測核心的提示、區塊、版面、文字、表單、按鈕元件。
 * 查詢服務與訂單重讀用封閉替身（不連資料庫、不查綠界）；結果碼、成功與否、文字直接讀外掛原始碼。
 *
 * 用法：php tests/regression/v109_ecpay_renewal_result_notice_render.php <核心根> [without-feedback]
 *   without-feedback：受測核心同一份提示元件只把 line()、feedback() 兩個方法改名（外掛看 method_exists 判斷），
 *   其餘輸出逐位元組照核心；用來核沒有這兩個功能的核心（3.0.0～3.0.2）仍照原本印帶框。
 */
declare( strict_types = 1 );

namespace YangSheep\YSCartEcpay\Payment {
	/** 查詢服務替身：回傳測具指定的結果；查詢後這張訂單還能不能查，由 inspect 決定。 */
	final class EcpayRenewalAdminResolution {
		public static array $answer = [];
		public static array $view = [];
		public static function inspect( object $order, int $actor ): array { return self::$view; }
		public static function query( int $id, int $actor, string $token ): array { return self::$answer; }
	}
}
namespace YangSheep\Ecommerce\Models {
	/** 查詢後重讀訂單的替身；null＝讀不到這張訂單。 */
	final class YSOrder {
		public static ?object $fresh = null;
		public static function forget( int $id ): void {}
		public static function find( int $id ): ?object { return self::$fresh; }
	}
}
namespace YangSheep\Ecommerce\Admin {
	/** 只決定是不是重做頁（訂單詳情在重做頁路由內）；不提供載入資產的方法，不碰 wp_enqueue。 */
	final class YSAdminAssets {
		public static function is_rebuilt_request(): bool { return $GLOBALS['rr_kh']; }
	}
}
namespace {
	use YangSheep\Ecommerce\Admin\Partials\YSAdminButtonPartial;
	use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\YSCartEcpay\Admin\EcpayRenewalAdmin;
	use YangSheep\YSCartEcpay\Payment\EcpayRenewalAdminResolution as Service;

	$core = (string) ( $argv[1] ?? '' );
	$without = in_array( 'without-feedback', array_slice( $argv, 2 ), true );
	if ( PHP_VERSION_ID < 80500 || ! is_file( $core . '/src/Admin/Partials/YSAdminNoticePartial.php' ) || ! is_file( $core . '/tests/regression/_wp_stubs.php' ) ) {
		fwrite( STDERR, "用法：php tests/regression/v109_ecpay_renewal_result_notice_render.php <核心根> [without-feedback]（PHP 8.5）\n" );
		exit( 2 );
	}
	$addon = dirname( __DIR__, 2 );
	define( 'ABSPATH', __DIR__ . '/' );
	set_error_handler( static function ( int $level, string $message, string $file, int $line ): never { throw new \ErrorException( $message, 0, $level, $file, $line ); } );
	$GLOBALS['rr_kh'] = true;
	function current_user_can( string $capability ): bool { return 'manage_options' === $capability; }
	function get_current_user_id(): int { return 9; }
	function wp_unslash( mixed $value ): mixed { return $value; }
	function wp_verify_nonce( mixed $nonce, string $action ): int|false { return is_string( $nonce ) && hash_equals( wp_create_nonce( $action ), $nonce ) ? 1 : false; }
	require_once $core . '/tests/regression/_wp_stubs.php';
	// 沒有中央浮出通知與原位紅字的核心：改載受測核心同一份提示元件，只把 line()、feedback() 改名，其餘逐位元組照核心。
	if ( $without ) {
		spl_autoload_register( static function ( string $class ) use ( $core ): void {
			if ( 'YangSheep\\Ecommerce\\Admin\\Partials\\YSAdminNoticePartial' !== $class ) { return; }
			$source = (string) file_get_contents( $core . '/src/Admin/Partials/YSAdminNoticePartial.php' );
			$hidden = str_replace( [ 'public static function line(', 'public static function feedback(' ], [ 'public static function rr_hidden_line(', 'public static function rr_hidden_feedback(' ], $source, $count );
			if ( 2 !== $count || ! str_starts_with( $hidden, '<?php' ) ) { throw new \RuntimeException( 'Core notice partial has no line()/feedback() to hide' ); }
			eval( substr( $hidden, 5 ) );
		}, true, true );
	}
	spl_autoload_register( static function ( string $class ) use ( $core, $addon ): void {
		foreach ( [ 'YangSheep\\YSCartEcpay\\' => $addon . '/src/', 'YangSheep\\Ecommerce\\' => $core . '/src/' ] as $prefix => $root ) {
			if ( str_starts_with( $class, $prefix ) ) { $file = $root . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php'; if ( is_file( $file ) ) { require_once $file; } }
		}
	} );

	$pass = 0; $fail = 0;
	$check = static function ( string $label, string $reason ) use ( &$pass, &$fail ): void {
		if ( '' === $reason ) { ++$pass; echo "PASS {$label}\n"; return; }
		++$fail; echo "FAIL {$label}：{$reason}\n";
	};
	function rr_dom( string $html ): DOMXPath {
		$dom = new DOMDocument(); $before = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>', LIBXML_NONET );
		libxml_clear_errors(); libxml_use_internal_errors( $before );
		return new DOMXPath( $dom );
	}
	function rr_class( string $token ): string { return "//*[contains(concat(' ', normalize-space(@class), ' '), ' {$token} ')]"; }
	/** 紅字的位置：'section-top'＝續扣區塊裡那一疊的第一個（後面緊接說明文字，查詢表單也在後面）；'top'＝區塊外、頁面最上層、緊接浮出通知資料；其餘 null。 */
	function rr_slot( DOMXPath $xp, DOMElement $line ): ?string {
		$previous = $line->previousElementSibling; $next = $line->nextElementSibling;
		if ( $xp->query( 'ancestor::*[@data-ys-ecpay-renewal-admin="501"]', $line )->length > 0 ) {
			$explains = $next instanceof DOMElement && 'p' === $next->nodeName && str_starts_with( trim( $next->textContent ), '本站已經記下要送出這次續扣' );
			$form = $xp->query( 'following-sibling::form | following-sibling::*//form', $line )->length > 0;
			return null === $previous && $explains && $form ? 'section-top' : null;
		}
		$top = $line->parentNode instanceof DOMElement && 'body' === $line->parentNode->nodeName;
		$after_feedback = $previous instanceof DOMElement && $previous->hasAttribute( 'data-ysca-operation-feedback' );
		return $top && $after_feedback && 0 === $xp->query( '//*[@data-ys-ecpay-renewal-admin]' )->length ? 'top' : null;
	}
	$capture = static function ( callable $fn ): string {
		ob_start();
		try { $fn(); } finally { $out = (string) ob_get_clean(); }
		return $out;
	};

	// 結果碼與成功與否：查詢服務每一個 self::result( ok, code, 文字 )，加上控制器自己擋下的三種（權限不足在 render() 一開頭就不畫，到不了這裡）。
	$expected_ok = [
		'ecpay_renewal_core_unavailable' => false, 'ecpay_renewal_changed' => false, 'ecpay_renewal_session_not_idle' => false,
		'ecpay_renewal_query_exhausted' => false, 'ecpay_renewal_query_unavailable' => false, 'ecpay_renewal_query_lost' => false,
		'ecpay_renewal_query_superseded' => false, 'ecpay_renewal_claim_unavailable' => false, 'ecpay_renewal_query_finish_lost' => false,
		'ecpay_renewal_unpaid_confirmed' => true, 'ecpay_renewal_query_unconfirmed' => false, 'ecpay_renewal_paid_not_recorded' => false,
		'ecpay_renewal_paid_recorded' => true,
	];
	preg_match_all( "/self::result\(\s*(true|false),\s*'([a-z_]+)',\s*'([^']+)'\s*\)/", (string) file_get_contents( $addon . '/src/Payment/EcpayRenewalAdminResolution.php' ), $found, PREG_SET_ORDER );
	$answers = []; $seen = [];
	foreach ( $found as $index => [ , $ok, $code, $message ] ) {
		$answers[ $code . '~' . $index ] = [ 'ok' => 'true' === $ok, 'code' => $code, 'message' => $message ];
		$seen[ $code ] = 'true' === $ok;
	}
	ksort( $seen ); $table = $expected_ok; ksort( $table );
	$check( '查詢服務回的結果碼與成功與否跟對照表相同（' . count( $answers ) . ' 處）', $seen === $table && 14 === count( $answers ) ? '' : json_encode( $seen, JSON_UNESCAPED_UNICODE ) );
	preg_match_all( "/self::refused\(\s*'([a-z_]+)',\s*'([^']+)'\s*\)/", (string) file_get_contents( $addon . '/src/Admin/EcpayRenewalAdmin.php' ), $refused, PREG_SET_ORDER );
	$refusal_text = []; foreach ( $refused as [ , $code, $message ] ) { $refusal_text[ $code ] = $message; }
	$refusal_codes = array_keys( $refusal_text ); sort( $refusal_codes );
	$check( '控制器擋下的四種結果碼都讀得到', [ 'decision_invalid', 'nonce_invalid', 'order_mismatch', 'permission_denied' ] === $refusal_codes ? '' : implode( ',', $refusal_codes ) );
	foreach ( $seen as $code => $ok ) { echo 'RR_RESULT_CODE ' . $code . ' ok=' . ( $ok ? 'true' : 'false' ) . "\n"; }
	foreach ( array_keys( $refusal_text ) as $code ) { echo 'RR_RESULT_CODE ' . $code . " ok=false\n"; }

	$valid = [ 'ys_ecpay_renewal_action' => 'query', 'ys_ecpay_renewal_order_id' => '501',
		'_ys_ecpay_renewal_nonce' => wp_create_nonce( 'ys_cart_ecpay_renewal_admin_501' ), 'ys_ecpay_renewal_view' => str_repeat( 'a', 64 ) ];
	$results = [];
	foreach ( $answers as $id => $answer ) { $results[ $id ] = [ 'post' => $valid, 'answer' => $answer, 'r' => $answer ]; }
	foreach ( [ 'order_mismatch' => [ 'ys_ecpay_renewal_order_id' => '502' ], 'nonce_invalid' => [ '_ys_ecpay_renewal_nonce' => 'bad' ], 'decision_invalid' => [ 'ys_ecpay_renewal_view' => 'no' ] ] as $code => $change ) {
		$results[ $code ] = [ 'post' => $change + $valid, 'answer' => [ 'ok' => true, 'code' => 'must_not_query', 'message' => '不該查詢。' ], 'r' => [ 'ok' => false, 'code' => $code, 'message' => $refusal_text[ $code ] ?? '' ] ];
	}
	// 查詢之後這張訂單的狀態：open＝還能查（續扣區塊照畫）；closed＝不能再查；bad-token＝快照不合格；gone＝重讀不到訂單。
	$token = str_repeat( 'a', 64 );
	$states = [
		'open' => [ 'fresh' => true, 'view' => [ 'eligible' => true, 'reason' => '', 'view_token' => $token ], 'quiet' => true, 'after' => true ],
		'closed' => [ 'fresh' => true, 'view' => [ 'eligible' => false, 'reason' => '這張訂單不能再查。', 'view_token' => '' ], 'quiet' => false, 'after' => false ],
		'bad-token' => [ 'fresh' => true, 'view' => [ 'eligible' => true, 'reason' => '', 'view_token' => 'not-a-token' ], 'quiet' => false, 'after' => false ],
		'gone' => [ 'fresh' => false, 'view' => [ 'eligible' => true, 'reason' => '', 'view_token' => $token ], 'quiet' => true, 'after' => false ],
	];
	$order = (object) [ 'id' => 501, 'status' => 'pending' ];
	$render = static function ( array $post, array $state, array $answer ) use ( $order, $capture ): string {
		$_POST = $post; Service::$answer = $answer; Service::$view = $state['view'];
		YSOrder::$fresh = $state['fresh'] ? (object) [ 'id' => 501, 'status' => 'pending' ] : null;
		return $capture( static fn () => EcpayRenewalAdmin::render( $order, 501 ) );
	};
	$href = admin_url( 'admin.php?page=ys-ec-orders&action=view&id=501' );
	// 重新開啟按鈕在重做頁與一般頁的 class 不同，每次照目前的頁面現畫。
	$button = static fn (): string => $capture( static fn () => YSAdminButtonPartial::render( [ 'label' => '重新開啟訂單頁核對最新狀態', 'href' => $href, 'variant' => 'secondary' ] ) );
	$box = static fn ( array $r ): string => $capture( static fn () => YSAdminNoticePartial::render( [ 'tone' => $r['ok'] ? 'success' : 'warning', 'text' => $r['message'], 'attrs' => [ 'data-ys-ecpay-renewal-result' => $r['code'] ] ] ) );
	$span = static fn ( array $r ): string => $capture( static fn () => YSAdminNoticePartial::feedback( [ 'tone' => $r['ok'] ? 'success' : 'danger', 'text' => $r['message'], 'attrs' => [ 'data-ys-ecpay-renewal-result' => $r['code'] ] ] ) );
	$line = static fn ( array $r ): string => $capture( static fn () => YSAdminNoticePartial::line( [ 'text' => $r['message'], 'tone' => 'danger' ] ) );

	/** 有浮出通知與原位紅字的核心：成功＝只有浮出通知資料＋重新開啟按鈕；失敗＝浮出通知資料＋原位一行紅字；都不出帶框。 */
	$judge_central = static function ( string $html, array $r, bool $open, string $baseline ) use ( $span, $line, $button, $href ): string {
		$xp = rr_dom( $html );
		if ( 0 !== $xp->query( rr_class( 'ysca-notice' ) )->length ) { return '有帶框'; }
		$feedbacks = $xp->query( '//*[@data-ysca-operation-feedback]' );
		if ( 1 !== $feedbacks->length ) { return '浮出通知資料不是剛好一則（' . $feedbacks->length . '）'; }
		$f = $feedbacks->item( 0 );
		if ( ! $f instanceof DOMElement || ! $f->hasAttribute( 'hidden' ) || ( $r['ok'] ? 'success' : 'danger' ) !== $f->getAttribute( 'data-ysca-operation-feedback' )
			|| ! $f->hasAttribute( 'data-ysca-operation-query' ) || '' !== $f->getAttribute( 'data-ysca-operation-query' )
			|| $r['code'] !== $f->getAttribute( 'data-ys-ecpay-renewal-result' ) || $r['message'] !== $f->textContent ) {
			return '浮出通知資料的語氣、網址鍵、結果碼或文字不對';
		}
		$lines = $xp->query( rr_class( 'ysca-notice-line' ) );
		$refresh = $xp->query( '//a[@href="' . $href . '"]' )->length;
		if ( $r['ok'] ) {
			if ( 0 !== $lines->length ) { return '成功卻有紅字'; }
			if ( 1 !== $refresh ) { return '重新開啟訂單頁的按鈕不是剛好一個'; }
			return $html === $span( $r ) . $button() . $baseline ? '' : '畫面不是「浮出通知資料＋重新開啟按鈕＋原本的續扣區塊」';
		}
		if ( 0 !== $refresh ) { return '失敗卻有重新開啟訂單頁的按鈕'; }
		if ( 1 !== $lines->length ) { return '紅字不是剛好一行（' . $lines->length . '）'; }
		$l = $lines->item( 0 );
		if ( ! $l instanceof DOMElement || 'alert' !== $l->getAttribute( 'role' ) || $r['message'] !== $l->textContent ) { return '紅字的朗讀屬性或文字不對'; }
		if ( ( $open ? 'section-top' : 'top' ) !== rr_slot( $xp, $l ) ) { return '紅字位置不對（' . ( rr_slot( $xp, $l ) ?? '其他' ) . '）'; }
		$rest = str_replace( $line( $r ), '', $html, $count );
		return 1 === $count && $rest === $span( $r ) . $baseline ? '' : '拿掉紅字後不是「浮出通知資料＋原本的續扣區塊」';
	};
	/** 沒有這兩個功能的核心：逐位元組照原本（帶框；成功另有重新開啟按鈕；之後照原本畫續扣區塊或不畫）。 */
	$judge_fallback = static function ( string $html, array $r, string $baseline ) use ( $box, $button ): string {
		$xp = rr_dom( $html );
		if ( 0 !== $xp->query( '//*[@data-ysca-operation-feedback]' )->length || 0 !== $xp->query( rr_class( 'ysca-notice-line' ) )->length ) {
			return '沒有這兩個功能的核心卻出現浮出通知資料或紅字';
		}
		return $html === $box( $r ) . ( $r['ok'] ? $button() : '' ) . $baseline ? '' : '畫面跟原本（帶框＋成功時的重新開啟按鈕＋原本的續扣區塊）不同';
	};
	/** 沒有送出查詢：不出任何提示；續扣區塊照訂單狀態畫或不畫。 */
	$judge_quiet = static function ( string $html, bool $section ): string {
		$xp = rr_dom( $html );
		if ( 0 !== $xp->query( rr_class( 'ysca-notice' ) )->length || 0 !== $xp->query( '//*[@data-ysca-operation-feedback]' )->length || 0 !== $xp->query( rr_class( 'ysca-notice-line' ) )->length ) {
			return '沒有送出查詢卻有提示';
		}
		return ( $section ? 1 : 0 ) === $xp->query( '//*[@data-ys-ecpay-renewal-admin="501"]' )->length ? '' : '續扣區塊有無不對';
	};
	$mutants = 0;
	/** 突變自證：原畫面通過、突變真的改到畫面、突變後判式不通過，三者都成立才算。 */
	$mutant = static function ( string $label, string $original, string $mutated, callable $judge ) use ( $check, &$mutants ): void {
		++$mutants;
		$reason = '' !== $judge( $original ) ? '原畫面就不通過' : ( $mutated === $original ? '改不動' : ( '' === $judge( $mutated ) ? '判式沒抓到' : '' ) );
		$check( '突變自證：' . $label, $reason );
	};

	echo 'RR_MODE ' . ( $without ? 'without-feedback' : 'feedback' ) . ' central=' . ( method_exists( YSAdminNoticePartial::class, 'feedback' ) && method_exists( YSAdminNoticePartial::class, 'line' ) ? '1' : '0' ) . "\n";
	foreach ( [ true, false ] as $kh ) {
		$GLOBALS['rr_kh'] = $kh; $k = $kh ? '重做頁' : '一般頁';
		$quiet = [];
		foreach ( $states as $name => $state ) {
			$quiet[ $name ] = $render( [], $state, [] );
			$check( "{$k}：沒有送出查詢（{$name}）不出提示", $judge_quiet( $quiet[ $name ], $state['quiet'] ) );
			echo 'RR_BYTES ' . $k . ':quiet:' . $name . ' ' . hash( 'sha256', $quiet[ $name ] ) . "\n";
		}
		$pages = [];
		foreach ( $results as $id => $case ) {
			foreach ( $states as $name => $state ) {
				$html = $render( $case['post'], $state, $case['answer'] );
				$baseline = $state['after'] ? $quiet['open'] : '';
				$pages[ $id ][ $name ] = $html;
				$reason = $without ? $judge_fallback( $html, $case['r'], $baseline ) : $judge_central( $html, $case['r'], $state['after'], $baseline );
				$check( "{$k}：{$id}（ok=" . ( $case['r']['ok'] ? 'true' : 'false' ) . "，查詢後 {$name}）", $reason );
				echo 'RR_BYTES ' . $k . ':' . $id . ':' . $name . ' ' . hash( 'sha256', $html ) . "\n";
			}
		}
		$first = static fn ( string $code ): string => (string) array_key_first( array_filter( $results, static fn ( array $case ): bool => $code === $case['r']['code'] ) );
		$ok_id = $first( 'ecpay_renewal_paid_recorded' ); $bad_id = $first( 'ecpay_renewal_query_unconfirmed' );
		$ok_r = $results[ $ok_id ]['r'] ?? [ 'ok' => true, 'code' => '', 'message' => '' ];
		$bad_r = $results[ $bad_id ]['r'] ?? [ 'ok' => false, 'code' => '', 'message' => '' ];
		$s = $pages[ $ok_id ]['open'] ?? ''; $f = $pages[ $bad_id ]['open'] ?? ''; $c = $pages[ $bad_id ]['closed'] ?? '';
		$b = $quiet['open'];
		$quiet_judge = static fn ( string $html ): string => $judge_quiet( $html, true );
		if ( $without ) {
			$ok_judge = static fn ( string $html ): string => $judge_fallback( $html, $ok_r, $b );
			$bad_judge = static fn ( string $html ): string => $judge_fallback( $html, $bad_r, $b );
			$old_box = $box( $bad_r );
			$mutant( "{$k}：退路把提示框改成紅色", $f, str_replace( 'ysca-notice--warning', 'ysca-notice--danger', $f ), $bad_judge );
			$mutant( "{$k}：退路多出浮出通知資料", $f, '<span hidden data-ysca-operation-feedback="danger" data-ysca-operation-query="">x</span>' . $f, $bad_judge );
			$mutant( "{$k}：退路成功時少了重新開啟按鈕", $s, str_replace( $button(), '', $s ), $ok_judge );
			$mutant( "{$k}：退路少了結果碼屬性", $f, str_replace( ' data-ys-ecpay-renewal-result="' . $bad_r['code'] . '"', '', $f ), $bad_judge );
			$mutant( "{$k}：退路把提示框移到續扣區塊後面", $f, str_starts_with( $f, $old_box ) ? substr( $f, strlen( $old_box ) ) . $old_box : $f, $bad_judge );
			$mutant( "{$k}：退路多出一行紅字", $f, '<div class="ysca-notice-line text-danger" role="alert">x</div>' . $f, $bad_judge );
			$mutant( "{$k}：沒有送出查詢卻有浮出通知資料", $b, '<span hidden data-ysca-operation-feedback="success" data-ysca-operation-query="">x</span>' . $b, $quiet_judge );
			continue;
		}
		$ok_judge = static fn ( string $html ): string => $judge_central( $html, $ok_r, true, $b );
		$bad_judge = static fn ( string $html ): string => $judge_central( $html, $bad_r, true, $b );
		$loose_judge = static fn ( string $html ): string => $judge_central( $html, $bad_r, false, '' );
		$ok_span = $span( $ok_r ); $bad_span = $span( $bad_r ); $bad_line = $line( $bad_r );
		$f_rest = str_starts_with( $f, $bad_span ) ? substr( $f, strlen( $bad_span ) ) : $f;
		$f_without_line = str_replace( $bad_line, '', $f_rest );
		$mutant( "{$k}：成功多出帶框", $s, $box( $ok_r ) . $s, $ok_judge );
		$mutant( "{$k}：成功少了重新開啟按鈕", $s, str_replace( $button(), '', $s ), $ok_judge );
		$mutant( "{$k}：成功的浮出通知改成失敗語氣", $s, str_replace( 'data-ysca-operation-feedback="success"', 'data-ysca-operation-feedback="danger"', $s ), $ok_judge );
		$mutant( "{$k}：成功的浮出通知帶了網址鍵", $s, str_replace( 'data-ysca-operation-query=""', 'data-ysca-operation-query="settings_error"', $s ), $ok_judge );
		$mutant( "{$k}：成功少了結果碼屬性", $s, str_replace( ' data-ys-ecpay-renewal-result="' . $ok_r['code'] . '"', '', $s ), $ok_judge );
		$mutant( "{$k}：成功多出紅字", $s, str_starts_with( $s, $ok_span ) ? $ok_span . $line( $ok_r ) . substr( $s, strlen( $ok_span ) ) : $s, $ok_judge );
		$mutant( "{$k}：失敗紅字移到續扣區塊外", $f, $bad_span . $bad_line . $f_without_line, $bad_judge );
		$mutant( "{$k}：失敗紅字移到查詢表單後面", $f, $bad_span . (string) preg_replace( '~</form>~', '</form>' . $bad_line, $f_without_line, 1 ), $bad_judge );
		$mutant( "{$k}：失敗少了紅字", $f, str_replace( $bad_line, '', $f ), $bad_judge );
		$mutant( "{$k}：失敗紅字出現兩行", $f, str_replace( $bad_line, $bad_line . $bad_line, $f ), $bad_judge );
		$mutant( "{$k}：失敗紅字不會立即朗讀", $f, str_replace( ' role="alert"', '', $f ), $bad_judge );
		$mutant( "{$k}：失敗的浮出通知改成成功語氣", $f, str_replace( 'data-ysca-operation-feedback="danger"', 'data-ysca-operation-feedback="success"', $f ), $bad_judge );
		$mutant( "{$k}：失敗多出帶框", $f, $box( $bad_r ) . $f, $bad_judge );
		$mutant( "{$k}：失敗多出重新開啟按鈕", $f, str_replace( $bad_span, $bad_span . $button(), $f ), $bad_judge );
		$mutant( "{$k}：不能再查的訂單少了紅字", $c, str_replace( $bad_line, '', $c ), $loose_judge );
		$mutant( "{$k}：不能再查的訂單紅字排到浮出通知資料前面", $c, $bad_line . $bad_span, $loose_judge );
		$mutant( "{$k}：不能再查的訂單紅字被包進別的區塊", $c, $bad_span . '<div>' . $bad_line . '</div>', $loose_judge );
		$mutant( "{$k}：沒有送出查詢卻有浮出通知資料", $b, $ok_span . $b, $quiet_judge );
	}
	echo "RR_NOTICE_MUTANTS {$mutants}\n";
	echo "RESULT {$pass} PASS / {$fail} FAIL\n";
	exit( $fail > 0 ? 1 : 0 );
}
