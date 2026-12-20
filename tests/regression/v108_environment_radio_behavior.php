<?php
/**
 * 執行環境改成兩個選項「正式環境」「測試環境」（重做頁三組：金流、B2C 超商／宅配、C2C 店到店）。
 *
 * 用真的核心原始碼渲染真的設定控制器與重做頁樣板（tests/fixtures/unify_a9_render.php 的離線替身），三種核心各畫一次（子程序 -n）：
 * - 有能力名 field.radio_inline 的核心（YSAdminUi::supports( 'field.radio_inline' ) 為真）：群組容器 d-flex flex-wrap column-gap-4 row-gap-2，
 *   每個有灰字的選項都輸出 div.form-text.ysca-radio-note（id＝{選項 id}-note，input 的 aria-describedby 指它），由核心樣式依勾選狀態顯示；
 * - 3.0.5（有 supports()、沒有這個能力名、沒有 Field::kh_switch）：欄位元件只收 ysca- 開頭的 class（Bootstrap 工具類會被丟掉），
 *   群組照核心原樣 vstack gap-2，灰字是選項的 description（div.form-text，id＝{選項 id}-desc，input 的 aria-describedby 指它），只有選到的那一項有；
 * - 有 supports()、有 Field::kh_switch、但還沒有這個能力名的核心：看能力名，所以畫法同 3.0.5。只看 kh_switch 的判斷在這種核心會畫成並排，
 *   這一組就是用來分辨兩種判斷的。
 * 三種都核：兩個 radio（name 同原本、value 0／1、checked 跟存值、id 是 {欄位 id}-0／-1），沒有開關（role=switch）；標題、灰字、說明句；
 * 灰字只在「測試環境」選項（金流、B2C、C2C 三組都一樣），「正式環境」沒有灰字，整頁不出現「目前為正式環境」；重做頁不再有「測試模式」。
 * 第一個子程序另核：舊樣板（核心 2.x 用）跟基底 91f00e4 的 git 物件逐位元組相同；
 * 存檔看值：只有剛好是字串 '1' 存 '1'；'0'、沒送、空字串、' 1'、'1 '、'true'、'on'、陣列 ['1'] 都存 '0'；勾「清除此組憑證」照舊整組清空。
 * 渲染器的 sanitize_text_field() 照 WordPress 去頭尾空白，所以「先 sanitize_text_field 再比」的存法在這裡會被 ' 1'、'1 ' 抓到。
 * 渲染器的自動載入照正式環境，method_exists 觸發的載入也會從受測核心載 YSAdminUi；子程序另核 YSAdminUi 真的從受測核心載入、能力查詢的結果符合該核心。
 * 每組判式都拿改壞的輸入跑一次，要紅。
 *
 * Run: php -n tests/regression/v108_environment_radio_behavior.php <有能力名的核心原始碼根> <3.0.5 核心原始碼根> <有 kh_switch、沒有能力名的核心原始碼根>
 */
declare( strict_types = 1 );

use YangSheep\Ecommerce\Admin\Partials\YSAdminFieldPartial;
use YangSheep\Ecommerce\Admin\Ui\YSAdminUi;
use YangSheep\YSCartEcpay\Admin\EcpaySettings;
use YangSheep\YSCartEcpay\Support\Settings;

