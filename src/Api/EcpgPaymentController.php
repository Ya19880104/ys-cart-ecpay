<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Api;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Models\YSCreditCard;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Security\YSInboundPermission;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\YSCartEcpay\Ecpg\EcpgClient;
use YangSheep\YSCartEcpay\Ecpg\EcpgOrderContext;
use YangSheep\YSCartEcpay\Ecpg\EcpgSettlement;
use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt;
use YangSheep\YSCartEcpay\Support\EcpayAmount;
use YangSheep\YSCartEcpay\Support\InboundVerification;
use YangSheep\YSCartEcpay\Support\OrderPaymentDetail;
use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;
use YangSheep\YSCartEcpay\Support\Settings;

/**
 * 站內付 2.0 的六條路（v0.5.0）
 *
 *   GET  /ecpay/ecpg/pay           託管付款頁（本站網域；order+key 能力網址，與核心感謝頁同級）
 *   POST /ecpay/ecpg/token         付款頁取 Token：訂閱→GetTokenbyBindingCard、一般→GetTokenbyTrade
 *   POST /ecpay/ecpg/confirm       SDK 給的 PayToken／BindCardPayToken → CreatePayment／CreateBindCard
 *   POST /ecpay/ecpg/charge-saved  登入顧客以已綁定卡片付這張訂單（CreatePaymentWithCardID，免輸卡號）
 *   POST /ecpay/ecpg/return        綠界幕後通知 ReturnURL（JSON；必回 1|OK）
 *   POST /ecpay/ecpg/result        3D 驗證後瀏覽器導回 OrderResultURL（表單 ResultData）
 *
 * 🔴 結果可能同時從 confirm／result／return 三條路進來，順序不定。狀態變更全部集中在
 * {@see EcpgSettlement::apply()}（冪等）；這裡只負責解碼、找訂單、決定回應。
 *
 * 前四條（付款頁與建立付款，{@see register_checkout_routes()}）只在站內付方式開著時註冊；後兩條（綠界的回呼，
 * {@see register_callback_routes()}）只看付款憑證已設——方式關掉之後，之前用站內付下的單仍會收到 ReturnURL／OrderResultURL。
 *
 * 🔴 對綠界的回應規則：解不開／不是我們的＝400（不 ACK：那不是給我們的）；已處理（含重複、
 * 失敗方向的業務拒絕）＝1|OK；**我們自己寫不進 DB**＝500 不 ACK，讓綠界依其機制重送（每天最多 4 次）。
 * 綁卡的 BindCardID 只在這份 payload 裡，ACK 之後就沒有第二次機會。
 *
 * 🔴 回報已付款的通知（{@see EcpgSettlement::reports_paid()}）只有這一筆已入帳（paid）、證明同一筆已入帳
 * （already_paid）或已結束訂單的記號已落盤（paid_after_close）才回 1|OK；rejected、unapplied 與這裡不認得的狀態
 * 一律 500 不 ACK，讓綠界重送，CRITICAL 交人工核對。另外，查單核實、沒有套用到訂單的付款
 * （已歸檔、重複付款）記錄與訂單備註已落盤（recorded）也回 1|OK。
 */
final class EcpgPaymentController {
	public const REST_NAMESPACE = 'ys-ecommerce/v1';

	private const RETURN_CONTEXT = 'ecpay_ecpg_return';
	private const RETURN_RATE    = [ 300, 60 ];
	private const RESULT_CONTEXT = 'ecpay_ecpg_result';
	private const RESULT_RATE    = [ 600, 60 ];

	/** 付款頁與建立付款的四條路（pay、token、confirm、charge-saved）；呼叫端只在站內付方式開著時註冊。 */
	public static function register_checkout_routes(): void {
		$controller = new self();

		register_rest_route( self::REST_NAMESPACE, '/ecpay/ecpg/pay', [
			'methods'             => 'GET',
			'callback'            => [ $controller, 'pay_page' ],
			'permission_callback' => [ self::class, 'page_permission' ],
		] );
		register_rest_route( self::REST_NAMESPACE, '/ecpay/ecpg/token', [
			'methods'             => 'POST',
			'callback'            => [ $controller, 'token' ],
			'permission_callback' => [ self::class, 'browser_json_permission' ],
		] );
		register_rest_route( self::REST_NAMESPACE, '/ecpay/ecpg/confirm', [
			'methods'             => 'POST',
			'callback'            => [ $controller, 'confirm' ],
			'permission_callback' => [ self::class, 'browser_json_permission' ],
		] );
		register_rest_route( self::REST_NAMESPACE, '/ecpay/ecpg/charge-saved', [
			'methods'             => 'POST',
			'callback'            => [ $controller, 'charge_saved' ],
			'permission_callback' => [ self::class, 'browser_json_permission' ],
		] );
	}

	/** 綠界回呼的兩條路（ReturnURL、OrderResultURL）；呼叫端只看付款憑證已設，不看方式開關。 */
	public static function register_callback_routes(): void {
		$controller = new self();

		register_rest_route( self::REST_NAMESPACE, '/ecpay/ecpg/return', [
			'methods'             => 'POST',
			'callback'            => [ $controller, 'return_notify' ],
			'permission_callback' => [ self::class, 'return_permission' ],
		] );
		register_rest_route( self::REST_NAMESPACE, '/ecpay/ecpg/result', [
			'methods'             => 'POST',
			'callback'            => [ $controller, 'order_result' ],
			'permission_callback' => [ self::class, 'result_permission' ],
		] );
	}

	// ── 權限（核心 YSInboundPermission：body 上限、content-type、速率、IP allowlist）─────

	public static function page_permission( \WP_REST_Request $request ) {
		return self::inbound_permission( 'ecpay_ecpg_page', [
			'body_max_bytes'  => 4096,
			'rate_limit_mode' => 'all_requests',
			'rate_limit'      => [ 600, 60 ],
			'allowed_types'   => [],
			'verify_ip'       => false,
		], $request );
	}

	public static function browser_json_permission( \WP_REST_Request $request ) {
		return self::inbound_permission( 'ecpay_ecpg_browser', [
			'body_max_bytes'  => 16384,
			'rate_limit_mode' => 'all_requests',
			'rate_limit'      => [ 120, 60 ],
			'allowed_types'   => [ 'application/json' ],
			'verify_ip'       => false,
		], $request );
	}

	public static function return_permission( \WP_REST_Request $request ) {
		return InboundVerification::callback_permission( $request, self::RETURN_CONTEXT, [
			'body_max_bytes' => 65536,
			'rate_limit'     => self::RETURN_RATE,
			'allowed_types'  => [ 'application/json' ],
		] );
	}

	public static function result_permission( \WP_REST_Request $request ) {
		return InboundVerification::callback_permission( $request, self::RESULT_CONTEXT, [
			'body_max_bytes' => 65536,
			'rate_limit'     => self::RESULT_RATE,
			'allowed_types'  => [ 'application/x-www-form-urlencoded', 'multipart/form-data' ],
			'verify_ip'      => false,
		] );
	}

	private static function inbound_permission( string $context, array $opts, \WP_REST_Request $request ) {
		// v0.5.14：核心入站權限類別不存在時 fail closed（2.51.8 起就有，最低核心 2.67.11 一定有）。
		if ( ! class_exists( YSInboundPermission::class ) ) {
			return new \WP_Error( 'ys_ecpay_ecpg_inbound_unavailable', __( '綠界付款服務暫時無法受理這個請求。', 'ys-cart-ecpay' ), [ 'status' => 503 ] );
		}
		$callback = YSInboundPermission::build( $context, $opts );
		return $callback( $request );
	}

