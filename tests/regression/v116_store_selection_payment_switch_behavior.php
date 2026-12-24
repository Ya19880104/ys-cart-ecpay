<?php
declare(strict_types=1);

/**
 * 先選好超商門市、再改付款方式：綠界電子地圖只收「要不要代收」（IsCollection），所以不代收的付款方式之間互換
 * 不影響門市，訂單照樣成立；代收與不代收之間真的換了才要重選，句子寫實際改成什麼，選店憑證不會被用掉。
 *
 * 真的與替身見 fixtures/store_selection_checkout.php。
 *
 * Run: YS_CORE_SOURCE_ROOT=<核心> php tests/regression/v116_store_selection_payment_switch_behavior.php
 */
require __DIR__ . '/fixtures/store_selection_checkout.php';

use StoreSelectionCheckout as Checkout;
use YangSheep\YSCartEcpay\Plugin;
use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayStoreSelector as Selector;
use YangSheep\YSCartEcpay\Support\ShippingMethodOperability;

const TO_COLLECTION = '付款方式改成貨到付款，請重新選擇門市。';
const TO_PREPAID    = '付款方式從貨到付款改成其他方式，請重新選擇門市。';

$_COOKIE['ys_ec_session'] = str_repeat( 'a1', 16 );

// 不代收之間互換：信用卡選的門市，改成 ATM、LINE Pay 都能下單。
foreach ( [ 'ys_ec_ecpay_atm', 'ys_ec_linepay_direct', 'ys_ec_ecpay_credit' ] as $payment ) {
	$data = Checkout::select_store( 'ys_ec_ecpay_credit' );
	Checkout::check( "選店時是信用卡、送出時是 {$payment}：送出前的檢查沒有錯誤", 'N' === $data['collection'] && [] === Checkout::validate( $data, $payment ), Checkout::validate( $data, $payment ) );
	$result = Checkout::order( $data, $payment );
	Checkout::check( "選店時是信用卡、送出時是 {$payment}：訂單拿到選好的門市與實際的付款方式", true === $result['ok'] && '991122' === ( $result['store'] ?? '' )
		&& $payment === ( $result['service']['payment_method_id'] ?? '' ) && 'prepaid' === ( $result['service']['collection_mode'] ?? '' ) && ! Checkout::held( $data ), $result );
	Checkout::check( "選店時是信用卡、送出時是 {$payment}：同一次選店不能再用第二次", [] !== Checkout::validate( $data, $payment ) );
}

// 代收與不代收之間：要重選，寫出改成什麼；憑證留著，改回去照樣能下單。
$data = Checkout::select_store( 'ys_ec_ecpay_credit' );
Checkout::check( '改成貨到付款：送出前的檢查寫出要重選門市', [ TO_COLLECTION ] === Checkout::validate( $data, 'ys_ec_cod' ), Checkout::validate( $data, 'ys_ec_cod' ) );
$refused = Checkout::order( $data, 'ys_ec_cod' );
Checkout::check( '改成貨到付款：建單時同樣擋下，同一句', false === $refused['ok'] && TO_COLLECTION === $refused['message'] && Checkout::held( $data ), $refused );
Checkout::check( '改回信用卡：原本的門市照樣能下單', true === Checkout::order( $data, 'ys_ec_ecpay_credit' )['ok'] );

$data = Checkout::select_store( 'ys_ec_cod' );
Checkout::check( '貨到付款選的門市是代收的地圖選的', 'Y' === $data['collection'], $data );
Checkout::check( '從貨到付款改成信用卡：寫出要重選門市', [ TO_PREPAID ] === Checkout::validate( $data, 'ys_ec_ecpay_credit' ), Checkout::validate( $data, 'ys_ec_ecpay_credit' ) );
Checkout::check( '從貨到付款改成 ATM：建單時同樣擋下，憑證留著', TO_PREPAID === ( Checkout::order( $data, 'ys_ec_ecpay_atm' )['message'] ?? '' ) && Checkout::held( $data ) );
$result = Checkout::order( $data, 'ys_ec_cod' );
Checkout::check( '付款方式沒有變：貨到付款照樣能下單', true === $result['ok'] && 'collect' === $result['service']['collection_mode'], $result );

