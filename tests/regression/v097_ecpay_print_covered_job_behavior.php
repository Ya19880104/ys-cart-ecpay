<?php
declare(strict_types=1);

/** Synthetic actual pair. One PHP8.5 process, no child, provider HTTP, WordPress server or native DB. */
namespace YangSheep\YSCartEcpay\Support {
    final class Settings {
        public static string $merchant = 'UNITPRINT';
        public static function logistics_credentials_for_method( string $method ): array { return [ 'merchant_id' => self::$merchant, 'hash_key' => 'unit-print-key', 'hash_iv' => 'unit-print-iv' ]; }
        public static function logistics_endpoint( string $path, string $method ): string { return 'https://logistics-stage.ecpay.com.tw' . $path; }
    }
    final class ShippingMethodOperability { public static function is_operable( string $method ): bool { return null !== \YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingCatalog::get( $method ); } }
    final class ProviderMaintenanceLock {
        public static array $events = [];
        public static ?\Closure $on_end = null;
        public static function reader_lease(): object {
            self::$events[] = [ 'begin', $GLOBALS['wpdb']->transaction, [] !== $GLOBALS['wpdb']->markers ];
            return new class {
                public string $token = 'finite-print-reader';
                public function __destruct() { if ( '' !== $this->token ) { ProviderMaintenanceLock::reader_end( $this->token ); } }
            };
        }
        public static function reader_fence( string $token ): bool { self::$events[] = [ 'renew', $GLOBALS['wpdb']->transaction, [] !== $GLOBALS['wpdb']->markers ]; return '' !== $token; }
        public static function reader_end( string $token ): void { self::$events[] = [ 'end', $GLOBALS['wpdb']->transaction, [] !== $GLOBALS['wpdb']->markers ]; if ( null !== self::$on_end ) { ( self::$on_end )(); } }
    }
}
namespace {
    $addon_root = dirname( __DIR__, 2 ); $core_root = getenv( 'YS_CORE_SOURCE_ROOT' );
    if ( PHP_VERSION_ID < 80500 || PHP_VERSION_ID >= 80600 || ! is_string( $core_root ) || ! is_file( $core_root . '/tests/regression/fixtures/payuni-print-runtime.php' ) ) { fwrite( STDERR, "HARNESS fixed final Core companion and PHP8.5 required\n" ); exit( 2 ); }
    defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ );
    define( 'F351_CORE', $core_root ); define( 'F351_ENTRY', 'fixture' ); define( 'F351_CASE', 'form' );
    // Entry-scoped accumulator is initialized once, never cleared by a later scenario reset.
    $GLOBALS['v097_harness_errors'] = [];
    require $core_root . '/tests/regression/fixtures/payuni-print-runtime.php';
    function wp_remote_post( ...$args ): never { throw new \LogicException( 'HARNESS provider HTTP forbidden' ); }
    // 核心列印頁用 WordPress 內建函式輸出自動送出的 script；核心的共用夾具沒有這支，在這裡補同樣的輸出。
    if ( ! function_exists( 'wp_print_inline_script_tag' ) ) {
        function wp_print_inline_script_tag( string $data, array $attributes = [] ): void { echo '<script>' . $data . "</script>\n"; }
    }
    spl_autoload_register( static function ( string $class ) use ( $addon_root ): void {
        $prefix = 'YangSheep\\YSCartEcpay\\';
        if ( str_starts_with( $class, $prefix ) ) { $file = $addon_root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php'; if ( is_file( $file ) ) { require_once $file; } }
    } );
    register_shutdown_function( static function (): void {
        $inputs = []; foreach ( get_included_files() as $file ) { $inputs[] = [ 'path' => $file, 'sha256' => hash_file( 'sha256', $file ) ]; }
        echo 'INPUTS:' . json_encode( $inputs ) . "\n";
        if ( [] !== ( $GLOBALS['v097_harness_errors'] ?? [] ) ) { fwrite( STDERR, 'HARNESS finite dependency unavailable: ' . json_encode( $GLOBALS['v097_harness_errors'] ) . "\n" ); exit( 2 ); }
    } );
    use YangSheep\Ecommerce\Handlers\YSShippingHandler as Handler;
    use YangSheep\Ecommerce\Admin\YSShippingPrint as PrintPage;
    use YangSheep\Ecommerce\Services\Shipping\YSShippingPrintCoverage as Coverage;
    use YangSheep\Ecommerce\Services\Shipping\YSShippingAbandonment as Local;
    use YangSheep\Ecommerce\Services\Shipping\YSEcpayPrintAdapter as Adapter;
    use YangSheep\Ecommerce\Shipping\YSShippingRegistry as Registry;
    use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingCatalog as Catalog;
    use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingRequester as Requester;
    use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock as Maintenance;
    use YangSheep\YSCartEcpay\Support\Settings;
    if ( ! method_exists( Requester::class, 'print_coverage_contract' ) ) { echo "FEATURE_ABSENT old add-on has no ECPay covered-print capability; not a functional red\n"; exit( 2 ); }
    if ( ! method_exists( \YangSheep\Ecommerce\Services\Checkout\YSCheckoutTransactionFence::class, 'mysql8_idle_transaction_probe' ) ) { fwrite( STDERR, "HARNESS final companion print seam missing\n" ); exit( 2 ); }

    final class V097Db extends YS_Test_Shipping_Store_Wpdb {
        private array $v097_prepared = [];
        public array $attempts = [];
        public ?\Closure $on_commit = null;
        private function unavailable( string $where, \Throwable $error ): never {
            $GLOBALS['v097_harness_errors'][] = [ 'where' => $where, 'class' => $error::class, 'message' => $error->getMessage() ];
            fwrite( STDERR, 'HARNESS ' . $where . ': ' . $error->getMessage() . "\n" );
            throw $error;
        }
        public function prepare( string $sql, ...$args ): string {
            try { $result = parent::prepare( $sql, ...$args ); $this->v097_prepared[ $result ] = [ $sql, $args ]; return $result; }
            catch ( \Throwable $error ) { $this->unavailable( __FUNCTION__, $error ); }
        }
        public function finite_rows( string $table ): array {
            try { return str_ends_with( $table, 'shipping_label_attempts' ) ? array_map( static fn( $row ) => (array) $row, $this->attempts ) : parent::finite_rows( $table ); }
            catch ( \Throwable $error ) { $this->unavailable( __FUNCTION__, $error ); }
        }
        public function get_var( $sql, $x = 0, $y = 0 ) { try { return parent::get_var( $sql, $x, $y ); } catch ( \Throwable $error ) { $this->unavailable( __FUNCTION__, $error ); } }
        public function get_col( $sql, $x = 0 ) { try { return parent::get_col( $sql, $x ); } catch ( \Throwable $error ) { $this->unavailable( __FUNCTION__, $error ); } }
        public function get_results( $sql, $output = null ) {
            [ $template, $args ] = $this->v097_prepared[ $sql ] ?? [ $sql, [] ];
            if ( preg_match( '/^SELECT \* FROM wp_ys_ec_(shipping_label_attempts|shipping_labels) WHERE order_id = %d.* ORDER BY (?:id|attempt DESC)/', $template, $m ) ) {
                $rows = 'shipping_labels' === $m[1] ? $this->labels : $this->attempts;
                return array_values( array_filter( $rows, static fn( $row ): bool => (int) $row->order_id === (int) $args[0] ) );
            }
            if ( str_starts_with( $template, 'SELECT * FROM wp_ys_ec_shipping_labels WHERE BINARY provider' ) ) {
                return array_values( array_filter( $this->labels, static fn( $row ): bool => $row->provider === $args[0] && $row->shipping_method === $args[1] && $row->provider_trade_no === $args[2] ) );
            }
            try { return parent::get_results( $sql, $output ); } catch ( \Throwable $error ) { $this->unavailable( __FUNCTION__, $error ); }
        }
        public function get_row( $sql, $output = null, $y = 0 ) {
            [ $template, $args ] = $this->v097_prepared[ $sql ] ?? [ $sql, [] ];
            if ( str_starts_with( $template, 'SELECT l.* FROM wp_ys_ec_shipping_labels l WHERE' ) ) {
                $rows = array_filter( $this->labels, function ( $row ) use ( $args ): bool {
                    if ( (int) $row->order_id !== (int) $args[0] || (int) $row->id <= (int) $args[1] || $row->is_cancelled || 'cancelled' === $row->status ) { return false; }
                    foreach ( $this->attempts as $attempt ) { if ( $attempt->label_id === $row->id && ( $attempt->id <= $args[2] || 'abandoned' === $attempt->state ) ) { return false; } }
                    return true;
                } );
                usort( $rows, static fn( $a, $b ): int => strcmp( $b->created_at, $a->created_at ) ?: $b->id <=> $a->id );
                return [] === $rows ? null : clone $rows[0];
            }
            try { return parent::get_row( $sql, $output, $y ); } catch ( \Throwable $error ) { $this->unavailable( __FUNCTION__, $error ); }
        }
        public function query( $sql ) {
            try { $result = parent::query( $sql ); } catch ( \Throwable $error ) { $this->unavailable( __FUNCTION__, $error ); }
            if ( 'COMMIT' === $sql && null !== $this->on_commit ) { ( $this->on_commit )( $this ); } return $result;
        }
        public function insert( $table, $data, $format = null ) { try { return parent::insert( $table, $data, $format ); } catch ( \Throwable $error ) { $this->unavailable( __FUNCTION__, $error ); } }
        public function delete( ...$args ) { try { return parent::delete( ...$args ); } catch ( \Throwable $error ) { $this->unavailable( __FUNCTION__, $error ); } }
    }

    $pass = 0; $fail = 0;
    function p71( bool $ok, string $name ): void { global $pass, $fail; $ok ? ++$pass : ++$fail; echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n"; }
    function reset97( string $method = 'ys_ec_ecpay_ship_unimart_c2c' ): object {
        $GLOBALS['wpdb'] = new V097Db(); $db = $GLOBALS['wpdb'];
        $class = Catalog::get( $method )['class']; $shipping = new $class(); Registry::register( $shipping );
        $subtype = $shipping->get_logistics_subtype();
        foreach ( [ 7 => 101, 8 => 102 ] as $id => $order ) {
            $db->labels[] = (object) [ 'id' => $id, 'order_id' => $order, 'provider' => 'ecpay', 'shipping_method' => $method,
                'provider_trade_no' => (string) ( 9000 + $id ), 'merchant_trade_no' => 'YSLOCAL' . $order . 'S1', 'status' => 'created', 'is_cancelled' => 0,
                'logistics_subtype' => $subtype, 'created_at' => '2026-12-12 00:00:00', 'cvs_payment_no' => 'PAY' . $id, 'validation_no' => 'VAL' . $id,
                'raw_response' => json_encode( [ 'MerchantID' => 'UNITPRINT', 'MerchantTradeNo' => 'YSLOCAL' . $order . 'S1', 'AllPayLogisticsID' => (string) ( 9000 + $id ) ] ), 'label_printed' => 0, 'label_printed_at' => null ];
            $db->orders[ $order ] = [ 'id' => $order, 'order_number' => 'UNIT-' . $order, 'status' => 'processing', 'paid_at' => null, 'total' => '360.00', 'payment_detail' => '{}',
                'shipping_method_id' => $method, 'shipping_provider' => 'ecpay', 'shipping_status' => '', 'shipping_status_detail' => '{}', 'label_printed' => 0 ];
        }
        $GLOBALS['ys_kh_transients'] = []; $GLOBALS['ys_kh_writes'] = []; $GLOBALS['f351_events'] = []; $GLOBALS['p24_transient_hook'] = null; $GLOBALS['p24_escape_hook'] = null;
        Settings::$merchant = 'UNITPRINT'; Maintenance::$events = []; Maintenance::$on_end = null;
        $GLOBALS['p24_filter'] = static function ( $hook, $value, ...$args ) {
            if ( 'ys_ec_shipping_requester' === $hook && $args[0] instanceof \YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShipping ) { return new Requester( $args[0] ); }
            if ( is_callable( $GLOBALS['v097_filter'] ?? null ) ) { return ( $GLOBALS['v097_filter'] )( $hook, $value, ...$args ); }
            return $value;
        };
        $GLOBALS['v097_filter'] = null;
        return $shipping;
    }
    function print71( bool $arrange = false, array $ids = [ 7, 8 ] ): array {
        return Handler::with_print_job( $ids, static function ( $job, $resolve, $mark, $key ) use ( $arrange ): array {
            $resolved = $resolve();
            if ( empty( $resolved['success'] ) ) { return [ 'resolved' => $resolved, 'facts' => $job->facts() ]; }
            $key_value = $key(); $marked = $mark( $arrange );
            return [ 'print_key' => ! empty( $marked['success'] ) ? $key_value : '', 'resolved' => $resolved, 'facts' => $marked ];
        } );
    }
    foreach ( Coverage::ECPAY_METHODS as $method ) {
        reset97( $method ); $result = print71(); $payload = $result['resolved']['payload'] ?? [];
        p71( ! empty( $result['facts']['success'] ) && ( $result['facts']['printed_label_ids'] ?? [] ) === [ 7, 8 ] && PrintPage::print_payload_is_renderable( $payload ), $method . ' real signed form and common marker succeed' );
        p71( array_column( $GLOBALS['wpdb']->orders, 'status' ) === [ 'processing', 'processing' ] && array_column( $GLOBALS['wpdb']->orders, 'shipping_status' ) === [ '', '' ], $method . ' unchecked does not arrange or invent carrier shipping' );
    }
    // 已經送出去的舊單存的是當時送出的編號：訂單編號、重建的 S1、核心舊格式、外掛舊候選的雜湊格式都要能列印。
    foreach ( [ 'order number' => [ '20261213001', '20261213002' ], 'rebuilt S1' => [ '20261213001S1', '20261213002S1' ],
        'core YSLG' => [ 'YSLG0000006501234567', 'YSLG0000006689ABCDEF' ],
        'hashed' => [ 'YS0123456789abcdefS1', 'YSfedcba9876543210S1' ] ] as $format => $numbers ) {
        reset97();
        foreach ( $GLOBALS['wpdb']->labels as $i => $label ) {
            $label->merchant_trade_no = $numbers[ $i ];
            $label->raw_response = json_encode( [ 'MerchantID' => 'UNITPRINT', 'MerchantTradeNo' => $numbers[ $i ], 'AllPayLogisticsID' => $label->provider_trade_no ] );
        }
        $result = print71();
        p71( ! empty( $result['facts']['success'] ) && ( $result['facts']['printed_label_ids'] ?? [] ) === [ 7, 8 ]
            && PrintPage::print_payload_is_renderable( $result['resolved']['payload'] ?? [] ), 'already sent labels keep printing with their stored number: ' . $format );
    }
    reset97(); $before = serialize( [ $GLOBALS['wpdb']->labels, $GLOBALS['wpdb']->orders ] ); $prepared = Handler::prepare_print_labels( [ 7 ] );
    p71( ( $prepared['code'] ?? null ) === 'coverage_context_required' && $before === serialize( [ $GLOBALS['wpdb']->labels, $GLOBALS['wpdb']->orders ] ), 'public prepare stays read-only and directs opted ECPay to the common job' );
    reset97(); $r = print71( true );
    p71( ( $r['facts']['arranged_order_ids'] ?? [] ) === [ 101, 102 ] && array_column( $GLOBALS['wpdb']->orders, 'status' ) === [ 'awaiting_ship', 'awaiting_ship' ]
        && array_column( $GLOBALS['wpdb']->orders, 'shipping_status' ) === [ 'preparing', 'preparing' ], 'checked uses actual ECPay provider and awaiting_ship/preparing only' );
    p71( [] !== array_filter( Maintenance::$events, static fn( $event ): bool => 'renew' === $event[0] && $event[1] && $event[2] ), 'lease renewal inside the marker uses its actual own-TX proof' );
    reset97(); $GLOBALS['wpdb']->orders[101]['shipping_status'] = 'in_transit'; $r = print71( true );
    p71( in_array( 101, $r['facts']['skipped_arrange_order_ids'] ?? [], true ) && 'in_transit' === $GLOBALS['wpdb']->orders[101]['shipping_status'], 'advanced carrier state is not overwritten by print checkbox' );
    reset97( 'ys_ec_ecpay_ship_tcat' ); foreach ( $GLOBALS['wpdb']->labels as $label ) { $label->cvs_payment_no = null; $label->validation_no = null; } $r = print71();
    p71( ! empty( $r['facts']['success'] ), 'generic historical nullable unused C2C columns remain printable' );
    foreach ( [ 'missing-code', 'missing-validation', 'account', 'historical-mid', 'borrowed-mid', 'subtype', 'duplicate-id' ] as $case ) {
        reset97(); $db = $GLOBALS['wpdb'];
        if ( 'missing-code' === $case ) { $db->labels[1]->cvs_payment_no = null; }
        if ( 'missing-validation' === $case ) { $db->labels[1]->validation_no = ''; }
        if ( 'account' === $case ) { Settings::$merchant = 'ANOTHER'; }
        if ( 'historical-mid' === $case ) { foreach ( $db->labels as $label ) { $label->raw_response = '{}'; } }
        if ( 'borrowed-mid' === $case ) { foreach ( $db->labels as $label ) { $label->raw_response = json_encode( [ 'MerchantID' => 'UNITPRINT', 'MerchantTradeNo' => 'FOREIGN', 'AllPayLogisticsID' => $label->provider_trade_no ] ); } }
        if ( 'subtype' === $case ) { $db->labels[1]->logistics_subtype = 'FAMIC2C'; }
        if ( 'duplicate-id' === $case ) { $db->labels[1]->provider_trade_no = $db->labels[0]->provider_trade_no; }
        $r = print71();
        p71( empty( $r['facts']['success'] ) && 0 === array_sum( array_map( static fn( $label ): int => $label->label_printed, $db->labels ) ), $case . ' refuses before any durable print marker' );
    }
    reset97(); $r = print71(); $payload = $r['resolved']['payload'];
    $wrong_context = $payload; $wrong_context['ecpay_context']['provider_facts'][0]['validation_no'] = 'OTHER';
    p71( ! Adapter::context_matches( $wrong_context, $payload['ecpay_context'] ), 'same common tuples cannot substitute different print-only captured facts' );
    foreach ( [ 'vector', 'endpoint', 'mid', 'signature', 'site' ] as $case ) {
        $bad = $payload;
        if ( 'vector' === $case ) { $bad['print_form']['fields']['CVSPaymentNo'] = 'PAY8,PAY7'; }
        if ( 'endpoint' === $case ) { $bad['print_form']['api_url'] = 'https://logistics-stage.ecpay.com.tw/helper/printTradeDocument'; }
        if ( 'mid' === $case ) { $bad['print_form']['fields']['MerchantID'] = 'OTHER'; }
        if ( 'signature' === $case ) { $bad['print_form']['fields']['CheckMacValue'] = str_repeat( '0', 32 ); }
        if ( 'site' === $case ) { $bad['ecpay_context']['site'] = 'foreign'; }
        p71( ! PrintPage::print_payload_is_renderable( $bad ), $case . ' modified final form fails actual renderer admission' );
    }
    reset97(); $changed = false;
    $r = Handler::with_print_job( [ 7 ], static function ( $job, $resolve, $mark, $key ) use ( &$changed ): array {
        $resolve(); $GLOBALS['wpdb']->labels[0]->validation_no = 'REPLACED'; $marked = $mark( false ); $changed = empty( $marked['success'] ); return $marked;
    } );
    p71( $changed && 0 === $GLOBALS['wpdb']->labels[0]->label_printed && 0 === $GLOBALS['wpdb']->orders[101]['label_printed'], 'print-only DB fact changed after resolve is refused in common marker transaction' );
    reset97(); $label = $GLOBALS['wpdb']->labels[0];
    $attempt = (object) [ 'id' => 20, 'order_id' => 101, 'attempt' => 1, 'label_id' => 7, 'provider' => 'ecpay', 'shipping_method' => $label->shipping_method,
        'merchant_trade_no' => $label->merchant_trade_no, 'provider_trade_no' => $label->provider_trade_no, 'operation_key' => str_repeat( 'a', 64 ),
        'owner' => 'fixture-retired-owner', 'state' => 'abandoned', 'active_order_key' => null ];
    $tuple = Local::tuple( $attempt, $label );
    $attempt->note = json_encode( [ 'schema_version' => 1, 'action' => 'local_abandon', 'intent_key' => Local::intent( 101, $tuple ), 'order_id' => 101,
        'attempt_row_id' => 20, 'owner' => $attempt->owner, 'retired_tuple' => $tuple, 'attempt_id_through' => 20, 'label_id_through' => 7, 'prior_note' => '' ] );
    $GLOBALS['wpdb']->attempts = [ $attempt ]; $r = print71( false, [ 7 ] );
    p71( empty( $r['facts']['success'] ) && 0 === $label->label_printed && 'created' === $label->status && 0 === $label->is_cancelled, 'locally abandoned label is not printable although provider flags retain their original facts' );
    reset97(); $r = Handler::with_print_job( [ 7 ], static function ( $job, $resolve, $mark, $key ): array {
        $resolve(); $new = clone $GLOBALS['wpdb']->labels[0]; $new->id = 9; $new->created_at = '2026-12-12 00:01:00'; $GLOBALS['wpdb']->labels[] = $new; return $mark( false );
    } );
    p71( empty( $r['success'] ) && 0 === $GLOBALS['wpdb']->labels[0]->label_printed, 'replacement label after resolve prevents old-label print marking' );
    reset97(); $r = print71(); $key = $r['print_key']; $before = serialize( [ $GLOBALS['wpdb']->labels, $GLOBALS['wpdb']->orders, $GLOBALS['wpdb']->fenced_updates ] );
    ob_start(); $rendered = PrintPage::render_verified_ecpay_handoff( $key ); $html = ob_get_clean();
    p71( $rendered && str_contains( $html, '<form method="post"' ) && str_contains( $html, 'id="pf"' ) && str_contains( $html, 'form="pf"' ) && str_contains( $html, 'document.getElementById("pf").submit()' ), 'compat admin-post emits actual Core form plus working automatic and manual launch' );
    p71( $before === serialize( [ $GLOBALS['wpdb']->labels, $GLOBALS['wpdb']->orders, $GLOBALS['wpdb']->fenced_updates ] ) && [] === Handler::resolve_print_payload( $key ), 'second request consumes once and never marks or arranges again' );
    reset97(); $r = print71(); $key = $r['print_key'];
    Maintenance::$on_end = static function (): void { Maintenance::$on_end = null; $GLOBALS['wpdb']->dbh = new stdClass(); };
    ob_start(); $rendered = PrintPage::render_verified_ecpay_handoff( $key ); $html = ob_get_clean();
    p71( ! $rendered && '' === $html, 'source drift during provider lease cleanup cannot publish buffered verified form' );
    $shipping = reset97(); $url = ( new Requester( $shipping ) )->get_print_url( [ '9007' ] ); $query = parse_url( $url, PHP_URL_QUERY ); parse_str( is_string( $query ) ? $query : '', $args );
    p71( is_string( $args['key'] ?? null ) && Adapter::is_key( $args['key'] ) && 1 === $GLOBALS['wpdb']->labels[0]->label_printed, 'public string URL ABI uses common successful marker and a verified handoff key' );
    reset97(); $r = print71(); $key = $r['print_key']; $GLOBALS['wpdb']->labels[0]->cvs_payment_no = 'CHANGED';
    p71( [] === Handler::resolve_print_payload( $key ), 'verified transport refuses changed persisted C2C codes' );
    reset97(); $r = print71(); $key = $r['print_key']; unset( $GLOBALS['ys_kh_transients'][ $key ] );
    p71( [] === Handler::resolve_print_payload( $key ), 'expired verified transport is refused' );
    reset97(); $GLOBALS['wpdb']->fail_orders = [ 101 ]; $r = print71();
    p71( empty( $r['facts']['success'] ) && ( $r['facts']['printed_label_ids'] ?? [] ) === [ 8 ] && 0 === $GLOBALS['wpdb']->orders[101]['label_printed']
        && 1 === $GLOBALS['wpdb']->orders[102]['label_printed'], 'one marker rollback preserves truthful durable facts for the other order' );
    reset97(); $scope = Local::capture_scope( $GLOBALS['wpdb'] ); $lease = Adapter::acquire_lease( $GLOBALS['wpdb'], $scope ); $before = count( Maintenance::$events ); $GLOBALS['wpdb']->transaction = true;
    p71( ! Adapter::lease_matches( $lease, $GLOBALS['wpdb'], $scope ) && count( Maintenance::$events ) === $before, 'outside lease cannot renew inside a listener transaction' );
    Adapter::close_lease( $lease, $GLOBALS['wpdb'], $scope ); unset( $lease );
    p71( count( Maintenance::$events ) === $before, 'listener transaction cleanup neutralizes RAII without options DELETE' );
    reset97(); $db = $GLOBALS['wpdb']; $scope = Local::capture_scope( $db ); $lease = Adapter::acquire_lease( $db, $scope ); $before = count( Maintenance::$events ); $GLOBALS['wpdb'] = new V097Db();
    p71( ! Adapter::lease_matches( $lease, $db, $scope ), 'rebound DB cannot renew the captured provider lease' );
    Adapter::close_lease( $lease, $db, $scope ); unset( $lease ); p71( $before === count( Maintenance::$events ), 'rebound cleanup performs no replacement options DML' );
    reset97(); $caught = false; $GLOBALS['v097_filter'] = static function ( $hook, $value ) { if ( 'ys_ec_shipping_print_url' === $hook ) { $GLOBALS['wpdb']->transaction = true; return (object) []; } return $value; };
    try { print71(); } catch ( LogicException $error ) { $caught = true; }
    p71( $caught && [] === array_filter( Maintenance::$events, static fn( $event ): bool => 'end' === $event[0] && $event[1] ), 'constructor failure also cannot end a lease inside listener TX' );
    reset97(); $caught = false;
    Maintenance::$on_end = static function (): void { if ( 1 === $GLOBALS['wpdb']->labels[0]->label_printed ) { Maintenance::$on_end = null; $GLOBALS['wpdb']->dbh = new stdClass(); } };
    try { print71(); } catch ( LogicException $error ) { $caught = true; }
    p71( $caught, 'successful common print does not publish after final lease cleanup source drift' );
    reset97(); $caught = false; $end_index = null;
    Maintenance::$on_end = static function () use ( &$end_index ): void {
        if ( 1 === $GLOBALS['wpdb']->labels[0]->label_printed ) { Maintenance::$on_end = null; $end_index = count( Maintenance::$events ); $GLOBALS['wpdb']->transaction = true; $GLOBALS['wpdb']->markers = []; }
    };
    try { print71(); } catch ( LogicException $error ) { $caught = true; }
    p71( $caught && is_int( $end_index ) && [] === array_slice( Maintenance::$events, $end_index ), 'reader_end listener TX refuses successful publication with zero later ambient lease DML' );
    reset97(); $GLOBALS['wpdb']->on_commit = static function ( $db ): void { $db->transaction = true; $db->on_commit = null; }; $r = print71();
    p71( empty( $r['facts']['success'] ) && [] === array_filter( Maintenance::$events, static fn( $event ): bool => in_array( $event[0], [ 'renew', 'end' ], true ) && $event[1] && ! $event[2] ), 'new TX after COMMIT keeps partial facts and performs no lease renewal or cleanup DML there' );
    echo "RESULT {$pass} PASS / {$fail} FAIL\n"; exit( $fail ? 1 : 0 );
}
