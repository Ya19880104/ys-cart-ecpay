<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Api;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Security\YSInboundPermission;
use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority;
use YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingCatalog;
use YangSheep\YSCartEcpay\Support\CheckMacValue;
use YangSheep\YSCartEcpay\Support\CoreShippingContract;
use YangSheep\YSCartEcpay\Support\InboundVerification;
use YangSheep\YSCartEcpay\Support\LogisticsNotifyReceipt;
use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;
use YangSheep\YSCartEcpay\Support\Settings;

final class EcpayLogisticsController {
	private const NOTIFY_CONTEXT = 'ecpay_logistics_notify';
	private const NOTIFY_RATE    = [ 300, 60 ];

	/** 核心支援「放掉舊單直接重建」時為 true；較舊的核心沿用原本的查找與判定。 */
	private ?bool $paired = null;
	private ?object $source_db = null;
	private ?array $source_scope = null;

	private function paired(): bool {
		return $this->paired ??= CoreShippingContract::available();
	}

	/** 記下這次通知一開始用的資料庫連線與資料表前綴，之後每一步都核對是同一個。 */
	private function capture_source(): bool {
		if ( ! $this->paired() || null !== $this->source_db ) {
			return $this->source_matches();
		}
		global $wpdb;
		if ( ! is_object( $wpdb ?? null ) ) {
			return false;
		}
		$reader = CoreShippingContract::READER;
		$scope  = $reader::capture_scope( $wpdb );
		if ( null === $scope ) {
			return false;
		}
		$this->source_db    = $wpdb;
		$this->source_scope = $scope;
		return $this->source_matches();
	}

	private function source_matches(): bool {
		if ( ! $this->paired() ) {
			return true;
		}
		$reader = CoreShippingContract::READER;
		return null !== $this->source_db && null !== $this->source_scope
			&& $reader::scope_matches( $this->source_db, $this->source_scope );
	}

	private function db(): object {
		global $wpdb;
		return $this->source_db ?? $wpdb;
	}

	private function table( string $suffix ): string {
		return (string) ( $this->source_scope['table_prefix'] ?? $this->db()->prefix ) . YS_ECOMMERCE_TABLE_PREFIX . $suffix;
	}

	public static function register_routes(): void {
		$controller = new self();
		register_rest_route( 'ys-ecommerce/v1', '/ecpay/logistics-notify', [
			'methods'             => 'POST',
			'callback'            => [ $controller, 'notify' ],
			'permission_callback' => [ self::class, 'notify_permission' ],
		] );
	}

	public static function notify_permission( \WP_REST_Request $request ) {
		return InboundVerification::callback_permission( $request, self::NOTIFY_CONTEXT, [
			'body_max_bytes' => 65536,
			'rate_limit'     => self::NOTIFY_RATE,
			'allowed_types'  => [ 'application/x-www-form-urlencoded' ],
		] );
	}

	public function notify( \WP_REST_Request $request ): void {
		// 🔴 reader lease：驗章與後續處理讀當下憑證——設定 commit 期間
		// 回非 2xx（綠界會重送物流回呼），不誤拒也不遺失。lease 由 request
		// 結束時自動釋放。
		if ( ! $this->capture_source() ) {
			InboundVerification::unknown( self::NOTIFY_CONTEXT, 'source' );
			$this->respond_text( '0|Storage unavailable', 503 );
		}
		$lease = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease || ! $this->source_matches() ) {
			// 這時還沒收件、沒有收據；不留紀錄的話，設定維護卡住期間所有物流通知都無聲地 503。
			InboundVerification::unknown( self::NOTIFY_CONTEXT, 'reader_lease' );
			$this->respond_text( '0|Provider settings maintenance', 503 );
		}

