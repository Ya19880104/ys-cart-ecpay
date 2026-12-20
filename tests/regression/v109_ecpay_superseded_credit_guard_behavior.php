<?php
/**
 * v109：真 EcpayPaymentAttempt 交給核心「已被取代的付款嘗試入帳」（YS CART 3.0.6 credit_superseded_payment()）的身分、guard 與入帳規格。
 *
 * 期望（全部手寫）：
 *   - superseded_credit_claim()：送出編號不是目前那一次（目前付款嘗試的 id、根層 mer_trade_no／ecpay_merchant_trade_no 都不是它），
 *     而且付款嘗試歷史裡有一筆身分相符（送出編號、provider ecpay、付款方式是綠界的、金額、商店代號、環境；語意比照
 *     historical_callback_matches()）才回身分；付款方式取那一筆的 payment_method（沒有就取歸檔的付款嘗試），兩者都有而不同就不算。
 *     同一個送出編號有兩筆時取最新的一筆。fields 只帶綠界的欄位（不帶核心的 mer_trade_no，也不帶 ecpay_operation_key），
 *     另補已證明的事實（送出編號、金額、商店代號、環境、provider、付款方式）。
 *   - superseded_credit_guard()：在核心這一次 CAS 讀到的最新一列上重驗同一件事，另要求付款方式等於身分的那一個；沒有訂單列不認。
 *   - superseded_credit_spec()：provider ecpay、identity＝送出編號、currency TWD；retire_keys＝綠界的歷史欄位扣掉 mer_trade_no；
 *     fields＝身分的欄位加上回呼的證據欄位（只收綠界歷史欄位、純量值）。每個鍵都符合核心 3.0.6 的鍵名規則、不是核心自己的鍵。
 *
 * Run: php -n -d sys_temp_dir=<暫存目錄> tests/regression/v109_ecpay_superseded_credit_guard_behavior.php
 */
declare(strict_types=1);

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	function current_time( string $format ): string { unset( $format ); return '2026-12-16 12:00:00'; }
	function wp_remote_post( ...$args ) { throw new \RuntimeException( 'unexpected HTTP' ); }
}

namespace YangSheep\Ecommerce\Services\Payment {
	/** 核心 YSPaymentAttempt 的唯讀部分（鍵名與 current() 照核心）。 */
	final class YSPaymentAttempt {
		public const KEY         = 'ys_payment_attempt';
		public const HISTORY_KEY = 'ys_payment_attempt_history';
		public static function current( array $detail ): array {
			return is_array( $detail[ self::KEY ] ?? null ) ? $detail[ self::KEY ] : [];
		}
	}
}

namespace {
	use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt as CoreAttempt;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt as Attempt;

	require dirname( __DIR__, 2 ) . '/src/Support/EcpayAmount.php';
	require dirname( __DIR__, 2 ) . '/src/Payment/EcpayPaymentAttempt.php';

