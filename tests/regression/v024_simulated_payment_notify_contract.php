<?php
/**
 * v024 — A signed ECPay simulation callback must never mark an order paid.
 *
 * ECPay sends RtnCode=1 for both real payment success and backend simulation.
 * SimulatePaid=1 is not a funded payment, so acknowledging that callback must
 * not persist the real-paid identity or invoke the paid lifecycle transition.
 *
 * D-0820 (P2-2): a signed AIO notify whose current attempt belongs to the ECPG
 * (站內付) gateway is ACKed with zero writes; ECPG orders are settled only by
 * their own ReturnURL/OrderResultURL callbacks and provider query.
 * D-0821: the same narrow gate covers the AIO payment-info callback.
 * D-0822 (ECPay notify route ungate): the route-off-* scenarios load the real
 * Plugin, register the public routes with every payment method switched off
 * but credentials saved, and call the handler the route registered: an old
 * order's paid notify still settles (a), a bad CheckMacValue is still refused
 * with zero writes (c), and a resend is ACKed without a second transition (e).
 *
 * Run: php tests/regression/v024_simulated_payment_notify_contract.php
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

	function current_time(string $kind): string { return '2026-12-04 16:00:00'; }

	function status_header(int $status): void
	{
		$GLOBALS['ys_ecpay_http_status'] = $status;
	}

	/** D-0822：route-off-* 情境收集 Plugin 註冊的路由（namespace + route → 參數）。 */
	function register_rest_route(string $namespace, string $route, array $args = []): bool
	{
		$GLOBALS['ys_ecpay_routes'][$namespace . $route] = $args;
		return true;
	}
}

namespace YangSheep\Ecommerce\DTOs {
	final class YSPaymentDetailDTO
	{
		private function __construct(public readonly array $fields) {}

		/** @param array<string,mixed> $detail */
		public static function from_legacy_array(array $detail, string $fallback): self
		{
			unset($fallback);
			return new self($detail);
		}
	}
}

namespace YangSheep\Ecommerce\Models {
	final class YSOrder
	{
		public static function forget(int $id): void { unset($id); }
		public static function find(int $id): ?object
		{
			if (7 !== $id) {
				return null;
			}

			// D-0820（P2-2）：ecpg- 開頭的情境是站內付訂單。
			$gateway = str_starts_with((string) ($GLOBALS['ys_ecpay_scenario'] ?? ''), 'ecpg-')
				? 'ys_ec_ecpay_ecpg_credit'
				: 'ys_ec_ecpay_credit';

			return (object) [
				'id'             => 7,
				'status'         => 'pending',
				'paid_at'        => null,
				'gateway_trade_no' => null,
				'total'          => str_starts_with((string) ($GLOBALS['ys_ecpay_scenario'] ?? ''), 'fractional-ledger-') ? '100.49' : '100.00',
				'currency'       => 'TWD',
				'gateway_id'     => $gateway,
				'payment_method' => $gateway,
				'payment_detail' => json_encode([
					'mer_trade_no'       => 'YS7TLOCAL',
					'ecpay_charged_amount' => 100,
				]),
			];
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	final class YSPaymentLifecycleService
	{
		private static function transition(string $kind, int $order_id, object $detail, ?callable $guard, array $options): array
		{
			$current = \YangSheep\YSCartEcpay\Support\OrderPaymentDetail::read($order_id);
			if (null !== $guard && ! $guard($current)) {
				return ['success' => false, 'retryable' => false, 'outcome' => 'stale'];
			}
			$patch = $options['detail_patch'] ?? null;
			$next  = is_callable($patch) ? $patch($current) : $current;
			if (str_starts_with((string) ($GLOBALS['ys_ecpay_scenario'] ?? ''), 'race-')) {
				file_put_contents((string) $GLOBALS['ys_ecpay_marker_path'], 'stale-' . $kind . '|', FILE_APPEND);
				return ['success' => false, 'retryable' => false, 'outcome' => 'stale'];
			}
			// D-0822（e）：同一份通知重送。前一次已經把訂單推成已付款（記號檔裡有 atomic-paid），核心的狀態 CAS
			// 不准再從 processing 轉一次：不可重試的拒絕（與核心 mark_paid 對已付款訂單的回應同形）。
			if ('route-off-replay' === ($GLOBALS['ys_ecpay_scenario'] ?? '')
				&& str_contains((string) file_get_contents((string) $GLOBALS['ys_ecpay_marker_path']), 'atomic-' . $kind . ':')) {
				file_put_contents((string) $GLOBALS['ys_ecpay_marker_path'], 'cas-refused-' . $kind . '|', FILE_APPEND);
				return ['success' => false, 'retryable' => false, 'outcome' => 'rejected', 'from' => 'processing'];
			}
			file_put_contents(
				(string) $GLOBALS['ys_ecpay_marker_path'],
				'atomic-' . $kind . ':' . json_encode([
					'detail' => $next,
					'columns' => $options['columns'] ?? [],
					'reported_paid_amount' => $detail->fields['paid_amount'] ?? null,
				], JSON_PRESERVE_ZERO_FRACTION) . '|',
				FILE_APPEND
			);
			if ('persist-fail' === ($GLOBALS['ys_ecpay_scenario'] ?? '')) {
				return ['success' => false, 'retryable' => true, 'outcome' => 'db_error'];
			}
			return ['success' => true, 'retryable' => false, 'outcome' => 'won'];
		}

		public static function mark_paid(int $order_id, object $detail, string $source, ?callable $guard = null, array $options = []): array
		{
			unset($source);
			return self::transition('paid', $order_id, $detail, $guard, $options);
		}

		public static function mark_failed(int $order_id, object $detail, string $source, string $target = 'failed', ?callable $guard = null, array $options = []): array
		{
			unset($source, $target);
			return self::transition('failed', $order_id, $detail, $guard, $options);
		}

		public static function mark_pending_offline(int $order_id, object $detail, string $source, ?callable $guard = null, array $options = []): array
		{
			unset($source);
			return self::transition('pending-offline', $order_id, $detail, $guard, $options);
		}
	}
}

namespace YangSheep\YSCartEcpay\Payment {
	/** D-0822：Plugin 舊核心路徑（沒有 provider lifecycle）判斷方式開關時用的 id → alias。 */
	final class EcpayPaymentCatalog
	{
		/** @return array<string,string> */
		public static function id_to_alias(): array
		{
			return ['ys_ec_ecpay_credit' => 'credit', 'ys_ec_ecpay_ecpg_credit' => 'ecpg_credit'];
		}
	}

