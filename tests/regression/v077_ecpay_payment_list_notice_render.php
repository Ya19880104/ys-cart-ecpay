<?php
/**
 * 離線核對綠界設定頁的付款方式清單錯誤提示。用法：PHP 本檔 core2-native|core3 核心匯出根 [外掛根]。
 *
 * 整合改寫（CTRL1015-ADDON-ECPAY-INTEG-1206，R3 裁定付款清單取解析線 27db9384）：候選線原本核
 * 「付款方式清單資料異常」警告、前往金流設置連結、ys_ec_ecpay_payment_list_unavailable 快照欄位與
 * payment_switches_not_saved 存檔結果，這些在整合後都已移除。改核解析線的行為在兩種畫面都成立
 * （core2-native＝舊樣板 ecpay-settings.php；core3＝Khamba 樣板 ecpay-settings-kh.php）：
 *   - 清單格式不正確（malformed）與讀不到（read-error）時，四個分頁都顯示一則對應的危險提示；
 *   - 缺列、空字串、SQL NULL、[]、合法清單都不提示；
 *   - 付款頁開關：清單未設定、空、壞或讀不到時照旗標；合法清單時清單外的方式不勾；
 *   - 存檔回跳：settings_error 與讀取時偵測到的錯誤同碼只顯示一次，不同碼各顯示一次；物流頁照常顯示已儲存。
 * 候選線的快照警告、修復連結與隱藏欄位不得殘留。
 */
declare( strict_types=1 );

$mode = $argv[1] ?? '';
if ( ! in_array( $mode, [ 'core2-native', 'core3' ], true ) || ! is_dir( ( $argv[2] ?? '' ) . '/src/Admin/Partials' ) ) {
	fwrite( STDERR, "Usage: PHP v077_ecpay_payment_list_notice_render.php core2-native|core3 CORE_ROOT [ADDON_ROOT]\n" );
	exit( 2 );
}
$argv[4] = 'payment-list-notice';
ob_start();
require dirname( __DIR__ ) . '/fixtures/unify_a9_render.php';
$result = json_decode( (string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR );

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
// 舊樣板在沒有核心 Partials 時輸出 ys-ec-notice-error；Khamba 樣板一律走核心 Notice（danger）。
$danger_class = 'core3' === $mode ? 'ysca-notice--danger' : 'ys-ec-notice-error';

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
}
echo "RESULT pass={$pass} fail={$fail}\n";
exit( $fail === 0 ? 0 : 1 );
