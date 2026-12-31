<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Payment;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService;
use YangSheep\Ecommerce\Services\Payment\YSPaymentSettlementPolicy;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\YSCartEcpay\Ecpg\EcpgOrderContext;
use YangSheep\YSCartEcpay\Ecpg\EcpgSettlement;
use YangSheep\YSCartEcpay\Support\OrderPaymentDetail;

/**
 * 一般綠界付款通知（/ecpay/notify）晚到的成功付款（原則：晚到的成功付款要繼續流程、
 * 不卡收單、不准時間鎖，用訂單狀態 CAS）。
 *
 * 進來的是已驗章（CheckMacValue）、回報付款成功（RtnCode 1，不是模擬付款）的通知，但它不屬於目前付款嘗試的成功方向：
 *   - $archived：屬於已歸檔的付款嘗試（顧客已對這張單重新付款），延遲通知帳本也沒有收下它（信用卡這類沒有離線繳費憑據的前手）。
 *   - 否則：成功方向的 claim 綁不上。常見的是核心到期處理把派送結算成失敗（或查單回交易未成立）之後，前一次付款才完成。
 * 0.5.13 以前兩者都回 1|OK 且零寫入：綠界不再重送，店家也收不到核心「已結束訂單收到付款」的通知。
 *
 * 處理（寫入都走訂單狀態 CAS，沒有任何時間條件）：
 *   1. 綁不上、但失敗方向的 claim 綁得上（這份通知仍屬於目前付款嘗試，只是派送已收尾成失敗）：先向綠界查單核實，再交核心
 *      mark_paid（guard 用這個 claim，與站內付同一套）。
 *      - 訂單還在 pending／offline_payment：核心把訂單推成已付款，付款後效果照常＝流程繼續；ACK。
 *      - 訂單已結束、未付款：核心被訂單狀態擋下時自己通知店家、寫訂單備註與收款事實（核心 2.69.9 起）。這裡另在 payment_detail
 *        的 ecpay_paid_after_close 留記號（訂單狀態 CAS）並記 CRITICAL，記號落盤才 ACK。核心日後能把這種訂單恢復成已付款時，
 *        mark_paid 會直接成功，照上一種 ACK。
 *   2. 訂單已結束、未付款，而且屬於已歸檔付款嘗試或失敗方向也綁不上（沒有 guard 可以交 mark_paid）：查單核實後交核心公開的
 *      YSPaymentSettlementPolicy::notify_paid_after_close()（店家通知、訂單備註、收款事實；核心 2.69.9 起），再留記號、記 CRITICAL，
 *      記號落盤才 ACK。
 *   3. 查單核實、但核心沒有安全入口套用到訂單的付款——已歸檔而訂單還在等另一次付款
 *      （open_order）、訂單已由另一筆付款付清（duplicate，含 CAS 前被另一筆搶先）、失敗方向也綁不上而訂單還開著、訂單狀態不支援、
 *      核心以其他原因拒絕（unattributed）——在付款明細的 ecpay_late_paid 留記錄，並在同一次寫入加訂單備註（核心 with_note()），
 *      用訂單狀態釘 CAS；落盤才回 recorded（ACK），並記 CRITICAL。訂單狀態不變、不自動退款。
 *   已付款訂單的 duplicate 只在訂單列記著付清的另一筆時成立，訂單列沒有值＝possible_duplicate
 *   （CRITICAL 寫可能重複付款）；已結束訂單只有確定重複付款（已退款＋訂單列別筆）才寫重複付款；核心已寫備註時外掛只加補充說明；
 *   核心沒有認領店家通知時外掛備註後面接一句店家信沒寄出的說明並記 error，照樣 ACK（判準與備註和站內付共用 EcpgSettlement 的公開方法）。
 *   不 ACK（HTTP 500，讓綠界重送）只剩：查單結果不明或還沒付款（unverified，0|Verification Pending）；沒帶 TradeNo、查單與通知
 *   不符、核心判 stale（CAS 落敗，重送會改走已歸檔）（unapplied）；核心可重試的錯誤、記號或記錄沒落盤（persist_failed）。
 *   重送：記號或記錄已落盤的同一筆，或訂單已付款而且訂單列記的就是這一筆，不再查單，直接 ACK。
 *   站內付訂單（目前付款嘗試是站內付）不在這裡處理：零寫入、ACK，交給站內付自己的回呼與查單。
 *
 * 核心 3.0.6 起（有 YSPaymentLifecycleService::credit_superseded_payment()）：屬於已歸檔付款嘗試的成功付款（查單核實，或延遲通知
 * 帳本證明），訂單還在等付款或已結束時，先交核心入帳（credit_superseded()）：guard 在最新一列上證明送出編號在付款嘗試歷史裡、
 * 身分相符、不是目前那一次（EcpayPaymentAttempt::superseded_credit_guard()）。外掛自己不改訂單狀態。核心入帳＝credited（ACK）；
 * 核心以金額或幣別不符拒絕＝核心已留備註（已結束的另寄店家信），外掛照原本的記號或記錄留證據；核心判已付款＝重讀後照已付款訂單
 * 記錄（重複付款）；核心 stale、不支援、或核心沒有這支＝照上面原本的處理。綁不上目前付款嘗試、沒有歸檔的已結束訂單不交核心入帳
 * （歷史裡找不到這一次，guard 證明不了它屬於已被取代的付款嘗試），照原本的記號處理。
 * 記錄在付款明細的 ecpay_late_paid 裡（這一次新增、並行已寫、或重送時已有）就發 ys_ec_payment_late_success_recorded，
 * 核心以通知認領去重（同一筆只寄一次），紀錄落盤後店家信沒寄成時，下一次重送會補寄。
 *
 * 🔴 log 只寫訂單 ID、訂單狀態、原因代碼、MerchantTradeNo 與 TradeNo（各截 40 字元），不寫卡號片段與授權碼。
 */
final class EcpayLatePaidNotify {
	/** 核心把訂單推成已付款（流程繼續）。可 ACK。 */
	public const OUTCOME_PAID = 'paid';
	/** 已結束訂單：已交核心處理，記號已落盤。可 ACK。 */
	public const OUTCOME_PAID_AFTER_CLOSE = 'paid_after_close';
	/** 同一筆已處理過的重送。可 ACK。 */
	public const OUTCOME_REPLAY = 'replay';
	/** 目前付款嘗試是站內付，零寫入。可 ACK。 */
	public const OUTCOME_ECPG_ORDER = 'ecpg_order';
	/** 查單核實（或延遲通知帳本證明）的付款沒有安全入口套用到訂單：已在付款明細留記錄、寫訂單備註（同一次訂單狀態 CAS）。可 ACK。 */
	public const OUTCOME_RECORDED = 'recorded';
	/** 沒有記到這張訂單，也沒有安全的入口。不 ACK。 */
	public const OUTCOME_UNAPPLIED = 'unapplied';
	/** 查單結果不明或還沒付款。不 ACK。 */
	public const OUTCOME_UNVERIFIED = 'unverified';
	/** 寫不進去或核心回可重試的錯誤。不 ACK。 */
	public const OUTCOME_PERSIST_FAILED = 'persist_failed';
	/** 已被取代的付款嘗試付款成功，核心已入帳（訂單還開著＝記成已付款；已結束＝恢復成已付款）。可 ACK。 */
	public const OUTCOME_CREDITED = 'credited';

	/** payment_detail 裡「已結束訂單收到的晚到付款」記號；只用來讓同一筆的重送不再查單，不是收款權威。 */
	public const MARKER_KEY = 'ecpay_paid_after_close';