	final class EcpayPaymentAttempt
	{
		/** 測試裡的訂單都沒有店家處理過的付款；真的那一支由 v124、v125 檢查。 */
		public static function payment_handled_by_store( array $detail, mixed $trade_no, string $merchant_trade_no ): bool { return false; }
		public const ACTION_SUCCESS = 'success';
		public const ACTION_FAILURE = 'failure';
		public const ACTION_PAYMENT_INFO = 'payment_info';
		public const LATE_SETTLEMENT_KEY = '_ys_ecpay_late_settlements';
		public const LATE_STATE_PAID_MANUAL = 'paid_manual';
		public const LATE_CALLBACK_NOT_LATE = 'not_late';
		public const LATE_CALLBACK_REJECTED = 'rejected';
		public const LATE_CALLBACK_PERSISTED = 'persisted';
		public const LATE_CALLBACK_ANOMALY_PERSISTED = 'anomaly_persisted';
		public const LATE_CALLBACK_RETRY = 'retry';
		public static function record_historical_callback(object $order, array $params, string $merchant_id, string $environment, string $action): string
		{
			++$GLOBALS['ys_ecpay_late_calls'];
			file_put_contents((string) $GLOBALS['ys_ecpay_marker_path'], 'late-probe|', FILE_APPEND);
			if ('late-success' === ($GLOBALS['ys_ecpay_scenario'] ?? '')) {
				self::persist_notice_receipt($order, $params, $merchant_id, $environment, $action);
				return self::LATE_CALLBACK_PERSISTED;
			}
			if ('late-retry' === ($GLOBALS['ys_ecpay_scenario'] ?? '')) {
				return self::LATE_CALLBACK_RETRY;
			}
			if ('race-late' === ($GLOBALS['ys_ecpay_scenario'] ?? '')
				&& 2 <= (int) ($GLOBALS['ys_ecpay_late_calls'] ?? 0)) {
				self::persist_notice_receipt($order, $params, $merchant_id, $environment, $action);
				return self::LATE_CALLBACK_PERSISTED;
			}
			if ('race-rejected' === ($GLOBALS['ys_ecpay_scenario'] ?? '')
				&& 2 <= (int) ($GLOBALS['ys_ecpay_late_calls'] ?? 0)) {
				return self::LATE_CALLBACK_REJECTED;
			}
			return self::LATE_CALLBACK_NOT_LATE;
		}
		/** Fake durable receipt: only the two already-accepted historical scenarios can create it. */
		private static function persist_notice_receipt(object $order, array $params, string $merchant_id, string $environment, string $action): void
		{
			if (7 !== (int) $order->id || self::ACTION_SUCCESS !== $action || 'LOCAL-MERCHANT' !== $merchant_id || 'stage' !== $environment
				|| 'YS7TLOCAL' !== ($params['MerchantTradeNo'] ?? null) || '100' !== ($params['TradeAmt'] ?? null)
				|| 'LOCAL-TRADE-1' !== ($params['TradeNo'] ?? null) || '1' !== ($params['RtnCode'] ?? null)) { throw new \LogicException('fixture historical identity mismatch'); }
			$key = hash('sha256', 'ecpay|7|YS7TLOCAL');
			$detail = \YangSheep\YSCartEcpay\Support\OrderPaymentDetail::read(7);
			$detail[self::LATE_SETTLEMENT_KEY]['entries'][$key] = [
				'state' => self::LATE_STATE_PAID_MANUAL, 'last_action' => self::ACTION_SUCCESS,
				'last_rtn_code' => '1', 'last_trade_no' => 'LOCAL-TRADE-1', 'amount' => 100,
				'merchant_digest' => hash('sha256', 'LOCAL-MERCHANT'), 'environment' => 'stage',
			];
			$GLOBALS['ys_ecpay_fixture_detail'] = $detail;
		}
		/** Mirrors the notice-claim ABI and rejects any input that was not persisted by the historical fixture. */
		public static function historical_paid_notice_claim(object $order, array $detail, array $params, string $merchant_id, string $environment): ?array
		{
			$key = hash('sha256', 'ecpay|' . (int) $order->id . '|' . (string) ($params['MerchantTradeNo'] ?? ''));
			$entry = $detail[self::LATE_SETTLEMENT_KEY]['entries'][$key] ?? null;
			if (7 !== (int) $order->id || ! is_array($entry) || self::LATE_STATE_PAID_MANUAL !== ($entry['state'] ?? null)
				|| self::ACTION_SUCCESS !== ($entry['last_action'] ?? null) || '1' !== ($entry['last_rtn_code'] ?? null)
				|| '1' !== ($params['RtnCode'] ?? null) || (string) ($params['TradeNo'] ?? '') !== ($entry['last_trade_no'] ?? null)
				|| 1 !== preg_match('/^[1-9][0-9]*$/D', (string) ($params['TradeAmt'] ?? ''))
				|| (int) $params['TradeAmt'] !== ($entry['amount'] ?? null)
				|| hash('sha256', $merchant_id) !== ($entry['merchant_digest'] ?? null) || $environment !== ($entry['environment'] ?? null)) { return null; }
			return ['entry_key' => $key, 'entry' => $entry, 'trade_no' => $entry['last_trade_no'], 'amount' => $entry['amount'], 'duplicate' => false];
		}
		public static function identity_is_discoverable(array $detail, string $mtn): bool
		{
			return ($detail['mer_trade_no'] ?? $detail['ecpay_merchant_trade_no'] ?? '') === $mtn;
		}
		public static function historical_callback_matches(object $order, array $detail, string $mtn, int $amount, string $merchant_id, string $environment): bool
		{
			unset($order, $detail, $mtn, $amount, $merchant_id, $environment);
			return false;
		}
		public static function callback_claim(object $order, array $detail, string $merchant_trade_no, int $amount, string $merchant_id, string $environment = '', string $action = self::ACTION_SUCCESS): ?array
		{
			unset($detail);
			return '' !== $merchant_trade_no && $amount > 0
				? ['gateway_id' => (string) ($order->gateway_id ?? ''), 'merchant_trade_no' => $merchant_trade_no, 'charged_amount' => $amount, 'merchant_id' => $merchant_id, 'environment' => $environment, 'action' => $action, 'scalar_gateway_bound' => true]
				: null;
		}
		public static function callback_guard(array $claim): callable
		{
			return static fn(array $detail): bool => ($detail['mer_trade_no'] ?? '') === ($claim['merchant_trade_no'] ?? '');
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
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger
	{
		public static function error(string $channel, string $message, array $context = []): void
		{
			unset($channel, $message, $context);
		}

		public static function warning(string $channel, string $message, array $context = []): void
		{
			unset($channel, $message, $context);
		}
	}
}

namespace YangSheep\YSCartEcpay\Support {
	final class FakePersistedWrite
	{
		public function __construct(private bool $persisted = true, private string $outcome = 'updated') {}

