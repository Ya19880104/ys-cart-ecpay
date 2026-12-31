<?php
/**
 * v085：已結束訂單收到已驗證的付款：一筆款只留一則外掛備註，錢的紀錄（記號、記錄、備註）寫好就 ACK；
 * 店家信沒寄出（核心不認領、範本不存在、核心丟例外、舊核心）照樣 ACK＋後台中央提示。所有 I/O 皆替身。
 *
 * 晚到付款整合（7c35447）後，依終審 NOTIFY-FINAL 第 7 節（CR-1～CR-6）改寫：EcpayLatePaidMerchantAlert 已刪；
 * 站內付走 EcpgSettlement（記號；同一筆交易金額與記號不符＝已記＋CRITICAL＋ACK，O-K1），一般綠界的 K-04（綁得上、核心以
 * 已結束拒絕）與 O-04（延遲帳本收下的成功款）走 EcpayLatePaidNotify 的 record_refused_closed()／record_historical_paid()。
 * 「已結束訂單只有 1 則備註」改成「核心 1 則＋外掛補充 1 則，或外掛完整 1 則」（第 9 點），並加 CR-6 兩格：
 * 「範本不存在 → 1|OK＋提示」、「核心不認領 → 1|OK＋提示」，兩格都不准 500。
 *
 * 模式（argv[1]，v085_mode）：public＝核心有公開的 notify_paid_after_close（生命週期拒絕時也自己通知，同核心 694）；
 * private／missing／wrong_abi＝入口不能用（核心生命週期也不通知），外掛照樣留記號與完整備註、提示、ACK。
 *
 * 具名的期望變更（使用者 12-10：後台全頁提示造成困擾，拿掉）：上面寫的「後台中央提示」不再有。店家信沒寄出時，同一則外掛備註最後面
 * 接一句一般文字的說明（範本不存在／其他原因各一句，期望值手寫在 V085_MAIL_NOTE），log 記一筆 error；原本的 notice_is() 改成
 * mail_note_is()，並要求任何情況都不再呼叫後台提示（替身類別留著當絆線）。檢查名稱裡的 notice 改成 mail_line（對照見提交說明）。
 */
declare(strict_types=1);

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['v085_mode'] = $argv[1] ?? 'public';
	if ( ! in_array( $GLOBALS['v085_mode'], [ 'public', 'private', 'missing', 'wrong_abi' ], true ) ) {
		fwrite( STDERR, "mode must be public|private|missing|wrong_abi\n" );
		exit( 2 );
	}
	$GLOBALS['v085_events']           = [];
	$GLOBALS['v085_core_ctx']         = false;
	$GLOBALS['v085_template_missing'] = false;
	function current_time( string $format ): string { return '2026-12-04 12:00:00'; }
	function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
	function __( string $text, string $domain = '' ): string { return $text; }
	function wp_remote_post( ...$args ) { throw new \RuntimeException( 'unexpected HTTP' ); }
	function wp_mail( ...$args ) { throw new \RuntimeException( 'unexpected mail' ); }
	function status_header( int $status ): void { throw new V085Response( $status ); }
	final class V085Response extends \RuntimeException { public function __construct( public int $status ) { parent::__construct( 'response captured' ); } }
	final class WP_REST_Request {
		public function __construct( private array $params ) {}
		public function get_params(): array { return $this->params; }
		public function get_body_params(): array { return $this->params; }
		public function get_json_params(): array { return []; }
	}
}

namespace YangSheep\Ecommerce\DTOs {
	final class YSPaymentDetailDTO { public static function from_legacy_array( array $detail, string $source ): self { return new self(); } }
}

namespace YangSheep\Ecommerce\Models {
	final class YSOrder { public static array $orders = []; public static function forget( int $id ): void {} public static function find( int $id ): ?object { return self::$orders[$id] ?? null; } }
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static array $logs = [];
		public static function error( ...$args ): void { self::$logs[] = [ 'error', $args ]; }
		public static function warning( ...$args ): void { self::$logs[] = [ 'warning', $args ]; }
		public static function info( ...$args ): void { self::$logs[] = [ 'info', $args ]; }
	}
}