	// ── 託管付款頁 ─────────────────────────────────────────────────────────────

	public function pay_page( \WP_REST_Request $request ): void {
		$order = $this->resolve_order( $request, true );
		if ( ! $order ) {
			$this->render_notice( __( '找不到訂單', 'ys-cart-ecpay' ), __( '連結無效或已過期，請回到網站重新結帳。', 'ys-cart-ecpay' ), home_url( '/' ), __( '回到首頁', 'ys-cart-ecpay' ) );
		}
		$status = (string) ( $order->status ?? '' );
		if ( in_array( $status, [ 'processing', 'completed', 'shipped', 'delivered' ], true ) ) {
			wp_safe_redirect( EcpgOrderContext::thank_you_url( $order ) );
			exit;
		}
		if ( 'pending' !== $status ) {
			$repayable = method_exists( YSOrder::class, 'is_repayable' ) && YSOrder::is_repayable( $status );
			$this->render_notice(
				__( '這張訂單目前無法在此付款', 'ys-cart-ecpay' ),
				$repayable
					? __( '上一次付款沒有完成。請從「重新付款」開始新的付款流程。', 'ys-cart-ecpay' )
					: __( '這張訂單目前的狀態不能付款，這個頁面沒有送出付款。請到訂單頁查看訂單狀態。', 'ys-cart-ecpay' ),
				$repayable ? EcpgOrderContext::repay_url( $order ) : home_url( '/' ),
				$repayable ? __( '重新付款', 'ys-cart-ecpay' ) : __( '回到首頁', 'ys-cart-ecpay' )
			);
		}

		// 🔴 REST 對「有 cookie 但沒有 nonce」的請求一律視為訪客（WordPress 的 CSRF 防線）。
		// 付款頁是瀏覽器直接導航進來的，因此這裡要自己驗 logged_in cookie 才知道顧客是誰；
		// 之後頁面上的 JS 帶著綁定該使用者的 wp_rest nonce 呼叫 charge-saved，走的就是 WP 標準機制。
		$this->restore_cookie_user();
		$detail = OrderPaymentDetail::read( (int) $order->id );
		if ( null === $detail ) {
			$this->render_notice( __( '沒有讀到付款資料', 'ys-cart-ecpay' ), __( '這次沒有讀到這筆訂單的付款資料，也沒有送出付款。請按「回到結帳」重新開啟付款頁。', 'ys-cart-ecpay' ), EcpgOrderContext::repay_url( $order ), __( '回到結帳', 'ys-cart-ecpay' ) );
		}
		$attempt_param = $this->string_param( $request, 'attempt' );
		$fingerprint   = $this->string_param( $request, 'afp' );
		$gateway_id    = (string) ( $order->gateway_id ?? $order->payment_method ?? '' );
		if ( '' === $attempt_param && '' === $fingerprint ) {
			$migrated = EcpayPaymentAttempt::migrate_hosted_identity( (int) $order->id, $gateway_id );
			if ( is_array( $migrated ) ) {
				wp_safe_redirect( EcpgOrderContext::pay_page_url(
					$order,
					$migrated['merchant_trade_no'],
					$migrated['fingerprint']
				) );
				exit;
			}
		}
		if ( ! EcpayPaymentAttempt::browser_owner_matches(
			$detail,
			(int) $order->id,
			$gateway_id,
			$attempt_param,
			$fingerprint,
			$order
		) ) {
			$this->render_notice( __( '付款連結已失效', 'ys-cart-ecpay' ), __( '這個付款頁屬於先前的付款嘗試，未載入付款元件。請從重新付款取得新連結。', 'ys-cart-ecpay' ), EcpgOrderContext::repay_url( $order ), __( '重新付款', 'ys-cart-ecpay' ) );
		}
		$flow   = (string) ( $detail['ecpay_ecpg_flow'] ?? EcpgOrderContext::FLOW_PAY );
		$amount = EcpayAmount::from_wire( $detail['ecpay_charged_amount'] ?? null ) ?? 0;
		$saved  = $this->saved_cards_for( $order );
		$creds  = Settings::payment_credentials();

		$context = [
			'site_name'    => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'order_number' => (string) ( $order->order_number ?? $order->id ),
			'amount'       => $amount,
			'flow'         => $flow,
			'saved_cards'  => $saved,
			'test_mode'    => ! empty( $creds['test_mode'] ),
			'sdk_url'      => EcpgClient::sdk_url( ! empty( $creds['test_mode'] ) ),
			'script_url'   => YS_CART_ECPAY_URL . 'assets/js/ys-cart-ecpay-ecpg-pay.js?ver=' . rawurlencode( YS_CART_ECPAY_VERSION ),
			'config'       => [
				'order'       => (int) $order->id,
				'key'         => (string) $request->get_param( 'key' ),
				'attempt'     => $attempt_param,
				'afp'         => $fingerprint,
				'env'         => ! empty( $creds['test_mode'] ) ? 'Stage' : 'Prod',
				'flow'        => $flow,
				'tokenUrl'    => rest_url( self::REST_NAMESPACE . '/ecpay/ecpg/token' ),
				'confirmUrl'  => rest_url( self::REST_NAMESPACE . '/ecpay/ecpg/confirm' ),
				'savedUrl'    => rest_url( self::REST_NAMESPACE . '/ecpay/ecpg/charge-saved' ),
				'hasSaved'    => [] !== $saved,
				'nonce'       => function_exists( 'is_user_logged_in' ) && is_user_logged_in() && function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'wp_rest' ) : '',
				'i18n'        => [
					'loading'      => __( '正在載入綠界付款元件…', 'ys-cart-ecpay' ),
					'submitting'   => __( '處理中，請勿關閉視窗…', 'ys-cart-ecpay' ),
					'redirecting'  => __( '前往銀行 3D 驗證…', 'ys-cart-ecpay' ),
					'paid'         => __( '付款成功，正在前往訂單頁…', 'ys-cart-ecpay' ),
					'pending'      => __( '付款要求已經送出，但還沒有收到綠界的付款結果。請不要重複付款，請到訂單頁查看付款狀態。', 'ys-cart-ecpay' ),
					'sdk_failed'   => __( '綠界付款元件載入失敗，請重新整理再試。', 'ys-cart-ecpay' ),
					'token_failed' => __( '沒有取得付款代碼，這次沒有送出付款。請重新整理頁面，再付款一次。', 'ys-cart-ecpay' ),
					'network'      => __( '頁面沒有收到回覆。請重新整理頁面，查看這筆訂單的付款狀態，不要重複付款。', 'ys-cart-ecpay' ),
				],
			],
			'thank_you_url' => EcpgOrderContext::thank_you_url( $order ),
			'repay_url'     => EcpgOrderContext::repay_url( $order ),
		];

