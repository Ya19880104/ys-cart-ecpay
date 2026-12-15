<?php
/**
 * 綠界設定的重做後台頁畫面。所有殼層、控制項與文字由核心 Partials 輸出。
 * 只在 EcpaySettings 判定為重做後台頁請求時由 render_page() 使用；核心 2.x
 * 與沒有 opt-in 的請求繼續使用原 ecpay-settings.php（原 bytes 保留）。
 * 欄位與經典 admin-post／nonce／PRG 的所有權仍屬 EcpaySettings。
 */

use YangSheep\Ecommerce\Admin\Partials\YSAdminButtonPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminFieldPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminFormPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminLayoutPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminNavTabsPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminSectionPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminTextPartial;
use YangSheep\YSCartEcpay\Support\CoreShippingContract;
use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;

defined( 'ABSPATH' ) || exit;

$tab = (string) $settings['tab'];
$copy = static function ( string $text ): void {
	YSAdminTextPartial::render( [ 'text' => $text, 'tag' => 'p', 'tone' => 'muted' ] );
};
$section = static function ( string $title, callable $body, bool $collapsible = false, bool $open = false ): void {
	YSAdminSectionPartial::open( [ 'title' => $title, 'variant' => $collapsible ? 'default' : 'flat', 'collapsible' => $collapsible, 'open' => $open ] );
	YSAdminLayoutPartial::stack_open( [ 'gap' => 3 ] );
	$body();
	YSAdminLayoutPartial::stack_close();
	YSAdminSectionPartial::close( [ 'collapsible' => $collapsible ] );
};
$field = static function ( string $label, string $name, array $control, string $hint = '', ?string $id = null ): void {
	YSAdminFieldPartial::open( [
		'label' => $label,
		'for' => $id ?? str_replace( '_', '-', $name ),
		'control' => array_replace( [ 'type' => 'input', 'name' => $name ], $control ),
		'hint' => $hint,
	] );
	YSAdminFieldPartial::close();
};
$toggle = static function ( string $label, string $name, bool $checked, string $hint = '', array $attrs = [], ?string $id = null ) use ( $field ): void {
	$field( $label, $name, [ 'type' => 'toggle', 'value' => '1', 'checked' => $checked, 'attrs' => $attrs ], $hint, $id );
};
$credentials = static function ( string $prefix, string $test_label ) use ( $settings, $field, $toggle ): void {
	$toggle( $test_label, 'ys_ec_ecpay_' . $prefix . '_test_mode', ! empty( $settings[ $prefix . '_test_mode' ] ) );
	$field( __( '商店代號', 'ys-cart-ecpay' ), 'ys_ec_ecpay_' . $prefix . '_merchant_id', [ 'value' => (string) $settings[ $prefix . '_merchant_id' ], 'attrs' => [ 'autocomplete' => 'off' ] ] );
	foreach ( [ 'hash_key' => __( 'Hash Key', 'ys-cart-ecpay' ), 'hash_iv' => __( 'Hash IV', 'ys-cart-ecpay' ) ] as $key => $label ) {
		$field( $label, 'ys_ec_ecpay_' . $prefix . '_' . $key, [
			'input_type' => 'password', 'value' => '',
			'attrs' => [ 'autocomplete' => 'new-password', 'placeholder' => ! empty( $settings[ $prefix . '_' . $key . '_is_set' ] ) ? __( '已儲存，留空不變更', 'ys-cart-ecpay' ) : '' ],
		] );
	}
};

