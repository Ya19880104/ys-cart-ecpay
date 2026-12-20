<?php
declare( strict_types=1 );

namespace YangSheep\Ecommerce\Services\Payment {
	final class YSPaymentMerchantTradeNo {
		public static array $result = [ 'state' => 'missing', 'order' => null ];
		public static array $calls = [];
		public static function find_issued_order( string $provider, string $reference ): array {
			self::$calls[] = [ $provider, $reference ];
			return self::$result;
		}
		public static function legacy_lookup_window_start(): string { return '2026-09-15 18:00:00'; }
		public static function issued( array $detail, string $provider, string $reference ): bool {
			return ( $detail['reserved_without_index'] ?? null ) === $reference;
		}
		public static function index_issued_reference( int $order_id, string $provider, string $reference ): bool { return true; }
	}
	final class YSPaymentAttempt {
		public const KEY = 'ys_payment_attempt';
		public const HISTORY_KEY = 'ys_payment_attempt_history';
		public static function current( array $detail ): array { return $detail[ self::KEY ] ?? []; }
	}
	final class YSPaymentDispatch {
		public static function operation_key( int $order_id, array $attempt ): string {
			return hash( 'sha256', $order_id . '|' . $attempt['generation'] . '|' . $attempt['nonce'] );
		}
	}
}
namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		public static array $rows = [];
		public static function find( int $id ): ?object { return self::$rows[ $id ] ?? null; }
		public static function forget( int $id ): void {}
	}
}
namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static array $errors = [];
		public static function warning( mixed ...$args ): void {}
		public static function error( mixed ...$args ): void { self::$errors[] = $args; }
	}
}
namespace YangSheep\YSCartEcpay\Support {
	final class ProviderMaintenanceLock {
		public static function reader_lease(): object { return (object) [ 'token' => 'fixture-lease' ]; }
		public static function reader_fence( string $token ): bool { return 'fixture-lease' === $token; }
	}
	final class Settings {
		public static function payment_credentials(): array {
			return [ 'merchant_id' => 'FIXTURE', 'hash_key' => 'fixture-key', 'hash_iv' => 'fixture-iv', 'test_mode' => false ];
		}
	}
	final class InboundVerification {
		public const INVALID = 'invalid';
		public static function rejection( mixed ...$args ): null { return null; }
	}
}
namespace {
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo as Core;
	use YangSheep\Ecommerce\Utils\YSLogger;
	use YangSheep\YSCartEcpay\Api\EcpayPaymentController;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentOrderLookup as Lookup;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;
	use YangSheep\YSCartEcpay\Support\Settings;

	final class WP_REST_Request {
		public function __construct( private array $fields ) {}
		public function get_body_params(): array { return $this->fields; }
	}

	final class FixtureResponse extends RuntimeException {
		public function __construct( public readonly int $status ) { parent::__construct(); }
	}

	function status_header( int $status ): never { throw new FixtureResponse( $status ); }
	function sanitize_text_field( string $text ): string { return trim( strip_tags( $text ) ); }

	define( 'ABSPATH', __DIR__ );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	$plugin_root = $argv[1] ?? dirname( __DIR__, 2 );
	require $plugin_root . '/src/Payment/EcpayPaymentAttempt.php';
	require $plugin_root . '/src/Payment/EcpayPaymentOrderLookup.php';
	require $plugin_root . '/src/Support/CheckMacValue.php';
	require $plugin_root . '/src/Support/EcpayAmount.php';
	require $plugin_root . '/src/Api/EcpayPaymentController.php';