namespace YangSheep\Ecommerce\Email {
	/** 核心範本服務替身：v085_template_missing＝「訂單結束後收到款項」範本被刪掉。 */
	final class YSEmailManager {
		public static function get_instance(): self { return new self(); }
		public function get_template( string $key ): ?object { return ! empty( $GLOBALS['v085_template_missing'] ) ? null : (object) [ 'key' => $key ]; }
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	final class YSPaymentLifecycleService {
		public static int $calls = 0;
		/** 核心生命週期的拒絕分支是否自己通知（核心 694 YSPaymentLifecycleService.php:559-561）；false＝公開入口在、生命週期沒通知。 */
		public static bool $core_notifies = true;
		/** 核心 3.0.7：續約單對不出是哪一期（unverified）或金額不符（amount_mismatch），記成擋下的款，備註與店家信由那一份帶出。'mer'＝同一筆先前只知道商店訂單編號，鍵由它算。 */
		public static ?string $blocks = null; public static bool $blocked_mail = true; public static bool $blocked_by_mer = false;
		public static function mark_paid( int $id, mixed $dto, string $source, callable $guard, array $options = [] ): array {
			++self::$calls;
			$GLOBALS['v085_events'][] = 'mark_paid';
			$row = \YangSheep\Ecommerce\Models\YSOrder::find( $id );
			if ( ! is_object( $row ) || ! $guard( YSPaymentDetailStore::read( $id ) ?? [], $row ) ) {
				return [ 'success' => false, 'retryable' => false, 'outcome' => 'stale' ];
			}
			if ( null !== self::$blocks ) {
				$trade = (string) ( $options['columns']['gateway_trade_no'] ?? '' ); $d = YSPaymentDetailStore::read( $id ); $key = hash( 'sha256', 'blocked|' . ( self::$blocked_by_mer ? $d['mer_trade_no'] : $trade ) );
				if ( ! isset( $d['_ys_payment_settlement']['blocked_payment'][$key] ) ) {
					$d['_ys_payment_settlement']['blocked_payment'][$key] = [ 'reason' => self::$blocks, 'trade_no' => $trade, 'mer_trade_no' => $d['mer_trade_no'], 'amount' => '1290.00', 'detected_at' => 1796385600, 'currency' => 'TWD' ];
					$d['notes'][] = [ 'note' => 'CORE: 沒有收進訂單', 'type' => 'warning', 'time' => '2026-12-04 12:00:00' ];
					if ( self::$blocked_mail ) { $d['_ys_payment_settlement']['notices']['blocked_payment'][$key] = 1796385600; }
					$row->payment_detail = json_encode( $d );
				}
				return [ 'success' => false, 'retryable' => false, 'from' => $row->status, 'outcome' => 'rejected' ];
			}
			if ( self::$core_notifies && 'public' === $GLOBALS['v085_mode'] && in_array( $row->status, YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES, true ) ) {
				YSPaymentSettlementPolicy::core_lifecycle_notify( $id, (string) ( $options['columns']['gateway_trade_no'] ?? '' ) );
			}
			return [ 'success' => false, 'retryable' => false, 'from' => $row->status, 'outcome' => 'rejected' ];
		}
		public static function mark_failed( ...$args ): array { throw new \RuntimeException( 'failure callback must not use paid path' ); }
	}
	final class YSPaymentDetailResult {
		public function __construct( private string $outcome, private mixed $decision = null, private ?array $detail = null ) {}
		public function get_outcome(): string { return $this->outcome; }
		public function get_decision(): mixed { return $this->decision; }
		public function get_detail(): ?array { return $this->detail; }
		public function get_attempts(): int { return 1; }
		public function get_message(): string { return ''; }
	}
	final class YSPaymentDetailStore {
		public const DEFAULT_MAX_ATTEMPTS = 3;
		public static bool $fail = false;
		public static bool $race_status = false;
		/** 寫入前另一條路先留了同一筆交易的站內付記號（金額＝這個值）。 */
		public static ?int $race_marker_amount = null;
		public static function read( int $id ): ?array { return isset( \YangSheep\Ecommerce\Models\YSOrder::$orders[$id] ) ? json_decode( \YangSheep\Ecommerce\Models\YSOrder::$orders[$id]->payment_detail, true ) : null; }
		public static function mutate( int $id, callable $mutator, int $attempts, bool $ambient = true, array $columns = [], ?string $status = null, array $compare = [], array $expected = [] ): YSPaymentDetailResult {
			if ( self::$fail ) { return new YSPaymentDetailResult( 'db_error' ); }
			$row = \YangSheep\Ecommerce\Models\YSOrder::$orders[$id] ?? null;
			if ( ! is_object( $row ) ) { return new YSPaymentDetailResult( 'not_found' ); }
			if ( self::$race_status ) { $row->status = 'processing'; }
			if ( null !== self::$race_marker_amount ) {
				$d = self::read( $id );
				$d['ecpay_ecpg_paid_after_close'][] = [ 'trade_no' => '2609101200001234', 'amount' => self::$race_marker_amount, 'source' => 'ecpg_result', 'detected_at' => 1796385600 ];
				$row->payment_detail = json_encode( $d );
				self::$race_marker_amount = null;
			}
			$old = self::read( $id );
			if ( null !== $status && $status !== $row->status ) { return new YSPaymentDetailResult( 'aborted', 'status_changed' ); }
			$decision = null; $next = $mutator( $old, 1, $decision, $row );
			if ( null === $next ) { return new YSPaymentDetailResult( 'aborted', $decision ); }
			$row->payment_detail = json_encode( $next );
			$GLOBALS['v085_events'][] = 'durable';
			return new YSPaymentDetailResult( $next === $old ? 'no_op' : 'updated', $decision, $next );
		}
	}
	/**
	 * 核心已結束訂單收款通知的替身（照核心 694 Policy 的冪等與寫法）：同一個來源鍵的收款事實已在就回 false、不再寫；否則同一次寫入
	 * 收款事實、核心備註（CORE: 開頭）與通知認領；範本不存在時只寫事實與備註、不認領（:2422、:2431）。
	 * 模式：ok、false（核心放棄，什麼都不寫）、throw、true_without_receipt（回 true 但沒認領）、template_missing、
	 * throw_after_receipt（認領已落盤後寄信丟例外）。
	 */
	trait CoreNoticeStub {
		public const CLOSED_UNPAID_STATUSES = [ 'cancelled', 'failed', 'timeout', 'abnormal', 'trash', 'refunded' ];
		public const TEMPLATE_PAID_AFTER_CLOSE = 'admin_payment_received_after_close';
		public static int $calls = 0; public static int $plugin_calls = 0; public static string $mode = 'ok'; public static array $facts = [];
		public static function core_lifecycle_notify( int $id, string $trade ): void {
			$GLOBALS['v085_core_ctx'] = true;
			try { self::notify_stub( $id, 'payment', $trade, [] ); } catch ( \Throwable $error ) { unset( $error ); } finally { $GLOBALS['v085_core_ctx'] = false; }
		}
		private static function notify_stub( int $id, string $source, string $trade, array $facts ): bool {
			++self::$calls;
			$core = ! empty( $GLOBALS['v085_core_ctx'] );
			if ( ! $core ) { ++self::$plugin_calls; self::$facts = $facts; }
			$GLOBALS['v085_events'][] = $core ? 'notify:core' : 'notify:plugin';
			if ( 'throw' === self::$mode ) { throw new \RuntimeException( 'provider credential MUST NOT escape' ); }
			if ( 'false' === self::$mode ) { return false; }
			if ( 'true_without_receipt' === self::$mode ) { return true; }
			$d   = YSPaymentDetailStore::read( $id ) ?? [];
			$key = hash( 'sha256', $source . '|' . $trade );
			if ( isset( $d['_ys_payment_settlement']['paid_after_close'][$key] ) ) { $GLOBALS['v085_events'][] = 'notify:exists'; return false; }
			$d['_ys_payment_settlement']['paid_after_close'][$key] = [ 'trade_no' => $trade, 'source' => $source ];
			$d['notes'][] = [ 'note' => 'CORE: 訂單結束後收到款項', 'type' => 'warning', 'time' => '2026-12-04 12:00:00' ];
			if ( 'template_missing' !== self::$mode ) { $d['_ys_payment_settlement']['notices']['paid_after_close'][$key] = 1796385600; }
			\YangSheep\Ecommerce\Models\YSOrder::$orders[$id]->payment_detail = json_encode( $d );
			if ( 'throw_after_receipt' === self::$mode ) { throw new \RuntimeException( 'send failure after Core notification claim' ); }
			return 'template_missing' !== self::$mode;
		}
	}
	if ( 'private' === $GLOBALS['v085_mode'] ) {
		final class YSPaymentSettlementPolicy { use CoreNoticeStub; private static function notify_paid_after_close( int $id, string $source, string $trade, array $facts = [] ): bool { return self::notify_stub( $id, $source, $trade, $facts ); } }
	} elseif ( 'wrong_abi' === $GLOBALS['v085_mode'] ) {
		final class YSPaymentSettlementPolicy { use CoreNoticeStub; public static function notify_paid_after_close( string $id ): string { throw new \RuntimeException( 'wrong ABI called' ); } }
	} elseif ( 'missing' === $GLOBALS['v085_mode'] ) {
		final class YSPaymentSettlementPolicy { use CoreNoticeStub; }
	} else {
		final class YSPaymentSettlementPolicy { use CoreNoticeStub; public static function notify_paid_after_close( int $id, string $source, string $trade, array $facts = [] ): bool { return self::notify_stub( $id, $source, $trade, $facts ); } }
	}
}

namespace YangSheep\YSCartEcpay\Admin {
	/** 已拿掉的後台中央提示：外掛不應再呼叫。替身留著當絆線，呼叫就記下，各格要求沒有呼叫（mail_note_is()）。 */
	final class EcpayPaidAfterCloseMailNotice { public static array $records = []; public static function record( int $order_id, string $reason ): bool { self::$records[] = [ $order_id, $reason ]; return true; } }
}

namespace YangSheep\YSCartEcpay\Support {
	final class CheckMacValue { public static function verify( array $p, string $key, string $iv, string $algo ): bool { return 'fixture-signed' === ( $p['CheckMacValue'] ?? null ); } }
	final class Settings { public static function payment_credentials(): array { return [ 'merchant_id' => '3002607', 'hash_key' => 'fixture-key', 'hash_iv' => 'fixture-iv', 'test_mode' => true ]; } }
	final class ProviderMaintenanceLock { public static function reader_lease(): ?object { return (object) [ 'token' => 'fixture-lease' ]; } public static function reader_fence( string $token ): bool { return 'fixture-lease' === $token; } }
	final class InboundVerification { public const INVALID = 'invalid'; public static function rejection( ...$args ): ?string { return null; } public static function error_status( string $limited ): int { return 503; } }
}

namespace YangSheep\YSCartEcpay\Ecpg {
	final class EcpgOrderContext { public const GATEWAY_ID = 'ys_ec_ecpg_credit'; }
	final class EcpgClient {
		public const RTN_PENDING_CONFIRMATION = 100; public const OUTCOME_SUCCESS = 'success';
		public static int $queries = 0;
		public static function parse_result_code( mixed $v ): ?int { return is_int( $v ) ? $v : ( is_string( $v ) && ctype_digit( $v ) ? (int) $v : null ); }
		public static function trade_status( array $data ): ?string { $s = $data['OrderInfo']['TradeStatus'] ?? null; return is_string( $s ) ? $s : null; }
		public function query_trade( string $mtn ): array {
			++self::$queries; $GLOBALS['v085_events'][] = 'ecpg-query';
			return [ 'outcome' => self::OUTCOME_SUCCESS, 'credential_context' => [ 'merchant_id' => '3002607', 'environment' => 'stage' ],
				'data' => [ 'MerchantID' => '3002607', 'RtnCode' => 1, 'OrderInfo' => [ 'MerchantTradeNo' => $mtn, 'TradeNo' => '2609101200001234', 'TradeAmt' => 1290, 'TradeStatus' => '1' ] ] ];
		}
	}
}

namespace YangSheep\YSCartEcpay\Payment {
	final class EcpayPaymentClient { public static int $queries = 0; public function query_trade( string $mtn ): array { ++self::$queries; return [ 'success' => false ]; } }
	final class EcpayPaymentAttempt {
		/** 測試裡的訂單都沒有店家處理過的付款；真的那一支由 v124、v125 檢查。 */
		public static function payment_handled_by_store( array $detail, mixed $trade_no, string $merchant_trade_no ): bool { return false; }
		public const ACTION_SUCCESS = 'success'; public const ACTION_FAILURE = 'failure'; public const ACTION_PAYMENT_INFO = 'payment_info';
		public const LATE_CALLBACK_NOT_LATE = 'not_late'; public const LATE_CALLBACK_RETRY = 'retry'; public const LATE_CALLBACK_REJECTED = 'rejected'; public const LATE_CALLBACK_PERSISTED = 'persisted'; public const LATE_CALLBACK_ANOMALY_PERSISTED = 'anomaly_persisted';
		public const LATE_SETTLEMENT_KEY = '_ys_ecpay_late_settlements'; public const LATE_STATE_PAID_MANUAL = 'paid_manual';
		public static string $historical = 'not_late'; public static bool $claim_allowed = true; public static bool $historical_match = false;
		public static function record_historical_callback( ...$args ): string { return self::$historical; }
		public static function historical_paid_notice_claim( object $order, array $detail, array $params, string $merchant_id, string $environment ): ?array {
			$key = hash( 'sha256', 'ecpay|' . $order->id . '|' . ( $params['MerchantTradeNo'] ?? '' ) );
			$e = $detail[self::LATE_SETTLEMENT_KEY]['entries'][$key] ?? null;
			if ( ! is_array( $e ) || 'paid_manual' !== ( $e['state'] ?? null ) || 'success' !== ( $e['last_action'] ?? null ) || '1' !== ( $e['last_rtn_code'] ?? null )
				|| (int) ( $params['TradeAmt'] ?? 0 ) !== ( $e['amount'] ?? null ) || hash( 'sha256', $merchant_id ) !== ( $e['merchant_digest'] ?? null ) || $environment !== ( $e['environment'] ?? null ) ) { return null; }
			$trade = (string) ( $params['TradeNo'] ?? '' ); $duplicate = false;
			if ( $trade !== ( $e['last_trade_no'] ?? null ) ) {
				$a = $e['anomalies'][$trade] ?? null;
				if ( ! is_array( $a ) || 'divergent_after_paid' !== ( $a['reason'] ?? null ) || 'success' !== ( $a['action'] ?? null ) || $trade !== ( $a['trade_no'] ?? null ) ) { return null; }
				$duplicate = true;
			}
			return [ 'entry_key' => $key, 'entry' => $e, 'trade_no' => $trade, 'amount' => $e['amount'], 'duplicate' => $duplicate ];
		}
		public static function historical_callback_matches( ...$args ): bool { return self::$historical_match; }
		public static function identity_is_discoverable( array $d, string $mtn, int $id = 0 ): bool { return $mtn === ( $d['mer_trade_no'] ?? null ); }
		public static function callback_claim( object $row, array $d, string $mtn, int $amount, string $merchant, string $env, string $action = 'success' ): ?array {
			return self::$claim_allowed && $mtn === ( $d['mer_trade_no'] ?? null ) && 1290 === $amount && '3002607' === $merchant && 'stage' === $env ? [ 'claim' => $d['claim'], 'gateway_id' => $row->payment_method ] : null;
		}
		public static function callback_guard( array $claim ): callable { return static fn ( array $d, ?object $row = null ): bool => is_object( $row ) && ( $d['claim'] ?? null ) === $claim['claim']; }
		public static function callback_detail_patch( ...$args ): callable { return static fn ( array $d ): array => $d; }
		public static function callback_lifecycle_options( array $claim, mixed $patch = null, array $columns = [] ): array { return [ 'columns' => $columns ]; }
	}
}

namespace {
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore as Store;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService as Lifecycle;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentSettlementPolicy as Policy;
	use YangSheep\Ecommerce\Utils\YSLogger;
	use YangSheep\YSCartEcpay\Admin\EcpayPaidAfterCloseMailNotice as Notice;
	use YangSheep\YSCartEcpay\Ecpg\EcpgClient;
	use YangSheep\YSCartEcpay\Ecpg\EcpgSettlement;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt as Attempt;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentClient;
	use YangSheep\YSCartEcpay\Api\EcpayPaymentController;
	$root = dirname( __DIR__, 2 );
	require $root . '/src/Support/DetailWriteOutcome.php';
	require $root . '/src/Support/OrderPaymentDetail.php';
	require $root . '/src/Support/EcpayAmount.php';
	require $root . '/src/Ecpg/EcpgSettlement.php';
	require $root . '/src/Payment/EcpayLatePaidNotify.php';
	require $root . '/src/Api/EcpayPaymentController.php';
	$fail = 0; $count = 0;
	function check( bool $ok, string $name ): void { ++$GLOBALS['count']; if ( $ok ) { echo 'PASS ' . $name . "\n"; return; } ++$GLOBALS['fail']; echo 'FAIL ' . $name . "\n"; }
	const V085_TRADE = '2609101200001234';
	const V085_MARKER_ECPG = 'ecpay_ecpg_paid_after_close';
	const V085_MARKER_AIO = 'ecpay_paid_after_close';
	const V085_RECORD_AIO = 'ecpay_late_paid';
	/** 核心通知的各種結果 => [ 一筆款的備註規則, 店家信沒寄出的原因（null＝寄出了，備註不接說明） ]。CR-6 兩格是 false（核心不認領）與 template_missing。 */
	const V085_CORE_MODES = [
		'false'                => [ 'plugin-full', 'not_notified' ],
		'template_missing'     => [ 'core+supplement', 'template_missing' ],
		'throw'                => [ 'plugin-full', 'not_notified' ],
		'true_without_receipt' => [ 'plugin-full', 'not_notified' ],
		'throw_after_receipt'  => [ 'core+supplement', null ],
	];
	function reset_order( string $status = 'cancelled', array $detail = [], string $method = 'ys_ec_ecpg_credit', ?string $gateway_trade_no = null ): void {
		YSOrder::$orders = [ 85 => (object) [ 'id' => 85, 'status' => $status, 'gateway_id' => 'ecpay', 'payment_method' => $method, 'gateway_trade_no' => $gateway_trade_no, 'total' => '1290', 'paid_at' => null, 'customer_id' => 0,
			'payment_detail' => json_encode( $detail + [ 'mer_trade_no' => 'YS85TABC', 'ecpay_charged_amount' => 1290, 'claim' => 'original', 'foreign' => [ 'keep' => true ] ] ) ] ];
		Store::$fail = Store::$race_status = false; Store::$race_marker_amount = null;
		Policy::$calls = 0; Policy::$plugin_calls = 0; Policy::$mode = 'ok'; Policy::$facts = [];
		Lifecycle::$calls = 0; Lifecycle::$core_notifies = true; Lifecycle::$blocks = null; Lifecycle::$blocked_mail = true; Lifecycle::$blocked_by_mer = false;
		YSLogger::$logs = []; Notice::$records = []; $GLOBALS['v085_events'] = []; $GLOBALS['v085_template_missing'] = false;
		Attempt::$historical = 'not_late'; Attempt::$claim_allowed = true; Attempt::$historical_match = false;
		EcpgClient::$queries = 0; EcpayPaymentClient::$queries = 0;
	}
	function core_mode( string $mode ): void { Policy::$mode = $mode; $GLOBALS['v085_template_missing'] = 'template_missing' === $mode; }
	function ecpg_apply( string $source = 'ecpg_return' ): array {
		$data = [ 'MerchantID' => '3002607', 'RtnCode' => 1, 'OrderInfo' => [ 'MerchantTradeNo' => 'YS85TABC', 'TradeNo' => V085_TRADE, 'TradeAmt' => 1290, 'TradeStatus' => '1' ] ];
		return EcpgSettlement::apply( YSOrder::$orders[85], $data, $source, [ 'merchant_id' => '3002607', 'environment' => 'stage' ] );
	}
	function ecpg_marker( int $amount ): array { return [ V085_MARKER_ECPG => [ [ 'trade_no' => V085_TRADE, 'amount' => $amount, 'source' => 'ecpg_return', 'detected_at' => 1796385600 ] ] ]; }
	function aio_notify( array $changes = [] ): int {
		$p = $changes + [ 'MerchantID' => '3002607', 'MerchantTradeNo' => 'YS85TABC', 'TradeAmt' => '1290', 'TradeNo' => V085_TRADE, 'PaymentType' => 'Credit', 'RtnCode' => '1', 'CheckMacValue' => 'fixture-signed' ];
		try { ( new EcpayPaymentController() )->notify( new WP_REST_Request( $p ) ); }
		catch ( V085Response $r ) { return $r->status; }
		throw new \RuntimeException( 'AIO did not respond' );
	}
	function aio_order( string $status = 'cancelled', bool $historical = false, ?string $gateway_trade_no = null ): void {
		$d = [];
		if ( $historical ) {
			$k = hash( 'sha256', 'ecpay|85|YS85TABC' );
			$d[Attempt::LATE_SETTLEMENT_KEY]['entries'][$k] = [ 'state' => 'paid_manual', 'last_action' => 'success', 'last_rtn_code' => '1', 'last_trade_no' => V085_TRADE, 'amount' => 1290, 'merchant_digest' => hash( 'sha256', '3002607' ), 'environment' => 'stage' ];
		}
		reset_order( $status, $d, 'ys_ec_ecpay_credit', $gateway_trade_no );
		Attempt::$historical = $historical ? 'persisted' : 'not_late';
	}
	function aio_second_paid_order( string $status ): void {
		aio_order( $status, true ); $d = Store::read( 85 ); $k = hash( 'sha256', 'ecpay|85|YS85TABC' );
		$d[Attempt::LATE_SETTLEMENT_KEY]['entries'][$k]['anomalies']['secondtrade'] = [ 'reason' => 'divergent_after_paid', 'action' => 'success', 'trade_no' => 'secondtrade' ];
		YSOrder::$orders[85]->payment_detail = json_encode( $d ); Attempt::$historical = 'anomaly_persisted';
	}
	/** @return list<string> */
	function plugin_notes(): array {
		$out = [];
		foreach ( Store::read( 85 )['notes'] ?? [] as $n ) { $t = (string) ( $n['note'] ?? '' ); if ( ! str_starts_with( $t, 'CORE:' ) ) { $out[] = $t; } }
		return $out;
	}
	function core_notes(): int {
		$c = 0;
		foreach ( Store::read( 85 )['notes'] ?? [] as $n ) { if ( str_starts_with( (string) ( $n['note'] ?? '' ), 'CORE:' ) ) { ++$c; } }
		return $c;
	}
	/** 終審第 7 節第 9 點：一筆款＝核心 1 則＋外掛補充 1 則，或外掛完整 1 則。 */
	function one_payment_notes( string $rule ): bool {
		$p = plugin_notes();
		return match ( $rule ) {
			'core+supplement' => 1 === core_notes() && 1 === count( $p ) && str_starts_with( $p[0], '補充說明（同一筆付款，不是另一筆）' ),
			'plugin-full'     => 0 === core_notes() && 1 === count( $p ) && str_starts_with( $p[0], '訂單已結束後，綠界回報一筆付款成功' ),
		};
	}
	/** 店家信沒寄出時接在外掛備註最後面的說明（手寫）。 */
	const V085_MAIL_NOTE = [
		'template_missing' => '店家通知信沒有寄出：找不到「訂單結束後收到款項」信件範本，請到信件設定補上。',
		'not_notified'     => '店家通知信沒有寄出，請確認 YS CART 版本與信件設定。',
	];
	/**
	 * 具名的期望變更（使用者 12-10）：原本 notice_is() 看後台中央提示記了哪個原因。改成：從不呼叫後台提示；$reason 非 null＝這筆款唯一
	 * 那則外掛備註以該原因的說明結尾、全部備註只出現一次「店家通知信沒有寄出」、log 有一筆帶這個原因的 error；null＝備註與 log 都沒有這句。
	 */
	function mail_note_is( ?string $reason ): bool {
		if ( [] !== Notice::$records ) { return false; }
		$p   = plugin_notes();
		$all = implode( "\n", $p );
		if ( null === $reason ) { return ! str_contains( $all, '店家通知信沒有寄出' ) && ! logged( '店家通知信沒有寄出' ); }
		return 1 === count( $p ) && str_ends_with( $p[0], V085_MAIL_NOTE[ $reason ] ) && 1 === substr_count( $all, '店家通知信沒有寄出' )
			&& logged( '店家通知信沒有寄出' ) && logged( '"reason":"' . $reason . '"' );
	}
	function logged( string $needle ): bool { return str_contains( json_encode( YSLogger::$logs, JSON_UNESCAPED_UNICODE ), $needle ); }
	function ledger( string $key ): array { $l = Store::read( 85 )[$key] ?? []; return is_array( $l ) ? $l : []; }