$errors_file = __DIR__ . '/ecpay-settings-errors.php';
if ( ! is_file( $errors_file ) ) {
	YSAdminNoticePartial::render( [ 'text' => __( '設定提示檔案遺失，請重新安裝外掛。', 'ys-cart-ecpay' ), 'tone' => 'danger', 'attrs' => [ 'role' => 'alert' ] ] );
	return;
}
$errors = require $errors_file;
YSAdminLayoutPartial::stack_open( [ 'gap' => 3 ] );
if ( isset( $_GET['updated'] ) ) {
	YSAdminNoticePartial::render( [ 'text' => __( '綠界設定已儲存。', 'ys-cart-ecpay' ), 'tone' => 'success', 'attrs' => [ 'role' => 'status' ] ] );
}
// 設定寫入管線回傳的封閉錯誤碼，加上讀取時偵測到的付款方式清單錯誤（整合 27db9384）；對照舊樣板，
// 訊息與判準維持不變，同碼只顯示一次。
$visible_errors = array_unique( array_intersect( [
	sanitize_key( wp_unslash( (string) ( $_GET['settings_error'] ?? '' ) ) ),
	$settings['payment_list_error'] ?? '',
], array_keys( $errors ) ) );
foreach ( $visible_errors as $error ) {
	YSAdminNoticePartial::render( [ 'text' => $errors[ $error ], 'tone' => 'danger', 'attrs' => [ 'role' => 'alert' ] ] );
}
if ( class_exists( ProviderMaintenanceLock::class ) && ProviderMaintenanceLock::crashed_flag_present() ) {
	YSAdminNoticePartial::render( [ 'text' => __( '上一次儲存綠界設定沒有完成，綠界作業（建單、查詢、回呼、列印）目前都暫停。請在 API 設定頁重新輸入每一組 MerchantID、HashKey 和 HashIV，沒有使用的那一組勾選「清除此組憑證」，再儲存一次；儲存成功後就會恢復。', 'ys-cart-ecpay' ), 'tone' => 'danger', 'attrs' => [ 'role' => 'alert' ] ] );
}
$core_upgrade = class_exists( CoreShippingContract::class ) ? CoreShippingContract::upgrade_notice() : '';
if ( '' !== $core_upgrade ) {
	YSAdminTextPartial::render( [ 'text' => $core_upgrade, 'tag' => 'p', 'tone' => 'danger', 'id' => 'ys-ec-ecpay-core-upgrade' ] );
}
$items = [];
foreach ( (array) $settings['tabs'] as $key => $label ) {
	$items[] = [ 'label' => (string) $label, 'href' => add_query_arg( 'tab', (string) $key, (string) $settings['page_url'] ), 'active' => $tab === (string) $key ];
}
YSAdminNavTabsPartial::render( [ 'items' => $items, 'a11y' => [ 'aria_label' => __( '綠界設定分頁', 'ys-cart-ecpay' ) ] ] );
YSAdminFormPartial::render( [
	'id' => 'ys-cart-ecpay-settings-form',
	'action' => admin_url( 'admin-post.php' ),
	'hidden' => [ 'action' => 'ys_cart_ecpay_save_settings', 'ys_ec_ecpay_tab' => $tab ],
	'body' => static function () use ( $settings, $nonce_action, $tab, $section, $copy, $field, $toggle, $credentials ): void {
		wp_nonce_field( $nonce_action );
		$section( __( '供應商狀態', 'ys-cart-ecpay' ), static function () use ( $settings, $toggle ): void {
			$toggle( __( '啟用綠界 ECPay', 'ys-cart-ecpay' ), 'ys_ec_ecpay_enabled', ! empty( $settings['enabled'] ), __( '供應商啟用後，才會顯示並註冊對應的金流、物流方法。', 'ys-cart-ecpay' ), [ 'aria-controls' => 'ys-ec-ecpay-provider-settings', 'aria-expanded' => ! empty( $settings['enabled'] ) ? 'true' : 'false' ], 'ys-ec-ecpay-enabled' );
		} );
		YSAdminLayoutPartial::stack_open( [ 'id' => 'ys-ec-ecpay-provider-settings', 'attrs' => [ 'hidden' => empty( $settings['enabled'] ) ] ] );
		if ( 'api' === $tab ) {
			$section( __( '交易模式', 'ys-cart-ecpay' ), static function () use ( $settings, $copy, $field ): void {
				$copy( __( '綠界的金流分成幾種各自獨立的服務。以下列出本外掛目前支援與尚未支援的模式，未支援者僅供了解與提前申請。', 'ys-cart-ecpay' ) );
				$options = [];
				$mode_descriptions = [
					'redirect' => __( '目前支援', 'ys-cart-ecpay' ),
					'ecpg_web' => __( '全域切換尚未支援；綁卡信用卡已以付款方式提供', 'ys-cart-ecpay' ),
					'period' => __( '規劃中', 'ys-cart-ecpay' ),
				];
				foreach ( [ 'redirect' => __( '一般支付（導轉）', 'ys-cart-ecpay' ), 'ecpg_web' => __( '站內付 2.0 Web（特店專用）', 'ys-cart-ecpay' ), 'period' => __( '定期定額（訂閱）', 'ys-cart-ecpay' ) ] as $value => $label ) {
					$options[ $value ] = [ 'label' => $label, 'description' => $mode_descriptions[ $value ], 'disabled' => ! in_array( $value, (array) $settings['payment_modes_implemented'], true ) ];
				}
				$field( __( '交易模式', 'ys-cart-ecpay' ), 'ys_ec_ecpay_payment_mode', [ 'type' => 'radio_group', 'value' => (string) $settings['payment_mode'], 'options' => $options ] );
				$copy( __( '消費者跳轉到綠界付款頁完成付款，卡號全程不經過本站，因此沒有 PCI-DSS 負擔。', 'ys-cart-ecpay' ) );
				$copy( __( '涵蓋：信用卡、ATM 虛擬帳號、超商代碼、超商條碼。', 'ys-cart-ecpay' ) );
				YSAdminNoticePartial::render( [ 'text' => __( '這個模式不支援訂閱自動扣款——訂閱訂單會照常建立，但需要顧客自行付款。', 'ys-cart-ecpay' ), 'tone' => 'warning' ] );
				YSAdminSectionPartial::open( [ 'title' => __( '其他交易模式與開通資訊', 'ys-cart-ecpay' ), 'collapsible' => true ] );
				$copy( __( '由綠界的 JS 元件在本站頁面直接渲染付款欄位，消費者不離開結帳頁；卡號輸入後直送綠界，綠界官方載明此模式無需 PCI-DSS 認證。', 'ys-cart-ecpay' ) );
				$copy( __( '需要先向綠界申請開通此服務（一般特約商店預設沒有）。', 'ys-cart-ecpay' ) );
				$copy( __( 'v0.5.0 起，「信用卡（站內付 2.0 綁卡）」在「金流方式」分頁以獨立付款方式提供，可與導轉方式並存：訂閱商品用它綁卡自動續扣，一般商品可繼續走導轉。這裡的模式切換只影響一般支付。', 'ys-cart-ecpay' ) );
				$copy( __( '站內付 2.0 開通方式與伺服器資訊', 'ys-cart-ecpay' ) );
				YSAdminTextPartial::list( [ 'ordered' => true, 'items' => [
					__( '登入綠界廠商後台，向綠界業務或客服（02-2655-1775）申請開通「站內付 2.0」。', 'ys-cart-ecpay' ),
					__( '確認合約模式（代收付／新型閘道）與要開通的付款方式。', 'ys-cart-ecpay' ),
					__( '若綠界要求提供本站的伺服器來源 IP，可從下方複製。', 'ys-cart-ecpay' ),
				] ] );
				YSAdminTextPartial::render( [ 'text' => __( '伺服器對外 IP', 'ys-cart-ecpay' ), 'tag' => 'p', 'weight' => 'semibold' ] );
				YSAdminTextPartial::render( [ 'text' => __( '查詢中…', 'ys-cart-ecpay' ), 'id' => 'ys-ec-ecpay-server-ip', 'mono' => true, 'live' => 'polite', 'attrs' => [ 'data-server-endpoint' => rest_url( 'ys-ecommerce-headless/v1/admin/server/info' ), 'data-server-nonce' => wp_create_nonce( 'wp_rest' ), 'data-loading' => __( '查詢中…', 'ys-cart-ecpay' ), 'data-failed' => __( '查詢失敗', 'ys-cart-ecpay' ), 'data-network-error' => __( '連線錯誤', 'ys-cart-ecpay' ) ] ] );
				YSAdminButtonPartial::render( [ 'label' => __( '重新查詢', 'ys-cart-ecpay' ), 'type' => 'button', 'size' => 'sm', 'id' => 'ys-ec-ecpay-refresh-ip' ] );
				$copy( __( '綠界官方文件並未要求設定 IP 白名單；此處僅在綠界主動索取來源 IP 時提供方便複製。', 'ys-cart-ecpay' ) );
				$copy( __( '建立委託後由綠界自己排程扣款，每期扣款結果再回呼通知本站；金額固定、期數固定。', 'ys-cart-ecpay' ) );
				$copy( __( '與本站訂閱模組的對接流程尚未實作。', 'ys-cart-ecpay' ) );
				$copy( __( '另有「信用卡幕後授權」（卡號由本站直接傳送給綠界）需通過 PCI-DSS SAQ-D 認證，本外掛不支援、也不規劃支援。', 'ys-cart-ecpay' ) );
				YSAdminSectionPartial::close( [ 'collapsible' => true ] );
			} );
			YSAdminNoticePartial::render( [ 'text' => __( '更換金鑰會造成原本已綁定付款的用戶失效，請小心操作。進行中的付款與物流單也可能受影響。', 'ys-cart-ecpay' ), 'tone' => 'warning' ] );
			$section( __( 'API 連線設定', 'ys-cart-ecpay' ), static function () use ( $settings, $credentials, $copy, $field ): void {
				$credentials( 'payment', __( '金流測試模式', 'ys-cart-ecpay' ) );
				$copy( ! empty( $settings['payment_test_mode'] ) ? __( '目前為測試環境：交易送往 payment-stage.ecpay.com.tw，不會真的扣款。請填綠界提供的測試商店代號與金鑰。', 'ys-cart-ecpay' ) : __( '目前為正式環境：交易送往 payment.ecpay.com.tw，會真實扣款。請確認填的是綠界核發的正式商店代號與金鑰。', 'ys-cart-ecpay' ) );
				$copy( __( '共用此組的物流會一起套用上方金流的測試模式與商店設定。', 'ys-cart-ecpay' ) );
				YSAdminSectionPartial::open( [ 'title' => __( '信用卡退款進階設定（選填）', 'ys-cart-ecpay' ), 'collapsible' => true ] );
				$field( __( '商家檢查碼（選填）', 'ys-cart-ecpay' ), 'ys_ec_ecpay_payment_credit_check_code', [ 'input_type' => 'password', 'value' => '', 'attrs' => [ 'autocomplete' => 'new-password', 'placeholder' => ! empty( $settings['payment_credit_check_code_is_set'] ) ? __( '已儲存，留空不變更', 'ys-cart-ecpay' ) : '' ] ], __( '一般收款與儲存設定不需要，沒有可留空；外掛的信用卡退款查詢需要使用。', 'ys-cart-ecpay' ) );
				$copy( __( '請至綠界後台「信用卡收單 → 信用卡授權資訊」查看。', 'ys-cart-ecpay' ) );
				YSAdminTextPartial::render( [ 'text' => __( '綠界官方說明', 'ys-cart-ecpay' ), 'href' => 'https://developers.ecpay.com.tw/2894/', 'target' => '_blank', 'rel' => 'noopener noreferrer' ] );
				YSAdminSectionPartial::close( [ 'collapsible' => true ] );
			} );
			$section( __( '物流 API 設定', 'ys-cart-ecpay' ), static function () use ( $settings, $credentials, $copy, $field, $toggle ): void {
				$copy( __( 'B2C 與 C2C 可分別停用、共用金流設定，或使用各自的物流商店設定。', 'ys-cart-ecpay' ) );
				foreach ( [ 'logistics_b2c_home' => __( 'B2C 超商／宅配', 'ys-cart-ecpay' ), 'logistics_c2c' => __( 'C2C 店到店', 'ys-cart-ecpay' ) ] as $prefix => $label ) {
					$mode = (string) $settings[ $prefix . '_source_mode' ];
					$options = [ 'disabled' => __( '不啟用', 'ys-cart-ecpay' ), 'payment' => __( '共用金流設定', 'ys-cart-ecpay' ), 'separate' => __( '使用獨立物流設定', 'ys-cart-ecpay' ) ];
					if ( 'legacy' === $mode ) { $options['legacy'] = __( '保留舊版設定', 'ys-cart-ecpay' ); }
					$id = 'ys-ec-ecpay-' . $prefix;
					$field( $label . ' — ' . __( '使用設定', 'ys-cart-ecpay' ), 'ys_ec_ecpay_' . $prefix . '_source', [ 'type' => 'select', 'value' => $mode, 'options' => $options, 'attrs' => [ 'aria-controls' => $id . '-fields', 'data-ys-ecpay-logistics-source' => '' ] ], __( '共用時沿用上方金流的環境與金鑰；選擇「使用獨立物流設定」才會顯示本組欄位。', 'ys-cart-ecpay' ), $id . '-source' );
					// 不用 JS 時仍能填寫；既有 admin-settings.js 只在 separate 時展開並啟用。
					YSAdminLayoutPartial::stack_open( [ 'id' => $id . '-fields' ] );
					$copy( __( '獨立物流設定', 'ys-cart-ecpay' ) );
					$credentials( $prefix, $label . ' — ' . __( '測試模式', 'ys-cart-ecpay' ) );
					$toggle( __( '清除此組憑證', 'ys-cart-ecpay' ), 'ys_ec_ecpay_' . $prefix . '_clear', false, __( '勾選並儲存後，清除此組的測試模式與商店設定。', 'ys-cart-ecpay' ) );
					YSAdminLayoutPartial::stack_close();
				}
				$b2c = 'disabled' !== (string) $settings['logistics_b2c_home_source_mode'];
				$c2c = 'disabled' !== (string) $settings['logistics_c2c_source_mode'];
				$family = (string) $settings['home_credential_family'];
				$conflict = ( 'c2c' === $family && ! $c2c ) || ( 'b2c_home' === $family && ! $b2c );
				if ( ( $b2c && $c2c ) || $conflict ) {
					YSAdminSectionPartial::open( [ 'title' => __( '宅配使用的設定', 'ys-cart-ecpay' ), 'collapsible' => true, 'open' => $conflict ] );
					if ( $conflict ) { YSAdminNoticePartial::render( [ 'tone' => 'warning', 'text' => __( '宅配目前指向的那一組已設為「不啟用」，黑貓／郵局宅配將沒有可用的設定。請改選另一組，或把該組重新啟用。', 'ys-cart-ecpay' ) ] ); }
					$field( __( '黑貓／郵局宅配使用', 'ys-cart-ecpay' ), 'ys_ec_ecpay_home_credential_family', [ 'type' => 'select', 'value' => $family, 'options' => [ 'b2c_home' => __( 'B2C／宅配這組', 'ys-cart-ecpay' ), 'c2c' => __( 'C2C 這組', 'ys-cart-ecpay' ) ] ], __( '黑貓／郵局宅配依綠界合約可能掛在 B2C 或 C2C 的商店代號下；兩組都有使用時，請依綠界實際為你開通宅配的那一組選擇。', 'ys-cart-ecpay' ) );
					YSAdminSectionPartial::close( [ 'collapsible' => true ] );
				}
			} );
		}
		if ( 'payment' === $tab ) {
			$section( __( '金流方式', 'ys-cart-ecpay' ), static function () use ( $settings, $toggle, $field, $copy ): void {
				$copy( __( '以下為一般支付（導轉）可用的付款方式。消費者會跳到綠界付款頁完成付款，卡號全程不經過本站。「信用卡（站內付 2.0 綁卡）」例外：卡號在本站頁面由綠界元件收取、直送綠界，付款成功後可自動續扣訂閱。', 'ys-cart-ecpay' ) );
				foreach ( (array) $settings['payment_methods'] as $key => $method ) {
					$toggle( is_array( $method ) ? (string) $method['label'] : (string) $method, 'ys_ec_ecpay_' . $key . '_enabled', ! empty( $settings[ $key . '_enabled' ] ), is_array( $method ) ? (string) ( $method['activation'] ?? '' ) : '' );
				}
				$copy( __( '標示「需先向綠界申請開通」的方式預設關閉。沒開通就開啟，消費者會走到綠界付款頁才被擋下——請先在綠界廠商後台確認已開通再啟用。', 'ys-cart-ecpay' ) );
				$copy( __( '分期期數', 'ys-cart-ecpay' ) );
				$field( __( '開放的期數（逗號分隔）', 'ys-cart-ecpay' ), 'ys_ec_ecpay_credit_installment_periods', [ 'value' => (string) $settings['credit_installment_periods'], 'attrs' => [ 'placeholder' => '3,6,12' ] ], sprintf( __( '綠界接受的期數：%s（30N 為永豐 30 期；5、8、9、10 需為閘道商合約）。只填你已向綠界開通的期數；不在清單內的值會被忽略。留空則「信用卡分期」不會出現在結帳頁。', 'ys-cart-ecpay' ), implode( '、', (array) $settings['credit_installment_periods_allowed'] ) ) );
				YSAdminSectionPartial::open( [ 'title' => __( '分期手續費怎麼算？', 'ys-cart-ecpay' ), 'collapsible' => true ] );
				$copy( __( '綠界導轉的分期，期數是消費者在綠界付款頁上選的——我們送出訂單時還不知道最後會分幾期，因此沒辦法在結帳頁依期數加收手續費。', 'ys-cart-ecpay' ) );
				$copy( __( '要讓消費者負擔分期成本，用綠界自己的「消費者自費分期」：', 'ys-cart-ecpay' ) );
				$copy( __( '訂單滿 1,000 元時綠界會在付款頁提供，手續費由消費者一次付清，商家收到全額，不需要我們加價。它是信用卡一次付清與分期的附加服務，預設就開著（一般前台會員無法申請關閉；特約會員要關閉請洽所屬業務）。', 'ys-cart-ecpay' ) );
				$copy( __( '綠界規則：若廠商未開通所選期數，交易會自動改為信用卡一次付清。這是一筆看起來成功的交易，消費者卻沒有分到期。本外掛會比對綠界回報的實際期數，落回一次付清時在訂單的付款紀錄留下標記並寫入錯誤日誌。', 'ys-cart-ecpay' ) );
				$copy( __( '綠界規則：分期不可與紅利折抵、定期定額同時設定；銀聯卡不支援分期；卡號判定為簽帳金融卡時綠界會擋下分期交易。', 'ys-cart-ecpay' ) );
				YSAdminSectionPartial::close( [ 'collapsible' => true ] );
			} );
		}
		if ( 'shipping' === $tab ) {
			$section( __( '寄件人資料', 'ys-cart-ecpay' ), static function () use ( $settings, $field ): void {
				foreach ( [ 'name' => __( '寄件人姓名', 'ys-cart-ecpay' ), 'phone' => __( '寄件人電話', 'ys-cart-ecpay' ), 'zipcode' => __( '郵遞區號', 'ys-cart-ecpay' ), 'address' => __( '寄件地址', 'ys-cart-ecpay' ) ] as $key => $label ) { $field( $label, 'ys_ec_ecpay_sender_' . $key, [ 'value' => (string) $settings[ 'sender_' . $key ] ] ); }
			} );
			$section( __( '物流方式', 'ys-cart-ecpay' ), static function () use ( $settings, $toggle, $field, $copy ): void {
				$copy( __( '超商 B2C／C2C 與宅配能力以綠界後台對該 MerchantID 的實際開通狀態為準；宅配使用哪組憑證請在 API 設定明確指定。', 'ys-cart-ecpay' ) );
				$channels = [ 'b2c' => __( 'B2C 大宗寄倉', 'ys-cart-ecpay' ), 'c2c' => __( 'C2C 店到店', 'ys-cart-ecpay' ), 'home' => __( '宅配', 'ys-cart-ecpay' ) ];
				$temperatures = [ '0001' => __( '常溫', 'ys-cart-ecpay' ), '0002' => __( '冷藏', 'ys-cart-ecpay' ), '0003' => __( '冷凍', 'ys-cart-ecpay' ) ];
				foreach ( (array) $settings['shipping_methods'] as $key => $method ) {
					$toggle( (string) ( $method['label'] ?? $key ), 'ys_ec_ecpay_' . $key . '_enabled', ! empty( $settings[ $key . '_enabled' ] ), implode( ' · ', [ (string) ( $method['id'] ?? '' ), (string) ( $channels[ $method['channel'] ?? '' ] ?? '' ), (string) ( $temperatures[ $method['temperature'] ?? '' ] ?? '' ), (string) ( $method['logistics_subtype'] ?? '' ) ] ) );
					if ( ! empty( $method['supports_return_store'] ) ) { $field( __( '退貨門市代號（選填）', 'ys-cart-ecpay' ), 'ys_ec_ecpay_' . $key . '_return_store_id', [ 'value' => (string) ( $method['return_store_id'] ?? '' ), 'attrs' => [ 'autocomplete' => 'off' ] ], __( '綠界規定僅 7-ELEVEN 交貨便適用此欄位，且為選填——未填寫時退貨會退回原寄件門市。', 'ys-cart-ecpay' ) ); }
					if ( ! empty( $method['requires_goods_weight'] ) ) { $field( __( '包裹預設重量（公斤，必填）', 'ys-cart-ecpay' ), 'ys_ec_ecpay_' . $key . '_goods_weight', [ 'input_type' => 'number', 'value' => (string) ( $method['goods_weight'] ?? '' ), 'attrs' => [ 'step' => '0.001', 'min' => '0', 'max' => '20' ] ], __( '綠界規定中華郵政建單必填重量（上限 20 公斤）。訂單本身算得出重量時優先使用訂單的值，此處為後援；未填寫時這個方式無法啟用。', 'ys-cart-ecpay' ) ); }
				}
				$copy( __( '運費、免運門檻與排序由 YS CART 物流設定管理。', 'ys-cart-ecpay' ) );
				YSAdminTextPartial::render( [ 'text' => __( '前往物流設定', 'ys-cart-ecpay' ), 'href' => (string) $settings['shipping_settings_url'], 'tone' => 'primary' ] );
				$copy( __( '貨到付款是否代收，由訂單實際的付款方式決定，不需要（也不能）在這裡另外開關。', 'ys-cart-ecpay' ) );
			} );
		}
		if ( 'diagnostics' === $tab ) {
			$section( __( '回呼網址', 'ys-cart-ecpay' ), static function () use ( $settings ): void {
				foreach ( (array) $settings['callback_urls'] as $label => $url ) { YSAdminTextPartial::render( [ 'text' => ucwords( str_replace( '_', ' ', (string) $label ) ) . ': ' . (string) $url, 'tag' => 'p', 'mono' => true ] ); }
			} );
		}
		YSAdminLayoutPartial::stack_close();
	},
] );
YSAdminLayoutPartial::stack_close();