	/**
	 * payment_detail 裡「查單核實（或延遲通知帳本證明）、但沒有套用到訂單的晚到付款」記錄（訂單還開著、已由另一筆付清、對不上目前付款）。
	 * 每筆交易一筆：trade_no、amount、source、attempt、kind。同一筆的重送看到它就不再查單；店家看的是同一次寫入的訂單備註。
	 */
	public const RECORD_KEY = 'ecpay_late_paid';

	/** 已歸檔付款嘗試付款成功、訂單還在等另一次付款。 */
	public const KIND_OPEN_ORDER = 'open_order';
	/** 訂單已由另一筆付款付清（重複付款）。 */
	public const KIND_DUPLICATE = 'duplicate';
	/** 訂單已付款，但訂單上的紀錄判不出由哪一筆付清（訂單列沒有值）：可能是重複付款。 */
	public const KIND_POSSIBLE_DUPLICATE = 'possible_duplicate';
	/** 對不上這張訂單目前的付款（失敗方向也綁不上、狀態不支援、核心以其他原因拒絕）。 */
	public const KIND_UNATTRIBUTED = 'unattributed';

	/** 核心 mark_paid 允許的來源狀態。 */
	private const OPEN_STATES = [
		'pending'         => true,
		'offline_payment' => true,
	];

	/** 已付款／履約中的訂單狀態（與 EcpgSettlement 同一組）。 */
	private const PAID_FULFILLMENT_STATES = [
		'processing'    => true,
		'paid'          => true,
		'awaiting_ship' => true,
		'shipping'      => true,
		'shipped'       => true,
		'completed'     => true,
	];

	private const VERIFIED = 'verified';

	/** 記號與記錄的 attempt 欄：屬於已歸檔的付款嘗試。 */
	private const ATTEMPT_ARCHIVED = 'archived_attempt';
	/** 記號與記錄的 attempt 欄：綁不上目前付款嘗試的成功方向。 */
	private const ATTEMPT_UNBOUND = 'attempt_unbound';
	/** 記號的 attempt 欄：屬於目前付款嘗試（成功方向綁得上），核心以訂單已結束拒絕。 */
	private const ATTEMPT_CURRENT = 'current_attempt';

	/** 這個結果能不能回 1|OK。 */
	public static function may_ack( string $outcome ): bool {
		return in_array( $outcome, [ self::OUTCOME_PAID, self::OUTCOME_PAID_AFTER_CLOSE, self::OUTCOME_REPLAY, self::OUTCOME_ECPG_ORDER, self::OUTCOME_RECORDED, self::OUTCOME_CREDITED ], true );
	}

	/**
	 * @param array<string,mixed>  $detail_now 控制器進來時讀到的付款明細
	 * @param array<string,string> $params     已驗章、回報付款成功的通知
	 * @param callable(string):array{0:object,1:array<string,scalar>} $payload 依閘道代號回傳交給核心 mark_paid 的付款明細 DTO
	 *        與證據欄位（gwsr、分期／紅利），與一般成功通知同一份
	 */
	public static function settle(
		object $order,
		array $detail_now,
		array $params,
		string $merchant_id,
		string $environment,
		bool $archived,
		callable $payload
	): string {
		$order_id   = (int) ( $order->id ?? 0 );
		$mtn        = (string) ( $params['MerchantTradeNo'] ?? '' );
		$amount_raw = (string) ( $params['TradeAmt'] ?? '' );
		$amount     = 1 === preg_match( '/^[1-9][0-9]*$/D', $amount_raw ) ? (int) $amount_raw : 0;
		$trade_no   = trim( sanitize_text_field( (string) ( $params['TradeNo'] ?? '' ) ) );
		$status     = (string) ( $order->status ?? '' );
		$closed     = EcpgSettlement::closed_unpaid_states();

		$claim = null;
		if ( ! $archived ) {
			$order_gateway = is_string( $order->gateway_id ?? null ) && '' !== $order->gateway_id
				? (string) $order->gateway_id
				: (string) ( $order->payment_method ?? '' );
			if ( EcpgOrderContext::GATEWAY_ID === $order_gateway ) {
				return self::OUTCOME_ECPG_ORDER;
			}
			// 派送收尾成失敗之後，callback_claim 只放行失敗方向；用它確認這份通知仍屬於目前付款嘗試（MerchantTradeNo、
			// 金額、商店代號、環境、付款嘗試與派送都相符）。下面交核心 mark_paid 也帶同一個 guard，核心在 CAS 內再驗一次。
			$claim = EcpayPaymentAttempt::callback_claim( $order, $detail_now, $mtn, $amount, $merchant_id, $environment, EcpayPaymentAttempt::ACTION_FAILURE );
			if ( null !== $claim && EcpgOrderContext::GATEWAY_ID === (string) ( $claim['gateway_id'] ?? '' ) ) {
				return self::OUTCOME_ECPG_ORDER;
			}
		}
		if ( '' === $trade_no ) {
			return self::unapplied( $order_id, $status, $mtn, '', $archived, 'trade_no_missing', $amount_raw );
		}
		// 同一筆交易已經落盤過（已結束訂單的記號，或下面「已記錄」那一種的記錄）＝重送：不再查單、不再寫，直接 ACK。
		if ( self::marker_recorded( $detail_now, $trade_no ) ) {
			return self::replay( $order_id, $detail_now, $trade_no );
		}
		// 訂單已付款、訂單列記的就是這一筆：已由這一筆付清（第 1 種推成已付款之後的重送）。訂單列的 gateway_trade_no
		// 只由已付款的 CAS 寫（一般綠界通知的失敗轉移不寫這一欄）。
		$paid_state = isset( self::PAID_FULFILLMENT_STATES[ $status ] );
		if ( $paid_state && self::stored_trade_no_equals( $order, $trade_no ) ) {
			return self::paid_replay( $order_id, $detail_now );
		}

		// 已結束訂單（已歸檔，或失敗方向也綁不上而沒有 guard 可以交 mark_paid）：交核心公開的已結束訂單收款通知，再留記號。
		if ( isset( $closed[ $status ] ) && ( $archived || null === $claim ) ) {
			$verified = self::verify_with_provider( $order_id, $status, $mtn, $amount, $trade_no, $archived );
			if ( self::VERIFIED !== $verified ) {
				return $verified;
			}
			// 已歸檔付款嘗試的付款：查單核實後先交核心入帳（恢復成已付款）；核心沒有入口或判 stale、不支援才照原本留記號。
			$credited = $archived
				? self::credit_superseded( $order, $status, $detail_now, $mtn, $trade_no, $amount, $merchant_id, $environment, $payload, EcpgSettlement::VERIFIED_BY_QUERY )
				: null;
			if ( null !== $credited ) {
				return $credited;
			}
			self::notify_core_paid_after_close( $order_id, $mtn, $trade_no, $amount );
			return self::record_marker( $order, $status, $mtn, $trade_no, $amount, $archived ? self::ATTEMPT_ARCHIVED : self::ATTEMPT_UNBOUND, EcpgSettlement::VERIFIED_BY_QUERY );
		}
		// 沒有安全入口套用到訂單的付款（已歸檔而訂單還開著或已付款、訂單已由另一筆付清、
		// 失敗方向也綁不上、狀態不支援），查單核實後在付款明細留記錄並寫訂單備註（同一次訂單狀態 CAS），落盤才 ACK。
		if ( $archived || null === $claim || $paid_state || ( ! isset( self::OPEN_STATES[ $status ] ) && ! isset( $closed[ $status ] ) ) ) {
			$verified = self::verify_with_provider( $order_id, $status, $mtn, $amount, $trade_no, $archived );
			if ( self::VERIFIED !== $verified ) {
				return $verified;
			}
			if ( $paid_state ) {
				$kind = self::paid_kind( $order, $trade_no );
				return self::record_late_payment( $order, $status, $mtn, $trade_no, $amount, $archived, $kind, self::paid_reason( $kind, $archived ), EcpgSettlement::VERIFIED_BY_QUERY );
			}
			if ( $archived && isset( self::OPEN_STATES[ $status ] ) ) {
				// 訂單還在等另一次付款：先交核心入帳（進行中的那一次作廢）；核心沒有入口或判 stale、不支援才照原本留 open_order 記錄。
				$credited = self::credit_superseded( $order, $status, $detail_now, $mtn, $trade_no, $amount, $merchant_id, $environment, $payload, EcpgSettlement::VERIFIED_BY_QUERY );
				if ( null !== $credited ) {
					return $credited;
				}
				return self::record_late_payment( $order, $status, $mtn, $trade_no, $amount, true, self::KIND_OPEN_ORDER, 'order_open_with_another_attempt', EcpgSettlement::VERIFIED_BY_QUERY );
			}
			return self::record_late_payment( $order, $status, $mtn, $trade_no, $amount, $archived, self::KIND_UNATTRIBUTED, null === $claim && ! $archived ? 'attempt_unbound' : 'order_state_unsupported', EcpgSettlement::VERIFIED_BY_QUERY );
		}

		$verified = self::verify_with_provider( $order_id, $status, $mtn, $amount, $trade_no, false );
		if ( self::VERIFIED !== $verified ) {
			return $verified;
		}

		$built  = $payload( (string) ( $claim['gateway_id'] ?? '' ) );
		$detail = is_array( $built ) ? ( $built[0] ?? null ) : null;
		$fields = is_array( $built ) && is_array( $built[1] ?? null ) ? $built[1] : [];
		if ( ! is_object( $detail ) ) {
			return self::OUTCOME_PERSIST_FAILED;
		}
		$transition = YSPaymentLifecycleService::mark_paid(
			$order_id,
			$detail,
			'webhook_ecpay_notify_late',
			EcpayPaymentAttempt::callback_guard( $claim ),
			EcpayPaymentAttempt::callback_lifecycle_options(
				$claim,
				EcpayPaymentAttempt::callback_detail_patch( $claim, $fields ),
				[ 'gateway_trade_no' => $trade_no ]
			)
		);
		$transition = is_array( $transition ) ? $transition : [];
		if ( ! empty( $transition['success'] ) ) {
			YSLogger::warning( 'ecpay', '綠界通知晚到的付款（派送已收尾成失敗）已交核心標成已付款，流程繼續', [
				'order_id' => $order_id,
				'from'     => (string) ( $transition['from'] ?? $status ),
			] );
			return self::OUTCOME_PAID;
		}
		if ( 'stale' === (string) ( $transition['outcome'] ?? '' ) ) {
			return self::unapplied( $order_id, $status, $mtn, $trade_no, false, 'attempt_stale' );
		}
		if ( ! empty( $transition['retryable'] ) ) {
			YSLogger::error( 'ecpay', 'CRITICAL: 綠界通知晚到的付款交核心時寫入失敗，拒絕 ACK 以觸發綠界重送', [
				'order_id' => $order_id,
				'status'   => $status,
			] );
			return self::OUTCOME_PERSIST_FAILED;
		}
		$from = is_string( $transition['from'] ?? null ) ? (string) $transition['from'] : $status;
		if ( isset( $closed[ $from ] ) ) {
			return self::record_marker( $order, $from, $mtn, $trade_no, $amount, self::ATTEMPT_UNBOUND, EcpgSettlement::VERIFIED_BY_QUERY );
		}
		if ( isset( self::PAID_FULFILLMENT_STATES[ $from ] ) ) {
			// CAS 前另一條路先把訂單推成已付款：只有訂單列記的就是這一筆才算已處理；否則是重複付款，記錄時釘重讀到的狀態。
			YSOrder::forget( $order_id );
			$fresh = YSOrder::find( $order_id );
			if ( ! is_object( $fresh ) ) {
				return self::OUTCOME_PERSIST_FAILED;
			}
			if ( self::stored_trade_no_equals( $fresh, $trade_no ) ) {
				return self::OUTCOME_REPLAY;
			}
			$kind = self::paid_kind( $fresh, $trade_no );
			return self::record_late_payment( $fresh, (string) ( $fresh->status ?? $from ), $mtn, $trade_no, $amount, false, $kind, self::paid_reason( $kind, false ), EcpgSettlement::VERIFIED_BY_QUERY );
		}
		// 核心以其他原因拒絕（不是 stale、不是可重試）：付款已查單核實，留記錄與訂單備註交人工，釘核心回報的狀態。
		return self::record_late_payment( $order, $from, $mtn, $trade_no, $amount, false, self::KIND_UNATTRIBUTED, 'core_refused', EcpgSettlement::VERIFIED_BY_QUERY );
	}

