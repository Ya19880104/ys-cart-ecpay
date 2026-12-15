<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Payment;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Database\YSDatabase;
use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Checkout\YSCheckoutTransactionFence;
use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcileResult;
use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface;
use YangSheep\Ecommerce\Services\Payment\YSSubscriptionRenewalPaymentCoordinator;
use YangSheep\Ecommerce\Services\Payment\YSRenewalReconciliationClaim;

/** Query-only renewal recovery bound to the original provider claim. */
final class EcpayRenewalAdminResolution {

	public const KEY = '_ys_ecpay_renewal_admin';
	private const SCALARS = [ 'paid_at', 'refunded_amount', 'gateway_trade_no', 'gateway_id', 'payment_method', 'currency', 'subscription_period_key' ];

	/** The caller supplies its server-authenticated actor; the admin adapter also enforces capability and nonce. */
	public static function inspect( object $order, int $actor ): array {
		if ( ! self::core_ready() ) { return [ 'eligible' => false, 'reason' => '目前的 YS CART 版本沒有續扣查詢補記的功能，請先更新 YS CART。', 'view_token' => '' ]; }
		$shape = self::shape( $order );
		if ( $actor <= 0 || null === $shape ) {
			return [ 'eligible' => false, 'reason' => '這張訂單沒有完整的綠界續扣紀錄，不能從這裡查詢補記。請到綠界後台核對這筆扣款。', 'view_token' => '' ];
		}
		return [ 'eligible' => true, 'reason' => '', 'view_token' => self::view_token( $order ) ];
	}

