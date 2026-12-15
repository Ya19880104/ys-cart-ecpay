<?php
/**
 * Run with a local Core source tree argument. No WordPress boot or database connection.
 * 整合時由 v069 改號為 v091（與候選的 v069_shipping_exact_effect_contract 撞號）。
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce {

final class YSEcommerce {
	public static function get_instance(): self { return new self(); }
	public function get_setting( string $key, mixed $fallback = '' ): mixed {
		return $GLOBALS['wpdb']->rows[ $key ] ?? $fallback;
	}
	public function update_setting( string $key, mixed $value ): bool {
		$GLOBALS['wpdb']->writes[]    = $key;
		$GLOBALS['wpdb']->rows[ $key ] = $value;
		return true;
	}
	public function read_setting_for_update( string $key ): array {
		$rows = $GLOBALS['wpdb']->rows;
		if ( ! array_key_exists( $key, $rows ) ) {
			return [ 'status' => 'missing', 'value' => null ];
		}
		return null === $rows[ $key ] ? [ 'status' => 'sql_null', 'value' => null ] : [ 'status' => 'value', 'value' => $rows[ $key ] ];
	}
	public function insert_setting_if_absent( string $key, string $value ): string {
		if ( array_key_exists( $key, $GLOBALS['wpdb']->rows ) ) {
			return 'lost';
		}
		$this->update_setting( $key, $value );
		return 'written';
	}
	public function compare_and_set_setting( string $key, ?string $expected, string $value ): string {
		if ( ! array_key_exists( $key, $GLOBALS['wpdb']->rows ) || $expected !== $GLOBALS['wpdb']->rows[ $key ] || $expected === $value ) {
			return 'lost';
		}
		$this->update_setting( $key, $value );
		return 'written';
	}
}
}

namespace YangSheep\Ecommerce\Admin\Partials {

final class YSAdminSectionPartial {
	public static function open( array $args ): void {}
	public static function close(): void {}
}
final class YSAdminFieldPartial {
	public static function open( array $args ): void {}
	public static function close(): void {}
}
final class YSAdminButtonPartial {
	public static function render( array $args ): void {}
}
final class YSAdminNavTabsPartial {
	public static function render( array $args ): void {}
}
}

namespace YangSheep\YSCartEcpay\Support {

final class ProviderMaintenanceLock {
	public static bool $held = false;
	public static function acquire(): string { self::$held = true; return 'fixture-owner'; }
	public static function crashed_flag_present(): bool { return false; }
	public static function fence( string $owner ): bool { return self::$held && 'fixture-owner' === $owner; }
	public static function release( string $owner ): void { self::$held = false; }
}
}

namespace {

use YangSheep\YSCartEcpay\Admin\EcpaySettings;
use YangSheep\YSCartEcpay\Payment\EcpayPaymentCatalog;
use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;
use YangSheep\YSCartEcpay\Support\Settings;

final class PaymentListFixtureDb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $rows = [];
	public array $writes = [];
	public array $gateway_read_contexts = [];
	public bool $payment_read_error = false;
	public bool $ready = true;
	public function prepare( string $sql, string $key ): string { return $key; }
	public function get_row( string $key ): ?object {
		if ( 'gateway_enabled_list' === $key ) {
			$this->gateway_read_contexts[] = ProviderMaintenanceLock::$held;
			if ( ! $this->ready ) {
				return (object) [ 'setting_value' => '[]' ]; // Stale prior query result.
			}
			if ( $this->payment_read_error ) {
				$this->last_error = 'synthetic DB error <PAYMENT-SQL-PRIVATE>';
				return null;
			}
		}
		return array_key_exists( $key, $this->rows ) ? (object) [ 'setting_value' => $this->rows[ $key ] ] : null;
	}
}

final class PaymentListFixtureRedirect extends RuntimeException {}

function __( string $text, string $domain = '' ): string { return $text; }
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed { return $value; }
function esc_attr( mixed $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_html( mixed $text ): string { return esc_attr( $text ); }
function esc_url( string $text ): string { return esc_attr( $text ); }
function esc_html__( string $text, string $domain = '' ): string { return esc_html( $text ); }
function esc_html_e( string $text, string $domain = '' ): void { echo esc_html( $text ); }
function esc_attr_e( string $text, string $domain = '' ): void { echo esc_attr( $text ); }
function admin_url( string $path ): string { return '/wp-admin/' . $path; }
function rest_url( string $path ): string { return '/wp-json/' . $path; }
function sanitize_key( string $value ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
function wp_unslash( string $value ): string { return stripslashes( $value ); }
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); } // 物流頁存檔（B10 移植）用。
function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
function checked( mixed $actual, mixed $expected = true ): void { if ( $actual === $expected ) { echo 'checked="checked"'; } }
function selected( mixed $actual, mixed $expected ): void { if ( $actual === $expected ) { echo 'selected="selected"'; } }
function disabled( mixed $actual, mixed $expected = true ): void { if ( $actual === $expected ) { echo 'disabled="disabled"'; } }
function wp_nonce_field( string $action ): void {}
function wp_create_nonce( string $action ): string { return 'fixture-nonce'; }
function wp_enqueue_script( mixed ...$args ): void {}
function current_user_can( string $capability ): bool { return 'manage_options' === $capability; }
function check_admin_referer( string $action ): void {}
function add_query_arg( array|string $key, string $value, string $url = '' ): string {
	return is_array( $key ) ? $value . '?' . http_build_query( $key ) : $url . '&' . http_build_query( [ $key => $value ] );
}
function wp_safe_redirect( string $url ): never { throw new PaymentListFixtureRedirect( $url ); }

define( 'ABSPATH', __DIR__ . '/' );
define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
define( 'YS_CART_ECPAY_DIR', dirname( __DIR__, 2 ) . '/' );
define( 'YS_CART_ECPAY_URL', '/fixture-ecpay/' );
define( 'YS_CART_ECPAY_VERSION', 'fixture' );
define( 'YS_CART_ECPAY_BASENAME', 'fixture/ys-cart-ecpay.php' );
set_error_handler( static function ( int $level, string $message, string $file, int $line ): never {
	throw new ErrorException( $message, 0, $level, $file, $line );
} );

$core = $argv[1] ?? '';
if ( '' === $core || ! is_file( $core . '/src/Admin/Partials/YSAdminNoticePartial.php' ) ) {
	fwrite( STDERR, "Provide a local Core source tree.\n" );
	exit( 2 );
}
foreach ( [ 'Admin/Ui/YSAdminUi.php', 'Admin/Partials/YSAdminIconPartial.php', 'Admin/Partials/YSAdminNoticePartial.php', 'Core/Provider/YSProviderLifecycleState.php', 'Services/Payment/YSPaymentMethodSwitch.php' ] as $path ) {
	require_once $core . '/src/' . $path;
}
if ( is_file( $core . '/src/Core/Provider/YSProviderLifecycleRegistry.php' ) ) {
	require_once $core . '/src/Core/Provider/YSProviderLifecycleRegistry.php';
}
foreach ( [ 'Payment/EcpayPaymentCatalog.php', 'Ecpg/EcpgOrderContext.php', 'Shipping/Ecpay/EcpayShippingCatalog.php', 'Support/Settings.php', 'Plugin.php', 'Admin/EcpaySettings.php' ] as $path ) {
	require_once YS_CART_ECPAY_DIR . 'src/' . $path;
}

function render_page( array $query = [] ): string {
	$_GET = [ 'tab' => 'payment' ] + $query;
	ob_start();
	try {
		EcpaySettings::render_page();
		return (string) ob_get_contents();
	} finally {
		ob_end_clean();
	}
}

function save_payment( bool $credit = false ): array {
	$post = [ 'ys_ec_ecpay_tab' => 'payment', 'ys_ec_ecpay_enabled' => '1' ];
	if ( $credit ) {
		$post['ys_ec_ecpay_credit_enabled'] = '1';
	}
	return save_tab( $post );
}

function save_tab( array $post ): array {
	$_POST = $post;
	try {
		EcpaySettings::handle_save();
	} catch ( PaymentListFixtureRedirect $redirect ) {
		parse_str( (string) parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $query );
		return $query;
	}
	throw new LogicException( 'Expected the existing settings redirect.' );
}

function check( string $label, bool $passed ): void {
	++$GLOBALS[ $passed ? 'passed' : 'failed' ];
	echo ( $passed ? 'PASS ' : 'FAIL ' ) . $label . "\n";
}

$GLOBALS['passed'] = 0;
$GLOBALS['failed'] = 0;
$wpdb              = new PaymentListFixtureDb();
$credit_id         = EcpayPaymentCatalog::alias_to_id()['credit'];
$credit_key        = Settings::payment_method_keys()['credit'];
$initial           = [ Settings::ENABLED => '1', 'ys_provider_ys_ecpay_enabled' => '1', $credit_key => '1' ];
$bad_text          = '付款方式清單的資料格式不正確';
$read_text         = '這次沒有讀到付款方式清單';

// 整合（v075 M1、M6 移植）：JSON 純量字串與巢狀陣列也算格式不正確。
foreach ( [ 'broken-json' => '<PAYMENT-SQL-PRIVATE>', 'object' => '{"0":"' . $credit_id . '"}', 'number-item' => '[17]', 'blank-item' => '[" "]', 'json-string' => '"' . $credit_id . '"', 'nested-array' => '["' . $credit_id . '",["x"]]' ] as $label => $raw ) {
	$wpdb->rows = $before = [ 'gateway_enabled_list' => $raw ] + $initial;
	$wpdb->writes = $wpdb->gateway_read_contexts = [];
	$html = render_page();
	check( "$label fresh GET shows one escaped central alert", substr_count( $html, $bad_text ) === 1 && str_contains( $html, 'role="alert"' ) && str_contains( $html, 'ysca-notice' ) && ! str_contains( $html, 'PAYMENT-SQL-PRIVATE' ) );
	$query = save_payment();
	check( "$label unchecked POST preserves every setting and returns notice", ( $query['settings_error'] ?? '' ) === 'payment_list_malformed' && ! isset( $query['updated'] ) && $wpdb->rows === $before && [] === $wpdb->writes && ! ProviderMaintenanceLock::$held );
	check( "$label redirect and read show the notice once", substr_count( render_page( $query ), $bad_text ) === 1 );
}

$wpdb->rows = $before = [ 'gateway_enabled_list' => '["' . $credit_id . '"]' ] + $initial;
$wpdb->writes = $wpdb->gateway_read_contexts = [];
$wpdb->payment_read_error = true;
$html = render_page();
check( 'database error is visible on GET and private diagnostics stay out of HTML', substr_count( $html, $read_text ) === 1 && ! str_contains( $html, $bad_text ) && ! str_contains( $html, 'PAYMENT-SQL-PRIVATE' ) );
$query = save_payment();
check( 'database error on POST preserves settings and reports the read error', ( $query['settings_error'] ?? '' ) === 'payment_list_read_failed' && $wpdb->rows === $before && [] === $wpdb->writes && ! ProviderMaintenanceLock::$held );
check( 'authoritative reads occur outside the lock on GET and under the lock on POST', [ false, true ] === $wpdb->gateway_read_contexts );
$wpdb->payment_read_error = false;

$wpdb->ready                  = false;
$wpdb->writes                 = [];
$wpdb->gateway_read_contexts = [];
$html = render_page();
$query = save_payment();
check( 'unready DB cannot supply a stale valid list on GET or POST', str_contains( $html, $read_text ) && ( $query['settings_error'] ?? '' ) === 'payment_list_read_failed' && [] === $wpdb->gateway_read_contexts && [] === $wpdb->writes && $wpdb->rows === $before );
$wpdb->ready = true;

// SQL NULL 與缺列同義（未設定、不限制）：不提示、不擋存檔，也不代寫清單。
foreach ( [ 'missing' => [], 'legacy-empty' => [ 'gateway_enabled_list' => '' ], 'sql-null' => [ 'gateway_enabled_list' => null ], 'json-empty' => [ 'gateway_enabled_list' => '[]' ], 'valid-list' => [ 'gateway_enabled_list' => '["third-party-method"]' ] ] as $label => $row ) {
	$wpdb->rows = $row + $initial;
	$wpdb->writes = [];
	$html = render_page();
	check( "$label has no corruption or read-failure notice", ! str_contains( $html, $bad_text ) && ! str_contains( $html, $read_text ) );
	// 清單未設定或為空時，畫面勾選＝旗標；有清單時，清單外的方式不勾選。下次存檔會照畫面寫入。
	$credit_checked = str_contains( $html, 'name="ys_ec_ecpay_credit_enabled" value="1" checked="checked"' );
	check( "$label renders the credit switch from the flag and an applicable list", ( 'valid-list' !== $label ) === $credit_checked );
	$query = save_payment( true );
	$expected = match ( $label ) {
		'missing', 'sql-null' => null,
		'legacy-empty' => '',
		'json-empty' => '["' . $credit_id . '"]',
		default => '["third-party-method","' . $credit_id . '"]',
	};
	check( "$label legitimate save retains list conventions and third-party methods", '1' === ( $query['updated'] ?? '' ) && '1' === $wpdb->rows[ $credit_key ] && $expected === ( $wpdb->rows['gateway_enabled_list'] ?? null ) );
	if ( 'sql-null' === $label ) {
		check( 'sql-null save leaves the NULL list cell unwritten', array_key_exists( 'gateway_enabled_list', $wpdb->rows ) && null === $wpdb->rows['gateway_enabled_list'] && ! in_array( 'gateway_enabled_list', $wpdb->writes, true ) );
	}
}

// 旗標關閉時，未設定的清單也不能把開關畫成開。
$wpdb->rows = [ $credit_key => '0' ] + $initial;
$wpdb->writes = [];
check( 'missing list with a disabled flag renders the credit switch off', ! str_contains( render_page(), 'name="ys_ec_ecpay_credit_enabled" value="1" checked="checked"' ) );

// 整合（v075 B10 移植，CTRL1015-ADDON-ECPAY-INTEG-1206）：付款方式清單損毀只擋付款方式頁；物流頁照常儲存、
// 不碰清單、不留鎖。
foreach ( [ 'malformed' => [ '{"0":"' . $credit_id . '"}', false ], 'read-error' => [ '["' . $credit_id . '"]', true ] ] as $label => [ $raw, $read_error ] ) {
	$sender_key = Settings::SENDER_KEYS['name'];
	$wpdb->rows = [ 'gateway_enabled_list' => $raw, $sender_key => 'Before' ] + $initial;
	$wpdb->writes = $wpdb->gateway_read_contexts = [];
	$wpdb->payment_read_error = $read_error;
	$query = save_tab( [ 'ys_ec_ecpay_tab' => 'shipping', 'ys_ec_ecpay_enabled' => '1', 'ys_ec_ecpay_sender_name' => 'After' ] );
	$wpdb->payment_read_error = false;
	check( "$label payment list does not block a shipping-tab save", '1' === ( $query['updated'] ?? '' ) && ! isset( $query['settings_error'] )
		&& 'After' === ( $wpdb->rows[ $sender_key ] ?? null ) && $raw === $wpdb->rows['gateway_enabled_list']
		&& ! in_array( 'gateway_enabled_list', $wpdb->writes, true ) && ! ProviderMaintenanceLock::$held );
}

echo 'Result: ' . $GLOBALS['passed'] . ' passed, ' . $GLOBALS['failed'] . " failed\n";
exit( $GLOBALS['failed'] > 0 ? 1 : 0 );
}