	if ( 'public' !== $GLOBALS['v085_mode'] ) {
		// 入口不能用（私有、不存在、ABI 不符）：外掛不呼叫、不崩，照樣留記號與外掛完整備註（接店家信沒寄出的說明）、ACK。
		reset_order();
		$r = ecpg_apply();
		check( 'paid_after_close' === $r['status'] && empty( $r['retryable'] ) && one_payment_notes( 'plugin-full' ) && mail_note_is( 'not_notified' ) && 0 === Policy::$calls && 1 === count( ledger( V085_MARKER_ECPG ) ), 'F01_ECPG_closed_success_plugin_full_note_mail_line_ACK_without_core_call' );
		aio_order();
		$code = aio_notify();
		check( 200 === $code && one_payment_notes( 'plugin-full' ) && mail_note_is( 'not_notified' ) && 0 === Policy::$calls && 'current_attempt' === ( ledger( V085_MARKER_AIO )[0]['attempt'] ?? null ), 'F02_AIO_K04_plugin_full_note_mail_line_ACK_without_core_call' );
		aio_order( 'cancelled', true );
		$code = aio_notify();
		check( 200 === $code && one_payment_notes( 'plugin-full' ) && mail_note_is( 'not_notified' ) && 0 === Policy::$calls && 'archived_attempt' === ( ledger( V085_MARKER_AIO )[0]['attempt'] ?? null ), 'F03_AIO_historical_closed_plugin_full_note_mail_line_ACK_without_core_call' );
		check( logged( 'CRITICAL' ) && ! logged( 'wrong ABI' ) && ! logged( 'credential' ), 'F04_fallback_is_critical_without_exception_text' );
		echo 'V085_RESULT ' . $fail . '/' . $count . "\n";
		exit( $fail ? 1 : 0 );
	}