	/**
	 * 一般綠界成功通知綁得上目前付款嘗試，核心 mark_paid 以訂單已結束、
	 * 未付款拒絕（不可重試，$from 是核心回報的狀態）。以前直接 ACK，外掛沒有記號、備註與提示。
	 * 這裡改走外掛的已結束記號流程（同 settle() 裡核心拒絕、訂單已結束的那一段）：
	 *   - 同一筆交易的記號或記錄已在＝重送：不寫、不記 log，回 replay（ACK）。
	 *   - 否則交核心公開的已結束訂單收款通知（冪等；核心擋下 mark_paid 時通常已自己通知過，不會重寄；核心對不出是續約的哪一期、
	 *     已記成擋下的款時不交，交了同一筆款會再記一次、再寄一封），再留記號
	 *     （attempt＝current_attempt）、外掛備註（核心已寫就只加補充說明）、CRITICAL；這一次寫下記號而核心沒有認領店家通知＝備註後面
	 *     接一句店家信沒寄出的說明、記 error（信沒寄出不回 500）。記號落盤回 paid_after_close（ACK），沒落盤回 persist_failed（500，綠界重送）。
	 * 不查單：通知已驗章，MerchantTradeNo、金額、商店代號、環境、付款嘗試都已由 callback_claim 綁定（與核心 mark_paid 用的同一個）。
	 *
	 * @param array<string,string> $params 已驗章、回報付款成功的通知
	 */
	public static function record_refused_closed( object $order, string $from, array $params, string $trade_no, int $amount ): string {
		$order_id = (int) ( $order->id ?? 0 );
		$mtn      = (string) ( $params['MerchantTradeNo'] ?? '' );
		if ( '' === $trade_no || $amount <= 0 || ! isset( EcpgSettlement::closed_unpaid_states()[ $from ] ) ) {
			return self::unapplied( $order_id, $from, $mtn, $trade_no, false, 'refused_closed_input' );
		}
		$detail = OrderPaymentDetail::read( $order_id );
		if ( null === $detail ) {
			return self::OUTCOME_PERSIST_FAILED;
		}
		if ( self::marker_recorded( $detail, $trade_no ) ) {
			return self::replay( $order_id, $detail, $trade_no );
		}
		if ( ! EcpgSettlement::core_blocked_unidentified( OrderPaymentDetail::read( $order_id ) ?? [], $trade_no ) ) {
			self::notify_core_paid_after_close( $order_id, $mtn, $trade_no, $amount );
		}
		return self::record_marker( $order, $from, $mtn, $trade_no, $amount, self::ATTEMPT_CURRENT, EcpgSettlement::VERIFIED_BY_CURRENT_ATTEMPT );
	}

