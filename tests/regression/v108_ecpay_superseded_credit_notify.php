<?php
/**
 * v108：已被取代的付款嘗試付款成功，交核心入帳（YS CART 3.0.6 YSPaymentLifecycleService::credit_superseded_payment()）。
 *
 * 一般綠界通知（/ecpay/notify，EcpayPaymentController＋EcpayLatePaidNotify）與站內付（EcpgSettlement::apply()）。
 * 期望（全部手寫）：
 *   - 屬於已歸檔付款嘗試的成功付款（查單核實，或延遲通知帳本證明），訂單已結束或還在等付款：核心有這支就交核心入帳，guard 是
 *     EcpayPaymentAttempt::superseded_credit_guard()（核心在 CAS 讀到的最新一列上呼叫），規格是 superseded_credit_spec()（帶這次回呼的證據
 *     欄位）。外掛自己不改訂單狀態、不留記號或記錄。
 *   - credit_result 對照：credited＝ACK；already_paid＝重讀，訂單列是這一筆＝replay，已付款＝留重複付款記錄，都不是＝500；duplicate＝留記號、
 *     不再交核心的已結束訂單收款通知；金額／幣別不符＝已結束留記號（核心 blocked 紀錄已認領店家信就不寫「信沒寄出」）、還在等付款留
 *     open_order 記錄；stale／unsupported＝照原本的處理；沒有 credit_result 而 outcome 是冪等（核心判同一作業已處理過，例如已付款
 *     後取消、不退款的訂單收到原付款的重送，closed_receipt_replay）＝照原本的處理（已結束訂單交已結束訂單收款通知、留記號，ACK，之後的
 *     重送走 replay）；沒有 credit_result 而 outcome 是拒絕（訂單不存在）＝不寫、記 warning、ACK（站內付回 recorded）；
 *     其他沒有 credit_result（lost、error）或丟例外＝500。
 *   - 核心沒有這支、歷史證明不了（claim null）、管道不同（AIO 遇到站內付的嘗試、站內付遇到 AIO 的嘗試）、綁不上目前付款嘗試而沒有歸檔：
 *     照原本的處理，不呼叫核心入帳。
 *   - 晚到付款記錄（ecpay_late_paid／ecpay_ecpg_late_paid）有這一筆就發 ys_ec_payment_late_success_recorded：這一次新增、寫入當下已有（並行）、
 *     或重送早退時已有；只有已結束訂單的記號時不發。
 *   - 並行：入帳 lost → 500；重送時訂單已由這一筆入帳＝replay。兩筆不同的舊付款：第二筆遇到已付款訂單（讀到時已付款，或核心判已付款）＝重複付款記錄。
 *   - 入帳恢復已提交、店家信還沒寄就中斷：之後同一筆重送走 replay 時，恢復標記還有沒認領的店家信就交核心補寄一次
 *     （YSPaymentSettlementPolicy::notify_paid_restored()，核心認領去重）；已寄過的不再交。
 *   - 站內付同理（E19～E27）：訂單已由這一筆付清、回 already_paid 時交核心補寄——same_payment 記錄新寫或重送早退（已歸檔、
 *     或綁得上目前付款嘗試）、核心以訂單狀態拒絕後同一筆證明成立、核心 CAS 判 stale 後同一筆證明成立；已寄過、訂單由別筆付清的不交；
 *     補寄丟例外只記 warning，照樣 already_paid。
 * 每格各開一個子程序（控制器會 exit），子程序把事件逐行寫進記號檔；比對事件名稱的完整順序（「|」後面是內容）。
 *
 * Run: php -n -d sys_temp_dir=<暫存目錄> tests/regression/v108_ecpay_superseded_credit_notify.php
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

	function __(string $text, string $domain = ''): string
	{
		unset($domain);
		return $text;
	}

	function status_header(int $status): void
	{
		v108_event('http:' . $status);
	}

	function current_time(string $type): string
	{
		unset($type);
		return '2026-12-16 08:00:00';
	}

	function v108_event(string $event): void
	{
		file_put_contents((string) $GLOBALS['v108_marker'], str_replace("\n", ' ', $event) . "\n", FILE_APPEND);
	}

	function do_action(string $hook, ...$args): void
	{
		if ('ys_ec_payment_late_success_recorded' !== $hook) {
			return;
		}
		v108_event('late-success|' . json_encode($args));
	}

	/** @return array<string,array<string,mixed>> 情境 → 與預設值不同的部分 */
	function v108_scenarios(): array
	{
		$record   = static fn(string $kind): array => ['ecpay_late_paid' => [['trade_no' => 'LOCAL-TRADE-1', 'amount' => 100, 'source' => 'ecpay_notify', 'attempt' => 'archived_attempt', 'kind' => $kind]]];
		$marker   = ['ecpay_paid_after_close' => [['trade_no' => 'LOCAL-TRADE-1', 'amount' => 100, 'source' => 'ecpay_notify', 'attempt' => 'archived_attempt']]];
		$ecpg     = ['sup_gateway' => 'ys_ec_ecpay_ecpg_credit', 'gateway' => 'ys_ec_ecpay_ecpg_credit'];
		$ecpg_rec = ['ecpay_ecpg_late_paid' => [['trade_no' => 'LOCAL-TRADE-1', 'amount' => 100, 'source' => 'ecpg_return', 'attempt' => 'archived_attempt', 'kind' => 'duplicate']]];
		// 核心恢復已提交：恢復標記在，店家信沒有認領（unsent）或已認領（sent）。
		$restored = static fn(bool $sent): array => ['_ys_payment_settlement' => ['paid_after_close_restored' => ['k1' => ['from' => 'timeout', 'at' => 1]]]
			+ ($sent ? ['notices' => ['paid_after_close' => ['k1' => 1]]] : [])];
		// 訂單已由這一筆付清的付款明細（同一筆證明成立的形狀），與站內付記過的 same_payment 記錄。
		$paid_same = ['trade_no' => 'LOCAL-TRADE-1', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'paid_amount' => 100, 'trade_status' => '1', 'response_code' => '1'];
		$ecpg_same = ['ecpay_ecpg_late_paid' => [['trade_no' => 'LOCAL-TRADE-1', 'amount' => 100, 'source' => 'ecpg_return', 'attempt' => 'archived_attempt', 'kind' => 'same_payment']]];

		return [
			// 一般綠界通知，已歸檔（historical_callback_matches）＋查單。
			'closed-credited'             => [],
			'open-credited'               => ['status' => 'pending'],
			'offline-credited'            => ['status' => 'offline_payment'],
			'credited-installment'        => ['sup_gateway' => 'ys_ec_ecpay_credit_installment', 'params' => ['stage' => '0']],
			'closed-duplicate'            => ['status' => 'refunded', 'gateway_trade_no' => 'FIRST-TRADE', 'credit' => 'duplicate', 'core_notify' => 'claim'],
			'closed-amount-mismatch'      => ['credit' => 'amount_mismatch', 'blocked_notice' => true],
			'closed-amount-unclaimed'     => ['credit' => 'amount_mismatch', 'blocked_notice' => false],
			'closed-currency-mismatch'    => ['credit' => 'currency_mismatch', 'blocked_notice' => true],
			'open-amount-mismatch'        => ['status' => 'pending', 'credit' => 'amount_mismatch'],
			'open-currency-mismatch'      => ['status' => 'pending', 'credit' => 'currency_mismatch'],
			'open-mismatch-moved'         => ['status' => 'pending', 'credit' => 'amount_mismatch', 'moved' => 'offline_payment'],
			'closed-stale'                => ['credit' => 'stale'],
			'open-stale'                  => ['status' => 'pending', 'credit' => 'stale'],
			'closed-unsupported'          => ['credit' => 'unsupported'],
			'guard-refuses'               => ['guard' => false],
			'credit-lost'                 => ['credit' => 'lost'],
			'credit-error'                => ['credit' => 'error'],
			'credit-idempotent'           => ['credit' => 'idempotent'],
			'credit-rejected'             => ['credit' => 'rejected'],
			// 已付款的銀行轉帳之後取消、不退款：訂單列記的就是這一筆，核心判同一作業已處理過（closed_receipt_replay），不寫、只回冪等。
			'closed-receipt-replay'       => ['status' => 'cancelled', 'sup_gateway' => 'ys_ec_ecpay_atm', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'credit' => 'closed_receipt_replay'],
			'closed-receipt-resend'       => ['status' => 'cancelled', 'sup_gateway' => 'ys_ec_ecpay_atm', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'credit' => 'closed_receipt_replay', 'detail' => $marker],
			'credit-throw'                => ['credit' => 'throw'],
			'already-paid-other'          => ['status' => 'pending', 'credit' => 'already_paid', 'race' => 'OTHER-TRADE'],
			'already-paid-same'           => ['status' => 'pending', 'credit' => 'already_paid', 'race' => 'LOCAL-TRADE-1'],
			'already-paid-unpaid'         => ['status' => 'pending', 'credit' => 'already_paid'],
			'claim-none'                  => ['sup' => 'none'],
			'claim-none-open'             => ['status' => 'pending', 'sup' => 'none'],
			'claim-ecpg'                  => ['sup_gateway' => 'ys_ec_ecpay_ecpg_credit'],
			'nocore-closed'               => [],
			'nocore-open'                 => ['status' => 'pending'],
			'unbound-closed'              => ['archived' => false, 'dispatch' => 'none'],
			'unbound-open'                => ['archived' => false, 'dispatch' => 'none', 'status' => 'pending'],
			// 並行。
			'retry-after-credit'          => ['status' => 'processing', 'gateway_trade_no' => 'LOCAL-TRADE-1'],
			'second-old-payment'          => ['status' => 'processing', 'gateway_trade_no' => 'FIRST-TRADE'],
			// 核心恢復已提交、店家信還沒寄就中斷，之後同一筆重送。
			'retry-restored-unsent'       => ['status' => 'processing', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'detail' => $restored(false)],
			'retry-restored-sent'         => ['status' => 'processing', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'detail' => $restored(true)],
			'ledger-retry-restored-unsent' => ['archived' => false, 'late' => 'persisted', 'status' => 'processing', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'detail' => $restored(false)],
			// 延遲通知帳本證明（intercept_late_callback → record_historical_paid）。
			'ledger-closed-credited'      => ['archived' => false, 'late' => 'persisted'],
			'ledger-open-credited'        => ['archived' => false, 'late' => 'persisted', 'status' => 'pending'],
			'ledger-open-amount-mismatch' => ['archived' => false, 'late' => 'persisted', 'status' => 'pending', 'credit' => 'amount_mismatch'],
			'nocore-ledger-open'          => ['archived' => false, 'late' => 'persisted', 'status' => 'pending'],
			'ledger-paid-no-credit'       => ['archived' => false, 'late' => 'persisted', 'status' => 'processing', 'gateway_trade_no' => 'OTHER-TRADE'],
			'ledger-record-replay'        => ['archived' => false, 'late' => 'persisted', 'status' => 'pending', 'detail' => $record('open_order')],
			// 晚到付款記錄有這一筆就發事件。
			'record-replay-emits'         => ['status' => 'pending', 'detail' => $record('open_order')],
			'marker-replay-silent'        => ['detail' => $marker],
			'nocore-record-concurrent'    => ['status' => 'pending', 'detail_at_mutate' => $record('open_order')],
			'refused-closed-replay'       => ['archived' => false, 'dispatch' => 'submitted', 'detail' => $record('open_order')],
			// 站內付（EcpgSettlement::apply，來源 ecpg_return）。
			'ecpg-closed-credited'        => $ecpg,
			'ecpg-open-credited'          => $ecpg + ['status' => 'pending'],
			'ecpg-credited-card'          => $ecpg + ['status' => 'pending', 'customer_id' => 5, 'bind_card' => true],
			'ecpg-duplicate'              => $ecpg + ['status' => 'refunded', 'gateway_trade_no' => 'FIRST-TRADE', 'credit' => 'duplicate', 'core_notify' => 'claim'],
			'ecpg-closed-amount-mismatch' => $ecpg + ['credit' => 'amount_mismatch', 'blocked_notice' => true],
			'ecpg-open-amount-mismatch'   => $ecpg + ['status' => 'pending', 'credit' => 'amount_mismatch'],
			'ecpg-open-mismatch-moved'    => $ecpg + ['status' => 'pending', 'credit' => 'amount_mismatch', 'moved' => 'offline_payment'],
			'ecpg-already-paid-other'     => $ecpg + ['status' => 'pending', 'credit' => 'already_paid', 'race' => 'OTHER-TRADE'],
			'ecpg-already-paid-same'      => $ecpg + ['status' => 'pending', 'credit' => 'already_paid', 'race' => 'LOCAL-TRADE-1'],
			'ecpg-already-paid-unpaid'    => $ecpg + ['status' => 'pending', 'credit' => 'already_paid'],
			'ecpg-stale'                  => $ecpg + ['credit' => 'stale'],
			'ecpg-lost'                   => $ecpg + ['credit' => 'lost'],
			'ecpg-idempotent'             => $ecpg + ['credit' => 'idempotent'],
			'ecpg-rejected'               => $ecpg + ['credit' => 'rejected'],
			'ecpg-claim-aio'              => ['gateway' => 'ys_ec_ecpay_ecpg_credit'],
			'ecpg-claim-none'             => $ecpg + ['sup' => 'none', 'status' => 'pending'],
			'ecpg-nocore'                 => $ecpg,
			'ecpg-paid-no-credit'         => $ecpg + ['status' => 'processing', 'gateway_trade_no' => 'OTHER-TRADE'],
			'ecpg-replay-emits'           => $ecpg + ['status' => 'pending', 'detail' => $ecpg_rec],
			'ecpg-nocore-concurrent'      => $ecpg + ['status' => 'pending', 'detail_at_mutate' => $ecpg_rec],
			'ecpg-direct-unbound-closed'  => $ecpg,
			// 站內付：核心恢復（或入帳）已提交、店家信還沒寄就中斷，之後已歸檔那一次的同一筆付款重送（訂單已由這一筆付清）。
			'ecpg-retry-restored-unsent'  => $ecpg + ['status' => 'processing', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'detail' => $paid_same + $restored(false)],
			'ecpg-retry-restored-sent'    => $ecpg + ['status' => 'processing', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'detail' => $paid_same + $restored(true)],
			'ecpg-replay-restored-unsent' => $ecpg + ['status' => 'processing', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'detail' => $paid_same + $restored(false) + $ecpg_same],
			'ecpg-replay-restored-throw'  => $ecpg + ['status' => 'processing', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'detail' => $paid_same + $restored(false) + $ecpg_same, 'restored_throw' => true],
			'ecpg-replay-dup-unsent'      => $ecpg + ['status' => 'processing', 'gateway_trade_no' => 'FIRST-TRADE', 'detail' => $restored(false) + $ecpg_rec],
			// 站內付：綁得上目前付款嘗試（不是已歸檔），訂單已由這一筆付清。
			'ecpg-bound-replay-unsent'    => $ecpg + ['archived' => false, 'status' => 'processing', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'detail' => ['mer_trade_no' => 'YS7TLOCAL'] + $paid_same + $restored(false) + $ecpg_same],
			'ecpg-bound-refused-unsent'   => $ecpg + ['archived' => false, 'status' => 'processing', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'detail' => ['mer_trade_no' => 'YS7TLOCAL'] + $paid_same + $restored(false)],
			'ecpg-bound-refused-sent'     => $ecpg + ['archived' => false, 'status' => 'processing', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'detail' => ['mer_trade_no' => 'YS7TLOCAL'] + $paid_same + $restored(true)],
			'ecpg-bound-stale-unsent'     => $ecpg + ['archived' => false, 'status' => 'processing', 'gateway_trade_no' => 'LOCAL-TRADE-1', 'mark_paid_stale' => true, 'detail' => ['mer_trade_no' => 'YS7TLOCAL'] + $paid_same + $restored(false)],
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
	/** 有每請求快取：forget() 之後的 find() 才重讀情境狀態。 */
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
				$s = $GLOBALS['v108_state'];
				self::$cache = (object) [
					'id'               => 7,
					'status'           => $s['status'],
					'total'            => '100',
					'currency'         => 'TWD',
					'gateway_id'       => $s['gateway'],
					'payment_method'   => $s['gateway'],
					'gateway_trade_no' => $s['gateway_trade_no'],
					'customer_id'      => $s['customer_id'],
					'user_id'          => 0,
					'payment_detail'   => json_encode($s['detail']),
				];
			}
			return self::$cache;
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	final class YSPaymentSettlementPolicy
	{
		public const CLOSED_UNPAID_STATUSES    = ['cancelled', 'failed', 'timeout', 'abnormal', 'trash', 'refunded'];
		public const STATE_KEY                 = '_ys_payment_settlement';
		public const TEMPLATE_PAID_AFTER_CLOSE = 'admin_payment_received_after_close';

		/** 情境 core_notify：''（只記呼叫）、claim（寫收款事實＋核心備註＋通知認領）。 */
		public static function notify_paid_after_close(int $order_id, string $source, string $transaction, array $facts = []): bool
		{
			\v108_event('policy-notify|' . json_encode([$order_id, $source, $transaction, $facts], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
			$s = &$GLOBALS['v108_state'];
			if ('claim' !== (string) $s['core_notify']) {
				return true;
			}
			$key  = hash('sha256', $source . '|' . $transaction);
			$root = is_array($s['detail'][self::STATE_KEY] ?? null) ? $s['detail'][self::STATE_KEY] : [];
			$root['paid_after_close'][$key]            = ['source' => $source, 'trade_no' => $transaction, 'amount' => '100.00', 'detected_at' => 1];
			$root['notices']['paid_after_close'][$key] = 1;
			$s['detail'][self::STATE_KEY]               = $root;
			$s['detail']['notes'][]                     = ['note' => '核心：已結束訂單收到付款（交易 ' . $transaction . '）', 'type' => 'warning', 'time' => current_time('mysql')];
			\v108_event('core-paid-after-close');
			return true;
		}

		/** 照核心：恢復標記裡有還沒認領店家信的鍵。 */
		public static function has_pending_restore_notice(mixed $detail): bool
		{
			$root     = is_array($detail) && is_array($detail[self::STATE_KEY] ?? null) ? $detail[self::STATE_KEY] : [];
			$restored = is_array($root['paid_after_close_restored'] ?? null) ? $root['paid_after_close_restored'] : [];
			foreach (array_keys($restored) as $key) {
				if (! isset($root['notices']['paid_after_close'][$key])) {
					return true;
				}
			}
			return false;
		}

		/** 照核心：補寄恢復版店家信（認領後不重寄）。 */
		public static function notify_paid_restored(int $order_id): bool
		{
			\v108_event('core-restored-notice|' . $order_id);
			$s = &$GLOBALS['v108_state'];
			if (true === ($s['restored_throw'] ?? false)) {
				throw new \RuntimeException('restored notice store down');
			}
			foreach (array_keys((array) ($s['detail'][self::STATE_KEY]['paid_after_close_restored'] ?? [])) as $key) {
				$s['detail'][self::STATE_KEY]['notices']['paid_after_close'][$key] = 1;
			}
			return true;
		}

		public static function with_note(array $detail, string $note, string $type = 'warning'): array
		{
			\v108_event('core-note');
			$notes   = is_array($detail['notes'] ?? null) ? $detail['notes'] : [];
			$notes[] = ['note' => $note, 'type' => $type, 'time' => current_time('mysql')];
			$detail['notes'] = $notes;
			return $detail;
		}
	}

	if (str_starts_with((string) ($GLOBALS['argv'][2] ?? ''), 'nocore-') || 'ecpg-nocore' === (string) ($GLOBALS['argv'][2] ?? '')
		|| 'ecpg-nocore-concurrent' === (string) ($GLOBALS['argv'][2] ?? '')) {
		/** 3.0.6 以前的核心：沒有 credit_superseded_payment()。 */
		final class YSPaymentLifecycleService
		{
			public static function mark_paid(int $order_id, object $detail, string $source, ?callable $guard = null, array $options = []): array
			{
				return \v108_mark_paid($order_id, $detail, $source, $guard, $options);
			}
		}
	} else {
		final class YSPaymentLifecycleService
		{
			public static function mark_paid(int $order_id, object $detail, string $source, ?callable $guard = null, array $options = []): array
			{
				return \v108_mark_paid($order_id, $detail, $source, $guard, $options);
			}

			/** 照核心 3.0.6 的回傳形狀；情境 credit 決定結果。guard 在「最新一列」（情境狀態）上呼叫。 */
			public static function credit_superseded_payment(int $order_id, object $detail, string $reason, callable $guard, array $credit, array $options = []): array
			{
				$s     = &$GLOBALS['v108_state'];
				$fresh = (object) ['id' => $order_id, 'status' => $s['status'], 'total' => '100', 'currency' => 'TWD', 'gateway_id' => $s['gateway'], 'payment_method' => $s['gateway'], 'gateway_trade_no' => $s['gateway_trade_no']];
				$guard_ok = $guard($s['detail'], $fresh);
				\v108_event('credit|' . json_encode(['order' => $order_id, 'reason' => $reason, 'guard' => $guard_ok, 'credit' => $credit, 'options' => $options, 'dto' => $detail->to_array()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
				$from  = $s['status'];
				$trade = (string) $detail->get('trade_no', '');
				$base  = ['success' => false, 'retryable' => false, 'outcome' => 'rejected', 'effects_allowed' => false, 'receipt_id' => '', 'from' => $from, 'to' => 'processing', 'message' => ''];
				switch ($s['credit']) {
					case 'credited':
						if (true !== $guard_ok) {
							return array_replace($base, ['outcome' => 'stale', 'credit_result' => 'stale']);
						}
						$s['status']           = 'processing';
						$s['gateway_trade_no'] = $trade;
						return array_replace($base, ['success' => true, 'outcome' => 'applied', 'effects_allowed' => true, 'receipt_id' => 'RCPT-1', 'credit_result' => 'credited']);
					case 'already_paid':
						if (null !== $s['race']) {
							$s['status']           = 'processing';
							$s['gateway_trade_no'] = (string) $s['race'];
							$s['detail']           = array_merge($s['detail'], ['trade_no' => (string) $s['race'], 'gateway_trade_no' => (string) $s['race'], 'paid_amount' => 100, 'trade_status' => '1', 'response_code' => '1']);
						}
						return array_replace($base, ['from' => $s['status'], 'credit_result' => 'already_paid']);
					case 'duplicate':
						YSPaymentSettlementPolicy::notify_paid_after_close($order_id, 'payment', $trade, []);
						return array_replace($base, ['credit_result' => 'duplicate']);
					case 'amount_mismatch':
					case 'currency_mismatch':
						if (null !== $s['moved']) {
							// 核心讀到時訂單已換成另一個還在等付款的狀態：回報的 from 是讀到的那一個。
							$s['status']  = (string) $s['moved'];
							$base['from'] = $s['status'];
						}
						$key  = hash('sha256', 'blocked|' . $trade);
						$root = is_array($s['detail'][YSPaymentSettlementPolicy::STATE_KEY] ?? null) ? $s['detail'][YSPaymentSettlementPolicy::STATE_KEY] : [];
						$root['blocked_payment'][$key] = ['reason' => $s['credit'], 'trade_no' => $trade, 'mer_trade_no' => 'YS7TLOCAL', 'amount' => '100.00', 'detected_at' => 1];
						if (true === $s['blocked_notice']) {
							$root['notices']['blocked_payment'][$key] = 1;
						}
						$s['detail'][YSPaymentSettlementPolicy::STATE_KEY] = $root;
						$s['detail']['notes'][] = ['note' => '核心：付款沒有收進訂單（' . $s['credit'] . '）', 'type' => 'warning', 'time' => current_time('mysql')];
						\v108_event('core-blocked');
						return array_replace($base, ['credit_result' => $s['credit']]);
					case 'stale':
						return array_replace($base, ['outcome' => 'stale', 'credit_result' => 'stale']);
					case 'unsupported':
						return array_replace($base, ['credit_result' => 'unsupported']);
					case 'lost':
						return array_replace($base, ['outcome' => 'lost']);
					case 'error':
						return array_replace($base, ['retryable' => true, 'outcome' => 'error']);
					case 'idempotent':
						return array_replace($base, ['success' => true, 'outcome' => 'idempotent']);
					case 'closed_receipt_replay':
						// 照核心：已結束、先前已收過款的訂單收到同一作業的重播（收據在、交易號吻合）：不寫、不通知，只回冪等。
						return array_replace($base, ['success' => true, 'outcome' => 'idempotent', 'to' => $from, 'message' => '已處理的付款作業重播；保留目前關閉狀態', 'closed_receipt_replay' => true]);
					case 'rejected':
						// 照核心：訂單不存在（不帶 credit_result，from 是空字串）。
						return array_replace($base, ['from' => '', 'message' => '訂單不存在']);
					case 'throw':
						throw new \RuntimeException('core credit failed');
					default:
						return $base;
				}
			}
		}
	}

	if (str_starts_with((string) ($GLOBALS['argv'][2] ?? ''), 'closed-receipt-')) {
		/** 已付款後取消、不退款的情境：核心付款明細就是情境的付款明細（核心判斷原付款重送時讀這一份）。 */
		final class YSPaymentDetailStore
		{
			public static function read(int $order_id): ?array
			{
				return 7 === $order_id ? $GLOBALS['v108_state']['detail'] : null;
			}
		}
	}

	if (str_starts_with((string) ($GLOBALS['argv'][2] ?? ''), 'ecpg-bound-')) {
		/** 綁得上目前付款嘗試的站內付情境：已付款訂單有這次付款嘗試的 processing 收據（核心付款明細與收據）。 */
		final class YSPaymentDetailStore
		{
			public static function read(int $order_id): ?array
			{
				return 7 === $order_id ? $GLOBALS['v108_state']['detail'] : null;
			}
		}

		final class YSPaymentEffects
		{
			public const STATE_DONE = 'done';

			public static function receipt_id(int $order_id, string $target, array $detail): string
			{
				unset($detail);
				return 7 === $order_id && 'processing' === $target ? 'RCPT-1' : '';
			}

			public static function receipt(array $detail, string $receipt): array
			{
				unset($detail);
				return 'RCPT-1' === $receipt ? ['target' => 'processing', 'effects' => []] : [];
			}
		}
	}
}

namespace YangSheep\Ecommerce\Services\Order {
	if (str_starts_with((string) ($GLOBALS['argv'][2] ?? ''), 'closed-receipt-')) {
		/** 已付款後取消、不退款：訂單先前已收過款（核心的原付款判斷）。 */
		final class YSOrderRefundEligibility
		{
			public static function original_payment_recorded(object $order): bool
			{
				return 7 === (int) ($order->id ?? 0) && 'LOCAL-TRADE-1' === (string) ($order->gateway_trade_no ?? '');
			}
		}
	}
}

namespace {
	/** 一般綠界通知目前付款嘗試的 mark_paid（同 v082 的替身：pending／offline_payment 成功，其他以訂單狀態拒絕）。 */
	function v108_mark_paid(int $order_id, object $detail, string $source, ?callable $guard, array $options): array
	{
		unset($detail);
		v108_event('mark_paid:' . $source);
		$s     = &$GLOBALS['v108_state'];
		$fresh = (object) ['id' => $order_id, 'status' => $s['status'], 'gateway_id' => $s['gateway'], 'payment_method' => $s['gateway'], 'gateway_trade_no' => $s['gateway_trade_no']];
		// 情境 mark_paid_stale：核心 CAS 判 stale（另一條路剛把同一筆記好）。
		if ((null !== $guard && ! $guard($s['detail'], $fresh)) || true === ($s['mark_paid_stale'] ?? false)) {
			return ['success' => false, 'retryable' => false, 'outcome' => 'stale', 'from' => $s['status']];
		}
		$from = $s['status'];
		if (in_array($from, ['pending', 'offline_payment'], true)) {
			$s['status']           = 'processing';
			$s['gateway_trade_no'] = (string) ($options['columns']['gateway_trade_no'] ?? '');
			v108_event('paid-cas');
			return ['success' => true, 'retryable' => false, 'outcome' => 'won', 'from' => $from, 'to' => 'processing'];
		}
		v108_event('core-refused:' . $from);
		return ['success' => false, 'retryable' => false, 'outcome' => 'rejected', 'from' => $from];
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
			\v108_event('late-probe');
			return 'persisted' === $GLOBALS['v108_state']['late'] ? self::LATE_CALLBACK_PERSISTED : self::LATE_CALLBACK_NOT_LATE;
		}

		public static function historical_paid_notice_claim(object $order, array $detail, array $params, string $merchant_id, string $environment): ?array
		{
			unset($order, $detail, $merchant_id, $environment);
			\v108_event('historical-claim');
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
			return true === $GLOBALS['v108_state']['archived']
				&& 'YS7TLOCAL' === $merchant_trade_no && 100 === $amount && 'LOCAL-MERCHANT' === $merchant_id && 'stage' === $environment;
		}

		public static function callback_claim(object $order, array $detail, string $merchant_trade_no, int $amount, string $merchant_id, string $environment = '', string $action = self::ACTION_SUCCESS): ?array
		{
			\v108_event('claim:' . $action);
			if ('none' === $GLOBALS['v108_state']['dispatch'] || ($detail['mer_trade_no'] ?? '') !== $merchant_trade_no || 100 !== $amount
				|| 'LOCAL-MERCHANT' !== $merchant_id || 'stage' !== $environment) {
				return null;
			}
			return ['gateway_id' => (string) ($order->gateway_id ?? ''), 'merchant_trade_no' => $merchant_trade_no, 'action' => $action];
		}

		public static function callback_guard(array $claim): callable
		{
			return static function (array $detail, ?object $fresh = null) use ($claim): bool {
				\v108_event('guard:' . $claim['action']);
				return ($detail['mer_trade_no'] ?? '') === $claim['merchant_trade_no'] && is_object($fresh);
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
			return ['detail_patch' => $patch, 'columns' => $columns];
		}

		/** 情境 sup：match（身分成立，付款方式＝sup_gateway）或 none。 */
		public static function superseded_credit_claim(object $order, array $detail, string $merchant_trade_no, int $amount, string $merchant_id, string $environment): ?array
		{
			unset($order, $detail);
			\v108_event('sup-claim|' . json_encode([$merchant_trade_no, $amount, $merchant_id, $environment]));
			$s = $GLOBALS['v108_state'];
			if ('none' === $s['sup']) {
				return null;
			}
			return [
				'gateway_id'        => $s['sup_gateway'],
				'merchant_trade_no' => $merchant_trade_no,
				'charged_amount'    => $amount,
				'merchant_id'       => $merchant_id,
				'environment'       => $environment,
				'fields'            => ['ecpay_merchant_trade_no' => $merchant_trade_no, 'payment_method' => $s['sup_gateway']],
			];
		}

		public static function superseded_credit_guard(array $claim): callable
		{
			return static function (array $detail, ?object $fresh = null) use ($claim): bool {
				\v108_event('sup-guard|' . json_encode([$claim['merchant_trade_no'], is_object($fresh) ? $fresh->status : null, $detail['mer_trade_no'] ?? null]));
				return is_object($fresh) && true === $GLOBALS['v108_state']['guard'];
			};
		}

		public static function superseded_credit_spec(array $claim, array $evidence = []): array
		{
			return ['provider' => 'ecpay', 'gateway_id' => $claim['gateway_id'], 'identity' => $claim['merchant_trade_no'], 'currency' => 'TWD', 'retire_keys' => ['ecpay_operation_key'], 'fields' => array_merge($claim['fields'], $evidence)];
		}
	}

	final class EcpayPaymentClient
	{
		public function query_trade(string $merchant_trade_no): array
		{
			\v108_event('query:' . $merchant_trade_no);
			return [
				'success'      => true,
				'mac_verified' => true,
				'message'      => '',
				'data'         => ['MerchantID' => 'LOCAL-MERCHANT', 'MerchantTradeNo' => 'YS7TLOCAL', 'TradeStatus' => '1', 'TradeAmt' => '100', 'TradeNo' => 'LOCAL-TRADE-1'],
			];
		}
	}
}

namespace YangSheep\YSCartEcpay\Ecpg {
	/** 站內付查單替身：成功、憑證是驗章那一組、已付款 100。 */
	final class EcpgClient
	{
		public const OUTCOME_SUCCESS          = 'success';
		public const RTN_PENDING_CONFIRMATION = 10300066;

		public static function parse_result_code($value): ?int
		{
			if (is_int($value)) {
				return $value;
			}
			return is_string($value) && 1 === preg_match('/^-?[0-9]{1,9}$/D', $value) ? (int) $value : null;
		}

		public static function trade_status(array $data): ?string
		{
			$info = is_array($data['OrderInfo'] ?? null) ? $data['OrderInfo'] : [];
			return array_key_exists('TradeStatus', $info) ? (string) $info['TradeStatus'] : null;
		}

		public function query_trade(string $merchant_trade_no): array
		{
			\v108_event('ecpg-query:' . $merchant_trade_no);
			return [
				'outcome'            => self::OUTCOME_SUCCESS,
				'credential_context' => ['merchant_id' => 'LOCAL-MERCHANT', 'environment' => 'stage'],
				'data'               => ['MerchantID' => 'LOCAL-MERCHANT', 'RtnCode' => 1, 'OrderInfo' => ['MerchantTradeNo' => 'YS7TLOCAL', 'TradeAmt' => 100, 'TradeNo' => 'LOCAL-TRADE-1', 'TradeStatus' => '1']],
			];
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger
	{
		public static function error(string $channel, string $message, array $context = []): void
		{
			unset($channel);
			$tag = str_starts_with($message, 'CRITICAL') ? 'log:critical' : 'log:error';
			if (str_contains($message, '可能重複付款')) {
				$tag .= '-possible-duplicate';
			} elseif (str_contains($message, '重複付款')) {
				$tag .= '-duplicate';
			}
			\v108_event($tag . (isset($context['reason']) ? '|' . $context['reason'] : ''));
		}

		public static function warning(string $channel, string $message, array $context = []): void
		{
			unset($channel, $message, $context);
			\v108_event('log:warning');
		}

		public static function info(string $channel, string $message, array $context = []): void
		{
			unset($channel, $message, $context);
			\v108_event('log:info');
		}
	}
}

namespace YangSheep\Ecommerce\Email {
	final class YSEmailManager
	{
		private static ?self $instance = null;

		public static function get_instance(): self
		{
			return self::$instance ??= new self();
		}

		public function get_template(string $key): ?object
		{
			\v108_event('template-check');
			return (object) ['email_key' => $key];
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

	/** expected_status 與目前訂單狀態不同＝CAS 失敗（沒寫入）。寫入的鍵逐一記事件；什麼都沒變記 write-noop。 */
	final class OrderPaymentDetail
	{
		public static function read(int $order_id): ?array
		{
			return 7 === $order_id ? $GLOBALS['v108_state']['detail'] : null;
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
			$s = &$GLOBALS['v108_state'];
			if (null !== $expected_status && $expected_status !== $s['status']) {
				\v108_event('cas-mismatch:' . $expected_status);
				return new FakeDetailWrite(false);
			}
			if (null !== $s['detail_at_mutate']) {
				$s['detail'] = array_merge($s['detail'], $s['detail_at_mutate']);
			}
			$decision = null;
			$before   = $s['detail'];
			$next     = $mutator($s['detail'], 1, $decision);
			if (! is_array($next)) {
				\v108_event('write-aborted');
				return new FakeDetailWrite(false);
			}
			$s['detail'] = $next;
			$flags       = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
			$status      = $expected_status ?? 'none';
			$changed     = false;
			foreach (['ecpay_late_paid' => 'late-record', 'ecpay_ecpg_late_paid' => 'ecpg-late-record', 'notes' => 'notes-write', 'ecpay_paid_after_close' => 'marker-write', 'ecpay_ecpg_paid_after_close' => 'ecpg-marker-write'] as $key => $event) {
				if (($next[$key] ?? null) !== ($before[$key] ?? null)) {
					\v108_event($event . ('notes-write' === $event ? '' : ':' . $status) . '|' . json_encode($next[$key] ?? null, $flags));
					$changed = true;
				}
			}
			if (! $changed) {
				\v108_event('write-noop:' . $status);
			}
			return new FakeDetailWrite(true, $next !== $before);
		}
	}
}

namespace {
	use YangSheep\YSCartEcpay\Api\EcpayPaymentController;
	use YangSheep\YSCartEcpay\Ecpg\EcpgSettlement;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;

	$root = dirname(__DIR__, 2);
	require_once $root . '/src/Support/CheckMacValue.php';
	require_once $root . '/src/Support/EcpayAmount.php';
	require_once $root . '/src/Ecpg/EcpgOrderContext.php';
	require_once $root . '/src/Ecpg/EcpgSettlement.php';
	require_once $root . '/src/Payment/EcpayLatePaidNotify.php';
	require_once $root . '/src/Api/EcpayPaymentController.php';

	if ('--child' === ($argv[1] ?? '')) {
		$scenario  = (string) ($argv[2] ?? '');
		$overrides = v108_scenarios()[$scenario] ?? null;
		$GLOBALS['v108_marker'] = (string) ($argv[3] ?? '');
		if (! is_array($overrides)) {
			v108_event('unknown-scenario');
			exit(3);
		}
		$defaults = [
			'status'           => 'timeout',
			'gateway'          => 'ys_ec_ecpay_atm',
			'gateway_trade_no' => '',
			'customer_id'      => 0,
			'dispatch'         => 'terminal_failed',
			'archived'         => true,
			'late'             => 'not_late',
			'credit'           => 'credited',
			'sup'              => 'match',
			'sup_gateway'      => 'ys_ec_ecpay_credit',
			'guard'            => true,
			'race'             => null,
			'core_notify'      => '',
			'blocked_notice'   => false,
			'detail_at_mutate' => null,
			'bind_card'        => false,
			'moved'            => null,
		];
		$state           = array_merge($defaults, array_diff_key($overrides, ['detail' => true, 'params' => true]));
		$state['detail'] = array_merge([
			'mer_trade_no'         => 'YS7TNEW2',
			'ecpay_charged_amount' => 100,
			'payment_provider'     => 'ecpay',
			'payment_method'       => $state['gateway'],
			'ecpay_merchant_id'    => 'LOCAL-MERCHANT',
			'ecpay_environment'    => 'stage',
		], $overrides['detail'] ?? []);
		if ('refused-closed-replay' === $scenario) {
			// 目前付款嘗試就是這一個送出編號（成功方向綁得上）。
			$state['detail']['mer_trade_no'] = 'YS7TLOCAL';
		}
		$GLOBALS['v108_state'] = $state;

		if (str_starts_with($scenario, 'ecpg-')) {
			$data = [
				'MerchantID' => 'LOCAL-MERCHANT',
				'RtnCode'    => 1,
				'RtnMsg'     => 'Succeeded',
				'OrderInfo'  => ['MerchantTradeNo' => 'YS7TLOCAL', 'TradeNo' => 'LOCAL-TRADE-1', 'TradeAmt' => 100, 'TradeStatus' => '1', 'PaymentType' => 'Credit'],
				'CardInfo'   => ['Gwsr' => 'G-ECPG', 'AuthCode' => '777777', 'Card4No' => '1234', 'Card6No' => '431195'],
			];
			if (true === $state['bind_card']) {
				$data['BindCardID'] = 'BIND-1';
			}
			$order = YangSheep\Ecommerce\Models\YSOrder::find(7);
			if ('ecpg-direct-unbound-closed' === $scenario) {
				// apply() 只把已付款訂單的綁不上交 late_paid()；這裡直接呼叫，證明 attempt_unbound 不交核心入帳。
				$method = new ReflectionMethod(EcpgSettlement::class, 'late_paid');
				$result = $method->invoke(null, $order, $state['detail'], $data, 'YS7TLOCAL', ['merchant_id' => 'LOCAL-MERCHANT', 'environment' => 'stage'], 'LOCAL-TRADE-1', 'ecpg_return', 'attempt_unbound', 100);
			} else {
				$result = EcpgSettlement::apply($order, $data, 'ecpg_return', ['merchant_id' => 'LOCAL-MERCHANT', 'environment' => 'stage']);
			}
			v108_event('result|' . json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
			exit(0);
		}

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
		v108_event('returned-without-response');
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
		$marker = tempnam(sys_get_temp_dir(), 'ys-v108-');
		if (false === $marker) {
			throw new RuntimeException('Unable to allocate event marker.');
		}
		file_put_contents($marker, '');
		$process = proc_open([PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), __FILE__, '--child', $scenario, $marker], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		if (! is_resource($process)) {
			@unlink($marker);
			throw new RuntimeException('Unable to start child process.');
		}
		$stdout = (string) stream_get_contents($pipes[1]);
		$stderr = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exit   = proc_close($process);
		$events = array_values(array_filter(explode("\n", (string) file_get_contents($marker)), static fn(string $line): bool => '' !== $line));
		@unlink($marker);
		$names    = [];
		$payloads = [];
		foreach ($events as $event) {
			$parts   = explode('|', $event, 2);
			$names[] = $parts[0];
			if (isset($parts[1])) {
				$payloads[$parts[0]][] = $parts[1];
			}
		}
		return compact('stdout', 'stderr', 'exit', 'names', 'payloads');
	};

	// 選用：--only=C01,E03 只跑這幾格（格名是標籤的第一個字）。
	$only = str_starts_with((string) ($argv[1] ?? ''), '--only=') ? array_flip(explode(',', substr((string) $argv[1], 7))) : null;

	/** 每格：回覆內容逐字相同、事件名稱的完整順序相同、沒有 stderr、子程序正常結束，另加內容檢查。 */
	$cell = static function (string $label, string $scenario, string $body, array $names, ?callable $extra = null) use ($run, $assert, $only): void {
		if (null !== $only && ! isset($only[strtok($label, ' ')])) {
			return;
		}
		$r  = $run($scenario);
		$ok = $body === $r['stdout'] && $names === $r['names'] && '' === $r['stderr'] && 0 === $r['exit']
			&& (null === $extra || true === $extra($r['payloads']));
		$assert($ok, $label . ($ok ? '' : ' -- ' . json_encode([$r['stdout'], $r['names'], substr($r['stderr'], 0, 400), $r['exit']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
	};
	$json = static fn(?string $raw): mixed => json_decode((string) $raw, true);

	$ok_body  = '1|OK';
	$fail_500 = '0|Persist Failed';
	$head     = ['late-probe', 'query:YS7TLOCAL'];
	$credit   = ['sup-claim', 'sup-guard', 'credit'];
	$ledger   = ['late-probe', 'historical-claim'];
	$closed_marker_tail = static fn(string $status): array => ['policy-notify', 'template-check', 'core-note', 'notes-write', 'marker-write:' . $status, 'log:critical', 'log:error', 'http:200'];
	$open_record_tail   = ['core-note', 'late-record:pending', 'notes-write', 'late-success', 'log:critical', 'http:200'];
	/** 交核心入帳的內容：理由、guard 看到最新一列、規格（管道、送出編號、幣別、回呼證據）、DTO。 */
	$credit_ok = static function (array $p, string $gateway = 'ys_ec_ecpay_credit') use ($json): bool {
		$c = $json($p['credit'][0] ?? null);
		$g = $json($p['sup-guard'][0] ?? null);
		$s = $json($p['sup-claim'][0] ?? null);
		return is_array($c) && 7 === $c['order'] && 'webhook_ecpay_notify_superseded' === $c['reason'] && true === $c['guard'] && [] === $c['options']
			&& 'ecpay' === $c['credit']['provider'] && $gateway === $c['credit']['gateway_id'] && 'YS7TLOCAL' === $c['credit']['identity'] && 'TWD' === $c['credit']['currency']
			&& 'GWSR-1' === ($c['credit']['fields']['gwsr'] ?? null) && 'Credit_CreditCard' === ($c['credit']['fields']['ecpay_payment_type'] ?? null)
			&& 'LOCAL-TRADE-1' === ($c['dto']['trade_no'] ?? null) && 'YS7TLOCAL' === ($c['dto']['mer_trade_no'] ?? null) && 100.0 === (float) ($c['dto']['paid_amount'] ?? 0)
			&& ['YS7TLOCAL', 100, 'LOCAL-MERCHANT', 'stage'] === $s
			&& is_array($g) && 'YS7TLOCAL' === $g[0];
	};
	$no_credit_call = static fn(array $p): bool => ! isset($p['credit']);
	$late_entry     = static function (array $p, string $event, string $kind, string $attempt = 'archived_attempt', string $source = 'ecpay_notify') use ($json): bool {
		$ledger = $json($p[$event][0] ?? null);
		$entry  = is_array($ledger) ? end($ledger) : null;
		return is_array($entry) && 'LOCAL-TRADE-1' === $entry['trade_no'] && 100 === $entry['amount'] && $source === $entry['source']
			&& $attempt === $entry['attempt'] && $kind === $entry['kind'] && 'YS7TLOCAL' === $entry['mer_trade_no'] && is_int($entry['detected_at']);
	};
	$last_note = static function (array $p) use ($json): string {
		$notes = $json($p['notes-write'][0] ?? null);
		$last  = is_array($notes) ? end($notes) : null;
		return is_array($last) ? (string) ($last['note'] ?? '') : '';
	};
	$late_success_once = static fn(array $p): bool => [[7]] === array_map(static fn(string $raw): mixed => json_decode($raw, true), $p['late-success'] ?? []);

	echo "v108 一般綠界通知（已歸檔＋查單）\n";
	$cell('C01 已結束訂單：查單後交核心入帳，ACK；不留記號、不交已結束訂單收款通知', 'closed-credited', $ok_body,
		array_merge($head, $credit, ['log:info', 'http:200']), $credit_ok);
	$cell('C02 訂單還在等另一次付款（pending）：交核心入帳，ACK；不留 open_order 記錄', 'open-credited', $ok_body,
		array_merge($head, $credit, ['log:info', 'http:200']), $credit_ok);
	$cell('C03 訂單還在等另一次付款（offline_payment）：交核心入帳，ACK', 'offline-credited', $ok_body,
		array_merge($head, $credit, ['log:info', 'http:200']), $credit_ok);
	$cell('C04 入帳的是分期付款而綠界落回一次付清：入帳後照一般成功路記分期落空', 'credited-installment', $ok_body,
		array_merge($head, $credit, ['log:info', 'log:error', 'http:200']),
		static fn(array $p): bool => $credit_ok($p, 'ys_ec_ecpay_credit_installment') && '1' === ($json($p['credit'][0])['credit']['fields']['ecpay_installment_fallback'] ?? null));
	$cell('C05 duplicate（已退款、先前收過款）：核心已通知店家，外掛只留記號＋補充說明，不再交已結束訂單收款通知', 'closed-duplicate', $ok_body,
		array_merge($head, $credit, ['policy-notify', 'core-paid-after-close', 'core-note', 'notes-write', 'marker-write:refunded', 'log:critical-duplicate', 'http:200']),
		static fn(array $p): bool => 1 === count($p['policy-notify'] ?? []) && str_contains($last_note($p), '補充說明') && str_contains($last_note($p), 'FIRST-TRADE')
			&& 'archived_attempt' === ($json($p['marker-write:refunded'][0] ?? null)[0]['attempt'] ?? null));
	$cell('C06 金額不符、已結束（核心 blocked 紀錄已認領店家信）：留記號＋補充說明，不寫信沒寄出、不交已結束訂單收款通知', 'closed-amount-mismatch', $ok_body,
		array_merge($head, $credit, ['core-blocked', 'core-note', 'notes-write', 'marker-write:timeout', 'log:critical', 'http:200']),
		static fn(array $p): bool => str_contains($last_note($p), '補充說明') && ! str_contains($last_note($p), '店家通知信沒有寄出') && ! isset($p['policy-notify']));
	$cell('C07 金額不符、已結束（核心有備註但沒認領店家信）：補充說明後面接信沒寄出，記 error', 'closed-amount-unclaimed', $ok_body,
		array_merge($head, $credit, ['core-blocked', 'template-check', 'core-note', 'notes-write', 'marker-write:timeout', 'log:critical', 'log:error', 'http:200']),
		static fn(array $p): bool => str_contains($last_note($p), '補充說明') && str_contains($last_note($p), '店家通知信沒有寄出') && ! isset($p['policy-notify']));
	$cell('C08 幣別不符、已結束：同金額不符', 'closed-currency-mismatch', $ok_body,
		array_merge($head, $credit, ['core-blocked', 'core-note', 'notes-write', 'marker-write:timeout', 'log:critical', 'http:200']),
		static fn(array $p): bool => str_contains($last_note($p), '補充說明') && ! isset($p['policy-notify']));
	$cell('C09 金額不符、還在等付款：留 open_order 記錄＋備註，發晚到付款事件（店家信），ACK', 'open-amount-mismatch', $ok_body,
		array_merge($head, $credit, ['core-blocked'], $open_record_tail),
		static fn(array $p): bool => $late_entry($p, 'late-record:pending', 'open_order') && ['amount_mismatch'] === ($p['log:critical'] ?? null) && $late_success_once($p));
	$cell('C10 幣別不符、還在等付款：同上，原因 currency_mismatch', 'open-currency-mismatch', $ok_body,
		array_merge($head, $credit, ['core-blocked'], $open_record_tail),
		static fn(array $p): bool => $late_entry($p, 'late-record:pending', 'open_order') && ['currency_mismatch'] === ($p['log:critical'] ?? null));
	$cell('C10b 金額不符、核心讀到時訂單已換成 offline_payment：記錄釘核心回報的狀態（不是進來時讀到的 pending）', 'open-mismatch-moved', $ok_body,
		array_merge($head, $credit, ['core-blocked', 'core-note', 'late-record:offline_payment', 'notes-write', 'late-success', 'log:critical', 'http:200']),
		static fn(array $p): bool => $late_entry($p, 'late-record:offline_payment', 'open_order') && ['amount_mismatch'] === ($p['log:critical'] ?? null));
	$cell('C11 核心 stale、已結束：照原本交已結束訂單收款通知、留記號', 'closed-stale', $ok_body,
		array_merge($head, $credit, $closed_marker_tail('timeout')));
	$cell('C12 核心 stale、還在等付款：照原本留 open_order 記錄', 'open-stale', $ok_body,
		array_merge($head, $credit, $open_record_tail),
		static fn(array $p): bool => ['order_open_with_another_attempt'] === ($p['log:critical'] ?? null));
	$cell('C13 核心 unsupported：照原本的處理', 'closed-unsupported', $ok_body,
		array_merge($head, $credit, $closed_marker_tail('timeout')));
	$cell('C14 guard 在最新一列不認（核心 stale）：照原本的處理，guard 收到的是最新一列', 'guard-refuses', $ok_body,
		array_merge($head, $credit, $closed_marker_tail('timeout')),
		static fn(array $p): bool => false === ($json($p['credit'][0] ?? null)['guard'] ?? null) && ['YS7TLOCAL', 'timeout', 'YS7TNEW2'] === $json($p['sup-guard'][0] ?? null));
	foreach (['credit-lost' => 'C15 lost', 'credit-error' => 'C16 error（可重試）', 'credit-throw' => 'C19 核心丟例外'] as $scenario => $label) {
		$cell($label . '：不寫、500，綠界重送', $scenario, $fail_500,
			array_merge($head, $credit, ['log:critical', 'http:500']));
	}
	$cell('C17 冪等成功而沒有 credit_result（核心判同一作業已處理過）：交回原本的處理，交已結束訂單收款通知、留記號，ACK', 'credit-idempotent', $ok_body,
		array_merge($head, $credit, $closed_marker_tail('timeout')),
		static fn(array $p): bool => 1 === count($p['policy-notify'] ?? []) && 'archived_attempt' === ($json($p['marker-write:timeout'][0] ?? null)[0]['attempt'] ?? null));
	$cell('C17b 已付款的銀行轉帳之後取消、不退款（核心回 closed_receipt_replay）：交已結束訂單收款通知、留記號與原付款再次通知的備註，記 info，ACK', 'closed-receipt-replay', $ok_body,
		array_merge($head, $credit, ['policy-notify', 'core-note', 'notes-write', 'marker-write:cancelled', 'log:info', 'http:200']),
		static fn(array $p): bool => 1 === count($p['policy-notify'] ?? []) && str_contains($last_note($p), '同一筆付款的再次通知')
			&& ! str_contains($last_note($p), '店家通知信沒有寄出') && ['LOCAL-TRADE-1', 'archived_attempt'] === array_values(array_intersect_key((array) ($json($p['marker-write:cancelled'][0] ?? null)[0] ?? []), ['trade_no' => 1, 'attempt' => 1])));
	$cell('C17c 同一筆之後的重送：記號已在，走 replay（不查單、不交核心），ACK', 'closed-receipt-resend', $ok_body,
		['late-probe', 'http:200'], $no_credit_call);
	$cell('C18 拒絕而沒有 credit_result（訂單不存在）：不寫，記 warning，回 replay（ACK）', 'credit-rejected', $ok_body,
		array_merge($head, $credit, ['log:warning', 'http:200']));
	$cell('C20 already_paid（另一筆先入帳，訂單列別筆）：重讀後留重複付款記錄＋備註、事件，ACK', 'already-paid-other', $ok_body,
		array_merge($head, $credit, ['core-note', 'late-record:processing', 'notes-write', 'late-success', 'log:critical-duplicate', 'http:200']),
		static fn(array $p): bool => $late_entry($p, 'late-record:processing', 'duplicate'));
	$cell('C21 already_paid（訂單列就是這一筆）：replay，不寫，ACK', 'already-paid-same', $ok_body,
		array_merge($head, $credit, ['http:200']));
	$cell('C22 already_paid 而重讀訂單不是已付款：500', 'already-paid-unpaid', $fail_500,
		array_merge($head, $credit, ['log:critical', 'http:500']));
	$cell('C23 歷史證明不了（claim null）、已結束：不呼叫核心入帳，照原本', 'claim-none', $ok_body,
		array_merge($head, ['sup-claim'], $closed_marker_tail('timeout')), $no_credit_call);
	$cell('C24 歷史證明不了、還在等付款：不呼叫核心入帳，照原本 open_order', 'claim-none-open', $ok_body,
		array_merge($head, ['sup-claim'], $open_record_tail), $no_credit_call);
	$cell('C25 那一次是站內付：一般綠界通知不入帳，照原本', 'claim-ecpg', $ok_body,
		array_merge($head, ['sup-claim'], $closed_marker_tail('timeout')), $no_credit_call);
	$cell('C26 核心沒有 credit_superseded_payment（已結束）：完全照原本', 'nocore-closed', $ok_body,
		array_merge($head, $closed_marker_tail('timeout')));
	$cell('C27 核心沒有 credit_superseded_payment（還在等付款）：完全照原本', 'nocore-open', $ok_body,
		array_merge($head, $open_record_tail));
	$cell('C28 綁不上目前付款嘗試、沒有歸檔、已結束：不交核心入帳（guard 證明不了），照原本留記號', 'unbound-closed', $ok_body,
		array_merge(['late-probe', 'claim:success', 'claim:failure', 'query:YS7TLOCAL'], $closed_marker_tail('timeout')), $no_credit_call);
	$cell('C29 綁不上目前付款嘗試、沒有歸檔、還在等付款：不交核心入帳，照原本 unattributed', 'unbound-open', $ok_body,
		['late-probe', 'claim:success', 'claim:failure', 'query:YS7TLOCAL', 'core-note', 'late-record:pending', 'notes-write', 'late-success', 'log:critical', 'http:200'],
		static fn(array $p): bool => $no_credit_call($p) && $late_entry($p, 'late-record:pending', 'unattributed', 'attempt_unbound'));

	echo "v108 並行\n";
	$cell('P01 入帳 lost 之後重送、訂單已由這一筆入帳：replay（不查單、不呼叫核心），ACK', 'retry-after-credit', $ok_body,
		['late-probe', 'http:200']);
	$cell('P02 第二筆不同的舊付款、讀到時訂單已由第一筆入帳：不呼叫核心，留重複付款記錄', 'second-old-payment', $ok_body,
		array_merge($head, ['core-note', 'late-record:processing', 'notes-write', 'late-success', 'log:critical-duplicate', 'http:200']),
		static fn(array $p): bool => $no_credit_call($p) && $late_entry($p, 'late-record:processing', 'duplicate'));
	$cell('P03 入帳恢復已提交、店家信還沒寄就中斷，同一筆重送：replay 並交核心補寄一次（不查單、不入帳），ACK', 'retry-restored-unsent', $ok_body,
		['late-probe', 'core-restored-notice', 'http:200'],
		static fn(array $p): bool => $no_credit_call($p) && ['7'] === ($p['core-restored-notice'] ?? null));
	$cell('P04 店家信已寄過的重送：replay，不再交核心補寄', 'retry-restored-sent', $ok_body,
		['late-probe', 'http:200']);
	$cell('P05 延遲通知帳本證明的同一筆重送、店家信還沒寄：replay 並交核心補寄一次', 'ledger-retry-restored-unsent', $ok_body,
		array_merge($ledger, ['core-restored-notice', 'log:warning', 'http:200']),
		static fn(array $p): bool => $no_credit_call($p) && ['7'] === ($p['core-restored-notice'] ?? null));

	echo "v108 延遲通知帳本\n";
	$cell('L01 已結束：交核心入帳（不查單），ACK', 'ledger-closed-credited', $ok_body,
		array_merge($ledger, $credit, ['log:info', 'log:warning', 'http:200']), $credit_ok);
	$cell('L02 還在等付款：交核心入帳，ACK', 'ledger-open-credited', $ok_body,
		array_merge($ledger, $credit, ['log:info', 'log:warning', 'http:200']), $credit_ok);
	$cell('L03 金額不符、還在等付款：open_order 記錄（延遲帳本措辭），ACK', 'ledger-open-amount-mismatch', $ok_body,
		array_merge($ledger, $credit, ['core-blocked', 'core-note', 'late-record:pending', 'notes-write', 'late-success', 'log:critical', 'log:warning', 'http:200']),
		static fn(array $p): bool => $late_entry($p, 'late-record:pending', 'open_order') && str_contains($last_note($p), '延遲通知帳本')
			&& ['amount_mismatch'] === ($p['log:critical'] ?? null));
	$cell('L04 核心沒有這支：照原本 open_order 記錄', 'nocore-ledger-open', $ok_body,
		array_merge($ledger, ['core-note', 'late-record:pending', 'notes-write', 'late-success', 'log:critical', 'log:warning', 'http:200']));
	$cell('L05 已付款（訂單列別筆）：不交核心入帳，重複付款記錄', 'ledger-paid-no-credit', $ok_body,
		array_merge($ledger, ['core-note', 'late-record:processing', 'notes-write', 'late-success', 'log:critical-duplicate', 'log:warning', 'http:200']), $no_credit_call);
	$cell('L06 同一筆已記錄的重送：不寫，再發一次晚到付款事件', 'ledger-record-replay', $ok_body,
		array_merge($ledger, ['late-success', 'log:warning', 'http:200']), $late_success_once);

	echo "v108 晚到付款記錄有這一筆就發事件（紀錄落盤但沒拿到 updated 的缺口）\n";
	$cell('N01 重送早退、記錄裡有這一筆：發事件，ACK', 'record-replay-emits', $ok_body,
		['late-probe', 'late-success', 'http:200'], $late_success_once);
	$cell('N02 重送早退、只有已結束訂單的記號：不發', 'marker-replay-silent', $ok_body,
		['late-probe', 'http:200']);
	$cell('N03 寫入當下並行的同一筆已記好（no_op）：發事件', 'nocore-record-concurrent', $ok_body,
		array_merge($head, ['write-noop:pending', 'late-success', 'log:critical', 'http:200']), $late_success_once);
	$cell('N04 目前付款嘗試被核心以已結束拒絕、記錄裡已有這一筆：replay 並發事件', 'refused-closed-replay', $ok_body,
		['late-probe', 'claim:success', 'mark_paid:webhook_ecpay_notify', 'guard:success', 'core-refused:timeout', 'late-success', 'http:200'], $late_success_once);

	echo "v108 站內付\n";
	$ecpg_head   = ['ecpg-query:YS7TLOCAL'];
	$ecpg_result = static fn(array $p, string $status, string $vault = 'skipped', bool $retryable = false): bool
		=> ['status' => $status, 'vault' => $vault, 'retryable' => $retryable] === array_intersect_key((array) $json($p['result'][0] ?? null), ['status' => 1, 'vault' => 1, 'retryable' => 1]);
	$ecpg_credit_ok = static function (array $p) use ($json): bool {
		$c = $json($p['credit'][0] ?? null);
		return is_array($c) && 'webhook_ecpg_return_superseded' === $c['reason'] && true === $c['guard']
			&& 'ys_ec_ecpay_ecpg_credit' === $c['credit']['gateway_id'] && 'YS7TLOCAL' === $c['credit']['identity']
			&& 'G-ECPG' === ($c['credit']['fields']['gwsr'] ?? null) && '777777' === ($c['credit']['fields']['ecpay_auth_code'] ?? null)
			&& 'ecpg_return' === ($c['credit']['fields']['ecpay_ecpg_source'] ?? null) && 'LOCAL-TRADE-1' === ($c['dto']['trade_no'] ?? null);
	};
	$cell('E01 已結束：查單後交核心入帳，回 paid', 'ecpg-closed-credited', '',
		array_merge($ecpg_head, $credit, ['log:info', 'result']),
		static fn(array $p): bool => $ecpg_credit_ok($p) && $ecpg_result($p, 'paid'));
	$cell('E02 還在等付款：交核心入帳，回 paid', 'ecpg-open-credited', '',
		array_merge($ecpg_head, $credit, ['log:info', 'result']),
		static fn(array $p): bool => $ecpg_credit_ok($p) && $ecpg_result($p, 'paid'));
	$cell('E03 入帳的結果帶卡、有會員：照一般成功路存卡（替身沒有核心卡片庫＝vault failed，證明有走存卡）', 'ecpg-credited-card', '',
		array_merge($ecpg_head, $credit, ['log:info', 'result']),
		static fn(array $p): bool => $ecpg_result($p, 'paid', 'failed'));
	$cell('E04 duplicate：核心已通知，留記號＋補充說明，不再交已結束訂單收款通知', 'ecpg-duplicate', '',
		array_merge($ecpg_head, $credit, ['policy-notify', 'core-paid-after-close', 'core-note', 'notes-write', 'ecpg-marker-write:refunded', 'log:critical', 'result']),
		static fn(array $p): bool => 1 === count($p['policy-notify'] ?? []) && str_contains($last_note($p), '補充說明') && $ecpg_result($p, 'paid_after_close'));
	$cell('E05 金額不符、已結束（核心已認領 blocked 店家信）：留記號＋補充說明，不寫信沒寄出', 'ecpg-closed-amount-mismatch', '',
		array_merge($ecpg_head, $credit, ['core-blocked', 'core-note', 'notes-write', 'ecpg-marker-write:timeout', 'log:critical', 'result']),
		static fn(array $p): bool => str_contains($last_note($p), '補充說明') && ! str_contains($last_note($p), '店家通知信沒有寄出') && $ecpg_result($p, 'paid_after_close'));
	$cell('E06 金額不符、還在等付款：open_order 記錄、事件，recorded', 'ecpg-open-amount-mismatch', '',
		array_merge($ecpg_head, $credit, ['core-blocked', 'core-note', 'ecpg-late-record:pending', 'notes-write', 'late-success', 'log:critical', 'result']),
		static fn(array $p): bool => $late_entry($p, 'ecpg-late-record:pending', 'open_order', 'archived_attempt', 'ecpg_return') && $ecpg_result($p, 'recorded'));
	$cell('E06b 金額不符、核心讀到時訂單已換成 offline_payment：記錄釘核心回報的狀態', 'ecpg-open-mismatch-moved', '',
		array_merge($ecpg_head, $credit, ['core-blocked', 'core-note', 'ecpg-late-record:offline_payment', 'notes-write', 'late-success', 'log:critical', 'result']),
		static fn(array $p): bool => $late_entry($p, 'ecpg-late-record:offline_payment', 'open_order', 'archived_attempt', 'ecpg_return') && $ecpg_result($p, 'recorded'));
	$cell('E07 already_paid（訂單列別筆）：重複付款記錄，recorded', 'ecpg-already-paid-other', '',
		array_merge($ecpg_head, $credit, ['core-note', 'ecpg-late-record:processing', 'notes-write', 'late-success', 'log:critical-duplicate', 'result']),
		static fn(array $p): bool => $late_entry($p, 'ecpg-late-record:processing', 'duplicate', 'archived_attempt', 'ecpg_return') && $ecpg_result($p, 'recorded'));
	$cell('E08 already_paid（訂單列就是這一筆、付款明細證明同一筆）：same_payment 記錄，already_paid', 'ecpg-already-paid-same', '',
		array_merge($ecpg_head, $credit, ['ecpg-late-record:processing', 'late-success', 'log:info', 'result']),
		static fn(array $p): bool => $late_entry($p, 'ecpg-late-record:processing', 'same_payment', 'archived_attempt', 'ecpg_return') && $ecpg_result($p, 'already_paid'));
	$cell('E09 already_paid 而重讀不是已付款：persist_failed（可重送）', 'ecpg-already-paid-unpaid', '',
		array_merge($ecpg_head, $credit, ['log:critical', 'result']),
		static fn(array $p): bool => $ecpg_result($p, 'persist_failed', 'skipped', true));
	$cell('E10 核心 stale、已結束：照原本交已結束訂單收款通知、留記號', 'ecpg-stale', '',
		array_merge($ecpg_head, $credit, ['policy-notify', 'template-check', 'core-note', 'notes-write', 'ecpg-marker-write:timeout', 'log:critical', 'log:error', 'result']),
		static fn(array $p): bool => $ecpg_result($p, 'paid_after_close'));
	$cell('E11 lost：persist_failed（可重送）', 'ecpg-lost', '',
		array_merge($ecpg_head, $credit, ['log:critical', 'result']),
		static fn(array $p): bool => $ecpg_result($p, 'persist_failed', 'skipped', true));
	$cell('E11b 冪等成功而沒有 credit_result（核心判同一作業已處理過）：交回原本的處理，交已結束訂單收款通知、留記號，paid_after_close', 'ecpg-idempotent', '',
		array_merge($ecpg_head, $credit, ['policy-notify', 'template-check', 'core-note', 'notes-write', 'ecpg-marker-write:timeout', 'log:critical', 'log:error', 'result']),
		static fn(array $p): bool => 1 === count($p['policy-notify'] ?? []) && $ecpg_result($p, 'paid_after_close'));
	$cell('E11c 拒絕而沒有 credit_result（訂單不存在）：不寫，記 warning，回 recorded（ReturnURL ACK、結果頁不說已付款）', 'ecpg-rejected', '',
		array_merge($ecpg_head, $credit, ['log:warning', 'result']),
		static fn(array $p): bool => $ecpg_result($p, 'recorded'));
	$cell('E12 那一次是一般綠界（不是站內付）：站內付不入帳，照原本', 'ecpg-claim-aio', '',
		array_merge($ecpg_head, ['sup-claim', 'policy-notify', 'template-check', 'core-note', 'notes-write', 'ecpg-marker-write:timeout', 'log:critical', 'log:error', 'result']),
		$no_credit_call);
	$cell('E13 歷史證明不了、還在等付款：不呼叫核心，照原本 open_order', 'ecpg-claim-none', '',
		array_merge($ecpg_head, ['sup-claim', 'core-note', 'ecpg-late-record:pending', 'notes-write', 'late-success', 'log:critical', 'result']),
		static fn(array $p): bool => $no_credit_call($p) && $ecpg_result($p, 'recorded'));
	$cell('E14 核心沒有 credit_superseded_payment：完全照原本', 'ecpg-nocore', '',
		array_merge($ecpg_head, ['policy-notify', 'template-check', 'core-note', 'notes-write', 'ecpg-marker-write:timeout', 'log:critical', 'log:error', 'result']));
	$cell('E15 已付款（訂單列別筆）：不交核心入帳，重複付款記錄', 'ecpg-paid-no-credit', '',
		array_merge($ecpg_head, ['core-note', 'ecpg-late-record:processing', 'notes-write', 'late-success', 'log:critical-duplicate', 'result']),
		$no_credit_call);
	$cell('E16 重送早退、記錄裡有這一筆：不查單、不寫，發事件，recorded', 'ecpg-replay-emits', '',
		['late-success', 'result'],
		static fn(array $p): bool => $late_success_once($p) && $ecpg_result($p, 'recorded'));
	$cell('E17 寫入當下並行的同一筆已記好（no_op，記的是 duplicate）：照它記的結果回，發事件', 'ecpg-nocore-concurrent', '',
		array_merge($ecpg_head, ['write-noop:pending', 'late-success', 'log:critical-duplicate', 'result']),
		static fn(array $p): bool => $late_success_once($p) && $ecpg_result($p, 'recorded'));
	$cell('E18 綁不上（attempt_unbound）的已結束訂單：不交核心入帳', 'ecpg-direct-unbound-closed', '',
		array_merge($ecpg_head, ['policy-notify', 'template-check', 'core-note', 'notes-write', 'ecpg-marker-write:timeout', 'log:critical', 'log:error', 'result']),
		$no_credit_call);
	// 3.0.6：訂單已由這一筆付清（同一筆證明成立、already_paid）時，核心恢復或入帳後還沒寄的店家信交核心補寄（比照一般綠界通知的
	// paid_replay()）；外掛不改訂單。已寄過、或訂單由別筆付清的不交。補寄失敗只記 warning，照樣 ACK。
	$cell('E19 已付款、訂單列就是這一筆、店家信還沒寄：查單、same_payment 記錄、交核心補寄一次，already_paid', 'ecpg-retry-restored-unsent', '',
		array_merge($ecpg_head, ['ecpg-late-record:processing', 'late-success', 'log:info', 'core-restored-notice', 'result']),
		static fn(array $p): bool => $no_credit_call($p) && ['7'] === ($p['core-restored-notice'] ?? null) && $ecpg_result($p, 'already_paid'));
	$cell('E20 同上但店家信已寄過：不交核心補寄', 'ecpg-retry-restored-sent', '',
		array_merge($ecpg_head, ['ecpg-late-record:processing', 'late-success', 'log:info', 'result']),
		static fn(array $p): bool => $ecpg_result($p, 'already_paid'));
	$cell('E21 same_payment 記過的重送早退、店家信還沒寄：不查單、不寫，交核心補寄一次，already_paid', 'ecpg-replay-restored-unsent', '',
		['late-success', 'core-restored-notice', 'result'],
		static fn(array $p): bool => ['7'] === ($p['core-restored-notice'] ?? null) && $ecpg_result($p, 'already_paid'));
	$cell('E22 補寄丟例外：只記 warning，照樣 already_paid（ACK）', 'ecpg-replay-restored-throw', '',
		['late-success', 'core-restored-notice', 'log:warning', 'result'],
		static fn(array $p): bool => $ecpg_result($p, 'already_paid'));
	$cell('E23 重送早退但記的是重複付款（訂單由別筆付清）：不交核心補寄，recorded', 'ecpg-replay-dup-unsent', '',
		['late-success', 'result'],
		static fn(array $p): bool => $ecpg_result($p, 'recorded'));
	$cell('E24 綁得上目前付款嘗試、same_payment 記過的重送早退：交核心補寄一次，already_paid', 'ecpg-bound-replay-unsent', '',
		['claim:success', 'late-success', 'core-restored-notice', 'result'],
		static fn(array $p): bool => ['7'] === ($p['core-restored-notice'] ?? null) && $ecpg_result($p, 'already_paid'));
	$cell('E25 綁得上、已付款的同一筆重送（有收據、不查單），核心以訂單狀態拒絕：同一筆證明成立，交核心補寄一次，already_paid', 'ecpg-bound-refused-unsent', '',
		['claim:success', 'mark_paid:webhook_ecpg_return', 'guard:success', 'core-refused:processing', 'core-restored-notice', 'result'],
		static fn(array $p): bool => ['7'] === ($p['core-restored-notice'] ?? null) && $ecpg_result($p, 'already_paid'));
	$cell('E26 同上但店家信已寄過：不交核心補寄', 'ecpg-bound-refused-sent', '',
		['claim:success', 'mark_paid:webhook_ecpg_return', 'guard:success', 'core-refused:processing', 'result'],
		static fn(array $p): bool => $ecpg_result($p, 'already_paid'));
	$cell('E27 綁得上、核心 CAS 判 stale、同一筆證明成立：交核心補寄一次，already_paid', 'ecpg-bound-stale-unsent', '',
		['claim:success', 'mark_paid:webhook_ecpg_return', 'guard:success', 'core-restored-notice', 'result'],
		static fn(array $p): bool => ['7'] === ($p['core-restored-notice'] ?? null) && $ecpg_result($p, 'already_paid'));

	echo "\nv108 結果：{$pass} 通過，{$fail} 失敗\n";
	exit($fail > 0 ? 1 : 0);
}