	// ── 站內付（EcpgSettlement::apply 全流程；查單替身回已付款）────────────────────────────
	reset_order();
	$r = ecpg_apply();
	check( 'paid_after_close' === $r['status'] && empty( $r['retryable'] ), 'E01_ECPG_closed_success_ACKs_after_marker' );
	check( one_payment_notes( 'core+supplement' ) && mail_note_is( null ), 'E02_core_noted_means_core_one_plus_plugin_supplement_one' );
	check( [ [ 'trade_no' => V085_TRADE, 'amount' => 1290, 'source' => 'ecpg_return' ] ] === array_map( static fn ( array $e ): array => array_diff_key( $e, [ 'detected_at' => 1 ] ), ledger( V085_MARKER_ECPG ) ), 'E03_marker_records_trade_and_amount' );
	$o = YSOrder::$orders[85];
	check( 'cancelled' === $o->status && null === $o->paid_at && null === $o->gateway_trade_no && 'original' === Store::read( 85 )['claim'] && true === Store::read( 85 )['foreign']['keep'], 'E04_status_identity_and_foreign_detail_unchanged' );
	$calls = Policy::$calls; $queries = EcpgClient::$queries;
	$r = ecpg_apply( 'ecpg_result' );
	check( 'paid_after_close' === $r['status'] && one_payment_notes( 'core+supplement' ) && $calls === Policy::$calls && $queries === EcpgClient::$queries && 1 === count( ledger( V085_MARKER_ECPG ) ), 'E05_replay_ACKs_without_requery_renotify_or_second_note' );
	foreach ( V085_CORE_MODES as $mode => [ $rule, $reason ] ) {
		reset_order(); core_mode( $mode );
		$r = ecpg_apply();
		check( 'paid_after_close' === $r['status'] && empty( $r['retryable'] ) && one_payment_notes( $rule ) && mail_note_is( $reason ) && ! logged( 'credential' ), 'E06_core_' . $mode . '_still_ACKs_with_one_note_and_mail_line' );
	}
	reset_order(); Store::$fail = true;
	$r = ecpg_apply();
	check( 'persist_failed' === $r['status'] && true === $r['retryable'] && [] === plugin_notes() && [] === ledger( V085_MARKER_ECPG ) && mail_note_is( null ), 'E07_marker_not_durable_is_the_only_retry' );
	Store::$fail = false;
	$r = ecpg_apply( 'ecpg_result' );
	check( 'paid_after_close' === $r['status'] && one_payment_notes( 'core+supplement' ) && 1 === count( ledger( V085_MARKER_ECPG ) ) && mail_note_is( null ), 'E08_retry_after_durable_failure_converges_to_one_supplement' );
	reset_order(); Store::$race_status = true;
	$r = ecpg_apply();
	check( 'persist_failed' === $r['status'] && true === $r['retryable'] && [] === plugin_notes() && [] === ledger( V085_MARKER_ECPG ), 'E09_status_CAS_race_rejects_marker_and_note' );
	reset_order( 'cancelled', ecpg_marker( 100 ) );
	$r = ecpg_apply();
	check( 'paid_after_close' === $r['status'] && empty( $r['retryable'] ) && logged( '金額與記號不符' ) && [] === plugin_notes() && 0 === Policy::$calls && 0 === EcpgClient::$queries && 100 === ledger( V085_MARKER_ECPG )[0]['amount'], 'E10_same_trade_other_amount_marker_is_recorded_CRITICAL_and_ACK' );
	reset_order( 'cancelled', ecpg_marker( 1290 ) );
	$r = ecpg_apply( 'ecpg_result' );
	check( 'paid_after_close' === $r['status'] && ! logged( '金額與記號不符' ) && [] === plugin_notes() && 0 === Policy::$calls && 0 === EcpgClient::$queries, 'E11_old_marker_replay_ACKs_without_renotify_or_requery' );
	reset_order(); Store::$race_marker_amount = 100;
	$r = ecpg_apply();
	check( 'paid_after_close' === $r['status'] && logged( '金額與記號不符' ) && [] === plugin_notes() && mail_note_is( null ) && 1 === count( ledger( V085_MARKER_ECPG ) ) && 100 === ledger( V085_MARKER_ECPG )[0]['amount'], 'E12_concurrent_marker_other_amount_in_CAS_is_CRITICAL_and_ACK' );
	reset_order(); Store::$race_marker_amount = 1290;
	$r = ecpg_apply();
	check( 'paid_after_close' === $r['status'] && ! logged( '金額與記號不符' ) && [] === plugin_notes() && 1 === count( ledger( V085_MARKER_ECPG ) ), 'E13_concurrent_same_marker_adds_nothing' );
	reset_order( 'cancelled', ecpg_marker( 100 ) ); Attempt::$historical_match = true;
	$r = ecpg_apply();
	check( 'paid_after_close' === $r['status'] && logged( '金額與記號不符' ) && 0 === EcpgClient::$queries && 0 === Policy::$calls && [] === plugin_notes(), 'E14_archived_attempt_marker_other_amount_is_CRITICAL_and_ACK' );
	reset_order(); Attempt::$historical_match = true;
	$r = ecpg_apply();
	check( 'paid_after_close' === $r['status'] && one_payment_notes( 'core+supplement' ) && 1 === Policy::$plugin_calls && 1 === EcpgClient::$queries && mail_note_is( null ), 'E15_archived_attempt_closed_success_one_payment_one_supplement' );
	// 這一次的金額不明時不拿來和記號比：回呼沒帶 TradeAmt／Amount（讀成 0），或呼叫端沒有建單金額（null）。比了會誤記「金額與記號不符」。
	reset_order( 'cancelled', ecpg_marker( 100 ) ); Attempt::$historical_match = true;
	$data = [ 'MerchantID' => '3002607', 'RtnCode' => 1, 'OrderInfo' => [ 'MerchantTradeNo' => 'YS85TABC', 'TradeNo' => V085_TRADE, 'TradeStatus' => '1' ] ];
	$r = EcpgSettlement::apply( YSOrder::$orders[85], $data, 'ecpg_return', [ 'merchant_id' => '3002607', 'environment' => 'stage' ] );
	check( 'paid_after_close' === $r['status'] && empty( $r['retryable'] ) && ! logged( '金額與記號不符' ) && 0 === EcpgClient::$queries && 0 === Policy::$calls && [] === plugin_notes() && 100 === ledger( V085_MARKER_ECPG )[0]['amount'], 'E16_marker_replay_without_reported_amount_is_not_compared' );
	reset_order( 'processing', ecpg_marker( 100 ) ); Attempt::$claim_allowed = false;
	$r = ecpg_apply();
	check( in_array( $r['status'], [ 'paid_after_close', 'already_paid' ], true ) && ! logged( '金額與記號不符' ) && 0 === EcpgClient::$queries && 0 === Policy::$calls && [] === plugin_notes() && 100 === ledger( V085_MARKER_ECPG )[0]['amount'], 'E17_unbound_paid_order_marker_without_expected_amount_is_not_compared' );