	/**
	 * 已歸檔付款嘗試的成功通知由延遲通知帳本收下（paid_manual，例如
	 * ATM／超商這類有離線繳費憑據的前手；或同一個前手已收款之後另一筆成功，divergent_after_paid），呼叫端已用
	 * EcpayPaymentAttempt::historical_paid_notice_claim() 從已落盤的帳本證明這一筆。以前只記 warning 就 ACK，沒有訂單備註、沒有 CRITICAL。
	 * 這裡改用與 settle() 已歸檔的分流相同的語意：
	 *   - 同一筆交易的記號或記錄已在＝重送：不寫、不記 log，回 replay。
	 *   - 訂單已結束、未付款：交核心公開的已結束訂單收款通知，再留記號（attempt＝archived_attempt）、外掛備註、CRITICAL，信沒寄出照樣 ACK＋提示。
	 *   - 訂單已付款或履約中：訂單列記的就是這一筆＝replay；否則照 paid_kind() 留 duplicate／possible_duplicate 記錄、訂單備註與 CRITICAL。
	 *   - 訂單還在等付款：open_order；其他狀態：unattributed。
	 * 重複付款的判準照外掛自己的（已結束：closed_paid_by()；已付款：paid_kind()），不採帳本的 divergent_after_paid 旗標。
	 * 不查單：延遲帳本收下的是已驗章、已對過那次付款嘗試建單事實的通知，帳本本身就是收款憑據。寫好回可 ACK 的結果，沒寫好回 persist_failed。
	 * 核心 3.0.6 起，訂單已結束或還在等付款時先交核心入帳（credit_superseded()，guard 同 settle()），核心沒有入口或判 stale、
	 * 不支援才照上面原本的處理。$merchant_id／$environment 是驗章用的那一組，$payload 同 settle()；沒給 $payload＝不交核心入帳。
	 *
	 * @param array<string,string> $params 已驗章、回報付款成功的通知
	 * @param null|callable(string):array{0:object,1:array<string,scalar>} $payload
	 */
	public static function record_historical_paid(
		object $order,
		array $params,
		string $trade_no,
		int $amount,
		string $merchant_id = '',
		string $environment = '',
		?callable $payload = null
	): string {
		$order_id = (int) ( $order->id ?? 0 );
		$mtn      = (string) ( $params['MerchantTradeNo'] ?? '' );
		$status   = (string) ( $order->status ?? '' );
		if ( '' === $trade_no || $amount <= 0 ) {
			return self::unapplied( $order_id, $status, $mtn, $trade_no, true, 'historical_input' );
		}
		$detail = OrderPaymentDetail::read( $order_id );
		if ( null === $detail ) {
			return self::OUTCOME_PERSIST_FAILED;
		}
		if ( self::marker_recorded( $detail, $trade_no ) ) {
			return self::replay( $order_id, $detail, $trade_no );
		}
		if ( isset( EcpgSettlement::closed_unpaid_states()[ $status ] ) || isset( self::OPEN_STATES[ $status ] ) ) {
			$credited = self::credit_superseded( $order, $status, $detail, $mtn, $trade_no, $amount, $merchant_id, $environment, $payload, EcpgSettlement::VERIFIED_BY_LATE_LEDGER );
			if ( null !== $credited ) {
				return $credited;
			}
		}
		if ( isset( EcpgSettlement::closed_unpaid_states()[ $status ] ) ) {
			self::notify_core_paid_after_close( $order_id, $mtn, $trade_no, $amount );
			return self::record_marker( $order, $status, $mtn, $trade_no, $amount, self::ATTEMPT_ARCHIVED, EcpgSettlement::VERIFIED_BY_LATE_LEDGER );
		}
		if ( isset( self::PAID_FULFILLMENT_STATES[ $status ] ) ) {
			if ( self::stored_trade_no_equals( $order, $trade_no ) ) {
				return self::paid_replay( $order_id, $detail );
			}
			$kind = self::paid_kind( $order, $trade_no );
			return self::record_late_payment( $order, $status, $mtn, $trade_no, $amount, true, $kind, self::paid_reason( $kind, true ), EcpgSettlement::VERIFIED_BY_LATE_LEDGER );
		}
		if ( isset( self::OPEN_STATES[ $status ] ) ) {
			return self::record_late_payment( $order, $status, $mtn, $trade_no, $amount, true, self::KIND_OPEN_ORDER, 'order_open_with_another_attempt', EcpgSettlement::VERIFIED_BY_LATE_LEDGER );
		}
		return self::record_late_payment( $order, $status, $mtn, $trade_no, $amount, true, self::KIND_UNATTRIBUTED, 'order_state_unsupported', EcpgSettlement::VERIFIED_BY_LATE_LEDGER );
	}

	/**
	 * 向綠界查單核實晚到的成功通知（QueryTradeInfo；回應要過 CheckMacValue，MerchantID／MerchantTradeNo 要與請求相同，
	 * 見 EcpayPaymentClient::query_trade()）。TradeStatus 要是 1、TradeAmt 等於通知的金額、TradeNo 等於通知的 TradeNo。
	 */
	private static function verify_with_provider( int $order_id, string $status, string $mtn, int $amount, string $trade_no, bool $archived ): string {
		$result = ( new EcpayPaymentClient() )->query_trade( $mtn );
		$data   = is_array( $result['data'] ?? null ) ? $result['data'] : [];
		if ( empty( $result['success'] ) ) {
			YSLogger::warning( 'ecpay', '綠界通知晚到的付款查單結果不明，不變更訂單，等待綠界重送', [
				'order_id' => $order_id,
				'status'   => $status,
				'attempt'  => $archived ? 'archived_attempt' : 'attempt_unbound',
			] );
			return self::OUTCOME_UNVERIFIED;
		}
		if ( '1' !== (string) ( $data['TradeStatus'] ?? '' ) ) {
			YSLogger::warning( 'ecpay', '綠界通知晚到的付款回報已付款，但查單尚未付款，不變更訂單，等待綠界重送', [
				'order_id' => $order_id,
				'status'   => $status,
				'attempt'  => $archived ? 'archived_attempt' : 'attempt_unbound',
			] );
			return self::OUTCOME_UNVERIFIED;
		}
		$query_amount = (string) ( $data['TradeAmt'] ?? '' );
		$query_trade  = trim( (string) ( $data['TradeNo'] ?? '' ) );
		if ( 1 !== preg_match( '/^[1-9][0-9]*$/D', $query_amount )
			|| (int) $query_amount !== $amount
			|| '' === $query_trade
			|| ! hash_equals( $query_trade, $trade_no ) ) {
			return self::unapplied( $order_id, $status, $mtn, $trade_no, $archived, 'provider_query_mismatch', (string) $amount );
		}
		return self::VERIFIED;
	}