	$wpdb = new class {
		public string $prefix = 'test_';
		public string $last_error = '';
		public bool $ready = true;
		public array $calls = [];
		public array $ids = [];
		public array $probes = [];
		public function get_var( string $sql ): ?string {
			$this->probes[] = $sql;
			return [] === YSOrder::$rows ? null : (string) max( array_keys( YSOrder::$rows ) );
		}
		public function prepare( string $sql, mixed ...$args ): string {
			$this->calls[] = [ $sql, $args ];
			return $sql;
		}
		public function get_col( string $sql ): array {
			$args = $this->calls[ array_key_last( $this->calls ) ][1];
			$bounds_position = substr_count( strstr( $sql, 'BETWEEN %d AND %d', true ) ?: '', '%s' );
			return array_values( array_filter( $this->ids, static function ( int $id ) use ( $sql, $args, $bounds_position ): bool {
				$row = YSOrder::$rows[ $id ];
				if ( ( $row->created_at ?? '' ) >= Core::legacy_lookup_window_start() ) {
					return true;
				}
				if ( ! str_contains( $sql, 'updated_at >= %s' ) || ( $row->updated_at ?? '' ) < Core::legacy_lookup_window_start() ) {
					return false;
				}
				return ! str_contains( $sql, 'BETWEEN %d AND %d' )
					|| ( $id >= $args[$bounds_position] && $id <= $args[$bounds_position + 1] );
			} ) );
		}
	};
	$failed = 0;
	$check = static function ( string $label, bool $passed ) use ( &$failed ): void {
		echo ( $passed ? 'PASS ' : 'FAIL ' ) . $label . "\n";
		$failed += (int) ! $passed;
	};
	$row = static fn( int $id, string $number, string $created_at = '2026-12-01 00:00:00', bool $retired = false ): object => (object) [
		'id' => $id, 'gateway_id' => 'ys_ec_ecpay_credit', 'created_at' => $created_at,
		'payment_detail' => json_encode( $retired
			? [ 'ys_payment_attempt_history' => [ [ 'fields' => [ 'ecpay_merchant_trade_no' => $number ] ] ] ]
			: [ 'ecpay_merchant_trade_no' => $number ] ),
	];
	$modern = $row( 1, 'EC123S1', '2025-10-15 00:00:00' );
	YSOrder::$rows[1] = $modern;
	$wpdb->ids = [ 1 ];
	Core::$result = [ 'state' => 'found', 'order' => $modern ];
	$check( 'Indexed issue is exact and has no JSON lookup or age cutoff.', $modern === Lookup::find( 'EC123S1' ) && [] === $wpdb->calls && [ [ 'ecpay', 'EC123S1' ] ] === Core::$calls );
	$check( 'Indexed hit still checks the expected payment identity.', null === Lookup::find( 'EC123S2' ) );
	Core::$result = [ 'state' => 'error', 'order' => null, 'error' => 'ambiguous_reference' ];
	$check( 'Core lookup error records an error and never falls back.', null === Lookup::find( 'EC123S1' ) && [] === $wpdb->calls && 1 === count( YSLogger::$errors ) );
	Core::$result = [ 'state' => 'missing', 'order' => null ];
	$check( 'Missing unified-format reference does not trigger a JSON query.', null === Lookup::find( 'EC123S1' ) && [] === $wpdb->calls );
	$id_number = 'YS8TABCD';
	YSOrder::$rows[8] = $row( 8, $id_number, '2025-10-15 00:00:00' );
	$check( 'A legacy embedded-ID reference uses only its exact order, without cutoff.', YSOrder::$rows[8] === Lookup::find( $id_number ) && [] === $wpdb->calls );
	$legacy = 'YS0123456789ABCDEF01';
	YSOrder::$rows[9] = $row( 9, $legacy, '2026-12-01 00:00:00', true );
	$wpdb->ids = [ 9 ];
	$check( 'Opaque legacy history within 90 days uses two disjoint indexed ranges and one duplicate guard.',
		YSOrder::$rows[9] === Lookup::find( $legacy )
		&& [ 'SELECT MAX(id) FROM test_ys_ec_orders FORCE INDEX (PRIMARY)' ] === $wpdb->probes
		&& str_contains( $wpdb->calls[0][0], 'FORCE INDEX (idx_created)' )
		&& str_contains( $wpdb->calls[0][0], 'FORCE INDEX (PRIMARY)' )
		&& str_contains( $wpdb->calls[0][0], 'created_at >= %s' )
		&& str_contains( $wpdb->calls[0][0], 'id BETWEEN %d AND %d AND created_at < %s AND updated_at >= %s' )
		&& str_contains( $wpdb->calls[0][0], 'UNION ALL' )
		&& ! str_contains( $wpdb->calls[0][0], 'created_at >= %s OR updated_at' )
		&& '2026-09-15 18:00:00' === $wpdb->calls[0][1][0]
		&& [ 1, 9 ] === array_slice( $wpdb->calls[0][1], 5, 2 )
		&& str_ends_with( trim( $wpdb->calls[0][0] ), 'LIMIT 2' ) );
	$check( 'Current-only inquiry rejects an archived reference.', null === Lookup::find( $legacy, false ) );
	YSOrder::$rows[9]->created_at = '2026-09-01 00:00:00';
	$check( 'Opaque legacy history beyond the fallback window is outside the lookup.', null === Lookup::find( $legacy ) );
	$attempt = static fn( string $number, string $started_at ): array => [ 'id' => $number, 'provider' => 'ecpay', 'started_at' => $started_at ];
	$other = 'YSABCDEF012345678901';
	$current = $row( 11, $legacy, '2025-10-15 00:00:00' );
	$current->updated_at = '2026-11-30 12:00:00';
	$current->payment_detail = json_encode( [
		'ecpay_merchant_trade_no' => $legacy,
		'ys_payment_attempt' => $attempt( $legacy, '2026-09-15 18:00:00' ),
	] );
	YSOrder::$rows[11] = $current;
	$wpdb->ids = [ 11 ];
	$check( 'A recently issued, unindexed opaque reference on an old order is found at the cutoff.', $current === Lookup::find( $legacy, false ) );
	YSOrder::$rows[20010] = $row( 20010, $other );
	$check( 'The first primary-key value inside the legacy span remains eligible.', $current === Lookup::find( $legacy, false ) );
	YSOrder::$rows[20011] = $row( 20011, $other );
	$check( 'A recent reattempt cannot widen the older-order primary-key span.', null === Lookup::find( $legacy, false ) );
	$callback = static function ( array $fields, string $handler = 'notify', bool $valid_signature = true ) use ( $legacy ): array {
		$credentials = Settings::payment_credentials();
		$payload = array_replace( [
			'MerchantID' => $credentials['merchant_id'], 'MerchantTradeNo' => $legacy,
			'TradeNo' => '2412010000000012', 'TradeAmt' => '419', 'RtnCode' => '1',
			'PaymentDate' => '2026/12/01 10:12:35', 'TradeDate' => '2026/11/30 12:00:00',
		], $fields );
		$payload['CheckMacValue'] = CheckMacValue::generate( $payload, $credentials['hash_key'], $credentials['hash_iv'] );
		if ( ! $valid_signature ) {
			$payload['TradeAmt'] = '420';
		}
		$error_count = count( YSLogger::$errors );
		try {
			( new EcpayPaymentController() )->{$handler}( new WP_REST_Request( $payload ) );
		} catch ( FixtureResponse $response ) {
			$errors = array_splice( YSLogger::$errors, $error_count );
			return [ $response->status, $errors ];
		}
		throw new LogicException( 'The callback must send an HTTP response.' );
	};
	[ $status, $errors ] = $callback( [] );
	$check( 'Verified payment outside both lookup ranges still returns 404 and leaves exactly one reconciliation error.',
		404 === $status && 1 === count( $errors ) && 'ecpay' === ( $errors[0][0] ?? null ) );
	$message = $errors[0][1] ?? '';
	$context = $errors[0][2] ?? [];
	$check( 'The visible reconciliation line identifies the payment and shows the next steps.',
		str_contains( $message, $legacy ) && str_contains( $message, '2412010000000012' )
		&& str_contains( $message, '419' ) && str_contains( $message, '2026/12/01 10:12:35' )
		&& str_contains( $message, '綠界後台' ) && str_contains( $message, '手動標記為已付款' )
		&& ! str_contains( $message, '可能' ) && ! str_contains( $message, '聯絡' ) );
	$check( 'The error context contains only the four reconciliation fields from the verified payment.',
		[
			'merchant_trade_no' => $legacy, 'trade_no' => '2412010000000012',
			'amount' => 419, 'payment_date' => '2026/12/01 10:12:35',
		] === $context );
	$check( 'An invalid signature does not leave a reconciliation error.', [ 400, [] ] === $callback( [], 'notify', false ) );
	$check( 'A signed failure or simulated success does not leave a reconciliation error.',
		[ 404, [] ] === $callback( [ 'RtnCode' => '0' ] ) && [ 404, [] ] === $callback( [ 'SimulatePaid' => '1' ] ) );
	$check( 'A verified payment-info notification still returns 404 without recording a paid transaction.',
		[ 404, [] ] === $callback( [ 'RtnCode' => '2' ], 'payment_info' ) );
	[ $missing_status, $missing_errors ] = $callback( [ 'PaymentDate' => '', 'TradeAmt' => '0' ] );
	$check( 'Missing payment time and invalid amount stay unknown and do not use the trade creation time.',
		404 === $missing_status && array_key_exists( 'amount', $missing_errors[0][2] ?? [] )
		&& null === $missing_errors[0][2]['amount'] && '' === ( $missing_errors[0][2]['payment_date'] ?? null )
		&& ! str_contains( $missing_errors[0][1], '2026/11/30 12:00:00' ) );
	unset( YSOrder::$rows[20010], YSOrder::$rows[20011] );
	$migrated = $attempt( '', '2026-11-30 12:00:00' ) + [ 'generation' => 2, 'nonce' => 'migration' ];
	$migrated_detail = [
		'ecpay_merchant_trade_no' => $legacy,
		'ys_payment_attempt' => $migrated,
		'ecpay_operation_key' => YSPaymentDispatch::operation_key( 11, $migrated ),
	];
	$current->payment_detail = json_encode( $migrated_detail );
	$check( 'An ID-less migrated attempt uses its time when the saved dispatch identity matches.', $current === Lookup::find( $legacy, false ) );
	$migrated_detail['ecpay_operation_key'] = YSPaymentDispatch::operation_key( 11, array_replace( $migrated, [ 'generation' => 1 ] ) );
	$current->payment_detail = json_encode( $migrated_detail );
	$check( 'An ID-less attempt cannot refresh a different dispatch identity.', null === Lookup::find( $legacy, false ) );