const V108_TEST_NOTE   = '目前為測試環境：交易送往 payment-stage.ecpay.com.tw，不會真的扣款。請填綠界提供的測試商店代號與金鑰。';
// 金流「正式環境」原本的灰字；已拿掉（跟核心自己的金流設定頁一樣只在測試環境出灰字），重做頁不能再出現，也不能有「目前為正式環境」。
const V108_LIVE_NOTE   = '目前為正式環境：交易送往 payment.ecpay.com.tw，會真實扣款。請確認填的是綠界核發的正式商店代號與金鑰。';
const V108_LIVE_PREFIX = '目前為正式環境';
const V108_SHIP_NOTE   = '目前為測試環境，不會建立實際託運單。';
const V108_SHARED_LINE = '共用此組的物流會一起套用上方金流的執行環境與商店設定。';
const V108_CLEAR_LINE  = '勾選並儲存後，清除此組的執行環境與商店設定。';
// 舊樣板 templates/admin/ecpay-settings.php 在基底 91f00e4 的 git 物件（git rev-parse 91f00e4:templates/admin/ecpay-settings.php）。
const V108_LEGACY_BLOB = 'd96f7c92789090008a39d6a1a58c9e139f5bcd1e';
const V108_GROUPS      = [
	'payment'            => [ 'title' => '金流執行環境', 'notes' => [ '1' => V108_TEST_NOTE ] ],
	'logistics_b2c_home' => [ 'title' => 'B2C 超商／宅配 — 執行環境', 'notes' => [ '1' => V108_SHIP_NOTE ] ],
	'logistics_c2c'      => [ 'title' => 'C2C 店到店 — 執行環境', 'notes' => [ '1' => V108_SHIP_NOTE ] ],
];
const V108_CONTAINER   = [ 'inline' => 'd-flex flex-wrap column-gap-4 row-gap-2', 'stacked' => 'vstack gap-2' ];
const V108_OPTION_TEXT = [ '0' => '正式環境', '1' => '測試環境' ];
// 三種核心依命令列順序；值是該核心應有的畫法。
const V108_CORES       = [ 'radio-inline-core' => 'inline', 'core-305' => 'stacked', 'switch-only-core' => 'stacked' ];

$v108_root = dirname( __DIR__, 2 );

if ( '--child' !== ( $argv[1] ?? '' ) ) {
	// ── 父程序：核三種核心的條件，各開一個子程序畫，彙總結果。
	$v108_paths = array_combine( array_keys( V108_CORES ), array_slice( array_pad( $argv, 4, '' ), 1, 3 ) );
	$v108_src   = static fn ( string $core, string $file ): string => (string) file_get_contents( $core . '/src/Admin/' . $file );
	foreach ( $v108_paths as $core ) {
		if ( ! is_file( $core . '/src/Admin/Partials/YSAdminFieldPartial.php' ) || ! is_file( $core . '/src/Admin/Ui/YSAdminUi.php' ) ) {
			fwrite( STDERR, "HOST_GATE: usage: php -n v108_environment_radio_behavior.php <core with field.radio_inline> <3.0.5 core> <core with Field::kh_switch but without field.radio_inline>\n" );
			exit( 2 );
		}
	}
	$v108_switch   = static fn ( string $core ): bool => str_contains( $v108_src( $core, 'Partials/YSAdminFieldPartial.php' ), 'function kh_switch(' );
	$v108_supports = static fn ( string $core ): bool => str_contains( $v108_src( $core, 'Ui/YSAdminUi.php' ), 'public static function supports(' );
	$v108_cap      = static fn ( string $core ): bool => 1 === preg_match( "/'field\\.radio_inline'\\s*=>\\s*true/", $v108_src( $core, 'Ui/YSAdminUi.php' ) );
	[ $v108_inline_core, $v108_305_core, $v108_switch_core ] = array_values( $v108_paths );
	if ( ! $v108_cap( $v108_inline_core ) || ! $v108_supports( $v108_inline_core )
		|| $v108_cap( $v108_305_core ) || $v108_switch( $v108_305_core ) || ! $v108_supports( $v108_305_core )
		|| $v108_cap( $v108_switch_core ) || ! $v108_switch( $v108_switch_core ) || ! $v108_supports( $v108_switch_core ) ) {
		fwrite( STDERR, "HOST_GATE: core 1 must declare field.radio_inline; core 2 (3.0.5) must have supports() but neither the capability nor Field::kh_switch; core 3 must have supports() and Field::kh_switch but not the capability.\n" );
		exit( 2 );
	}
	$v108_total = [ 0, 0 ];
	foreach ( $v108_paths as $label => $core ) {
		$out = (string) tempnam( sys_get_temp_dir(), 'v108' );
		$err = (string) tempnam( sys_get_temp_dir(), 'v108' );
		$cmd = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), '-d', 'extension_dir=' . ini_get( 'extension_dir' ) ];
		foreach ( [ 'mbstring', 'openssl' ] as $extension ) {
			if ( extension_loaded( $extension ) ) {
				array_push( $cmd, '-d', 'extension=' . $extension );
			}
		}
		array_push( $cmd, __FILE__, '--child', $label, $core );
		$process = proc_open( $cmd, [ 1 => [ 'file', $out, 'w' ], 2 => [ 'file', $err, 'w' ] ], $pipes );
		$rc      = is_resource( $process ) ? proc_close( $process ) : -1;
		$stdout  = (string) file_get_contents( $out );
		$stderr  = (string) file_get_contents( $err );
		unlink( $out );
		unlink( $err );
		echo $stdout;
		$counted = 1 === preg_match( '/^V108_CHILD (\d+) PASS \/ (\d+) FAIL$/m', $stdout, $m );
		$clean   = $counted && '' === $stderr && ( 0 === (int) $m[2] ? 0 === $rc : 1 === $rc );
		$v108_total[0] += $counted ? (int) $m[1] : 0;
		$v108_total[1] += $counted ? (int) $m[2] : 0;
		if ( $clean ) {
			++$v108_total[0];
			echo "PASS {$label}: child process ran and reported its own result\n";
		} else {
			++$v108_total[1];
			echo "FAIL {$label}: child process -- " . json_encode( [ 'rc' => $rc, 'stderr' => substr( $stderr, 0, 600 ) ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
		}
	}
	echo "\nRESULT {$v108_total[0]} PASS / {$v108_total[1]} FAIL\n";
	exit( $v108_total[1] > 0 ? 1 : 0 );
}

