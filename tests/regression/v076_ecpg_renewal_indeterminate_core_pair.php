<?php
/**
 * v076 — 續扣「綠界回結果不明」：production 閘道＋YS_CORE_ROOT 的 production 續約 coordinator 配對（0.5.14）
 *
 * 0.5.14 3D 回應修正 續三 P3-5（裁定級代審 3D 複核紀錄）：
 * v057 D27 只證明閘道對「RtnCode≠1＋非空 ThreeDURL」回 indeterminate=true、只送一次；核心收到之後
 * 「不標失敗、下一次 reserve 被擋」原本只靠核心自己的測試，兩邊沒有配對。本檔把兩邊接起來跑一格：
 *
 *   真的（production）：
 *     核心（全部從 YS_CORE_ROOT 載入）YSSubscriptionRenewalPaymentCoordinator、YSPaymentDispatch、YSPaymentAttempt、
 *     YSPaymentDetailStore、YSPaymentDetailResult、YSPaymentEffects、YSSubscriptionGatewayCapability 與三個閘道介面；
 *     本外掛 EcpayEcpgCreditGateway、EcpgClient（post() 的送出順序與 classify_response() 都是真的）、EcpgAesCodec、
 *     EcpgOrderContext、EcpayPaymentAttempt、OrderPaymentDetail。
 *   替身：
 *     wpdb（fixtures/payment_detail_wpdb_adapter.php，與 v063 同一份；status 與純量欄的 CAS 照 v063 AttemptSeamWpdb）、
 *     YSOrder（讀寫同一個 wpdb 替身；transition_with_detail 的 CAS 形狀照核心 tests/regression/
 *     v26000_subscription_renewal_payment_dispatch_behavior.php 的 YSOrder 替身）、YSSubscription、YSCreditCard、
 *     YSSavedCardChargePolicy、YSLogger、YSPaymentDetailDTO、YSPaymentLifecycleService（只記呼叫、不寫入）、
 *     YSSubscriptionPaidPeriodGuard（無重疊）、YSRenewalStockReservation（已占用）、Settings／ProviderMaintenanceLock
 *     （夾具值，不是任何商店的憑證）、WordPress HTTP（wp_remote_post 解開實際送出的 Data，回綠界「需 3D」的形狀；
 *     不碰網路）。
 *
 * 期望值手寫。「下一次」指同一張續訂單再被驅動一次（cron 下一輪或 dunning 重試）：coordinator 的 reserve()
 * 在核心 :1269 被 blocks_new_operation() 擋下；新帳期的訂單由呼叫端（handler）處理，不在 coordinator 範圍
 * （核心 :43-45）。
 *
 * Run: YS_CORE_ROOT=<Core 樹> php tests/regression/v076_ecpg_renewal_indeterminate_core_pair.php
 */

