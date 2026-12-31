<?php
/**
 * v058 — 站內付 2.0 結果落地與回呼（v0.5.0）
 *
 * 同一筆授權結果最多從三條路進來（同步回應／OrderResultURL／ReturnURL），順序不定、會重複。
 * 本檔對著 production `EcpgSettlement` 與 `EcpgPaymentController` 驗證：
 *
 *   A. 驗證順序與冪等：MerchantID → MerchantTradeNo 歸屬 → RtnCode → TradeStatus → 金額 → TradeNo；
 *      第二次進來（狀態機業務拒絕）讀成 already_paid，不是錯；存卡以 BindCardID 為 token、預設卡。
 *   B. 對綠界的回應規則（子程序，因為 controller 會 exit）：解不開＝400、找不到訂單＝404、
 *      已處理（含重複、業務拒絕）＝1|OK、**我們自己寫不進 DB**（含綁卡存不進去）＝500 不 ACK。
 *   C. 訂單查找的 SQL 必須是 `JSON_UNQUOTE(JSON_EXTRACT(...)) = %s`（引號比對在兩個引擎上永遠為假）。
 *
 * Run: php tests/regression/v058_ecpg_settlement_and_callbacks.php
 */

declare(strict_types=1);

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	define( 'YS_CART_ECPAY_DIR', str_replace( '\\', '/', dirname( __DIR__, 2 ) ) . '/' );
	define( 'YS_CART_ECPAY_URL', 'https://shop.invalid/wp-content/plugins/ys-cart-ecpay/' );
	define( 'YS_CART_ECPAY_VERSION', 'test' );

	$GLOBALS['ys_marker'] = null;
	function ys_mark( string $line ): void {
		if ( is_string( $GLOBALS['ys_marker'] ) ) {
			file_put_contents( $GLOBALS['ys_marker'], $line . "\n", FILE_APPEND );
		}
	}

	function __( $text, $domain = '' ) { return $text; }
	function esc_html__( $text, $domain = '' ) { return $text; }
	function esc_html_e( $text, $domain = '' ) { echo $text; }
	function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( $url ) { return (string) $url; }
	function rest_url( string $path = '' ): string { return 'https://shop.invalid/wp-json/' . ltrim( $path, '/' ); }
	function home_url( string $path = '' ): string { return 'https://shop.invalid' . $path; }
	function add_query_arg( array $args, string $url ): string { return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args ); }
	function current_time( string $format ): string { return '2026/09/10 12:00:00'; }
	function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
	function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
	function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
	function wp_json_encode( $data ) { return json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }
	function wp_specialchars_decode( $text, $quote = 0 ) { return (string) $text; }
	function get_bloginfo( string $show = '' ): string { return 'Fixture Shop'; }
	function get_current_user_id(): int { return (int) ( $GLOBALS['ys_current_user'] ?? 0 ); }
	// REST 路徑：cookie 使用者要由 controller 自己驗 logged_in cookie 還原；nonce 綁定當前使用者。
	function wp_validate_auth_cookie( $cookie = '', $scheme = '' ) { return (int) ( $GLOBALS['ys_cookie_user'] ?? 0 ); }
	function wp_set_current_user( $id ) { $GLOBALS['ys_current_user'] = (int) $id; }
	function is_user_logged_in(): bool { return (int) ( $GLOBALS['ys_current_user'] ?? 0 ) > 0; }
	function wp_create_nonce( $action = -1 ): string { return 'nonce-' . $action . '-' . (int) ( $GLOBALS['ys_current_user'] ?? 0 ); }
	function wp_remote_post( string $url, array $args ) {
		$sent = json_decode( (string) ( $args['body'] ?? '' ), true );
		$data = is_array( $sent ) ? \YangSheep\YSCartEcpay\Ecpg\EcpgAesCodec::decrypt( (string) ( $sent['Data'] ?? '' ), 'pwFHCqoQZGmho4w6', 'EkRm7iFT261dpevs' ) : null;
		if ( str_ends_with( $url, '/1.0.0/Cashier/QueryTrade' ) ) {
			// v0.5.14（H-4）：ReturnURL／OrderResultURL 改狀態前先查單。綠界的真實狀態預設為「已付款且與夾具相符」，
			// 失敗情境以 $GLOBALS['ys_query_trade_status'] 指定；查單的各種不符與不明由 v071 驗。
			ys_mark( 'query:' . json_encode( [ 'url' => $url, 'data' => $data ] ) );
			// 整合（27db9384 的 --amount-contract 併入候選線）：查單金額預設 1290（夾具訂單），A11 的 90 元訂單以
			// $GLOBALS['ys_query_trade_amount'] 指定。
			$query_amount = (int) ( $GLOBALS['ys_query_trade_amount'] ?? 1290 );
			$query = [
				'RtnCode'    => 1,
				'RtnMsg'     => 'Success',
				'MerchantID' => '3002607',
				'OrderInfo'  => [ 'MerchantTradeNo' => (string) ( $data['MerchantTradeNo'] ?? '' ), 'TradeNo' => '2609101200001234', 'TradeAmt' => $query_amount, 'PaymentType' => 'Credit', 'TradeStatus' => (string) ( $GLOBALS['ys_query_trade_status'] ?? '1' ) ],
				'CardInfo'   => [ 'AuthCode' => '777777', 'Gwsr' => 12345678, 'Amount' => $query_amount, 'Eci' => 5, 'Card6No' => '431195', 'Card4No' => '2222' ],
			];
			return [ 'code' => 200, 'body' => json_encode( [ 'MerchantID' => '3002607', 'RpHeader' => [ 'Timestamp' => 1234564848 ], 'TransCode' => 1, 'TransMsg' => 'Success', 'Data' => \YangSheep\YSCartEcpay\Ecpg\EcpgAesCodec::encrypt( $query, 'pwFHCqoQZGmho4w6', 'EkRm7iFT261dpevs' ) ] ) ];
		}
		ys_mark( 'remote:' . json_encode( [ 'url' => $url, 'data' => $data ] ) );
		if ( ! empty( $GLOBALS['ys_rotate_credentials_after_response'] ) ) {
			\YangSheep\YSCartEcpay\Support\Settings::$credentials = [
				'test_mode'   => false,
				'merchant_id' => 'NEW-MERCHANT',
				'hash_key'    => 'new-hash-key',
				'hash_iv'     => 'new-hash-iv',
			];
			ys_mark( 'credentials:rotated-after-response' );
		}
		return $GLOBALS['ys_remote_response'] ?? null;
	}
	function is_wp_error( $thing ): bool { return false; }
	function wp_remote_retrieve_response_code( $response ): int { return (int) ( $response['code'] ?? 0 ); }
	function wp_remote_retrieve_body( $response ): string { return (string) ( $response['body'] ?? '' ); }
	function status_header( int $status ): void { ys_mark( 'status:' . $status ); }
	// header()／header_remove() 是 PHP 內建：CLI 下無作用，不需要也不能替身。
	function wp_safe_redirect( string $url, int $status = 302 ): void { ys_mark( 'redirect:' . $url ); }

	final class WP_REST_Request {
		public function __construct( private array $params, private string $body = '' ) {}
		public function get_param( string $key ) { return $this->params[ $key ] ?? null; }
		public function get_params(): array { return $this->params; }
		public function get_body_params(): array { return $this->params; }
		public function get_json_params(): array { $d = json_decode( $this->body, true ); return is_array( $d ) ? $d : []; }
		public function get_body(): string { return $this->body; }
	}

	/** wpdb 替身：記錄 SQL、回腳本化的一列。 */
	final class FakeWpdb {
		public string $prefix = 'wp_';
		public array $queries = [];
		public ?object $row = null;
		public function prepare( string $sql, ...$args ): string { return vsprintf( str_replace( '%s', "'%s'", $sql ), $args ); }
		public function get_row( string $sql ): ?object { $this->queries[] = $sql; return $this->row; }
	}
	$GLOBALS['wpdb'] = new FakeWpdb();
}

namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		public static array $orders = [];
		public static function find( int $id ): ?object { return self::$orders[ $id ] ?? null; }
		public static function forget( int $id ): void { unset( $id ); }
		public static function get_items( int $order_id ): array { return []; }
		public static function generate_order_key( int $order_id, string $order_number ): string { return 'key-' . $order_id; }
		public static function verify_order_key( int $order_id, string $key ): bool { return 'key-' . $order_id === $key; }
		public static function is_repayable( string $status ): bool { return in_array( $status, [ 'timeout', 'failed', 'pending', 'offline_payment' ], true ); }
	}
	final class YSCreditCard {
		public static array $created = [];
		public static $create_result = 77;
		public static function create_or_get( array $data ): int|false {
			self::$created[] = $data;
			\ys_mark( 'vault:' . json_encode( [ 'token' => $data['token'], 'gateway' => $data['gateway_id'], 'last4' => $data['card_last4'], 'brand' => $data['card_brand'], 'expire' => $data['expire_date'], 'default' => $data['is_default'], 'customer' => $data['customer_id'] ] ) );
			return self::$create_result;
		}
		public static function get_customer_cards( int $customer_id, ?string $gateway_id = null ): array {
			\ys_mark( 'cards_lookup:' . $customer_id . ':' . (string) $gateway_id );
			return $GLOBALS['ys_cards'] ?? [];
		}
		public static function get_token_charge_authority_for_owner( int $c, int $cu, int $u = 0, string $g = '' ): ?array {
			\ys_mark( 'authority_lookup:' . json_encode( [ $c, $cu, $u, $g ] ) );
			return $GLOBALS['ys_authority'] ?? null;
		}
	}
	final class YSSubscription {
		public static bool $bind_result = true;
		public static array $bind_calls = [];
		public static function bind_initial_order_card( int $order_id, int $customer_id, int $user_id, string $gateway_id, int $card_id ): bool {
			self::$bind_calls[] = func_get_args();
			return self::$bind_result;
		}
	}
}

