<?php
/**
 * v082 — AIO /ecpay/notify：晚到的成功付款不再「ACK 且零寫入」（終審 J-04；晚到付款修正）
 *
 * 0.5.13 以前，已驗章、回報付款成功（RtnCode 1、不是模擬付款）的通知落在兩處都直接回 1|OK、什麼都沒記：
 *   - 屬於已歸檔的付款嘗試（顧客已重新付款），延遲通知帳本也沒收下它（信用卡這類沒有離線繳費憑據的前手）；
 *   - 成功方向的 claim 綁不上（核心到期處理把派送結算成失敗之後，前一次付款才完成）。
 * 使用者 12-04 原則：晚到的成功付款要繼續流程、不卡收單、不准時間鎖、用訂單狀態 CAS。期望（全部手寫）：
 *   A-UNBOUND-PENDING／-OFFLINE  訂單還在待付款：查單核實後交核心 mark_paid（guard 用失敗方向的 claim），流程繼續，ACK。
 *   A-LATE-TIMEOUT／A-REFUNDED-DUPLICATE／A-CLOSED-OTHER-TRADE  訂單已結束：查單核實、交核心 mark_paid（核心以訂單狀態
 *                     拒絕並自己通知店家），外掛在付款明細留 ecpay_paid_after_close 記號（expected_status＝核心回報的狀態）、
 *                     記 CRITICAL（已退款或訂單列是另一個 TradeNo 時註明重複付款），落盤才 ACK。
 *   A-ARCHIVED-CREDIT／A-FAILURE-UNBOUND  已歸檔或失敗方向也綁不上、訂單已結束：查單核實、交核心公開的
 *                     notify_paid_after_close()，留記號、CRITICAL、ACK。
 *   12-04 裁定 J-04(2)（具名的期望變更；原本這些格是 CRITICAL、HTTP 500、零寫入）：查單核實、但沒有安全入口
 *   套用到訂單的付款，在付款明細 ecpay_late_paid 留記錄並在同一次寫入加訂單備註（核心 with_note()；核心沒有時外掛照 notes
 *   形狀自己加），釘訂單狀態 CAS，落盤才 ACK：
 *     A-ARCHIVED-PENDING（open_order）、A-ARCHIVED-PAID／A-UNBOUND-PAID-OTHER／A-RACE-OTHER（duplicate，CRITICAL 寫明重複付款）、
 *     A-FAILURE-UNBOUND-PENDING／A-UNSUPPORTED-STATE／A-CORE-REFUSED-OPEN（unattributed）。
 *     A-RECORD-*：重送不再查單、寫不進去／CAS 不符／記錄讀不懂都 500、核心沒有 with_note() 的備援、寫入當下重讀到
 *     並行的重送已記錄同一筆就不重複記錄與備註。
 *   12-05 裁定 R5-3（具名的期望變更）：已結束訂單留記號時，核心的備註照舊，外掛在留記號的同一次寫入另加一則訂單備註
 *   （綠界訂單編號、交易編號、金額）；只有確定重複付款（訂單列記著另一筆交易：一般綠界的訂單列只由已付款的 CAS 寫）才寫「重複付款，
 *   請到綠界後台人工退款」與那一筆交易編號，其他寫「請到綠界後台核對並人工處理」。A-LATE-TIMEOUT、A-ARCHIVED-CREDIT、
 *   A-FAILURE-UNBOUND、A-REFUNDED-DUPLICATE、A-CLOSED-OTHER-TRADE 的事件順序在 marker-write 之前多了 core-note、notes-write（原本
 *   沒有），另加備註內容檢查；新格 A-R3-…：已退款＋訂單列別筆（確定）、記號並行已寫（不加備註）、記號讀不懂（不加備註、500）。
 *   12-05 第六顆裁定（具名的期望變更）：
 *     2／3 確定重複付款＝訂單上已有另一筆成功付款（已付款／履約中，或已退款而訂單列記別筆）而這次是不同交易；已取消、已關閉不算。
 *          A-CLOSED-OTHER-TRADE（已取消＋訂單列別筆）改成不確定：備註只寫事實、CRITICAL 不寫重複付款；A-REFUNDED-DUPLICATE（已退款、
 *          訂單列沒有值）的 CRITICAL 不再寫重複付款。已付款而訂單列沒有值＝判不出由哪一筆付清：possible_duplicate（新格 A-R6-PAID-…），
 *          CRITICAL 寫「可能重複付款」（YSLogger 替身多一個 -possible-duplicate 標記）。
 *     4    核心已為這一筆寫過備註（付款明細 _ys_payment_settlement 的收款事實或通知認領）：外掛只加一則「補充說明（同一筆付款，
 *          不是另一筆）」，新格 A-R6-NOTED-…。
 *     5    記號落盤就 ACK；核心沒有認領通知（＝店家信沒寄）時，CRITICAL 之後多 template-check、log:error（帶原因）、alert-write
 *          （後台中央提示），具名變更：A-LATE-TIMEOUT、A-ARCHIVED-CREDIT、A-FAILURE-UNBOUND、A-REFUNDED-DUPLICATE、A-CLOSED-OTHER-TRADE、
 *          A-R3-REFUNDED-OTHER 的事件尾端多這三個；提示寫不進去照樣 ACK（A-R6-ALERT-THROWS）。訂單列就是這一筆（核心當原付款重送、
 *          刻意不通知）且範本在時不提示（A-R6-SAME-ROW）。提示只在「這一次是我們寫下記號」時發：核心 CAS 衝突重跑 mutator 時
 *          每次重新判斷（A-R6-CAS-RETRY-…；替身 detail_on_conflict 模擬衝突一次）。
 *   12-05 非作者終審 K-02（K-01／K-02 修正；具名的期望變更）：A-R6-SAME-ROW 原本「訂單列就是這一筆
 *     ＝核心刻意不通知，不提示」。核心只在原付款重送的條件全部成立時才刻意不通知（核心 3.0.2 的 YSOrderRefundEligibility::
 *     original_payment_recorded() 回 true、訂單在核心現金道、核心收款狀態讀得懂）；這格的子程序沒有這個核心類別（同 2.67.11～3.0.1 的
 *     核心），核心會照常走現金道，店家信沒寄出就要提示：事件尾端改成 $mail_tail（not_notified）。新格 A-K02-…：子程序情境名以 k02- 開頭
 *     時才宣告核心付款明細 YSPaymentDetailStore 與 YSOrderRefundEligibility 的替身（原有各格不受影響），問到 original_payment_recorded()
 *     記 eligibility 事件；條件成立不提示、外掛備註寫明是原付款的再次通知（O-06），任一條不成立照樣提示。
 *   12-05 K01K02 R2 裁定 (4)：原付款重送是核心預期的重送、店家不用做事：log 改記 info，寫「同一筆付款重送，已確認為訂單
 *     記錄的原付款，無需處理」，不記 CRITICAL。具名的期望變更：A-K02-REPLAY、A-K02-REPLAY-TEMPLATE-MISSING、A-K02-CANCELLED-REPLAY 的
 *     事件 log:critical 改成 log:info。YSLogger 替身另把「等級<TAB>訊息」逐行寫進記號檔旁的 .log 檔（事件不變，原有各格不受影響），
 *     新格 A-K02-LOG-LEVEL 讀它：原付款重送記 info 與字樣；不確定、確定重複、已付款的可能重複付款照舊 CRITICAL 與人工處理／退款字樣。
 *   使用者 12-10（具名的期望變更：後台全頁提示造成困擾，拿掉）：上面裁定 5 的「後台中央提示」不再有。店家信沒寄出時，說明接在同一則
 *     外掛備註後面（同一次寫入；範本不存在／其他原因各一句，期望值手寫在 $mail_note），查範本移到寫外掛備註之前（mutator 第一次寫
 *     備註前查一次），CRITICAL 之後只剩 log:error（帶原因），不再有 alert-write。用 $mail_tail 的各格改由 $mailed() 把 template-check
 *     插在第一個 core-note 前面；A-R6-ALERT-THROWS 改成「option 寫入會丟例外也不影響，因為不再寫 option」；A-R6-CAS-RETRY-MARKER
 *     第一次跑 mutator 時會查一次範本（那一次的結果因 CAS 衝突丟掉），重跑看到記號就不加備註、不記 log。
 *   查單不明或未付款 → 0|Verification Pending（500）；查單不符、沒帶 TradeNo、核心 stale／可重試、記號或記錄沒落盤
 *   → 0|Persist Failed（500）。同一筆的重送不再查單、直接 ACK。
 *   正控：失敗方向（已歸檔或綁不上）、延遲通知帳本收下、模擬付款、站內付訂單、一般成功通知都照舊。
 *
 * 替身：EcpayPaymentAttempt 的 callback_claim 依情境的派送狀態回結果——派送是核心誠實結算的終態失敗時，成功方向回 null、
 * 失敗方向綁得上；這與終審者用真核心 b571dfb＋真外掛跑的探針結果相同（終審檔第 6 節 tools/judge_late_paid_claim_probe.php
 * 的 P3、P4）。YSOrder 替身有每請求快取（forget 才重讀），生命週期替身依訂單狀態回核心的形狀。
 * 每格各開一個子程序（controller 會 exit），子程序把事件逐行寫進記號檔；比對的是事件名稱的完整順序（「|」後面是內容）。
 *
 * Run: php tests/regression/v082_aio_late_paid_notify.php
 */

declare(strict_types=1);

namespace {
	if (! defined('ABSPATH')) {
		define('ABSPATH', __DIR__);
	}
	if (! defined('YS_ECOMMERCE_TABLE_PREFIX')) {
		define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
	}

	final class WP_REST_Request
	{
		/** @param array<string,string> $params */
		public function __construct(private array $params) {}

		/** @return array<string,string> */
		public function get_params(): array { return $this->params; }
		/** @return array<string,string> */
		public function get_body_params(): array { return $this->params; }
	}

	function sanitize_text_field($value): string
	{
		return trim(strip_tags((string) $value));
	}

	function wp_unslash($value)
	{
		return is_string($value) ? stripslashes($value) : $value;
	}

	function wp_json_encode($data)
	{
		return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}

	function status_header(int $status): void
	{
		v079_event('http:' . $status);
	}

	/** 訂單備註的時間欄位（核心 with_note() 與外掛備援同一個形狀）。 */
	function current_time(string $type): string
	{
		unset($type);
		return '2026-12-04 08:00:00';
	}

	function v079_event(string $event): void
	{
		file_put_contents((string) $GLOBALS['v079_marker'], str_replace("\n", ' ', $event) . "\n", FILE_APPEND);
	}

	/**
	 * 12-05 第六顆裁定 5 時後台中央提示存在 option（記憶體替身；寫入時記 alert-write 事件，情境 option_throws 模擬寫入丟例外）。
	 * 使用者 12-10 拿掉提示後，外掛不再寫這個 option；替身留著當絆線：寫了就多一個 alert-write 事件，事件順序對不上。
	 */
	$GLOBALS['v082_options'] = [];
	function get_option(string $name, $default = false)
	{
		return array_key_exists($name, $GLOBALS['v082_options']) ? $GLOBALS['v082_options'][$name] : $default;
	}

	function update_option(string $name, $value, $autoload = null): bool
	{
		unset($autoload);
		if (true === ($GLOBALS['v079_state']['option_throws'] ?? false)) {
			throw new RuntimeException('option write failed');
		}
		$GLOBALS['v082_options'][$name] = $value;
		v079_event('alert-write|' . $name . '=' . json_encode($value));
		return true;
	}

	function delete_option(string $name): bool
	{
		unset($GLOBALS['v082_options'][$name]);
		return true;
	}

	function do_action(string $hook, ...$args): void
	{
		if ($hook !== 'ys_ec_payment_late_success_recorded' || false === ($GLOBALS['v079_state']['late_success_listener'] ?? true)) {
			return;
		}
		v079_event('late-success|' . json_encode([$args, $GLOBALS['v079_state']['detail']['ecpay_late_paid'] ?? null]));
	}