	$fail  = 0;
	$count = 0;
	$check = static function ( bool $ok, string $label, mixed $context = null ) use ( &$fail, &$count ): void {
		++$count;
		if ( ! $ok ) {
			++$fail;
			echo 'FAIL ' . $label . ( null === $context ? '' : ' -- ' . json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n";
		}
	};
	foreach ( [ 'superseded_credit_claim', 'superseded_credit_guard', 'superseded_credit_spec' ] as $method ) {
		if ( ! method_exists( Attempt::class, $method ) ) {
			$check( false, 'G00_method_exists_' . $method );
		}
	}
	if ( $fail > 0 ) {
		echo 'V109_RESULT ' . $fail . '/' . $count . "\n";
		exit( 1 );
	}

	$mtn        = 'YS7TOLD1';
	$old_fields = [
		'mer_trade_no'            => $mtn,
		'ecpay_merchant_trade_no' => $mtn,
		'ecpay_operation_key'     => str_repeat( 'a', 64 ),
		'ecpay_charged_amount'    => 1290,
		'ecpay_environment'       => 'stage',
		'ecpay_merchant_id'       => '3002607',
		'payment_provider'        => 'ecpay',
		'payment_method'          => 'ys_ec_ecpay_credit',
		'gwsr'                    => 'OLD-GWSR',
		'ecpay_payment_type'      => 'Credit_CreditCard',
	];
	$old_attempt = [ 'id' => $mtn, 'generation' => 1, 'nonce' => str_repeat( '1', 32 ), 'provider' => 'ecpay', 'gateway_id' => 'ys_ec_ecpay_credit', 'started_at' => '2026-12-16 10:00:00' ];
	$history_entry = [ 'attempt' => $old_attempt, 'fields' => $old_fields, 'retired_at' => '2026-12-16 10:30:00' ];
	$detail = [
		'mer_trade_no'            => 'YS7TNEW2',
		'ecpay_merchant_trade_no' => 'YS7TNEW2',
		'ecpay_charged_amount'    => 1290,
		'ecpay_merchant_id'       => '3002607',
		'ecpay_environment'       => 'stage',
		'payment_provider'        => 'ecpay',
		'payment_method'          => 'ys_ec_ecpay_atm',
		CoreAttempt::KEY          => [ 'id' => 'YS7TNEW2', 'generation' => 2, 'nonce' => str_repeat( '2', 32 ), 'provider' => 'ecpay', 'gateway_id' => 'ys_ec_ecpay_atm', 'started_at' => '2026-12-16 10:30:00' ],
		CoreAttempt::HISTORY_KEY  => [ $history_entry ],
	];
	$order = (object) [ 'id' => 7, 'total' => '1290.00', 'currency' => 'TWD' ];
	$row   = (object) [ 'id' => 7, 'total' => '1290.00', 'currency' => 'TWD', 'gateway_id' => 'ys_ec_ecpay_atm', 'payment_method' => 'ys_ec_ecpay_atm' ];
	$claim_of = static fn ( array $d, ?object $o = null, string $m = 'YS7TOLD1', int $amount = 1290, string $merchant = '3002607', string $env = 'stage' ): ?array
		=> Attempt::superseded_credit_claim( $o ?? $order, $d, $m, $amount, $merchant, $env );
	$with_entry = static function ( array $d, array $field_changes = [], ?array $attempt = null, array $unset = [] ) use ( $history_entry ): array {
		$entry = $history_entry;
		$entry['fields'] = array_replace( $entry['fields'], $field_changes );
		foreach ( $unset as $key ) {
			unset( $entry['fields'][ $key ] );
		}
		if ( null !== $attempt ) {
			$entry['attempt'] = $attempt;
		}
		$d[ CoreAttempt::HISTORY_KEY ] = [ $entry ];
		return $d;
	};

	// 身分：歷史裡身分相符、不是目前那一次。
	$claim = $claim_of( $detail );
	$check( is_array( $claim ) && 'ys_ec_ecpay_credit' === ( $claim['gateway_id'] ?? null ) && $mtn === ( $claim['merchant_trade_no'] ?? null )
		&& 1290 === ( $claim['charged_amount'] ?? null ) && '3002607' === ( $claim['merchant_id'] ?? null ) && 'stage' === ( $claim['environment'] ?? null ),
		'G01_history_match_returns_superseded_identity', $claim );
	$expected_fields = [
		'ecpay_merchant_trade_no' => $mtn,
		'ecpay_charged_amount'    => 1290,
		'ecpay_environment'       => 'stage',
		'ecpay_merchant_id'       => '3002607',
		'payment_provider'        => 'ecpay',
		'payment_method'          => 'ys_ec_ecpay_credit',
		'gwsr'                    => 'OLD-GWSR',
		'ecpay_payment_type'      => 'Credit_CreditCard',
	];
	$fields = is_array( $claim['fields'] ?? null ) ? $claim['fields'] : null;
	ksort( $expected_fields );
	if ( is_array( $fields ) ) {
		ksort( $fields );
	}
	$check( $expected_fields === $fields, 'G02_claim_fields_are_ecpay_history_fields_without_core_or_operation_keys', $fields );

	// guard：最新一列上重驗。
	$guard = is_array( $claim ) ? Attempt::superseded_credit_guard( $claim ) : static fn (): bool => false;
	$check( true === $guard( $detail, $row ), 'G03_guard_accepts_same_fresh_row' );
	$fresh = $detail;
	$fresh[ CoreAttempt::KEY ]['id'] = $mtn;
	$check( false === $guard( $fresh, $row ), 'G04_guard_rejects_when_current_attempt_is_this_merchant_trade_no' );
	$fresh = $detail;
	$fresh['mer_trade_no'] = $mtn;
	$check( false === $guard( $fresh, $row ), 'G05_guard_rejects_when_root_mer_trade_no_is_this_one' );
	$fresh = $detail;
	$fresh['ecpay_merchant_trade_no'] = $mtn;
	$check( false === $guard( $fresh, $row ), 'G05b_guard_rejects_when_root_ecpay_merchant_trade_no_is_this_one' );
	$fresh = $detail;
	$fresh[ CoreAttempt::HISTORY_KEY ] = [];
	$check( false === $guard( $fresh, $row ), 'G06_guard_rejects_when_history_entry_is_gone' );
	// 歷史只剩另一個送出編號的項目（其他事實都相符）：不能拿來證明這一次。
	$other_mtn = $with_entry( $detail, [ 'mer_trade_no' => 'YS7TOLD9', 'ecpay_merchant_trade_no' => 'YS7TOLD9' ], array_replace( $old_attempt, [ 'id' => 'YS7TOLD9' ] ) );
	$check( false === $guard( $other_mtn, $row ), 'G06b_guard_rejects_history_entry_of_another_merchant_trade_no' );
	$check( null === $claim_of( $other_mtn ), 'G06c_history_entry_of_another_merchant_trade_no_has_no_claim' );
	$check( false === $guard( $with_entry( $detail, [ 'ecpay_charged_amount' => 1300 ] ), $row ), 'G07_guard_rejects_changed_history_amount' );
	$check( false === $guard( $with_entry( $detail, [ 'ecpay_merchant_id' => '2000132' ] ), $row ), 'G08_guard_rejects_changed_history_merchant' );
	$check( false === $guard( $with_entry( $detail, [ 'ecpay_environment' => 'live' ] ), $row ), 'G08b_guard_rejects_changed_history_environment' );
	$check( false === $guard( $with_entry( $detail, [ 'payment_method' => 'ys_ec_ecpay_atm' ], array_replace( $old_attempt, [ 'gateway_id' => 'ys_ec_ecpay_atm' ] ) ), $row ),
		'G09_guard_rejects_history_entry_for_another_payment_method' );
	$check( false === $guard( $detail, null ), 'G10_guard_rejects_without_fresh_row' );
	$check( false === $guard( $with_entry( $detail, [ 'payment_provider' => 'payuni' ] ), $row ), 'G10b_guard_rejects_non_ecpay_history_entry' );

	// 身分不成立的情況。
	$check( null === $claim_of( $detail, null, $mtn, 1300 ), 'G11_amount_mismatch_has_no_claim' );
	$check( null === $claim_of( $detail, null, $mtn, 1290, '2000132' ), 'G11b_merchant_mismatch_has_no_claim' );
	$check( null === $claim_of( $detail, null, $mtn, 1290, '3002607', 'live' ), 'G11c_environment_mismatch_has_no_claim' );
	$check( null === $claim_of( $with_entry( $detail, [ 'payment_provider' => 'payuni' ] ) ), 'G11d_non_ecpay_provider_field_has_no_claim' );
	$check( null === $claim_of( $with_entry( $detail, [], array_replace( $old_attempt, [ 'provider' => 'shopline' ] ) ) ), 'G11e_non_ecpay_attempt_has_no_claim' );
	$check( null === $claim_of( $detail, null, 'YS-7TOLD1' ), 'G11f_non_canonical_merchant_trade_no_has_no_claim' );
	// 歷史裡也記著同一個不合格式的送出編號：照樣不認（身分與 guard 都不放行）。
	$odd = $with_entry( $detail, [ 'mer_trade_no' => 'YS-7TOLD1', 'ecpay_merchant_trade_no' => 'YS-7TOLD1' ], array_replace( $old_attempt, [ 'id' => 'YS-7TOLD1' ] ) );
	$check( null === $claim_of( $odd, null, 'YS-7TOLD1' ), 'G11k_non_canonical_history_merchant_trade_no_has_no_claim' );
	$odd_guard = Attempt::superseded_credit_guard( [ 'gateway_id' => 'ys_ec_ecpay_credit', 'merchant_trade_no' => 'YS-7TOLD1', 'charged_amount' => 1290, 'merchant_id' => '3002607', 'environment' => 'stage' ] );
	$check( false === $odd_guard( $odd, $row ), 'G11l_non_canonical_history_merchant_trade_no_guard_rejects' );
	$check( null === $claim_of( $detail, null, $mtn, 1290, '3002607', 'prod' ), 'G11g_unknown_environment_has_no_claim' );
	$check( null === $claim_of( $detail, null, $mtn, 0 ), 'G11h_zero_amount_has_no_claim' );
	$check( null === $claim_of( $detail, null, $mtn, 1290, '' ), 'G11i_empty_merchant_has_no_claim' );
	$check( null === $claim_of( $with_entry( $detail, [ 'payment_method' => 'ys_ec_payuni_credit' ] ) ), 'G11j_non_ecpay_payment_method_has_no_claim' );
	$current_is_this = $detail;
	$current_is_this[ CoreAttempt::KEY ]['id'] = $mtn;
	$check( null === $claim_of( $current_is_this ), 'G12_current_attempt_is_not_superseded' );
	$root_is_this = $detail;
	$root_is_this['mer_trade_no'] = $mtn;
	$check( null === $claim_of( $root_is_this ), 'G12b_root_mer_trade_no_is_not_superseded' );
	$alias_is_this = $detail;
	$alias_is_this['ecpay_merchant_trade_no'] = $mtn;
	$check( null === $claim_of( $alias_is_this ), 'G12c_root_ecpay_merchant_trade_no_is_not_superseded' );
	$no_history = $detail;
	unset( $no_history[ CoreAttempt::HISTORY_KEY ] );
	$check( null === $claim_of( $no_history ), 'G12d_no_history_has_no_claim' );

	// 舊的歸檔項目沒有建單金額：比訂單總額（身分用進來時的訂單、guard 用最新一列）。
	$legacy = $with_entry( $detail, [], null, [ 'ecpay_charged_amount' ] );
	$legacy_claim = $claim_of( $legacy );
	$check( is_array( $legacy_claim ) && 1290 === ( $legacy_claim['fields']['ecpay_charged_amount'] ?? null ), 'G13_legacy_entry_uses_order_total', $legacy_claim );
	$check( null === $claim_of( $legacy, (object) [ 'id' => 7, 'total' => '1300.00', 'currency' => 'TWD' ] ), 'G13b_legacy_entry_order_total_mismatch_has_no_claim' );
	$legacy_guard = is_array( $legacy_claim ) ? Attempt::superseded_credit_guard( $legacy_claim ) : static fn (): bool => false;
	$check( true === $legacy_guard( $legacy, $row ), 'G13c_legacy_guard_uses_fresh_row_total' );
	$check( false === $legacy_guard( $legacy, (object) [ 'id' => 7, 'total' => '1300.00', 'currency' => 'TWD' ] ), 'G13d_legacy_guard_rejects_changed_fresh_total' );
	// 金額 0 一律不成立（舊項目比訂單總額時，訂單總額 0 也不行）。
	$zero_order = (object) [ 'id' => 7, 'total' => '0.00', 'currency' => 'TWD' ];
	$check( null === $claim_of( $legacy, $zero_order, $mtn, 0 ), 'G13e_zero_amount_on_zero_total_order_has_no_claim' );
	$zero_guard = Attempt::superseded_credit_guard( [ 'gateway_id' => 'ys_ec_ecpay_credit', 'merchant_trade_no' => $mtn, 'charged_amount' => 0, 'merchant_id' => '3002607', 'environment' => 'stage' ] );
	$check( false === $zero_guard( $legacy, $zero_order ), 'G13f_zero_amount_guard_rejects_on_zero_total_order' );

	// 付款方式的來源。
	$check( null === $claim_of( $with_entry( $detail, [], [], [ 'payment_method' ] ) ), 'G14_no_payment_method_anywhere_has_no_claim' );
	$from_attempt = $claim_of( $with_entry( $detail, [], null, [ 'payment_method' ] ) );
	$check( is_array( $from_attempt ) && 'ys_ec_ecpay_credit' === $from_attempt['gateway_id'], 'G14b_payment_method_falls_back_to_archived_attempt', $from_attempt );
	// 歷史欄位沒有付款方式時，交給核心的欄位仍要帶付款方式（取自那一次的付款嘗試）。
	$check( is_array( $from_attempt ) && 'ys_ec_ecpay_credit' === ( $from_attempt['fields']['payment_method'] ?? null ), 'G14b2_claim_fields_carry_payment_method_from_attempt', $from_attempt );
	$check( null === $claim_of( $with_entry( $detail, [ 'payment_method' => 'ys_ec_ecpay_credit_installment' ] ) ), 'G14c_field_and_attempt_payment_method_disagree_has_no_claim' );
	// 歷史欄位的付款方式有值但不是字串（讀不懂）：不改用付款嘗試的，整筆不認。
	$check( null === $claim_of( $with_entry( $detail, [ 'payment_method' => 123 ] ) ), 'G14d_unreadable_payment_method_field_has_no_claim' );

	// 同一個送出編號兩筆：取最新的一筆。
	$two = $detail;
	$older = $history_entry;
	$older['fields']['gwsr'] = 'G-OLDER';
	$newer = $history_entry;
	$newer['fields']['gwsr'] = 'G-NEWER';
	$two[ CoreAttempt::HISTORY_KEY ] = [ $older, $newer ];
	$two_claim = $claim_of( $two );
	$check( 'G-NEWER' === ( $two_claim['fields']['gwsr'] ?? null ), 'G15_latest_matching_history_entry_wins', $two_claim );

	// 已證明的事實補進 fields（歷史項目沒有這些欄位時）。
	$sparse = $with_entry( $detail, [], null, [ 'ecpay_merchant_id', 'ecpay_environment', 'payment_provider', 'gwsr', 'ecpay_payment_type', 'ecpay_operation_key' ] );
	$sparse_claim = $claim_of( $sparse );
	$sparse_fields = is_array( $sparse_claim['fields'] ?? null ) ? $sparse_claim['fields'] : null;
	if ( is_array( $sparse_fields ) ) {
		ksort( $sparse_fields );
	}
	$check( [ 'ecpay_charged_amount' => 1290, 'ecpay_environment' => 'stage', 'ecpay_merchant_id' => '3002607', 'ecpay_merchant_trade_no' => $mtn, 'payment_method' => 'ys_ec_ecpay_credit', 'payment_provider' => 'ecpay' ] === $sparse_fields,
		'G16_proven_identity_facts_fill_missing_fields', $sparse_fields );
	$nonscalar = $claim_of( $with_entry( $detail, [ 'gwsr' => [ 'nested' ] ] ) );
	$check( is_array( $nonscalar ) && ! array_key_exists( 'gwsr', $nonscalar['fields'] ), 'G16b_non_scalar_history_field_is_dropped', $nonscalar );

	// 入帳規格。
	$spec = is_array( $claim ) ? Attempt::superseded_credit_spec( $claim, [
		'gwsr'               => 'NEW-GWSR',
		'ecpay_payment_type' => 'Credit_CreditCard',
		'ecpay_stage'        => '0',
		'mer_trade_no'       => 'NOT-ALLOWED',
		'ecpay_operation_key' => 'NOT-ALLOWED',
		'trade_no'           => 'NOT-ALLOWED',
		'ecpay_unknown'      => 'NOT-ALLOWED',
		'ecpay_eci'          => [ 'nested' ],
	] ) : [];
	$check( 'ecpay' === ( $spec['provider'] ?? null ) && 'ys_ec_ecpay_credit' === ( $spec['gateway_id'] ?? null ) && $mtn === ( $spec['identity'] ?? null ) && 'TWD' === ( $spec['currency'] ?? null ),
		'G17_spec_identity_currency_and_provider', $spec );
	$expected_retire = [
		'ecpay_merchant_trade_no', 'ecpay_operation_key', 'ecpay_charged_amount', 'ecpay_environment', 'ecpay_merchant_id', 'payment_provider', 'payment_method',
		'gwsr', 'ecpay_payment_type', 'ecpay_stage', 'ecpay_stast', 'ecpay_staed', 'ecpay_red_dan', 'ecpay_red_de_amt', 'ecpay_red_ok_amt', 'ecpay_red_yet',
		'ecpay_eci', 'ecpay_installment_fallback', 'ecpay_ecpg_flow', 'ecpay_ecpg_member_id', 'ecpay_ecpg_source', 'ecpay_auth_code',
	];
	$check( $expected_retire === ( $spec['retire_keys'] ?? null ), 'G17b_spec_retires_ecpay_history_keys_except_core_mer_trade_no', $spec['retire_keys'] ?? null );
	$spec_fields = is_array( $spec['fields'] ?? null ) ? $spec['fields'] : [];
	$want_fields = array_replace( $expected_fields, [ 'gwsr' => 'NEW-GWSR', 'ecpay_stage' => '0' ] );
	ksort( $want_fields );
	ksort( $spec_fields );
	$check( $want_fields === $spec_fields, 'G17c_spec_fields_add_allowlisted_scalar_evidence_only', $spec_fields );
	$core_protected = [ 'ys_payment_attempt', 'ys_payment_attempt_history', 'ys_payment_dispatch', 'trade_no', 'gateway_trade_no', 'mer_trade_no', 'auth_code', 'paid_amount', 'payment_type', 'trade_status', 'notes', 'refunds', 'type' ];
	$keys_ok = true;
	foreach ( array_merge( (array) ( $spec['retire_keys'] ?? [] ), array_keys( $spec_fields ) ) as $key ) {
		$keys_ok = $keys_ok && is_string( $key ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $key ) && ! in_array( $key, $core_protected, true );
	}
	foreach ( $spec_fields as $value ) {
		$keys_ok = $keys_ok && is_scalar( $value );
	}
	$check( $keys_ok && array_is_list( (array) ( $spec['retire_keys'] ?? [] ) ), 'G18_spec_keys_pass_core_key_rules_and_avoid_core_keys' );

	echo 'V109_RESULT ' . $fail . '/' . $count . "\n";
	exit( $fail ? 1 : 0 );
}
