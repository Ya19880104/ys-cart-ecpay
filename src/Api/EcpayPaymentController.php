<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Api;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\YSCartEcpay\Ecpg\EcpgOrderContext;
use YangSheep\YSCartEcpay\Ecpg\EcpgSettlement;
use YangSheep\YSCartEcpay\Payment\EcpayLatePaidNotify;
use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt;
use YangSheep\YSCartEcpay\Payment\EcpayPaymentOrderLookup;
use YangSheep\Ecommerce\Security\YSInboundPermission;
use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\YSCartEcpay\Support\EcpayAmount;
use YangSheep\YSCartEcpay\Support\CheckMacValue;
use YangSheep\YSCartEcpay\Support\InboundVerification;
use YangSheep\YSCartEcpay\Support\OrderPaymentDetail;
use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;
use YangSheep\YSCartEcpay\Support\Settings;

final class EcpayPaymentController {
	private const NOTIFY_CONTEXT = 'ecpay_notify';
	private const INFO_CONTEXT = 'ecpay_payment_info';
	private const RETURN_CONTEXT = 'ecpay_return';
	private const NOTIFY_RATE = [ 300, 60 ];
	private const RETURN_RATE = [ 600, 60 ];

	public static function register_routes(): void {
		$controller = new self();

		register_rest_route( 'ys-ecommerce/v1', '/ecpay/notify', [
			'methods'             => 'POST',
			'callback'            => [ $controller, 'notify' ],
			'permission_callback' => [ self::class, 'notify_permission' ],
		] );

		register_rest_route( 'ys-ecommerce/v1', '/ecpay/payment-info', [
			'methods'             => 'POST',
			'callback'            => [ $controller, 'payment_info' ],
			'permission_callback' => [ self::class, 'payment_info_permission' ],
		] );

		register_rest_route( 'ys-ecommerce/v1', '/ecpay/return', [
			'methods'             => [ 'GET', 'POST' ],
			'callback'            => [ $controller, 'return_page' ],
			'permission_callback' => [ self::class, 'return_permission' ],
		] );
	}

	public static function notify_permission( \WP_REST_Request $request ) {
		return self::inbound_permission( self::NOTIFY_CONTEXT, [
			'body_max_bytes' => 65536,
			'rate_limit'     => self::NOTIFY_RATE,
			'allowed_types'  => [ 'application/x-www-form-urlencoded' ],
		], $request );
	}

	public static function payment_info_permission( \WP_REST_Request $request ) {
		return self::inbound_permission( self::INFO_CONTEXT, [
			'body_max_bytes' => 65536,
			'rate_limit'     => self::NOTIFY_RATE,
			'allowed_types'  => [ 'application/x-www-form-urlencoded' ],
		], $request );
	}

	public static function return_permission( \WP_REST_Request $request ) {
		return self::inbound_permission( self::RETURN_CONTEXT, [
			'body_max_bytes' => 65536,
			'rate_limit'     => self::RETURN_RATE,
			'allowed_types'  => [],
			'verify_ip'      => false,
		], $request );
	}

	private static function inbound_permission( string $context, array $opts, \WP_REST_Request $request ) {
		return InboundVerification::callback_permission( $request, $context, $opts );
	}