	/** @return array<string,array<string,mixed>> 情境 → 與預設值不同的部分 */
	function v079_scenarios(): array
	{
		$unbound_marker = ['ecpay_paid_after_close' => [['trade_no' => 'LOCAL-TRADE-1', 'amount' => 100, 'source' => 'ecpay_notify', 'attempt' => 'attempt_unbound']]];
		$archived_marker = ['ecpay_paid_after_close' => [['trade_no' => 'LOCAL-TRADE-1', 'amount' => 100, 'source' => 'ecpay_notify', 'attempt' => 'archived_attempt']]];
		$query = static function (array $data, bool $success = true): array {
			return [
				'success'      => $success,
				'mac_verified' => $success,
				'message'      => '',
				'data'         => array_merge(['MerchantID' => 'LOCAL-MERCHANT', 'MerchantTradeNo' => 'YS7TLOCAL', 'TradeStatus' => '1', 'TradeAmt' => '100', 'TradeNo' => 'LOCAL-TRADE-1'], $data),
			];
		};
		$installment = ['gateway' => 'ys_ec_ecpay_credit_installment', 'detail' => ['payment_method' => 'ys_ec_ecpay_credit_installment'], 'params' => ['stage' => '0']];
		$late_record = static fn(string $attempt, string $kind): array => ['ecpay_late_paid' => [['trade_no' => 'LOCAL-TRADE-1', 'amount' => 100, 'source' => 'ecpay_notify', 'attempt' => $attempt, 'kind' => $kind]]];
		$archived_open = ['status' => 'pending', 'archived' => true, 'dispatch' => 'submitted'];

		return [
			'late-timeout'          => ['status' => 'timeout'],
			'late-timeout-replay'   => ['status' => 'timeout', 'detail' => $unbound_marker],
			'unbound-pending'       => [],
			'unbound-offline'       => ['status' => 'offline_payment'],
			'unbound-paid-replay'   => ['status' => 'processing', 'gateway_trade_no' => 'LOCAL-TRADE-1'],
			'unbound-paid-other'    => ['status' => 'processing', 'gateway_trade_no' => 'OTHER-TRADE'],
			'archived-timeout'      => ['status' => 'timeout', 'archived' => true, 'dispatch' => 'submitted'],
			'archived-replay'       => ['status' => 'timeout', 'archived' => true, 'dispatch' => 'submitted', 'detail' => $archived_marker],
			'archived-pending'      => ['status' => 'pending', 'archived' => true, 'dispatch' => 'submitted'],
			'archived-paid'         => ['status' => 'processing', 'archived' => true, 'dispatch' => 'submitted', 'gateway_trade_no' => 'OTHER-TRADE'],
			'archived-query-unpaid' => ['status' => 'timeout', 'archived' => true, 'dispatch' => 'submitted', 'query' => $query(['TradeStatus' => '0'])],
			'query-unpaid'          => ['query' => $query(['TradeStatus' => '0'])],
			'query-unknown'         => ['query' => $query([], false)],
			'query-amount'          => ['query' => $query(['TradeAmt' => '99'])],
			'query-trade'           => ['query' => $query(['TradeNo' => 'OTHER-TRADE'])],
			'no-tradeno'            => ['params' => ['TradeNo' => '']],
			'core-retryable'        => ['core' => 'retryable'],
			'core-stale'            => ['core' => 'stale'],
			'race-same'             => ['race' => 'LOCAL-TRADE-1'],
			'race-other'            => ['race' => 'OTHER-TRADE'],
			'marker-fail'           => ['status' => 'timeout', 'marker_fail' => true],
			'marker-cas'            => ['status' => 'timeout', 'status_after_core' => 'cancelled'],
			'failure-unbound'       => ['status' => 'timeout', 'dispatch' => 'none'],
			'refunded-duplicate'    => ['status' => 'refunded'],
			'closed-other-trade'    => ['status' => 'cancelled', 'gateway_trade_no' => 'FIRST-TRADE'],
			// 12-05 裁定 R5-3：已結束訂單的外掛備註。
			'r3-refunded-other'     => ['status' => 'refunded', 'gateway_trade_no' => 'FIRST-TRADE'],
			'r3-closed-concurrent'  => ['status' => 'timeout', 'detail_at_mutate' => $unbound_marker],
			'r3-closed-unreadable'  => ['status' => 'timeout', 'detail' => ['ecpay_paid_after_close' => ['trade_no' => 'OTHER-TRADE']]],
			'unsupported-state'     => ['status' => 'remit_reported'],
			// 12-04 裁定 J-04(2)：查單核實的付款一律落盤（記錄＋訂單備註，訂單狀態 CAS）才 ACK。
			'archived-paid-same'    => ['status' => 'processing', 'archived' => true, 'dispatch' => 'submitted', 'gateway_trade_no' => 'LOCAL-TRADE-1'],
			'archived-paid-query-unpaid' => ['status' => 'processing', 'archived' => true, 'dispatch' => 'submitted', 'gateway_trade_no' => 'OTHER-TRADE', 'query' => $query(['TradeStatus' => '0'])],
			'failure-unbound-pending' => ['dispatch' => 'none'],
			'core-refused-open'     => ['core' => 'refused'],
			'dup-query-amount'      => ['status' => 'processing', 'gateway_trade_no' => 'OTHER-TRADE', 'query' => $query(['TradeAmt' => '99'])],
			'record-replay'         => array_merge($archived_open, ['detail' => $late_record('archived_attempt', 'open_order')]),
			'record-replay-unbound' => ['status' => 'processing', 'gateway_trade_no' => 'OTHER-TRADE', 'detail' => $late_record('attempt_unbound', 'duplicate')],
			'record-fail'           => array_merge($archived_open, ['marker_fail' => true]),
			'record-cas'            => array_merge($archived_open, ['status_after_query' => 'processing']),
			'record-no-note'        => $archived_open,
			'record-unreadable'     => array_merge($archived_open, ['detail' => ['ecpay_late_paid' => 'unreadable']]),
			'record-concurrent'     => array_merge($archived_open, ['detail_at_mutate' => $late_record('archived_attempt', 'open_order')]),
			'record-conflict-replay' => array_merge($archived_open, ['detail_on_conflict' => $late_record('archived_attempt', 'open_order')]),
			'record-failed-cas'      => array_merge($archived_open, ['fail_after_mutator' => true]),
			'record-no-listener'     => array_merge($archived_open, ['late_success_listener' => false]),
			'record-unreadable-map' => array_merge($archived_open, ['detail' => ['ecpay_late_paid' => ['trade_no' => 'OTHER-TRADE']]]),
			'unbound-installment'   => $installment,
			'ecpg-unbound'          => ['status' => 'timeout', 'gateway' => 'ys_ec_ecpay_ecpg_credit', 'detail' => ['payment_method' => 'ys_ec_ecpay_ecpg_credit']],
			'ctl-archived-failure'  => ['status' => 'timeout', 'archived' => true, 'dispatch' => 'submitted', 'params' => ['RtnCode' => '0', 'RtnMsg' => 'Failed']],
			'ctl-unbound-failure'   => ['dispatch' => 'none', 'params' => ['RtnCode' => '0', 'RtnMsg' => 'Failed']],
			'ctl-late-ledger'       => ['status' => 'timeout', 'late' => 'persisted'],
			'ctl-simulated'         => ['status' => 'timeout', 'params' => ['SimulatePaid' => '1']],
			'ctl-normal-paid'       => ['dispatch' => 'submitted'],
			'ctl-normal-installment' => array_merge($installment, ['dispatch' => 'submitted']),
			'ctl-ecpg-current'      => ['dispatch' => 'submitted', 'gateway' => 'ys_ec_ecpay_ecpg_credit', 'detail' => ['payment_method' => 'ys_ec_ecpay_ecpg_credit']],
			// 12-05 第六顆裁定 2～5。
			'r6-noted'              => ['status' => 'timeout', 'core_notify' => 'claim'],
			'r6-noted-archived'     => ['status' => 'timeout', 'archived' => true, 'dispatch' => 'submitted', 'core_notify' => 'claim'],
			'r6-noted-certain'      => ['status' => 'refunded', 'gateway_trade_no' => 'FIRST-TRADE', 'core_notify' => 'claim'],
			'r6-template-missing'   => ['status' => 'timeout', 'core_notify' => 'note_only', 'template' => 'missing'],
			'r6-throw'              => ['status' => 'timeout', 'archived' => true, 'dispatch' => 'submitted', 'core_notify' => 'throw'],
			'r6-alert-throws'       => ['status' => 'timeout', 'option_throws' => true],
			'r6-same-row'           => ['status' => 'refunded', 'gateway_trade_no' => 'LOCAL-TRADE-1'],
			'r6-same-row-template-missing' => ['status' => 'refunded', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'template' => 'missing'],
			'r6-paid-no-column'     => ['status' => 'processing'],
			'r6-archived-paid-no-column' => ['status' => 'processing', 'archived' => true, 'dispatch' => 'submitted'],
			'r6-race-no-column'     => ['race' => ''],
			'r6-cas-retry-marker'   => ['status' => 'timeout', 'detail_on_conflict' => $unbound_marker],
			'r6-cas-retry-other'    => ['status' => 'timeout', 'detail_on_conflict' => ['v082_concurrent' => 'other writer']],
			// 12-05 非作者終審 K-02：k02- 開頭的情境才有核心付款明細與 original_payment_recorded() 的替身（recorded＝true／false／throw）。
			'k02-replay'            => ['status' => 'refunded', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'recorded' => 'true'],
			'k02-replay-template-missing' => ['status' => 'refunded', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'recorded' => 'true', 'template' => 'missing'],
			'k02-cancelled-replay'  => ['status' => 'cancelled', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'recorded' => 'true'],
			'k02-recorded-false'    => ['status' => 'refunded', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'recorded' => 'false'],
			'k02-recorded-throws'   => ['status' => 'refunded', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'recorded' => 'throw'],
			'k02-abnormal'          => ['status' => 'abnormal', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'recorded' => 'true'],
			'k02-state-unreadable'  => ['status' => 'refunded', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'recorded' => 'true', 'core_detail' => ['_ys_payment_settlement' => ['broken']]],
			'k02-row-other'         => ['status' => 'refunded', 'gateway_trade_no' => 'FIRST-TRADE', 'recorded' => 'true'],
			// 晚到付款整合（終審 NOTIFY-FINAL 第 7 節第 7 點，K-04）：成功方向綁得上目前付款嘗試，核心以訂單已結束拒絕。
			'k04-cancelled'         => ['status' => 'cancelled', 'dispatch' => 'submitted'],
			'k04-noted'             => ['status' => 'timeout', 'dispatch' => 'submitted', 'core_notify' => 'claim'],
			'k04-template-missing'  => ['status' => 'timeout', 'dispatch' => 'submitted', 'core_notify' => 'note_only', 'template' => 'missing'],
			'k04-replay'            => ['status' => 'timeout', 'dispatch' => 'submitted', 'detail' => ['ecpay_paid_after_close' => [['trade_no' => 'LOCAL-TRADE-1', 'amount' => 100, 'source' => 'ecpay_notify', 'attempt' => 'current_attempt']]]],
			'k04-marker-fail'       => ['status' => 'timeout', 'dispatch' => 'submitted', 'marker_fail' => true],
			// 晚到付款整合（第 7 節第 8 點，O-04）：延遲帳本收下的成功款。
			'ledger-pending'        => ['status' => 'pending', 'late' => 'persisted'],
			'ledger-paid-other'     => ['status' => 'processing', 'gateway_trade_no' => 'OTHER-TRADE', 'late' => 'persisted'],
			'ledger-paid-same'      => ['status' => 'processing', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'late' => 'persisted'],
			'ledger-replay'         => ['status' => 'timeout', 'late' => 'persisted', 'detail' => $archived_marker],
			'ledger-marker-fail'    => ['status' => 'timeout', 'late' => 'persisted', 'marker_fail' => true],
			// 只寫確定的事實：沒有查單的兩條路（綁得上目前付款嘗試的已結束拒絕、延遲帳本收下）補足各種備註與 log；可重試的拒絕不走已結束記號流程。
			'ledger-paid-no-column' => ['status' => 'processing', 'late' => 'persisted'],
			'ledger-unsupported'    => ['status' => 'remit_reported', 'late' => 'persisted'],
			'k02-k04-replay'        => ['status' => 'refunded', 'dispatch' => 'submitted', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'recorded' => 'true'],
			'k02-ledger-replay'     => ['status' => 'refunded', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'late' => 'persisted', 'recorded' => 'true'],
			'k04-retryable'         => ['status' => 'timeout', 'dispatch' => 'submitted', 'core' => 'retryable'],
		];
	}
}

namespace YangSheep\Ecommerce\DTOs {
	final class YSPaymentDetailDTO
	{
		/** @param array<string,mixed> $data */
		private function __construct(private array $data) {}

		/** @param array<string,mixed> $detail */
		public static function from_legacy_array(array $detail, string $fallback): self
		{
			unset($fallback);
			return new self($detail);
		}

		public function get(string $key, $default = null)
		{
			return $this->data[$key] ?? $default;
		}

		/** @return array<string,mixed> */
		public function to_array(): array { return $this->data; }
	}
}

namespace YangSheep\Ecommerce\Models {
	/** 有每請求快取：forget() 之後的 find() 才重讀情境狀態（真核心的 find 也有快取）。 */
	final class YSOrder
	{
		private static ?object $cache = null;

		public static function forget(int $id): void
		{
			unset($id);
			self::$cache = null;
		}