// 其他條件照舊要相符。
$data = Checkout::select_store( 'ys_ec_ecpay_credit' );
Checkout::check( '門市代號不同照樣擋下', [] !== Checkout::validate( array_merge( $data, [ 'cvs_store_id' => '991123' ] ), 'ys_ec_ecpay_atm' ) );
Checkout::check( '換成另一種超商物流照樣擋下', [] !== Checkout::validate( $data, 'ys_ec_ecpay_atm', 'ys_ec_ecpay_ship_family_c2c' ) );

// 不支援代收的物流方式配貨到付款：兩邊都是「不代收」，要另外擋。
set_transient( 'ys_ec_ecpay_sel_nocod', [
	'shipping_id' => 'ys_ec_ecpay_ship_post', 'logistics_subtype' => 'POST', 'store_id' => '991122', 'collection_mode' => 'N', 'payment_method' => 'ys_ec_ecpay_credit',
	'cart_scope' => 'default', 'context' => 'checkout', 'authority_marker' => '', 'subscription_id' => 0, 'principal' => Selector::current_principal( 'default' ),
] );
$post = [ 'cart_scope' => 'default', 'cvs_store_id' => '991122', 'ecpay_store_token' => 'nocod' ];
Checkout::check( '不支援代收的物流方式配貨到付款照樣擋下', '這個物流方式不支援貨到付款，這次沒有採用。請改選其他物流方式，或改用其他付款方式。' === Selector::verify_selection( $post, 'ys_ec_ecpay_ship_post', 'ys_ec_cod' )
	&& null === Selector::verify_selection( $post, 'ys_ec_ecpay_ship_post', 'ys_ec_ecpay_credit' ), Selector::verify_selection( $post, 'ys_ec_ecpay_ship_post', 'ys_ec_cod' ) );

// 結帳頁的腳本：核心的選店腳本在頁面上、綠界物流有啟用才載入；兩句話和伺服器擋下時同一份。
Plugin::instance()->init();
$footer = array_values( array_filter( Checkout::$actions['wp_footer'] ?? [], static fn( array $row ): bool => $row[0] < 20 ) );
Checkout::check( '結帳頁腳本在頁尾印出腳本（20）之前掛上', 1 === count( $footer ), count( $footer ) );
$load = static function ( array $enqueued, bool $any ) use ( $footer ): array {
	Checkout::$enqueued = $enqueued;
	Checkout::$scripts  = [];
	ShippingMethodOperability::$any = $any;
	if ( isset( $footer[0] ) ) {
		( $footer[0][1] )();
	}
	return Checkout::$scripts;
};
Checkout::check( '不是結帳頁：不載入', [] === $load( [], true ) );
Checkout::check( '綠界物流沒有啟用：不載入', [] === $load( [ 'ys-ec-store-selector' ], false ) );
$scripts = $load( [ 'ys-ec-store-selector' ], true );
Checkout::check( '結帳頁：載入一支，排在核心的選店腳本之後，檔案存在', 1 === count( $scripts ) && [ 'ys-ec-store-selector' ] === current( $scripts )[1]
	&& is_file( str_replace( YS_CART_ECPAY_URL, YS_CART_ECPAY_DIR, (string) current( $scripts )[0] ) ), $scripts );
$localized = current( Checkout::$localized ) ?: [ '', [] ];
Checkout::check( '結帳頁與送出結帳用同一組句子', 'ysCartEcpayCheckoutStore' === $localized[0]
	&& [ 'codMethod' => 'ys_ec_cod', 'toCollection' => TO_COLLECTION, 'toPrepaid' => TO_PREPAID ] === $localized[1], $localized );

Checkout::finish();