	public function notify( \WP_REST_Request $request ): void {
		$params = $this->params( $request );
		$verified_identity = null;
		$failure = null;
		if ( ! $this->verify_payment_payload( $params, $verified_identity, $failure ) || ! is_array( $verified_identity ) ) {
			$limited = InboundVerification::rejection( $request, self::NOTIFY_CONTEXT, self::NOTIFY_RATE, $failure );
			if ( null !== $limited ) {
				$this->respond_text( '0|Unable to verify request', InboundVerification::error_status( $limited ) );
				return;
			}
			$this->respond_text( '0|Invalid CheckMacValue', 400 );
			return;
		}

		$order = $this->find_order_by_merchant_trade_no( (string) ( $params['MerchantTradeNo'] ?? '' ) );
		if ( ! $order ) {
			if ( '1' === ( $params['RtnCode'] ?? '' ) && '1' !== ( $params['SimulatePaid'] ?? '' ) ) {
				$this->log_unmatched_payment( $params );
			}
			$this->respond_text( '0|Order Not Found', 404 );
		}

		// v0.3.0：核對的基準是**建單時實際送出的金額**，不是 $order->total。
		// total 可能在建單之後被其他流程改動（改價、折扣重算），拿它比對會把一筆
		// 正確的付款判成金額不符；而 `(int) round( total )` 更會讓 1000.5 的訂單
		// 「剛好」對上 1001 的付款，把錯付當成正確。
		$detail_now = OrderPaymentDetail::read( (int) $order->id );
		if ( null === $detail_now ) {
			$this->respond_text( '0|Persist Failed', 500 );
		}
		$received_amount   = EcpayAmount::from_wire( $params['TradeAmt'] ?? null ) ?? 0;
		$merchant_trade_no = (string) ( $params['MerchantTradeNo'] ?? '' );
		$merchant_id       = (string) $verified_identity['merchant_id'];
		$environment       = (string) $verified_identity['environment'];
		$action            = '1' === (string) ( $params['RtnCode'] ?? '' )
			? EcpayPaymentAttempt::ACTION_SUCCESS
			: EcpayPaymentAttempt::ACTION_FAILURE;

		// ECPay's backend simulation is signed and reports RtnCode=1, but no
		// funds were captured. It must stay zero-write even when the named
		// MerchantTradeNo has since moved into the late-settlement ledger.
		if ( '1' === (string) ( $params['SimulatePaid'] ?? '' ) ) {
			YSLogger::warning( 'ecpay', '收到綠界模擬付款通知；已 ACK，但未變更訂單付款狀態', [
				'order_id' => (int) $order->id,
			] );
			$this->respond_text( '1|OK' );
			return;
		}

		if ( $this->acknowledge_handled_payment( $order, $detail_now, $params, $action ) ) {
			return;
		}
		$this->intercept_late_callback( $order, $params, $merchant_id, $environment, $action );
		if ( EcpayPaymentAttempt::historical_callback_matches(
			$order,
			$detail_now,
			$merchant_trade_no,
			$received_amount,
			$merchant_id,
			$environment
		) ) {
			if ( EcpayPaymentAttempt::ACTION_SUCCESS === $action ) {
				// 已歸檔付款嘗試的成功付款不再 ACK 且零寫入（見 EcpayLatePaidNotify）。
				$this->settle_late_paid( $order, $detail_now, $params, $merchant_id, $environment, true );
				return;
			}
			YSLogger::warning( 'ecpay', '收到已歸檔付款嘗試的延遲通知；已 ACK 且零寫入', [
				'order_id' => (int) $order->id,
			] );
			$this->respond_text( '1|OK' );
		}
		$charged         = $detail_now['ecpay_charged_amount'] ?? null;
		if ( $received_amount <= 0
			|| ( array_key_exists( 'ecpay_charged_amount', $detail_now )
				&& EcpayAmount::from_wire( $charged ) !== $received_amount ) ) {
			// 綠界已收到錢（RtnCode 1；模擬付款上面已回覆）、金額對不上：回應不變，另交核心留備註、通知店家。
			if ( EcpayPaymentAttempt::ACTION_SUCCESS === $action ) {
				$this->notify_unmatched( $order, $params );
			}
			$this->respond_text( '0|Amount Mismatch', 400 );
		}
		$callback_claim = EcpayPaymentAttempt::callback_claim(
			$order,
			$detail_now,
			$merchant_trade_no,
			$received_amount,
			$merchant_id,
			$environment,
			$action
		);
		if ( null === $callback_claim ) {
			if ( EcpayPaymentAttempt::ACTION_SUCCESS === $action ) {
				// 綁不上目前付款嘗試的成功付款（例如派送已收尾成失敗之後才付完）不再 ACK 且零寫入。
				$this->settle_late_paid( $order, $detail_now, $params, $merchant_id, $environment, false );
				return;
			}
			YSLogger::warning( 'ecpay', '付款通知屬於過時或無法證明的付款嘗試；已 ACK 且零寫入', [
				'order_id' => (int) $order->id,
			] );
			$this->respond_text( '1|OK' );
		}
		// v0.5.14：站內付訂單只由它自己的 ReturnURL／OrderResultURL 回呼與查單決定狀態。
		// 一般綠界通知不准替它改狀態：零寫入、ACK、記 warning。站內付建單給綠界的 ReturnURL 是 /ecpay/ecpg/return。
		if ( EcpgOrderContext::GATEWAY_ID === (string) ( $callback_claim['gateway_id'] ?? '' ) ) {
			YSLogger::warning( 'ecpay', '一般綠界付款通知對到站內付訂單；已 ACK 且零寫入，交給站內付回呼與查單處理', [
				'order_id' => (int) $order->id,
			] );
			$this->respond_text( '1|OK' );
		}

		$detail = $this->detail_from_payload( $params, (string) ( $callback_claim['gateway_id'] ?? '' ) );
		$guard  = EcpayPaymentAttempt::callback_guard( $callback_claim );
		$installment_fallback = false;
		if ( '1' === (string) ( $params['RtnCode'] ?? '' ) ) {
			// 證據欄位（gwsr、分期／紅利、付款方式）與分期落空偵測見 paid_callback_evidence()；
			// 晚到的成功付款用同一份。
			$evidence             = $this->paid_callback_evidence( $params, (string) ( $callback_claim['gateway_id'] ?? '' ) );
			$program_fields       = $evidence['program_fields'];
			$installment_fallback = $evidence['installment_fallback'];
			$callback_fields      = $evidence['fields'];

			// v0.3.0：TradeNo 是退款、對帳、客服查詢的唯一交易識別碼。
			//
			// 🔴 兩件事都必須成立才可以 ACK：
			//   1. TradeNo 是**非空**字串。空字串不是識別碼——把它寫進去等於宣稱
			//      「這筆交易沒有編號」，而下游會把那當成事實。
			//   2. 值**確實落在 DB 裡**。`YSOrder::update()` 回 true 不代表寫進去了
			//      （affected=0 也算 true，而那可能是「訂單不存在」）。
			$trade_no = trim( sanitize_text_field( (string) ( $params['TradeNo'] ?? '' ) ) );

			if ( '' === $trade_no ) {
				YSLogger::error( 'ecpay', 'CRITICAL: 付款成功通知未帶 TradeNo，拒絕 ACK', [
					'order_id' => (int) $order->id,
				] );
				$this->notify_unmatched( $order, $params );
				$this->respond_text( '0|Persist Failed', 500 );
				return;
			}

			$transition = YSPaymentLifecycleService::mark_paid(
				(int) $order->id,
				$detail,
				'webhook_ecpay_notify',
				$guard,
				EcpayPaymentAttempt::callback_lifecycle_options(
					$callback_claim,
					EcpayPaymentAttempt::callback_detail_patch( $callback_claim, $callback_fields ),
					[ 'gateway_trade_no' => $trade_no ]
				)
			);
		} else {
			$transition = YSPaymentLifecycleService::mark_failed(
				(int) $order->id,
				$detail,
				'webhook_ecpay_notify',
				'failed',
				$guard,
				EcpayPaymentAttempt::callback_lifecycle_options(
					$callback_claim,
					EcpayPaymentAttempt::callback_detail_patch( $callback_claim )
				)
			);
		}

		// v0.3.0：生命週期推進失敗（含 payment_detail CAS 失敗）同樣不得 ACK——
		// 訂單狀態沒有落盤卻告訴綠界「收到了」，這筆付款就再也不會被通知。
		if ( is_array( $transition )
			&& empty( $transition['success'] )
			&& 'stale' === (string) ( $transition['outcome'] ?? '' ) ) {
			// The current callback may have lost its lifecycle CAS to a repay
			// rotation. Re-read and record it against the newly durable predecessor
			// receipt; never ACK a late paid callback based only on the stale read.
			if ( $this->acknowledge_handled_payment( $order, OrderPaymentDetail::read( (int) $order->id ) ?? [], $params, $action ) ) {
				return;
			}
			$this->intercept_late_callback( $order, $params, $merchant_id, $environment, $action, true );
		}
		// 綁得上目前付款嘗試的成功通知，核心以訂單已結束、未付款拒絕
		// （不可重試）。照外掛的已結束記號流程留記號、外掛備註與 CRITICAL（EcpayLatePaidNotify::record_refused_closed()）；只有記號沒落盤
		// 才 500，店家信沒寄出照樣 ACK（說明寫在同一則外掛備註）。
		if ( EcpayPaymentAttempt::ACTION_SUCCESS === $action && is_array( $transition )
			&& empty( $transition['success'] ) && empty( $transition['retryable'] )
			&& 'stale' !== (string) ( $transition['outcome'] ?? '' ) ) {
			$refused_from = is_string( $transition['from'] ?? null ) ? (string) $transition['from'] : (string) ( $order->status ?? '' );
			if ( isset( EcpgSettlement::closed_unpaid_states()[ $refused_from ] )
				&& ! EcpayLatePaidNotify::may_ack( EcpayLatePaidNotify::record_refused_closed( $order, $refused_from, $params, $trade_no, $received_amount ) ) ) {
				$this->respond_text( '0|Persist Failed', 500 );
				return;
			}
		}
		if ( ! $this->transition_persisted( $transition, (int) $order->id, 'notify' ) ) {
			$this->respond_text( '0|Persist Failed', 500 );
			return;
		}
		if ( $installment_fallback && 'stale' !== (string) ( $transition['outcome'] ?? '' ) ) {
			YSLogger::error( 'ecpay', '分期交易被綠界改以一次付清成立（廠商可能未開通該期數）', [
				'order_id'          => (int) $order->id,
				'merchant_trade_no' => sanitize_text_field( (string) ( $params['MerchantTradeNo'] ?? '' ) ),
				'reported_stage'    => (int) ( $program_fields['ecpay_stage'] ?? 0 ),
			] );
		}

		$this->respond_text( '1|OK' );
	}