	/**
	 * 已歸檔付款嘗試的付款成功（查單核實或延遲通知帳本證明）、訂單還在等付款或已結束：交核心入帳（核心 3.0.6
	 * credit_superseded_payment()）。回 null＝沒有交核心，或核心不收，呼叫端照原本的處理。外掛自己不改訂單狀態。
	 *
	 * 不交（回 null）：沒有 $payload、核心沒有這支、付款嘗試歷史證明不了這一次（EcpayPaymentAttempt::superseded_credit_claim()）、
	 * 那一次是站內付（站內付自己的回呼處理）、付款明細 DTO 不是核心的型別。
	 * 核心的結果（credit_result）：
	 *   - credited：已入帳，回 credited（ACK）。
	 *   - already_paid：核心讀到訂單已付款（另一筆付款先入帳）。重讀訂單：訂單列就是這一筆＝replay；已付款或履約中＝照已付款訂單
	 *     留記錄（duplicate／possible_duplicate）；都不是＝persist_failed（綠界重送時再判）。
	 *   - duplicate：已結束的訂單先前已收過款，核心不恢復、已通知店家：留記號（不再交核心的已結束訂單收款通知），釘核心回報的狀態。
	 *   - amount_mismatch／currency_mismatch：核心不入帳、已留備註（已結束的另寄店家信）。已結束＝留記號（核心備註與通知認領看核心的
	 *     blocked 紀錄）；還在等付款＝留 open_order 記錄（店家信由記錄的事件寄）；其他狀態＝照原本的處理。
	 *   - stale、unsupported 與其他有 credit_result 的拒絕：回 null，照原本的處理。
	 *   - 沒有 credit_result、outcome 是 idempotent（核心判定同一作業已處理過，例如已付款後取消、不退款的訂單收到原付款的重送，
	 *     closed_receipt_replay）：回 null，照原本的處理（已結束訂單交核心的已結束訂單收款通知並留記號，寫好就 ACK，之後的重送走 replay）。
	 *   - 沒有 credit_result、outcome 是 rejected（例如訂單不存在；重送結果也一樣）：不寫，記 warning，回 replay（ACK）。
	 *   - 其他沒有 credit_result（lost、error、可重試）或丟例外：persist_failed，綠界重送時再判。
	 *
	 * @param array<string,mixed> $detail 進來時讀到的付款明細
	 * @param null|callable(string):array{0:object,1:array<string,scalar>} $payload
	 */
	private static function credit_superseded(
		object $order,
		string $status,
		array $detail,
		string $mtn,
		string $trade_no,
		int $amount,
		string $merchant_id,
		string $environment,
		?callable $payload,
		string $verified_by
	): ?string {
		if ( null === $payload
			|| ! class_exists( YSPaymentLifecycleService::class )
			|| ! method_exists( YSPaymentLifecycleService::class, 'credit_superseded_payment' ) ) {
			return null;
		}
		$claim = EcpayPaymentAttempt::superseded_credit_claim( $order, $detail, $mtn, $amount, $merchant_id, $environment );
		if ( null === $claim || EcpgOrderContext::GATEWAY_ID === $claim['gateway_id'] ) {
			return null;
		}
		$built    = $payload( $claim['gateway_id'] );
		$dto      = is_array( $built ) ? ( $built[0] ?? null ) : null;
		$evidence = is_array( $built ) && is_array( $built[1] ?? null ) ? $built[1] : [];
		if ( ! $dto instanceof YSPaymentDetailDTO ) {
			return null;
		}
		$order_id = (int) ( $order->id ?? 0 );
		$context  = [
			'order_id'          => $order_id,
			'status'            => $status,
			'merchant_trade_no' => substr( $mtn, 0, 40 ),
			'trade_no'          => substr( $trade_no, 0, 40 ),
		];
		try {
			$result = YSPaymentLifecycleService::credit_superseded_payment(
				$order_id,
				$dto,
				'webhook_ecpay_notify_superseded',
				EcpayPaymentAttempt::superseded_credit_guard( $claim ),
				EcpayPaymentAttempt::superseded_credit_spec( $claim, $evidence )
			);
		} catch ( \Throwable $error ) {
			unset( $error );
			YSLogger::error( 'ecpay', 'CRITICAL: 綠界通知晚到的付款（已歸檔付款嘗試）交核心入帳時出錯，拒絕 ACK 以觸發綠界重送', $context );
			return self::OUTCOME_PERSIST_FAILED;
		}
		$result = is_array( $result ) ? $result : [];
		$credit = is_string( $result['credit_result'] ?? null ) ? $result['credit_result'] : '';
		$from   = is_string( $result['from'] ?? null ) && '' !== $result['from'] ? $result['from'] : $status;
		if ( 'credited' === $credit ) {
			YSLogger::info( 'ecpay', '綠界通知晚到的付款屬於已被取代的付款嘗試，已交核心入帳成已付款，流程繼續', $context + [ 'from' => $from ] );
			return self::OUTCOME_CREDITED;
		}
		if ( 'already_paid' === $credit ) {
			// 另一筆付款先入帳：只有訂單列記的就是這一筆才算已處理；否則是重複付款，記錄時釘重讀到的狀態。
			YSOrder::forget( $order_id );
			$fresh = YSOrder::find( $order_id );
			if ( ! is_object( $fresh ) ) {
				return self::OUTCOME_PERSIST_FAILED;
			}
			if ( self::stored_trade_no_equals( $fresh, $trade_no ) ) {
				return self::OUTCOME_REPLAY;
			}
			$fresh_status = (string) ( $fresh->status ?? '' );
			if ( ! isset( self::PAID_FULFILLMENT_STATES[ $fresh_status ] ) ) {
				YSLogger::error( 'ecpay', 'CRITICAL: 核心回報訂單已付款，但重讀訂單不是已付款，拒絕 ACK 以觸發綠界重送', $context + [ 'fresh_status' => $fresh_status ] );
				return self::OUTCOME_PERSIST_FAILED;
			}
			$kind = self::paid_kind( $fresh, $trade_no );
			return self::record_late_payment( $fresh, $fresh_status, $mtn, $trade_no, $amount, true, $kind, self::paid_reason( $kind, true ), $verified_by );
		}
		if ( 'duplicate' === $credit ) {
			// 核心已通知店家（關單前已收過款）：只留記號與外掛備註，不再交核心的已結束訂單收款通知。
			return self::record_marker( $order, $from, $mtn, $trade_no, $amount, self::ATTEMPT_ARCHIVED, $verified_by );
		}
		if ( 'amount_mismatch' === $credit || 'currency_mismatch' === $credit ) {
			if ( isset( EcpgSettlement::closed_unpaid_states()[ $from ] ) ) {
				return self::record_marker( $order, $from, $mtn, $trade_no, $amount, self::ATTEMPT_ARCHIVED, $verified_by, true );
			}
			if ( isset( self::OPEN_STATES[ $from ] ) ) {
				return self::record_late_payment( $order, $from, $mtn, $trade_no, $amount, true, self::KIND_OPEN_ORDER, $credit, $verified_by );
			}
			return null;
		}
		if ( '' !== $credit ) {
			return null;
		}
		$outcome = is_string( $result['outcome'] ?? null ) ? $result['outcome'] : '';
		if ( 'idempotent' === $outcome ) {
			// 核心判定同一作業已處理過（例如已付款後取消、不退款的訂單收到原付款的重送，closed_receipt_replay），沒有寫入：
			// 交回原本的處理（已結束訂單交核心的已結束訂單收款通知並留記號，寫好就 ACK，之後的重送走 replay）。
			return null;
		}
		if ( 'rejected' === $outcome ) {
			// 核心以其他原因拒絕（例如訂單不存在），沒有寫入；重送結果也一樣，不寫、回可 ACK 的結果，留 warning 給店家核對。
			YSLogger::warning( 'ecpay', '綠界通知晚到的付款（已歸檔付款嘗試）交核心入帳被拒絕，沒有入帳；已回覆綠界收到，請到綠界後台核對這筆款項', $context + [
				'from'    => $from,
				'outcome' => $outcome,
			] );
			return self::OUTCOME_REPLAY;
		}
		YSLogger::error( 'ecpay', 'CRITICAL: 綠界通知晚到的付款（已歸檔付款嘗試）交核心入帳沒有結果，拒絕 ACK 以觸發綠界重送', $context + [
			'outcome' => $outcome,
		] );
		return self::OUTCOME_PERSIST_FAILED;
	}

