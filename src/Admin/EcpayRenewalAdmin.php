<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Admin;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\Partials\YSAdminButtonPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminFormPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminLayoutPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminSectionPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminTextPartial;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\YSCartEcpay\Payment\EcpayRenewalAdminResolution;

/** Same-order administrator controls; payment decisions belong to the resolution service. */
final class EcpayRenewalAdmin {
	public static function register(): void {
		add_action( 'ys_ec_admin_order_detail_sidebar_before_timeline', [ __CLASS__, 'render' ], 10, 2 );
	}

	/** @return array{ok:bool,code:string,message:string} */
	public static function handle_action( int $order_id, array $input ): array {
		if ( ! current_user_can( 'manage_options' ) || get_current_user_id() <= 0 ) {
			return self::refused( 'permission_denied', '目前的帳號沒有管理這張訂單的權限，這次沒有查詢綠界。請改用有權限的管理員帳號登入。' );
		}
		$posted_id = $input['ys_ecpay_renewal_order_id'] ?? null;
		if ( $order_id <= 0 || ! is_string( $posted_id )
			|| ! hash_equals( (string) $order_id, $posted_id ) ) {
			return self::refused( 'order_mismatch', '訂單不符，請重新開啟這張訂單。' );
		}
		$nonce = $input['_ys_ecpay_renewal_nonce'] ?? null;
		if ( ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, self::nonce_action( $order_id ) ) ) {
			return self::refused( 'nonce_invalid', '操作驗證失敗，請重新開啟訂單再核對。' );
		}
		$action = $input['ys_ecpay_renewal_action'] ?? null;
		$view = $input['ys_ecpay_renewal_view'] ?? null;
		if ( 'query' !== $action
			|| ! is_string( $view ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $view ) ) {
			return self::refused( 'decision_invalid', '操作資料不完整，請重新開啟訂單核對。' );
		}
		return EcpayRenewalAdminResolution::query( $order_id, get_current_user_id(), $view );
	}

	public static function render( object $order, int $order_id ): void {
		if ( ! current_user_can( 'manage_options' ) || get_current_user_id() <= 0
			|| $order_id <= 0 || (int) ( $order->id ?? 0 ) !== $order_id
			|| ! self::partials_available() ) {
			return;
		}
		// 查詢失敗時要留在原位的紅字；續扣區塊還會畫出來就放在區塊最上方，不畫就留在原本提示框的位置。
		$failure = '';
		// Only this named form is consumed. Nonces from other Core order forms remain independent.
		if ( array_key_exists( 'ys_ecpay_renewal_action', $_POST ) ) {
			$result = self::handle_action( $order_id, wp_unslash( $_POST ) );
			if ( method_exists( YSAdminNoticePartial::class, 'feedback' ) && method_exists( YSAdminNoticePartial::class, 'line' ) ) {
				// 同一次 POST 回應的結果交給核心浮出通知；網址上沒有結果參數，不給 query_keys。
				YSAdminNoticePartial::feedback( [
					'tone' => true === ( $result['ok'] ?? false ) ? 'success' : 'danger',
					'text' => (string) $result['message'],
					'attrs' => [ 'data-ys-ecpay-renewal-result' => (string) $result['code'] ],
				] );
				$failure = true === ( $result['ok'] ?? false ) ? '' : (string) $result['message'];
			} else {
				YSAdminNoticePartial::render( [
					'tone' => true === ( $result['ok'] ?? false ) ? 'success' : 'warning',
					'text' => (string) $result['message'],
					'attrs' => [ 'data-ys-ecpay-renewal-result' => (string) $result['code'] ],
				] );
			}
			if ( true === ( $result['ok'] ?? false ) ) {
				YSAdminButtonPartial::render( [ 'label' => '重新開啟訂單頁核對最新狀態',
					'href' => admin_url( 'admin.php?page=ys-ec-orders&action=view&id=' . $order_id ), 'variant' => 'secondary' ] );
			}
			YSOrder::forget( $order_id );
			$fresh = YSOrder::find( $order_id );
			if ( ! is_object( $fresh ) || (int) ( $fresh->id ?? 0 ) !== $order_id ) { self::failure_line( $failure ); return; }
			$order = $fresh;
		}
		$view = EcpayRenewalAdminResolution::inspect( $order, get_current_user_id() );
		if ( true !== ( $view['eligible'] ?? false ) ) { self::failure_line( $failure ); return; }
		$token = $view['view_token'] ?? null;
		if ( ! is_string( $token ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $token ) ) { self::failure_line( $failure ); return; }
		$hidden = [
			'_ys_ecpay_renewal_nonce' => wp_create_nonce( self::nonce_action( $order_id ) ),
			'ys_ecpay_renewal_order_id' => (string) $order_id,
			'ys_ecpay_renewal_view' => $token,
		];
		YSAdminSectionPartial::open( [
			'title' => '綠界續扣結果確認', 'heading_level' => 3, 'icon_dashicon' => 'update',
			'class_extra' => 'ysca-admin-order-section',
			'attrs' => [ 'data-ys-ecpay-renewal-admin' => (string) $order_id ],
		] );
		YSAdminLayoutPartial::stack_open( [ 'gap' => 3 ] );
		self::failure_line( $failure );
		YSAdminTextPartial::render( [ 'tag' => 'p', 'tone' => 'muted',
			'text' => '本站已經記下要送出這次續扣，但還沒有記下付款結果。請先向綠界查詢：綠界回覆已付款才會補記，不會再次扣款。查不到付款結果時，請到綠界後台核對這筆扣款。' ] );
		YSAdminFormPartial::render( [
			'hidden' => $hidden + [ 'ys_ecpay_renewal_action' => 'query' ],
			'body' => static function (): void {
				YSAdminLayoutPartial::cluster_open();
				YSAdminButtonPartial::render( [ 'label' => '向綠界查詢結果', 'variant' => 'primary', 'type' => 'submit',
					'attrs' => [ 'data-ys-confirm' => '確定向綠界查詢這次續扣的結果？此操作不會再次扣款。' ] ] );
				YSAdminLayoutPartial::cluster_close();
			},
		] );
		YSAdminLayoutPartial::stack_close();
		YSAdminSectionPartial::close();
	}

	private static function nonce_action( int $order_id ): string { return 'ys_cart_ecpay_renewal_admin_' . $order_id; }
	private static function refused( string $code, string $message ): array { return [ 'ok' => false, 'code' => $code, 'message' => $message ]; }
	/** 查詢失敗的原位紅字；只有核心提供 line() 時才會拿到非空字串。 */
	private static function failure_line( string $text ): void {
		if ( '' !== $text ) {
			YSAdminNoticePartial::line( [ 'text' => $text, 'tone' => 'danger' ] );
		}
	}
	private static function partials_available(): bool {
		foreach ( [ YSAdminSectionPartial::class, YSAdminLayoutPartial::class, YSAdminTextPartial::class,
			YSAdminFormPartial::class, YSAdminButtonPartial::class, YSAdminNoticePartial::class ] as $class ) {
			if ( ! class_exists( $class ) ) { return false; }
		}
		return true;
	}
}
