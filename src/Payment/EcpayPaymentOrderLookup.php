<?php
declare( strict_types=1 );

namespace YangSheep\YSCartEcpay\Payment;

use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
use YangSheep\Ecommerce\Utils\YSLogger;

defined( 'ABSPATH' ) || exit;

final class EcpayPaymentOrderLookup {
	private const LEGACY_OLDER_ORDER_ID_SPAN = 20_000;

	public static function find( string $merchant_trade_no, bool $include_history = true ): ?object {
		if ( 1 !== preg_match( '/^[A-Za-z0-9]{1,20}$/D', $merchant_trade_no ) ) {
			return null;
		}

		$indexed = YSPaymentMerchantTradeNo::find_issued_order( 'ecpay', $merchant_trade_no );
		if ( 'found' === $indexed['state'] ) {
			$order = $indexed['order'];
			return $order && self::order_matches( $order, $merchant_trade_no, $include_history, true ) ? $order : null;
		}
		if ( 'missing' !== $indexed['state'] ) {
			self::log_lookup_error( $merchant_trade_no, $indexed['error'] ?? 'reference_index_error' );
			return null;
		}

		if ( 1 === preg_match( '/^YS(\d+)T[A-Za-z0-9]+$/D', $merchant_trade_no, $matches ) ) {
			$order = self::load( (int) $matches[1] );
			return $order && self::order_matches( $order, $merchant_trade_no, $include_history ) ? $order : null;
		}

		// 升級前的雜湊編號沒有內嵌訂單 ID，只在舊單查找時間內補查。
		if ( 1 !== preg_match( '/^YS[0-9A-F]{18}$/D', $merchant_trade_no ) ) {
			return null;
		}
		return self::find_recent_opaque_legacy( $merchant_trade_no, $include_history );
	}

	private static function find_recent_opaque_legacy( string $number, bool $include_history ): ?object {
		global $wpdb;
		$table = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'orders';
		$raw_last_id = $wpdb->get_var( "SELECT MAX(id) FROM {$table} FORCE INDEX (PRIMARY)" );
		$last_id = filter_var( $raw_last_id, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
		if ( '' !== (string) $wpdb->last_error || ( null !== $raw_last_id && false === $last_id ) ) {
			self::log_lookup_error( $number, 'legacy_lookup_error' );
			return null;
		}
		if ( null === $raw_last_id ) {
			return null;
		}

		$json = '(CASE WHEN JSON_VALID(payment_detail) THEN payment_detail ELSE NULL END)';
		$window_start = YSPaymentMerchantTradeNo::legacy_lookup_window_start();
		$first_id = max( 1, $last_id - self::LEGACY_OLDER_ORDER_ID_SPAN + 1 );
		$matches = "CAST(JSON_UNQUOTE(JSON_EXTRACT({$json}, '$.ecpay_merchant_trade_no')) AS BINARY) = CAST(%s AS BINARY)
			OR (LEFT(COALESCE(NULLIF(gateway_id, ''), payment_method), 12) = 'ys_ec_ecpay_'
				AND CAST(JSON_UNQUOTE(JSON_EXTRACT({$json}, '$.mer_trade_no')) AS BINARY) = CAST(%s AS BINARY))";
		$args = [ $number, $number ];
		if ( $include_history ) {
			$matches .= " OR JSON_SEARCH({$json}, 'one', %s, NULL,
					'$.ys_payment_attempt_history[*].fields.ecpay_merchant_trade_no',
					'$._ys_ecpay_late_settlements.entries.*.mer_trade_no') IS NOT NULL
				OR JSON_CONTAINS({$json}, %s, '$.ys_payment_attempt_history') = 1";
			$args[] = $number;
			$args[] = json_encode( [ 'fields' => [ 'payment_provider' => 'ecpay', 'mer_trade_no' => $number ] ] );
		}
		// 舊訂單最近有更新才有新付款嘗試可讀。限縮主鍵範圍後再檢查更新時間，取回後仍核對該筆嘗試的時間。
		// 建立日期讓兩段互斥，合併後同時檢查跨範圍的同號訂單。
		$sql = "(SELECT id FROM {$table} FORCE INDEX (idx_created)
				WHERE created_at >= %s AND ({$matches}) LIMIT 2)
			UNION ALL
			(SELECT id FROM {$table} FORCE INDEX (PRIMARY)
				WHERE id BETWEEN %d AND %d AND created_at < %s AND updated_at >= %s AND ({$matches}) LIMIT 2)
			LIMIT 2";
		$query_args = [ $window_start, ...$args, $first_id, $last_id, $window_start, $window_start, ...$args ];
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, ...$query_args ) );
		if ( ! is_array( $ids ) || '' !== (string) $wpdb->last_error ) {
			self::log_lookup_error( $number, 'legacy_lookup_error' );
			return null;
		}
		if ( count( $ids ) > 1 ) {
			self::log_lookup_error( $number, 'ambiguous_reference' );
			return null;
		}
		if ( [] === $ids ) {
			return null;
		}
		$order = self::load( (int) $ids[0] );
		return $order && self::order_matches( $order, $number, $include_history, false, $window_start ) ? $order : null;
	}

	private static function load( int $id ): ?object {
		if ( $id <= 0 ) {
			return null;
		}
		YSOrder::forget( $id );
		$order = YSOrder::find( $id );
		return $id === (int) ( $order->id ?? 0 ) ? $order : null;
	}

	private static function order_matches( object $order, string $number, bool $include_history, bool $indexed = false, ?string $legacy_window_start = null ): bool {
		$raw = $order->payment_detail ?? null;
		$detail = is_array( $raw ) ? $raw : json_decode( (string) ( $raw ?? '{}' ), true );
		if ( ! is_array( $detail ) ) {
			return false;
		}

		if ( ! $indexed && YSPaymentMerchantTradeNo::issued( $detail, 'ecpay', $number ) ) {
			self::log_lookup_error( $number, 'reference_not_indexed' );
			return false;
		}

		$gateway = (string) ( ( $order->gateway_id ?? '' ) ?: ( $order->payment_method ?? '' ) );
		if ( ! str_starts_with( $gateway, 'ys_ec_ecpay_' ) && ! isset( $detail['ecpay_merchant_trade_no'] ) ) {
			unset( $detail['mer_trade_no'] );
		}
		if ( null !== $legacy_window_start ) {
			$started_at = EcpayPaymentAttempt::legacy_attempt_started_at( $detail, (int) ( $order->id ?? 0 ), $number, $include_history );
			if ( ( $started_at ?? (string) ( $order->created_at ?? '' ) ) < $legacy_window_start ) {
				return false;
			}
		}
		if ( ! $include_history ) {
			return ( $detail['mer_trade_no'] ?? null ) === $number || ( $detail['ecpay_merchant_trade_no'] ?? null ) === $number;
		}

		return EcpayPaymentAttempt::identity_is_discoverable( $detail, $number, (int) ( $order->id ?? 0 ) );
	}

	private static function log_lookup_error( string $number, string $reason ): void {
		$message = 'ambiguous_reference' === $reason
			? '同一個綠界訂單編號對應到多張訂單，請到綠界金流後台核對。'
			: '無法讀取綠界訂單編號的付款對應，請到綠界金流後台核對。';
		YSLogger::error( 'ecpay', $message, [ 'merchant_trade_no' => $number, 'reason' => $reason ] );
	}
}