// ── 子程序：畫一種核心。
$v108_label = (string) ( $argv[2] ?? '' );
$v108_core  = (string) ( $argv[3] ?? '' );
if ( ! isset( V108_CORES[ $v108_label ] ) || ! is_dir( $v108_core . '/src/Admin/Partials' ) ) {
	fwrite( STDERR, "HOST_GATE: child needs a known core label and a core source root\n" );
	exit( 2 );
}
$v108_mode = V108_CORES[ $v108_label ];

// 真控制器＋真核心 Partials 的離線渲染器（只讀設定替身，不開資料庫）；它最後輸出的 32 格 JSON 只用來確認渲染器真的跑過。
$argv = [ __FILE__, 'core3', $v108_core, $v108_root ];
ob_start();
require dirname( __DIR__ ) . '/fixtures/unify_a9_render.php';
$v108_base = json_decode( (string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR );

$v108_pass = 0;
$v108_fail = 0;
function v108_check( string $label, bool $ok, mixed $context = null ): void {
	global $v108_pass, $v108_fail, $v108_label;
	$label = $v108_label . ':' . $label;
	if ( $ok ) {
		++$v108_pass;
		echo "PASS {$label}\n";
		return;
	}
	++$v108_fail;
	echo "FAIL {$label} -- " . json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
}

/** @return array<string,array<string,string>> */
function v108_keys(): array {
	return [ 'payment' => Settings::PAYMENT_KEYS, 'logistics_b2c_home' => Settings::LOGISTICS_B2C_HOME_KEYS, 'logistics_c2c' => Settings::LOGISTICS_C2C_KEYS ];
}

/**
 * 用真控制器渲染重做頁 API 分頁；$tests 沒列的組不存執行環境（讀到預設＝測試）。
 *
 * @param array<string,string> $tests
 */
function v108_render( array $tests ): string {
	$settings = [ Settings::ENABLED => '1', Settings::HOME_CREDENTIAL_FAMILY => 'b2c_home' ];
	foreach ( Settings::LOGISTICS_SOURCE_KEYS as $key ) {
		$settings[ $key ] = 'separate';
	}
	foreach ( v108_keys() as $prefix => $keys ) {
		foreach ( $keys as $name => $key ) {
			if ( 'test_mode' === $name ) {
				if ( isset( $tests[ $prefix ] ) ) {
					$settings[ $key ] = $tests[ $prefix ];
				}
				continue;
			}
			$settings[ $key ] = 'merchant_id' === $name ? 'fixture-mid' : 'SAVED-SECRET-NEVER-EMIT';
		}
	}
	foreach ( array_values( Settings::method_keys() ) as $index => $key ) {
		$settings[ $key ] = $index % 2 ? '0' : '1';
	}
	$GLOBALS['a9_settings']     = $settings;
	$GLOBALS['a9_core_enabled'] = true;
	$GLOBALS['a9_crash']        = false;
	$GLOBALS['a9_enqueues']     = [];
	$_GET                       = [ 'page' => 'ys-provider-ecpay', 'tab' => 'api' ];
	ob_start();
	EcpaySettings::render_page();
	return (string) ob_get_clean();
}

function v108_dom( string $html ): DOMXPath {
	$document = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	return new DOMXPath( $document );
}

function v108_class( DOMElement $node ): string {
	return trim( (string) preg_replace( '/\s+/', ' ', $node->getAttribute( 'class' ) ) );
}

/**
 * 一組執行環境欄位的事實；回傳不符合的項目（空陣列＝全部符合）。
 *
 * @return list<string>
 */
function v108_group_faults( string $html, string $prefix, string $expected, string $mode ): array {
	$spec   = V108_GROUPS[ $prefix ];
	$xp     = v108_dom( $html );
	$name   = 'ys_ec_ecpay_' . $prefix . '_test_mode';
	$for    = str_replace( '_', '-', $name );
	$inputs = [];
	foreach ( $xp->query( '//*[@name="' . $name . '"]' ) as $node ) {
		$inputs[] = $node;
	}
	if ( 2 !== count( $inputs ) ) {
		return [ 'expected 2 controls, got ' . count( $inputs ) ];
	}
	$faults  = [];
	$checked = [];
	foreach ( [ '0', '1' ] as $index => $value ) {
		$input = $inputs[ $index ];
		$id    = $for . '-' . $index;
		if ( ! $input instanceof DOMElement || 'input' !== $input->nodeName || 'radio' !== $input->getAttribute( 'type' ) ) {
			$faults[] = "option {$value} is not a radio";
			continue;
		}
		if ( $value !== $input->getAttribute( 'value' ) || $id !== $input->getAttribute( 'id' ) ) {
			$faults[] = "option {$index} value/id";
		}
		if ( $input->hasAttribute( 'role' ) || $input->hasAttribute( 'disabled' ) ) {
			$faults[] = "option {$value} carries role or disabled";
		}
		if ( $input->hasAttribute( 'checked' ) ) {
			$checked[] = $value;
		}
		$labels = $xp->query( '//label[@for="' . $id . '"]' );
		if ( 1 !== $labels->length || V108_OPTION_TEXT[ $value ] !== trim( (string) $labels->item( 0 )?->textContent ) ) {
			$faults[] = "option {$value} label";
		}
		$wrapper = $input->parentNode;
		if ( ! $wrapper instanceof DOMElement || 'form-check' !== v108_class( $wrapper ) ) {
			$faults[] = "option {$value} wrapper";
			continue;
		}
		$texts = [];
		foreach ( $wrapper->childNodes as $child ) {
			if ( $child instanceof DOMElement && 'div' === $child->nodeName ) {
				$texts[] = [ 'class' => v108_class( $child ), 'id' => $child->getAttribute( 'id' ), 'text' => trim( $child->textContent ) ];
			}
		}
		$note     = $spec['notes'][ $value ] ?? '';
		$describe = $input->getAttribute( 'aria-describedby' );
		if ( 'inline' === $mode ) {
			// 重做頁每個有灰字的選項都輸出（帶 id、串進 aria-describedby），由核心樣式依 :checked 只顯示選到的那一項。
			$want = '' === $note ? [] : [ [ 'class' => 'form-text ysca-radio-note', 'id' => $id . '-note', 'text' => $note ] ];
			if ( $want !== $texts || ( '' === $note ? '' : $id . '-note' ) !== $describe ) {
				$faults[] = "option {$value} note";
			}
		} else {
			// 沒有這個能力的核心沒有依 :checked 隱藏灰字的樣式：只有選到的那一項有 description。
			$shown = '' !== $note && $value === $expected;
			$want  = $shown ? [ [ 'class' => 'form-text', 'id' => $id . '-desc', 'text' => $note ] ] : [];
			if ( $want !== $texts || ( $shown ? $id . '-desc' : '' ) !== $describe ) {
				$faults[] = "option {$value} description";
			}
		}
	}
	if ( [ $expected ] !== $checked ) {
		$faults[] = 'checked [' . implode( ',', $checked ) . ']';
	}
	$group = $inputs[0]->parentNode?->parentNode;
	if ( ! $group instanceof DOMElement || $group !== $inputs[1]->parentNode?->parentNode || 'radiogroup' !== $group->getAttribute( 'role' ) ) {
		$faults[] = 'not one radiogroup';
		return $faults;
	}
	if ( V108_CONTAINER[ $mode ] !== v108_class( $group ) ) {
		$faults[] = 'container class ' . v108_class( $group );
	}
	$title = $xp->query( '//*[@id="' . $for . '-label"]' );
	if ( $for . '-label' !== $group->getAttribute( 'aria-labelledby' ) || 1 !== $title->length || $spec['title'] !== trim( (string) $title->item( 0 )?->textContent ) ) {
		$faults[] = 'title';
	}
	if ( 'stacked' === $mode && 0 !== $xp->query( './/*[contains(concat(" ", normalize-space(@class), " "), " ysca-radio-note ")]', $group )->length ) {
		$faults[] = 'a core without the capability must not get the radio note class';
	}
	return $faults;
}

/**
 * 整頁的字句：沒有「測試模式」、說明句、灰字次數、沒有執行環境開關。
 *
 * @param array<string,string> $tests
 * @return list<string>
 */
function v108_page_faults( string $html, array $tests, string $mode ): array {
	$xp     = v108_dom( $html );
	$text   = (string) $xp->document->textContent;
	$faults = [];
	if ( str_contains( $html, '測試模式' ) ) {
		$faults[] = 'still says 測試模式';
	}
	if ( 1 !== substr_count( $text, V108_SHARED_LINE ) ) {
		$faults[] = 'shared-group line';
	}
	if ( 2 !== substr_count( $text, V108_CLEAR_LINE ) ) {
		$faults[] = 'clear-group line';
	}
	$payment = $tests['payment'] ?? '1';
	if ( ( 'inline' === $mode || '1' === $payment ? 1 : 0 ) !== substr_count( $text, V108_TEST_NOTE ) ) {
		$faults[] = 'payment test note';
	}
	// 正式環境沒有灰字：不論存哪一個、哪一種核心，整頁都不能有原本的正式環境灰字或「目前為正式環境」。
	if ( str_contains( $html, V108_LIVE_PREFIX ) || str_contains( $text, V108_LIVE_PREFIX ) || str_contains( $text, V108_LIVE_NOTE ) ) {
		$faults[] = 'live-environment note';
	}
	$ship = 0;
	foreach ( [ 'logistics_b2c_home', 'logistics_c2c' ] as $prefix ) {
		$ship += 'inline' === $mode || '1' === ( $tests[ $prefix ] ?? '1' ) ? 1 : 0;
	}
	if ( $ship !== substr_count( $text, V108_SHIP_NOTE ) ) {
		$faults[] = 'logistics note';
	}
	if ( 0 !== $xp->query( '//input[@role="switch"][contains(@name, "_test_mode")]' )->length ) {
		$faults[] = 'environment switch remains';
	}
	return $faults;
}

/** @return list<string> */
function v108_source_faults( string $view, string $legacy ): array {
	$faults = [];
	if ( str_contains( $view, '測試模式' ) ) {
		$faults[] = 'rebuilt view still says 測試模式';
	}
	if ( str_contains( $view, V108_LIVE_PREFIX ) ) {
		$faults[] = 'rebuilt view still has a live-environment note';
	}
	if ( 1 === preg_match( '/<(?!!|\?php)|\bysca-[a-z]/', $view ) ) {
		$faults[] = 'rebuilt view has handwritten markup or ysca- class';
	}
	if ( V108_LEGACY_BLOB !== sha1( 'blob ' . strlen( $legacy ) . "\0" . $legacy ) ) {
		$faults[] = 'legacy template differs from base git object';
	}
	return $faults;
}

/**
 * 存檔：$saver( prefix, POST ) 回傳一組的 desired 值。
 *
 * @return list<string>
 */
function v108_save_faults( callable $saver ): array {
	$faults = [];
	foreach ( v108_keys() as $prefix => $keys ) {
		$name = 'ys_ec_ecpay_' . $prefix . '_test_mode';
		$base = [ 'ys_ec_ecpay_' . $prefix . '_merchant_id' => 'MID-' . $prefix ];
		$cases = [
			'string 1'       => [ '1', '1' ],
			'string 0'       => [ '0', '0' ],
			'not sent'       => [ null, '0' ],
			'empty'          => [ '', '0' ],
			'leading space'  => [ ' 1', '0' ],
			'trailing space' => [ '1 ', '0' ],
			'true'           => [ 'true', '0' ],
			'on'             => [ 'on', '0' ],
			'array'          => [ [ '1' ], '0' ],
		];
		foreach ( $cases as $case => [ $sent, $want ] ) {
			$out = $saver( $prefix, $base + ( null === $sent ? [] : [ $name => $sent ] ) );
			if ( ( $out[ $keys['test_mode'] ] ?? null ) !== $want || ( $out[ $keys['merchant_id'] ] ?? null ) !== 'MID-' . $prefix ) {
				$faults[] = "{$prefix} {$case}";
			}
		}
		$cleared = array_fill_keys( array_merge( [ $keys['test_mode'], $keys['merchant_id'], $keys['hash_key'], $keys['hash_iv'] ], isset( $keys['credit_check_code'] ) ? [ $keys['credit_check_code'] ] : [] ), '' );
		$out     = $saver( $prefix, $base + [ $name => '1', 'ys_ec_ecpay_' . $prefix . '_clear' => '1' ] );
		ksort( $cleared );
		ksort( $out );
		if ( $cleared !== $out ) {
			$faults[] = "{$prefix} clear";
		}
	}
	return $faults;
}

v108_check( 'renderer ran the real controller for all 32 base cases', 32 === count( $v108_base['rows'] ?? [] ) );

$v108_cases = [
	'payment-test b2c-live c2c-test' => [ 'payment' => '1', 'logistics_b2c_home' => '0', 'logistics_c2c' => '1' ],
	'payment-live b2c-test c2c-live' => [ 'payment' => '0', 'logistics_b2c_home' => '1', 'logistics_c2c' => '0' ],
	'nothing stored reads as test'   => [],
];
$v108_pages = [];
foreach ( $v108_cases as $case => $tests ) {
	$html                = v108_render( $tests );
	$v108_pages[ $case ] = $html;
	foreach ( array_keys( V108_GROUPS ) as $prefix ) {
		$faults = v108_group_faults( $html, $prefix, $tests[ $prefix ] ?? '1', $v108_mode );
		v108_check( "{$v108_mode}:{$case}:{$prefix}: two radios with the right layout, checked state, title and note", [] === $faults, $faults );
	}
	$faults = v108_page_faults( $html, $tests, $v108_mode );
	v108_check( "{$v108_mode}:{$case}: page wording and note counts", [] === $faults, $faults );
}

// 樣板的判斷用的是受測核心的 YSAdminUi：從這個核心載入（渲染器的自動載入不漏 method_exists 觸發的載入），能力查詢結果符合該核心。
$v108_ui_file = class_exists( YSAdminUi::class, false ) ? (string) ( new ReflectionClass( YSAdminUi::class ) )->getFileName() : '';
v108_check( 'YSAdminUi was loaded from the core under test', '' !== $v108_ui_file && realpath( $v108_ui_file ) === realpath( $v108_core . '/src/Admin/Ui/YSAdminUi.php' ), $v108_ui_file );
v108_check( 'capability field.radio_inline matches this core', ( 'inline' === $v108_mode ) === YSAdminUi::supports( 'field.radio_inline' ) );
if ( 'switch-only-core' === $v108_label ) {
	v108_check( 'this core has Field::kh_switch, so a kh_switch-only check would pick the side-by-side layout here', method_exists( YSAdminFieldPartial::class, 'kh_switch' ) );
}

// 樣板原始碼與存檔跟核心無關，但三種核心都跑一次，每種核心的數字都含這幾格。
$v108_view   = (string) file_get_contents( $v108_root . '/templates/admin/ecpay-settings-kh.php' );
$v108_legacy = (string) file_get_contents( $v108_root . '/templates/admin/ecpay-settings.php' );
$faults      = v108_source_faults( $v108_view, $v108_legacy );
v108_check( 'rebuilt view has no 測試模式, no live-environment note and no handwritten markup; legacy template is the base git object byte for byte', [] === $faults, $faults );

$v108_saver = static function ( string $prefix, array $post ): array {
	$_POST = $post;
	try {
		return ( new ReflectionMethod( EcpaySettings::class, 'desired_credentials_group' ) )->invoke( null, $prefix, v108_keys()[ $prefix ] );
	} finally {
		$_POST = [];
	}
};
$faults = v108_save_faults( $v108_saver );
v108_check( 'save reads the exact value: only the string 1 stores 1; 0, not sent, empty, " 1", "1 ", true, on and an array store 0; clear empties the group', [] === $faults, $faults );

v108_check( 'self-proof: 測試模式 in the rebuilt view is red', [] !== v108_source_faults( $v108_view . '測試模式', $v108_legacy ) );
v108_check( 'self-proof: the live-environment note back in the rebuilt view is red', [] !== v108_source_faults( $v108_view . "\n// " . V108_LIVE_NOTE, $v108_legacy ) );
v108_check( 'self-proof: handwritten markup in the rebuilt view is red', [] !== v108_source_faults( $v108_view . '<div>', $v108_legacy ) );
v108_check( 'self-proof: one changed legacy byte is red', [] !== v108_source_faults( $v108_view, $v108_legacy . "\n" ) );
$v108_override = static function ( callable $test_mode ) use ( $v108_saver ): callable {
	return static function ( string $prefix, array $post ) use ( $v108_saver, $test_mode ): array {
		$out = $v108_saver( $prefix, $post );
		if ( ! isset( $post[ 'ys_ec_ecpay_' . $prefix . '_clear' ] ) ) {
			$out[ v108_keys()[ $prefix ]['test_mode'] ] = $test_mode( $post[ 'ys_ec_ecpay_' . $prefix . '_test_mode' ] ?? null, array_key_exists( 'ys_ec_ecpay_' . $prefix . '_test_mode', $post ) );
		}
		return $out;
	};
};
v108_check( 'self-proof: the old "sent means test" save is red', [] !== v108_save_faults( $v108_override( static fn ( mixed $value, bool $sent ): string => $sent ? '1' : '0' ) ) );
v108_check( 'self-proof: a "non-empty means test" save is red', [] !== v108_save_faults( $v108_override( static fn ( mixed $value, bool $sent ): string => ! empty( $value ) ? '1' : '0' ) ) );
// 存檔先 sanitize_text_field（照 WordPress 去頭尾空白）或先 trim 再比，' 1'、'1 ' 會存成測試，要紅。
v108_check( 'self-proof: a "sanitize_text_field, then compare" save is red', [] !== v108_save_faults( $v108_override( static fn ( mixed $value, bool $sent ): string => is_string( $value ) && '1' === sanitize_text_field( wp_unslash( $value ) ) ? '1' : '0' ) ) );
v108_check( 'self-proof: a "trim, then compare" save is red', [] !== v108_save_faults( $v108_override( static fn ( mixed $value, bool $sent ): string => is_string( $value ) && '1' === trim( (string) wp_unslash( $value ) ) ? '1' : '0' ) ) );
v108_check( 'self-proof: the renderer sanitize_text_field trims like WordPress', '1' === sanitize_text_field( ' 1' ) && '1' === sanitize_text_field( "1 \n" ) && '' === sanitize_text_field( [ '1' ] ) );
v108_check( 'self-proof: a save that ignores clear is red', [] !== v108_save_faults( static function ( string $prefix, array $post ) use ( $v108_saver ): array {
	unset( $post[ 'ys_ec_ecpay_' . $prefix . '_clear' ] );
	return $v108_saver( $prefix, $post );
} ) );

// ── 改壞自證：每組判式拿改壞的輸入要紅（改動要真的改到輸入）。
$v108_html = $v108_pages['payment-test b2c-live c2c-test'];
$v108_bad  = static function ( string $label, string $mutated, callable $faults ) use ( $v108_html ): void {
	v108_check( 'self-proof: ' . $label, $mutated !== $v108_html && [] !== $faults( $mutated ) );
};
$v108_pay = static fn ( string $html ): array => v108_group_faults( $html, 'payment', '1', $GLOBALS['v108_mode'] );
$v108_bad( 'a checkbox in place of a radio is red', (string) preg_replace( '/<input type="radio"( class="form-check-input" id="ys-ec-ecpay-payment-test-mode-0")/', '<input type="checkbox"$1', $v108_html, 1 ), $v108_pay );
$v108_bad( 'the other option checked is red', str_replace(
	[ 'name="ys_ec_ecpay_payment_test_mode" value="1" checked', 'name="ys_ec_ecpay_payment_test_mode" value="0"' ],
	[ 'name="ys_ec_ecpay_payment_test_mode" value="1"', 'name="ys_ec_ecpay_payment_test_mode" value="0" checked' ],
	$v108_html
), $v108_pay );
$v108_group_attr = ' role="radiogroup" aria-labelledby="ys-ec-ecpay-payment-test-mode-label"';
$v108_bad( 'the other layout container class is red', str_replace(
	'class="' . V108_CONTAINER[ $v108_mode ] . '"' . $v108_group_attr,
	'class="' . V108_CONTAINER[ 'inline' === $v108_mode ? 'stacked' : 'inline' ] . '"' . $v108_group_attr,
	$v108_html
), $v108_pay );
if ( 'inline' === $v108_mode ) {
	$v108_bad( 'a missing note is red', str_replace( '<div class="form-text ysca-radio-note" id="ys-ec-ecpay-payment-test-mode-1-note">' . V108_TEST_NOTE . '</div>', '', $v108_html ), $v108_pay );
	$v108_bad( 'a note without aria-describedby is red', str_replace( ' aria-describedby="ys-ec-ecpay-payment-test-mode-1-note"', '', $v108_html ), $v108_pay );
} else {
	$v108_bad( 'a description without aria-describedby is red', str_replace( ' aria-describedby="ys-ec-ecpay-payment-test-mode-1-desc"', '', $v108_html ), $v108_pay );
	$v108_bad( 'the radio note class without the capability is red', str_replace( '<div class="form-text" id="ys-ec-ecpay-payment-test-mode-1-desc">', '<div class="form-text ysca-radio-note" id="ys-ec-ecpay-payment-test-mode-1-desc">', $v108_html ), $v108_pay );
}
$v108_bad( 'the old title is red', str_replace( '金流執行環境', '金流測試模式', $v108_html ), $v108_pay );
$v108_bad( 'a switch role is red', str_replace( 'id="ys-ec-ecpay-logistics-c2c-test-mode-1"', 'id="ys-ec-ecpay-logistics-c2c-test-mode-1" role="switch"', $v108_html ),
	static fn ( string $html ): array => v108_group_faults( $html, 'logistics_c2c', '1', $GLOBALS['v108_mode'] ) );
$v108_case = $v108_cases['payment-test b2c-live c2c-test'];
$v108_page = static fn ( string $html ): array => v108_page_faults( $html, $v108_case, $GLOBALS['v108_mode'] );
$v108_bad( 'the old shared-group wording is red', str_replace( V108_SHARED_LINE, '共用此組的物流會一起套用上方金流的測試模式與商店設定。', $v108_html ), $v108_page );
$v108_bad( 'a missing test note is red', str_replace( V108_TEST_NOTE, '', $v108_html ), $v108_page );
// 把金流「正式環境」的灰字照核心的畫法加回選項下（並排核心：每項都輸出的 checked_note；其他核心：存正式時選到那一項的 description），要紅。
$v108_live_label = '<label class="form-check-label" for="ys-ec-ecpay-payment-test-mode-0">正式環境</label>';
$v108_live_page  = 'inline' === $v108_mode ? $v108_html : $v108_pages['payment-live b2c-test c2c-live'];
$v108_live_case  = 'inline' === $v108_mode ? $v108_case : $v108_cases['payment-live b2c-test c2c-live'];
$v108_live_back  = str_replace(
	[ 'id="ys-ec-ecpay-payment-test-mode-0"', $v108_live_label ],
	'inline' === $v108_mode
		? [ 'id="ys-ec-ecpay-payment-test-mode-0" aria-describedby="ys-ec-ecpay-payment-test-mode-0-note"', $v108_live_label . '<div class="form-text ysca-radio-note" id="ys-ec-ecpay-payment-test-mode-0-note">' . V108_LIVE_NOTE . '</div>' ]
		: [ 'id="ys-ec-ecpay-payment-test-mode-0" aria-describedby="ys-ec-ecpay-payment-test-mode-0-desc"', $v108_live_label . '<div class="form-text" id="ys-ec-ecpay-payment-test-mode-0-desc">' . V108_LIVE_NOTE . '</div>' ],
	$v108_live_page
);
v108_check( 'self-proof: the live-environment note added back under the live option is red in the group check', $v108_live_back !== $v108_live_page && [] === v108_group_faults( $v108_live_page, 'payment', $v108_live_case['payment'], $v108_mode ) && [] !== v108_group_faults( $v108_live_back, 'payment', $v108_live_case['payment'], $v108_mode ) );
v108_check( 'self-proof: the live-environment note added back is red in the page check', $v108_live_back !== $v108_live_page && [] !== v108_page_faults( $v108_live_back, $v108_live_case, $v108_mode ) );

echo "\nV108_CHILD {$v108_pass} PASS / {$v108_fail} FAIL\n";
exit( $v108_fail > 0 ? 1 : 0 );