	// ── 一般綠界 K-04：綁得上目前付款嘗試、核心以已結束拒絕 ─────────────────────────────
	aio_order();
	check( 200 === aio_notify(), 'A01_K04_closed_refusal_ACKs_after_marker' );
	check( one_payment_notes( 'core+supplement' ) && mail_note_is( null ), 'A02_K04_core_one_plus_plugin_supplement_one' );
	$m = ledger( V085_MARKER_AIO );
	check( 1 === count( $m ) && V085_TRADE === $m[0]['trade_no'] && 1290 === $m[0]['amount'] && 'current_attempt' === $m[0]['attempt'] && 'ecpay_notify' === $m[0]['source'], 'A03_K04_marker_is_current_attempt' );
	check( 1 === Policy::$plugin_calls && [ 'trade_no', 'mer_trade_no', 'paid_amount', 'paid_amount_raw' ] === array_keys( Policy::$facts ) && '1290' === Policy::$facts['paid_amount'] && 1 === count( Store::read( 85 )['_ys_payment_settlement']['paid_after_close'] ), 'A04_K04_core_notice_is_idempotent_with_bounded_facts' );
	$plugin_calls = Policy::$plugin_calls;
	check( 200 === aio_notify() && one_payment_notes( 'core+supplement' ) && $plugin_calls === Policy::$plugin_calls && 1 === count( ledger( V085_MARKER_AIO ) ), 'A05_K04_replay_ACKs_without_renotify_or_second_note' );
	aio_order(); Lifecycle::$core_notifies = false;
	check( 200 === aio_notify() && one_payment_notes( 'core+supplement' ) && 1 === Policy::$plugin_calls && mail_note_is( null ), 'A06_K04_plugin_core_notice_covers_silent_lifecycle' );
	foreach ( V085_CORE_MODES as $mode => [ $rule, $reason ] ) {
		aio_order(); core_mode( $mode );
		check( 200 === aio_notify() && one_payment_notes( $rule ) && mail_note_is( $reason ) && 1 === count( ledger( V085_MARKER_AIO ) ) && ! logged( 'credential' ), 'A07_K04_core_' . $mode . '_is_1_OK_with_one_note_and_mail_line' );
	}
	aio_order(); Store::$fail = true;
	check( 500 === aio_notify() && [] === plugin_notes() && [] === ledger( V085_MARKER_AIO ) && mail_note_is( null ), 'A08_K04_marker_not_durable_is_500' );
	Store::$fail = false;
	check( 200 === aio_notify() && one_payment_notes( 'core+supplement' ) && 1 === count( ledger( V085_MARKER_AIO ) ), 'A09_K04_retry_converges_to_one_supplement' );
	aio_order(); Store::$race_status = true;
	check( 500 === aio_notify() && [] === plugin_notes() && [] === ledger( V085_MARKER_AIO ), 'A10_K04_status_CAS_race_is_500_without_note' );
	foreach ( [ 'bad_signature' => 400, 'bad_amount' => 400, 'foreign_claim' => 500, 'simulated' => 200 ] as $case => $expected ) {
		aio_order();
		$p = match ( $case ) { 'bad_signature' => [ 'CheckMacValue' => 'invalid' ], 'bad_amount' => [ 'TradeAmt' => '1' ], 'simulated' => [ 'SimulatePaid' => '1' ], default => [] };
		if ( 'foreign_claim' === $case ) { Attempt::$claim_allowed = false; }
		$code = aio_notify( $p );
		check( $expected === $code && 0 === Policy::$calls && [] === ( Store::read( 85 )['notes'] ?? [] ) && [] === ledger( V085_MARKER_AIO ) && mail_note_is( null ), 'A11_' . $case . '_never_records_or_notifies' );
	}
	aio_order( 'refunded', false, 'firsttrade' );
	check( 200 === aio_notify() && 1 === count( plugin_notes() ) && str_contains( plugin_notes()[0], '請到綠界後台人工退款' ) && logged( '重複付款' ), 'A12_K04_refunded_paid_by_other_trade_is_certain_duplicate' );
	aio_order( 'cancelled', false, 'firsttrade' );
	check( 200 === aio_notify() && 1 === count( plugin_notes() ) && ! str_contains( plugin_notes()[0], '人工退款' ) && ! logged( '重複付款' ), 'A13_K04_cancelled_never_claims_duplicate_refund' );
	// K-04 入口只收已結束狀態、有交易編號、正整數金額（控制器在這之前已擋 TradeNo 空與金額不符）；其他一律 unapplied、零寫入、不通知。
	foreach ( [ 'empty_trade' => [ 'cancelled', '', 1290 ], 'zero_amount' => [ 'cancelled', V085_TRADE, 0 ], 'open_order' => [ 'pending', V085_TRADE, 1290 ] ] as $case => [ $from, $trade, $amount ] ) {
		aio_order( $from );
		$outcome = \YangSheep\YSCartEcpay\Payment\EcpayLatePaidNotify::record_refused_closed( YSOrder::$orders[85], $from, [ 'MerchantTradeNo' => 'YS85TABC' ], $trade, $amount );
		check( 'unapplied' === $outcome && 0 === Policy::$calls && [] === ( Store::read( 85 )['notes'] ?? [] ) && [] === ledger( V085_MARKER_AIO ) && logged( 'CRITICAL' ), 'A14_K04_entry_' . $case . '_is_unapplied_without_writes' );
	}

