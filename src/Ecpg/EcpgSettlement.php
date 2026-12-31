<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Ecpg;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;
use YangSheep\Ecommerce\Email\YSEmailManager;
use YangSheep\Ecommerce\Models\YSCreditCard;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Models\YSSubscription;
use YangSheep\Ecommerce\Services\Order\YSOrderRefundEligibility;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore;
use YangSheep\Ecommerce\Services\Payment\YSPaymentEffects;
use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
use YangSheep\Ecommerce\Services\Payment\YSPaymentSettlementPolicy;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt;
use YangSheep\YSCartEcpay\Payment\EcpayPaymentOrderLookup;
use YangSheep\YSCartEcpay\Support\EcpayAmount;
use YangSheep\YSCartEcpay\Support\OrderPaymentDetail;
use YangSheep\YSCartEcpay\Support\Settings;

// v0.5.12：首購訂閱綁卡的三態對齊（Core 首購卡片權威）；不走 autoloader 的測試夾具也要載得到。
if ( ! class_exists( EcpgInitialCardBinding::class ) ) {
	require_once __DIR__ . '/EcpgInitialCardBinding.php';
}

/**
 * 站內付 2.0 授權結果 → YS CART 訂單狀態（v0.5.0）
 *
 * 同一筆交易的結果最多會從**三條路**進來：CreateBindCard／CreatePayment 的同步回應、
 * 3D 驗證後瀏覽器導回的 OrderResultURL、綠界幕後送的 ReturnURL（最多重送 4 次）。
 * 三條路都走這裡，順序不定、可能重複——因此每一步都必須是冪等的：
 *
	 *   - 付款成功 → `mark_paid()`：processing 重送由核心以同一 receipt 冪等續作；若訂單已進入
	 *     後續履約狀態，這裡只從該 attempt 已存在的 processing receipt 續作 provider effect。
 *   - 存卡 → `YSCreditCard::create_or_get()`：以 token_hash 去重，重跑拿到同一列。
 *
 * 🔴 驗證順序：MerchantID → MerchantTradeNo 歸屬 → RtnCode → TradeStatus → 金額 → TradeNo。
 * 金額比的是**建單時實際送出的** `ecpay_charged_amount`，不是 `$order->total`（可能已被
 * 其他流程改動）。任何一關沒過都不改狀態，回 `rejected` 讓呼叫端決定怎麼回應綠界。
 *
 * 🔴 回報已付款的結果（RtnCode 1，TradeStatus 沒帶或為 1，見 reports_paid()）不准回 `rejected` 了事。
 * MerchantID、MerchantTradeNo 不符是身分不符，照舊 `rejected`；身分相符但沒有記到這一筆付款（屬於已歸檔的付款嘗試、
 * 綁不上目前付款嘗試、核心 CAS 判 stale、沒帶 TradeNo、與綠界查單不符、核心以訂單狀態拒絕）時一律回 `unapplied`
 * （可重送、記 CRITICAL、不存卡）。例外只有核心 CAS 判 stale 與核心以訂單狀態拒絕兩種：重讀訂單證明同一筆付款已經入帳
 * （已付款／履約狀態、訂單上記的 TradeNo 就是這一筆、目前付款嘗試的 processing 收據在，見 same_payment_receipt()）才回
 * `already_paid`（已歸檔、綁不上、沒帶 TradeNo、與查單不符不做這項證明）。ReturnURL 對回報已付款的通知只在
 * paid、already_paid、paid_after_close、recorded 時 ACK（recorded 見最後一段）。
 *
 * 🔴 v0.5.14：ReturnURL／OrderResultURL 的資料只有 AES-CBC（固定 IV、沒有 MAC），HashKey
 * 外洩就能偽造。這兩個來源在 mark_paid／mark_failed 之前一定先 QueryTrade，以綠界 TLS 回應為準：
 * 已付款要金額、MerchantTradeNo、MerchantID、TradeNo 全部相符；失敗要查單確認交易未成立（10200095，
 * 查單 0＝處理中不算失敗）；查單結果
 * 不明一律不改狀態（`unverified`），交給收尾排程。confirm／charge-saved 的結果本來就是我方主動
 * 呼叫綠界的 TLS 回應，不再查。
 *
 * 🔴 v0.5.14：訂單已有定論時不再查單。已付款訂單收到同一筆交易的成功回呼（已存的 TradeNo
 * 相同、卡也存好了）＝重送，直接走原本對重送的處理；失敗回呼遇到不在待付款的訂單，不查單、不改狀態。已失敗
 * 或已逾時的訂單收到成功回呼仍要查單：已付款就交核心既有的路徑（訂單不改回已付款、不自動退款），並在
 * payment_detail 留下記號，同一筆交易的重送不再查單。
 *
 * 🔴 v0.5.14：上一段的「已失敗或已逾時」擴大成「已結束、未付款」狀態：外掛的備援清單併入核心的
 * YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES（併入，不取代；舊核心沒有這份清單時只有備援）。只有確定是
 * 重複付款（訂單已退款、而且訂單列記著另一筆，見 closed_paid_by()）時，CRITICAL 才寫明是重複付款。成功方向的 claim 綁得上、而且
 * 已存的 TradeNo 等於回呼的＝當初那筆已入帳的付款重送：不查單、不交核心、不記 CRITICAL，回 already_paid。
 * 只有 TradeNo 相同不算重送。核心續約扣款被綠界明確拒絕時，mark_failed 也會寫 gateway_trade_no，派送收尾成
 * failed，成功方向的 claim 綁不上；這種訂單收到同一筆交易的成功回呼照樣查單。
 *
 * 🔴 v0.5.14（原則：晚到的成功付款要繼續流程）：派送已被核心結算成失敗、
 * 訂單還在待付款時收到的成功回呼（ReturnURL／OrderResultURL），也借失敗方向的 claim 確認歸屬，查單核實已付款後交核心
 * mark_paid（guard 用同一個 claim），訂單推成已付款、存卡照常。我方主動呼叫的來源（confirm／charge-saved）不查單，不借。
 *
 * 🔴 v0.5.14（重複付款：訂單保留兩筆收款備註，通知店家檢查並退款，不自動退款）：
 * 回報已付款、沒有安全入口套用到這張訂單的結果——屬於已歸檔的付款嘗試、綁不上目前付款嘗試而訂單已付款、核心以訂單狀態
 * 拒絕而同一筆證明不成立——要查單的來源（ReturnURL／OrderResultURL）先查單核實，再在付款明細的 ecpay_ecpg_late_paid 留記錄、
 * 用核心 with_note() 在同一次寫入加訂單備註（綠界訂單編號、交易編號、金額；重複付款寫「請到綠界後台人工退款」），以訂單
 * 狀態釘 CAS，落盤才回 `recorded`（ReturnURL ACK）。已結束訂單的已歸檔付款交核心的已結束訂單收款通知，再留既有的記號。
 * 查單不明或未付款＝unverified、不符＝unapplied、寫不進去＝persist_failed，都不 ACK。見 late_paid()。
 *
 * 🔴 v0.5.14：訂單已付款或履約中、訂單列記的就是這一筆，但沒有這次付款嘗試的 processing
 * 收據可以證明（已歸檔、綁不上、核心以訂單狀態拒絕而收據不在）時，不准直接當重送 ACK，也不再一律 unapplied：要查單的來源先查單，
 * 在同一次訂單狀態 CAS 裡看最新的付款明細，記的交易編號就是這一筆、記的實付金額 paid_amount 等於查單金額＝同一筆付款的重送，
 * 在 ecpay_ecpg_late_paid 留一筆 same_payment 記錄（不加訂單備註），回 already_paid；證明不了就照上一段留記錄＋訂單備註
 * （possible_duplicate），回 recorded。已付款訂單的「重送不查單」也改成要有這次付款嘗試的收據才算，見 settled_paid_replay()。
 * 這條路沒有綁上目前付款嘗試的已付款收據，存卡副作用沒處可掛：payload 帶的卡不存，留 warning（warn_card_not_vaulted()）。
 *
 * 🔴 v0.5.14：失敗回呼、查單已付款而成功方向的 claim 綁不上（派送已被核心結算成失敗）時，比照
 * 上面晚到的成功回呼，借失敗方向的綁定（就是這份失敗回呼一開始通過的 claim），交核心 mark_paid，待付款訂單推成已付款。查單不明照舊 unverified。
 *
 * 🔴 v0.5.14：已結束訂單收到查單證實的付款時，核心的備註照舊，外掛在留記號的同一次寫入另加一則
 * 自己的訂單備註（綠界訂單編號、交易編號、金額）；只有確定是重複付款（訂單已退款、訂單列記著另一筆交易、付款明細記的付清交易
 * 也不是這一筆）才寫「重複付款，請到綠界後台人工退款」，見 closed_paid_by()。
 *
 * 🔴 v0.5.14 重複付款的判準、訂單備註與店家信：
 *   - 確定重複付款＝訂單上已有另一筆成功付款的紀錄（已付款／履約中，或已退款而記的是別筆）而這次是不同交易；已取消、已關閉
 *     的訂單不算（走關單後收款）。已結束訂單的 CRITICAL 改用同一個判準（closed_paid_by()），只有確定才寫重複付款；已付款訂單
 *     判不出由哪一筆付清（possible_duplicate）的 CRITICAL 寫「可能重複付款」。一般綠界通知（EcpayLatePaidNotify）共用這幾支。
 *   - 一筆款只留一則備註：核心已為這一筆寫過「已結束訂單收到付款」的備註，外掛只加一則補充說明（closed_payment_note()）。
 *   - 錢的紀錄寫好就 ACK；核心沒有認領店家信（範本不存在、核心沒通知）時，外掛那一則備註後面接一句店家信沒寄出的說明
 *     （mail_not_sent_note()，同一次寫入）並記 error（report_mail_not_sent()），不回 500。不做後台全頁提示。
 *
 * 🔴 付款明細的形狀與店家信沒寄出的說明：
 *   - 付款明細記著這一筆、金額也對，還要是綠界回報付款成功的形狀才算「這一筆付過款」（detail_shows_provider_paid()）。被拒的
 *     續約扣款之後人工收款登記或手動改已付款，同一筆晚到的成功是另一筆錢：possible_duplicate（備註＋CRITICAL）；
 *     已結束路徑也不把被拒的那一筆當成付清訂單的交易（closed_paid_by()）。
 *   - 店家信沒寄出的說明只在核心刻意不通知（把這一筆當成訂單原付款的重送）時免除，照核心的條件判（core_skips_original_payment_replay()）；
 *     舊核心、核心其他放棄的理由一律寫。核心刻意不通知時外掛備註寫明是原付款的再次通知（closed_payment_note()）。
 */
final class EcpgSettlement {
	public const STATUS_PAID           = 'paid';
	public const STATUS_ALREADY_PAID   = 'already_paid';
	public const STATUS_PENDING        = 'pending';
	public const STATUS_FAILED         = 'failed';
	public const STATUS_REJECTED       = 'rejected';
	public const STATUS_PERSIST_FAILED = 'persist_failed';
	/** 回呼要改狀態，但向綠界查單的結果不明或還沒付款：不改狀態、可重送（v0.5.14）。 */
	public const STATUS_UNVERIFIED     = 'unverified';
	/** 已結束的訂單收到綠界查單證實的付款：訂單不改回已付款，已留記號交人工對帳（v0.5.14）。 */
	public const STATUS_PAID_AFTER_CLOSE = 'paid_after_close';
	/**
	 * 回報已付款的結果沒有記到這一筆付款，也沒有同一筆已入帳的證明：不改狀態、不存卡、記 CRITICAL、
	 * 可重送。不是業務拒絕（rejected），也不是 already_paid；ReturnURL 不 ACK，讓綠界重送並交人工核對。
	 */
	public const STATUS_UNAPPLIED        = 'unapplied';
	/**
	 * 查單核實、但沒有安全入口套用到這張訂單的付款（已歸檔付款嘗試的付款、訂單已由另一筆付清的重複付款…）：已在付款明細
	 * 留記錄、在訂單加備註（同一次訂單狀態 CAS）。訂單狀態不變、不存卡、不自動退款；ReturnURL ACK。
	 * 例外：已歸檔付款嘗試交核心入帳、核心以 rejected 拒絕（沒有 credit_result）時也回這個狀態，但不寫記錄（見 credit_superseded()）。
	 */
	public const STATUS_RECORDED         = 'recorded';

	public const VAULT_DONE    = 'done';
	public const VAULT_FAILED  = 'failed';
	public const VAULT_SKIPPED = 'skipped';

	/** 備註與 log 寫的驗證方式（verification_phrase()）：這一次向綠界查單核實過。 */
	public const VERIFIED_BY_QUERY = 'provider_query';
	/** 沒有查單：通知已驗證檢查碼，並綁定這張訂單目前的付款嘗試。 */
	public const VERIFIED_BY_CURRENT_ATTEMPT = 'current_attempt_notify';
	/** 沒有查單：通知已驗證檢查碼，並與延遲通知帳本收下的前一次付款嘗試記錄相符。 */
	public const VERIFIED_BY_LATE_LEDGER = 'late_ledger';

	/** 沒有完整性保護、改狀態前必須向綠界查單的來源（v0.5.14）。 */
	private const PROVIDER_VERIFIED_SOURCES = [
		'ecpg_return' => true,
		'ecpg_result' => true,
	];

	/** 綠界回報已付款、金額或編號對不上而沒有入帳的原因（unapplied_outcome() 的 $reason），交核心通知店家。其他原因重送時會照流程處理。 */
	private const UNMATCHED_REASONS = [
		'attempt_unbound'         => true,
		'trade_no_missing'        => true,
		'provider_query_mismatch' => true,
	];

	private const VERIFY_PAID            = 'paid';
	private const VERIFY_NOT_ESTABLISHED = 'not_established';
	private const VERIFY_PROCESSING      = 'processing';
	private const VERIFY_MISMATCH        = 'mismatch';
	private const VERIFY_UNKNOWN         = 'unknown';

	/**
	 * QueryTrade 的 TradeStatus 中，有出處明確表示「交易未成立」、可以標失敗的值（v0.5.14）。
	 *
	 * 站內付 2.0 本機規格只寫 '0'＝未付款、'1'＝已付款；'10200095'＝交易未成立出自綠界 AIO 查單
	 * （QueryTradeInfo）的 TradeStatus 定義。'0' 是未付款／處理中（3D 驗證未完成或銀行尚未回覆），
	 * 不是失敗；其他沒有出處的值一律當不明。
	 */
	private const QUERY_NOT_ESTABLISHED_STATES = [ '10200095' => true ];
	/** '0'：交易成立但尚未付款（處理中），不是失敗。 */
	private const QUERY_PROCESSING_STATE = '0';

	/** States that already prove the same order is paid or in fulfillment. */
	private const PAID_FULFILLMENT_STATES = [
		'processing'    => true,
		'paid'          => true,
		'awaiting_ship' => true,
		'shipping'      => true,
		'shipped'       => true,
		'completed'     => true,
	];

	/** 核心 mark_failed 允許的來源狀態；其他狀態的失敗回呼不可能再改訂單。 */
	private const FAILURE_FROM_STATES = [
		'pending'         => true,
		'offline_payment' => true,
	];

	/**
	 * 外掛手列的「已結束、未付款」狀態，內容與核心 ac408f4b 的 YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES 相同。
	 * 一律併入核心清單，不是只在核心沒有清單時才用：2.69.9～3.0.1 的核心清單沒有
	 * refunded；2.67.11～2.69.8 的核心沒有這份清單，就只有這一份。v073 對真核心守門：解析出來的集合包含核心清單與這一份、
	 * 核心清單的每個值都在這一份裡、這一份多出來的只能是 refunded、核心訂單狀態的每個值剛好落在待付款、已付款、
	 * 已結束未付款其中一組；核心新增狀態或改清單時會轉紅。
	 */
	private const CLOSED_UNPAID_FALLBACK = [ 'cancelled', 'failed', 'timeout', 'abnormal', 'trash', 'refunded' ];

	/** payment_detail 裡「已結束訂單收到的付款」記號；只用來讓重送不再查單，不是收款權威。 */
	private const PAID_AFTER_CLOSE_KEY = 'ecpay_ecpg_paid_after_close';

	/**
	 * 核心 b571dfb 在付款明細記已結束訂單收款事實與通知認領的鍵（YSPaymentSettlementPolicy::STATE_KEY）。
	 * 外掛讀它判斷核心是否已寫備註、是否已認領店家信（core_noted_paid_after_close()、core_claimed_paid_after_close()）。
	 */
	private const CORE_SETTLEMENT_STATE_KEY = '_ys_payment_settlement';

	/**
	 * 核心人工收款登記在付款明細留下的形狀。payment_type＝YSPaymentType::MANUAL、
	 * 付款明細鍵 YSManualCollectionRecord::DETAIL_KEY（核心 2.69.7 起）。站內付支援的舊核心（2.67.11 起）沒有這兩個常數，所以抄值。
	 * 人工收款不改 trade_no（只能寫一次），所以被拒續約留下的交易編號會跟人工收款的實付金額並存，見 detail_shows_provider_paid()。
	 */
	private const CORE_MANUAL_PAYMENT_TYPE   = 'manual';
	private const CORE_MANUAL_COLLECTION_KEY = 'ys_manual_collection';

	/**
	 * 核心 notify_paid_after_close() 的現金道狀態（b571dfb YSPaymentSettlementPolicy.php:2340）。
	 * 只有這幾個狀態，核心才會在「訂單列就是這一筆、原付款有收款依據」時當成原付款的重送、刻意不通知（original_payment_replayed）。
	 */
	private const CORE_CASH_LANE_STATUSES = [ 'cancelled', 'failed', 'timeout', 'trash', 'refunded' ];

	/**
	 * payment_detail 裡「查單核實、但沒有套用到這張訂單的付款」記錄。每筆交易一筆：trade_no、
	 * amount、source、attempt（archived_attempt／attempt_unbound／current_attempt）、kind。同一筆的重送看到它就不再查單；
	 * 店家看的是同一次寫入的訂單備註。不是收款權威。也記「查單證明就是訂單記的那一筆」（kind＝same_payment，
	 * 沒有訂單備註），重送看到它回 already_paid。
	 */
	private const LATE_PAID_KEY = 'ecpay_ecpg_late_paid';

	/**
	 * 訂單已付款、訂單列記的就是這一筆，查單核實這一筆已付款，最新付款明細記的交易編號與實付金額也是這一筆：
	 * 同一筆付款的重送。只留記錄（讓重送不再查單），不加訂單備註、不記 CRITICAL。
	 */
	private const KIND_SAME_PAYMENT = 'same_payment';