	/** Query reservation invalidates every earlier unpaid proof before provider I/O. */
	public static function query( int $id, int $actor, string $view_token, ?YSPaymentReconcilerInterface $reconciler = null, ?callable $record = null ): array {
		if ( ! self::core_ready() ) { return self::result( false, 'ecpay_renewal_core_unavailable', '目前的 YS CART 版本沒有續扣查詢補記的功能，這次沒有查詢綠界，訂單沒有變更。請先更新 YS CART。' ); }
		$order = self::fresh( $id );
		$shape = is_object( $order ) ? self::shape( $order ) : null;
		if ( $actor <= 0 || null === $shape || ! self::token_matches( $order, $view_token ) ) {
			return self::result( false, 'ecpay_renewal_changed', '訂單或扣款資料已變更，請重新開啟訂單頁核對後再查詢。' );
		}
		// 只保留 HTTP 前已驗證的原值；交接窗不得再讀新 claim 取代它。
		$frozen_order = clone $order;
		$session = self::idle_session();
		if ( null === $session ) { return self::result( false, 'ecpay_renewal_session_not_idle', '查詢前的資料庫連線檢查沒有通過，這次沒有查詢綠界，訂單沒有變更。請重新整理訂單頁後再查詢一次，或到綠界後台核對這筆扣款。' ); }
		$previous = $shape['detail'][ self::KEY ] ?? null;
		$generation = is_array( $previous ) ? $previous['generation'] : 0;
		if ( $generation >= PHP_INT_MAX ) { return self::result( false, 'ecpay_renewal_query_exhausted', '這張訂單的查詢次數已達上限，這次沒有查詢綠界，訂單沒有變更。請到綠界後台核對這筆扣款。' ); }
		try { $query_id = bin2hex( random_bytes( 16 ) ); }
		catch ( \Throwable $error ) { unset( $error ); return self::result( false, 'ecpay_renewal_query_unavailable', '這次沒有產生查詢編號，沒有查詢綠界，訂單沒有變更。請重新整理訂單頁後再查詢一次。' ); }
		$receipt = [ 'schema' => 1, 'generation' => $generation + 1, 'query_id' => $query_id, 'actor_id' => $actor,
			'state' => 'querying', 'business_digest' => $shape['business_digest'], 'claim_digest' => $shape['claim_digest'] ];
		$next = $shape['detail']; $next[ self::KEY ] = $receipt;
		if ( ! self::write( $order, $next ) ) {
			return self::result( false, 'ecpay_renewal_query_lost', '查詢前訂單資料已變更，或沒有收到查詢記錄寫入完成的回覆，這次沒有查詢綠界。請重新整理訂單頁後再查詢一次。' );
		}
		$reserved = self::fresh( $id );
		$reserved_shape = is_object( $reserved ) ? self::shape( $reserved ) : null;
		if ( ! self::same_reservation( $reserved_shape, $receipt ) || ! self::idle_matches( $session ) ) {
			return self::result( false, 'ecpay_renewal_query_superseded', '查詢記錄有變更，或資料庫連線有變動，這次沒有查詢綠界。請重新整理訂單頁後再查詢一次。' );
		}
		$reconciler = $reconciler ?? ( 'ys_ec_ecpay_ecpg_credit' === $shape['gateway_id'] ? new EcpgPaymentReconciler() : new EcpayPaymentReconciler() );
		$answer = null; $observation = [];
		try {
			if ( $reconciler->supports( $reserved ) ) {
				$answer = $reconciler->reconcile( $reserved );
				$observation = method_exists( $reconciler, 'get_observation' ) ? $reconciler->get_observation() : [];
			}
		} catch ( \Throwable $error ) { unset( $error ); }
		$fresh = self::fresh( $id );
		$fresh_shape = is_object( $fresh ) ? self::shape( $fresh ) : null;
		if ( ! self::same_reservation( $fresh_shape, $receipt ) || ! self::idle_matches( $session ) ) {
			return self::result( false, 'ecpay_renewal_query_superseded', '查詢期間訂單有變更、有另一次查詢，或資料庫連線有變動，這次查到的結果沒有採用，也沒有補記付款。請重新整理訂單頁後再查詢一次。' );
		}
		$action = $answer instanceof YSPaymentReconcileResult ? $answer->get_action() : '';
		$verified = self::observation_matches( $observation, $fresh_shape );
		$unpaid = $verified && 'unpaid' === ( $observation['kind'] ?? null ) && '0' === ( $observation['trade_status'] ?? null )
			&& in_array( $action, [ YSPaymentReconcileResult::ACTION_HOLD, YSPaymentReconcileResult::ACTION_OFFLINE_PENDING ], true );
		$paid = $verified && 'answer' === ( $observation['kind'] ?? null ) && '1' === ( $observation['trade_status'] ?? null )
			&& YSPaymentReconcileResult::ACTION_PAID === $action;
		$dto = $answer instanceof YSPaymentReconcileResult ? $answer->get_detail() : null;
		if ( $paid && ( ! $dto instanceof YSPaymentDetailDTO || '' === trim( $dto->get_gateway_trade_no() )
			|| $shape['merchant_trade_no'] !== $dto->get_mer_trade_no()
			|| $shape['amount'] * 100 !== YSPaymentDispatch::checkout_minor_units( $dto->get( 'paid_amount', null ) ) ) ) { $paid = false; }
		$finished = $receipt;
		$finished['state'] = $unpaid ? 'unpaid' : ( $paid ? 'paid' : 'unknown' );
		// Store only bounded public query facts, never raw provider payloads or credentials.
		$finished['trade_status'] = $unpaid ? '0' : ( $paid ? '1' : '' );
		$finished['queried_at'] = current_time( 'mysql' );
		$expected_claim = null;
		if ( $paid ) {
			$expected_claim = self::paid_claim( $frozen_order, $shape, $finished );
			if ( null === $expected_claim ) {
				return self::result( false, 'ecpay_renewal_claim_unavailable', '綠界確認這筆扣款已付款，但補記要用的扣款資料沒有建立成功，這次沒有補記付款，也沒有重新扣款。請不要再次扣款，請到綠界後台核對這筆扣款。' );
			}
		}
		$next = $fresh_shape['detail']; $next[ self::KEY ] = $finished;
		if ( ! self::write( $fresh, $next ) ) {
			return self::result( false, 'ecpay_renewal_query_finish_lost', '查詢之後，沒有收到查詢記錄寫入完成的回覆，這次沒有補記付款，也沒有重新扣款。請重新整理訂單頁後再查詢一次。' );
		}
		if ( $unpaid ) { return self::result( true, 'ecpay_renewal_unpaid_confirmed', '綠界這次查詢明確回報尚未付款；訂單付款狀態未變，系統不會再次扣款。' ); }
		if ( ! $paid ) { return self::result( false, 'ecpay_renewal_query_unconfirmed', '這次查詢沒有得到這筆扣款的付款結果，沒有補記付款，也沒有重新扣款。請到綠界後台核對這筆扣款，核對完成前請不要再次扣款。' ); }
		$record = $record ?? static fn ( ...$args ): array => YSSubscriptionRenewalPaymentCoordinator::reconcile_confirmed_success( ...$args );
		try {
			$recorded = $record( $id, $dto, $shape['gateway_id'], $shape['period_key'], $shape['merchant_trade_no'], $dto->get_gateway_trade_no(), $dto->get( 'paid_amount', null ), 'ecpay_admin:' . $actor, $expected_claim );
		} catch ( \Throwable $error ) { unset( $error ); $recorded = []; }
		if ( ! is_array( $recorded ) || true !== ( $recorded['success'] ?? false ) ) {
			return self::result( false, 'ecpay_renewal_paid_not_recorded', '綠界確認這筆扣款已付款，但沒有收到 YS CART 補記完成的回覆。這次沒有重新扣款，請不要再次扣款。請重新整理訂單頁，核對這張訂單的付款狀態。' );
		}
		return self::result( true, 'ecpay_renewal_paid_recorded', '綠界確認這筆扣款已付款，已經補記到這張訂單。' );
	}

