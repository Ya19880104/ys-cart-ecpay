<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Support;

defined( 'ABSPATH' ) || exit;

/**
 * 核心有沒有「放掉舊物流單、直接重新建立」的能力（YS CART 3.0.5 起）。
 *
 * 有：物流通知、列印、後台重選門市都綁定訂單目前使用的那張物流單。
 * 沒有：收款與物流照 0.5 版原本的流程運作，只是少了放掉舊單重建的功能。
 */
final class CoreShippingContract {
	public const CONTRACT  = 'ys.shipping.local_abandon:v1';
	public const AUTHORITY = '\YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority';
	public const READER    = '\YangSheep\Ecommerce\Services\Shipping\YSShippingAbandonment';

	private const ADMIN_CONTEXT = '\YangSheep\Ecommerce\Services\Shipping\YSShippingAdminStoreContext';
	private const PRINT_ADAPTER = '\YangSheep\Ecommerce\Services\Shipping\YSEcpayPrintAdapter';

	public static function available(): bool {
		try {
			$required = [
				[ self::AUTHORITY, 'local_abandonment_contract', 0 ],
				[ self::AUTHORITY, 'local_abandonment_barrier', 4 ],
				[ self::READER, 'capture_scope', 1 ],
				[ self::READER, 'scope_matches', 3 ],
				[ self::READER, 'barrier', 6 ],
				[ self::READER, 'classify_label', 5 ],
				[ self::READER, 'current_label', 6 ],
				[ self::READER, 'expected_for_order', 4 ],
				[ self::READER, 'retired', 3 ],
				[ self::READER, 'id', 2 ],
			];
			foreach ( $required as $spec ) {
				if ( ! self::has_static( ...$spec ) ) {
					return false;
				}
			}
			if ( ! class_exists( self::ADMIN_CONTEXT ) || ! method_exists( self::ADMIN_CONTEXT, 'matches' ) ) {
				return false;
			}
			$matches = new \ReflectionMethod( self::ADMIN_CONTEXT, 'matches' );
			if ( ! $matches->isPublic() || $matches->isStatic() || 1 !== $matches->getNumberOfParameters() ) {
				return false;
			}
			return self::CONTRACT === ( new \ReflectionMethod( self::AUTHORITY, 'local_abandonment_contract' ) )->invoke( null );
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** 綠界設定頁顯示的核心升級提示；核心已經支援、或核心沒有載入時回空字串。 */
	public static function upgrade_notice(): string {
		if ( self::available() ) {
			return '';
		}
		$required = defined( 'YS_CART_ECPAY_REQUIRES_CORE' ) ? (string) YS_CART_ECPAY_REQUIRES_CORE : '3.0.5';
		$current  = defined( 'YS_ECOMMERCE_VERSION' ) ? (string) YS_ECOMMERCE_VERSION : '';
		if ( '' === $current ) {
			return '';
		}
		if ( version_compare( $current, $required, '>=' ) ) {
			return sprintf(
				/* translators: 1: current core version */
				__( '目前的 YS CART %1$s 缺少放掉舊物流單、直接重新建立的功能檔案。收款與物流照常使用；請重新安裝 YS CART，補齊檔案後就能使用這個功能。', 'ys-cart-ecpay' ),
				$current
			);
		}

		return sprintf(
			/* translators: 1: required core version, 2: current core version */
			__( '這個版本的綠界外掛要搭配 YS CART %1$s 以上，目前是 %2$s。收款與物流照常使用，但不能放掉舊物流單直接重新建立；請到外掛頁把 YS CART 更新到 %1$s 以上。', 'ys-cart-ecpay' ),
			$required,
			$current
		);
	}

	public static function print_available(): bool {
		$handler = '\YangSheep\Ecommerce\Handlers\YSShippingHandler';
		try {
			if ( ! self::available() ) {
				return false;
			}
			$required = [
				[ self::PRINT_ADAPTER, 'contract', 0 ],
				[ self::PRINT_ADAPTER, 'facts', 1 ],
				[ self::PRINT_ADAPTER, 'context_facts', 2 ],
				[ self::PRINT_ADAPTER, 'payload_valid', 1 ],
				[ self::PRINT_ADAPTER, 'acquire_lease', 2 ],
				[ self::PRINT_ADAPTER, 'lease_matches', 4 ],
				[ self::PRINT_ADAPTER, 'close_lease', 3 ],
				[ $handler, 'with_print_job', 2 ],
				[ $handler, 'batch_print_labels', 1 ],
				[ '\YangSheep\Ecommerce\Admin\YSShippingPrint', 'render_verified_ecpay_handoff', 1 ],
			];
			foreach ( $required as $spec ) {
				if ( ! self::has_static( ...$spec ) ) {
					return false;
				}
			}
			return 'ys.shipping.ecpay_print:v1' === ( self::PRINT_ADAPTER )::contract();
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * 這張選店憑證能不能用在這次認領。
	 *
	 * - 較舊的核心：沒有訂單核對資料，維持原本的認領規則。
	 * - 結帳、訂閱的憑證只能用在結帳、訂閱；後台認領只收後台開的地圖。
	 * - 後台憑證記了訂單編號：必須就是這張訂單。
	 * - 後台憑證沒有訂單編號（開地圖時沒有帶）：只有這張訂單目前沒有要放掉的舊物流單時才收。
	 *   放掉舊單重建時一定要有訂單編號，否則為別張訂單選的門市會寫進這張。
	 */
	public static function admin_claim_matches( array $record, array $claim_context ): bool {
		if ( ! self::available() ) {
			return true;
		}
		$admin    = $claim_context['admin_store_context'] ?? null;
		$is_admin = 'admin' === ( $record['context'] ?? null );
		if ( ! $is_admin && null === $admin ) {
			return true;
		}
		$target = $claim_context['order_id'] ?? null;
		$class  = self::ADMIN_CONTEXT;
		if ( ! $is_admin || ! $admin instanceof $class || ! is_int( $target ) || $target <= 0 || ! $admin->matches( $target ) ) {
			return false;
		}
		$reader = self::READER;
		$bound  = $record['order_id'] ?? 0;
		if ( 0 !== $bound ) {
			return $reader::id( $bound ) === $target;
		}

		return self::order_has_nothing_to_replace( $target );
	}

	/** 這張訂單目前沒有可放掉的舊物流單。資料讀不到回 false。 */
	private static function order_has_nothing_to_replace( int $order_id ): bool {
		$db     = $GLOBALS['wpdb'] ?? null;
		$reader = self::READER;
		try {
			$scope = is_object( $db ) ? $reader::capture_scope( $db ) : null;
			return null !== $scope
				&& false !== $reader::barrier( $db, $scope, $order_id )
				&& null === $reader::expected_for_order( $db, $scope, $order_id )
				// expected_for_order() 讀取失敗也回 null，所以再確認一次資料讀得到、連線沒有換。
				&& is_array( $reader::rows( $db, $scope, 'shipping_labels', $order_id ) )
				&& is_array( $reader::rows( $db, $scope, 'shipping_label_attempts', $order_id ) )
				&& $reader::scope_matches( $db, $scope );
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** 列印表單綁定的物流單清單；產生表單與送出表單時各讀一次，兩次一樣才送。 */
	public static function print_bindings( object $db, array $scope, string $method_id, array $provider_ids ): array|false {
		if ( ! self::available() || [] === $provider_ids ) {
			return false;
		}
		$reader = self::READER;
		$items  = [];
		$seen   = [];
		try {
			foreach ( $provider_ids as $provider_id ) {
				if ( ! is_string( $provider_id ) || '' === $provider_id || isset( $seen[ $provider_id ] ) || ! $reader::scope_matches( $db, $scope ) ) {
					return false;
				}
				$seen[ $provider_id ] = true;
				$db->last_error       = '';
				$rows = $db->get_results( $db->prepare(
					'SELECT * FROM ' . $scope['table_prefix'] . YS_ECOMMERCE_TABLE_PREFIX . 'shipping_labels'
						. ' WHERE BINARY provider = %s AND BINARY shipping_method = %s AND BINARY provider_trade_no = %s',
					'ecpay',
					$method_id,
					$provider_id
				) );
				if ( ! is_array( $rows ) || 1 !== count( $rows ) || '' !== (string) $db->last_error || ! $reader::scope_matches( $db, $scope ) ) {
					return false;
				}
				$label    = $rows[0];
				$order_id = $reader::id( $label->order_id ?? null );
				$id       = $reader::id( $label->id ?? null );
				if ( null === $order_id || null === $id
					|| 'ecpay' !== ( $label->provider ?? null )
					|| $method_id !== ( $label->shipping_method ?? null )
					|| $provider_id !== ( $label->provider_trade_no ?? null )
					|| ! is_string( $label->merchant_trade_no ?? null ) || '' === $label->merchant_trade_no ) {
					return false;
				}
				$current = $reader::current_label( $db, $scope, $order_id );
				if ( ! is_object( $current ) || $id !== $reader::id( $current->id ?? null ) || ! $reader::scope_matches( $db, $scope ) ) {
					return false;
				}
				$items[] = [
					'label_id'          => $id,
					'order_id'          => $order_id,
					'provider'          => 'ecpay',
					'shipping_method'   => $method_id,
					'merchant_trade_no' => $label->merchant_trade_no,
					'provider_trade_no' => $provider_id,
				];
			}
			return $reader::scope_matches( $db, $scope )
				? [
					'version'   => 1,
					'method_id' => $method_id,
					'site'      => hash( 'sha256', 'ecpay-print-bindings:v1|' . $scope['database'] . '|' . $scope['table_prefix'] ),
					'labels'    => $items,
				]
				: false;
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	public static function print_binding_valid( mixed $binding, object $db, array $scope, string $method_id ): bool {
		if ( ! is_array( $binding ) || 1 !== ( $binding['version'] ?? null ) || $method_id !== ( $binding['method_id'] ?? null )
			|| ! is_array( $binding['labels'] ?? null ) || [] === $binding['labels'] ) {
			return false;
		}
		$ids = [];
		foreach ( $binding['labels'] as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['provider_trade_no'] ?? null ) ) {
				return false;
			}
			$ids[] = $item['provider_trade_no'];
		}
		return self::print_bindings( $db, $scope, $method_id, $ids ) === $binding;
	}

	private static function has_static( string $class, string $name, int $parameters ): bool {
		if ( ! class_exists( $class ) || ! method_exists( $class, $name ) ) {
			return false;
		}
		$method = new \ReflectionMethod( $class, $name );
		return $method->isPublic() && $method->isStatic() && $parameters === $method->getNumberOfParameters();
	}
}
