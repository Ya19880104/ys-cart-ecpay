<?php
declare(strict_types=1);

/** Real Addon init/controller/template and real Core route/assets/UI/Partials; only settings/WP/shell are finite. */
require dirname( __DIR__ ) . '/fixtures/ecpay-real-core-admin-ui.php';

use YangSheep\Ecommerce\Admin\YSAdminAssets as Assets;
use YangSheep\Ecommerce\Admin\YSAdminApp as Shell;
use YangSheep\Ecommerce\YSEcommerce;
use YangSheep\YSCartEcpay\Admin\EcpaySettings as Page;
use YangSheep\YSCartEcpay\Plugin;
use YangSheep\YSCartEcpay\Support\Settings;

$pass073 = 0; $fail073 = 0;
function ui073( string $name, bool $pass ): void { global $pass073, $fail073; $pass ? ++$pass073 : ++$fail073; echo ( $pass ? 'PASS ' : 'FAIL ' ) . $name . "\n"; }
function dom073( string $html ): DOMXPath {
    $dom = new DOMDocument(); $before = libxml_use_internal_errors( true );
    $dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET ); libxml_clear_errors(); libxml_use_internal_errors( $before );
    return new DOMXPath( $dom );
}
function one073( DOMXPath $xp, string $path ): ?DOMElement { $node = $xp->query( $path )->item( 0 ); return $node instanceof DOMElement ? $node : null; }

YSEcommerce::$settings = [ Settings::ENABLED => '1', 'ys_provider_ys_ecpay_enabled' => '1', 'ys_capability_ys_ecpay_payment_enabled' => '1',
    'ys_capability_ys_ecpay_shipping_enabled' => '1', 'currency' => 'TWD', 'ys_ec_ecpay_payment_mode' => 'redirect',
    Settings::LOGISTICS_SOURCE_KEYS['b2c_home'] => 'disabled', Settings::LOGISTICS_SOURCE_KEYS['c2c'] => 'disabled' ];
$merchant = 'synthetic-"<svg/onload=alert(1)>';
foreach ( [ Settings::PAYMENT_KEYS, Settings::LOGISTICS_B2C_HOME_KEYS, Settings::LOGISTICS_C2C_KEYS ] as $keys ) {
    YSEcommerce::$settings[ $keys['test_mode'] ] = '1'; YSEcommerce::$settings[ $keys['merchant_id'] ] = $merchant;
    // settings_for_render only asks whether stored material exists; this marker is never decrypted or used for signing.
    YSEcommerce::$settings[ $keys['hash_key'] ] = 'synthetic-stored-marker-not-a-secret';
    YSEcommerce::$settings[ $keys['hash_iv'] ] = 'synthetic-stored-marker-not-a-secret';
}
$settings_before = YSEcommerce::$settings;
Plugin::instance()->init(); // Actual registration; cron APIs above only record synthetic calls, no event is run.
$registered = false;
foreach ( $GLOBALS['ecpay_ui_hooks']['ys_ec_admin_kh_addon_routes'] ?? [] as $group ) {
    foreach ( $group as [ $callback ] ) { if ( $callback === [ Page::class, 'kh_addon_routes' ] ) { $registered = true; } }
}
ui073( 'actual Plugin init registers its genuine Core-backend route declaration', $registered );
ui073( 'actual Plugin init does not replace the shipping number issued by Core', ! isset( $GLOBALS['ecpay_ui_hooks']['ys_ec_shipping_merchant_trade_no'] ) );
$late_success_filter = 'ys_ec_redirect_late_success_recorded';
ui073( 'actual Plugin declares late-success records for ECPay redirect payments',
    true === apply_filters( $late_success_filter, false, 'ecpay', 'ys_ec_ecpay_credit' ) );
ui073( 'ECPay leaves other providers late-success declarations intact',
    false === apply_filters( $late_success_filter, false, 'payuni', 'ys_ec_payuni' )
    && true === apply_filters( $late_success_filter, true, 'another_provider', 'another_gateway' ) );
// 站內付有沒有送出付款確認：真的 init() 掛上的回報，四個參數都要傳到（內容由 v115 驗）。
$sent_at = time();
$hosted_payment = [ 'ecpay_ecpg_flow' => 'pay', 'ecpay_operation_key' => 'synthetic-operation', 'ecpay_merchant_trade_no' => 'SYNTHETIC1',
    'ys_payment_attempt' => [ 'id' => 'SYNTHETIC1' ],
    'ys_payment_dispatch' => [ 'operation_key' => 'synthetic-operation', 'ecpay_browser_authorization' => [ 'state' => 'sent', 'sent_at' => $sent_at ] ] ];
