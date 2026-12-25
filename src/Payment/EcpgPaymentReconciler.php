<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Payment;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;
use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcileResult;
use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface;
use YangSheep\YSCartEcpay\Ecpg\EcpgClient;
use YangSheep\YSCartEcpay\Ecpg\EcpgOrderContext;
use YangSheep\YSCartEcpay\Support\EcpayAmount;
use YangSheep\YSCartEcpay\Support\Settings;

/** Reconcile ECPG orders through the AES-JSON QueryTrade protocol. */
final class EcpgPaymentReconciler implements YSPaymentReconcilerInterface {
	/** This instance's latest query only; never reuse a prior unpaid observation. */
	private array $observation = [];

	public function get_observation(): array { return $this->observation; }

	/**
	 * 只看訂單目前的付款方式：改用別家付款以後，付款明細裡可能還留著先前綠界付款的編號。
	 * 兩個付款方式欄位都空的舊訂單才看付款明細。
	 */
	public function supports( object $order ): bool {
		$gateway_id = trim( (string) ( $order->gateway_id ?? '' ) ) ?: trim( (string) ( $order->payment_method ?? '' ) );
		return EcpgOrderContext::GATEWAY_ID === ( '' !== $gateway_id ? $gateway_id : (string) ( $this->payment_detail( $order )['payment_method'] ?? '' ) );
	}

	public function reconcile( object $order ): YSPaymentReconcileResult {
		$this->observation = $this->query_observation( $this->payment_detail( $order ), [], [] );
		return $this->reconcile_existing( $order );
	}

	/** Existing actions, DTOs and raw response remain unchanged for older callers; Core's observation is added only to an unverified paid answer (unverified()) and to a verified unpaid one. */
	private function reconcile_existing( object $order ): YSPaymentReconcileResult {
		$detail = $this->payment_detail( $order );
		$merchant_trade_no = (string) ( $detail['ecpay_merchant_trade_no'] ?? $detail['mer_trade_no'] ?? '' );
		if ( '' === $merchant_trade_no || 1 !== preg_match( '/^[A-Za-z0-9]{1,20}$/D', $merchant_trade_no ) ) {
			return YSPaymentReconcileResult::unsupported( '這張訂單沒有可用的綠界訂單編號，沒有送出查詢。' );
		}

		$result = ( new EcpgClient() )->query_trade( $merchant_trade_no );
		$data = is_array( $result['data'] ?? null ) ? $result['data'] : [];
		$this->observation = $this->query_observation( $detail, $result, $data );
		if ( EcpgClient::OUTCOME_INDETERMINATE === ( $result['outcome'] ?? null ) ) {
			return YSPaymentReconcileResult::hold( (string) ( $result['message'] ?? '沒有得到綠界的查詢結果。' ), null, $data );
		}
		if ( EcpgClient::OUTCOME_SUCCESS !== ( $result['outcome'] ?? null ) ) {
			return YSPaymentReconcileResult::error( (string) ( $result['message'] ?? '沒有得到綠界的查詢結果。' ), null, $data );
		}

		$credentials = Settings::payment_credentials();
		$merchant_id = (string) ( $data['MerchantID'] ?? '' );
		$order_info = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$reported_trade_no = (string) ( $order_info['MerchantTradeNo'] ?? '' );
		$expected_merchant = (string) ( $detail['ecpay_merchant_id'] ?? $credentials['merchant_id'] ?? '' );
		if ( '' === $expected_merchant
			|| ! hash_equals( $expected_merchant, $merchant_id )
			|| ! hash_equals( $merchant_trade_no, $reported_trade_no ) ) {
			return $this->unverified( '綠界回覆的商店代號或訂單編號和這張訂單不符，這次查詢結果沒有採用。', $data, $merchant_trade_no );
		}

		$expected_amount = EcpayAmount::from_wire( $detail['ecpay_charged_amount'] ?? null );
		$reported_amount = EcpayAmount::from_wire( $order_info['TradeAmt'] ?? null );
		if ( null === $expected_amount || null === $reported_amount || $expected_amount !== $reported_amount ) {
			return $this->unverified( '綠界回覆的金額和這張訂單的付款金額對不上，這次查詢結果沒有採用。', $data, $merchant_trade_no );
		}

		$payment_detail = $this->detail_from_query( $data, $merchant_trade_no, $reported_amount );
		$trade_status = EcpgClient::trade_status( $data );
		if ( '1' === $trade_status ) {
			if ( '' === (string) ( $order_info['TradeNo'] ?? '' ) ) {
				return $this->unverified( '綠界回覆這筆交易已付款，但沒有附交易編號，這次查詢結果沒有採用。', $data, $merchant_trade_no );
			}
			return YSPaymentReconcileResult::paid( $payment_detail, '綠界回覆這筆交易已付款。', $data );
		}
		if ( '0' === $trade_status ) {
			$unpaid = YSPaymentReconcileResult::hold( '綠界回覆有這筆交易，但還沒有付款。', $payment_detail, $data );
			// YS CART 3.0.6：商店、編號、金額都對得上的「還沒付款」是明確的答案，不是沒有查到結果。
			return method_exists( $unpaid, 'with_observation' ) ? $unpaid->with_observation( [ 'queried' => true, 'return_state' => 'unpaid' ] ) : $unpaid;
		}
		$status_note = null === $trade_status || '' === $trade_status
			? '綠界的回覆裡沒有付款狀態。'
			: sprintf( '綠界回覆的付款狀態是「%s」，本站沒有對應的處理方式。', $trade_status );
		return YSPaymentReconcileResult::hold( $status_note, $payment_detail, $data );
	}

