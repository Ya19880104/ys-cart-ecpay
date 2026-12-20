<?php
/**
 * 離線核對綠界設定頁的付款方式清單錯誤提示。用法：PHP 本檔 core2-native|core3 核心匯出根 [外掛根]。
 *
 * 整合改寫（付款清單整合，R3 裁定付款清單取解析線 27db9384）：候選線原本核
 * 「付款方式清單資料異常」警告、前往金流設置連結、ys_ec_ecpay_payment_list_unavailable 快照欄位與
 * payment_switches_not_saved 存檔結果，這些在整合後都已移除。改核解析線的行為在兩種畫面都成立
 * （core2-native＝舊樣板 ecpay-settings.php；core3＝Khamba 樣板 ecpay-settings-kh.php）：
 *   - 清單格式不正確（malformed）與讀不到（read-error）時，四個分頁都顯示一則對應的危險提示；
 *   - 缺列、空字串、SQL NULL、[]、合法清單都不提示；
 *   - 付款頁開關：清單未設定、空、壞或讀不到時照旗標；合法清單時清單外的方式不勾；
 *   - 存檔回跳：settings_error 與讀取時偵測到的錯誤同碼只顯示一次，不同碼各顯示一次；物流頁照常顯示已儲存。
 * 候選線的快照警告、修復連結與隱藏欄位不得殘留。
 *
 * 2026-12-20（設定頁存檔提示改版）：核心有中央浮出通知與原位紅字（YSAdminNoticePartial::feedback、line）時，Khamba 樣板的錯誤改成
 * 原位紅字：讀取時偵測到的清單錯誤只有紅字、不跳浮出通知（頁面狀態，網址上沒有鍵可清，重新整理會一直跳）；存檔回跳的錯誤另有浮出通知
 * （清 settings_error 鍵）；已儲存只有浮出通知（清 updated 鍵）、沒有帶框。紅字在付款頁（供應商啟用）放「金流方式」段落開頭，其他分頁或
 * 供應商沒啟用時放表單內容最上方。加 without-feedback 參數（只限 core3）時藏起核心這兩個方法，核退路照舊。
 */
declare( strict_types=1 );

$mode = $argv[1] ?? '';
$without_feedback = false;
$flag_at = array_search( 'without-feedback', $argv, true );
if ( false !== $flag_at && $flag_at >= 3 ) {
	unset( $argv[ $flag_at ] );
	$argv = array_values( $argv );
	$without_feedback = true;
	$GLOBALS['a9_without_feedback'] = true;
}
if ( ! in_array( $mode, [ 'core2-native', 'core3' ], true ) || ! is_dir( ( $argv[2] ?? '' ) . '/src/Admin/Partials' ) || ( $without_feedback && 'core3' !== $mode ) ) {
	fwrite( STDERR, "Usage: PHP v077_ecpay_payment_list_notice_render.php core2-native|core3 CORE_ROOT [ADDON_ROOT] [without-feedback（只限 core3）]\n" );
	exit( 2 );
}
$addon_root = $argv[3] ?? dirname( __DIR__, 2 );
$argv[4] = 'payment-list-notice';
ob_start();
require dirname( __DIR__ ) . '/fixtures/unify_a9_render.php';
$result = json_decode( (string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR );
require_once dirname( __DIR__ ) . '/fixtures/kh_notice_judge.php';

$pass = 0;
$fail = 0;
function ecpay_notice_check( string $label, bool $ok ): void {
	global $pass, $fail;
	if ( $ok ) {
		++$pass;
		echo "PASS {$label}\n";
		return;
	}
	++$fail;
	echo "FAIL {$label}\n";
}
function ecpay_notice_xpath( string $html ): DOMXPath {
	$doc = new DOMDocument();
	$use_errors = libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET );
	libxml_clear_errors();
	libxml_use_internal_errors( $use_errors );
	return new DOMXPath( $doc );
}

const ECPAY_NOTICE_TEXTS = [
	'payment_list_malformed'   => '付款方式清單的資料格式不正確',
	'payment_list_read_failed' => '這次沒有讀到付款方式清單',
];
$notice_class = 'YangSheep\\Ecommerce\\Admin\\Partials\\YSAdminNoticePartial';
$central = 'core3' === $mode && method_exists( $notice_class, 'feedback' ) && method_exists( $notice_class, 'line' );
if ( 'core3' === $mode ) {
	$notice_source = (string) file_get_contents( $argv[2] . '/src/Admin/Partials/YSAdminNoticePartial.php' );
	ecpay_notice_check( 'core under test ' . ( $central ? 'has' : 'has no' ) . ' feedback/line, as requested', $without_feedback
		? ! $central && class_exists( $notice_class, false )
		: $central === ( str_contains( $notice_source, 'public static function feedback(' ) && str_contains( $notice_source, 'public static function line(' ) ) );
}
// 舊樣板在沒有核心 Partials 時輸出 ys-ec-notice-error；Khamba 樣板走核心 Notice：核心有原位紅字時是 ysca-notice-line，沒有時是帶框的 danger。
$danger_class = 'core3' === $mode ? ( $central ? 'ysca-notice-line' : 'ysca-notice--danger' ) : 'ys-ec-notice-error';
$messages = require $addon_root . '/templates/admin/ecpay-settings-errors.php';