declare(strict_types=1);

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}
	if ( ! defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) ) {
		define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	}
	define( 'V076_THREE_D_URL', 'https://ecpg-stage.ecpay.com.tw/Fixture/ThreeD/Authorize' );

	function __( $text, $domain = '' ) { unset( $domain ); return $text; }
	function wp_json_encode( $value ) { return json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }
	function current_time( string $type ): string { return 'mysql' === $type ? '2026-11-21 12:00:00' : '2026/11/21 12:00:00'; }
	function rest_url( string $path = '' ): string { return 'https://shop.invalid/wp-json/' . ltrim( $path, '/' ); }
	function home_url( string $path = '' ): string { return 'https://shop.invalid' . $path; }
	function add_query_arg( array $args, string $url ): string { return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args ); }
	function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }

	final class WP_Error {
		public function __construct( private string $message ) {}
		public function get_error_message(): string { return $this->message; }
	}
	function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }
	function wp_remote_retrieve_response_code( $response ): int { return (int) ( $response['code'] ?? 0 ); }
	function wp_remote_retrieve_body( $response ): string { return (string) ( $response['body'] ?? '' ); }

	$GLOBALS['v076_requests']      = [];
	$GLOBALS['v076_payloads']      = [];
	$GLOBALS['v076_state_at_send'] = [];
	$GLOBALS['v076_reference_at_send'] = [];

	/**
	 * 綠界替身：解開 production EcpgClient 實際送出的 Data，記下送出當下的 dispatch 狀態，
	 * 回「需 3D 驗證」的回應（RtnCode 0＋非空 ThreeDURL；guide 02-payment-ecpg.md:870-871、15-troubleshooting.md:455）。
	 */
	function wp_remote_post( string $url, array $args ) {
		$credentials = \YangSheep\YSCartEcpay\Support\Settings::$credentials;
		$sent        = json_decode( (string) ( $args['body'] ?? '' ), true );
		$payload     = is_array( $sent ) && is_string( $sent['Data'] ?? null )
			? \YangSheep\YSCartEcpay\Ecpg\EcpgAesCodec::decrypt( $sent['Data'], $credentials['hash_key'], $credentials['hash_iv'] )
			: null;
		$stored      = json_decode( (string) ( $GLOBALS['wpdb']->value ?? '' ), true );
		$GLOBALS['v076_requests'][]      = [ 'url' => $url, 'args' => $args ];
		$GLOBALS['v076_payloads'][]      = $payload;
		$GLOBALS['v076_state_at_send'][] = is_array( $stored ) ? ( $stored['ys_payment_dispatch']['state'] ?? null ) : null;
		$GLOBALS['v076_reference_at_send'][] = $GLOBALS['wpdb']->reference;
		$data = [
			'RtnCode'    => 0,
			'RtnMsg'     => '請進行 3D 驗證',
			'PlatformID' => '',
			'MerchantID' => $credentials['merchant_id'],
			'OrderInfo'  => [ 'MerchantTradeNo' => is_array( $payload ) ? (string) ( $payload['OrderInfo']['MerchantTradeNo'] ?? '' ) : '' ],
			'ThreeDInfo' => [ 'ThreeDURL' => V076_THREE_D_URL ],
		];
		$outer = [
			'MerchantID' => $credentials['merchant_id'],
			'RpHeader'   => [ 'Timestamp' => 1795262400 ],
			'TransCode'  => 1,
			'TransMsg'   => 'Success',
			'Data'       => \YangSheep\YSCartEcpay\Ecpg\EcpgAesCodec::encrypt( $data, $credentials['hash_key'], $credentials['hash_iv'] ),
		];
		return [ 'code' => 200, 'body' => json_encode( $outer ) ];
	}

	require_once __DIR__ . '/fixtures/payment_detail_wpdb_adapter.php';

	/** v063 AttemptSeamWpdb 的同形副本（多一欄 subscription_period_key）：status 與純量欄當 CAS 前像，成功後回寫 SET 的純量欄。 */
	final class V076RenewalWpdb extends PaymentDetailWpdbAdapter {
		private const SCALARS = [ 'gateway_id', 'payment_method', 'gateway_trade_no', 'currency', 'subscription_period_key', 'order_number' ];

		public string $reference = '';
		public bool $reference_writable = true;
		public int $reference_write_attempts = 0;

		public function get_results( string $sql ): array {
			// 核心比對位元組的寫法有兩種：早期的 BINARY 'x'，與現在的 CAST('x' AS BINARY)。
			if ( ! preg_match( "/FROM wp_ys_ec_order_payment_reference_index .*r\.provider = (?:BINARY 'ecpay'|CAST\('ecpay' AS BINARY\)) AND r\.reference = (?|BINARY '([A-Za-z0-9]+)'|CAST\('([A-Za-z0-9]+)' AS BINARY\)) LIMIT 2/s", $sql, $match ) ) {
				throw new \RuntimeException( 'Expected indexed reference lookup.' );
			}
			return $match[1] === $this->reference ? [ (object) ( [ 'id' => 501, 'payment_detail' => $this->value ] + $this->columns ) ] : [];
		}

		public function query( string $sql ): int|false {
			if ( preg_match( "/INSERT INTO wp_ys_ec_order_payment_reference_index .*SELECT 'ecpay', '([A-Za-z0-9]+)', id .*WHERE id = 501/s", $sql, $index ) ) {
				++$this->reference_write_attempts;
				if ( ! $this->reference_writable ) {
					$this->last_error = 'fixture reference index failure';
					return false;
				}
				$detail = json_decode( (string) $this->value, true );
				if ( ! \YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo::issued( $detail, 'ecpay', $index[1] ) ) {
					return 0;
				}
				$this->reference = $index[1];
				return 1;
			}
			if ( preg_match( "/AND\\s+(?:BINARY\\s+)?status\\s*=\\s*(?:BINARY\\s+)?'([^']*)'/i", $sql, $status )
				&& $status[1] !== (string) ( $this->columns['status'] ?? '' ) ) {
				return 0;
			}
			foreach ( self::SCALARS as $column ) {
				$current = $this->columns[ $column ] ?? null;
				if ( str_contains( $sql, "{$column} IS NULL" ) ) {
					if ( null !== $current ) { return 0; }
					continue;
				}
				if ( preg_match( "/AND BINARY {$column} = BINARY '((?:''|[^'])*)'/", $sql, $match )
					&& str_replace( "''", "'", $match[1] ) !== (string) $current ) {
					return 0;
				}
			}
			$current_total = $this->columns['total'] ?? null;
			if ( str_contains( $sql, 'total IS NULL' ) ) {
				if ( null !== $current_total ) { return 0; }
			} elseif ( preg_match( "/AND total = '((?:''|[^'])*)'/", $sql, $match )
				&& str_replace( "''", "'", $match[1] ) !== (string) $current_total ) {
				return 0;
			}

			$result = parent::query( $sql );
			if ( 1 !== $result ) { return $result; }
			foreach ( self::SCALARS as $column ) {
				if ( preg_match( "/(?:SET|,) {$column} = '((?:''|[^'])*)'(?:,| WHERE)/s", $sql, $match ) ) {
					$this->columns[ $column ] = str_replace( "''", "'", $match[1] );
				}
			}
			return $result;
		}
	}
}

