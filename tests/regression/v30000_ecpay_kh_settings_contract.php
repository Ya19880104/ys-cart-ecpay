<?php
/** 綠界後台離線契約。CLI：PHP 本檔 core2|core3 核心原始碼匯出根。 */
declare( strict_types = 1 );
$mode = $argv[1] ?? ''; $core = $argv[2] ?? '';
$contract_root = dirname(__DIR__, 2);
foreach (['src/Admin/EcpaySettings.php', 'templates/admin/ecpay-settings.php', 'templates/admin/ecpay-settings-kh.php',
    'tests/fixtures/unify_a9_render.php', 'tests/fixtures/unify_a9_link_contrast.php', 'tests/fixtures/unify-a9-core2-golden.json'] as $relative) {
    $input = $contract_root . '/' . $relative;
    if (!is_file($input)) { fwrite(STDERR, 'FAIL missing required input: ' . $relative . "\n"); exit(1); }
    if (str_contains((string) file_get_contents($input), "\r\n")) { fwrite(STDERR, 'HOST_GATE LF git-object export required: ' . $relative . "\n"); exit(2); }
}
if ( ! in_array( $mode, [ 'core2', 'core3' ], true ) || ! is_dir( $core . '/src/Admin/Partials' ) ) {
	fwrite( STDERR, "Usage: PHP contract.php core2|core3 ABSOLUTE_CORE_SOURCE_ROOT\n" ); exit( 2 );
}
ob_start(); require dirname( __DIR__ ) . '/fixtures/unify_a9_render.php'; $raw = (string) ob_get_clean();
$result = json_decode( $raw, true, 512, JSON_THROW_ON_ERROR );
$golden = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/unify-a9-core2-golden.json' ), true, 512, JSON_THROW_ON_ERROR );
require_once dirname( __DIR__ ) . '/fixtures/unify_a9_link_contrast.php';
$link_themes = $mode === 'core3' ? a9_link_theme_tokens( $core ) : [];
$pass = 0; $fail = 0;
function a9_check( string $label, bool $ok ): void {
	global $pass, $fail;
	if ( $ok ) { ++$pass; echo "PASS {$label}\n"; } else { ++$fail; echo "FAIL {$label}\n"; }
}
function a9_dom( string $html ): DOMXPath {
	$d = new DOMDocument(); $previous = libxml_use_internal_errors( true );
	$d->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET ); libxml_clear_errors(); libxml_use_internal_errors( $previous );
	return new DOMXPath( $d );
}
/** 由兩份實際畫面獨立讀取成功控制項與欄位限制。 */
function a9_controls( DOMXPath $xp ): array {
	$out = [];
	foreach ( $xp->query( '//form[@id="ys-cart-ecpay-settings-form"]//*[self::input or self::select or self::textarea][@name]' ) as $n ) {
		$name = $n->getAttribute( 'name' ); $type = $n->nodeName === 'input' ? ( $n->getAttribute( 'type' ) ?: 'text' ) : $n->nodeName;
		$row = [ 'name' => $name, 'type' => $type, 'value' => $n->getAttribute( 'value' ), 'checked' => $n->hasAttribute( 'checked' ), 'disabled' => $n->hasAttribute( 'disabled' ), 'required' => $n->hasAttribute( 'required' ) ];
		foreach ( [ 'autocomplete', 'placeholder', 'min', 'max', 'step' ] as $attr ) { $row[ $attr ] = $n->getAttribute( $attr ); }
		if ( $n->nodeName === 'select' ) {
			$row['options'] = [];
			foreach ( $n->getElementsByTagName( 'option' ) as $o ) { $row['options'][] = [ $o->getAttribute( 'value' ), trim( $o->textContent ), $o->hasAttribute( 'selected' ), $o->hasAttribute( 'disabled' ) ]; }
		}
		$out[] = $row;
	}
	return $out;
}
a9_check( 'register keeps sibling declarations and opts in only own default-action route', $result['routes'] === [ 'ys-provider-sibling' => [ 'edit' ], 'ys-provider-ecpay' => [ '' ] ] );
a9_check( 'different action is not opted in', $result['other_action'] === false );
a9_check( 'core method false keeps the original request mode', $result['no_opt_in'] === false );
a9_check( 'method false renders byte-identical legacy output too', $result['fallback_bytes_same'] === true );
a9_check( 'core2 fixture genuinely lacks method; core3 has the capability', $result['has_method'] === ( $mode === 'core3' ) );
a9_check( 'all four actual controller tabs with enabled states and source modes', count( $result['rows'] ) === 32 );
a9_check( 'legacy golden came from published 0.5.13 and covers all 49 cases', $golden['source_commit'] === 'd66f941a19445a2b001e68adea44f1bb48057792' && count( $golden['page_SHA256'] ) === 32 && count( $golden['notification_SHA256'] ) === 17 );
// 整合（CTRL1015-ADDON-ECPAY-INTEG-1206，R3 裁定付款清單取解析線 27db9384）：舊樣板多了 payment_list_malformed／
// payment_list_read_failed 兩則訊息與 payment_list_error 顯示，只在清單損毀或讀不到時多輸出；0.5.13 的畫面位元組不變
// （core2 模式各格照舊核 golden）。舊樣板釘值改釘 27db9384 的 git 物件匯出，0.5.13 原釘值仍留在 golden 檔並一起核。
const A9_LEGACY_TEMPLATE_SHA256_27DB = 'b9b4754452b7212ffddfb83c196df997cf7a0273182c83cedc9b904f769367d6';
// 具名期望變更：舊樣板再多一段核心升級提示（核心不足時才輸出，v104 核）。把那一段換回原本的一行，
// 必須逐位元組等於 27db9384 的樣板；畫面位元組仍由下面 core2 各格核 golden。
const A9_CORE_UPGRADE_BLOCK = '/\t<\?php\n\tendif;\n\n(?:(?!\?>).)*upgrade_notice\(\);(?:(?!\?>).)*\t\?>\n/s';
const A9_ERROR_CODES_AFTER_0513 = [ 'payment_list_malformed', 'payment_list_read_failed' ];
// 具名期望變更：下面列出的錯誤說明與「儲存沒有完成」的紅字說明改寫成「這次有沒有儲存＋下一步」。核原本的樣板與畫面雜湊前，
// 先把新句換回原句；golden 檔與釘值都不改，這幾句以外的位元組一個都不能變。新句本身由下面的 exact saved-error copy 與 v106 核。
const A9_REWORDED_ERRORS = [
	'settings_maintenance_lock_unavailable' => [
		'new' => '這次沒有儲存，設定沒有變更：另一個設定儲存，或綠界作業（建單、查詢、回呼、列印）正在使用這些設定。請重新整理頁面後再儲存一次。',
		'old' => '目前有另一個設定儲存、或簽章操作（建單／查詢／回呼／列印）正在進行中，請稍後再試。設定未變更。',
	],
	'payment_list_malformed' => [
		'new' => '付款方式清單的資料格式不正確，綠界的金流方式設定目前不能儲存。請先到「金流設置」頁重新勾選需要的付款方式並儲存，再回來設定這一頁。',
		'old' => '付款方式清單的資料格式不正確。請聯絡網站維護人員檢查清單，修復後才能儲存金流方式設定。',
	],
	'settings_commit_failed_rolled_back' => [
		'new' => '設定沒有全部寫入，已經還原成儲存前的內容。請重新整理頁面，看過目前的設定後再儲存一次。',
		'old' => '設定寫入未完全成功，已全數還原為儲存前狀態，請稍後重試。',
	],
	'invalid_home_credential_family' => [
		'new' => '「黑貓／郵局宅配使用」的選項無效，設定沒有變更。請重新選擇後再儲存一次。',
		'old' => '宅配憑證來源無效，設定未變更。',
	],
	'secret_encrypt_failed' => [
		'new' => '金鑰沒有加密成功，這次沒有儲存，設定沒有變更。請重新輸入金鑰後再儲存一次；還是一樣時，請先更新 YS CART。',
		'old' => '金鑰加密能力不可用（YS CART 核心未載入或版本過舊），設定未變更。',
	],
	'settings_crash_repair_requires_full_credentials' => [
		'new' => '上一次儲存綠界設定沒有完成，所以這次沒有儲存，綠界作業（建單、查詢、回呼、列印）目前都暫停。請在 API 設定頁重新輸入每一組 MerchantID、HashKey 和 HashIV，沒有使用的那一組勾選「清除此組憑證」，再儲存一次。',
		'old' => '前次設定寫入未完整結束，簽章操作已安全停用。請在 API 設定頁重新輸入每一組 MerchantID／HashKey／HashIV，或明確勾選清除此組憑證，再儲存以完成全量修復。',
	],
	'settings_crash_repair_requires_api_tab' => [
		'new' => '上一次儲存綠界設定沒有完成，所以這次沒有儲存，綠界作業（建單、查詢、回呼、列印）目前都暫停。請到 API 設定頁重新輸入每一組憑證並儲存，再回來儲存這一頁。',
		'old' => '前次 API 憑證設定未完整結束，簽章操作仍安全停用；付款／物流方式頁不能解除此隔離。請回 API 設定頁完成全量憑證修復。',
	],
	'provider_lifecycle_commit_failed_rolled_back' => [
		'new' => '綠界的啟用狀態沒有全部寫入，已經還原成儲存前的內容。請重新整理頁面，看過目前的設定後再儲存一次。',
		'old' => '供應商啟用狀態與 Core lifecycle 同步失敗，已還原原設定。',
	],
	'provider_lifecycle_rollback_failed' => [
		'new' => '綠界的啟用狀態沒有全部寫入，也沒有全部還原，綠界作業（建單、查詢、回呼、列印）目前都暫停。請到 API 設定頁重新輸入每一組憑證並儲存，再核對綠界的啟用狀態。',
		'old' => '供應商啟用狀態同步失敗且無法完整還原；系統已維持簽章隔離。請先修復資料庫寫入問題，再到 API 設定頁完成全量修復。',
	],
	'method_lifecycle_commit_failed_rolled_back' => [
		'new' => '付款方式或物流方式的變更沒有全部寫入，已經還原成儲存前的內容。請重新整理頁面，看過目前的設定後再儲存一次。',
		'old' => '付款／物流方式與 Core lifecycle 同步失敗，已還原本次設定。',
	],
	'method_lifecycle_rollback_failed' => [
		'new' => '付款方式或物流方式的變更沒有全部寫入，也沒有全部還原，綠界作業（建單、查詢、回呼、列印）目前都暫停。請到 API 設定頁重新輸入每一組憑證並儲存，再回來核對這一頁的設定。',
		'old' => '付款／物流方式同步失敗且無法完整還原；系統已維持簽章隔離。請先修復資料庫寫入問題，再到 API 設定頁完成全量修復。',
	],
	'settings_state_read_failed' => [
		'new' => '這次沒有讀到目前的綠界設定，所以沒有儲存，設定沒有變更。請重新整理頁面後再儲存一次。',
		'old' => '無法可靠讀取目前設定狀態（資料庫查詢失敗），已安全中止，設定未變更。',
	],
	'payment_list_read_failed' => [
		'new' => '這次沒有讀到付款方式清單，綠界的金流方式設定目前不能儲存。請重新整理頁面，這則提示不再出現後再儲存一次。',
		'old' => '目前無法讀取付款方式清單。請確認資料庫可正常讀取後，再儲存金流方式設定。',
	],
	'signer_gate_rollback_failed' => [
		'new' => '設定沒有全部寫入，也沒有全部還原成儲存前的內容，綠界作業（建單、查詢、回呼、列印）目前都暫停。請在 API 設定頁重新輸入每一組憑證，再儲存一次。',
		'old' => '設定寫入失敗且還原未完全成功——目前憑證狀態可能不一致，請立即檢查各組憑證欄位並重新儲存正確值。',
	],
	// 儲存沒有完成時的紅字說明；舊樣板在兩種後台版本各有一處。
	'crash' => [
		'new'   => '上一次儲存綠界設定沒有完成，綠界作業（建單、查詢、回呼、列印）目前都暫停。請在 API 設定頁重新輸入每一組 MerchantID、HashKey 和 HashIV，沒有使用的那一組勾選「清除此組憑證」，再儲存一次；儲存成功後就會恢復。',
		'old'   => '前次綠界設定儲存未正常完成（程序中斷），憑證狀態尚未驗證——所有綠界出網操作（建單／查詢／回呼驗章／列印）已暫停。請核對本頁各組憑證欄位後重新儲存一次；儲存成功即恢復。',
		'count' => 2,
	],
];
function a9_with_original_errors( string $text ): string {
	return str_replace( array_column( A9_REWORDED_ERRORS, 'new' ), array_column( A9_REWORDED_ERRORS, 'old' ), $text );
}
$a9_template = (string) file_get_contents( dirname( __DIR__, 2 ) . '/templates/admin/ecpay-settings.php' );
foreach ( A9_REWORDED_ERRORS as $a9_code => $a9_copy ) {
	a9_check( 'reworded error copy replaces the original everywhere:' . $a9_code, ( $a9_copy['count'] ?? 1 ) === substr_count( $a9_template, $a9_copy['new'] ) && 0 === substr_count( $a9_template, $a9_copy['old'] ) );
}
a9_check( 'legacy template equals the 27db9384 payment-list pin (0.5.13 base pin kept in golden)', hash( 'sha256', (string) preg_replace( A9_CORE_UPGRADE_BLOCK, "\t<?php endif; ?>\n", a9_with_original_errors( $a9_template ), 1 ) ) === A9_LEGACY_TEMPLATE_SHA256_27DB
	&& '9b901cf8c745d9e46795bc55b3a41f4337e2026900605b4e797437dc302219b4' === $golden['source_legacy_template_SHA256'] );
