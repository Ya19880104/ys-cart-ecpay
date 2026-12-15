<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Durable delivery identity and projection ordering; no expiry or lease.
 *
 * 收據只記「這則通知是誰、處理到哪」，不記任何物流單／訂單／shipping 的舊值：
 * 該不該寫由帳本（投影 head）與 Core 的判定決定，寫入時的前像一律在訂單鎖內現讀。
 * 收件時凍結的前像會被任何無關寫入（例如商家印單改 updated_at）弄成永遠對不上。
 *
 * 每個方法的 decision 都帶 transitioned：只有把收據從非終態改成終態的那一次呼叫是 true。
 * 同一事件只會有一個這樣的請求，發布 Core 事件就交給它。
 */
final class LogisticsNotifyReceipt {

	private const KEY = 'ecpay_notify';
	private const TERMINAL = [ 'complete', 'superseded', 'ignored_unmapped', 'ignored_state' ];

	/**
	 * Allocate a delivery revision before Core can change the shipping state.
	 *
	 * 收件不做排序判定：非終態的收據一律交回呼叫端進 Core。只有已由先前進過 Core 的請求定案
	 * （complete／superseded／ignored_state），或已落盤的未對應代碼處置（ignored_unmapped）才是終態。
	 */
	public static function admit( int $order_id, int $label_id, string $event_id, string $fingerprint, array $intent, bool $mapped ): array {
		return self::write( $order_id, static function ( array $detail, int $attempt, mixed &$decision ) use ( $label_id, $event_id, $fingerprint, $intent, $mapped ): ?array {
			$ledger = self::ledger( $detail );
			if ( null === $ledger ) {
				return null;
			}
			$created = ! array_key_exists( $event_id, $ledger['events'] );
			if ( $created ) {
				if ( PHP_INT_MAX === $ledger['next_revision'] ) {
					return null;
				}
				$ledger['events'][ $event_id ] = [
					'revision'    => ++$ledger['next_revision'],
					'label_id'    => $label_id,
					'fingerprint' => $fingerprint,
					'phase'       => $mapped ? 'pending' : 'ignored_unmapped',
					'projection_applied' => false,
					'intent'      => $intent,
				];
			}
			$receipt = $ledger['events'][ $event_id ];
			if ( ! self::valid_receipt( $receipt, $ledger ) || $receipt['label_id'] !== $label_id || $receipt['fingerprint'] !== $fingerprint ) {
				return null;
			}
			$decision = [ 'status' => $receipt['phase'], 'receipt' => $receipt, 'created' => $created ];
			$detail['shipping'][ self::KEY ] = $ledger;
			return $detail;
		} );
	}

	/**
	 * The ordering decision and the shipping JSON projection share one Core CAS.
	 *
	 * 呼叫前 Core 已接受這則通知（success=true），訂單此刻就在 $state。目前的投影 head 若回報同一個
	 * canonical 狀態且收件較晚，保留 head、本收據 superseded；head 回報的是別的狀態（已被 Core 推過）
	 * 或收件較早，就由本收據接手投影。本收據已是 head 時重新套用自己的投影（被外部改掉也補回）。
	 *
	 * @param callable $state_of fn( string $raw_status ): ?string，與 Core 相同的貨態對照。
	 */
	public static function project( int $order_id, string $event_id, int $revision, array $projection, string $state, callable $state_of ): array {
		return self::write( $order_id, static function ( array $detail, int $attempt, mixed &$decision ) use ( $event_id, $revision, $projection, $state, $state_of ): ?array {
			$ledger = self::ledger( $detail );
			$receipt = $ledger['events'][ $event_id ] ?? null;
			if ( null === $ledger || ! self::valid_receipt( $receipt, $ledger ) || $receipt['revision'] !== $revision ) {
				return null;
			}
			if ( in_array( $receipt['phase'], self::TERMINAL, true ) ) {
				$decision = [ 'status' => $receipt['phase'], 'receipt' => $receipt, 'transitioned' => false ];
				return $detail;
			}
			if ( $ledger['projection_revision'] === $revision || self::takes_projection( $ledger, $revision, $state, $state_of ) ) {
				$detail['shipping'] = array_merge( $detail['shipping'] ?? [], $projection );
				$ledger['projection_revision'] = $revision;
				$receipt['phase'] = 'projected';
				$receipt['projection_applied'] = true;
			} else {
				$receipt['phase'] = 'superseded';
			}
			$ledger['events'][ $event_id ] = $receipt;
			$detail['shipping'][ self::KEY ] = $ledger;
			$decision = [ 'status' => $receipt['phase'], 'receipt' => $receipt, 'transitioned' => 'superseded' === $receipt['phase'] ];
			return $detail;
		} );
	}

