<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Payment;

defined( 'ABSPATH' ) || exit;

use YangSheep\YSCartEcpay\Support\EcpayAmount;
use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;
use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcileResult;
use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface;

final class EcpayPaymentReconciler implements YSPaymentReconcilerInterface {
	private const ECPG_GATEWAY_ID = 'ys_ec_ecpay_ecpg_credit';
	private array $observation = [];

	/** Latest query facts; unsupported/error never retains an older unpaid answer. */
	public function get_observation(): array { return $this->observation; }

	/**
	 * 只看訂單目前的付款方式：改用別家付款以後，付款明細裡可能還留著先前綠界付款的編號。
	 * 兩個付款方式欄位都空的舊訂單才看付款明細。
	 */
	public function supports( object $order ): bool {
		$detail     = $this->payment_detail( $order );
		$gateway_id = trim( (string) ( $order->gateway_id ?? '' ) ) ?: trim( (string) ( $order->payment_method ?? '' ) );
		if ( self::ECPG_GATEWAY_ID === $gateway_id
			|| ( '' === $gateway_id && self::ECPG_GATEWAY_ID === (string) ( $detail['payment_method'] ?? '' ) ) ) {
			return false;
		}

		return '' !== $gateway_id
			? str_starts_with( $gateway_id, 'ys_ec_ecpay_' )
			: 'ecpay' === (string) ( $detail['payment_provider'] ?? '' ) || '' !== (string) ( $detail['ecpay_merchant_trade_no'] ?? '' );
	}

	public function reconcile( object $order ): YSPaymentReconcileResult {
		$this->observation = $this->query_observation( $this->payment_detail( $order ), [], [] );
		return $this->reconcile_existing( $order );
	}

