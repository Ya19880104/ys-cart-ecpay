<?php
/** 離線渲染器：實際外掛控制器／設定／型錄與已釘核心元件；所有資料庫讀取由封閉夾具提供。 */
declare( strict_types = 1 );

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		public static function get_instance(): self { static $instance; return $instance ??= new self(); }
		public function get_setting( string $key, mixed $default = '' ): mixed { return $GLOBALS['a9_settings'][ $key ] ?? $default; }
		/** 核心生命週期搬遷只更新本行程的設定夾具，不寫資料庫。 */
		public function update_setting( string $key, $value ): bool {
			$GLOBALS['a9_settings'][ $key ] = $value;
			return true;
		}
	}
}
namespace YangSheep\Ecommerce\Admin {
	if ( in_array( $argv[1] ?? '', [ 'core2', 'core2-native' ], true ) ) {
		// 核心 2.x 替身刻意不提供 is_rebuilt_request。
		final class YSAdminAssets {}
	} else {
		final class YSAdminAssets {
			public static function is_rebuilt_request(): bool {
				$routes = \apply_filters( 'ys_ec_admin_kh_addon_routes', [] );
				return ( $GLOBALS['a9_core_enabled'] ?? false ) && in_array( (string) ( $_GET['action'] ?? '' ), $routes[ $_GET['page'] ?? '' ] ?? [], true );
			}
		}
	}
	final class YSAdminApp {
		public static function open( string $title, string $path, array $actions = [] ): void { echo '<div id="ysca-admin"><h1>' . \esc_html( $title ) . '</h1>'; }
		public static function close(): void { echo '</div>'; }
	}
}
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$addon_root = $argv[3] ?? dirname( __DIR__, 2 );
	if ( ! is_file( $addon_root . '/src/Admin/EcpaySettings.php' ) ) { throw new \RuntimeException( 'Explicit add-on root is invalid' ); }
	define( 'YS_CART_ECPAY_DIR', rtrim( $addon_root, '/\\' ) . '/' );
	define( 'YS_CART_ECPAY_URL', 'https://fixture.invalid/plugins/ys-cart-ecpay/' );
	define( 'YS_CART_ECPAY_VERSION', '0.5.13' );
	define( 'YS_CART_ECPAY_BASENAME', 'ys-cart-ecpay/ys-cart-ecpay.php' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	set_error_handler( static function ( int $level, string $message, string $file, int $line ): never { throw new \ErrorException( $message, 0, $level, $file, $line ); } );
	function __( string $s, string $domain = '' ): string { return $s; }
	function esc_attr( mixed $s ): string { return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false ); }
	function esc_html( mixed $s ): string { return esc_attr( $s ); }
	function esc_url( string $s, mixed $protocols = null, string $context = '' ): string { return esc_attr( $s ); }
	function esc_html__( string $s, string $domain = '' ): string { return esc_html( $s ); }
	function esc_html_e( string $s, string $domain = '' ): void { echo esc_html( $s ); }
	function esc_attr_e( string $s, string $domain = '' ): void { echo esc_attr( $s ); }
	function sanitize_key( string $s ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $s ) ); }
	function sanitize_html_class( string $s ): string { return (string) preg_replace( '/[^a-zA-Z0-9_-]/', '', $s ); }
	function sanitize_text_field( mixed $s ): string { return strip_tags( (string) $s ); }
	function wp_unslash( mixed $s ): mixed { return is_string( $s ) ? stripslashes( $s ) : $s; }
	function wp_parse_url( string $url, int $part = -1 ): mixed { return parse_url( html_entity_decode( $url ), $part ); }
	function admin_url( string $path = '' ): string { return 'https://fixture.invalid/wp-admin/' . $path; }
	function home_url( string $path = '' ): string { return 'https://fixture.invalid/' . ltrim( $path, '/' ); }
	function site_url( string $path = '' ): string { return home_url( $path ); }
	function rest_url( string $path = '' ): string { return 'https://fixture.invalid/wp-json/' . ltrim( $path, '/' ); }
	function add_query_arg( mixed $key, mixed $value, string $url = '' ): string {
		return $url . '&' . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
	}
	function checked( mixed $a, mixed $b = true ): void { if ( (string) $a === (string) $b ) { echo 'checked="checked"'; } }
	function selected( mixed $a, mixed $b ): void { if ( (string) $a === (string) $b ) { echo 'selected="selected"'; } }
	function disabled( mixed $a, mixed $b = true ): void { if ( (string) $a === (string) $b ) { echo 'disabled="disabled"'; } }
	function wp_json_encode( mixed $s, int $flags = 0 ): string { return (string) json_encode( $s, $flags | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }
	function wp_create_nonce( string $s = '' ): string { return 'fixture-nonce:' . $s; }
	function wp_nonce_field( string $s ): void { echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( $s ) ) . '">'; }
	function get_option( string $key, mixed $default = false ): mixed { return $key === 'ys_cart_ecpay_settings_crashed' ? ( $GLOBALS['a9_crash'] ?? false ) : $default; }
	function current_user_can( string $cap ): bool { return true; }
	function wp_enqueue_script( mixed ...$args ): void { $GLOBALS['a9_enqueues'][] = $args; }
	function add_action( string $name, callable $callback, mixed ...$args ): void { $GLOBALS['a9_actions'][ $name ][] = $callback; }
	function add_filter( string $name, callable $callback, mixed ...$args ): void { $GLOBALS['a9_filters'][ $name ][] = $callback; }
	function apply_filters( string $name, mixed $value, mixed ...$args ): mixed { foreach ( $GLOBALS['a9_filters'][ $name ] ?? [] as $callback ) { $value = $callback( $value, ...$args ); } return $value; }
	function wp_kses_post( string $s ): string { return $s; }
	function wp_kses( string $s, mixed $allowed ): string { return $s; }
	// 實際設定與維護告警 reader 使用此替身；不開資料庫、不提供寫入 API。
	final class A9ReadOnlyWpdb {
		public string $prefix = 'fixture_';
		public string $options = 'fixture_options';
		public string $last_error = '';
		public array $setting_reads = [];
		public bool $payment_list_read_error = false;
		public function prepare( string $sql, string $key ): string {
			if ( ! str_starts_with( $sql, 'SELECT option_value ' ) && ! str_starts_with( $sql, 'SELECT setting_value FROM fixture_ys_ec_settings WHERE setting_key = ' ) && ! str_starts_with( $sql, 'SELECT id, setting_value FROM fixture_ys_ec_settings WHERE setting_key = ' ) ) { throw new \RuntimeException( 'Unexpected query' ); }
			return $key;
		}
		public function get_row( string $key ): ?object {
			$this->setting_reads[] = $key;
			if ( 'gateway_enabled_list' === $key && $this->payment_list_read_error ) {
				$this->last_error = 'fixture payment list read error';
				return null;
			}
			return array_key_exists( $key, $GLOBALS['a9_settings'] ?? [] ) ? (object) [ 'setting_value' => $GLOBALS['a9_settings'][ $key ] ] : null;
		}
		public function get_var( string $key ): ?string { if ( $key !== 'ys_ec_ecpay_maintenance_crashed' ) { throw new \RuntimeException( 'Unexpected option' ); } return ! empty( $GLOBALS['a9_crash'] ) ? 'fixture-crashed' : null; }
	}
	$GLOBALS['wpdb'] = new A9ReadOnlyWpdb();

	$mode = $argv[1] ?? ''; $core = $argv[2] ?? '';
	$notice_fixture = 'payment-list-notice' === ( $argv[4] ?? '' );
	if ( ! in_array( $mode, $notice_fixture ? [ 'core2-native', 'core3' ] : [ 'core2', 'core3' ], true ) || ! is_dir( $core . '/src/Admin/Partials' ) ) { throw new \RuntimeException( 'Explicit mode and core source root required' ); }
	if ( $mode === 'core2' ) { require __DIR__ . '/core_admin_partials_stub.php'; }
	spl_autoload_register( static function ( string $class ) use ( $core, $mode ): void {
		if ( 'core2-native' === $mode && str_starts_with( $class, 'YangSheep\\Ecommerce\\Admin\\Partials\\' ) ) {
			return;
		}
		foreach ( [ 'YangSheep\\YSCartEcpay\\' => YS_CART_ECPAY_DIR . 'src/', 'YangSheep\\Ecommerce\\' => $core . '/src/' ] as $prefix => $root ) {
			if ( str_starts_with( $class, $prefix ) ) { $file = $root . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php'; if ( is_file( $file ) ) { require_once $file; } }
		}
	} );
	use YangSheep\YSCartEcpay\Admin\EcpaySettings;
	use YangSheep\YSCartEcpay\Support\Settings;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentCatalog;
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingCatalog;
	function a9_request(): bool { return method_exists( EcpaySettings::class, 'is_khamba_request' ) && EcpaySettings::is_khamba_request(); }
	EcpaySettings::register();

	if ( $notice_fixture ) {
		$cases = [
			'missing' => [],
			'legacy-empty' => [ 'gateway_enabled_list' => '' ],
			'empty-list' => [ 'gateway_enabled_list' => '[]' ],
			'valid-list' => [ 'gateway_enabled_list' => wp_json_encode( [ EcpayPaymentCatalog::alias_to_id()['credit'], 'external' ] ) ],
			'malformed' => [ 'gateway_enabled_list' => '{"0":"ys_ec_ecpay_credit"}' ],
			'sql-null' => [ 'gateway_enabled_list' => null ],
			'read-error' => [],
		];
		$rows = [];
		foreach ( $cases as $case => $values ) {
			foreach ( [ false, true ] as $enabled ) {
				foreach ( [ 'api', 'payment', 'shipping', 'diagnostics' ] as $tab ) {
					$GLOBALS['a9_core_enabled'] = $mode === 'core3';
					$GLOBALS['a9_settings'] = $values + [ Settings::ENABLED => $enabled ? '1' : '0' ] + array_fill_keys( array_values( Settings::payment_method_keys() ), '1' );
					$GLOBALS['wpdb']->payment_list_read_error = $case === 'read-error';
					$_GET = [ 'page' => 'ys-provider-ecpay', 'tab' => $tab ];
					ob_start();
					EcpaySettings::render_page();
					$page = (string) ob_get_clean();
					$rows[] = [ 'case' => $case, 'tab' => $tab, 'enabled' => $enabled, 'page' => $page ];
				}
			}
		}
		// 整合（27db9384）：存檔回跳改用解析線的 payment_list_malformed／payment_list_read_failed（候選線的
		// payment_switches_not_saved 已移除）。
		$save_outcomes = [];
		$malformed_redirect = [ 'settings_error' => 'payment_list_malformed' ];
		foreach ( [
			'payment-malformed-redirect' => [ 'malformed', 'payment', $malformed_redirect ],
			'payment-read-failed-redirect' => [ 'read-error', 'payment', [ 'settings_error' => 'payment_list_read_failed' ] ],
			'payment-recovered-after-malformed' => [ 'valid-list', 'payment', $malformed_redirect ],
			'malformed-redirect-while-read-error' => [ 'read-error', 'payment', $malformed_redirect ],
			'payment-saved' => [ 'valid-list', 'payment', [ 'updated' => '1' ] ],
			'shipping-saved-list-still-malformed' => [ 'malformed', 'shipping', [ 'updated' => '1' ] ],
		] as $id => [ $case, $tab, $query ] ) {
			$GLOBALS['a9_core_enabled'] = $mode === 'core3';
			$GLOBALS['a9_settings'] = $cases[ $case ] + [ Settings::ENABLED => '1' ] + array_fill_keys( array_values( Settings::payment_method_keys() ), '1' );
			$GLOBALS['wpdb']->payment_list_read_error = $case === 'read-error';
			$_GET = [ 'page' => 'ys-provider-ecpay', 'tab' => $tab ] + $query;
			ob_start();
			EcpaySettings::render_page();
			$save_outcomes[ $id ] = (string) ob_get_clean();
		}
		echo json_encode( [ 'mode' => $mode, 'rows' => $rows, 'payment_aliases' => array_keys( Settings::payment_method_keys() ), 'save_outcomes' => $save_outcomes ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return;
	}

	$rows = [];
	foreach ( [ 'api', 'payment', 'shipping', 'diagnostics' ] as $tab ) {
		foreach ( [ false, true ] as $enabled ) {
			foreach ( [ 'disabled', 'payment', 'separate', 'legacy' ] as $source ) {
				$GLOBALS['a9_core_enabled'] = $mode === 'core3';
				$GLOBALS['a9_settings'] = [ Settings::ENABLED => $enabled ? '1' : '0', Settings::HOME_CREDENTIAL_FAMILY => 'b2c_home' ];
				foreach ( Settings::LOGISTICS_SOURCE_KEYS as $key ) {
					// 舊資料沒有來源列；完整但重複的獨立憑證會保留舊設定，不假造一個有效的 legacy 儲存值。
					if ( $source !== 'legacy' ) { $GLOBALS['a9_settings'][ $key ] = $source; }
				}
				foreach ( [ Settings::PAYMENT_KEYS, Settings::LOGISTICS_B2C_HOME_KEYS, Settings::LOGISTICS_C2C_KEYS ] as $keys ) {
					foreach ( $keys as $name => $key ) { $GLOBALS['a9_settings'][ $key ] = $name === 'test_mode' ? ( $enabled ? '1' : '0' ) : ( $name === 'merchant_id' ? 'fixture-"<&' : 'SAVED-SECRET-NEVER-EMIT' ); }
				}
				foreach ( array_values( Settings::method_keys() ) as $index => $key ) { $GLOBALS['a9_settings'][ $key ] = $index % 2 ? '0' : '1'; }
				$GLOBALS['a9_settings']['shipping_ecpay_post_goods_weight'] = '1.500';
				$_GET = [ 'page' => 'ys-provider-ecpay', 'tab' => $tab ]; $GLOBALS['a9_enqueues'] = [];
				$settings = EcpaySettings::settings_for_render(); $nonce_action = 'ys_cart_ecpay_save_settings';
				ob_start(); EcpaySettings::render_page(); $page = (string) ob_get_clean();
				ob_start(); \YangSheep\Ecommerce\Admin\YSAdminApp::open( '綠界 ECPay 設定', '金物流 / 綠界' ); require YS_CART_ECPAY_DIR . 'templates/admin/ecpay-settings.php'; \YangSheep\Ecommerce\Admin\YSAdminApp::close(); $legacy = (string) ob_get_clean();
				$probes = []; foreach ( Settings::LOGISTICS_SOURCE_KEYS as $family => $key ) { $probes[ $family ] = Settings::db_probe( $key ); }
				$rows[] = [ 'id' => $tab . ':' . (int) $enabled . ':' . $source, 'tab' => $tab, 'enabled' => $enabled, 'source' => $source, 'is_kh' => a9_request(), 'page' => $page, 'legacy' => $legacy, 'enqueues' => $GLOBALS['a9_enqueues'], 'settings' => $settings, 'source_probes' => $probes ];
			}
		}
	}
	$last_settings = $GLOBALS['a9_settings']; $last_get = $_GET;
	$home_rows = [];
	foreach ( [
		'both-disabled' => [ 'disabled', 'disabled', 'b2c_home', true, true ],
		'b2c-only' => [ 'payment', 'disabled', 'b2c_home', false, false ],
		'c2c-only' => [ 'disabled', 'separate', 'c2c', false, false ],
		'conflict-b2c' => [ 'disabled', 'payment', 'b2c_home', true, true ],
		'conflict-c2c' => [ 'separate', 'disabled', 'c2c', true, true ],
		'both-used' => [ 'payment', 'separate', 'c2c', true, false ],
	] as $id => [ $b2c, $c2c, $family, $show, $conflict ] ) {
		$GLOBALS['a9_settings'] = $last_settings;
		$GLOBALS['a9_settings'][ Settings::LOGISTICS_SOURCE_KEYS['b2c_home'] ] = $b2c;
		$GLOBALS['a9_settings'][ Settings::LOGISTICS_SOURCE_KEYS['c2c'] ] = $c2c;
		$GLOBALS['a9_settings'][ Settings::HOME_CREDENTIAL_FAMILY ] = $family;
		$_GET = [ 'page' => 'ys-provider-ecpay', 'tab' => 'api' ];
		$GLOBALS['a9_core_enabled'] = $mode === 'core3';
		$settings = EcpaySettings::settings_for_render(); $nonce_action = 'ys_cart_ecpay_save_settings';
		ob_start(); EcpaySettings::render_page(); $page = (string) ob_get_clean();
		ob_start(); \YangSheep\Ecommerce\Admin\YSAdminApp::open( '綠界 ECPay 設定', '金物流 / 綠界' ); require YS_CART_ECPAY_DIR . 'templates/admin/ecpay-settings.php'; \YangSheep\Ecommerce\Admin\YSAdminApp::close(); $legacy = (string) ob_get_clean();
		$home_rows[] = [ 'id' => $id, 'b2c' => $b2c, 'c2c' => $c2c, 'family' => $family, 'show' => $show, 'conflict' => $conflict, 'page' => $page, 'legacy' => $legacy, 'settings' => $settings ];
	}
	$GLOBALS['a9_settings'] = $last_settings; $_GET = $last_get;
	$GLOBALS['a9_core_enabled'] = false;
	$not_opted_in = a9_request();
	$settings = EcpaySettings::settings_for_render();
	ob_start(); EcpaySettings::render_page(); $fallback = (string) ob_get_clean();
	ob_start(); \YangSheep\Ecommerce\Admin\YSAdminApp::open( '綠界 ECPay 設定', '金物流 / 綠界' ); require YS_CART_ECPAY_DIR . 'templates/admin/ecpay-settings.php'; \YangSheep\Ecommerce\Admin\YSAdminApp::close(); $fallback_legacy = (string) ob_get_clean();
	$_GET['action'] = 'delete'; $GLOBALS['a9_core_enabled'] = true;
	$other_action = a9_request();
	$notifications = [];
	$errors_file = dirname( __DIR__, 2 ) . '/templates/admin/ecpay-settings-errors.php';
	if ( ! is_file( $errors_file ) ) { throw new \RuntimeException( 'Missing error-copy fixture' ); }
	$errors = require $errors_file;
	foreach ( array_merge( array_keys( $errors ), [ 'unknown-error', 'updated', 'crash' ] ) as $code ) {
		$_GET = [ 'page' => 'ys-provider-ecpay', 'tab' => 'api' ];
		if ( $code === 'updated' ) { $_GET['updated'] = '1'; } elseif ( $code !== 'crash' ) { $_GET['settings_error'] = $code; }
		$GLOBALS['a9_crash'] = $code === 'crash'; $GLOBALS['a9_core_enabled'] = $mode === 'core3';
		ob_start(); EcpaySettings::render_page(); $html = (string) ob_get_clean();
		$notifications[] = [ 'code' => $code, 'html' => $html, 'expected' => $errors[ $code ] ?? null ];
	}
	echo json_encode( [ 'mode' => $mode, 'has_method' => method_exists( \YangSheep\Ecommerce\Admin\YSAdminAssets::class, 'is_rebuilt_request' ), 'routes' => apply_filters( 'ys_ec_admin_kh_addon_routes', [ 'ys-provider-sibling' => [ 'edit' ] ] ), 'no_opt_in' => $not_opted_in, 'fallback_bytes_same' => $fallback === $fallback_legacy, 'other_action' => $other_action, 'rows' => $rows, 'home_rows' => $home_rows, 'setting_reads' => $GLOBALS['wpdb']->setting_reads, 'notifications' => $notifications ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
}
