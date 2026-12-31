<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Payment;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Services\Payment\YSBankTransferMethodId;
use YangSheep\Ecommerce\Services\Payment\YSManualCollectionRecord;
use YangSheep\Ecommerce\Services\Payment\YSOutstandingPaymentCodes;
use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore;
use YangSheep\Ecommerce\Services\Payment\YSSettledOriginalPayment;
use YangSheep\Ecommerce\Services\Payment\YSUsedPaymentCode;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\YSCartEcpay\Support\EcpayAmount;
use YangSheep\YSCartEcpay\Support\DetailWriteOutcome;
use YangSheep\YSCartEcpay\Support\OrderPaymentDetail;
use YangSheep\YSCartEcpay\Support\Settings;

/**
 * ECPay's current-attempt ownership and provider-specific attempt facts.
 *
 * Order lookup is discovery only. Every writer must carry one of the claims
 * built here into the Core lifecycle CAS, where it is checked again against
 * the fresh payment_detail row.
 */
final class EcpayPaymentAttempt {
	public const ACTION_SUCCESS      = 'success';
	public const ACTION_FAILURE      = 'failure';
	public const ACTION_PAYMENT_INFO = 'payment_info';

	public const LATE_SETTLEMENT_KEY = '_ys_ecpay_late_settlements';
	public const LATE_STATE_OPEN = 'open';
	public const LATE_STATE_PROVIDER_TERMINAL = 'provider_terminal';
	public const LATE_STATE_PAID_MANUAL = 'paid_manual';
	public const LATE_CALLBACK_NOT_LATE = 'not_late';
	public const LATE_CALLBACK_REJECTED = 'rejected';
	public const LATE_CALLBACK_PERSISTED = 'persisted';
	public const LATE_CALLBACK_ANOMALY_PERSISTED = 'anomaly_persisted';
	public const LATE_CALLBACK_RETRY = 'retry';

	private const LATE_SCHEMA = 1;
	private const LATE_ENTRY_SCHEMA = 1;
	private const LATE_MAX_ENTRIES = 4;
	private const LATE_MAX_ANOMALIES = 4;
	private const OFFLINE_GATEWAYS = [
		'ys_ec_ecpay_atm' => 'atm',
		'ys_ec_ecpay_cvs' => 'cvs',
	];
	private const EXTERNAL_DELAYED_GATEWAYS = [
		'ys_ec_payuni_atm'   => true,
		'ys_ec_payuni_cvs'   => true,
		'ys_ec_shopline_atm' => true,
	];
	private const KNOWN_NON_DELAYED_GATEWAYS = [
		'ys_ec_cod'                      => true,
		'ys_ec_pickup_onsite'            => true,
		'ys_ec_test_pay'                 => true,
		'ys_ec_payuni_credit'            => true,
		'ys_ec_payuni_installment'       => true,
		'ys_ec_payuni_installment_embed' => true,
		'ys_ec_payuni_applepay'          => true,
		'ys_ec_payuni_linepay'           => true,
		'ys_ec_payuni_jkopay'            => true,
		'ys_ec_payuni_aftee'             => true,
		'ys_ec_shopline_credit'          => true,
		'ys_ec_shopline_installment'     => true,
		'ys_ec_shopline_applepay'        => true,
		'ys_ec_shopline_linepay'         => true,
		'ys_ec_shopline_jkopay'          => true,
		'ys_ec_shopline_bnpl'            => true,
	];

	/** 先前的繳費帳號或代碼還在、這次仍可重新付款時的提醒。和 YS CART 的句子相同。 */
	private const PRIOR_INSTRUMENT_NOTE = '這張訂單已經有繳費帳號或代碼。如果已經繳了，請不要再付一次；還沒繳的話，選一種方式付就好。';
	/** 先前的繳費帳號或代碼還在、這次不能重新付款時的說明。和 YS CART 的句子相同。 */
	private const PRIOR_INSTRUMENT_REFUSED = '這筆訂單先前取得的繳費帳號或代碼，系統還沒有收到繳費或失效的通知，這次不能重新付款。請用已經取得的繳費帳號或代碼繳費，避免重複繳款；需要協助請聯絡本店。';
	/** 只是不能改用這一個付款方式（會再給一組帳號或代碼，或認不得）；改選信用卡等其他方式照樣可以付。 */
	private const PRIOR_INSTRUMENT_OTHER_METHOD = '這張訂單先前取得的繳費帳號或代碼，系統還沒有收到繳費或失效的通知，所以不能改用這個付款方式。已經繳了的話，請不要再付一次；還沒繳的話，請用原本的帳號或代碼繳費，或改選其他付款方式。需要協助請聯絡本店。';

	/** Safe reconciliation facts which move to Core's bounded attempt history. */
	private const HISTORY_KEYS = [
		'mer_trade_no',
		'ecpay_merchant_trade_no',
		'ecpay_operation_key',
		'ecpay_charged_amount',
		'ecpay_environment',
		'ecpay_merchant_id',
		'payment_provider',
		'payment_method',
		'gwsr',
		'ecpay_payment_type',
		'ecpay_stage',
		'ecpay_stast',
		'ecpay_staed',
		'ecpay_red_dan',
		'ecpay_red_de_amt',
		'ecpay_red_ok_amt',
		'ecpay_red_yet',
		'ecpay_eci',
		'ecpay_installment_fallback',
		'ecpay_ecpg_flow',
		'ecpay_ecpg_member_id',
		'ecpay_ecpg_source',
		'ecpay_auth_code',
	];

	/** Detail fields a gateway may add while binding a new provider identity. */
	private const BIND_EXTRA_KEYS = [
		'ecpay_ecpg_flow'      => true,
		'ecpay_ecpg_member_id' => true,
	];