	// ── 一般綠界 O-04：延遲帳本收下、已證明的成功款 ─────────────────────────────────────
	aio_order( 'pending', true );
	$r1 = aio_notify(); $rec = ledger( V085_RECORD_AIO );
	check( 200 === $r1 && 1 === count( $rec ) && 'open_order' === $rec[0]['kind'] && 'archived_attempt' === $rec[0]['attempt'] && 1 === count( plugin_notes() ) && str_starts_with( plugin_notes()[0], '綠界回報前一次付款嘗試付款成功' ) && 0 === Policy::$calls && 'pending' === YSOrder::$orders[85]->status && logged( 'CRITICAL' ), 'H01_historical_open_order_record_note_and_CRITICAL' );
	check( 200 === aio_notify() && 1 === count( plugin_notes() ) && 1 === count( ledger( V085_RECORD_AIO ) ), 'H02_historical_replay_note_deduped' );
	aio_order( 'cancelled', true );
	$m_ok = 200 === aio_notify(); $m = ledger( V085_MARKER_AIO );
	check( $m_ok && 1 === count( $m ) && 'archived_attempt' === $m[0]['attempt'] && one_payment_notes( 'core+supplement' ) && 1 === Policy::$plugin_calls && mail_note_is( null ), 'H03_historical_closed_uses_core_notice_and_one_supplement' );
	aio_order( 'cancelled', true ); core_mode( 'false' );
	check( 200 === aio_notify() && one_payment_notes( 'plugin-full' ) && mail_note_is( 'not_notified' ), 'H04_historical_closed_core_not_claimed_is_1_OK_with_mail_line' );
	aio_order( 'processing', true, 'firsttrade' );
	$rec_ok = 200 === aio_notify(); $rec = ledger( V085_RECORD_AIO );
	check( $rec_ok && 'duplicate' === ( $rec[0]['kind'] ?? null ) && 1 === count( plugin_notes() ) && str_starts_with( plugin_notes()[0], '訂單已由另一筆付款付清後' ) && logged( '重複付款' ) && 0 === Policy::$calls, 'H05_historical_paid_by_other_trade_is_duplicate_record' );
	aio_order( 'processing', true, V085_TRADE );
	check( 200 === aio_notify() && [] === plugin_notes() && [] === ledger( V085_RECORD_AIO ), 'H06_historical_same_trade_on_paid_order_is_replay' );
	aio_order( 'processing', true );
	$rec_ok = 200 === aio_notify(); $rec = ledger( V085_RECORD_AIO );
	check( $rec_ok && 'possible_duplicate' === ( $rec[0]['kind'] ?? null ) && 1 === count( plugin_notes() ), 'H07_historical_paid_unknown_payer_is_possible_duplicate' );
	aio_second_paid_order( 'cancelled' );
	$before = Store::read( 85 )[Attempt::LATE_SETTLEMENT_KEY];
	$m_ok = 200 === aio_notify( [ 'TradeNo' => 'secondtrade' ] ); $m = ledger( V085_MARKER_AIO );
	check( $m_ok && 'secondtrade' === ( $m[0]['trade_no'] ?? null ) && 'archived_attempt' === ( $m[0]['attempt'] ?? null ) && 1 === Policy::$plugin_calls && one_payment_notes( 'core+supplement' ), 'H08_second_historical_trade_on_closed_order_one_payment_one_supplement' );
	check( $before === Store::read( 85 )[Attempt::LATE_SETTLEMENT_KEY] && 'cancelled' === YSOrder::$orders[85]->status, 'H09_second_historical_trade_never_rewrites_ledger_or_status' );
	check( 200 === aio_notify( [ 'TradeNo' => 'secondtrade' ] ) && 1 === Policy::$plugin_calls && one_payment_notes( 'core+supplement' ) && 1 === count( ledger( V085_MARKER_AIO ) ), 'H09b_second_historical_trade_replay_without_renotify_or_second_note' );
	aio_second_paid_order( 'cancelled' ); core_mode( 'false' );
	check( 200 === aio_notify( [ 'TradeNo' => 'secondtrade' ] ) && one_payment_notes( 'plugin-full' ) && mail_note_is( 'not_notified' ), 'H09c_second_historical_trade_core_not_claimed_is_1_OK_with_mail_line' );
	aio_second_paid_order( 'pending' );
	$rec_ok = 200 === aio_notify( [ 'TradeNo' => 'secondtrade' ] ); $rec = ledger( V085_RECORD_AIO );
	check( $rec_ok && 'secondtrade' === ( $rec[0]['trade_no'] ?? null ) && 'open_order' === ( $rec[0]['kind'] ?? null ) && 1 === count( plugin_notes() ) && 0 === Policy::$calls && 'pending' === YSOrder::$orders[85]->status, 'H09d_second_historical_trade_on_open_order_is_open_order_record' );
	aio_order( 'pending', true ); Attempt::$historical = 'anomaly_persisted';
	check( 200 === aio_notify( [ 'TradeNo' => 'unprovedtrade' ] ) && 0 === Policy::$calls && [] === ( Store::read( 85 )['notes'] ?? [] ) && [] === ledger( V085_RECORD_AIO ), 'H10_unproved_historical_anomaly_is_not_verified_payment' );
	aio_order( 'pending', true );
	$d = Store::read( 85 ); $k = hash( 'sha256', 'ecpay|85|YS85TABC' ); $d[Attempt::LATE_SETTLEMENT_KEY]['entries'][$k]['last_trade_no'] = 'other'; YSOrder::$orders[85]->payment_detail = json_encode( $d );
	check( 500 === aio_notify() && 0 === Policy::$calls && [] === ( Store::read( 85 )['notes'] ?? [] ), 'H11_historical_changed_proof_is_500_without_note' );
	aio_order( 'pending', true ); Store::$fail = true;
	check( 500 === aio_notify() && [] === ( Store::read( 85 )['notes'] ?? [] ) && [] === ledger( V085_RECORD_AIO ), 'H12_historical_record_not_durable_is_500' );
	Store::$fail = false;
	check( 200 === aio_notify() && 1 === count( plugin_notes() ) && 1 === count( ledger( V085_RECORD_AIO ) ), 'H13_historical_retry_converges_to_one_note' );
	check( ! str_contains( json_encode( YSOrder::$orders[85] ), 'CheckMacValue' ) && ! logged( 'fixture-key' ), 'H14_no_raw_payload_or_credentials_persisted_or_logged' );