	/** Complete only after all scalar/label projections have been read back. */
	public static function finish( int $order_id, string $event_id, int $revision, string $phase, array $projection = [] ): array {
		return self::write( $order_id, static function ( array $detail, int $attempt, mixed &$decision ) use ( $event_id, $revision, $phase, $projection ): ?array {
			$ledger = self::ledger( $detail );
			$receipt = $ledger['events'][ $event_id ] ?? null;
			if ( null === $ledger || ! self::valid_receipt( $receipt, $ledger ) || $receipt['revision'] !== $revision || ! in_array( $phase, [ 'complete', 'ignored_state' ], true ) ) {
				return null;
			}
			$transitioned = false;
			if ( ! in_array( $receipt['phase'], self::TERMINAL, true ) ) {
				$displaced = $receipt['projection_applied'] ? $ledger['projection_revision'] !== $revision : $revision < $ledger['projection_revision'];
				if ( $displaced ) {
					$receipt['phase'] = 'superseded';
				} else {
					if ( 'complete' === $phase && ( 'projected' !== $receipt['phase'] || $ledger['projection_revision'] !== $revision || ! self::holds( $detail['shipping'], $projection ) ) ) {
						return null;
					}
					$receipt['phase'] = $phase;
				}
				$transitioned = true;
			}
			$ledger['events'][ $event_id ] = $receipt;
			$detail['shipping'][ self::KEY ] = $ledger;
			$decision = [ 'status' => $receipt['phase'], 'receipt' => $receipt, 'transitioned' => $transitioned ];
			return $detail;
		} );
	}

	/**
	 * 本收據（Core 已接受、訂單此刻在 $state）能否取代目前的投影 head。
	 * 同一 canonical 狀態以收件順序為準；head 的狀態已不是訂單現在的狀態時，head 過時。
	 */
	private static function takes_projection( array $ledger, int $revision, string $state, callable $state_of ): bool {
		if ( 0 === $ledger['projection_revision'] ) {
			return true;
		}
		foreach ( $ledger['events'] as $head ) {
			if ( $head['revision'] === $ledger['projection_revision'] ) {
				return $revision > $head['revision'] || $state !== $state_of( $head['intent']['raw_status'] );
			}
		}
		return false;
	}

	public static function is_terminal( string $phase ): bool {
		return in_array( $phase, self::TERMINAL, true );
	}

	private static function write( int $order_id, callable $mutator ): array {
		$result = OrderPaymentDetail::mutate( $order_id, $mutator );
		$decision = $result->get_decision();
		return $result->is_persisted() && is_array( $decision ) ? $decision : [ 'status' => 'error' ];
	}