	/**
	 * 付款成功通知要隨已付款轉移一起寫進付款明細的證據欄位，與分期是否落回一次付清。
	 *
	 * v0.3.0：持久化信用卡授權單號 gwsr（NeedExtraPaidInfo=Y 回傳、已過
	 * CheckMacValue 驗證）——退款的關帳狀態查詢（CreditDetail/QueryTrade）依賴它。
	 * v0.3.0：連同**卡別方案的權威欄位**一起持久化。這些值來自已通過
	 * CheckMacValue 驗證的付款通知，是我們唯一能證明「這筆是不是分期／
	 * 紅利」的來源；退款時的 gate 需要它們，而 QueryTradeInfo 不保證每一
	 * 種交易都會回傳同樣的欄位。
	 *
	 * `stage`（分期期數）與 `red_*`（紅利折抵）即使是 0 也要存——「明確為 0」
	 * 與「沒有這個欄位」是兩種不同的證據狀態，後者不能被當成前者。
	 *
	 * 🔴 v0.4.0：分期落空的偵測。
	 *
	 * 綠界官方在「信用卡分期付款」明載：**「若廠商未開通刷卡分期期數時，
	 * 交易會自動改為信用卡一次付清。」**
	 *
	 * 這是一個看起來完全成功的失敗：`RtnCode=1`、金額相符、訂單轉為已付款，
	 * 但消費者選的是分期、實際被一次扣完。沒有任何既有檢查會發現它——金額
	 * 核對比的是我們送出的金額，而那個金額本來就沒變。
	 *
	 * `stage` 是唯一的證據：它是綠界回報的**實際**期數。分期方式付款卻收到
	 * stage < 2，就代表落回一次付清。這裡不擋 ACK（款項確實收到了，拒絕
	 * ACK 只會讓綠界無止盡重送），而是留下明確的證據與一筆 error log，讓
	 * 業主查得到「為什麼客人抱怨沒有分期」。
	 *
	 * 🔴 日後若加上「我們自己按期數加費」，這條檢查會從稽核升級為對帳關鍵：
	 * 落回一次付清代表消費者被多收了手續費卻沒拿到分期。
	 *
	 * @param array<string,string> $params
	 * @return array{fields:array<string,string>,program_fields:array<string,string>,installment_fallback:bool}
	 */
	private function paid_callback_evidence( array $params, string $paid_method ): array {
		$program_fields = [];
		foreach ( [ 'stage', 'stast', 'staed', 'red_dan', 'red_de_amt', 'red_ok_amt', 'red_yet', 'eci' ] as $program_key ) {
			if ( array_key_exists( $program_key, $params ) ) {
				$program_fields[ 'ecpay_' . $program_key ] = sanitize_text_field( (string) $params[ $program_key ] );
			}
		}
		$program_fields['ecpay_payment_type'] = sanitize_text_field( (string) ( $params['PaymentType'] ?? '' ) );

		$installment_fallback = false;
		if ( 'ys_ec_ecpay_credit_installment' === $paid_method && array_key_exists( 'stage', $params ) ) {
			$reported_stage = (int) $program_fields['ecpay_stage'];
			if ( $reported_stage < 2 ) {
				$program_fields['ecpay_installment_fallback'] = '1';
				$installment_fallback = true;
			}
		}

		$gwsr = sanitize_text_field( (string) ( $params['gwsr'] ?? '' ) );
		$callback_fields = $program_fields;
		if ( '' !== $gwsr ) {
			$callback_fields['gwsr'] = $gwsr;
		}

		return [
			'fields'               => $callback_fields,
			'program_fields'       => $program_fields,
			'installment_fallback' => $installment_fallback,
		];
	}