	// ── 只寫確定的事實：K-04 與延遲帳本兩條路沒有查單，備註與 log 不寫「查單」；站內付有查單，照舊寫 ──────────────
	$no_query = static fn ( string $needle ): bool => 1 === count( plugin_notes() ) && str_contains( plugin_notes()[0], '已驗證檢查碼' ) && str_contains( plugin_notes()[0], $needle )
		&& ! str_contains( plugin_notes()[0], '查單' ) && ! logged( '查單' ) && 0 === EcpayPaymentClient::$queries;
	aio_order(); core_mode( 'false' );
	check( 200 === aio_notify() && $no_query( '目前的付款嘗試相符' ) && mail_note_is( 'not_notified' ), 'K1a_K04_full_note_and_logs_name_signature_and_current_attempt_not_query' );
	aio_order();
	check( 200 === aio_notify() && $no_query( '目前的付款嘗試相符' ) && one_payment_notes( 'core+supplement' ), 'K1b_K04_supplement_names_signature_and_current_attempt_not_query' );
	aio_order( 'cancelled', true ); core_mode( 'false' );
	check( 200 === aio_notify() && $no_query( '延遲通知帳本收下的前一次付款嘗試記錄相符' ) && mail_note_is( 'not_notified' ), 'K1c_historical_closed_note_and_logs_name_late_ledger_not_query' );
	aio_order( 'pending', true );
	check( 200 === aio_notify() && $no_query( '延遲通知帳本收下的前一次付款嘗試記錄相符' ) && logged( 'CRITICAL' ), 'K1d_historical_open_order_note_and_CRITICAL_name_late_ledger_not_query' );
	aio_order( 'processing', true, 'firsttrade' );
	check( 200 === aio_notify() && $no_query( '延遲通知帳本收下的前一次付款嘗試記錄相符' ) && logged( '重複付款' ), 'K1e_historical_duplicate_note_and_CRITICAL_name_late_ledger_not_query' );
	reset_order(); core_mode( 'false' );
	$r = ecpg_apply();
	check( 'paid_after_close' === $r['status'] && 1 === EcpgClient::$queries && 1 === count( plugin_notes() ) && str_contains( plugin_notes()[0], '已向綠界查單確認' ) && ! str_contains( plugin_notes()[0], '已驗證檢查碼' ), 'K1f_ECPG_queried_path_note_still_says_query_confirmed' );