		public static function find(int $id): ?object
		{
			if (7 !== $id) {
				return null;
			}
			if (null === self::$cache) {
				$s = $GLOBALS['v079_state'];
				self::$cache = (object) [
					'id'               => 7,
					'status'           => $s['status'],
					'total'            => '100',
					'currency'         => 'TWD',
					'gateway_id'       => $s['gateway'],
					'payment_method'   => $s['gateway'],
					'gateway_trade_no' => $s['gateway_trade_no'],
					'customer_id'      => 0,
					'payment_detail'   => json_encode($s['detail']),
				];
			}
			return self::$cache;
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	if ('record-no-note' === (string) ($GLOBALS['argv'][2] ?? '')) {
		/** 沒有 with_note() 的核心（例如 2.67.x 沒有這個類別的新方法）：外掛照 payment_detail notes 的形狀自己附加。 */
		final class YSPaymentSettlementPolicy
		{
			public const CLOSED_UNPAID_STATUSES = ['cancelled', 'failed', 'timeout', 'abnormal', 'trash', 'refunded'];

			/** @param array<string,scalar|null> $facts */
			public static function notify_paid_after_close(int $order_id, string $source, string $transaction, array $facts = []): bool
			{
				\v079_event('policy-notify|' . json_encode([$order_id, $source, $transaction, $facts], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
				return true;
			}
		}
	} else {
		final class YSPaymentSettlementPolicy
		{
			public const CLOSED_UNPAID_STATUSES = ['cancelled', 'failed', 'timeout', 'abnormal', 'trash', 'refunded'];
			public const STATE_KEY                 = '_ys_payment_settlement';
			public const TEMPLATE_PAID_AFTER_CLOSE = 'admin_payment_received_after_close';

			/**
			 * 12-05 第六顆：情境 core_notify＝''（只記呼叫，舊格）、claim（照 b571dfb 現金道寫收款事實＋核心備註＋通知認領）、
			 * note_only（範本不存在：事實＋備註、沒有認領）、throw。核心自己的寫入直接進付款明細（不經外掛的 mutate），記 core-paid-after-close。
			 *
			 * @param array<string,scalar|null> $facts
			 */
			public static function notify_paid_after_close(int $order_id, string $source, string $transaction, array $facts = []): bool
			{
				\v079_event('policy-notify|' . json_encode([$order_id, $source, $transaction, $facts], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
				$mode = (string) ($GLOBALS['v079_state']['core_notify'] ?? '');
				if ('throw' === $mode) {
					throw new \RuntimeException('core notify failed');
				}
				if ('claim' !== $mode && 'note_only' !== $mode) {
					return true;
				}
				$s    = &$GLOBALS['v079_state'];
				$key  = hash('sha256', $source . '|' . $transaction);
				$root = is_array($s['detail'][self::STATE_KEY] ?? null) ? $s['detail'][self::STATE_KEY] : [];
				// 晚到付款整合（K-04）：核心 b571dfb 同一筆交易的事實已在就沿用、不再加備註也不再認領（:2378-2382）；替身照做。
				if (isset($root['paid_after_close'][$key])) {
					\v079_event('core-paid-after-close-exists');
					return false;
				}
				$root['paid_after_close'][$key] =['source' => $source, 'trade_no' => $transaction, 'mer_trade_no' => 'YS7TLOCAL', 'amount' => '100.00', 'detected_at' => 1];
				if ('claim' === $mode) {
					$root['notices']['paid_after_close'][$key] = 1;
				}
				$s['detail'][self::STATE_KEY] = $root;
				$notes   = is_array($s['detail']['notes'] ?? null) ? $s['detail']['notes'] : [];
				$notes[] = ['note' => '訂單狀態是「已逾時」時收到付款通知（金流回報付款成功，交易 ' . $transaction . '）。訂單沒有改回已付款、系統不會自動退款；請到金流後台核對並人工處理。', 'type' => 'warning', 'time' => current_time('mysql')];
				$s['detail']['notes'] = $notes;
				\v079_event('core-paid-after-close|' . $mode);
				return 'claim' === $mode;
			}

			/** 與核心 b571dfb YSPaymentSettlementPolicy::with_note() 相同的形狀（訂單時間軸會合併 payment_detail.notes）。 */
			public static function with_note(array $detail, string $note, string $type = 'warning'): array
			{
				\v079_event('core-note');
				$notes   = is_array($detail['notes'] ?? null) ? $detail['notes'] : [];
				$notes[] = ['note' => $note, 'type' => $type, 'time' => current_time('mysql')];
				$detail['notes'] = $notes;
				return $detail;
			}
		}
	}

	/** 依訂單狀態回核心 mark_paid 的形狀：pending／offline_payment 成功；其他以訂單狀態拒絕（已結束的由核心自己通知店家）。 */
	final class YSPaymentLifecycleService
	{
		public static function mark_paid(int $order_id, object $detail, string $source, ?callable $guard = null, array $options = []): array
		{
			\v079_event('mark_paid:' . $source);
			$s     = &$GLOBALS['v079_state'];
			$fresh = (object) ['id' => $order_id, 'status' => $s['status'], 'gateway_id' => $s['gateway'], 'payment_method' => $s['gateway'], 'gateway_trade_no' => $s['gateway_trade_no']];
			if (null !== $guard && ! $guard($s['detail'], $fresh)) {
				return ['success' => false, 'retryable' => false, 'outcome' => 'stale', 'from' => $s['status']];
			}
			if ('stale' === $s['core']) {
				return ['success' => false, 'retryable' => false, 'outcome' => 'stale', 'from' => $s['status']];
			}
			if ('retryable' === $s['core']) {
				return ['success' => false, 'retryable' => true, 'outcome' => 'db_error', 'from' => $s['status']];
			}
			if ('refused' === $s['core']) {
				// 核心以其他原因拒絕（非 retryable、不是 stale）。
				\v079_event('core-refused:' . $s['status']);
				return ['success' => false, 'retryable' => false, 'outcome' => 'rejected', 'from' => $s['status']];
			}
			if (null !== $s['race']) {
				// CAS 之前另一條路已把訂單推成已付款。
				$s['status']           = 'processing';
				$s['gateway_trade_no'] = (string) $s['race'];
			}
			$from = $s['status'];
			if (in_array($from, ['pending', 'offline_payment'], true)) {
				$patch                 = $options['detail_patch'] ?? null;
				$s['detail']           = is_callable($patch) ? $patch($s['detail']) : $s['detail'];
				$s['status']           = 'processing';
				$s['gateway_trade_no'] = (string) ($options['columns']['gateway_trade_no'] ?? '');
				\v079_event('paid-cas|' . json_encode([
					'columns'  => $options['columns'] ?? [],
					'expected' => $options['expected_column_values'] ?? [],
					'detail'   => $s['detail'],
					'dto'      => $detail->to_array(),
				], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
				return ['success' => true, 'retryable' => false, 'outcome' => 'won', 'from' => $from, 'to' => 'processing'];
			}
			\v079_event('core-refused:' . $from);
			// 12-05 第六顆：真核心（b571dfb YSPaymentLifecycleService:1760）以訂單狀態拒絕已結束訂單時自己呼叫已結束訂單收款通知；
			// 只在情境設了 core_notify 時模擬，舊格照舊。
			if ('' !== (string) ($s['core_notify'] ?? '') && in_array($from, YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES, true)) {
				try {
					YSPaymentSettlementPolicy::notify_paid_after_close($order_id, 'payment', (string) $detail->get('trade_no', ''), []);
				} catch (\Throwable $error) {
					unset($error);
				}
			}
			if (null !== $s['status_after_core']) {
				$s['status'] = (string) $s['status_after_core'];
			}
			return ['success' => false, 'retryable' => false, 'outcome' => 'rejected', 'from' => $from];
		}

		public static function mark_failed(int $order_id, object $detail, string $source, string $target = 'failed', ?callable $guard = null, array $options = []): array
		{
			unset($order_id, $detail, $target, $guard, $options);
			\v079_event('mark_failed:' . $source);
			return ['success' => true, 'retryable' => false, 'outcome' => 'won'];
		}

		public static function mark_pending_offline(int $order_id, object $detail, string $source, ?callable $guard = null, array $options = []): array
		{
			unset($order_id, $detail, $guard, $options);
			\v079_event('mark_pending_offline:' . $source);
			return ['success' => true, 'retryable' => false, 'outcome' => 'won'];
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	if (str_starts_with((string) ($GLOBALS['argv'][2] ?? ''), 'k02-')) {
		/**
		 * 12-05 非作者終審 K-02：核心付款明細（真外掛的 OrderPaymentDetail 讀的也是這一份；情境另給 core_detail 時用它，
		 * 模擬核心收款狀態讀不懂）。只在 k02- 情境宣告。
		 */
		final class YSPaymentDetailStore
		{
			public static function read(int $order_id): ?array
			{
				$s = $GLOBALS['v079_state'];
				return 7 === $order_id ? ($s['core_detail'] ?? $s['detail']) : null;
			}
		}
	}
}

namespace YangSheep\Ecommerce\Services\Order {
	if (str_starts_with((string) ($GLOBALS['argv'][2] ?? ''), 'k02-')) {
		/** 12-05 非作者終審 K-02：核心 3.0.2 的 original_payment_recorded()；問一次記一個 eligibility 事件（訂單 id、狀態、訂單列）。 */
		final class YSOrderRefundEligibility
		{
			public static function original_payment_recorded(object $order): bool
			{
				\v079_event('eligibility|' . json_encode([(int) ($order->id ?? 0), (string) ($order->status ?? ''), (string) ($order->gateway_trade_no ?? '')]));
				$mode = (string) ($GLOBALS['v079_state']['recorded'] ?? 'false');
				if ('throw' === $mode) {
					throw new \RuntimeException('eligibility failed');
				}
				return 'true' === $mode;
			}
		}
	}
}

namespace YangSheep\YSCartEcpay\Payment {
	final class EcpayPaymentAttempt
	{
		/** 測試裡的訂單都沒有店家處理過的付款；真的那一支由 v124、v125 檢查。 */
		public static function payment_handled_by_store( array $detail, mixed $trade_no, string $merchant_trade_no ): bool { return false; }
		public const ACTION_SUCCESS = 'success';
		public const ACTION_FAILURE = 'failure';
		public const ACTION_PAYMENT_INFO = 'payment_info';
		public const LATE_CALLBACK_NOT_LATE = 'not_late';
		public const LATE_CALLBACK_REJECTED = 'rejected';
		public const LATE_CALLBACK_PERSISTED = 'persisted';
		public const LATE_CALLBACK_ANOMALY_PERSISTED = 'anomaly_persisted';
		public const LATE_CALLBACK_RETRY = 'retry';

		public static function record_historical_callback(object $order, array $params, string $merchant_id, string $environment, string $action): string
		{
			unset($order, $params, $merchant_id, $environment, $action);
			\v079_event('late-probe');
			return 'persisted' === $GLOBALS['v079_state']['late'] ? self::LATE_CALLBACK_PERSISTED : self::LATE_CALLBACK_NOT_LATE;
		}

		/** 晚到付款整合（終審 NOTIFY-FINAL 第 7 節第 8 點）：延遲帳本收下的成功款，從帳本證明的那一筆（這裡就是通知本身）。 */
		public static function historical_paid_notice_claim(object $order, array $detail, array $params, string $merchant_id, string $environment): ?array
		{
			unset($order, $detail);
			\v079_event('historical-claim');
			if ('persisted' !== $GLOBALS['v079_state']['late'] || '1' !== (string) ($params['RtnCode'] ?? '')
				|| 'LOCAL-MERCHANT' !== $merchant_id || 'stage' !== $environment || '' === (string) ($params['TradeNo'] ?? '')) {
				return null;
			}
			return ['entry_key' => 'fixture', 'entry' => [], 'trade_no' => (string) $params['TradeNo'], 'amount' => (int) $params['TradeAmt'], 'duplicate' => false];
		}

		public static function identity_is_discoverable(array $detail, string $merchant_trade_no, int $order_id = 0): bool
		{
			unset($detail, $order_id);
			return 'YS7TLOCAL' === $merchant_trade_no;
		}

		public static function historical_callback_matches(object $order, array $detail, string $merchant_trade_no, int $amount, string $merchant_id, string $environment): bool
		{
			unset($order, $detail);
			return true === $GLOBALS['v079_state']['archived']
				&& 'YS7TLOCAL' === $merchant_trade_no && 100 === $amount && 'LOCAL-MERCHANT' === $merchant_id && 'stage' === $environment;
		}

		/** 派送 terminal_failed（核心誠實結算）時成功方向回 null、失敗方向綁得上；none＝兩個方向都綁不上。 */
		public static function callback_claim(object $order, array $detail, string $merchant_trade_no, int $amount, string $merchant_id, string $environment = '', string $action = self::ACTION_SUCCESS): ?array
		{
			\v079_event('claim:' . $action);
			$dispatch = $GLOBALS['v079_state']['dispatch'];
			if ('none' === $dispatch || ($detail['mer_trade_no'] ?? '') !== $merchant_trade_no || 100 !== $amount
				|| 'LOCAL-MERCHANT' !== $merchant_id || 'stage' !== $environment) {
				return null;
			}
			if ('terminal_failed' === $dispatch && self::ACTION_SUCCESS === $action) {
				return null;
			}
			return [
				'gateway_id'           => (string) ($order->gateway_id ?? ''),
				'merchant_trade_no'    => $merchant_trade_no,
				'charged_amount'       => $amount,
				'merchant_id'          => $merchant_id,
				'environment'          => $environment,
				'action'               => $action,
				'scalar_gateway_bound' => true,
			];
		}

		public static function callback_guard(array $claim): callable
		{
			return static function (array $detail, ?object $fresh = null) use ($claim): bool {
				\v079_event('guard:' . $claim['action']);
				return ($detail['mer_trade_no'] ?? '') === $claim['merchant_trade_no']
					&& is_object($fresh) && ($fresh->gateway_id ?? null) === $claim['gateway_id'];
			};
		}

		public static function callback_detail_patch(array $claim, array $fields = []): callable
		{
			unset($claim);
			return static fn(array $detail): array => array_merge($detail, $fields);
		}

		public static function callback_lifecycle_options(array $claim, callable $patch, array $columns = []): array
		{
			$columns['gateway_id'] = (string) ($claim['gateway_id'] ?? '');
			return ['detail_patch' => $patch, 'columns' => $columns, 'expected_column_values' => ['gateway_id' => $columns['gateway_id']]];
		}
	}

	final class EcpayPaymentClient
	{
		public function query_trade(string $merchant_trade_no): array
		{
			\v079_event('query:' . $merchant_trade_no);
			if (null !== $GLOBALS['v079_state']['status_after_query']) {
				// 查單期間訂單狀態被別的請求改了（例如新的付款嘗試付清）。
				$GLOBALS['v079_state']['status'] = (string) $GLOBALS['v079_state']['status_after_query'];
			}
			return $GLOBALS['v079_state']['query'];
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger
	{
		/** 12-05 K01K02 R2：等級與完整訊息另寫進記號檔旁的 .log 檔（不進事件序列）。 */
		private static function line(string $level, string $message): void
		{
			if (! isset($GLOBALS['v079_marker']) || '' === (string) $GLOBALS['v079_marker']) {
				return;
			}
			\file_put_contents((string) $GLOBALS['v079_marker'] . '.log', $level . "\t" . \str_replace("\n", ' ', $message) . "\n", FILE_APPEND);
		}

		public static function error(string $channel, string $message, array $context = []): void
		{
			unset($channel);
			self::line('error', $message);
			$tag = str_starts_with($message, 'CRITICAL') ? 'log:critical' : 'log:error';
			// 12-05 第六顆裁定 3：「可能重複付款」與「重複付款」分開標。
			if (str_contains($message, '可能重複付款')) {
				$tag .= '-possible-duplicate';
			} elseif (str_contains($message, '重複付款')) {
				$tag .= '-duplicate';
			}
			\v079_event($tag . (isset($context['reason']) ? '|' . $context['reason'] : ''));
		}

		public static function warning(string $channel, string $message, array $context = []): void
		{
			unset($channel, $context);
			self::line('warning', $message);
			\v079_event('log:warning');
		}

		public static function info(string $channel, string $message, array $context = []): void
		{
			unset($channel, $context);
			self::line('info', $message);
			\v079_event('log:info');
		}
	}
}

namespace YangSheep\Ecommerce\Email {
	/** 12-05 第六顆：核心信件範本替身（情境 template＝missing 模擬「訂單結束後收到款項」範本不存在）；查一次記一個 template-check。 */
	final class YSEmailManager
	{
		private static ?self $instance = null;

		public static function get_instance(): self
		{
			return self::$instance ??= new self();
		}

		public function get_template(string $key): ?object
		{
			\v079_event('template-check|' . $key);
			return 'missing' === ($GLOBALS['v079_state']['template'] ?? '') ? null : (object) ['email_key' => $key];
		}
	}
}

namespace YangSheep\YSCartEcpay\Support {
	final class FakeDetailWrite
	{
		public function __construct(private bool $persisted, private bool $updated = false) {}

		public function is_persisted(): bool { return $this->persisted; }
		public function get_outcome(): string { return ! $this->persisted ? 'db_error' : ($this->updated ? 'updated' : 'no_op'); }
		public function to_log_context(): array { return []; }
	}

	final class Settings
	{
		/** @return array{merchant_id:string,hash_key:string,hash_iv:string,test_mode:bool} */
		public static function payment_credentials(): array
		{
			return ['merchant_id' => 'LOCAL-MERCHANT', 'hash_key' => 'local-hash-key', 'hash_iv' => 'local-hash-iv', 'test_mode' => true];
		}
	}

	final class ProviderMaintenanceLock
	{
		public static function reader_lease(): object
		{
			return (object) ['token' => 'local-reader'];
		}

		public static function reader_fence(string $token): bool
		{
			return 'local-reader' === $token;
		}
	}

	/** expected_status 與目前訂單狀態不同＝CAS 失敗（沒寫入）。 */
	final class OrderPaymentDetail
	{
		public static function read(int $order_id): ?array
		{
			return 7 === $order_id ? $GLOBALS['v079_state']['detail'] : null;
		}

		public static function mutate(
			int $order_id,
			callable $mutator,
			?int $max_attempts = null,
			bool $ambient_dispatch_guard = true,
			array $columns = [],
			?string $expected_status = null,
			array $compare_columns = [],
			array $expected_column_values = []
		): FakeDetailWrite {
			unset($order_id, $max_attempts, $ambient_dispatch_guard, $columns, $compare_columns, $expected_column_values);
			$s = &$GLOBALS['v079_state'];
			if (true === $s['marker_fail']) {
				\v079_event('marker-write-failed');
				return new FakeDetailWrite(false);
			}
			if (null !== $expected_status && $expected_status !== $s['status']) {
				\v079_event('marker-cas-mismatch:' . $expected_status);
				return new FakeDetailWrite(false);
			}
			if (null !== $s['detail_at_mutate']) {
				// 寫入當下鎖內重讀到的付款明細（例如並行的重送已經先記錄了同一筆）。
				$s['detail'] = array_merge($s['detail'], $s['detail_at_mutate']);
			}
			$attempt = 1;
			if (null !== $s['detail_on_conflict']) {
				// 12-05 第六顆：核心 CAS 版本衝突一次（YSPaymentDetailStore 最多跑 5 次 mutator）。第一次跑的結果丟掉，並行的寫入者
				// 先寫好，再用最新的付款明細跑第二次。
				$discarded = null;
				$mutator($s['detail'], $attempt, $discarded);
				$s['detail']             = array_merge($s['detail'], $s['detail_on_conflict']);
				$s['detail_on_conflict'] = null;
				\v079_event('cas-conflict');
				$attempt = 2;
			}
			$decision = null;
			$before   = $s['detail'];
			$next     = $mutator($s['detail'], $attempt, $decision);
			if (! is_array($next)) {
				\v079_event('marker-aborted');
				return new FakeDetailWrite(false);
			}
			if (true === ($s['fail_after_mutator'] ?? false)) {
				\v079_event('marker-write-failed');
				return new FakeDetailWrite(false);
			}
			$s['detail'] = $next;
			$flags       = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
			$changed     = false;
			if (($next['ecpay_late_paid'] ?? null) !== ($before['ecpay_late_paid'] ?? null)) {
				\v079_event('late-record:' . ($expected_status ?? 'none') . '|' . json_encode($next['ecpay_late_paid'] ?? null, $flags));
				$changed = true;
			}
			if (($next['notes'] ?? null) !== ($before['notes'] ?? null)) {
				\v079_event('notes-write|' . json_encode($next['notes'] ?? null, $flags));
				$changed = true;
			}
			if (! $changed || ($next['ecpay_paid_after_close'] ?? null) !== ($before['ecpay_paid_after_close'] ?? null)) {
				\v079_event('marker-write:' . ($expected_status ?? 'none') . '|' . json_encode($next['ecpay_paid_after_close'] ?? null, $flags));
			}
			return new FakeDetailWrite(true, $next !== $before);
		}
	}
}

namespace {
	use YangSheep\YSCartEcpay\Api\EcpayPaymentController;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;

	$root      = dirname(__DIR__, 2);
	$late_file = $root . '/src/Payment/EcpayLatePaidNotify.php';
	require_once $root . '/src/Support/CheckMacValue.php';
	// 整合（27db9384）：金額解析改走 EcpayAmount。
	require_once $root . '/src/Support/EcpayAmount.php';
	require_once $root . '/src/Ecpg/EcpgOrderContext.php';
	require_once $root . '/src/Ecpg/EcpgSettlement.php';
	if (is_file($late_file)) {
		require_once $late_file;
	}
	// 12-05 第六顆裁定 5：後台中央提示（新檔；舊碼沒有時只有相關格會紅）。
	if (is_file($root . '/src/Admin/EcpayPaidAfterCloseMailNotice.php')) {
		require_once $root . '/src/Admin/EcpayPaidAfterCloseMailNotice.php';
	}
	require_once $root . '/src/Api/EcpayPaymentController.php';

	if ('--child' === ($argv[1] ?? '')) {
		$scenario  = (string) ($argv[2] ?? '');
		$overrides = v079_scenarios()[$scenario] ?? null;
		$GLOBALS['v079_marker'] = (string) ($argv[3] ?? '');
		if (! is_array($overrides)) {
			v079_event('unknown-scenario');
			exit(3);
		}
		$base_detail = [
			'mer_trade_no'         => 'YS7TLOCAL',
			'ecpay_charged_amount' => 100,
			'payment_provider'     => 'ecpay',
			'payment_method'       => 'ys_ec_ecpay_credit',
			'ecpay_merchant_id'    => 'LOCAL-MERCHANT',
			'ecpay_environment'    => 'stage',
		];
		$defaults = [
			'status'            => 'pending',
			'gateway'           => 'ys_ec_ecpay_credit',
			'gateway_trade_no'  => '',
			'dispatch'          => 'terminal_failed',
			'archived'          => false,
			'late'              => 'not_late',
			'query'             => [
				'success'      => true,
				'mac_verified' => true,
				'message'      => '',
				'data'         => ['MerchantID' => 'LOCAL-MERCHANT', 'MerchantTradeNo' => 'YS7TLOCAL', 'TradeStatus' => '1', 'TradeAmt' => '100', 'TradeNo' => 'LOCAL-TRADE-1'],
			],
			'core'              => '',
			'race'              => null,
			'status_after_core' => null,
			'status_after_query' => null,
			'detail_at_mutate'  => null,
			'detail_on_conflict' => null,
			'marker_fail'       => false,
			'core_notify'       => '',
			'template'          => 'present',
			'option_throws'     => false,
		];
		$state           = array_merge($defaults, array_diff_key($overrides, ['detail' => true, 'params' => true]));
		$state['detail'] = array_merge($base_detail, $overrides['detail'] ?? []);
		$GLOBALS['v079_state'] = $state;

		$params = array_merge([
			'MerchantID'      => 'LOCAL-MERCHANT',
			'MerchantTradeNo' => 'YS7TLOCAL',
			'TradeAmt'        => '100',
			'RtnCode'         => '1',
			'RtnMsg'          => 'Succeeded',
			'TradeNo'         => 'LOCAL-TRADE-1',
			'PaymentType'     => 'Credit_CreditCard',
			'SimulatePaid'    => '0',
			'gwsr'            => 'GWSR-1',
		], $overrides['params'] ?? []);
		$params['CheckMacValue'] = CheckMacValue::generate($params, 'local-hash-key', 'local-hash-iv', 'sha256');

		(new EcpayPaymentController())->notify(new WP_REST_Request($params));
		v079_event('returned-without-response');
		exit(97);
	}

	$pass   = 0;
	$fail   = 0;
	$assert = static function (bool $ok, string $label) use (&$pass, &$fail): void {
		if ($ok) {
			++$pass;
			echo "  PASS  {$label}\n";
			return;
		}
		++$fail;
		echo "  FAIL  {$label}\n";
	};

	$run = static function (string $scenario): array {
		$marker = tempnam(sys_get_temp_dir(), 'ys-v079-');
		if (false === $marker) {
			throw new RuntimeException('Unable to allocate event marker.');
		}
		file_put_contents($marker, '');
		$process = proc_open([PHP_BINARY, __FILE__, '--child', $scenario, $marker], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		if (! is_resource($process)) {
			@unlink($marker);
			throw new RuntimeException('Unable to start callback child process.');
		}
		$stdout = (string) stream_get_contents($pipes[1]);
		$stderr = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exit   = proc_close($process);
		$events = array_values(array_filter(explode("\n", (string) file_get_contents($marker)), static fn(string $line): bool => '' !== $line));
		@unlink($marker);
		$messages = is_file($marker . '.log')
			? array_values(array_filter(explode("\n", (string) file_get_contents($marker . '.log')), static fn(string $line): bool => '' !== $line))
			: [];
		@unlink($marker . '.log');
		$names    = [];
		$payloads = [];
		foreach ($events as $event) {
			$parts   = explode('|', $event, 2);
			$names[] = $parts[0];
			if (isset($parts[1])) {
				$payloads[$parts[0]][] = $parts[1];
			}
		}
		return compact('stdout', 'stderr', 'exit', 'names', 'payloads', 'messages');
	};

	/** 每格：回覆內容逐字相同、事件名稱的完整順序相同、沒有 stderr、子程序由 respond_text 結束（exit 0），另加內容檢查。 */
	$cell = static function (string $label, string $scenario, string $body, array $names, ?callable $extra = null) use ($run, $assert): void {
		$start = time();
		$r = $run($scenario);
		$record_event = current(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'late-record:')));
		$record_ok = true;
		if (false !== $record_event) {
			$ledger = json_decode($r['payloads'][$record_event][0] ?? '', true);
			$entry = $ledger[0] ?? [];
			$detected_at = $entry['detected_at'] ?? null;
			$record_ok = 'YS7TLOCAL' === ($entry['mer_trade_no'] ?? null)
				&& is_int($detected_at) && $start <= $detected_at && $detected_at <= time();
			if ('record-no-listener' !== $scenario) {
				$notes_at = array_search('notes-write', $names, true);
				array_splice($names, $notes_at + 1, 0, ['late-success']);
				$record_ok = $record_ok
					&& [[7], $ledger] === json_decode($r['payloads']['late-success'][0] ?? '', true);
			}
			if (is_array($entry) && is_array($ledger)) {
				unset($ledger[0]['mer_trade_no'], $ledger[0]['detected_at']);
				$r['payloads'][$record_event][0] = json_encode($ledger);
			}
		}
		$ok = $record_ok && $body === $r['stdout'] && $names === $r['names'] && '' === $r['stderr'] && 0 === $r['exit']
			&& (null === $extra || true === $extra($r['payloads']));
		$assert($ok, $label . ($ok ? '' : ' -- ' . json_encode([$r['stdout'], $r['names'], substr($r['stderr'], 0, 300), $r['exit']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
	};
	$json = static fn(string $raw): mixed => json_decode($raw, true);

	$ok_body       = '1|OK';
	$persist_fail  = '0|Persist Failed';
	$pending_body  = '0|Verification Pending';
	$unbound_head  = ['late-probe', 'claim:success', 'claim:failure'];
	$late_mark     = 'mark_paid:webhook_ecpay_notify_late';
	$marker_entry  = static fn(string $attempt): array => [['trade_no' => 'LOCAL-TRADE-1', 'amount' => 100, 'source' => 'ecpay_notify', 'attempt' => $attempt]];
	$late_entry    = static fn(string $attempt, string $kind): array => [['trade_no' => 'LOCAL-TRADE-1', 'amount' => 100, 'source' => 'ecpay_notify', 'attempt' => $attempt, 'kind' => $kind]];
	// 核心沒有 notify_unmatched_payment()（這裡的替身就沒有）：對不上的已付款由外掛在訂單加一則備註；付款資料與回應照舊。
	$unmatched_ok  = static function (array $p, string $reason) use ($json): bool {
		$notes = $json($p['notes-write'][0] ?? '');
		return [$reason] === ($p['log:critical'] ?? null) && is_array($notes) && 1 === count($notes)
			&& str_contains((string) ($notes[0]['note'] ?? ''), '但金額或編號和這張訂單對不上，沒有入帳');
	};
	/** 記錄與訂單備註在同一次寫入：備註是 warning、帶 MerchantTradeNo／TradeNo／金額、寫明不會自動退款與該種情況的關鍵句。 */
	$note_ok       = static function (array $p, string $phrase) use ($json): bool {
		$notes = $json($p['notes-write'][0] ?? '');
		$last  = is_array($notes) ? end($notes) : null;
		return is_array($notes) && 1 === count($notes) && is_array($last)
			&& 'warning' === ($last['type'] ?? null) && '2026-12-04 08:00:00' === ($last['time'] ?? null)
			&& str_contains((string) ($last['note'] ?? ''), 'YS7TLOCAL') && str_contains((string) ($last['note'] ?? ''), 'LOCAL-TRADE-1')
			&& str_contains((string) ($last['note'] ?? ''), '100') && str_contains((string) ($last['note'] ?? ''), '不會自動退款')
			&& str_contains((string) ($last['note'] ?? ''), $phrase);
	};
	/**
	 * 12-05 裁定 R5-3：已結束訂單的外掛備註與記號同一次寫入。剛好一則 warning 備註，帶 MerchantTradeNo／TradeNo／金額、
	 * 寫明不會自動退款；確定重複付款時寫「重複付款，請到綠界後台人工退款」與付清訂單的那一筆交易編號，否則寫「請到綠界後台核對並人工處理」。
	 */
	$closed_note_ok = static function (array $p, bool $certain, string $paid_by = '') use ($json): bool {
		$notes = $json($p['notes-write'][0] ?? '');
		$last  = is_array($notes) ? end($notes) : null;
		$note  = is_array($last) ? (string) ($last['note'] ?? '') : '';
		return is_array($notes) && 1 === count($notes) && 'warning' === ($last['type'] ?? null)
			&& str_contains($note, 'YS7TLOCAL') && str_contains($note, 'LOCAL-TRADE-1') && str_contains($note, '100')
			&& str_contains($note, '不會自動退款')
			&& $certain === str_contains($note, '重複付款，請到綠界後台人工退款')
			&& (! $certain || ('' !== $paid_by && str_contains($note, $paid_by)))
			&& $certain !== str_contains($note, '請到綠界後台核對並人工處理');
	};
	/**
	 * 12-05 第六顆裁定 5：記號落盤就 ACK，核心沒有認領通知＝店家信沒寄出。
	 * 具名的期望變更（使用者 12-10，拿掉後台全頁提示）：原本 CRITICAL 之後多 template-check、log:error、alert-write（後台中央提示）。
	 * 改成：說明接在同一則外掛備註後面；查範本在寫外掛備註之前（$mailed() 把 template-check 插在第一個 core-note 前面），
	 * CRITICAL 之後只剩 log:error（帶原因），不寫 option（沒有 alert-write）。
	 */
	$mail_tail = ['log:error'];
	$mailed    = static function (array $names): array {
		$at = array_search('core-note', $names, true);
		if (false !== $at) {
			array_splice($names, $at, 0, ['template-check']);
		}
		return $names;
	};
	/** 店家信沒寄出時接在外掛備註最後面的說明（手寫）。 */
	$mail_note = [
		'template_missing' => '店家通知信沒有寄出：找不到「訂單結束後收到款項」信件範本，請到信件設定補上。',
		'not_notified'     => '店家通知信沒有寄出，請確認 YS CART 版本與信件設定。',
	];
	$mail_ok   = static function (array $p, string $reason) use ($json, $mail_note): bool {
		$notes = $json($p['notes-write'][0] ?? '');
		$texts = is_array($notes) ? array_map(static fn($n): string => is_array($n) ? (string) ($n['note'] ?? '') : '', $notes) : [];
		$last  = (string) (end($texts) ?: '');
		return ['admin_payment_received_after_close'] === ($p['template-check'] ?? null)
			&& [$reason] === ($p['log:error'] ?? null)
			&& ! isset($p['alert-write'])
			&& str_ends_with($last, $mail_note[$reason])
			&& 1 === substr_count(implode("\n", $texts), '店家通知信沒有寄出');
	};
	/** 12-05 第六顆裁定 4：核心已寫備註（替身的核心備註以「訂單狀態是「」開頭）＝外掛只加一則補充說明，不再寫完整的一則。 */
	$supplement_ok = static function (array $p, bool $certain, string $paid_by = '') use ($json): bool {
		$notes = $json($p['notes-write'][0] ?? '');
		$last  = is_array($notes) ? end($notes) : null;
		$note  = is_array($last) ? (string) ($last['note'] ?? '') : '';
		return is_array($notes) && 2 === count($notes) && str_starts_with((string) ($notes[0]['note'] ?? ''), '訂單狀態是「')
			&& 'warning' === ($last['type'] ?? null)
			&& str_starts_with($note, '補充說明（同一筆付款，不是另一筆）')
			&& str_contains($note, 'YS7TLOCAL') && str_contains($note, 'LOCAL-TRADE-1') && str_contains($note, '100')
			&& ! str_contains($note, '訂單已結束後，綠界回報一筆付款成功')
			&& $certain === str_contains($note, '重複付款，請到綠界後台人工退款')
			&& (! $certain || ('' !== $paid_by && str_contains($note, $paid_by)));
	};
	$paid_evidence = static function (array $p, string $gateway) use ($json): bool {
		$cas = $json($p['paid-cas'][0] ?? '');
		return is_array($cas)
			&& ['gateway_trade_no' => 'LOCAL-TRADE-1', 'gateway_id' => $gateway] === $cas['columns']
			&& ['gateway_id' => $gateway] === $cas['expected']
			&& 'GWSR-1' === ($cas['detail']['gwsr'] ?? null)
			&& 'Credit_CreditCard' === ($cas['detail']['ecpay_payment_type'] ?? null)
			&& 'LOCAL-TRADE-1' === ($cas['dto']['trade_no'] ?? null)
			&& 'LOCAL-TRADE-1' === ($cas['dto']['gateway_trade_no'] ?? null)
			&& ! array_key_exists('ecpay_paid_after_close', $cas['detail']);
	};

	echo "## J-04 late paid notify (AIO)\n";
	$assert(
		is_file($late_file) && class_exists(\YangSheep\YSCartEcpay\Payment\EcpayLatePaidNotify::class, false),
		'A-CLASS 晚到成功付款的處理類別存在（src/Payment/EcpayLatePaidNotify.php）'
	);

	// 具名的期望變更（12-05 裁定 R5-3）：原本 marker-write 之前沒有 core-note、notes-write。核心的備註照舊（核心 mark_paid
	// 拒絕時自己寫），外掛在留記號的同一次寫入另加一則備註；訂單列沒有值＝不確定，不寫重複付款字樣。
	// 具名的期望變更（12-05 第六顆裁定 5）：原本 CRITICAL 之後直接 http:200。核心沒有為這一筆認領通知（店家信沒寄），
	// 多 template-check、log:error|not_notified、alert-write，照樣 ACK。下面 A-ARCHIVED-CREDIT、A-FAILURE-UNBOUND、A-REFUNDED-DUPLICATE、
	// A-CLOSED-OTHER-TRADE、A-R3-REFUNDED-OTHER 同。
	$cell('A-LATE-TIMEOUT 訂單已逾時、派送已結算成失敗：查單、交核心 mark_paid（失敗方向 guard）、核心以狀態拒絕後留記號＋外掛備註、CRITICAL、備註接店家信沒寄出的說明、ACK', 'late-timeout', $ok_body,
		$mailed(array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:timeout', 'core-note', 'notes-write', 'marker-write:timeout', 'log:critical'], $mail_tail, ['http:200'])),
		static fn(array $p): bool => $marker_entry('attempt_unbound') === $json($p['marker-write:timeout'][0] ?? '') && $closed_note_ok($p, false) && $mail_ok($p, 'not_notified'));
	$cell('A-LATE-TIMEOUT-REPLAY 同一筆已留記號：不查單、不呼叫核心，直接 ACK', 'late-timeout-replay', $ok_body,
		array_merge($unbound_head, ['http:200']));
	$cell('A-UNBOUND-PENDING 訂單還在待付款：查單、交核心 mark_paid，推成已付款（流程繼續），證據欄位與一般成功通知相同，ACK', 'unbound-pending', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'paid-cas', 'log:warning', 'http:200']),
		static fn(array $p): bool => $paid_evidence($p, 'ys_ec_ecpay_credit'));
	$cell('A-UNBOUND-OFFLINE 訂單在 offline_payment（核心 mark_paid 允許的來源）：同上推成已付款', 'unbound-offline', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'paid-cas', 'log:warning', 'http:200']),
		static fn(array $p): bool => $paid_evidence($p, 'ys_ec_ecpay_credit'));
	$cell('A-UNBOUND-PAID-REPLAY 已由這一筆推成已付款（訂單列記的就是這個 TradeNo）：重送不查單、ACK', 'unbound-paid-replay', $ok_body,
		array_merge($unbound_head, ['http:200']));
	// 具名的期望變更（12-04 裁定 J-04(2)）：原本「CRITICAL、500、零寫入」。查單核實後留記錄＋訂單備註才 ACK。
	$cell('A-UNBOUND-PAID-OTHER 訂單已由另一筆付款付清（重複付款）：查單、記錄 duplicate＋訂單備註（狀態 CAS）、CRITICAL 寫明重複付款、ACK', 'unbound-paid-other', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', 'core-note', 'late-record:processing', 'notes-write', 'log:critical-duplicate', 'http:200']),
		static fn(array $p): bool => $late_entry('attempt_unbound', 'duplicate') === $json($p['late-record:processing'][0] ?? '')
			&& $note_ok($p, '重複付款') && ['order_paid_by_another_payment'] === ($p['log:critical-duplicate'] ?? null));
	// 具名的期望變更（12-05 裁定 R5-3）：原本 marker-write 之前沒有 core-note、notes-write。核心的已結束訂單收款通知照舊，
	// 外掛另加一則備註（不確定，不寫重複付款字樣）。
	$cell('A-ARCHIVED-CREDIT 已歸檔的信用卡付款嘗試、訂單已逾時：查單、交核心 notify_paid_after_close、留記號＋外掛備註、CRITICAL、ACK', 'archived-timeout', $ok_body,
		$mailed(array_merge(['late-probe', 'query:YS7TLOCAL', 'policy-notify', 'core-note', 'notes-write', 'marker-write:timeout', 'log:critical'], $mail_tail, ['http:200'])),
		static fn(array $p): bool => [7, 'payment', 'LOCAL-TRADE-1', ['trade_no' => 'LOCAL-TRADE-1', 'mer_trade_no' => 'YS7TLOCAL', 'paid_amount' => '100', 'paid_amount_raw' => '100']] === $json($p['policy-notify'][0] ?? '')
			&& $marker_entry('archived_attempt') === $json($p['marker-write:timeout'][0] ?? '') && $closed_note_ok($p, false) && $mail_ok($p, 'not_notified'));
	$cell('A-ARCHIVED-REPLAY 已歸檔、同一筆已留記號：不查單、不通知，ACK', 'archived-replay', $ok_body,
		['late-probe', 'http:200']);
	// 具名的期望變更（12-04 裁定 J-04(2)）：下面兩格原本「核心沒有安全入口，CRITICAL、500、零寫入」。
	$cell('A-ARCHIVED-PENDING 已歸檔、訂單還開著（新的付款嘗試）：查單、記錄 open_order＋訂單備註（狀態 CAS）、CRITICAL、ACK', 'archived-pending', $ok_body,
		['late-probe', 'query:YS7TLOCAL', 'core-note', 'late-record:pending', 'notes-write', 'log:critical', 'http:200'],
		static fn(array $p): bool => $late_entry('archived_attempt', 'open_order') === $json($p['late-record:pending'][0] ?? '')
			&& $note_ok($p, '等待另一次付款') && ['order_open_with_another_attempt'] === ($p['log:critical'] ?? null));
	$cell('A-ARCHIVED-PAID 已歸檔、訂單已由另一次付款付清（重複付款）：查單、記錄 duplicate＋訂單備註、CRITICAL 寫明重複付款、ACK', 'archived-paid', $ok_body,
		['late-probe', 'query:YS7TLOCAL', 'core-note', 'late-record:processing', 'notes-write', 'log:critical-duplicate', 'http:200'],
		static fn(array $p): bool => $late_entry('archived_attempt', 'duplicate') === $json($p['late-record:processing'][0] ?? '')
			&& $note_ok($p, '重複付款') && ['order_paid_by_another_attempt'] === ($p['log:critical-duplicate'] ?? null));
	$cell('A-ARCHIVED-PAID-SAME 已歸檔、訂單已付款而訂單列記的就是這一筆：重送，不查單、不寫，ACK', 'archived-paid-same', $ok_body,
		['late-probe', 'http:200']);
	$cell('A-ARCHIVED-PAID-QUERY-UNPAID 已歸檔、訂單已由他筆付清、查單還沒付款：不寫，0|Verification Pending', 'archived-paid-query-unpaid', $pending_body,
		['late-probe', 'query:YS7TLOCAL', 'log:warning', 'http:500']);
	$cell('A-ARCHIVED-QUERY-UNPAID 已歸檔、查單還沒付款：不通知、不寫入，0|Verification Pending', 'archived-query-unpaid', $pending_body,
		['late-probe', 'query:YS7TLOCAL', 'log:warning', 'http:500']);
	$cell('A-QUERY-UNPAID 查單還沒付款：不呼叫核心，0|Verification Pending', 'query-unpaid', $pending_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', 'log:warning', 'http:500']));
	$cell('A-QUERY-UNKNOWN 查單結果不明：不呼叫核心，0|Verification Pending', 'query-unknown', $pending_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', 'log:warning', 'http:500']));
	$cell('A-QUERY-AMOUNT 查單金額與通知不同：CRITICAL、訂單備註、500、不呼叫核心', 'query-amount', $persist_fail,
		array_merge($unbound_head, ['query:YS7TLOCAL', 'log:critical', 'core-note', 'notes-write', 'http:500']),
		static fn(array $p): bool => $unmatched_ok($p, 'provider_query_mismatch'));
	$cell('A-QUERY-TRADE 查單 TradeNo 與通知不同：CRITICAL、訂單備註、500、不呼叫核心', 'query-trade', $persist_fail,
		array_merge($unbound_head, ['query:YS7TLOCAL', 'log:critical', 'core-note', 'notes-write', 'http:500']),
		static fn(array $p): bool => $unmatched_ok($p, 'provider_query_mismatch'));
	$cell('A-NO-TRADENO 沒帶 TradeNo：不查單、不呼叫核心，CRITICAL、訂單備註、500', 'no-tradeno', $persist_fail,
		array_merge($unbound_head, ['log:critical', 'core-note', 'notes-write', 'http:500']),
		static fn(array $p): bool => $unmatched_ok($p, 'trade_no_missing'));
	$cell('A-CORE-RETRYABLE 核心回可重試錯誤：CRITICAL（寫入失敗那一筆，不是 unapplied）、500', 'core-retryable', $persist_fail,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'log:critical', 'http:500']),
		static fn(array $p): bool => ! isset($p['log:critical']));
	$cell('A-CORE-STALE 核心判 stale：CRITICAL、500', 'core-stale', $persist_fail,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'log:critical', 'http:500']),
		static fn(array $p): bool => ['attempt_stale'] === ($p['log:critical'] ?? null));
	$cell('A-RACE-SAME CAS 前同一筆已由另一條路付清（重讀訂單列是這個 TradeNo）：ACK', 'race-same', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:processing', 'http:200']));
	// 具名的期望變更（12-04 裁定 J-04(2)）：原本「CRITICAL、500」。
	$cell('A-RACE-OTHER CAS 前訂單由另一筆付清（重複付款）：重讀後記錄 duplicate＋訂單備註（釘重讀到的狀態）、CRITICAL、ACK', 'race-other', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:processing', 'core-note', 'late-record:processing', 'notes-write', 'log:critical-duplicate', 'http:200']),
		static fn(array $p): bool => $late_entry('attempt_unbound', 'duplicate') === $json($p['late-record:processing'][0] ?? '')
			&& $note_ok($p, '重複付款') && ['order_paid_by_another_payment'] === ($p['log:critical-duplicate'] ?? null));
	$cell('A-MARKER-FAIL 已結束訂單的記號沒落盤：CRITICAL、500', 'marker-fail', $persist_fail,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:timeout', 'marker-write-failed', 'log:critical', 'http:500']));
	$cell('A-MARKER-CAS 記號用核心回報的狀態釘 CAS，訂單狀態已變：沒寫入、CRITICAL、500', 'marker-cas', $persist_fail,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:timeout', 'marker-cas-mismatch:timeout', 'log:critical', 'http:500']));
	// 具名的期望變更（12-04 裁定 J-04(2)）：原本「不查單，CRITICAL、500」。已結束訂單走核心已結束訂單收款通知
	//（同已歸檔），開著的訂單走記錄＋訂單備註。
	// 具名的期望變更（12-05 裁定 R5-3，依據同 A-ARCHIVED-CREDIT）：原本 marker-write 之前沒有 core-note、notes-write。
	$cell('A-FAILURE-UNBOUND 失敗方向也綁不上、訂單已逾時：查單、交核心 notify_paid_after_close、留記號＋外掛備註、CRITICAL、ACK', 'failure-unbound', $ok_body,
		$mailed(array_merge($unbound_head, ['query:YS7TLOCAL', 'policy-notify', 'core-note', 'notes-write', 'marker-write:timeout', 'log:critical'], $mail_tail, ['http:200'])),
		static fn(array $p): bool => $marker_entry('attempt_unbound') === $json($p['marker-write:timeout'][0] ?? '') && $closed_note_ok($p, false) && $mail_ok($p, 'not_notified'));
	$cell('A-FAILURE-UNBOUND-PENDING 失敗方向也綁不上、訂單待付款：查單、記錄 unattributed＋訂單備註、CRITICAL、ACK，不呼叫核心 mark_paid', 'failure-unbound-pending', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', 'core-note', 'late-record:pending', 'notes-write', 'log:critical', 'http:200']),
		static fn(array $p): bool => $late_entry('attempt_unbound', 'unattributed') === $json($p['late-record:pending'][0] ?? '')
			&& $note_ok($p, '對不上') && ['attempt_unbound'] === ($p['log:critical'] ?? null));
	// 具名的期望變更（12-05 裁定 R5-3）：下面兩格原本 marker-write 之前沒有 core-note、notes-write、也不檢查備註。
	// A-REFUNDED-DUPLICATE 訂單列沒有值＝判不出退掉的是哪一筆（可能就是這一筆），備註不寫重複付款字樣（CRITICAL 照舊寫重複付款）；
	// A-CLOSED-OTHER-TRADE 訂單列記著另一筆（只由已付款的 CAS 寫）＝確定重複付款，備註寫「重複付款，請到綠界後台人工退款」與 FIRST-TRADE。
	// 具名的期望變更（12-05 第六顆裁定 2／3）：A-REFUNDED-DUPLICATE 原本 log:critical-duplicate。已退款但訂單列沒有記另一筆
	// 成功付款＝不確定，CRITICAL 不再寫重複付款。A-CLOSED-OTHER-TRADE 原本是確定重複付款（備註寫重複付款與 FIRST-TRADE、log:critical-duplicate）：
	// 裁定 2 的確定判準只列已付款／處理中／已完成或已退款，已取消不算，改成不確定（備註只寫事實、CRITICAL 不寫重複付款）；列給終審。
	$cell('A-REFUNDED-DUPLICATE 已退款訂單、訂單列沒有值：留記號＋外掛備註（不確定），CRITICAL 不寫重複付款，備註接店家信沒寄出的說明，ACK', 'refunded-duplicate', $ok_body,
		$mailed(array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:refunded', 'core-note', 'notes-write', 'marker-write:refunded', 'log:critical'], $mail_tail, ['http:200'])),
		static fn(array $p): bool => $closed_note_ok($p, false) && $mail_ok($p, 'not_notified'));
	$cell('A-CLOSED-OTHER-TRADE 已取消訂單、訂單列記著另一個 TradeNo：留記號＋外掛備註（已取消不算確定重複），CRITICAL 不寫重複付款，備註接店家信沒寄出的說明，ACK', 'closed-other-trade', $ok_body,
		$mailed(array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:cancelled', 'core-note', 'notes-write', 'marker-write:cancelled', 'log:critical'], $mail_tail, ['http:200'])),
		static fn(array $p): bool => $closed_note_ok($p, false) && $mail_ok($p, 'not_notified'));
	$cell('A-R3-REFUNDED-OTHER 已退款訂單、訂單列記著另一個 TradeNo：外掛備註寫確定重複付款與 FIRST-TRADE，CRITICAL 寫明重複付款，備註接店家信沒寄出的說明，ACK', 'r3-refunded-other', $ok_body,
		$mailed(array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:refunded', 'core-note', 'notes-write', 'marker-write:refunded', 'log:critical-duplicate'], $mail_tail, ['http:200'])),
		static fn(array $p): bool => $closed_note_ok($p, true, 'FIRST-TRADE') && $mail_ok($p, 'not_notified'));
	$cell('A-R3-CONCURRENT 寫入當下重讀到並行的重送已留同一筆記號：不重複記號、不加外掛備註，ACK', 'r3-closed-concurrent', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:timeout', 'marker-write:timeout', 'log:critical', 'http:200']),
		static fn(array $p): bool => $marker_entry('attempt_unbound') === $json($p['marker-write:timeout'][0] ?? '') && ! isset($p['notes-write']));
	$cell('A-R3-UNREADABLE 記號欄位讀不懂：不覆寫、不加外掛備註，CRITICAL、500', 'r3-closed-unreadable', $persist_fail,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:timeout', 'marker-aborted', 'log:critical', 'http:500']));
	// 具名的期望變更（12-04 裁定 J-04(2)）：原本「不查單、不呼叫核心，CRITICAL、500」。
	$cell('A-UNSUPPORTED-STATE 訂單狀態既不是待付款也不是已結束（remit_reported）：查單、記錄 unattributed＋訂單備註、CRITICAL、ACK，不呼叫核心', 'unsupported-state', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', 'core-note', 'late-record:remit_reported', 'notes-write', 'log:critical', 'http:200']),
		static fn(array $p): bool => $late_entry('attempt_unbound', 'unattributed') === $json($p['late-record:remit_reported'][0] ?? '')
			&& $note_ok($p, '對不上') && ['order_state_unsupported'] === ($p['log:critical'] ?? null));
	$cell('A-CORE-REFUSED-OPEN 核心以其他原因拒絕（訂單仍待付款）：記錄 unattributed＋訂單備註（釘核心回報的狀態）、CRITICAL、ACK', 'core-refused-open', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:pending', 'core-note', 'late-record:pending', 'notes-write', 'log:critical', 'http:200']),
		static fn(array $p): bool => $late_entry('attempt_unbound', 'unattributed') === $json($p['late-record:pending'][0] ?? '')
			&& $note_ok($p, '對不上') && ['core_refused'] === ($p['log:critical'] ?? null));
	$cell('A-DUP-QUERY-AMOUNT 訂單已由他筆付清、查單金額不同：付款資料不動，CRITICAL、訂單備註、500', 'dup-query-amount', $persist_fail,
		array_merge($unbound_head, ['query:YS7TLOCAL', 'log:critical', 'core-note', 'notes-write', 'http:500']),
		static fn(array $p): bool => $unmatched_ok($p, 'provider_query_mismatch'));
	// 下面四格原本不發 late-success：紀錄已落盤、但沒有拿到這一次新增成功（重送早退、寫入當下並行的同一筆已記好、CAS 輸掉後重讀已記好）
	// 時不通知核心，店家核對信永遠不會補寄。改成這一筆在晚到付款記錄裡就通知（核心以通知認領去重），所以多一個 late-success。
	$cell('A-RECORD-REPLAY 已歸檔、同一筆已記錄：不查單、不寫，再通知核心一次，ACK', 'record-replay', $ok_body,
		['late-probe', 'late-success', 'http:200']);
	$cell('A-RECORD-REPLAY-UNBOUND 綁不上、同一筆已記錄 duplicate：不查單、不寫，再通知核心一次，ACK', 'record-replay-unbound', $ok_body,
		array_merge($unbound_head, ['late-success', 'http:200']));
	$cell('A-RECORD-FAIL 記錄寫不進去：CRITICAL、500', 'record-fail', $persist_fail,
		['late-probe', 'query:YS7TLOCAL', 'marker-write-failed', 'log:critical', 'http:500']);
	$cell('A-RECORD-CAS 查單期間訂單狀態變了（記錄釘進來時的狀態）：沒寫入、CRITICAL、500', 'record-cas', $persist_fail,
		['late-probe', 'query:YS7TLOCAL', 'marker-cas-mismatch:pending', 'log:critical', 'http:500']);
	$cell('A-RECORD-NO-NOTE 核心沒有 with_note()：外掛照 notes 形狀自己附加備註，同一次寫入，ACK', 'record-no-note', $ok_body,
		['late-probe', 'query:YS7TLOCAL', 'late-record:pending', 'notes-write', 'log:critical', 'http:200'],
		static fn(array $p): bool => $late_entry('archived_attempt', 'open_order') === $json($p['late-record:pending'][0] ?? '')
			&& $note_ok($p, '等待另一次付款'));
	$cell('A-RECORD-UNREADABLE 記錄欄位讀不懂：不覆寫、不加備註，CRITICAL、500', 'record-unreadable', $persist_fail,
		['late-probe', 'query:YS7TLOCAL', 'marker-aborted', 'log:critical', 'http:500']);
	$cell('A-RECORD-UNREADABLE-MAP 記錄欄位是物件形狀（不是 list）：不覆寫、不加備註，CRITICAL、500', 'record-unreadable-map', $persist_fail,
		['late-probe', 'query:YS7TLOCAL', 'marker-aborted', 'log:critical', 'http:500']);
	$cell('A-RECORD-CONCURRENT 寫入當下重讀到並行的重送已記錄同一筆：不重複記錄、不重複備註，通知核心，ACK', 'record-concurrent', $ok_body,
		['late-probe', 'query:YS7TLOCAL', 'marker-write:pending', 'late-success', 'log:critical', 'http:200'],
		static fn(array $p): bool => 'null' === ($p['marker-write:pending'][0] ?? ''));
	$cell('A-RECORD-CONFLICT-REPLAY 這次 CAS 輸掉，重讀已記錄的同筆付款：不重複記錄，通知核心，ACK', 'record-conflict-replay', $ok_body,
		['late-probe', 'query:YS7TLOCAL', 'core-note', 'cas-conflict', 'marker-write:pending', 'late-success', 'log:critical', 'http:200']);
	$cell('A-RECORD-FAILED-CAS 產生新紀錄後寫入仍失敗，不發通知並要求重送', 'record-failed-cas', $persist_fail,
		['late-probe', 'query:YS7TLOCAL', 'core-note', 'marker-write-failed', 'log:critical', 'http:500']);
	$cell('A-RECORD-NO-LISTENER 核心沒有登記監聽器，仍留完整記錄並 ACK', 'record-no-listener', $ok_body,
		['late-probe', 'query:YS7TLOCAL', 'core-note', 'late-record:pending', 'notes-write', 'log:critical', 'http:200']);
	$cell('A-UNBOUND-INSTALLMENT 分期落回一次付清的晚到付款：分期證據照一般通知寫入，並記分期錯誤 log', 'unbound-installment', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'paid-cas', 'log:warning', 'log:error', 'http:200']),
		static fn(array $p): bool => '1' === ($json($p['paid-cas'][0] ?? '')['detail']['ecpay_installment_fallback'] ?? null)
			&& '0' === ($json($p['paid-cas'][0] ?? '')['detail']['ecpay_stage'] ?? null));
	$cell('A-ECPG-UNBOUND 站內付訂單（D-0820 P2-2）：照舊零寫入、ACK，不查單', 'ecpg-unbound', $ok_body,
		['late-probe', 'claim:success', 'log:warning', 'http:200']);

	echo "## 12-05 sixth-commit cells (A-R6)\n";
	// 裁定 4：核心已為這一筆寫過備註（現金道：收款事實＋核心備註＋通知認領）＝外掛只加補充說明，不提示。
	$cell('A-R6-NOTED 核心以訂單狀態拒絕並自己通知（事實＋備註＋認領）：外掛只加一則補充說明，CRITICAL 不寫重複付款，不接店家信沒寄出的說明，ACK', 'r6-noted', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:timeout', 'policy-notify', 'core-paid-after-close', 'core-note', 'notes-write', 'marker-write:timeout', 'log:critical', 'http:200']),
		static fn(array $p): bool => $supplement_ok($p, false) && ['claim'] === ($p['core-paid-after-close'] ?? null));
	$cell('A-R6-NOTED-ARCHIVED 已歸檔、外掛交核心通知後核心已寫備註並認領：外掛只加補充說明，不接店家信沒寄出的說明，ACK', 'r6-noted-archived', $ok_body,
		['late-probe', 'query:YS7TLOCAL', 'policy-notify', 'core-paid-after-close', 'core-note', 'notes-write', 'marker-write:timeout', 'log:critical', 'http:200'],
		static fn(array $p): bool => $supplement_ok($p, false));
	$cell('A-R6-NOTED-CERTAIN 已退款、訂單列記另一筆（確定重複）、核心已寫備註：補充說明帶確定重複的尾句與 FIRST-TRADE，CRITICAL 寫重複付款，ACK', 'r6-noted-certain', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:refunded', 'policy-notify', 'core-paid-after-close', 'core-note', 'notes-write', 'marker-write:refunded', 'log:critical-duplicate', 'http:200']),
		static fn(array $p): bool => $supplement_ok($p, true, 'FIRST-TRADE'));
	// 裁定 5：店家信沒寄出（範本不存在／核心丟例外／提示寫不進去）都照樣 ACK。
	$cell('A-R6-TEMPLATE-MISSING 範本不存在（核心寫了事實與備註、沒有認領）：補充說明接範本不存在的說明、log:error|template_missing，ACK', 'r6-template-missing', $ok_body,
		$mailed(array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:timeout', 'policy-notify', 'core-paid-after-close', 'core-note', 'notes-write', 'marker-write:timeout', 'log:critical'], $mail_tail, ['http:200'])),
		static fn(array $p): bool => $supplement_ok($p, false) && $mail_ok($p, 'template_missing') && ['note_only'] === ($p['core-paid-after-close'] ?? null));
	$cell('A-R6-THROW 核心通知丟例外：外掛完整備註接店家信沒寄出的說明、log:error|not_notified，ACK', 'r6-throw', $ok_body,
		$mailed(array_merge(['late-probe', 'query:YS7TLOCAL', 'policy-notify', 'core-note', 'notes-write', 'marker-write:timeout', 'log:critical'], $mail_tail, ['http:200'])),
		static fn(array $p): bool => $closed_note_ok($p, false) && $mail_ok($p, 'not_notified'));
	// 具名的期望變更（使用者 12-10）：原本「後台提示寫不進去（option 丟例外）：log:error 照記」，事件尾端 template-check、log:error。
	// 外掛不再寫 option，option 會丟例外也碰不到：說明照樣接在外掛備註後面，事件順序與其他店家信沒寄出的格相同。
	$cell('A-R6-ALERT-THROWS option 寫入會丟例外也不影響（外掛不再寫後台提示的 option）：外掛完整備註接說明、log:error|not_notified，ACK', 'r6-alert-throws', $ok_body,
		$mailed(array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:timeout', 'core-note', 'notes-write', 'marker-write:timeout', 'log:critical'], $mail_tail, ['http:200'])),
		static fn(array $p): bool => $closed_note_ok($p, false) && $mail_ok($p, 'not_notified'));
	// 具名的期望變更（12-05 非作者終審 K-02）：原本「核心當原付款重送、刻意不通知」，事件尾端只有 template-check、不提示。
	// 這格的核心沒有 original_payment_recorded()（同 2.67.11～3.0.1），不會刻意不通知：尾端改成 $mail_tail、提示 not_notified。
	$cell('A-R6-SAME-ROW 已退款、訂單列就是這一筆、核心沒有原付款重送的判斷（舊核心）：外掛完整備註（不確定）接店家信沒寄出的說明（not_notified），ACK', 'r6-same-row', $ok_body,
		$mailed(array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:refunded', 'core-note', 'notes-write', 'marker-write:refunded', 'log:critical'], $mail_tail, ['http:200'])),
		static fn(array $p): bool => $closed_note_ok($p, false) && $mail_ok($p, 'not_notified'));
	$cell('A-R6-SAME-ROW-TEMPLATE-MISSING 同上但範本不存在：備註接範本不存在的說明（template_missing），ACK', 'r6-same-row-template-missing', $ok_body,
		$mailed(array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:refunded', 'core-note', 'notes-write', 'marker-write:refunded', 'log:critical'], $mail_tail, ['http:200'])),
		static fn(array $p): bool => $mail_ok($p, 'template_missing'));
	// 裁定 2／3：已付款而訂單列沒有值＝判不出由哪一筆付清，possible_duplicate，CRITICAL 寫「可能重複付款」。
	$cell('A-R6-PAID-NO-COLUMN 已付款、訂單列沒有值：記錄 possible_duplicate＋可能重複付款的備註、CRITICAL 寫可能重複付款，ACK', 'r6-paid-no-column', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', 'core-note', 'late-record:processing', 'notes-write', 'log:critical-possible-duplicate', 'http:200']),
		static fn(array $p): bool => $late_entry('attempt_unbound', 'possible_duplicate') === $json($p['late-record:processing'][0] ?? '')
			&& $note_ok($p, '可能是重複付款') && ['order_paid_payer_unknown'] === ($p['log:critical-possible-duplicate'] ?? null));
	$cell('A-R6-ARCHIVED-PAID-NO-COLUMN 已歸檔、已付款、訂單列沒有值：possible_duplicate，CRITICAL 寫可能重複付款，ACK', 'r6-archived-paid-no-column', $ok_body,
		['late-probe', 'query:YS7TLOCAL', 'core-note', 'late-record:processing', 'notes-write', 'log:critical-possible-duplicate', 'http:200'],
		static fn(array $p): bool => $late_entry('archived_attempt', 'possible_duplicate') === $json($p['late-record:processing'][0] ?? '')
			&& $note_ok($p, '可能是重複付款') && ['order_paid_payer_unknown'] === ($p['log:critical-possible-duplicate'] ?? null));
	$cell('A-R6-RACE-NO-COLUMN CAS 前訂單被推成已付款、訂單列沒有值：重讀後 possible_duplicate，CRITICAL 寫可能重複付款，ACK', 'r6-race-no-column', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:processing', 'core-note', 'late-record:processing', 'notes-write', 'log:critical-possible-duplicate', 'http:200']),
		static fn(array $p): bool => $late_entry('attempt_unbound', 'possible_duplicate') === $json($p['late-record:processing'][0] ?? '')
			&& $note_ok($p, '可能是重複付款') && ['order_paid_payer_unknown'] === ($p['log:critical-possible-duplicate'] ?? null));
	// 裁定 5 的提示只在「這一次是我們寫下記號」時發：核心 CAS 衝突重跑 mutator 時，每次重跑都重新判斷（第一次跑的結果已丟掉）。
	// 具名的期望變更（使用者 12-10）：第一次跑 mutator 寫外掛備註前會查一次範本（$mailed() 插 template-check），那一次的結果因 CAS 衝突丟掉；
	// 重跑看到記號就不加備註、不記 log:error。
	$cell('A-R6-CAS-RETRY-MARKER CAS 衝突：第一次跑會寫，重跑時看到並行的重送已留同一筆記號：不是我們寫的，不加備註、不記店家信沒寄出，ACK', 'r6-cas-retry-marker', $ok_body,
		$mailed(array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:timeout', 'core-note', 'cas-conflict', 'marker-write:timeout', 'log:critical', 'http:200'])),
		static fn(array $p): bool => ! isset($p['notes-write']) && ! isset($p['alert-write']) && ! isset($p['log:error']));
	$cell('A-R6-CAS-RETRY-OTHER CAS 衝突在別的欄位：重跑時由我們寫下記號＋一則外掛備註（接店家信沒寄出的說明一次），ACK', 'r6-cas-retry-other', $ok_body,
		$mailed(array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:timeout', 'core-note', 'cas-conflict', 'core-note', 'notes-write', 'marker-write:timeout', 'log:critical'], $mail_tail, ['http:200'])),
		static fn(array $p): bool => $closed_note_ok($p, false) && $mail_ok($p, 'not_notified'));

	echo "## 12-05 final-review cells (A-K02)\n";
	/** O-06：核心刻意不通知（原付款的重送）時的外掛備註：寫明是訂單原付款的再次通知、不是另一筆新的款項、不會自動退款，不寫退款或人工處理的指示。 */
	$replay_note_ok = static function (array $p) use ($json): bool {
		$notes = $json($p['notes-write'][0] ?? '');
		$last  = is_array($notes) ? end($notes) : null;
		$note  = is_array($last) ? (string) ($last['note'] ?? '') : '';
		return is_array($notes) && 1 === count($notes) && 'warning' === ($last['type'] ?? null)
			&& str_starts_with($note, '綠界再次回報這張訂單原付款的付款成功')
			&& str_contains($note, 'YS7TLOCAL') && str_contains($note, 'LOCAL-TRADE-1') && str_contains($note, '100')
			&& str_contains($note, '不是另一筆新的款項') && str_contains($note, '不會自動退款')
			&& ! str_contains($note, '人工退款') && ! str_contains($note, '核對並人工處理');
	};
	$asked = static fn(array $p, string $status): bool => [json_encode([7, $status, 'LOCAL-TRADE-1'])] === ($p['eligibility'] ?? null);
	// 具名的期望變更（12-05 K01K02 R2 裁定 (4)）：下面三格原本記 log:critical，原付款重送改記 log:info。
	$cell('A-K02-REPLAY 已退款、訂單列就是這一筆、核心 original_payment_recorded() 為真（核心刻意不通知）：外掛備註寫原付款的再次通知，不查範本、不接店家信沒寄出的說明，log 記 info，ACK', 'k02-replay', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:refunded', 'eligibility', 'core-note', 'notes-write', 'marker-write:refunded', 'log:info', 'http:200']),
		static fn(array $p): bool => $replay_note_ok($p) && $asked($p, 'refunded'));
	$cell('A-K02-REPLAY-TEMPLATE-MISSING 同上但範本不存在：核心在查範本之前就不通知，照樣不接店家信沒寄出的說明，log 記 info，ACK', 'k02-replay-template-missing', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:refunded', 'eligibility', 'core-note', 'notes-write', 'marker-write:refunded', 'log:info', 'http:200']),
		static fn(array $p): bool => $replay_note_ok($p));
	$cell('A-K02-CANCELLED-REPLAY 已取消（核心現金道）、訂單列就是這一筆、原付款有收款依據：核心刻意不通知，不接店家信沒寄出的說明，log 記 info，ACK', 'k02-cancelled-replay', $ok_body,
		array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:cancelled', 'eligibility', 'core-note', 'notes-write', 'marker-write:cancelled', 'log:info', 'http:200']),
		static fn(array $p): bool => $replay_note_ok($p) && $asked($p, 'cancelled'));
	foreach ([
		'k02-recorded-false'  => ['A-K02-RECORDED-FALSE original_payment_recorded() 為假（核心走現金道，通知或因別的理由放棄）', 'refunded', true],
		'k02-recorded-throws' => ['A-K02-RECORDED-THROWS original_payment_recorded() 丟例外', 'refunded', true],
		'k02-abnormal'        => ['A-K02-ABNORMAL 訂單異常（不在核心現金道，核心不做原付款重送的判斷）', 'abnormal', false],
		'k02-state-unreadable' => ['A-K02-STATE-UNREADABLE 核心收款狀態讀不懂（核心在原付款重送的判斷之前就放棄）', 'refunded', false],
	] as $scenario => [$label, $status, $asks]) {
		$cell($label . '：不是核心刻意不通知，外掛完整備註（不確定）接店家信沒寄出的說明（not_notified），ACK', $scenario, $ok_body,
			$mailed(array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:' . $status], $asks ? ['eligibility'] : [], ['core-note', 'notes-write', 'marker-write:' . $status, 'log:critical'], $mail_tail, ['http:200'])),
			static fn(array $p): bool => $closed_note_ok($p, false) && $mail_ok($p, 'not_notified'));
	}
	$cell('A-K02-ROW-OTHER 已退款、訂單列記另一筆（確定重複）、原付款有收款依據：不是原付款的重送，不問核心，確定重複的備註接店家信沒寄出的說明，ACK', 'k02-row-other', $ok_body,
		$mailed(array_merge($unbound_head, ['query:YS7TLOCAL', $late_mark, 'guard:failure', 'core-refused:refunded', 'core-note', 'notes-write', 'marker-write:refunded', 'log:critical-duplicate'], $mail_tail, ['http:200'])),
		static fn(array $p): bool => $closed_note_ok($p, true, 'FIRST-TRADE') && $mail_ok($p, 'not_notified'));

	// 12-05 K01K02 R2 裁定 (4)：原付款重送是核心預期的重送、店家不用做事＝記 info，寫「同一筆付款重送，已確認為原付款，
	// 無需處理」，不記 CRITICAL、不寫人工處理或退款；不確定、確定重複、已付款的可能重複付款照舊 CRITICAL 與人工處理／退款字樣。
	$lines_of  = static fn(array $r, string $level): array => array_values(array_map(
		static fn(string $l): string => substr($l, strlen($level) + 1),
		array_filter($r['messages'], static fn(string $l): bool => str_starts_with($l, $level . "\t"))
	));
	$crit_of   = static fn(array $r): array => array_values(array_filter($lines_of($r, 'error'), static fn(string $m): bool => str_starts_with($m, 'CRITICAL')));
	$closed_of = static fn(array $r): array => array_values(array_filter($lines_of($r, 'info'), static fn(string $m): bool => str_contains($m, '訂單已結束')));
	$replay_r  = $run('k02-replay');
	$replay_i  = $closed_of($replay_r);
	$checks    = [
		'replay' => '1|OK' === $replay_r['stdout'] && [] === $lines_of($replay_r, 'error') && 1 === count($replay_i)
			&& str_contains($replay_i[0], '同一筆付款重送') && str_contains($replay_i[0], '原付款') && str_contains($replay_i[0], '無需處理')
			&& ! str_contains($replay_i[0], '人工') && ! str_contains($replay_i[0], '退款') && ! str_contains($replay_i[0], '重複付款'),
	];
	foreach ([
		'k02-recorded-false' => ['請到綠界後台核對並人工處理', '重複付款'],
		'k02-row-other'      => ['（重複付款）；', ''],
		'r6-paid-no-column'  => ['可能重複付款', ''],
	] as $scenario => [$must, $must_not]) {
		$r                 = $run($scenario);
		$crit              = $crit_of($r);
		$text              = (string) ($crit[0] ?? '');
		$checks[$scenario] = '1|OK' === $r['stdout'] && 1 === count($crit) && str_contains($text, $must)
			&& ('' === $must_not || ! str_contains($text, $must_not))
			&& (str_contains($text, '人工處理') || str_contains($text, '退款')) && [] === $closed_of($r);
	}
	$ok = [true, true, true, true] === array_values($checks);
	$assert($ok, 'A-K02-LOG-LEVEL 原付款重送記 info（同一筆付款重送、已確認為原付款、無需處理），沒有 CRITICAL、沒有人工處理或退款字樣；不確定、確定重複、已付款的可能重複付款照舊 CRITICAL 與人工處理／退款字樣' . ($ok ? '' : ' -- ' . json_encode([$checks, $replay_r['messages']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));

	// 晚到付款整合（終審 NOTIFY-FINAL 第 7 節第 7、8 點，CR-3／CR-6）：整合前在這兩條路呼叫自己的店家提醒、核心沒認領就 500；
	// 換成本線語意：一筆款一則外掛備註（核心已寫就只加補充說明）、信沒寄出照樣 ACK＋後台提示，只有記號／記錄沒落盤才 500。
	echo "## late-paid integration cells (K-04 / O-04)\n";
	$current_head = ['late-probe', 'claim:success', 'mark_paid:webhook_ecpay_notify', 'guard:success'];
	$cell('K04-CANCELLED 綁得上目前付款嘗試、核心以已取消拒絕：交核心通知、留記號（current_attempt）＋外掛完整備註、CRITICAL、核心沒認領＝備註接店家信沒寄出的說明（not_notified），ACK（不是 500）', 'k04-cancelled', $ok_body,
		$mailed(array_merge($current_head, ['core-refused:cancelled', 'policy-notify', 'core-note', 'notes-write', 'marker-write:cancelled', 'log:critical'], $mail_tail, ['http:200'])),
		static fn(array $p): bool => $marker_entry('current_attempt') === $json($p['marker-write:cancelled'][0] ?? '') && $closed_note_ok($p, false) && $mail_ok($p, 'not_notified'));
	$cell('K04-NOTED 核心拒絕時已自己通知並認領：外掛再呼叫核心通知不重寫（冪等），只加一則補充說明（核心 1＋外掛 1），不接店家信沒寄出的說明，ACK', 'k04-noted', $ok_body,
		array_merge($current_head, ['core-refused:timeout', 'policy-notify', 'core-paid-after-close', 'policy-notify', 'core-paid-after-close-exists', 'core-note', 'notes-write', 'marker-write:timeout', 'log:critical', 'http:200']),
		static fn(array $p): bool => $supplement_ok($p, false) && $marker_entry('current_attempt') === $json($p['marker-write:timeout'][0] ?? ''));
	$cell('K04-TEMPLATE-MISSING 範本不存在（核心寫了事實與備註、沒有認領）：補充說明接範本不存在的說明（template_missing），ACK（不是 500）', 'k04-template-missing', $ok_body,
		$mailed(array_merge($current_head, ['core-refused:timeout', 'policy-notify', 'core-paid-after-close', 'policy-notify', 'core-paid-after-close-exists', 'core-note', 'notes-write', 'marker-write:timeout', 'log:critical'], $mail_tail, ['http:200'])),
		static fn(array $p): bool => $supplement_ok($p, false) && $mail_ok($p, 'template_missing'));
	$cell('K04-REPLAY 同一筆已留記號：不再交核心、不寫、不記 log，ACK', 'k04-replay', $ok_body,
		array_merge($current_head, ['core-refused:timeout', 'http:200']));
	$cell('K04-MARKER-FAIL 記號沒落盤：CRITICAL、500（只有錢的紀錄沒寫好才 500）', 'k04-marker-fail', $persist_fail,
		array_merge($current_head, ['core-refused:timeout', 'policy-notify', 'marker-write-failed', 'log:critical', 'http:500']));
	$cell('LEDGER-PENDING 延遲帳本收下、訂單還在等另一次付款：不查單、記錄 open_order＋訂單備註、CRITICAL，ACK', 'ledger-pending', $ok_body,
		['late-probe', 'historical-claim', 'core-note', 'late-record:pending', 'notes-write', 'log:critical', 'log:warning', 'http:200'],
		static fn(array $p): bool => $late_entry('archived_attempt', 'open_order') === $json($p['late-record:pending'][0] ?? '')
			&& $note_ok($p, '等待另一次付款') && ['order_open_with_another_attempt'] === ($p['log:critical'] ?? null));
	$cell('LEDGER-PAID-OTHER 延遲帳本收下、訂單已由另一筆付清：記錄 duplicate＋訂單備註、CRITICAL 寫重複付款，ACK', 'ledger-paid-other', $ok_body,
		['late-probe', 'historical-claim', 'core-note', 'late-record:processing', 'notes-write', 'log:critical-duplicate', 'log:warning', 'http:200'],
		static fn(array $p): bool => $late_entry('archived_attempt', 'duplicate') === $json($p['late-record:processing'][0] ?? '')
			&& $note_ok($p, '重複付款') && ['order_paid_by_another_attempt'] === ($p['log:critical-duplicate'] ?? null));
	$cell('LEDGER-PAID-SAME 延遲帳本收下、訂單列記的就是這一筆：重送，不寫，ACK', 'ledger-paid-same', $ok_body,
		['late-probe', 'historical-claim', 'log:warning', 'http:200']);
	$cell('LEDGER-REPLAY 延遲帳本收下、同一筆已留記號：不交核心、不寫，ACK', 'ledger-replay', $ok_body,
		['late-probe', 'historical-claim', 'log:warning', 'http:200']);
	$cell('LEDGER-MARKER-FAIL 延遲帳本收下、訂單已結束、記號沒落盤：CRITICAL、500', 'ledger-marker-fail', $persist_fail,
		['late-probe', 'historical-claim', 'policy-notify', 'marker-write-failed', 'log:critical', 'http:500']);
	// 可重試的拒絕（核心寫入失敗）不是「訂單已結束」的定論：不交核心通知、不留記號與備註、不提示，照一般流程 500 讓綠界重送。
	// 少了這個條件，會先寫下「系統沒有把訂單改回已付款」的備註，重送時核心卻可能把訂單推成已付款。
	$cell('K1-O1-K04-RETRYABLE 綁得上目前付款嘗試、核心以可重試的錯誤拒絕（from 是已結束狀態）：不走已結束記號流程，不通知、不寫記號與備註、不接店家信沒寄出的說明，CRITICAL、500', 'k04-retryable', $persist_fail,
		['late-probe', 'claim:success', 'mark_paid:webhook_ecpay_notify', 'guard:success', 'log:critical', 'http:500']);

	// 只寫確定的事實：綁得上目前付款嘗試的已結束拒絕（K-04）與延遲通知帳本收下的成功款，這兩條路沒有向綠界查單。外掛備註與 log 不得寫
	// 「查單」，改寫實際做過的驗證：檢查碼，加上目前付款嘗試相符，或延遲通知帳本的記錄相符。有查單的路（settle()）照舊寫「已向綠界查單確認」。
	echo "## verification wording (provider query vs. signature-only paths)\n";
	$wording = static function (string $scenario) use ($run, $json): array {
		$r     = $run($scenario);
		$notes = $json($r['payloads']['notes-write'][0] ?? '');
		$texts = [];
		foreach (is_array($notes) ? $notes : [] as $n) {
			$t = is_array($n) ? (string) ($n['note'] ?? '') : '';
			if ('' !== $t && ! str_starts_with($t, '訂單狀態是「')) {
				$texts[] = $t; // 替身的核心備註以「訂單狀態是「」開頭，不算外掛備註。
			}
		}
		return [$r, $texts];
	};
	$has_all = static fn(string $text, array $needles): bool => [] === array_filter($needles, static fn(string $n): bool => ! str_contains($text, $n));
	$current_phrase = ['已驗證檢查碼', '金額、綠界訂單編號與這張訂單目前的付款嘗試相符'];
	$ledger_phrase  = ['已驗證檢查碼', '與延遲通知帳本收下的前一次付款嘗試記錄相符'];
	// 情境 => [驗證措辭, 帶措辭的 log：critical＝記錄的 CRITICAL、info＝原付款重送的 info、null＝記號的 CRITICAL（本來就不提驗證方式）]
	foreach ([
		'k04-cancelled'         => [$current_phrase, null],
		'k04-noted'             => [$current_phrase, null],
		'k04-template-missing'  => [$current_phrase, null],
		'k02-k04-replay'        => [$current_phrase, 'info'],
		'ctl-late-ledger'       => [$ledger_phrase, null],
		'ledger-pending'        => [$ledger_phrase, 'critical'],
		'ledger-paid-other'     => [$ledger_phrase, 'critical'],
		'ledger-paid-no-column' => [$ledger_phrase, 'critical'],
		'ledger-unsupported'    => [$ledger_phrase, 'critical'],
		'k02-ledger-replay'     => [$ledger_phrase, 'info'],
	] as $scenario => [$phrase, $where]) {
		[$r, $texts] = $wording($scenario);
		$crit   = $crit_of($r);
		$closed = $closed_of($r);
		$line   = 'info' === $where ? (string) ($closed[0] ?? '') : (string) ($crit[0] ?? '');
		$ok     = '1|OK' === $r['stdout'] && '' === $r['stderr'] && 0 === $r['exit'] && ! in_array('query:YS7TLOCAL', $r['names'], true)
			&& 1 === count($texts) && $has_all($texts[0], $phrase)
			&& ! str_contains(implode("\n", $texts), '查單') && ! str_contains(implode("\n", $r['messages']), '查單')
			&& ('info' === $where ? [] === $crit && 1 === count($closed) && str_contains($line, '同一筆付款重送') && str_contains($line, '無需處理') : 1 === count($crit))
			&& (null === $where || $has_all($line, $phrase));
		$assert($ok, 'K1-NOQUERY ' . $scenario . ' 沒有查單：外掛備註寫實際做過的驗證，備註與 log 都不寫「查單」'
			. ($ok ? '' : ' -- ' . json_encode([$r['stdout'], $r['names'], $texts, $r['messages']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
	}
	foreach ([
		'late-timeout'      => null,
		'archived-timeout'  => null,
		'r6-noted'          => null,
		'archived-pending'  => 'critical',
		'archived-paid'     => 'critical',
		'r6-paid-no-column' => 'critical',
		'unsupported-state' => 'critical',
		'k02-replay'        => 'info',
	] as $scenario => $where) {
		[$r, $texts] = $wording($scenario);
		$line = 'info' === $where ? (string) ($closed_of($r)[0] ?? '') : (string) ($crit_of($r)[0] ?? '');
		$ok   = '1|OK' === $r['stdout'] && '' === $r['stderr'] && 0 === $r['exit'] && in_array('query:YS7TLOCAL', $r['names'], true)
			&& 1 === count($texts) && str_contains($texts[0], '已向綠界查單確認') && ! str_contains($texts[0], '已驗證檢查碼')
			&& (null === $where || (str_contains($line, '查單確認') && ! str_contains($line, '已驗證檢查碼')));
		$assert($ok, 'K1-QUERIED ' . $scenario . ' 有查單：外掛備註照舊寫「已向綠界查單確認」' . (null === $where ? '' : '，log 也寫查單確認')
			. ($ok ? '' : ' -- ' . json_encode([$r['stdout'], $r['names'], $texts, $r['messages']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
	}

	echo "## positive controls\n";
	$cell('P-ARCHIVED-FAILURE 已歸檔付款嘗試的失敗通知：照舊零寫入、ACK', 'ctl-archived-failure', $ok_body,
		['late-probe', 'log:warning', 'http:200']);
	$cell('P-UNBOUND-FAILURE 綁不上的失敗通知：照舊零寫入、ACK', 'ctl-unbound-failure', $ok_body,
		['late-probe', 'claim:failure', 'log:warning', 'http:200']);
	// 具名的期望變更（晚到付款整合；終審 NOTIFY-FINAL 第 7 節第 8 點、CR-3，O-04）：原本「照舊 ACK，不再往下走」（零寫入、只有 warning）。
	// 延遲帳本收下、帳本證明的成功款，訂單已結束：不查單（帳本是收款憑據），交核心通知、留記號（archived_attempt）＋外掛備註、CRITICAL、
	// 信沒寄出照樣提示，寫好才 ACK。
	$cell('P-LATE-LEDGER 延遲通知帳本收下（ATM／超商前手）、訂單已逾時：不查單，交核心通知、留記號＋外掛備註、CRITICAL、備註接店家信沒寄出的說明，ACK', 'ctl-late-ledger', $ok_body,
		$mailed(array_merge(['late-probe', 'historical-claim', 'policy-notify', 'core-note', 'notes-write', 'marker-write:timeout', 'log:critical'], $mail_tail, ['log:warning', 'http:200'])),
		static fn(array $p): bool => [7, 'payment', 'LOCAL-TRADE-1', ['trade_no' => 'LOCAL-TRADE-1', 'mer_trade_no' => 'YS7TLOCAL', 'paid_amount' => '100', 'paid_amount_raw' => '100']] === $json($p['policy-notify'][0] ?? '')
			&& $marker_entry('archived_attempt') === $json($p['marker-write:timeout'][0] ?? '') && $closed_note_ok($p, false) && $mail_ok($p, 'not_notified'));
	$cell('P-SIMULATED 模擬付款：照舊零寫入、ACK', 'ctl-simulated', $ok_body,
		['log:warning', 'http:200']);
	$cell('P-NORMAL-PAID 一般成功通知（成功方向綁得上）：照舊 mark_paid（webhook_ecpay_notify），證據欄位不變', 'ctl-normal-paid', $ok_body,
		['late-probe', 'claim:success', 'mark_paid:webhook_ecpay_notify', 'guard:success', 'paid-cas', 'http:200'],
		static fn(array $p): bool => $paid_evidence($p, 'ys_ec_ecpay_credit'));
	$cell('P-NORMAL-INSTALLMENT 一般成功通知的分期落空偵測照舊', 'ctl-normal-installment', $ok_body,
		['late-probe', 'claim:success', 'mark_paid:webhook_ecpay_notify', 'guard:success', 'paid-cas', 'log:error', 'http:200'],
		static fn(array $p): bool => '1' === ($json($p['paid-cas'][0] ?? '')['detail']['ecpay_installment_fallback'] ?? null));
	$cell('P-ECPG-CURRENT 目前付款嘗試是站內付：照舊零寫入、ACK', 'ctl-ecpg-current', $ok_body,
		['late-probe', 'claim:success', 'log:warning', 'http:200']);

	echo "\nv082: {$pass} PASS / {$fail} FAIL\n";
	exit($fail > 0 ? 1 : 0);
}