namespace YangSheep\Ecommerce\Models {
	/** 讀寫同一個 wpdb 替身；transition_with_detail 的 CAS 形狀照核心 v26000 測具的 YSOrder 替身（狀態、明細位元組、總額、純量欄前像）。 */
	final class YSOrder {
		public const TRANSITION_WON   = 'won';
		public const TRANSITION_LOST  = 'lost';
		public const TRANSITION_ERROR = 'error';
		/** @var list<array{from:string,to:string,result:string}> */
		public static array $transitions = [];

		public static function table(): string { return 'wp_ys_ec_orders'; }
		public static function forget( int $id ): void { unset( $id ); }
		public static function find( int $id ): ?object {
			$db = $GLOBALS['wpdb'] ?? null;
			if ( 501 !== $id || ! is_object( $db ) || false === $db->value ) {
				return null;
			}
			return (object) [
				'id'                      => $id,
				'order_number'            => 'YS-501',
				'customer_id'             => 7,
				'user_id'                 => 70,
				'billing_email'           => 'buyer@example.com',
				'billing_phone'           => '0912345678',
				'billing_name'            => '王小明',
				'billing_country'         => 'TW',
				'status'                  => (string) ( $db->columns['status'] ?? '' ),
				'gateway_id'              => $db->columns['gateway_id'] ?? null,
				'payment_method'          => $db->columns['payment_method'] ?? null,
				'gateway_trade_no'        => $db->columns['gateway_trade_no'] ?? null,
				'subscription_period_key' => $db->columns['subscription_period_key'] ?? null,
				'total'                   => $db->columns['total'] ?? null,
				'currency'                => $db->columns['currency'] ?? null,
				'payment_detail'          => $db->value,
			];
		}
		public static function get_items( int $order_id ): array {
			return 501 === $order_id
				? [ (object) [ 'product_title' => '月訂閱', 'variant_label' => '', 'is_subscription' => 1, 'quantity' => 1 ] ]
				: [];
		}
		public static function transition_with_detail(
			int $order_id,
			string $expected_status,
			string $status,
			?string $expected_detail,
			string $next_detail,
			array $extra_columns = [],
			?string $expected_total = null,
			array $expected_column_values = []
		): string {
			$db  = $GLOBALS['wpdb'] ?? null;
			$won = 501 === $order_id && is_object( $db ) && false !== $db->value
				&& (string) ( $db->columns['status'] ?? '' ) === $expected_status
				&& $db->value === $expected_detail
				&& ( null === $expected_total || (string) ( $db->columns['total'] ?? '' ) === $expected_total );
			foreach ( $expected_column_values as $column => $expected ) {
				$current = $won ? ( $db->columns[ $column ] ?? null ) : null;
				if ( null === $expected ? null !== $current : ( null === $current || (string) $current !== (string) $expected ) ) {
					$won = false;
				}
			}
			self::$transitions[] = [ 'from' => $expected_status, 'to' => $status, 'result' => $won ? self::TRANSITION_WON : self::TRANSITION_LOST ];
			if ( ! $won ) {
				return self::TRANSITION_LOST;
			}
			$db->columns['status'] = $status;
			$db->value             = $next_detail;
			foreach ( $extra_columns as $column => $value ) {
				$db->columns[ $column ] = $value;
			}
			return self::TRANSITION_WON;
		}
	}
	final class YSSubscription {
		public static ?object $subscription = null;
		public static function find( int $id ): ?object {
			return null !== self::$subscription && (int) self::$subscription->id === $id ? self::$subscription : null;
		}
	}
	final class YSCreditCard {
		public static ?array $authority = null;
		public static array $authority_calls = [];
		public static function get_token_charge_authority_for_owner( int $card_id, int $customer_id, int $user_id = 0, string $gateway_id = '' ): ?array {
			self::$authority_calls[] = func_get_args();
			return self::$authority;
		}
	}
}