a9_check( 'F1 actual setting row reads are exercised', count($result['setting_reads']) > 0 );
foreach ([null, false, 'bad upstream value', 17] as $upstream) {
    a9_check('malformed sibling route input is safely closed', \YangSheep\YSCartEcpay\Admin\EcpaySettings::kh_addon_routes($upstream) === ['ys-provider-ecpay' => ['']]);
}
foreach ( $result['rows'] as $row ) {
	$id = $mode . ':' . $row['id']; $html = $row['page']; $xp = a9_dom( $html ); $old = a9_dom( $row['legacy'] );
	a9_check( $id . ':capability selects expected view', $row['is_kh'] === ( $mode === 'core3' ) );
	foreach (['b2c_home', 'c2c'] as $family) {
		a9_check($id . ':readable row transport:' . $family, $row['source_probes'][$family]['ok'] === true && $row['source_probes'][$family]['existed'] === ($row['source'] !== 'legacy'));
		a9_check($id . ':effective source really equals declared fixture:' . $family, $row['settings']['logistics_' . $family . '_source_mode'] === $row['source']);
	}
	if ( $mode === 'core2' ) {
		a9_check( $id . ':core2 legacy output is byte-identical', $html === $row['legacy'] );
		a9_check( $id . ':matches published-base golden bytes', hash( 'sha256', $html ) === $golden['page_SHA256'][ $row['id'] ] );
		a9_check( $id . ':core2 never enqueues Khamba helper', ! in_array( 'ys-cart-ecpay-admin-settings-kh', array_column( $row['enqueues'], 0 ), true ) );
		continue;
	}
	if ( $row['tab'] === 'shipping' ) {
		$links = $xp->query( '//a[normalize-space(.)="前往物流設定"]' );
		$link = $links->item( 0 );
		a9_check( $id . ':shipping settings keeps one link and its original URL', $links->length === 1 && $link instanceof DOMElement && $link->getAttribute( 'href' ) === $row['settings']['shipping_settings_url'] );
		$classes = $link instanceof DOMElement ? preg_split( '/\s+/', trim( $link->getAttribute( 'class' ) ) ) : [];
		$primary = in_array( 'text-primary-emphasis', $classes ?: [], true );
		a9_check( $id . ':shipping link consumes the core semantic primary token', $primary );
		// 沒有 tone 時使用實際預設連結 token，不能在改壞後仍量到未使用的前景色。
		$foreground = $primary ? '--bs-primary-text-emphasis' : '--bs-link-color';
		foreach ( $link_themes as $theme => $tokens ) {
			foreach ( [ '--bs-body-bg', '--bs-tertiary-bg' ] as $surface ) {
				$ratio = a9_link_ratio( $tokens[ $foreground ], $tokens[ $surface ] );
				a9_check( $id . ':shipping link ' . $theme . ' ' . $surface . ' contrast >=4.5:1', $ratio >= 4.5 );
			}
		}
		a9_check( $id . ':shipping dark link retains its previous foreground', a9_link_rgb( $link_themes['dark'][ $foreground ] ) === a9_link_rgb( $link_themes['dark']['--bs-link-color'] ) );
	}
	a9_check( $id . ':all submitted fields, values, option choices and constraints equal legacy', a9_controls( $xp ) === a9_controls( $old ) );
	$form = $xp->query( '//form[@id="ys-cart-ecpay-settings-form"]' )->item( 0 );
	a9_check( $id . ':one POST to original same-origin admin-post', $xp->query( '//form' )->length === 1 && $form instanceof DOMElement && strtolower( $form->getAttribute( 'method' ) ) === 'post' && $form->getAttribute( 'action' ) === admin_url( 'admin-post.php' ) );
	a9_check( $id . ':original nonce and save action', $xp->query( '//input[@name="action"][@value="ys_cart_ecpay_save_settings"]' )->length === 1 && $xp->query( '//input[@name="_wpnonce"][@value="fixture-nonce:ys_cart_ecpay_save_settings"]' )->length === 1 );
	$classes = []; foreach ( $xp->query( '//*[@class]' ) as $n ) { $classes = array_merge( $classes, preg_split( '/\s+/', $n->getAttribute( 'class' ) ) ?: [] ); }
	$old_classes = array_intersect( $classes, [ 'ysca-input', 'ysca-switch', 'ysca-switch-label', 'ysca-switch-slider', 'ysca-choice', 'ysca-form-grid', 'ysca-page-root', 'ysca-code-pill', 'ys-ec-filter-btn', 'ys-ec-filters', 'ys-ec-form-group', 'ys-ec-notice', 'widefat', 'striped' ] );
	a9_check( $id . ':no handcrafted old widget classes', $old_classes === [] );
	a9_check( $id . ':no inline executable code, style or event attributes', $xp->query( '//script|//style|//*[@style or @onclick or @onchange]' )->length === 0 );
	a9_check( $id . ':saved secret values never appear', ! str_contains( $html, 'SAVED-SECRET-NEVER-EMIT' ) );
	$ids = []; foreach ( $xp->query( '//*[@id]' ) as $n ) { $ids[] = $n->getAttribute( 'id' ); }
	a9_check( $id . ':all IDs unique', count( $ids ) === count( array_unique( $ids ) ) );
	$linked = true;
	foreach ( $xp->query( '//*[@for or @aria-controls or @aria-describedby or @aria-labelledby]' ) as $n ) {
		foreach ( [ 'for', 'aria-controls', 'aria-describedby', 'aria-labelledby' ] as $attr ) {
			foreach ( preg_split( '/\s+/', trim( $n->getAttribute( $attr ) ) ) ?: [] as $target ) { if ( $target !== '' && count( array_keys( $ids, $target, true ) ) !== 1 ) { $linked = false; } }
		}
	}
	a9_check( $id . ':labels, hints and behavior targets exist exactly once', $linked );
	$named = true;
	foreach ( $xp->query( '//input[not(@type="hidden")]|//select|//textarea' ) as $n ) {
		$control_id = $n->getAttribute( 'id' );
		if ( $control_id === '' || $xp->query( '//label[@for="' . $control_id . '"]' )->length !== 1 ) { $named = false; }
	}
	a9_check( $id . ':every visible control has its own explicit label', $named );
	$panel = $xp->query( '//*[@id="ys-ec-ecpay-provider-settings"]' )->item( 0 );
	a9_check( $id . ':provider visibility preserves enabled state', $panel instanceof DOMElement && $panel->hasAttribute( 'hidden' ) === ! $row['enabled'] );
	$toggle = $xp->query('//*[@id="ys-ec-ecpay-enabled"]')->item(0);
	a9_check($id . ':provider JS hook and expanded state', $toggle instanceof DOMElement && $toggle->getAttribute('aria-controls') === 'ys-ec-ecpay-provider-settings' && $toggle->getAttribute('aria-expanded') === ($row['enabled'] ? 'true' : 'false'));
	a9_check( $id . ':only API enqueues server-info helper', in_array( 'ys-cart-ecpay-admin-settings-kh', array_column( $row['enqueues'], 0 ), true ) === ( $row['tab'] === 'api' ) );
	if ( $row['tab'] === 'api' ) {
		foreach (['logistics_b2c_home', 'logistics_c2c'] as $prefix) {
			$select = $xp->query('//select[@name="ys_ec_ecpay_' . $prefix . '_source"]')->item(0);
			$choice = $xp->query('//select[@name="ys_ec_ecpay_' . $prefix . '_source"]/option[@selected]');
			a9_check($id . ':selected source:' . $prefix, $choice->length === 1 && $choice->item(0)->getAttribute('value') === $row['source']);
			a9_check($id . ':legacy option is conditional:' . $prefix, $xp->query('//select[@name="ys_ec_ecpay_' . $prefix . '_source"]/option[@value="legacy"]')->length === (int) ($row['source'] === 'legacy'));
			a9_check($id . ':source JS hook id and target:' . $prefix, $select instanceof DOMElement && $select->hasAttribute('data-ys-ecpay-logistics-source') && $select->getAttribute('id') === 'ys-ec-ecpay-' . $prefix . '-source' && $select->getAttribute('aria-controls') === 'ys-ec-ecpay-' . $prefix . '-fields' && $xp->query('//*[@id="ys-ec-ecpay-' . $prefix . '-fields"]')->length === 1);
		}
		$reference_ids = true;
		foreach ($old->query('//*[@name and @id]') as $control) {
			$matched = $xp->query('//*[@name="' . $control->getAttribute('name') . '"][@id="' . $control->getAttribute('id') . '"]');
			if ($matched->length !== 1) { $reference_ids = false; }
		}
		a9_check($id . ':all previously assigned field IDs are preserved', $reference_ids);
		$link = $xp->query('//a[@href="https://developers.ecpay.com.tw/2894/"]')->item(0);
		a9_check($id . ':official link preserves new window and rel', $link instanceof DOMElement && $link->getAttribute('target') === '_blank' && preg_split('/\s+/', $link->getAttribute('rel')) === ['noopener', 'noreferrer']);
		foreach (['目前支援', '全域切換尚未支援；綁卡信用卡已以付款方式提供', '規劃中'] as $copy) { a9_check($id . ':radio status copy:' . $copy, str_contains($xp->document->textContent, $copy)); }
		a9_check($id . ':activation steps stay ordered', $xp->query('//ol/li')->length === 3);
		$a = $xp->query( '//*[@id="ys-ec-ecpay-server-ip"]' )->item( 0 );
		a9_check( $id . ':server helper uses original core REST and nonce, with live text', $a instanceof DOMElement && $a->getAttribute( 'data-server-endpoint' ) === rest_url( 'ys-ecommerce-headless/v1/admin/server/info' ) && $a->getAttribute( 'data-server-nonce' ) === 'fixture-nonce:wp_rest' && $a->getAttribute( 'aria-live' ) === 'polite' );
		a9_check( $id . ':unsupported-mode and optional-credit help remain collapsed disclosures', $xp->query( '//details[summary="其他交易模式與開通資訊"][not(@open)]' )->length === 1 && $xp->query( '//details[summary="信用卡退款進階設定（選填）"][not(@open)]' )->length === 1 );
	}
}
// 六個宣告式宅配組合與實際畫面分開比，不從被測設定結果反推期望。
a9_check('six HOME combinations are present', count($result['home_rows']) === 6 && count($golden['home_SHA256']) === 6);
foreach ($result['home_rows'] as $row) {
    $xp = a9_dom($row['page']); $old = a9_dom($row['legacy']); $id = $mode . ':HOME:' . $row['id'];
    a9_check($id . ':resolved sources and family match declared case', $row['settings']['logistics_b2c_home_source_mode'] === $row['b2c'] && $row['settings']['logistics_c2c_source_mode'] === $row['c2c'] && $row['settings']['home_credential_family'] === $row['family']);
    $details = $xp->query('//details[summary="宅配使用的設定"]');
    a9_check($id . ':HOME block presence', $details->length === (int) $row['show']);
    a9_check($id . ':HOME open state', $details->length === 0 || $details->item(0)->hasAttribute('open') === $row['conflict']);
    $warning = '宅配目前指向的那一組已設為「不啟用」，黑貓／郵局宅配將沒有可用的設定。請改選另一組，或把該組重新啟用。';
    a9_check($id . ':HOME exact warning presence', str_contains($xp->document->textContent, $warning) === $row['conflict']);
    if ($row['show']) {
        $choice = $xp->query('//select[@name="ys_ec_ecpay_home_credential_family"]/option[@selected]');
        a9_check($id . ':HOME selected family', $choice->length === 1 && $choice->item(0)->getAttribute('value') === $row['family']);
    }
    if ($mode === 'core2') { a9_check($id . ':published-base raw golden bytes', hash('sha256', $row['page']) === $golden['home_SHA256'][$row['id']]); }
    else { a9_check($id . ':all HOME controls equal old UI', a9_controls($xp) === a9_controls($old)); }
}
foreach ([false, true] as $enabled) {
    $hashes = [];
    foreach ($result['rows'] as $row) { if ($row['tab'] === 'api' && $row['enabled'] === $enabled) { $hashes[] = hash('sha256', $row['page']); } }
    a9_check('all four source cases produce distinct API output for enabled=' . (int) $enabled, count($hashes) === 4 && count(array_unique($hashes)) === 4);
}
foreach ( $result['notifications'] as $notification ) {
	$xp = a9_dom( $notification['html'] ); $code = $notification['code'];
	if ( $mode === 'core2' && in_array( $code, A9_ERROR_CODES_AFTER_0513, true ) ) {
		// 0.5.13 沒有這兩個錯誤碼，golden 也沒有；畫面改由下面的 exact saved-error copy 格核。
		a9_check( 'core2:notice:' . $code . ':post-0.5.13 code has no published golden', ! array_key_exists( $code, $golden['notification_SHA256'] ) );
	} elseif ( $mode === 'core2' ) { a9_check( 'core2:notice:' . $code . ':matches published-base golden bytes', hash( 'sha256', a9_with_original_errors( $notification['html'] ) ) === $golden['notification_SHA256'][ $code ] ); }
	if ( $notification['expected'] !== null ) {
		a9_check( $mode . ':error:' . $code . ':exact saved-error copy is visible', str_contains( $xp->document->textContent, $notification['expected'] ) );
		if ( $mode === 'core3' ) { a9_check( 'error:' . $code . ':core Notice has alert role', $xp->query( '//*[@role="alert"]' )->length === 1 ); }
	} elseif ( $code === 'unknown-error' ) {
		a9_check( $mode . ':unknown error cannot invent a notice', ! str_contains( $xp->document->textContent, 'unknown-error' ) );
	} elseif ( $code === 'updated' ) {
		a9_check( $mode . ':updated copy appears once', substr_count( $xp->document->textContent, '綠界設定已儲存。' ) === 1 );
	} elseif ( $code === 'crash' ) {
		a9_check( $mode . ':actual crash-display reader exposes stop warning', str_contains( $xp->document->textContent, '綠界作業（建單、查詢、回呼、列印）目前都暫停' ) );
	}
}
$root = dirname( __DIR__, 2 );
// 只評估舊樣板內的封閉訊息陣列；拒絕陣列／翻譯呼叫以外的詞元。
$old_source = (string) file_get_contents($root . '/templates/admin/ecpay-settings.php');
$tokens = token_get_all($old_source); $start = false; $depth = 0; $literal = '';
foreach ($tokens as $token) {
    if (!$start) { if (is_array($token) && $token[0] === T_VARIABLE && $token[1] === '$ys_ec_settings_errors') { $start = true; } continue; }
    if ($depth === 0 && $literal === '' && $token !== '[') { continue; }
    if (is_array($token)) {
        if (!in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_WHITESPACE, T_DOUBLE_ARROW], true) && !($token[0] === T_STRING && $token[1] === '__')) { throw new RuntimeException('Unexpected error-map token'); }
        $literal .= $token[1];
    } else {
        if (!in_array($token, ['[', ']', '(', ')', ','], true)) { throw new RuntimeException('Unexpected error-map punctuation'); }
        $literal .= $token;
        if ($token === '[') { ++$depth; } elseif ($token === ']') { --$depth; if ($depth === 0) { break; } }
    }
}
if ($literal === '' || $depth !== 0) { throw new RuntimeException('Old error map not found'); }
$old_errors = (static function (string $array): array { return eval('return ' . $array . ';'); })($literal);
$copy_file = $root . '/templates/admin/ecpay-settings-errors.php';
if (!is_file($copy_file)) { throw new RuntimeException('Missing error snapshot'); }
$new_errors = require $copy_file;
// 整合（27db9384）：舊樣板多了兩個付款清單錯誤碼，KH 共用訊息檔要同步（14 → 16）。
a9_check('error snapshot equals all16 entries in old template', count($old_errors) === 16 && $old_errors === $new_errors);