	/**
	 * 晚到的成功付款（屬於已歸檔付款嘗試，或綁不上目前付款嘗試的成功方向）交 EcpayLatePaidNotify。
	 *
	 * 結果可以 ACK 才回 1|OK；查單不明或未付款回 0|Verification Pending，其他回 0|Persist Failed（都是 HTTP 500，
	 * 綠界會重送）。交給核心 mark_paid 的付款明細 DTO 與證據欄位和一般成功通知同一份（detail_from_payload()、
	 * paid_callback_evidence()）。
	 *
	 * @param array<string,mixed>  $detail_now
	 * @param array<string,string> $params
	 */
	private function settle_late_paid( object $order, array $detail_now, array $params, string $merchant_id, string $environment, bool $archived ): void {
		$evidence = null;
		$outcome  = EcpayLatePaidNotify::settle(
			$order,
			$detail_now,
			$params,
			$merchant_id,
			$environment,
			$archived,
			function ( string $gateway_id ) use ( $params, &$evidence ): array {
				$evidence = $this->paid_callback_evidence( $params, $gateway_id );
				return [ $this->detail_from_payload( $params, $gateway_id ), $evidence['fields'] ];
			}
		);
		if ( ! EcpayLatePaidNotify::may_ack( $outcome ) ) {
			$this->respond_text( EcpayLatePaidNotify::OUTCOME_UNVERIFIED === $outcome ? '0|Verification Pending' : '0|Persist Failed', 500 );
			return;
		}
		if ( EcpayLatePaidNotify::OUTCOME_ECPG_ORDER === $outcome ) {
			YSLogger::warning( 'ecpay', '一般綠界付款通知對到站內付訂單；已 ACK 且零寫入，交給站內付回呼與查單處理', [
				'order_id' => (int) $order->id,
			] );
		}
		if ( in_array( $outcome, [ EcpayLatePaidNotify::OUTCOME_PAID, EcpayLatePaidNotify::OUTCOME_CREDITED ], true ) && is_array( $evidence ) && $evidence['installment_fallback'] ) {
			YSLogger::error( 'ecpay', '分期交易被綠界改以一次付清成立（廠商可能未開通該期數）', [
				'order_id'          => (int) $order->id,
				'merchant_trade_no' => sanitize_text_field( (string) ( $params['MerchantTradeNo'] ?? '' ) ),
				'reported_stage'    => (int) ( $evidence['program_fields']['ecpay_stage'] ?? 0 ),
			] );
		}
		$this->respond_text( '1|OK' );
	}

	public function payment_info( \WP_REST_Request $request ): void {
		$params = $this->params( $request );
		$verified_identity = null;
		$failure = null;
		if ( ! $this->verify_payment_payload( $params, $verified_identity, $failure ) || ! is_array( $verified_identity ) ) {
			$limited = InboundVerification::rejection( $request, self::INFO_CONTEXT, self::NOTIFY_RATE, $failure );
			if ( null !== $limited ) {
				$this->respond_text( '0|Unable to verify request', InboundVerification::error_status( $limited ) );
				return;
			}
			$this->respond_text( '0|Invalid CheckMacValue', 400 );
			return;
		}

		$order = $this->find_order_by_merchant_trade_no( (string) ( $params['MerchantTradeNo'] ?? '' ) );
		if ( ! $order ) {
			$this->respond_text( '0|Order Not Found', 404 );
		}
		$detail_now = OrderPaymentDetail::read( (int) $order->id );
		if ( null === $detail_now ) {
			$this->respond_text( '0|Persist Failed', 500 );
		}
		$received_amount   = EcpayAmount::from_wire( $params['TradeAmt'] ?? null ) ?? 0;
		$merchant_trade_no = (string) ( $params['MerchantTradeNo'] ?? '' );
		$merchant_id       = (string) $verified_identity['merchant_id'];
		$environment       = (string) $verified_identity['environment'];
		$this->intercept_late_callback(
			$order,
			$params,
			$merchant_id,
			$environment,
			EcpayPaymentAttempt::ACTION_PAYMENT_INFO
		);
		if ( EcpayPaymentAttempt::historical_callback_matches(
			$order,
			$detail_now,
			$merchant_trade_no,
			$received_amount,
			$merchant_id,
			$environment
		) ) {
			$this->respond_text( '1|OK' );
		}
		$charged = $detail_now['ecpay_charged_amount'] ?? null;
		if ( $received_amount <= 0
			|| ( array_key_exists( 'ecpay_charged_amount', $detail_now )
				&& EcpayAmount::from_wire( $charged ) !== $received_amount ) ) {
			$this->respond_text( '0|Amount Mismatch', 400 );
		}
		$claim = EcpayPaymentAttempt::callback_claim(
			$order,
			$detail_now,
			$merchant_trade_no,
			$received_amount,
			$merchant_id,
			$environment,
			EcpayPaymentAttempt::ACTION_PAYMENT_INFO
		);
		if ( null === $claim ) {
			$this->respond_text( '1|OK' );
		}
		// v0.5.14：與 notify() 相同的窄閘。站內付訂單只由它自己的回呼與查單決定狀態，一般取號通知零寫入、ACK、記 warning。
		if ( EcpgOrderContext::GATEWAY_ID === (string) ( $claim['gateway_id'] ?? '' ) ) {
			YSLogger::warning( 'ecpay', '一般綠界取號通知對到站內付訂單；已 ACK 且零寫入，交給站內付回呼與查單處理', [
				'order_id' => (int) $order->id,
			] );
			$this->respond_text( '1|OK' );
		}

		$rtn_code = (string) ( $params['RtnCode'] ?? '' );
		if ( in_array( $rtn_code, [ '2', '10100073' ], true ) ) {
			$raw_payment_type = sanitize_text_field( (string) ( $params['PaymentType'] ?? '' ) );
			$transition       = YSPaymentLifecycleService::mark_pending_offline(
				(int) $order->id,
				$this->detail_from_payload( $params, (string) ( $claim['gateway_id'] ?? '' ) ),
				'webhook_ecpay_payment_info',
				EcpayPaymentAttempt::callback_guard( $claim ),
				EcpayPaymentAttempt::callback_lifecycle_options(
					$claim,
					// payment_type 交給核心的是核心代碼（core_payment_type()），綠界原值在同一次寫入另存，和付款成功路徑一樣。
					EcpayPaymentAttempt::callback_detail_patch(
						$claim,
						'' !== $raw_payment_type ? [ 'ecpay_payment_type' => $raw_payment_type ] : []
					)
				)
			);

			// v0.3.0：取號資訊（繳費代碼、虛擬帳號、繳費期限）沒落盤就**不得** ACK。
			// 這是消費者拿去繳費的唯一憑據；回 1|OK 會讓綠界停止重送，訂單頁上就
			// 永遠沒有繳費代碼可顯示。
			if ( is_array( $transition )
				&& empty( $transition['success'] )
				&& 'stale' === (string) ( $transition['outcome'] ?? '' ) ) {
				$this->intercept_late_callback(
					$order,
					$params,
					$merchant_id,
					$environment,
					EcpayPaymentAttempt::ACTION_PAYMENT_INFO,
					true
				);
			}
			if ( ! $this->transition_persisted( $transition, (int) $order->id, 'payment_info' ) ) {
				$this->respond_text( '0|Persist Failed', 500 );
				return;
			}
		}

		$this->respond_text( '1|OK' );
	}