	/** 訂單已由另一筆付款付清（訂單上記的交易編號都是別筆）：重複付款。 */
	private const KIND_DUPLICATE = 'duplicate';
	/** 訂單已付款，但訂單上的紀錄判不出由哪一筆付清（沒有交易編號，或付款明細記著這一筆）：可能是重複付款。 */
	private const KIND_POSSIBLE_DUPLICATE = 'possible_duplicate';
	/** 已歸檔付款嘗試付款成功、訂單還在等另一次付款。 */
	private const KIND_OPEN_ORDER = 'open_order';
	/** 對不上這張訂單目前的付款（訂單狀態不是待付款、已付款，也不是已結束）。 */
	private const KIND_UNATTRIBUTED = 'unattributed';

	/** 存卡在核心付款收據上的副作用名稱。 */
	private const CARD_VAULT_EFFECT = 'ecpg_card_vault';

	/**
	 * 以 MerchantTradeNo 找回訂單（`mer_trade_no` 或 `ecpay_merchant_trade_no` 任一命中）。
	 *
	 * `JSON_UNQUOTE(JSON_EXTRACT(...)) = %s`——不能寫成 `JSON_EXTRACT(...) = '"x"'`，那在
	 * MySQL 與 MariaDB 上都永遠為假且不報錯（Core 2.62.2 的教訓）。
	 */
	public static function find_order_by_merchant_trade_no( string $merchant_trade_no ): ?object {
		if ( is_callable( [ YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] ) ) {
			return EcpayPaymentOrderLookup::find( $merchant_trade_no );
		}
		$merchant_trade_no = trim( $merchant_trade_no );
		if ( '' === $merchant_trade_no || 1 !== preg_match( '/^[A-Za-z0-9]{1,20}$/', $merchant_trade_no ) ) {
			return null;
		}
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return null;
		}
		$table = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'orders';
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE JSON_UNQUOTE(JSON_EXTRACT(payment_detail, '$.mer_trade_no')) = %s
				    OR JSON_UNQUOTE(JSON_EXTRACT(payment_detail, '$.ecpay_merchant_trade_no')) = %s
				    OR JSON_SEARCH(payment_detail, 'one', %s, NULL,
				       '$.ys_payment_attempt_history[*].fields.mer_trade_no',
				       '$.ys_payment_attempt_history[*].fields.ecpay_merchant_trade_no') IS NOT NULL
				 ORDER BY id DESC LIMIT 1",
				$merchant_trade_no,
				$merchant_trade_no,
				$merchant_trade_no
			)
		);
		if ( ! is_object( $row ) ) {
			return null;
		}
		// 走 YSOrder 的正式讀取（快取、型別），並再確認歸屬。
		YSOrder::forget( (int) ( $row->id ?? 0 ) );
		$order = YSOrder::find( (int) ( $row->id ?? 0 ) );
		return $order && self::order_has_merchant_trade_no( $order, $merchant_trade_no ) ? $order : null;
	}

	public static function order_has_merchant_trade_no( object $order, string $merchant_trade_no ): bool {
		$detail = self::detail_of( $order );
		return '' !== $merchant_trade_no
			&& EcpayPaymentAttempt::identity_is_discoverable( $detail, $merchant_trade_no );
	}

	/**
	 * 這份結果是否回報「已付款」：RtnCode 1，而且 TradeStatus 沒帶或為 '1'。
	 *
	 * ReturnURL 用它把關：回報已付款的通知只在 paid、already_paid、paid_after_close、recorded 時 ACK。
	 *
	 * @param array<string,mixed> $data 解密後的 Data
	 */
	public static function reports_paid( array $data ): bool {
		if ( 1 !== EcpgClient::parse_result_code( $data['RtnCode'] ?? null ) ) {
			return false;
		}
		$trade_status = EcpgClient::trade_status( $data );
		return null === $trade_status || '1' === $trade_status;
	}

	/** @return array<string,mixed> */
	public static function detail_of( object $order ): array {
		$raw = $order->payment_detail ?? null;
		if ( is_array( $raw ) ) {
			return $raw;
		}
		$detail = json_decode( (string) ( $raw ?? '{}' ), true );
		return is_array( $detail ) ? $detail : [];
	}

	/**
	 * 套用一份解密後的授權結果（RtnCode 1 與否都可交進來）。
	 *
	 * @param array<string,mixed> $data   解密後的 Data
	 * @param string              $source 'ecpg_confirm'｜'ecpg_return'｜'ecpg_result'｜'ecpg_charge_saved'
	 * @return array{status:string,message:string,vault:string,retryable:bool,original_replay?:true} original_replay 見 paid_after_close_outcome()
	 */
	public static function apply( object $order, array $data, string $source, ?array $verified_identity = null ): array {
		$order_id    = (int) ( $order->id ?? 0 );
		$identity    = self::settlement_identity( $verified_identity );
		if ( null === $identity || (string) ( $data['MerchantID'] ?? '' ) !== $identity['merchant_id'] ) {
			return self::outcome( self::STATUS_REJECTED, 'MerchantID 與本站設定不符。' );
		}

		$order_info        = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$merchant_trade_no = (string) ( $order_info['MerchantTradeNo'] ?? '' );
		if ( ! self::order_has_merchant_trade_no( $order, $merchant_trade_no ) ) {
			return self::outcome( self::STATUS_REJECTED, 'MerchantTradeNo 不屬於這張訂單。' );
		}

		$detail_now = OrderPaymentDetail::read( $order_id );
		if ( null === $detail_now ) {
			return self::outcome( self::STATUS_PERSIST_FAILED, '付款資料讀取失敗。', self::VAULT_SKIPPED, true );
		}
		$card_info  = is_array( $data['CardInfo'] ?? null ) ? $data['CardInfo'] : [];
		$reported   = $order_info['TradeAmt'] ?? $card_info['Amount'] ?? null;
		$reported_amount = EcpayAmount::from_wire( $reported ) ?? 0;
		$environment = $identity['environment'];
		$rtn_code = EcpgClient::parse_result_code( $data['RtnCode'] ?? null );
		if ( null === $rtn_code ) {
			return self::outcome( self::STATUS_REJECTED, 'RtnCode 格式無法確認。' );
		}
		$action   = 1 === $rtn_code ? EcpayPaymentAttempt::ACTION_SUCCESS : EcpayPaymentAttempt::ACTION_FAILURE;
		$reports_paid      = self::reports_paid( $data );
		$callback_trade_no = trim( sanitize_text_field( (string) ( $order_info['TradeNo'] ?? '' ) ) );
		// 店家確認處理過、訂單已經改回等候付款的那筆付款又通知一次：不是新的付款，不查單、不寫訂單、不通知店家。
		if ( $reports_paid && EcpayPaymentAttempt::payment_handled_by_store( $detail_now, $callback_trade_no, $merchant_trade_no ) ) {
			YSLogger::info( 'ecpay', '綠界再次通知店家已經處理過的付款；訂單沒有變更', [ 'order_id' => $order_id, 'source' => $source ] );
			return self::outcome( self::STATUS_ALREADY_PAID, '' );
		}
		if ( EcpayPaymentAttempt::historical_callback_matches(
			$order,
			$detail_now,
			$merchant_trade_no,
			$reported_amount,
			(string) ( $data['MerchantID'] ?? '' ),
			$environment
		) ) {
			// 回報已付款的結果屬於已歸檔的付款嘗試＝綠界可能已收款，卻沒有記到這張訂單；不能當業務拒絕 ACK。
			if ( ! $reports_paid ) {
				return self::outcome( self::STATUS_REJECTED, '付款結果屬於已歸檔的付款嘗試。' );
			}
			// 要查單的來源先查單核實，再留記錄與訂單備註（已結束訂單交核心
			// 通知並留記號），落盤才 ACK；查單的金額是這份回呼的，historical_callback_matches() 已對過那次嘗試的建單金額。
			// 我方主動呼叫的來源不查單，照舊 unapplied（ReturnURL 會再來）。
			return isset( self::PROVIDER_VERIFIED_SOURCES[ $source ] )
				? self::late_paid( $order, $detail_now, $data, $merchant_trade_no, $identity, $callback_trade_no, $source, 'archived_attempt', $reported_amount )
				: self::success_not_applied( $order, $data, $callback_trade_no, $source, 'archived_attempt' );
		}
		$provider_verified = isset( self::PROVIDER_VERIFIED_SOURCES[ $source ] );
		$order_status      = (string) ( $order->status ?? '' );
		$claim = EcpayPaymentAttempt::callback_claim(
			$order,
			$detail_now,
			$merchant_trade_no,
			$reported_amount,
			(string) ( $data['MerchantID'] ?? '' ),
			$environment,
			$action
		);
		// 已結束、未付款的訂單收到成功回呼。成功方向的 claim 綁得上（派送終局 success，或沒有
		// 派送紀錄的舊訂單），而且已存的 TradeNo 等於回呼的，是這張單當初那筆已入帳的付款重送（$closed_replay）；
		// 其他是已結束之後才收到的付款（$closed_success）。核心續約扣款被綠界明確拒絕時，mark_failed 也會
		// 寫 gateway_trade_no、派送收尾成 failed，成功方向的 claim 綁不上；TradeNo 相同也不是重送，照樣查單。
		$closed_states  = self::closed_unpaid_states();
		$closed_order   = $provider_verified
			&& 1 === $rtn_code
			&& isset( $closed_states[ $order_status ] );
		$closed_replay  = $closed_order && null !== $claim && self::stored_trade_no_equals( $order, $callback_trade_no );
		$closed_success = $closed_order && ! $closed_replay;
		// 晚到的成功付款要繼續流程：訂單還在待付款、派送已被核心
		// 結算成失敗（例如到期處理先結算派送、轉逾時之前），成功回呼也比照上面借失敗方向的 claim。只限要查單的來源：
		// 下面一定先向綠界查單核實已付款，才交核心 mark_paid（guard 用同一個 claim），訂單推成已付款、流程繼續。
		$open_late = $provider_verified
			&& 1 === $rtn_code
			&& isset( self::FAILURE_FROM_STATES[ $order_status ] );
		if ( null === $claim && ( $closed_success || $open_late ) ) {
			// 派送收尾成失敗之後，callback_claim 只放行失敗方向的回呼；用它確認這份回呼仍屬於目前的付款嘗試
			// （MerchantTradeNo、金額、商店代號、環境、派送都相符）。下面的核心 mark_paid 也帶同一個 guard。
			$claim = EcpayPaymentAttempt::callback_claim(
				$order,
				$detail_now,
				$merchant_trade_no,
				$reported_amount,
				(string) ( $data['MerchantID'] ?? '' ),
				$environment,
				EcpayPaymentAttempt::ACTION_FAILURE
			);
		}
		if ( null === $claim ) {
			// 先保留金額解析的分流（3D 取消沒帶金額記 warning，其他記金額不符 error），
			// 再接 reports_paid 判斷與 late_paid／success_not_applied 路由。3D 取消一定是 RtnCode≠1，
			// reports_paid 為 false，照舊回 rejected。
			$context = [ 'order_id' => $order_id, 'source' => $source ];
			// 3D 取消時 ReturnURL 與 OrderResultURL 各來一筆，都沒帶金額，不是金額不符。
			if ( in_array( $source, [ 'ecpg_return', 'ecpg_result' ], true ) && 1 !== $rtn_code && in_array( $reported, [ null, 0, '0', '' ], true ) ) {
				YSLogger::warning( 'ecpay', '付款驗證未完成，未標記已付', $context );
			} else {
				$context['reported'] = $reported;
				YSLogger::error( 'ecpay', 'ECPG 授權金額與建單金額不符，拒絕標記已付', $context );
			}
			// 回報已付款的結果綁不上目前付款嘗試（金額不符、派送已收尾成失敗…）也不是業務拒絕。
			if ( ! $reports_paid ) {
				return self::outcome( self::STATUS_REJECTED, '付款結果不屬於目前付款嘗試，或授權金額不符。' );
			}
			// 訂單已付款或履約中（可能是重複付款）時，要查單的來源
			// 查單核實後留記錄與訂單備註，落盤才 ACK。訂單還開著或已結束的照舊 unapplied。
			return $provider_verified && isset( self::PAID_FULFILLMENT_STATES[ $order_status ] )
				? self::late_paid( $order, $detail_now, $data, $merchant_trade_no, $identity, $callback_trade_no, $source, 'attempt_unbound', null )
				: self::success_not_applied( $order, $data, $callback_trade_no, $source, 'attempt_unbound' );
		}

		if ( EcpgClient::RTN_PENDING_CONFIRMATION === $rtn_code ) {
			return self::outcome( self::STATUS_PENDING, '綠界回報這筆交易還沒有付款結果（RtnCode 10300066）。' );
		}
		// 這一次向綠界查單核實已付款時的金額；沒有查單（或沒核實）＝null，核心拒絕後不能留重複付款的記錄。
		$verified_amount = null;
		if ( 1 !== $rtn_code ) {
			if ( ! $provider_verified ) {
				return self::mark_failure( $order, $data, $source, $claim, $identity );
			}
			// 訂單已不在待付款，失敗回呼不可能再改狀態，不查單。已付款／履約中回 already_paid（冪等），
			// 其他（失敗、逾時、取消…）回 rejected，與 v0.5.14 之前核心拒絕轉移時相同（ReturnURL 回 1|OK）。
			if ( ! isset( self::FAILURE_FROM_STATES[ $order_status ] ) ) {
				return isset( self::PAID_FULFILLMENT_STATES[ $order_status ] )
					? self::outcome( self::STATUS_ALREADY_PAID, '' )
					: self::outcome( self::STATUS_REJECTED, '失敗結果與目前訂單狀態不相容。' );
			}
			// v0.5.14：失敗也要查單。查單確認交易未成立才標失敗；查單已付款就照成功處理。
			// 查單 '0'（未付款／處理中，例如 3D 驗證未完成）不是失敗，不准標失敗。
			$verdict = self::query_provider(
				$order_id,
				$detail_now,
				$merchant_trade_no,
				$identity,
				trim( sanitize_text_field( (string) ( $order_info['TradeNo'] ?? '' ) ) ),
				$source
			);
			if ( self::VERIFY_NOT_ESTABLISHED === $verdict['state'] ) {
				return self::mark_failure( $order, $data, $source, $claim, $identity );
			}
			if ( self::VERIFY_PAID !== $verdict['state'] ) {
				if ( self::VERIFY_PROCESSING === $verdict['state'] ) {
					YSLogger::info( 'ecpay', 'ECPG 回呼回報失敗，但綠界查單交易仍在處理中，不變更訂單，交給重送或收尾排程', [
						'order_id' => $order_id,
						'source'   => $source,
					] );
				}
				return self::unverified_outcome( $verdict['state'] );
			}
			// 偽造或過時的失敗不得把綠界已收款的訂單推成 failed：改以查單結果走成功路徑。
			$verified_amount = $verdict['amount'];
			$data       = $verdict['data'];
			$order_info = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
			$card_info  = is_array( $data['CardInfo'] ?? null ) ? $data['CardInfo'] : [];
			$success_claim = EcpayPaymentAttempt::callback_claim(
				$order,
				$detail_now,
				$merchant_trade_no,
				$verdict['amount'],
				$identity['merchant_id'],
				$environment,
				EcpayPaymentAttempt::ACTION_SUCCESS
			);
			// 晚到的成功付款要繼續流程（比照上面成功回呼借失敗方向的 claim）：成功方向綁不上（派送已被核心
			// 結算成失敗）時借失敗方向的綁定，也就是這份失敗回呼一開始通過的 $claim（同一個 MerchantTradeNo、商店代號、環境、付款
			// 嘗試；金額：claim 要求回呼金額等於建單金額，查單核實也要求 TradeAmt 等於建單金額，所以兩者相同）。訂單一定在待付款
			// （上面只在 FAILURE_FROM_STATES 才查單），下面照一般流程交核心 mark_paid（guard 用同一個 claim）。
			if ( null !== $success_claim ) {
				$claim = $success_claim;
			}
		} else {
			$trade_status = EcpgClient::trade_status( $data );
			if ( null !== $trade_status && '1' !== $trade_status ) {
				// 成立但未付款：不是失敗（3D 尚未完成或銀行未回覆），也不得標已付。
				return self::outcome( self::STATUS_PENDING, '綠界回報交易成立但尚未付款。' );
			}
			if ( '' === $callback_trade_no ) {
				// 沒帶 TradeNo 就無法記帳，也無法證明同一筆已入帳。
				return self::success_not_applied( $order, $data, '', $source, 'trade_no_missing' );
			}
			// 已結束訂單重送當初那筆已入帳的付款（成功方向的 claim 綁得上、已存 TradeNo 相同；
			// 兩者都要成立）。不查單、不交核心（核心會把它當成關單後收款再通知一次）、不記 CRITICAL；回 already_paid，ReturnURL 回 1|OK。
			if ( $closed_replay ) {
				return self::outcome( self::STATUS_ALREADY_PAID, '' );
			}
			// 已結束訂單的同一筆付款已經記過＝重送，不再查單。原付款的重送照樣回準確的結果
			// （paid_after_close_outcome()；ReturnURL 先到、顧客瀏覽器的 OrderResultURL 後到時走這裡）。
			// 同一筆交易金額與記號不符也照重送回，只另記 CRITICAL；重送不再交核心、不再寫。
			if ( $closed_success && self::paid_after_close_recorded( $detail_now, $callback_trade_no ) ) {
				if ( self::paid_after_close_amount_conflict( $detail_now, $callback_trade_no, $reported_amount ) ) {
					self::log_paid_after_close_amount_conflict( $order_id, $source, $callback_trade_no, $reported_amount );
				}
				return self::paid_after_close_outcome( self::core_skips_original_payment_replay( $order, $callback_trade_no, false ) );
			}
			// 這一筆已經留過「沒有套用到訂單」的記錄（例如重複付款）＝重送，不再查單、不再寫。
			// 記的是 same_payment（查單證明就是訂單記的那一筆）時回 already_paid。
			$replay = $provider_verified ? self::late_paid_replay( $order_id, $detail_now, $callback_trade_no ) : null;
			if ( null !== $replay ) {
				return $replay;
			}
			// 已付款訂單的重送不查單，下面照原本對重送的處理（mark_paid 冪等或回 already_paid）。
			// 要有這次付款嘗試的 processing 收據才算重送；沒有就查單，核心拒絕後由 record_on_paid_order() 做同一筆證明。
			$settled_replay = $provider_verified
				&& ! $closed_success
				&& self::settled_paid_replay( $order, $data, $callback_trade_no );
			if ( $provider_verified && ! $settled_replay ) {
				$verdict = self::query_provider( $order_id, $detail_now, $merchant_trade_no, $identity, $callback_trade_no, $source );
				if ( self::VERIFY_PAID !== $verdict['state'] ) {
					if ( self::VERIFY_PROCESSING === $verdict['state'] || self::VERIFY_NOT_ESTABLISHED === $verdict['state'] ) {
						YSLogger::warning( 'ecpay', 'ECPG 回呼回報已付款，但綠界查單尚未付款，不變更訂單', [
							'order_id' => $order_id,
							'source'   => $source,
						] );
					}
					// 回報已付款、查單卻不符（金額、商店、交易編號…）：不能當業務拒絕 ACK。
					if ( self::VERIFY_MISMATCH === $verdict['state'] ) {
						return self::success_not_applied( $order, $data, $callback_trade_no, $source, 'provider_query_mismatch' );
					}
					return self::unverified_outcome( $verdict['state'] );
				}
				$verified_amount = $verdict['amount'];
			}
		}

		$trade_no = trim( sanitize_text_field( (string) ( $order_info['TradeNo'] ?? '' ) ) );
		if ( '' === $trade_no ) {
			return self::success_not_applied( $order, $data, '', $source, 'trade_no_missing' );
		}

		// 授權證據（gwsr、3D 結果、卡號片段）：退款與客服查詢依賴，走核心共用 CAS。
		$evidence = [
			'ecpay_payment_type' => sanitize_text_field( (string) ( $order_info['PaymentType'] ?? 'Credit' ) ),
			'ecpay_ecpg_source'  => $source,
		];
		foreach ( [ 'Gwsr' => 'gwsr', 'Eci' => 'ecpay_eci', 'Stage' => 'ecpay_stage', 'Stast' => 'ecpay_stast', 'Staed' => 'ecpay_staed', 'AuthCode' => 'ecpay_auth_code' ] as $from => $to ) {
			if ( array_key_exists( $from, $card_info ) && is_scalar( $card_info[ $from ] ) ) {
				$evidence[ $to ] = sanitize_text_field( (string) $card_info[ $from ] );
			}
		}
		$transition = YSPaymentLifecycleService::mark_paid(
			$order_id,
			self::detail_dto( $data, $merchant_trade_no, $trade_no ),
			'webhook_' . $source,
			EcpayPaymentAttempt::callback_guard( $claim ),
			EcpayPaymentAttempt::callback_lifecycle_options(
				$claim,
				EcpayPaymentAttempt::callback_detail_patch( $claim, $evidence ),
				[ 'gateway_trade_no' => $trade_no ]
			)
		);
		// 核心回傳契約外的非陣列結果時當成「沒有轉移、沒有收據」，下面照非 retryable 的拒絕處理。
		$transition = is_array( $transition ) ? $transition : [];
		$status     = self::STATUS_PAID;
		if ( empty( $transition['success'] ) ) {
			if ( 'stale' === (string) ( $transition['outcome'] ?? '' ) ) {
				// claim 之後付款嘗試換了（或另一條路先把同一筆記好），核心 CAS 判 stale：這份結果沒有記到這一筆付款。
				return self::success_not_applied( $order, $data, $trade_no, $source, 'attempt_stale' );
			}
			if ( ! empty( $transition['retryable'] ) ) {
				YSLogger::error( 'ecpay', 'CRITICAL: ECPG 訂單狀態推進失敗', [
					'order_id' => $order_id,
					'source'   => $source,
					'message'  => (string) ( $transition['message'] ?? '' ),
				] );
				return self::outcome( self::STATUS_PERSIST_FAILED, '訂單狀態寫入失敗。', self::VAULT_SKIPPED, true );
			}
			// 只有已付款／履約中的狀態能證明這是同一筆成功結果的重送。
			// cancelled/refunded/failed/timeout 的非 retryable 拒絕不是付款證據；
			// 若綠界此刻回報成功，必須停在待人工收斂而不是 ACK 或建立卡片效果
			// （查單已證實、而且記號已落盤的已結束訂單例外，見下面）。
			$from = is_string( $transition['from'] ?? null )
				? (string) $transition['from']
				: (string) ( $order->status ?? '' );
			// 已結束、未付款訂單的付款已由上面的查單證實。核心擋下 mark_paid 時照它既有的
			// 處理（不同核心版本的差異見 record_paid_after_close）；這裡留下記號、記 CRITICAL 後 ACK，同一筆交易的重送不再查單。
			// 只有確定重複付款（已退款、訂單列與付款明細都記另一筆）才算重複付款，見 closed_paid_by()；
			// 續約扣款被拒（訂單列記的就是這一筆、或付款明細記這一筆）不算。同一次寫入另加外掛的訂單備註（核心已寫就只加補充說明）。
			if ( $closed_success && isset( $closed_states[ $from ] ) ) {
				return self::record_paid_after_close( $order, $from, $merchant_trade_no, $trade_no, $reported_amount, $source, self::closed_paid_by( $order, $from, $trade_no, false ) );
			}
			if ( ! isset( self::PAID_FULFILLMENT_STATES[ $from ] ) ) {
				YSLogger::error( 'ecpay', 'CRITICAL: ECPG 成功結果與訂單終局狀態衝突', [
					'order_id' => $order_id,
					'source'   => $source,
					'from'     => $from,
				] );
				return self::outcome( self::STATUS_PERSIST_FAILED, '付款結果與訂單狀態衝突。', self::VAULT_SKIPPED, true );
			}
			// 核心以訂單狀態拒絕（非 retryable）不等於這一筆已入帳：訂單可能是另一筆付款付清的，或沒有這次付款
			// 嘗試的收據。重讀證明同一筆付款已入帳才稱 already_paid，否則 unapplied（可重送），不得冒稱已付款。
			$receipt = self::same_payment_receipt( $order_id, $trade_no );
			if ( '' === $receipt ) {
				// 這一次已向綠界查單核實，訂單卻已由另一筆付清（或判不出
				// 由哪一筆付清）：留記錄與訂單備註，落盤才 ACK。訂單列記的就是這一筆（只差收據）時在寫入的 CAS 裡做同一筆
				// 證明（見 record_late_payment()）。我方主動呼叫的來源（沒有查單）照舊 unapplied。
				if ( null !== $verified_amount ) {
					$late = self::record_on_paid_order( $order_id, $merchant_trade_no, $trade_no, $verified_amount, $source );
					if ( null !== $late ) {
						return self::warn_card_not_vaulted( $late, $order, $data, $source );
					}
				}
				return self::unapplied_outcome( $order_id, $data, $trade_no, $source, 'paid_state_without_same_payment_receipt' );
			}
			$status = self::STATUS_ALREADY_PAID;
			if ( '' === trim( (string) ( $transition['receipt_id'] ?? '' ) ) ) {
				$transition['receipt_id'] = $receipt;
			}
			// 訂單已由這一筆付清：恢復後還沒寄的店家信交核心補寄（resend_restore_notice()）。
			self::resend_restore_notice( $order_id );
		}

		return self::outcome( $status, '', self::vault_card( $order, $data, $source, $transition ) );
	}

	/**
	 * RtnCode≠1：推進到 failed（與 AIO 通知同一處置），顧客從核心的重新付款入口再試一次
	 * （新的 attempt → 新的 MerchantTradeNo）。
	 *
	 * @return array{status:string,message:string,vault:string,retryable:bool}
	 */
	public static function mark_failure( object $order, array $data, string $source, ?array $claim = null, ?array $verified_identity = null ): array {
		$order_id   = (int) ( $order->id ?? 0 );
		$order_info = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$message    = sanitize_text_field( (string) ( $data['RtnMsg'] ?? '' ) );
		$rtn_code   = EcpgClient::parse_result_code( $data['RtnCode'] ?? null );
		if ( null === $rtn_code || 1 === $rtn_code || EcpgClient::RTN_PENDING_CONFIRMATION === $rtn_code ) {
			return self::outcome( self::STATUS_REJECTED, '失敗代碼格式或狀態無法確認。' );
		}
		if ( null === $claim ) {
			$identity = self::settlement_identity( $verified_identity );
			if ( null === $identity || ! hash_equals( $identity['merchant_id'], (string) ( $data['MerchantID'] ?? '' ) ) ) {
				return self::outcome( self::STATUS_REJECTED, 'MerchantID 與已驗證的付款憑證不符。' );
			}
			$card_info = is_array( $data['CardInfo'] ?? null ) ? $data['CardInfo'] : [];
			$amount = EcpayAmount::from_wire( $order_info['TradeAmt'] ?? $card_info['Amount'] ?? null ) ?? 0;
			$current = OrderPaymentDetail::read( $order_id );
			if ( null === $current ) {
				return self::outcome( self::STATUS_PERSIST_FAILED, '付款資料讀取失敗。', self::VAULT_SKIPPED, true );
			}
			$claim = EcpayPaymentAttempt::callback_claim(
				$order,
				$current,
				(string) ( $order_info['MerchantTradeNo'] ?? '' ),
				$amount,
				(string) ( $data['MerchantID'] ?? '' ),
				$identity['environment'],
				EcpayPaymentAttempt::ACTION_FAILURE
			);
		}
		if ( null === $claim ) {
			return self::outcome( self::STATUS_REJECTED, '失敗結果不屬於目前付款嘗試。' );
		}
		$transition = YSPaymentLifecycleService::mark_failed(
			$order_id,
			self::detail_dto( $data, (string) ( $order_info['MerchantTradeNo'] ?? '' ), (string) ( $order_info['TradeNo'] ?? '' ) ),
			'webhook_' . $source,
			'failed',
			EcpayPaymentAttempt::callback_guard( $claim ),
			EcpayPaymentAttempt::callback_lifecycle_options(
				$claim,
				EcpayPaymentAttempt::callback_detail_patch( $claim )
			)
		);
		if ( is_array( $transition ) && 'stale' === (string) ( $transition['outcome'] ?? '' ) ) {
			return self::outcome( self::STATUS_REJECTED, '失敗結果屬於先前的付款嘗試。' );
		}
		if ( is_array( $transition ) && empty( $transition['success'] ) && ! empty( $transition['retryable'] ) ) {
			return self::outcome( self::STATUS_PERSIST_FAILED, '失敗狀態寫入失敗。', self::VAULT_SKIPPED, true );
		}
		if ( is_array( $transition ) && empty( $transition['success'] ) ) {
			// A non-retryable lifecycle refusal means this callback did not own a
			// legal pending -> failed transition (for example the order already
			// settled). It is handled, but it must not be advertised to the browser
			// as a fresh provider failure with a new repay path.
			return self::outcome( self::STATUS_REJECTED, '失敗結果與目前訂單狀態不相容。' );
		}
		return self::outcome( self::STATUS_FAILED, '' !== $message ? $message : '綠界回報授權失敗。' );
	}

	/**
	 * A provider-level failure may have no decrypted Data envelope. Rebuild only
	 * the current attempt identity from locally persisted facts, then use the same
	 * guarded lifecycle path as a normal signed failure response.
	 */
	public static function mark_hosted_failure(
		object $order,
		string $merchant_trade_no,
		string $source,
		?int $rtn_code,
		string $message,
		?array $verified_identity = null
	): array {
		$order_id = (int) ( $order->id ?? 0 );
		$current  = OrderPaymentDetail::read( $order_id );
		$identity = self::settlement_identity( $verified_identity );
		$amount = EcpayAmount::from_wire( $current['ecpay_charged_amount'] ?? null );
		if ( null === $identity || ! is_array( $current ) || null === $amount ) {
			return self::outcome( self::STATUS_PERSIST_FAILED, '付款資料讀取失敗。', self::VAULT_SKIPPED, true );
		}

		$data = [
			'MerchantID' => $identity['merchant_id'],
			'RtnCode'    => null === $rtn_code ? 0 : $rtn_code,
			'RtnMsg'     => sanitize_text_field( $message ),
			'OrderInfo'  => [
				'MerchantTradeNo' => $merchant_trade_no,
				'TradeAmt'         => $amount,
				'TradeNo'          => '',
			],
		];
		return self::mark_failure( $order, $data, $source, null, $identity );
	}

	/**
	 * 向綠界 QueryTrade 核對一份沒有完整性保護的回呼（v0.5.14）。只回判定，不寫任何狀態。
	 *
	 * 檢查與 {@see \YangSheep\YSCartEcpay\Payment\EcpgPaymentReconciler} 同一套：查單成功、送查單的
	 * 憑證快照等於解回呼的那一份、MerchantID 與 MerchantTradeNo 相符、TradeAmt 等於建單時實際送出的
	 * `ecpay_charged_amount`；已付款還要有 TradeNo，且與回呼帶的 TradeNo 相同。
	 *
	 * 🔴 log 只寫訂單編號、來源與原因代碼：查單回應裡有卡號片段，憑證更不能進 log。
	 *
	 * $expected_amount：已歸檔付款嘗試的回呼要對那次嘗試的建單金額，不是目前付款嘗試的；呼叫端傳
	 * historical_callback_matches() 已對過的金額。null＝用付款明細的 ecpay_charged_amount（目前付款嘗試）。
	 *
	 * @param array<string,mixed>                          $detail
	 * @param array{merchant_id:string,environment:string} $identity
	 * @return array{state:string,data:array<string,mixed>,amount:int}
	 */
	private static function query_provider( int $order_id, array $detail, string $merchant_trade_no, array $identity, string $callback_trade_no, string $source, ?int $expected_amount = null ): array {
		// 🔴 fail closed：查不了單就不改狀態，絕不退回「照回呼內容」。
		if ( ! method_exists( EcpgClient::class, 'query_trade' ) ) {
			YSLogger::error( 'ecpay', 'CRITICAL: ECPG 查單功能不存在，回呼不變更訂單', [
				'order_id' => $order_id,
				'source'   => $source,
			] );
			return self::verdict( self::VERIFY_UNKNOWN );
		}

		$result  = ( new EcpgClient() )->query_trade( $merchant_trade_no );
		$outcome = (string) ( $result['outcome'] ?? '' );
		$context = is_array( $result['credential_context'] ?? null ) ? $result['credential_context'] : [];
		if ( EcpgClient::OUTCOME_SUCCESS !== $outcome
			|| ! self::same_string( $identity['merchant_id'], $context['merchant_id'] ?? null )
			|| ! self::same_string( $identity['environment'], $context['environment'] ?? null ) ) {
			YSLogger::warning( 'ecpay', 'ECPG 回呼查單結果不明，不變更訂單，交給收尾排程', [
				'order_id' => $order_id,
				'source'   => $source,
				'outcome'  => $outcome,
			] );
			return self::verdict( self::VERIFY_UNKNOWN );
		}

		$data     = is_array( $result['data'] ?? null ) ? $result['data'] : [];
		$info     = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$expected = self::positive_amount( $expected_amount ?? $detail['ecpay_charged_amount'] ?? null );
		if ( null === $expected ) {
			YSLogger::warning( 'ecpay', 'ECPG 付款明細沒有可核對的建單金額，回呼不變更訂單', [
				'order_id' => $order_id,
				'source'   => $source,
			] );
			return self::verdict( self::VERIFY_UNKNOWN );
		}

		$trade_status   = EcpgClient::trade_status( $data );
		$query_trade_no = is_string( $info['TradeNo'] ?? null ) ? trim( $info['TradeNo'] ) : '';
		$reason         = '';
		if ( ! self::same_string( $identity['merchant_id'], $data['MerchantID'] ?? null ) ) {
			$reason = 'merchant_id';
		} elseif ( ! self::same_string( $merchant_trade_no, $info['MerchantTradeNo'] ?? null ) ) {
			$reason = 'merchant_trade_no';
		} elseif ( $expected !== self::positive_amount( $info['TradeAmt'] ?? null ) ) {
			$reason = 'amount';
		} elseif ( '1' === $trade_status && '' === $query_trade_no ) {
			$reason = 'trade_no_missing';
		} elseif ( '' !== $callback_trade_no && '' !== $query_trade_no && ! hash_equals( $callback_trade_no, $query_trade_no ) ) {
			$reason = 'trade_no';
		}
		if ( '' !== $reason ) {
			YSLogger::warning( 'ecpay', 'ECPG 回呼與綠界查單結果不符，不變更訂單', [
				'order_id' => $order_id,
				'source'   => $source,
				'reason'   => $reason,
			] );
			return self::verdict( self::VERIFY_MISMATCH );
		}

		if ( '1' === $trade_status ) {
			return self::verdict( self::VERIFY_PAID, $data, $expected );
		}
		if ( null !== $trade_status && isset( self::QUERY_NOT_ESTABLISHED_STATES[ $trade_status ] ) ) {
			return self::verdict( self::VERIFY_NOT_ESTABLISHED, $data, $expected );
		}
		if ( self::QUERY_PROCESSING_STATE === $trade_status ) {
			return self::verdict( self::VERIFY_PROCESSING, $data, $expected );
		}
		YSLogger::warning( 'ecpay', 'ECPG 綠界查單回報無法判定的交易狀態，不變更訂單', [
			'order_id' => $order_id,
			'source'   => $source,
		] );
		return self::verdict( self::VERIFY_UNKNOWN );
	}

	/**
	 * 查單沒有確認回呼內容時的回應：不符＝拒絕（ACK、不改）；不明、處理中或尚未付款＝unverified（不改、可重送）。
	 * 回報已付款的回呼查單不符時，呼叫端改走 success_not_applied()，不到這裡；這裡的「不符＝拒絕」只剩失敗方向。
	 */
	private static function unverified_outcome( string $state ): array {
		return self::VERIFY_MISMATCH === $state
			? self::outcome( self::STATUS_REJECTED, '回呼內容與綠界查單結果不符。' )
			: self::outcome( self::STATUS_UNVERIFIED, '向綠界查單沒有得到這筆交易的最後結果（查詢沒有成功、處理中或還沒有付款），這次沒有更新訂單。', self::VAULT_SKIPPED, true );
	}

	/** @return array{state:string,data:array<string,mixed>,amount:int} */
	private static function verdict( string $state, array $data = [], int $amount = 0 ): array {
		return [ 'state' => $state, 'data' => $data, 'amount' => $amount ];
	}

	private static function same_string( string $expected, mixed $actual ): bool {
		return '' !== $expected && is_string( $actual ) && hash_equals( $expected, $actual );
	}

	/** 正整數金額（整數或十進位字串，不收小數、正負號與前導零）；其他回 null。 */
	private static function positive_amount( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : null;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[1-9][0-9]{0,17}$/D', $value ) ) {
			return null;
		}
		return (int) $value;
	}

	/** @return array{merchant_id:string,environment:string}|null */
	private static function settlement_identity( ?array $verified_identity ): ?array {
		if ( null === $verified_identity ) {
			$credentials = Settings::payment_credentials();
			$verified_identity = [
				'merchant_id' => (string) ( $credentials['merchant_id'] ?? '' ),
				'environment' => ! empty( $credentials['test_mode'] ) ? 'stage' : 'live',
			];
		}
		$merchant_id = $verified_identity['merchant_id'] ?? null;
		$environment = $verified_identity['environment'] ?? null;
		if ( ! is_string( $merchant_id )
			|| '' === $merchant_id
			|| ! is_string( $environment )
			|| ! in_array( $environment, [ 'stage', 'live' ], true ) ) {
			return null;
		}
		return [ 'merchant_id' => $merchant_id, 'environment' => $environment ];
	}

	/**
	 * 履約狀態的重送不會從 Core transition 取得 receipt；只接受原付款 CAS
	 * 已原子寫下、且仍對應目前 attempt 的 processing receipt，不另造一張。
	 */
	private static function existing_paid_receipt( int $order_id ): string {
		if ( $order_id <= 0
			|| ! class_exists( YSPaymentDetailStore::class )
			|| ! method_exists( YSPaymentDetailStore::class, 'read' )
			|| ! class_exists( YSPaymentEffects::class )
			|| ! method_exists( YSPaymentEffects::class, 'receipt_id' )
			|| ! method_exists( YSPaymentEffects::class, 'receipt' ) ) {
			return '';
		}

		$detail = YSPaymentDetailStore::read( $order_id );
		if ( ! is_array( $detail ) ) {
			return '';
		}
		$receipt = YSPaymentEffects::receipt_id( $order_id, 'processing', $detail );
		$row     = '' !== $receipt ? YSPaymentEffects::receipt( $detail, $receipt ) : [];

		return is_array( $row ) && 'processing' === (string) ( $row['target'] ?? '' )
			? $receipt
			: '';
	}

	/** 這張付款收據上的存卡副作用是否已完成。 */
	private static function receipt_vault_done( int $order_id, string $receipt ): bool {
		$detail  = YSPaymentDetailStore::read( $order_id );
		$row     = is_array( $detail ) ? YSPaymentEffects::receipt( $detail, $receipt ) : [];
		$effects = is_array( $row['effects'] ?? null ) ? $row['effects'] : [];
		$vault   = is_array( $effects[ self::CARD_VAULT_EFFECT ] ?? null ) ? $effects[ self::CARD_VAULT_EFFECT ] : [];

		return YSPaymentEffects::STATE_DONE === (string) ( $vault['state'] ?? '' );
	}

	/**
	 * 同一筆付款已經入帳的證明，重讀訂單（不用呼叫端手上可能過時的物件）：訂單在已付款／履約狀態、這筆付款的
	 * TradeNo 就是訂單上記的那一筆，而且目前付款嘗試的 processing 收據在。回傳收據 ID；任一條不成立回 ''。
	 *
	 * 「訂單上記的那一筆」：訂單列的 gateway_trade_no 有值就只看它（回呼與 confirm 的已付款 CAS 一起寫；在已付款狀態
	 * 不會是續約被拒時寫下的那種），有值但不同就是另一筆付款。沒有值時看付款明細（核心收尾排程的已付款 CAS 只把交易
	 * 編號併進付款明細，不寫這個欄位），見 detail_trade_no_equals()。
	 */
	private static function same_payment_receipt( int $order_id, string $trade_no ): string {
		if ( $order_id <= 0 || '' === $trade_no ) {
			return '';
		}
		YSOrder::forget( $order_id );
		$fresh = YSOrder::find( $order_id );
		if ( ! is_object( $fresh ) || ! isset( self::PAID_FULFILLMENT_STATES[ (string) ( $fresh->status ?? '' ) ] ) ) {
			return '';
		}
		$same_trade = '' !== self::stored_trade_no( $fresh )
			? self::stored_trade_no_equals( $fresh, $trade_no )
			: self::detail_trade_no_equals( $order_id, $trade_no );
		if ( ! $same_trade ) {
			return '';
		}

		return self::existing_paid_receipt( $order_id );
	}

	/**
	 * 付款明細記的交易編號是否就是這個 TradeNo：gateway_trade_no 與 trade_no 之中有值的都要相同，而且至少一個有值。
	 * 只在訂單列沒有 gateway_trade_no 時用。
	 */
	private static function detail_trade_no_equals( int $order_id, string $trade_no ): bool {
		if ( '' === $trade_no
			|| ! class_exists( YSPaymentDetailStore::class )
			|| ! method_exists( YSPaymentDetailStore::class, 'read' ) ) {
			return false;
		}
		$detail = YSPaymentDetailStore::read( $order_id );

		return is_array( $detail ) && self::detail_records_trade_no( $detail, $trade_no );
	}

	/** 這份付款明細記的交易編號（gateway_trade_no、trade_no 有值的）是否都是這個 TradeNo，而且至少一個有值。 */
	private static function detail_records_trade_no( array $detail, string $trade_no ): bool {
		$seen = false;
		foreach ( [ 'gateway_trade_no', 'trade_no' ] as $key ) {
			$value = is_string( $detail[ $key ] ?? null ) ? trim( $detail[ $key ] ) : '';
			if ( '' === $value ) {
				continue;
			}
			if ( ! hash_equals( $value, $trade_no ) ) {
				return false;
			}
			$seen = true;
		}

		return $seen;
	}

	/**
	 * 回報已付款的結果這次沒有記到這一筆付款（屬於已歸檔的付款嘗試、綁不上、stale、沒帶 TradeNo、與查單不符）。
	 *
	 * 只有 attempt_stale（claim 綁得上、核心 CAS 判 stale）會做同一筆證明：那是另一條路可能剛把同一筆付款記好的唯一情況；
	 * 證明成立才回 already_paid（恢復後還沒寄的店家信交核心補寄，見 resend_restore_notice()）。其他原因（已歸檔、綁不上、沒帶 TradeNo、與查單不符）這份結果本來就不屬於目前付款嘗試，
	 * 不做證明、一律 unapplied。這條路沒有綁上目前付款嘗試，不從這份 payload
	 * 存卡：payload 帶 BindCardID（而且有會員）時，收據上的存卡已完成才算 done，否則回 failed，ReturnURL 不 ACK，等重送
	 * 走正常路徑存卡（BindCardID 只在這份 payload 裡）。
	 * 要查單的來源遇到已歸檔、或綁不上而訂單已付款時先走 late_paid()（查單核實後留記錄＋訂單備註；
	 * 訂單列記的就是這一筆也在那裡查單、做同一筆證明），到這裡的是我方主動呼叫的來源、沒帶 TradeNo、stale 等。
	 *
	 * @return array{status:string,message:string,vault:string,retryable:bool}
	 */
	private static function success_not_applied( object $order, array $data, string $trade_no, string $source, string $reason ): array {
		$order_id = (int) ( $order->id ?? 0 );
		// 只有「claim 綁得上、核心 CAS 判 stale」可能是另一條路剛把同一筆記好；其餘原因這份結果本來就不屬於目前付款嘗試。
		$receipt  = 'attempt_stale' === $reason ? self::same_payment_receipt( $order_id, $trade_no ) : '';
		if ( '' === $receipt ) {
			return self::unapplied_outcome( $order_id, $data, $trade_no, $source, $reason );
		}

		$vault = self::VAULT_SKIPPED;
		if ( '' !== trim( (string) ( $data['BindCardID'] ?? '' ) ) && (int) ( $order->customer_id ?? 0 ) > 0 ) {
			$vault = self::receipt_vault_done( $order_id, $receipt ) ? self::VAULT_DONE : self::VAULT_FAILED;
			if ( self::VAULT_FAILED === $vault ) {
				YSLogger::warning( 'ecpay', 'ECPG 同一筆付款已入帳，但這份結果帶的卡還沒存好，要求重送', [
					'order_id' => $order_id,
					'source'   => $source,
					'reason'   => $reason,
				] );
			}
		}
		self::resend_restore_notice( $order_id );

		return self::outcome( self::STATUS_ALREADY_PAID, '', $vault );
	}

	/**
	 * 回報已付款的結果沒有記到這一筆付款，也沒有同一筆已入帳的證明。不改狀態、不存卡，記 CRITICAL（只寫訂單、
	 * 來源、原因代碼、MerchantTradeNo 與 TradeNo，不寫卡號片段與 BindCardID），回可重送的 unapplied，ReturnURL 不 ACK。
	 *
	 * 查單核實的已歸檔／重複付款改由 record_late_payment() 在付款明細留記錄、用核心 with_note()
	 * 加訂單備註，落盤才 ACK；到這裡的只剩沒辦法核實或不能記的：沒帶 TradeNo、查單不符、stale、綁不上而訂單還開著或已結束、
	 * 我方主動呼叫的來源。訂單列記的就是這一筆（只差收據）時也查單、做同一筆證明，不再到這裡（我方主動呼叫的來源除外）。
	 *
	 * 綠界送來的兩種通知（ReturnURL、OrderResultURL）、原因是金額或編號對不上時，另交核心留訂單備註、通知店家（notify_core_unmatched()）。
	 *
	 * @return array{status:string,message:string,vault:string,retryable:bool}
	 */
	private static function unapplied_outcome( int $order_id, array $data, string $trade_no, string $source, string $reason ): array {
		$order_info = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		YSLogger::error( 'ecpay', 'CRITICAL: ECPG 綠界回報已付款，但沒有記到這張訂單；訂單沒有改成已付款，不 ACK，等待綠界重送或人工核對', [
			'order_id'          => $order_id,
			'source'            => $source,
			'reason'            => $reason,
			'merchant_trade_no' => substr( sanitize_text_field( (string) ( $order_info['MerchantTradeNo'] ?? '' ) ), 0, 40 ),
			'trade_no'          => substr( $trade_no, 0, 40 ),
		] );
		if ( isset( self::PROVIDER_VERIFIED_SOURCES[ $source ], self::UNMATCHED_REASONS[ $reason ] )
			&& ! in_array( $data['SimulatePaid'] ?? $order_info['SimulatePaid'] ?? null, [ 1, '1' ], true ) ) {
			$card_info = is_array( $data['CardInfo'] ?? null ) ? $data['CardInfo'] : [];
			self::notify_core_unmatched( $order_id, (string) ( $order_info['MerchantTradeNo'] ?? '' ), $trade_no, $order_info['TradeAmt'] ?? $card_info['Amount'] ?? null );
		}

		return self::outcome( self::STATUS_UNAPPLIED, '綠界回報的付款沒有記到這張訂單，等待重送或人工核對。', self::VAULT_SKIPPED, true );
	}

	/**
	 * 綠界已收到錢，但金額或編號和這張訂單對不上、沒有入帳：交核心留訂單備註、寄店家信（核心 3.0.6
	 * YSPaymentSettlementPolicy::notify_unmatched_payment()）。同一筆交易各一次，重送再呼叫也是；還沒付款的訂單從這時起不自動取消、不開放
	 * 顧客重新付款。核心沒有這支時（3.0.5.x）由外掛在訂單加一則備註（note_unmatched()）。不改外掛的回應，一般綠界通知與站內付共用。
	 *
	 * 呼叫端要先確認：驗章（或解密）通過、RtnCode 是 1、不是模擬付款。
	 * 通知的 MerchantTradeNo 不是訂單目前那一次時，告訴核心這筆錢屬於先前那次付款：目前這一次失敗也不開放重新付款，要店家核對。
	 *
	 * @param mixed $amount 綠界回報的金額原值；讀不出來時核心寫「不明」
	 */
	public static function notify_core_unmatched( int $order_id, string $merchant_trade_no, string $trade_no, mixed $amount ): void {
		if ( ! class_exists( YSPaymentSettlementPolicy::class ) || ! method_exists( YSPaymentSettlementPolicy::class, 'notify_unmatched_payment' ) ) {
			self::note_unmatched( $order_id, $merchant_trade_no, $trade_no, $amount );
			return;
		}
		$detail = OrderPaymentDetail::read( $order_id );
		$noted  = YSPaymentSettlementPolicy::notify_unmatched_payment( $order_id, [
			'provider_name'   => '綠界',
			'trade_no'        => $trade_no,
			'mer_trade_no'    => $merchant_trade_no,
			'paid_amount_raw' => is_int( $amount ) || is_string( $amount ) ? $amount : null,
			'currency'        => 'TWD',
			'earlier_attempt' => null !== $detail && ! EcpayPaymentAttempt::is_current_merchant_trade_no( $detail, $merchant_trade_no ),
		] );
		if ( ! $noted ) {
			YSLogger::warning( 'ecpay', '綠界回報已付款，但金額或編號和訂單對不上；核心沒有留下這一筆的訂單備註，請到綠界後台核對', [
				'order_id'          => $order_id,
				'merchant_trade_no' => substr( $merchant_trade_no, 0, 40 ),
				'trade_no'          => substr( $trade_no, 0, 40 ),
			] );
		}
	}

	/**
	 * 核心還沒有 notify_unmatched_payment()：在訂單加一則備註，讓店家看得到這筆錢；不改訂單狀態、不寄信。
	 * 同一句備註已經在就不再加，綠界重送不會重複。更舊、連 with_note() 都沒有的核心不寫。
	 *
	 * @param mixed $amount 綠界回報的金額原值；讀不出來時寫「不明」
	 */
	private static function note_unmatched( int $order_id, string $merchant_trade_no, string $trade_no, mixed $amount ): void {
		if ( ! method_exists( YSPaymentSettlementPolicy::class, 'with_note' ) ) {
			return;
		}
		$shown = static function ( mixed $value ): string {
			$text = is_int( $value ) || is_string( $value ) ? substr( trim( sanitize_text_field( (string) $value ) ), 0, 40 ) : '';
			return '' === $text ? '不明' : $text;
		};
		$note  = sprintf(
			'綠界回報付款成功（綠界訂單編號 %1$s，交易編號 %2$s，金額 %3$s），但金額或編號和這張訂單對不上，沒有入帳，訂單狀態沒有改變，也不會自動退款。請到綠界後台核對並人工處理。',
			$shown( $merchant_trade_no ),
			$shown( $trade_no ),
			$shown( $amount )
		);
		$write = OrderPaymentDetail::mutate( $order_id, static function ( array $detail ) use ( $note ): array {
			$notes = is_array( $detail['notes'] ?? null ) ? $detail['notes'] : [];
			return in_array( $note, array_column( $notes, 'note' ), true ) ? $detail : self::with_order_note( $detail, $note );
		} );
		if ( ! $write->is_persisted() ) {
			YSLogger::warning( 'ecpay', '綠界回報已付款，但金額或編號和訂單對不上；核心沒有留下這一筆的訂單備註，請到綠界後台核對', [
				'order_id'          => $order_id,
				'merchant_trade_no' => substr( $merchant_trade_no, 0, 40 ),
				'trade_no'          => substr( $trade_no, 0, 40 ),
			] );
		}
	}

	/**
	 * 訂單列上已存的 gateway_trade_no；沒有就是空字串。核心已付款的 CAS 會寫；核心續約扣款被綠界明確拒絕時，mark_failed
	 * 也會寫（YSSubscriptionRenewalPaymentCoordinator），所以它相同不代表那筆款已入帳。
	 */
	private static function stored_trade_no( object $order ): string {
		return is_string( $order->gateway_trade_no ?? null ) ? trim( $order->gateway_trade_no ) : '';
	}

	/** 訂單列上已存的 gateway_trade_no 是否就是這個 TradeNo。 */
	private static function stored_trade_no_equals( object $order, string $trade_no ): bool {
		$stored = self::stored_trade_no( $order );
		return '' !== $stored && '' !== $trade_no && hash_equals( $stored, $trade_no );
	}

	/**
	 * 「已結束、未付款」的訂單狀態。
	 *
	 * 外掛的 CLOSED_UNPAID_FALLBACK 併入核心的 YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES（2.69.9 起有，核心自己
	 * 判斷要不要發「關單後收款」通知也用它）；沒有這份清單的舊核心就只有備援。原本有核心清單時整份
	 * 取代備援，2.69.9～3.0.1 的清單沒有 refunded，refunded 訂單因此掉出這個集合，改成併入。待付款（核心 mark_paid 允許
	 * 的來源）與已付款／履約中的狀態一律排除，即使清單列了也不算。
	 * 一般綠界通知晚到的成功付款（EcpayLatePaidNotify）用同一份集合，所以是 public。
	 *
	 * @return array<string,true>
	 */
	public static function closed_unpaid_states(): array {
		$source = self::CLOSED_UNPAID_FALLBACK;
		$core   = YSPaymentSettlementPolicy::class . '::CLOSED_UNPAID_STATUSES';
		if ( class_exists( YSPaymentSettlementPolicy::class ) && defined( $core ) && is_array( constant( $core ) ) ) {
			$source = array_merge( self::CLOSED_UNPAID_FALLBACK, constant( $core ) );
		}
		$states = [];
		foreach ( $source as $status ) {
			if ( is_string( $status ) && '' !== $status
				&& ! isset( self::FAILURE_FROM_STATES[ $status ] )
				&& ! isset( self::PAID_FULFILLMENT_STATES[ $status ] ) ) {
				$states[ $status ] = true;
			}
		}
		return $states;
	}

	/**
	 * 已付款訂單收到同一筆交易的成功回呼＝重送，不再查單。
	 *
	 * 條件：訂單在已付款／履約狀態、已存的 gateway_trade_no 等於回呼的 TradeNo、目前付款嘗試的 processing 收據在（訂單列
	 * 記的就是這一筆不夠，沒有收據不准直接當重送，要查單），而且沒有還沒做完的存卡——回呼沒帶 BindCardID、
	 * 沒有會員，或這張付款收據上的存卡已經完成。存卡還沒完成就照舊查單、照舊存卡。
	 */
	private static function settled_paid_replay( object $order, array $data, string $callback_trade_no ): bool {
		if ( ! isset( self::PAID_FULFILLMENT_STATES[ (string) ( $order->status ?? '' ) ] )
			|| ! self::stored_trade_no_equals( $order, $callback_trade_no ) ) {
			return false;
		}
		$order_id = (int) ( $order->id ?? 0 );
		$receipt  = self::existing_paid_receipt( $order_id );
		if ( '' === $receipt ) {
			return false;
		}
		if ( '' === trim( (string) ( $data['BindCardID'] ?? '' ) ) || (int) ( $order->customer_id ?? 0 ) <= 0 ) {
			return true;
		}

		return self::receipt_vault_done( $order_id, $receipt );
	}

	/** 已結束訂單的這筆付款是否已經留過記號。 */
	private static function paid_after_close_recorded( array $detail, string $trade_no ): bool {
		$ledger = $detail[ self::PAID_AFTER_CLOSE_KEY ] ?? null;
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
	 * 記號裡同一筆交易記的金額和這一次不同。
	 * 記號照舊算已記（paid_after_close_recorded()），呼叫端記 CRITICAL「同一筆交易金額與記號不符」後照原本的結果回（ACK）。
	 * 綠界重送帶的金額每次都一樣，回 500 永遠不會好。這一次的金額不明（$amount 是 null 或 0，例如回呼沒帶 TradeAmt）時不比。
	 */
	private static function paid_after_close_amount_conflict( array $detail, string $trade_no, ?int $amount ): bool {
		$ledger = $detail[ self::PAID_AFTER_CLOSE_KEY ] ?? null;
		if ( '' === $trade_no || null === $amount || $amount <= 0 || ! is_array( $ledger ) ) {
			return false;
		}
		foreach ( $ledger as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['trade_no'] ?? null ) && hash_equals( $entry['trade_no'], $trade_no )
				&& is_int( $entry['amount'] ?? null ) && $entry['amount'] !== $amount ) {
				return true;
			}
		}
		return false;
	}

	/** 同一筆交易金額與記號不符（paid_after_close_amount_conflict()）：只記 CRITICAL，不改結果。log 不寫金額以外的付款資料。 */
	private static function log_paid_after_close_amount_conflict( int $order_id, string $source, string $trade_no, int $amount ): void {
		YSLogger::error( 'ecpay', 'CRITICAL: ECPG 已結束訂單收到的付款與記號是同一筆交易，但金額與記號不符；記號不改寫，請到綠界後台核對這一筆的實收金額', [
			'order_id' => $order_id,
			'source'   => $source,
			'trade_no' => substr( $trade_no, 0, 40 ),
			'amount'   => $amount,
		] );
	}

	/**
	 * 已結束、未付款的訂單收到綠界查單證實的付款。
	 *
	 * 核心不會把已結束的訂單改回已付款，也不自動退款：呼叫端的 mark_paid 被訂單狀態擋下時，核心照它既有的處理。
	 * 核心 2.69.9 起另外通知店家並寫訂單備註，但有三種例外：2.69.9 以前的核心只記 warning；
	 * 2.69.9～3.0.1 的核心清單沒有 refunded，refunded 訂單不通知；有結算契約的續訂單在任何版本都不通知。這些情況店家
	 * 只看得到這裡的 CRITICAL log 與記號。這裡只在 payment_detail 留一筆本外掛的記號（同一筆交易一筆，用訂單狀態
	 * 釘住 CAS），讓同一份回呼重送時不再查單，並記 CRITICAL 交人工對帳。記號沒落盤就不 ACK，讓綠界重送。
	 *
	 * 重複付款、訂單備註與店家信：
	 *   - $paid_by＝確定重複付款時付清訂單的那一筆交易編號（closed_paid_by()；不確定＝''）。CRITICAL 與訂單備註用同一個判準：
	 *     只有確定時才寫重複付款。
	 *   - 一筆款只留一則備註：在留記號的同一次寫入看最新的付款明細，核心已為這一筆寫過「已結束訂單收到付款」的備註
	 *     （core_noted_paid_after_close()），外掛只加一則補充說明（綠界訂單編號、金額這些核心沒有的；確定重複時加付清的那一筆與
	 *     「請到綠界後台人工退款」）；核心沒寫才加外掛完整的一則（closed_payment_note()）。記號已在（重送、並行）就什麼都不加。
	 *   - 錢的紀錄（記號）寫好就回 paid_after_close（ReturnURL ACK）。這一次是我們寫下記號、而核心沒有為這一筆認領店家通知
	 *     （core_claimed_paid_after_close()）＝店家信沒寄出：外掛那一則備註後面接一句說明（mail_not_sent_note()，同一次寫入），
	 *     寫好後記 error（report_mail_not_sent()），不回 500。原因在寫備註前查一次（mail_not_sent_reason()），CAS 重跑沿用。
	 * 核心刻意不通知的原付款重送（core_skips_original_payment_replay()）是預期的重送，店家不用做事：
	 * log 記 info（無需處理），不記 CRITICAL；其他情況照舊 CRITICAL 與人工處理字樣。回給呼叫端的結果也一樣（paid_after_close_outcome()）。
	 *
	 * $blocked＝核心入帳以金額或幣別不符拒絕（credit_superseded()）：核心的備註與店家信走它的 blocked 紀錄，核心是否已寫備註、
	 * 已認領店家信改看那一份（core_noted_blocked_payment()、core_claimed_blocked_payment()）。沒有帶 $blocked、核心卻只留了 blocked 紀錄
	 * （續約單對不出是哪一期，或金額和訂單不符）也看那一份；店家信已認領的話，那一則備註寫了原因、交易編號與金額，外掛只留記號，不加備註。
	 *
	 * @return array{status:string,message:string,vault:string,retryable:bool,original_replay?:true}
	 */
	private static function record_paid_after_close( object $order, string $status, string $merchant_trade_no, string $trade_no, int $amount, string $source, string $paid_by = '', bool $blocked = false ): array {
		$order_id        = (int) ( $order->id ?? 0 );
		$amount_conflict = false;
		// 店家信沒寄出的原因（null＝這一次沒有寫下記號，或核心已認領、刻意不通知）；$reason_cache 讓 CAS 重跑不再查範本。
		$mail_reason  = null;
		$reason_cache = null;
		// 核心是否把這一筆當成訂單原付款的重送、刻意不通知（站內付的訂單列不能單獨證明付過款）。
		// 決定外掛備註的寫法與要不要寫店家信沒寄出的說明。
		$original_replay = self::core_skips_original_payment_replay( $order, $trade_no, false );
		$write           = OrderPaymentDetail::mutate(
			$order_id,
			static function ( array $detail ) use ( $merchant_trade_no, $trade_no, $amount, $source, $paid_by, $original_replay, $blocked, &$amount_conflict, &$mail_reason, &$reason_cache ): ?array {
				$amount_conflict = false;
				$mail_reason     = null;
				$in_blocked      = $blocked || self::core_only_blocked( $detail, $trade_no );
				$core_claimed    = $in_blocked
					? self::core_claimed_blocked_payment( $detail, $trade_no )
					: self::core_claimed_paid_after_close( $detail, $trade_no );
				if ( self::paid_after_close_recorded( $detail, $trade_no ) ) {
					// 同一筆交易金額不同也算已記，不改寫記號；寫入後記 CRITICAL。
					$amount_conflict = self::paid_after_close_amount_conflict( $detail, $trade_no, $amount );
					return $detail;
				}
				$ledger = $detail[ self::PAID_AFTER_CLOSE_KEY ] ?? [];
				if ( ! is_array( $ledger ) || ! array_is_list( $ledger ) ) {
					return null; // 讀不懂的記號不覆寫，也不加備註。
				}
				$ledger[] = [
					'trade_no'    => $trade_no,
					'amount'      => $amount,
					'source'      => $source,
					'detected_at' => time(),
				];
				$detail[ self::PAID_AFTER_CLOSE_KEY ] = $ledger;
				if ( $in_blocked && ! $blocked && $core_claimed ) {
					return $detail;
				}
				$core_noted = $in_blocked
					? self::core_noted_blocked_payment( $detail, $trade_no )
					: self::core_noted_paid_after_close( $detail, $trade_no );
				$note = self::closed_payment_note( $merchant_trade_no, $trade_no, $amount, $paid_by, $core_noted, $original_replay, self::VERIFIED_BY_QUERY );
				if ( ! $core_claimed && ! $original_replay ) {
					// 核心沒有為這一筆認領店家信＝店家信沒寄出：說明接在同一則外掛備註後面（不另做後台提示）。
					$reason_cache ??= self::mail_not_sent_reason();
					$mail_reason    = $reason_cache;
					$note          .= self::mail_not_sent_note( $mail_reason );
				}
				return self::with_order_note( $detail, $note );
			},
			null,
			true,
			[],
			$status
		);
		if ( ! $write->is_persisted() ) {
			YSLogger::error( 'ecpay', 'CRITICAL: ECPG 已結束訂單收到綠界查單證實的付款，但記錄沒有寫入，要求重送', [
				'order_id' => $order_id,
				'source'   => $source,
				'status'   => $status,
			] );
			return self::outcome( self::STATUS_PERSIST_FAILED, '付款紀錄寫入失敗。', self::VAULT_SKIPPED, true );
		}
		if ( $amount_conflict ) {
			self::log_paid_after_close_amount_conflict( $order_id, $source, $trade_no, $amount );
		}

		$context = [
			'order_id' => $order_id,
			'source'   => $source,
			'status'   => $status,
		];
		if ( $original_replay ) {
			// 核心刻意不通知的原付款重送是核心預期的重送，店家不用做事：記 info（同檔已付款訂單
			// 收到同一筆付款的重送也是 info），不記 CRITICAL、不寫人工處理。
			YSLogger::info( 'ecpay', 'ECPG 已結束訂單收到同一筆付款重送：綠界查單核實就是訂單記錄的原付款，不是新的款項，無需處理', $context );
		} else {
			YSLogger::error( 'ecpay', '' !== $paid_by
				? 'CRITICAL: ECPG 已結束訂單收到綠界查單證實的另一筆付款（重複付款）；訂單沒有改回已付款、不會自動退款，請到綠界後台核對並人工退款或處理'
				: 'CRITICAL: ECPG 已結束訂單收到綠界查單證實的付款；訂單沒有改回已付款、不會自動退款，請到綠界後台核對並人工處理', $context );
		}
		if ( null !== $mail_reason ) {
			self::report_mail_not_sent( $order, $status, $merchant_trade_no, $trade_no, $source, $mail_reason );
		}
		return self::paid_after_close_outcome( $original_replay );
	}

	/**
	 * 已結束訂單收到查單證實的付款（記號已落盤）的結果，狀態都是 paid_after_close（ReturnURL ACK）。
	 * 核心刻意不通知的原付款重送（core_skips_original_payment_replay()）不叫人處理：訊息寫同一筆付款重送、已確認為原付款，另帶
	 * original_replay，OrderResultURL 據此給顧客看「付款已完成」。其他情況（可能是重複付款，要人工核對）訊息照舊。
	 *
	 * @return array{status:string,message:string,vault:string,retryable:bool,original_replay?:true}
	 */
	private static function paid_after_close_outcome( bool $original_replay ): array {
		if ( ! $original_replay ) {
			return self::outcome( self::STATUS_PAID_AFTER_CLOSE, '綠界已收款，但訂單已結束。請到綠界後台核對這筆款項。' );
		}
		$outcome                    = self::outcome( self::STATUS_PAID_AFTER_CLOSE, __( '同一筆付款重送，已確認為訂單記錄的原付款，無需處理。', 'ys-cart-ecpay' ) );
		$outcome['original_replay'] = true;
		return $outcome;
	}

	/**
	 * 已結束訂單收到的這一筆是不是確定的重複付款（一般綠界通知與站內付共用）。確定＝回付清訂單的
	 * 那一筆交易編號，不確定＝''。
	 *
	 * 確定重複付款＝訂單上已經有另一筆成功付款的紀錄，這次又是不同的交易。已結束訂單裡只有已退款能證明之前付過款（已取消、已關閉、
	 * 逾時、失敗、異常、垃圾桶的訂單可能從沒付過款，收到的款走關單後收款，不算重複付款），所以要：
	 *   - 訂單已退款；
	 *   - 訂單列（gateway_trade_no）記著另一筆交易；
	 *   - $row_proves_payment＝true（一般綠界通知：訂單列只由已付款的 CAS 寫）就以訂單列為準；false（站內付：核心續約扣款被綠界拒絕時
	 *     mark_failed 也會寫訂單列）還要付款明細記的交易編號（gateway_trade_no、trade_no 有值的）只有一個、而且不是這一筆。
	 *     核心已付款的 CAS 會把付清的那一筆併進付款明細，退款不改它；付款明細記的就是這一筆＝退掉的就是這一筆，這次是它晚到的重送。
	 *     付款明細還要是綠界回報付款成功的形狀（detail_shows_provider_paid()）。被拒的續約扣款、
	 *     之後人工收款登記（或手動改成已付款）再退款時，付款明細記的交易編號只是被拒的那一筆，不能說「付清這張訂單的是它」。
	 * 已結束的訂單不會再有已付款的 CAS，所以在寫入前讀付款明細即可。
	 */
	public static function closed_paid_by( object $order, string $status, string $trade_no, bool $row_proves_payment ): string {
		$stored = self::stored_trade_no( $order );
		if ( 'refunded' !== $status || '' === $stored || hash_equals( $stored, $trade_no ) ) {
			return '';
		}
		if ( $row_proves_payment ) {
			return $stored;
		}
		$detail = self::core_detail( (int) ( $order->id ?? 0 ) );
		if ( null === $detail || ! self::detail_shows_provider_paid( $detail ) ) {
			return '';
		}
		$recorded = array_values( array_unique( self::detail_trade_nos_of( $detail ) ) );
		return 1 === count( $recorded ) && ! hash_equals( $recorded[0], $trade_no ) ? $recorded[0] : '';
	}

	/**
	 * 核心是否把這一筆當成訂單原付款的重送，刻意不寄「訂單結束後收到款項」信。照核心 b571dfb
	 * YSPaymentSettlementPolicy::notify_paid_after_close() 唯一刻意不通知的條件（:2367-2376，original_payment_replayed），全部成立才算：
	 *   - 核心有 YSOrderRefundEligibility::original_payment_recorded()（和這個判斷同一顆核心提交加入；沒有它的核心不會刻意不通知）；
	 *   - 重讀的訂單在核心的現金道狀態（CORE_CASH_LANE_STATUSES；別的狀態核心不做這個判斷）；
	 *   - 重讀的訂單列（gateway_trade_no）就是這一筆；
	 *   - 核心付款明細的收款狀態讀得懂（讀不懂時核心在這個判斷之前就放棄，也沒有通知）；
	 *   - $row_proves_payment＝false（站內付：被拒的續約扣款也會寫訂單列）時，付款明細還要是綠界回報付款成功的形狀
	 *     （detail_shows_provider_paid()）。否則核心是把被拒的那一筆誤當成原付款，店家其實沒收到通知；
	 *   - original_payment_recorded(重讀的訂單) 回 true（丟例外不算）。
	 * 任一條不成立＝不是核心刻意不通知，店家信沒寄出就要在外掛備註寫明（mail_not_sent_note()）；寧可多寫一句。一般綠界通知與站內付共用。
	 */
	public static function core_skips_original_payment_replay( object $order, string $trade_no, bool $row_proves_payment ): bool {
		if ( '' === $trade_no
			|| ! class_exists( YSOrderRefundEligibility::class )
			|| ! method_exists( YSOrderRefundEligibility::class, 'original_payment_recorded' ) ) {
			return false;
		}
		$order_id = (int) ( $order->id ?? 0 );
		YSOrder::forget( $order_id );
		$fresh = YSOrder::find( $order_id );
		if ( ! is_object( $fresh ) || ! in_array( (string) ( $fresh->status ?? '' ), self::CORE_CASH_LANE_STATUSES, true ) ) {
			return false;
		}
		$row = is_string( $fresh->gateway_trade_no ?? null ) ? trim( $fresh->gateway_trade_no ) : '';
		if ( '' === $row || ! hash_equals( $row, $trade_no ) ) {
			return false;
		}
		$detail = self::core_detail( $order_id );
		if ( null === $detail || ! self::core_settlement_state_readable( $detail ) ) {
			return false;
		}
		if ( ! $row_proves_payment && ! self::detail_shows_provider_paid( $detail ) ) {
			return false;
		}
		try {
			return true === YSOrderRefundEligibility::original_payment_recorded( $fresh );
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}
	}

	/**
	 * 核心付款明細裡已結束訂單的收款狀態（_ys_payment_settlement 與其中的 paid_after_close）是否讀得懂。照核心 b571dfb
	 * notify_paid_after_close() 現金道 CAS 開頭的兩道檢查（:2367-2371）：有這個鍵就要是物件形狀的陣列（不是非空的 list）。
	 *
	 * @param array<string,mixed> $detail
	 */
	private static function core_settlement_state_readable( array $detail ): bool {
		if ( ! array_key_exists( self::CORE_SETTLEMENT_STATE_KEY, $detail ) ) {
			return true;
		}
		$state = $detail[ self::CORE_SETTLEMENT_STATE_KEY ];
		if ( ! is_array( $state ) || ( [] !== $state && array_is_list( $state ) ) ) {
			return false;
		}
		if ( ! array_key_exists( 'paid_after_close', $state ) ) {
			return true;
		}
		$facts = $state['paid_after_close'];
		return is_array( $facts ) && ( [] === $facts || ! array_is_list( $facts ) );
	}

	/**
	 * 付款明細是不是「綠界回報付款成功」寫下的形狀。站內付成功的付款明細（回呼 detail_dto()、
	 * 續約扣款 EcpayEcpgCreditGateway、查單 EcpgPaymentReconciler）都寫 trade_status '1'，或沒有 trade_status 而 response_code
	 * （RtnCode）'1'；被拒的續約扣款留綠界的失敗碼；人工收款登記把 payment_type 蓋成 manual、trade_status 蓋成 manual_collection，
	 * 並留 ys_manual_collection。下面全部成立才算：
	 *   - trade_status 是 '1'；或 trade_status 沒有值而 response_code 是 '1'；
	 *   - response_code 有值時一定是 '1'（失敗碼配 trade_status '1' 是互相矛盾的形狀，不當證據）；
	 *   - payment_type 不是 manual；
	 *   - 沒有 ys_manual_collection 鍵。
	 * 不成立＝付款明細證明不了這個交易編號付過款（它可能只是被拒的續約扣款留下的）。只看正面證據：舊的付款明細沒有這些欄位時也不算。
	 *
	 * @param array<string,mixed> $detail
	 */
	private static function detail_shows_provider_paid( array $detail ): bool {
		$status = self::detail_scalar( $detail, 'trade_status' );
		$code   = self::detail_scalar( $detail, 'response_code' );
		if ( '1' !== $status && ! ( '' === $status && '1' === $code ) ) {
			return false;
		}
		if ( '' !== $code && '1' !== $code ) {
			return false;
		}
		return self::CORE_MANUAL_PAYMENT_TYPE !== self::detail_scalar( $detail, 'payment_type' )
			&& ! array_key_exists( self::CORE_MANUAL_COLLECTION_KEY, $detail );
	}

	/** 付款明細欄位的字串值（純量才算，去頭尾空白）；沒有或不是純量回 ''。 */
	private static function detail_scalar( array $detail, string $key ): string {
		$value = $detail[ $key ] ?? null;
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * 已付款或履約中的訂單收到另一筆查單核實（或一般綠界延遲通知帳本證明）的付款，是 duplicate（訂單由另一筆付清）還是
	 * possible_duplicate（判不出由哪一筆付清）；null＝訂單列記的就是這一筆。一般綠界通知與站內付共用，見 paid_order_kind()。
	 */
	public static function paid_duplicate_kind( object $order, string $trade_no ): ?string {
		return self::paid_order_kind( $order, (int) ( $order->id ?? 0 ), $trade_no );
	}

	/**
	 * 已結束訂單收到付款時外掛的訂單備註（一般綠界通知與站內付共用；不寫卡號片段、授權碼）。
	 * $core_noted＝核心已為這一筆寫過備註：只寫補充說明，明寫是同一筆付款、補綠界訂單編號與金額；否則寫完整的一則。
	 * $paid_by 非空（確定重複付款）時加付清的那一筆與「請到綠界後台人工退款」。
	 * $original_replay＝核心把這一筆當成訂單原付款的重送、刻意不通知
	 * （core_skips_original_payment_replay()），而核心沒有為它寫備註：外掛寫明這是訂單原付款的再次通知，不是另一筆新的款項。
	 */
	public static function closed_payment_note( string $merchant_trade_no, string $trade_no, int $amount, string $paid_by, bool $core_noted, bool $original_replay, string $verified_by ): string {
		$certain = '' !== $paid_by
			? sprintf( '這張訂單已退款，付清這張訂單的是另一筆交易（交易編號 %s）；這一筆是重複付款，請到綠界後台人工退款。', substr( $paid_by, 0, 40 ) )
			: '';
		$verified = self::verification_phrase( $verified_by );
		if ( $core_noted ) {
			return sprintf( '補充說明（同一筆付款，不是另一筆）：系統已為交易編號 %s 留下收款備註；這筆付款的綠界訂單編號 %s、金額 %d，%s。', substr( $trade_no, 0, 40 ), substr( $merchant_trade_no, 0, 40 ), $amount, $verified )
				. $certain;
		}
		if ( $original_replay ) {
			return '綠界再次回報這張訂單原付款的付款成功' . self::note_facts( $merchant_trade_no, $trade_no, $amount )
				. '，' . $verified . '。訂單記錄的原付款就是這一筆，這是同一筆付款的再次通知，不是另一筆新的款項；系統沒有改動訂單，也不會自動退款。'
				. '如有疑問，請到綠界後台核對。';
		}
		return '訂單已結束後，綠界回報一筆付款成功' . self::note_facts( $merchant_trade_no, $trade_no, $amount )
			. '，' . $verified . '。系統沒有把訂單改回已付款，也不會自動退款。'
			. ( '' !== $certain ? $certain : '請到綠界後台核對並人工處理。' );
	}

	/**
	 * 備註與 log 只寫這一次實際做過的驗證。VERIFIED_BY_QUERY＝這一次向綠界查單核實過；VERIFIED_BY_CURRENT_ATTEMPT＝沒有查單，
	 * 通知已驗證檢查碼，金額、綠界訂單編號、商店代號、環境與付款嘗試都已綁定這張訂單目前的付款嘗試；VERIFIED_BY_LATE_LEDGER＝沒有查單，
	 * 通知已驗證檢查碼，並與延遲通知帳本收下的前一次付款嘗試記錄相符。其他值只寫已驗證檢查碼，不寫查單。
	 */
	public static function verification_phrase( string $verified_by ): string {
		switch ( $verified_by ) {
			case self::VERIFIED_BY_QUERY:
				return '已向綠界查單確認';
			case self::VERIFIED_BY_CURRENT_ATTEMPT:
				return '綠界付款通知已驗證檢查碼，金額、綠界訂單編號與這張訂單目前的付款嘗試相符';
			case self::VERIFIED_BY_LATE_LEDGER:
				return '綠界付款通知已驗證檢查碼，與延遲通知帳本收下的前一次付款嘗試記錄相符';
			default:
				return '綠界付款通知已驗證檢查碼';
		}
	}

	/**
	 * 核心是否已為這一筆寫過「已結束訂單收到付款」的訂單備註。核心 b571dfb 的
	 * YSPaymentSettlementPolicy::notify_paid_after_close() 在付款明細 _ys_payment_settlement 留兩種東西：現金道的收款事實
	 * （paid_after_close[sha256('payment|'.交易編號)]，與核心備註同一次寫入；同一筆交易在別的來源鍵已有事實時也一樣）、通知認領
	 * （notices.paid_after_close[同鍵]；非現金道的備註跟認領同一次寫）。兩者任一在＝核心已寫備註。鍵與結構是核心的內部格式（列核心待辦：
	 * 公開查詢 API）。
	 *
	 * @param array<string,mixed> $detail
	 */
	public static function core_noted_paid_after_close( array $detail, string $trade_no ): bool {
		if ( self::core_claimed_paid_after_close( $detail, $trade_no ) ) {
			return true;
		}
		$facts = self::core_settlement_state( $detail )['paid_after_close'] ?? null;
		if ( ! is_array( $facts ) ) {
			return false;
		}
		if ( isset( $facts[ self::core_paid_after_close_key( $trade_no ) ] ) ) {
			return true;
		}
		foreach ( $facts as $fact ) {
			if ( is_array( $fact ) && is_string( $fact['trade_no'] ?? null ) && hash_equals( $fact['trade_no'], $trade_no ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 核心是否已為這一筆認領店家通知信（notices.paid_after_close[sha256('payment|'.交易編號)]；
	 * 核心認領後才寄信，範本不存在、寫不進去就不認領）。
	 *
	 * @param array<string,mixed> $detail
	 */
	public static function core_claimed_paid_after_close( array $detail, string $trade_no ): bool {
		$notices = self::core_settlement_state( $detail )['notices']['paid_after_close'] ?? null;
		return is_array( $notices ) && isset( $notices[ self::core_paid_after_close_key( $trade_no ) ] );
	}

	/**
	 * 核心 3.0.6 已被取代的付款嘗試入帳以金額或幣別不符拒絕時，核心留的是 blocked 紀錄（YSPaymentSettlementPolicy::notify_blocked_payment()）：
	 * 付款事實與備註在 _ys_payment_settlement.blocked_payment[sha256('blocked|'.交易編號)]，店家信認領在 notices.blocked_payment[同鍵]
	 * （只有已結束的訂單寄信）。這支看認領：在＝核心已認領店家信。鍵與結構是核心的內部格式（同 core_claimed_paid_after_close()）。
	 *
	 * @param array<string,mixed> $detail
	 */
	public static function core_claimed_blocked_payment( array $detail, string $trade_no ): bool {
		$notices = self::core_settlement_state( $detail )['notices']['blocked_payment'] ?? null;
		return '' !== $trade_no && is_array( $notices ) && isset( $notices[ self::core_blocked_payment_key( $detail, $trade_no ) ] );
	}

	/**
	 * 核心是否已為這一筆留過 blocked 紀錄的備註（付款事實與備註同一次寫入；認領在也算）。見 core_claimed_blocked_payment()。
	 *
	 * @param array<string,mixed> $detail
	 */
	public static function core_noted_blocked_payment( array $detail, string $trade_no ): bool {
		if ( self::core_claimed_blocked_payment( $detail, $trade_no ) ) {
			return true;
		}
		$facts = self::core_settlement_state( $detail )['blocked_payment'] ?? null;
		return '' !== $trade_no && is_array( $facts ) && isset( $facts[ self::core_blocked_payment_key( $detail, $trade_no ) ] );
	}

	/**
	 * 核心只把這一筆記成擋下的款，沒有記成已結束訂單的收款。
	 *
	 * @param array<string,mixed> $detail
	 */
	public static function core_only_blocked( array $detail, string $trade_no ): bool {
		return ! self::core_noted_paid_after_close( $detail, $trade_no ) && self::core_noted_blocked_payment( $detail, $trade_no );
	}

	/**
	 * 上面那一種，而且原因是 unverified（核心 3.0.7：續約單記的訂閱期別跟訂單對不起來）。金額不符的不算：那一種照舊再交已結束訂單收款通知，
	 * 才會列進店家的提醒清單。
	 *
	 * @param array<string,mixed> $detail
	 */
	public static function core_blocked_unidentified( array $detail, string $trade_no ): bool {
		if ( ! self::core_only_blocked( $detail, $trade_no ) ) {
			return false;
		}
		$fact = self::core_settlement_state( $detail )['blocked_payment'][ self::core_blocked_payment_key( $detail, $trade_no ) ] ?? null;
		return is_array( $fact ) && 'unverified' === ( $fact['reason'] ?? null );
	}

	/**
	 * 店家信沒寄出的原因：template_missing（「訂單結束後收到款項」範本不存在）或 not_notified（核心沒有通知：舊核心、核心丟例外、
	 * 核心其他放棄的理由或寫不進去；查範本丟例外也算這個）。一般綠界通知與站內付在寫外掛備註前呼叫。
	 */
	public static function mail_not_sent_reason(): string {
		return self::paid_after_close_template_missing() ? 'template_missing' : 'not_notified';
	}

	/**
	 * 店家信沒寄出時接在外掛那一則訂單備註後面的一句一般文字（訂單紀錄的作者是系統）。使用者 12-10：後台全頁提示造成困擾，
	 * 改成店家點進訂單就看得到的說明。其他原因代碼一律用沒寄出的一般說明。
	 */
	public static function mail_not_sent_note( string $reason ): string {
		return 'template_missing' === $reason
			? '店家通知信沒有寄出：找不到「訂單結束後收到款項」信件範本，請到信件設定補上。'
			: '店家通知信沒有寄出，請確認 YS CART 版本與信件設定。';
	}

	/**
	 * 已結束訂單收到付款、外掛的記號與備註（含店家信沒寄出的說明）已寫好，但核心沒有為這一筆認領店家通知信：記 error（不是
	 * CRITICAL），帶原因（mail_not_sent_reason()）。不寫 option、不做後台提示。一般綠界通知與站內付共用。
	 * 呼叫端只在這一次寫下記號、核心沒有認領、也不是核心刻意不通知的原付款重送（core_skips_original_payment_replay()）時呼叫。
	 */
	public static function report_mail_not_sent( object $order, string $status, string $merchant_trade_no, string $trade_no, string $source, string $reason ): void {
		YSLogger::error( 'ecpay', '已結束訂單收到綠界回報的付款，付款紀錄已寫好，但店家通知信沒有寄出；已寫在訂單紀錄', [
			'order_id'          => (int) ( $order->id ?? 0 ),
			'status'            => $status,
			'source'            => $source,
			'reason'            => $reason,
			'merchant_trade_no' => substr( $merchant_trade_no, 0, 40 ),
			'trade_no'          => substr( $trade_no, 0, 40 ),
		] );
	}

	/** 核心「訂單結束後收到款項」的店家信範本是否不存在（核心 template_exists() 的同一個判斷）；查不到核心的範本服務＝false。 */
	private static function paid_after_close_template_missing(): bool {
		if ( ! class_exists( YSEmailManager::class ) || ! class_exists( YSPaymentSettlementPolicy::class )
			|| ! defined( YSPaymentSettlementPolicy::class . '::TEMPLATE_PAID_AFTER_CLOSE' ) ) {
			return false;
		}
		try {
			return ! is_object( YSEmailManager::get_instance()->get_template( YSPaymentSettlementPolicy::TEMPLATE_PAID_AFTER_CLOSE ) );
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}
	}

	/** @return array<string,mixed> 付款明細裡核心的已結束訂單收款狀態（_ys_payment_settlement）；沒有或讀不懂回空陣列。 */
	private static function core_settlement_state( array $detail ): array {
		$state = $detail[ self::CORE_SETTLEMENT_STATE_KEY ] ?? null;
		return is_array( $state ) ? $state : [];
	}

	/** 核心已結束訂單收款事實與通知認領的鍵（金流回報付款成功＝來源 payment）。 */
	private static function core_paid_after_close_key( string $trade_no ): string {
		return hash( 'sha256', 'payment|' . $trade_no );
	}

	/**
	 * 核心 blocked 紀錄（金額或幣別不符、先前付款嘗試、續約單對不出是哪一期）與通知認領的鍵。同一筆先前只知道商店訂單編號時，核心沿用
	 * 那時的鍵、把交易編號補進去，所以先照交易編號找。
	 */
	private static function core_blocked_payment_key( array $detail, string $trade_no ): string {
		$facts = self::core_settlement_state( $detail )['blocked_payment'] ?? null;
		foreach ( is_array( $facts ) ? $facts : [] as $key => $fact ) {
			if ( is_array( $fact ) && is_string( $fact['trade_no'] ?? null ) && '' !== $trade_no && hash_equals( $fact['trade_no'], $trade_no ) ) {
				return (string) $key;
			}
		}
		return hash( 'sha256', 'blocked|' . $trade_no );
	}

	/** 備註裡的付款事實：綠界訂單編號、交易編號、金額。 */
	private static function note_facts( string $merchant_trade_no, string $trade_no, int $amount ): string {
		return sprintf( '（綠界訂單編號 %s，交易編號 %s，金額 %d）', substr( $merchant_trade_no, 0, 40 ), substr( $trade_no, 0, 40 ), $amount );
	}

	/**
	 * 回報已付款、沒有安全入口套用到這張訂單的結果（重複付款時訂單保留兩筆收款備註，通知店家檢查並退款，不自動退款；做法比照
	 * 一般綠界通知的 EcpayLatePaidNotify）。$attempt＝archived_attempt（屬於
	 * 已歸檔的付款嘗試，任何訂單狀態）或 attempt_unbound（綁不上目前付款嘗試，呼叫端只在訂單已付款或履約中時交進來）。
	 * 只給要查單的來源（ReturnURL／OrderResultURL）。寫入都用訂單狀態釘 CAS，沒有任何時間條件。
	 *
	 *   1. 沒帶 TradeNo：無法記帳，unapplied。
	 *   2. 這一筆已經落盤過（本記錄，或已結束訂單的記號）＝重送：不查單，回原本的結果（本記錄是 same_payment 時回 already_paid）。
	 *   3. 訂單已付款、訂單列記的就是這一筆：不是重複付款，但收據不能證明（已歸檔、綁不上）。不再
	 *      unapplied、也不直接當重送：照樣查單，寫入時在 CAS 裡做同一筆證明（record_late_payment() 的 $kind＝null）。
	 *   4. 向綠界查單（$expected_amount 見 query_provider()）：不明、未付款、交易未成立＝unverified；不符＝unapplied。都不寫。
	 *   5. 查單核實：已結束、未付款的訂單交核心公開的已結束訂單收款通知（店家通知、訂單備註；核心 2.69.9 起），再留既有的
	 *      ecpay_ecpg_paid_after_close 記號並加外掛自己的訂單備註（record_paid_after_close()）；其他狀態在 ecpay_ecpg_late_paid
	 *      留記錄並加訂單備註（同一筆證明成立時只留記錄，record_late_payment()）。落盤才 ACK。訂單狀態不變、不存卡、不自動退款。
	 *
	 * @param array<string,mixed>                          $detail_now
	 * @param array<string,mixed>                          $data
	 * @param array{merchant_id:string,environment:string} $identity
	 * @return array{status:string,message:string,vault:string,retryable:bool,original_replay?:true}
	 */
	private static function late_paid( object $order, array $detail_now, array $data, string $merchant_trade_no, array $identity, string $trade_no, string $source, string $attempt, ?int $expected_amount ): array {
		$order_id = (int) ( $order->id ?? 0 );
		if ( '' === $trade_no ) {
			return self::unapplied_outcome( $order_id, $data, '', $source, 'trade_no_missing' );
		}
		$replay = self::late_paid_replay( $order_id, $detail_now, $trade_no );
		if ( null !== $replay ) {
			return $replay;
		}
		if ( self::paid_after_close_recorded( $detail_now, $trade_no ) ) {
			// 原付款的重送照樣回準確的結果（paid_after_close_outcome()）。
			// $expected_amount 可能是 null（呼叫端沒有建單金額）；null 不比。
			if ( self::paid_after_close_amount_conflict( $detail_now, $trade_no, $expected_amount ) ) {
				self::log_paid_after_close_amount_conflict( $order_id, $source, $trade_no, (int) $expected_amount );
			}
			return self::paid_after_close_outcome( self::core_skips_original_payment_replay( $order, $trade_no, false ) );
		}
		$status = (string) ( $order->status ?? '' );
		$closed = isset( self::closed_unpaid_states()[ $status ] );
		// null＝訂單列記的就是這一筆（查單後在寫入的 CAS 裡做同一筆證明）；已結束的訂單不用 kind。
		$kind = $closed ? null : self::late_paid_kind( $order, $order_id, $status, $trade_no );

		$verdict = self::query_provider( $order_id, $detail_now, $merchant_trade_no, $identity, $trade_no, $source, $expected_amount );
		if ( self::VERIFY_PAID !== $verdict['state'] ) {
			return self::VERIFY_MISMATCH === $verdict['state']
				? self::unapplied_outcome( $order_id, $data, $trade_no, $source, 'provider_query_mismatch' )
				: self::unverified_outcome( $verdict['state'] );
		}
		// 已歸檔付款嘗試的付款、訂單已結束或還在等付款：查單核實後先交核心入帳；核心沒有入口或判 stale、不支援才照下面原本的處理。
		if ( 'archived_attempt' === $attempt && ( $closed || isset( self::FAILURE_FROM_STATES[ $status ] ) ) ) {
			$credited = self::credit_superseded( $order, $status, $detail_now, $data, $merchant_trade_no, $identity, $trade_no, $source, $verdict['amount'] );
			if ( null !== $credited ) {
				return $credited;
			}
		}
		if ( $closed ) {
			self::notify_core_paid_after_close( $order_id, $merchant_trade_no, $trade_no, $verdict['amount'] );
			return self::record_paid_after_close( $order, $status, $merchant_trade_no, $trade_no, $verdict['amount'], $source, self::closed_paid_by( $order, $status, $trade_no, false ) );
		}
		return self::warn_card_not_vaulted(
			self::record_late_payment( $order_id, $status, $merchant_trade_no, $trade_no, $verdict['amount'], $source, $attempt, $kind ),
			$order,
			$data,
			$source
		);
	}

	/**
	 * 已歸檔付款嘗試的付款（查單核實）、訂單已結束或還在等付款：交核心入帳（核心 3.0.6 credit_superseded_payment()；做法同
	 * EcpayLatePaidNotify 的同名私有方法）。回 null＝沒有交核心，或核心不收，呼叫端照原本的處理。外掛自己不改訂單狀態。
	 *
	 * 不交（回 null）：核心沒有這支、付款嘗試歷史證明不了這一次（EcpayPaymentAttempt::superseded_credit_claim()）、那一次不是站內付。
	 * 核心的結果（credit_result）：
	 *   - credited：已入帳，回 paid，照一般成功路徑以核心的收據存卡（vault_card()）。
	 *   - already_paid：核心讀到訂單已付款。重讀訂單，已付款或履約中＝照已付款訂單留記錄（paid_order_kind()；訂單列就是這一筆時在
	 *     寫入的 CAS 裡做同一筆證明）；不是＝persist_failed（可重送）。
	 *   - duplicate：已結束的訂單先前已收過款，核心不恢復、已通知店家：留記號（不再交核心的已結束訂單收款通知），釘核心回報的狀態。
	 *   - amount_mismatch／currency_mismatch：核心不入帳、已留備註（已結束的另寄店家信）。已結束＝留記號（核心備註與通知認領看核心的
	 *     blocked 紀錄）；還在等付款＝留 open_order 記錄；其他狀態＝照原本的處理。
	 *   - stale、unsupported 與其他有 credit_result 的拒絕：回 null。
	 *   - 沒有 credit_result、outcome 是 idempotent（核心判定同一作業已處理過，例如已付款後取消、不退款的訂單收到原付款的重送，
	 *     closed_receipt_replay）：回 null，照原本的處理（已結束訂單交核心的已結束訂單收款通知並留記號，paid_after_close）。
	 *   - 沒有 credit_result、outcome 是 rejected（例如訂單不存在；重送結果也一樣）：不寫，記 warning，回 recorded（ReturnURL ACK；
	 *     不回 already_paid，結果頁照「確認中」）。
	 *   - 其他沒有 credit_result（lost、error、可重試）或丟例外：persist_failed（可重送）。
	 *
	 * @param array<string,mixed>                          $detail_now
	 * @param array<string,mixed>                          $data
	 * @param array{merchant_id:string,environment:string} $identity
	 * @return array{status:string,message:string,vault:string,retryable:bool,original_replay?:true}|null
	 */
	private static function credit_superseded( object $order, string $status, array $detail_now, array $data, string $merchant_trade_no, array $identity, string $trade_no, string $source, int $amount ): ?array {
		if ( ! class_exists( YSPaymentLifecycleService::class )
			|| ! method_exists( YSPaymentLifecycleService::class, 'credit_superseded_payment' ) ) {
			return null;
		}
		$claim = EcpayPaymentAttempt::superseded_credit_claim( $order, $detail_now, $merchant_trade_no, $amount, $identity['merchant_id'], $identity['environment'] );
		if ( null === $claim || EcpgOrderContext::GATEWAY_ID !== $claim['gateway_id'] ) {
			return null;
		}
		$order_id   = (int) ( $order->id ?? 0 );
		$order_info = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$card_info  = is_array( $data['CardInfo'] ?? null ) ? $data['CardInfo'] : [];
		// 證據欄位與一般成功路徑相同（apply()）。
		$evidence = [
			'ecpay_payment_type' => sanitize_text_field( (string) ( $order_info['PaymentType'] ?? 'Credit' ) ),
			'ecpay_ecpg_source'  => $source,
		];
		foreach ( [ 'Gwsr' => 'gwsr', 'Eci' => 'ecpay_eci', 'Stage' => 'ecpay_stage', 'Stast' => 'ecpay_stast', 'Staed' => 'ecpay_staed', 'AuthCode' => 'ecpay_auth_code' ] as $from_key => $to ) {
			if ( array_key_exists( $from_key, $card_info ) && is_scalar( $card_info[ $from_key ] ) ) {
				$evidence[ $to ] = sanitize_text_field( (string) $card_info[ $from_key ] );
			}
		}
		$context = [ 'order_id' => $order_id, 'source' => $source, 'status' => $status ];
		try {
			$transition = YSPaymentLifecycleService::credit_superseded_payment(
				$order_id,
				self::detail_dto( $data, $merchant_trade_no, $trade_no ),
				'webhook_' . $source . '_superseded',
				EcpayPaymentAttempt::superseded_credit_guard( $claim ),
				EcpayPaymentAttempt::superseded_credit_spec( $claim, $evidence )
			);
		} catch ( \Throwable $error ) {
			unset( $error );
			YSLogger::error( 'ecpay', 'CRITICAL: ECPG 已歸檔付款嘗試的付款交核心入帳時出錯，要求重送', $context );
			return self::outcome( self::STATUS_PERSIST_FAILED, '付款紀錄寫入失敗。', self::VAULT_SKIPPED, true );
		}
		$transition = is_array( $transition ) ? $transition : [];
		$credit     = is_string( $transition['credit_result'] ?? null ) ? $transition['credit_result'] : '';
		$from       = is_string( $transition['from'] ?? null ) && '' !== $transition['from'] ? $transition['from'] : $status;
		if ( 'credited' === $credit ) {
			YSLogger::info( 'ecpay', 'ECPG 已歸檔付款嘗試的付款已查單核實，已交核心入帳成已付款，流程繼續', $context + [ 'from' => $from ] );
			return self::outcome( self::STATUS_PAID, '', self::vault_card( $order, $data, $source, $transition ) );
		}
		if ( 'already_paid' === $credit ) {
			YSOrder::forget( $order_id );
			$fresh        = YSOrder::find( $order_id );
			$fresh_status = is_object( $fresh ) ? (string) ( $fresh->status ?? '' ) : '';
			if ( ! is_object( $fresh ) || ! isset( self::PAID_FULFILLMENT_STATES[ $fresh_status ] ) ) {
				YSLogger::error( 'ecpay', 'CRITICAL: 核心回報 ECPG 訂單已付款，但重讀訂單不是已付款，要求重送', $context + [ 'fresh_status' => $fresh_status ] );
				return self::outcome( self::STATUS_PERSIST_FAILED, '付款紀錄寫入失敗。', self::VAULT_SKIPPED, true );
			}
			return self::warn_card_not_vaulted(
				self::record_late_payment( $order_id, $fresh_status, $merchant_trade_no, $trade_no, $amount, $source, 'archived_attempt', self::paid_order_kind( $fresh, $order_id, $trade_no ) ),
				$order,
				$data,
				$source
			);
		}
		if ( 'duplicate' === $credit ) {
			// 核心已通知店家（關單前已收過款）：只留記號與外掛備註，不再交核心的已結束訂單收款通知。
			return self::record_paid_after_close( $order, $from, $merchant_trade_no, $trade_no, $amount, $source, self::closed_paid_by( $order, $from, $trade_no, false ) );
		}
		if ( 'amount_mismatch' === $credit || 'currency_mismatch' === $credit ) {
			if ( isset( self::closed_unpaid_states()[ $from ] ) ) {
				return self::record_paid_after_close( $order, $from, $merchant_trade_no, $trade_no, $amount, $source, self::closed_paid_by( $order, $from, $trade_no, false ), true );
			}
			if ( isset( self::FAILURE_FROM_STATES[ $from ] ) ) {
				return self::record_late_payment( $order_id, $from, $merchant_trade_no, $trade_no, $amount, $source, 'archived_attempt', self::KIND_OPEN_ORDER );
			}
			return null;
		}
		if ( '' !== $credit ) {
			return null;
		}
		$outcome = is_string( $transition['outcome'] ?? null ) ? $transition['outcome'] : '';
		if ( 'idempotent' === $outcome ) {
			// 核心判定同一作業已處理過（例如已付款後取消、不退款的訂單收到原付款的重送，closed_receipt_replay），沒有寫入：
			// 交回原本的處理（已結束訂單交核心的已結束訂單收款通知並留記號，寫好就 ACK，之後的重送走記號的重送）。
			return null;
		}
		if ( 'rejected' === $outcome ) {
			// 核心以其他原因拒絕（例如訂單不存在），沒有寫入；重送結果也一樣，不寫、回 ReturnURL 可 ACK 的 recorded，留 warning 給店家核對。
			// 不回 already_paid：訂單沒有由這一筆付清，結果頁不能帶顧客去完成頁。
			YSLogger::warning( 'ecpay', 'ECPG 已歸檔付款嘗試的付款交核心入帳被拒絕，沒有入帳；已回覆綠界收到，請到綠界後台核對這筆款項', $context + [
				'from'    => $from,
				'outcome' => $outcome,
			] );
			return self::outcome( self::STATUS_RECORDED, '綠界已收款，但這筆付款沒有收進這張訂單，也沒有留記錄。請到綠界後台核對這筆款項。' );
		}
		YSLogger::error( 'ecpay', 'CRITICAL: ECPG 已歸檔付款嘗試的付款交核心入帳沒有結果，要求重送', $context + [
			'outcome' => $outcome,
		] );
		return self::outcome( self::STATUS_PERSIST_FAILED, '付款紀錄寫入失敗。', self::VAULT_SKIPPED, true );
	}

	/**
	 * 同一筆證明成立（record_late_payment() 回 already_paid）的路都沒有綁上目前付款嘗試的已付款收據
	 * （已歸檔、綁不上、核心拒絕而收據不在），存卡副作用沒有收據可掛，payload 帶的卡不存（BindCardID 只在這份 payload 裡；
	 * 回 500 重送也一樣存不了）。有會員、payload 帶卡時留 warning，讓店家知道需要時請顧客重新綁卡；不寫 BindCardID 與卡號片段。
	 * 結果原樣回傳。
	 *
	 * @param array{status:string,message:string,vault:string,retryable:bool} $result
	 * @param array<string,mixed>                                           $data
	 * @return array{status:string,message:string,vault:string,retryable:bool}
	 */
	private static function warn_card_not_vaulted( array $result, object $order, array $data, string $source ): array {
		if ( self::STATUS_ALREADY_PAID === $result['status']
			&& '' !== trim( (string) ( $data['BindCardID'] ?? '' ) )
			&& (int) ( $order->customer_id ?? 0 ) > 0 ) {
			YSLogger::warning( 'ecpay', 'ECPG 同一筆付款已由查單證明，但沒有綁上目前付款嘗試的已付款收據，這份結果帶的卡沒有存進卡片庫；需要時請顧客重新綁卡', [
				'order_id' => (int) ( $order->id ?? 0 ),
				'source'   => $source,
			] );
		}
		return $result;
	}

	/**
	 * 已歸檔／綁不上的付款要留哪一種記錄（訂單不是已結束未付款時）；null＝訂單列記的就是這一筆，不是重複付款：
	 * 查單後在寫入的 CAS 裡判定 same_payment 或 possible_duplicate（record_late_payment()）。
	 */
	private static function late_paid_kind( object $order, int $order_id, string $status, string $trade_no ): ?string {
		if ( isset( self::PAID_FULFILLMENT_STATES[ $status ] ) ) {
			return self::paid_order_kind( $order, $order_id, $trade_no );
		}
		// FAILURE_FROM_STATES 就是核心 mark_paid 允許的來源狀態（待付款）：已歸檔的付款晚到時，訂單在等另一次付款。
		return isset( self::FAILURE_FROM_STATES[ $status ] ) ? self::KIND_OPEN_ORDER : self::KIND_UNATTRIBUTED;
	}

	/**
	 * 已付款或履約中的訂單收到查單核實（或一般綠界延遲通知帳本證明）的另一筆付款：是不是重複付款。訂單列的 gateway_trade_no 有值就只看它（同
	 * same_payment_receipt()）：是這一筆＝不是重複付款（回 null，不記）；是別筆＝duplicate。沒有值時看付款明細的
	 * gateway_trade_no 與 trade_no：有值、而且都是別筆＝duplicate；都沒有值，或有一個是這一筆＝possible_duplicate。付款明細的
	 * 交易編號可能是先前失敗時寫下的，不能當成「由這一筆付清」的證明，備註只寫「可能是重複付款，請核對」。
	 */
	private static function paid_order_kind( object $order, int $order_id, string $trade_no ): ?string {
		$stored = self::stored_trade_no( $order );
		if ( '' !== $stored ) {
			return hash_equals( $stored, $trade_no ) ? null : self::KIND_DUPLICATE;
		}
		$recorded = self::detail_trade_nos( $order_id );
		if ( [] === $recorded ) {
			return self::KIND_POSSIBLE_DUPLICATE;
		}
		foreach ( $recorded as $value ) {
			if ( hash_equals( $value, $trade_no ) ) {
				return self::KIND_POSSIBLE_DUPLICATE;
			}
		}
		return self::KIND_DUPLICATE;
	}

	/** @return list<string> 付款明細記的交易編號（gateway_trade_no、trade_no 有值的）；讀不到回空陣列。 */
	private static function detail_trade_nos( int $order_id ): array {
		$detail = self::core_detail( $order_id );
		return null === $detail ? [] : self::detail_trade_nos_of( $detail );
	}

	/** @return array<string,mixed>|null 核心付款明細（YSPaymentDetailStore::read()）；核心沒有這支或讀不到回 null。 */
	private static function core_detail( int $order_id ): ?array {
		if ( ! class_exists( YSPaymentDetailStore::class ) || ! method_exists( YSPaymentDetailStore::class, 'read' ) ) {
			return null;
		}
		$detail = YSPaymentDetailStore::read( $order_id );
		return is_array( $detail ) ? $detail : null;
	}

	/**
	 * @param array<string,mixed> $detail
	 * @return list<string> 這份付款明細記的交易編號（gateway_trade_no、trade_no 有值的）。
	 */
	private static function detail_trade_nos_of( array $detail ): array {
		$values = [];
		foreach ( [ 'gateway_trade_no', 'trade_no' ] as $key ) {
			$value = is_string( $detail[ $key ] ?? null ) ? trim( $detail[ $key ] ) : '';
			if ( '' !== $value ) {
				$values[] = $value;
			}
		}
		return $values;
	}

	/**
	 * 核心以訂單狀態拒絕、同一筆證明也不成立之後（這一次已查單核實）：重讀訂單，還在已付款或履約中時留記錄，釘重讀到的狀態。
	 * 判得出是（可能是）重複付款＝記錄＋訂單備註；訂單列記的就是這一筆（只差收據）＝在寫入的 CAS 裡做同一筆證明。
	 * 回 null＝不記（訂單不在已付款狀態）。
	 *
	 * @return array{status:string,message:string,vault:string,retryable:bool}|null
	 */
	private static function record_on_paid_order( int $order_id, string $merchant_trade_no, string $trade_no, int $amount, string $source ): ?array {
		YSOrder::forget( $order_id );
		$fresh  = YSOrder::find( $order_id );
		$status = is_object( $fresh ) ? (string) ( $fresh->status ?? '' ) : '';
		if ( ! isset( self::PAID_FULFILLMENT_STATES[ $status ] ) ) {
			return null;
		}
		return self::record_late_payment( $order_id, $status, $merchant_trade_no, $trade_no, $amount, $source, 'current_attempt', self::paid_order_kind( $fresh, $order_id, $trade_no ) );
	}

	/**
	 * 在付款明細的 ecpay_ecpg_late_paid 留一筆記錄，並在同一次寫入加一則訂單備註（核心 YSPaymentSettlementPolicy::with_note()，
	 * 核心「已結束訂單收到付款」寫訂單備註用的那一支；訂單頁的時間軸會顯示 payment_detail.notes）。用訂單狀態釘 CAS。
	 * 沒落盤＝persist_failed（不 ACK）；落盤、而且這一筆在記錄裡（這一次新增，或並行的同一筆已記好）就通知核心處理店家信
	 * （核心以通知認領去重）。需核對的付款同時留訂單備註，退款在綠界後台處理。
	 *
	 * $kind＝null：訂單已付款或履約中、訂單列記的就是這一筆，查單已核實這一筆已付款。在同一次 CAS 裡看
	 * 最新的付款明細（same_payment_proven()）：證明成立＝same_payment，只留記錄、不加訂單備註、不記 CRITICAL，回 already_paid
	 * （ReturnURL ACK、不存卡）；不成立＝possible_duplicate，照一般記錄＋訂單備註＋CRITICAL，回 recorded。訂單列（gateway_trade_no）
	 * 由核心寫一次就不再換（write-once），狀態又釘在 CAS 裡，所以寫入時訂單列還是這一筆。
	 *
	 * @return array{status:string,message:string,vault:string,retryable:bool}
	 */
	private static function record_late_payment( int $order_id, string $status, string $merchant_trade_no, string $trade_no, int $amount, string $source, string $attempt, ?string $kind ): array {
		$written     = '';
		$detected_at = time();
		$present     = false;
		$write       = OrderPaymentDetail::mutate(
			$order_id,
			static function ( array $detail ) use ( $merchant_trade_no, $trade_no, $amount, $source, $attempt, $kind, $detected_at, &$written, &$present ): ?array {
				$seen    = self::late_paid_entry_kind( $detail, $trade_no );
				$present = null !== $seen;
				if ( null !== $seen ) {
					$written = $seen; // 並行的同一筆已經記好：不再加一筆、不再加備註，照它記的結果回。
					return $detail;
				}
				$ledger = $detail[ self::LATE_PAID_KEY ] ?? [];
				if ( ! is_array( $ledger ) || ! array_is_list( $ledger ) ) {
					return null; // 讀不懂的記錄不覆寫，也不加備註。
				}
				$entry_kind = $kind ?? ( self::same_payment_proven( $detail, $trade_no, $amount ) ? self::KIND_SAME_PAYMENT : self::KIND_POSSIBLE_DUPLICATE );
				$ledger[]   = [
					'trade_no'     => $trade_no,
					'amount'       => $amount,
					'source'       => $source,
					'attempt'      => $attempt,
					'kind'         => $entry_kind,
					'mer_trade_no' => $merchant_trade_no,
					'detected_at'  => $detected_at,
				];
				$detail[ self::LATE_PAID_KEY ] = $ledger;
				$written = $entry_kind;
				$present = true;
				return self::KIND_SAME_PAYMENT === $entry_kind
					? $detail
					: self::with_order_note( $detail, self::late_paid_note( $entry_kind, $merchant_trade_no, $trade_no, $amount ) );
			},
			null,
			true,
			[],
			$status
		);
		if ( ! $write->is_persisted() ) {
			YSLogger::error( 'ecpay', 'CRITICAL: ECPG 綠界查單證實的付款沒有套用到這張訂單，記錄與訂單備註沒有寫入，要求重送', [
				'order_id' => $order_id,
				'source'   => $source,
				'status'   => $status,
				'attempt'  => $attempt,
			] );
			return self::outcome( self::STATUS_PERSIST_FAILED, '付款紀錄寫入失敗。', self::VAULT_SKIPPED, true );
		}

		if ( $present ) {
			self::announce_late_success( $order_id );
		}

		if ( self::KIND_SAME_PAYMENT === $written ) {
			YSLogger::info( 'ecpay', 'ECPG 已付款訂單收到同一筆付款的成功結果，查單核實交易編號與金額就是訂單記的那一筆，已留記錄，視為重送', [
				'order_id' => $order_id,
				'source'   => $source,
				'status'   => $status,
				'attempt'  => $attempt,
			] );
			self::resend_restore_notice( $order_id );
			return self::outcome( self::STATUS_ALREADY_PAID, '' );
		}
		$kind = $written;
		// CRITICAL 與訂單備註一致——duplicate 寫重複付款，possible_duplicate 寫可能重複付款。
		if ( self::KIND_DUPLICATE === $kind ) {
			$message = 'CRITICAL: ECPG 訂單已付款後，綠界又回報一筆查單證實的付款（重複付款）；已在訂單留下備註，訂單沒有改變、不會自動退款，請到綠界後台核對並人工退款';
		} elseif ( self::KIND_POSSIBLE_DUPLICATE === $kind ) {
			$message = 'CRITICAL: ECPG 訂單已付款後，綠界又回報一筆查單證實的付款（可能重複付款，判斷不出訂單由哪一筆付清）；已在訂單留下備註，訂單沒有改變、不會自動退款，請到綠界後台核對，確認是重複付款再人工退款';
		} else {
			$message = 'CRITICAL: ECPG 綠界查單證實的付款沒有套用到這張訂單；已在訂單留下備註，訂單沒有改變、不會自動退款，請到綠界後台核對並人工處理';
		}
		YSLogger::error( 'ecpay', $message, [
				'order_id'          => $order_id,
				'source'            => $source,
				'status'            => $status,
				'attempt'           => $attempt,
				'kind'              => $kind,
				'merchant_trade_no' => substr( $merchant_trade_no, 0, 40 ),
				'trade_no'          => substr( $trade_no, 0, 40 ),
			] );
		return self::recorded_outcome();
	}

	/** 給店家看的訂單備註：綠界訂單編號、交易編號、金額（不寫卡號片段、授權碼）。 */
	private static function late_paid_note( string $kind, string $merchant_trade_no, string $trade_no, int $amount ): string {
		$facts = self::note_facts( $merchant_trade_no, $trade_no, $amount );
		if ( self::KIND_DUPLICATE === $kind ) {
			return '訂單已由另一筆付款付清後，綠界又回報一筆付款成功' . $facts . '，已向綠界查單確認。重複付款，請到綠界後台人工退款；系統不會自動退款。';
		}
		if ( self::KIND_POSSIBLE_DUPLICATE === $kind ) {
			return '訂單已是已付款狀態，綠界又回報一筆付款成功' . $facts . '，已向綠界查單確認，但訂單上沒有記下是由哪一筆付款付清，可能是重複付款。'
				. '請到綠界後台核對；確認是重複付款，請到綠界後台人工退款。系統不會自動退款。';
		}
		if ( self::KIND_OPEN_ORDER === $kind ) {
			return '綠界回報前一次付款嘗試付款成功' . $facts . '，已向綠界查單確認。這張訂單目前在等待另一次付款，系統沒有把訂單改成已付款，也不會自動退款。'
				. '請到綠界後台核對；顧客若又完成另一次付款，就是重複付款，請到綠界後台人工退款其中一筆。';
		}
		return '綠界回報一筆付款成功' . $facts . '，已向綠界查單確認，但對不上這張訂單目前的付款，訂單狀態沒有改變，也不會自動退款。請到綠界後台核對並人工處理。';
	}

	/**
	 * 加一則訂單備註：核心有 YSPaymentSettlementPolicy::with_note() 就用它；沒有（3.0 以前的核心）就照核心 payment_detail.notes
	 * 的形狀（note、type、time）自己附加。與 EcpayLatePaidNotify 的同名私有方法相同。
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

	/**
	 * 已歸檔付款嘗試的晚到付款、訂單已結束：交核心公開的已結束訂單收款通知（店家通知、訂單備註、收款事實，同一筆交易一次）。
	 * 核心 2.69.9 以前沒有這支：只留記號與 CRITICAL（同 record_paid_after_close() 對舊核心的處理）。核心的回傳值只表示「這一次有沒有寫入並寄出」
	 * （已通知過也是 false），不能當落盤訊號，所以不看。與 EcpayLatePaidNotify 的同名私有方法相同。
	 */
	private static function notify_core_paid_after_close( int $order_id, string $merchant_trade_no, string $trade_no, int $amount ): void {
		if ( ! class_exists( YSPaymentSettlementPolicy::class )
			|| ! method_exists( YSPaymentSettlementPolicy::class, 'notify_paid_after_close' ) ) {
			return;
		}
		try {
			YSPaymentSettlementPolicy::notify_paid_after_close( $order_id, 'payment', $trade_no, [
				'trade_no'        => $trade_no,
				'mer_trade_no'    => $merchant_trade_no,
				'paid_amount'     => (string) $amount,
				'paid_amount_raw' => (string) $amount,
			] );
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}

	/** 這筆交易在 ecpay_ecpg_late_paid 的記錄是哪一種 kind（記錄沒寫 kind＝''）；沒有記錄回 null。 */
	private static function late_paid_entry_kind( array $detail, string $trade_no ): ?string {
		$ledger = $detail[ self::LATE_PAID_KEY ] ?? null;
		if ( '' === $trade_no || ! is_array( $ledger ) ) {
			return null;
		}
		foreach ( $ledger as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['trade_no'] ?? null ) && hash_equals( $entry['trade_no'], $trade_no ) ) {
				return is_string( $entry['kind'] ?? null ) ? $entry['kind'] : '';
			}
		}
		return null;
	}

	/**
	 * 這一筆已經記過＝重送，不再查單、不再寫：記的是 same_payment（查單證明就是訂單記的那一筆）回 already_paid，
	 * 其他回 recorded。沒有記錄回 null。記錄在＝再發一次晚到付款事件：紀錄落盤了、店家信當時沒寄成時，下一次重送會補寄；
	 * 核心以通知認領去重（same_payment 不寄）。
	 *
	 * @return array{status:string,message:string,vault:string,retryable:bool}|null
	 */
	private static function late_paid_replay( int $order_id, array $detail, string $trade_no ): ?array {
		$kind = self::late_paid_entry_kind( $detail, $trade_no );
		if ( null === $kind ) {
			return null;
		}
		self::announce_late_success( $order_id );
		if ( self::KIND_SAME_PAYMENT !== $kind ) {
			return self::recorded_outcome();
		}
		self::resend_restore_notice( $order_id, $detail );
		return self::outcome( self::STATUS_ALREADY_PAID, '' );
	}

	/**
	 * 訂單已由這一筆付清（回 already_paid）時：核心把關單的訂單恢復成已付款（或入帳）之後、寄店家信之前程式中斷，
	 * 恢復標記還留著沒認領的店家信；這裡交核心補寄（YSPaymentSettlementPolicy::notify_paid_restored()，核心認領去重，
	 * 已寄過的不會重寄）。做法同一般綠界通知的 EcpayLatePaidNotify::paid_replay()。外掛不改訂單。
	 * 核心沒有這兩支時不做；補寄失敗只記 warning，照樣回 already_paid（ACK），之後由核心排程續作補寄。
	 *
	 * @param array<string,mixed>|null $detail 已讀到的付款明細；null＝在這裡讀
	 */
	private static function resend_restore_notice( int $order_id, ?array $detail = null ): void {
		if ( ! method_exists( YSPaymentSettlementPolicy::class, 'has_pending_restore_notice' )
			|| ! method_exists( YSPaymentSettlementPolicy::class, 'notify_paid_restored' ) ) {
			return;
		}
		try {
			if ( YSPaymentSettlementPolicy::has_pending_restore_notice( $detail ?? OrderPaymentDetail::read( $order_id ) ) ) {
				YSPaymentSettlementPolicy::notify_paid_restored( $order_id );
			}
		} catch ( \Throwable $error ) {
			YSLogger::warning( 'ecpay', 'ECPG 已付款訂單收到同一筆付款，交核心補寄恢復通知失敗；這次照樣回覆綠界收到，由 YS CART 排程續作時補寄', [
				'order_id' => $order_id,
				'error'    => substr( $error->getMessage(), 0, 200 ),
			] );
		}
	}

	/** 通知核心這張訂單有記下的晚到付款（YSPaymentLateSuccess::RECORDED_ACTION），由核心寄店家信。 */
	private static function announce_late_success( int $order_id ): void {
		if ( function_exists( 'do_action' ) ) {
			do_action( 'ys_ec_payment_late_success_recorded', $order_id );
		}
	}

	/**
	 * 同一筆付款的證明（呼叫端已確認訂單已付款或履約中、訂單列記的就是這一筆、查單核實這一筆已付款、
	 * 金額是 $amount）。看寫入 CAS 裡最新的付款明細：記的交易編號（gateway_trade_no、trade_no 有值的）都是這一筆、至少一個有值，
	 * 而且記的實付金額 paid_amount（核心已付款 CAS 從付款明細 DTO 寫入）等於查單金額。任一條不成立＝證明不了。
	 * 付款明細還要是綠界回報付款成功的形狀（detail_shows_provider_paid()）。被拒的續約扣款
	 * 也會把交易編號與 TradeAmt 寫進付款明細；之後人工收款登記或手動改成已付款，交易編號與金額都對得上，但那一筆從沒付過款，
	 * 晚到的成功是另一筆錢（possible_duplicate，留備註與 CRITICAL）。
	 */
	private static function same_payment_proven( array $detail, string $trade_no, int $amount ): bool {
		$paid = $detail['paid_amount'] ?? null;
		return self::detail_records_trade_no( $detail, $trade_no )
			&& ( is_int( $paid ) || is_float( $paid ) || ( is_string( $paid ) && is_numeric( $paid ) ) )
			&& abs( (float) $paid - (float) $amount ) < 0.005
			&& self::detail_shows_provider_paid( $detail );
	}

	/** @return array{status:string,message:string,vault:string,retryable:bool} */
	private static function recorded_outcome(): array {
		return self::outcome( self::STATUS_RECORDED, '綠界已收款，但沒有套用到這張訂單；已留記錄與訂單備註。請到綠界後台核對這筆款項。' );
	}

	/** A follow-up payment may vault a card for the customer without replacing its subscription mandate. */
	private static function is_subscription_follow_up_order( object $order ): bool {
		$detail = self::detail_of( $order );
		foreach ( [ 'source', 'type' ] as $key ) {
			$value = $detail[ $key ] ?? null;
			if ( is_string( $value )
				&& in_array( strtolower( trim( $value ) ), [ 'subscription_renewal', 'subscription_custom' ], true ) ) {
				return true;
			}
		}

		return 'token_charge' === strtolower( trim( (string) ( $detail['ecpay_ecpg_flow'] ?? '' ) ) );
	}

	/**
	 * 把 BindCardID 存進核心卡片庫（YSCrypto 加密、擁有者綁定、預設卡）。
	 *
	 * 🔴 BindCardID 絕不寫進 payment_detail 或 log；它是日後扣款的唯一憑證。
	 */
	private static function vault_card( object $order, array $data, string $source, array $transition ): string {
		$bind_card_id = trim( (string) ( $data['BindCardID'] ?? '' ) );
		$customer_id  = (int) ( $order->customer_id ?? 0 );
		if ( '' === $bind_card_id || $customer_id <= 0 ) {
			return self::VAULT_SKIPPED;
		}
		if ( ! class_exists( YSCreditCard::class )
			|| ! method_exists( YSCreditCard::class, 'create_or_get' )
			|| ! class_exists( YSSubscription::class )
			|| ! method_exists( YSSubscription::class, 'bind_initial_order_card' )
			|| ! class_exists( YSPaymentEffects::class )
			|| ! method_exists( YSPaymentEffects::class, 'enroll' )
			|| ! method_exists( YSPaymentEffects::class, 'run' )
			|| ! method_exists( YSPaymentEffects::class, 'receipt' ) ) {
			return self::VAULT_FAILED;
		}

		$order_id  = (int) ( $order->id ?? 0 );
		$receipt   = is_string( $transition['receipt_id'] ?? null ) ? trim( (string) $transition['receipt_id'] ) : '';
		$effect    = self::CARD_VAULT_EFFECT;
		$follow_up = self::is_subscription_follow_up_order( $order );
		if ( '' === $receipt || ! YSPaymentEffects::enroll( $order_id, $receipt, $effect ) ) {
			YSLogger::error( 'ecpay', 'CRITICAL: ECPG 綁卡副作用無法補登付款收據，要求重送', [
				'order_id' => $order_id,
				'source'   => $source,
			] );
			return self::VAULT_FAILED;
		}

		YSPaymentEffects::run( $order_id, $receipt, [
			// v0.5.12：Core 以 idle 模式投遞時會多交連線與 session fence，原樣轉給首購卡片權威（與 Core PayUni notify 相同）。
			$effect => static function ( string $_key, ?object $effect_db = null, ?array $effect_idle_fence = null ) use ( $order, $data, $source, $bind_card_id, $customer_id, $order_id, $follow_up, $receipt ): bool {
				$card_info = is_array( $data['CardInfo'] ?? null ) ? $data['CardInfo'] : [];
				$card_id   = YSCreditCard::create_or_get( [
					'customer_id' => $customer_id,
					'user_id'     => (int) ( $order->user_id ?? 0 ),
					'gateway_id'  => EcpgOrderContext::GATEWAY_ID,
					'token'       => $bind_card_id,
					'card_last4'  => preg_replace( '/\D/', '', (string) ( $card_info['Card4No'] ?? '' ) ) ?? '',
					'card_brand'  => EcpgOrderContext::card_brand( (string) ( $card_info['Card6No'] ?? '' ) ),
					'expire_date' => EcpgOrderContext::expire_date( $card_info ),
					'is_default'  => true,
				] );
				if ( false === $card_id ) {
					YSLogger::error( 'ecpay', 'CRITICAL: ECPG 綁卡 BindCardID 無法完整落盤', [
						'order_id'    => $order_id,
						'customer_id' => $customer_id,
						'source'      => $source,
					] );
					return false;
				}

				// v0.5.12：先把首購卡片權威寫進 Core 的已付款收據（三態見 EcpgInitialCardBinding）；
				// Core 收下時綁卡交給 Core 完成，訂閱尚未建立不再要求綠界重送；Core 不收或沒有該 API 時維持 0.5.11 行為。
				if ( ! $follow_up && ! EcpgInitialCardBinding::attach(
					$order_id,
					$customer_id,
					(int) ( $order->user_id ?? 0 ),
					(int) $card_id,
					$receipt,
					$effect_db,
					$effect_idle_fence
				) ) {
					YSLogger::error( 'ecpay', 'ECPG 初始訂閱卡片綁定尚未完成，要求重送', [
						'order_id'    => $order_id,
						'customer_id' => $customer_id,
						'card_id'     => (int) $card_id,
						'source'      => $source,
					] );
					return false;
				}

				YSLogger::info( 'ecpay', $follow_up ? 'ECPG 綁卡已存入卡片庫' : 'ECPG 綁卡已存入卡片庫；初始訂閱已綁定或已交由 Core 以收據上的權威綁定', [
					'order_id'    => $order_id,
					'customer_id' => $customer_id,
					'card_id'     => (int) $card_id,
					'source'      => $source,
				] );
				return true;
			},
		] );

		$detail = YSPaymentDetailStore::read( $order_id );
		$receipt_row = is_array( $detail ) ? YSPaymentEffects::receipt( $detail, $receipt ) : [];
		$effects = is_array( $receipt_row['effects'] ?? null ) ? $receipt_row['effects'] : [];
		$row = is_array( $effects[ $effect ] ?? null ) ? $effects[ $effect ] : null;
		if ( null === $row || YSPaymentEffects::STATE_DONE !== (string) ( $row['state'] ?? '' ) ) {
			YSLogger::error( 'ecpay', 'CRITICAL: ECPG 綁卡付款收據尚未完成，要求重送', [
				'order_id' => $order_id,
				'source'   => $source,
			] );
			return self::VAULT_FAILED;
		}

		return self::VAULT_DONE;
	}

	/** 成功／失敗共用的 DTO；金額用綠界回報的 TradeAmt（核心金額守衛會再核一次）。 */
	private static function detail_dto( array $data, string $merchant_trade_no, string $trade_no ): YSPaymentDetailDTO {
		$order_info = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$card_info  = is_array( $data['CardInfo'] ?? null ) ? $data['CardInfo'] : [];
		$amount     = EcpayAmount::from_wire( $order_info['TradeAmt'] ?? $card_info['Amount'] ?? null );
		return YSPaymentDetailDTO::from_legacy_array( [
			'payment_type'     => 'credit_card',
			'trade_status'     => sanitize_text_field( (string) ( $order_info['TradeStatus'] ?? ( $data['RtnCode'] ?? '' ) ) ),
			'trade_no'         => sanitize_text_field( $trade_no ),
			'gateway_trade_no' => sanitize_text_field( $trade_no ),
			'mer_trade_no'     => sanitize_text_field( $merchant_trade_no ),
			'response_code'    => sanitize_text_field( (string) ( $data['RtnCode'] ?? '' ) ),
			'response_message' => sanitize_text_field( (string) ( $data['RtnMsg'] ?? '' ) ),
			'card_4no'         => sanitize_text_field( (string) ( $card_info['Card4No'] ?? '' ) ),
			'card_6no'         => sanitize_text_field( (string) ( $card_info['Card6No'] ?? '' ) ),
			'auth_code'        => sanitize_text_field( (string) ( $card_info['AuthCode'] ?? '' ) ),
			'paid_amount'      => (float) ( $amount ?? 0 ),
		], EcpgOrderContext::GATEWAY_ID );
	}

	/** @return array{status:string,message:string,vault:string,retryable:bool} */
	private static function outcome( string $status, string $message, string $vault = self::VAULT_SKIPPED, bool $retryable = false ): array {
		return [ 'status' => $status, 'message' => $message, 'vault' => $vault, 'retryable' => $retryable ];
	}
}