/**
 * 核心有中央浮出通知與原位紅字時的畫法：每個錯誤碼的紅字一行、位置對；浮出通知只給存檔回跳的那一碼（清 settings_error）；
 * 已儲存只有浮出通知（清 updated）；沒有任何帶框提示。
 *
 * @param array<string,int> $lines  每個錯誤碼應有幾行紅字。
 * @param array<string,int> $toasts 每個錯誤碼應有幾個危險浮出通知。
 */
function ecpay_notice_central_ok( string $html, array $lines, array $toasts, bool $saved, string $slot, array $messages ): bool {
	$xpath = ecpay_notice_xpath( $html );
	$found_lines = kh_notice_lines( $xpath );
	$found_toasts = kh_notice_feedbacks( $xpath );
	if ( count( $found_lines ) !== array_sum( $lines ) || count( $found_toasts ) !== array_sum( $toasts ) + (int) $saved
		|| 0 !== kh_notice_boxes( $xpath, 'danger' ) || 0 !== kh_notice_boxes( $xpath, 'success' ) ) {
		return false;
	}
	foreach ( $lines as $code => $count ) {
		$matched = array_filter( $found_lines, static fn ( DOMElement $line ): bool => kh_notice_line_is( $line, $messages[ $code ] ) && $slot === kh_notice_slot( $xpath, $line ) );
		if ( count( $matched ) !== $count ) {
			return false;
		}
	}
	foreach ( $toasts as $code => $count ) {
		if ( count( array_filter( $found_toasts, static fn ( DOMElement $toast ): bool => kh_notice_feedback_is( $toast, 'danger', 'settings_error', $messages[ $code ] ) ) ) !== $count ) {
			return false;
		}
	}
	return ! $saved || 1 === count( array_filter( $found_toasts, static fn ( DOMElement $toast ): bool => kh_notice_feedback_is( $toast, 'success', 'updated', '綠界設定已儲存。' ) ) );
}

/**
 * 每個錯誤碼在畫面上出現幾則危險提示（以提示元件的 class 與文案一起認）。
 *
 * @return array<string,int>
 */
function ecpay_notice_counts( DOMXPath $xpath, string $danger_class ): array {
	$counts = [];
	foreach ( ECPAY_NOTICE_TEXTS as $code => $text ) {
		$counts[ $code ] = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " ' . $danger_class . ' ") and contains(normalize-space(.), "' . $text . '")]' )->length;
	}
	return $counts;
}
function ecpay_notice_no_candidate_remnants( DOMXPath $xpath, string $html ): bool {
	return 0 === $xpath->query( '//*[@id="ys-ec-ecpay-payment-list-warning"]' )->length
		&& 0 === $xpath->query( '//input[@name="ys_ec_ecpay_payment_list_unavailable"]' )->length
		&& 0 === $xpath->query( '//a[normalize-space(.)="前往金流設置"]' )->length
		&& ! str_contains( $html, '付款方式清單資料異常' )
		&& ! str_contains( $html, '這次付款方式沒有儲存' );
}