		public function is_persisted(): bool { return $this->persisted; }
		public function get_outcome(): string { return $this->outcome; }
		public function to_log_context(): array { return []; }
	}

	final class Settings
	{
		/** D-0822：route-off-* 情境——provider 開著、每個付款方式都關、憑證已設。 */
		public static function enabled(): bool { return true; }
		public static function gateway_enabled(string $alias): bool { unset($alias); return false; }
		public static function has_payment_credentials(): bool { return true; }
		/** O-2：物流通知路由只在任一物流憑證已設時註冊；本檔只模擬付款憑證，物流憑證未設（子程序不載物流控制器）。 */
		public static function has_any_logistics_credentials(): bool { return false; }

		/** @return array{merchant_id:string,hash_key:string,hash_iv:string,test_mode:bool} */
		public static function payment_credentials(): array
		{
			return [
				'merchant_id' => 'LOCAL-MERCHANT',
				'hash_key'    => 'local-hash-key',
				'hash_iv'     => 'local-hash-iv',
				'test_mode'   => true,
			];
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

	final class OrderPaymentDetail
	{
		/** @return array<string,mixed> */
		public static function read(int $order_id): array
		{
			unset($order_id);
			if (isset($GLOBALS['ys_ecpay_fixture_detail'])) { return $GLOBALS['ys_ecpay_fixture_detail']; }
			return [
				'mer_trade_no'           => 'YS7TLOCAL',
				'ecpay_charged_amount'    => 100,
				'payment_provider'        => 'ecpay',
				'payment_method'          => 'ys_ec_ecpay_credit',
				'ecpay_merchant_id'       => 'LOCAL-MERCHANT',
				'ecpay_environment'       => 'stage',
			];
		}

		public static function mutate(int $order_id, callable $callback, ?int $max_attempts = null, bool $ambient = true, array $columns = [], ?string $expected_status = null, array $compare_columns = [], array $expected_column_values = []): FakePersistedWrite
		{
			// 晚到付款整合（終審 NOTIFY-FINAL 第 7 節第 8 點）：延遲帳本收下的成功款由 EcpayLatePaidNotify 留記錄與訂單備註（訂單狀態釘 CAS、
			// 不寫訂單欄位）。這種寫入另走這一段：照狀態釘住、存回付款明細，記號檔記 late-record|；付款身分欄位不准改。
			// 其他寫入照舊由下面的 detail-write| 觀察。
			if (null !== $expected_status && in_array($GLOBALS['ys_ecpay_scenario'] ?? '', ['late-success', 'race-late'], true)) {
				$fresh = \YangSheep\Ecommerce\Models\YSOrder::find($order_id);
				if (7 !== $order_id || ! is_object($fresh) || $expected_status !== $fresh->status || [] !== $columns || [] !== $expected_column_values
					|| [] !== $compare_columns) { return new FakePersistedWrite(false, 'aborted'); }
				$current = self::read($order_id); $decision = null;
				$next = $callback($current, 1, $decision, $fresh);
				if (! is_array($next)) { return new FakePersistedWrite(false, 'aborted'); }
				$business = $next; unset($business['notes'], $business['ecpay_late_paid']);
				$original_business = $current; unset($original_business['notes'], $original_business['ecpay_late_paid']);
				if ($business !== $original_business) { throw new \LogicException('late record fixture changed original payment identity'); }
				$GLOBALS['ys_ecpay_fixture_detail'] = $next;
				file_put_contents((string) $GLOBALS['ys_ecpay_marker_path'], 'late-record:' . json_encode([
					'kind'  => $next['ecpay_late_paid'][0]['kind'] ?? null,
					'notes' => count($next['notes'] ?? []),
				]) . '|', FILE_APPEND);
				return new FakePersistedWrite(true, $next === $current ? 'no_op' : 'updated');
			}
			unset($order_id, $max_attempts, $columns, $compare_columns, $expected_column_values);
			file_put_contents((string) $GLOBALS['ys_ecpay_marker_path'], 'detail-write|', FILE_APPEND);
			$callback([]);
			return new FakePersistedWrite('persist-fail' !== ($GLOBALS['ys_ecpay_scenario'] ?? ''));
		}
	}

	/** D-0822：沒有任何物流方式可用（Plugin 不註冊物流路由）。 */
	final class ShippingMethodOperability
	{
		public static function has_operable_method(): bool { return false; }
		public static function is_operable(string $method_id): bool { unset($method_id); return false; }
	}

	final class ScalarColumnWriter
	{
		public static function required_string(string $value): ?string
		{
			return '' === $value ? null : $value;
		}

		/** @param array<string,string> $columns */
		public static function write(int $order_id, array $columns): array
		{
			unset($order_id, $columns);
			file_put_contents((string) $GLOBALS['ys_ecpay_marker_path'], 'scalar-write|', FILE_APPEND);
			return ['state' => 'persisted'];
		}

		/** @param array<string,string> $result */
		public static function is_persisted(array $result): bool
		{
			return 'persisted' === ($result['state'] ?? '');
		}
	}
}

namespace {
	use YangSheep\YSCartEcpay\Api\EcpayPaymentController;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;

