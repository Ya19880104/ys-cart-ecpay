<?php
declare(strict_types=1);

/** Two resolver-entry cases plus the status query for every stored number format. Provider/config/maintenance/HTTP and the existing Core storage models are finite seams. */
namespace YangSheep\YSCartEcpay\Support {
    final class Settings {
        public static function logistics_credentials_for_method( string $method ): array { return [ 'merchant_id' => '2000132', 'hash_key' => '1234567890123456', 'hash_iv' => '6543210987654321' ]; }
        public static function has_logistics_credentials_for_method( string $method ): bool { return true; }
        public static function logistics_endpoint( string $path, string $method = '' ): string { return 'https://fixture.invalid' . $path; }
    }
    final class ShippingMethodOperability {
        public static function is_operable( string $method ): bool { return $method === 'ys_ec_ecpay_ship_unimart_c2c'; }
    }
    final class ProviderMaintenanceLock {
        public static array $tokens = [];
        public static array $events = [];
        public static function reader_lease(): ?object {
            $db = $GLOBALS['wpdb']; $token = 'resolver-lease-' . count( self::$events );
            self::$tokens[ $token ] = [ $db, $db->dbh, $db->prefix, $db->dbname ]; self::$events[] = [ 'begin', $db ];
            return new class( $token ) {
                public function __construct( public string $token ) {}
                public function __destruct() { ProviderMaintenanceLock::reader_end( $this->token ); }
            };
        }
        public static function reader_fence( string $token ): bool {
            $db = $GLOBALS['wpdb'];
            $ok = ( self::$tokens[ $token ] ?? null ) === [ $db, $db->dbh, $db->prefix, $db->dbname ] && $db->transaction_depth() === 0;
            self::$events[] = [ 'renew', $db ]; return $ok;
        }
        public static function reader_end( string $token ): void {
            if ( $token === '' ) { return; }
            self::$events[] = [ 'end', $GLOBALS['wpdb'] ]; unset( self::$tokens[ $token ] );
        }
    }
}
namespace {
    $core = getenv( 'YS_CORE_SOURCE_ROOT' );
    if ( ! is_string( $core ) || ! is_file( $core . '/tests/regression/fixtures/shipping-rebuild-runtime.php' ) ) { fwrite( STDERR, "HARNESS YS_CORE_SOURCE_ROOT must name the fixed shared Core/helper\n" ); exit( 2 ); }
    require_once $core . '/tests/regression/fixtures/shipping-rebuild-runtime.php';
    $addon = dirname( __DIR__, 2 );
    spl_autoload_register( static function ( string $class ) use ( $addon ): void {
        $prefix = 'YangSheep\\YSCartEcpay\\';
        if ( str_starts_with( $class, $prefix ) ) { $file = $addon . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php'; if ( is_file( $file ) ) { require_once $file; } }
    } );
    foreach ( [ 'Shipping/YSShippingInterface.php', 'Services/Shipping/YSShippingAdminStoreContext.php',
        'Services/Shipping/YSShippingPrintCoverage.php', 'Services/Shipping/YSShippingPrintMarker.php',
        'Services/Shipping/YSEcpayPrintAdapter.php', 'Admin/YSShippingPrint.php' ] as $relative ) { require_once $core . '/src/' . $relative; }
    use YangSheep\Ecommerce\Handlers\YSShippingHandler as Handler;
    use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority as Authority;
    use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingRequester as Requester;
    use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingUnimartC2C as Method;
    use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock as Maintenance;
    use YangSheep\YSCartEcpay\Support\CheckMacValue;
    use YangSheep\YSCartEcpay\Support\Settings;
    if ( ! method_exists( Requester::class, 'resolve_created_operation' ) || ! method_exists( Authority::class, 'resolve_ecpay_created' ) ) { echo "FEATURE_ABSENT verified created resolution\n"; exit( 2 ); }
    /** The observed resolver TX adds this single exact current-read dependency to the existing finite Core storage. */
    final class V098ResolverWpdb extends V30502RebuildWpdb {
        private array $resolver_prepared = [];
        private ?array $resolver_tx = null;
        public array $resolver_trace = [];
        private function resolver_observation( string $stage, string $template ): void {
            if ( empty( $GLOBALS['v098_trace'] ) ) { return; }
            if ( count( $this->resolver_trace ) >= 64 ) { $GLOBALS['v098_trace_truncated'] = true; return; }
            $snapshot = [];
            foreach ( [ 'shipping_labels', 'shipping_label_attempts' ] as $suffix ) {
                $snapshot[ $suffix ] = [];
                foreach ( $this->rows[ 'wp_ys_ec_' . $suffix ] as $row ) {
                    $fields = [];
                    foreach ( [ 'id', 'order_id', 'provider', 'shipping_method', 'logistics_subtype', 'merchant_trade_no', 'provider_trade_no',
                        'state', 'label_id', 'operation_key', 'owner', 'active_order_key', 'is_cancelled', 'label_printed', 'status', 'created_at', 'updated_at' ] as $key ) {
                        $fields[ $key ] = [ 'exists' => array_key_exists( $key, $row ), 'type' => get_debug_type( $row[ $key ] ?? null ),
                            'value' => $row[ $key ] ?? null ];
                    }
                    foreach ( [ 'cvs_payment_no', 'validation_no', 'raw_response', 'note' ] as $key ) {
                        $fields[ $key ] = [ 'exists' => array_key_exists( $key, $row ), 'type' => get_debug_type( $row[ $key ] ?? null ),
                            'sha256' => is_string( $row[ $key ] ?? null ) ? hash( 'sha256', $row[ $key ] ) : null ];
                    }
                    $snapshot[ $suffix ][] = $fields;
                }
            }
            $this->resolver_trace[] = [ 'stage' => $stage, 'template' => $template, 'tx_depth' => $this->transaction_depth(),
                'source_global_same' => $this === ( $GLOBALS['wpdb'] ?? null ), 'last_error_present' => $this->last_error !== '',
                'row_counts' => array_map( 'count', $snapshot ), 'rows' => $snapshot ];
        }
        public function prepare( string $sql, ...$args ): string {
            $value = parent::prepare( $sql, ...$args ); $flat = [];
            foreach ( $args as $arg ) { foreach ( (array) $arg as $part ) { $flat[] = $part; } }
            $this->resolver_prepared[ $value ] = [ preg_replace( '/\s+/', ' ', trim( $sql ) ), $flat ];
            return $value;
        }
        public function query( string $sql ) {
            $template = $this->resolver_prepared[ $sql ][0] ?? ( in_array( $sql, [ 'START TRANSACTION', 'ROLLBACK', 'COMMIT' ], true ) ? $sql : strtok( $sql, ' ' ) . ' [unprepared; values omitted]' );
            $observe = 1 === preg_match( '/\A(?:START TRANSACTION|INSERT\b|UPDATE\b|ROLLBACK\b|COMMIT\b)/', $template );
            if ( $observe ) { $this->resolver_observation( 'before_query', $template ); }
            $modeled = $this->resolver_nullable_full_cas( $sql, $template );
            $result = null === $modeled ? parent::query( $sql ) : $modeled;
            if ( $sql === 'START TRANSACTION' && false !== $result ) { $this->resolver_tx = [ $this->dbh, $this->prefix, $this->dbname, $this->connection_id, $this->owner_nonce ]; }
            if ( in_array( $sql, [ 'COMMIT', 'ROLLBACK' ], true ) ) { $this->resolver_tx = null; }
            if ( $observe ) { $this->resolver_observation( 'after_query', $template ); }
            return $result;
        }
        /** One observed prepared CAS: parent finite parser cannot express its two real SQL IS NULL predicates. */
        private function resolver_nullable_full_cas( string $sql, string $template ): ?int {
            if ( ! str_starts_with( $template, 'UPDATE wp_ys_ec_shipping_label_attempts SET ' )
                || ! str_contains( $template, '`provider_trade_no` IS NULL' ) ) { return null; }
            $columns = [ 'order_id' => 'int', 'shipping_method' => 'string', 'provider' => 'string', 'operation_key' => 'string',
                'attempt' => 'int', 'owner' => 'string', 'merchant_trade_no' => 'string', 'state' => 'string', 'active_order_key' => 'string',
                'created_at' => 'string', 'updated_at' => 'string' ];
            // 說明不是英文時，YS CART 改送十六進位；寫入與比對各自看自己那一句。
            $hex = 'CONVERT(UNHEX(%s) USING utf8mb4)'; $hex_match = 'CAST(`note` AS BINARY) = CAST(' . $hex . ' AS BINARY)';
            $hex_set = str_contains( $template, '`note` = ' . $hex ); $hex_where = str_contains( $template, $hex_match );
            $predicates = [];
            foreach ( $columns as $column => $type ) {
                $predicates[] = '`' . $column . '` = ' . ( $type === 'int' ? '%d' : '%s' );
                if ( $type === 'string' ) { $predicates[] = 'CAST(`' . $column . '` AS BINARY) = CAST(%s AS BINARY)'; }
            }
            array_push( $predicates, '`provider_trade_no` IS NULL', '`label_id` IS NULL', '`id` = %d', ...( $hex_where ? [ $hex_match ] : [ '`note` = %s', 'CAST(`note` AS BINARY) = CAST(%s AS BINARY)' ] ) );
            $expected = 'UPDATE wp_ys_ec_shipping_label_attempts SET `state` = %s, `provider_trade_no` = %s, `label_id` = %d, `note` = ' . ( $hex_set ? $hex : '%s' ) . ', `updated_at` = %s WHERE '
                . implode( ' AND ', $predicates ) . ' AND ' . \YangSheep\Ecommerce\Services\Checkout\YSCheckoutTransactionFence::RENEWAL_SQL_V1;
            if ( $template !== $expected ) { $this->resolver_harness( 'unknown nullable full-CAS template' ); }
            $args = $this->resolver_prepared[ $sql ][1] ?? [];
            $set_columns = [ 'state', 'provider_trade_no', 'label_id', 'note', 'updated_at' ]; $data = [];
            foreach ( $set_columns as $index => $column ) {
                if ( $column === 'label_id' ? ! is_int( $args[ $index ] ?? null ) || $args[ $index ] <= 0 : ! is_string( $args[ $index ] ?? null ) ) {
                    $this->resolver_harness( 'full-CAS SET type' );
                }
                $data[ $column ] = 'note' === $column && $hex_set ? (string) hex2bin( $args[ $index ] ) : $args[ $index ];
            }
            $where = [ 'provider_trade_no' => null, 'label_id' => null ]; $cursor = 5;
            foreach ( $columns + [ 'id' => 'int', 'note' => 'string' ] as $column => $type ) {
                $value = $args[ $cursor++ ] ?? null;
                if ( 'note' === $column && $hex_where ) { $where[ $column ] = (string) hex2bin( (string) $value ); continue; }
                if ( $type === 'int' ? ! is_int( $value ) || $value <= 0 : ! is_string( $value ) || ( $args[ $cursor++ ] ?? null ) !== $value ) {
                    $this->resolver_harness( 'full-CAS WHERE type/twin mismatch' );
                }
                $where[ $column ] = $value;
            }
            $this->queries[] = $sql;
            foreach ( $this->interleave as $needle => $callback ) { if ( $needle !== '' && str_contains( $sql, $needle ) ) { unset( $this->interleave[ $needle ] ); $callback(); } }
            if ( $this !== ( $GLOBALS['wpdb'] ?? null ) || $this->transaction_depth() <= 0
                || $this->resolver_tx !== [ $this->dbh, $this->prefix, $this->dbname, $this->connection_id, $this->owner_nonce ]
                || count( $args ) !== $cursor + 3 || array_slice( $args, $cursor ) !== [ $this->connection_id, $this->dbname, $this->owner_nonce ] ) {
                $this->resolver_harness( 'full-CAS original scope/TX/fence' );
            }
            $this->last_error = ''; $changed = 0;
            foreach ( $this->rows['wp_ys_ec_shipping_label_attempts'] as &$row ) {
                $matches = true;
                foreach ( $where as $column => $value ) {
                    if ( ! array_key_exists( $column, $row ) ) { $this->resolver_harness( 'full-CAS column missing from finite schema row' ); }
                    if ( $row[ $column ] !== $value ) { $matches = false; break; }
                }
                if ( $matches && array_replace( $row, $data ) !== $row ) { $row = array_replace( $row, $data ); ++$changed; }
            } unset( $row );
            return $changed;
        }
        private function resolver_harness( string $reason ): never {
            $GLOBALS['v30502_harness'][] = $reason; fwrite( STDERR, 'HARNESS resolver finite dependency: ' . $reason . "\n" );
            throw new RuntimeException( 'HARNESS resolver finite dependency: ' . $reason );
        }
        public function get_row( string $sql ) {
            [ $template, $args ] = $this->resolver_prepared[ $sql ] ?? [ $sql, [] ];
            $expected = "SELECT * FROM wp_ys_ec_shipping_labels WHERE order_id = %d AND is_cancelled = 0 AND status <> 'cancelled' AND "
                . \YangSheep\Ecommerce\Services\Checkout\YSCheckoutTransactionFence::RENEWAL_SQL_V1 . ' ORDER BY created_at DESC, id DESC LIMIT 1 FOR UPDATE';
            if ( $template !== $expected ) { return parent::get_row( $sql ); }
            $this->queries[] = $sql;
            foreach ( $this->interleave as $needle => $callback ) { if ( $needle !== '' && str_contains( $sql, $needle ) ) { unset( $this->interleave[ $needle ] ); $callback(); } }
            if ( $this !== ( $GLOBALS['wpdb'] ?? null ) || $this->transaction_depth() <= 0
                || $this->resolver_tx !== [ $this->dbh, $this->prefix, $this->dbname, $this->connection_id, $this->owner_nonce ]
                || count( $args ) !== 4 || ! is_int( $args[0] ) || $args[0] <= 0
                || array_slice( $args, 1 ) !== [ $this->connection_id, $this->dbname, $this->owner_nonce ] ) { $this->resolver_harness( 'exact current SELECT requires its original scope/TX/bindings' ); }
            $this->last_error = '';
            if ( $this->active_label_read_fails ) { $this->last_error = 'read failed'; return null; }
            $rows = array_values( array_filter( $this->rows['wp_ys_ec_shipping_labels'],
                static fn( array $row ): bool => (int) ( $row['order_id'] ?? 0 ) === $args[0] && (int) ( $row['is_cancelled'] ?? 0 ) === 0
                    && is_string( $row['status'] ?? null ) && $row['status'] !== 'cancelled' ) );
            usort( $rows, static fn( array $a, array $b ): int => strcmp( (string) ( $b['created_at'] ?? '' ), (string) ( $a['created_at'] ?? '' ) ) ?: (int) $b['id'] <=> (int) $a['id'] );
            return [] === $rows ? null : (object) $rows[0];
        }
    }
    if ( ! function_exists( 'get_current_user_id' ) ) { function get_current_user_id(): int { return 7; } }
    function wp_remote_post( string $url, array $args ): array {
        ++$GLOBALS['v098_http_calls'];
        // 用訂單編號問的那一次等 15 秒，加上用物流編號問的 30 秒，不超過一般主機 60 秒的上限。
        if ( $url !== 'https://fixture.invalid/Helper/QueryLogisticsTradeInfo/V5' || ( $args['timeout'] ?? null ) !== ( isset( $args['body']['MerchantTradeNo'] ) ? 15 : 30 ) ) { throw new RuntimeException( 'HARNESS unexpected provider endpoint/timeout' ); }
        $params = $GLOBALS['v098_params'];
        $credentials = Settings::logistics_credentials_for_method( 'ys_ec_ecpay_ship_unimart_c2c' );
        $params['CheckMacValue'] = CheckMacValue::generate( $params, $credentials['hash_key'], $credentials['hash_iv'], 'md5' );
        if ( $GLOBALS['v098_drift'] ) { $GLOBALS['v098_replacement'] = new V30502RebuildWpdb(); $GLOBALS['v098_replacement']->dbname = 'other_synthetic_site'; $GLOBALS['wpdb'] = $GLOBALS['v098_replacement']; }
        $GLOBALS['v098_requests'][] = $args['body'];
        return [ 'response' => [ 'code' => 200 ], 'body' => $GLOBALS['v098_body'] ?? http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ) ];
    }
    function is_wp_error( mixed $value ): bool { return false; }
    function wp_remote_retrieve_response_code( array $value ): int { return $value['response']['code']; }
    function wp_remote_retrieve_body( array $value ): string { return $value['body']; }
    function setup098(): array {
        $GLOBALS['v098_http_calls'] = 0; $GLOBALS['v098_drift'] = false; $GLOBALS['v098_replacement'] = null; $GLOBALS['v098_trace'] = false; $GLOBALS['v098_trace_truncated'] = false;
        Maintenance::$events = []; Maintenance::$tokens = [];
        $boundary = v30502_rebuild_reset( new Method(), [ 'success' => false, 'outcome' => 'indeterminate', 'message' => 'synthetic create result unknown' ], new V098ResolverWpdb() );
        // This observed old order legitimately predates persisted provider/snapshot authority.
        $GLOBALS['wpdb']->rows['wp_ys_ec_orders'][0]['shipping_provider'] = '';
        $GLOBALS['wpdb']->sync_model_source(); \YangSheep\Ecommerce\Models\YSOrder::forget( 42 );
        Handler::create_shipping_label( 42 );
        $db = $GLOBALS['wpdb']; $attempts = $db->rows['wp_ys_ec_shipping_label_attempts'];
        $attempt = (object) end( $attempts );
        if ( ( $attempt->state ?? null ) !== 'indeterminate' ) { fwrite( STDERR, "HARNESS setup did not persist an indeterminate attempt\n" ); exit( 2 ); }
        $GLOBALS['v098_params'] = [ 'MerchantID' => '2000132', 'MerchantTradeNo' => $attempt->merchant_trade_no, 'AllPayLogisticsID' => '900000003',
            'LogisticsType' => 'CVS_UNIMARTC2C', 'LogisticsStatus' => '300', 'CVSPaymentNo' => '123456789012', 'CVSValidationNo' => '1234' ];
        $GLOBALS['v098_trace'] = true;
        return [ new Requester( new Method() ), $db, $attempt ];
    }
    $pass072 = 0; $fail072 = 0;
    function check072( string $name, bool $value ): void { global $pass072, $fail072; $value ? ++$pass072 : ++$fail072; echo ( $value ? 'PASS ' : 'FAIL ' ) . $name . "\n"; }
    [ $requester, $db, $attempt ] = setup098(); $order_before = $db->rows['wp_ys_ec_orders'];
    $result = $requester->resolve_created_operation( $attempt, '900000003', 'explicit fixture provider observation' );
    $labels = $db->rows['wp_ys_ec_shipping_labels']; $saved = $db->rows['wp_ys_ec_shipping_label_attempts'][0];
    echo 'RESOLUTION_FACTS ' . json_encode( [ 'case' => 'complete_descriptor', 'result' => $result, 'http_calls' => $GLOBALS['v098_http_calls'],
        'label_count' => count( $labels ), 'attempt_state' => $saved['state'] ?? null, 'lease_events' => array_column( Maintenance::$events, 0 ),
        'active_lease_count' => count( Maintenance::$tokens ), 'order_unchanged' => $db->rows['wp_ys_ec_orders'] === $order_before,
        'tx_trace' => $db->resolver_trace, 'trace_truncated' => $GLOBALS['v098_trace_truncated'] ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
    check072( 'public resolver uses the actual lease ABI, performs one signed query and commits the complete descriptor without resending/create/order mutations',
        true === ( $result['success'] ?? false ) && $GLOBALS['v098_http_calls'] === 1 && count( $labels ) === 1
        && $labels[0]['logistics_subtype'] === 'UNIMARTC2C' && $labels[0]['cvs_payment_no'] === '123456789012' && $labels[0]['validation_no'] === '1234'
        && $labels[0]['status'] === 'pending_reconciliation' && $saved['state'] === 'created'
        && ( json_decode( $labels[0]['raw_response'], true )['MerchantID'] ?? null ) === '2000132' && $db->rows['wp_ys_ec_orders'] === $order_before && Maintenance::$tokens === [] );
    [ $requester, $db, $attempt ] = setup098(); $before = $db->rows; $GLOBALS['v098_drift'] = true;
    $result = $requester->resolve_created_operation( $attempt, '900000003', 'explicit fixture source drift' );
    $replacement = $GLOBALS['v098_replacement'];
    echo 'RESOLUTION_FACTS ' . json_encode( [ 'case' => 'source_rebind', 'result' => $result, 'http_calls' => $GLOBALS['v098_http_calls'],
        'original_rows_unchanged' => $db->rows === $before, 'replacement_created' => is_object( $replacement ),
        'replacement_query_count' => is_object( $replacement ) ? count( $replacement->queries ) : null,
        'replacement_lease_event_count' => count( array_filter( Maintenance::$events, static fn( $event ): bool => $event[1] === $replacement ) ) ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
    check072( 'a source rebind after the real HTTP parser refuses persistence and never renews/ends a lease or executes SQL on the replacement site',
        false === ( $result['success'] ?? true ) && $GLOBALS['v098_http_calls'] === 1 && $db->rows === $before
        && is_object( $replacement ) && $replacement->queries === []
        && [] === array_filter( Maintenance::$events, static fn( $event ): bool => $event[1] === $replacement ) );
    // 已經送出去的舊單用資料表存的編號查詢；綠界回的編號要和它逐位元相同，別的編號不收。
    foreach ( [ 'order number' => '20261213001', 'rebuilt S1' => '20261213001S1', 'core YSLG' => 'YSLG0000002A01234567', 'hashed' => 'YS0123456789abcdefS1' ] as $format => $number ) {
        [ $requester ] = setup098(); $GLOBALS['v098_params']['MerchantTradeNo'] = $number;
        $context = [ 'provider' => 'ecpay', 'shipping_method' => 'ys_ec_ecpay_ship_unimart_c2c', 'logistics_subtype' => 'UNIMARTC2C', 'merchant_trade_no' => $number ];
        $result = $requester->query_status( '900000003', $context );
        check072( 'status query recognises an already sent label by its stored number: ' . $format,
            true === ( $result['success'] ?? false ) && $GLOBALS['v098_http_calls'] === 1 && Maintenance::$tokens === [] );
        $GLOBALS['v098_params']['MerchantTradeNo'] = $number . 'X';
        $result = $requester->query_status( '900000003', $context );
        check072( 'status query refuses a signed answer for another number: ' . $format, false === ( $result['success'] ?? true ) );
    }
    // 訂單頁「重新建立物流單」：建單紀錄、記到訂單、放掉上一次都走真的 YS CART 與真的外掛；只有 HTTP 是假的。每一種回覆怎麼處理見 v123。
    $GLOBALS['v098_transients'] = [];
    if ( ! function_exists( '__' ) ) { function __( $text, $domain = '' ) { return $text; } }
    if ( ! function_exists( 'absint' ) ) { function absint( $value ) { return abs( (int) $value ); } }
    if ( ! function_exists( 'wp_timezone' ) ) { function wp_timezone() { return new DateTimeZone( 'Asia/Taipei' ); } }
    if ( ! function_exists( 'wp_get_current_user' ) ) { function wp_get_current_user() { return (object) [ 'ID' => 7, 'user_login' => 'shop-admin' ]; } }
    if ( ! function_exists( 'get_transient' ) ) { function get_transient( $key ) { return $GLOBALS['v098_transients'][ $key ] ?? false; } }
    if ( ! function_exists( 'set_transient' ) ) { function set_transient( $key, $value, $ttl = 0 ) { $GLOBALS['v098_transients'][ $key ] = $value; return true; } }
    if ( ! function_exists( 'delete_transient' ) ) { function delete_transient( $key ) { unset( $GLOBALS['v098_transients'][ $key ] ); return true; } }
    if ( ! class_exists( 'WP_REST_Request' ) ) { class WP_REST_Request { public function __construct( public array $params = [] ) {} public function get_param( $name ) { return $this->params[ $name ] ?? null; } } }
    if ( ! class_exists( 'WP_REST_Response' ) ) { class WP_REST_Response { public function __construct( public $data = null, public int $status = 200 ) {} public function get_data() { return $this->data; } public function get_status() { return $this->status; } } }
    if ( ! class_exists( 'YangSheep\\Ecommerce\\Admin\\YSOrderAdmin' ) ) { class V098OrderAdmin { public static function log_order_event( int $id, string $action, array $data = [] ): void {} } class_alias( 'V098OrderAdmin', 'YangSheep\\Ecommerce\\Admin\\YSOrderAdmin' ); }
    foreach ( [ 'Api/Storefront/YSRouteRegistrar.php', 'Api/Admin/YSAdminResponse.php', 'Api/Admin/YSOrdersAdminController.php' ] as $relative ) { require_once $core . '/src/' . $relative; }
    $press = static function (): ?WP_REST_Response {
        $gate = 'YangSheep\\YSCartEcpay\\Shipping\\Ecpay\\EcpayUnknownShipment'; $request = new WP_REST_Request();
        $request->params = [ 'id' => 42, 'resolution' => 'not_created' ];
        $handler = [ 'callback' => [ new YangSheep\Ecommerce\Api\Admin\YSOrdersAdminController(), 'resolve_shipment_attempt' ] ];
        return class_exists( $gate ) ? $gate::check_before_release( null, $request, '', $handler ) : new WP_REST_Response( [ 'message' => 'GATE_ABSENT' ], 500 );
    };
    $said = static fn( ?WP_REST_Response $response ): string => null === $response ? '' : (string) ( $response->get_data()['message'] ?? '' );
    foreach ( [ '沒有收到結果' => 'indeterminate', '停在已送出' => 'submitted' ] as $name => $state ) {
        [ , $db, $attempt ] = setup098(); $GLOBALS['v098_requests'] = []; $GLOBALS['v098_transients'] = [];
        $GLOBALS['v098_params'] += [ 'TradeDate' => '2026/08/12 09:30:02' ];
        $db->rows['wp_ys_ec_shipping_label_attempts'][0] = array_replace( $db->rows['wp_ys_ec_shipping_label_attempts'][0], [ 'state' => $state, 'created_at' => '2026-08-12 09:30:00', 'updated_at' => '2026-08-12 09:30:00' ] );
        $orders = $db->rows['wp_ys_ec_orders']; $response = $press();
        $labels = $db->rows['wp_ys_ec_shipping_labels']; $saved = $db->rows['wp_ys_ec_shipping_label_attempts'];
        check072( "重新建立物流單（{$name}）、綠界已經建好：停下來，寫出物流編號 -- " . $said( $response ), 409 === $response?->get_status() && str_contains( $said( $response ), '900000003' ) && str_contains( $said( $response ), '已記到訂單' ) );
        check072( "重新建立物流單（{$name}）：先用訂單編號問，再用查到的物流編號問一次", [ [ $attempt->merchant_trade_no, null ], [ null, '900000003' ] ] === array_map( static fn( $body ) => [ $body['MerchantTradeNo'] ?? null, $body['AllPayLogisticsID'] ?? null ], $GLOBALS['v098_requests'] ) );
        check072( "重新建立物流單（{$name}）：訂單有這一張物流單與寄件編號，建單紀錄收成已建立，沒有多一次建單", 1 === count( $labels ) && '900000003' === $labels[0]['provider_trade_no'] && '123456789012' === $labels[0]['cvs_payment_no'] && '1234' === $labels[0]['validation_no'] && 0 === (int) $labels[0]['is_cancelled']
            && 1 === count( $saved ) && 'created' === $saved[0]['state'] && (int) $saved[0]['label_id'] === (int) $labels[0]['id'] && $db->rows['wp_ys_ec_orders'] === $orders && Maintenance::$tokens === [] );
        check072( "重新建立物流單（{$name}）：之後放不掉，不會再建一張", ! Authority::resolve_indeterminate( $attempt->operation_key, 'not_created', 'fixture' ) && 'created' === $db->rows['wp_ys_ec_shipping_label_attempts'][0]['state'] );
    }
    [ , $db, $attempt ] = setup098(); $GLOBALS['v098_body'] = '0|查無此物流訂單';
    $db->rows['wp_ys_ec_shipping_label_attempts'][0] = array_replace( $db->rows['wp_ys_ec_shipping_label_attempts'][0], [ 'created_at' => '2026-08-12 09:30:00', 'updated_at' => '2026-08-12 09:30:00' ] );
    $before = $db->rows; $first = $press(); $untouched = $db->rows === $before; $second = $press();
    check072( '重新建立物流單、綠界沒有給物流單：第一次停下來，寫出綠界回了什麼，資料沒有變 -- ' . $said( $first ), 409 === $first?->get_status() && str_contains( $said( $first ), '綠界回覆「查無此物流訂單」' ) && $untouched );
    check072( '重新建立物流單、綠界沒有給物流單：再按一次交給 YS CART 放掉，真的放得掉', null === $second && Authority::resolve_indeterminate( $attempt->operation_key, 'not_created', 'fixture' ) && 'terminal_failed' === $db->rows['wp_ys_ec_shipping_label_attempts'][0]['state'] && [] === $db->rows['wp_ys_ec_shipping_labels'] );
    unset( $GLOBALS['v098_body'] );
    echo "MODELS existing_finite_Core_storage_order_registry,finite_settings_maintenance_wp_remote_post; native_db=false; supplier_api=false\n";
    echo 'RESULT ' . $pass072 . ' PASS / ' . $fail072 . " FAIL\n";
    exit( $fail072 > 0 || ! empty( $GLOBALS['v30502_harness'] ) ? 2 : 0 );
}