ecpay_notice_check( 'fixture covers the seven list states and four tabs for both provider states', count( $result['rows'] ) === 56 );
$expected_by_case = [
	'missing'      => [],
	'legacy-empty' => [],
	'empty-list'   => [],
	'valid-list'   => [],
	'malformed'    => [ 'payment_list_malformed' ],
	'sql-null'     => [],
	'read-error'   => [ 'payment_list_read_failed' ],
];
foreach ( $result['rows'] as $row ) {
	$case = $row['case'];
	$tab = $row['tab'];
	$html = $row['page'];
	$id = $mode . ':' . $case . ':' . (int) $row['enabled'] . ':' . $tab;
	$xpath = ecpay_notice_xpath( $html );
	$expected = array_fill_keys( array_keys( ECPAY_NOTICE_TEXTS ), 0 );
	foreach ( $expected_by_case[ $case ] as $code ) {
		$expected[ $code ] = 1;
	}
	ecpay_notice_check( $id . ' list error notices match the parse-line reading on every tab', $expected === ecpay_notice_counts( $xpath, $danger_class ) );
	if ( 'core3' === $mode ) {
		ecpay_notice_check( $id . ' each list error notice carries the alert role', $xpath->query( '//*[@role="alert"]' )->length === array_sum( $expected ) );
	}
	ecpay_notice_check( $id . ' no candidate snapshot warning, repair link or hidden marker remains', ecpay_notice_no_candidate_remnants( $xpath, $html ) );
	if ( $central ) {
		// 讀取時偵測到的清單錯誤是頁面狀態：只有原位紅字，不跳浮出通知。
		$slot = 'payment' === $tab && $row['enabled'] ? '金流方式' : '';
		ecpay_notice_check( $id . ' read-time list errors are a red line at ' . ( '' === $slot ? 'the form top' : $slot ) . ' without toast or box', ecpay_notice_central_ok( $html, array_filter( $expected ), [], false, $slot, $messages ) );
	} elseif ( 'core3' === $mode ) {
		ecpay_notice_check( $id . ' core without feedback/line keeps the old boxes only', ! str_contains( $html, 'data-ysca-operation-feedback' ) && ! str_contains( $html, 'ysca-notice-line' ) );
	}
	if ( [] === $expected_by_case[ $case ] ) {
		echo 'LEGAL-BYTES ' . $id . ' ' . strlen( $html ) . ' ' . hash( 'sha256', $html ) . "\n";
	}

	if ( 'payment' === $tab ) {
		$exact_checks = true;
		foreach ( $result['payment_aliases'] as $alias ) {
			$inputs = $xpath->query( '//input[@name="ys_ec_ecpay_' . $alias . '_enabled"][@type="checkbox"]' );
			// 夾具的旗標全開：只有合法清單時，清單外的方式不勾。
			$is_checked = 'valid-list' !== $case || 'credit' === $alias;
			if ( $inputs->length !== 1 || $inputs->item( 0 )->hasAttribute( 'checked' ) !== $is_checked ) {
				$exact_checks = false;
			}
		}
		ecpay_notice_check( $id . ' payment switches follow the flags unless a lawful list narrows them', $exact_checks );
	}
}