	$archived = $row( 12, $legacy, '2025-10-15 00:00:00' );
	$archived->updated_at = '2026-11-30 12:00:00';
	$archive_detail = static fn( array $matching_attempt, array $unrelated_attempt ): string => json_encode( [
		'ecpay_merchant_trade_no' => $other,
		'ys_payment_attempt' => $unrelated_attempt,
		'ys_payment_attempt_history' => [
			[ 'attempt' => $matching_attempt, 'fields' => [ 'ecpay_merchant_trade_no' => $legacy ] ],
			[ 'attempt' => $unrelated_attempt, 'fields' => [ 'ecpay_merchant_trade_no' => $other ] ],
		],
	] );
	$archived->payment_detail = $archive_detail( $attempt( $legacy, '2026-10-20 12:00:00' ), $attempt( $other, '2026-11-30 12:00:00' ) );
	YSOrder::$rows[12] = $archived;
	$wpdb->ids = [ 12 ];
	$check( 'An exact, recent archived attempt on an old order can receive a callback.', $archived === Lookup::find( $legacy ) );
	$check( 'A dated archived attempt stays ineligible for current-only discovery.', null === Lookup::find( $legacy, false ) );

	$archived->payment_detail = $archive_detail( $attempt( $legacy, '2026-09-15 17:59:59' ), $attempt( $other, '2026-11-30 12:00:00' ) );
	$check( 'Recent callbacks, updates and other attempts cannot refresh an expired matched attempt.', null === Lookup::find( $legacy ) );
	$archived->created_at = '2026-09-15 18:00:00';
	$check( 'A stored attempt date even before the order date controls the cutoff.', null === Lookup::find( $legacy ) );
	$archived->created_at = '2025-10-15 00:00:00';
	$archived->payment_detail = $archive_detail( $attempt( $other, '2026-11-30 12:00:00' ), $attempt( $other, '2026-11-30 12:00:00' ) );
	$check( 'A history entry with the reference alias and a different attempt ID does not lend its date.', null === Lookup::find( $legacy ) );