	/**
	 * 查單結果核對不過，不採用。綠界回覆已付款時，另把付款事實交給核心（YS CART 3.0.6）：錢可能已經收到，核心讓顧客看到
	 * 「店家正在確認」、不開放重新付款，並通知店家。核心沒有 with_observation() 時照舊只回錯誤。
	 *
	 * @param array<string,mixed> $data 綠界回覆解密後的 Data
	 */
	private function unverified( string $message, array $data, string $merchant_trade_no ): YSPaymentReconcileResult {
		$result = YSPaymentReconcileResult::error( $message, null, $data );
		if ( '1' !== $this->observation['trade_status'] || ! method_exists( $result, 'with_observation' ) ) {
			return $result;
		}
		$info = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$text = static fn ( mixed $value ): string => is_string( $value ) || is_int( $value ) ? (string) $value : '';
		return $result->with_observation( [
			'queried'         => true,
			'return_state'    => 'paid',
			'blocked_payment' => [
				'provider_name'   => '綠界',
				'trade_no'        => $text( $info['TradeNo'] ?? null ),
				'mer_trade_no'    => $merchant_trade_no,
				'paid_amount_raw' => $text( $info['TradeAmt'] ?? null ),
				'currency'        => 'TWD',
			],
		] );
	}

	/** @return array<string,mixed> */
	private function payment_detail( object $order ): array {
		if ( is_array( $order->payment_detail ?? null ) ) {
			return $order->payment_detail;
		}
		$decoded = json_decode( (string) ( $order->payment_detail ?? '{}' ), true );
		return is_array( $decoded ) ? $decoded : [];
	}

	/** Strict additional facts for the new admin caller; hold alone is not unpaid. */
	private function query_observation( array $detail, array $result, array $data ): array {
		$context = is_array( $result['credential_context'] ?? null ) ? $result['credential_context'] : [];
		$context = array_intersect_key( $context, [ 'merchant_id' => true, 'environment' => true ] );
		$info = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$merchant = is_string( $data['MerchantID'] ?? null ) ? $data['MerchantID'] : '';
		$trade = is_string( $info['MerchantTradeNo'] ?? null ) ? $info['MerchantTradeNo'] : '';
		$status = is_string( $info['TradeStatus'] ?? null ) || is_int( $info['TradeStatus'] ?? null ) ? (string) $info['TradeStatus'] : '';
		$amount = EcpayAmount::from_wire( $info['TradeAmt'] ?? null );
		$expected_amount = EcpayAmount::from_wire( $detail['ecpay_charged_amount'] ?? null );
		$queried = true === ( $result['sent'] ?? false );
		$success = $queried && EcpgClient::OUTCOME_SUCCESS === ( $result['outcome'] ?? null );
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
		if ( $identity && $amount_verified && '1' === $status && is_string( $info['TradeNo'] ?? null ) && '' !== $info['TradeNo'] ) { $kind = 'answer'; }
		return [ 'queried' => $queried, 'kind' => $kind, 'provider' => 'ecpay',
			'credential_context' => $context, 'merchant_id' => $merchant, 'merchant_trade_no' => $trade,
			'charged_amount' => $amount, 'trade_status' => $status,
			'identity_verified' => $identity, 'amount_verified' => $amount_verified ];
	}

	private function detail_from_query( array $data, string $merchant_trade_no, int $amount ): YSPaymentDetailDTO {
		$order_info = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$card_info = is_array( $data['CardInfo'] ?? null ) ? $data['CardInfo'] : [];
		$trade_no = (string) ( $order_info['TradeNo'] ?? '' );
		return YSPaymentDetailDTO::from_legacy_array( [
			'payment_type'     => 'credit_card',
			'trade_status'     => (string) ( $order_info['TradeStatus'] ?? '' ),
			'paid_amount'      => (float) $amount,
			'trade_no'         => $trade_no,
			'gateway_trade_no' => $trade_no,
			'mer_trade_no'     => $merchant_trade_no,
			'response_code'    => (string) ( $data['RtnCode'] ?? '' ),
			'response_message' => (string) ( $data['RtnMsg'] ?? '' ),
			'card_4no'         => (string) ( $card_info['Card4No'] ?? '' ),
			'card_6no'         => (string) ( $card_info['Card6No'] ?? '' ),
			'auth_code'        => (string) ( $card_info['AuthCode'] ?? '' ),
		], EcpgOrderContext::GATEWAY_ID );
	}
}