	// ── 續約單收到款、核心對不出是哪一期：核心記成擋下的款（一則備註、一封店家信），外掛不另外再記、不多一則 ──────────
	$only_core = static fn (): bool => 1 === core_notes() && [] === plugin_notes() && mail_note_is( null ) && 0 === Policy::$plugin_calls && ! isset( Store::read( 85 )['_ys_payment_settlement']['paid_after_close'] );
	foreach ( [ 'cancelled', 'failed', 'timeout' ] as $status ) {
		aio_order( $status ); Lifecycle::$blocks = 'unverified';
		check( 200 === aio_notify() && $only_core() && 1 === count( ledger( V085_MARKER_AIO ) ), 'P1_AIO_' . $status . '_period_unknown_keeps_only_the_core_note' );
		check( 200 === aio_notify() && $only_core() && 1 === count( ledger( V085_MARKER_AIO ) ), 'P2_AIO_' . $status . '_period_unknown_replay_adds_nothing' );
		reset_order( $status ); Lifecycle::$blocks = 'unverified';
		check( 'paid_after_close' === ecpg_apply()['status'] && $only_core() && 1 === count( ledger( V085_MARKER_ECPG ) ), 'P3_ECPG_' . $status . '_period_unknown_keeps_only_the_core_note' );
		check( 'paid_after_close' === ecpg_apply()['status'] && $only_core() && 1 === count( ledger( V085_MARKER_ECPG ) ), 'P4_ECPG_' . $status . '_period_unknown_replay_adds_nothing' );
	}
	foreach ( [ 'AIO', 'ECPG' ] as $way ) {
		$go = static function () use ( $way ): void { 'AIO' === $way ? aio_notify() : ecpg_apply(); };
		'AIO' === $way ? aio_order() : reset_order(); Lifecycle::$blocks = 'unverified'; Lifecycle::$blocked_by_mer = true; $go();
		check( $only_core(), 'P5_' . $way . '_period_unknown_fact_first_filed_under_order_number' );
		'AIO' === $way ? aio_order() : reset_order(); Lifecycle::$blocks = 'unverified'; Lifecycle::$blocked_mail = false; $GLOBALS['v085_template_missing'] = true; $go();
		check( one_payment_notes( 'core+supplement' ) && mail_note_is( 'template_missing' ) && 0 === Policy::$plugin_calls, 'P6_' . $way . '_period_unknown_without_template_says_mail_not_sent' );
	}
	reset_order(); Lifecycle::$blocks = 'amount_mismatch';
	check( 'paid_after_close' === ecpg_apply()['status'] && $only_core(), 'P7_ECPG_amount_mismatch_on_current_attempt_never_says_mail_not_sent' );
	aio_order(); Lifecycle::$blocks = 'amount_mismatch';
	check( 200 === aio_notify() && 1 === Policy::$plugin_calls && 1 === count( Store::read( 85 )['_ys_payment_settlement']['paid_after_close'] ?? [] ) && mail_note_is( null ), 'P8_AIO_amount_mismatch_still_registers_for_review' );

	echo 'V085_RESULT ' . $fail . '/' . $count . "\n";
	exit( $fail ? 1 : 0 );
}