	/** Preserve the Core result/action/DTO contract; admin facts stay on this instance. */
	private function reconcile_existing( object $order ): YSPaymentReconcileResult {
		$detail = $this->payment_detail( $order );
		$merchant_trade_no = (string) ( $detail['ecpay_merchant_trade_no'] ?? $detail['mer_trade_no'] ?? '' );
		if ( '' === $merchant_trade_no ) {
			return YSPaymentReconcileResult::unsupported( '這張訂單沒有綠界訂單編號，沒有送出查詢。' );
		}

		$result = ( new EcpayPaymentClient() )->query_trade( $merchant_trade_no );
		$data   = is_array( $result['data'] ?? null ) ? $result['data'] : [];
		$this->observation = $this->query_observation( $detail, $result, $data );
		if ( empty( $result['success'] ) ) {
			return YSPaymentReconcileResult::error( (string) ( $result['message'] ?? '沒有得到綠界的查詢結果。' ), null, $data );
		}

		$gateway_id = trim( (string) ( $order->gateway_id ?? '' ) );
		if ( '' === $gateway_id ) {
			// Migrated Core rows can still carry the canonical method only in
			// payment_method.  Use the same bounded fallback as supports() so a
			// QueryTrade response without PaymentType keeps ATM/CVS references.
			$gateway_id = trim( (string) ( $order->payment_method ?? '' ) );
		}
		$payment_detail = $this->detail_from_query( $data, $gateway_id );
		$trade_status   = (string) ( $data['TradeStatus'] ?? '' );

		if ( '1' === $trade_status ) {
			return YSPaymentReconcileResult::paid( $payment_detail, '綠界回覆這筆交易已付款。', $data );
		}

		if ( '10200095' === $trade_status ) {
			return YSPaymentReconcileResult::failed( $payment_detail, 'failed', '綠界回覆這筆交易沒有成立，顧客沒有完成付款（TradeStatus 10200095）。', $data );
		}

		if ( '0' === $trade_status && $this->is_offline_payment( $order, $data ) ) {
			return YSPaymentReconcileResult::offline_pending( $payment_detail, '綠界回覆這筆 ATM、超商代碼或條碼繳費還沒有付款。', $data );
		}

		if ( '0' === $trade_status ) {
			return YSPaymentReconcileResult::hold( '綠界回覆有這筆交易，但還沒有付款。', $payment_detail, $data );
		}

		return YSPaymentReconcileResult::hold( sprintf( '綠界回覆的付款狀態是「%s」，本站沒有對應的處理方式。', $trade_status ), $payment_detail, $data );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function payment_detail( object $order ): array {
		$detail = json_decode( (string) ( $order->payment_detail ?? '{}' ), true );
		return is_array( $detail ) ? $detail : [];
	}

	/** Original order pins, not today's configuration, authorize the new admin flow. */
	private function query_observation( array $detail, array $result, array $data ): array {
		$context = is_array( $result['credential_context'] ?? null ) ? $result['credential_context'] : [];
		$context = array_intersect_key( $context, [ 'merchant_id' => true, 'environment' => true ] );
		$merchant = is_string( $data['MerchantID'] ?? null ) ? $data['MerchantID'] : '';
		$trade = is_string( $data['MerchantTradeNo'] ?? null ) ? $data['MerchantTradeNo'] : '';
		$status = is_string( $data['TradeStatus'] ?? null ) || is_int( $data['TradeStatus'] ?? null ) ? (string) $data['TradeStatus'] : '';
		$amount = $this->canonical_observed_amount( $data['TradeAmt'] ?? null );
		$expected_amount = $this->canonical_observed_amount( $detail['ecpay_charged_amount'] ?? null );
		$queried = true === ( $result['queried'] ?? false );
		$success = $queried && true === ( $result['success'] ?? false ) && true === ( $result['mac_verified'] ?? false );
		$identity = $success
			&& is_string( $detail['ecpay_merchant_id'] ?? null ) && '' !== $detail['ecpay_merchant_id']
			&& is_string( $context['merchant_id'] ?? null ) && hash_equals( $detail['ecpay_merchant_id'], $context['merchant_id'] )
			&& hash_equals( $detail['ecpay_merchant_id'], $merchant )
			&& in_array( $detail['ecpay_environment'] ?? null, [ 'stage', 'live' ], true )
			&& ( $detail['ecpay_environment'] ?? null ) === ( $context['environment'] ?? null )
			&& is_string( $detail['ecpay_merchant_trade_no'] ?? null ) && '' !== $detail['ecpay_merchant_trade_no']
			&& hash_equals( $detail['ecpay_merchant_trade_no'], $trade )
			&& ( ! array_key_exists( 'mer_trade_no', $detail ) || ( is_string( $detail['mer_trade_no'] ) && hash_equals( $trade, $detail['mer_trade_no'] ) ) );
		$amount_verified = $identity && null !== $expected_amount && $expected_amount === $amount;
		$kind = 'unknown';
		if ( $identity && $amount_verified && '0' === $status ) { $kind = 'unpaid'; }
		if ( $identity && $amount_verified && '1' === $status && is_string( $data['TradeNo'] ?? null ) && '' !== $data['TradeNo'] ) { $kind = 'answer'; }
		return [ 'queried' => $queried, 'kind' => $kind, 'provider' => 'ecpay',
			'credential_context' => $context, 'merchant_id' => $merchant, 'merchant_trade_no' => $trade,
			'charged_amount' => $amount, 'trade_status' => $status,
			'identity_verified' => $identity, 'amount_verified' => $amount_verified ];
	}

	private function canonical_observed_amount( mixed $value ): ?int {
		if ( is_int( $value ) ) { return $value > 0 ? $value : null; }
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[1-9][0-9]*$/D', $value ) ) { return null; }
		$max = (string) PHP_INT_MAX;
		if ( strlen( $value ) > strlen( $max ) || ( strlen( $value ) === strlen( $max ) && strcmp( $value, $max ) > 0 ) ) { return null; }
		return (int) $value;
	}

	/**
	 * @param array<string,string> $params
	 */
	private function detail_from_query( array $params, string $gateway_id ): YSPaymentDetailDTO {
		$detail = [
			'payment_type'     => self::core_payment_type( (string) ( $params['PaymentType'] ?? '' ) ),
			'trade_status'     => (string) ( $params['TradeStatus'] ?? '' ),
			// 補單路徑也帶回金額（綠界 QueryTradeInfo 回應含 TradeAmt），讓核心金額守衛能
			// 嚴格核對，與 notify controller 層及 JKOPay／NewebPay 對帳路徑一致（縱深防禦）。
			'paid_amount'      => (float) ( EcpayAmount::from_wire( $params['TradeAmt'] ?? null ) ?? 0 ),
			'trade_no'         => (string) ( $params['TradeNo'] ?? '' ),
			'gateway_trade_no' => (string) ( $params['TradeNo'] ?? '' ),
			'mer_trade_no'     => (string) ( $params['MerchantTradeNo'] ?? '' ),
			'response_code'    => (string) ( $params['TradeStatus'] ?? '' ),
			'response_message' => (string) ( $params['RtnMsg'] ?? $params['TradeStatus'] ?? '' ),
			'bank_type'        => (string) ( $params['BankCode'] ?? '' ),
			'expire_date'      => (string) ( $params['ExpireDate'] ?? '' ),
			'card_4no'         => (string) ( $params['card4no'] ?? $params['Card4No'] ?? '' ),
			'card_6no'         => (string) ( $params['card6no'] ?? $params['Card6No'] ?? '' ),
			'auth_code'        => (string) ( $params['auth_code'] ?? $params['AuthCode'] ?? '' ),
		];
		$pay_no = $this->offline_pay_no( $params, $gateway_id );
		if ( '' !== $pay_no ) {
			// BankCode is not a payment reference.  Keep pay_no absent when the
			// query omits the account/code so Core's merge retains the known value.
			$detail['pay_no'] = $pay_no;
		}

		return YSPaymentDetailDTO::from_legacy_array( $detail, $gateway_id );
	}

	/**
	 * 交給核心的 payment_type：ATM 與超商代碼換成核心的付款方式代碼（YSPaymentType 的 atm、cvs_code），核心訂單備註
	 * 「取號成功／付款成功 — 方式」才查得到名稱；其他方式照綠界原值（與 EcpayPaymentController 的通知路徑同一個規則）。
	 */
	private static function core_payment_type( string $payment_type ): string {
		$normalized = strtoupper( trim( $payment_type ) );
		if ( 1 === preg_match( '/^ATM(?:_|$)/D', $normalized ) ) {
			return 'atm';
		}
		if ( 1 === preg_match( '/^CVS(?:_|$)/D', $normalized ) ) {
			return 'cvs_code';
		}
		return $payment_type;
	}

	/** @param array<string,string> $params */
	private function offline_pay_no( array $params, string $gateway_id = '' ): string {
		$payment_type = strtoupper( trim( (string) ( $params['PaymentType'] ?? '' ) ) );
		$is_atm       = 'ys_ec_ecpay_atm' === strtolower( trim( $gateway_id ) )
			|| 1 === preg_match( '/^ATM(?:_|$)/D', $payment_type );
		$is_cvs       = 'ys_ec_ecpay_cvs' === strtolower( trim( $gateway_id ) )
			|| 1 === preg_match( '/^CVS(?:_|$)/D', $payment_type );

		if ( $is_atm ) {
			return trim( (string) ( $params['vAccount'] ?? '' ) );
		}
		if ( $is_cvs ) {
			return trim( (string) ( $params['PaymentNo'] ?? '' ) );
		}

		return trim( (string) ( $params['PaymentNo'] ?? '' ) );
	}

	/**
	 * @param array<string,string> $data
	 */
	private function is_offline_payment( object $order, array $data ): bool {
		$gateway_id = (string) ( $order->gateway_id ?? $order->payment_method ?? '' );
		$payment_type = strtoupper( (string) ( $data['PaymentType'] ?? '' ) );

		return str_contains( $gateway_id, 'atm' )
			|| str_contains( $gateway_id, 'cvs' )
			|| str_contains( $gateway_id, 'barcode' )
			|| str_contains( $payment_type, 'ATM' )
			|| str_contains( $payment_type, 'CVS' )
			|| str_contains( $payment_type, 'BARCODE' );
	}
}