	public function return_page( \WP_REST_Request $request ): void {
		$params = $this->params( $request, true );
		$verified_identity = null;
		$failure = null;
		$verified = $this->verify_payment_payload( $params, $verified_identity, $failure );
		if ( ! $verified ) {
			$limited = InboundVerification::rejection( $request, self::RETURN_CONTEXT, self::RETURN_RATE, $failure );
			if ( null !== $limited ) {
				$this->respond_text( '這個頁面沒有讀到綠界的付款結果。請不要重複付款，請到訂單頁查看這筆訂單的付款狀態。', InboundVerification::error_status( $limited ) );
				return;
			}
		}
		$order = $verified ? $this->find_order_by_merchant_trade_no( (string) ( $params['MerchantTradeNo'] ?? '' ), false ) : null;

		if ( $order && self::returned_from_current_payment( $order, $params, $verified_identity ) ) {
			// The signed browser callback is the point at which this session earns
			// access to the order thank-you view (including guest checkout).
			YSOrder::issue_tks_token( (int) $order->id );
			$url = EcpgOrderContext::thank_you_url( $order );
		} else {
			$order = $verified ? $this->find_order_of_earlier_payment( $params, $verified_identity ) : null;
			$url   = $order ? EcpgOrderContext::thank_you_url( $order ) : self::order_lookup_url();
		}

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * 這次返回是不是訂單目前這次付款的。
	 * 入帳走付款通知，不看這裡。
	 *
	 * @param array<string,string>                         $params
	 * @param array{merchant_id:string,environment:string} $verified_identity
	 */
	private static function returned_from_current_payment( object $order, array $params, array $verified_identity ): bool {
		$detail = OrderPaymentDetail::read( (int) $order->id );
		return null !== $detail && EcpayPaymentAttempt::current_return_matches(
			$order,
			$detail,
			(string) ( $params['MerchantTradeNo'] ?? '' ),
			EcpayAmount::from_wire( $params['TradeAmt'] ?? null ) ?? 0,
			$verified_identity['merchant_id'],
			$verified_identity['environment']
		);
	}

	/**
	 * 訂單重新付款後，顧客才把先前那個綠界付款頁付完：用先前的編號找回同一張訂單，頁面寫什麼由核心決定。
	 *
	 * 只負責帶路，不發瀏覽憑證：先前的付款不能當作「可以看這張訂單」的證明，照核心原本的訪客憑證與登入規則。
	 * 感謝頁網址帶訂單金鑰，所以那一次的金額、商店代號、環境也要和建單時相同，才帶回這張訂單。
	 *
	 * @param array<string,string>                         $params
	 * @param array{merchant_id:string,environment:string} $verified_identity
	 */
	private function find_order_of_earlier_payment( array $params, array $verified_identity ): ?object {
		$merchant_trade_no = (string) ( $params['MerchantTradeNo'] ?? '' );
		$order  = $this->find_order_by_merchant_trade_no( $merchant_trade_no );
		$detail = $order ? OrderPaymentDetail::read( (int) $order->id ) : null;
		return null !== $detail && EcpayPaymentAttempt::historical_callback_matches(
			$order,
			$detail,
			$merchant_trade_no,
			EcpayAmount::from_wire( $params['TradeAmt'] ?? null ) ?? 0,
			$verified_identity['merchant_id'],
			$verified_identity['environment']
		) ? $order : null;
	}

	/** 認不出是哪張訂單時的去處：核心的訂單查詢頁。 */
	private static function order_lookup_url(): string {
		$resolver = '\YangSheep\Ecommerce\Services\Setup\YSPageResolver';
		return class_exists( $resolver ) && method_exists( $resolver, 'url' )
			? (string) $resolver::url( 'order_lookup', 'order-lookup/' )
			: home_url( '/order-lookup/' );
	}

	/**
	 * @return array<string,string>
	 */
	private function params( \WP_REST_Request $request, bool $allow_query_fallback = false ): array {
		$source = method_exists( $request, 'get_body_params' )
			? $request->get_body_params()
			: $request->get_params();
		if ( $allow_query_fallback && [] === $source && method_exists( $request, 'get_query_params' ) ) {
			$source = $request->get_query_params();
		}

		$params = [];
		foreach ( $source as $key => $value ) {
			if ( is_array( $value ) ) {
				continue;
			}
			// WP REST body/query parameters have already been unslashed by the server.
			// A second wp_unslash() changes signed backslash bytes and invalidates CMV.
			// Domain fields are cleaned only at their sinks after verification succeeds.
			$params[ (string) $key ] = (string) $value;
		}
		return $params;
	}

	/**
	 * @param array<string,string> $params
	 */
	private function verify_payment_payload( array $params, ?array &$verified_identity = null, ?string &$failure = null ): bool {
		$verified_identity = null;
		$failure = null;
		if ( '' === ( $params['MerchantID'] ?? '' ) || '' === ( $params['CheckMacValue'] ?? '' ) ) {
			return false;
		}
		// 🔴 reader lease：驗章讀的也是當下憑證——設定 commit 期間讀到的
		// 可能是半套用 tuple，據以判「驗章失敗」會誤拒真回呼。拿不到 lease＝
		// 回 false → 呼叫端回 0|Invalid（非 2xx），綠界會重送 notify；
		// return/payment_info 則顯示暫時失敗頁——都不遺失。
		$lease = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			$failure = 'credentials_lease';
			return false;
		}

		$credentials = Settings::payment_credentials();
		if ( '' === $credentials['merchant_id']
			|| '' === $credentials['hash_key']
			|| '' === $credentials['hash_iv'] ) {
			$failure = 'credentials_missing';
			return false;
		}

		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) ) {
			$failure = 'credentials_fence';
			return false;
		}

		if ( (string) $params['MerchantID'] !== $credentials['merchant_id']
			|| ! CheckMacValue::verify( $params, $credentials['hash_key'], $credentials['hash_iv'], 'sha256' ) ) {
			$failure = InboundVerification::INVALID;
			return false;
		}
		$verified_identity = [
			'merchant_id' => (string) $credentials['merchant_id'],
			'environment' => ! empty( $credentials['test_mode'] ) ? 'stage' : 'live',
		];
		return true;
	}

	/**
	 * @param array<string,string> $params
	 */
	private function detail_from_payload( array $params, string $gateway_id = '' ): YSPaymentDetailDTO {
		$detail = [
			'payment_type'     => self::core_payment_type( sanitize_text_field( (string) ( $params['PaymentType'] ?? '' ) ) ),
			'trade_status'     => sanitize_text_field( (string) ( $params['RtnCode'] ?? '' ) ),
			'trade_no'         => sanitize_text_field( (string) ( $params['TradeNo'] ?? '' ) ),
			'gateway_trade_no' => sanitize_text_field( (string) ( $params['TradeNo'] ?? '' ) ),
			'mer_trade_no'     => sanitize_text_field( (string) ( $params['MerchantTradeNo'] ?? '' ) ),
			'response_code'    => sanitize_text_field( (string) ( $params['RtnCode'] ?? '' ) ),
			'response_message' => sanitize_text_field( (string) ( $params['RtnMsg'] ?? '' ) ),
			'bank_type'        => sanitize_text_field( (string) ( $params['BankCode'] ?? '' ) ),
			'expire_date'      => sanitize_text_field( (string) ( $params['ExpireDate'] ?? '' ) ),
			'card_4no'         => sanitize_text_field( (string) ( $params['card4no'] ?? $params['Card4No'] ?? '' ) ),
			'card_6no'         => sanitize_text_field( (string) ( $params['card6no'] ?? $params['Card6No'] ?? '' ) ),
			'auth_code'        => sanitize_text_field( (string) ( $params['auth_code'] ?? $params['AuthCode'] ?? '' ) ),
		];
		if ( '1' === (string) ( $params['RtnCode'] ?? '' ) ) {
			$detail['paid_amount'] = (float) ( EcpayAmount::from_wire( $params['TradeAmt'] ?? null ) ?? 0 );
		}
		$pay_no = $this->offline_pay_no( $params, $gateway_id );
		if ( '' !== $pay_no ) {
			// BankCode is routing metadata, never the customer's payment reference.
			// Omitting an unavailable fresh value lets Core preserve a previously
			// persisted ATM account / CVS code during callback reconciliation.
			$detail['pay_no'] = sanitize_text_field( $pay_no );
		}

		return YSPaymentDetailDTO::from_legacy_array( $detail, '' );
	}

	/**
	 * 交給核心的 payment_type：ATM 與超商代碼換成核心的付款方式代碼（YSPaymentType 的 atm、cvs_code），核心訂單備註
	 * 「取號成功／付款成功 — 方式」才查得到名稱（綠界原值例如 ATM_LAND 會顯示「未知」）。綠界原值另存在 ecpay_payment_type。
	 * 其他方式照綠界原值：信用卡的退款前檢查拿它和查單的 PaymentType 比對；條碼、WebATM、TWQR 核心沒有對應的代碼。
	 */
	private static function core_payment_type( string $payment_type ): string {
		$normalized = strtoupper( trim( $payment_type ) );
		if ( 1 === preg_match( '/^ATM(?:_|$)/D', $normalized ) ) {
			return 'atm';
		}
		if ( 1 === preg_match( '/^CVS(?:_|$)/D', $normalized ) ) {
			return 'cvs_code';
		}
		return $payment_type;
	}

	/** @param array<string,string> $params */
	private function offline_pay_no( array $params, string $gateway_id = '' ): string {
		$payment_type = strtoupper( trim( (string) ( $params['PaymentType'] ?? '' ) ) );
		$is_atm       = 'ys_ec_ecpay_atm' === strtolower( trim( $gateway_id ) )
			|| 1 === preg_match( '/^ATM(?:_|$)/D', $payment_type );
		$is_cvs       = 'ys_ec_ecpay_cvs' === strtolower( trim( $gateway_id ) )
			|| 1 === preg_match( '/^CVS(?:_|$)/D', $payment_type );
		$is_barcode   = 'ys_ec_ecpay_barcode' === strtolower( trim( $gateway_id ) )
			|| 1 === preg_match( '/^BARCODE(?:_|$)/D', $payment_type );

		if ( $is_atm ) {
			return trim( (string) ( $params['vAccount'] ?? '' ) );
		}
		if ( $is_cvs ) {
			return trim( (string) ( $params['PaymentNo'] ?? '' ) );
		}
		if ( $is_barcode ) {
			// 條碼的 PaymentNo 是空白，要繳的是 Barcode1～3 三段；核心的條碼繳費資訊讀「|」接起來的一組。
			// 缺任何一段都不能繳費：不交出代碼，已存的留著。
			$segments = [];
			foreach ( [ 'Barcode1', 'Barcode2', 'Barcode3' ] as $key ) {
				$segment = trim( (string) ( $params[ $key ] ?? '' ) );
				if ( 1 !== preg_match( '/^[0-9A-Z]+$/D', $segment ) ) {
					return '';
				}
				$segments[] = $segment;
			}
			return implode( '|', $segments );
		}

		return trim( (string) ( $params['PaymentNo'] ?? '' ) );
	}

	/** @param array<string,string> $params */
	private function log_unmatched_payment( array $params ): void {
		$merchant_trade_no = sanitize_text_field( $params['MerchantTradeNo'] ?? '' );
		$trade_no          = sanitize_text_field( $params['TradeNo'] ?? '' );
		$amount            = EcpayAmount::from_wire( $params['TradeAmt'] ?? null );
		$payment_date      = sanitize_text_field( $params['PaymentDate'] ?? '' );
		$message           = sprintf(
			'綠界回報付款成功（商店訂單編號 %1$s、綠界交易編號 %2$s、金額 %3$s、付款時間 %4$s），本站查找範圍內沒有對應訂單。請到綠界後台用上述編號查交易與交易描述，找到並核對本站訂單後，再手動標記為已付款。',
			'' !== $merchant_trade_no ? $merchant_trade_no : '未提供',
			'' !== $trade_no ? $trade_no : '未提供',
			null !== $amount ? '新台幣 ' . $amount . ' 元' : '未提供有效金額',
			'' !== $payment_date ? $payment_date : '未提供'
		);
		YSLogger::error( 'ecpay', $message, [
			'merchant_trade_no' => $merchant_trade_no,
			'trade_no'          => $trade_no,
			'amount'            => $amount,
			'payment_date'      => $payment_date,
		] );
	}

	private function find_order_by_merchant_trade_no( string $merchant_trade_no, bool $include_history = true ): ?object {
		if ( is_callable( [ YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] ) ) {
			return EcpayPaymentOrderLookup::find( $merchant_trade_no, $include_history );
		}
		if ( '' === $merchant_trade_no ) {
			return null;
		}

		if ( preg_match( '/^YS(\d+)T[A-Za-z0-9]+$/', $merchant_trade_no, $matches ) ) {
			YSOrder::forget( (int) $matches[1] );
			$order = YSOrder::find( (int) $matches[1] );
			if ( $order && $this->order_has_merchant_trade_no( $order, $merchant_trade_no, $include_history ) ) {
				return $order;
			}
		}

		global $wpdb;
		$table = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'orders';
		$sql = "SELECT * FROM {$table}
			 WHERE JSON_UNQUOTE(JSON_EXTRACT(payment_detail, '$.mer_trade_no')) = %s
			    OR JSON_UNQUOTE(JSON_EXTRACT(payment_detail, '$.ecpay_merchant_trade_no')) = %s";
		$args = [ $merchant_trade_no, $merchant_trade_no ];
		if ( $include_history ) {
			$sql .= " OR JSON_SEARCH(payment_detail, 'one', %s, NULL,
				'$.ys_payment_attempt_history[*].fields.mer_trade_no',
				'$.ys_payment_attempt_history[*].fields.ecpay_merchant_trade_no',
				'$._ys_ecpay_late_settlements.entries.*.mer_trade_no') IS NOT NULL";
			$args[] = $merchant_trade_no;
		}
		$sql .= ' ORDER BY id DESC LIMIT 1';
		$order = $wpdb->get_row( $wpdb->prepare( $sql, ...$args ) );

		return is_object( $order ) && $this->order_has_merchant_trade_no( $order, $merchant_trade_no, $include_history )
			? $order
			: null;
	}

	private function order_has_merchant_trade_no( object $order, string $merchant_trade_no, bool $include_history = true ): bool {
		$detail = json_decode( (string) ( $order->payment_detail ?? '{}' ), true );
		if ( ! is_array( $detail ) ) {
			return false;
		}

		return $include_history
			? EcpayPaymentAttempt::identity_is_discoverable(
				$detail,
				$merchant_trade_no,
				(int) ( $order->id ?? 0 )
			)
			: ( hash_equals( (string) ( $detail['mer_trade_no'] ?? '' ), $merchant_trade_no )
				|| hash_equals( (string) ( $detail['ecpay_merchant_trade_no'] ?? '' ), $merchant_trade_no ) );
	}

	/**
	 * 已驗章、RtnCode 1、不是模擬付款，但金額或編號和訂單對不上：交核心留訂單備註、寄店家信。
	 *
	 * @param array<string,string> $params
	 */
	private function notify_unmatched( object $order, array $params ): void {
		EcpgSettlement::notify_core_unmatched(
			(int) $order->id,
			(string) ( $params['MerchantTradeNo'] ?? '' ),
			trim( sanitize_text_field( (string) ( $params['TradeNo'] ?? '' ) ) ),
			$params['TradeAmt'] ?? null
		);
	}

	/**
	 * 店家確認處理過、訂單已經改回等候付款的那筆付款，綠界又通知一次：回 1|OK，不查單、不寫訂單、不通知店家。
	 *
	 * @param array<string,mixed>  $detail
	 * @param array<string,string> $params
	 */
	private function acknowledge_handled_payment( object $order, array $detail, array $params, string $action ): bool {
		if ( EcpayPaymentAttempt::ACTION_SUCCESS !== $action
			|| ! EcpayPaymentAttempt::payment_handled_by_store( $detail, $params['TradeNo'] ?? null, (string) ( $params['MerchantTradeNo'] ?? '' ) ) ) {
			return false;
		}
		YSLogger::info( 'ecpay', '綠界再次通知店家已經處理過的付款；已回覆收到，訂單沒有變更', [
			'order_id' => (int) $order->id,
		] );
		$this->respond_text( '1|OK' );
		return true;
	}

	/** @param array<string,string> $params */
	private function intercept_late_callback(
		object $order,
		array $params,
		string $merchant_id,
		string $environment,
		string $action,
		bool $must_resolve_late = false
	): string {
		$result = EcpayPaymentAttempt::record_historical_callback(
			$order,
			$params,
			$merchant_id,
			$environment,
			$action
		);
		if ( EcpayPaymentAttempt::LATE_CALLBACK_NOT_LATE === $result ) {
			if ( ! $must_resolve_late ) {
				return $result;
			}
			YSLogger::error( 'ecpay', 'CRITICAL: 付款狀態競態後找不到可持久化的付款歸屬，拒絕 ACK', [
				'order_id' => (int) $order->id,
				'action'   => $action,
			] );
			$this->respond_text( '0|Persist Failed', 500 );
			return $result;
		}
		if ( in_array( $result, [ EcpayPaymentAttempt::LATE_CALLBACK_RETRY, EcpayPaymentAttempt::LATE_CALLBACK_REJECTED ], true ) ) {
			YSLogger::error( 'ecpay', 'CRITICAL: 延遲付款通知對帳紀錄未落盤，拒絕 ACK', [
				'order_id' => (int) $order->id,
				'action'   => $action,
			] );
			$this->respond_text( '0|Persist Failed', 500 );
			return $result;
		}

		if ( ! in_array( $result, [
			EcpayPaymentAttempt::LATE_CALLBACK_PERSISTED,
			EcpayPaymentAttempt::LATE_CALLBACK_ANOMALY_PERSISTED,
		], true ) ) {
			$this->respond_text( '0|Persist Failed', 500 );
			return $result;
		}
		if ( EcpayPaymentAttempt::ACTION_SUCCESS === $action ) {
			$detail = OrderPaymentDetail::read( (int) $order->id );
			if ( null === $detail ) {
				$this->respond_text( '0|Persist Failed', 500 );
				return $result;
			}
			$claim = EcpayPaymentAttempt::historical_paid_notice_claim( $order, $detail, $params, $merchant_id, $environment );
			if ( null === $claim && EcpayPaymentAttempt::LATE_CALLBACK_PERSISTED === $result ) {
				$this->respond_text( '0|Persist Failed', 500 );
				return $result;
			}
			if ( null !== $claim ) {
				// 延遲帳本收下、已證明的成功款照外掛的語意留記號或記錄與
				// 訂單備註（EcpayLatePaidNotify::record_historical_paid()）；寫好就 ACK，沒寫好才 500。
				// 訂單還在等付款或已結束時先交核心入帳（核心 3.0.6 起）；付款明細 DTO 與證據欄位和一般成功通知同一份。
				$historical = EcpayLatePaidNotify::record_historical_paid(
					$order,
					$params,
					(string) $claim['trade_no'],
					(int) $claim['amount'],
					$merchant_id,
					$environment,
					function ( string $gateway_id ) use ( $params ): array {
						return [ $this->detail_from_payload( $params, $gateway_id ), $this->paid_callback_evidence( $params, $gateway_id )['fields'] ];
					}
				);
				if ( ! EcpayLatePaidNotify::may_ack( $historical ) ) {
					$this->respond_text( '0|Persist Failed', 500 );
					return $result;
				}
			} else {
				// 先前那次付款（例如 ATM、超商代碼）收到錢，但金額或編號和當時的憑據不符：帳本已留證據，另交核心通知店家。
				$this->notify_unmatched( $order, $params );
			}
		}

		YSLogger::warning( 'ecpay', EcpayPaymentAttempt::LATE_CALLBACK_PERSISTED === $result
			? '收到已歸檔綠界付款嘗試的延遲通知；已保存供人工對帳'
			: '收到與已歸檔綠界付款憑據不符的延遲通知；異常證據已保存', [
				'order_id' => (int) $order->id,
				'action'   => $action,
		] );
		$this->respond_text( '1|OK' );
		return $result;
	}

	/**
	 * lifecycle 結果是否已落盤（v0.3.0）
	 *
	 * `retryable` 為 true 代表狀態或 payment_detail 沒寫進去——必須回非 1|OK 讓
	 * 綠界重送。業務拒絕（金額不符、狀態機不允許）重送也不會有不同結果，視為
	 * 已處理，否則綠界會無止盡重試一筆永遠不會成功的通知。
	 *
	 * @param array<string,mixed>|mixed $transition
	 */
	private function transition_persisted( $transition, int $order_id, string $stage ): bool {
		if ( ! is_array( $transition ) ) {
			return true;
		}
		if ( ! empty( $transition['success'] ) ) {
			return true;
		}
		if ( empty( $transition['retryable'] ) ) {
			return true; // 業務拒絕：重送無用
		}

		YSLogger::error( 'ecpay', 'CRITICAL: 狀態推進失敗，拒絕 ACK 以觸發綠界重送', [
			'order_id' => $order_id,
			'stage'    => $stage,
			'message'  => (string) ( $transition['message'] ?? '' ),
			'from'     => (string) ( $transition['from'] ?? '' ),
			'to'       => (string) ( $transition['to'] ?? '' ),
		] );

		return false;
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
}