	private static function ledger( array $detail ): ?array {
		if ( array_key_exists( 'shipping', $detail ) && ! is_array( $detail['shipping'] ) ) {
			return null;
		}
		$shipping = $detail['shipping'] ?? [];
		if ( ! array_key_exists( self::KEY, $shipping ) ) {
			return [ 'schema' => 1, 'next_revision' => 0, 'projection_revision' => 0, 'events' => [] ];
		}
		$ledger = $shipping[ self::KEY ];
		if ( ! is_array( $ledger ) || 1 !== ( $ledger['schema'] ?? null )
			|| ! is_int( $ledger['next_revision'] ?? null ) || $ledger['next_revision'] < 0
			|| ! is_int( $ledger['projection_revision'] ?? null ) || $ledger['projection_revision'] < 0
			|| $ledger['projection_revision'] > $ledger['next_revision'] || ! is_array( $ledger['events'] ?? null ) ) {
			return null;
		}
		$seen = [];
		$head_found = 0 === $ledger['projection_revision'];
		$max_revision = 0;
		foreach ( $ledger['events'] as $event_id => $receipt ) {
			if ( ! is_string( $event_id ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $event_id )
				|| ! self::valid_receipt( $receipt, $ledger ) || isset( $seen[ $receipt['revision'] ] ) ) {
				return null;
			}
			$seen[ $receipt['revision'] ] = true;
			$max_revision = max( $max_revision, $receipt['revision'] );
			// head 不一定是最大的已投影 revision：Core 已推進到較晚狀態的較早通知可以接手投影。
			if ( $receipt['revision'] === $ledger['projection_revision'] ) {
				if ( ! $receipt['projection_applied'] || ! in_array( $receipt['phase'], [ 'projected', 'complete', 'ignored_state' ], true ) ) {
					return null;
				}
				$head_found = true;
			}
		}
		return $head_found && $max_revision === $ledger['next_revision'] ? $ledger : null;
	}

	private static function valid_receipt( mixed $receipt, array $ledger ): bool {
		if ( ! is_array( $receipt ) || ! is_int( $receipt['revision'] ?? null ) || $receipt['revision'] <= 0
			|| $receipt['revision'] > $ledger['next_revision']
			|| ! is_int( $receipt['label_id'] ?? null ) || $receipt['label_id'] <= 0
			|| ! is_string( $receipt['fingerprint'] ?? null ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $receipt['fingerprint'] )
			|| ! in_array( $receipt['phase'] ?? null, array_merge( [ 'pending', 'projected' ], self::TERMINAL ), true )
			|| ! is_bool( $receipt['projection_applied'] ?? null )
			|| ! is_array( $receipt['intent'] ?? null ) ) {
			return false;
		}
		if ( ( in_array( $receipt['phase'], [ 'projected', 'complete' ], true ) && ! $receipt['projection_applied'] )
			|| ( in_array( $receipt['phase'], [ 'pending', 'ignored_unmapped' ], true ) && $receipt['projection_applied'] ) ) {
			return false;
		}
		$intent = $receipt['intent'];
		foreach ( [ 'raw_status', 'status_message', 'tracking_number', 'cvs_payment_no', 'validation_no', 'received_at' ] as $key ) {
			if ( ! is_string( $intent[ $key ] ?? null ) ) {
				return false;
			}
		}
		if ( '' === $intent['raw_status'] || 1 !== preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $intent['received_at'] ) ) {
			return false;
		}
		$identity = [];
		foreach ( [ 'raw_status', 'status_message', 'tracking_number', 'cvs_payment_no', 'validation_no' ] as $key ) {
			$identity[ $key ] = $intent[ $key ];
		}
		$identity['label_id'] = $receipt['label_id'];
		$encoded = json_encode( $identity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return is_string( $encoded ) && hash_equals( $receipt['fingerprint'], hash( 'sha256', $encoded ) );
	}

	private static function holds( array $shipping, array $projection ): bool {
		foreach ( $projection as $key => $value ) {
			if ( ! array_key_exists( $key, $shipping ) || ! self::same( $shipping[ $key ], $value ) ) {
				return false;
			}
		}
		return true;
	}

	private static function same( mixed $actual, mixed $expected ): bool {
		if ( null === $actual || null === $expected ) {
			return $actual === $expected;
		}
		return is_scalar( $actual ) && is_scalar( $expected ) && (string) $actual === (string) $expected;
	}
}