namespace YangSheep\Ecommerce\DTOs {
	final class YSPaymentDetailDTO {
		public function __construct( public array $fields ) {}
		public static function from_legacy_array( array $stored, string $hint = '' ): self { unset( $hint ); return new self( $stored ); }
		public function get( string $key, mixed $default = null ): mixed { return $this->fields[ $key ] ?? $default; }
		public function get_gateway_trade_no(): string { return (string) ( $this->fields['gateway_trade_no'] ?? '' ); }
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		/** @var list<array{0:string,1:string,2:string,3:array}> */
		public static array $entries = [];
		public static function error( string $c, string $m, array $ctx = [] ): void { self::$entries[] = [ 'error', $c, $m, $ctx ]; }
		public static function warning( string $c, string $m, array $ctx = [] ): void { self::$entries[] = [ 'warning', $c, $m, $ctx ]; }
		public static function info( string $c, string $m, array $ctx = [] ): void { self::$entries[] = [ 'info', $c, $m, $ctx ]; }
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	final class YSSavedCardChargePolicy {
		public static function allows_subscription_renewal_charge( int $subscription_id ): bool { return 41 === $subscription_id; }
		public static function blocked_result( string $source, array $context = [] ): array { unset( $context ); return [ 'success' => false, 'message' => 'blocked:' . $source ]; }
	}
	/** 只記呼叫、不寫入：這一格要證明的是 coordinator 根本沒有呼叫 mark_failed／mark_paid。 */
	final class YSPaymentLifecycleService {
		/** @var list<array{0:int,1:string}> */
		public static array $paid = [];
		/** @var list<array{0:int,1:string,2:string}> */
		public static array $failed = [];
		public static function mark_paid( int $order_id, mixed $dto, string $reason, ?callable $guard = null, array $options = [] ): array {
			unset( $dto, $guard, $options );
			self::$paid[] = [ $order_id, $reason ];
			return [ 'success' => true ];
		}
		public static function mark_failed( int $order_id, mixed $dto, string $reason, string $target = 'failed', ?callable $guard = null, array $options = [] ): array {
			unset( $dto, $guard, $options );
			self::$failed[] = [ $order_id, $reason, $target ];
			return [ 'success' => true ];
		}
	}
}

namespace YangSheep\Ecommerce\Services\Subscription {
	/** 宣告在 coordinator 之前：coordinator 檔頭 class_exists() 看到它就不載入真的 Guard（真 Guard 要 SQL）。 */
	final class YSSubscriptionPaidPeriodGuard {
		public static int $reads = 0;
		public static function inspect( int $id, object $order, object $db, array $fence ): array {
			unset( $id, $order, $db, $fence );
			++self::$reads;
			return [ 'ok' => true, 'overlap' => false ];
		}
	}
	/** 常數與正式類別同值；本期庫存已占用。 */
	final class YSRenewalStockReservation {
		public const OUTCOME_ALREADY_HELD   = 'already_held';
		public const OUTCOME_RE_HELD        = 're_held';
		public const OUTCOME_NOT_APPLICABLE = 'not_applicable';
		public const OUTCOME_OUT_OF_STOCK   = 'out_of_stock';
		public const OUTCOME_FAILED         = 'failed';
		public const OUTCOME_CUSTODY_LOST   = 'custody_lost';
		public static int $calls = 0;
		public static function rehold_order( object $db, int $order_id, ?array $session_fence = null, ?callable $owner_guard = null, ?string $previous_status = null ): array {
			unset( $db, $session_fence, $owner_guard, $previous_status );
			++self::$calls;
			return [ 'outcome' => self::OUTCOME_ALREADY_HELD, 'reason' => 'already_held', 'detail' => 'order:' . $order_id ];
		}
		public static function allows_dispatch( array $result ): bool {
			return in_array( (string) ( $result['outcome'] ?? '' ), [ self::OUTCOME_ALREADY_HELD, self::OUTCOME_RE_HELD, self::OUTCOME_NOT_APPLICABLE ], true );
		}
		public static function repay_owner_guard( string $dispatch_token, ?array $attempt ): callable {
			unset( $dispatch_token, $attempt );
			return static fn ( object $locked_order ): bool => is_object( $locked_order );
		}
	}
}

namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		/** 夾具值，不是任何商店的憑證；AES-128 需要 16 字元的 key 與 iv。 */
		public static array $credentials = [ 'merchant_id' => 'FIXTURE-MERCHANT', 'hash_key' => 'FixtureHashKey16', 'hash_iv' => 'FixtureHashIv016', 'test_mode' => true ];
		public static function payment_credentials(): array { return self::$credentials; }
		public static function has_payment_credentials(): bool { return true; }
		public static function gateway_enabled( string $alias ): bool { unset( $alias ); return true; }
	}
	final class ProviderMaintenanceLock {
		public static function reader_lease(): ?object { return (object) [ 'token' => 'fixture-lease' ]; }
		public static function reader_fence( string $token ): bool { return 'fixture-lease' === $token; }
	}
}