	$root = dirname(__DIR__, 2);
	require_once $root . '/src/Support/EcpayAmount.php';
	require_once $root . '/src/Support/CheckMacValue.php';
	require_once $root . '/src/Ecpg/EcpgOrderContext.php';
	require_once $root . '/src/Support/InboundVerification.php';
	// 晚到付款整合（終審 NOTIFY-FINAL 第 7 節第 7、8 點）：延遲帳本收下的成功款與 K-04 交 EcpayLatePaidNotify（判準與 EcpgSettlement 共用）。
	require_once $root . '/src/Ecpg/EcpgSettlement.php';
	require_once $root . '/src/Payment/EcpayLatePaidNotify.php';
	require_once $root . '/src/Api/EcpayPaymentController.php';

	if ('--child' === ($argv[1] ?? '')) {
		$scenario = (string) ($argv[2] ?? '');
		$GLOBALS['ys_ecpay_scenario'] = $scenario;
		$GLOBALS['ys_ecpay_marker_path'] = (string) ($argv[3] ?? '');
		$GLOBALS['ys_ecpay_late_calls'] = 0;

		$params = [
			'MerchantID'      => 'LOCAL-MERCHANT',
			'MerchantTradeNo' => 'YS7TLOCAL',
			'TradeAmt'        => match ($scenario) {
				'malformed-current' => '0',
				'leading-zero-amount', 'payment-info-leading-zero' => '0100',
				'fractional-amount' => '100.5',
				'fractional-ledger-charged-mismatch' => '101',
				// 整合（R3 審件觀察 O-2）：取號通知的零小數也要擋，免得 payment-info 金額誤用 from_core（收 DB DECIMAL 文字）。
				'zero-fraction-amount', 'payment-info-zero-fraction' => '100.00',
				default => '100',
			},
			// 整合：站內付情境（D-0820／D-0821）與金額格式情境取聯集。
			'RtnCode'         => in_array($scenario, ['notify-failed', 'ecpg-failed'], true) ? '0' : ((str_starts_with($scenario, 'payment-info') || 'ecpg-payment-info' === $scenario) ? '2' : '1'),
			'RtnMsg'          => 'signed-raw-bytes' === $scenario ? '  Path C:\\Temp %2F  ' : 'Succeeded',
			'TradeNo'         => 'LOCAL-TRADE-1',
			// ADD3：取號通知帶真的 ATM 子方式，核對綠界原值有沒有跟著取號寫進付款明細（DEV 0.5.14 發現 3）。
			'PaymentType'     => 'payment-info-atm' === $scenario ? 'ATM_LAND' : 'Credit_CreditCard',
			'SimulatePaid'    => 'simulated' === $scenario ? '1' : '0',
		];
		$params['CheckMacValue'] = CheckMacValue::generate(
			$params,
			'local-hash-key',
			'local-hash-iv',
			'sha256'
		);
		if (in_array($scenario, ['invalid-cmv', 'route-off-invalid-cmv'], true)) {
			$params['CheckMacValue'] = 'INVALID';
		}

		// D-0822：每個付款方式都關、憑證已設時，由真的 Plugin 註冊路由，再呼叫該路由登記的 handler。
		if (str_starts_with($scenario, 'route-off-')) {
			$GLOBALS['ys_ecpay_routes'] = [];
			require_once $root . '/src/Plugin.php';
			\YangSheep\YSCartEcpay\Plugin::instance()->register_public_routes();
			$route = $GLOBALS['ys_ecpay_routes']['ys-ecommerce/v1/ecpay/notify'] ?? null;
			if (! is_array($route) || ! is_callable($route['callback'] ?? null)) {
				file_put_contents((string) $GLOBALS['ys_ecpay_marker_path'], 'route-missing|', FILE_APPEND);
				exit(0);
			}
			$guarded = [EcpayPaymentController::class, 'notify_permission'] === ($route['permission_callback'] ?? null);
			file_put_contents((string) $GLOBALS['ys_ecpay_marker_path'], $guarded ? 'route-guarded|' : 'route-unguarded|', FILE_APPEND);
			call_user_func($route['callback'], new WP_REST_Request($params));
			exit(97);
		}

		$controller = new EcpayPaymentController();
		if (str_starts_with($scenario, 'payment-info') || 'ecpg-payment-info' === $scenario) {
			$controller->payment_info(new WP_REST_Request($params));
		} else {
			$controller->notify(new WP_REST_Request($params));
		}
		exit(97);
	}