	/** 從 HTTP 前原像與本次本地組成的已付查詢收據建立唯一不可變 claim。 */
	private static function paid_claim( object $frozen_order, array $shape, array $finished ): ?YSRenewalReconciliationClaim {
		try {
			$expected = clone $frozen_order;
			$detail = $shape['detail'];
			$detail[ self::KEY ] = $finished;
			$expected->payment_detail = json_encode( $detail, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
			// 每個原業務明細鍵皆作具型別 JSON 前像；收據只用本次原 reservation 生成的值。
			return YSRenewalReconciliationClaim::capture( $expected, $detail );
		} catch ( \Throwable $error ) { unset( $error ); return null; }
	}

	private static function shape( object $order ): ?array {
		foreach ( array_merge( [ 'id', 'status', 'payment_detail', 'total' ], self::SCALARS ) as $field ) { if ( ! property_exists( $order, $field ) ) { return null; } }
		if ( (int) $order->id <= 0 || 'pending' !== $order->status || ! is_string( $order->payment_detail ) || ! is_string( $order->total )
			|| 'TWD' !== $order->currency || null !== $order->paid_at ) { return null; }
		foreach ( self::SCALARS as $field ) { if ( null !== $order->{$field} && ! is_string( $order->{$field} ) ) { return null; } }
		$detail = json_decode( $order->payment_detail, true );
		if ( ! is_array( $detail ) || array_is_list( $detail ) || 'subscription_renewal' !== ( $detail['type'] ?? null )
			|| ! is_int( $detail['subscription_id'] ?? null ) || $detail['subscription_id'] <= 0
			|| 0 !== YSPaymentDispatch::checkout_minor_units( $order->refunded_amount ) ) { return null; }
		$gateway = $order->gateway_id; $period = $order->subscription_period_key;
		if ( 'ys_ec_ecpay_ecpg_credit' !== $gateway || $order->payment_method !== $gateway
			|| ! is_string( $period ) || '' === $period || strlen( $period ) > 100 || $period !== ( $detail['period_key'] ?? null )
			|| $period !== ( $detail['renewal_period_key'] ?? null ) || $gateway !== ( $detail['renewal_gateway_id'] ?? null )
			|| ! in_array( YSPaymentDispatch::state( $detail ), [ YSPaymentDispatch::STATE_INDETERMINATE, YSPaymentDispatch::STATE_SUBMITTED ], true ) ) { return null; }
		$merchant = $detail['ecpay_merchant_id'] ?? null; $environment = $detail['ecpay_environment'] ?? null;
		$mtn = $detail['mer_trade_no'] ?? null; $amount = $detail['ecpay_charged_amount'] ?? null;
		if ( ! is_string( $merchant ) || '' === $merchant || strlen( $merchant ) > 40 || ! in_array( $environment, [ 'stage', 'live' ], true )
			|| ! is_string( $mtn ) || 1 !== preg_match( '/^[A-Za-z0-9]{1,20}$/D', $mtn )
			|| ! is_int( $amount ) || $amount <= 0 || $amount > intdiv( PHP_INT_MAX, 100 )
			|| $amount * 100 !== YSPaymentDispatch::checkout_minor_units( $order->total ) || $amount * 100 !== ( $detail['renewal_total_minor'] ?? null ) ) { return null; }
		$claim = EcpayPaymentAttempt::callback_claim( $order, $detail, $mtn, $amount, $merchant, $environment );
		if ( ! is_array( $claim ) || 'modern' !== ( $claim['mode'] ?? null ) || ! YSPaymentDispatch::has_provider_submission( $detail, (int) $order->id ) ) { return null; }
		if ( array_key_exists( self::KEY, $detail ) && ! self::receipt_valid( $detail[ self::KEY ] ) ) { return null; }
		$business = $detail; unset( $business[ self::KEY ] );
		$projection = [ 'id' => (int) $order->id, 'status' => $order->status, 'total' => $order->total, 'detail' => $business ];
		foreach ( self::SCALARS as $field ) { $projection[ $field ] = $order->{$field}; }
		$business_digest = self::digest( $projection ); $claim_digest = self::digest( $claim );
		if ( '' === $business_digest || '' === $claim_digest ) { return null; }
		return [ 'detail' => $detail, 'gateway_id' => $gateway, 'period_key' => $period, 'amount' => $amount,
			'merchant_id' => $merchant, 'environment' => $environment, 'merchant_trade_no' => $mtn,
			'business_digest' => $business_digest, 'claim_digest' => $claim_digest ];
	}

	private static function receipt_valid( mixed $receipt ): bool {
		return is_array( $receipt ) && ! array_is_list( $receipt ) && 1 === ( $receipt['schema'] ?? null )
			&& is_int( $receipt['generation'] ?? null ) && $receipt['generation'] > 0 && is_int( $receipt['actor_id'] ?? null ) && $receipt['actor_id'] > 0
			&& self::hex( $receipt['query_id'] ?? null, 32 ) && self::hex( $receipt['business_digest'] ?? null, 64 ) && self::hex( $receipt['claim_digest'] ?? null, 64 )
			&& in_array( $receipt['state'] ?? null, [ 'querying', 'unpaid', 'paid', 'unknown' ], true );
	}

	private static function same_reservation( ?array $shape, array $receipt ): bool {
		$current = null === $shape ? null : ( $shape['detail'][ self::KEY ] ?? null );
		// MySQL JSON may reorder object keys. Preserve exact keys, values and types while
		// accepting that physical object order; arrays retain their original order.
		return is_array( $current ) && '' !== self::digest( $current ) && self::digest( $current ) === self::digest( $receipt ) && hash_equals( $shape['business_digest'], $receipt['business_digest'] )
			&& hash_equals( $shape['claim_digest'], $receipt['claim_digest'] );
	}

	private static function observation_matches( mixed $value, array $shape ): bool {
		return is_array( $value ) && true === ( $value['queried'] ?? null ) && 'ecpay' === ( $value['provider'] ?? null )
			&& true === ( $value['identity_verified'] ?? null ) && true === ( $value['amount_verified'] ?? null )
			&& $shape['merchant_id'] === ( $value['merchant_id'] ?? null ) && $shape['merchant_trade_no'] === ( $value['merchant_trade_no'] ?? null )
			&& $shape['amount'] === ( $value['charged_amount'] ?? null ) && is_array( $value['credential_context'] ?? null )
			&& $shape['merchant_id'] === ( $value['credential_context']['merchant_id'] ?? null )
			&& $shape['environment'] === ( $value['credential_context']['environment'] ?? null );
	}

	private static function fresh( int $id ): ?object {
		if ( $id <= 0 ) { return null; }
		YSOrder::forget( $id );
		$order = YSOrder::find( $id );
		return is_object( $order ) ? $order : null;
	}

	private static function write( object $order, array $detail ): bool {
		try {
			$encoded = json_encode( $detail, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
			$scalars = []; foreach ( self::SCALARS as $field ) { $scalars[ $field ] = $order->{$field}; }
			return YSOrder::TRANSITION_WON === YSOrder::transition_with_detail( (int) $order->id, $order->status, 'pending', $order->payment_detail, $encoded, [], $order->total, $scalars );
		} catch ( \Throwable $error ) { unset( $error ); return false; }
	}

	/** No START/COMMIT/ROLLBACK: reject an outer transaction before any reservation or HTTP. */
	private static function idle_session(): ?array {
		try {
			$db = YSDatabase::wpdb();
			if ( ! YSCheckoutTransactionFence::mysql8_idle_transaction_probe( $db ) || ! method_exists( $db, 'get_row' ) ) { return null; }
			$db->last_error = '';
			$row = $db->get_row( '/* ys_ecpay_admin_idle */ SELECT @@SESSION.autocommit AS autocommit_mode, CAST(CONNECTION_ID() AS CHAR) AS cid, DATABASE() AS dbname' );
			if ( '' !== (string) $db->last_error || ! is_object( $row ) || '1' !== (string) ( $row->autocommit_mode ?? '' )
				|| ! is_string( $row->cid ?? null ) || '' === $row->cid || ! is_string( $row->dbname ?? null ) || '' === $row->dbname
				|| ! is_string( $db->prefix ?? null ) || '' === $db->prefix || YSDatabase::wpdb() !== $db ) { return null; }
			return [ 'db' => $db, 'cid' => $row->cid, 'dbname' => $row->dbname, 'prefix' => $db->prefix ];
		} catch ( \Throwable $error ) { unset( $error ); return null; }
	}

	private static function idle_matches( array $expected ): bool {
		$current = self::idle_session();
		return null !== $current && $current === $expected;
	}

	private static function token_matches( object $order, string $token ): bool { return self::hex( $token, 64 ) && hash_equals( self::view_token( $order ), $token ); }
	private static function view_token( object $order ): string {
		$values = []; foreach ( array_merge( [ 'id', 'status', 'payment_detail', 'total' ], self::SCALARS ) as $field ) { $values[ $field ] = $order->{$field}; }
		return self::digest( $values );
	}
	private static function digest( array $values ): string {
		$sort = static function ( mixed $value ) use ( &$sort ): mixed { if ( ! is_array( $value ) ) { return $value; } if ( ! array_is_list( $value ) ) { ksort( $value, SORT_STRING ); } return array_map( $sort, $value ); };
		try { return hash( 'sha256', json_encode( $sort( $values ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION ) ); }
		catch ( \JsonException $error ) { unset( $error ); return ''; }
	}
	/** Gate this feature only; older supported Core versions keep every existing addon path. */
	private static function core_ready(): bool {
		foreach ( [ [ YSOrder::class, 'find' ], [ YSOrder::class, 'forget' ], [ YSOrder::class, 'transition_with_detail' ],
			[ YSDatabase::class, 'wpdb' ], [ YSCheckoutTransactionFence::class, 'mysql8_idle_transaction_probe' ],
			[ YSPaymentDispatch::class, 'state' ], [ YSPaymentDispatch::class, 'checkout_minor_units' ], [ YSPaymentDispatch::class, 'has_provider_submission' ],
			[ YSPaymentAttempt::class, 'current' ], [ EcpayPaymentAttempt::class, 'callback_claim' ],
			[ YSPaymentReconcileResult::class, 'get_action' ], [ YSPaymentReconcileResult::class, 'get_detail' ],
			[ YSSubscriptionRenewalPaymentCoordinator::class, 'reconcile_confirmed_success' ] ] as [ $class, $method ] ) {
			if ( ! class_exists( $class ) || ! method_exists( $class, $method ) ) { return false; }
		}
		if ( ! class_exists( YSRenewalReconciliationClaim::class ) || ! is_callable( [ YSRenewalReconciliationClaim::class, 'capture' ] )
			|| ! defined( YSSubscriptionRenewalPaymentCoordinator::class . '::RECONCILE_EXPECTED_CLAIM_VERSION' ) ) { return false; }
		$version = constant( YSSubscriptionRenewalPaymentCoordinator::class . '::RECONCILE_EXPECTED_CLAIM_VERSION' );
		if ( ! is_int( $version ) || $version < 1 ) { return false; }
		try {
			$reconcile = new \ReflectionMethod( YSSubscriptionRenewalPaymentCoordinator::class, 'reconcile_confirmed_success' );
			$arguments = $reconcile->getParameters();
			if ( ! $reconcile->isPublic() || ! $reconcile->isStatic() || count( $arguments ) < 9
				|| 'expected_claim' !== $arguments[8]->getName() || ! $arguments[8]->isOptional() ) { return false; }
			$type = $arguments[8]->getType();
			if ( ! $type instanceof \ReflectionNamedType || $type->getName() !== YSRenewalReconciliationClaim::class || ! $type->allowsNull() ) { return false; }
			$method = new \ReflectionMethod( YSOrder::class, 'transition_with_detail' ); $parameters = $method->getParameters();
			return $method->isPublic() && $method->isStatic() && count( $parameters ) >= 8 && 'expected_column_values' === $parameters[7]->getName();
		} catch ( \ReflectionException $error ) { unset( $error ); return false; }
	}
	private static function hex( mixed $value, int $length ): bool { return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{' . $length . '}$/D', $value ); }
	private static function result( bool $ok, string $code, string $message ): array { return [ 'ok' => $ok, 'code' => $code, 'message' => $message ]; }
}
