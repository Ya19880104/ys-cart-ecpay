<?php
declare(strict_types=1);

namespace YangSheep\Ecommerce\Services\Payment {
	/** 真 Coordinator 的低層邊界替身；不執行 SQL、扣款或副作用。 */
	final class YSPaymentEffects {
		public const KEY = '_ys_payment_effects';
		public static function receipt_id( int $id, string $status, array $detail ): string { return ''; }
	}
	final class YSPaymentLifecycleService {
		// 名稱與值照核心：3.0.6 起真的 Coordinator 入帳成功後，會用 OUTCOME_IDEMPOTENT 分辨是不是另一個請求先付清的。
		public const OUTCOME_APPLIED = 'applied'; public const OUTCOME_IDEMPOTENT = 'idempotent'; public const OUTCOME_STALE = 'stale'; public const OUTCOME_REJECTED = 'rejected';
		public static array $calls = []; public static array $claims = [];
		public static mixed $before_guard = null; public static mixed $after_first_guard = null;
		public static function mark_paid( int $id, \YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO $dto, string $reason, ?callable $guard = null, array $options = [] ): array {
			if ( is_callable( self::$before_guard ) ) { $hook=self::$before_guard;self::$before_guard=null;$hook(); }
			$accepted=false;
			for($round=0;$round<2;++$round){
				$row=\YangSheep\Ecommerce\Models\YSOrder::find($id);$detail=json_decode($row->payment_detail,true);
				$accepted=null===$guard||true===$guard($detail,$row);
				self::$claims[]=$options['renewal_reconciliation_claim']??null;
				self::$calls[]=['accepted'=>$accepted,'generation'=>$detail[YSPaymentAttempt::KEY]['generation'],'reason'=>$reason,'round'=>$round];
				if(0===$round&&is_callable(self::$after_first_guard)){$hook=self::$after_first_guard;self::$after_first_guard=null;$hook();continue;}
				break;
			}
			if($accepted){\YangSheep\Ecommerce\Models\YSOrder::$row->status='processing';}
			return ['success'=>$accepted,'receipt_id'=>$accepted?str_repeat('f',32):'','outcome'=>$accepted?self::OUTCOME_APPLIED:self::OUTCOME_STALE];
		}
	}
}
namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static function error( string $category, string $message, array $context = [] ): void {}
		public static function warning( string $category, string $message, array $context = [] ): void {}
	}
}
namespace YangSheep\Ecommerce\Database {
	final class YSDatabase { public static object $db; public static function wpdb(): object { return self::$db; } }
}
namespace YangSheep\Ecommerce\Services\Checkout {
	final class YSCheckoutTransactionFence {
		public static bool $idle = true;
		public static function mysql8_idle_transaction_probe( object $db ): bool { return self::$idle && $db->idle; }
	}
}
namespace YangSheep\Ecommerce\Models {
	/** Strict public-boundary double: every original field must survive each single CAS. */
	final class YSOrder {
		public const TRANSITION_WON = 'won'; public const TRANSITION_LOST = 'lost'; public const TRANSITION_ERROR = 'error';
		public static ?object $row = null; public static array $writes = []; public static array $calls = [];
		public static mixed $before = null; public static string $outcome = 'won'; public static int $forget_count = 0;
		public static bool $normalize_json = false; public static mixed $after = null; public static int $find_count = 0;
		public static function forget( int $id ): void { ++self::$forget_count; }
		public static function find( int $id ): ?object { ++self::$find_count; return null !== self::$row && (int) self::$row->id === $id ? clone self::$row : null; }
		public static function transition_with_detail( int $id, string $expected, string $target, ?string $raw, string $next, array $extra = [], ?string $total = null, array $expected_column_values = [] ): string {
			$scalars = $expected_column_values;
			self::$calls[] = compact( 'id', 'expected', 'target', 'raw', 'next', 'extra', 'total', 'scalars' );
			if ( is_callable( self::$before ) ) { $hook = self::$before; self::$before = null; $hook(); }
			if ( self::TRANSITION_WON !== self::$outcome ) { return self::$outcome; }
			if ( null === self::$row || self::$row->status !== $expected || self::$row->payment_detail !== $raw || self::$row->total !== $total || [] !== $extra ) { return self::TRANSITION_LOST; }
			$required = [ 'paid_at', 'refunded_amount', 'gateway_trade_no', 'gateway_id', 'payment_method', 'currency', 'subscription_period_key' ];
			if ( array_keys( $scalars ) !== $required ) { return self::TRANSITION_ERROR; }
			foreach ( $scalars as $key => $value ) { if ( self::$row->{$key} !== $value ) { return self::TRANSITION_LOST; } }
			if ( self::$normalize_json ) {
				$sort = static function ( mixed $value ) use ( &$sort ): mixed { if ( ! is_array( $value ) ) { return $value; } if ( ! array_is_list( $value ) ) { ksort( $value, SORT_STRING ); } return array_map( $sort, $value ); };
				$next = json_encode( $sort( json_decode( $next, true ) ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			}
			self::$row->status = $target; self::$row->payment_detail = $next;
			self::$writes[] = [ 'target' => $target, 'detail' => json_decode( $next, true ) ];
			if ( is_callable( self::$after ) ) { $hook=self::$after;self::$after=null;$hook(); }
			return self::TRANSITION_WON;
		}
	}
}
namespace {
	final class wpdb {}
	define( 'ABSPATH', __DIR__ . '/' );
	function current_time( string $kind ): string { return '2026-12-04 04:00:00'; }
	function wp_timezone(): \DateTimeZone { return new \DateTimeZone( 'Asia/Taipei' ); }
	if ( str_starts_with( $argv[2] ?? '', '--capability-' ) && '--capability-child' !== ( $argv[2] ?? '' ) ) {
		$core=$argv[1];$mode=$argv[2];
		foreach(['/src/Services/Payment/YSPaymentAttempt.php','/src/Services/Payment/YSPaymentDispatch.php','/src/Enums/YSPaymentType.php',
			'/src/DTOs/YSPaymentDetailDTO.php','/src/Services/Payment/YSPaymentReconcileResult.php','/src/Services/Payment/YSPaymentReconcilerInterface.php']as$file){require_once$core.$file;}
		if(!in_array($mode,['--capability-claim-missing','--capability-claim-without-capture'],true)){require_once$core.'/src/Services/Payment/YSRenewalReconciliationClaim.php';}
		if('--capability-claim-without-capture'===$mode){eval('namespace YangSheep\\Ecommerce\\Services\\Payment; final class YSRenewalReconciliationClaim{}');}
		$constant='--capability-marker-missing'===$mode?'':('public const RECONCILE_EXPECTED_CLAIM_VERSION='.match($mode){'--capability-marker-zero'=>'0','--capability-marker-string'=>'"1"',default=>'1'}.';');
		$params='int $id,object $dto,string $gateway,string $period,string $operation,string $trade,mixed $amount,string $actor';
		if('--capability-wrong-abi'!==$mode){$params.=match($mode){'--capability-wrong-name'=>',?YSRenewalReconciliationClaim $other_claim=null','--capability-wrong-type'=>',mixed $expected_claim=null','--capability-required-ninth'=>',?YSRenewalReconciliationClaim $expected_claim',default=>',?YSRenewalReconciliationClaim $expected_claim=null'};}
		eval('namespace YangSheep\\Ecommerce\\Services\\Payment; final class YSSubscriptionRenewalPaymentCoordinator{'.$constant.'public static function reconcile_confirmed_success('.$params.'):array{return ["success"=>true];}}');
		require_once dirname(__DIR__,2).'/src/Support/EcpayAmount.php'; // 整合後：本線金額解析走 EcpayAmount（解析線）。
		require_once dirname(__DIR__,2).'/src/Payment/EcpayPaymentAttempt.php';
		require_once dirname(__DIR__,2).'/src/Payment/EcpayRenewalAdminResolution.php';
		$name='\\YangSheep\\YSCartEcpay\\Payment\\EcpayRenewalAdminResolution';
		$v=$name::inspect((object)[],9);$q=$name::query(501,9,str_repeat('a',64));
		$ok=false===$v['eligible']&&'ecpay_renewal_core_unavailable'===$q['code']&&[]===\YangSheep\Ecommerce\Models\YSOrder::$calls;
		echo json_encode(['ok'=>$ok]);exit($ok?0:1);
	}
	if ( '--capability-child' === ( $argv[2] ?? '' ) ) {
		require_once dirname( __DIR__, 2 ) . '/src/Payment/EcpayRenewalAdminResolution.php';
		try {
			$name = '\\YangSheep\\YSCartEcpay\\Payment\\EcpayRenewalAdminResolution';
			$v = $name::inspect( (object) [], 9 ); $q = $name::query(501,9,str_repeat('a',64));
			$ok = false === $v['eligible'] && 'ecpay_renewal_core_unavailable' === $q['code'] && [] === \YangSheep\Ecommerce\Models\YSOrder::$writes;
		} catch ( \Throwable $error ) { $ok = false; }
		echo json_encode(['ok'=>$ok]);exit($ok?0:1);
	}
	$core = $argv[1] ?? dirname( __DIR__, 3 ) . '/ys-cart';
	if ( ! is_file( $core . '/src/Services/Payment/YSPaymentDispatch.php' ) ) { fwrite( STDERR, "Pass a read-only Core export as argv[1].\n" ); exit( 2 ); }
	foreach ( [ '/src/Services/Payment/YSPaymentAttempt.php', '/src/Services/Payment/YSPaymentDispatch.php',
		'/src/Services/Payment/YSPaymentSettlementPolicy.php', '/src/Services/Payment/YSSubscriptionRenewalPaymentCoordinator.php',
		'/src/Enums/YSOrderStatus.php', '/src/Enums/YSPaymentType.php', '/src/Services/Subscription/YSSubscriptionOrderPaymentStatus.php',
		'/src/DTOs/YSPaymentDetailDTO.php', '/src/Services/Payment/YSPaymentReconcileResult.php', '/src/Services/Payment/YSPaymentReconcilerInterface.php' ] as $file ) { require_once $core . $file; }
	// 有這幾個檔的核心才載：付款明細的解碼（上面幾個檔都會用到）、續約單的人工確認、續扣查詢補記的憑據。
	foreach(['/src/Services/Payment/YSPaymentDetailJson.php','/src/Services/Payment/YSManualDispatchResolution.php','/src/Services/Payment/YSRenewalReconciliationClaim.php']as$file){if(is_file($core.$file)){require_once$core.$file;}}
	$addon = dirname( __DIR__, 2 );
	require_once $addon . '/src/Support/EcpayAmount.php'; // 整合後：本線金額解析走 EcpayAmount（解析線）。
	require_once $addon . '/src/Payment/EcpayPaymentAttempt.php';
	use YangSheep\Ecommerce\Database\YSDatabase;
	use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Services\Checkout\YSCheckoutTransactionFence;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentSettlementPolicy;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcileResult;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface;
	use YangSheep\Ecommerce\Services\Payment\YSSubscriptionRenewalPaymentCoordinator;
	use YangSheep\Ecommerce\Services\Subscription\YSSubscriptionOrderPaymentStatus;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt;
	use YangSheep\YSCartEcpay\Payment\EcpayRenewalAdminResolution as Resolution;
	$pass = 0; $fail = 0;
	require_once __DIR__ . '/fixtures/child_output.php';
	$check = static function ( string $name, bool $ok, array $children = [] ) use ( &$pass, &$fail ): void { if ( $ok ) { ++$pass; echo "PASS $name\n"; } else { ++$fail; echo "FAIL $name\n" . ecpay_child_output( $children ); } };
	$gateway = 'ys_ec_ecpay_ecpg_credit';
	$fixture = static function () use ( $gateway ): object {
		$mtn = 'YSFIXTURE501';
		$attempt = [ 'id' => $mtn, 'generation' => 1, 'nonce' => str_repeat( 'a', 32 ), 'provider' => 'ecpay', 'gateway_id' => $gateway, 'started_at' => '2026-12-04 03:00:00' ];
		$record = [ 'token' => str_repeat( 'b', 32 ), 'operation_key' => YSPaymentDispatch::operation_key( 501, $attempt ),
			'gateway_id' => $gateway, 'attempt_generation' => 1, 'attempt_nonce' => $attempt['nonce'], 'state' => YSPaymentDispatch::STATE_INDETERMINATE,
			'started_at' => 1796343600, 'expires_at' => 1796343780, 'submitted_at' => 1796343601 ];
		$detail = [ 'type' => 'subscription_renewal', 'subscription_id' => 7, 'period_key' => '2026-12-04', 'renewal_period_key' => '2026-12-04',
			'renewal_gateway_id' => $gateway, 'renewal_total_minor' => 10000, 'mer_trade_no' => $mtn, 'ecpay_merchant_trade_no' => $mtn,
			'ecpay_operation_key' => $record['operation_key'], 'payment_provider' => 'ecpay', 'payment_method' => $gateway,
			'ecpay_charged_amount' => 100, 'ecpay_environment' => 'stage', 'ecpay_merchant_id' => 'FIXTUREMERCHANT',
			YSPaymentAttempt::KEY => $attempt, YSPaymentDispatch::KEY => $record ];
		return (object) [ 'id' => 501, 'status' => 'pending', 'total' => '100.00', 'currency' => 'TWD', 'gateway_id' => $gateway, 'payment_method' => $gateway,
			'gateway_trade_no' => null, 'paid_at' => null, 'refunded_amount' => '0.00', 'subscription_period_key' => '2026-12-04', 'payment_detail' => json_encode( $detail ) ];
	};
	$subscription = (object) [ 'id' => 7, 'status' => 'active', 'schedule_authority' => 'core', 'gateway_id' => $gateway,
		'provider_agreement_id' => '', 'current_period_key' => '2026-12-04', 'retry_count' => 0 ];
	$ctx = [ 'card_state' => 'active', 'containment_active' => false, 'current_period' => true ];
	$order = $fixture(); $detail = json_decode( $order->payment_detail, true );
	$initial_ui = YSSubscriptionOrderPaymentStatus::classify( $subscription, $order, $ctx );
	$claim = YSPaymentDispatch::unpaid_settlement_claim( $detail );
	$settled = YSPaymentDispatch::settle_unpaid_in_detail( $detail, 501, $claim, YSPaymentDispatch::FAILURE_PROVENANCE_MERCHANT_CONFIRMED, 'ecpay_admin', 9, 1796347200 );
	$check( 'B01 original indeterminate dispatch blocks a new operation', YSPaymentDispatch::blocks_new_operation( $detail ) );
	$check( 'B02 original UI reports charge in progress', 'charge_in_progress' === $initial_ui['code'] );
	$generic = YSPaymentSettlementPolicy::admin_cancel_eligibility( $order );
	$check( 'B03 generic unpaid cancellation refuses renewal', false === $generic['eligible'] && 'renewal_order' === $generic['reason'] );
	$check( 'B04 honest merchant statement is constructible but is not provider decline', is_array( $settled ) );
	$order->payment_detail = json_encode( $settled );
	$settled_ui = YSSubscriptionOrderPaymentStatus::classify( $subscription, $order, $ctx );
	$check( 'B05 pending plus manual terminal reopens new-operation gate', ! YSPaymentDispatch::blocks_new_operation( $settled ) );
	$core_header = $core . '/ys-cart.php';
	$legacy_core = is_file( $core_header )
		&& 1 === preg_match( '/^ \* Version: ([0-9.]+)\r?$/m', (string) file_get_contents( $core_header ), $core_version )
		&& version_compare( $core_version[1], '3.0.5', '<' );
	$expected_ui = $legacy_core
		? [ 'code' => 'awaiting_system_charge', 'label' => '等待系統扣款', 'tone' => 'info',
			'detail' => '系統將自動以綁定卡片扣款，無需人工收款。' ]
		: [ 'code' => 'auto_charge_failed', 'label' => '自動扣款失敗', 'tone' => 'warning',
			'detail' => '本期自動扣款已經結束，沒有扣到款。請客戶在會員頁按「前往付款」完成本期付款。' ];
	$check( 'B06 manually confirmed unpaid charge shows the exact status and instructions for the paired Core', $expected_ui === $settled_ui );
	$check( 'B07 merchant statement cannot forge provider decline authority', ! YSPaymentDispatch::has_confirmed_provider_decline( $settled, 501 ) );
	$order->status = 'failed';
	$method = new \ReflectionMethod( YSSubscriptionRenewalPaymentCoordinator::class, 'classify_existing_terminal_decline' );
	$classification = $method->invoke( null, $order, $settled, $subscription, 501, false );
	$check( 'B08 failed plus merchant statement is malformed reconciliation', true === ( $classification['classified'] ?? false ) && 'indeterminate' === ( $classification['result']['outcome'] ?? null ) && 'failed_order_dispatch_authority_malformed' === ( $classification['result']['reason'] ?? null ) );
	$service_file = $addon . '/src/Payment/EcpayRenewalAdminResolution.php';
	$check( 'R00 addon provides the renewal query and confirmed-payment service', is_file( $service_file ) );
	if ( ! is_file( $service_file ) ) { echo "RESULT $pass PASS / $fail FAIL\n"; exit( 1 ); }
	require_once $service_file;
	final class IdleDb {
		public string $prefix = 'wp_'; public string $last_error = ''; public bool $idle = true; public int $reads = 0; public string $cid = '101'; public string $database = 'fixture'; public string $autocommit = '1';
		public function get_row( string $sql ): object { ++$this->reads; if ( ! str_contains( $sql, 'ys_ecpay_admin_idle' ) ) { throw new \RuntimeException( 'Unexpected SQL' ); } return (object) [ 'autocommit_mode' => $this->autocommit, 'cid' => $this->cid, 'dbname' => $this->database ]; }
	}
	final class QueryDouble implements YSPaymentReconcilerInterface {
		public int $calls = 0; public mixed $during = null; public string $action = 'hold'; public string $status = '0'; public bool $throws = false; public bool $supports = true; public array $changes = [];
		public function supports( object $order ): bool { return $this->supports; }
		public function reconcile( object $order ): YSPaymentReconcileResult {
			++$this->calls;
			if ( ! YSDatabase::$db->idle || ! YSCheckoutTransactionFence::$idle ) { throw new \RuntimeException( 'HTTP inside a transaction' ); }
			if ( is_callable( $this->during ) ) { ( $this->during )( $order ); }
			if ( $this->throws ) { throw new \RuntimeException( 'Synthetic network failure' ); }
			$dto = YSPaymentDetailDTO::from_legacy_array( [ 'paid_amount' => 100, 'trade_no' => 'PROVIDER501', 'gateway_trade_no' => 'PROVIDER501', 'mer_trade_no' => 'YSFIXTURE501' ], $order->gateway_id );
			return match ( $this->action ) { 'paid' => YSPaymentReconcileResult::paid( $dto ), 'error' => YSPaymentReconcileResult::error( 'unknown' ), 'failed' => YSPaymentReconcileResult::failed( $dto ), default => YSPaymentReconcileResult::hold( 'query', $dto ) };
		}
		public function get_observation(): array { return array_replace_recursive( [ 'queried' => true, 'kind' => '1' === $this->status ? 'answer' : 'unpaid', 'provider' => 'ecpay', 'credential_context' => [ 'merchant_id' => 'FIXTUREMERCHANT', 'environment' => 'stage' ], 'merchant_id' => 'FIXTUREMERCHANT', 'merchant_trade_no' => 'YSFIXTURE501', 'charged_amount' => 100, 'trade_status' => $this->status, 'identity_verified' => true, 'amount_verified' => true ], $this->changes ); }
	}
	$reset = static function () use ( $fixture ): void { YSOrder::$row = $fixture(); YSOrder::$writes = []; YSOrder::$calls = []; YSOrder::$before = null; YSOrder::$after = null; \YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::$calls=[]; \YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::$claims=[]; \YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::$before_guard=null; \YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::$after_first_guard=null; YSOrder::$outcome = 'won'; YSOrder::$forget_count = 0; YSOrder::$find_count = 0; YSOrder::$normalize_json = false; YSDatabase::$db = new IdleDb(); YSCheckoutTransactionFence::$idle = true; };
	$inspect = static fn ( int $actor = 9 ): array => Resolution::inspect( YSOrder::$row, $actor );
	$ask = static function ( QueryDouble $query, int $actor = 9 ) use ( $inspect ): array { return Resolution::query( 501, $actor, $inspect( $actor )['view_token'], $query ); };
	$receipt = static function (): array { $d = json_decode( YSOrder::$row->payment_detail, true ); return is_array( $d[Resolution::KEY] ?? null ) ? $d[Resolution::KEY] : []; };
	$reset(); $v = $inspect();
	$check( 'R01 eligible frozen modern renewal exposes only a 64 hex form token', $v['eligible'] && 1 === preg_match( '/^[a-f0-9]{64}$/D', $v['view_token'] ) && ! array_key_exists( 'cancel_available', $v ) && ! array_key_exists( 'query_id', $v ) );
	$check( 'R02 the public cancellation API does not exist and no setting is written', ! method_exists( Resolution::class, 'cancel' ) && [] === YSOrder::$writes );
	$q = new QueryDouble(); $unpaid = $ask( $q ); $v = $inspect();
	$check( 'R03 authenticated unpaid query reserves and finishes while the order stays pending', $unpaid['ok'] && 1 === $q->calls && 2 === count( YSOrder::$writes ) && 'pending' === YSOrder::$row->status && 'unpaid' === ( $receipt()['state'] ?? null ) );
	$check( 'R04 internal query identity is fresh 32 hex and cache is forgotten on each read', 1 === preg_match( '/^[a-f0-9]{32}$/D', $receipt()['query_id'] ?? '' ) && YSOrder::$forget_count >= 3 );
	$original = json_decode( $fixture()->payment_detail, true ); $queried = json_decode( YSOrder::$row->payment_detail, true );
	$check( 'R05 a completed unpaid query has no cancellation capability in its public view', ! array_key_exists( 'cancel_available', $v ) && ! array_key_exists( 'query_id', $v ) && ! str_contains( $unpaid['message'], '取消' ) );
	$check( 'R06 unpaid query preserves original attempt and indeterminate dispatch exactly', $original[YSPaymentAttempt::KEY] === $queried[YSPaymentAttempt::KEY] && $original[YSPaymentDispatch::KEY] === $queried[YSPaymentDispatch::KEY] );
	YSOrder::$row->status = 'cancelled'; $closed = json_decode( YSOrder::$row->payment_detail, true ); $closed_calls = 0; $closed_query = new QueryDouble();
	$r = Resolution::query( 501, 9, str_repeat( 'a', 64 ), $closed_query );
	$check( 'R07 a separately closed fixture cannot use this query-only settlement route', ! $inspect()['eligible'] && ! $r['ok'] && 0 === $closed_query->calls && 2 === count( YSOrder::$writes ) );
	$late = EcpayPaymentAttempt::callback_claim( YSOrder::$row, $closed, 'YSFIXTURE501', 100, 'FIXTUREMERCHANT', 'stage' );
	$check( 'R08 an independently closed order retains its existing callback identity without an addon cancellation API', is_array( $late ) && EcpayPaymentAttempt::ACTION_SUCCESS === $late['action'] && ! method_exists( Resolution::class, 'cancel' ) );
	$check( 'R09 closed query-only view exposes no retired cancellation capability', ! array_key_exists( 'cancel_available', $inspect() ) && ! array_key_exists( 'query_id', $inspect() ) );
	$check( 'R10 subscription and period fixture stays byte identical', json_encode( $subscription ) === json_encode( (object) [ 'id' => 7, 'status' => 'active', 'schedule_authority' => 'core', 'gateway_id' => $gateway, 'provider_agreement_id' => '', 'current_period_key' => '2026-12-04', 'retry_count' => 0 ] ) );
	foreach ( [ 'status', 'total', 'currency', 'gateway_id', 'payment_method', 'subscription_period_key', 'paid_at', 'refunded_amount', 'gateway_trade_no', 'payment_detail' ] as $field ) {
		$reset(); $q = new QueryDouble();
		$q->during = static function () use ( $field ): void { YSOrder::$before = static function () use ( $field ): void { YSOrder::$row->{$field} = 'payment_detail' === $field ? '{}' : 'DRIFT'; }; };
		$r = $ask( $q );
		$check( 'R11 concurrent ' . $field . ' drift loses the single query-completion CAS', ! $r['ok'] && 1 === count( YSOrder::$writes ) && 2 === count( YSOrder::$calls ) && 'ecpay_renewal_query_finish_lost' === $r['code'] );
	}
	$reset(); $ask( new QueryDouble() );
	$check( 'R14 stale form token is rejected before provider query', ! Resolution::query( 501,9,str_repeat('0',64),new QueryDouble() )['ok'] && 2 === count( YSOrder::$writes ) );
	foreach ( [ 'merchant_id' => 'OTHER', 'merchant_trade_no' => 'OTHER', 'charged_amount' => 101, 'provider' => 'other', 'queried' => false, 'identity_verified' => false, 'amount_verified' => false,
		'credential_context' => [ 'merchant_id' => 'OTHER', 'environment' => 'live' ], 'kind' => 'not_found', 'trade_status' => '10200095' ] as $field => $value ) {
		$reset(); $q = new QueryDouble(); $q->changes[$field] = $value; $r = $ask( $q );
		$check( 'R15 unproved observation ' . $field . ' is not a verified query answer', ! $r['ok'] && 'unknown' === ( $receipt()['state'] ?? null ) && 'pending' === YSOrder::$row->status );
	}
	$reset(); $ask( new QueryDouble() ); $prior = $receipt(); $q = new QueryDouble(); $q->throws = true; $r = $ask( $q );
	$check( 'R16 a later failed query replaces the earlier query identity with an unknown result', ! $r['ok'] && 'unknown' === ( $receipt()['state'] ?? null ) && $prior['query_id'] !== ( $receipt()['query_id'] ?? '' ) );
	$reset(); $q = new QueryDouble(); $q->during = static function () use ( $ask ): void { $ask( new QueryDouble() ); }; $r = $ask( $q );
	$check( 'R17 a slower response never overwrites a newer query nonce', ! $r['ok'] && 'ecpay_renewal_query_superseded' === $r['code'] && 3 === count( YSOrder::$writes ) && 'unpaid' === ( $receipt()['state'] ?? null ) );
	$reset(); $q = new QueryDouble(); $q->during = static function (): void { YSOrder::$row->total = '101.00'; }; $r = $ask( $q );
	$check( 'R18 scalar change during HTTP cannot finish its query record', ! $r['ok'] && 1 === count( YSOrder::$writes ) && ! $inspect()['eligible'] );
	foreach ( [ 'active', 'autocommit', 'session' ] as $mode ) {
		$reset(); $q = new QueryDouble();
		if ( 'active' === $mode ) { YSCheckoutTransactionFence::$idle = false; }
		if ( 'autocommit' === $mode ) { YSDatabase::$db->autocommit = '0'; }
		if ( 'session' === $mode ) { $q->during = static function (): void { YSDatabase::$db->cid = '202'; }; }
		$r = $ask( $q );
		$check( 'R19 ' . $mode . ' session is refused without a completion write', ! $r['ok'] && ( 'session' === $mode ? 1 : 0 ) === count( YSOrder::$writes ) && ( 'session' === $mode ? 1 : 0 ) === $q->calls );
	}
	$reset(); YSOrder::$outcome = 'error'; $q = new QueryDouble(); $r = $ask( $q );
	$check( 'R20 reservation SQL error prevents provider I/O and does not retry', ! $r['ok'] && 0 === $q->calls && 1 === count( YSOrder::$calls ) );
	$reset(); $q = new QueryDouble(); $q->during = static function (): void { YSOrder::$outcome = 'error'; }; $r = $ask( $q );
	$check( 'R21 finish SQL error leaves only the querying reservation and never reports completion', ! $r['ok'] && 1 === count( YSOrder::$writes ) && 'querying' === ( $receipt()['state'] ?? null ) );
	$reset(); $q = new QueryDouble(); $q->action = 'paid'; $q->status = '1'; $paid_calls = [];
	$r = Resolution::query(501,9,$inspect()['view_token'],$q,static function(...$args)use(&$paid_calls):array{$paid_calls[]=$args;return ['success'=>true];});
	$check( 'R22 paid query calls only the Core success coordinator with exact operation and amount', $r['ok'] && 'ecpay_renewal_paid_recorded' === $r['code'] && 1 === count($paid_calls) && 501 === $paid_calls[0][0] && $gateway === $paid_calls[0][2] && '2026-12-04' === $paid_calls[0][3] && 'YSFIXTURE501' === $paid_calls[0][4] && 'PROVIDER501' === $paid_calls[0][5] && 100.0 === (float)$paid_calls[0][6] && 'ecpay_admin:9' === $paid_calls[0][7] );
	$reset(); $q = new QueryDouble(); $q->action='paid';$q->status='1';
	$r=Resolution::query(501,9,$inspect()['view_token'],$q,static fn(...$args):array=>['success'=>false]);
	$check( 'R23 rejected Core paid reconciliation never reports completion', ! $r['ok'] && 'ecpay_renewal_paid_not_recorded' === $r['code'] && 'pending' === YSOrder::$row->status );
	$reset(); $q=new QueryDouble();$q->action='paid';$r=$ask($q);
	$check( 'R24 paid action with an unpaid status is not payment authority', ! $r['ok'] && 'unknown' === ( $receipt()['state'] ?? null ) );
	$reset();$ask(new QueryDouble());$d=json_decode(YSOrder::$row->payment_detail,true);$d[Resolution::KEY]['generation']=0;YSOrder::$row->payment_detail=json_encode($d);
	$check( 'R25 corrupt receipt versions refuse the new query action', ! $inspect()['eligible'] && ! Resolution::query(501,9,str_repeat('a',64),new QueryDouble())['ok'] );
	$reset();$d=json_decode(YSOrder::$row->payment_detail,true);$d[YSPaymentDispatch::KEY]['state']='reserved';YSOrder::$row->payment_detail=json_encode($d);
	$check( 'R26 an unsent reservation is not an indeterminate renewal', ! $inspect()['eligible'] );
	$reset();$d=json_decode(YSOrder::$row->payment_detail,true);$d[YSPaymentDispatch::KEY]['state']='submitted';YSOrder::$row->payment_detail=json_encode($d);$r=$ask(new QueryDouble());
	$check( 'R27 a submitted and fully pinned renewal uses the same query-only path', $r['ok'] && 'pending' === YSOrder::$row->status && 'submitted'===json_decode(YSOrder::$row->payment_detail,true)[YSPaymentDispatch::KEY]['state'] );
	$reset();YSOrder::$normalize_json=true;$r=$ask(new QueryDouble());
	$check( 'R28 physical JSON object key reordering preserves reservation authority', $r['ok'] && 'unpaid' === ( $receipt()['state'] ?? null ) && 'pending' === YSOrder::$row->status );
	$reset();YSOrder::$row->gateway_trade_no="\xff";
	$check( 'R29 nonencodable scalar preimages are refused instead of hashing an empty encoding', ! $inspect()['eligible'] );
	foreach(['prefix','handle']as$mode){
		$reset();$q=new QueryDouble();$q->during=static function()use($mode):void{if('prefix'===$mode){YSDatabase::$db->prefix='other_';}else{YSDatabase::$db=new IdleDb();}};$r=$ask($q);
		$check('R30 HTTP '.$mode.' drift refuses its completion write',!$r['ok']&&1===count(YSOrder::$writes));
	}
	$pipes=[];$process=proc_open([PHP_BINARY,'-n','-d','sys_temp_dir=G:/tmp',__FILE__,$core,'--capability-child'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
	if(is_resource($process)){fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$rc=proc_close($process);}else{$rc=-1;$out='';$err='no child';}
	$check('R32 older Core capability absence is a typed feature-only refusal without fatal or writes',0===$rc&&''===$err&&true===(json_decode($out,true)['ok']??null),['capability-child'=>['exit'=>$rc,'stderr'=>$err,'stdout'=>$out]]);
	$reset();$ask(new QueryDouble());$old=$receipt();$replaced=false;$q=new QueryDouble();
	$q->during=static function()use(&$replaced,$receipt,$old):void{$current=$receipt();$replaced='querying'===($current['state']??null)&&$old['query_id']!==($current['query_id']??'')&&$old['generation']+1===($current['generation']??null);};
	$r=$ask($q);$check('R33 a fresh reservation replaces the old query identity before HTTP completes',$r['ok']&&$replaced);
	foreach(['generation','actor_id','query_id','business_digest','claim_digest']as$field){
		$reset();$q=new QueryDouble();$q->during=static function()use($field):void{$d=json_decode(YSOrder::$row->payment_detail,true);$d[Resolution::KEY][$field]=in_array($field,['generation','actor_id'],true)?12:str_repeat('c','query_id'===$field?32:64);YSOrder::$row->payment_detail=json_encode($d);};$r=$ask($q);
		$check('R34 changed query receipt '.$field.' cannot complete its response record',!$r['ok']&&1===count(YSOrder::$writes));
	}
	foreach(['merchant_id'=>'OTHER','charged_amount'=>101,'credential_context'=>['merchant_id'=>'OTHER','environment'=>'live']]as$field=>$value){
		$reset();$q=new QueryDouble();$q->action='paid';$q->status='1';$q->changes[$field]=$value;$count=0;
		$r=Resolution::query(501,9,$inspect()['view_token'],$q,static function(...$args)use(&$count):array{++$count;return['success'=>true];});
		$check('R35 paid observation '.$field.' mismatch never reaches settlement',!$r['ok']&&0===$count);
	}
	$reset();YSOrder::$row->total='100.50';$check('R36 fractional order total cannot be rounded into an integer charge proof',!$inspect()['eligible']);
	$reset();$d=json_decode(YSOrder::$row->payment_detail,true);$d[YSPaymentAttempt::KEY]['provider']='unregistered';YSOrder::$row->payment_detail=json_encode($d);
	$check('R37 unregistered or cross-provider attempt has no action authority',!$inspect()['eligible']);
	$expected=$paid_calls[0][8]??null;
	$check('C01 paid bridge supplies the ninth typed frozen claim',$expected instanceof \YangSheep\Ecommerce\Services\Payment\YSRenewalReconciliationClaim);
	$check('C02 ninth preimage preserves original attempt dispatch scalar and locally finished proof',$expected instanceof \YangSheep\Ecommerce\Services\Payment\YSRenewalReconciliationClaim&&1===$expected->attempt_generation&&str_repeat('a',32)===$expected->attempt_nonce&&str_repeat('b',32)===$expected->dispatch_token&&'100.00'===$expected->total&&'TWD'===$expected->currency&&'FIXTUREMERCHANT'===($expected->extra_detail_preimages['ecpay_merchant_id']??null)&&'stage'===($expected->extra_detail_preimages['ecpay_environment']??null)&&'paid'===($expected->extra_detail_preimages[Resolution::KEY]['state']??null));
	foreach(['marker-missing','marker-zero','marker-string','wrong-abi','wrong-name','wrong-type','required-ninth','claim-missing','claim-without-capture']as$mode){
		$pipes=[];$process=proc_open([PHP_BINARY,'-n','-d','sys_temp_dir=G:/tmp',__FILE__,$core,'--capability-'.$mode],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
		if(is_resource($process)){fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$rc=proc_close($process);}else{$rc=-1;$out='';$err='no child';}
		$check('C03 missing or incompatible capability '.$mode.' refuses only the new feature before any CAS',0===$rc&&''===$err&&true===(json_decode($out,true)['ok']??null),[$mode=>['exit'=>$rc,'stderr'=>$err,'stdout'=>$out]]);
	}
	// 真 production Coordinator；SQL／Lifecycle effects 仍為以上嚴格替身，不宣稱 native CAS。
	foreach(['/src/Contracts/Database/YSNativeTransactionTransportInterface.php','/src/Contracts/Database/YSNativeTransactionTransportFactoryInterface.php','/src/Services/Database/YSNativeTransactionTransportFactory.php']as$file){require_once$core.$file;}
	$mutate_claim=static function():void{
		$d=json_decode(YSOrder::$row->payment_detail,true);$d[YSPaymentAttempt::KEY]['generation']=2;$d[YSPaymentAttempt::KEY]['nonce']=str_repeat('c',32);
		$d[YSPaymentDispatch::KEY]['attempt_generation']=2;$d[YSPaymentDispatch::KEY]['attempt_nonce']=str_repeat('c',32);$d[YSPaymentDispatch::KEY]['token']=str_repeat('d',32);
		$d[YSPaymentDispatch::KEY]['operation_key']=YSPaymentDispatch::operation_key(501,$d[YSPaymentAttempt::KEY]);YSOrder::$row->payment_detail=json_encode($d);
	};
	foreach(['original','new_claim_same_mtn','new_claim_new_mtn','before_lifecycle_guard','second_fresh_guard','merchant_id','environment','query_receipt','proof_schema','proof_generation','proof_actor','proof_state','proof_trade','proof_when','proof_business','proof_claim']as$scenario){
		$reset();$GLOBALS['wpdb']=new \wpdb();$q=new QueryDouble();$q->action='paid';$q->status='1';
		if(in_array($scenario,['new_claim_same_mtn','new_claim_new_mtn','merchant_id','environment','query_receipt'],true)||str_starts_with($scenario,'proof_')){
			$q->during=static function()use($scenario,$mutate_claim):void{YSOrder::$after=static function()use($scenario,$mutate_claim):void{
				if(str_starts_with($scenario,'new_claim')){$mutate_claim();}
				$d=json_decode(YSOrder::$row->payment_detail,true);
				if('new_claim_new_mtn'===$scenario){$d['mer_trade_no']='YSOTHERGENERATION';$d['ecpay_merchant_trade_no']='YSOTHERGENERATION';$d[YSPaymentAttempt::KEY]['id']='YSOTHERGENERATION';}
				if('merchant_id'===$scenario){$d['ecpay_merchant_id']='OTHER';}
				if('environment'===$scenario){$d['ecpay_environment']='live';}
				if('query_receipt'===$scenario){$d[Resolution::KEY]['query_id']=str_repeat('e',32);}
				$proof_drift=['proof_schema'=>['schema',2],'proof_generation'=>['generation',2],'proof_actor'=>['actor_id',10],'proof_state'=>['state','unknown'],'proof_trade'=>['trade_status','0'],'proof_when'=>['queried_at','2026-12-04 05:00:00'],'proof_business'=>['business_digest',str_repeat('c',64)],'proof_claim'=>['claim_digest',str_repeat('c',64)]];
				if(isset($proof_drift[$scenario])){[$field,$value]=$proof_drift[$scenario];$d[Resolution::KEY][$field]=$value;}
				YSOrder::$row->payment_detail=json_encode($d);
			};};
		}
		if('before_lifecycle_guard'===$scenario){\YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::$before_guard=$mutate_claim;}
		if('second_fresh_guard'===$scenario){\YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::$after_first_guard=$mutate_claim;}
		$passed=null;$r=Resolution::query(501,9,$inspect()['view_token'],$q,static function(...$args)use(&$passed):array{$passed=$args[8]??null;return YSSubscriptionRenewalPaymentCoordinator::reconcile_confirmed_success(...$args);});$calls=\YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::$calls;
		$check('C04 real Core bridge '.$scenario.' '.('original'===$scenario?'records only the original claim':'refuses stale proof without paid write'),
			'original'===$scenario?($r['ok']&&'processing'===YSOrder::$row->status&&1===count($calls)&&true===$calls[0]['accepted']):(!$r['ok']&&'pending'===YSOrder::$row->status&&'ecpay_renewal_paid_not_recorded'===$r['code']));
		if('original'===$scenario){$check('C05 real Coordinator passes the same immutable typed claim into Lifecycle options',\YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::$claims[0] instanceof \YangSheep\Ecommerce\Services\Payment\YSRenewalReconciliationClaim&&$passed===\YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::$claims[0]);}
		if('second_fresh_guard'===$scenario){$check('C06 second fresh guard still compares the first immutable claim',2===count($calls)&&true===$calls[0]['accepted']&&false===$calls[1]['accepted']&&$passed instanceof \YangSheep\Ecommerce\Services\Payment\YSRenewalReconciliationClaim&&$passed===\YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::$claims[0]&&\YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::$claims[0]===\YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::$claims[1]);}
	}
	$reset();YSOrder::$normalize_json=true;$GLOBALS['wpdb']=new \wpdb();$q=new QueryDouble();$q->action='paid';$q->status='1';$r=$ask($q);
	$check('C07 physical JSON key normalization keeps the locally constructed paid claim valid',$r['ok']&&'processing'===YSOrder::$row->status);
	$reset();$d=json_decode(YSOrder::$row->payment_detail,true);$d[str_repeat('x',101)]=true;YSOrder::$row->payment_detail=json_encode($d);$q=new QueryDouble();$q->action='paid';$q->status='1';$record_calls=0;
	$r=Resolution::query(501,9,$inspect()['view_token'],$q,static function(...$args)use(&$record_calls):array{++$record_calls;return ['success'=>true];});
	$check('C08 failed typed capture refuses before finish and never falls back to an unguarded callback',!$r['ok']&&'ecpay_renewal_claim_unavailable'===$r['code']&&1===count(YSOrder::$writes)&&0===$record_calls&&'pending'===YSOrder::$row->status);
	$reset();$d=json_decode(YSOrder::$row->payment_detail,true);$d['metadata_fraction']=1.0;YSOrder::$row->payment_detail=json_encode($d,JSON_PRESERVE_ZERO_FRACTION);$r=$ask(new QueryDouble());$d=json_decode(YSOrder::$row->payment_detail,true);
	$check('F01 original float metadata survives the unpaid query without coercion',$r['ok']&&'pending'===YSOrder::$row->status&&is_float($d['metadata_fraction'])&&1.0===$d['metadata_fraction']);
	$reset();$GLOBALS['wpdb']=new \wpdb();$d=json_decode(YSOrder::$row->payment_detail,true);$d['metadata_fraction']=1.0;YSOrder::$row->payment_detail=json_encode($d,JSON_PRESERVE_ZERO_FRACTION);$q=new QueryDouble();$q->action='paid';$q->status='1';$r=$ask($q);$d=json_decode(YSOrder::$row->payment_detail,true);
	$check('F02 original float metadata remains typed through the real Core paid bridge',$r['ok']&&'processing'===YSOrder::$row->status&&is_float($d['metadata_fraction'])&&1.0===$d['metadata_fraction']);
	$reset();$d=json_decode(YSOrder::$row->payment_detail,true);$d['metadata_fraction']=1.0;YSOrder::$row->payment_detail=json_encode($d,JSON_PRESERVE_ZERO_FRACTION);$q=new QueryDouble();$q->during=static function():void{$d=json_decode(YSOrder::$row->payment_detail,true);$d['metadata_fraction']=1;YSOrder::$row->payment_detail=json_encode($d,JSON_PRESERVE_ZERO_FRACTION);};$r=$ask($q);
	$check('F03 a foreign float-to-integer metadata drift during HTTP loses the original reservation',!$r['ok']&&'ecpay_renewal_query_superseded'===$r['code']&&1===count(YSOrder::$writes));
	foreach(['unpaid','paid']as$kind){$reset();$q=new QueryDouble();if('paid'===$kind){$q->action='paid';$q->status='1';}$q->changes=['credential_context'=>['environment'=>'live']];$count=0;$r=Resolution::query(501,9,$inspect()['view_token'],$q,static function(...$args)use(&$count):array{++$count;return['success'=>true];});
		$check('G03 isolated observation environment mismatch '.$kind.' gives no confirmed payment authority',!$r['ok']&&0===$count);
	}
	$reset();$v=$inspect();$q=new QueryDouble();$r=Resolution::query(501,0,$v['view_token'],$q);
	$check('G04 a nonpositive server actor cannot reserve or query',!$r['ok']&&0===$q->calls&&[]===YSOrder::$writes);
	// 僅 ECPG 有可證明的核心 token 續扣與關單後晚款路徑；人工自洽 AIO 不取得此新功能。
	$forge_gateway=static function(string $forged):array{
		$d=json_decode(YSOrder::$row->payment_detail,true);YSOrder::$row->gateway_id=$forged;YSOrder::$row->payment_method=$forged;
		$d['renewal_gateway_id']=$forged;$d['payment_method']=$forged;$d[YSPaymentAttempt::KEY]['gateway_id']=$forged;$d[YSPaymentDispatch::KEY]['gateway_id']=$forged;
		$d[YSPaymentDispatch::KEY]['operation_key']=YSPaymentDispatch::operation_key(501,$d[YSPaymentAttempt::KEY]);$d['ecpay_operation_key']=$d[YSPaymentDispatch::KEY]['operation_key'];
		YSOrder::$row->payment_detail=json_encode($d,JSON_PRESERVE_ZERO_FRACTION);return$d;
	};
	$view_digest=new \ReflectionMethod(Resolution::class,'view_token');$digest=new \ReflectionMethod(Resolution::class,'digest');
	foreach(['ys_ec_ecpay_credit','ys_ec_ecpay_forged_recurring']as$forged){
		$reset();$d=$forge_gateway($forged);$claim=EcpayPaymentAttempt::callback_claim(YSOrder::$row,$d,'YSFIXTURE501',100,'FIXTUREMERCHANT','stage');
		$check('X01 non-ECPG adversarial fixture '.$forged.' has a self-consistent modern submitted claim',is_array($claim)&&'modern'===($claim['mode']??null)&&YSPaymentDispatch::has_provider_submission($d,501));
		$token=$view_digest->invoke(null,YSOrder::$row);$view=$inspect();$q=new QueryDouble();$r=Resolution::query(501,9,$token,$q);
		$check('X02 exact ECPG gate rejects '.$forged.' after one authority read with zero idle probe CAS and HTTP',!$view['eligible']&&!$r['ok']&&1===YSOrder::$find_count&&0===YSDatabase::$db->reads&&[]===YSOrder::$calls&&[]===YSOrder::$writes&&0===$q->calls);

	}
	echo "RESULT $pass PASS / $fail FAIL\n";
	exit(0===$fail?0:1);
}