namespace {
	use YangSheep\Ecommerce\Gateways\YSSubscriptionGatewayCapability;
	use YangSheep\Ecommerce\Models\YSCreditCard;
	use YangSheep\Ecommerce\Models\YSSubscription;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt as Attempt;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore as Store;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch as Dispatch;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService as Lifecycle;
	use YangSheep\Ecommerce\Services\Payment\YSSubscriptionRenewalPaymentCoordinator as Coordinator;
	use YangSheep\Ecommerce\Utils\YSLogger;
	use YangSheep\YSCartEcpay\Ecpg\EcpgClient;
	use YangSheep\YSCartEcpay\Payment\EcpayEcpgCreditGateway;

	$core = rtrim( str_replace( '\\', '/', (string) getenv( 'YS_CORE_ROOT' ) ), '/' );
	if ( '' === $core || ! is_file( $core . '/src/Services/Payment/YSSubscriptionRenewalPaymentCoordinator.php' ) ) {
		fwrite( STDERR, "YS_CORE_ROOT must name a Core tree with src/Services/Payment/YSSubscriptionRenewalPaymentCoordinator.php.\n" );
		exit( 2 );
	}
	$provider = str_replace( '\\', '/', dirname( __DIR__, 2 ) );

	// 核心新版在續扣前多用到的類別（3.0.6 起「同一天最多自動扣一期」會用 YSSubscriptionSettlementSchedule）用到時才載。上面有替身的類別不經過這裡。
	spl_autoload_register( static function ( string $class ) use ( $core ): void {
		$name = str_replace( '\\', '/', substr( $class, strlen( 'YangSheep\\Ecommerce\\' ) ) );
		if ( 1 === preg_match( '/^YangSheep\\\\Ecommerce\\\\Services\\\\(?:Payment|Subscription)\\\\/', $class ) && is_file( $core . '/src/' . $name . '.php' ) ) {
			require_once $core . '/src/' . $name . '.php';
		}
	} );
	require_once $core . '/src/Gateways/YSGatewayInterface.php';
	require_once $core . '/src/Gateways/YSOrderScopedTokenChargeGatewayInterface.php';
	require_once $core . '/src/Gateways/YSSubscriptionCapableGatewayInterface.php';
	require_once $core . '/src/Gateways/YSSubscriptionGatewayCapability.php';
	require_once $core . '/src/Services/Payment/YSPaymentDetailResult.php';
	require_once $core . '/src/Services/Payment/YSPaymentAttempt.php';
	$detail_json = $core . '/src/Services/Payment/YSPaymentDetailJson.php';
	if ( is_file( $detail_json ) ) {
		require_once $detail_json;
	}
	$reference_service = $core . '/src/Services/Payment/YSPaymentMerchantTradeNo.php';
	if ( is_file( $reference_service ) ) {
		require_once $reference_service;
	}
	require_once $core . '/src/Services/Payment/YSPaymentDispatch.php';
	require_once $core . '/src/Services/Payment/YSPaymentDetailStore.php';
	require_once $core . '/src/Services/Payment/YSPaymentEffects.php';
	require_once $core . '/src/Services/Payment/YSSubscriptionRenewalPaymentCoordinator.php';
	require_once $provider . '/src/Support/Utf8Text.php';
	require_once $provider . '/src/Support/CheckMacValue.php';
	// 整合（27db9384）：金額解析改走 EcpayAmount。
	require_once $provider . '/src/Support/EcpayAmount.php';
	require_once $provider . '/src/Support/DetailWriteOutcome.php';
	require_once $provider . '/src/Support/OrderPaymentDetail.php';
	require_once $provider . '/src/Payment/EcpayPaymentClient.php';
	require_once $provider . '/src/Payment/EcpayPaymentCatalog.php';
	require_once $provider . '/src/Payment/EcpayPaymentAttempt.php';
	require_once $provider . '/src/Payment/EcpayGatewayBase.php';
	require_once $provider . '/src/Ecpg/EcpgAesCodec.php';
	require_once $provider . '/src/Ecpg/EcpgClient.php';
	require_once $provider . '/src/Ecpg/EcpgOrderContext.php';
	require_once $provider . '/src/Payment/EcpayEcpgCreditGateway.php';

