<?php
/** v086：真 EcpayPaymentAttempt 只從確切已落盤的前手成功憑據抽出店家提醒 claim，不寫帳本。 */
declare(strict_types=1);

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	function current_time( string $format ): string { return '2026-12-04 12:00:00'; }
	function wp_remote_post( ...$args ) { throw new \RuntimeException( 'unexpected HTTP' ); }
	function wp_mail( ...$args ) { throw new \RuntimeException( 'unexpected mail' ); }
}

namespace YangSheep\YSCartEcpay\Support {
	final class OrderPaymentDetail {
		public static array $detail = []; public static int $writes = 0;
		public static function mutate( int $id, callable $mutator, mixed ...$unused ): object {
			$decision = null; $next = $mutator( self::$detail, 1, $decision );
			if ( is_array( $next ) ) { self::$detail = $next; ++self::$writes; }
			return new class( is_array( $next ), $decision ) {
				public function __construct( private bool $persisted, private mixed $decision ) {}
				public function is_persisted(): bool { return $this->persisted; }
				public function is_aborted(): bool { return ! $this->persisted; }
				public function get_decision(): mixed { return $this->decision; }
			};
		}
	}
}

namespace {
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt as Attempt;
	use YangSheep\YSCartEcpay\Support\OrderPaymentDetail as Store;
	// 整合 W5：本線 EcpayPaymentAttempt 的金額解析走 EcpayAmount（解析線）。
	require dirname( __DIR__, 2 ) . '/src/Support/EcpayAmount.php';
	require dirname( __DIR__, 2 ) . '/src/Payment/EcpayPaymentAttempt.php';
	$fail = 0; $count = 0;
	function check( bool $ok, string $label ): void { ++$GLOBALS['count']; if ( ! $ok ) { ++$GLOBALS['fail']; echo 'FAIL ' . $label . "\n"; } }
	$order = (object) [ 'id' => 85, 'status' => 'pending' ];
	$mtn = 'YS85TABC'; $entry_key = hash( 'sha256', 'ecpay|85|' . $mtn );
	// Immutable archived claim fixture, in the published v1 schema's canonical key order.
	$immutable = [
		'schema' => 1, 'order_id' => 85, 'provider' => 'ecpay', 'gateway_id' => 'ys_ec_ecpay_cvs', 'payment_family' => 'cvs', 'mer_trade_no' => $mtn,
		'pay_no_digest' => str_repeat( '1', 64 ), 'expire_digest' => str_repeat( '2', 64 ), 'bank_digest' => '', 'amount' => 1290, 'currency' => 'TWD', 'merchant_digest' => hash( 'sha256', '3002607' ),
		'environment' => 'stage', 'predecessor_generation' => 1, 'predecessor_nonce_digest' => str_repeat( '3', 64 ), 'predecessor_dispatch_digest' => str_repeat( '4', 64 ),
		'successor_generation' => 2, 'successor_nonce_digest' => str_repeat( '5', 64 ), 'successor_dispatch_digest' => str_repeat( '6', 64 ), 'successor_gateway_id' => 'ys_ec_bank_transfer', 'archived_at' => '2026-12-04 11:00:00',
	];
	$entry = $immutable + [
		'claim_digest' => hash( 'sha256', (string) json_encode( $immutable, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ), 'state' => 'open', 'last_action' => '', 'last_rtn_code' => '', 'last_trade_no' => '', 'last_trade_no_digest' => '', 'last_callback_evidence_digest' => '', 'last_callback_at' => null, 'anomalies' => [],
	];
	Store::$detail = [ Attempt::LATE_SETTLEMENT_KEY => [ 'schema' => 1, 'entries' => [ $entry_key => $entry ] ], 'foreign' => [ 'keep' => true ] ];
	$first = [ 'MerchantID' => '3002607', 'MerchantTradeNo' => $mtn, 'TradeAmt' => '1290', 'TradeNo' => 'firsttrade', 'PaymentType' => 'CVS_CVS', 'RtnCode' => '1' ];
	$r1 = Attempt::record_historical_callback( $order, $first, '3002607', 'stage', Attempt::ACTION_SUCCESS );
	$after_first = Store::$detail;
	$second = array_replace( $first, [ 'TradeNo' => 'secondtrade' ] );
	$r2 = Attempt::record_historical_callback( $order, $second, '3002607', 'stage', Attempt::ACTION_SUCCESS );
	$after_second = Store::$detail;
	$old_entry = $after_first[Attempt::LATE_SETTLEMENT_KEY]['entries'][$entry_key];
	$new_entry = $after_second[Attempt::LATE_SETTLEMENT_KEY]['entries'][$entry_key];
	$without_anomalies = $new_entry; $without_anomalies['anomalies'] = [];
	check( Attempt::LATE_CALLBACK_PERSISTED === $r1 && 'paid_manual' === $old_entry['state'], 'R01_real_recorder_persists_first_verified_payment' );
	check( Attempt::LATE_CALLBACK_ANOMALY_PERSISTED === $r2 && 1 === count( $new_entry['anomalies'] ), 'R02_real_recorder_persists_second_trade_as_anomaly' );
	check( $without_anomalies === $old_entry && 'firsttrade' === $new_entry['last_trade_no'], 'R03_second_payment_never_rewrites_first_cash_authority' );
	$reordered_before_extractor = $after_second; $before_key = array_key_first( $new_entry['anomalies'] );
	$reordered_before_extractor[Attempt::LATE_SETTLEMENT_KEY]['entries'][$entry_key]['anomalies'][$before_key] = array_reverse( $new_entry['anomalies'][$before_key], true );
	Store::$detail = $reordered_before_extractor;
	$before_replay = Attempt::record_historical_callback( $order, $second, '3002607', 'stage', Attempt::ACTION_SUCCESS );
	check( Attempt::LATE_CALLBACK_ANOMALY_PERSISTED === $before_replay && $reordered_before_extractor === Store::$detail, 'R03b_real_recorder_accepts_reordered_same_cash_replay_without_ledger_change' );
	Store::$detail = $after_second;
	if ( ! method_exists( Attempt::class, 'historical_paid_notice_claim' ) ) {
		check( false, 'R04_second_verified_trade_has_no_public_notice_claim_extractor' );
		echo 'V086_RESULT ' . $fail . '/' . $count . "\n"; exit( 1 );
	}
	$writes = Store::$writes; $before = Store::$detail;
	$c1 = Attempt::historical_paid_notice_claim( $order, $after_first, $first, '3002607', 'stage' );
	$c2 = Attempt::historical_paid_notice_claim( $order, $after_second, $second, '3002607', 'stage' );
	check( is_array( $c1 ) && 'firsttrade' === $c1['trade_no'] && false === $c1['duplicate'] && $old_entry === $c1['entry'] && $entry_key === $c1['entry_key'], 'R05_first_payment_returns_exact_original_notice_claim' );
	check( is_array( $c2 ) && 'secondtrade' === $c2['trade_no'] && 1290 === $c2['amount'] && true === $c2['duplicate'] && $new_entry === $c2['entry'], 'R06_second_verified_payment_returns_distinct_cash_notice_claim' );
	check( $writes === Store::$writes && $before === Store::$detail, 'R07_notice_extractor_is_read_only' );
	Attempt::record_historical_callback( $order, $second, '3002607', 'stage', Attempt::ACTION_SUCCESS );
	check( $after_second === Store::$detail && $c2 === Attempt::historical_paid_notice_claim( $order, Store::$detail, $second, '3002607', 'stage' ), 'R08_second_payment_replay_retains_one_exact_anomaly' );
	foreach ( [ 'amount' => [ 'TradeAmt' => '1291' ], 'merchant' => [ 'MerchantID' => 'foreign' ], 'family' => [ 'PaymentType' => 'Credit' ], 'not_success' => [ 'RtnCode' => '0' ], 'missing_trade' => [ 'TradeNo' => '' ], 'unknown_trade' => [ 'TradeNo' => 'thirdtrade' ] ] as $name => $change ) {
		check( null === Attempt::historical_paid_notice_claim( $order, $after_second, array_replace( $second, $change ), '3002607', 'stage' ), 'R09_' . $name . '_cannot_claim_payment_notice' );
	}
	check( null === Attempt::historical_paid_notice_claim( $order, $after_second, $second, 'foreign', 'stage' ), 'R10_wrong_verified_merchant_rejected' );
	check( null === Attempt::historical_paid_notice_claim( $order, $after_second, $second, '3002607', 'live' ), 'R11_wrong_verified_environment_rejected' );
	check( null === Attempt::historical_paid_notice_claim( (object) [ 'id' => 86 ], $after_second, $second, '3002607', 'stage' ), 'R12_wrong_order_rejected' );
	$anomaly_key = array_key_first( $new_entry['anomalies'] );
	foreach ( [ 'receipt_mismatch', 'trade_no_missing', 'divergent_after_terminal' ] as $reason ) {
		$d = $after_second; $a = $new_entry['anomalies'][$anomaly_key]; $a['reason'] = $reason;
		$k = hash( 'sha256', 'ecpay-anomaly|85|' . $mtn . '|' . $reason . '|' . $a['evidence_digest'] );
		$d[Attempt::LATE_SETTLEMENT_KEY]['entries'][$entry_key]['anomalies'] = [ $k => $a ];
		check( null === Attempt::historical_paid_notice_claim( $order, $d, $second, '3002607', 'stage' ), 'R13_' . $reason . '_is_not_verified_second_cash' );
	}
	foreach ( [ 'amount' => 1, 'trade_no' => 'othertrade', 'merchant_digest' => str_repeat( 'a', 64 ), 'environment' => 'live', 'action' => 'failure', 'rtn_code' => '0' ] as $field => $value ) {
		$d = $after_second; $d[Attempt::LATE_SETTLEMENT_KEY]['entries'][$entry_key]['anomalies'][$anomaly_key][$field] = $value;
		check( null === Attempt::historical_paid_notice_claim( $order, $d, $second, '3002607', 'stage' ), 'R14_anomaly_' . $field . '_must_equal_current_callback' );
	}
	$d = $after_second; unset( $d[Attempt::LATE_SETTLEMENT_KEY]['entries'][$entry_key]['anomalies'][$anomaly_key] );
	check( null === Attempt::historical_paid_notice_claim( $order, $d, $second, '3002607', 'stage' ), 'R15_no_durable_matching_anomaly_rejected' );
	$d = $after_second; $d[Attempt::LATE_SETTLEMENT_KEY]['entries'][$entry_key]['claim_digest'] = str_repeat( '0', 64 );
	check( null === Attempt::historical_paid_notice_claim( $order, $d, $second, '3002607', 'stage' ), 'R16_invalid_original_claim_rejected' );
	$d = $after_second; $a = $new_entry['anomalies'][$anomaly_key]; $a['evidence_digest'] = str_repeat( 'f', 64 );
	$k = hash( 'sha256', 'ecpay-anomaly|85|' . $mtn . '|divergent_after_paid|' . $a['evidence_digest'] ); $d[Attempt::LATE_SETTLEMENT_KEY]['entries'][$entry_key]['anomalies'] = [ $k => $a ];
	check( null === Attempt::historical_paid_notice_claim( $order, $d, $second, '3002607', 'stage' ), 'R17_durable_anomaly_must_name_exact_callback_evidence' );
	$d = $after_second; $d[Attempt::LATE_SETTLEMENT_KEY]['entries'][$entry_key]['anomalies'][$anomaly_key] = array_reverse( $new_entry['anomalies'][$anomaly_key], true );
	$reordered = Attempt::historical_paid_notice_claim( $order, $d, $second, '3002607', 'stage' );
	check( is_array( $reordered ) && 'secondtrade' === $reordered['trade_no'] && true === $reordered['duplicate'], 'R18_JSON_object_key_order_does_not_change_verified_cash_identity' );
	Store::$detail = $d;
	$replay = Attempt::record_historical_callback( $order, $second, '3002607', 'stage', Attempt::ACTION_SUCCESS );
	check( Attempt::LATE_CALLBACK_ANOMALY_PERSISTED === $replay && $d === Store::$detail && 1 === count( Store::$detail[Attempt::LATE_SETTLEMENT_KEY]['entries'][$entry_key]['anomalies'] ), 'R19_reordered_existing_anomaly_replay_preserves_ledger_and_one_fact' );
	check( $reordered === Attempt::historical_paid_notice_claim( $order, Store::$detail, $second, '3002607', 'stage' ), 'R20_reordered_replay_keeps_original_exact_notice_claim' );
	$d[Attempt::LATE_SETTLEMENT_KEY]['entries'][$entry_key]['anomalies'][$anomaly_key]['amount'] = '1290';
	check( null === Attempt::historical_paid_notice_claim( $order, $d, $second, '3002607', 'stage' ), 'R21_same_numeric_string_is_not_integer_cash_amount' );
	check( null === Attempt::historical_paid_notice_claim( $order, $after_first, $first, 'foreign', 'stage' ), 'R22_first_payment_wrong_verified_merchant_rejected' );
	check( null === Attempt::historical_paid_notice_claim( $order, $after_first, $first, '3002607', 'live' ), 'R23_first_payment_wrong_verified_environment_rejected' );
	check( null === Attempt::historical_paid_notice_claim( $order, $after_first, array_replace( $first, [ 'PaymentType' => 'Credit' ] ), '3002607', 'stage' ), 'R24_first_payment_wrong_payment_family_rejected' );
	$d = $after_second; $d[Attempt::LATE_SETTLEMENT_KEY]['entries'][$entry_key]['anomalies'][$anomaly_key]['unrecognized'] = true;
	check( null === Attempt::historical_paid_notice_claim( $order, $d, $second, '3002607', 'stage' ), 'R25_extra_anomaly_field_rejected' );
	echo 'V086_RESULT ' . $fail . '/' . $count . "\n";
	exit( $fail ? 1 : 0 );
}