namespace YangSheep\Ecommerce\DTOs {
	if ( '--amount-contract' === ( $argv[1] ?? '' ) && isset( $argv[2] ) ) {
		require_once $argv[2] . '/src/Enums/YSPaymentType.php';
		require_once $argv[2] . '/src/DTOs/YSPaymentDetailDTO.php';
	} else {
		final class YSPaymentDetailDTO {
			public function __construct( public array $fields ) {}
			public static function from_legacy_array( array $stored, string $hint = '' ): self { return new self( $stored ); }
			public function get( string $key, $default = null ) { return $this->fields[ $key ] ?? $default; }
			public function get_gateway_trade_no(): string { return (string) ( $this->fields['gateway_trade_no'] ?? '' ); }
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	final class YSPaymentLifecycleService {
		public static array $paid_result   = [ 'success' => true, 'retryable' => false, 'from' => 'pending', 'to' => 'processing', 'message' => '', 'receipt_id' => 'receipt-42' ];
		public static array $failed_result = [ 'success' => true, 'retryable' => false, 'from' => 'pending', 'to' => 'failed', 'message' => '' ];
		public static array $calls = [];
		private static function transition( string $kind, int $order_id, object $detail, string $reason, ?callable $guard, array $options, array $scripted ): array {
			$current = \YangSheep\YSCartEcpay\Support\OrderPaymentDetail::read( $order_id ) ?? [];
			$fields = method_exists( $detail, 'to_array' ) ? $detail->to_array() : $detail->fields;
			self::$calls[] = [ $kind, $order_id, $fields, $reason, $guard, $options ];
			if ( null !== $guard && ! $guard( $current ) ) {
				return [ 'success' => false, 'retryable' => false, 'outcome' => 'stale', 'from' => 'pending' ];
			}
			if ( ! \YangSheep\YSCartEcpay\Support\OrderPaymentDetail::$persist
				|| ! \YangSheep\YSCartEcpay\Support\ScalarColumnWriter::$persist ) {
				return [ 'success' => false, 'retryable' => true, 'outcome' => 'db_error', 'from' => 'pending' ];
			}
			if ( ! empty( $scripted['success'] ) ) {
				$patch = $options['detail_patch'] ?? null;
				if ( is_callable( $patch ) ) {
					\YangSheep\YSCartEcpay\Support\OrderPaymentDetail::$details[ $order_id ] = $patch( $current );
				}
			}
			return $scripted;
		}
		public static function mark_paid( int $order_id, object $detail, string $reason = '', ?callable $guard = null, array $options = [] ): array {
			$result = self::transition( 'paid', $order_id, $detail, $reason, $guard, $options, self::$paid_result );
			\ys_mark( 'paid:' . json_encode( [ 'order' => $order_id, 'reason' => $reason, 'trade_no' => $detail->get( 'trade_no' ), 'paid_amount' => $detail->get( 'paid_amount' ) ] ) );
			return $result;
		}
		public static function mark_failed( int $order_id, object $detail, string $reason = '', string $target = 'failed', ?callable $guard = null, array $options = [] ): array {
			unset( $target );
			$result = self::transition( 'failed', $order_id, $detail, $reason, $guard, $options, self::$failed_result );
			\ys_mark( 'failed:' . json_encode( [ 'order' => $order_id, 'reason' => $reason, 'code' => $detail->fields['response_code'] ?? null ] ) );
			return $result;
		}
	}
	final class YSPaymentEffects {
		public const STATE_DONE = 'done';
		public static bool $enroll_result = true;
		public static array $enrolled = [];
		public static array $effects = [];
		public static int $run_calls = 0;
		public static function enroll( int $order_id, string $receipt, string $effect ): bool {
			self::$enrolled[] = [ $order_id, $receipt, $effect ];
			if ( '' === $receipt || ! self::$enroll_result
				|| ! isset( YSPaymentDetailStore::$detail['_ys_payment_effects'][ $receipt ] ) ) { return false; }
			self::$effects[ $effect ] ??= [ 'state' => 'pending' ];
			YSPaymentDetailStore::$detail['_ys_payment_effects'][ $receipt ]['effects'] = self::$effects;
			return true;
		}
		public static function run( int $order_id, string $receipt, array $runners ): array {
			++self::$run_calls;
			foreach ( $runners as $effect => $runner ) {
				if ( self::STATE_DONE === ( self::$effects[ $effect ]['state'] ?? '' ) ) { continue; }
				self::$effects[ $effect ] = [ 'state' => true === $runner( 'yspe-' . $receipt . '-' . $effect ) ? self::STATE_DONE : 'failed' ];
			}
			YSPaymentDetailStore::$detail['_ys_payment_effects'][ $receipt ]['effects'] = self::$effects;
			return [];
		}
		public static function receipt_id( int $order_id, string $target, array $detail ): string { return 'receipt-42'; }
		public static function receipt( array $detail, string $receipt ): array { return is_array( $detail['_ys_payment_effects'][ $receipt ] ?? null ) ? $detail['_ys_payment_effects'][ $receipt ] : []; }
	}
	final class YSPaymentDetailStore {
		public static bool $readable = true;
		public static array $detail = [ '_ys_payment_effects' => [ 'receipt-42' => [ 'target' => 'processing', 'effects' => [] ] ] ];
		public static function read( int $order_id ): ?array { return self::$readable ? self::$detail : null; }
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static array $entries = [];
		public static function error( string $c, string $m, array $ctx = [] ): void { self::$entries[] = [ 'error', $m ]; \ys_mark( 'log:error:' . $m ); }
		public static function warning( string $c, string $m, array $ctx = [] ): void { self::$entries[] = [ 'warning', $m ]; \ys_mark( 'log:warning:' . $m ); \ys_mark( 'logctx:warning:' . json_encode( [ $m, $ctx ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); }
		public static function info( string $c, string $m, array $ctx = [] ): void { self::$entries[] = [ 'info', $m ]; }
	}
}

namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		public static array $credentials = [ 'test_mode' => true, 'merchant_id' => '3002607', 'hash_key' => 'pwFHCqoQZGmho4w6', 'hash_iv' => 'EkRm7iFT261dpevs' ];
		public static function payment_credentials(): array { return self::$credentials; }
		public static function payment_query_endpoint(): string { return 'https://gateway.invalid/query'; }
		public static function payment_credit_query_endpoint(): string { return 'https://gateway.invalid/credit-query'; }
	}
	final class ProviderMaintenanceLock {
		public static function reader_lease(): ?object { return (object) [ 'token' => 'fixture-lease' ]; }
		public static function reader_fence( string $token ): bool { return true; }
	}
	final class FakeWrite {
		public function __construct( private bool $persisted, private string $outcome = 'updated' ) {}
		public function is_persisted(): bool { return $this->persisted; }
		public function get_outcome(): string { return $this->persisted ? $this->outcome : 'db_error'; }
		public function to_log_context(): array { return []; }
	}
	final class OrderPaymentDetail {
		public static array $details = [];
		public static bool $persist = true;
		public static function read( int $order_id ): ?array { return self::$details[ $order_id ] ?? []; }
		public static function mutate( int $order_id, callable $mutator, ?int $max_attempts = null, bool $ambient_dispatch_guard = true, array $columns = [], ?string $expected_status = null, array $compare_columns = [], array $expected_column_values = [] ): FakeWrite {
			unset( $max_attempts, $ambient_dispatch_guard, $columns, $compare_columns, $expected_column_values );
			$row = \YangSheep\Ecommerce\Models\YSOrder::$orders[$order_id] ?? null;
			if ( null !== $expected_status && ( ! is_object( $row ) || $expected_status !== $row->status ) ) { return new FakeWrite( false ); }
			$old = self::$details[ $order_id ] ?? []; $decision = null;
			$next = $mutator( $old, 1, $decision, $row );
			$persisted = is_array( $next ) && self::$persist;
			if ( $persisted ) {
				self::$details[ $order_id ] = $next;
				\ys_mark( 'detail:' . json_encode( $next ) );
			}
			return new FakeWrite( $persisted, $next === $old ? 'no_op' : 'updated' );
		}
	}
	final class ScalarColumnWriter {
		public static array $writes = [];
		public static bool $persist = true;
		public static function write( int $order_id, array $columns ): array {
			self::$writes[] = [ $order_id, $columns ];
			\ys_mark( 'column:' . json_encode( $columns ) );
			return [ 'state' => self::$persist ? 'verified' : 'db_error' ];
		}
		public static function is_persisted( array $result ): bool { return 'verified' === ( $result['state'] ?? '' ); }
		public static function required_string( mixed $value ): ?string { $v = trim( (string) $value ); return '' === $v ? null : $v; }
	}
}

namespace YangSheep\YSCartEcpay\Payment {
	use YangSheep\YSCartEcpay\Support\OrderPaymentDetail;

	/** Broad controller fixture; real Core/ECPay ownership is exercised by v063. */
	final class EcpayPaymentAttempt {
		/** 測試裡的訂單都沒有店家處理過的付款；真的那一支由 v124、v125 檢查。 */
		public static function payment_handled_by_store( array $detail, mixed $trade_no, string $merchant_trade_no ): bool { return false; }
		public const ACTION_SUCCESS = 'success';
		public const ACTION_FAILURE = 'failure';
		public const ACTION_PAYMENT_INFO = 'payment_info';
		public static bool $owner_current = true;
		public static ?array $authorization = null;
		public static bool $handoff_allowed = true;
		public static function identity_is_discoverable( array $detail, string $mtn ): bool {
			return hash_equals( (string) ( $detail['ecpay_merchant_trade_no'] ?? $detail['mer_trade_no'] ?? '' ), $mtn );
		}
		public static function historical_callback_matches( object $order, array $detail, string $mtn, int $amount, string $merchant_id, string $environment ): bool {
			unset( $order, $detail, $mtn, $amount, $merchant_id, $environment );
			return false;
		}
		public static function callback_claim( object $order, array $detail, string $merchant_trade_no, int $amount, string $merchant_id, string $environment = '', string $action = self::ACTION_SUCCESS ): ?array {
			$stored = (string) ( $detail['ecpay_merchant_trade_no'] ?? $detail['mer_trade_no'] ?? '' );
			return self::$owner_current
				&& '' !== $merchant_trade_no
				&& hash_equals( $stored, $merchant_trade_no )
				&& $amount > 0
				&& (int) ( $detail['ecpay_charged_amount'] ?? 0 ) === $amount
				&& ( ! isset( $detail['ecpay_merchant_id'] ) || hash_equals( (string) $detail['ecpay_merchant_id'], $merchant_id ) )
				? [
					'gateway_id' => (string) ( $order->gateway_id ?? '' ),
					'merchant_trade_no' => $merchant_trade_no,
					'charged_amount' => $amount,
					'merchant_id' => $merchant_id,
					'environment' => $environment,
					'action' => $action,
					'scalar_gateway_bound' => true,
				]
				: null;
		}
		public static function callback_guard( array $claim ): callable {
			return static fn ( array $detail ): bool => self::$owner_current
				&& hash_equals( (string) ( $detail['ecpay_merchant_trade_no'] ?? $detail['mer_trade_no'] ?? '' ), (string) ( $claim['merchant_trade_no'] ?? '' ) );
		}
		public static function callback_detail_patch( array $claim, array $fields = [] ): callable {
			unset( $claim );
			return static fn ( array $detail ): array => array_merge( $detail, $fields );
		}
		public static function callback_lifecycle_options( array $claim, callable $patch, array $columns = [] ): array {
			$columns['gateway_id'] = (string) ( $claim['gateway_id'] ?? '' );
			return [ 'detail_patch' => $patch, 'columns' => $columns, 'expected_column_values' => [ 'gateway_id' => $columns['gateway_id'] ] ];
		}
		public static function browser_fingerprint( array $detail ): string {
			$mtn = (string) ( $detail['ecpay_merchant_trade_no'] ?? '' );
			return '' === $mtn ? '' : substr( hash( 'sha256', 'fixture|' . $mtn ), 0, 32 );
		}
		public static function browser_owner_matches( array $detail, int $order_id, string $gateway_id, string $mtn, string $fingerprint ): bool {
			unset( $order_id, $gateway_id );
			return self::$owner_current
				&& hash_equals( (string) ( $detail['ecpay_merchant_trade_no'] ?? '' ), $mtn )
				&& hash_equals( self::browser_fingerprint( $detail ), $fingerprint );
		}
		public static function browser_owner_is_current( int $order_id, string $gateway_id, string $mtn, string $fingerprint, ?array $verified_identity = null ): bool {
			$detail = OrderPaymentDetail::read( $order_id );
			$identity = $verified_identity ?? [
				'merchant_id' => (string) ( \YangSheep\YSCartEcpay\Support\Settings::$credentials['merchant_id'] ?? '' ),
				'environment' => ! empty( \YangSheep\YSCartEcpay\Support\Settings::$credentials['test_mode'] ) ? 'stage' : 'live',
			];
			\ys_mark( 'owner_identity:' . json_encode( $identity ) );
			return is_array( $detail )
				&& self::browser_owner_matches( $detail, $order_id, $gateway_id, $mtn, $fingerprint )
				&& is_string( $identity['merchant_id'] ?? null )
				&& is_string( $identity['environment'] ?? null )
				&& hash_equals( (string) ( $detail['ecpay_merchant_id'] ?? '' ), $identity['merchant_id'] )
				&& hash_equals( (string) ( $detail['ecpay_environment'] ?? '' ), $identity['environment'] );
		}
		public static function migrate_hosted_identity( int $order_id, string $gateway_id ): ?array { unset( $order_id, $gateway_id ); return null; }
		public static function claim_browser_authorization( int $order_id, string $gateway_id, string $mtn, string $fingerprint, string $kind ): string {
			if ( null !== self::$authorization || ! self::browser_owner_is_current( $order_id, $gateway_id, $mtn, $fingerprint ) ) { return ''; }
			$nonce = str_repeat( 'a', 32 );
			self::$authorization = [ 'nonce' => $nonce, 'state' => 'reserved', 'kind' => $kind ];
			return $nonce;
		}
		public static function authorize_browser_send( int $order_id, string $gateway_id, string $mtn, string $fingerprint, string $nonce ): bool {
			if ( ! self::browser_owner_is_current( $order_id, $gateway_id, $mtn, $fingerprint )
				|| 'reserved' !== ( self::$authorization['state'] ?? null )
				|| ! hash_equals( (string) ( self::$authorization['nonce'] ?? '' ), $nonce ) ) { return false; }
			self::$authorization['state'] = 'sent';
			return true;
		}
		// 0.5.14 3D 回應修正：$reported_amount 為 null＝綠界回應沒帶金額（官方 3D 回應形狀），
		// 改用付款嘗試自己記錄的 ecpay_charged_amount；有帶金額時照舊必須與記錄相等。
		// 0.5.14 3D 回應修正 續：拒絕時以 $reason 回報固定代碼；替身一律回 $handoff_reason。
		public static string $handoff_reason = 'attempt_mismatch';
		public static function claim_browser_result_handoff( int $order_id, string $gateway_id, string $browser_mtn, string $fingerprint, string $nonce, string $credential_merchant, string $environment, string $reported_merchant, string $reported_mtn, ?int $reported_amount, ?string &$reason = null ): bool {
			\ys_mark( 'handoff:' . json_encode( [ $order_id, $gateway_id, $browser_mtn, $fingerprint, $nonce, $credential_merchant, $environment, $reported_merchant, $reported_mtn, $reported_amount ] ) );
			$reason = self::$handoff_reason;
			// 續四：與 production 同一條送出前檢查（回報金額不是 null 且 <= 0 → amount_invalid）。
			if ( null !== $reported_amount && $reported_amount <= 0 ) {
				$reason = 'amount_invalid';
				return false;
			}
			$detail = OrderPaymentDetail::read( $order_id );
			$recorded = is_array( $detail ) ? (int) ( $detail['ecpay_charged_amount'] ?? 0 ) : 0;
			if ( ! self::$handoff_allowed
				|| ! is_array( $detail )
				|| ! self::browser_owner_matches( $detail, $order_id, $gateway_id, $browser_mtn, $fingerprint )
				|| 'sent' !== ( self::$authorization['state'] ?? null )
				|| ! hash_equals( (string) ( self::$authorization['nonce'] ?? '' ), $nonce )
				|| ! hash_equals( '3002607', $credential_merchant )
				|| 'stage' !== $environment
				|| ! hash_equals( '3002607', $reported_merchant )
				|| ! hash_equals( $browser_mtn, $reported_mtn )
				|| $recorded <= 0 ) {
				return false;
			}
			// 續四：與 production CAS 內同一條（回報金額不等於記錄金額 → amount_mismatch）。
			if ( null !== $reported_amount && $recorded !== $reported_amount ) {
				$reason = 'amount_mismatch';
				return false;
			}
			self::$authorization['state'] = 'handed_off';
			$reason = '';
			return true;
		}
		public static function release_browser_authorization( int $order_id, string $gateway_id, string $mtn, string $fingerprint, string $nonce ): bool {
			unset( $order_id, $gateway_id, $mtn, $fingerprint );
			if ( 'reserved' !== ( self::$authorization['state'] ?? null ) || ! hash_equals( (string) ( self::$authorization['nonce'] ?? '' ), $nonce ) ) { return false; }
			self::$authorization = null;
			return true;
		}
	}
}

namespace {
	$root = str_replace( '\\', '/', dirname( __DIR__, 2 ) );
	require_once $root . '/src/Support/Utf8Text.php';
	require_once $root . '/src/Support/CheckMacValue.php';
	require_once $root . '/src/Support/HttpFormClient.php';
	require_once $root . '/src/Support/EcpayAmount.php';
	require_once $root . '/src/Support/InboundVerification.php';
	require_once $root . '/src/Payment/EcpayPaymentClient.php';
	require_once $root . '/src/Ecpg/EcpgAesCodec.php';
	require_once $root . '/src/Ecpg/EcpgClient.php';
	require_once $root . '/src/Ecpg/EcpgOrderContext.php';
	require_once $root . '/src/Ecpg/EcpgSettlement.php';
	require_once $root . '/src/Api/EcpgPaymentController.php';

	use YangSheep\Ecommerce\Models\YSCreditCard;
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Models\YSSubscription;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentEffects;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService;
	use YangSheep\Ecommerce\Utils\YSLogger;
	use YangSheep\YSCartEcpay\Api\EcpgPaymentController;
	use YangSheep\YSCartEcpay\Ecpg\EcpgAesCodec;
	use YangSheep\YSCartEcpay\Ecpg\EcpgSettlement;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt;
	use YangSheep\YSCartEcpay\Support\OrderPaymentDetail;
	use YangSheep\YSCartEcpay\Support\ScalarColumnWriter;
	use YangSheep\YSCartEcpay\Support\Settings;

	$KEY = 'pwFHCqoQZGmho4w6';
	$IV  = 'EkRm7iFT261dpevs';
	$MTN = 'YSABCDEF1234567890';
	$AFP = substr( hash( 'sha256', 'fixture|' . $MTN ), 0, 32 );
	// 0.5.14 3D 回應修正 續：3D 網址必須是 https 且主機在綠界官方網域內（夾具是 stage），
	// 原本的 https://3d.example/authorize 夾具改用綠界 stage 網域。
	$THREE_D_URL = 'https://ecpg-stage.ecpay.com.tw/Fixture/ThreeD/Authorize';
	// 0.5.14 3D 回應修正 續二：主機只要求以「.ecpay.com.tw」結尾（點號邊界），不寫死主機名；
	// 夾具憑證是 stage，live 主機或沒列過的子網域也要放行，環境仍由交付檢查的商店代號與環境固定。
	$ALLOWED_THREE_D_URLS = [
		'confirm-3d-url-subdomain' => 'https://3ds-acs.ecpay.com.tw/Fixture/ThreeD/Authorize',
		'confirm-3d-url-live-host' => 'https://ecpg.ecpay.com.tw/Fixture/ThreeD/Authorize',
	];
	// 0.5.14 3D 回應修正 續四：DEV R2（訂單 987654710、90 元）在 /ecpg/confirm 記 amount_invalid。
	// 綠界規格 OrderInfo.TradeAmt 型別是 Int（綠界 API 指南 02-payment-ecpg.md:739；:825 範例
	// "TradeAmt": 100、:837 CardInfo "Amount": 100）。以下各格的付款嘗試記錄金額都是 90，3D 回應的金額欄位
	// 換成不同形狀；子程序以 array_replace_recursive 疊到官方 3D 形狀上（值為 null 表示鍵存在、值是 JSON null）。
	$AMOUNT_CELLS = [
		'confirm-3d-amount-int'            => [ 'OrderInfo' => [ 'TradeAmt' => 90 ] ],
		'confirm-3d-amount-digit-string'   => [ 'OrderInfo' => [ 'TradeAmt' => '90' ] ],
		'confirm-3d-amount-leading-zero'   => [ 'OrderInfo' => [ 'TradeAmt' => '090' ] ],
		'confirm-3d-amount-null'           => [ 'OrderInfo' => [ 'TradeAmt' => null ] ],
		'confirm-3d-amount-card-fallback'  => [ 'OrderInfo' => [ 'TradeAmt' => null ], 'CardInfo' => [ 'Amount' => 90 ] ],
		'confirm-3d-amount-decimal-string' => [ 'OrderInfo' => [ 'TradeAmt' => '90.00' ] ],
		// JSON 數字 90.00：json_encode 不會產生這個寫法（90.0 會寫成 90），子程序改寫 JSON 文字後自己加密。
		'confirm-3d-amount-json-decimal'   => [ 'OrderInfo' => [ 'TradeAmt' => '__JSON_NUMBER__' ] ],
		'confirm-3d-amount-float'          => [ 'OrderInfo' => [ 'TradeAmt' => 90.5 ] ],
		'confirm-3d-amount-fraction'       => [ 'OrderInfo' => [ 'TradeAmt' => '90.5' ] ],
		'confirm-3d-amount-negative'       => [ 'OrderInfo' => [ 'TradeAmt' => -90 ] ],
		'confirm-3d-amount-zero-int'       => [ 'OrderInfo' => [ 'TradeAmt' => 0 ] ],
		'confirm-3d-amount-empty'          => [ 'OrderInfo' => [ 'TradeAmt' => '' ] ],
		'confirm-3d-amount-non-numeric'    => [ 'OrderInfo' => [ 'TradeAmt' => 'NT$90' ] ],
		'confirm-3d-amount-mismatch'       => [ 'OrderInfo' => [ 'TradeAmt' => 990 ] ],
		'confirm-3d-amount-both-fields'    => [ 'OrderInfo' => [ 'TradeAmt' => 0 ], 'CardInfo' => [ 'Amount' => 90 ] ],
		// 續五（裁定）：帶通過網址驗證的 ThreeDURL 時，金額 0（int 0 或只含 0 的字串）視同沒回報、跳過這個欄位，
		// 照 TradeAmt → CardInfo.Amount 的順序往下取；都沒有就改用付款嘗試記錄的金額。字串 "0" 見 B27。
		'confirm-3d-amount-zero-padded'    => [ 'OrderInfo' => [ 'TradeAmt' => '000' ] ],
		'confirm-3d-amount-zero-rtn0'      => [ 'RtnCode' => 0, 'RtnMsg' => '請進行 3D 驗證', 'OrderInfo' => [ 'TradeAmt' => 0 ], 'CardInfo' => [ 'Amount' => 0 ] ],
		'confirm-3d-amount-zero-then-mismatch' => [ 'OrderInfo' => [ 'TradeAmt' => 0 ], 'CardInfo' => [ 'Amount' => 80 ] ],
	];

	$make_order = static function ( int $customer_id = 7, string $status = 'pending', int $charged = 1290 ) use ( $MTN ): object {
		$detail = [ 'mer_trade_no' => $MTN, 'ecpay_merchant_trade_no' => $MTN, 'ecpay_charged_amount' => $charged, 'payment_provider' => 'ecpay', 'payment_method' => 'ys_ec_ecpay_ecpg_credit', 'ecpay_merchant_id' => '3002607', 'ecpay_environment' => 'stage', 'ecpay_ecpg_flow' => $customer_id > 0 ? 'bind' : 'pay', 'ecpay_ecpg_member_id' => $customer_id > 0 ? 'YSC' . $customer_id : '' ];
		$order  = (object) [ 'id' => 42, 'order_number' => 'YS-42', 'total' => (string) $charged, 'status' => $status, 'customer_id' => $customer_id, 'user_id' => 70, 'gateway_id' => 'ys_ec_ecpay_ecpg_credit', 'billing_email' => 'b@example.com', 'billing_phone' => '0912345678', 'billing_name' => '王小明', 'billing_country' => 'TW', 'payment_detail' => json_encode( $detail ) ];
		YSOrder::$orders[42]            = $order;
		OrderPaymentDetail::$details[42] = $detail;
		return $order;
	};
	$success_data = static function ( array $overrides = [] ) use ( $MTN ): array {
		return array_replace_recursive( [
			'RtnCode'          => 1,
			'RtnMsg'           => 'Success',
			'PlatformID'       => '',
			'MerchantID'       => '3002607',
			'MerchantMemberID' => 'YSC7',
			'BindCardID'       => 'bindcard0123456789abcdef',
			'IsSameCard'       => false,
			'CardInfo'         => [ 'Card6No' => '431195', 'Card4No' => '2222', 'CardValidYY' => '28', 'CardValidMM' => '12', 'AuthCode' => '777777', 'Gwsr' => 12345678, 'ProcessDate' => '2026/09/10 12:00:05', 'Amount' => 1290, 'Eci' => 5 ],
			'OrderInfo'        => [ 'MerchantTradeNo' => $MTN, 'TradeNo' => '2609101200001234', 'PaymentDate' => '2026/09/10 12:00:05', 'TradeAmt' => 1290, 'PaymentType' => 'Credit', 'TradeDate' => '2026/09/10 12:00:00', 'ChargeFee' => 30, 'TradeStatus' => '1' ],
		], $overrides );
	};
	$envelope = static function ( array $data, string $key, string $iv, int $trans_code = 1 ): string {
		return json_encode( [ 'MerchantID' => '3002607', 'RpHeader' => [ 'Timestamp' => 1234564848 ], 'TransCode' => $trans_code, 'TransMsg' => 'Success', 'Data' => EcpgAesCodec::encrypt( $data, $key, $iv ) ] );
	};

	// ── 子程序：controller 會 exit，所以每個情境各跑一個 PHP ─────────────────
	if ( isset( $argv[1] ) && '--child' === $argv[1] ) {
		$scenario            = (string) $argv[2];
		$GLOBALS['ys_marker'] = (string) $argv[3];
		$order = $make_order();
		$GLOBALS['wpdb']->row = (object) [ 'id' => 42 ];
		$data = $success_data();
		$key  = $KEY;
		switch ( $scenario ) {
			case 'paid-bind':
				break;
			case 'vault-fails':
				YSCreditCard::$create_result = false;
				break;
			case 'rtn-fail':
				$data = $success_data( [ 'RtnCode' => 10100252, 'RtnMsg' => '額度不足' ] );
				unset( $data['BindCardID'] );
				// B-0050：只有查單確認「交易未成立」（10200095）才標失敗；0 是未付款／處理中，不算失敗。
				$GLOBALS['ys_query_trade_status'] = '10200095';
				break;
			case 'unknown-order':
				$GLOBALS['wpdb']->row = null;
				break;
			case 'bad-key':
				$key = 'ejCk326UnaZWKisg';
				break;
			case 'amount-mismatch':
				$data = $success_data( [ 'OrderInfo' => [ 'TradeAmt' => 990 ], 'CardInfo' => [ 'Amount' => 990 ] ] );
				break;
			case 'already-paid':
				$order->status = 'completed';
				// 具名的夾具變更（M05）：同 A9，已入帳的同一筆要訂單記著這一筆的 gateway_trade_no。
				$order->gateway_trade_no = '2609101200001234';
				YSPaymentLifecycleService::$paid_result = [ 'success' => false, 'retryable' => false, 'outcome' => 'rejected', 'from' => 'completed', 'to' => 'processing', 'message' => 'not allowed', 'receipt_id' => '' ];
				break;
			case 'lifecycle-retryable':
				YSPaymentLifecycleService::$paid_result = [ 'success' => false, 'retryable' => true, 'from' => 'pending', 'to' => 'processing', 'message' => 'db' ];
				break;
			case 'result-paid':
				$request = new WP_REST_Request( [ 'ResultData' => $envelope( $data, $key, $IV ) ] );
				( new EcpgPaymentController() )->order_result( $request );
				exit( 97 );
			case 'result-fail':
				$GLOBALS['ys_query_trade_status'] = '10200095';
				$data    = $success_data( [ 'RtnCode' => 10100255, 'RtnMsg' => '報失卡' ] );
				$request = new WP_REST_Request( [ 'ResultData' => $envelope( $data, $key, $IV ) ] );
				( new EcpgPaymentController() )->order_result( $request );
				exit( 97 );
			case 'pay-page':
				$request = new WP_REST_Request( [ 'order' => 42, 'key' => 'key-42', 'attempt' => $MTN, 'afp' => $AFP ] );
				( new EcpgPaymentController() )->pay_page( $request );
				exit( 97 );
			case 'pay-page-bad-key':
				$request = new WP_REST_Request( [ 'order' => 42, 'key' => 'nope', 'attempt' => $MTN, 'afp' => $AFP ] );
				( new EcpgPaymentController() )->pay_page( $request );
				exit( 97 );
			case 'pay-page-saved':
				// 登入 cookie 屬於訂單擁有者（user 70）：付款頁要列出已綁定的卡、帶該使用者的 wp_rest nonce。
				$GLOBALS['ys_cookie_user'] = 70;
				$GLOBALS['ys_cards']       = [ (object) [ 'id' => 14, 'card_last4' => '2222', 'card_brand' => 'visa', 'expire_date' => '12/28', 'status' => 'active' ] ];
				$request = new WP_REST_Request( [ 'order' => 42, 'key' => 'key-42', 'attempt' => $MTN, 'afp' => $AFP ] );
				( new EcpgPaymentController() )->pay_page( $request );
				exit( 97 );
			case 'pay-page-foreign-cookie':
				// 登入的是別人（user 71）：能力網址仍可付款，但不得看到擁有者的卡。
				$GLOBALS['ys_cookie_user'] = 71;
				$GLOBALS['ys_cards']       = [ (object) [ 'id' => 14, 'card_last4' => '2222', 'card_brand' => 'visa', 'expire_date' => '12/28', 'status' => 'active' ] ];
				$request = new WP_REST_Request( [ 'order' => 42, 'key' => 'key-42', 'attempt' => $MTN, 'afp' => $AFP ] );
				( new EcpgPaymentController() )->pay_page( $request );
				exit( 97 );
			case 'charge-saved':
				// REST nonce 已把使用者還原成 70（擁有者）：以綁定卡幕後授權 → paid。
				$GLOBALS['ys_current_user'] = 70;
				$GLOBALS['ys_authority']    = [ 'card_id' => 14, 'raw_token' => 'bindcard0123456789abcdef', 'token_hash' => str_repeat( 'ab', 32 ) ];
				$charge = $success_data();
				unset( $charge['BindCardID'], $charge['MerchantMemberID'], $charge['IsSameCard'] );
				$GLOBALS['ys_remote_response'] = [ 'code' => 200, 'body' => $envelope( $charge, $KEY, $IV ) ];
				$request = new WP_REST_Request( [ 'order' => 42, 'key' => 'key-42', 'attempt' => $MTN, 'afp' => $AFP, 'card_id' => 14 ] );
				( new EcpgPaymentController() )->charge_saved( $request );
				exit( 97 );
			case 'charge-saved-3d':
			case 'charge-saved-3d-credential-drift':
			case 'charge-saved-3d-handoff-lost':
				$GLOBALS['ys_current_user'] = 70;
				$GLOBALS['ys_authority']    = [ 'card_id' => 14, 'raw_token' => 'bindcard0123456789abcdef', 'token_hash' => str_repeat( 'ab', 32 ) ];
				$charge = $success_data( [ 'ThreeDInfo' => [ 'ThreeDURL' => $THREE_D_URL ] ] );
				unset( $charge['BindCardID'], $charge['MerchantMemberID'], $charge['IsSameCard'] );
				$GLOBALS['ys_remote_response'] = [ 'code' => 200, 'body' => $envelope( $charge, $KEY, $IV ) ];
				if ( 'charge-saved-3d-credential-drift' === $scenario ) {
					$GLOBALS['ys_rotate_credentials_after_response'] = true;
				}
				if ( 'charge-saved-3d-handoff-lost' === $scenario ) {
					EcpayPaymentAttempt::$handoff_allowed = false;
				}
				$request = new WP_REST_Request( [ 'order' => 42, 'key' => 'key-42', 'attempt' => $MTN, 'afp' => $AFP, 'card_id' => 14 ] );
				( new EcpgPaymentController() )->charge_saved( $request );
				exit( 97 );
			case 'confirm-3d-official-shape':
			case 'confirm-3d-bad-amount':
			case 'charge-saved-3d-official-shape':
			case 'confirm-3d-rtn0':
			case 'confirm-3d-rtn10300066':
			case 'confirm-3d-rtn0-foreign':
			case 'confirm-3d-url-http':
			case 'confirm-3d-url-foreign':
			case 'confirm-3d-url-live-host':
			case 'confirm-3d-url-subdomain':
			case 'confirm-3d-url-suffix-lookalike':
			case 'confirm-3d-url-embedded-suffix':
			case 'confirm-3d-url-prefix-lookalike':
			case 'confirm-3d-url-port':
			case 'confirm-3d-url-userinfo':
			case 'confirm-3d-url-backslash':
			case 'confirm-3d-amount-int':
			case 'confirm-3d-amount-digit-string':
			case 'confirm-3d-amount-leading-zero':
			case 'confirm-3d-amount-null':
			case 'confirm-3d-amount-card-fallback':
			case 'confirm-3d-amount-decimal-string':
			case 'confirm-3d-amount-json-decimal':
			case 'confirm-3d-amount-float':
			case 'confirm-3d-amount-fraction':
			case 'confirm-3d-amount-negative':
			case 'confirm-3d-amount-zero-int':
			case 'confirm-3d-amount-empty':
			case 'confirm-3d-amount-non-numeric':
			case 'confirm-3d-amount-mismatch':
			case 'confirm-3d-amount-both-fields':
			case 'confirm-3d-amount-zero-padded':
			case 'confirm-3d-amount-zero-rtn0':
			case 'confirm-3d-amount-zero-then-mismatch':
				// 0.5.14 3D 回應修正：綠界 CreatePayment「需 3D 驗證」的官方回應形狀（綠界 API 指南
				// 02-payment-ecpg.md「CreatePayment 成功回應 — 情境 B」）：OrderInfo 只有 MerchantTradeNo，
				// 沒有 TradeAmt，也沒有 CardInfo。DEV T1（訂單 987654708）走的是 /ecpg/confirm。
				$three_d = [
					'RtnCode'    => 1,
					'RtnMsg'     => 'Success',
					'PlatformID' => '',
					'MerchantID' => '3002607',
					'OrderInfo'  => [ 'MerchantTradeNo' => $MTN ],
					'ThreeDInfo' => [ 'ThreeDURL' => $THREE_D_URL ],
				];
				if ( 'confirm-3d-bad-amount' === $scenario ) {
					$three_d['OrderInfo']['TradeAmt'] = '0';
				}
				// 0.5.14 3D 回應修正 續（F2）：ThreeDURL 不是空字串時 RtnCode 可能不是 1（02-payment-ecpg.md:870-871、
				// 15-troubleshooting.md:455「通常為 0」），仍要走 3D 交付。
				if ( in_array( $scenario, [ 'confirm-3d-rtn0', 'confirm-3d-rtn0-foreign' ], true ) ) {
					$three_d['RtnCode'] = 0;
					$three_d['RtnMsg']  = '請進行 3D 驗證';
				}
				if ( 'confirm-3d-rtn10300066' === $scenario ) {
					$three_d['RtnCode'] = 10300066;
					$three_d['RtnMsg']  = '交易付款結果待確認中';
				}
				$bad_three_d_urls = [
					'confirm-3d-rtn0-foreign'         => 'https://evil.example/Fixture/ThreeD/Authorize',
					'confirm-3d-url-http'             => 'http://ecpg-stage.ecpay.com.tw/Fixture/ThreeD/Authorize',
					'confirm-3d-url-foreign'          => 'https://evil.example/Fixture/ThreeD/Authorize',
					'confirm-3d-url-suffix-lookalike' => 'https://ecpay.com.tw.evil.example/Fixture/ThreeD/Authorize',
					// 續三 P3-1：主機「中間」帶 .ecpay.com.tw（有前導點）。結尾判斷被改成「包含」（審者變異 J1）時只有這一格會被放行。
					'confirm-3d-url-embedded-suffix'  => 'https://ecpg-stage.ecpay.com.tw.evil.example/Fixture/ThreeD/Authorize',
					'confirm-3d-url-prefix-lookalike' => 'https://xecpay.com.tw/Fixture/ThreeD/Authorize',
					'confirm-3d-url-port'             => 'https://ecpg-stage.ecpay.com.tw:8443/Fixture/ThreeD/Authorize',
					'confirm-3d-url-userinfo'         => 'https://evil.example@ecpg-stage.ecpay.com.tw/Fixture/ThreeD/Authorize',
					'confirm-3d-url-backslash'        => 'https://evil.example\\@ecpg-stage.ecpay.com.tw/Fixture/ThreeD/Authorize',
				];
				if ( isset( $bad_three_d_urls[ $scenario ] ) ) {
					$three_d['ThreeDInfo']['ThreeDURL'] = $bad_three_d_urls[ $scenario ];
				}
				if ( isset( $ALLOWED_THREE_D_URLS[ $scenario ] ) ) {
					$three_d['ThreeDInfo']['ThreeDURL'] = $ALLOWED_THREE_D_URLS[ $scenario ];
				}
				if ( isset( $AMOUNT_CELLS[ $scenario ] ) ) {
					// 續四：記錄金額 90（DEV R2 的訂單金額），回應金額欄位依 $AMOUNT_CELLS。
					$make_order( 7, 'pending', 90 );
					$three_d = array_replace_recursive( $three_d, $AMOUNT_CELLS[ $scenario ] );
				}
				$GLOBALS['ys_remote_response'] = [ 'code' => 200, 'body' => $envelope( $three_d, $KEY, $IV ) ];
				if ( 'confirm-3d-amount-json-decimal' === $scenario ) {
					// 續四：Data 的 JSON 文字裡 TradeAmt 是數字 90.00。照 EcpgAesCodec::encrypt 的步驟
					// （src/Ecpg/EcpgAesCodec.php:39-49：JSON → urlencode → AES-128-CBC → base64）手動加密。
					$json_text = str_replace( '"TradeAmt":"__JSON_NUMBER__"', '"TradeAmt":90.00', (string) json_encode( $three_d ) );
					$cipher    = base64_encode( (string) openssl_encrypt( urlencode( $json_text ), 'AES-128-CBC', $KEY, OPENSSL_RAW_DATA, $IV ) );
					$GLOBALS['ys_remote_response'] = [ 'code' => 200, 'body' => json_encode( [ 'MerchantID' => '3002607', 'RpHeader' => [ 'Timestamp' => 1234564848 ], 'TransCode' => 1, 'TransMsg' => 'Success', 'Data' => $cipher ] ) ];
				}
				if ( 'charge-saved-3d-official-shape' === $scenario ) {
					$GLOBALS['ys_current_user'] = 70;
					$GLOBALS['ys_authority']    = [ 'card_id' => 14, 'raw_token' => 'bindcard0123456789abcdef', 'token_hash' => str_repeat( 'ab', 32 ) ];
					$request = new WP_REST_Request( [ 'order' => 42, 'key' => 'key-42', 'attempt' => $MTN, 'afp' => $AFP, 'card_id' => 14 ] );
					( new EcpgPaymentController() )->charge_saved( $request );
					exit( 97 );
				}
				$request = new WP_REST_Request( [ 'order' => 42, 'key' => 'key-42', 'attempt' => $MTN, 'afp' => $AFP, 'pay_token' => 'paytoken0123456789' ] );
				( new EcpgPaymentController() )->confirm( $request );
				exit( 97 );
			case 'confirm-fail-no-3d-absent':
			case 'confirm-fail-no-3d-empty':
			case 'confirm-fail-no-3d-blank':
				// 0.5.14 3D 回應修正 續（F2）：沒有 ThreeDURL（不存在、空字串、只有空白）且 RtnCode≠1，照舊判失敗。
				$fail = $success_data( [ 'RtnCode' => 10100252, 'RtnMsg' => '額度不足' ] );
				unset( $fail['BindCardID'], $fail['MerchantMemberID'], $fail['IsSameCard'] );
				if ( 'confirm-fail-no-3d-empty' === $scenario ) {
					$fail['ThreeDInfo'] = [ 'ThreeDURL' => '' ];
				}
				if ( 'confirm-fail-no-3d-blank' === $scenario ) {
					$fail['ThreeDInfo'] = [ 'ThreeDURL' => '   ' ];
				}
				$GLOBALS['ys_remote_response'] = [ 'code' => 200, 'body' => $envelope( $fail, $KEY, $IV ) ];
				$request = new WP_REST_Request( [ 'order' => 42, 'key' => 'key-42', 'attempt' => $MTN, 'afp' => $AFP, 'pay_token' => 'paytoken0123456789' ] );
				( new EcpgPaymentController() )->confirm( $request );
				exit( 97 );
			case 'confirm-no-3d-amount-zero':
				// 續五：沒有 ThreeDURL 的成功回應帶金額 0，照舊拒絕（走 EcpgSettlement::apply 的金額核對，不交付）。
				$make_order( 7, 'pending', 90 );
				$no_three_d = $success_data( [ 'OrderInfo' => [ 'TradeAmt' => 0 ], 'CardInfo' => [ 'Amount' => 0 ] ] );
				unset( $no_three_d['BindCardID'], $no_three_d['MerchantMemberID'], $no_three_d['IsSameCard'] );
				$GLOBALS['ys_remote_response'] = [ 'code' => 200, 'body' => $envelope( $no_three_d, $KEY, $IV ) ];
				$request = new WP_REST_Request( [ 'order' => 42, 'key' => 'key-42', 'attempt' => $MTN, 'afp' => $AFP, 'pay_token' => 'paytoken0123456789' ] );
				( new EcpgPaymentController() )->confirm( $request );
				exit( 97 );
			case 'charge-saved-anon':
				// 沒有登入身分：能力網址不足以扣一張存好的卡。
				$GLOBALS['ys_current_user'] = 0;
				$GLOBALS['ys_authority']    = [ 'card_id' => 14, 'raw_token' => 'bindcard0123456789abcdef', 'token_hash' => str_repeat( 'ab', 32 ) ];
				$request = new WP_REST_Request( [ 'order' => 42, 'key' => 'key-42', 'attempt' => $MTN, 'afp' => $AFP, 'card_id' => 14 ] );
				( new EcpgPaymentController() )->charge_saved( $request );
				exit( 97 );
			case 'pay-page-paid':
				$order->status = 'processing';
				$request       = new WP_REST_Request( [ 'order' => 42, 'key' => 'key-42' ] );
				( new EcpgPaymentController() )->pay_page( $request );
				exit( 97 );
			default:
				fwrite( STDERR, 'unknown scenario' );
				exit( 98 );
		}
		$body    = $envelope( $data, $key, $IV );
		$request = new WP_REST_Request( [], $body );
		( new EcpgPaymentController() )->return_notify( $request );
		exit( 97 );
	}

	$pass   = 0;
	$fail   = 0;
	require_once __DIR__ . '/fixtures/child_output.php';
	$child  = []; // 最近一個子行程；檢查沒過時印一次。
	$assert = static function ( bool $ok, string $label ) use ( &$pass, &$fail, &$child ): void {
		if ( $ok ) { ++$pass; echo "  PASS  {$label}\n"; return; }
		++$fail; echo "  FAIL  {$label}\n" . ecpay_child_output( $child );
		$child = [];
	};
	$run = static function ( string $scenario ) use ( &$child ): array {
		$marker = tempnam( sys_get_temp_dir(), 'ys-ecpg-' );
		file_put_contents( $marker, '' );
		$command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir() ];
		// 子行程用 -n 起，父行程外掛載入的 openssl 要再載一次；內建在 PHP 裡的（Linux 找不到 openssl.so）不用。
		if ( extension_loaded( 'openssl' ) && ( 'Windows' === PHP_OS_FAMILY || is_file( ini_get( 'extension_dir' ) . '/openssl.so' ) ) ) {
			$command = array_merge( $command, [
				'-d',
				'extension_dir="' . (string) ini_get( 'extension_dir' ) . '"',
				'-d',
				'extension=openssl',
			] );
		}
		$command = array_merge( $command, [ '-d', 'display_errors=stderr', __FILE__, '--child', $scenario, $marker ] );
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'cannot start child' );
		}
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit  = proc_close( $process );
		$lines = array_values( array_filter( explode( "\n", (string) file_get_contents( $marker ) ) ) );
		@unlink( $marker );
		$find = static function ( string $prefix ) use ( $lines ): array {
			$out = [];
			foreach ( $lines as $line ) {
				if ( str_starts_with( $line, $prefix ) ) {
					$out[] = substr( $line, strlen( $prefix ) );
				}
			}
			return $out;
		};
		$child = [ $scenario => [ 'exit' => $exit, 'stderr' => $stderr, 'log' => $find( 'log:error:' ), 'stdout' => $stdout ] ];
		return [ 'stdout' => $stdout, 'stderr' => $stderr, 'exit' => $exit, 'lines' => $lines, 'status' => $find( 'status:' ), 'paid' => $find( 'paid:' ), 'failed' => $find( 'failed:' ), 'vault' => $find( 'vault:' ), 'redirect' => $find( 'redirect:' ), 'errors' => $find( 'log:error:' ), 'columns' => $find( 'column:' ) ];
	};

	echo "## v058 ECPG settlement and callbacks\n";

	// ── A. EcpgSettlement::apply（同一 process）────────────────────────────────
	$reset = static function (): void {
		YSOrder::$orders = [];
		OrderPaymentDetail::$details = [];
		OrderPaymentDetail::$persist = true;
		ScalarColumnWriter::$writes  = [];
		ScalarColumnWriter::$persist = true;
		YSPaymentLifecycleService::$calls       = [];
		YSPaymentLifecycleService::$paid_result = [ 'success' => true, 'retryable' => false, 'from' => 'pending', 'to' => 'processing', 'message' => '', 'receipt_id' => 'receipt-42' ];
		YSPaymentEffects::$enroll_result = true;
		YSPaymentEffects::$enrolled = [];
		YSPaymentEffects::$effects = [];
		YSPaymentEffects::$run_calls = 0;
		YSPaymentDetailStore::$readable = true;
		YSPaymentDetailStore::$detail = [ '_ys_payment_effects' => [ 'receipt-42' => [ 'target' => 'processing', 'effects' => [] ] ] ];
		EcpayPaymentAttempt::$owner_current = true;
		EcpayPaymentAttempt::$authorization = null;
		YSCreditCard::$created       = [];
		YSCreditCard::$create_result = 77;
		YSSubscription::$bind_result = true;
		YSSubscription::$bind_calls = [];
		YSLogger::$entries = [];
		Settings::$credentials = [ 'test_mode' => true, 'merchant_id' => '3002607', 'hash_key' => 'pwFHCqoQZGmho4w6', 'hash_iv' => 'EkRm7iFT261dpevs' ];
		$GLOBALS['ys_rotate_credentials_after_response'] = false;
	};

	if ( '--amount-contract' === ( $argv[1] ?? '' ) ) {
		$client = new \YangSheep\YSCartEcpay\Payment\EcpayPaymentClient();
		$query = static function ( string $amount ) use ( $client, $MTN ): array {
			$params = [ 'MerchantID' => '3002607', 'MerchantTradeNo' => $MTN, 'TradeStatus' => '1', 'TradeNo' => 'test-payment-42', 'TradeAmt' => $amount ];
			$creds  = Settings::payment_credentials();
			$params['CheckMacValue'] = \YangSheep\YSCartEcpay\Support\CheckMacValue::generate( $params, $creds['hash_key'], $creds['hash_iv'], 'sha256' );
			$GLOBALS['ys_remote_response'] = [ 'code' => 200, 'body' => http_build_query( $params ) ];
			return $client->query_trade( $MTN );
		};
		$reset();
		// 整合（27db9384 併入候選線）：候選線的 three_d_response() 先驗 3D 網址主機（只收 .ecpay.com.tw），
		// 原本的 https://bank.invalid/3d 會在網址關就回 pending，A06～A08 會變成不看金額也過。改用通過網址驗證的
		// $THREE_D_URL，讓 A05～A08 真的走到金額交付檢查。
		$threed = static function ( mixed $amount, int $charged ) use ( $reset, $make_order, $success_data, $MTN, $AFP, $THREE_D_URL ): array {
			$reset();
			$order = $make_order( 7, 'pending', $charged );
			$nonce = EcpayPaymentAttempt::claim_browser_authorization( 42, $order->gateway_id, $MTN, $AFP, 'hosted' );
			EcpayPaymentAttempt::authorize_browser_send( 42, $order->gateway_id, $MTN, $AFP, $nonce );
			$result = [
				'outcome' => 'success',
				'credential_context' => [ 'merchant_id' => '3002607', 'environment' => 'stage' ],
				'data' => $success_data( [
					'OrderInfo' => [ 'TradeAmt' => $amount ],
					'ThreeDInfo' => [ 'ThreeDURL' => $THREE_D_URL ],
				] ),
			];
			$response = new ReflectionMethod( EcpgPaymentController::class, 'authorization_response' );
			return $response->invoke( new EcpgPaymentController(), $order, $result, 'ecpg_confirm', $MTN, $AFP, $nonce );
		};
		$overflow = (string) PHP_INT_MAX . '0';
		$assert( true === $query( '90' )['success'], 'A01 AIO signed exact integer remains paid evidence' );
		$signed = $query( '090' );
		$assert( false === $signed['success'] && true === $signed['mac_verified'], 'A02 AIO signed leading zero is invalid evidence' );
		$assert( false === $query( $overflow )['success'], 'A03 AIO signed integer overflow is invalid evidence' );
		$assert( false === $query( '90.50' )['success'], 'A04 AIO signed fractional amount is invalid evidence' );
		$assert( 'redirect' === $threed( '90', 90 )[0]['status'], 'A05 ECPG canonical 3D handoff stays available' );
		// 整合：另核唯一一筆 warning 是交付檢查拒絕（不是 3D 網址不合格），證明是金額那一關擋下。
		$handoff_refused = [ [ 'warning', 'ECPG 3D 回應未通過目前付款嘗試的原子交付檢查' ] ];
		$assert( 'pending' === $threed( '090', 90 )[0]['status'] && [] === YSPaymentLifecycleService::$calls && $handoff_refused === YSLogger::$entries, 'A06 ECPG 3D leading zero never hands off' );
		$assert( 'pending' === $threed( $overflow, PHP_INT_MAX )[0]['status'] && [] === YSPaymentLifecycleService::$calls && $handoff_refused === YSLogger::$entries, 'A07 ECPG 3D overflow cannot alias the amount ceiling' );
		$assert( 'pending' === $threed( 90.0, 90 )[0]['status'] && [] === YSPaymentLifecycleService::$calls && $handoff_refused === YSLogger::$entries, 'A08 ECPG 3D rejects a floating point provider field' );
		$reset();
		$order = $make_order( 7, 'pending', 90 );
		$cancel = $success_data( [ 'RtnCode' => 1001, 'RtnMsg' => 'Fixture issuer verification incomplete' ] );
		unset( $cancel['OrderInfo']['TradeAmt'], $cancel['CardInfo']['Amount'] );
		$outcome = EcpgSettlement::apply( $order, $cancel, 'ecpg_result' );
		$assert( 'rejected' === $outcome['status'] && 'pending' === $order->status && [] === YSPaymentLifecycleService::$calls
			&& [] === ScalarColumnWriter::$writes && [ [ 'warning', '付款驗證未完成，未標記已付' ] ] === YSLogger::$entries, 'A09 3D browser cancel keeps pending and logs verification incomplete' );
		$reset();
		$order = $make_order( 7, 'pending', 90 );
		$wrong = $success_data( [ 'OrderInfo' => [ 'TradeAmt' => 91 ] ] );
		$outcome = EcpgSettlement::apply( $order, $wrong, 'ecpg_result' );
		// 整合（d416b9ca，M05／12-04 裁定）：回報已付款卻綁不上目前付款嘗試時，K01 線改回可重送的 unapplied
		// （ReturnURL 不 ACK）並另記 CRITICAL；解析線的金額不符診斷照樣先記。A10、A22、A36 期望值由 rejected 改為
		// unapplied＋兩筆 error（第一筆仍是金額不符）。
		$mismatch_then_unapplied = static function ( array $outcome ): bool {
			return 'unapplied' === $outcome['status'] && [] === YSPaymentLifecycleService::$calls && 2 === count( YSLogger::$entries )
				&& [ 'error', 'ECPG 授權金額與建單金額不符，拒絕標記已付' ] === YSLogger::$entries[0]
				&& 'error' === YSLogger::$entries[1][0] && str_starts_with( YSLogger::$entries[1][1], 'CRITICAL: ECPG 綠界回報已付款，但沒有記到這張訂單' );
		};
		$assert( $mismatch_then_unapplied( $outcome ), 'A10 a reported authorization mismatch keeps its mismatch diagnosis' );
		$reset();
		$order = $make_order( 7, 'pending', 90 );
		$legitimate = $success_data( [ 'OrderInfo' => [ 'TradeAmt' => '90' ] ] );
		// 整合：候選線的 ReturnURL 成功回呼先查單（v0.5.14 H-4），查單金額要與這張 90 元訂單相符。
		$GLOBALS['ys_query_trade_amount'] = 90;
		$outcome = EcpgSettlement::apply( $order, $legitimate, 'ecpg_return' );
		unset( $GLOBALS['ys_query_trade_amount'] );
		$assert( 'paid' === $outcome['status'] && 90.0 === ( YSPaymentLifecycleService::$calls[0][2]['paid_amount'] ?? null ), 'A11 ECPG canonical signed string settles with the original amount' );
		$assert( 90 === \YangSheep\YSCartEcpay\Ecpg\EcpgOrderContext::canonical_amount( '90.00' ), 'A12 exact order DB decimal text stays valid' );
		$assert( ! $client::is_canonical_twd( 90.0000000001 ), 'A13 outbound float cannot silently drop a small fraction' );
		$assert( ! $client::is_canonical_twd( (float) PHP_INT_MAX ), 'A14 float at the rounded integer ceiling cannot wrap' );
		if ( PHP_INT_SIZE >= 8 ) {
			$assert( 9007199254740993 === \YangSheep\YSCartEcpay\Ecpg\EcpgOrderContext::canonical_amount( '9007199254740993.00' ), 'A15 DB integer text never rounds through float' );
		}
		$close_status = static function ( array $rows ) use ( $client ): array {
			Settings::$credentials['credit_check_code'] = 'offline-fixture';
			$GLOBALS['ys_remote_response'] = [ 'code' => 200, 'body' => json_encode( [
				'RtnMsg' => '',
				'RtnValue' => [ 'TradeID' => 4242, 'amount' => 90, 'status' => '已授權', 'close_data' => $rows ],
			], JSON_PRESERVE_ZERO_FRACTION ) ];
			return $client->query_credit_close_status( '4242', 90 );
		};
		$first_close_row = [ 'status' => '要關帳', 'amount' => '90' ];
		$close = $close_status( [ $first_close_row, [ 'status' => '已關帳', 'amount' => '0' ] ] );
		$assert( true === $close['success'] && 'to_close' === $close['state'], 'A16 credit query skips an exact zero placeholder' );
		$close = $close_status( [ $first_close_row, [ 'status' => '已關帳', 'amount' => '90.50' ] ] );
		$assert( false === $close['success'] && 'unknown' === $close['state'], 'A17 invalid latest close row cannot silently change the refund plan' );
		$close = $close_status( [ $first_close_row, [ 'status' => '已關帳', 'amount' => '090' ] ] );
		$assert( false === $close['success'] && 'unknown' === $close['state'], 'A18 leading zero close row cannot silently change the refund plan' );
		// 父版規則：0 與負金額紀錄略過，以最後一筆正金額紀錄的狀態為準；只有格式明確的非正整數才略過。
		$close = $close_status( [ $first_close_row, [ 'status' => '已關帳', 'amount' => 0 ] ] );
		$assert( true === $close['success'] && 'to_close' === $close['state'], 'A24 credit query skips an integer zero placeholder' );
		$close = $close_status( [ $first_close_row, [ 'status' => '已關帳', 'amount' => -50 ] ] );
		$assert( true === $close['success'] && 'to_close' === $close['state'], 'A25 integer negative close row is skipped and the last positive status decides' );
		$close = $close_status( [ $first_close_row, [ 'status' => '已關帳', 'amount' => '-50' ] ] );
		$assert( true === $close['success'] && 'to_close' === $close['state'], 'A26 canonical negative text close row is skipped and the last positive status decides' );
		$close = $close_status( [ [ 'status' => '已關帳', 'amount' => '-50' ], $first_close_row ] );
		$assert( true === $close['success'] && 'to_close' === $close['state'], 'A27 a negative row before the last positive row does not end the scan' );
		$close = $close_status( [ [ 'status' => '已關帳', 'amount' => -50 ] ] );
		$assert( true === $close['success'] && 'authorized' === $close['state'], 'A28 only non-positive rows fall back to the top-level status' );
		foreach ( [ 'A29' => '-050', 'A30' => '-5.0', 'A31' => '-0', 'A32' => ' -50', 'A33' => "-50\n", 'A34' => -50.0, 'A35' => '+50' ] as $case => $unclear_amount ) {
			$close = $close_status( [ $first_close_row, [ 'status' => '已關帳', 'amount' => $unclear_amount ] ] );
			$assert( false === $close['success'] && 'unknown' === $close['state'], $case . ' unclear non-positive close amount stays unknown' );
		}
		foreach ( [ 'A19' => 0, 'A20' => '0', 'A21' => '' ] as $case => $unreported_amount ) {
			$reset();
			$order = $make_order( 7, 'pending', 90 );
			$empty_reply = $cancel;
			$empty_reply['OrderInfo']['TradeAmt'] = $unreported_amount;
			$outcome = EcpgSettlement::apply( $order, $empty_reply, 'ecpg_result' );
			$assert( 'rejected' === $outcome['status'] && 'pending' === $order->status && [] === YSPaymentLifecycleService::$calls
				&& [] === ScalarColumnWriter::$writes && [ [ 'warning', '付款驗證未完成，未標記已付' ] ] === YSLogger::$entries, $case . ' browser cancel with empty amount spelling stays pending' );
		}
		$reset();
		$order = $make_order( 7, 'pending', 90 );
		$no_amount_success = $cancel;
		$no_amount_success['RtnCode'] = 1;
		$outcome = EcpgSettlement::apply( $order, $no_amount_success, 'ecpg_result' );
		$assert( $mismatch_then_unapplied( $outcome ), 'A22 browser success without amount stays a mismatch' );
		// 3D 取消時 ReturnURL 與 OrderResultURL 各來一筆；兩筆都沒帶金額，都不是金額不符。
		$reset();
		$order = $make_order( 7, 'pending', 90 );
		$outcome = EcpgSettlement::apply( $order, $cancel, 'ecpg_return' );
		$assert( 'rejected' === $outcome['status'] && 'pending' === $order->status && [] === YSPaymentLifecycleService::$calls
			&& [] === ScalarColumnWriter::$writes && [ [ 'warning', '付款驗證未完成，未標記已付' ] ] === YSLogger::$entries, 'A23 3D cancel on the signed ReturnURL keeps pending and logs verification incomplete' );
		$reset();
		$order = $make_order( 7, 'pending', 90 );
		$outcome = EcpgSettlement::apply( $order, $success_data( [ 'OrderInfo' => [ 'TradeAmt' => 91 ], 'CardInfo' => [ 'Amount' => 91 ] ] ), 'ecpg_return' );
		$assert( $mismatch_then_unapplied( $outcome ), 'A36 ReturnURL reporting a different amount keeps the mismatch diagnosis' );
		$reset();
		$order = $make_order( 7, 'pending', 90 );
		$failed_other_amount = $success_data( [ 'RtnCode' => 1001, 'RtnMsg' => 'Fixture issuer verification incomplete', 'OrderInfo' => [ 'TradeAmt' => 91 ], 'CardInfo' => [ 'Amount' => 91 ] ] );
		$outcome = EcpgSettlement::apply( $order, $failed_other_amount, 'ecpg_return' );
		$assert( 'rejected' === $outcome['status'] && [] === YSPaymentLifecycleService::$calls
			&& [ [ 'error', 'ECPG 授權金額與建單金額不符，拒絕標記已付' ] ] === YSLogger::$entries, 'A37 ReturnURL failure reporting a different amount keeps the mismatch diagnosis' );
		$reset();
		$order = $make_order( 7, 'pending', 90 );
		$zero_return = $cancel;
		$zero_return['OrderInfo']['TradeAmt'] = '0';
		$outcome = EcpgSettlement::apply( $order, $zero_return, 'ecpg_return' );
		$assert( 'rejected' === $outcome['status'] && 'pending' === $order->status && [] === YSPaymentLifecycleService::$calls
			&& [ [ 'warning', '付款驗證未完成，未標記已付' ] ] === YSLogger::$entries, 'A38 ReturnURL cancel with a zero amount spelling logs verification incomplete' );
		// 整合（R3 審件觀察 O-1）：「沒帶金額＝驗證未完成」只限瀏覽器 3D 回呼（ReturnURL／OrderResultURL）；
		// 站內同步授權（ecpg_confirm、ecpg_charge_saved）沒帶金額仍記金額不符。
		foreach ( [ 'A39' => 'ecpg_confirm', 'A40' => 'ecpg_charge_saved' ] as $case => $sync_source ) {
			$reset();
			$order = $make_order( 7, 'pending', 90 );
			$outcome = EcpgSettlement::apply( $order, $cancel, $sync_source );
			$assert( 'rejected' === $outcome['status'] && 'pending' === $order->status && [] === YSPaymentLifecycleService::$calls
				&& [ [ 'error', 'ECPG 授權金額與建單金額不符，拒絕標記已付' ] ] === YSLogger::$entries, $case . ' ' . $sync_source . ' failure without amount keeps the mismatch diagnosis' );
		}
		echo "amount-contract pass={$pass} fail={$fail}\n";
		exit( $fail > 0 ? 1 : 0 );
	}

	$reset();
	$order = $make_order();
	$r     = EcpgSettlement::apply( $order, $success_data(), 'ecpg_return' );
	$assert( 'paid' === $r['status'] && 'done' === $r['vault'] && false === $r['retryable'], 'A1 happy path → paid, vault done' );
	$call = YSPaymentLifecycleService::$calls[0] ?? null;
	$assert( is_array( $call ) && 'paid' === $call[0] && 42 === $call[1] && 'webhook_ecpg_return' === $call[3], 'A2 mark_paid called for the order with a webhook_ reason' );
	$dto = $call[2] ?? [];
	$assert( '2609101200001234' === ( $dto['trade_no'] ?? null ) && '2609101200001234' === ( $dto['gateway_trade_no'] ?? null ) && $MTN === ( $dto['mer_trade_no'] ?? null ) && 1290.0 === ( $dto['paid_amount'] ?? null ) && '2222' === ( $dto['card_4no'] ?? null ) && '777777' === ( $dto['auth_code'] ?? null ) && 'credit_card' === ( $dto['payment_type'] ?? null ), 'A3 DTO carries trade no, mer_trade_no, paid amount, card tail, auth code' );
	$d = OrderPaymentDetail::$details[42];
	$assert( '12345678' === ( $d['gwsr'] ?? null ) && '5' === ( $d['ecpay_eci'] ?? null ) && '777777' === ( $d['ecpay_auth_code'] ?? null ) && 'Credit' === ( $d['ecpay_payment_type'] ?? null ) && 'ecpg_return' === ( $d['ecpay_ecpg_source'] ?? null ), 'A4 authorization evidence (gwsr/eci/auth code/type/source) persisted via CAS' );
	$assert( ! array_key_exists( 'BindCardID', $d ) && ! str_contains( json_encode( $d ), 'bindcard0123456789abcdef' ), 'A5 BindCardID never lands in payment_detail' );
	$assert(
		[ 'gateway_trade_no' => '2609101200001234', 'gateway_id' => 'ys_ec_ecpay_ecpg_credit' ] === ( $call[5]['columns'] ?? null )
		&& [ 'gateway_id' => 'ys_ec_ecpay_ecpg_credit' ] === ( $call[5]['expected_column_values'] ?? null )
		&& [] === ScalarColumnWriter::$writes,
		'A6 gateway identity, gateway_trade_no and callback detail are part of the same lifecycle CAS'
	);
	$card = YSCreditCard::$created[0] ?? [];
	$assert( 'bindcard0123456789abcdef' === ( $card['token'] ?? null ) && 'ys_ec_ecpay_ecpg_credit' === ( $card['gateway_id'] ?? null ) && 7 === ( $card['customer_id'] ?? null ) && 70 === ( $card['user_id'] ?? null ) && true === ( $card['is_default'] ?? null ), 'A7 vault: BindCardID is the token, owner + gateway bound, set as default' );
	$assert( '2222' === ( $card['card_last4'] ?? null ) && 'visa' === ( $card['card_brand'] ?? null ) && '12/28' === ( $card['expire_date'] ?? null ), 'A8 vault metadata: last4, brand from BIN, expiry MM/YY' );
	$assert( [ [ 42, 7, 70, 'ys_ec_ecpay_ecpg_credit', 77 ] ] === YSSubscription::$bind_calls, 'A8b receipt runner binds the exact vaulted card to subscriptions from this initial order' );
	$assert( [ [ 42, 'receipt-42', 'ecpg_card_vault' ] ] === YSPaymentEffects::$enrolled && 'done' === ( YSPaymentEffects::$effects['ecpg_card_vault']['state'] ?? '' ), 'A8c provider-only card binding is enrolled and completed on the payment receipt' );

	$reset();
	$order = $make_order();
	YSSubscription::$bind_result = false;
	$r = EcpgSettlement::apply( $order, $success_data(), 'ecpg_return' );
	$assert( 'paid' === $r['status'] && 'failed' === $r['vault'] && 'failed' === ( YSPaymentEffects::$effects['ecpg_card_vault']['state'] ?? '' ), 'A8d materialization-pending binding remains failed so ReturnURL retry can resume it' );
	YSSubscription::$bind_result = true;
	$r = EcpgSettlement::apply( $order, $success_data(), 'ecpg_return' );
	$assert( 'done' === $r['vault'] && 'done' === ( YSPaymentEffects::$effects['ecpg_card_vault']['state'] ?? '' ) && 2 === count( YSSubscription::$bind_calls ), 'A8e replay resumes the same receipt and completes initial subscription binding' );
	$created_after_done = count( YSCreditCard::$created );
	$r = EcpgSettlement::apply( $order, $success_data(), 'ecpg_return' );
	$assert( 'done' === $r['vault'] && $created_after_done === count( YSCreditCard::$created ) && 2 === count( YSSubscription::$bind_calls ), 'A8f completed receipt replay does not repeat vault or binding work' );

	$reset();
	$order = $make_order();
	$renewal_detail = json_decode( (string) $order->payment_detail, true );
	$renewal_detail['type'] = 'subscription_renewal';
	$order->payment_detail = json_encode( $renewal_detail );
	$r = EcpgSettlement::apply( $order, $success_data(), 'ecpg_return' );
	$assert( 'paid' === $r['status'] && 'done' === $r['vault'] && 1 === count( YSCreditCard::$created ) && [] === YSSubscription::$bind_calls, 'A8g renewal BindCardID is vaulted without replacing or waiting on the initial subscription mandate' );

	$reset();
	$order = $make_order();
	$custom_detail = json_decode( (string) $order->payment_detail, true );
	$custom_detail['source'] = 'subscription_custom';
	$order->payment_detail = json_encode( $custom_detail );
	$r = EcpgSettlement::apply( $order, $success_data(), 'ecpg_return' );
	$assert( 'paid' === $r['status'] && 'done' === $r['vault'] && 1 === count( YSCreditCard::$created ) && [] === YSSubscription::$bind_calls, 'A8h custom subscription BindCardID is vaulted without mutating the existing mandate' );

	$reset();
	$order = $make_order( 7, 'completed' );
	// 具名的夾具變更（M05）：「已入帳的同一筆」要訂單真的記著這一筆——原本付款的 CAS 一起寫下的 gateway_trade_no。
	// 原夾具沒有這個欄位，修正後無法證明是同一筆，會回 unapplied；期望值不變。
	$order->gateway_trade_no = '2609101200001234';
	YSPaymentLifecycleService::$paid_result = [ 'success' => false, 'retryable' => false, 'outcome' => 'rejected', 'from' => 'completed', 'to' => 'processing', 'message' => 'not allowed', 'receipt_id' => '' ];
	$r = EcpgSettlement::apply( $order, $success_data(), 'ecpg_result' );
	$assert( 'already_paid' === $r['status'] && 'done' === $r['vault'] && [ 42, 'receipt-42', 'ecpg_card_vault' ] === ( YSPaymentEffects::$enrolled[0] ?? [] ), 'A9 fulfilled duplicate resumes the original durable paid receipt when Core rejects processing transition' );

	$reset();
	$order = $make_order( 7, 'shipping' );
	$order->gateway_trade_no = '2609101200001234';
	YSPaymentLifecycleService::$paid_result = [ 'success' => false, 'retryable' => false, 'outcome' => 'rejected', 'from' => 'shipping', 'to' => 'processing', 'message' => 'not allowed', 'receipt_id' => '' ];
	YSPaymentDetailStore::$detail = [];
	$r = EcpgSettlement::apply( $order, $success_data(), 'ecpg_return' );
	// 具名的期望變更（M05）：原本斷言 already_paid＋vault failed。沒有這次付款嘗試的收據就不能證明同一筆已入帳，
	// 不得稱 already_paid：改成 unapplied（可重送、不存卡、vault skipped）。夾具同 A9 補上 gateway_trade_no，讓這格只差在收據。
	// 具名的期望變更（12-05 裁定 R5-1）：上一行說的 unapplied 改成：訂單列記的就是這一筆、但沒有收據時不准直接當重送，
	// 先查單；查單核實後在寫入的 CAS 裡做同一筆證明，這份付款明細沒有記交易編號與實付金額，證明不了＝possible_duplicate（付款明細
	// ecpay_ecpg_late_paid 一筆＋訂單備註），回 recorded（不可重送）。「不得稱 already_paid」「不存卡、不造收據」不變。
	$late_a9a  = OrderPaymentDetail::$details[42]['ecpay_ecpg_late_paid'] ?? null;
	$notes_a9a = OrderPaymentDetail::$details[42]['notes'] ?? null;
	$assert( 'recorded' === $r['status'] && false === $r['retryable'] && 'skipped' === $r['vault'] && [] === YSCreditCard::$created && [] === YSPaymentEffects::$enrolled && is_array( $late_a9a ) && 1 === count( $late_a9a ) && 'possible_duplicate' === ( $late_a9a[0]['kind'] ?? null ) && is_array( $notes_a9a ) && 1 === count( $notes_a9a ), 'A9a fulfilled replay without its original receipt is not a replay: queried, recorded as possible_duplicate with an order note (12-05 R5-1 named change), never already_paid, never fabricates a provider effect receipt' );

	$reset();
	$order = $make_order();
	$order->status = 'cancelled';
	YSPaymentLifecycleService::$paid_result = [ 'success' => false, 'retryable' => false, 'outcome' => 'rejected', 'from' => 'cancelled', 'to' => 'processing', 'message' => 'not allowed' ];
	$r = EcpgSettlement::apply( $order, $success_data(), 'ecpg_return' );
	// 具名的期望變更（D-0821）：原本斷言 persist_failed（retryable，ReturnURL 回 500 不 ACK）。裁定已結束、未付款的
	// 狀態（含 cancelled）比照已失敗：查單證實的付款交核心 mark_paid，核心拒絕後外掛留記號、記 CRITICAL、回
	// paid_after_close（ReturnURL 回 1|OK），不准用 500 讓綠界一直重送。不存卡、訂單不改狀態這兩點不變。
	$assert( 'paid_after_close' === $r['status'] && false === $r['retryable'] && 'skipped' === $r['vault'] && [] === YSCreditCard::$created && 'cancelled' === $order->status && is_array( OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? null ), 'A9b cancelled order plus provider success → paid_after_close (D-0821 named expectation change: ACKed with a durable marker instead of an endless 500), still no card effect' );

	$reset();
	$order = $make_order();
	$r     = EcpgSettlement::apply( $order, $success_data( [ 'MerchantID' => '2000132' ] ), 'ecpg_return' );
	$assert( 'rejected' === $r['status'] && [] === YSPaymentLifecycleService::$calls && [] === YSCreditCard::$created, 'A10 foreign MerchantID → rejected, nothing touched' );

	$reset();
	$order = $make_order();
	$r     = EcpgSettlement::apply( $order, $success_data( [ 'OrderInfo' => [ 'MerchantTradeNo' => 'YSOTHER' ] ] ), 'ecpg_return' );
	$assert( 'rejected' === $r['status'] && [] === YSPaymentLifecycleService::$calls, 'A11 MerchantTradeNo not on this order → rejected' );

	$reset();
	$order = $make_order();
	$r     = EcpgSettlement::apply( $order, $success_data( [ 'RtnCode' => 10100252, 'RtnMsg' => '額度不足' ] ), 'ecpg_confirm' );
	$assert( 'failed' === $r['status'] && '額度不足' === $r['message'] && 'failed' === ( YSPaymentLifecycleService::$calls[0][0] ?? '' ) && '10100252' === ( YSPaymentLifecycleService::$calls[0][2]['response_code'] ?? '' ) && [] === YSCreditCard::$created, 'A12 RtnCode≠1 → mark_failed with the code, no vault' );

	$reset();
	$order = $make_order();
	$r     = EcpgSettlement::apply( $order, $success_data( [ 'OrderInfo' => [ 'TradeStatus' => '0' ] ] ), 'ecpg_return' );
	$assert( 'pending' === $r['status'] && [] === YSPaymentLifecycleService::$calls && [] === YSCreditCard::$created, 'A13 TradeStatus 0 (accepted, unpaid) → pending, no state change' );

	$reset();
	$order = $make_order();
	$r     = EcpgSettlement::apply( $order, $success_data( [ 'OrderInfo' => [ 'TradeAmt' => 990 ], 'CardInfo' => [ 'Amount' => 990 ] ] ), 'ecpg_return' );
	// 具名的期望變更（M05）：原本斷言 rejected、1 筆 error log。回報已付款卻綁不上目前付款嘗試，不是業務拒絕：
	// 改成 unapplied（可重送），error log 是原本那筆金額不符加上一筆 CRITICAL（共 2 筆）。不呼叫生命週期不變。
	$assert( 'unapplied' === $r['status'] && true === $r['retryable'] && [] === YSPaymentLifecycleService::$calls && 2 === count( array_filter( YSLogger::$entries, static fn ( array $e ): bool => 'error' === $e[0] ) ), 'A14 amount ≠ charged amount → unapplied (M05 named change) with the amount error log and a CRITICAL' );

	$reset();
	$order = $make_order();
	$r     = EcpgSettlement::apply( $order, $success_data( [ 'OrderInfo' => [ 'TradeNo' => '' ] ] ), 'ecpg_return' );
	// 具名的期望變更（M05）：原本斷言 rejected。沒帶 TradeNo 的已付款結果無法記帳，也不是業務拒絕：改成 unapplied（可重送）。
	$assert( 'unapplied' === $r['status'] && true === $r['retryable'] && [] === YSPaymentLifecycleService::$calls, 'A15 empty TradeNo → unapplied (M05 named change; an identifier is not optional)' );

	$reset();
	$order = $make_order();
	$data  = $success_data();
	unset( $data['BindCardID'] );
	$r = EcpgSettlement::apply( $order, $data, 'ecpg_return' );
	$assert( 'paid' === $r['status'] && 'skipped' === $r['vault'], 'A16 no BindCardID (pure payment) → paid, vault skipped' );

	$reset();
	$order = $make_order( 0 );
	$r     = EcpgSettlement::apply( $order, $success_data(), 'ecpg_return' );
	$assert( 'paid' === $r['status'] && 'skipped' === $r['vault'] && [] === YSCreditCard::$created, 'A17 no customer → vault skipped even with a BindCardID' );

	$reset();
	$order = $make_order();
	YSCreditCard::$create_result = false;
	$r = EcpgSettlement::apply( $order, $success_data(), 'ecpg_return' );
	$assert( 'paid' === $r['status'] && 'failed' === $r['vault'], 'A18 vault write failure is reported separately from the paid transition' );

	$reset();
	$order = $make_order();
	OrderPaymentDetail::$persist = false;
	$r = EcpgSettlement::apply( $order, $success_data(), 'ecpg_return' );
	$assert( 'persist_failed' === $r['status'] && true === $r['retryable'] && 1 === count( YSPaymentLifecycleService::$calls ) && [] === ScalarColumnWriter::$writes, 'A19 lifecycle/detail CAS failure → persist_failed with no split state or scalar write' );

	$reset();
	$order = $make_order();
	ScalarColumnWriter::$persist = false;
	$r = EcpgSettlement::apply( $order, $success_data(), 'ecpg_return' );
	$assert( 'persist_failed' === $r['status'] && 1 === count( YSPaymentLifecycleService::$calls ) && [] === ScalarColumnWriter::$writes, 'A20 atomic gateway_trade_no/lifecycle write failure → persist_failed' );

	$reset();
	$order = $make_order();
	YSPaymentLifecycleService::$paid_result = [ 'success' => false, 'retryable' => true, 'from' => 'pending', 'to' => 'processing', 'message' => 'db' ];
	$r = EcpgSettlement::apply( $order, $success_data(), 'ecpg_return' );
	$assert( 'persist_failed' === $r['status'] && true === $r['retryable'] && [] === YSCreditCard::$created, 'A21 retryable lifecycle failure → persist_failed, vault not attempted' );

	// ── C. 訂單查找 SQL ──────────────────────────────────────────────────────
	$reset();
	$order = $make_order();
	$GLOBALS['wpdb']->queries = [];
	$GLOBALS['wpdb']->row     = (object) [ 'id' => 42 ];
	$found = EcpgSettlement::find_order_by_merchant_trade_no( $MTN );
	$sql   = $GLOBALS['wpdb']->queries[0] ?? '';
	$assert( is_object( $found ) && 42 === $found->id, 'C1 order found by MerchantTradeNo' );
	$assert(
		2 === substr_count( $sql, 'JSON_UNQUOTE(JSON_EXTRACT(payment_detail' )
		&& str_contains( $sql, "'$.mer_trade_no'" )
		&& str_contains( $sql, "'$.ecpay_merchant_trade_no'" )
		&& str_contains( $sql, 'JSON_SEARCH(payment_detail' )
		&& str_contains( $sql, "'$.ys_payment_attempt_history[*].fields.mer_trade_no'" )
		&& str_contains( $sql, "'$.ys_payment_attempt_history[*].fields.ecpay_merchant_trade_no'" )
		&& str_contains( $sql, "= '{$MTN}'" ),
		'C2 lookup discovers current aliases and bounded attempt-history aliases without granting write authority'
	);
	$GLOBALS['wpdb']->queries = [];
	$assert( null === EcpgSettlement::find_order_by_merchant_trade_no( "YS' OR 1=1" ) && [] === $GLOBALS['wpdb']->queries, 'C3 non-alphanumeric MerchantTradeNo is refused before SQL' );
	$GLOBALS['wpdb']->row = (object) [ 'id' => 42 ];
	$assert( null === EcpgSettlement::find_order_by_merchant_trade_no( 'YSNOTMINE' ), 'C4 a row whose detail does not carry the number is not returned' );

	// ── B. controller 回呼（子程序）────────────────────────────────────────────
	$res = $run( 'paid-bind' );
	$assert( '1|OK' === $res['stdout'] && [ '200' ] === $res['status'] && 1 === count( $res['paid'] ) && 1 === count( $res['vault'] ) && '' === $res['stderr'], 'B1 ReturnURL paid + bind → mark_paid, vault, 1|OK 200, no stderr' );
	$res = $run( 'vault-fails' );
	$assert( '0|Persist Failed' === $res['stdout'] && [ '500' ] === $res['status'] && 1 === count( $res['paid'] ), 'B2 vault failure after paid → 500 (no ACK: BindCardID only exists in this payload)' );
	$res = $run( 'rtn-fail' );
	$assert( '1|OK' === $res['stdout'] && [ '200' ] === $res['status'] && 1 === count( $res['failed'] ) && [] === $res['paid'] && [] === $res['vault'], 'B3 RtnCode≠1 → mark_failed and ACK' );
	$res = $run( 'unknown-order' );
	$assert( '0|Order Not Found' === $res['stdout'] && [ '404' ] === $res['status'] && [] === $res['paid'], 'B4 unknown MerchantTradeNo → 404' );
	$res = $run( 'bad-key' );
	$assert( '0|Invalid Payload' === $res['stdout'] && [ '400' ] === $res['status'] && [] === $res['paid'], 'B5 payload encrypted with another key → 400' );
	$res = $run( 'amount-mismatch' );
	// 具名的期望變更（M05）：原本斷言 1|OK（rejected 照樣 ACK）、1 筆 error。綠界回報已付款、卻沒有記到這張訂單，
	// ACK 之後綠界不再重送，這筆款就沒人知道：改成 500 不 ACK，error 是金額不符加上一筆 CRITICAL（共 2 筆）。
	$assert( '0|Payment Not Applied' === $res['stdout'] && [ '500' ] === $res['status'] && [] === $res['paid'] && [] === $res['vault'] && 2 === count( $res['errors'] ), 'B6 amount mismatch → not applied, not ACKed (M05 named change: 500 so ECPay resends), error logged' );
	$res = $run( 'already-paid' );
	$assert( '1|OK' === $res['stdout'] && [ '200' ] === $res['status'] && 1 === count( $res['vault'] ), 'B7 fulfilled duplicate → recover original receipt, finish vault, ACK' );
	$res = $run( 'lifecycle-retryable' );
	$assert( '0|Persist Failed' === $res['stdout'] && [ '500' ] === $res['status'], 'B8 our own persistence failure → 500 so ECPay resends' );

	$res = $run( 'result-paid' );
	$assert( [ 'https://shop.invalid/thankyou/?order=42&key=key-42' ] === $res['redirect'] && 1 === count( $res['paid'] ) && 1 === count( $res['vault'] ), 'B9 OrderResultURL paid → settle + redirect to the thank-you page' );
	$res = $run( 'result-fail' );
	$assert( [ '200' ] === $res['status'] && 1 === count( $res['failed'] ) && str_contains( $res['stdout'], '報失卡' ) && str_contains( $res['stdout'], 'repay_order=42' ) && str_contains( $res['stdout'], '重新付款' ), 'B10 OrderResultURL failure → mark_failed and a notice page with the repay link' );

	$res = $run( 'pay-page' );
	$assert( [ '200' ] === $res['status'] && str_contains( $res['stdout'], 'id="ECPayPayment"' ) && str_contains( $res['stdout'], 'window.ysEcpayEcpg = {' ) && str_contains( $res['stdout'], '"flow":"bind"' ) && str_contains( $res['stdout'], '"env":"Stage"' ) && str_contains( $res['stdout'], 'ecpg-stage.ecpay.com.tw/Scripts/sdk-1.0.0.js' ) && str_contains( $res['stdout'], '/ecpay/ecpg/token' ), 'B11 pay page renders the SDK container, config (flow/env/token endpoint) and the stage SDK' );
	$assert( str_contains( $res['stdout'], 'NT$ 1,290' ) && str_contains( $res['stdout'], 'YS-42' ) && '' === $res['stderr'], 'B12 pay page shows the charged amount and order number without notices' );
	$res = $run( 'pay-page-bad-key' );
	$assert( str_contains( $res['stdout'], '找不到訂單' ) && ! str_contains( $res['stdout'], 'ECPayPayment' ), 'B13 wrong order key → notice page, no payment UI' );
	$res = $run( 'pay-page-saved' );
	$assert( [ '200' ] === $res['status'] && str_contains( $res['stdout'], 'class="ys-ecpg__btn ys-ecpg-saved-pay" data-card-id="14"' ) && str_contains( $res['stdout'], '"hasSaved":true' ) && str_contains( $res['stdout'], '"nonce":"nonce-wp_rest-70"' ), 'B15 owner cookie on the REST pay page → saved card offered with a user-bound wp_rest nonce' );
	$assert( str_contains( $res['stdout'], 'id="ys-ecpg-new-card" hidden' ) && in_array( 'cards_lookup:7:ys_ec_ecpay_ecpg_credit', $res['lines'], true ), 'B16 saved-card view hides the new-card panel and looks up cards for this gateway only' );
	$res = $run( 'pay-page-foreign-cookie' );
	$assert( [ '200' ] === $res['status'] && ! str_contains( $res['stdout'], 'ys-ecpg-saved-pay' ) && str_contains( $res['stdout'], '"hasSaved":false' ) && ! in_array( 'cards_lookup:7:ys_ec_ecpay_ecpg_credit', $res['lines'], true ), 'B17 a different logged-in user never sees the owner\'s cards' );
	$res = $run( 'charge-saved' );
	$json = json_decode( $res['stdout'], true );
	$remote = array_values( array_filter( $res['lines'], static fn ( string $l ): bool => str_starts_with( $l, 'remote:' ) ) );
	$sent   = [] !== $remote ? json_decode( substr( $remote[0], 7 ), true ) : [];
	$assert( is_array( $json ) && true === ( $json['ok'] ?? false ) && 'paid' === ( $json['status'] ?? '' ) && [ '200' ] === $res['status'] && 1 === count( $res['paid'] ), 'B18 charge-saved by the owner → CreatePaymentWithCardID → paid JSON + mark_paid' );
	$assert( str_ends_with( (string) ( $sent['url'] ?? '' ), '/Merchant/CreatePaymentWithCardID' ) && 'bindcard0123456789abcdef' === ( $sent['data']['BindCardID'] ?? null ) && 0 === ( $sent['data']['Need3D'] ?? null ) && 'YSC7' === ( $sent['data']['ConsumerInfo']['MerchantMemberID'] ?? null ) && $MTN === ( $sent['data']['OrderInfo']['MerchantTradeNo'] ?? null ) && 1290 === ( $sent['data']['OrderInfo']['TotalAmount'] ?? null ), 'B19 charge-saved payload: vault token as BindCardID, Need3D 0, member key, persisted MTN and amount' );
	$assert( in_array( 'authority_lookup:[14,7,70,"ys_ec_ecpay_ecpg_credit"]', $res['lines'], true ), 'B20 charge-saved resolves the card through the owner-scoped token authority for this gateway' );
	$res = $run( 'charge-saved-anon' );
	$json = json_decode( $res['stdout'], true );
	$assert( [ '403' ] === $res['status'] && 'forbidden' === ( $json['status'] ?? '' ) && [] === array_filter( $res['lines'], static fn ( string $l ): bool => str_starts_with( $l, 'remote:' ) ) && [] === $res['paid'], 'B21 charge-saved without a logged-in owner → 403, nothing sent' );
	$res = $run( 'charge-saved-3d' );
	$json = json_decode( $res['stdout'], true );
	$handoffs = array_values( array_filter( $res['lines'], static fn ( string $l ): bool => str_starts_with( $l, 'handoff:' ) ) );
	$handoff_args = [] !== $handoffs ? json_decode( substr( $handoffs[0], 8 ), true ) : [];
	$assert(
		[ '200' ] === $res['status']
		&& true === ( $json['ok'] ?? false )
		&& 'redirect' === ( $json['status'] ?? '' )
		&& $THREE_D_URL === ( $json['url'] ?? '' )
		&& [ '3002607', 'stage', '3002607', $MTN, 1290 ] === array_slice( $handoff_args, 5, 5 )
		&& [] === $res['paid'],
		'B22 3D URL is exposed only after the provider merchant, attempt and amount reach the final handoff CAS'
	);
	$res = $run( 'charge-saved-3d-handoff-lost' );
	$json = json_decode( $res['stdout'], true );
	$assert(
		[ '202' ] === $res['status']
		&& false === ( $json['ok'] ?? true )
		&& 'pending' === ( $json['status'] ?? '' )
		&& ! array_key_exists( 'url', is_array( $json ) ? $json : [] )
		&& str_contains( (string) ( $json['redirect'] ?? '' ), '/thankyou/' )
		&& [] === $res['paid']
		&& [] === $res['failed'],
		'B23 a lost post-provider handoff race returns pending/thank-you with no stale 3D URL or lifecycle write'
	);
	$res = $run( 'charge-saved-3d-credential-drift' );
	$json = json_decode( $res['stdout'], true );
	$owner_identities = array_values( array_filter( $res['lines'], static fn ( string $l ): bool => str_starts_with( $l, 'owner_identity:' ) ) );
	$assert(
		[ '200' ] === $res['status']
		&& true === ( $json['ok'] ?? false )
		&& 'redirect' === ( $json['status'] ?? '' )
		&& in_array( 'credentials:rotated-after-response', $res['lines'], true )
		&& in_array( 'owner_identity:{"merchant_id":"3002607","environment":"stage"}', $owner_identities, true ),
		'B24 post-provider owner check uses the verified response credential snapshot after settings rotate'
	);
	// 0.5.14 3D 回應修正：官方 3D 回應不帶金額時，控制器以 null 表示「沒回報」交給交付檢查
	// （由付款嘗試記錄的金額比對），不能壓成 0；有帶但不是正整數的金額照舊拒絕。
	$handoff_args_of = static function ( array $res ): array {
		$handoffs = array_values( array_filter( $res['lines'], static fn ( string $l ): bool => str_starts_with( $l, 'handoff:' ) ) );
		return [] !== $handoffs ? (array) json_decode( substr( $handoffs[0], 8 ), true ) : [];
	};
	foreach ( [ 'confirm-3d-official-shape' => 'B25', 'charge-saved-3d-official-shape' => 'B26' ] as $official_scenario => $official_label ) {
		$res  = $run( $official_scenario );
		$json = json_decode( $res['stdout'], true );
		$official_args = $handoff_args_of( $res );
		$assert(
			[ '200' ] === $res['status']
			&& true === ( $json['ok'] ?? false )
			&& 'redirect' === ( $json['status'] ?? '' )
			&& $THREE_D_URL === ( $json['url'] ?? '' )
			&& [ '3002607', 'stage', '3002607', $MTN, null ] === array_slice( $official_args, 5, 5 )
			&& [] === $res['paid']
			&& [] === $res['failed'],
			$official_label . ' official 3D-shape response (no TradeAmt, no CardInfo) via ' . $official_scenario . ' hands the 3D URL to the browser; the absent amount reaches the handoff CAS as null, not 0'
		);
	}
	// 續五（裁定，改寫原本 B27 的期待）：要求 3D 的回應尚未授權，金額本來就不是結果；帶通過網址驗證的
	// ThreeDURL 時 TradeAmt "0" 視同沒回報，交付檢查改用付款嘗試記錄的金額。最後入帳照舊由
	// ReturnURL／OrderResultURL 查單核金額。原本這格期待 202 pending、交付檢查收到 0。
	$res  = $run( 'confirm-3d-bad-amount' );
	$json = json_decode( $res['stdout'], true );
	$bad_amount_args = $handoff_args_of( $res );
	$assert(
		[ '200' ] === $res['status']
		&& true === ( $json['ok'] ?? false )
		&& 'redirect' === ( $json['status'] ?? '' )
		&& $THREE_D_URL === ( $json['url'] ?? '' )
		&& 10 === count( $bad_amount_args )
		&& null === $bad_amount_args[9]
		&& [] === $res['paid']
		&& [] === $res['failed'],
		'B27 a 3D response with a validated ThreeDURL and TradeAmt "0" treats the amount as not reported: the handoff CAS gets null (recorded amount) and the 3D URL is handed to the browser, no lifecycle write'
	);

	// 0.5.14 3D 回應修正 續（F2＋網址驗證＋診斷代碼）。
	$warnings_of = static function ( array $res ): array {
		$out = [];
		foreach ( $res['lines'] as $line ) {
			if ( str_starts_with( $line, 'logctx:warning:' ) ) {
				$decoded = json_decode( substr( $line, 15 ), true );
				if ( is_array( $decoded ) ) {
					$out[] = $decoded;
				}
			}
		}
		return $out;
	};
	foreach ( [ 'confirm-3d-rtn0' => 'RtnCode 0', 'confirm-3d-rtn10300066' => 'RtnCode 10300066' ] as $f2_scenario => $f2_label ) {
		$res     = $run( $f2_scenario );
		$json    = json_decode( $res['stdout'], true );
		$f2_args = $handoff_args_of( $res );
		$assert(
			[ '200' ] === $res['status']
			&& true === ( $json['ok'] ?? false )
			&& 'redirect' === ( $json['status'] ?? '' )
			&& $THREE_D_URL === ( $json['url'] ?? '' )
			&& [ '3002607', 'stage', '3002607', $MTN, null ] === array_slice( $f2_args, 5, 5 )
			&& [] === $res['paid']
			&& [] === $res['failed'],
			'B28 official 3D-shape response with ' . $f2_label . ' and an allowed https ECPay ThreeDURL reaches the same handoff CAS and is handed to the browser, not judged failed or pending first'
		);
	}
	foreach ( [
		'confirm-3d-rtn0-foreign'         => [ 'three_d_url_host_not_allowed', 'evil.example' ],
		'confirm-3d-url-foreign'          => [ 'three_d_url_host_not_allowed', 'evil.example' ],
		'confirm-3d-url-suffix-lookalike' => [ 'three_d_url_host_not_allowed', 'ecpay.com.tw.evil.example' ],
		'confirm-3d-url-embedded-suffix'  => [ 'three_d_url_host_not_allowed', 'ecpg-stage.ecpay.com.tw.evil.example' ],
		'confirm-3d-url-prefix-lookalike' => [ 'three_d_url_host_not_allowed', 'xecpay.com.tw' ],
		'confirm-3d-url-http'             => [ 'three_d_url_not_https', null ],
		'confirm-3d-url-port'             => [ 'three_d_url_malformed', null ],
		'confirm-3d-url-userinfo'         => [ 'three_d_url_malformed', null ],
		'confirm-3d-url-backslash'        => [ 'three_d_url_malformed', null ],
	] as $url_scenario => [ $url_reason, $url_host ] ) {
		$res      = $run( $url_scenario );
		$json     = json_decode( $res['stdout'], true );
		$url_logs = array_values( array_filter( $warnings_of( $res ), static fn ( array $w ): bool => 'ECPG 3D 驗證網址不合格，未交付' === ( $w[0] ?? '' ) ) );
		$ctx      = is_array( $url_logs[0][1] ?? null ) ? $url_logs[0][1] : [];
		$host_reason = 'three_d_url_host_not_allowed' === $url_reason;
		$assert(
			[ '202' ] === $res['status']
			&& 'pending' === ( $json['status'] ?? '' )
			&& ! array_key_exists( 'url', is_array( $json ) ? $json : [] )
			&& str_contains( (string) ( $json['redirect'] ?? '' ), '/thankyou/' )
			&& [] === $handoff_args_of( $res )
			&& [] === $res['paid']
			&& [] === $res['failed']
			&& 1 === count( $url_logs )
			&& ( $host_reason ? [ 'order_id', 'source', 'reason', 'host' ] : [ 'order_id', 'source', 'reason' ] ) === array_keys( $ctx )
			&& 42 === ( $ctx['order_id'] ?? null )
			&& 'ecpg_confirm' === ( $ctx['source'] ?? null )
			&& $url_reason === ( $ctx['reason'] ?? null )
			&& ( ! $host_reason || $url_host === ( $ctx['host'] ?? null ) )
			&& [] === array_filter( $res['lines'], static fn ( string $l ): bool => str_starts_with( $l, 'logctx:' ) && str_contains( $l, 'Fixture/ThreeD' ) ),
			'B29 ' . $url_scenario . ': ThreeDURL fails the https / .ecpay.com.tw dot-boundary / no-userinfo / port-443 check → no 3D URL, no handoff claim, no lifecycle write; warning carries only order, source, fixed code ' . $url_reason . ( $host_reason ? ' and the bare host' : '' )
		);
	}
	foreach ( $ALLOWED_THREE_D_URLS as $ok_scenario => $ok_url ) {
		$res  = $run( $ok_scenario );
		$json = json_decode( $res['stdout'], true );
		$assert(
			[ '200' ] === $res['status']
			&& true === ( $json['ok'] ?? false )
			&& 'redirect' === ( $json['status'] ?? '' )
			&& $ok_url === ( $json['url'] ?? '' )
			&& [ '3002607', 'stage', '3002607', $MTN, null ] === array_slice( $handoff_args_of( $res ), 5, 5 )
			&& [] === $res['paid']
			&& [] === $res['failed'],
			'B32 ' . $ok_scenario . ': an https ThreeDURL on any host under .ecpay.com.tw (dot boundary) is handed to the browser; the environment stays pinned by the merchant/environment handoff check (stage), not by the host name'
		);
	}
	foreach ( [ 'confirm-fail-no-3d-absent', 'confirm-fail-no-3d-empty', 'confirm-fail-no-3d-blank' ] as $fail_scenario ) {
		$res  = $run( $fail_scenario );
		$json = json_decode( $res['stdout'], true );
		$assert(
			[ '402' ] === $res['status']
			&& 'failed' === ( $json['status'] ?? '' )
			&& str_contains( (string) ( $json['repay'] ?? '' ), 'repay_order=42' )
			&& ! array_key_exists( 'url', is_array( $json ) ? $json : [] )
			&& [] === $handoff_args_of( $res )
			&& 1 === count( $res['failed'] )
			&& [] === $res['paid'],
			'B30 ' . $fail_scenario . ': RtnCode≠1 without a usable ThreeDURL is still judged failed (one mark_failed, repay offered, no handoff)'
		);
	}
	$res          = $run( 'charge-saved-3d-handoff-lost' );
	$handoff_logs = array_values( array_filter( $warnings_of( $res ), static fn ( array $w ): bool => 'ECPG 3D 回應未通過目前付款嘗試的原子交付檢查' === ( $w[0] ?? '' ) ) );
	$assert(
		1 === count( $handoff_logs )
		&& [ 'order_id' => 42, 'source' => 'ecpg_charge_saved', 'reason' => 'attempt_mismatch' ] === ( $handoff_logs[0][1] ?? null ),
		'B31 a refused atomic handoff logs only order_id, source and the fixed reason code reported by the handoff check'
	);
	// 0.5.14 3D 回應修正 續四：3D 回應的金額形狀（付款嘗試記錄金額 90）。官方型別 Int：int 與
	// 只含數字的字串（值大於 0）和記錄金額比對後交付；值是 JSON null 與欄位不存在同義（改用記錄金額），
	// TradeAmt 是 null 時照 TradeAmt → CardInfo.Amount 的順序取 CardInfo.Amount。
	$handoff_logs_of = static function ( array $res ) use ( $warnings_of ): array {
		return array_values( array_filter( $warnings_of( $res ), static fn ( array $w ): bool => 'ECPG 3D 回應未通過目前付款嘗試的原子交付檢查' === ( $w[0] ?? '' ) ) );
	};
	foreach ( [
		'confirm-3d-amount-int'           => 90,
		'confirm-3d-amount-digit-string'  => 90,
		// 整合（27db9384，R3 裁定）：帶前導 0 的 "090" 改由 EcpayAmount::from_wire() 拒絕，移到 B34（amount_invalid）。
		'confirm-3d-amount-null'          => null,
		'confirm-3d-amount-card-fallback' => 90,
		// 續五（裁定）：帶通過網址驗證的 ThreeDURL 時，金額 0 視同沒回報（原本在 B34 期待 amount_invalid）。
		'confirm-3d-amount-zero-int'      => null,
		'confirm-3d-amount-zero-padded'   => null,
		'confirm-3d-amount-zero-rtn0'     => null,
		// TradeAmt 0 跳過，往下取 CardInfo.Amount 90（原本在 B34：TradeAmt 0 先取、amount_invalid）。
		'confirm-3d-amount-both-fields'   => 90,
	] as $amount_scenario => $expected_amount ) {
		$res  = $run( $amount_scenario );
		$json = json_decode( $res['stdout'], true );
		$assert(
			[ '200' ] === $res['status']
			&& true === ( $json['ok'] ?? false )
			&& 'redirect' === ( $json['status'] ?? '' )
			&& $THREE_D_URL === ( $json['url'] ?? '' )
			&& [ '3002607', 'stage', '3002607', $MTN, $expected_amount ] === array_slice( $handoff_args_of( $res ), 5, 5 )
			&& [] === $handoff_logs_of( $res )
			&& [] === $res['paid']
			&& [] === $res['failed'],
			'B33 ' . $amount_scenario . ': amount fields ' . json_encode( $AMOUNT_CELLS[ $amount_scenario ] ) . ' with a recorded 90 reach the handoff CAS as ' . json_encode( $expected_amount ) . ' and the 3D URL is handed to the browser'
		);
	}
	// 不合格的金額照舊拒絕（amount_invalid）；回報金額和記錄金額不同是 amount_mismatch。兩種 warning 都另記
	// amount_fields：每個存在的金額欄位一筆，鍵名、PHP 型別與值（非數字樣式的字串只記長度）。
	// 浮點數經 log 夾具的 json_encode 往返後，90.0 會讀回成 90（型別欄仍是 float）。
	// 鍵名欄叫 field 不叫 key：核心 YSLogger::redact_sensitive_args() 會把鍵名含 key 的字串值遮成
	// ***REDACTED***（核心 src/Utils/YSLogger.php:213、:223），叫 key 的話 DEV log 看不到是哪個欄位。
	foreach ( [
		// 整合（27db9384，R3 裁定）：續四接受的前導 0 寫法 "090" 改判 amount_invalid（from_wire 只收沒有前導 0 的正整數字串）。
		'confirm-3d-amount-leading-zero'   => [ 'amount_invalid', 0, [ [ 'field' => 'OrderInfo.TradeAmt', 'type' => 'string', 'value' => '090' ] ] ],
		'confirm-3d-amount-decimal-string' => [ 'amount_invalid', 0, [ [ 'field' => 'OrderInfo.TradeAmt', 'type' => 'string', 'value' => '90.00' ] ] ],
		'confirm-3d-amount-json-decimal'   => [ 'amount_invalid', 0, [ [ 'field' => 'OrderInfo.TradeAmt', 'type' => 'float', 'value' => 90 ] ] ],
		'confirm-3d-amount-float'          => [ 'amount_invalid', 0, [ [ 'field' => 'OrderInfo.TradeAmt', 'type' => 'float', 'value' => 90.5 ] ] ],
		'confirm-3d-amount-fraction'       => [ 'amount_invalid', 0, [ [ 'field' => 'OrderInfo.TradeAmt', 'type' => 'string', 'value' => '90.5' ] ] ],
		'confirm-3d-amount-negative'       => [ 'amount_invalid', 0, [ [ 'field' => 'OrderInfo.TradeAmt', 'type' => 'int', 'value' => -90 ] ] ],
		'confirm-3d-amount-empty'          => [ 'amount_invalid', 0, [ [ 'field' => 'OrderInfo.TradeAmt', 'type' => 'string', 'value' => '' ] ] ],
		'confirm-3d-amount-non-numeric'    => [ 'amount_invalid', 0, [ [ 'field' => 'OrderInfo.TradeAmt', 'type' => 'string', 'length' => 5 ] ] ],
		'confirm-3d-amount-mismatch'       => [ 'amount_mismatch', 990, [ [ 'field' => 'OrderInfo.TradeAmt', 'type' => 'int', 'value' => 990 ] ] ],
		// 續五：TradeAmt 0 跳過，往下取到 CardInfo.Amount 80，和記錄金額 90 不同 → amount_mismatch；兩個欄位都列進 amount_fields。
		'confirm-3d-amount-zero-then-mismatch' => [ 'amount_mismatch', 80, [
			[ 'field' => 'OrderInfo.TradeAmt', 'type' => 'int', 'value' => 0 ],
			[ 'field' => 'CardInfo.Amount', 'type' => 'int', 'value' => 80 ],
		] ],
	] as $amount_scenario => [ $amount_reason, $passed_amount, $amount_fields ] ) {
		$res  = $run( $amount_scenario );
		$json = json_decode( $res['stdout'], true );
		$args = $handoff_args_of( $res );
		$logs = $handoff_logs_of( $res );
		$assert(
			[ '202' ] === $res['status']
			&& 'pending' === ( $json['status'] ?? '' )
			&& ! array_key_exists( 'url', is_array( $json ) ? $json : [] )
			&& str_contains( (string) ( $json['redirect'] ?? '' ), '/thankyou/' )
			&& 10 === count( $args )
			&& $passed_amount === $args[9]
			&& 1 === count( $logs )
			&& [ 'order_id' => 42, 'source' => 'ecpg_confirm', 'reason' => $amount_reason, 'amount_fields' => $amount_fields ] === ( $logs[0][1] ?? null )
			&& [] === $res['paid']
			&& [] === $res['failed'],
			'B34 ' . $amount_scenario . ': refused with ' . $amount_reason . ' (handoff got ' . json_encode( $passed_amount ) . '), no 3D URL, no lifecycle write; the warning adds amount_fields ' . json_encode( $amount_fields )
		);
	}
	// 續五：金額 0 只有在 ThreeDURL 非空而且通過網址驗證時才視同沒回報。直接呼叫 private helper：ThreeDURL 是空字串
	// 或不合格時，0 照舊回 0；交付檢查（EcpayPaymentAttempt::claim_browser_result_handoff，src/Payment/
	// EcpayPaymentAttempt.php:1331-1332）把 0 判成 amount_invalid，正式類別的這一條由 v063 的 amount_invalid 格涵蓋。
	// 浮點 0.0、"0.00" 這類非官方形狀不算 0，照舊回 0（拒絕）；大於 0 的金額不受 ThreeDURL 影響。
	$reported_amount_of = static function ( array $order_info, array $card_info, string $three_d_url ): mixed {
		return ( new ReflectionMethod( EcpgPaymentController::class, 'three_d_reported_amount' ) )->invoke( null, $order_info, $card_info, $three_d_url );
	};
	foreach ( [
		'zero int, no ThreeDURL'                  => [ [ 'TradeAmt' => 0 ], [], '', 0 ],
		'zero string, no ThreeDURL'               => [ [ 'TradeAmt' => '0' ], [], '', 0 ],
		'zero int, foreign-host ThreeDURL'        => [ [ 'TradeAmt' => 0 ], [], 'https://evil.example/Fixture/ThreeD/Authorize', 0 ],
		'zero int, http ThreeDURL'                => [ [ 'TradeAmt' => 0 ], [], 'http://ecpg-stage.ecpay.com.tw/Fixture/ThreeD/Authorize', 0 ],
		'zero then card 90, no ThreeDURL'         => [ [ 'TradeAmt' => 0 ], [ 'Amount' => 90 ], '', 0 ],
		'zero int, validated ThreeDURL'           => [ [ 'TradeAmt' => 0 ], [], $THREE_D_URL, null ],
		'zero padded string, validated ThreeDURL' => [ [ 'TradeAmt' => '000' ], [], $THREE_D_URL, null ],
		'card zero only, validated ThreeDURL'     => [ [], [ 'Amount' => 0 ], $THREE_D_URL, null ],
		'zero then card 90, validated ThreeDURL'  => [ [ 'TradeAmt' => 0 ], [ 'Amount' => 90 ], $THREE_D_URL, 90 ],
		'float zero, validated ThreeDURL'         => [ [ 'TradeAmt' => 0.0 ], [], $THREE_D_URL, 0 ],
		'decimal zero string, validated ThreeDURL' => [ [ 'TradeAmt' => '0.00' ], [], $THREE_D_URL, 0 ],
		'negative, validated ThreeDURL'           => [ [ 'TradeAmt' => -90 ], [], $THREE_D_URL, 0 ],
		// 整合（27db9384，R3 裁定）：前導 0 的正整數字串不再接受（續四原本回 90／100），回 0 → amount_invalid；
		// 只含 0 的字串仍視同沒回報（上面 '000' 那格）。
		'leading zero string, validated ThreeDURL' => [ [ 'TradeAmt' => '090' ], [], $THREE_D_URL, 0 ],
		'leading zero 0100, validated ThreeDURL'  => [ [ 'TradeAmt' => '0100' ], [], $THREE_D_URL, 0 ],
		'card leading zero, validated ThreeDURL'  => [ [], [ 'Amount' => '090' ], $THREE_D_URL, 0 ],
		'leading zero string, no ThreeDURL'       => [ [ 'TradeAmt' => '090' ], [], '', 0 ],
		'positive int, no ThreeDURL'              => [ [ 'TradeAmt' => 90 ], [], '', 90 ],
	] as $helper_label => [ $helper_order_info, $helper_card_info, $helper_url, $helper_expected ] ) {
		$helper_got = $reported_amount_of( $helper_order_info, $helper_card_info, $helper_url );
		$assert(
			$helper_expected === $helper_got,
			'B35 three_d_reported_amount ' . $helper_label . ' → ' . json_encode( $helper_expected ) . ' (got ' . json_encode( $helper_got ) . ')'
		);
	}
	// 續五：沒有 ThreeDURL 的成功回應帶金額 0（記錄金額 90），不走 3D 交付；EcpgSettlement::apply 的金額核對
	// 拒絕標記已付（src/Ecpg/EcpgSettlement.php:210-213、:265-271），回 pending，不寫生命週期。
	$res  = $run( 'confirm-no-3d-amount-zero' );
	$json = json_decode( $res['stdout'], true );
	$assert(
		[ '202' ] === $res['status']
		&& 'pending' === ( $json['status'] ?? '' )
		&& ! array_key_exists( 'url', is_array( $json ) ? $json : [] )
		&& str_contains( (string) ( $json['redirect'] ?? '' ), '/thankyou/' )
		&& [] === $handoff_args_of( $res )
		&& in_array( 'ECPG 授權金額與建單金額不符，拒絕標記已付', $res['errors'], true )
		&& [] === $res['paid']
		&& [] === $res['failed'],
		'B36 a success response without ThreeDURL and amount 0 is still refused by the settlement amount check (no handoff, no paid, no failed; pending)'
	);
	$res = $run( 'pay-page-paid' );
	$assert( [ 'https://shop.invalid/thankyou/?order=42&key=key-42' ] === $res['redirect'], 'B14 already-paid order → straight to the thank-you page' );

	echo "\nv058: {$pass} PASS / {$fail} FAIL\n";
	exit( $fail > 0 ? 1 : 0 );
}