		$params = $this->params( $request );
		$lookup = $this->find_label( $params );
		// 建單紀錄與物流單都記著當時的物流方式，決定要用哪一組物流憑證驗章。
		$label_method = (string) ( $lookup['attempt']->shipping_method ?? $lookup['label']->shipping_method ?? '' );
		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) || ! $this->source_matches() ) {
			InboundVerification::unknown( self::NOTIFY_CONTEXT, 'reader_fence' );
			$this->respond_text( '0|Provider settings maintenance', 503 );
		}

		// 查不動時無法確認權威憑證，不能以替代憑證的不符來計次。
		if ( 'error' === $lookup['status'] ) {
			InboundVerification::unknown( self::NOTIFY_CONTEXT, 'label_lookup' );
			$this->respond_text( '0|Storage unavailable', 503 );
		}

		$verification = $this->verify( $params, $label_method );
		if ( false === $verification ) {
			if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) ) {
				InboundVerification::unknown( self::NOTIFY_CONTEXT, 'reader_fence' );
				$this->respond_text( '0|Provider settings maintenance', 503 );
			}
			$rate_error = InboundVerification::invalid( $request, self::NOTIFY_CONTEXT, self::NOTIFY_RATE );
			if ( null !== $rate_error ) {
				$this->respond_text( '0|Too Many Requests', InboundVerification::error_status( $rate_error ) );
			}
		}
		if ( true !== $verification ) {
			$this->respond_text( '0|Invalid CheckMacValue', 400 );
		}
		if ( ! $this->source_matches() ) {
			InboundVerification::unknown( self::NOTIFY_CONTEXT, 'source' );
			$this->respond_text( '0|Storage unavailable', 503 );
		}
		$params = $this->sanitize_params( $params );

		if ( 'mismatch' === $lookup['status'] ) {
			$this->respond_text( '0|Logistics binding mismatch', 400 );
		}

		if ( 'pending' === $lookup['status'] ) {
			$this->respond_text( '0|Label not persisted yet', 503 );
		}

		if ( 'not_found' === $lookup['status'] ) {
			// 確定不是我們的單：回 1|OK 讓對方停止重送，但**什麼都不寫**。
			$this->respond_text( '1|OK' );
		}

		// retired＝這張物流單已由本站放掉、改用新單；可能連物流單列都還沒建，只有建單紀錄。
		$initial_label = $lookup['label'];
		$retired       = 'retired' === $lookup['status'];
		$order_id      = (int) ( $initial_label->order_id ?? $lookup['attempt']->order_id ?? 0 );
		if ( $order_id <= 0
			|| ( null === $initial_label ? ! $retired : ! $this->binding_matches( $initial_label, $params ) ) ) {
			$this->respond_text( '0|Logistics binding mismatch', 400 );
		}

		// 簽章只識別持久事件；每次通知都重新驗章、進入狀態 CAS 並讀回投影。
		$event_signature = hash(
			'sha256',
			'ecpay-logistics-v1|'
				. (string) ( $params['MerchantID'] ?? '' )
				. '|'
				. strtoupper( (string) ( $params['CheckMacValue'] ?? '' ) )
		);
		$event_id            = hash( 'sha256', 'ecpay-logistics-event-v1|' . $event_signature );
		$pipeline_hook_event = [];

		try {
			// Different signed status callbacks are not replay duplicates. They still mutate the same
			// order projections, so the pipeline decision and every durable write must share Core's
			// order-wide advisory serialization boundary.
			$serialized = $this->with_notify_serialization(
				$order_id,
				function () use ( $params, $order_id, $event_id, $retired, &$pipeline_hook_event ): array {
					$locked_lookup = $this->find_label( $params );
					$status        = (string) ( $locked_lookup['status'] ?? 'error' );

					if ( 'mismatch' === $status ) {
						return [ 'body' => '0|Logistics binding mismatch', 'status' => 400 ];
					}
					if ( 'retired' === $status ) {
						$retired_row = $locked_lookup['label'] ?? $locked_lookup['attempt'];
						if ( $order_id !== (int) ( $retired_row->order_id ?? 0 ) ) {
							return [ 'body' => '0|Logistics binding mismatch', 'status' => 400 ];
						}
						return $this->record_late_notice( $order_id, (int) ( $locked_lookup['label']->id ?? 0 ), $params, $event_id );
					}
					if ( $retired ) {
						// 放掉的物流單不會再變回使用中；前後讀到的不一樣就請綠界重送。
						return [ 'body' => '0|Storage unavailable', 'status' => 503 ];
					}
					if ( 'not_found' === $status || 'pending' === $status ) {
						return [ 'body' => '0|Label not persisted yet', 'status' => 503 ];
					}
					if ( 'found' !== $status ) {
						return [ 'body' => '0|Storage unavailable', 'status' => 503 ];
					}

					$locked_label = $locked_lookup['label'];
					if ( $order_id !== (int) ( $locked_label->order_id ?? 0 )
						|| ! $this->binding_matches( $locked_label, $params ) ) {
						return [ 'body' => '0|Logistics binding mismatch', 'status' => 400 ];
					}

					$authority_status = $this->callback_authority_status( $locked_label );
					if ( 'stale' === $authority_status ) {
						return $this->paired()
							? $this->record_late_notice( $order_id, (int) $locked_label->id, $params, $event_id )
							: [ 'body' => '1|OK', 'status' => 200 ];
					}
					if ( 'current' !== $authority_status ) {
						return [ 'body' => '0|Storage unavailable', 'status' => 503 ];
					}

					// The lock can wait behind another callback. Drop any request-local order snapshot before
					// the first transition decision so a later worker cannot project stale state backwards.
					YSOrder::forget( $order_id );
					$order = $this->find_order_by_label( $locked_label );
					if ( null === $order ) {
						return [ 'body' => '0|Storage unavailable', 'status' => 503 ];
					}

					if ( ! $this->update_order_shipping( $order, $params, $locked_label, $event_id, $pipeline_hook_event ) ) {
						return [ 'body' => '0|Persistence failed', 'status' => 503 ];
					}

					return [ 'body' => '1|OK', 'status' => 200 ];
				}
			);

			$release = (string) ( $serialized['serialization_release'] ?? '' );
			$result  = $serialized['result'] ?? null;
			if ( true !== ( $serialized['guard'] ?? false )
				|| ! is_array( $result )
				|| ! in_array( $release, [ 'released', 'session_closed', 'reentrant' ], true ) ) {
				YSLogger::error( 'ecpay', 'CRITICAL: 物流 callback 無法取得訂單序列化（不 ACK，等重送）', [
					'order_id' => $order_id,
					'reason'   => (string) ( $serialized['reason'] ?? '' ),
					'release'  => $release,
				] );
				// 放鎖結果不明（unknown／not_owned）時 callback 可能已跑完、收據已被這個請求推成終態。
				// 綠界重送打到終態收據只回 1|OK、不再進 Core，這裡不發就永遠沒人發；回 503 之前先發。
				$this->publish_owed_hook( $pipeline_hook_event );
				$this->respond_text( '0|Serialization unavailable', 503 );
			}

			$result_body   = (string) ( $result['body'] ?? '0|Storage unavailable' );
			$result_status = (int) ( $result['status'] ?? 503 );
			if ( $result_status < 200 || $result_status >= 300 ) {
				$this->respond_text( $result_body, $result_status );
			}

		} catch ( \Throwable $e ) {
			YSLogger::error( 'ecpay', 'CRITICAL: 物流 callback 處理拋出例外（已要求重送）', [
				'message' => $e->getMessage(),
			] );
			// 例外若發生在收據已推成終態之後（例如序列化包裝放鎖時拋出），發布權已在這個請求手上，
			// 重送不會再拿到；回 500 之前先發。例外發生在推成終態之前時沒有待發事件，這裡不做事。
			$this->publish_owed_hook( $pipeline_hook_event );
			$this->respond_text( '0|Internal error', 500 );
		}

		$this->publish_owed_hook( $pipeline_hook_event );
		$this->respond_text( $result_body, $result_status );
	}

	/**
	 * 在訂單鎖外發布這個請求欠發的 pipeline 事件。
	 *
	 * 只有把收據從非終態推成終態的那一次呼叫會拿到事件（settle_receipt()），同一事件不會有第二個請求
	 * 拿到發布權；發布權由收據 CAS 唯一決定，與訂單鎖是否已放開無關。這包含 Core 在重送時交回的待發事件。
	 * Core 沿既有「至少一次」契約發布穩定事件，新 Core 發完才標 published；listener 以 event_id 去重。
	 *
	 * 2xx 與兩條非 2xx 路徑（放鎖結果不明、鎖內完成後拋例外）都在回應前呼叫這裡；
	 * 回應碼與 CRITICAL 紀錄由呼叫端照舊決定，發布失敗只記錄、不改回應。
	 * 進來就先清空：同一請求最多發一次，即使後面又落到另一條回應路徑也不會再發。
	 * 收據轉終態之後、發布之前程序中止時：新 Core 留 pending（WP-CLI 補發），舊 Core 這筆事件不再發。
	 *
	 * @param array<string,mixed> $pipeline_hook_event
	 */
	private function publish_owed_hook( array &$pipeline_hook_event ): void {
		if ( [] === $pipeline_hook_event ) {
			return;
		}
		$event               = $pipeline_hook_event;
		$pipeline_hook_event = [];
		if ( ! $this->source_matches() ) {
			// 資料庫連線已換成別的來源：訂閱者會寫到錯的站。事件在原訂單上留著待發，由核心補發。
			YSLogger::error( 'ecpay', '物流 pipeline hook 未發布：資料庫來源已變更', [
				'order_id' => (int) ( $event['order_id'] ?? 0 ),
			] );
			return;
		}
		try {
			YSShippingPipelineService::publish_advance_hook( $event );
		} catch ( \Throwable $e ) {
			YSLogger::error( 'ecpay', '物流 pipeline hook 發布例外（callback 已 durable）', [
				'message' => $e->getMessage(),
			] );
		}
	}

	/** @return array{guard:bool,reason:string,result:mixed,serialization_release:string} */
	private function with_notify_serialization( int $order_id, callable $fn ): array {
		if ( ! $this->paired() ) {
			return YSShippingDispatchAuthority::with_order_serialization( $order_id, $fn );
		}
		if ( ! $this->source_matches() ) {
			return [ 'guard' => false, 'reason' => 'source_unavailable', 'result' => null, 'serialization_release' => 'not_acquired' ];
		}
		return YSShippingDispatchAuthority::with_order_serialization( $order_id, function () use ( $order_id, $fn ) {
			try {
				$result = $this->source_matches() ? $fn() : null;
				return $this->source_matches() ? $result : [ 'body' => '0|Storage unavailable', 'status' => 503 ];
			} finally {
				if ( ! $this->source_matches() ) {
					YSShippingDispatchAuthority::abandon_owned_serialization_session( $order_id, $this->source_db, [], $this->source_scope['handle'], true );
				}
			}
		} );
	}

	/**
	 * 舊物流單的遲到通知：只在訂單時間軸記一筆，不動訂單、物流單、貨態與新單。
	 *
	 * 呼叫時訂單鎖還在手上，而且已經確定這張單不是目前使用的物流單。同一則通知（event_id）重送不會重複記；
	 * 這一筆沒寫成就回非 2xx，讓綠界重送。
	 *
	 * @param array<string,string> $params
	 * @return array{body:string,status:int}
	 */
	private function record_late_notice( int $order_id, int $label_id, array $params, string $event_id ): array {
		$ack    = [ 'body' => '1|OK', 'status' => 200 ];
		$retry  = [ 'body' => '0|Persistence failed', 'status' => 503 ];
		$status = (string) ( $params['LogisticsStatus'] ?? $params['RtnCode'] ?? '' );

		if ( ! is_callable( [ YSShippingPipelineService::class, 'record_blocked_callback' ] ) ) {
			YSLogger::info( 'ecpay', '舊物流單的遲到通知：只記錄，未套用到目前的物流單', [
				'order_id'          => $order_id,
				'label_id'          => $label_id,
				'merchant_trade_no' => (string) ( $params['MerchantTradeNo'] ?? '' ),
				'logistics_id'      => (string) ( $params['AllPayLogisticsID'] ?? '' ),
				'status'            => $status,
			] );
			return $ack;
		}

		YSOrder::forget( $order_id );
		$order = $this->find_order( $order_id );
		if ( null === $order || ! $this->source_matches() ) {
			return $retry;
		}
		$current_label_id = YSShippingDispatchAuthority::newest_active_label_id( $order_id );
		if ( null === $current_label_id ) {
			return $retry;
		}
		$shipping_status = (string) ( $order->shipping_status ?? '' );
		$blocked         = 'label_cancelled' === $shipping_status ? 'label_cancelled' : 'stale_label';
		$recorded        = YSShippingPipelineService::record_blocked_callback(
			$order_id,
			$this->map_status( $status ) ?? 'unmapped',
			[
				'event_id'         => $event_id,
				'label_id'         => $label_id,
				'current_label_id' => $current_label_id,
				'provider'         => 'ecpay',
				'provider_code'    => $status,
			],
			$blocked,
			$shipping_status
		);
		if ( $blocked !== ( $recorded['blocked'] ?? null ) || false === ( $recorded['persisted'] ?? true ) || ! $this->source_matches() ) {
			$this->log_refused( 'CRITICAL: 舊物流單的遲到通知記錄失敗（不 ACK，等重送）', $order_id, $status, [ 'label_id' => $label_id ] );
			return $retry;
		}
		return $ack;
	}

	/**
	 * 依物流編號找出本站的物流單列。
	 *
	 * 🔴 回 typed 結果，把「確定不是我們的單」與「資料庫讀不動」分開。
	 * 兩者壓成同一個 `null` 的話，暫時性的 SQL 失敗會走到「回 1|OK」——
	 * 而 ACK 之後那筆通知就永遠不會再來了。
	 *
	 * 編號一律與建單時存下的值逐位元比對，不解析格式：新規則（訂單編號、訂單編號加 S1）與
	 * 以前送出去的舊格式都照存的值認得。
	 *
	 * @param array<string,string> $params
	 * @return array{status:string,label:?object,attempt:?object} status：found／retired／pending／not_found／mismatch／error
	 */
	private function find_label( array $params ): array {
		if ( ! $this->paired() ) {
			return $this->find_label_unpaired( $params ) + [ 'attempt' => null ];
		}
		$failure = static fn( string $status, ?object $attempt = null ): array => [ 'status' => $status, 'label' => null, 'attempt' => $attempt ];
		try {
			if ( ! $this->capture_source() ) {
				return $failure( 'error' );
			}
			$logistics_id = (string) ( $params['AllPayLogisticsID'] ?? '' );
			$trade_no     = (string) ( $params['MerchantTradeNo'] ?? '' );
			if ( '' === $logistics_id || '' === $trade_no ) {
				return $failure( 'mismatch' );
			}
			$lookup  = $this->find_dispatch_attempt( $trade_no );
			$attempt = $lookup['attempt'];
			if ( 'not_found' === $lookup['status'] ) {
				return $this->find_legacy_label( $logistics_id, $trade_no, $params );
			}
			if ( null === $attempt ) {
				return $failure( $lookup['status'] );
			}

			// 物流單與建單紀錄兩張表都不准這個綠界物流編號掛在別的訂單或別次建單上。
			foreach ( [ 'shipping_labels', 'shipping_label_attempts' ] as $suffix ) {
				$rows = $this->rows( $suffix, 'BINARY provider = %s AND BINARY provider_trade_no = %s', [ 'ecpay', $logistics_id ] );
				if ( null === $rows ) {
					return $failure( 'error', $attempt );
				}
				foreach ( $rows as $row ) {
					if ( ! is_object( $row ) || 'ecpay' !== ( $row->provider ?? null ) || $logistics_id !== ( $row->provider_trade_no ?? null ) ) {
						return $failure( 'error', $attempt );
					}
					if ( (int) $row->order_id !== (int) $attempt->order_id
						|| $trade_no !== ( $row->merchant_trade_no ?? null )
						|| $attempt->shipping_method !== ( $row->shipping_method ?? null )
						|| ( 'shipping_label_attempts' === $suffix && (int) $row->id !== (int) $attempt->id ) ) {
						return $failure( 'mismatch', $attempt );
					}
				}
			}

			$descriptor = EcpayShippingCatalog::get( $attempt->shipping_method );
			if ( null === $descriptor || ( $params['LogisticsSubType'] ?? null ) !== $descriptor['logistics_subtype']
				|| ( '' !== (string) ( $attempt->provider_trade_no ?? '' ) && $logistics_id !== $attempt->provider_trade_no ) ) {
				return $failure( 'mismatch', $attempt );
			}

			$labels = $this->rows(
				'shipping_labels',
				'BINARY provider = %s AND BINARY provider_trade_no = %s AND order_id = %d AND BINARY merchant_trade_no = %s',
				[ 'ecpay', $logistics_id, (int) $attempt->order_id, $trade_no ]
			);
			if ( null === $labels ) {
				return $failure( 'error', $attempt );
			}
			if ( count( $labels ) > 1 ) {
				return $failure( 'mismatch', $attempt );
			}
			$label          = $labels[0] ?? null;
			$bound_label_id = (int) ( $attempt->label_id ?? 0 );
			if ( null !== $label && ( ! $this->binding_matches( $label, $params )
				|| $attempt->shipping_method !== ( $label->shipping_method ?? null )
				|| 'ecpay' !== ( $label->provider ?? null )
				|| $logistics_id !== ( $label->provider_trade_no ?? null )
				|| ( $bound_label_id > 0 && $bound_label_id !== (int) $label->id ) ) ) {
				return $failure( 'mismatch', $attempt );
			}

			$reader  = CoreShippingContract::READER;
			$barrier = $reader::barrier( $this->source_db, $this->source_scope, (int) $attempt->order_id );
			if ( false === $barrier || ! $this->source_matches() ) {
				return $failure( 'error', $attempt );
			}
			if ( $reader::retired( $barrier, $attempt, $label ) ) {
				return [ 'status' => 'retired', 'label' => $label, 'attempt' => $attempt ];
			}
			if ( null === $label || 0 === $bound_label_id ) {
				return $failure( 'pending', $attempt );
			}
			return [ 'status' => 'found', 'label' => $label, 'attempt' => $attempt ];
		} catch ( \Throwable $error ) {
			return $failure( 'error' );
		}
	}

	/**
	 * 沒有建單紀錄的舊物流單：物流單列本身就是依據，不補造建單紀錄。
	 *
	 * @param array<string,string> $params
	 * @return array{status:string,label:?object,attempt:?object}
	 */
	private function find_legacy_label( string $logistics_id, string $trade_no, array $params ): array {
		$result = static fn( string $status, ?object $label = null ): array => [ 'status' => $status, 'label' => $label, 'attempt' => null ];
		$reader = CoreShippingContract::READER;
		$labels = $this->rows( 'shipping_labels', 'BINARY provider = %s AND BINARY provider_trade_no = %s', [ 'ecpay', $logistics_id ] );
		if ( null === $labels ) {
			return $result( 'error' );
		}
		if ( count( $labels ) > 1 ) {
			return $result( 'mismatch' );
		}
		$label = $labels[0] ?? null;
		if ( null !== $label && ( ! is_object( $label )
			|| null === $reader::id( $label->id ?? null )
			|| null === $reader::id( $label->order_id ?? null )
			|| 'ecpay' !== ( $label->provider ?? null )
			|| $logistics_id !== ( $label->provider_trade_no ?? null )
			|| $trade_no !== ( $label->merchant_trade_no ?? null )
			|| ! is_string( $label->shipping_method ?? null )
			|| ! $this->binding_matches( $label, $params ) ) ) {
			return $result( 'mismatch', is_object( $label ) ? $label : null );
		}

		$where = '(BINARY provider = %s AND (BINARY provider_trade_no = %s OR BINARY merchant_trade_no = %s))';
		$args  = [ 'ecpay', $logistics_id, $trade_no ];
		if ( null !== $label ) {
			$where .= ' OR label_id = %d';
			$args[] = (int) $label->id;
		}
		$attempts = $this->rows( 'shipping_label_attempts', $where, $args );
		if ( null === $attempts ) {
			return $result( 'error', $label );
		}
		if ( [] !== $attempts ) {
			// 兩次讀取之間剛補進對得上的建單紀錄：請綠界重送，下一次走建單紀錄那條路。
			$row = $attempts[0];
			$backfilled = 1 === count( $attempts )
				&& 'ecpay' === ( $row->provider ?? null )
				&& $trade_no === ( $row->merchant_trade_no ?? null )
				&& is_string( $row->shipping_method ?? null )
				&& null !== EcpayShippingCatalog::get( $row->shipping_method )
				&& in_array( $row->provider_trade_no ?? '', [ '', $logistics_id ], true )
				&& ( null === $label || ( (int) ( $row->label_id ?? 0 ) === (int) $label->id
					&& (int) $row->order_id === (int) $label->order_id
					&& $row->shipping_method === $label->shipping_method ) );
			return $result( $backfilled ? 'error' : 'mismatch', $label );
		}
		if ( null === $label ) {
			return $result( 'not_found' );
		}
		$state = $reader::classify_label( $this->source_db, $this->source_scope, (int) $label->order_id, $label );
		if ( 'error' === $state || ! $this->source_matches() ) {
			return $result( 'error', $label );
		}
		return $result( 'retired' === $state ? 'retired' : 'found', $label );
	}

	/**
	 * 這個 MerchantTradeNo 唯一對應的建單紀錄；它也決定要用哪一組憑證驗章。
	 *
	 * @return array{status:string,attempt:?object}
	 */
	private function find_dispatch_attempt( string $trade_no ): array {
		$db             = $this->db();
		$table          = $this->table( 'shipping_label_attempts' );
		$db->last_error = '';
		$exists         = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $exists !== $table || '' !== (string) $db->last_error || ! $this->source_matches() ) {
			return [ 'status' => 'error', 'attempt' => null ];
		}
		$rows = $this->rows( 'shipping_label_attempts', 'BINARY merchant_trade_no = %s AND BINARY provider = %s', [ $trade_no, 'ecpay' ] );
		if ( null === $rows ) {
			return [ 'status' => 'error', 'attempt' => null ];
		}
		if ( [] === $rows ) {
			return [ 'status' => 'not_found', 'attempt' => null ];
		}
		if ( 1 !== count( $rows ) ) {
			return [ 'status' => 'mismatch', 'attempt' => null ];
		}
		$row    = $rows[0];
		$reader = CoreShippingContract::READER;
		if ( ! is_object( $row ) || 'ecpay' !== ( $row->provider ?? null ) || $trade_no !== ( $row->merchant_trade_no ?? null )
			|| null === $reader::id( $row->id ?? null ) || null === $reader::id( $row->order_id ?? null )
			|| ! is_string( $row->shipping_method ?? null ) || null === EcpayShippingCatalog::get( $row->shipping_method )
			|| ! is_string( $row->operation_key ?? null ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $row->operation_key ) ) {
			return [ 'status' => 'error', 'attempt' => null ];
		}
		return [ 'status' => 'found', 'attempt' => $row ];
	}

	/**
	 * 讀物流單或建單紀錄；查詢失敗或資料庫來源已變更回 null。
	 *
	 * @param array<int,mixed> $args
	 * @return array<int,mixed>|null
	 */
	private function rows( string $suffix, string $where, array $args ): ?array {
		$db             = $this->db();
		$db->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table／where 都是本檔固定字串。
		$rows = $db->get_results( $db->prepare( 'SELECT * FROM ' . $this->table( $suffix ) . ' WHERE ' . $where, ...$args ) );
		return is_array( $rows ) && '' === (string) $db->last_error && $this->source_matches() ? $rows : null;
	}

	/**
	 * 較舊的核心（沒有「放掉舊單」契約）沿用的查找。
	 *
	 * @param array<string,string> $params
	 * @return array{status:string,label:?object}
	 */
	private function find_label_unpaired( array $params ): array {
		$logistics_id = (string) ( $params['AllPayLogisticsID'] ?? '' );
		$trade_no      = (string) ( $params['MerchantTradeNo'] ?? '' );
		if ( '' === $logistics_id || '' === $trade_no ) {
			return [ 'status' => 'mismatch', 'label' => null ];
		}

		global $wpdb;
		$labels_table = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'shipping_labels';
		$attempt      = $this->find_dispatch_attempt_order( $trade_no );
		if ( 'error' === $attempt['status'] ) {
			return [ 'status' => 'error', 'label' => null ];
		}

		if ( 'found' === $attempt['status'] ) {
			$order_id = (int) $attempt['order_id'];
			$label    = $wpdb->get_row( $wpdb->prepare(
				"SELECT * FROM {$labels_table} WHERE provider = %s AND provider_trade_no = %s AND order_id = %d AND merchant_trade_no = %s ORDER BY id DESC LIMIT 1",
				'ecpay',
				$logistics_id,
				$order_id,
				$trade_no
			) );

			if ( null !== $label ) {
				return [ 'status' => 'found', 'label' => $label ];
			}
			if ( '' !== (string) $wpdb->last_error ) {
				return [ 'status' => 'error', 'label' => null ];
			}

			// If this provider trade number belongs to another local tuple, this is a
			// malformed cross-order callback, not an early-arrival retry.
			$other = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$labels_table} WHERE provider = %s AND provider_trade_no = %s LIMIT 1",
				'ecpay',
				$logistics_id
			) );
			if ( '' !== (string) $wpdb->last_error ) {
				return [ 'status' => 'error', 'label' => null ];
			}

			return null !== $other
				? [ 'status' => 'mismatch', 'label' => null ]
				: [ 'status' => 'pending', 'label' => null ];
		}

		// No pre-send authority exists for this MerchantTradeNo. A provider trade number
		// that nevertheless exists locally is an identity mismatch; otherwise it is
		// definitively unrelated to this installation and may be ACKed without writes.
		$other = $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$labels_table} WHERE provider = %s AND provider_trade_no = %s LIMIT 1",
			'ecpay',
			$logistics_id
		) );
		if ( '' !== (string) $wpdb->last_error ) {
			return [ 'status' => 'error', 'label' => null ];
		}

		return null !== $other
			? [ 'status' => 'mismatch', 'label' => null ]
			: [ 'status' => 'not_found', 'label' => null ];
	}

	/**
	 * 這個 `MerchantTradeNo` 是不是我們送出去過的建單
	 *
	 * 授權表在**送出之前**就落盤，因此它是「這一單是不是我們發的」唯一可靠的
	 * 依據——label 表要等回應回來才寫得進去。
	 *
	 * @param array<string,string> $params
	 * @return string 'found'|'not_found'|'error'
	 */
	private function find_dispatch_attempt_order( string $trade_no ): array {
		global $wpdb;
		$attempts = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'shipping_label_attempts';

		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $attempts ) );

		// 🔴 `SHOW TABLES` 也會失敗（連線斷了、權限被撤）。把失敗讀成「表不存在」
		// 就會走到「不是我們的單」→ ACK，而那是不可逆的。查不動時回 error，
		// 呼叫端會回 503 讓對方重送。
		if ( '' !== (string) $wpdb->last_error ) {
			return [ 'status' => 'error', 'order_id' => 0 ];
		}

		if ( $exists !== $attempts ) {
			// Runtime callback identity cannot be proven without the durable attempt table.
			return [ 'status' => 'error', 'order_id' => 0 ];
		}

		$found = $wpdb->get_var( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"SELECT order_id FROM {$attempts} WHERE merchant_trade_no = %s AND provider = %s LIMIT 1",
			$trade_no,
			'ecpay'
		) );

		if ( null === $found ) {
			return '' !== (string) $wpdb->last_error
				? [ 'status' => 'error', 'order_id' => 0 ]
				: [ 'status' => 'not_found', 'order_id' => 0 ];
		}

		return [ 'status' => 'found', 'order_id' => (int) $found ];
	}

	/**
	 * 這則通知是不是真的屬於這張物流單。
	 *
	 * 三道都必須通過：
	 *   1. `MerchantTradeNo` 必須帶，且（已落盤時）與建單當初的完全相同。
	 *   2. `LogisticsSubType` 必須帶，且與這個物流方式在型錄中的 subtype 相同。
	 *   3. 這張 label 的 shipping_method 必須是本外掛型錄裡的方式。
	 *
	 * 第 2 道刻意以**型錄**為準而不是只看 label 落盤值：升級前建立的舊單沒有
	 * 落盤 subtype，但它的 shipping_method 一定在型錄裡，因此仍然驗得出來。
	 *
	 * @param array<string,string> $params
	 */
	private function binding_matches( object $label, array $params ): bool {
		$descriptor = EcpayShippingCatalog::get( (string) ( $label->shipping_method ?? '' ) );
		if ( null === $descriptor ) {
			return false;
		}

		foreach ( [ 'MerchantTradeNo', 'LogisticsSubType' ] as $field ) {
			if ( ! array_key_exists( $field, $params ) || '' === (string) $params[ $field ] ) {
				return false;
			}
		}

		$stored_trade_no = (string) ( $label->merchant_trade_no ?? '' );
		if ( '' === $stored_trade_no || (string) $params['MerchantTradeNo'] !== $stored_trade_no ) {
			return false;
		}

		$stored_subtype   = (string) ( $label->logistics_subtype ?? '' );
		$expected_subtype = '' !== $stored_subtype ? $stored_subtype : (string) $descriptor['logistics_subtype'];
		if ( $this->paired() && $expected_subtype !== (string) $descriptor['logistics_subtype'] ) {
			return false;
		}

		return (string) $params['LogisticsSubType'] === $expected_subtype;
	}

	/**
	 * Decide whether this exact label still owns callback authority while the order lock is held.
	 *
	 * Local cancelled flags are not sufficient proof for legacy rows: older Core releases could
	 * mark a label cancelled without a provider-confirmed cancellation. Attempt-backed rows use
	 * Core's active label_id as the authority; legacy rows are matched against Core's equivalent
	 * newest no-attempt fallback without excluding those local flags.
	 *
	 * @return string 'current'|'stale'|'error'
	 */
	private function callback_authority_status( object $label ): string {
		$order_id = (int) ( $label->order_id ?? 0 );
		$label_id = (int) ( $label->id ?? 0 );
		if ( $this->paired() ) {
			if ( ! $this->capture_source() ) {
				return 'error';
			}
			$reader = CoreShippingContract::READER;
			$state  = $reader::classify_label( $this->source_db, $this->source_scope, $order_id, $label );
			if ( 'retired' === $state ) {
				return 'stale';
			}
			if ( 'current' !== $state || ! $this->source_matches() ) {
				return 'error';
			}
			$authority = YSShippingDispatchAuthority::label_callback_authority( $order_id, $label_id );
			return $this->source_matches() && in_array( $authority, [ 'current', 'stale' ], true ) ? $authority : 'error';
		}
		if ( $order_id <= 0 || $label_id <= 0
			|| ! is_callable( [ YSShippingDispatchAuthority::class, 'active_attempt' ] ) ) {
			return 'error';
		}

		try {
			$authority = YSShippingDispatchAuthority::active_attempt(
				$order_id,
				(string) ( $label->shipping_method ?? '' )
			);
		} catch ( \Throwable $e ) {
			return 'error';
		}

		if ( null === $authority ) {
			return 'stale';
		}

		if ( ! empty( $authority->legacy ) ) {
			return $this->legacy_callback_authority_status( $order_id, $label_id );
		}

		$authority_label_id = (int) ( $authority->label_id ?? 0 );
		if ( $authority_label_id <= 0 ) {
			return 'error';
		}

		return $authority_label_id === $label_id ? 'current' : 'stale';
	}

	/** @return string 'current'|'stale'|'error' */
	private function legacy_callback_authority_status( int $order_id, int $label_id ): string {
		global $wpdb;

		$labels   = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'shipping_labels';
		$attempts = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'shipping_label_attempts';
		$row      = $wpdb->get_row( $wpdb->prepare(
			"SELECT l.id FROM {$labels} l
			 LEFT JOIN {$attempts} a ON a.label_id = l.id
			 WHERE l.order_id = %d
			   AND a.id IS NULL
			 ORDER BY l.id DESC LIMIT 1",
			$order_id
		) );

		if ( null === $row ) {
			return '' !== (string) ( $wpdb->last_error ?? '' ) ? 'error' : 'stale';
		}

		return (int) ( $row->id ?? 0 ) === $label_id ? 'current' : 'stale';
	}

	private function find_order_by_label( object $label ): ?object {
		return $this->find_order( (int) $label->order_id );
	}

	private function find_order( int $order_id ): ?object {
		$db             = $this->db();
		$orders_table   = $this->table( 'orders' );
		$db->last_error = '';
		$order          = $db->get_row( $db->prepare(
			"SELECT * FROM {$orders_table} WHERE id = %d",
			$order_id
		) );

		return is_object( $order ) && '' === (string) $db->last_error && $this->source_matches() ? $order : null;
	}

	/**
	 * @return array<string,string>
	 */
	private function params( \WP_REST_Request $request ): array {
		$out = [];
		$source = method_exists( $request, 'get_body_params' )
			? $request->get_body_params()
			: $request->get_params();
		foreach ( $source as $key => $value ) {
			if ( is_array( $value ) ) {
				continue;
			}
			// WP REST has already unslashed request parameters. Preserve the resulting
			// scalar bytes exactly until CheckMacValue verification is complete.
			$out[ (string) $key ] = (string) $value;
		}
		return $out;
	}

	/**
	 * 顯示用的欄位清理；識別這張物流單的欄位保留驗章通過的原始值，鎖內重查與事件識別都用同一份。
	 *
	 * @param array<string,string> $params @return array<string,string>
	 */
	private function sanitize_params( array $params ): array {
		$identity = array_intersect_key( $params, array_flip( [ 'MerchantID', 'MerchantTradeNo', 'AllPayLogisticsID', 'LogisticsSubType', 'CheckMacValue' ] ) );
		return $identity + array_map(
			static fn ( string $value ): string => sanitize_text_field( $value ),
			$params
		);
	}

	/**
	 * @param array<string,string> $params
	 */
	private function verify( array $params, string $method_id = '' ): ?bool {
		$credentials = '' !== trim( $method_id )
			? Settings::logistics_credentials_for_method( $method_id )
			: Settings::logistics_credentials_for_subtype( (string) ( $params['LogisticsSubType'] ?? '' ) );
		if ( '' === $credentials['merchant_id'] || '' === $credentials['hash_key'] || '' === $credentials['hash_iv'] ) {
			InboundVerification::unknown( self::NOTIFY_CONTEXT, 'credentials' );
			return null;
		}
		$merchant_id = (string) ( $params['MerchantID'] ?? '' );
		if ( '' === $merchant_id || '' === ( $params['CheckMacValue'] ?? '' ) ) {
			return null;
		}
		return $merchant_id === $credentials['merchant_id']
			&& CheckMacValue::verify( $params, $credentials['hash_key'], $credentials['hash_iv'], 'md5' );
	}

	/**
	 * @param array<string,string> $params
	 */
	private function update_order_shipping(
		object $order,
		array $params,
		object $label,
		string $event_id,
		array &$pipeline_hook_event
	): bool {
		$pipeline_hook_event = [];
		$order_id = (int) $order->id;
		$status = (string) ( $params['LogisticsStatus'] ?? $params['RtnCode'] ?? '' );
		if ( '' === $status || ! class_exists( YSShippingPipelineService::class ) ) {
			$this->log_refused( 'CRITICAL: 物流 callback 缺少貨態代碼或核心物流服務（不 ACK，等重送）', $order_id, $status );
			return false;
		}
		// 收據只存這則通知本身；物流單、訂單、shipping 的寫入前像一律在訂單鎖內現讀。
		$intent = [
			'raw_status'      => $status,
			'status_message'  => (string) ( $params['LogisticsStatusName'] ?? $params['RtnMsg'] ?? '' ),
			'tracking_number' => trim( (string) ( $params['BookingNote'] ?? '' ) ),
			'cvs_payment_no'  => trim( (string) ( $params['CVSPaymentNo'] ?? '' ) ),
			'validation_no'   => trim( (string) ( $params['CVSValidationNo'] ?? '' ) ),
			'received_at'     => current_time( 'mysql' ),
		];
		$identity = $intent;
		unset( $identity['received_at'] );
		$identity['label_id'] = (int) $label->id;
		$encoded = json_encode( $identity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $encoded ) ) {
			$this->log_refused( 'CRITICAL: 物流 callback 的 payment_detail 寫入失敗（不 ACK，等重送）', $order_id, $status, [ 'stage' => 'encode' ] );
			return false;
		}
		// 收件先於 Core：中途中止後重送也不會變成新事件。收件不判排序：
		// 已由先前請求定案的收據（終態）不再進 Core，其餘一律交給 Core 判定。
		$admission = LogisticsNotifyReceipt::admit(
			$order_id, (int) $label->id, $event_id, hash( 'sha256', $encoded ), $intent,
			null !== $this->map_status( $status )
		);
		$admitted = (string) ( $admission['status'] ?? '' );
		if ( ! $this->source_matches() ) {
			return $this->refuse_changed_source( $order_id, $status, 'admit' );
		}
		if ( LogisticsNotifyReceipt::is_terminal( $admitted ) ) {
			return true;
		}
		if ( ! in_array( $admitted, [ 'pending', 'projected' ], true ) || ! is_array( $admission['receipt'] ?? null ) ) {
			$this->log_refused( 'CRITICAL: 物流 callback 的 payment_detail 寫入失敗（不 ACK，等重送）', $order_id, $status, [ 'stage' => 'admit', 'phase' => $admitted ] );
			return false;
		}
		$receipt = $admission['receipt'];
		$revision = $receipt['revision'];
		$intent = $receipt['intent'];
		$advanced = YSShippingPipelineService::advance_from_carrier_status(
			$order_id,
			$status,
			'webhook_ecpay',
			[
				'event_id' => $event_id,
				'label_id' => (int) ( $label->id ?? 0 ),
				'provider' => 'ecpay',
			],
			false
		);
		if ( ! $this->source_matches() ) {
			return $this->refuse_changed_source( $order_id, $status, 'advance' );
		}
		if ( ! is_array( $advanced ) || ! is_bool( $advanced['success'] ?? null )
			|| ! is_string( $advanced['from'] ?? null ) || '' === $advanced['from']
			|| ! is_string( $advanced['to'] ?? null )
			|| ( array_key_exists( 'persisted', $advanced ) && true !== $advanced['persisted'] ) ) {
			$this->log_refused( 'CRITICAL: 物流 callback 的 pipeline 結果無法確認（不 ACK，等重送）', $order_id, $status, [ 'stage' => 'advance' ] );
			return false;
		}
		$owed = $this->owed_hook_event( $advanced, $order_id, $event_id );
		if ( null === $owed ) {
			$this->log_refused( 'CRITICAL: 物流 callback 的 pipeline 結果無法確認（不 ACK，等重送）', $order_id, $status, [ 'stage' => 'hook_event' ] );
			return false;
		}
		if ( ! $advanced['success'] ) {
			$ignored = LogisticsNotifyReceipt::finish( $order_id, $event_id, $revision, 'ignored_state' );
			return $this->settle_receipt( $ignored, $owed, $pipeline_hook_event, $order_id, $status, 'finish_ignored' );
		}
		$tracking = $intent['tracking_number'];
		$projection = [
			'provider'            => 'ecpay',
			'allpay_logistics_id' => (string) ( $params['AllPayLogisticsID'] ?? '' ),
			'updated_at'          => $intent['received_at'],
			'logistics_status'    => $status,
			'logistics_status_msg' => $intent['status_message'],
		];
		if ( '' !== $tracking ) {
			$projection['tracking_number'] = $tracking;
		}
		// Core 已接受這則通知，訂單此刻就在它對應的狀態；由帳本決定這則通知是不是投影的 head。
		$projected = LogisticsNotifyReceipt::project(
			$order_id, $event_id, $revision, $projection, (string) $this->map_status( $status ),
			fn ( string $raw_status ): ?string => $this->map_status( $raw_status )
		);
		if ( ! $this->source_matches() ) {
			return $this->refuse_changed_source( $order_id, $status, 'project' );
		}
		if ( 'projected' !== ( $projected['status'] ?? '' ) ) {
			return $this->settle_receipt( $projected, $owed, $pipeline_hook_event, $order_id, $status, 'project' );
		}
		if ( '' !== $tracking && ! $this->write_order_tracking( $order_id, $tracking ) ) {
			$this->log_refused( 'CRITICAL: 物流 callback 的訂單欄位寫入失敗（不 ACK，等重送）', $order_id, $status, [ 'tracking' => $tracking, 'stage' => 'order_tracking' ] );
			return false;
		}
		if ( ! $this->source_matches() ) {
			return $this->refuse_changed_source( $order_id, $status, 'order_tracking' );
		}
		if ( ! $this->sync_label( $label, $params, $tracking, $status, $intent['received_at'] ) ) {
			$this->log_refused( 'CRITICAL: 物流 callback 的物流單寫入失敗（不 ACK，等重送）', $order_id, $status, [ 'label_id' => (int) $label->id, 'tracking' => $tracking ] );
			return false;
		}
		if ( ! $this->source_matches() ) {
			return $this->refuse_changed_source( $order_id, $status, 'label' );
		}
		$completed = LogisticsNotifyReceipt::finish( $order_id, $event_id, $revision, 'complete', $projection );
		return $this->settle_receipt( $completed, $owed, $pipeline_hook_event, $order_id, $status, 'finish_complete' );
	}

	/**
	 * Core 在這次呼叫交回、屬於這則通知、該由這則通知發布的事件。
	 *
	 * - 這次贏得 CAS（persisted=true 且狀態有變）：一定要拿到自己的事件；拿不到或對不上是契約破損，回 null（不 ACK）。
	 * - 重送時 Core 交回先前已落盤、尚未發布的同一事件（同狀態 success=true，或 success=false 但
	 *   already_applied=true）：照 Core 契約由這次發布，Core 發完才標 published。
	 * - 不是這則通知的事件、被拒絕的推進：沒有欠發（[]）。
	 *
	 * @return array<string,mixed>|null
	 */
	private function owed_hook_event( array $advanced, int $order_id, string $event_id ): ?array {
		$won = $advanced['success'] && true === ( $advanced['persisted'] ?? null ) && $advanced['from'] !== $advanced['to'];
		$hook = $advanced['hook_event'] ?? null;
		$matches = is_array( $hook ) && [] !== $hook && $this->hook_matches_delivery( $hook, $advanced, $order_id, $event_id, $won );
		if ( $won ) {
			return $matches ? $hook : null;
		}
		return $matches && ( $advanced['success'] || true === ( $advanced['already_applied'] ?? null ) ) ? $hook : [];
	}

	/** $won：這次的轉換本身，事件的 from 必須就是這次推進的起點；補發的事件 from 是當年的起點。 */
	private function hook_matches_delivery( array $hook, array $advanced, int $order_id, string $event_id, bool $won ): bool {
		return $order_id === ( $hook['order_id'] ?? null )
			&& $event_id === ( $hook['event_id'] ?? null )
			&& 'webhook_ecpay' === ( $hook['reason'] ?? null )
			&& is_array( $hook['extra'] ?? null ) && $event_id === ( $hook['extra']['event_id'] ?? null )
			&& is_string( $hook['from'] ?? null ) && '' !== $hook['from']
			&& is_string( $hook['to'] ?? null ) && '' !== $hook['to'] && $hook['from'] !== $hook['to']
			&& $advanced['to'] === $hook['to'] && ( ! $won || $advanced['from'] === $hook['from'] );
	}

	/**
	 * 收據寫入後收尾：收據是終態才回 2xx。只有把收據從非終態推成終態的這一次呼叫
	 * 會把欠發的事件交給 notify() 在鎖外發布——同一事件不會有第二個請求拿到發布權。
	 *
	 * @param array<string,mixed> $owed
	 */
	private function settle_receipt( array $decision, array $owed, array &$pipeline_hook_event, int $order_id, string $status, string $stage ): bool {
		$phase = (string) ( $decision['status'] ?? '' );
		if ( ! LogisticsNotifyReceipt::is_terminal( $phase ) ) {
			$this->log_refused( 'CRITICAL: 物流 callback 的 payment_detail 寫入失敗（不 ACK，等重送）', $order_id, $status, [ 'stage' => $stage, 'phase' => $phase ] );
			return false;
		}
		if ( true === ( $decision['transitioned'] ?? false ) ) {
			$pipeline_hook_event = $owed;
		}
		return true;
	}

	private function refuse_changed_source( int $order_id, string $status, string $stage ): bool {
		$this->log_refused( 'CRITICAL: 物流 callback 處理途中資料庫來源已變更（不 ACK，等重送）', $order_id, $status, [ 'stage' => $stage ] );
		return false;
	}

	/** 每一條不 ACK 的路徑都留紀錄：收據可能停在非終態，綠界重送用完之前要找得到。 */
	private function log_refused( string $message, int $order_id, string $status, array $context = [] ): void {
		YSLogger::error( 'ecpay', $message, array_merge( [ 'order_id' => $order_id, 'status' => $status ], $context ) );
	}

	private function map_status( string $status ): ?string {
		return EcpayShippingCatalog::pipeline_state_for_logistics_status( $status );
	}

	/**
	 * 更新這**一張**物流單。
	 *
	 * 🔴 舊版以 (order_id, provider_trade_no) 當條件更新，同一張訂單有多張物流單
	 * 時可能一次改到不只一列。綁定既然已經驗到具體那一列，就直接以主鍵更新。
	 *
	 * 前像是訂單鎖內剛讀到的這一列，不是收件時凍結的快照：該不該寫由收據帳本與
	 * Core 決定，這裡只保證寫入那一刻這一列仍是剛讀到的樣子。釘住的欄位與理由：
	 * - id、order_id、provider、provider_trade_no、merchant_trade_no、shipping_method、logistics_subtype：
	 *   還是這張物流單（綁定驗過的那一列），沒有被換單或改綁。
	 * - is_cancelled、status：讀與寫之間沒有並行的作廢或貨態變更。
	 * - 這次要寫的欄位：讀與寫之間沒有別人寫過，不會蓋掉別人的值。
	 * 印單旗標等與貨態無關的欄位不釘、也不寫；業務欄位都已是目標值時整列不寫（updated_at 不動）。
	 * 釘住的值被別人改過就不寫、回非 2xx，綠界重送時用新讀到的值重判。
	 *
	 * @param array<string,string> $params
	 */
	private function sync_label( object $label, array $params, string $tracking, string $status, string $status_at ): bool {
		$before = get_object_vars( $label );
		$update = [];
		$pipeline_status = $this->map_status( $status );
		$label_status = null === $pipeline_status ? null : EcpayShippingCatalog::label_status_for_pipeline_state( $pipeline_status );
		if ( null !== $label_status ) {
			$update['status'] = $label_status;
			$update['status_code'] = $status;
			$update['status_updated_at'] = $status_at;
		}
		if ( '' !== $tracking ) {
			$update['tracking_number'] = $tracking;
		}
		foreach ( [ 'cvs_payment_no' => 'CVSPaymentNo', 'validation_no' => 'CVSValidationNo' ] as $column => $field ) {
			$value = trim( (string) ( $params[ $field ] ?? '' ) );
			if ( '' !== $value && '' === trim( (string) ( $before[ $column ] ?? '' ) ) ) {
				$update[ $column ] = $value;
			}
		}
		$pending = false;
		foreach ( $update as $column => $value ) {
			$pending = $pending || ! array_key_exists( $column, $before ) || ! $this->same_raw_value( $before[ $column ], $value );
		}
		if ( ! $pending ) {
			return true;
		}
		$update['updated_at'] = current_time( 'mysql' );
		return $this->write_exact_projection(
			$this->table( 'shipping_labels' ), (int) $label->id, $update, $before,
			[ 'id', 'order_id', 'provider', 'provider_trade_no', 'merchant_trade_no', 'shipping_method', 'logistics_subtype', 'is_cancelled', 'status' ]
		);
	}

	/**
	 * 訂單物流單號：前像在訂單鎖內現讀。釘住 id、tracking_number，以及讀到的
	 * shipping_status／shipping_status_detail——讀與寫之間有並行的出貨狀態變更時不寫，回非 2xx 等重送重判。
	 */
	private function write_order_tracking( int $order_id, string $tracking ): bool {
		$wpdb  = $this->db();
		$table = $this->table( 'orders' );
		$wpdb->last_error = '';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $order_id ) );
		if ( ! is_object( $row ) || '' !== (string) $wpdb->last_error || ! property_exists( $row, 'tracking_number' ) ) {
			return false;
		}
		$before = [ 'id' => $order_id, 'tracking_number' => $row->tracking_number ];
		$bindings = [ 'id' ];
		foreach ( [ 'shipping_status', 'shipping_status_detail' ] as $column ) {
			if ( property_exists( $row, $column ) ) {
				$before[ $column ] = $row->{$column};
				$bindings[] = $column;
			}
		}
		$persisted = $this->write_exact_projection( $table, $order_id, [ 'tracking_number' => $tracking ], $before, $bindings );
		YSOrder::forget( $order_id );
		return $persisted;
	}

	/** Exact byte preimages, fixed original/target retry values, and complete readback. */
	private function write_exact_projection( string $table, int $id, array $update, array $original, array $bindings ): bool {
		$wpdb = $this->db();
		$wpdb->last_error = '';
		$current = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );
		if ( ! is_object( $current ) || '' !== (string) $wpdb->last_error ) {
			return false;
		}
		$expected = [];
		foreach ( array_unique( array_merge( $bindings, array_keys( $update ) ) ) as $column ) {
			if ( ! property_exists( $current, $column ) || ! array_key_exists( $column, $original ) ) {
				return false;
			}
			$value = $current->{$column};
			if ( ! $this->same_raw_value( $value, $original[ $column ] )
				&& ( ! array_key_exists( $column, $update ) || ! $this->same_raw_value( $value, $update[ $column ] ) ) ) {
				return false;
			}
			$expected[ $column ] = $value;
		}
		$sets = $where = $args = [];
		foreach ( $update as $column => $value ) {
			if ( null === $value ) {
				$sets[] = "`{$column}` = NULL";
			} else {
				$sets[] = "`{$column}` = %s";
				$args[] = (string) $value;
			}
		}
		foreach ( $expected as $column => $value ) {
			if ( null === $value ) {
				$where[] = "`{$column}` IS NULL";
			} elseif ( in_array( $column, [ 'id', 'order_id', 'is_cancelled' ], true ) ) {
				$where[] = "`{$column}` = %d";
				$args[] = (int) $value;
			} else {
				$where[] = "CAST(`{$column}` AS BINARY) = CAST(%s AS BINARY)";
				$args[] = (string) $value;
			}
		}
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/columns come only from the fixed internal projections above.
		$affected = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET " . implode( ', ', $sets ) . ' WHERE ' . implode( ' AND ', $where ), ...$args ) );
		if ( false === $affected || $affected < 0 || $affected > 1 || '' !== (string) $wpdb->last_error ) {
			return false;
		}
		$wpdb->last_error = '';
		$persisted = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );
		if ( ! is_object( $persisted ) || '' !== (string) $wpdb->last_error ) {
			return false;
		}
		foreach ( array_merge( $expected, $update ) as $column => $value ) {
			if ( ! property_exists( $persisted, $column ) || ! $this->same_raw_value( $persisted->{$column}, $value ) ) {
				return false;
			}
		}
		return true;
	}

	private function same_raw_value( mixed $actual, mixed $expected ): bool {
		if ( null === $actual || null === $expected ) {
			return $actual === $expected;
		}
		return is_scalar( $actual ) && is_scalar( $expected ) && (string) $actual === (string) $expected;
	}

	private function respond_text( string $body, int $status = 200 ): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		status_header( $status );
		header_remove( 'Content-Type' );
		header( 'Content-Type: text/plain; charset=UTF-8' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}
}