	$pass = 0;
	$fail = 0;
	$assert = static function (bool $ok, string $label) use (&$pass, &$fail): void {
		if ($ok) {
			++$pass;
			echo "  PASS  {$label}\n";
			return;
		}

		++$fail;
		echo "  FAIL  {$label}\n";
	};

	// D-0822：$shared 給了就沿用同一個記號檔、不清空也不刪（重送情境兩次子程序看得到前一次的寫入）。
	$run = static function (string $scenario, ?string $shared = null): array {
		$marker = $shared ?? tempnam(sys_get_temp_dir(), 'ys-ecpay-notify-');
		if (false === $marker) {
			throw new RuntimeException('Unable to allocate callback marker.');
		}
		if (null === $shared) {
			file_put_contents($marker, '');
		}

		$process = proc_open(
			[PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), __FILE__, '--child', $scenario, $marker],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes
		);
		if (! is_resource($process)) {
			@unlink($marker);
			throw new RuntimeException('Unable to start callback child process.');
		}

		$stdout = stream_get_contents($pipes[1]);
		$stderr = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exit   = proc_close($process);
		$event  = trim((string) file_get_contents($marker));
		if (null === $shared) {
			@unlink($marker);
		}

		return compact('stdout', 'stderr', 'exit', 'event');
	};