$save_outcomes = $result['save_outcomes'];
// 核心有中央浮出通知時：危險浮出通知只給存檔回跳的那一碼（讀取時偵測到的不跳）；存檔回跳都是供應商啟用，付款頁的紅字在「金流方式」開頭，物流頁在表單內容最上方。
$outcome_toasts = [
	'payment-malformed-redirect'          => [ 'payment_list_malformed' => 1 ],
	'payment-read-failed-redirect'        => [ 'payment_list_read_failed' => 1 ],
	'payment-recovered-after-malformed'   => [ 'payment_list_malformed' => 1 ],
	'malformed-redirect-while-read-error' => [ 'payment_list_malformed' => 1 ],
	'payment-saved'                       => [],
	'shipping-saved-list-still-malformed' => [],
];
$outcome_slots = array_fill_keys( array_keys( $outcome_toasts ), '金流方式' );
$outcome_slots['shipping-saved-list-still-malformed'] = '';
foreach ( [
	// 回跳碼與讀取時偵測到的錯誤同碼：只顯示一則。
	'payment-malformed-redirect'        => [ [ 'payment_list_malformed' => 1, 'payment_list_read_failed' => 0 ], false ],
	'payment-read-failed-redirect'      => [ [ 'payment_list_malformed' => 0, 'payment_list_read_failed' => 1 ], false ],
	// 清單已修好：回跳碼照舊顯示一次，讀取時不再另報。
	'payment-recovered-after-malformed' => [ [ 'payment_list_malformed' => 1, 'payment_list_read_failed' => 0 ], false ],
	// 不同碼各顯示一次。
	'malformed-redirect-while-read-error' => [ [ 'payment_list_malformed' => 1, 'payment_list_read_failed' => 1 ], false ],
	'payment-saved'                     => [ [ 'payment_list_malformed' => 0, 'payment_list_read_failed' => 0 ], true ],
	// 物流頁不受付款清單影響，照常顯示已儲存；清單仍壞，提示照常出現。
	'shipping-saved-list-still-malformed' => [ [ 'payment_list_malformed' => 1, 'payment_list_read_failed' => 0 ], true ],
] as $id => [ $expected_counts, $expected_success ] ) {
	$html = $save_outcomes[ $id ];
	$xpath = ecpay_notice_xpath( $html );
	$alerts_ok = 'core3' !== $mode || $xpath->query( '//*[@role="alert"]' )->length === array_sum( $expected_counts );
	ecpay_notice_check( $mode . ':' . $id . ' save outcome shows each payment-list error once and keeps the saved notice', $expected_counts === ecpay_notice_counts( $xpath, $danger_class )
		&& $alerts_ok && $expected_success === str_contains( $html, '綠界設定已儲存。' ) && ecpay_notice_no_candidate_remnants( $xpath, $html ) );
	if ( $central ) {
		ecpay_notice_check( $mode . ':' . $id . ' save outcome: toast only for the redirected code, red lines in place, no box', ecpay_notice_central_ok( $html, array_filter( $expected_counts ), $outcome_toasts[ $id ], $expected_success, $outcome_slots[ $id ], $messages ) );
	} elseif ( 'core3' === $mode ) {
		ecpay_notice_check( $mode . ':' . $id . ' core without feedback/line keeps the old boxes only', ! str_contains( $html, 'data-ysca-operation-feedback' ) && ! str_contains( $html, 'ysca-notice-line' ) );
	}
}
if ( $central ) {
	// 突變自證：實際畫面改壞一處，判讀一定要不過；改不動也算不過。
	$mutants = 0;
	$mutant = static function ( string $label, string $original, string $mutated, callable $judge ) use ( &$mutants ): void {
		++$mutants;
		ecpay_notice_check( 'mutation:' . $label, $mutated !== $original && ! $judge( $mutated ) );
	};
	$draw = static fn ( string $method, array $args ): string => kh_notice_capture( static fn () => $notice_class::$method( $args ) );
	$malformed = $messages['payment_list_malformed'];
	$html = $save_outcomes['payment-malformed-redirect'];
	$judge = static fn ( string $h ): bool => ecpay_notice_central_ok( $h, [ 'payment_list_malformed' => 1 ], [ 'payment_list_malformed' => 1 ], false, '金流方式', $messages );
	$mutant( 'payment-malformed-redirect:red line removed', $html, str_replace( $draw( 'line', [ 'text' => $malformed, 'tone' => 'danger' ] ), '', $html ), $judge );
	$mutant( 'payment-malformed-redirect:toast clears the wrong query key', $html, str_replace( 'data-ysca-operation-query="settings_error"', 'data-ysca-operation-query="settings-error"', $html ), $judge );
	$toast = $draw( 'feedback', [ 'text' => $malformed, 'tone' => 'danger', 'query_keys' => [ 'settings_error' ] ] );
	$mutant( 'payment-malformed-redirect:boxed notice added back', $html, str_replace( $toast, $draw( 'render', [ 'text' => $malformed, 'tone' => 'danger', 'attrs' => [ 'role' => 'alert' ] ] ) . $toast, $html ), $judge );
	$html = $save_outcomes['malformed-redirect-while-read-error'];
	$read_failed = $messages['payment_list_read_failed'];
	$mutant( 'malformed-redirect-while-read-error:read-time error also toasts', $html, str_replace( $draw( 'line', [ 'text' => $read_failed, 'tone' => 'danger' ] ), $draw( 'feedback', [ 'text' => $read_failed, 'tone' => 'danger', 'query_keys' => [ 'settings_error' ] ] ) . $draw( 'line', [ 'text' => $read_failed, 'tone' => 'danger' ] ), $html ),
		static fn ( string $h ): bool => ecpay_notice_central_ok( $h, [ 'payment_list_malformed' => 1, 'payment_list_read_failed' => 1 ], [ 'payment_list_malformed' => 1 ], false, '金流方式', $messages ) );
	$html = $save_outcomes['payment-saved'];
	$saved = static fn ( string $h ): bool => ecpay_notice_central_ok( $h, [], [], true, '金流方式', $messages );
	$toast = $draw( 'feedback', [ 'text' => '綠界設定已儲存。', 'tone' => 'success', 'query_keys' => [ 'updated' ] ] );
	$mutant( 'payment-saved:boxed notice added back', $html, str_replace( $toast, $draw( 'render', [ 'text' => '綠界設定已儲存。', 'tone' => 'success', 'attrs' => [ 'role' => 'status' ] ] ) . $toast, $html ), $saved );
	$mutant( 'payment-saved:toast clears the wrong query key', $html, str_replace( 'data-ysca-operation-query="updated"', 'data-ysca-operation-query="update"', $html ), $saved );
	foreach ( $result['rows'] as $row ) {
		if ( 'malformed' === $row['case'] && 'payment' === $row['tab'] && $row['enabled'] ) {
			++$mutants;
			ecpay_notice_check( 'mutation:' . $mode . ':malformed:1:payment red line expected at the form top', ! ecpay_notice_central_ok( $row['page'], [ 'payment_list_malformed' => 1 ], [], false, '', $messages ) );
		}
	}
	ecpay_notice_check( 'mutation self-proof ran ' . $mutants . ' mutants', 7 === $mutants );
	echo "V077_MUTANTS {$mutants}\n";
}
echo "RESULT pass={$pass} fail={$fail}\n";
exit( $fail === 0 ? 0 : 1 );