		$this->render_template( 'ecpg-pay', $context );
	}

	// ── 付款頁 API ─────────────────────────────────────────────────────────────

	public function token( \WP_REST_Request $request ): void {
		$order = $this->resolve_pending_order( $request );
		if ( ! $order ) {
			$this->respond_json( [ 'ok' => false, 'status' => 'invalid', 'message' => __( '這個付款頁不能再付款：找不到這張訂單、訂單目前的狀態不能付款，或付款頁已經換過。這次沒有送出付款，請到訂單頁查看訂單狀態。', 'ys-cart-ecpay' ) ], 404 );
		}
		$detail = OrderPaymentDetail::read( (int) $order->id );
		$mtn    = $this->string_param( $request, 'attempt' );
		$afp    = $this->string_param( $request, 'afp' );
		if ( null === $detail ) {
			$this->respond_json( [ 'ok' => false, 'status' => 'invalid', 'message' => __( '這次沒有讀到這筆訂單的付款資料，也沒有送出付款。請重新整理頁面，再付款一次。', 'ys-cart-ecpay' ) ], 409 );
		}
		$amount = EcpayAmount::from_wire( $detail['ecpay_charged_amount'] ?? null ) ?? 0;
		$flow   = (string) ( $detail['ecpay_ecpg_flow'] ?? EcpgOrderContext::FLOW_PAY );
		if ( '' === $mtn || $amount <= 0 ) {
			$this->respond_json( [ 'ok' => false, 'status' => 'invalid', 'message' => __( '付款資料不完整，請回到結帳頁重新開始。', 'ys-cart-ecpay' ) ], 409 );
		}

		$member_id = (string) ( $detail['ecpay_ecpg_member_id'] ?? EcpgOrderContext::member_id( (int) ( $order->customer_id ?? 0 ) ) );
		$consumer  = EcpgOrderContext::consumer_info( $order, EcpgOrderContext::FLOW_BIND === $flow ? $member_id : '' );
		if ( ! EcpgOrderContext::has_contact( $consumer ) ) {
			$this->respond_json( [ 'ok' => false, 'status' => 'invalid', 'message' => __( '這張訂單沒有可以使用的 Email 或手機，付款沒有送出，也沒有扣款。請改用其他付款方式。', 'ys-cart-ecpay' ) ], 409 );
		}

		$client = new EcpgClient();
		$pre_send = fn (): bool => $this->browser_owner_is_current( $order, $mtn, $afp );
		if ( EcpgOrderContext::FLOW_BIND === $flow && '' !== $member_id ) {
			$result = $client->get_token_by_binding_card( [
				'ConsumerInfo'   => $consumer,
				'OrderInfo'      => EcpgOrderContext::order_info( $order, $mtn, $amount, EcpgOrderContext::return_url() ),
				'OrderResultURL' => EcpgOrderContext::order_result_url(),
				'CustomField'    => '',
			], $pre_send );
		} else {
			$flow   = EcpgOrderContext::FLOW_PAY;
			$result = $client->get_token_by_trade( [
				'RememberCard'      => 0,
				'PaymentUIType'     => 2,
				'ChoosePaymentList' => '1',
				'OrderInfo'         => EcpgOrderContext::order_info( $order, $mtn, $amount, EcpgOrderContext::return_url() ),
				'CardInfo'          => [ 'OrderResultURL' => EcpgOrderContext::order_result_url() ],
				'ConsumerInfo'      => $consumer,
			], $pre_send );
		}
		if ( ! $this->browser_owner_is_current( $order, $mtn, $afp ) ) {
			$this->respond_json( [ 'ok' => false, 'status' => 'stale', 'message' => __( '這個付款頁已經換過，或訂單狀態有變更，這次沒有送出付款。請到訂單頁查看付款狀態。', 'ys-cart-ecpay' ) ], 409 );
		}

		$token = is_array( $result['data'] ?? null ) ? trim( (string) ( $result['data']['Token'] ?? '' ) ) : '';
		if ( EcpgClient::OUTCOME_SUCCESS !== $result['outcome'] || '' === $token ) {
			YSLogger::warning( 'ecpay', 'ECPG 取得 Token 失敗', [
				'order_id' => (int) $order->id,
				'flow'     => $flow,
				'outcome'  => $result['outcome'],
				'rtn_code' => $result['rtn_code'],
				'message'  => $result['message'],
			] );
			$this->respond_json( [ 'ok' => false, 'status' => 'token_failed', 'message' => $this->public_message( $result ) ], 502 );
		}

		$this->respond_json( [
			'ok'     => true,
			'flow'   => $flow,
			'token'  => $token,
			'expire' => (string) ( $result['data']['TokenExpireDate'] ?? '' ),
		] );
	}

	public function confirm( \WP_REST_Request $request ): void {
		$order = $this->resolve_pending_order( $request );
		if ( ! $order ) {
			$this->respond_json( [ 'ok' => false, 'status' => 'invalid', 'message' => __( '這個付款頁不能再付款：找不到這張訂單、訂單目前的狀態不能付款，或付款頁已經換過。這次沒有送出付款，請到訂單頁查看訂單狀態。', 'ys-cart-ecpay' ) ], 404 );
		}
		$detail = OrderPaymentDetail::read( (int) $order->id );
		$mtn    = $this->string_param( $request, 'attempt' );
		$afp    = $this->string_param( $request, 'afp' );
		if ( null === $detail ) {
			$this->respond_json( [ 'ok' => false, 'status' => 'invalid', 'message' => __( '這次沒有讀到這筆訂單的付款資料，也沒有送出付款。請重新整理頁面，再付款一次。', 'ys-cart-ecpay' ) ], 409 );
		}
		$flow   = (string) ( $detail['ecpay_ecpg_flow'] ?? EcpgOrderContext::FLOW_PAY );
		$member = (string) ( $detail['ecpay_ecpg_member_id'] ?? '' );

		$pay_token  = $this->string_param( $request, 'pay_token' );
		$bind_token = $this->string_param( $request, 'bind_card_pay_token' );
		$client     = new EcpgClient();
		$kind       = '';
		if ( EcpgOrderContext::FLOW_BIND === $flow && '' !== $bind_token && '' !== $member ) {
			$kind = 'bind';
		} elseif ( '' !== $pay_token ) {
			$kind = 'pay';
		} else {
			$this->respond_json( [ 'ok' => false, 'status' => 'invalid', 'message' => __( '沒有收到綠界的付款代碼，付款沒有送出。請重新整理頁面，再付款一次。', 'ys-cart-ecpay' ) ], 400 );
		}
		$gateway_id = (string) ( $order->gateway_id ?? $order->payment_method ?? '' );
		$claim_nonce = EcpayPaymentAttempt::claim_browser_authorization(
			(int) $order->id,
			$gateway_id,
			$mtn,
			$afp,
			'confirm'
		);
		if ( '' === $claim_nonce ) {
			$this->respond_json( [ 'ok' => false, 'status' => 'stale', 'message' => __( '這個付款頁不能再送出付款：這次付款已經在處理、付款頁已經換過，或沒有收到付款資料寫入完成的回覆。請不要重複付款，請到訂單頁查看付款狀態。', 'ys-cart-ecpay' ) ], 409 );
		}
		$pre_send = static fn (): bool => EcpayPaymentAttempt::authorize_browser_send(
			(int) $order->id,
			$gateway_id,
			$mtn,
			$afp,
			$claim_nonce
		);
		$result = 'bind' === $kind
			? $client->create_bind_card( $bind_token, $member, $pre_send )
			: $client->create_payment( $pay_token, $mtn, $pre_send );
		if ( empty( $result['sent'] ) && EcpgClient::OUTCOME_REJECTED === ( $result['outcome'] ?? '' ) ) {
			EcpayPaymentAttempt::release_browser_authorization( (int) $order->id, $gateway_id, $mtn, $afp, $claim_nonce );
		}

		$this->respond_json( ...$this->authorization_response( $order, $result, 'ecpg_confirm', $mtn, $afp, $claim_nonce ) );
	}

	public function charge_saved( \WP_REST_Request $request ): void {
		$order = $this->resolve_pending_order( $request );
		if ( ! $order ) {
			$this->respond_json( [ 'ok' => false, 'status' => 'invalid', 'message' => __( '這個付款頁不能再付款：找不到這張訂單、訂單目前的狀態不能付款，或付款頁已經換過。這次沒有送出付款，請到訂單頁查看訂單狀態。', 'ys-cart-ecpay' ) ], 404 );
		}
		// 已綁定卡片只有卡片擁有者本人（登入狀態）可以用——能力網址不足以授權扣一張存好的卡。
		$user_id     = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$customer_id = (int) ( $order->customer_id ?? 0 );
		if ( $user_id <= 0 || $user_id !== (int) ( $order->user_id ?? 0 ) || $customer_id <= 0 ) {
			$this->respond_json( [ 'ok' => false, 'status' => 'forbidden', 'message' => __( '請先登入訂單所屬帳號，才能使用已綁定的卡片。', 'ys-cart-ecpay' ) ], 403 );
		}
		$card_id   = (int) $request->get_param( 'card_id' );
		$authority = $card_id > 0 && class_exists( YSCreditCard::class )
			? YSCreditCard::get_token_charge_authority_for_owner( $card_id, $customer_id, $user_id, EcpgOrderContext::GATEWAY_ID )
			: null;
		if ( ! is_array( $authority ) || '' === (string) ( $authority['raw_token'] ?? '' ) ) {
			$this->respond_json( [ 'ok' => false, 'status' => 'invalid', 'message' => __( '找不到這張已綁定的卡片，這次沒有送出付款。請改用其他卡片。', 'ys-cart-ecpay' ) ], 404 );
		}

		$detail = OrderPaymentDetail::read( (int) $order->id );
		$mtn    = $this->string_param( $request, 'attempt' );
		$afp    = $this->string_param( $request, 'afp' );
		if ( null === $detail ) {
			$this->respond_json( [ 'ok' => false, 'status' => 'invalid', 'message' => __( '這次沒有讀到這筆訂單的付款資料，也沒有送出付款。請重新整理頁面，再付款一次。', 'ys-cart-ecpay' ) ], 409 );
		}
		$amount = EcpayAmount::from_wire( $detail['ecpay_charged_amount'] ?? null ) ?? 0;
		if ( '' === $mtn || $amount <= 0 ) {
			$this->respond_json( [ 'ok' => false, 'status' => 'invalid', 'message' => __( '付款資料不完整，請回到結帳頁重新開始。', 'ys-cart-ecpay' ) ], 409 );
		}
		$gateway_id = (string) ( $order->gateway_id ?? $order->payment_method ?? '' );
		$claim_nonce = EcpayPaymentAttempt::claim_browser_authorization(
			(int) $order->id,
			$gateway_id,
			$mtn,
			$afp,
			'saved'
		);
		if ( '' === $claim_nonce ) {
			$this->respond_json( [ 'ok' => false, 'status' => 'stale', 'message' => __( '這個付款頁不能再送出付款：這次付款已經在處理、付款頁已經換過，或沒有收到付款資料寫入完成的回覆。請不要重複付款，請到訂單頁查看付款狀態。', 'ys-cart-ecpay' ) ], 409 );
		}
		$member_id = EcpgOrderContext::member_id( $customer_id );
		$result    = ( new EcpgClient() )->create_payment_with_card_id( [
			'BindCardID'   => (string) $authority['raw_token'],
			'OrderInfo'    => EcpgOrderContext::order_info( $order, $mtn, $amount, EcpgOrderContext::return_url() ),
			'ConsumerInfo' => EcpgOrderContext::consumer_info( $order, $member_id ),
			'Need3D'       => 0,
			'CustomField'  => '',
		], static fn (): bool => EcpayPaymentAttempt::authorize_browser_send(
			(int) $order->id,
			$gateway_id,
			$mtn,
			$afp,
			$claim_nonce
		) );
		if ( empty( $result['sent'] ) && EcpgClient::OUTCOME_REJECTED === ( $result['outcome'] ?? '' ) ) {
			EcpayPaymentAttempt::release_browser_authorization( (int) $order->id, $gateway_id, $mtn, $afp, $claim_nonce );
		}

		$this->respond_json( ...$this->authorization_response( $order, $result, 'ecpg_charge_saved', $mtn, $afp, $claim_nonce ) );
	}

	// ── 綠界回呼 ───────────────────────────────────────────────────────────────

	public function return_notify( \WP_REST_Request $request ): void {
		$body        = $request->get_json_params();
		if ( ! is_array( $body ) || [] === $body ) {
			$body = json_decode( (string) $request->get_body(), true );
		}
		$verification_failed = false;
		$verified = $this->decode_callback_payload( $body, self::RETURN_CONTEXT, $verification_failed );
		$rate_error = $verification_failed ? InboundVerification::invalid( $request, self::RETURN_CONTEXT, self::RETURN_RATE ) : null;
		if ( null !== $rate_error ) {
			$this->respond_text( '0|Too Many Requests', InboundVerification::error_status( $rate_error ) );
		}
		if ( null === $verified ) {
			$this->respond_text( '0|Invalid Payload', 400 );
		}
		$data = $verified['data'];
		$order_info = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$order      = EcpgSettlement::find_order_by_merchant_trade_no( (string) ( $order_info['MerchantTradeNo'] ?? '' ) );
		if ( ! $order ) {
			$this->respond_text( '0|Order Not Found', 404 );
		}

		$outcome = EcpgSettlement::apply( $order, $data, 'ecpg_return', $verified['identity'] );
		if ( EcpgSettlement::STATUS_PERSIST_FAILED === $outcome['status']
			|| EcpgSettlement::VAULT_FAILED === $outcome['vault'] ) {
			// 我們自己寫不進去：不 ACK，讓綠界重送。綁卡的 BindCardID 只在這份 payload 裡。
			$this->respond_text( '0|Persist Failed', 500 );
		}
		if ( EcpgSettlement::STATUS_UNVERIFIED === $outcome['status'] ) {
			// v0.5.14：向綠界查單還沒確認這份通知，不改狀態也不 ACK；綠界重送或收尾排程再處理。
			$this->respond_text( '0|Verification Pending', 500 );
		}
		if ( ! self::return_may_ack( $data, (string) $outcome['status'] ) ) {
			// 綠界回報的付款沒有記到這一筆（或結果這裡不認得）：不 ACK，讓綠界重送，交人工核對。
			YSLogger::warning( 'ecpay', 'ECPG ReturnURL 的付款結果沒有記到這張訂單，不 ACK，等待綠界重送', [
				'order_id' => (int) $order->id,
				'status'   => (string) $outcome['status'],
				'message'  => $outcome['message'],
			] );
			$this->respond_text( '0|Payment Not Applied', 500 );
		}
		if ( EcpgSettlement::STATUS_REJECTED === $outcome['status'] ) {
			YSLogger::warning( 'ecpay', 'ECPG ReturnURL 被拒絕（已 ACK，不變更訂單）', [
				'order_id' => (int) $order->id,
				'message'  => $outcome['message'],
			] );
		}
		$this->respond_text( '1|OK' );
	}

	/**
	 * ReturnURL 可以 ACK 的結果。回報已付款的通知只認 paid、already_paid、paid_after_close、recorded（記錄與訂單備註
	 * 已落盤）；其他通知另外認 failed、pending、rejected。unapplied 與這裡不認得的狀態一律不 ACK。
	 */
	private static function return_may_ack( array $data, string $status ): bool {
		$paid = [ EcpgSettlement::STATUS_PAID, EcpgSettlement::STATUS_ALREADY_PAID, EcpgSettlement::STATUS_PAID_AFTER_CLOSE, EcpgSettlement::STATUS_RECORDED ];
		if ( EcpgSettlement::reports_paid( $data ) ) {
			return in_array( $status, $paid, true );
		}

		return in_array(
			$status,
			array_merge( $paid, [ EcpgSettlement::STATUS_FAILED, EcpgSettlement::STATUS_PENDING, EcpgSettlement::STATUS_REJECTED ] ),
			true
		);
	}

	public function order_result( \WP_REST_Request $request ): void {
		$raw = $request->get_param( 'ResultData' );
		$verification_failed = false;
		$verified = is_string( $raw ) && '' !== $raw
			? $this->decode_callback_payload( wp_unslash( $raw ), self::RESULT_CONTEXT, $verification_failed )
			: null;
		$rate_error = $verification_failed ? InboundVerification::invalid( $request, self::RESULT_CONTEXT, self::RESULT_RATE ) : null;
		if ( null === $verified || null !== $rate_error ) {
			// 結果頁一律回顧客看得懂的頁面，驗不過時至少留一筆紀錄。
			YSLogger::warning( 'ecpay', 'ECPG OrderResultURL 無法驗證', [
				'verification_failed' => $verification_failed,
				'rate_limited'        => null !== $rate_error,
			] );
			$status = null === $rate_error ? 200 : InboundVerification::error_status( $rate_error );
			$this->render_notice( __( '沒有讀到付款結果', 'ys-cart-ecpay' ), __( '這個頁面沒有讀到綠界的付款結果。請不要重複付款，請到訂單頁查看這筆訂單的付款狀態。', 'ys-cart-ecpay' ), home_url( '/' ), __( '回到首頁', 'ys-cart-ecpay' ), $status );
		}
		$data = $verified['data'];
		$order_info = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$order      = EcpgSettlement::find_order_by_merchant_trade_no( (string) ( $order_info['MerchantTradeNo'] ?? '' ) );
		if ( ! $order ) {
			$this->render_notice( __( '找不到對應的訂單', 'ys-cart-ecpay' ), __( '綠界送回了付款結果，但本站找不到對應的訂單，這筆款項要由本店核對。請不要重複付款，並聯絡本店，提供訂單編號或綠界交易編號。', 'ys-cart-ecpay' ), home_url( '/' ), __( '回到首頁', 'ys-cart-ecpay' ) );
		}

		$outcome = EcpgSettlement::apply( $order, $data, 'ecpg_result', $verified['identity'] );
		if ( EcpgSettlement::STATUS_PAID_AFTER_CLOSE === $outcome['status'] && true === ( $outcome['original_replay'] ?? false ) ) {
			// 核心刻意不通知的原付款重送＝這筆付款先前已完成、記在訂單上，顧客不用再付也不用等；
			// 訂單後來的狀態（已退款、已取消…）請顧客到訂單頁看。其他已結束訂單收到的付款照舊落到下面的「確認中」。
			$this->render_notice(
				__( '付款已完成', 'ys-cart-ecpay' ),
				__( '這筆付款先前已完成，並已記錄在您的訂單上，不需要再付款。訂單目前的狀態請到訂單頁查看。', 'ys-cart-ecpay' ),
				EcpgOrderContext::thank_you_url( $order ),
				__( '查看訂單', 'ys-cart-ecpay' )
			);
			// render_notice exits.
		}
		switch ( $outcome['status'] ) {
			case EcpgSettlement::STATUS_PAID:
			case EcpgSettlement::STATUS_ALREADY_PAID:
				wp_safe_redirect( EcpgOrderContext::thank_you_url( $order ) );
				exit;
			case EcpgSettlement::STATUS_FAILED:
				$this->render_notice(
					__( '付款未完成', 'ys-cart-ecpay' ),
					self::provider_failure_message( $data['RtnMsg'] ?? '', $data['RtnCode'] ?? '' ),
					EcpgOrderContext::repay_url( $order ),
					__( '重新付款', 'ys-cart-ecpay' )
				);
				// render_notice exits.
			default:
				// pending／rejected／persist_failed／unverified／unapplied／recorded：不下定論，顧客到訂單頁等綠界幕後通知
				// （recorded 是沒有套用到這張訂單的付款，訂單狀態沒變）。
				$this->render_notice(
					__( '付款結果確認中', 'ys-cart-ecpay' ),
					__( '已經收到綠界送回的資料，這次沒有更新訂單的付款狀態。請不要重複付款，請到訂單頁查看付款狀態。', 'ys-cart-ecpay' ),
					EcpgOrderContext::thank_you_url( $order ),
					__( '查看訂單', 'ys-cart-ecpay' )
				);
		}
	}

	// ── 共用 ───────────────────────────────────────────────────────────────────

	/**
	 * 把 CreatePayment／CreateBindCard／CreatePaymentWithCardID 的結果翻成付款頁 JS 看得懂的回應。
	 *
	 * @return array{0:array<string,mixed>,1:int}
	 */
	private function authorization_response(
		object $order,
		array $result,
		string $source,
		string $merchant_trade_no,
		string $fingerprint,
		string $claim_nonce
	): array {
		if ( EcpgClient::OUTCOME_REJECTED === $result['outcome'] ) {
			return [ [ 'ok' => false, 'status' => 'rejected', 'message' => $this->public_message( $result ) ], 409 ];
		}
		$data = is_array( $result['data'] ?? null ) ? $result['data'] : [];
		$verified_identity = $this->result_identity( $result );
		if ( ! $this->browser_owner_is_current( $order, $merchant_trade_no, $fingerprint, $verified_identity ) ) {
			YSLogger::warning( 'ecpay', 'ECPG provider 回應抵達時付款嘗試已變更；未交付舊 3D／重付入口', [
				'order_id' => (int) $order->id,
				'source'   => $source,
			] );
			return [ [
				'ok'       => false,
				'status'   => 'pending',
				'message'  => __( '付款要求已經送出。請不要重複付款，請到訂單頁查看付款狀態。', 'ys-cart-ecpay' ),
				'redirect' => EcpgOrderContext::thank_you_url( $order ),
			], 202 ];
		}
		// 3D 優先：綠界要求 3D 驗證時 RtnCode 可能不是 1（綠界官方 ECPay-API-Skill 文件
		// guides/02-payment-ecpg.md:870-871、15-troubleshooting.md:455「通常為 0」），所以只要解得開的
		// Data 帶非空 ThreeDURL，就不論 RtnCode 先走 3D 交付，不先判失敗或結果不明。ThreeDURL 不合格或
		// 交付檢查不過時回 pending，也不會落到下面的 mark_failure。
		$three_d = [] !== $data ? EcpgClient::three_d_url( $data ) : '';
		if ( '' !== $three_d ) {
			return $this->three_d_response( $order, $data, $source, $merchant_trade_no, $fingerprint, $claim_nonce, $verified_identity, $three_d );
		}
		if ( EcpgClient::OUTCOME_INDETERMINATE === $result['outcome'] ) {
			YSLogger::warning( 'ecpay', 'ECPG 授權結果不明，等待綠界幕後通知', [ 'order_id' => (int) $order->id, 'source' => $source, 'message' => $result['message'] ] );
			return [ [ 'ok' => false, 'status' => 'pending', 'message' => __( '付款要求已經送出，但還沒有收到綠界的付款結果。請不要重複付款，請到訂單頁查看付款狀態。', 'ys-cart-ecpay' ), 'redirect' => EcpgOrderContext::thank_you_url( $order ) ], 202 ];
		}
		if ( EcpgClient::OUTCOME_PROVIDER_FAILED === $result['outcome'] ) {
			$failure = null;
			$failure_message = '' !== trim( (string) ( $result['rtn_msg'] ?? '' ) )
				? (string) $result['rtn_msg']
				: (string) ( $result['message'] ?? '' );
			if ( [] !== $data && isset( $data['OrderInfo'] ) ) {
				$failure = EcpgSettlement::mark_failure( $order, $data, $source, null, $verified_identity );
			} elseif ( ! empty( $result['sent'] ) ) {
				$failure = EcpgSettlement::mark_hosted_failure(
					$order,
					$merchant_trade_no,
					$source,
					is_int( $result['rtn_code'] ?? null ) ? $result['rtn_code'] : null,
					$failure_message,
					$verified_identity
				);
			}
			if ( ! is_array( $failure ) || EcpgSettlement::STATUS_FAILED !== ( $failure['status'] ?? '' ) ) {
				return [ [ 'ok' => false, 'status' => 'pending', 'message' => __( '付款要求已經送到綠界，但本站還沒有收到付款完成的通知。請不要重複付款，請到訂單頁重新整理，查看付款狀態。', 'ys-cart-ecpay' ), 'redirect' => EcpgOrderContext::thank_you_url( $order ) ], 202 ];
			}
			return [ [ 'ok' => false, 'status' => 'failed', 'message' => $this->public_message( $result ), 'repay' => EcpgOrderContext::repay_url( $order ) ], 402 ];
		}

		// success 且不需 3D。
		$outcome = EcpgSettlement::apply( $order, $data, $source, $verified_identity );
		switch ( $outcome['status'] ) {
			case EcpgSettlement::STATUS_PAID:
			case EcpgSettlement::STATUS_ALREADY_PAID:
				return [ [ 'ok' => true, 'status' => 'paid', 'redirect' => EcpgOrderContext::thank_you_url( $order ) ], 200 ];
			case EcpgSettlement::STATUS_FAILED:
				return [ [ 'ok' => false, 'status' => 'failed', 'message' => self::provider_failure_message( $data['RtnMsg'] ?? '', $data['RtnCode'] ?? '' ), 'repay' => EcpgOrderContext::repay_url( $order ) ], 402 ];
			default:
				return [ [ 'ok' => false, 'status' => 'pending', 'message' => __( '付款要求已經送到綠界，但本站還沒有收到付款完成的通知。請不要重複付款，請到訂單頁重新整理，查看付款狀態。', 'ys-cart-ecpay' ), 'redirect' => EcpgOrderContext::thank_you_url( $order ) ], 202 ];
		}
	}

	/**
	 * 綠界要求 3D 驗證的回應（不論 RtnCode）：先驗網址，再過付款嘗試的原子交付檢查，兩關都過才把
	 * 網址交給瀏覽器。任何一關不過都不交付、不寫入、不改訂單狀態，回 pending 讓顧客到訂單頁等
	 * 綠界幕後通知；log 只記訂單 ID、來源與固定代碼（網址不合格時另記主機名，不記路徑與查詢字串；
	 * 金額沒過時另記金額欄位的鍵名、型別與值，見 three_d_amount_fields()）。
	 *
	 * @param array<string,mixed>                              $data              解密後的 Data
	 * @param array{merchant_id:string,environment:string}|null $verified_identity 這份回應所用的憑證
	 * @return array{0:array<string,mixed>,1:int}
	 */
	private function three_d_response(
		object $order,
		array $data,
		string $source,
		string $merchant_trade_no,
		string $fingerprint,
		string $claim_nonce,
		?array $verified_identity,
		string $three_d
	): array {
		$pending = [ [
			'ok'       => false,
			'status'   => 'pending',
			'message'  => __( '綠界要求 3D 驗證，但驗證頁沒有開啟。請不要重複付款，請到訂單頁查看付款狀態。', 'ys-cart-ecpay' ),
			'redirect' => EcpgOrderContext::thank_you_url( $order ),
		], 202 ];
		$credential_merchant_id = is_array( $verified_identity ) ? (string) $verified_identity['merchant_id'] : '';
		$environment            = is_array( $verified_identity ) ? (string) $verified_identity['environment'] : '';

		// 網址只驗 https 與綠界網域；stage／正式由下面交付檢查的商店代號與環境固定。
		$url_rejection = EcpgClient::three_d_url_rejection( $three_d );
		if ( '' !== $url_rejection ) {
			$context = [
				'order_id' => (int) $order->id,
				'source'   => $source,
				'reason'   => $url_rejection,
			];
			if ( EcpgClient::THREE_D_URL_HOST_NOT_ALLOWED === $url_rejection ) {
				$context['host'] = EcpgClient::three_d_url_host( $three_d );
			}
			YSLogger::warning( 'ecpay', 'ECPG 3D 驗證網址不合格，未交付', $context );
			return $pending;
		}

		$order_info      = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$card_info       = is_array( $data['CardInfo'] ?? null ) ? $data['CardInfo'] : [];
		$reported_amount = self::three_d_reported_amount( $order_info, $card_info, $three_d );
		$handoff_reason  = '';
		$handoff = EcpayPaymentAttempt::claim_browser_result_handoff(
			(int) $order->id,
			(string) ( $order->gateway_id ?? $order->payment_method ?? '' ),
			$merchant_trade_no,
			$fingerprint,
			$claim_nonce,
			$credential_merchant_id,
			$environment,
			(string) ( $data['MerchantID'] ?? '' ),
			(string) ( $order_info['MerchantTradeNo'] ?? '' ),
			$reported_amount,
			$handoff_reason
		);
		if ( ! $handoff ) {
			$context = [
				'order_id' => (int) $order->id,
				'source'   => $source,
				'reason'   => '' !== (string) $handoff_reason ? (string) $handoff_reason : 'unknown',
			];
			// 金額沒過時另記收到的金額欄位形狀，下次看 log 就知道綠界實際回了什麼。
			if ( in_array( $context['reason'], [ 'amount_invalid', 'amount_mismatch' ], true ) ) {
				$context['amount_fields'] = self::three_d_amount_fields( $order_info, $card_info );
			}
			YSLogger::warning( 'ecpay', 'ECPG 3D 回應未通過目前付款嘗試的原子交付檢查', $context );
			return $pending;
		}
		return [ [ 'ok' => true, 'status' => 'redirect', 'url' => $three_d ], 200 ];
	}

	/**
	 * 3D 回應回報的金額，交給 `EcpayPaymentAttempt::claim_browser_result_handoff()` 的 `$reported_amount`。
	 *
	 * 官方規格（綠界 9053「建立交易」，綠界官方 ECPay-API-Skill 文件 guides/02-payment-ecpg.md）：
	 * `OrderInfo.TradeAmt` 型別是 Int（:739；:782 `TradeAmt: number`、:794 `CardInfo.Amount: number`；
	 * :825、:837 範例都是整數 100），JSON 數字解密後是 PHP int。「需 3D 驗證」的回應（情境 B，:853-868）
	 * OrderInfo 只有 MerchantTradeNo，沒有金額。
	 *
	 * 依 TradeAmt → CardInfo.Amount 的順序，取第一個存在而且不是 null 的值（與 EcpgSettlement、閘道相同）：
	 *   - 都不存在或都是 null：回 null（綠界沒回報金額），交付檢查改用付款嘗試記錄的 `ecpay_charged_amount`。
	 *   - 其餘一律交給 `EcpayAmount::from_wire()`：int 且大於 0、
	 *     或沒有前導 0 的正整數字串，回整數值；from_wire() 不收的寫法回 0，交付檢查以 amount_invalid 拒絕：
	 *     負數、浮點數（含 JSON 數字 90.00）、帶小數點的字串（例如 "90.00"、"90.5"）、帶前導 0 的字串
	 *     （例如 "0100"，以前接受，現在拒絕）、空字串、非數字、布林、陣列。官方型別是 Int，這些都不是官方形狀。
	 *
	 * 例外：`$three_d_url` 非空而且通過
	 * `EcpgClient::three_d_url_rejection()` 時，值是 int 0 或只含 0 的字串（例如 "0"、"000"）的欄位視同沒回報，
	 * 跳過這個欄位往下取；都跳過就回 null。要求 3D 的回應尚未授權，金額本來就不是結果；最後入帳照舊由
	 * ReturnURL／OrderResultURL 查單核金額。浮點 0.0、"0.00" 這類不是官方形狀的寫法不算 0，照舊回 0。
	 * `$three_d_url` 是空字串或不合格時，0 照舊回 0（amount_invalid）。目前唯一的呼叫端 three_d_response()
	 * 已先擋掉不合格的網址，這裡再驗一次，讓「0 視同沒回報」不必依賴呼叫端的順序。
	 *
	 * @param array<string,mixed> $order_info
	 * @param array<string,mixed> $card_info
	 * @param string              $three_d_url 這份回應的 ThreeDURL；不是 3D 回應時給空字串
	 */
	private static function three_d_reported_amount( array $order_info, array $card_info, string $three_d_url ): ?int {
		$zero_is_absent = '' === EcpgClient::three_d_url_rejection( $three_d_url );
		foreach ( [ $order_info['TradeAmt'] ?? null, $card_info['Amount'] ?? null ] as $value ) {
			if ( null === $value ) {
				continue;
			}
			$is_zero = 0 === $value || ( is_string( $value ) && 1 === preg_match( '/^0+$/D', $value ) );
			if ( $is_zero && $zero_is_absent ) {
				continue;
			}
			return EcpayAmount::from_wire( $value ) ?? 0;
		}
		return null;
	}

	/**
	 * amount_invalid／amount_mismatch 時寫進 warning 的金額欄位形狀：`OrderInfo.TradeAmt` 與
	 * `CardInfo.Amount` 中存在的鍵各一筆，記鍵名、PHP 型別（get_debug_type）與值。字串只在是 32 字元以內的
	 * 數字樣式（數字、空白、正負號、小數點、逗號）時記原值，否則只記長度；陣列只記元素數；不是有限值的浮點數
	 * 不記值。只看這兩個鍵，不含卡號、token、金鑰或個資。
	 *
	 * 每筆的鍵名欄叫 `field`，不叫 `key`：核心 `YSLogger::redact_sensitive_args()` 會把鍵名含 `key` 的字串值
	 * 遮成 `***REDACTED***`（核心 src/Utils/YSLogger.php:213、:223）。`field`、`type`、`value`、`length`、`count`
	 * 都不在核心的遮罩字串、姓名鍵與卡號鍵清單裡。
	 *
	 * @param array<string,mixed> $order_info
	 * @param array<string,mixed> $card_info
	 * @return list<array<string,mixed>>
	 */
	private static function three_d_amount_fields( array $order_info, array $card_info ): array {
		$fields = [];
		foreach ( [
			'OrderInfo.TradeAmt' => [ $order_info, 'TradeAmt' ],
			'CardInfo.Amount'    => [ $card_info, 'Amount' ],
		] as $label => [ $source, $key ] ) {
			if ( ! array_key_exists( $key, $source ) ) {
				continue;
			}
			$value = $source[ $key ];
			$shape = [ 'field' => $label, 'type' => get_debug_type( $value ) ];
			if ( null === $value || is_int( $value ) || is_bool( $value ) || ( is_float( $value ) && is_finite( $value ) ) ) {
				$shape['value'] = $value;
			} elseif ( is_string( $value ) && 1 === preg_match( '/^[0-9 +\-.,]{0,32}$/D', $value ) ) {
				$shape['value'] = $value;
			} elseif ( is_string( $value ) ) {
				$shape['length'] = strlen( $value );
			} elseif ( is_array( $value ) ) {
				$shape['count'] = count( $value );
			}
			$fields[] = $shape;
		}
		return $fields;
	}

	/** @return array{data:array<string,mixed>,identity:array{merchant_id:string,environment:string}}|null */
	private function decode_callback_payload( mixed $payload, string $context, bool &$verification_failed ): ?array {
		if ( is_string( $payload ) ) {
			$payload = json_decode( $payload, true );
		}
		$cipher = is_array( $payload ) ? ( $payload['Data'] ?? null ) : null;
		if ( ! is_string( $cipher ) || '' === $cipher ) {
			return null;
		}
		$lease = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			InboundVerification::unknown( $context, 'reader_lease' );
			return null;
		}
		$credentials = Settings::payment_credentials();
		$key = (string) ( $credentials['hash_key'] ?? '' );
		$iv = (string) ( $credentials['hash_iv'] ?? '' );
		if ( '' === (string) ( $credentials['merchant_id'] ?? '' ) || 16 !== strlen( $key ) || 16 !== strlen( $iv ) ) {
			InboundVerification::unknown( $context, 'credentials' );
			return null;
		}
		try {
			$classified = EcpgClient::classify_response( $payload, $key, $iv );
		} catch ( \Throwable $exception ) {
			InboundVerification::unknown( $context, 'decrypt_unavailable' );
			return null;
		}
		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) ) {
			InboundVerification::unknown( $context, 'reader_fence' );
			return null;
		}
		$data = $classified['data'];
		if ( ! is_array( $data ) ) {
			// Only a well-formed encrypted response can give a definite decryption rejection.
			$cipher_bytes = base64_decode( $cipher, true );
			$verification_failed = 1 === $classified['trans_code']
				&& false !== $cipher_bytes && '' !== $cipher_bytes && 0 === strlen( $cipher_bytes ) % 16;
			return null;
		}
		if ( null === $classified['rtn_code'] ) {
			// The Data was decrypted. An invalid business status is not a verification failure.
			return null;
		}
		$merchant_id = $data['MerchantID'] ?? null;
		$verification_failed = ( is_string( $merchant_id ) || is_int( $merchant_id ) ) && '' !== (string) $merchant_id
			&& (string) $merchant_id !== (string) $credentials['merchant_id'];
		return [
			'data'     => $data,
			'identity' => [
				'merchant_id' => (string) $credentials['merchant_id'],
				'environment' => ! empty( $credentials['test_mode'] ) ? 'stage' : 'live',
			],
		];
	}

	/** @return array{merchant_id:string,environment:string}|null */
	private function result_identity( array $result ): ?array {
		$identity = $result['credential_context'] ?? null;
		if ( ! is_array( $identity )
			|| ! is_string( $identity['merchant_id'] ?? null )
			|| '' === $identity['merchant_id']
			|| ! is_string( $identity['environment'] ?? null )
			|| ! in_array( $identity['environment'], [ 'stage', 'live' ], true ) ) {
			return null;
		}
		return [ 'merchant_id' => $identity['merchant_id'], 'environment' => $identity['environment'] ];
	}

	/** 給顧客看的失敗原因：綠界的 RtnMsg 可以顯示，連線／金鑰層的細節不給。 */
	private function public_message( array $result ): string {
		if ( EcpgClient::OUTCOME_PROVIDER_FAILED === ( $result['outcome'] ?? '' ) && null !== ( $result['rtn_code'] ?? null ) && '' !== (string) ( $result['rtn_msg'] ?? '' ) ) {
			return self::provider_failure_message( $result['rtn_msg'], $result['rtn_code'] );
		}
		if ( EcpgClient::OUTCOME_REJECTED === ( $result['outcome'] ?? '' ) ) {
			return __( '這次沒有送出付款，也沒有扣款。請重新整理頁面，再付款一次，或改用其他付款方式。', 'ys-cart-ecpay' );
		}
		return self::provider_failure_message( '', '' );
	}

	/** 綠界沒有接受這次付款時給顧客看的說明；綠界有回訊息時照原文附上，並註明是綠界回覆的內容。 */
	private static function provider_failure_message( mixed $reply, mixed $code ): string {
		$reply = is_scalar( $reply ) ? sanitize_text_field( (string) $reply ) : '';
		if ( '' === $reply ) {
			return __( '這次付款沒有完成。請重新付款，或改用其他卡片。', 'ys-cart-ecpay' );
		}

		return sprintf(
			/* translators: 1: ECPay RtnMsg, 2: ECPay RtnCode */
			__( '這次付款沒有完成。綠界回覆的內容：「%1$s」（RtnCode %2$s）。請重新付款，或改用其他卡片。', 'ys-cart-ecpay' ),
			$reply,
			is_scalar( $code ) ? sanitize_text_field( (string) $code ) : ''
		);
	}

	/** REST 路徑上把已驗證的 logged_in cookie 還原成當前使用者（只在尚未有使用者時）。 */
	private function restore_cookie_user(): void {
		if ( ! function_exists( 'get_current_user_id' ) || get_current_user_id() > 0
			|| ! function_exists( 'wp_validate_auth_cookie' ) || ! function_exists( 'wp_set_current_user' ) ) {
			return;
		}
		$user_id = (int) wp_validate_auth_cookie( '', 'logged_in' );
		if ( $user_id > 0 ) {
			wp_set_current_user( $user_id );
		}
	}

	/** @return list<array{id:int,last4:string,brand:string,expire:string}> */
	private function saved_cards_for( object $order ): array {
		$user_id     = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$customer_id = (int) ( $order->customer_id ?? 0 );
		if ( $user_id <= 0 || $user_id !== (int) ( $order->user_id ?? 0 ) || $customer_id <= 0
			|| ! class_exists( YSCreditCard::class ) || ! method_exists( YSCreditCard::class, 'get_customer_cards' ) ) {
			return [];
		}
		$out = [];
		foreach ( (array) YSCreditCard::get_customer_cards( $customer_id, EcpgOrderContext::GATEWAY_ID ) as $card ) {
			if ( ! is_object( $card ) || 'active' !== (string) ( $card->status ?? 'active' ) ) {
				continue;
			}
			$out[] = [
				'id'     => (int) ( $card->id ?? 0 ),
				'last4'  => (string) ( $card->card_last4 ?? '' ),
				'brand'  => (string) ( $card->card_brand ?? '' ),
				'expire' => (string) ( $card->expire_date ?? '' ),
			];
		}
		return $out;
	}

	/** order＋key 能力網址 → 屬於本閘道的訂單；任何一項不符回 null（不透露哪一項）。 */
	private function resolve_order( \WP_REST_Request $request, bool $allow_query ): ?object {
		unset( $allow_query );
		$order_id = (int) $request->get_param( 'order' );
		$key      = $this->string_param( $request, 'key' );
		if ( $order_id <= 0 || '' === $key || ! YSOrder::verify_order_key( $order_id, $key ) ) {
			return null;
		}
		YSOrder::forget( $order_id );
		$order   = YSOrder::find( $order_id );
		$gateway = (string) ( $order->gateway_id ?? $order->payment_method ?? '' );
		return $order && EcpgOrderContext::GATEWAY_ID === $gateway ? $order : null;
	}

	private function resolve_pending_order( \WP_REST_Request $request ): ?object {
		$order = $this->resolve_order( $request, false );
		if ( ! $order || 'pending' !== (string) ( $order->status ?? '' ) ) {
			return null;
		}
		$detail = OrderPaymentDetail::read( (int) $order->id );
		$gateway_id = (string) ( $order->gateway_id ?? $order->payment_method ?? '' );
		return is_array( $detail ) && EcpayPaymentAttempt::browser_owner_matches(
			$detail,
			(int) $order->id,
			$gateway_id,
			$this->string_param( $request, 'attempt' ),
			$this->string_param( $request, 'afp' ),
			$order
		) ? $order : null;
	}

	private function browser_owner_is_current( object $order, string $merchant_trade_no, string $fingerprint, ?array $verified_identity = null ): bool {
		$order_id = (int) ( $order->id ?? 0 );
		YSOrder::forget( $order_id );
		$fresh = YSOrder::find( $order_id );
		$gateway_id = is_object( $fresh ) ? (string) ( $fresh->gateway_id ?? $fresh->payment_method ?? '' ) : '';
		return is_object( $fresh )
			&& 'pending' === (string) ( $fresh->status ?? '' )
			&& EcpayPaymentAttempt::browser_owner_is_current( $order_id, $gateway_id, $merchant_trade_no, $fingerprint, $verified_identity );
	}

	private function string_param( \WP_REST_Request $request, string $name ): string {
		$value = $request->get_param( $name );
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	private function respond_json( array $payload, int $status = 200 ): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		status_header( $status );
		header_remove( 'Content-Type' );
		header( 'Content-Type: application/json; charset=UTF-8' );
		header( 'Cache-Control: no-store' );
		echo wp_json_encode( $payload ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	private function respond_text( string $body, int $status = 200 ): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		status_header( $status );
		header_remove( 'Content-Type' );
		header( 'Content-Type: text/plain; charset=UTF-8' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/** @param array<string,mixed> $context */
	private function render_template( string $name, array $context, int $status = 200 ): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		status_header( $status );
		header_remove( 'Content-Type' );
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'Cache-Control: no-store' );
		header( 'X-Robots-Tag: noindex' );
		$ecpg = $context; // 模板以 $ecpg 取值
		require YS_CART_ECPAY_DIR . 'templates/frontend/' . $name . '.php';
		exit;
	}

	private function render_notice( string $title, string $message, string $action_url, string $action_label, int $status = 200 ): void {
		$this->render_template( 'ecpg-notice', [
			'site_name'    => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'title'        => $title,
			'message'      => $message,
			'action_url'   => $action_url,
			'action_label' => $action_label,
		], $status );
	}
}