	YSOrder::$rows[9]->created_at = '2026-12-01 00:00:00';
	YSOrder::$rows[10] = $row( 10, $legacy );
	$wpdb->ids = [ 9, 10 ];
	$check( 'Two opaque historical hits record an error and do not pick a row.', null === Lookup::find( $legacy ) && 2 === count( YSLogger::$errors ) );
	$current->payment_detail = json_encode( [
		'ecpay_merchant_trade_no' => $legacy,
		'ys_payment_attempt' => $attempt( $legacy, '2026-11-30 12:00:00' ),
	] );
	$wpdb->ids = [ 10, 11 ];
	$check( 'Hits in separate indexed ranges also record a duplicate and return no order.',
		null === Lookup::find( $legacy ) && 3 === count( YSLogger::$errors )
		&& 'ambiguous_reference' === ( YSLogger::$errors[2][2]['reason'] ?? null ) );
	$wpdb->ids = [ 9 ];
	YSOrder::$rows[9]->payment_detail = json_encode( [ 'ecpay_merchant_trade_no' => $legacy, 'reserved_without_index' => $legacy ] );
	$check( 'A new reservation missing its index cannot be accepted as legacy.', null === Lookup::find( $legacy ) && 4 === count( YSLogger::$errors ) );
	$settings = file_get_contents( $plugin_root . '/src/Admin/EcpaySettings.php' );
	$check( 'Unsupported core uses a single muted compatibility line.',
		1 === substr_count( $settings, '編號統一需要核心 3.0.6，目前沿用舊格式。' )
			&& str_contains( $settings, "if ( ! is_callable( [ YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] ) ) {" )
			&& str_contains( $settings, "YSAdminTextPartial::render( [ 'text' => \$text, 'tag' => 'p', 'tone' => 'muted' ] );" ) );
	$wpdb->calls = [];
	$wpdb->ids = [];
	YSOrder::$rows = [];
	$check( 'An empty order table stops at the primary-index probe.', null === Lookup::find( $legacy ) && [] === $wpdb->calls );
	exit( $failed > 0 ? 1 : 0 );
}