$allow_file = $root . '/tests/fixtures/unify-a9-kh-classes.json';
if (!is_file($allow_file)) { throw new RuntimeException('Missing full class allowset'); }
$allow = json_decode((string) file_get_contents($allow_file), true, 512, JSON_THROW_ON_ERROR);
$allowed = array_fill_keys($allow['classes'], true);
a9_check('full class allowset is from pinned core CSS and explicit identity tokens', count($allowed) === 2229 && $allow['source_not_selector_excluded'] === true && hash_file('sha256', $allow_file) === '4483791bebf46d08bbba6b5fc7f9154cdce938e185811cffed258f635ba09bbd');
if ($mode === 'core3') {
    foreach (array_merge($result['rows'], $result['home_rows'], $result['notifications']) as $entry) {
        $html = $entry['page'] ?? $entry['html']; $xp = a9_dom($html); $unknown = [];
        foreach ($xp->query('//*[@class]') as $node) {
            foreach (preg_split('/\s+/', trim($node->getAttribute('class'))) ?: [] as $class) { if ($class !== '' && !isset($allowed[$class])) { $unknown[$class] = true; } }
        }
        a9_check('every emitted class is approved:' . ($entry['id'] ?? $entry['code']) . ':' . implode(',', array_keys($unknown)), $unknown === []);
    }
    foreach (array_merge($result['rows'], $result['home_rows']) as $row) {
        $old = a9_dom($row['legacy']); $xp = a9_dom($row['page']); $missing = [];
        foreach ($old->query('//text()[not(ancestor::script or ancestor::style)]') as $node) {
            // 舊版紅圈與警告 emoji 已由審查允許改成元件語意；其餘字句不可少。
            // 模板原有的縮排不是字句；分別核各個未改字的文字片段，完全不改 golden 的原始位元組。
            foreach (preg_split('/[\r\n\t]+/', $node->textContent) ?: [] as $fragment) {
                $copy = trim(str_replace(['🔴', '⚠️', '⚠'], '', $fragment));
                if ($copy !== '' && preg_match('/[\x{3400}-\x{9fff}]/u', $copy) && !str_contains($xp->document->textContent, $copy)) { $missing[$copy] = true; }
            }
        }
        a9_check('all old explanatory copy remains:' . $row['id'] . ':' . implode('|', array_keys($missing)), $missing === []);
    }
}
require_once $root . '/bin/release-policy.php';
a9_check('internal UI implementation note must not ship', ys_cart_ecpay_release_exclusion_reason('docs/unify-a9-khamba.md') !== null);
foreach (['templates/admin/ecpay-settings-kh.php', 'templates/admin/ecpay-settings-errors.php', 'assets/js/ys-ecpay-admin-settings-kh.js'] as $required) {
    a9_check('new UI file is present and eligible for package:' . $required, is_file($root . '/' . $required) && ys_cart_ecpay_release_exclusion_reason($required) === null);
}
$view = (string) file_get_contents( $root . '/templates/admin/ecpay-settings-kh.php' );
a9_check( 'new view contains no handwritten markup or class/style argument', ! preg_match( '/<(?!!|\?php)|[\'"]class(?:_extra)?[\'"]\s*=>|\bysca-[a-z]/', $view ) );
$script = (string) file_get_contents( $root . '/assets/js/ys-ecpay-admin-settings-kh.js' );
a9_check( 'helper keeps same-origin read-only REST, no writes or HTML injection', str_contains( $script, "credentials: 'same-origin'" ) && str_contains( $script, "'X-WP-Nonce'" ) && ! preg_match( '/innerHTML|outerHTML|\.style\b|method\s*:/', $script ) );
echo "A9 Khamba settings {$mode}: {$pass} PASS / {$fail} FAIL\n";
exit( $fail ? 1 : 0 );
