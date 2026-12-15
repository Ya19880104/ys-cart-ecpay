<?php
declare(strict_types=1);

namespace YangSheep\Ecommerce {
    /** Finite read-only settings boundary. No Core UI, capability, route or Partial is replaced. */
    final class YSEcommerce {
        private static ?self $instance = null;
        public static array $settings = [];
        public static function get_instance(): self { return self::$instance ??= new self(); }
        public function get_setting( string $key, mixed $default = '' ): mixed { return self::$settings[ $key ] ?? $default; }
        public function update_setting( string $key, mixed $value ): bool { throw new \RuntimeException( 'HARNESS unexpected UI settings write' ); }
        public function delete_setting( string $key ): bool { throw new \RuntimeException( 'HARNESS unexpected UI settings delete' ); }
    }
}
namespace YangSheep\Ecommerce\Admin {
    /** Outer WP-admin shell only: execute its actual shared Button Partial for submitted page-head actions. */
    final class YSAdminApp {
        public static array $calls = [];
        public static function open( string $title, string $breadcrumb = '', array $actions = [], string $subtitle = '' ): void {
            self::$calls[] = [ $title, $breadcrumb, $actions, $subtitle ];
            echo '<header data-finite-admin-shell="1">';
            foreach ( $actions as $action ) { \YangSheep\Ecommerce\Admin\Partials\YSAdminButtonPartial::render( $action ); }
            echo '</header>';
        }
        public static function close(): void {}
    }
}
namespace {
    $core = getenv( 'YS_CORE_SOURCE_ROOT' ); $addon = dirname( __DIR__, 2 );
    if ( PHP_VERSION_ID < 80500 || PHP_VERSION_ID >= 80600 || ! is_string( $core ) || ! is_file( $core . '/tests/regression/_wp_stubs.php' ) ) {
        fwrite( STDERR, "HARNESS fixed actual Core and PHP8.5 required\n" ); exit( 2 );
    }
    $GLOBALS['ecpay_ui_asset_inputs'] = [];
    foreach ( [ 'assets/js/frontend/ys-ec-money.js', 'assets/css/admin/ysca-kh-theme.css', 'assets/js/admin/ysca-kh-shell.js' ] as $asset ) {
        if ( ! is_file( $core . '/' . $asset ) ) { fwrite( STDERR, "HARNESS actual Core UI assets must accompany its source projection\n" ); exit( 2 ); }
        $GLOBALS['ecpay_ui_asset_inputs'][ $asset ] = hash_file( 'sha256', $core . '/' . $asset );
    }
    defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );
    defined( 'YS_ECOMMERCE_DIR' ) || define( 'YS_ECOMMERCE_DIR', $core . '/' );
    defined( 'YS_ECOMMERCE_URL' ) || define( 'YS_ECOMMERCE_URL', 'https://fixture.invalid/core/' );
    defined( 'YS_ECOMMERCE_VERSION' ) || define( 'YS_ECOMMERCE_VERSION', '3.0.5-ui-fixture' );
    defined( 'YS_CART_ECPAY_DIR' ) || define( 'YS_CART_ECPAY_DIR', $addon . '/' );
    defined( 'YS_CART_ECPAY_URL' ) || define( 'YS_CART_ECPAY_URL', 'https://fixture.invalid/addon/' );
    defined( 'YS_CART_ECPAY_VERSION' ) || define( 'YS_CART_ECPAY_VERSION', '0.5.13-ui-fixture' );
    defined( 'YS_CART_ECPAY_BASENAME' ) || define( 'YS_CART_ECPAY_BASENAME', 'ys-cart-ecpay/ys-cart-ecpay.php' );
    defined( 'YS_CART_ECPAY_REQUIRES_CORE' ) || define( 'YS_CART_ECPAY_REQUIRES_CORE', '3.0.5' );
    defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
    defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
    $GLOBALS['ecpay_ui_hooks'] = []; $GLOBALS['ecpay_ui_assets'] = []; $GLOBALS['ecpay_ui_permission'] = true; $GLOBALS['ecpay_ui_cron_calls'] = []; $GLOBALS['ecpay_ui_harness'] = [];
    $GLOBALS['ys_test_stub_options'] = []; $GLOBALS['ecpay_ui_option_writes'] = [];
    class EcpayUiExit extends \RuntimeException {}
    function ecpay_ui_harness( string $reason ): never { $GLOBALS['ecpay_ui_harness'][] = $reason; fwrite( STDERR, 'HARNESS UI dependency: ' . $reason . "\n" ); throw new \RuntimeException( 'HARNESS UI dependency: ' . $reason ); }
    /** Actual Plugin init registers refund-sync ownership; only that synthetic WP-option bookkeeping is writable. */
    function update_option( $option, $value, $autoload = null ): bool {
        if ( $option !== 'ys_ec_refund_sync_providers' || $value !== [ 'ys_ec_ecpay_credit' => true ] || $autoload !== false ) { ecpay_ui_harness( 'unknown option registration write' ); }
        $options = &$GLOBALS['ys_test_stub_options'];
        if ( array_key_exists( $option, $options ) && $options[ $option ] === $value ) { return false; }
        $options[ $option ] = $value; // The actual shared get_option stub reads this map for the Core readback.
        $GLOBALS['ecpay_ui_option_writes'][] = [ 'key' => $option, 'value' => $value, 'autoload' => $autoload ];
        return true;
    }
    register_shutdown_function( static function (): void {
        echo 'OPTION_REGISTRATION_FACTS ' . json_encode( [ 'writes' => $GLOBALS['ecpay_ui_option_writes'],
            'stored' => $GLOBALS['ys_test_stub_options'], 'scope' => 'finite Plugin-init registration; no UI save or refund executed' ], JSON_THROW_ON_ERROR ) . "\n";
    } );
    function current_user_can( string $cap ): bool { return $cap === 'manage_options' && $GLOBALS['ecpay_ui_permission']; }
    function get_current_user_id(): int { return 7; }
    function is_admin(): bool { return true; }
    function wp_get_current_user(): object { return (object) [ 'ID' => 7, 'user_login' => 'synthetic-admin', 'display_name' => 'Synthetic admin' ]; }
    function get_user_locale( $user = 0 ): string { return 'zh_TW'; }
    function rest_url( $path = '', $scheme = 'rest' ): string { return 'https://fixture.invalid/wp-json/' . ltrim( $path, '/' ); }
    function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
    function wp_die( $message = '', $title = '', $args = [] ): never { throw new EcpayUiExit( (string) $message, is_int( $title ) ? $title : 500 ); }
    function add_filter( $hook, $callback, $priority = 10, $accepted = 1 ): bool { $GLOBALS['ecpay_ui_hooks'][ $hook ][ $priority ][] = [ $callback, $accepted ]; return true; }
    function add_action( $hook, $callback, $priority = 10, $accepted = 1 ): bool { return add_filter( $hook, $callback, $priority, $accepted ); }
    function apply_filters( $hook, $value, ...$args ) {
        $callbacks = $GLOBALS['ecpay_ui_hooks'][ $hook ] ?? []; ksort( $callbacks );
        foreach ( $callbacks as $group ) { foreach ( $group as [ $callback, $count ] ) { $value = $callback( ...array_slice( [ $value, ...$args ], 0, $count ) ); } }
        return $value;
    }
    function do_action( $hook, ...$args ): void {
        $callbacks = $GLOBALS['ecpay_ui_hooks'][ $hook ] ?? []; ksort( $callbacks );
        foreach ( $callbacks as $group ) { foreach ( $group as [ $callback, $count ] ) { $callback( ...array_slice( $args, 0, $count ) ); } }
    }
    function did_action( $hook ): int { return 0; /* Deliberately before admin_init: true Core route cache remains request-evaluable. */ }
    function has_action( $hook, $callback = false ) { return ! empty( $GLOBALS['ecpay_ui_hooks'][ $hook ] ); }
    function has_filter( $hook, $callback = false ) { return has_action( $hook, $callback ); }
    function remove_action( $hook, $callback, $priority = 10 ): bool { return true; }
    function remove_filter( $hook, $callback, $priority = 10 ): bool { return true; }
    function wp_register_script( $handle, $src = '', $deps = [], $version = false, $footer = false ): bool { $GLOBALS['ecpay_ui_assets'][] = [ 'register_script', $handle, $src, $deps ]; return true; }
    function wp_enqueue_script( $handle, $src = '', $deps = [], $version = false, $footer = false ): void { $GLOBALS['ecpay_ui_assets'][] = [ 'script', $handle, $src, $deps ]; }
    function wp_enqueue_style( $handle, $src = '', $deps = [], $version = false, $media = 'all' ): void { $GLOBALS['ecpay_ui_assets'][] = [ 'style', $handle, $src, $deps ]; }
    function wp_dequeue_script( $handle ): void { $GLOBALS['ecpay_ui_assets'][] = [ 'dequeue_script', $handle ]; }
    function wp_deregister_script( $handle ): void { $GLOBALS['ecpay_ui_assets'][] = [ 'deregister_script', $handle ]; }
    function wp_dequeue_style( $handle ): void { $GLOBALS['ecpay_ui_assets'][] = [ 'dequeue_style', $handle ]; }
    function wp_add_inline_script( $handle, $source, $position = 'after' ): bool { $GLOBALS['ecpay_ui_assets'][] = [ 'inline_script', $handle, hash( 'sha256', $source ), $position ]; return true; }
    function wp_localize_script( $handle, $name, $data ): bool { $GLOBALS['ecpay_ui_assets'][] = [ 'localize', $handle, $name ]; return true; }
    function wp_next_scheduled( $hook, $args = [] ): bool { return false; }
    function wp_schedule_event( $time, $recurrence, $hook, $args = [], $error = false ): bool { $GLOBALS['ecpay_ui_cron_calls'][] = [ 'schedule', $hook ]; return true; }
    function wp_clear_scheduled_hook( $hook, $args = [], $error = false ): int { $GLOBALS['ecpay_ui_cron_calls'][] = [ 'clear', $hook ]; return 0; }
    function wp_remote_post( $url, $args = [] ): never { ecpay_ui_harness( 'UI must not call a provider' ); }
    require_once $core . '/tests/regression/_wp_stubs.php';
    /** Verify only the named form action using the actual shared stub's deterministic token; no native nonce cryptography claim. */
    function wp_verify_nonce( $nonce, $action = -1 ): int|false {
        if ( ! is_string( $nonce ) || $action !== 'ys_cart_ecpay_save_settings' ) { return false; }
        return hash_equals( wp_create_nonce( $action ), $nonce ) ? 1 : false;
    }
    if ( ! function_exists( 'esc_url_raw' ) ) { function esc_url_raw( $url ): string { return html_entity_decode( esc_url( $url ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ); } }
    if ( ! function_exists( 'wp_unslash' ) ) { function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; } }
    if ( ! function_exists( 'sanitize_key' ) ) { function sanitize_key( $key ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); } }
    /** Only the actual maintenance crash-flag read is admitted; absent is a valid clean synthetic option state. */
    $GLOBALS['wpdb'] = new class {
        public string $options = 'wp_options';
        public string $last_error = '';
        private array $prepared = [];
        public function prepare( string $sql, ...$args ): string { $key = $sql . '|' . json_encode( $args, JSON_THROW_ON_ERROR ); $this->prepared[ $key ] = [ $sql, $args ]; return $key; }
        public function get_var( string $sql ): ?string {
            [ $template, $args ] = $this->prepared[ $sql ] ?? [ $sql, [] ];
            if ( $template !== 'SELECT option_value FROM wp_options WHERE option_name = %s' || $args !== [ 'ys_ec_ecpay_maintenance_crashed' ] ) { ecpay_ui_harness( 'unknown maintenance option read' ); }
            $this->last_error = ''; return null;
        }
    };
    spl_autoload_register( static function ( string $class ) use ( $core, $addon ): void {
        foreach ( [ 'YangSheep' . chr( 92 ) . 'Ecommerce' . chr( 92 ) => $core, 'YangSheep' . chr( 92 ) . 'YSCartEcpay' . chr( 92 ) => $addon ] as $prefix => $root ) {
            if ( str_starts_with( $class, $prefix ) ) { $path = $root . '/src/' . str_replace( chr( 92 ), '/', substr( $class, strlen( $prefix ) ) ) . '.php'; if ( is_file( $path ) ) { require_once $path; } }
        }
    } );
    set_error_handler( static function ( int $level, string $message, string $file, int $line ): never { throw new \ErrorException( $message, 0, $level, $file, $line ); } );
    foreach ( [ 'Admin/YSAdminAssets.php', 'Admin/Ui/YSAdminUi.php' ] as $file ) { require_once $core . '/src/' . $file; }
    function ecpay_ui_capture( string $tab = 'api', string $action = '' ): array {
        $_GET = [ 'page' => 'ys-provider-ecpay', 'tab' => $tab ]; if ( $action !== '' ) { $_GET['action'] = $action; }
        $_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?' . http_build_query( $_GET );
        $GLOBALS['ecpay_ui_assets'] = []; \YangSheep\Ecommerce\Admin\YSAdminApp::$calls = [];
        ob_start(); $status = 200;
        try { \YangSheep\YSCartEcpay\Admin\EcpaySettings::render_page(); }
        catch ( EcpayUiExit $error ) { $status = $error->getCode(); }
        $html = (string) ob_get_clean();
        return [ 'html' => $html, 'status' => $status, 'assets' => $GLOBALS['ecpay_ui_assets'], 'shell' => \YangSheep\Ecommerce\Admin\YSAdminApp::$calls ];
    }
}
