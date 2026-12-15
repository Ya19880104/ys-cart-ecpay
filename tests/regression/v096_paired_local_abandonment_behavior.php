<?php
declare(strict_types=1);

/**
 * 配對核心（3.0.5 起有「放掉舊單」契約）時的物流通知：查找、驗章、舊單遲到通知、目前物流單投影，以及後台選店憑證核對。
 *
 * 核心的授權與讀取器是真的，資料庫與貨態服務是有限替身；一個父行程加一個子行程，不連線。
 * 同一則通知重送與並行的去重由收據（LogisticsNotifyReceipt）負責，情境在 v087、v088。
 */
namespace {
    defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ );
    defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) || define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
    final class WP_REST_Request { public function __construct( private array $body ) {} public function get_body_params(): array { return $this->body; } }
    $GLOBALS['v096_notify_events'] = [];
    function v096_event( string $event ): void { $GLOBALS['v096_notify_events'][] = $event; }
    /** 同一個子行程要送兩次同一則通知時，第一次在輸出前攔下回應碼。 */
    final class V096Response extends \RuntimeException {}
    function status_header( int $status ): void {
        v096_event( 'status:' . $status );
        if ( ! empty( $GLOBALS['v096_intercept'] ) ) { $GLOBALS['v096_intercept'] = false; throw new V096Response( '', $status ); }
        fwrite( STDERR, 'V096_STATUS:' . $status . "\n" );
    }
    function sanitize_text_field( mixed $value ): string { return is_scalar( $value ) ? trim( strip_tags( (string) $value ) ) : ''; }
    function current_time( string $format ): string { return 'mysql' === $format ? '2026-12-12 00:00:00' : '2026/12/12 00:00:00'; }
    function wp_remote_post( ...$args ): never { throw new \LogicException( 'HARNESS provider HTTP forbidden' ); }
}
namespace YangSheep\Ecommerce\Handlers {
    final class YSShippingHandler { public static function table(): string { return $GLOBALS['wpdb']->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'shipping_labels'; } }
}
namespace YangSheep\Ecommerce\Security {
    /** 物流通知不再走重送保留；被呼叫就是回到舊做法。 */
    final class YSWebhookGuard {
        public static int $writes = 0;
        public static function reserve( ...$args ): never { ++self::$writes; throw new \LogicException( 'HARNESS replay reservation is not part of this flow' ); }
    }
}
namespace YangSheep\Ecommerce\Models { final class YSOrder { public static function forget( int $id ): void {} } }
namespace YangSheep\Ecommerce\Services\Shipping {
    /** 核心貨態服務的有限替身：回傳值照核心的欄位，時間軸以 event_id 去重。 */
    final class YSShippingPipelineService {
        public static function advance_from_carrier_status( int $id, string $code, string $reason = '', array $extra = [], bool $publish_hook = true ): array {
            if ( $publish_hook ) { throw new \LogicException( 'HARNESS current callback must defer its hook' ); }
            \v096_event( 'pipeline_persist' );
            $state = \YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingCatalog::pipeline_state_for_logistics_status( $code );
            foreach ( $GLOBALS['wpdb']->tables['wp_ys_ec_orders'] as $order ) {
                if ( (int) $order->id !== $id ) { continue; }
                $from = $order->shipping_status; $order->shipping_status = $state;
                return [ 'success' => true, 'persisted' => true, 'from' => $from, 'to' => $state, 'hook_event' => $from === $state ? [] : [ 'order_id' => $id,
                    'event_id' => $extra['event_id'], 'reason' => $reason, 'from' => $from, 'to' => $state, 'extra' => $extra ] ];
            }
            return [ 'success' => false, 'from' => '', 'to' => '' ];
        }
        public static function record_blocked_callback( int $order_id, string $target, array $extra, string $blocked, string $raw_status ): array {
            \v096_event( 'late_notice' );
            if ( ! $GLOBALS['wpdb']->serialized_held ) { throw new \LogicException( 'HARNESS late notice outside the order lock' ); }
            if ( 'retired-record-fail' === ( $GLOBALS['v096_case'] ?? '' ) ) { return [ 'success' => false, 'persisted' => false, 'from' => $raw_status, 'to' => $target ]; }
            $key = 'shipping_callback_blocked:' . $extra['event_id'];
            $GLOBALS['wpdb']->timeline[ $key ] ??= [ 'order_id' => $order_id, 'to' => $target, 'blocked' => $blocked ] + $extra;
            return [ 'success' => false, 'from' => $raw_status, 'to' => $target, 'blocked' => $blocked ];
        }
        public static function publish_advance_hook( array $event ): bool { \v096_event( 'hook' ); return true; }
    }
}
namespace YangSheep\Ecommerce\Utils {
    final class YSLogger { public static function error( ...$args ): void {} public static function warning( ...$args ): void {} public static function info( ...$args ): void {} }
}
namespace YangSheep\YSCartEcpay\Support {
    final class V096DetailWrite {
        public function __construct( private bool $persisted, private mixed $decision = null ) {}
        public function is_persisted(): bool { return $this->persisted; }
        public function get_decision(): mixed { return $this->decision; }
        public function to_log_context(): array { return [ 'state' => $this->persisted ? 'persisted' : 'commit_failed' ]; }
    }
    final class OrderPaymentDetail {
        private static int $calls = 0;
        public static function mutate( int $id, callable $mutation ): V096DetailWrite {
            // 第 2 次是投影：收件已落盤、核心已推進之後才失敗。
            $fail = 'current-db-commit-fail' === ( $GLOBALS['v096_case'] ?? '' ) && 2 === ++self::$calls;
            \v096_event( 'detail_commit:' . ( $fail ? 'failed' : 'persisted' ) );
            if ( $fail ) { return new V096DetailWrite( false ); }
            foreach ( $GLOBALS['wpdb']->tables['wp_ys_ec_orders'] as $order ) {
                if ( (int) $order->id !== $id ) { continue; }
                $decision = null; $next = $mutation( json_decode( $order->payment_detail, true ), 1, $decision );
                if ( null === $next ) { return new V096DetailWrite( false, $decision ); }
                $order->payment_detail = json_encode( $next, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
                return new V096DetailWrite( true, $decision );
            }
            return new V096DetailWrite( false );
        }
    }
    final class ProviderMaintenanceLock {
        public static function reader_lease(): object { return (object) [ 'token' => 'fixture-maintenance-reader' ]; }
        public static function reader_fence( string $token ): bool { return true; }
    }
    final class Settings {
        public static array $method_reads = [];
        public static array $subtype_reads = [];
        public static function logistics_credentials_for_method( string $method ): array { self::$method_reads[] = $method; return self::credentials( $method ); }
        public static function logistics_credentials_for_subtype( string $subtype ): array { self::$subtype_reads[] = $subtype; return self::credentials( 'ys_ec_ecpay_ship_family_c2c' ); }
        public static function credentials( string $method ): array {
            $family = str_contains( $method, 'family' );
            return [ 'merchant_id' => $family ? 'UNITFAMI' : 'UNITUNI', 'hash_key' => $family ? 'unit-family-key' : 'unit-unimart-key',
                'hash_iv' => $family ? 'unit-family-iv' : 'unit-unimart-iv', 'test_mode' => true ];
        }
    }
}
namespace {
    use YangSheep\Ecommerce\Services\Shipping\YSShippingAbandonment as Local;
    use YangSheep\YSCartEcpay\Api\EcpayLogisticsController as Controller;
    use YangSheep\YSCartEcpay\Support\CoreShippingContract as Contract;
    use YangSheep\YSCartEcpay\Support\Settings;
    use YangSheep\YSCartEcpay\Support\CheckMacValue;
    $addon_root = dirname( __DIR__, 2 );
    $core_root = getenv( 'YS_CORE_SOURCE_ROOT' );
    if ( ! is_string( $core_root ) || ! is_file( $core_root . '/tests/regression/v30501_shipping_local_abandonment_behavior.php' ) ) {
        fwrite( STDERR, "HARNESS fixed YS_CORE_SOURCE_ROOT including v30501 library is required\n" ); exit( 2 );
    }
    if ( PHP_VERSION_ID < 80500 || PHP_VERSION_ID >= 80600 ) { fwrite( STDERR, "HARNESS PHP8.5 only\n" ); exit( 2 ); }
    $has_contract = is_file( $addon_root . '/src/Support/CoreShippingContract.php' );
    if ( '--case' === ( $argv[1] ?? '' ) ) {
        $case = $argv[2] ?? '';
        $GLOBALS['v096_case'] = $case;
        require_once $addon_root . '/src/Support/CheckMacValue.php';
        require_once $addon_root . '/src/Shipping/Ecpay/EcpayShippingCatalog.php';
        if ( $has_contract ) { require_once $addon_root . '/src/Support/CoreShippingContract.php'; }
        require_once $addon_root . '/src/Support/InboundVerification.php';
        require_once $addon_root . '/src/Support/LogisticsNotifyReceipt.php';
        require_once $addon_root . '/src/Shipping/Ecpay/EcpayShippingRequester.php';
        require_once $addon_root . '/src/Api/EcpayLogisticsController.php';
        register_shutdown_function( static function (): void {
            $inputs = [];
            foreach ( get_included_files() as $file ) { $inputs[] = [ 'path' => $file, 'sha256' => hash_file( 'sha256', $file ) ]; }
            fwrite( STDERR, 'V096_INPUTS:' . json_encode( $inputs ) . "\n" );
        } );
        if ( 'old-core-probe' === $case ) {
            // 核心沒有放掉舊單的類別時：不宣告支援、設定頁有提示，選店憑證照原本的規則認領。
            define( 'YS_ECOMMERCE_VERSION', '3.0.2.1.7' ); define( 'YS_CART_ECPAY_REQUIRES_CORE', '3.0.5' );
            function __( string $text, string $domain = '' ): string { return $text; }
            $notice = Contract::upgrade_notice();
            echo json_encode( [ 'old_core' => [ ! Contract::available(), ! Contract::print_available(), str_contains( $notice, '3.0.5' ) && str_contains( $notice, '3.0.2.1.7' ),
                Contract::admin_claim_matches( [ 'context' => 'admin', 'order_id' => 0 ], [ 'order_id' => 7 ] ) ] ], JSON_UNESCAPED_UNICODE );
            exit( 0 );
        }
        define( 'YS_SHIPPING_FIXTURE_LIBRARY_ONLY', true );
        require_once $core_root . '/tests/regression/v30501_shipping_local_abandonment_behavior.php';
        require_once $addon_root . '/tests/fixtures/v096/FiniteDB.php';
        $db = new V096Db(); $GLOBALS['wpdb'] = $db;
        $method = 'ys_ec_ecpay_ship_family_c2c';
        $label = (object) [ 'id' => 12, 'order_id' => 7, 'provider' => 'ecpay', 'shipping_method' => $method, 'logistics_subtype' => 'FAMIC2C',
            'merchant_trade_no' => 'LEGACY12', 'provider_trade_no' => 'LOGI12', 'status' => 'label_created', 'is_cancelled' => 0, 'created_at' => '2026-12-12 00:00:00' ];
        $db->tables = [ 'wp_ys_ec_shipping_labels' => [ $label ], 'wp_ys_ec_shipping_label_attempts' => [],
            'wp_ys_ec_shipping_dispatch_guards' => [ (object) [ 'order_id' => 7, 'active_attempt_id' => null ] ], 'wp_ys_ec_orders' => [] ];
        $params = [ 'MerchantID' => 'UNITFAMI', 'MerchantTradeNo' => 'LEGACY12', 'AllPayLogisticsID' => 'LOGI12', 'LogisticsSubType' => 'FAMIC2C', 'LogisticsStatus' => '2001' ];
        $current_notify = str_starts_with( $case, 'current-' );
        $wire_numbers = [ 'current-wire-order-number' => 'YS20261212001', 'current-wire-rebuilt' => 'YS20261212001S1',
            'current-wire-yslg' => 'YSLG0000007A1B2C3D', 'current-wire-hashed' => 'YS' . substr( hash( 'sha256', 'ys.ecpay.domestic:v1|7|' . $method ), 0, 16 ) . 'S1' ];
        if ( $current_notify ) {
            $label->tracking_number = ''; $label->cvs_payment_no = 'ORIGINAL-PAY'; $label->validation_no = 'ORIGINAL-VALID';
            $params['LogisticsStatus'] = '3001'; $params['LogisticsStatusName'] = '  Path C:\\Temp %2F  '; $params['BookingNote'] = 'BOOK-12';
            $params['CVSPaymentNo'] = 'LATER-PAY'; $params['CVSValidationNo'] = 'LATER-VALID';
            $db->tables['wp_ys_ec_orders'] = [ (object) [ 'id' => 7, 'status' => 'processing', 'shipping_status' => 'label_created', 'tracking_number' => '',
                'shipping_status_detail' => null, 'payment_detail' => json_encode( [ 'refund' => [ 'receipt' => 'preserved' ] ] ) ] ];
            $label->status_code = ''; $label->status_updated_at = null; $label->updated_at = '2026-12-12 00:00:00';
            if ( 'current-legacy-success' !== $case ) {
                $attempt = (object) [ 'id' => 20, 'order_id' => 7, 'shipping_method' => $method, 'provider' => 'ecpay', 'operation_key' => str_repeat( 'a', 64 ),
                    'attempt' => 1, 'owner' => 'fixture-owner', 'merchant_trade_no' => 'LEGACY12', 'provider_trade_no' => 'LOGI12', 'label_id' => 12,
                    'state' => 'created', 'active_order_key' => 'o:7', 'note' => '' ];
                $db->tables['wp_ys_ec_shipping_label_attempts'] = [ $attempt ]; $db->tables['wp_ys_ec_shipping_dispatch_guards'][0]->active_attempt_id = 20;
            }
            if ( isset( $wire_numbers[ $case ] ) ) {
                // 以前送出去的編號格式：建單時存什麼就認什麼。
                $label->merchant_trade_no = $wire_numbers[ $case ]; $params['MerchantTradeNo'] = $wire_numbers[ $case ];
                $db->tables['wp_ys_ec_shipping_label_attempts'][0]->merchant_trade_no = $wire_numbers[ $case ];
            }
        }
        $no_label_retired = in_array( $case, [ 'no-label-retired', 'retired-no-label-bad-signature', 'retired-no-label-cross-id' ], true );
        $legacy_retired = in_array( $case, [ 'legacy-retired', 'retired-legacy-mid', 'retired-resend', 'retired-record-fail', 'retired-mapped' ], true );
        if ( $no_label_retired || 'pending' === $case ) {
            $db->tables['wp_ys_ec_shipping_labels'] = [];
            $attempt = (object) [ 'id' => 20, 'order_id' => 7, 'shipping_method' => $method, 'provider' => 'ecpay', 'operation_key' => str_repeat( 'a', 64 ),
                'attempt' => 1, 'owner' => 'fixture-owner', 'merchant_trade_no' => 'LEGACY12', 'provider_trade_no' => '', 'label_id' => null,
                'state' => 'indeterminate', 'active_order_key' => 'o:7', 'note' => '' ];
            $db->tables['wp_ys_ec_shipping_label_attempts'] = [ $attempt ]; $db->tables['wp_ys_ec_shipping_dispatch_guards'][0]->active_attempt_id = 20;
        }
        if ( $legacy_retired ) {
            $new_label = clone $label; $new_label->id = 15; $new_label->shipping_method = 'ys_ec_ecpay_ship_unimart_c2c'; $new_label->logistics_subtype = 'UNIMARTC2C';
            $new_label->merchant_trade_no = 'CURRENT15'; $new_label->provider_trade_no = 'LOGI15'; $db->tables['wp_ys_ec_shipping_labels'][] = $new_label;
            $attempt = (object) [ 'id' => 20, 'order_id' => 7, 'shipping_method' => $new_label->shipping_method, 'provider' => 'ecpay', 'operation_key' => str_repeat( 'a', 64 ),
                'attempt' => 1, 'owner' => 'fixture-owner', 'merchant_trade_no' => 'CURRENT15', 'provider_trade_no' => 'LOGI15', 'label_id' => 15,
                'state' => 'created', 'active_order_key' => 'o:7', 'note' => '' ];
            $db->tables['wp_ys_ec_shipping_label_attempts'] = [ $attempt ]; $db->tables['wp_ys_ec_shipping_dispatch_guards'][0]->active_attempt_id = 20;
        }
        if ( $legacy_retired || $no_label_retired ) {
            $scope = Local::capture_scope( $db ); $fence = [ 'db' => $db, 'handle' => $db->dbh ];
            $context = [ 'db' => $db, 'fence' => $fence, 'tx_fence' => $fence,
                'locked_order' => (object) [ 'id' => 7, 'shipping_method_id' => $attempt->shipping_method, 'shipping_provider' => 'ecpay' ], 'now' => '2026-12-12 00:00:00',
                'labels' => 'wp_ys_ec_shipping_labels', 'attempts' => 'wp_ys_ec_shipping_label_attempts', 'guards' => 'wp_ys_ec_shipping_dispatch_guards' ];
            $tuple = Local::tuple( $attempt, $legacy_retired ? $new_label : null );
            Local::abandon_in_transaction( $context, $scope, $tuple );
            if ( $legacy_retired ) {
                // 放掉之後建好的新單：遲到通知一個欄位都不能改到它。
                $next_label = clone $new_label; $next_label->id = 16; $next_label->merchant_trade_no = 'CURRENT15S1'; $next_label->provider_trade_no = 'LOGI16';
                $next_label->tracking_number = 'NEW-TRACK'; $next_label->created_at = '2026-12-12 00:10:00'; $db->tables['wp_ys_ec_shipping_labels'][] = $next_label;
                $next = clone $attempt; $next->id = 21; $next->attempt = 2; $next->operation_key = str_repeat( 'b', 64 ); $next->merchant_trade_no = 'CURRENT15S1';
                $next->provider_trade_no = 'LOGI16'; $next->label_id = 16; $next->state = 'created'; $next->active_order_key = 'o:7'; $next->note = '';
                $db->tables['wp_ys_ec_shipping_label_attempts'][] = $next; $db->tables['wp_ys_ec_shipping_dispatch_guards'][0]->active_attempt_id = 21;
            }
        }
        if ( $legacy_retired || $no_label_retired ) {
            $db->tables['wp_ys_ec_orders'] = [ (object) [ 'id' => 7, 'status' => 'processing', 'shipping_status' => 'label_created', 'tracking_number' => 'NEW-TRACK',
                'payment_detail' => json_encode( [ 'shipping' => [ 'allpay_logistics_id' => 'LOGI15' ] ] ) ] ];
        }
        if ( 'retired-mapped' === $case ) { $params['LogisticsStatus'] = '3001'; }
        if ( 'retired-no-label-cross-id' === $case ) { $foreign = clone $label; $foreign->id = 99; $foreign->order_id = 8; $foreign->merchant_trade_no = 'OTHER88'; $db->tables['wp_ys_ec_shipping_labels'][] = $foreign; }
        if ( 'ambiguous' === $case ) { $duplicate = clone $label; $duplicate->id = 13; $db->tables['wp_ys_ec_shipping_labels'][] = $duplicate; }
        if ( 'subtype-cross' === $case ) { $label->shipping_method = 'ys_ec_ecpay_ship_unimart'; $label->logistics_subtype = 'FAMI'; $params['LogisticsSubType'] = 'FAMI'; $method = $label->shipping_method; $params['MerchantID'] = 'UNITUNI'; }
        if ( 'foreign-link' === $case ) { $db->tables['wp_ys_ec_shipping_label_attempts'][] = (object) [ 'id' => 33, 'order_id' => 7, 'label_id' => 12, 'provider' => 'payuni', 'merchant_trade_no' => 'OTHER', 'provider_trade_no' => 'OTHER33' ]; }
        if ( 'unknown' === $case ) { $db->tables['wp_ys_ec_shipping_labels'] = []; $params['MerchantTradeNo'] = 'UNKNOWN'; $params['AllPayLogisticsID'] = 'UNKNOWN99'; }
        if ( in_array( $case, [ 'mid-mismatch', 'retired-legacy-mid' ], true ) ) { $params['MerchantID'] = 'UNITOTHER'; }
        if ( 'case-wire-cross' === $case ) { $params['MerchantTradeNo'] = 'legacy12'; }
        if ( 'missing-subtype' === $case ) { unset( $params['LogisticsSubType'] ); }
        $creds = Settings::credentials( $method ); $params['CheckMacValue'] = CheckMacValue::generate( $params, $creds['hash_key'], $creds['hash_iv'], 'md5' );
        if ( in_array( $case, [ 'bad-signature', 'retired-no-label-bad-signature' ], true ) ) { $params['CheckMacValue'] = str_repeat( '0', 32 ); }
        if ( 'storage-error' === $case ) { $db->fail_read = true; }
        if ( 'source-rebind' === $case ) { $db->rebind_on_trade_read = true; }
        $before = serialize( $db->tables );
        register_shutdown_function( static function () use ( $db, $before, $current_notify ): void {
            fwrite( STDERR, 'V096_FACTS:' . json_encode( [ 'data_unchanged' => serialize( $db->tables ) === $before,
                'replay_writes' => \YangSheep\Ecommerce\Security\YSWebhookGuard::$writes,
                'method_reads' => Settings::$method_reads, 'subtype_reads' => Settings::$subtype_reads,
                'notify_events' => $GLOBALS['v096_notify_events'], 'current_read_after_lock' => $db->current_read_after_lock,
                'timeline' => array_values( $db->timeline ), 'intercepted' => $GLOBALS['v096_intercepted'] ?? null,
                'current_order' => $current_notify ? (array) ( $db->tables['wp_ys_ec_orders'][0] ?? [] ) : null,
                'current_label' => $current_notify ? (array) ( $db->tables['wp_ys_ec_shipping_labels'][0] ?? [] ) : null,
                'native_db' => false ] ) . "\n" );
        } );
        $controller = new Controller();
        if ( 'admin-context-probe' === $case ) {
            $depth = new ReflectionProperty( \YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority::class, 'guard_depth' ); $depth->setValue( null, [ 7 => 1 ] );
            $GLOBALS['v30501_actor'] = 11;
            $admin = \YangSheep\Ecommerce\Services\Shipping\YSShippingAdminStoreContext::issue( 7 );
            $record = [ 'context' => 'admin', 'order_id' => 7 ]; $claim = [ 'admin_store_context' => $admin, 'order_id' => 7 ];
            $checks = [ Contract::admin_claim_matches( $record, $claim ),
                ! Contract::admin_claim_matches( $record, [ 'order_id' => 7 ] ),
                ! Contract::admin_claim_matches( [ 'context' => 'admin', 'order_id' => 8 ], $claim ),
                ! Contract::admin_claim_matches( $record, [ 'admin_store_context' => (object) [ 'order_id' => 7 ], 'order_id' => 7 ] ),
                Contract::admin_claim_matches( [ 'context' => 'checkout', 'order_id' => 0 ], [ 'order_id' => 999 ] ),
                Contract::admin_claim_matches( [ 'context' => 'subscription' ], [ 'subscription_id' => 31 ] ),
                ! Contract::admin_claim_matches( [ 'context' => 'admin', 'order_id' => 0 ], $claim ),
                ! Contract::admin_claim_matches( [ 'context' => 'checkout', 'order_id' => 7 ], $claim ) ];
            // 沒有訂單編號的後台憑證：訂單目前沒有可放掉的舊物流單才收；資料讀不到不收。
            $labels = $db->tables['wp_ys_ec_shipping_labels']; $db->tables['wp_ys_ec_shipping_labels'] = [];
            $checks[] = Contract::admin_claim_matches( [ 'context' => 'admin', 'order_id' => 0 ], $claim ) && Contract::admin_claim_matches( [ 'context' => 'admin' ], $claim );
            $db->fail_read = true; $checks[] = ! Contract::admin_claim_matches( [ 'context' => 'admin', 'order_id' => 0 ], $claim );
            $db->fail_read = false; $db->last_error = ''; $db->tables['wp_ys_ec_shipping_labels'] = $labels;
            $GLOBALS['v30501_actor'] = 12; $checks[] = ! Contract::admin_claim_matches( $record, $claim );
            $depth->setValue( null, [] ); $checks[] = ! Contract::admin_claim_matches( $record, $claim );
            echo json_encode( [ 'admin_predicate_checks' => $checks ] ); exit( 0 );
        }
        if ( 'legacy-current-probe' === $case ) {
            $lookup = ( new ReflectionMethod( Controller::class, 'find_label' ) )->invoke( $controller, $params );
            $bound_method = (string) ( $lookup['label']->shipping_method ?? '' );
            $verified = ( new ReflectionMethod( Controller::class, 'verify' ) )->invoke( $controller, $params, $bound_method );
            $authority = is_object( $lookup['label'] ?? null ) ? ( new ReflectionMethod( Controller::class, 'callback_authority_status' ) )->invoke( $controller, $lookup['label'] ) : 'unbound';
            echo json_encode( [ 'lookup' => $lookup['status'], 'verified' => $verified, 'authority' => $authority ] ); exit( 0 );
        }
        if ( 'retired-resend' === $case ) {
            $GLOBALS['v096_intercept'] = true;
            try { $controller->notify( new WP_REST_Request( $params ) ); } catch ( V096Response $response ) { $GLOBALS['v096_intercepted'] = $response->getCode(); }
        }
        $controller->notify( new WP_REST_Request( $params ) ); exit( 3 );
    }
    $cases = $has_contract ? [ 'old-core-probe' => null, 'legacy-current-probe' => null, 'admin-context-probe' => null, 'no-label-retired' => 200, 'legacy-retired' => 200,
        'retired-resend' => 200, 'retired-mapped' => 200, 'retired-record-fail' => 503,
        'retired-legacy-mid' => 400, 'retired-no-label-bad-signature' => 400, 'retired-no-label-cross-id' => 400,
        'ambiguous' => 400, 'subtype-cross' => 400, 'foreign-link' => 400, 'pending' => 503, 'unknown' => 200,
        'mid-mismatch' => 400, 'case-wire-cross' => 400, 'missing-subtype' => 400,
        'bad-signature' => 400, 'storage-error' => 503, 'source-rebind' => 503,
        'current-success' => 200, 'current-legacy-success' => 200, 'current-db-commit-fail' => 503,
        'current-wire-order-number' => 200, 'current-wire-rebuilt' => 200, 'current-wire-yslg' => 200, 'current-wire-hashed' => 200 ] : [ 'legacy-current-probe' => null ];
    $passed = 0; $failed = 0;
    foreach ( $cases as $case => $expected_status ) {
        $out_path = null; $err_path = null; $owned_dir = null; $owned_root = false; $created_dir = false;
        $transport_failed = false; $process = null;
        try {
            $temp_root = realpath( sys_get_temp_dir() );
            if ( false === $temp_root ) { throw new RuntimeException( 'child evidence root unavailable' ); }
            $owned_dir = $temp_root . DIRECTORY_SEPARATOR . 'ys-ecpay-v096-' . bin2hex( random_bytes( 12 ) );
            if ( ! mkdir( $owned_dir, 0700 ) ) { throw new RuntimeException( 'child evidence allocation unavailable' ); }
            $created_dir = true; $owned_root = realpath( $owned_dir );
            if ( false === $owned_root || dirname( $owned_root ) !== $temp_root ) { throw new RuntimeException( 'child evidence root changed' ); }
            $out_path = $owned_root . DIRECTORY_SEPARATOR . 'stdout.raw'; $err_path = $owned_root . DIRECTORY_SEPARATOR . 'stderr.raw';
            $process = proc_open( [ PHP_BINARY, '-n', __FILE__, '--case', $case ],
                [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $out_path, 'wb' ], 2 => [ 'file', $err_path, 'wb' ] ], $pipes, $addon_root, null, [ 'bypass_shell' => true ] );
            if ( ! is_resource( $process ) ) { throw new RuntimeException( 'child unavailable' ); }
            fclose( $pipes[0] ); $exit = proc_close( $process ); $process = null;
            $body = file_get_contents( $out_path ); $diag = file_get_contents( $err_path );
            if ( ! is_string( $body ) || ! is_string( $diag ) ) { throw new RuntimeException( 'child evidence read unavailable' ); }
        } catch ( Throwable $error ) { $transport_failed = true; }
        finally {
            if ( is_resource( $process ) ) { proc_terminate( $process ); proc_close( $process ); }
            if ( $created_dir && false !== $owned_root && realpath( $owned_dir ) === $owned_root && dirname( $owned_root ) === realpath( sys_get_temp_dir() ) ) {
                foreach ( [ $out_path, $err_path ] as $owned_file ) {
                    if ( ! is_string( $owned_file ) || ! file_exists( $owned_file ) ) { continue; }
                    $resolved = realpath( $owned_file );
                    if ( false !== $resolved && ! is_link( $owned_file ) && dirname( $resolved ) === $owned_root ) {
                        if ( ! unlink( $owned_file ) ) { $transport_failed = true; }
                    } else { $transport_failed = true; }
                }
                if ( ! rmdir( $owned_dir ) ) { $transport_failed = true; }
            } elseif ( $created_dir ) {
                $transport_failed = true;
            }
        }
        if ( $transport_failed ) { fwrite( STDERR, "HARNESS child evidence transport/cleanup unavailable\n" ); exit( 2 ); }
        if ( str_contains( $diag, 'HARNESS' ) || str_contains( $diag, 'Fatal error' ) || str_contains( $diag, 'Warning:' ) ) { fwrite( STDERR, $diag ); exit( 2 ); }
        preg_match( '/V096_FACTS:(\{[^\n]+\})/', $diag, $match ); $facts = isset( $match[1] ) ? json_decode( $match[1], true ) : [];
        preg_match( '/V096_STATUS:([0-9]+)/', $diag, $status ); $actual_http = isset( $status[1] ) ? (int) $status[1] : null;
        $ok = 0 === $exit;
        if ( null === $expected_status ) {
            $probe = json_decode( $body, true );
            $ok = $ok && ( 'admin-context-probe' === $case ? ( count( $probe['admin_predicate_checks'] ?? [] ) === 12 && ! in_array( false, $probe['admin_predicate_checks'], true ) )
                : ( 'old-core-probe' === $case ? [ true, true, true, true ] === ( $probe['old_core'] ?? null ) : ( $probe['lookup'] ?? null ) === 'found' && true === ( $probe['verified'] ?? false ) && ( $probe['authority'] ?? null ) === 'current' ) );
        } else { $ok = $ok && $actual_http === $expected_status && ( 200 !== $expected_status || $body === '1|OK' ); }
        if ( 'old-core-probe' !== $case && ! str_starts_with( $case, 'current-' ) ) { $ok = $ok && true === ( $facts['data_unchanged'] ?? false ) && 0 === ( $facts['replay_writes'] ?? -1 ); }
        if ( in_array( $case, [ 'no-label-retired', 'legacy-retired', 'retired-resend', 'retired-mapped' ], true ) ) {
            // 舊單的遲到通知：訂單、物流單、建單紀錄與新單一個位元組都不變，只在訂單時間軸留一筆。
            $late = $facts['timeline'][0] ?? [];
            $ok = $ok && 1 === count( $facts['timeline'] ?? [] ) && 7 === ( $late['order_id'] ?? null ) && 'stale_label' === ( $late['blocked'] ?? null )
                && ( 'no-label-retired' === $case ? 0 : 12 ) === ( $late['label_id'] ?? null ) && ( 'no-label-retired' === $case ? 0 : 16 ) === ( $late['current_label_id'] ?? null )
                && ( 'retired-mapped' === $case ? 'in_transit' : 'unmapped' ) === ( $late['to'] ?? null ) && 'ecpay' === ( $late['provider'] ?? null )
                && ! in_array( 'pipeline_persist', $facts['notify_events'] ?? [], true ) && ! in_array( 'hook', $facts['notify_events'] ?? [], true );
            if ( 'retired-resend' === $case ) { $ok = $ok && 200 === ( $facts['intercepted'] ?? null ) && 2 === count( array_keys( $facts['notify_events'] ?? [], 'late_notice', true ) ); }
        } elseif ( 'old-core-probe' !== $case && ! str_ends_with( $case, '-probe' ) ) {
            $ok = $ok && [] === ( $facts['timeline'] ?? null );
        }
        if ( 'retired-record-fail' === $case ) { $ok = $ok && $body === '0|Persistence failed'; }
        if ( str_starts_with( $case, 'current-' ) ) {
            $events = $facts['notify_events'] ?? [];
            $expected = 'current-db-commit-fail' === $case
                ? [ 'lock', 'current_after_lock', 'detail_commit:persisted', 'pipeline_persist', 'detail_commit:failed', 'unlock', 'status:503' ]
                : [ 'lock', 'current_after_lock', 'detail_commit:persisted', 'pipeline_persist', 'detail_commit:persisted', 'scalar_persist', 'label_persist', 'detail_commit:persisted', 'unlock', 'hook', 'status:200' ];
            $ok = $ok && $events === $expected && true === ( $facts['current_read_after_lock'] ?? false ) && 0 === ( $facts['replay_writes'] ?? -1 );
            $detail = json_decode( $facts['current_order']['payment_detail'] ?? '', true );
            if ( 'current-db-commit-fail' === $case ) {
                $ok = $ok && ! isset( $detail['shipping']['logistics_status'] ) && ( $facts['current_label']['status'] ?? null ) === 'label_created' && $body === '0|Persistence failed';
            } else {
                $ok = $ok && ( $detail['refund']['receipt'] ?? null ) === 'preserved' && ( $detail['shipping']['logistics_status'] ?? null ) === '3001'
                    && ( $detail['shipping']['logistics_status_msg'] ?? null ) === 'Path C:\\Temp %2F'
                    && ( $facts['current_order']['tracking_number'] ?? null ) === 'BOOK-12' && ( $facts['current_label']['status'] ?? null ) === 'in_transit'
                    && ( $facts['current_label']['tracking_number'] ?? null ) === 'BOOK-12' && ( $facts['current_label']['cvs_payment_no'] ?? null ) === 'ORIGINAL-PAY'
                    && ( $facts['current_label']['validation_no'] ?? null ) === 'ORIGINAL-VALID';
            }
        }
        if ( in_array( $case, [ 'legacy-current-probe', 'legacy-retired', 'no-label-retired' ], true ) ) { $ok = $ok && ( $facts['method_reads'] ?? [] ) === [ 'ys_ec_ecpay_ship_family_c2c' ]; }
        if ( 'subtype-cross' === $case ) { $ok = $ok && ( $facts['method_reads'] ?? [] ) === [ 'ys_ec_ecpay_ship_unimart' ]; }
        echo 'CASE_RESULT:' . json_encode( [ 'case' => $case, 'exit' => $exit, 'expected_http' => $expected_status, 'actual_http' => $actual_http,
            'body' => $body, 'child_diagnostics' => $diag, 'facts' => $facts ] ) . "\n";
        if ( $ok ) { ++$passed; echo "PASS {$case}\n"; } else { ++$failed; echo "FAIL {$case}\n"; }
    }
    if ( ! $has_contract ) { echo "BASELINE_GAP 這個外掛版本沒有放掉舊物流單的契約，只跑沒有建單紀錄的舊物流單那一格\n"; }
    echo "RESULT {$passed} passed, {$failed} failed\n"; exit( $failed > 0 ? 1 : 0 );
}