	$simulated        = $run('simulated');
	$simulated_replay = $run('simulated');
	$real             = $run('real');
	$ledger_paid      = $run('fractional-ledger-paid');
	$ledger_mismatch  = $run('fractional-ledger-charged-mismatch');
	$signed_raw_bytes = $run('signed-raw-bytes');
	$invalid_cmv      = $run('invalid-cmv');
	$persist_fail     = $run('persist-fail');
	$notify_failed    = $run('notify-failed');
	$payment_info     = $run('payment-info');
	$late_success     = $run('late-success');
	$late_retry       = $run('late-retry');
	$race_late        = $run('race-late');
	$race_not_late    = $run('race-not-late');
	$race_rejected    = $run('race-rejected');
	$malformed_current = $run('malformed-current');
	$ecpg_paid        = $run('ecpg-paid');
	$ecpg_failed      = $run('ecpg-failed');
	$ecpg_payment_info = $run('ecpg-payment-info');
	// D-0822：每個付款方式都關、憑證已設。
	$route_off_paid    = $run('route-off-paid');
	$route_off_bad_cmv = $run('route-off-invalid-cmv');
	$replay_marker     = tempnam(sys_get_temp_dir(), 'ys-ecpay-notify-');
	if (false === $replay_marker) {
		throw new RuntimeException('Unable to allocate replay marker.');
	}
	file_put_contents($replay_marker, '');
	$route_off_first   = $run('route-off-replay', $replay_marker);
	$route_off_second  = $run('route-off-replay', $replay_marker);
	@unlink($replay_marker);
	$leading_zero_amount = $run('leading-zero-amount');
	$fractional_amount = $run('fractional-amount');
	$zero_fraction_amount = $run('zero-fraction-amount');
	$payment_info_leading_zero = $run('payment-info-leading-zero');
	$payment_info_zero_fraction = $run('payment-info-zero-fraction');
	$payment_info_atm = $run('payment-info-atm');