ui073( 'actual Plugin reports when a hosted card confirmation was sent, and never as unsent',
    [ 'first' => $sent_at, 'last' => $sent_at, 'name' => '' ] === apply_filters( 'ys_ec_payment_charge_sent', null, $hosted_payment, 'ecpay', 'ys_ec_ecpay_ecpg_credit' )
    && false === apply_filters( 'ys_ec_page_payment_unsent', false, $hosted_payment, 'ecpay', 'ys_ec_ecpay_ecpg_credit' ) );
if ( class_exists( \YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo::class ) ) {
    unset( $hosted_payment['ys_payment_dispatch']['ecpay_browser_authorization'] );
    $hosted_payment['_ys_payment_ref_seq'] = 1;
    $hosted_payment['_ys_payment_refs'] = [ [ 'index' => 1, 'number' => 'SYNTHETIC1', 'provider' => 'ecpay', 'operation_key' => 'synthetic-operation' ] ];
    ui073( 'actual Plugin reports a hosted card payment that was never confirmed as unsent',
        true === apply_filters( 'ys_ec_page_payment_unsent', false, $hosted_payment, 'ecpay', 'ys_ec_ecpay_ecpg_credit' )
        && null === apply_filters( 'ys_ec_payment_charge_sent', null, $hosted_payment, 'ecpay', 'ys_ec_ecpay_ecpg_credit' ) );
}
$_GET = [ 'page' => 'ys-provider-ecpay' ];
$routes = apply_filters( 'ys_ec_admin_kh_addon_routes', [] );
ui073( 'actual Core accepts only the declared empty action for the Addon settings page', ( $routes['ys-provider-ecpay'] ?? null ) === [ '' ]
    && Assets::is_rebuilt_request() && Assets::addon_rebuilt_routes()['ys-provider-ecpay'] === [ '' ] );
ui073( 'route declaration keeps the pages declared by other plugins and only owns its own page',
    Page::kh_addon_routes( [ 'other-page' => [ 'owned' ] ] ) === [ 'other-page' => [ 'owned' ], 'ys-provider-ecpay' => [ '' ] ] );

$api = ecpay_ui_capture(); $xp = dom073( $api['html'] );
ui073( 'real controller opens the shell and real shared navigation without the legacy inner page wrapper',
    $api['status'] === 200 && count( $api['shell'] ) === 1 && ! str_contains( $api['html'], 'class="ysca-page-root"' )
    && one073( $xp, '//*[@role="navigation"]' ) !== null && ! str_contains( $api['html'], '<!-- ysca-' ) );
$nav = [];
foreach ( $xp->query( '//*[@role="navigation"]//*[@data-ys-kh-href]' ) as $button ) {
    parse_str( (string) parse_url( $button->getAttribute( 'data-ys-kh-href' ), PHP_URL_QUERY ), $target );
    if ( ( $target['page'] ?? null ) === 'ys-provider-ecpay' ) { $nav[] = $target['tab'] ?? null; }
}
ui073( 'real Core navigation targets the four existing Addon tabs without inventing a new endpoint', $nav === [ 'api', 'payment', 'shipping', 'diagnostics' ] );
$form = one073( $xp, '//form[@id="ys-cart-ecpay-settings-form"]' );
$save = one073( $xp, '//button[@type="submit" and @form="ys-cart-ecpay-settings-form"]' );
$nonce = one073( $xp, '//form[@id="ys-cart-ecpay-settings-form"]//input[@name="_wpnonce"]' );
ui073( 'actual page-head Button Partial targets the real POST form and original nonce action',
    $form !== null && $form->getAttribute( 'method' ) === 'post' && $form->getAttribute( 'action' ) === admin_url( 'admin-post.php' )
    && $save !== null && $nonce !== null && wp_verify_nonce( $nonce->getAttribute( 'value' ), 'ys_cart_ecpay_save_settings' )
    && one073( $xp, '//form//input[@name="action"]' )?->getAttribute( 'value' ) === 'ys_cart_ecpay_save_settings' );