	$pass   = 0;
	$fail   = 0;
	$assert = static function ( bool $ok, string $label, mixed $detail = null ) use ( &$pass, &$fail ): void {
		if ( $ok ) { ++$pass; echo "  PASS  {$label}\n"; return; }
		++$fail;
		echo "  FAIL  {$label}" . ( null === $detail ? '' : ' -- ' . json_encode( $detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n";
	};
	echo "## v076 ECPG renewal indeterminate: gateway + Core coordinator pair\n";

	// ── P. 配對真的接上：coordinator 與 dispatch 家族來自 YS_CORE_ROOT，閘道與客戶端來自本外掛 ─────────────
	$file_of       = static fn ( string $class ): string => str_replace( '\\', '/', (string) realpath( (string) ( new \ReflectionClass( $class ) )->getFileName() ) );
	$core_real     = str_replace( '\\', '/', (string) realpath( $core ) ) . '/src/';
	$provider_real = str_replace( '\\', '/', (string) realpath( $provider ) ) . '/src/';
	$core_classes  = [ Coordinator::class, Dispatch::class, Store::class, Attempt::class, YSSubscriptionGatewayCapability::class ];
	$assert(
		[] === array_values( array_filter( $core_classes, static fn ( string $class ): bool => ! str_starts_with( $file_of( $class ), $core_real ) ) ),
		'P0 coordinator, dispatch, store, attempt and capability verdict are the production classes from YS_CORE_ROOT',
		array_map( $file_of, $core_classes )
	);
	$assert(
		str_starts_with( $file_of( EcpayEcpgCreditGateway::class ), $provider_real ) && str_starts_with( $file_of( EcpgClient::class ), $provider_real ),
		'P1 the ECPG gateway and client are the production classes from this plugin'
	);

	// ── 夾具：pending 的續訂單 501（訂閱 41、本期 41-20261201、100 元），訂閱綁卡 31 ─────────────────────────
	$gateway_id = 'ys_ec_ecpay_ecpg_credit';
	$period_key = '41-20261201';
	$bind_card  = 'FIXTURE-BINDCARD-0001';
	$token_hash = hash( 'sha256', $bind_card );
	$db         = new V076RenewalWpdb();
	$db->columns = [
		'status'                  => 'pending',
		'order_number'            => 'YS-501',
		'gateway_id'              => $gateway_id,
		'payment_method'          => $gateway_id,
		'gateway_trade_no'        => '',
		'subscription_period_key' => $period_key,
		'total'                   => '100',
		'currency'                => 'TWD',
	];
	$db->value = wp_json_encode( [ 'type' => 'subscription_renewal', 'subscription_id' => 41, 'period_key' => $period_key ] );
	$GLOBALS['wpdb'] = $db;
	$blocked_db = clone $db;
	$blocked_db->reference_writable = false;
	$subscription = (object) [ 'id' => 41, 'customer_id' => 7, 'user_id' => 70, 'card_id' => 31, 'gateway_id' => $gateway_id ];
	YSSubscription::$subscription = $subscription;
	YSCreditCard::$authority      = [ 'card_id' => 31, 'raw_token' => $bind_card, 'token_hash' => $token_hash ];
	$gateway = new EcpayEcpgCreditGateway();

	// ── E. 第一次驅動：綠界回 RtnCode 0＋非空 ThreeDURL ─────────────────────────────────────────────────
	$first       = Coordinator::charge( 41, $subscription, 501, $gateway, 100.0 );
	$raw_first   = $db->value;
	$after_first = json_decode( (string) $raw_first, true );
	$after_first = is_array( $after_first ) ? $after_first : [];
	$record      = Dispatch::current( $after_first );
	$op_key      = (string) ( $record['operation_key'] ?? '' );
	$indexed = is_callable( [ \YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] );
	$expected_mtn = $indexed ? 'YS501' : 'YS' . strtoupper( substr( hash( 'sha256', $op_key ), 0, 18 ) );
	$payload     = $GLOBALS['v076_payloads'][0] ?? null;
	$recon_logs  = array_values( array_filter( YSLogger::$entries, static fn ( array $e ): bool => 'error' === $e[0] && 'provider_result_indeterminate' === ( $e[3]['reason'] ?? null ) ) );

	$assert(
		false === ( $first['success'] ?? null )
			&& 'indeterminate' === ( $first['outcome'] ?? null )
			&& 'payment_reconciliation_required' === ( $first['code'] ?? null )
			&& 'provider_result_indeterminate' === ( $first['reason'] ?? null )
			&& true === ( $first['requires_manual_reconciliation'] ?? null )
			&& 1 === ( $first['owned_attempt_generation'] ?? null )
			&& 1 === count( $recon_logs ),
		'E1 Core coordinator returns payment_reconciliation_required / provider_result_indeterminate (manual reconciliation, not a decline) for the gateway result',
		$first
	);
	$assert(
		1 === count( $GLOBALS['v076_requests'] )
			&& str_starts_with( (string) ( $GLOBALS['v076_requests'][0]['url'] ?? '' ), EcpgClient::token_host( true ) )
			&& str_ends_with( (string) ( $GLOBALS['v076_requests'][0]['url'] ?? '' ), '/Merchant/CreatePaymentWithCardID' )
			&& [ Dispatch::STATE_SUBMITTED ] === $GLOBALS['v076_state_at_send']
			&& is_array( $payload )
			&& $bind_card === ( $payload['BindCardID'] ?? null )
			&& 0 === ( $payload['Need3D'] ?? null )
			&& $expected_mtn === ( $payload['OrderInfo']['MerchantTradeNo'] ?? null )
			&& ( ! $indexed || [ $expected_mtn ] === $GLOBALS['v076_reference_at_send'] )
			&& 100 === ( $payload['OrderInfo']['TotalAmount'] ?? null ),
		'E2 exactly one CreatePaymentWithCardID followed the committed dispatch and reference index; payload has the bound card, Need3D=0 and the saved MerchantTradeNo',
		[ 'requests' => count( $GLOBALS['v076_requests'] ), 'state_at_send' => $GLOBALS['v076_state_at_send'] ]
	);
	$assert(
		[] === Lifecycle::$failed
			&& [] === Lifecycle::$paid
			&& 'pending' === ( $db->columns['status'] ?? null )
			&& '' === ( $db->columns['gateway_trade_no'] ?? null ),
		'E3 Core does not mark the renewal failed (no mark_failed, no mark_paid); the order stays pending and no provider trade number is written',
		[ 'failed' => Lifecycle::$failed, 'paid' => Lifecycle::$paid, 'status' => $db->columns['status'] ?? null ]
	);
	$assert(
		Dispatch::STATE_INDETERMINATE === Dispatch::state( $after_first )
			&& ! array_key_exists( 'result', $record )
			&& is_int( $record['submitted_at'] ?? null )
			&& str_contains( (string) ( $record['reason'] ?? '' ), '3D' )
			&& Dispatch::blocks_new_operation( $after_first )
			&& 1 === Attempt::generation( $after_first )
			&& $expected_mtn === ( $after_first['mer_trade_no'] ?? null )
			&& 'token_charge' === ( $after_first['ecpay_ecpg_flow'] ?? null )
			&& 31 === ( $record['renewal_card_id'] ?? null )
			&& $token_hash === ( $record['renewal_card_token_hash'] ?? null ),
		'E4 the durable dispatch is indeterminate (submitted earlier, no terminal result, reason from the gateway 3D message) and blocks new operations; identity of the one attempt is kept',
		$record
	);

	// ── 下一次驅動同一張續訂單：reserve() 被 blocks_new_operation() 擋下，不再送綠界 ─────────────────────
	$second = Coordinator::charge( 41, $subscription, 501, $gateway, 100.0 );
	$assert(
		'indeterminate' === ( $second['outcome'] ?? null )
			&& 'payment_reconciliation_required' === ( $second['code'] ?? null )
			&& 'dispatch_indeterminate' === ( $second['reason'] ?? null )
			&& 1 === count( $GLOBALS['v076_requests'] )
			&& $raw_first === $db->value
			&& [] === Lifecycle::$failed
			&& 'pending' === ( $db->columns['status'] ?? null ),
		'E5 the next charge of the same renewal order is blocked in reserve() (dispatch_indeterminate): no second provider call, payment_detail unchanged, still not failed',
		[ 'result' => $second, 'requests' => count( $GLOBALS['v076_requests'] ) ]
	);
	$third = Coordinator::charge( 41, $subscription, 501, $gateway, 100.0, true );
	$assert(
		'dispatch_indeterminate' === ( $third['reason'] ?? null )
			&& 1 === count( $GLOBALS['v076_requests'] )
			&& $raw_first === $db->value
			&& [] === Lifecycle::$failed,
		'E6 a dunning retry (is_retry=true) of the same order is blocked the same way: still exactly one provider call',
		[ 'result' => $third, 'requests' => count( $GLOBALS['v076_requests'] ) ]
	);

	if ( $indexed ) {
		$GLOBALS['wpdb'] = $blocked_db;
		$blocked = Coordinator::charge( 41, $subscription, 501, $gateway, 100.0 );
		$assert(
			1 === $blocked_db->reference_write_attempts && '' === $blocked_db->reference
				&& false === ( $blocked['success'] ?? null ) && 1 === count( $GLOBALS['v076_requests'] ),
			'E7 unconfirmed reference index write never sends an ECPG renewal charge',
			$blocked
		);
	}

	echo "\nv076 ECPG renewal indeterminate core pair: {$pass} PASS / {$fail} FAIL\n";
	exit( $fail > 0 || 0 === $pass ? 1 : 0 );
}