	$assert(
		'' === $simulated['event'],
		'SimulatePaid=1 performs zero payment-detail writes, scalar writes, or lifecycle transitions'
	);
	$assert(
		'1|OK' === $simulated['stdout'] && '' === $simulated['stderr'] && 0 === $simulated['exit'],
		'SimulatePaid=1 returns the byte-exact successful callback ACK'
	);
	$assert(
		'' === $simulated_replay['event']
		&& '1|OK' === $simulated_replay['stdout']
		&& '' === $simulated_replay['stderr']
		&& 0 === $simulated_replay['exit'],
		'Replayed SimulatePaid=1 remains an ACK-only no-op'
	);
	$assert(
		str_contains($real['event'], 'atomic-paid:')
		&& str_contains($real['event'], 'LOCAL-TRADE-1')
		&& ! str_contains($real['event'], 'detail-write|')
		&& ! str_contains($real['event'], 'scalar-write|'),
		'RtnCode=1 with SimulatePaid=0 writes callback detail, scalar TradeNo, and paid lifecycle in one CAS'
	);
	$assert(
		'1|OK' === $real['stdout'] && '' === $real['stderr'] && 0 === $real['exit'],
		'Real paid callback returns the byte-exact successful callback ACK'
	);
	$read_paid_amount = static function (array $result, string $transition): mixed {
		preg_match('/(?:^|\\|)atomic-' . $transition . ':([^|]+)\\|/', $result['event'], $matches);
		$commit = json_decode($matches[1] ?? '', true);
		return $commit['reported_paid_amount'] ?? null;
	};
	$assert(
		100.0 === $read_paid_amount($real, 'paid') && 100.0 === $read_paid_amount($ledger_paid, 'paid')
		&& '1|OK' === $ledger_paid['stdout'] && '' === $ledger_paid['stderr'] && 0 === $ledger_paid['exit'],
		'The signed paid amount reaches Core unchanged for a whole or fractional TWD ledger'
	);
	$assert(
		'0|Amount Mismatch' === $ledger_mismatch['stdout'] && 'late-probe|' === $ledger_mismatch['event']
		&& '' === $ledger_mismatch['stderr'] && 0 === $ledger_mismatch['exit'],
		'An adjacent whole callback cannot replace the different amount issued to ECPay'
	);
	$assert(
		null === $read_paid_amount($notify_failed, 'failed') && null === $read_paid_amount($payment_info, 'pending-offline'),
		'Failure and ATM payment-info callbacks do not report their requested amount as paid'
	);
	$assert(
		str_contains($signed_raw_bytes['event'], 'atomic-paid:')
		&& '1|OK' === $signed_raw_bytes['stdout']
		&& '' === $signed_raw_bytes['stderr']
		&& 0 === $signed_raw_bytes['exit'],
		'CMV verification uses already-unslashed body bytes before domain sanitization'
	);
	$assert(
		'' === $invalid_cmv['event']
		&& '0|Invalid CheckMacValue' === $invalid_cmv['stdout']
		&& '' === $invalid_cmv['stderr']
		&& 0 === $invalid_cmv['exit'],
		'Invalid CheckMacValue is rejected before any lifecycle mutation'
	);
	$assert(
		str_contains($persist_fail['event'], 'atomic-paid:')
		&& '0|Persist Failed' === $persist_fail['stdout']
		&& '' === $persist_fail['stderr']
		&& 0 === $persist_fail['exit'],
		'Real payment persistence failure is non-ACK and never advances lifecycle'
	);
	$assert(
		str_contains($notify_failed['event'], 'atomic-failed:')
		&& '1|OK' === $notify_failed['stdout']
		&& '' === $notify_failed['stderr']
		&& 0 === $notify_failed['exit'],
		'Non-success payment result transitions to failed and ACKs exactly once'
	);
	$assert(
		str_contains($payment_info['event'], 'atomic-pending-offline:')
		&& '1|OK' === $payment_info['stdout']
		&& '' === $payment_info['stderr']
		&& 0 === $payment_info['exit'],
		'ATM payment-info result transitions to pending-offline and ACKs exactly once'
	);
	// ADD3：交給核心的 payment_type 改成核心代碼（atm）後，綠界原值（ATM_LAND）要在取號的同一次 CAS 寫進 ecpay_payment_type，
	// 和付款成功路徑一樣留得住原值（DEV 0.5.14 發現 3）。
	$assert(
		str_contains($payment_info_atm['event'], 'atomic-pending-offline:')
		&& str_contains($payment_info_atm['event'], '"ecpay_payment_type":"ATM_LAND"')
		&& '1|OK' === $payment_info_atm['stdout']
		&& '' === $payment_info_atm['stderr']
		&& 0 === $payment_info_atm['exit'],
		'ATM payment-info keeps the raw ECPay PaymentType (ATM_LAND) as ecpay_payment_type in the same pending-offline CAS'
	);
	// 晚到付款整合（終審 NOTIFY-FINAL 第 7 節第 8 點、O-04）：延遲帳本收下的成功款，訂單還在等另一次付款＝open_order 記錄＋一則訂單備註，
	// 寫好才 ACK；仍不碰目前付款的生命週期。
	$assert(
		'late-probe|late-record:{"kind":"open_order","notes":1}|' === $late_success['event']
		&& '1|OK' === $late_success['stdout']
		&& 0 === $late_success['exit'],
		'A durably recorded late-paid callback leaves one open-order record and note, then ACKs before current lifecycle writes'
	);
	$assert(
		'late-probe|' === $late_retry['event']
		&& '0|Persist Failed' === $late_retry['stdout']
		&& 0 === $late_retry['exit'],
		'Late-callback ledger persistence failure returns HTTP-failure body and never ACKs'
	);
	$assert(
		'late-probe|stale-paid|late-probe|late-record:{"kind":"open_order","notes":1}|' === $race_late['event']
		&& '1|OK' === $race_late['stdout']
		&& 0 === $race_late['exit'],
		'Current-read then rotation-before-lifecycle stale result is reclassified and durably recorded before ACK'
	);
	$assert(
		'late-probe|stale-paid|late-probe|' === $race_not_late['event']
		&& '0|Persist Failed' === $race_not_late['stdout']
		&& 0 === $race_not_late['exit'],
		'Stale current callback with no durable late owner is never acknowledged'
	);
	$assert(
		'late-probe|stale-paid|late-probe|' === $race_rejected['event']
		&& '0|Persist Failed' === $race_rejected['stdout']
		&& 0 === $race_rejected['exit'],
		'Stale current callback with an unpersisted rejection is never acknowledged'
	);
	$assert(
		'late-probe|' === $malformed_current['event']
		&& '0|Amount Mismatch' === $malformed_current['stdout']
		&& '' === $malformed_current['stderr']
		&& 0 === $malformed_current['exit'],
		'Malformed current amount remains under ordinary validation after the late interceptor declines ownership'
	);
	// D-0820（P2-2）：一般通知不准替站內付訂單改狀態，交給站內付自己的回呼與查單。
	$assert(
		'late-probe|' === $ecpg_paid['event']
		&& '1|OK' === $ecpg_paid['stdout']
		&& '' === $ecpg_paid['stderr']
		&& 0 === $ecpg_paid['exit'],
		'Signed AIO paid notify for an ECPG (站內付) order is ACKed with zero writes, never marked paid'
	);
	$assert(
		'late-probe|' === $ecpg_failed['event']
		&& '1|OK' === $ecpg_failed['stdout']
		&& '' === $ecpg_failed['stderr']
		&& 0 === $ecpg_failed['exit'],
		'Signed AIO failure notify for an ECPG (站內付) order is ACKed with zero writes, never marked failed'
	);
	// D-0821：取號通知（/ecpay/payment-info）比照 notify，站內付訂單零寫入、ACK。
	$assert(
		'late-probe|' === $ecpg_payment_info['event']
		&& '1|OK' === $ecpg_payment_info['stdout']
		&& '' === $ecpg_payment_info['stderr']
		&& 0 === $ecpg_payment_info['exit'],
		'Signed AIO payment-info for an ECPG (站內付) order is ACKed with zero writes, never moved to pending-offline'
	);
	// D-0822（ECPay 通知路由解綁）：方式全關、憑證已設，路由仍由 Plugin 註冊、權限檢查照掛，舊單通知照常處理。
	$assert(
		str_starts_with($route_off_paid['event'], 'route-guarded|')
		&& 1 === substr_count($route_off_paid['event'], 'atomic-paid:')
		&& str_contains($route_off_paid['event'], 'LOCAL-TRADE-1')
		&& '1|OK' === $route_off_paid['stdout']
		&& '' === $route_off_paid['stderr']
		&& 0 === $route_off_paid['exit'],
		'(a) every payment method off, credentials saved: the Plugin still registers /ecpay/notify (with its inbound permission) and an old order\'s signed paid notify settles once, 1|OK'
	);
	$assert(
		'route-guarded|' === $route_off_bad_cmv['event']
		&& '0|Invalid CheckMacValue' === $route_off_bad_cmv['stdout']
		&& '' === $route_off_bad_cmv['stderr']
		&& 0 === $route_off_bad_cmv['exit'],
		'(c) every payment method off, credentials saved: a bad CheckMacValue on that route is refused before any write'
	);
	$assert(
		str_starts_with($route_off_first['event'], 'route-guarded|')
		&& 1 === substr_count($route_off_first['event'], 'atomic-paid:')
		&& '1|OK' === $route_off_first['stdout']
		&& 1 === substr_count($route_off_second['event'], 'atomic-paid:')
		&& str_ends_with($route_off_second['event'], 'cas-refused-paid|')
		&& '1|OK' === $route_off_second['stdout']
		&& '' === $route_off_first['stderr'] . $route_off_second['stderr']
		&& 0 === $route_off_first['exit'] + $route_off_second['exit'],
		'(e) every payment method off, credentials saved: the same notify resent → one paid transition, the resend hits the state CAS and is ACKed 1|OK'
	);
	// 驗章通過也不代表金額格式正確：付款通知與取號通知的前導零、小數、零小數都不能被轉型對上建單金額。
	foreach (['leading zero' => $leading_zero_amount, 'fractional' => $fractional_amount, 'zero-fraction' => $zero_fraction_amount, 'payment-info leading zero' => $payment_info_leading_zero, 'payment-info zero-fraction' => $payment_info_zero_fraction] as $label => $result) {
		$assert(
			'late-probe|' === $result['event']
			&& '0|Amount Mismatch' === $result['stdout']
			&& '' === $result['stderr']
			&& 0 === $result['exit'],
			"Signed {$label} TradeAmt is not cast onto the charged amount and never transitions the order"
		);
	}

	echo "\nsimulated payment notify: {$pass} PASS / {$fail} FAIL\n";
	exit($fail > 0 ? 1 : 0);
}
