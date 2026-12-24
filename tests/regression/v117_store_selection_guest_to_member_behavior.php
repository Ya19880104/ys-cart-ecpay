<?php
declare(strict_types=1);

/**
 * 訪客選好超商門市後，在結帳時建立帳號或登入：同一個瀏覽器、同一台購物車的門市照樣有效，不用重選。
 *
 * 證明是同一個人的憑據是「這個請求自己帶著選店當時那台訪客購物車的密鑰」（cookie，或 headless 的 X-YS-Guest-Token）。
 * 只拿到選店憑證、密鑰不同、不是同一台購物車、會員選的門市、結帳以外的選店，一律照舊擋下，憑證留著。
 *
 * 真的與替身見 fixtures/store_selection_checkout.php。
 *
 * Run: YS_CORE_SOURCE_ROOT=<核心> php tests/regression/v117_store_selection_guest_to_member_behavior.php
 */
require __DIR__ . '/fixtures/store_selection_checkout.php';

use StoreSelectionCheckout as Checkout;

const PAYMENT  = 'ys_ec_ecpay_credit';
const REFUSED  = [ '取貨門市的選擇無效，請重新選擇門市。' ];
const GUEST    = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
const STRANGER = 'b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2';

/** 換成下一個請求的身分：會員編號（0＝訪客）、cookie、headless 的訪客 header。 */
$request = static function ( int $user, array $cookies = [], string $header = '' ): void {
	Checkout::$user = $user;
	$_COOKIE        = $cookies;
	unset( $_SERVER['HTTP_X_YS_GUEST_TOKEN'] );
	if ( '' !== $header ) {
		$_SERVER['HTTP_X_YS_GUEST_TOKEN'] = $header;
	}
};
/** 擋下：檢查與建單都不過、同一句、憑證留著。 */
$refused = static function ( string $label, array $data ): void {
	$result = Checkout::order( $data, PAYMENT );
	Checkout::check( $label, REFUSED === Checkout::validate( $data, PAYMENT ) && false === $result['ok'] && REFUSED[0] === $result['message'] && Checkout::held( $data ),
		[ Checkout::validate( $data, PAYMENT ), $result ] );
};

// 結帳時勾「建立帳號」：核心在同一個請求裡登入新會員，cookie 還是訪客那一把。
$request( 0, [ 'ys_ec_session' => GUEST ] );
$data = Checkout::select_store( PAYMENT );
$request( 42, [ 'ys_ec_session' => GUEST ] );
Checkout::check( '訪客選店後成為會員：送出前的檢查沒有錯誤', [] === Checkout::validate( $data, PAYMENT ), Checkout::validate( $data, PAYMENT ) );
$result = Checkout::order( $data, PAYMENT );
Checkout::check( '訪客選店後成為會員：訂單拿到選好的門市', true === $result['ok'] && '991122' === ( $result['store'] ?? '' ) && ! Checkout::held( $data ), $result );
Checkout::check( '訪客選店後成為會員：同一次選店不能再用第二次', [] !== Checkout::validate( $data, PAYMENT ) );

// 其他條件沒有放寬。
$request( 0, [ 'ys_ec_session' => GUEST ] );
$data = Checkout::select_store( PAYMENT );
$request( 42, [ 'ys_ec_session' => GUEST ] );
Checkout::check( '成為會員後改成貨到付款：照樣要重選', [ '付款方式改成貨到付款，請重新選擇門市。' ] === Checkout::validate( $data, 'ys_ec_cod' ), Checkout::validate( $data, 'ys_ec_cod' ) );
Checkout::check( '成為會員後門市代號不同：照樣擋下', [] !== Checkout::validate( array_merge( $data, [ 'cvs_store_id' => '991123' ] ), PAYMENT ) );

// 拿到憑證、證明不了是同一台訪客購物車。
$request( 42 );
$refused( '會員沒有那台訪客購物車的 cookie：擋下', $data );
$request( 42, [ 'ys_ec_session' => STRANGER ] );
$refused( '會員帶的是另一台訪客購物車的 cookie：擋下', $data );
$request( 42, [ 'ys_ec_session' => substr( GUEST, 1 ) ] );
$refused( 'cookie 格式不對：擋下', $data );
$request( 0, [ 'ys_ec_session' => STRANGER ] );
$refused( '別的訪客：擋下', $data );
$request( 0, [ 'ys_ec_session' => GUEST ] );
Checkout::check( '沒有登入的同一位訪客：照舊可以下單', true === Checkout::order( $data, PAYMENT )['ok'] );

// 同一把 cookie、不同的購物車。
$request( 0, [ 'ys_ec_session' => GUEST, 'ys_ec_session_landing_9' => GUEST ] );
$data = Checkout::select_store( PAYMENT, 'landing_9' );
$request( 42, [ 'ys_ec_session' => GUEST, 'ys_ec_session_landing_9' => GUEST ] );
Checkout::check( '另一台購物車選的門市：擋下', [ '取貨門市與目前的購物車不符，請重新選擇門市。' ] === Checkout::validate( array_merge( $data, [ 'cart_scope' => 'default' ] ), PAYMENT ) );
Checkout::check( '同一台非預設購物車：訪客成為會員照樣可以下單', true === Checkout::order( $data, PAYMENT )['ok'] );

// headless：身分來自 X-YS-Guest-Token。
$request( 0, [], GUEST );
$data = Checkout::select_store( PAYMENT );
$request( 42, [], STRANGER );
$refused( 'headless 帶別的訪客 token：擋下', $data );
$request( 42 );
$refused( 'headless 登入後沒有帶訪客 token：擋下', $data );
$request( 42, [], GUEST );
Checkout::check( 'headless 登入後仍帶同一個訪客 token：可以下單', true === Checkout::order( $data, PAYMENT )['ok'] );

// 會員選的門市綁會員，訪客與別的會員都不能用。
$request( 42, [ 'ys_ec_session' => GUEST ] );
$data = Checkout::select_store( PAYMENT );
$request( 0, [ 'ys_ec_session' => GUEST ] );
$refused( '會員選的門市，登出後：擋下', $data );
$request( 43, [ 'ys_ec_session' => GUEST ] );
$refused( '會員選的門市，同一個瀏覽器換另一位會員登入：擋下', $data );

// 只有結帳的選店可以沿用。
$request( 0, [ 'ys_ec_session' => GUEST ] );
$data = Checkout::select_store( PAYMENT );
$key  = 'ys_ec_ecpay_sel_' . $data['ecpay_store_token'];
set_transient( $key, array_merge( get_transient( $key ), [ 'context' => 'frontend_change' ] ) );
$request( 42, [ 'ys_ec_session' => GUEST ] );
$refused( '不是結帳的選店：擋下', $data );

Checkout::finish();