$passwords = $xp->query( '//input[@type="password"]' ); $blank = $passwords->length > 0;
foreach ( $passwords as $password ) { $blank = $blank && $password->getAttribute( 'value' ) === ''; }
ui073( 'saved secret indicators do not emit stored markers or populate password controls', $blank && ! str_contains( $api['html'], 'synthetic-stored-marker-not-a-secret' ) );
ui073( 'real Field rendering preserves the escaped synthetic merchant value without injecting an SVG or event attribute',
    one073( $xp, '//input[@name="ys_ec_ecpay_payment_merchant_id"]' )?->getAttribute( 'value' ) === $merchant
    && $xp->query( '//svg[@onload] | //*[@onload]' )->length === 0 );
ui073( 'actual Addon controller enqueues its existing settings script', in_array( 'ys-cart-ecpay-admin-settings', array_column( $api['assets'], 1 ), true ) );

$GLOBALS['ecpay_ui_assets'] = []; Assets::enqueue( 'ys_page_ys-provider-ecpay' ); $assets = $GLOBALS['ecpay_ui_assets'];
$styles = array_column( array_filter( $assets, static fn( $item ): bool => $item[0] === 'style' ), 1 );
$scripts = array_column( array_filter( $assets, static fn( $item ): bool => $item[0] === 'script' ), 1 );
ui073( 'actual Core asset entry chooses Khamba styles/runtime and excludes the legacy body bridge for this declared route',
    in_array( 'ys-cart-kh-theme', $styles, true ) && in_array( 'ys-cart-kh-shell', $scripts, true )
    && ! in_array( 'ys-cart-admin-legacy-bridge', $styles, true ) );

$shipping = ecpay_ui_capture( 'shipping' ); $sx = dom073( $shipping['html'] );
ui073( 'the logistics tab points to the real Core shipping-settings entry rather than introducing another fee form',
    one073( $sx, '//a[@href="' . admin_url( 'admin.php?page=ys-ec-shipping' ) . '"]' ) !== null
    && $sx->query( '//input[contains(@name,"base_fee") or contains(@name,"free_threshold")]' )->length === 0
    && one073( $sx, '//input[@name="ys_ec_ecpay_sender_name"]' ) !== null );
$legacy = ecpay_ui_capture( 'shipping', 'unlisted' );
ui073( 'an undeclared action retains the legacy wrapper while using the same real Core helpers and shipping-settings link',
    ! Assets::is_rebuilt_request() && str_contains( $legacy['html'], 'class="ysca-page-root"' )
    && str_contains( $legacy['html'], esc_url( admin_url( 'admin.php?page=ys-ec-shipping' ) ) ) );

$GLOBALS['ecpay_ui_permission'] = false; $denied = ecpay_ui_capture();
ui073( 'actual controller permission refusal happens before settings form, shell or script publication',
    $denied['status'] === 403 && $denied['html'] === '' && $denied['shell'] === [] && $denied['assets'] === [] );
$GLOBALS['ecpay_ui_permission'] = true;
ui073( 'all UI observations are read-only for the finite settings store', YSEcommerce::$settings === $settings_before );
$actual_files = [];
foreach ( [ 'Admin\Ui\YSAdminUi', 'Admin\YSAdminAssets', 'Admin\Partials\YSAdminSectionPartial', 'Admin\Partials\YSAdminFieldPartial',
    'Admin\Partials\YSAdminButtonPartial', 'Admin\Partials\YSAdminNoticePartial', 'Admin\Partials\YSAdminNavTabsPartial' ] as $suffix ) {
    $class = 'YangSheep\Ecommerce\\' . $suffix; $file = ( new ReflectionClass( $class ) )->getFileName();
    $actual_files[ $class ] = $file;
    ui073( $suffix . ' is the actual selected Core file, not an Addon Partial/capability stub',
        str_replace( chr( 92 ), '/', $file ) === rtrim( str_replace( chr( 92 ), '/', $core ), '/' ) . '/src/' . str_replace( chr( 92 ), '/', $suffix ) . '.php' );
}
echo 'ACTUAL_CORE_FILES ' . json_encode( $actual_files, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n";
echo 'ACTUAL_CORE_ASSET_INPUTS ' . json_encode( $GLOBALS['ecpay_ui_asset_inputs'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n";
echo "MODELS actual_Addon_init_SettingsController_template; actual_Core_Ui_Assets_Partials; finite_Settings_WP_hooks_nonces_assets_outer_shell; no_save_pipeline_no_JS_browser_no_native_site; provider_http=false; child_count=0\n";
echo 'RESULT ' . $pass073 . ' PASS / ' . $fail073 . " FAIL\n";
exit( $fail073 > 0 || [] !== $GLOBALS['ecpay_ui_harness'] ? 2 : 0 );