	/** @param mixed $keys @param mixed $previous_gateway_id */
	public static function contribute_history_keys( $keys, $previous_gateway_id = '' ): array {
		$base = is_array( $keys ) && array_is_list( $keys ) ? $keys : [];
		if ( ! is_string( $previous_gateway_id ) || ! self::canonical_gateway( $previous_gateway_id ) ) {
			return $base;
		}
		$out  = [];
		foreach ( array_merge( $base, self::HISTORY_KEYS ) as $key ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $key ) ) {
				$out[ $key ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * 綠界回報的這筆付款，是不是店家確認處理過、訂單已經改回等候付款的那一筆（YS CART 3.0.7 起）。是的話不是新的付款：
	 * 不入帳、不寫訂單、不通知店家。重新付款換過號之後仍然認得。沒有 YSUsedPaymentCode 的 YS CART 一律回 false。
	 *
	 * @param array<string,mixed> $detail
	 */
	public static function payment_handled_by_store( array $detail, mixed $trade_no, string $merchant_trade_no ): bool {
		$trade_no = self::provider_trade_no( $trade_no );
		return null !== $trade_no
			&& self::handled_payment_supported()
			&& YSSettledOriginalPayment::matches( $detail, $trade_no, $merchant_trade_no );
	}

	private static function handled_payment_supported(): bool {
		return class_exists( YSUsedPaymentCode::class ) && class_exists( YSSettledOriginalPayment::class );
	}

	/**
	 * 訂單目前這一組轉帳帳號或繳費代碼已經繳過，而且那筆款店家處理過：沒有還能繳的一組要保管。
	 * 登記人工收款的單，店家也可能確認處理過，但代碼顧客沒有繳過，所以還要對交易編號。
	 *
	 * @param array<string,mixed> $detail
	 */
	private static function current_code_is_used( object $order, array $detail ): bool {
		return self::payment_handled_by_store( $detail, $detail['trade_no'] ?? null, (string) ( $detail['mer_trade_no'] ?? '' ) )
			&& YSSettledOriginalPayment::current( $detail, $order->gateway_trade_no ?? null );
	}

	/**
	 * 店家登記人工收款、之後確認處理過改回等候付款：目前這一組顧客沒有繳過，換號時和剛取號的一樣要保管。
	 * 綠界另外收過這一組的錢（收款紀錄裡有它的編號）就不算。
	 *
	 * @param array<string,mixed> $detail
	 */
	private static function current_code_unpaid_after_manual_collection( object $order, array $detail ): bool {
		if ( ! self::handled_payment_supported()
			|| ! YSManualCollectionRecord::detail_is_manual_collection( $detail )
			|| ! YSSettledOriginalPayment::current( $detail, $order->gateway_trade_no ?? null ) ) {
			return false;
		}
		$receipts = wp_json_encode( [
			$detail['_ys_payment_settlement'] ?? null, // 鍵名同 YSPaymentSettlementPolicy::STATE_KEY。
			$detail[ EcpayLatePaidNotify::RECORD_KEY ] ?? null,
			$detail[ EcpayLatePaidNotify::MARKER_KEY ] ?? null,
		] );
		foreach ( [ 'trade_no', 'mer_trade_no' ] as $key ) {
			$number = $detail[ $key ] ?? null;
			if ( ! is_string( $receipts ) || ! is_string( $number ) || '' === $number || str_contains( $receipts, $number ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 前一組付款紀錄收到的每一筆錢，都是店家確認處理過的那一筆。
	 *
	 * @param array<string,mixed> $detail
	 * @param array<string,mixed> $entry
	 */
	private static function late_payments_handled_by_store( array $detail, array $entry ): bool {
		$trades = self::LATE_STATE_PAID_MANUAL === $entry['state'] ? [ $entry['last_trade_no'] ] : [];
		foreach ( $entry['anomalies'] as $anomaly ) {
			if ( self::ACTION_SUCCESS === ( $anomaly['action'] ?? null ) ) {
				$trades[] = $anomaly['trade_no'] ?? null;
			}
		}
		foreach ( $trades as $trade_no ) {
			if ( ! self::payment_handled_by_store( $detail, $trade_no, $entry['mer_trade_no'] ) ) {
				return false;
			}
		}
		return [] !== $trades;
	}

	/**
	 * 先前換掉的那一組還沒有過期：沒有指定付款方式的詢問要擋下，YS CART 才會列出那一組請顧客去繳。
	 *
	 * @param array<string,mixed> $detail
	 */
	private static function retired_code_is_usable( object $order, array $detail ): bool {
		$codes = YSOutstandingPaymentCodes::of( $order, $detail, 'ecpay_predecessor_unresolved', time() );
		return true === ( $codes['usable'] ?? false );
	}

	/**
	 * Project the one safe successor exception for an exact issued ATM/CVS code.
	 *
	 * @param array<string,mixed> $detail
	 * @return array{recognized:bool,actionable:bool,reason:string,message:string,warning:string,candidate:?array}
	 */
	public static function repay_gate( object $order, array $detail, string $successor_gateway_id ): array {
		$base = [
			'recognized' => false,
			'actionable' => false,
			'reason'     => '',
			'message'    => '',
			'warning'    => '',
			'candidate'  => null,
		];
		$ledger = self::late_ledger( $detail );
		if ( null === $ledger ) {
			return array_replace( $base, [
				'recognized' => array_key_exists( self::LATE_SETTLEMENT_KEY, $detail ),
				'reason'     => 'ecpay_predecessor_unreadable',
				'message'    => '這張訂單先前的綠界付款紀錄讀不出來，要先由本店核對，才能重新付款。請不要另外再付款，並聯絡本店。',
			] );
		}

		$order_id = (int) ( $order->id ?? 0 );
		$has_open = false;
		foreach ( $ledger['entries'] as $entry_key => $entry ) {
			if ( ! is_string( $entry_key ) || ! is_array( $entry )
				|| ! self::valid_late_entry_for_order( $entry_key, $entry, $order_id ) ) {
				return array_replace( $base, [
					'recognized' => true,
					'reason'     => 'ecpay_predecessor_unreadable',
					'message'    => '這張訂單先前的綠界付款紀錄讀不出來，要先由本店核對，才能重新付款。請不要另外再付款，並聯絡本店。',
				] );
			}
			if ( ( self::LATE_STATE_PAID_MANUAL === $entry['state']
				|| self::late_entry_has_success_anomaly( $entry ) )
				&& ! self::late_payments_handled_by_store( $detail, $entry ) ) {
				return array_replace( $base, [
					'recognized' => true,
					'reason'     => 'ecpay_predecessor_unresolved',
					'message'    => '綠界回報這張訂單先前有一筆付款成功，要先由本店核對這筆款項。請不要另外再付款，並聯絡本店。',
				] );
			}
			$has_open = $has_open || self::LATE_STATE_OPEN === $entry['state'];
		}
		if ( $has_open ) {
			$base['warning'] = self::PRIOR_INSTRUMENT_NOTE;
		}
		$gateway = is_string( $order->gateway_id ?? null ) ? (string) $order->gateway_id : '';
		$method  = is_string( $order->payment_method ?? null ) ? (string) $order->payment_method : '';
		// 目前這一筆自己就是已經取號的綠界 ATM／超商付款：下面會整張擋下，改選哪一種都不能付。
		$issued_offline = isset( self::OFFLINE_GATEWAYS[ $gateway ] )
			&& hash_equals( $gateway, $method )
			&& 'offline_payment' === (string) ( $order->status ?? '' );
		// 這一組已經繳過、店家也處理過那筆款：不用保管，也不寫進前一組付款紀錄，交核心換號。
		$used = $issued_offline && self::current_code_is_used( $order, $detail );
		$successor_delayed = '' === $successor_gateway_id
			? false
			: self::successor_may_issue_delayed_instrument( $successor_gateway_id );
		if ( $has_open && false !== $successor_delayed ) {
			return array_replace( $base, [
				'recognized' => true,
				'reason'     => 'ecpay_predecessor_unresolved',
				'message'    => $issued_offline && ! $used ? self::PRIOR_INSTRUMENT_REFUSED : self::PRIOR_INSTRUMENT_OTHER_METHOD,
			] );
		}
		if ( ! $issued_offline ) {
			return $base;
		}
		if ( $used && ( ! $has_open || '' !== $successor_gateway_id || ! self::retired_code_is_usable( $order, $detail ) ) ) {
			return $base;
		}
		$base['recognized'] = true;
		// An OPEN receipt consumes the one predecessor slot only when the current
		// order is itself another issued ECPay offline instrument. A non-offline
		// successor remains governed by Core's ordinary dispatch/status gates, so
		// a terminal successor cannot leave the order permanently unpayable.
		// PAID_MANUAL and malformed ledgers remain global blockers above.
		if ( $has_open ) {
			return array_replace( $base, [
				'reason'  => 'ecpay_predecessor_unresolved',
				'message' => self::PRIOR_INSTRUMENT_REFUSED,
			] );
		}
		if ( count( $ledger['entries'] ) >= self::LATE_MAX_ENTRIES ) {
			return array_replace( $base, [
				'reason'  => 'ecpay_predecessor_capacity_reached',
				'message' => '這張訂單的綠界付款紀錄筆數已達上限，要先由本店核對，才能重新付款。請聯絡本店，並提供訂單編號。',
			] );
		}

		$total = self::legacy_order_amount( $order );
		$currency = is_string( $order->currency ?? null ) ? (string) $order->currency : '';
		$mtn = (string) ( $detail['mer_trade_no'] ?? '' );
		$attempt = YSPaymentAttempt::current( $detail );
		$record  = YSPaymentDispatch::current( $detail );
		$operation = (string) ( $detail['ecpay_operation_key'] ?? '' );
		$handoff = is_array( $record['payable_handoff'] ?? null ) ? $record['payable_handoff'] : [];
		$pay_no = self::bounded_text( $detail['pay_no'] ?? null, 100 );
		$expires = self::bounded_text( $detail['expire_date'] ?? null, 100 );
		$bank = self::bounded_text( $detail['bank_type'] ?? null, 30 );
		// 登記人工收款時核心把付款方式、狀態、派送改成人工收款的，其他和剛取號時相同。
		$manual = self::current_code_unpaid_after_manual_collection( $order, $detail );
		$family = $manual ? self::OFFLINE_GATEWAYS[ $gateway ] : self::offline_payment_family( $detail['payment_type'] ?? null );
		$credentials = Settings::payment_credentials();
		$merchant_id = (string) ( $credentials['merchant_id'] ?? '' );
		$environment = ! empty( $credentials['test_mode'] ) ? 'stage' : 'live';

		if ( $order_id <= 0 || 'TWD' !== $currency || $total <= 0 || '' === $merchant_id
			|| ! self::required_positive_amount( $detail, 'ecpay_charged_amount', $total )
			|| ! self::canonical_merchant_trade_no( $mtn )
			|| ! self::root_aliases_match( $detail, $mtn, true )
			|| ! self::required_exact( $detail, 'payment_provider', 'ecpay' )
			|| ! self::required_exact( $detail, 'payment_method', $gateway )
			|| ! self::required_exact( $detail, 'ecpay_merchant_id', $merchant_id )
			|| ! self::required_exact( $detail, 'ecpay_environment', $environment )
			|| null === $pay_no || null === $expires
			|| ( 'atm' === self::OFFLINE_GATEWAYS[ $gateway ] && null === $bank )
			|| self::OFFLINE_GATEWAYS[ $gateway ] !== $family
			|| ( ! $manual && ! in_array( (string) ( $detail['trade_status'] ?? '' ), [ '2', '10100073' ], true ) )
			|| ! is_string( $attempt['id'] ?? null ) || ! hash_equals( $mtn, $attempt['id'] )
			|| ! self::modern_dispatch_matches(
				$detail,
				$order_id,
				$gateway,
				$operation,
				(string) ( $record['token'] ?? '' ),
				[ $manual ? YSPaymentDispatch::STATE_TERMINAL : YSPaymentDispatch::STATE_SUBMITTED ]
			)
			|| ! is_string( $handoff['operation_key'] ?? null )
			|| ! hash_equals( $operation, $handoff['operation_key'] )
			|| 'provider' !== ( $handoff['kind'] ?? null )
			|| ! is_string( $handoff['nonce'] ?? null )
			|| 1 !== preg_match( '/^[a-f0-9]{32}$/D', $handoff['nonce'] )
			|| ! is_int( $handoff['claimed_at'] ?? null ) || $handoff['claimed_at'] <= 0 ) {
			return array_replace( $base, [
				'reason'  => 'ecpay_predecessor_custody_unavailable',
				'message' => '這張訂單的綠界繳費資料不完整，或和訂單內容不符，要先由本店核對，才能重新付款。請不要另外再付款，並聯絡本店。',
			] );
		}

		$entry_key = hash( 'sha256', 'ecpay|' . $order_id . '|' . $mtn );
		if ( isset( $ledger['entries'][ $entry_key ] ) ) {
			return array_replace( $base, [
				'reason'  => 'ecpay_predecessor_unresolved',
				'message' => '這筆綠界付款已經記在先前的付款紀錄裡，要先由本店核對，才能重新付款。請不要另外再付款，並聯絡本店。',
			] );
		}

		return [
			'recognized' => true,
			'actionable' => true,
			'reason'     => '',
			'message'    => '',
			'warning'    => self::PRIOR_INSTRUMENT_NOTE,
			'candidate'  => [
				'entry_key'                  => $entry_key,
				'order_id'                   => $order_id,
				'gateway_id'                 => $gateway,
				'payment_family'             => $family,
				'mer_trade_no'               => $mtn,
				'pay_no_digest'              => hash( 'sha256', $pay_no ),
				'expire_digest'              => hash( 'sha256', $expires ),
				'bank_digest'                => null === $bank ? '' : hash( 'sha256', $bank ),
				'amount'                     => $total,
				'currency'                   => $currency,
				'merchant_digest'            => hash( 'sha256', $merchant_id ),
				'environment'                => $environment,
				'predecessor_generation'     => $attempt['generation'],
				'predecessor_nonce_digest'   => hash( 'sha256', (string) $attempt['nonce'] ),
				'predecessor_dispatch_digest'=> hash( 'sha256', $operation ),
				'successor_gateway_id'        => $successor_gateway_id,
			],
		];
	}

	/**
	 * Add the predecessor receipt to the same Core detail that rotates attempts.
	 *
	 * @param array<string,mixed> $detail
	 * @param array<string,mixed> $candidate
	 * @param array<string,mixed> $successor_attempt
	 * @param array<string,mixed> $successor_dispatch
	 * @return array<string,mixed>|null
	 */
	public static function append_for_rotation(
		array $detail,
		array $candidate,
		array $successor_attempt,
		array $successor_dispatch,
		string $successor_gateway
	): ?array {
		$ledger = self::late_ledger( $detail );
		$entry_key = $candidate['entry_key'] ?? null;
		$generation = $successor_attempt['generation'] ?? null;
		$nonce = $successor_attempt['nonce'] ?? null;
		$operation = $successor_dispatch['operation_key'] ?? null;
		$history = self::history_entries( $detail );
		$archived = [] === $history ? null : end( $history );
		$archived_attempt = is_array( $archived['attempt'] ?? null ) ? $archived['attempt'] : [];
		$archived_fields = is_array( $archived['fields'] ?? null ) ? $archived['fields'] : [];
		if ( null === $ledger || count( $ledger['entries'] ) >= self::LATE_MAX_ENTRIES
			|| ! is_string( $entry_key ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $entry_key )
			|| isset( $ledger['entries'][ $entry_key ] )
			|| ! is_int( $generation ) || $generation <= 0
			|| ! is_string( $nonce ) || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $nonce )
			|| ! is_string( $operation ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $operation )
			|| 1 !== preg_match( '/^ys_ec_[a-z0-9_]{1,90}$/D', $successor_gateway )
			|| ! is_string( $candidate['successor_gateway_id'] ?? null )
			|| ! hash_equals( $successor_gateway, $candidate['successor_gateway_id'] )
			|| ! hash_equals(
				YSPaymentDispatch::operation_key( (int) ( $candidate['order_id'] ?? 0 ), $successor_attempt ),
				$operation
			)
			|| $generation !== ( $successor_dispatch['attempt_generation'] ?? null )
			|| $nonce !== ( $successor_dispatch['attempt_nonce'] ?? null )
			|| $successor_gateway !== ( $successor_dispatch['gateway_id'] ?? null )
			|| 'ecpay' !== ( $archived_attempt['provider'] ?? null )
			|| ( $candidate['gateway_id'] ?? null ) !== ( $archived_attempt['gateway_id'] ?? null )
			|| ( $candidate['predecessor_generation'] ?? null ) !== ( $archived_attempt['generation'] ?? null )
			|| ! is_string( $archived_attempt['nonce'] ?? null )
			|| ! hash_equals( (string) ( $candidate['predecessor_nonce_digest'] ?? '' ), hash( 'sha256', $archived_attempt['nonce'] ) )
			|| ! self::root_aliases_match( $archived_fields, (string) ( $candidate['mer_trade_no'] ?? '' ), true )
			|| ! self::required_positive_amount( $archived_fields, 'ecpay_charged_amount', (int) ( $candidate['amount'] ?? 0 ) )
			|| ! self::required_exact( $archived_fields, 'payment_provider', 'ecpay' )
			|| ! self::required_exact( $archived_fields, 'payment_method', (string) ( $candidate['gateway_id'] ?? '' ) )
			|| ! self::required_exact( $archived_fields, 'ecpay_environment', (string) ( $candidate['environment'] ?? '' ) )
			|| ! is_string( $archived_fields['ecpay_merchant_id'] ?? null )
			|| ! hash_equals(
				(string) ( $candidate['merchant_digest'] ?? '' ),
				hash( 'sha256', $archived_fields['ecpay_merchant_id'] )
			)
			|| ! is_string( $archived_fields['ecpay_operation_key'] ?? null )
			|| ! hash_equals(
				(string) ( $candidate['predecessor_dispatch_digest'] ?? '' ),
				hash( 'sha256', $archived_fields['ecpay_operation_key'] )
			) ) {
			return null;
		}

		$entry = [
			'schema'                       => self::LATE_ENTRY_SCHEMA,
			'order_id'                     => (int) ( $candidate['order_id'] ?? 0 ),
			'provider'                     => 'ecpay',
			'gateway_id'                   => $candidate['gateway_id'] ?? '',
			'payment_family'               => $candidate['payment_family'] ?? '',
			'mer_trade_no'                 => $candidate['mer_trade_no'] ?? '',
			'pay_no_digest'                => $candidate['pay_no_digest'] ?? '',
			'expire_digest'                => $candidate['expire_digest'] ?? '',
			'bank_digest'                  => $candidate['bank_digest'] ?? '',
			'amount'                       => $candidate['amount'] ?? 0,
			'currency'                     => $candidate['currency'] ?? '',
			'merchant_digest'              => $candidate['merchant_digest'] ?? '',
			'environment'                  => $candidate['environment'] ?? '',
			'predecessor_generation'       => $candidate['predecessor_generation'] ?? null,
			'predecessor_nonce_digest'     => $candidate['predecessor_nonce_digest'] ?? '',
			'predecessor_dispatch_digest'  => $candidate['predecessor_dispatch_digest'] ?? '',
			'successor_generation'         => $generation,
			'successor_nonce_digest'       => hash( 'sha256', $nonce ),
			'successor_dispatch_digest'    => hash( 'sha256', $operation ),
			'successor_gateway_id'         => $successor_gateway,
			'archived_at'                  => current_time( 'mysql' ),
			'state'                        => self::LATE_STATE_OPEN,
			'last_action'                  => '',
			'last_rtn_code'                => '',
			'last_trade_no'                => '',
			'last_trade_no_digest'         => '',
			'last_callback_evidence_digest'=> '',
			'last_callback_at'             => null,
			'anomalies'                    => [],
		];
		$entry['claim_digest'] = self::late_claim_digest( $entry );
		if ( ! self::valid_late_entry_for_order( $entry_key, $entry, $entry['order_id'] ) ) {
			return null;
		}
		$ledger['entries'][ $entry_key ] = $entry;
		$detail[ self::LATE_SETTLEMENT_KEY ] = $ledger;
		return $detail;
	}

	/**
	 * Persist a signed callback against a retired receipt only.
	 *
	 * @param array<string,string> $params
	 */
	public static function record_historical_callback(
		object $order,
		array $params,
		string $merchant_id,
		string $environment,
		string $action
	): string {
		$order_id = (int) ( $order->id ?? 0 );
		$mtn = (string) ( $params['MerchantTradeNo'] ?? '' );
		$amount = EcpayAmount::from_wire( $params['TradeAmt'] ?? null ) ?? 0;
		// Do not let the late interceptor swallow a malformed *current* callback.
		// Until a canonical MTN can name an exact durable receipt, the ordinary
		// current-attempt controller remains the authority for validation/response.
		if ( $order_id <= 0 || ! self::canonical_merchant_trade_no( $mtn )
			|| '' === $merchant_id || ! in_array( $environment, [ 'stage', 'live' ], true )
			|| ! in_array( $action, [ self::ACTION_SUCCESS, self::ACTION_FAILURE, self::ACTION_PAYMENT_INFO ], true ) ) {
			return self::LATE_CALLBACK_NOT_LATE;
		}

		$outcome = OrderPaymentDetail::mutate(
			$order_id,
			static function ( array $detail, int $round, &$decision ) use ( $order_id, $params, $merchant_id, $environment, $action, $mtn, $amount ): ?array {
				unset( $round );
				if ( ! array_key_exists( self::LATE_SETTLEMENT_KEY, $detail ) ) {
					$decision = self::LATE_CALLBACK_NOT_LATE;
					return null;
				}
				$ledger = self::late_ledger( $detail );
				$key = hash( 'sha256', 'ecpay|' . $order_id . '|' . $mtn );
				$entry = null === $ledger ? null : ( $ledger['entries'][ $key ] ?? null );
				if ( null === $ledger ) {
					$decision = self::LATE_CALLBACK_RETRY;
					return null;
				}
				if ( ! is_array( $entry ) ) {
					$decision = self::LATE_CALLBACK_NOT_LATE;
					return null;
				}
				if ( ! self::valid_late_entry_for_order( $key, $entry, $order_id ) ) {
					$decision = self::LATE_CALLBACK_RETRY;
					return null;
				}
				$evidence = self::late_callback_digest( $params, $action );
				$trade_no = self::provider_trade_no( $params['TradeNo'] ?? null );
				$trade_digest = null === $trade_no ? '' : hash( 'sha256', $trade_no );
				if ( $amount <= 0
					|| ! self::late_callback_matches( $entry, $params, $merchant_id, $environment, $action, $amount ) ) {
					$reason = self::ACTION_SUCCESS === $action && null === $trade_no
						? 'trade_no_missing'
						: 'receipt_mismatch';
					$entry = self::append_late_anomaly(
						$entry,
						$params,
						$merchant_id,
						$environment,
						$action,
						$amount,
						$reason,
						$evidence
					);
					if ( null === $entry ) {
						$decision = self::LATE_CALLBACK_RETRY;
						return null;
					}
					$ledger['entries'][ $key ] = $entry;
					$detail[ self::LATE_SETTLEMENT_KEY ] = $ledger;
					$decision = self::LATE_CALLBACK_ANOMALY_PERSISTED;
					return $detail;
				}

				if ( self::LATE_STATE_PAID_MANUAL === $entry['state'] ) {
					$same_paid_callback = self::ACTION_SUCCESS === $action
						&& is_string( $trade_no )
						&& hash_equals( $trade_no, (string) $entry['last_trade_no'] )
						&& hash_equals( $trade_digest, (string) $entry['last_trade_no_digest'] )
						&& hash_equals( $evidence, (string) $entry['last_callback_evidence_digest'] );
					if ( $same_paid_callback ) {
						$decision = self::LATE_CALLBACK_PERSISTED;
						return $detail;
					}
					$entry = self::append_late_anomaly(
						$entry,
						$params,
						$merchant_id,
						$environment,
						$action,
						$amount,
						'divergent_after_paid',
						$evidence
					);
					if ( null === $entry ) {
						$decision = self::LATE_CALLBACK_RETRY;
						return null;
					}
					$ledger['entries'][ $key ] = $entry;
					$detail[ self::LATE_SETTLEMENT_KEY ] = $ledger;
					$decision = self::LATE_CALLBACK_ANOMALY_PERSISTED;
					return $detail;
				}
				if ( self::LATE_STATE_PROVIDER_TERMINAL === $entry['state'] && self::ACTION_SUCCESS !== $action ) {
					if ( $action === $entry['last_action']
						&& hash_equals( $evidence, (string) $entry['last_callback_evidence_digest'] ) ) {
						$decision = self::LATE_CALLBACK_PERSISTED;
						return $detail;
					}
					$entry = self::append_late_anomaly(
						$entry,
						$params,
						$merchant_id,
						$environment,
						$action,
						$amount,
						'divergent_after_terminal',
						$evidence
					);
					if ( null === $entry ) {
						$decision = self::LATE_CALLBACK_RETRY;
						return null;
					}
					$ledger['entries'][ $key ] = $entry;
					$detail[ self::LATE_SETTLEMENT_KEY ] = $ledger;
					$decision = self::LATE_CALLBACK_ANOMALY_PERSISTED;
					return $detail;
				}

				$next_state = $entry['state'];
				if ( self::ACTION_SUCCESS === $action ) {
					$next_state = self::LATE_STATE_PAID_MANUAL;
				} elseif ( self::ACTION_FAILURE === $action ) {
					$next_state = self::LATE_STATE_PROVIDER_TERMINAL;
				}
				if ( $next_state === $entry['state']
					&& $action === $entry['last_action']
					&& hash_equals( $evidence, (string) $entry['last_callback_evidence_digest'] ) ) {
					$decision = self::LATE_CALLBACK_PERSISTED;
					return $detail;
				}

				$entry['state'] = $next_state;
				$entry['last_action'] = $action;
				$entry['last_rtn_code'] = (string) ( $params['RtnCode'] ?? '' );
				$entry['last_trade_no'] = null === $trade_no ? '' : $trade_no;
				$entry['last_trade_no_digest'] = $trade_digest;
				$entry['last_callback_evidence_digest'] = $evidence;
				$entry['last_callback_at'] = current_time( 'mysql' );
				if ( ! self::valid_late_entry_for_order( $key, $entry, $order_id ) ) {
					$decision = self::LATE_CALLBACK_RETRY;
					return null;
				}
				$ledger['entries'][ $key ] = $entry;
				$detail[ self::LATE_SETTLEMENT_KEY ] = $ledger;
				$decision = self::LATE_CALLBACK_PERSISTED;
				return $detail;
			},
			null,
			false
		);

		if ( $outcome->is_persisted() ) {
			$decision = (string) $outcome->get_decision();
			if ( in_array( $decision, [ self::LATE_CALLBACK_PERSISTED, self::LATE_CALLBACK_ANOMALY_PERSISTED ], true ) ) {
				return $decision;
			}
		}
		if ( $outcome->is_aborted() ) {
			$decision = (string) $outcome->get_decision();
			if ( in_array( $decision, [ self::LATE_CALLBACK_NOT_LATE, self::LATE_CALLBACK_REJECTED ], true ) ) {
				return $decision;
			}
		}
		return self::LATE_CALLBACK_RETRY;
	}

	/**
	 * 從已落盤的前手款憑據抽出店家提醒的固定前像；不改歷史帳本或現行嘗試。
	 * 同一前手已收款之後的另一個成功 TradeNo 會存為 divergent_after_paid，仍是需要提醒店家的真款。
	 *
	 * @return array{entry_key:string,entry:array<string,mixed>,trade_no:string,amount:int,duplicate:bool}|null
	 */
	public static function historical_paid_notice_claim( object $order, array $detail, array $params, string $merchant_id, string $environment ): ?array {
		$order_id = (int) ( $order->id ?? 0 );
		$mtn = (string) ( $params['MerchantTradeNo'] ?? '' );
		$amount_raw = (string) ( $params['TradeAmt'] ?? '' );
		$amount = 1 === preg_match( '/^[1-9][0-9]*$/D', $amount_raw ) ? (int) $amount_raw : 0;
		$trade_no = self::provider_trade_no( $params['TradeNo'] ?? null );
		if ( $order_id <= 0 || ! self::canonical_merchant_trade_no( $mtn ) || $amount <= 0 || null === $trade_no
			|| '1' !== (string) ( $params['RtnCode'] ?? '' ) || '' === $merchant_id || ! in_array( $environment, [ 'stage', 'live' ], true ) ) { return null; }
		$ledger = self::late_ledger( $detail );
		$key = hash( 'sha256', 'ecpay|' . $order_id . '|' . $mtn );
		$entry = null === $ledger ? null : ( $ledger['entries'][$key] ?? null );
		if ( ! is_array( $entry ) || ! self::valid_late_entry_for_order( $key, $entry, $order_id )
			|| self::LATE_STATE_PAID_MANUAL !== $entry['state']
			|| ! self::late_callback_matches( $entry, $params, $merchant_id, $environment, self::ACTION_SUCCESS, $amount ) ) { return null; }
		$evidence = self::late_callback_digest( $params, self::ACTION_SUCCESS );
		if ( ! hash_equals( $trade_no, $entry['last_trade_no'] ) || ! hash_equals( $evidence, $entry['last_callback_evidence_digest'] ) ) {
			$anomaly_key = hash( 'sha256', 'ecpay-anomaly|' . $order_id . '|' . $mtn . '|divergent_after_paid|' . $evidence );
			$anomaly = $entry['anomalies'][$anomaly_key] ?? null;
			$expected = [
				'schema' => 1, 'reason' => 'divergent_after_paid', 'action' => self::ACTION_SUCCESS, 'rtn_code' => '1',
				'amount' => $amount, 'trade_no' => $trade_no, 'merchant_digest' => hash( 'sha256', $merchant_id ),
				'environment' => $environment, 'evidence_digest' => $evidence,
			];
			if ( ! is_array( $anomaly ) ) { return null; }
			foreach ( $expected as $field => $value ) {
				if ( ! array_key_exists( $field, $anomaly ) || $anomaly[$field] !== $value ) { return null; }
			}
		}
		return [ 'entry_key' => $key, 'entry' => $entry, 'trade_no' => $trade_no, 'amount' => $amount, 'duplicate' => ! hash_equals( $trade_no, $entry['last_trade_no'] ) ];
	}

	/**
	 * Bind merchant identity, attempt id, captured facts, and order gateway in
	 * the same Core CAS before a payable form or provider call can be exposed.
	 *
	 * @param array<string,mixed> $extra_detail
	 */
	public static function bind_payment_identity(
		int $order_id,
		string $gateway_id,
		string $merchant_trade_no,
		int $charged_amount,
		string $environment,
		string $merchant_id,
		array $extra_detail = []
	): DetailWriteOutcome {
		if ( ! self::core_available() ) {
			return DetailWriteOutcome::core_unavailable();
		}

		$operation_key = (string) YSPaymentDispatch::current_operation_key();
		$dispatch_token = (string) ( YSPaymentDispatch::current_token() ?? '' );
		$extra = [];
		foreach ( $extra_detail as $key => $value ) {
			if ( is_string( $key ) && isset( self::BIND_EXTRA_KEYS[ $key ] ) && is_scalar( $value ) ) {
				$extra[ $key ] = $value;
			}
		}

		return OrderPaymentDetail::mutate(
			$order_id,
			static function ( array $detail, int $cas_attempt, &$decision, ?object $fresh_row = null ) use (
				$order_id,
				$gateway_id,
				$merchant_trade_no,
				$charged_amount,
				$environment,
				$merchant_id,
				$operation_key,
				$dispatch_token,
				$extra
			): ?array {
				unset( $cas_attempt );
				if ( $order_id <= 0
					|| ! self::fresh_gateway_row_can_bind( $fresh_row, $gateway_id )
					|| ! self::fresh_order_amount_matches( $fresh_row, $charged_amount )
					|| ! self::canonical_gateway( $gateway_id )
					|| ! self::canonical_merchant_trade_no( $merchant_trade_no )
					|| $charged_amount <= 0
					|| ! in_array( $environment, [ 'stage', 'live' ], true )
					|| '' === $merchant_id
					|| '' === $operation_key
					|| '' === $dispatch_token
					|| ( is_callable( [ YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] )
						&& ! YSPaymentMerchantTradeNo::issued( $detail, 'ecpay', $merchant_trade_no ) )
					|| ! self::modern_dispatch_matches(
						$detail,
						$order_id,
						$gateway_id,
						$operation_key,
						$dispatch_token,
						[ YSPaymentDispatch::STATE_RESERVED, YSPaymentDispatch::STATE_SUBMITTED, YSPaymentDispatch::STATE_INDETERMINATE ]
					) ) {
					$decision = YSPaymentDetailStore::STALE;
					return null;
				}

				$attempt = YSPaymentAttempt::current( $detail );
				$attempt_id = $attempt['id'] ?? null;
				if ( ! is_string( $attempt_id )
					|| ( '' !== $attempt_id && ! hash_equals( $attempt_id, $merchant_trade_no ) )
					|| ! self::compatible_root_value( $detail, 'mer_trade_no', $merchant_trade_no )
					|| ! self::compatible_root_value( $detail, 'ecpay_merchant_trade_no', $merchant_trade_no )
					|| ! self::compatible_root_value( $detail, 'ecpay_operation_key', $operation_key )
					|| ! self::compatible_root_value( $detail, 'payment_provider', 'ecpay' )
					|| ! self::compatible_root_value( $detail, 'payment_method', $gateway_id )
					|| ! self::compatible_positive_amount( $detail, 'ecpay_charged_amount', $charged_amount )
					|| ! self::compatible_root_value( $detail, 'ecpay_environment', $environment )
					|| ! self::compatible_root_value( $detail, 'ecpay_merchant_id', $merchant_id ) ) {
					$decision = YSPaymentDetailStore::STALE;
					return null;
				}

				$attempt['id']                         = $merchant_trade_no;
				$detail[ YSPaymentAttempt::KEY ]       = $attempt;
				$detail['mer_trade_no']                = $merchant_trade_no;
				$detail['ecpay_merchant_trade_no']     = $merchant_trade_no;
				$detail['ecpay_operation_key']         = $operation_key;
				$detail['payment_provider']            = 'ecpay';
				$detail['payment_method']              = $gateway_id;
				$detail['ecpay_charged_amount']        = $charged_amount;
				$detail['ecpay_environment']           = $environment;
				$detail['ecpay_merchant_id']           = $merchant_id;
				foreach ( $extra as $key => $value ) {
					$detail[ $key ] = $value;
				}
				$decision = 'ecpay_identity_bound';
				return $detail;
			},
			null,
			true,
			[ 'gateway_id' => $gateway_id, 'payment_method' => $gateway_id ],
			'pending',
			[ 'gateway_id', 'payment_method', 'currency', 'total' ]
		);
	}

	/** @return array{number:string,fallback:bool} */
	public static function reserve_merchant_trade_no( int $order_id, string $gateway_id, string $order_number, string $legacy ): array {
		$operation = YSPaymentDispatch::current_operation_key();
		$token     = (string) ( YSPaymentDispatch::current_token() ?? '' );
		$selected  = [ 'number' => '', 'fallback' => false ];
		$result    = OrderPaymentDetail::mutate(
			$order_id,
			static function ( array $detail, int $round, &$decision, ?object $row = null ) use (
				$order_id, $gateway_id, $order_number, $legacy, $operation, $token, &$selected
			): ?array {
				unset( $round );
				if ( $order_id <= 0 || ! self::fresh_gateway_row_can_bind( $row, $gateway_id )
					|| ( $row->order_number ?? null ) !== $order_number
					|| ! self::modern_dispatch_matches( $detail, $order_id, $gateway_id, $operation, $token, [
						YSPaymentDispatch::STATE_RESERVED, YSPaymentDispatch::STATE_SUBMITTED, YSPaymentDispatch::STATE_INDETERMINATE,
					] ) ) {
					$decision = YSPaymentDetailStore::STALE;
					return null;
				}

				$attempt = YSPaymentAttempt::current( $detail );
				$number = '';
				if ( $operation === ( $detail['ecpay_operation_key'] ?? null ) ) {
					$number = '' !== $attempt['id'] ? $attempt['id'] : (string) ( $detail['ecpay_merchant_trade_no'] ?? $detail['mer_trade_no'] ?? '' );
				}
				$fallback = false;
				if ( '' === $number ) {
					$number = YSPaymentMerchantTradeNo::for_issue( $detail, $order_number, 'ecpay', $operation, 20, 'S' );
					if ( '' === $number ) {
						$number = $legacy;
					}
					$fallback = hash_equals( $legacy, $number );
				}
				if ( ! self::canonical_merchant_trade_no( $number )
					|| ( '' !== $attempt['id'] && ! hash_equals( $attempt['id'], $number ) )
					|| ! self::compatible_root_value( $detail, 'mer_trade_no', $number )
					|| ! self::compatible_root_value( $detail, 'ecpay_merchant_trade_no', $number )
					|| ! self::compatible_root_value( $detail, 'ecpay_operation_key', $operation )
					|| ! YSPaymentMerchantTradeNo::remember( $detail, 'ecpay', $operation, $number ) ) {
					$decision = YSPaymentDetailStore::STALE;
					return null;
				}
				$selected = [ 'number' => $number, 'fallback' => $fallback ];
				return $detail;
			},
			null,
			true,
			[],
			'pending',
			[ 'gateway_id', 'payment_method', 'order_number' ]
		);
		if ( ! $result->is_persisted() || '' === $selected['number']
			|| ! YSPaymentMerchantTradeNo::index_issued_reference( $order_id, 'ecpay', $selected['number'] ) ) {
			return [ 'number' => '', 'fallback' => false ];
		}
		return $selected;
	}

	/**
	 * Build a callback claim from a discovery row. The returned guard must still
	 * be supplied to Core lifecycle so every actual write rechecks the fresh row.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function callback_claim(
		object $order,
		array $detail,
		string $merchant_trade_no,
		int $received_amount,
		string $merchant_id,
		string $environment = '',
		string $action = self::ACTION_SUCCESS
	): ?array {
		$order_id       = (int) ( $order->id ?? 0 );
		$scalar_gateway = is_string( $order->gateway_id ?? null ) ? (string) $order->gateway_id : '';
		$payment_method = (string) ( $order->payment_method ?? '' );
		if ( '' !== $scalar_gateway
			&& ( ! self::canonical_gateway( $scalar_gateway ) || ! hash_equals( $scalar_gateway, $payment_method ) ) ) {
			return null;
		}
		$gateway_id = '' !== $scalar_gateway ? $scalar_gateway : $payment_method;
		if ( $order_id <= 0
			|| ! self::canonical_gateway( $gateway_id )
			|| ! self::canonical_merchant_trade_no( $merchant_trade_no )
			|| $received_amount <= 0
			|| '' === $merchant_id
			|| ! in_array( $action, [ self::ACTION_SUCCESS, self::ACTION_FAILURE, self::ACTION_PAYMENT_INFO ], true )
			|| ( '' !== $environment && ! in_array( $environment, [ 'stage', 'live' ], true ) )
			|| ! self::root_aliases_match( $detail, $merchant_trade_no ) ) {
			return null;
		}

		$has_attempt = array_key_exists( YSPaymentAttempt::KEY, $detail );
		$has_dispatch = array_key_exists( YSPaymentDispatch::KEY, $detail );
		if ( ! $has_attempt && ! $has_dispatch ) {
			if ( array_key_exists( YSPaymentAttempt::HISTORY_KEY, $detail )
				|| '' !== (string) ( $detail['ecpay_operation_key'] ?? '' ) ) {
				return null;
			}
			$legacy_amount_matches = array_key_exists( 'ecpay_charged_amount', $detail )
				? self::required_positive_amount( $detail, 'ecpay_charged_amount', $received_amount )
				: self::legacy_order_amount( $order ) === $received_amount;
			if ( ! $legacy_amount_matches
				|| ! self::optional_exact( $detail, 'payment_provider', 'ecpay' )
				|| ! self::optional_exact( $detail, 'payment_method', $gateway_id )
				|| ! self::optional_exact( $detail, 'ecpay_merchant_id', $merchant_id )
				|| ( '' !== $environment && ! self::optional_exact( $detail, 'ecpay_environment', $environment ) ) ) {
				return null;
			}
			return [
				'mode'              => 'legacy',
				'action'            => $action,
				'order_id'          => $order_id,
				'gateway_id'        => $gateway_id,
				'merchant_trade_no' => $merchant_trade_no,
				'charged_amount'    => $received_amount,
				'merchant_id'       => $merchant_id,
				'environment'       => $environment,
				'scalar_gateway_bound' => self::canonical_gateway( $scalar_gateway ) && hash_equals( $scalar_gateway, $gateway_id ),
			];
		}
		if ( ! $has_attempt || ! $has_dispatch ) {
			return null;
		}
		if ( ! self::canonical_gateway( $scalar_gateway ) || ! hash_equals( $scalar_gateway, $gateway_id ) ) {
			return null;
		}

		$attempt = YSPaymentAttempt::current( $detail );
		$record  = YSPaymentDispatch::current( $detail );
		$operation_key = (string) ( $detail['ecpay_operation_key'] ?? '' );
		if ( ! self::root_aliases_match( $detail, $merchant_trade_no, true )
			|| ! self::required_positive_amount( $detail, 'ecpay_charged_amount', $received_amount )
			|| ! self::required_exact( $detail, 'payment_provider', 'ecpay' )
			|| ! self::required_exact( $detail, 'payment_method', $gateway_id )
			|| ! self::required_exact( $detail, 'ecpay_merchant_id', $merchant_id )
			|| ( '' !== $environment && ! self::required_exact( $detail, 'ecpay_environment', $environment ) )
			|| '' === $operation_key
			|| ! self::modern_dispatch_matches(
				$detail,
				$order_id,
				$gateway_id,
				$operation_key,
				(string) ( $record['token'] ?? '' ),
				[ YSPaymentDispatch::STATE_SUBMITTED, YSPaymentDispatch::STATE_INDETERMINATE, YSPaymentDispatch::STATE_TERMINAL ]
			) ) {
			return null;
		}
		if ( ! self::callback_action_allows_record( $detail, $action ) ) {
			return null;
		}

		$attempt_id = $attempt['id'] ?? null;
		if ( ! is_string( $attempt_id )
			|| ( '' !== $attempt_id && ! hash_equals( $attempt_id, $merchant_trade_no ) ) ) {
			return null;
		}

		return [
			'mode'               => '' === $attempt_id ? 'migrated' : 'modern',
			'action'             => $action,
			'order_id'           => $order_id,
			'gateway_id'         => $gateway_id,
			'merchant_trade_no'  => $merchant_trade_no,
			'charged_amount'     => $received_amount,
			'merchant_id'        => $merchant_id,
			'environment'        => $environment,
			'attempt_generation' => $attempt['generation'],
			'attempt_nonce'      => $attempt['nonce'],
			'dispatch_token'     => $record['token'],
			'operation_key'      => $operation_key,
			'scalar_gateway_bound' => true,
		];
	}

	/** Discovery only: current root, retired history, or an exact durable receipt. */
	public static function identity_is_discoverable(
		array $detail,
		string $merchant_trade_no,
		int $order_id = 0
	): bool {
		if ( ! self::canonical_merchant_trade_no( $merchant_trade_no ) ) {
			return false;
		}
		if ( is_callable( [ YSPaymentMerchantTradeNo::class, 'issued' ] )
			&& YSPaymentMerchantTradeNo::issued( $detail, 'ecpay', $merchant_trade_no ) ) {
			return true;
		}
		if ( self::root_aliases_match( $detail, $merchant_trade_no ) ) {
			return true;
		}
		foreach ( self::history_entries( $detail ) as $entry ) {
			$fields = is_array( $entry['fields'] ?? null ) ? $entry['fields'] : [];
			if ( self::root_aliases_match( $fields, $merchant_trade_no ) ) {
				return true;
			}
		}
		if ( $order_id > 0 ) {
			$ledger = self::late_ledger( $detail );
			$key = hash( 'sha256', 'ecpay|' . $order_id . '|' . $merchant_trade_no );
			$receipt = null === $ledger ? null : ( $ledger['entries'][ $key ] ?? null );
			if ( is_array( $receipt )
				&& self::valid_late_entry_for_order( $key, $receipt, $order_id )
				&& hash_equals( (string) $receipt['mer_trade_no'], $merchant_trade_no ) ) {
				return true;
			}
		}
		return false;
	}

	/** 只採與查找編號相符的綠界付款嘗試時間。 */
	public static function legacy_attempt_started_at( array $detail, int $order_id, string $number, bool $include_history ): ?string {
		if ( self::root_aliases_match( $detail, $number ) ) {
			return self::exact_attempt_started_at( YSPaymentAttempt::current( $detail ), $detail, $order_id, $number );
		}
		if ( ! $include_history ) {
			return null;
		}
		foreach ( self::history_entries( $detail ) as $entry ) {
			$fields = is_array( $entry['fields'] ?? null ) ? $entry['fields'] : [];
			if ( ! self::root_aliases_match( $fields, $number ) ) {
				continue;
			}
			$attempt = is_array( $entry['attempt'] ?? null ) ? $entry['attempt'] : [];
			$started_at = self::exact_attempt_started_at( $attempt, $fields, $order_id, $number );
			if ( null !== $started_at ) {
				return $started_at;
			}
		}
		return null;
	}

	private static function exact_attempt_started_at( array $attempt, array $fields, int $order_id, string $number ): ?string {
		$started_at = $attempt['started_at'] ?? null;
		if ( 'ecpay' !== ( $attempt['provider'] ?? null ) || ! self::mysql_time( $started_at ) ) {
			return null;
		}
		$attempt_id = $attempt['id'] ?? null;
		if ( $number === $attempt_id ) {
			return $started_at;
		}
		// 舊資料若沒填付款嘗試 ID，只用已存的派送身分核對同一次嘗試。
		if ( '' === $attempt_id && $order_id > 0 ) {
			$operation = YSPaymentDispatch::operation_key( $order_id, $attempt );
			if ( '' !== $operation && $operation === ( $fields['ecpay_operation_key'] ?? null ) ) {
				return $started_at;
			}
		}
		return null;
	}

	/**
	 * Fresh dispatch guard shared by requester pre-I/O and final form delivery.
	 *
	 * A predecessor may become paid after Core created the successor but before
	 * that successor sends bytes or exposes a form. The successor stays a
	 * separate attempt for manual reconciliation, yet it must not remain payable.
	 * OPEN/provider-terminal receipts are observations, not a reason to disturb
	 * the current dispatch; malformed ledgers fail closed.
	 * 前一組收到的錢都是店家確認處理過的（YS CART 3.0.7 起）就不擋：新的這一次正是為了那之後的付款。
	 *
	 * @param array<string,mixed> $detail
	 */
	public static function successor_dispatch_allows( array $detail, int $order_id, ?object $fresh_row = null ): bool {
		if ( $order_id <= 0 ) {
			return false;
		}
		if ( null !== $fresh_row ) {
			$attempt = YSPaymentAttempt::current( $detail );
			$record  = YSPaymentDispatch::current( $detail );
			if ( 'ecpay' === ( $attempt['provider'] ?? null ) ) {
				$gateway_id = is_string( $attempt['gateway_id'] ?? null ) ? $attempt['gateway_id'] : '';
				$charged_amount = $detail['ecpay_charged_amount'] ?? null;
				if ( ! self::canonical_gateway( $gateway_id )
					|| $gateway_id !== ( $record['gateway_id'] ?? null )
					|| ! self::required_positive_amount_value( $charged_amount )
					|| ! self::fresh_gateway_row_matches( $fresh_row, $gateway_id )
					|| ! self::fresh_order_amount_matches( $fresh_row, (int) $charged_amount ) ) {
					return false;
				}
			}
		}

		$ledger = self::late_ledger( $detail );
		if ( null === $ledger ) {
			return false;
		}
		foreach ( $ledger['entries'] as $entry_key => $entry ) {
			if ( ! is_string( $entry_key ) || ! is_array( $entry )
				|| ! self::valid_late_entry_for_order( $entry_key, $entry, $order_id )
				|| ( ( self::LATE_STATE_PAID_MANUAL === $entry['state'] || self::late_entry_has_success_anomaly( $entry ) )
					&& ! self::late_payments_handled_by_store( $detail, $entry ) ) ) {
				return false;
			}
		}
		return true;
	}

	/** A signed retired success anomaly is unresolved money, not permission. */
	private static function late_entry_has_success_anomaly( array $entry ): bool {
		$anomalies = $entry['anomalies'] ?? null;
		if ( ! is_array( $anomalies ) ) {
			return true;
		}
		foreach ( $anomalies as $anomaly ) {
			if ( is_array( $anomaly ) && self::ACTION_SUCCESS === ( $anomaly['action'] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Prove that a signed callback belongs to a retired attempt. This never grants
	 * write authority; callers use it only to ACK a harmless delayed callback.
	 */
	public static function historical_callback_matches(
		object $order,
		array $detail,
		string $merchant_trade_no,
		int $received_amount,
		string $merchant_id,
		string $environment
	): bool {
		if ( ! self::canonical_merchant_trade_no( $merchant_trade_no )
			|| $received_amount <= 0
			|| '' === $merchant_id
			|| ! in_array( $environment, [ 'stage', 'live' ], true ) ) {
			return false;
		}
		foreach ( self::history_entries( $detail ) as $entry ) {
			$fields  = is_array( $entry['fields'] ?? null ) ? $entry['fields'] : [];
			$attempt = is_array( $entry['attempt'] ?? null ) ? $entry['attempt'] : [];
			if ( ! self::root_aliases_match( $fields, $merchant_trade_no ) ) {
				continue;
			}
			if ( [] !== $attempt && ( 'ecpay' !== ( $attempt['provider'] ?? null )
				|| ! self::canonical_gateway( (string) ( $attempt['gateway_id'] ?? '' ) ) ) ) {
				continue;
			}
			$stored_method = (string) ( $fields['payment_method'] ?? $attempt['gateway_id'] ?? '' );
			if ( '' !== $stored_method && ! self::canonical_gateway( $stored_method ) ) {
				continue;
			}
			$amount_matches = array_key_exists( 'ecpay_charged_amount', $fields )
				? self::required_positive_amount( $fields, 'ecpay_charged_amount', $received_amount )
				: self::legacy_order_amount( $order ) === $received_amount;
			if ( $amount_matches
				&& self::optional_exact( $fields, 'payment_provider', 'ecpay' )
				&& self::optional_exact( $fields, 'ecpay_merchant_id', $merchant_id )
				&& self::optional_exact( $fields, 'ecpay_environment', $environment ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 瀏覽器從綠界回來時，確認是不是訂單目前這次付款的返回。只讀。
	 *
	 * @param array<string,mixed> $detail
	 */
	public static function current_return_matches(
		object $order,
		array $detail,
		string $merchant_trade_no,
		int $received_amount,
		string $merchant_id,
		string $environment
	): bool {
		$amount_matches = array_key_exists( 'ecpay_charged_amount', $detail )
			? self::required_positive_amount( $detail, 'ecpay_charged_amount', $received_amount )
			: self::legacy_order_amount( $order ) === $received_amount;
		return $received_amount > 0
			&& $amount_matches
			&& self::root_aliases_match( $detail, $merchant_trade_no )
			&& self::optional_exact( $detail, 'payment_provider', 'ecpay' )
			&& self::optional_exact( $detail, 'ecpay_merchant_id', $merchant_id )
			&& self::optional_exact( $detail, 'ecpay_environment', $environment );
	}

	/**
	 * 已被取代的付款嘗試入帳（核心 3.0.6 YSPaymentLifecycleService::credit_superseded_payment()）的身分。
	 *
	 * 成立要兩件事都證明在這一份付款明細上：
	 *   - 不是目前那一次：目前付款嘗試的 id、根層 mer_trade_no、ecpay_merchant_trade_no 都不是這個送出編號；
	 *   - 付款嘗試歷史裡有一筆身分相符（語意同 historical_callback_matches()：送出編號、provider ecpay、付款方式是綠界的、
	 *     建單金額〔舊的歸檔項目沒有時比訂單總額〕、商店代號、環境）。付款方式取那一筆的 payment_method，沒有就取歸檔的付款嘗試；
	 *     兩者都有而不同就不算。同一個送出編號有幾筆時取最新的一筆。
	 * 回傳的 fields 是那一筆的綠界欄位（純量；不帶核心自己的 mer_trade_no，也不帶 ecpay_operation_key：它屬於那一次的派送紀錄，
	 * 入帳後核心開的是新的派送），再補上已證明的事實。只讀，不寫。
	 *
	 * @param array<string,mixed> $detail
	 * @return array{gateway_id:string,merchant_trade_no:string,charged_amount:int,merchant_id:string,environment:string,fields:array<string,scalar>}|null
	 */
	public static function superseded_credit_claim(
		object $order,
		array $detail,
		string $merchant_trade_no,
		int $received_amount,
		string $merchant_id,
		string $environment
	): ?array {
		if ( ! self::canonical_merchant_trade_no( $merchant_trade_no )
			|| $received_amount <= 0
			|| '' === $merchant_id
			|| ! in_array( $environment, [ 'stage', 'live' ], true )
			|| self::is_current_merchant_trade_no( $detail, $merchant_trade_no ) ) {
			return null;
		}
		$entry = self::superseded_history_entry( $detail, $merchant_trade_no, $received_amount, $merchant_id, $environment, self::legacy_order_amount( $order ) );
		if ( null === $entry ) {
			return null;
		}
		$fields = [];
		foreach ( self::HISTORY_KEYS as $key ) {
			if ( 'mer_trade_no' !== $key && 'ecpay_operation_key' !== $key
				&& array_key_exists( $key, $entry['fields'] ) && is_scalar( $entry['fields'][ $key ] ) ) {
				$fields[ $key ] = $entry['fields'][ $key ];
			}
		}
		return [
			'gateway_id'        => $entry['gateway_id'],
			'merchant_trade_no' => $merchant_trade_no,
			'charged_amount'    => $received_amount,
			'merchant_id'       => $merchant_id,
			'environment'       => $environment,
			'fields'            => array_replace( $fields, [
				'ecpay_merchant_trade_no' => $merchant_trade_no,
				'ecpay_charged_amount'    => $received_amount,
				'ecpay_merchant_id'       => $merchant_id,
				'ecpay_environment'       => $environment,
				'payment_provider'        => 'ecpay',
				'payment_method'          => $entry['gateway_id'],
			] ),
		];
	}

	/**
	 * 交給核心入帳的 guard：在核心這一次 CAS 讀到的最新付款明細與訂單列上重驗 superseded_credit_claim() 的同一件事
	 * （不是目前那一次、歷史裡有身分相符的一筆），另要求那一筆的付款方式就是身分的那一個。沒有訂單列不認。
	 *
	 * @param array<string,mixed> $claim
	 */
	public static function superseded_credit_guard( array $claim ): callable {
		return static function ( array $detail, ?object $fresh_row = null ) use ( $claim ): bool {
			$mtn    = (string) ( $claim['merchant_trade_no'] ?? '' );
			$amount = (int) ( $claim['charged_amount'] ?? 0 );
			if ( ! is_object( $fresh_row )
				|| ! self::canonical_merchant_trade_no( $mtn )
				|| $amount <= 0
				|| self::is_current_merchant_trade_no( $detail, $mtn ) ) {
				return false;
			}
			$entry = self::superseded_history_entry(
				$detail,
				$mtn,
				$amount,
				(string) ( $claim['merchant_id'] ?? '' ),
				(string) ( $claim['environment'] ?? '' ),
				self::legacy_order_amount( $fresh_row )
			);
			return null !== $entry && hash_equals( (string) ( $claim['gateway_id'] ?? '' ), $entry['gateway_id'] );
		};
	}

	/**
	 * 交給核心入帳的規格（credit_superseded_payment() 的 $credit）。retire_keys：進行中那一次要歸檔的綠界欄位（歷史欄位扣掉核心自己的
	 * mer_trade_no）；fields：身分的欄位，再以這次回呼的證據欄位覆蓋（只收綠界歷史欄位、純量值）。
	 *
	 * @param array<string,mixed> $claim
	 * @param array<string,mixed> $evidence
	 * @return array{provider:string,gateway_id:string,identity:string,currency:string,retire_keys:list<string>,fields:array<string,scalar>}
	 */
	public static function superseded_credit_spec( array $claim, array $evidence = [] ): array {
		$fields = is_array( $claim['fields'] ?? null ) ? $claim['fields'] : [];
		foreach ( $evidence as $key => $value ) {
			if ( is_string( $key ) && 'mer_trade_no' !== $key && 'ecpay_operation_key' !== $key
				&& in_array( $key, self::HISTORY_KEYS, true ) && is_scalar( $value ) ) {
				$fields[ $key ] = $value;
			}
		}
		return [
			'provider'    => 'ecpay',
			'gateway_id'  => (string) ( $claim['gateway_id'] ?? '' ),
			'identity'    => (string) ( $claim['merchant_trade_no'] ?? '' ),
			'currency'    => 'TWD',
			'retire_keys' => array_values( array_diff( self::HISTORY_KEYS, [ 'mer_trade_no' ] ) ),
			'fields'      => $fields,
		];
	}

	/** 這個送出編號是不是目前那一次（目前付款嘗試的 id、根層兩個送出編號欄位任一個）。 */
	public static function is_current_merchant_trade_no( array $detail, string $merchant_trade_no ): bool {
		$attempt = class_exists( YSPaymentAttempt::class ) ? YSPaymentAttempt::current( $detail ) : [];
		$id      = $attempt['id'] ?? null;
		if ( is_string( $id ) && '' !== $id && hash_equals( $id, $merchant_trade_no ) ) {
			return true;
		}
		foreach ( [ 'mer_trade_no', 'ecpay_merchant_trade_no' ] as $key ) {
			if ( is_string( $detail[ $key ] ?? null ) && hash_equals( $detail[ $key ], $merchant_trade_no ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 付款嘗試歷史裡（新到舊）第一筆身分相符的項目：送出編號、provider、付款方式、建單金額（沒有時比 $order_total）、商店代號、環境。
	 *
	 * @return array{gateway_id:string,fields:array<string,mixed>}|null
	 */
	private static function superseded_history_entry(
		array $detail,
		string $merchant_trade_no,
		int $amount,
		string $merchant_id,
		string $environment,
		int $order_total
	): ?array {
		if ( '' === $merchant_id || ! in_array( $environment, [ 'stage', 'live' ], true ) ) {
			return null;
		}
		foreach ( array_reverse( self::history_entries( $detail ) ) as $entry ) {
			$fields  = is_array( $entry['fields'] ?? null ) ? $entry['fields'] : [];
			$attempt = is_array( $entry['attempt'] ?? null ) ? $entry['attempt'] : [];
			if ( ! self::root_aliases_match( $fields, $merchant_trade_no ) ) {
				continue;
			}
			if ( [] !== $attempt && ( 'ecpay' !== ( $attempt['provider'] ?? null )
				|| ! self::canonical_gateway( (string) ( $attempt['gateway_id'] ?? '' ) ) ) ) {
				continue;
			}
			$field_method   = $fields['payment_method'] ?? null;
			$attempt_method = $attempt['gateway_id'] ?? null;
			if ( null !== $field_method && ( ! is_string( $field_method ) || ! self::canonical_gateway( $field_method ) ) ) {
				continue;
			}
			if ( is_string( $field_method ) && is_string( $attempt_method ) && ! hash_equals( $field_method, $attempt_method ) ) {
				continue;
			}
			$gateway_id = is_string( $field_method ) ? $field_method : ( is_string( $attempt_method ) ? $attempt_method : '' );
			if ( ! self::canonical_gateway( $gateway_id ) ) {
				continue;
			}
			$amount_matches = array_key_exists( 'ecpay_charged_amount', $fields )
				? self::required_positive_amount( $fields, 'ecpay_charged_amount', $amount )
				: $order_total === $amount;
			if ( $amount_matches
				&& self::optional_exact( $fields, 'payment_provider', 'ecpay' )
				&& self::optional_exact( $fields, 'ecpay_merchant_id', $merchant_id )
				&& self::optional_exact( $fields, 'ecpay_environment', $environment ) ) {
				return [ 'gateway_id' => $gateway_id, 'fields' => $fields ];
			}
		}
		return null;
	}

	/** @param array<string,mixed> $claim */
	public static function callback_guard( array $claim ): callable {
		return static function ( array $detail, ?object $fresh_row = null ) use ( $claim ): bool {
			if ( ! self::callback_claim_matches( $detail, $claim ) ) {
				return false;
			}

			$gateway_id = (string) ( $claim['gateway_id'] ?? '' );
			if ( ! empty( $claim['scalar_gateway_bound'] ) ) {
				return self::fresh_gateway_row_matches( $fresh_row, $gateway_id );
			}

			// Only a genuine pre-attempt legacy row may retain the historical
			// detail-only path. Its scalar gateway is NULL, while payment_method
			// still has to own the same ECPay method byte-for-byte.
			return 'legacy' === (string) ( $claim['mode'] ?? '' )
				&& self::fresh_legacy_gateway_row_matches( $fresh_row, $gateway_id );
		};
	}

	/** @param array<string,mixed> $claim @param array<string,scalar> $fields */
	public static function callback_detail_patch( array $claim, array $fields = [] ): callable {
		return static function ( array $detail ) use ( $claim, $fields ): array {
			if ( ! self::callback_claim_matches( $detail, $claim ) ) {
				return $detail;
			}
			if ( 'legacy' !== (string) ( $claim['mode'] ?? '' ) ) {
				$attempt = YSPaymentAttempt::current( $detail );
				if ( '' === (string) ( $attempt['id'] ?? '' ) ) {
					$attempt['id']                   = (string) $claim['merchant_trade_no'];
					$detail[ YSPaymentAttempt::KEY ] = $attempt;
				}
			}
			foreach ( $fields as $key => $value ) {
				if ( is_string( $key ) && is_scalar( $value ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $key ) ) {
					$detail[ $key ] = $value;
				}
			}
			return $detail;
		};
	}

	/**
	 * Build lifecycle options which pin a modern attempt's scalar gateway in the
	 * same status/detail CAS. Truly old rows which never had gateway_id retain
	 * the legacy detail-only compatibility path.
	 *
	 * @param array<string,mixed>  $claim
	 * @param array<string,scalar> $columns
	 * @return array<string,mixed>
	 */
	public static function callback_lifecycle_options( array $claim, callable $detail_patch, array $columns = [] ): array {
		$options = [ 'detail_patch' => $detail_patch ];
		if ( ! empty( $claim['scalar_gateway_bound'] ) ) {
			$gateway_id = (string) ( $claim['gateway_id'] ?? '' );
			$columns['gateway_id'] = $gateway_id;
			$options['expected_column_values'] = [ 'gateway_id' => $gateway_id ];
		}
		if ( [] !== $columns ) {
			$options['columns'] = $columns;
		}
		return $options;
	}

	/**
	 * Fingerprint carried by the hosted ECPG page. It is not authority by
	 * itself; it only names the exact current attempt for a fresh server check.
	 */
	public static function browser_fingerprint( array $detail ): string {
		$operation_key = (string) ( $detail['ecpay_operation_key'] ?? '' );
		$merchant_trade_no = (string) ( $detail['ecpay_merchant_trade_no'] ?? $detail['mer_trade_no'] ?? '' );
		if ( '' === $operation_key || ! self::canonical_merchant_trade_no( $merchant_trade_no ) ) {
			return '';
		}
		return substr( hash( 'sha256', $operation_key . '|' . $merchant_trade_no ), 0, 32 );
	}

	/**
	 * One-time compatibility bridge for a 0.5.9 hosted-pay URL which predates
	 * attempt parameters. It binds only an otherwise-complete submitted ECPG
	 * attempt, after which the controller redirects to the canonical URL.
	 *
	 * @return array{merchant_trade_no:string,fingerprint:string}|null
	 */
	public static function migrate_hosted_identity( int $order_id, string $gateway_id ): ?array {
		if ( $order_id <= 0 || 'ys_ec_ecpay_ecpg_credit' !== $gateway_id ) {
			return null;
		}
		$mtn = '';
		$outcome = OrderPaymentDetail::mutate(
			$order_id,
			static function ( array $detail, int $cas_attempt, &$decision, ?object $fresh_row = null ) use ( $order_id, $gateway_id, &$mtn ): ?array {
				unset( $cas_attempt );
				$attempt = YSPaymentAttempt::current( $detail );
				$record  = YSPaymentDispatch::current( $detail );
				$root_a  = $detail['mer_trade_no'] ?? null;
				$root_b  = $detail['ecpay_merchant_trade_no'] ?? null;
				$operation = $detail['ecpay_operation_key'] ?? null;
				$charged_amount = $detail['ecpay_charged_amount'] ?? null;
				if ( ! is_string( $root_a )
					|| ! is_string( $root_b )
					|| ! hash_equals( $root_a, $root_b )
					|| ! self::canonical_merchant_trade_no( $root_a )
					|| ! is_string( $operation )
					|| '' !== (string) ( $attempt['id'] ?? '' )
					|| ! self::fresh_gateway_row_matches( $fresh_row, $gateway_id )
					|| ! self::required_positive_amount_value( $charged_amount )
					|| ! self::fresh_order_amount_matches( $fresh_row, (int) $charged_amount )
					|| ! self::successor_dispatch_allows( $detail, $order_id, $fresh_row )
					|| 'ecpay' !== ( $detail['payment_provider'] ?? null )
					|| $gateway_id !== ( $detail['payment_method'] ?? null )
					|| ! is_string( $detail['ecpay_environment'] ?? null )
					|| ! is_string( $detail['ecpay_merchant_id'] ?? null )
					|| ! self::modern_dispatch_matches(
						$detail,
						$order_id,
						$gateway_id,
						$operation,
						(string) ( $record['token'] ?? '' ),
						[ YSPaymentDispatch::STATE_SUBMITTED ]
					) ) {
					$decision = YSPaymentDetailStore::STALE;
					return null;
				}
				$attempt['id']                   = $root_a;
				$detail[ YSPaymentAttempt::KEY ] = $attempt;
				$mtn = $root_a;
				$decision = 'hosted_identity_migrated';
				return $detail;
			},
			null,
			true,
			[],
			'pending',
			[ 'gateway_id', 'payment_method', 'currency', 'total' ]
		);
		$detail = $outcome->get_detail();
		if ( ! $outcome->is_persisted() || '' === $mtn || ! is_array( $detail ) ) {
			return null;
		}
		$fingerprint = self::browser_fingerprint( $detail );
		return '' === $fingerprint ? null : [ 'merchant_trade_no' => $mtn, 'fingerprint' => $fingerprint ];
	}

	public static function browser_owner_matches(
		array $detail,
		int $order_id,
		string $gateway_id,
		string $merchant_trade_no,
		string $fingerprint,
		?object $fresh_row = null
	): bool {
		$credentials = Settings::payment_credentials();
		$environment = ! empty( $credentials['test_mode'] ) ? 'stage' : 'live';
		$merchant_id = (string) ( $credentials['merchant_id'] ?? '' );
		return self::browser_owner_matches_identity(
			$detail,
			$order_id,
			$gateway_id,
			$merchant_trade_no,
			$fingerprint,
			$merchant_id,
			$environment
		) && self::successor_dispatch_allows( $detail, $order_id, $fresh_row );
	}

	private static function browser_owner_matches_identity(
		array $detail,
		int $order_id,
		string $gateway_id,
		string $merchant_trade_no,
		string $fingerprint,
		string $merchant_id,
		string $environment
	): bool {
		$flow = $detail['ecpay_ecpg_flow'] ?? null;
		if ( ! self::canonical_merchant_trade_no( $merchant_trade_no )
			|| $order_id <= 0
			|| ! self::canonical_gateway( $gateway_id )
			|| 1 !== preg_match( '/^[a-f0-9]{32}$/D', $fingerprint )
			|| ! self::root_aliases_match( $detail, $merchant_trade_no, true )
			|| ! self::required_positive_amount_value( $detail['ecpay_charged_amount'] ?? null )
			|| ! self::required_exact( $detail, 'payment_provider', 'ecpay' )
			|| ! self::required_exact( $detail, 'payment_method', $gateway_id )
			|| ! self::required_exact( $detail, 'ecpay_environment', $environment )
			|| '' === $merchant_id
			|| ! self::required_exact( $detail, 'ecpay_merchant_id', $merchant_id )
			|| ! in_array( $flow, [ 'pay', 'bind' ], true )
			|| ! hash_equals( self::browser_fingerprint( $detail ), $fingerprint ) ) {
			return false;
		}
		$attempt = YSPaymentAttempt::current( $detail );
		$record  = YSPaymentDispatch::current( $detail );
		return self::modern_dispatch_matches(
				$detail,
				$order_id,
				$gateway_id,
				(string) ( $detail['ecpay_operation_key'] ?? '' ),
				(string) ( $record['token'] ?? '' ),
				[ YSPaymentDispatch::STATE_SUBMITTED ]
			)
			&& hash_equals( (string) ( $attempt['id'] ?? '' ), $merchant_trade_no );
	}

	public static function browser_owner_is_current(
		int $order_id,
		string $gateway_id,
		string $merchant_trade_no,
		string $fingerprint,
		?array $verified_identity = null
	): bool {
		YSOrder::forget( $order_id );
		$order = YSOrder::find( $order_id );
		if ( ! is_object( $order )
			|| ! hash_equals( (string) ( $order->gateway_id ?? '' ), $gateway_id )
			|| ! hash_equals( (string) ( $order->payment_method ?? '' ), $gateway_id ) ) {
			return false;
		}
		$detail = OrderPaymentDetail::read( $order_id );
		if ( ! is_array( $detail ) ) {
			return false;
		}
		if ( null === $verified_identity ) {
			return self::browser_owner_matches( $detail, $order_id, $gateway_id, $merchant_trade_no, $fingerprint, $order );
		}
		$merchant_id = $verified_identity['merchant_id'] ?? null;
		$environment = $verified_identity['environment'] ?? null;
		return is_string( $merchant_id )
			&& '' !== $merchant_id
			&& is_string( $environment )
			&& in_array( $environment, [ 'stage', 'live' ], true )
			&& self::browser_owner_matches_identity(
				$detail,
				$order_id,
				$gateway_id,
				$merchant_trade_no,
				$fingerprint,
				$merchant_id,
				$environment
			)
			&& self::successor_dispatch_allows( $detail, $order_id, $order );
	}

	/** Reserve the one hosted browser action allowed to authorize this attempt. */
	public static function claim_browser_authorization(
		int $order_id,
		string $gateway_id,
		string $merchant_trade_no,
		string $fingerprint,
		string $kind
	): string {
		if ( ! in_array( $kind, [ 'confirm', 'saved' ], true ) ) {
			return '';
		}
		try {
			$nonce = bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $error ) {
			unset( $error );
			return '';
		}
		$outcome = OrderPaymentDetail::mutate(
			$order_id,
			static function ( array $detail, int $cas_attempt, &$decision, ?object $fresh_row = null ) use (
				$order_id,
				$gateway_id,
				$merchant_trade_no,
				$fingerprint,
				$kind,
				$nonce
			): ?array {
				unset( $cas_attempt );
				if ( ! self::fresh_gateway_row_matches( $fresh_row, $gateway_id )
					|| ! self::browser_owner_matches( $detail, $order_id, $gateway_id, $merchant_trade_no, $fingerprint, $fresh_row ) ) {
					$decision = YSPaymentDetailStore::STALE;
					return null;
				}
				$record = YSPaymentDispatch::current( $detail );
				if ( array_key_exists( 'ecpay_browser_authorization', $record ) ) {
					$decision = 'already_claimed';
					return null;
				}
				$record['ecpay_browser_authorization'] = [
					'nonce'         => $nonce,
					'kind'          => $kind,
					'fingerprint'   => $fingerprint,
					'operation_key' => (string) ( $record['operation_key'] ?? '' ),
					'state'         => 'reserved',
					'claimed_at'    => time(),
				];
				$detail[ YSPaymentDispatch::KEY ] = $record;
				$decision = $nonce;
				return $detail;
			},
			null,
			true,
			[],
			'pending',
			[ 'gateway_id', 'payment_method', 'currency', 'total' ]
		);
		return $outcome->is_persisted() && hash_equals( $nonce, (string) $outcome->get_decision() ) ? $nonce : '';
	}

	/** Turn the local reservation into durable sent intent immediately pre-I/O. */
	public static function authorize_browser_send(
		int $order_id,
		string $gateway_id,
		string $merchant_trade_no,
		string $fingerprint,
		string $claim_nonce
	): bool {
		$outcome = OrderPaymentDetail::mutate(
			$order_id,
			static function ( array $detail, int $cas_attempt, &$decision, ?object $fresh_row = null ) use (
				$order_id,
				$gateway_id,
				$merchant_trade_no,
				$fingerprint,
				$claim_nonce
			): ?array {
				unset( $cas_attempt );
				if ( ! self::fresh_gateway_row_matches( $fresh_row, $gateway_id )
					|| ! self::browser_owner_matches( $detail, $order_id, $gateway_id, $merchant_trade_no, $fingerprint, $fresh_row ) ) {
					$decision = YSPaymentDetailStore::STALE;
					return null;
				}
				$record = YSPaymentDispatch::current( $detail );
				$claim  = $record['ecpay_browser_authorization'] ?? null;
				if ( ! is_array( $claim )
					|| 'reserved' !== ( $claim['state'] ?? null )
					|| ! is_string( $claim['nonce'] ?? null )
					|| ! hash_equals( $claim_nonce, $claim['nonce'] )
					|| ! hash_equals( $fingerprint, (string) ( $claim['fingerprint'] ?? '' ) )
					|| ! hash_equals( (string) ( $record['operation_key'] ?? '' ), (string) ( $claim['operation_key'] ?? '' ) ) ) {
					$decision = 'not_authorized';
					return null;
				}
				$claim['state']   = 'sent';
				$claim['sent_at'] = time();
				$record['ecpay_browser_authorization'] = $claim;
				$detail[ YSPaymentDispatch::KEY ] = $record;
				$decision = 'send_authorized';
				return $detail;
			},
			null,
			true,
			[],
			'pending',
			[ 'gateway_id', 'payment_method', 'currency', 'total' ]
		);
		return $outcome->is_persisted() && 'send_authorized' === $outcome->get_decision();
	}

	/**
	 * Atomically prove that a hosted provider response still belongs to the exact
	 * sent browser authorization before exposing its 3-D Secure URL.
	 *
	 * Provider data is deliberately not persisted here. The handoff marker is
	 * only a one-time browser capability; the later callback still owns payment
	 * settlement through the normal lifecycle CAS.
	 *
	 * `$reported_amount` 為 null 表示綠界回應沒有帶金額：CreatePayment「需 3D 驗證」的
	 * 回應（官方規格 9053「建立交易」，技能指南 02-payment-ecpg.md「情境 B」）OrderInfo 只有
	 * MerchantTradeNo，沒有 TradeAmt 也沒有 CardInfo。此時在 CAS 內改用這次付款嘗試自己記錄、
	 * 建單時送出的 `ecpay_charged_amount`（必須是正規正整數）交給 callback_claim；回應有帶
	 * 金額時照舊以回報金額比對，回報 0 或不是正整數一律拒絕。商店代號、環境、MerchantTradeNo、
	 * 付款嘗試、瀏覽器授權（nonce、fingerprint、operation_key）與一次性交付的檢查都不變。
	 * 沒帶金額時，交付當下沒有「綠界回報的金額等於送出金額」這項證據；金額改由之後的
	 * ReturnURL／OrderResultURL 回呼與查單核對 TradeAmt 等於 `ecpay_charged_amount` 才標已付款。
	 *
	 * `$reason` 回報結果：交付成功為 ''；拒絕時是下列固定代碼之一，只供 log 診斷，不含任何
	 * 卡號、token、金鑰或個資。
	 *   - 送出前：order_invalid、trade_no_invalid、merchant_mismatch、amount_invalid、
	 *     browser_token_invalid、environment_invalid、random_unavailable
	 *   - CAS 內：row_mismatch、owner_mismatch、successor_blocked、authorization_missing、
	 *     authorization_already_handed_off、authorization_not_sent、nonce_mismatch、
	 *     fingerprint_mismatch、operation_mismatch、trade_no_mismatch、recorded_amount_invalid、
	 *     amount_mismatch、attempt_mismatch（記錄金額不正規時，owner 檢查先擋下，代碼是
	 *     owner_mismatch；recorded_amount_invalid 是其後的雙重保險）
	 *   - 寫入：store_failed（檢查都過了但沒寫進去）
	 */
	public static function claim_browser_result_handoff(
		int $order_id,
		string $gateway_id,
		string $browser_merchant_trade_no,
		string $fingerprint,
		string $claim_nonce,
		string $credential_merchant_id,
		string $environment,
		string $reported_merchant_id,
		string $reported_merchant_trade_no,
		?int $reported_amount,
		?string &$reason = null
	): bool {
		$reason = '';
		if ( $order_id <= 0 || ! self::canonical_gateway( $gateway_id ) ) {
			$reason = 'order_invalid';
		} elseif ( ! self::canonical_merchant_trade_no( $browser_merchant_trade_no )
			|| ! self::canonical_merchant_trade_no( $reported_merchant_trade_no ) ) {
			$reason = 'trade_no_invalid';
		} elseif ( '' === $reported_merchant_id
			|| '' === $credential_merchant_id
			|| ! hash_equals( $credential_merchant_id, $reported_merchant_id ) ) {
			$reason = 'merchant_mismatch';
		} elseif ( null !== $reported_amount && $reported_amount <= 0 ) {
			$reason = 'amount_invalid';
		} elseif ( 1 !== preg_match( '/^[a-f0-9]{32}$/D', $fingerprint )
			|| 1 !== preg_match( '/^[a-f0-9]{32}$/D', $claim_nonce ) ) {
			$reason = 'browser_token_invalid';
		} elseif ( ! in_array( $environment, [ 'stage', 'live' ], true ) ) {
			$reason = 'environment_invalid';
		}
		if ( '' !== $reason ) {
			return false;
		}
		try {
			$handoff_nonce = bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $error ) {
			unset( $error );
			$reason = 'random_unavailable';
			return false;
		}
		$cas_reason = '';
		$outcome = OrderPaymentDetail::mutate(
			$order_id,
			static function ( array $detail, int $cas_attempt, &$decision, ?object $fresh_row = null ) use (
				$order_id,
				$gateway_id,
				$browser_merchant_trade_no,
				$fingerprint,
				$claim_nonce,
				$credential_merchant_id,
				$reported_merchant_id,
				$reported_merchant_trade_no,
				$reported_amount,
				$environment,
				$handoff_nonce,
				&$cas_reason
			): ?array {
				unset( $cas_attempt );
				$cas_reason = '';
				if ( ! self::fresh_gateway_row_matches( $fresh_row, $gateway_id ) ) {
					$cas_reason = 'row_mismatch';
				} elseif ( ! self::browser_owner_matches_identity(
					$detail,
					$order_id,
					$gateway_id,
					$browser_merchant_trade_no,
					$fingerprint,
					$credential_merchant_id,
					$environment
				) ) {
					$cas_reason = 'owner_mismatch';
				} elseif ( ! self::successor_dispatch_allows( $detail, $order_id, $fresh_row ) ) {
					$cas_reason = 'successor_blocked';
				}
				if ( '' !== $cas_reason ) {
					$decision = YSPaymentDetailStore::STALE;
					return null;
				}
				$record        = YSPaymentDispatch::current( $detail );
				$authorization = $record['ecpay_browser_authorization'] ?? null;
				if ( ! is_array( $authorization ) ) {
					$cas_reason = 'authorization_missing';
				} elseif ( 'handed_off' === ( $authorization['state'] ?? null ) ) {
					$cas_reason = 'authorization_already_handed_off';
				} elseif ( 'sent' !== ( $authorization['state'] ?? null ) ) {
					$cas_reason = 'authorization_not_sent';
				} elseif ( ! is_string( $authorization['nonce'] ?? null )
					|| ! hash_equals( $claim_nonce, $authorization['nonce'] ) ) {
					$cas_reason = 'nonce_mismatch';
				} elseif ( ! hash_equals( $fingerprint, (string) ( $authorization['fingerprint'] ?? '' ) ) ) {
					$cas_reason = 'fingerprint_mismatch';
				} elseif ( ! hash_equals( (string) ( $record['operation_key'] ?? '' ), (string) ( $authorization['operation_key'] ?? '' ) ) ) {
					$cas_reason = 'operation_mismatch';
				}
				if ( '' !== $cas_reason ) {
					$decision = 'browser_result_not_owned';
					return null;
				}
				if ( ! hash_equals( $browser_merchant_trade_no, $reported_merchant_trade_no ) ) {
					$cas_reason = 'trade_no_mismatch';
					$decision   = YSPaymentDetailStore::STALE;
					return null;
				}

				// 綠界沒回報金額（null）時，以這份最新付款明細裡、這次嘗試建單時送出的金額交給
				// callback_claim；記錄不是正規正整數就不交付。
				$claim_amount = $reported_amount;
				if ( null === $claim_amount ) {
					$recorded_amount = $detail['ecpay_charged_amount'] ?? null;
					if ( ! self::required_positive_amount_value( $recorded_amount ) ) {
						$cas_reason = 'recorded_amount_invalid';
						$decision   = YSPaymentDetailStore::STALE;
						return null;
					}
					$claim_amount = (int) $recorded_amount;
				}
				// callback_claim 的 modern 分支同樣要求這一條；先單獨檢查，只是為了給出固定代碼。
				if ( ! self::required_positive_amount( $detail, 'ecpay_charged_amount', $claim_amount ) ) {
					$cas_reason = 'amount_mismatch';
					$decision   = YSPaymentDetailStore::STALE;
					return null;
				}

				$fresh_order = (object) [
					'id'             => $order_id,
					'status'         => 'pending',
					'gateway_id'     => (string) ( $fresh_row->gateway_id ?? '' ),
					'payment_method' => (string) ( $fresh_row->payment_method ?? '' ),
				];
				$provider_claim = self::callback_claim(
					$fresh_order,
					$detail,
					$reported_merchant_trade_no,
					$claim_amount,
					$reported_merchant_id,
					$environment,
					self::ACTION_SUCCESS
				);
				if ( ! is_array( $provider_claim )
					|| 'modern' !== ( $provider_claim['mode'] ?? null ) ) {
					$cas_reason = 'attempt_mismatch';
					$decision   = YSPaymentDetailStore::STALE;
					return null;
				}

				$authorization['state']         = 'handed_off';
				$authorization['handoff_nonce'] = $handoff_nonce;
				$authorization['handed_off_at'] = time();
				$record['ecpay_browser_authorization'] = $authorization;
				$detail[ YSPaymentDispatch::KEY ] = $record;
				$decision = $handoff_nonce;
				return $detail;
			},
			null,
			true,
			[],
			'pending',
			[ 'gateway_id', 'payment_method', 'currency', 'total' ]
		);
		$handed_off = $outcome->is_persisted() && hash_equals( $handoff_nonce, (string) $outcome->get_decision() );
		$reason = $handed_off ? '' : ( '' !== $cas_reason ? $cas_reason : 'store_failed' );
		return $handed_off;
	}

	/** Release only a pre-send reservation; a sent claim is never rewound. */
	public static function release_browser_authorization(
		int $order_id,
		string $gateway_id,
		string $merchant_trade_no,
		string $fingerprint,
		string $claim_nonce
	): bool {
		$outcome = OrderPaymentDetail::mutate(
			$order_id,
			static function ( array $detail, int $cas_attempt, &$decision, ?object $fresh_row = null ) use (
				$order_id,
				$gateway_id,
				$merchant_trade_no,
				$fingerprint,
				$claim_nonce
			): ?array {
				unset( $cas_attempt );
				if ( ! self::fresh_gateway_row_matches( $fresh_row, $gateway_id )
					|| ! self::browser_owner_matches( $detail, $order_id, $gateway_id, $merchant_trade_no, $fingerprint ) ) {
					$decision = YSPaymentDetailStore::STALE;
					return null;
				}
				$record = YSPaymentDispatch::current( $detail );
				$claim  = $record['ecpay_browser_authorization'] ?? null;
				if ( ! is_array( $claim )
					|| 'reserved' !== ( $claim['state'] ?? null )
					|| ! is_string( $claim['nonce'] ?? null )
					|| ! hash_equals( $claim_nonce, $claim['nonce'] ) ) {
					$decision = 'not_releasable';
					return null;
				}
				unset( $record['ecpay_browser_authorization'] );
				$detail[ YSPaymentDispatch::KEY ] = $record;
				$decision = 'released';
				return $detail;
			},
			null,
			true,
			[],
			'pending',
			[ 'gateway_id', 'payment_method' ]
		);
		return $outcome->is_persisted() && 'released' === $outcome->get_decision();
	}

	/**
	 * YS CART 3.0.6 的 ys_ec_page_payment_unsent：站內付在本站頁面刷卡，付款確認從來沒有送給綠界時回 true，其他一律原樣回傳。
	 *
	 * 扣款只發生在付款確認（confirm()、charge_saved()）之後，送出前一定先寫 ecpay_browser_authorization（claim_browser_authorization()、
	 * authorize_browser_send()，寫入時核對訂單還是待付款、這次付款沒有被新的付款取代），所以沒有這個鍵就是沒有送出；有這個鍵，不論狀態、
	 * 讀不讀得懂，都不說沒有送出。0.5.10 之前開的付款頁沒有這個鍵，升級後分不出送過沒有：編號要由 0.5.16 起的登記發出才算。
	 *
	 * 核心在改訂單的寫入條件裡呼叫：只看傳入的明細，不讀寫資料庫、不連線。
	 */
	public static function hosted_card_unsent( mixed $unsent, mixed $detail = [], mixed $provider = '', mixed $gateway_id = '' ): mixed {
		return self::is_current_hosted_card_payment( $detail, $provider, $gateway_id )
			&& ! array_key_exists( 'ecpay_browser_authorization', YSPaymentDispatch::current( $detail ) )
			&& is_callable( [ YSPaymentMerchantTradeNo::class, 'issued' ] )
			&& YSPaymentMerchantTradeNo::issued( $detail, 'ecpay', $detail['ecpay_merchant_trade_no'] )
			? true : $unsent;
	}

	/**
	 * YS CART 3.0.6 的 ys_ec_payment_charge_sent：站內付的付款確認已送給綠界、還沒有結果時，回送出時間（送出前就記下的 sent_at）。
	 * 綠界要求銀行驗證、已把顧客交給銀行頁面（handed_off）的還沒扣款，不算；沒有送出或不是這種付款，一律原樣回傳。
	 */
	public static function hosted_card_charge_sent( mixed $charge, mixed $detail = [], mixed $provider = '', mixed $gateway_id = '' ): mixed {
		if ( ! self::is_current_hosted_card_payment( $detail, $provider, $gateway_id ) ) {
			return $charge;
		}
		$authorization = YSPaymentDispatch::current( $detail )['ecpay_browser_authorization'] ?? null;
		$sent_at       = is_array( $authorization ) && 'sent' === ( $authorization['state'] ?? null ) ? ( $authorization['sent_at'] ?? null ) : null;
		return is_int( $sent_at ) && $sent_at > 0 ? [ 'first' => $sent_at, 'last' => $sent_at, 'name' => '' ] : $charge;
	}

	/** 顧客在本站付款頁刷卡的那一次付款，而且明細上的綠界欄位屬於目前這一次。續約單與本站幕後扣款（token_charge）不算。 */
	private static function is_current_hosted_card_payment( mixed $detail, mixed $provider, mixed $gateway_id ): bool {
		if ( 'ecpay' !== $provider || 'ys_ec_ecpay_ecpg_credit' !== $gateway_id || ! is_array( $detail )
			|| 'subscription_renewal' === ( $detail['type'] ?? null )
			|| ! in_array( $detail['ecpay_ecpg_flow'] ?? null, [ 'pay', 'bind' ], true ) ) {
			return false;
		}
		$operation = $detail['ecpay_operation_key'] ?? null;
		$number    = $detail['ecpay_merchant_trade_no'] ?? null;
		return is_string( $operation ) && '' !== $operation && $operation === ( YSPaymentDispatch::current( $detail )['operation_key'] ?? null )
			&& is_string( $number ) && '' !== $number && $number === ( YSPaymentAttempt::current( $detail )['id'] ?? null );
	}

	/** @return array{schema:int,entries:array<string,array<string,mixed>>}|null */
	private static function late_ledger( array $detail ): ?array {
		if ( ! array_key_exists( self::LATE_SETTLEMENT_KEY, $detail ) ) {
			return [ 'schema' => self::LATE_SCHEMA, 'entries' => [] ];
		}

		$ledger = $detail[ self::LATE_SETTLEMENT_KEY ];
		$ledger_keys = is_array( $ledger ) ? array_keys( $ledger ) : [];
		sort( $ledger_keys );
		if ( ! is_array( $ledger )
			|| [ 'entries', 'schema' ] !== $ledger_keys
			|| self::LATE_SCHEMA !== ( $ledger['schema'] ?? null )
			|| ! is_array( $ledger['entries'] ?? null )
			|| ( [] !== $ledger['entries'] && array_is_list( $ledger['entries'] ) )
			|| count( $ledger['entries'] ) > self::LATE_MAX_ENTRIES ) {
			return null;
		}

		return [
			'schema'  => self::LATE_SCHEMA,
			'entries' => $ledger['entries'],
		];
	}

	/** @param array<string,mixed> $entry */
	private static function valid_late_entry_for_order( string $entry_key, array $entry, int $order_id ): bool {
		$expected_keys = [
			'anomalies',
			'archived_at',
			'amount',
			'bank_digest',
			'claim_digest',
			'currency',
			'environment',
			'expire_digest',
			'gateway_id',
			'last_action',
			'last_callback_at',
			'last_callback_evidence_digest',
			'last_rtn_code',
			'last_trade_no',
			'last_trade_no_digest',
			'mer_trade_no',
			'merchant_digest',
			'order_id',
			'pay_no_digest',
			'payment_family',
			'predecessor_dispatch_digest',
			'predecessor_generation',
			'predecessor_nonce_digest',
			'provider',
			'schema',
			'state',
			'successor_dispatch_digest',
			'successor_gateway_id',
			'successor_generation',
			'successor_nonce_digest',
		];
		$actual_keys = array_keys( $entry );
		sort( $expected_keys );
		sort( $actual_keys );
		if ( $expected_keys !== $actual_keys
			|| self::LATE_ENTRY_SCHEMA !== ( $entry['schema'] ?? null )
			|| $order_id <= 0 || $order_id !== ( $entry['order_id'] ?? null )
			|| 'ecpay' !== ( $entry['provider'] ?? null )
			|| ! isset( self::OFFLINE_GATEWAYS[ (string) ( $entry['gateway_id'] ?? '' ) ] )
			|| self::OFFLINE_GATEWAYS[ (string) $entry['gateway_id'] ] !== ( $entry['payment_family'] ?? null )
			|| ! self::canonical_merchant_trade_no( (string) ( $entry['mer_trade_no'] ?? '' ) )
			|| ! hash_equals( hash( 'sha256', 'ecpay|' . $order_id . '|' . $entry['mer_trade_no'] ), $entry_key )
			|| ! is_int( $entry['amount'] ?? null ) || $entry['amount'] <= 0
			|| 'TWD' !== ( $entry['currency'] ?? null )
			|| ! in_array( $entry['environment'] ?? null, [ 'stage', 'live' ], true )
			|| ! self::digest_or_empty( $entry['bank_digest'] ?? null )
			|| ( 'atm' === ( $entry['payment_family'] ?? null ) && ! self::digest( $entry['bank_digest'] ?? null ) )
			|| ! self::digest( $entry['pay_no_digest'] ?? null )
			|| ! self::digest( $entry['expire_digest'] ?? null )
			|| ! self::digest( $entry['merchant_digest'] ?? null )
			|| ! is_int( $entry['predecessor_generation'] ?? null ) || $entry['predecessor_generation'] <= 0
			|| ! self::digest( $entry['predecessor_nonce_digest'] ?? null )
			|| ! self::digest( $entry['predecessor_dispatch_digest'] ?? null )
			|| ! is_int( $entry['successor_generation'] ?? null )
			|| $entry['successor_generation'] !== $entry['predecessor_generation'] + 1
			|| ! self::digest( $entry['successor_nonce_digest'] ?? null )
			|| ! self::digest( $entry['successor_dispatch_digest'] ?? null )
			|| 1 !== preg_match( '/^ys_ec_[a-z0-9_]{1,90}$/D', (string) ( $entry['successor_gateway_id'] ?? '' ) )
			|| ! self::mysql_time( $entry['archived_at'] ?? null )
			|| ! self::digest( $entry['claim_digest'] ?? null )
			|| ! hash_equals( self::late_claim_digest( $entry ), (string) $entry['claim_digest'] )
			|| ! in_array( $entry['state'] ?? null, [ self::LATE_STATE_OPEN, self::LATE_STATE_PROVIDER_TERMINAL, self::LATE_STATE_PAID_MANUAL ], true )
			|| ! self::provider_trade_no_or_empty( $entry['last_trade_no'] ?? null )
			|| ! self::digest_or_empty( $entry['last_trade_no_digest'] ?? null )
			|| ( '' === $entry['last_trade_no'] ) !== ( '' === $entry['last_trade_no_digest'] )
			|| ( '' !== $entry['last_trade_no']
				&& ! hash_equals( hash( 'sha256', $entry['last_trade_no'] ), (string) $entry['last_trade_no_digest'] ) )
			|| ! self::digest_or_empty( $entry['last_callback_evidence_digest'] ?? null )
			|| ! self::valid_late_anomalies( $entry['anomalies'] ?? null, $order_id, (string) ( $entry['mer_trade_no'] ?? '' ) ) ) {
			return false;
		}

		$action = $entry['last_action'] ?? null;
		$rtn_code = $entry['last_rtn_code'] ?? null;
		$at = $entry['last_callback_at'] ?? null;
		if ( self::LATE_STATE_OPEN === $entry['state'] && '' === $action ) {
			return '' === $rtn_code
				&& '' === $entry['last_trade_no']
				&& '' === $entry['last_trade_no_digest']
				&& '' === $entry['last_callback_evidence_digest']
				&& null === $at;
		}
		if ( self::LATE_STATE_OPEN === $entry['state'] ) {
			return self::ACTION_PAYMENT_INFO === $action
				&& in_array( $rtn_code, [ '2', '10100073' ], true )
				&& self::digest( $entry['last_callback_evidence_digest'] )
				&& self::mysql_time( $at );
		}
		if ( self::LATE_STATE_PROVIDER_TERMINAL === $entry['state'] ) {
			return self::ACTION_FAILURE === $action
				&& is_string( $rtn_code )
				&& 1 === preg_match( '/^[0-9]{1,10}$/D', $rtn_code )
				&& ! in_array( $rtn_code, [ '1', '2', '10100073' ], true )
				&& self::digest( $entry['last_callback_evidence_digest'] )
				&& self::mysql_time( $at );
		}

		return self::ACTION_SUCCESS === $action
			&& '1' === $rtn_code
			&& null !== self::provider_trade_no( $entry['last_trade_no'] )
			&& hash_equals( hash( 'sha256', $entry['last_trade_no'] ), (string) $entry['last_trade_no_digest'] )
			&& self::digest( $entry['last_trade_no_digest'] )
			&& self::digest( $entry['last_callback_evidence_digest'] )
			&& self::mysql_time( $at );
	}

	/** @param array<string,mixed> $entry */
	private static function late_claim_digest( array $entry ): string {
		$claim = [];
		foreach ( [
			'schema', 'order_id', 'provider', 'gateway_id', 'payment_family', 'mer_trade_no',
			'pay_no_digest', 'expire_digest', 'bank_digest', 'amount', 'currency', 'merchant_digest',
			'environment', 'predecessor_generation', 'predecessor_nonce_digest',
			'predecessor_dispatch_digest', 'successor_generation', 'successor_nonce_digest',
			'successor_dispatch_digest', 'successor_gateway_id', 'archived_at',
		] as $key ) {
			$claim[ $key ] = $entry[ $key ] ?? null;
		}
		return hash( 'sha256', (string) json_encode( $claim, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	/** @param mixed $anomalies */
	private static function valid_late_anomalies( mixed $anomalies, int $order_id, string $merchant_trade_no ): bool {
		if ( ! is_array( $anomalies )
			|| ( [] !== $anomalies && array_is_list( $anomalies ) )
			|| count( $anomalies ) > self::LATE_MAX_ANOMALIES ) {
			return false;
		}
		foreach ( $anomalies as $key => $anomaly ) {
			if ( ! is_string( $key ) || ! is_array( $anomaly ) || array_is_list( $anomaly ) ) {
				return false;
			}
			$expected_keys = [
				'action', 'amount', 'environment', 'evidence_digest', 'merchant_digest',
				'reason', 'recorded_at', 'rtn_code', 'schema', 'trade_no',
			];
			$actual_keys = array_keys( $anomaly );
			sort( $expected_keys );
			sort( $actual_keys );
			if ( $expected_keys !== $actual_keys
				|| 1 !== ( $anomaly['schema'] ?? null )
				|| ! in_array( $anomaly['reason'] ?? null, [
					'receipt_mismatch', 'trade_no_missing', 'divergent_after_paid', 'divergent_after_terminal',
				], true )
				|| ! in_array( $anomaly['action'] ?? null, [ self::ACTION_SUCCESS, self::ACTION_FAILURE, self::ACTION_PAYMENT_INFO ], true )
				|| ! is_int( $anomaly['amount'] ?? null ) || $anomaly['amount'] < 0
				|| ! self::provider_trade_no_or_empty( $anomaly['trade_no'] ?? null )
				|| ! is_string( $anomaly['rtn_code'] ?? null )
				|| 1 !== preg_match( '/^(?:[0-9]{1,10})?$/D', $anomaly['rtn_code'] )
				|| ! self::digest( $anomaly['merchant_digest'] ?? null )
				|| ! in_array( $anomaly['environment'] ?? null, [ 'stage', 'live' ], true )
				|| ! self::digest( $anomaly['evidence_digest'] ?? null )
				|| ! self::mysql_time( $anomaly['recorded_at'] ?? null )
				|| ! hash_equals(
					hash( 'sha256', 'ecpay-anomaly|' . $order_id . '|' . $merchant_trade_no . '|' . $anomaly['reason'] . '|' . $anomaly['evidence_digest'] ),
					$key
				) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Add one immutable, bounded receipt for a verified callback which names a
	 * known predecessor but cannot alter its authoritative state.
	 *
	 * @param array<string,mixed> $entry
	 * @param array<string,string> $params
	 * @return array<string,mixed>|null
	 */
	private static function append_late_anomaly(
		array $entry,
		array $params,
		string $merchant_id,
		string $environment,
		string $action,
		int $amount,
		string $reason,
		string $evidence
	): ?array {
		$anomalies = $entry['anomalies'] ?? null;
		if ( ! self::valid_late_anomalies( $anomalies, (int) $entry['order_id'], (string) $entry['mer_trade_no'] ) ) {
			return null;
		}
		$trade_no = self::provider_trade_no( $params['TradeNo'] ?? null ) ?? '';
		$rtn_code = self::bounded_text( $params['RtnCode'] ?? null, 10 );
		$rtn_code = is_string( $rtn_code ) && 1 === preg_match( '/^[0-9]{1,10}$/D', $rtn_code ) ? $rtn_code : '';
		$key = hash(
			'sha256',
			'ecpay-anomaly|' . $entry['order_id'] . '|' . $entry['mer_trade_no'] . '|' . $reason . '|' . $evidence
		);
		$anomaly = [
			'schema'          => 1,
			'reason'          => $reason,
			'action'          => $action,
			'rtn_code'        => $rtn_code,
			'amount'          => max( 0, $amount ),
			'trade_no'        => $trade_no,
			'merchant_digest' => hash( 'sha256', $merchant_id ),
			'environment'     => $environment,
			'evidence_digest' => $evidence,
			'recorded_at'     => current_time( 'mysql' ),
		];
		if ( array_key_exists( $key, $anomalies ) ) {
			$existing = $anomalies[ $key ];
			unset( $anomaly['recorded_at'] );
			if ( ! is_array( $existing ) ) {
				return null;
			}
			$existing_without_time = $existing;
			unset( $existing_without_time['recorded_at'] );
			if ( count( $anomaly ) !== count( $existing_without_time ) ) { return null; }
			foreach ( $anomaly as $field => $value ) {
				if ( ! array_key_exists( $field, $existing_without_time ) || $existing_without_time[$field] !== $value ) { return null; }
			}
			return $entry;
		}
		if ( count( $anomalies ) >= self::LATE_MAX_ANOMALIES ) {
			return null;
		}
		$anomalies[ $key ] = $anomaly;
		$entry['anomalies'] = $anomalies;
		return self::valid_late_anomalies( $anomalies, (int) $entry['order_id'], (string) $entry['mer_trade_no'] )
			? $entry
			: null;
	}

	/** @param array<string,mixed> $entry @param array<string,string> $params */
	private static function late_callback_matches(
		array $entry,
		array $params,
		string $merchant_id,
		string $environment,
		string $action,
		int $amount
	): bool {
		$mtn = self::bounded_text( $params['MerchantTradeNo'] ?? null, 20 );
		$payment_type = self::bounded_text( $params['PaymentType'] ?? null, 100 );
		$rtn_code = self::bounded_text( $params['RtnCode'] ?? null, 10 );
		if ( null === $mtn || null === $payment_type || null === $rtn_code
			|| ! hash_equals( (string) $entry['mer_trade_no'], $mtn )
			|| $amount !== (int) $entry['amount']
			|| ! hash_equals( (string) $entry['merchant_digest'], hash( 'sha256', $merchant_id ) )
			|| ! hash_equals( (string) $entry['environment'], $environment )
			|| ! hash_equals( $merchant_id, (string) ( $params['MerchantID'] ?? '' ) )
			|| ! hash_equals( (string) $entry['payment_family'], self::offline_payment_family( $payment_type ) ) ) {
			return false;
		}

		if ( self::ACTION_SUCCESS === $action ) {
			return '1' === $rtn_code && null !== self::provider_trade_no( $params['TradeNo'] ?? null );
		}
		if ( self::ACTION_FAILURE === $action ) {
			return 1 === preg_match( '/^[0-9]{1,10}$/D', $rtn_code )
				&& ! in_array( $rtn_code, [ '1', '2', '10100073' ], true );
		}
		if ( ! in_array( $rtn_code, [ '2', '10100073' ], true ) ) {
			return false;
		}

		$pay_no = 'atm' === $entry['payment_family']
			? self::bounded_text( $params['vAccount'] ?? null, 100 )
			: self::bounded_text( $params['PaymentNo'] ?? null, 100 );
		$expires = self::bounded_text( $params['ExpireDate'] ?? null, 100 );
		if ( null === $pay_no || null === $expires
			|| ! hash_equals( (string) $entry['pay_no_digest'], hash( 'sha256', $pay_no ) )
			|| ! hash_equals( (string) $entry['expire_digest'], hash( 'sha256', $expires ) ) ) {
			return false;
		}
		if ( 'atm' !== $entry['payment_family'] ) {
			return true;
		}
		$bank = self::bounded_text( $params['BankCode'] ?? null, 30 );
		return null !== $bank
			&& self::digest( $entry['bank_digest'] )
			&& hash_equals( (string) $entry['bank_digest'], hash( 'sha256', $bank ) );
	}

	/** @param array<string,string> $params */
	private static function late_callback_digest( array $params, string $action ): string {
		$trade_no = self::bounded_text( $params['TradeNo'] ?? null, 100 );
		$family = self::offline_payment_family( $params['PaymentType'] ?? null );
		$pay_no = self::bounded_text(
			'atm' === $family ? ( $params['vAccount'] ?? null ) : ( $params['PaymentNo'] ?? null ),
			100
		);
		$expires = self::bounded_text( $params['ExpireDate'] ?? null, 100 );
		$bank = self::bounded_text( $params['BankCode'] ?? null, 30 );
		$canonical = [
			'action'            => $action,
			'merchant_id'       => (string) ( $params['MerchantID'] ?? '' ),
			'merchant_trade_no' => (string) ( $params['MerchantTradeNo'] ?? '' ),
			'trade_amount'      => (string) ( $params['TradeAmt'] ?? '' ),
			'rtn_code'          => (string) ( $params['RtnCode'] ?? '' ),
			'payment_type'      => (string) ( $params['PaymentType'] ?? '' ),
			'trade_no_digest'   => null === $trade_no ? '' : hash( 'sha256', $trade_no ),
			'pay_no_digest'     => null === $pay_no ? '' : hash( 'sha256', $pay_no ),
			'expire_digest'     => null === $expires ? '' : hash( 'sha256', $expires ),
			'bank_digest'       => null === $bank ? '' : hash( 'sha256', $bank ),
		];
		return hash( 'sha256', (string) json_encode( $canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	private static function offline_payment_family( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = strtoupper( trim( $value ) );
		if ( 'ATM' === $value || 1 === preg_match( '/^ATM(?:_|$)/D', $value ) ) {
			return 'atm';
		}
		if ( in_array( $value, [ 'CVS', 'CVS_CODE' ], true )
			|| 1 === preg_match( '/^(?:CVS|BARCODE)(?:_|$)/D', $value ) ) {
			return 'cvs';
		}
		return '';
	}

	/**
	 * Classify whether selecting a gateway can expose another long-lived payment
	 * account/code while an archived ECPay instrument is still payable.
	 *
	 * ECPay descriptors are the provider's closed source of truth. Cross-provider
	 * delayed gateways are the exact current Core inventory; a genuinely unknown
	 * target is deliberately unclassified (null) and therefore fails closed at
	 * the OPEN-receipt gate. This does not grant any predecessor rotation right.
	 */
	private static function successor_may_issue_delayed_instrument( string $gateway_id ): ?bool {
		$descriptor = EcpayPaymentCatalog::get( $gateway_id );
		if ( is_array( $descriptor ) ) {
			$choose_payment = (string) ( $descriptor['choose_payment'] ?? '' );
			return in_array( $choose_payment, [ 'ATM', 'CVS', 'BARCODE' ], true );
		}
		if ( isset( self::EXTERNAL_DELAYED_GATEWAYS[ $gateway_id ] ) ) {
			return true;
		}
		$is_bank_transfer = class_exists( YSBankTransferMethodId::class )
			&& method_exists( YSBankTransferMethodId::class, 'is_bank_transfer_id' )
			? YSBankTransferMethodId::is_bank_transfer_id( $gateway_id )
			: 'ys_ec_bank_transfer' === $gateway_id;
		if ( $is_bank_transfer || isset( self::KNOWN_NON_DELAYED_GATEWAYS[ $gateway_id ] ) ) {
			return false;
		}
		return null;
	}

	private static function bounded_text( mixed $value, int $max_bytes ): ?string {
		if ( ! is_string( $value ) || $max_bytes <= 0 || '' === $value
			|| trim( $value ) !== $value || strlen( $value ) > $max_bytes
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/D', $value ) ) {
			return null;
		}
		return $value;
	}

	private static function provider_trade_no( mixed $value ): ?string {
		$value = self::bounded_text( $value, 100 );
		return null !== $value && 1 === preg_match( '/^[A-Za-z0-9._-]{1,100}$/D', $value )
			? $value
			: null;
	}

	private static function provider_trade_no_or_empty( mixed $value ): bool {
		return '' === $value || null !== self::provider_trade_no( $value );
	}

	private static function digest( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $value );
	}

	private static function digest_or_empty( mixed $value ): bool {
		return '' === $value || self::digest( $value );
	}

	private static function mysql_time( mixed $value ): bool {
		return is_string( $value )
			&& 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value );
	}

	/** @param array<string,mixed> $claim */
	private static function callback_claim_matches( array $detail, array $claim ): bool {
		$mode = (string) ( $claim['mode'] ?? '' );
		$mtn  = (string) ( $claim['merchant_trade_no'] ?? '' );
		$amount = (int) ( $claim['charged_amount'] ?? 0 );
		if ( ! self::root_aliases_match( $detail, $mtn, 'legacy' !== $mode )
			|| ( array_key_exists( 'ecpay_charged_amount', $detail )
				? ! self::required_positive_amount( $detail, 'ecpay_charged_amount', $amount )
				: 'legacy' !== $mode ) ) {
			return false;
		}

		if ( 'legacy' === $mode ) {
			return ! array_key_exists( YSPaymentAttempt::KEY, $detail )
				&& ! array_key_exists( YSPaymentDispatch::KEY, $detail )
				&& ! array_key_exists( YSPaymentAttempt::HISTORY_KEY, $detail )
				&& '' === (string) ( $detail['ecpay_operation_key'] ?? '' )
				&& self::optional_exact( $detail, 'payment_provider', 'ecpay' )
				&& self::optional_exact( $detail, 'payment_method', (string) ( $claim['gateway_id'] ?? '' ) )
				&& self::optional_exact( $detail, 'ecpay_merchant_id', (string) ( $claim['merchant_id'] ?? '' ) )
				&& ( '' === (string) ( $claim['environment'] ?? '' )
					|| self::optional_exact( $detail, 'ecpay_environment', (string) $claim['environment'] ) );
		}
		if ( ! self::required_exact( $detail, 'payment_provider', 'ecpay' )
			|| ! self::required_exact( $detail, 'payment_method', (string) ( $claim['gateway_id'] ?? '' ) )
			|| ! self::required_exact( $detail, 'ecpay_merchant_id', (string) ( $claim['merchant_id'] ?? '' ) )
			|| ( '' !== (string) ( $claim['environment'] ?? '' )
				&& ! self::required_exact( $detail, 'ecpay_environment', (string) $claim['environment'] ) ) ) {
			return false;
		}

		$attempt = YSPaymentAttempt::current( $detail );
		$record  = YSPaymentDispatch::current( $detail );
		$attempt_id = $attempt['id'] ?? null;
		if ( ! is_string( $attempt_id )
			|| ( 'migrated' === $mode ? '' !== $attempt_id : ! hash_equals( $attempt_id, $mtn ) )
			|| ( $attempt['generation'] ?? null ) !== ( $claim['attempt_generation'] ?? null )
			|| ( $attempt['nonce'] ?? null ) !== ( $claim['attempt_nonce'] ?? null )
			|| ( $record['token'] ?? null ) !== ( $claim['dispatch_token'] ?? null ) ) {
			return false;
		}

		return self::modern_dispatch_matches(
			$detail,
			(int) ( $claim['order_id'] ?? 0 ),
			(string) ( $claim['gateway_id'] ?? '' ),
			(string) ( $claim['operation_key'] ?? '' ),
			(string) ( $claim['dispatch_token'] ?? '' ),
			[ YSPaymentDispatch::STATE_SUBMITTED, YSPaymentDispatch::STATE_INDETERMINATE, YSPaymentDispatch::STATE_TERMINAL ]
		) && self::callback_action_allows_record( $detail, (string) ( $claim['action'] ?? '' ) );
	}

	/** @param list<string> $states */
	private static function modern_dispatch_matches(
		array $detail,
		int $order_id,
		string $gateway_id,
		string $operation_key,
		string $dispatch_token,
		array $states
	): bool {
		$attempt = YSPaymentAttempt::current( $detail );
		$record  = YSPaymentDispatch::current( $detail );
		$state = YSPaymentDispatch::state( $detail );
		if ( [] === $attempt || [] === $record
			|| 'ecpay' !== ( $attempt['provider'] ?? null )
			|| $gateway_id !== ( $attempt['gateway_id'] ?? null )
			|| $gateway_id !== ( $record['gateway_id'] ?? null )
			|| ! is_string( $attempt['id'] ?? null )
			|| ( $attempt['generation'] ?? null ) !== ( $record['attempt_generation'] ?? null )
			|| ( $attempt['nonce'] ?? null ) !== ( $record['attempt_nonce'] ?? null )
			|| ! is_int( $attempt['generation'] ?? null )
			|| $attempt['generation'] <= 0
			|| ! is_string( $attempt['nonce'] ?? null )
			|| 1 !== preg_match( '/^[a-f0-9]{32}$/D', $attempt['nonce'] )
			|| ! is_string( $attempt['started_at'] ?? null )
			|| 1 !== preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $attempt['started_at'] )
			|| 1 !== preg_match( '/^[a-f0-9]{64}$/D', $operation_key )
			|| ! hash_equals( $operation_key, (string) ( $record['operation_key'] ?? '' ) )
			|| 1 !== preg_match( '/^[a-f0-9]{32}$/D', $dispatch_token )
			|| ! hash_equals( $dispatch_token, (string) ( $record['token'] ?? '' ) )
			|| ! is_int( $record['started_at'] ?? null )
			|| $record['started_at'] <= 0
			|| ! is_int( $record['expires_at'] ?? null )
			|| $record['expires_at'] < $record['started_at']
			|| ! in_array( $record['state'] ?? null, [ YSPaymentDispatch::STATE_RESERVED, YSPaymentDispatch::STATE_SUBMITTED, YSPaymentDispatch::STATE_INDETERMINATE, YSPaymentDispatch::STATE_TERMINAL ], true )
			|| ! in_array( $state, $states, true ) ) {
			return false;
		}
		if ( YSPaymentDispatch::STATE_RESERVED !== $state
			&& ( ! is_int( $record['submitted_at'] ?? null ) || $record['submitted_at'] <= 0 ) ) {
			return false;
		}
		if ( YSPaymentDispatch::STATE_TERMINAL === $state
			&& ( ! is_int( $record['ended_at'] ?? null )
				|| $record['ended_at'] <= 0
				|| ! in_array( $record['result'] ?? null, [ 'success', 'failed' ], true ) ) ) {
			return false;
		}
		return $order_id <= 0 || hash_equals( YSPaymentDispatch::operation_key( $order_id, $attempt ), $operation_key );
	}

	private static function core_available(): bool {
		return class_exists( YSPaymentAttempt::class )
			&& class_exists( YSPaymentDispatch::class )
			&& method_exists( YSPaymentDispatch::class, 'current_operation_key' )
			&& method_exists( YSPaymentDispatch::class, 'current_token' )
			&& class_exists( YSPaymentDetailStore::class );
	}

	private static function canonical_gateway( string $gateway_id ): bool {
		return 1 === preg_match( '/^ys_ec_ecpay_[a-z0-9_]{1,80}$/D', $gateway_id );
	}

	private static function canonical_merchant_trade_no( string $value ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9]{1,20}$/D', $value );
	}

	private static function root_aliases_match( array $detail, string $value, bool $require_both = false ): bool {
		$found = 0;
		foreach ( [ 'mer_trade_no', 'ecpay_merchant_trade_no' ] as $key ) {
			if ( ! array_key_exists( $key, $detail ) ) {
				continue;
			}
			if ( ! is_string( $detail[ $key ] ) || ! hash_equals( $detail[ $key ], $value ) ) {
				return false;
			}
			++$found;
		}
		return $require_both ? 2 === $found : $found > 0;
	}

	private static function optional_exact( array $detail, string $key, string $value ): bool {
		return ! array_key_exists( $key, $detail )
			|| ( is_string( $detail[ $key ] ) && hash_equals( $detail[ $key ], $value ) );
	}

	private static function required_exact( array $detail, string $key, string $value ): bool {
		return array_key_exists( $key, $detail )
			&& is_string( $detail[ $key ] )
			&& hash_equals( $detail[ $key ], $value );
	}

	private static function callback_action_allows_record( array $detail, string $action ): bool {
		$state = YSPaymentDispatch::state( $detail );
		if ( in_array( $state, [ YSPaymentDispatch::STATE_SUBMITTED, YSPaymentDispatch::STATE_INDETERMINATE ], true ) ) {
			return true;
		}
		if ( YSPaymentDispatch::STATE_TERMINAL !== $state ) {
			return false;
		}
		$result = (string) ( YSPaymentDispatch::current( $detail )['result'] ?? '' );
		return ( self::ACTION_SUCCESS === $action && 'success' === $result )
			|| ( self::ACTION_FAILURE === $action && 'failed' === $result );
	}

	/** @return list<array<string,mixed>> */
	private static function history_entries( array $detail ): array {
		$history = $detail[ YSPaymentAttempt::HISTORY_KEY ] ?? null;
		return is_array( $history ) && array_is_list( $history )
			? array_slice( $history, -10 )
			: [];
	}

	private static function legacy_order_amount( object $order ): int {
		return EcpayAmount::from_core( $order->total ?? null ) ?? 0;
	}

	private static function fresh_gateway_row_matches( ?object $row, string $gateway_id ): bool {
		return is_object( $row )
			&& property_exists( $row, 'gateway_id' )
			&& property_exists( $row, 'payment_method' )
			&& is_string( $row->gateway_id )
			&& is_string( $row->payment_method )
			&& hash_equals( $row->gateway_id, $gateway_id )
			&& hash_equals( $row->payment_method, $gateway_id );
	}

	/** The signed ECPay amount is always a positive whole TWD amount. */
	private static function fresh_order_amount_matches( ?object $row, int $charged_amount ): bool {
		return is_object( $row )
			&& property_exists( $row, 'currency' )
			&& is_string( $row->currency )
			&& hash_equals( 'TWD', $row->currency )
			&& self::legacy_order_amount( $row ) === $charged_amount;
	}

	private static function fresh_legacy_gateway_row_matches( ?object $row, string $gateway_id ): bool {
		return is_object( $row )
			&& property_exists( $row, 'gateway_id' )
			&& property_exists( $row, 'payment_method' )
			&& null === $row->gateway_id
			&& is_string( $row->payment_method )
			&& hash_equals( $row->payment_method, $gateway_id );
	}

	/**
	 * Initial checkout persists payment_method before the provider owns the
	 * scalar gateway_id.  Only that exact method plus an empty/NULL gateway may
	 * be promoted by bind_payment_identity(); every later callback stays on the
	 * stricter fresh_gateway_row_matches() path.
	 */
	private static function fresh_gateway_row_can_bind( ?object $row, string $gateway_id ): bool {
		if ( ! is_object( $row )
			|| ! property_exists( $row, 'gateway_id' )
			|| ! property_exists( $row, 'payment_method' )
			|| ! is_string( $row->payment_method )
			|| ! hash_equals( $row->payment_method, $gateway_id ) ) {
			return false;
		}

		return null === $row->gateway_id
			|| ( is_string( $row->gateway_id )
				&& ( '' === $row->gateway_id || hash_equals( $row->gateway_id, $gateway_id ) ) );
	}

	private static function compatible_root_value( array $detail, string $key, string $value ): bool {
		return ! array_key_exists( $key, $detail )
			|| ( is_string( $detail[ $key ] ) && hash_equals( $detail[ $key ], $value ) );
	}

	private static function required_positive_amount( array $detail, string $key, int $value ): bool {
		return array_key_exists( $key, $detail ) && self::amount_equals( $detail[ $key ], $value );
	}

	private static function required_positive_amount_value( mixed $value ): bool {
		return null !== EcpayAmount::from_wire( $value );
	}

	private static function compatible_positive_amount( array $detail, string $key, int $value ): bool {
		return ! array_key_exists( $key, $detail ) || self::amount_equals( $detail[ $key ], $value );
	}

	private static function amount_equals( mixed $stored, int $expected ): bool {
		return EcpayAmount::from_wire( $stored ) === $expected;
	}
}