	/**
	 * 已結束訂單收到的晚到付款（已歸檔付款嘗試、綁不上目前付款嘗試的成功方向，或核心以訂單已結束拒絕的目前付款嘗試）交核心公開的
	 * 已結束訂單收款通知（店家通知、訂單備註、收款事實，同一筆交易一次）。
	 * 核心 2.69.9 以前沒有這支：只留記號與 CRITICAL（同站內付對舊核心的處理）。
	 * 核心的回傳值只表示「這一次有沒有寫入並寄出」（已通知過也是 false），不能當落盤訊號，所以不看。
	 */
	private static function notify_core_paid_after_close( int $order_id, string $mtn, string $trade_no, int $amount ): void {
		if ( ! class_exists( YSPaymentSettlementPolicy::class )
			|| ! method_exists( YSPaymentSettlementPolicy::class, 'notify_paid_after_close' ) ) {
			return;
		}
		try {
			YSPaymentSettlementPolicy::notify_paid_after_close( $order_id, 'payment', $trade_no, [
				'trade_no'        => $trade_no,
				'mer_trade_no'    => $mtn,
				'paid_amount'     => (string) $amount,
				'paid_amount_raw' => (string) $amount,
			] );
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * 已結束訂單收到的晚到付款：在 payment_detail 留一筆記號（同一筆交易一筆），用訂單狀態釘住 CAS；記號沒落盤就不 ACK。
	 * $status 是核心拒絕時回報的訂單狀態（或進來時讀到的狀態）。CRITICAL 寫不寫重複付款見下面。
	 *
	 * 核心的備註照舊（核心的文字沒有金額、綠界訂單編號與重複付款字樣，列核心待辦），這裡在留記號的
	 * 同一次寫入另加一則外掛自己的訂單備註（綠界訂單編號、交易編號、金額）。記號已在就不再加備註。
	 *
	 * 重複付款、備註與店家信（與站內付共用 EcpgSettlement 的公開判準）：
	 *   - 只有確定重複付款才寫重複付款（備註與 CRITICAL 一致）：訂單已退款、訂單列記著另一筆交易（一般綠界通知的訂單列只由已付款的
	 *     CAS 寫，見 settle()，所以那一筆付過款），見 EcpgSettlement::closed_paid_by()。已取消、已關閉、訂單列沒有值、訂單列就是這一筆
	 *     都不算，備註只寫事實。
	 *   - 核心已為這一筆寫過備註＝外掛只加一則補充說明（EcpgSettlement::closed_payment_note()）。
	 *   - 記號寫好就 ACK；這一次是我們寫下記號、而核心沒有認領店家通知＝外掛那一則備註後面接一句店家信沒寄出的說明
	 *     （EcpgSettlement::mail_not_sent_note()，同一次寫入；原因在寫備註前查一次，CAS 重跑沿用），寫好後記 error
	 *     （EcpgSettlement::report_mail_not_sent()）。不做後台全頁提示。
	 * 這句說明只在核心刻意不通知（把這一筆當成訂單原付款的重送）時免除，照核心的條件判
	 * （EcpgSettlement::core_skips_original_payment_replay()；一般綠界的訂單列只由已付款的 CAS 寫，傳 true）；這時外掛備註寫明是原付款的
	 * 再次通知。這時 log 記 info（同一筆付款重送、無需處理），不記 CRITICAL。
	 * $blocked＝核心入帳以金額或幣別不符拒絕（credit_superseded()）：核心的備註與店家信走它的 blocked 紀錄，核心是否已寫備註、已認領
	 * 店家信改看那一份（EcpgSettlement::core_noted_blocked_payment()、core_claimed_blocked_payment()）。沒有帶 $blocked、核心卻只留了
	 * blocked 紀錄（續約單對不出是哪一期）也看那一份；店家信已認領的話，那一則備註寫了原因、交易編號與金額，外掛只留記號，不加備註。
	 */
	private static function record_marker( object $order, string $status, string $mtn, string $trade_no, int $amount, string $attempt, string $verified_by, bool $blocked = false ): string {
		$order_id        = (int) ( $order->id ?? 0 );
		$paid_by         = EcpgSettlement::closed_paid_by( $order, $status, $trade_no, true );
		$original_replay = EcpgSettlement::core_skips_original_payment_replay( $order, $trade_no, true );
		// 店家信沒寄出的原因（null＝這一次沒有寫下記號，或核心已認領、刻意不通知）；$reason_cache 讓 CAS 重跑不再查範本。
		$mail_reason  = null;
		$reason_cache = null;
		$write        = OrderPaymentDetail::mutate(
			$order_id,
			static function ( array $detail ) use ( $mtn, $trade_no, $amount, $attempt, $paid_by, $original_replay, $verified_by, $blocked, &$mail_reason, &$reason_cache ): ?array {
				$mail_reason  = null;
				$in_blocked   = $blocked || EcpgSettlement::core_only_blocked( $detail, $trade_no );
				$core_claimed = $in_blocked
					? EcpgSettlement::core_claimed_blocked_payment( $detail, $trade_no )
					: EcpgSettlement::core_claimed_paid_after_close( $detail, $trade_no );
				if ( self::marker_recorded( $detail, $trade_no ) ) {
					return $detail;
				}
				$ledger = $detail[ self::MARKER_KEY ] ?? [];
				if ( ! is_array( $ledger ) || ! array_is_list( $ledger ) ) {
					return null; // 讀不懂的記號不覆寫，也不加備註。
				}
				$ledger[] = [
					'trade_no' => $trade_no,
					'amount'   => $amount,
					'source'   => 'ecpay_notify',
					'attempt'  => $attempt,
				];
				$detail[ self::MARKER_KEY ] = $ledger;
				if ( $in_blocked && ! $blocked && $core_claimed ) {
					return $detail;
				}
				$core_noted = $in_blocked
					? EcpgSettlement::core_noted_blocked_payment( $detail, $trade_no )
					: EcpgSettlement::core_noted_paid_after_close( $detail, $trade_no );
				$note = EcpgSettlement::closed_payment_note( $mtn, $trade_no, $amount, $paid_by, $core_noted, $original_replay, $verified_by );
				if ( ! $core_claimed && ! $original_replay ) {
					// 核心沒有為這一筆認領店家信＝店家信沒寄出：說明接在同一則外掛備註後面（不另做後台提示）。
					$reason_cache ??= EcpgSettlement::mail_not_sent_reason();
					$mail_reason    = $reason_cache;
					$note          .= EcpgSettlement::mail_not_sent_note( $mail_reason );
				}
				return self::with_order_note( $detail, $note );
			},
			null,
			true,
			[],
			$status
		);
		if ( ! $write->is_persisted() ) {
			YSLogger::error( 'ecpay', 'CRITICAL: 綠界通知晚到的付款（訂單已結束）記錄沒有寫入，要求重送', [
				'order_id' => $order_id,
				'status'   => $status,
				'attempt'  => $attempt,
			] );
			return self::OUTCOME_PERSIST_FAILED;
		}

		$context = [
			'order_id'          => $order_id,
			'status'            => $status,
			'attempt'           => $attempt,
			'merchant_trade_no' => substr( $mtn, 0, 40 ),
			'trade_no'          => substr( $trade_no, 0, 40 ),
		];
		if ( $original_replay ) {
			// 核心刻意不通知的原付款重送是核心預期的重送，店家不用做事：記 info，不記 CRITICAL、
			// 不寫人工處理（同站內付 EcpgSettlement::record_paid_after_close()）。
			// 這一次有查單才寫查單確認；沒有查單的路寫實際做過的驗證（EcpgSettlement::verification_phrase()）。
			YSLogger::info( 'ecpay', EcpgSettlement::VERIFIED_BY_QUERY === $verified_by
				? '綠界通知晚到的付款：訂單已結束，同一筆付款重送；已查單確認就是訂單記錄的原付款，不是新的款項，無需處理'
				: '綠界通知晚到的付款：訂單已結束，同一筆付款重送；' . EcpgSettlement::verification_phrase( $verified_by ) . '，交易編號就是訂單記錄的原付款，不是新的款項，無需處理', $context );
		} else {
			YSLogger::error( 'ecpay', '' !== $paid_by
				? 'CRITICAL: 綠界通知晚到的付款：訂單已結束，而且之前已有另一筆付款（重複付款）；訂單沒有改回已付款、不會自動退款，請到綠界後台核對並人工退款或處理'
				: 'CRITICAL: 綠界通知晚到的付款：訂單已結束；訂單沒有改回已付款、不會自動退款，請到綠界後台核對並人工處理', $context );
		}
		if ( null !== $mail_reason ) {
			EcpgSettlement::report_mail_not_sent( $order, $status, $mtn, $trade_no, 'ecpay_notify', $mail_reason );
		}
		return self::OUTCOME_PAID_AFTER_CLOSE;
	}

	/**
	 * 沒有安全入口套用到訂單的晚到付款，來源有兩種：settle() 向綠界查單核實後的付款，或延遲通知帳本收下的成功款
	 * （record_historical_paid()，不查單）。在 payment_detail 的 RECORD_KEY 留一筆
	 * 記錄，並在同一次寫入加一則訂單備註（核心 YSPaymentSettlementPolicy::with_note()，就是核心「已結束訂單收到付款」寫訂單
	 * 備註用的那一支；訂單頁的時間軸會顯示 payment_detail.notes）。用訂單狀態釘住 CAS（$status 是進來時讀到的、核心回報的、
	 * 或重讀到的狀態）。沒落盤就不 ACK；落盤後記 CRITICAL、回 recorded（ACK）。訂單狀態不變、不自動退款。
	 * 備註與 CRITICAL 寫的驗證措辭由 $verified_by 決定（EcpgSettlement::verification_phrase()）：這一次有查單才寫查單確認。
	 * 寫入落盤、而且這一筆在 RECORD_KEY 裡（這一次新增，或並行的同一筆已記好）就通知核心寄店家信（核心以通知認領去重）；
	 * 只有已結束訂單的記號（MARKER_KEY）時不通知（那一種的店家信由核心的已結束訂單收款通知寄）。店家可從信件或訂單備註取得核對資料，
	 * 退款在綠界後台處理。
	 */
	private static function record_late_payment( object $order, string $status, string $mtn, string $trade_no, int $amount, bool $archived, string $kind, string $reason, string $verified_by ): string {
		$order_id    = (int) ( $order->id ?? 0 );
		$attempt     = $archived ? 'archived_attempt' : 'attempt_unbound';
		$note        = self::late_payment_note( $kind, $mtn, $trade_no, $amount, $verified_by );
		$detected_at = time();
		$present     = false;
		$write       = OrderPaymentDetail::mutate(
			$order_id,
			static function ( array $detail ) use ( $mtn, $trade_no, $amount, $attempt, $kind, $note, $detected_at, &$present ): ?array {
				$present = self::record_present( $detail, $trade_no );
				if ( self::marker_recorded( $detail, $trade_no ) ) {
					return $detail;
				}
				$ledger = $detail[ self::RECORD_KEY ] ?? [];
				if ( ! is_array( $ledger ) || ! array_is_list( $ledger ) ) {
					return null; // 讀不懂的記錄不覆寫，也不加備註。
				}
				$ledger[] = [
					'trade_no'     => $trade_no,
					'amount'       => $amount,
					'source'       => 'ecpay_notify',
					'attempt'      => $attempt,
					'kind'         => $kind,
					'mer_trade_no' => $mtn,
					'detected_at'  => $detected_at,
				];
				$detail[ self::RECORD_KEY ] = $ledger;
				$present = true;
				return self::with_order_note( $detail, $note );
			},
			null,
			true,
			[],
			$status
		);
		if ( ! $write->is_persisted() ) {
			YSLogger::error( 'ecpay', 'CRITICAL: 綠界通知晚到的付款記錄與訂單備註沒有寫入，要求重送', [
				'order_id' => $order_id,
				'status'   => $status,
				'attempt'  => $attempt,
			] );
			return self::OUTCOME_PERSIST_FAILED;
		}

		if ( $present ) {
			self::announce_late_success( $order_id );
		}

		// CRITICAL 與訂單備註一致——duplicate 寫重複付款，possible_duplicate 寫可能重複付款。
		// 這一次有查單才寫查單確認；沒有查單的路寫實際做過的驗證（EcpgSettlement::verification_phrase()）。
		$queried = EcpgSettlement::VERIFIED_BY_QUERY === $verified_by;
		$checked = $queried ? '已查單確認並在訂單留下備註' : EcpgSettlement::verification_phrase( $verified_by ) . '；已在訂單留下備註';
		if ( self::KIND_DUPLICATE === $kind ) {
			$message = 'CRITICAL: 綠界通知晚到的付款：訂單已由另一筆付款付清（重複付款）；' . $checked . '，訂單沒有改變、不會自動退款，請到綠界後台核對並退款';
		} elseif ( self::KIND_POSSIBLE_DUPLICATE === $kind ) {
			$message = 'CRITICAL: 綠界通知晚到的付款：訂單已付款，判斷不出由哪一筆付清（可能重複付款）；' . $checked . '，訂單沒有改變、不會自動退款，請到綠界後台核對，確認是重複付款再退款';
		} else {
			$message = 'CRITICAL: 綠界通知晚到的付款' . ( $queried ? '已查單確認' : '：' . EcpgSettlement::verification_phrase( $verified_by ) )
				. '，但沒有安全的方式套用到這張訂單；已在訂單留下備註，訂單沒有改變、不會自動退款，請到綠界後台核對並人工處理';
		}
		YSLogger::error( 'ecpay', $message, [
				'order_id'          => $order_id,
				'status'            => $status,
				'attempt'           => $attempt,
				'reason'            => $reason,
				'merchant_trade_no' => substr( $mtn, 0, 40 ),
				'trade_no'          => substr( $trade_no, 0, 40 ),
			] );
		return self::OUTCOME_RECORDED;
	}

	/**
	 * 已付款或履約中的訂單收到另一筆查單核實（或延遲通知帳本證明）的付款，是 duplicate（訂單由另一筆付清）還是
	 * possible_duplicate（判不出由哪一筆付清）。與站內付同一個判準（EcpgSettlement::paid_duplicate_kind()）；呼叫端已排除訂單列
	 * 就是這一筆的重送。
	 */
	private static function paid_kind( object $order, string $trade_no ): string {
		return self::KIND_DUPLICATE === EcpgSettlement::paid_duplicate_kind( $order, $trade_no ) ? self::KIND_DUPLICATE : self::KIND_POSSIBLE_DUPLICATE;
	}

	/** 已付款訂單記錄的原因代碼（log 用）。 */
	private static function paid_reason( string $kind, bool $archived ): string {
		if ( self::KIND_POSSIBLE_DUPLICATE === $kind ) {
			return 'order_paid_payer_unknown';
		}
		return $archived ? 'order_paid_by_another_attempt' : 'order_paid_by_another_payment';
	}

	/** 備註裡的付款事實：綠界訂單編號、交易編號、金額。 */
	private static function note_facts( string $mtn, string $trade_no, int $amount ): string {
		return sprintf( '（綠界訂單編號 %s，交易編號 %s，金額 %d）', substr( $mtn, 0, 40 ), substr( $trade_no, 0, 40 ), $amount );
	}

	/** 給店家看的訂單備註（不寫卡號片段、授權碼）。 */
	private static function late_payment_note( string $kind, string $mtn, string $trade_no, int $amount, string $verified_by ): string {
		$facts    = self::note_facts( $mtn, $trade_no, $amount );
		$verified = '，' . EcpgSettlement::verification_phrase( $verified_by );
		if ( self::KIND_OPEN_ORDER === $kind ) {
			return '綠界回報前一次付款嘗試付款成功' . $facts . $verified . '。這張訂單目前在等待另一次付款，系統沒有把訂單改成已付款，也不會自動退款。'
				. '請到綠界後台核對；顧客若又完成另一次付款，請退款其中一筆。';
		}
		// duplicate 是確定的（訂單列記著付清的另一筆），備註與站內付同一句；判不出由哪一筆付清的
		// 另成 possible_duplicate。
		if ( self::KIND_DUPLICATE === $kind ) {
			return '訂單已由另一筆付款付清後，綠界又回報一筆付款成功' . $facts . $verified . '。重複付款，請到綠界後台人工退款；系統不會自動退款。';
		}
		if ( self::KIND_POSSIBLE_DUPLICATE === $kind ) {
			return '訂單已是已付款狀態，綠界又回報一筆付款成功' . $facts . $verified . '，但訂單上沒有記下是由哪一筆付款付清，可能是重複付款。'
				. '請到綠界後台核對；確認是重複付款，請到綠界後台人工退款。系統不會自動退款。';
		}
		return '綠界回報一筆付款成功' . $facts . $verified . '，但對不上這張訂單目前的付款，訂單狀態沒有改變，也不會自動退款。請到綠界後台核對並人工處理。';
	}

	/**
	 * 加一則訂單備註：核心有 YSPaymentSettlementPolicy::with_note() 就用它；沒有（3.0 以前的核心）就照核心 payment_detail.notes
	 * 的形狀（note、type、time）自己附加。
	 *
	 * @param array<string,mixed> $detail
	 * @return array<string,mixed>
	 */
	private static function with_order_note( array $detail, string $note ): array {
		if ( class_exists( YSPaymentSettlementPolicy::class ) && method_exists( YSPaymentSettlementPolicy::class, 'with_note' ) ) {
			return YSPaymentSettlementPolicy::with_note( $detail, $note, 'warning' );
		}
		$notes   = is_array( $detail['notes'] ?? null ) ? $detail['notes'] : [];
		$notes[] = [ 'note' => $note, 'type' => 'warning', 'time' => current_time( 'mysql' ) ];
		$detail['notes'] = $notes;
		return $detail;
	}

	/** 這筆交易是否已經落盤過（已結束訂單的記號，或沒有套用到訂單的記錄）。 */
	private static function marker_recorded( array $detail, string $trade_no ): bool {
		return self::ledger_has( $detail, self::MARKER_KEY, $trade_no ) || self::ledger_has( $detail, self::RECORD_KEY, $trade_no );
	}

	/** 這筆交易是否在「沒有套用到訂單」的記錄（RECORD_KEY）裡；核心的晚到付款店家信只讀這一份。 */
	private static function record_present( array $detail, string $trade_no ): bool {
		return self::ledger_has( $detail, self::RECORD_KEY, $trade_no );
	}

	private static function ledger_has( array $detail, string $key, string $trade_no ): bool {
		$ledger = $detail[ $key ] ?? null;
		if ( '' === $trade_no || ! is_array( $ledger ) ) {
			return false;
		}
		foreach ( $ledger as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['trade_no'] ?? null ) && hash_equals( $entry['trade_no'], $trade_no ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 同一筆已落盤過的重送：不寫、回 replay。這一筆在 RECORD_KEY 裡時再發一次晚到付款事件：紀錄落盤了、店家信當時沒寄成
	 * （例如寫入結果不是 updated、或事件處理失敗）時，下一次重送會補寄；核心以通知認領去重，已寄過的不會重寄。
	 *
	 * @param array<string,mixed> $detail
	 */
	private static function replay( int $order_id, array $detail, string $trade_no ): string {
		if ( self::record_present( $detail, $trade_no ) ) {
			self::announce_late_success( $order_id );
		}
		return self::OUTCOME_REPLAY;
	}

	/**
	 * 訂單已由這一筆付清的重送：不寫、回 replay。核心把關單的訂單恢復成已付款之後、寄店家信之前程式中斷時，
	 * 恢復標記還留著沒認領的店家信；這裡交核心補寄（YSPaymentSettlementPolicy::notify_paid_restored()，核心認領去重，
	 * 已寄過的不會重寄）。外掛不改訂單。核心沒有這兩支時照舊只回 replay；補寄失敗不影響 ACK（綠界不會再送這一筆，
	 * 之後由核心排程續作補寄）。
	 *
	 * @param array<string,mixed> $detail
	 */
	private static function paid_replay( int $order_id, array $detail ): string {
		if ( method_exists( YSPaymentSettlementPolicy::class, 'has_pending_restore_notice' )
			&& method_exists( YSPaymentSettlementPolicy::class, 'notify_paid_restored' ) ) {
			try {
				if ( YSPaymentSettlementPolicy::has_pending_restore_notice( $detail ) ) {
					YSPaymentSettlementPolicy::notify_paid_restored( $order_id );
				}
			} catch ( \Throwable $error ) {
				YSLogger::warning( 'ecpay', '綠界重送已付款的付款，交核心補寄恢復通知失敗；這次照樣回覆綠界收到，由 YS CART 排程續作時補寄', [
					'order_id' => $order_id,
					'error'    => substr( $error->getMessage(), 0, 200 ),
				] );
			}
		}
		return self::OUTCOME_REPLAY;
	}

	/** 通知核心這張訂單有記下的晚到付款（YSPaymentLateSuccess::RECORDED_ACTION），由核心寄店家信。 */
	private static function announce_late_success( int $order_id ): void {
		if ( function_exists( 'do_action' ) ) {
			do_action( 'ys_ec_payment_late_success_recorded', $order_id );
		}
	}

	/**
	 * 沒有記到這張訂單：付款資料不動、記 CRITICAL、回 unapplied（ReturnURL 不 ACK，讓綠界重送並交人工核對）。
	 * $paid_amount 有值＝綠界回報已付款、但金額或交易編號對不上，另交核心通知店家（EcpgSettlement::notify_core_unmatched()；3.0.5.x 只加訂單備註）。
	 */
	private static function unapplied( int $order_id, string $status, string $mtn, string $trade_no, bool $archived, string $reason, ?string $paid_amount = null ): string {
		YSLogger::error( 'ecpay', 'CRITICAL: 綠界通知晚到的付款沒有記到這張訂單；訂單沒有改成已付款，不 ACK，等待綠界重送或人工核對', [
			'order_id'          => $order_id,
			'status'            => $status,
			'attempt'           => $archived ? 'archived_attempt' : 'attempt_unbound',
			'reason'            => $reason,
			'merchant_trade_no' => substr( $mtn, 0, 40 ),
			'trade_no'          => substr( $trade_no, 0, 40 ),
		] );
		if ( null !== $paid_amount ) {
			EcpgSettlement::notify_core_unmatched( $order_id, $mtn, $trade_no, $paid_amount );
		}
		return self::OUTCOME_UNAPPLIED;
	}

	private static function stored_trade_no( object $order ): string {
		return is_string( $order->gateway_trade_no ?? null ) ? trim( $order->gateway_trade_no ) : '';
	}

	private static function stored_trade_no_equals( object $order, string $trade_no ): bool {
		$stored = self::stored_trade_no( $order );
		return '' !== $stored && '' !== $trade_no && hash_equals( $stored, $trade_no );
	}
}
