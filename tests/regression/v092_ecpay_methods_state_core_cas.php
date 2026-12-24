<?php
/**
 * 方式狀態走核心條件寫入（付款清單整合；核心 3.0.4 RMW-FIX 審件 O-1）。
 *
 * 用法：php v092_ecpay_methods_state_core_cas.php <core-root>
 * 核心要有 YSProviderLifecycleState::mutate_methods_state()（12d8c728 起）。載入核心真的 YSProviderLifecycleState，
 * 換掉 YSEcommerce（設定表、compare_and_set_setting）、wpdb、供應商登錄與維護鎖；不開資料庫、不上網、不連站。
 *
 * 每格模擬另一個請求（別的供應商頁、核心付款設定頁）在綠界讀完方式狀態之後、寫入之前，或寫入之後、回滾之前，
 * 經核心條件寫入改了方式狀態。綠界存檔只能改自己這次負責的列與欄位，回滾只能撤回自己寫上去、之後沒被別人改過的欄位；
 * 核心條件寫入回 false（連輸到核心放棄、讀取失敗）就是存檔失敗，已寫的鍵照舊全部回滾。舊核心（沒有 mutate_methods_state）
 * 的退路由 v0216、v091 守。
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce {

final class YSEcommerce {
	private static ?self $instance = null;
	public static function get_instance(): self { return self::$instance ??= new self(); }
	public function get_setting( string $key, mixed $fallback = '' ): mixed {
		$rows = $GLOBALS['wpdb']->rows;
		return array_key_exists( $key, $rows ) && null !== $rows[ $key ] ? $rows[ $key ] : $fallback;
	}
	public function update_setting( string $key, mixed $value ): bool {
		$db        = $GLOBALS['wpdb'];
		$db->log[] = 'update:' . $key;
		$db->fire( 'update:' . $key );
		if ( in_array( $key, $db->update_fail, true ) ) {
			return false;
		}
		$db->rows[ $key ] = (string) $value;
		return true;
	}
	/** 與核心 3.0.4 相同的回傳：written／lost／failed。 */
	public function compare_and_set_setting( string $key, string $expected, string $value ): string {
		$db        = $GLOBALS['wpdb'];
		$db->log[] = 'cas:' . $key;
		$db->fire( 'cas:' . $key );
		if ( ! array_key_exists( $key, $db->rows ) || $db->rows[ $key ] !== $expected ) {
			return 'lost';
		}
		$db->rows[ $key ] = $value;
		return 'written';
	}
	public function forget_setting_for_table( string $table, string $key ): void {}
	public function forget_setting( string $key ): void {}
}
}

namespace YangSheep\Ecommerce\Core\Provider {

/** 只給 with_legacy_rows() 用：這些格沒有未搬遷的舊供應商。 */
final class YSProviderLifecycleRegistry {
	public static function all(): array { return []; }
	public static function get( string $provider_id ): ?array { return null; }
	public static function manifest_for_method( string $domain, string $method_id ): ?array { return null; }
	public static function domain_items( array $manifest, string $domain ): array {
		$items = $manifest['capabilities'][ $domain ]['methods'] ?? [];
		return is_array( $items ) ? $items : [];
	}
}
}

namespace YangSheep\YSCartEcpay\Support {

final class ProviderMaintenanceLock {
	public static bool $held = false;
	public static bool $lost = false;
	public static array $crashed = [];
	public static function acquire(): ?string { self::$held = true; return 'fixture-owner'; }
	public static function crashed_flag_present(): bool { return false; }
	public static function fence( string $owner ): bool {
		$GLOBALS['wpdb']->fire( 'fence' );
		return ! self::$lost && self::$held && 'fixture-owner' === $owner;
	}
	public static function release( string $owner ): void { self::$held = false; }
	public static function mark_crashed( string $owner ): bool { self::$crashed[] = $owner; return true; }
	public static function clear_crashed_flag( string $owner ): bool { return true; }
}
}

namespace {

use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState;
use YangSheep\YSCartEcpay\Admin\EcpaySettings;
use YangSheep\YSCartEcpay\Payment\EcpayPaymentCatalog;
use YangSheep\YSCartEcpay\Plugin;
use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingCatalog;
use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;
use YangSheep\YSCartEcpay\Support\Settings;

/** 設定表（wp_ys_ec_settings）＋核心條件寫入的讀取。hooks：事件 → 依序各觸發一次的動作（模擬並行的另一個請求）。 */
final class V092Db {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';
	public bool $ready = true;
	public array $rows = [];
	public array $log = [];
	public array $update_fail = [];
	public array $hooks = [];
	public int $core_read_fail = 0;
	public function fire( string $event ): void {
		if ( ! empty( $this->hooks[ $event ] ) ) {
			$hook = array_shift( $this->hooks[ $event ] );
			$hook( $this );
		}
	}
	public function prepare( string $sql, ...$args ): string {
		foreach ( $args as $arg ) {
			$sql = (string) preg_replace( '/%s/', "'" . str_replace( "'", "''", (string) $arg ) . "'", $sql, 1 );
		}
		return $sql;
	}
	public function get_row( string $sql ): ?object {
		$this->last_error = '';
		if ( ! preg_match( "/setting_key = '((?:[^']|'')*)'/", $sql, $m ) ) {
			return null;
		}
		$key = str_replace( "''", "'", $m[1] );
		if ( str_contains( $sql, 'LIMIT 1' ) ) {
			// 核心 mutate_setting_once() 的讀取（Settings::db_probe() 不帶 LIMIT）。
			$this->log[] = 'core_read:' . $key;
			$this->fire( 'core_read:' . $key );
			if ( $this->core_read_fail > 0 ) {
				--$this->core_read_fail;
				$this->last_error = 'synthetic read failure';
				return null;
			}
		}
		return array_key_exists( $key, $this->rows ) ? (object) [ 'setting_value' => $this->rows[ $key ] ] : null;
	}
	public function insert( string $table, array $data, mixed $format = null ): int|false {
		$key         = (string) ( $data['setting_key'] ?? '' );
		$this->log[] = 'insert:' . $key;
		$this->fire( 'insert:' . $key );
		if ( 'wp_ys_ec_settings' !== $table || array_key_exists( $key, $this->rows ) ) {
			return false;
		}
		$this->rows[ $key ] = (string) $data['setting_value'];
		return 1;
	}
	public function delete( string $table, array $where ): int|false {
		$key         = (string) ( $where['setting_key'] ?? '' );
		$this->log[] = 'delete:' . $key;
		unset( $this->rows[ $key ] );
		return 1;
	}
}

final class V092Redirect extends RuntimeException {}

function __( string $text, string $domain = '' ): string { return $text; }
function esc_html__( string $text, string $domain = '' ): string { return $text; }
function admin_url( string $path = '' ): string { return '/wp-admin/' . $path; }
function rest_url( string $path = '' ): string { return '/wp-json/' . $path; }
function sanitize_key( mixed $value ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function wp_unslash( mixed $value ): mixed { return is_string( $value ) ? stripslashes( $value ) : $value; }
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $value, $flags, $depth ); }
function current_user_can( string $capability ): bool { return 'manage_options' === $capability; }
function check_admin_referer( string $action ): void {}
function add_query_arg( array|string $key, string $value, string $url = '' ): string {
	return is_array( $key ) ? $value . '?' . http_build_query( $key ) : $url . '&' . http_build_query( [ $key => $value ] );
}
function wp_safe_redirect( string $url ): never { throw new V092Redirect( $url ); }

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
if ( '' === $core || ! is_file( $core . '/src/Core/Provider/YSProviderLifecycleState.php' ) ) {
	fwrite( STDERR, "Provide a local Core source tree (3.0.4, 12d8c728 or later).\n" );
	exit( 2 );
}
require_once $core . '/src/Core/Provider/YSProviderLifecycleState.php';
if ( ! method_exists( YSProviderLifecycleState::class, 'mutate_methods_state' ) ) {
	fwrite( STDERR, "This Core has no mutate_methods_state(); pass a 3.0.4 Core (12d8c728 or later).\n" );
	exit( 2 );
}
foreach ( [ 'Payment/EcpayPaymentCatalog.php', 'Ecpg/EcpgOrderContext.php', 'Shipping/Ecpay/EcpayShippingCatalog.php', 'Support/Settings.php', 'Plugin.php', 'Admin/EcpaySettings.php' ] as $path ) {
	require_once YS_CART_ECPAY_DIR . 'src/' . $path;
}

$GLOBALS['v092_pass'] = 0;
$GLOBALS['v092_fail'] = 0;
function check( string $label, bool $passed, mixed $detail = null ): void {
	++$GLOBALS[ $passed ? 'v092_pass' : 'v092_fail' ];
	echo ( $passed ? 'PASS ' : 'FAIL ' ) . $label . ( $passed || null === $detail ? '' : ' -- ' . json_encode( $detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n";
}

function save_tab( array $post ): array {
	$_POST = $post;
	try {
		EcpaySettings::handle_save();
	} catch ( V092Redirect $redirect ) {
		parse_str( (string) parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $query );
		return $query;
	}
	throw new LogicException( 'Expected the settings redirect.' );
}

/** 另一個請求經核心條件寫入改了一份方式狀態（讀現值、改、寫回；核心寫入的格式）。 */
function other_writer( string $key, callable $change ): callable {
	return static function ( V092Db $db ) use ( $key, $change ): void {
		$state = json_decode( (string) ( $db->rows[ $key ] ?? '{}' ), true );
		$db->rows[ $key ] = (string) json_encode( (object) $change( is_array( $state ) ? $state : [] ) );
	};
}

/** 核心條件寫入最多試幾次：3.0.5 起看 WRITE_ATTEMPTS，3.0.4 沒有這個常數，固定兩次。 */
function core_write_attempts(): int {
	$name = YSProviderLifecycleState::class . '::WRITE_ATTEMPTS';
	return defined( $name ) ? (int) constant( $name ) : 2;
}

/** 每次核心寫入之前都有別的請求先寫：一直輸到核心放棄。每次把 $row 的 order 加一，最後一次停在 $last；$also 是第一次多改的欄位。 */
function always_lose( string $key, string $row, int $last, array $also = [] ): array {
	$writers = [];
	for ( $left = core_write_attempts() - 1; $left >= 0; --$left ) {
		$changes   = [ 'order' => $last - $left ] + ( [] === $writers ? $also : [] );
		$writers[] = other_writer( $key, static function ( array $s ) use ( $row, $changes ): array { $s[ $row ] = array_replace( $s[ $row ], $changes ); return $s; } );
	}
	return $writers;
}

function state_of( string $key ): array {
	$state = json_decode( (string) ( $GLOBALS['wpdb']->rows[ $key ] ?? '' ), true );
	return is_array( $state ) ? $state : [];
}

$wpdb     = new V092Db();
$manifest = Plugin::manifest();
$ids_of   = static function ( string $domain ) use ( $manifest ): array {
	$out = [];
	foreach ( $manifest['capabilities'][ $domain ]['methods'] ?? [] as $item ) {
		$id = is_array( $item ) ? sanitize_key( (string) ( $item['id'] ?? '' ) ) : '';
		if ( '' !== $id ) {
			$out[] = $id;
		}
	}
	return array_values( array_unique( $out ) );
};
$payment_ids  = $ids_of( 'payment' );
$shipping_ids = $ids_of( 'shipping' );
$credit_id    = EcpayPaymentCatalog::alias_to_id()['credit'];
$credit_key   = Settings::payment_method_keys()['credit'];
$credit_order = array_search( $credit_id, $payment_ids, true );
$pay_key      = 'ys_methods_payment_state';
$ship_key     = 'ys_methods_shipping_state';
$shop         = 'ys_shopline_credit';
$paynow       = 'ys_paynow_711';
$instalments  = Settings::CREDIT_INSTALLMENT_PERIODS;

// 物流頁要勾一個不需要重量的方式。
$ship_alias = '';
foreach ( EcpayShippingCatalog::alias_to_id() as $alias => $method_id ) {
	$descriptor = EcpayShippingCatalog::get_by_alias( $alias );
	if ( null !== $descriptor && true !== ( $descriptor['requires_goods_weight'] ?? false ) ) {
		$ship_alias = $alias;
		break;
	}
}
$ship_id = EcpayShippingCatalog::alias_to_id()[ $ship_alias ] ?? '';

$rows_for = static function ( array $ids, int $from, bool $enabled ): array {
	$rows = [];
	foreach ( $ids as $i => $id ) {
		$rows[ $id ] = [ 'enabled' => $enabled, 'order' => $from + $i, 'provider_id' => 'ys_ecpay' ];
	}
	return $rows;
};
$shop_row   = [ 'enabled' => true, 'order' => 50, 'provider_id' => 'ys_shopline' ];
$paynow_row = [ 'enabled' => true, 'order' => 60, 'provider_id' => 'ys_paynow' ];
$seed_pay   = $rows_for( $payment_ids, 0, false ) + [ $shop => $shop_row ];
$seed_ship  = $rows_for( $shipping_ids, 0, false ) + [ $paynow => $paynow_row ];
$base       = [
	Settings::ENABLED                         => '1',
	'ys_provider_ys_ecpay_enabled'            => '1',
	'ys_capability_ys_ecpay_payment_enabled'  => '1',
	'ys_capability_ys_ecpay_shipping_enabled' => '1',
	$pay_key                                  => (string) json_encode( (object) $seed_pay ),
	$ship_key                                 => (string) json_encode( (object) $seed_ship ),
];
foreach ( Settings::payment_method_keys() as $option ) {
	$base[ $option ] = '0';
}
foreach ( EcpayShippingCatalog::alias_to_id() as $alias => $method_id ) {
	$option = Settings::method_key( $alias );
	if ( '' !== $option ) {
		$base[ $option ] = '0';
	}
}
// 未啟用的站：只有別的供應商的列，綠界的開關、能力都沒有值。
$disabled = [
	Settings::ENABLED                => '0',
	'ys_provider_ys_ecpay_enabled'   => '0',
	$pay_key                         => (string) json_encode( (object) [ $shop => $shop_row ] ),
	$ship_key                        => (string) json_encode( (object) [ $paynow => $paynow_row ] ),
];

$reset = static function ( array $rows ) use ( $wpdb ): void {
	$wpdb->rows           = $rows;
	$wpdb->log            = [];
	$wpdb->hooks          = [];
	$wpdb->update_fail    = [];
	$wpdb->core_read_fail = 0;
	$wpdb->last_error     = '';
	ProviderMaintenanceLock::$held    = false;
	ProviderMaintenanceLock::$lost    = false;
	ProviderMaintenanceLock::$crashed = [];
	$_POST = [];
};
$pay_post = [ 'ys_ec_ecpay_tab' => 'payment', 'ys_ec_ecpay_enabled' => '1', 'ys_ec_ecpay_credit_enabled' => '1' ];
$writes_of = static fn ( string $key ): array => array_values( array_filter( $wpdb->log, static fn ( string $e ): bool => in_array( $e, [ 'update:' . $key, 'cas:' . $key, 'insert:' . $key ], true ) ) );
$is_saved  = static fn ( array $query ): bool => '1' === ( $query['updated'] ?? '' ) && ! isset( $query['settings_error'] ) && ! ProviderMaintenanceLock::$held;
// 沒有存成：綠界開著回設定頁說明；綠界關著（這次要開沒有開成）設定頁不登記，回供應商管理頁說明（v119）。
$is_failed = static function ( array $query, string $code ): bool {
	[ $page, $key ] = YSProviderLifecycleState::is_provider_enabled( 'ys_ecpay', Plugin::manifest(), true )
		? [ 'ys-provider-ecpay', 'settings_error' ] : [ 'ys-ec-providers', 'ys_ec_ecpay_error' ];
	return $page === ( $query['page'] ?? '' ) && $code === ( $query[ $key ] ?? '' ) && ! isset( $query['updated'] ) && ! ProviderMaintenanceLock::$held;
};

echo "## v092 ECPay methods state through Core CAS (core: " . basename( $core ) . ")\n";

// ── 寫入前被別人改 ─────────────────────────────────────────────────────────────
// CAS-01（RMW-FIX O-1 原情境）：綠界讀完之後，別的供應商頁關掉 SHOPLINE 信用卡。綠界存檔不能把它蓋回開。
$reset( $base );
$wpdb->hooks['fence'] = [ other_writer( $pay_key, static function ( array $s ) use ( $shop ): array { $s[ $shop ]['enabled'] = false; return $s; } ) ];
$query = save_tab( $pay_post );
$state = state_of( $pay_key );
check( 'CAS-01 payment tab: another provider disabled its row after ECPay read the state → ECPay commits its own row only, the other row stays disabled (RMW-FIX O-1 lost update)',
	$is_saved($query ) && true === ( $state[ $credit_id ]['enabled'] ?? null ) && false === ( $state[ $shop ]['enabled'] ?? null ) && '1' === $wpdb->rows[ $credit_key ],
	[ $query, $state[ $shop ] ?? null, $state[ $credit_id ] ?? null ] );

// CAS-02：別人只改了綠界這一列的順序（核心付款設定頁排序）。綠界只改 enabled／provider_id，順序照留。
$reset( $base );
$wpdb->hooks['fence'] = [ other_writer( $pay_key, static function ( array $s ) use ( $credit_id ): array { $s[ $credit_id ]['order'] = 77; return $s; } ) ];
$query = save_tab( $pay_post );
$state = state_of( $pay_key );
check( 'CAS-02 payment tab: the core reordered ECPay credit after ECPay read the state → ECPay changes enabled only, order 77 kept',
	$is_saved($query ) && [ 'enabled' => true, 'order' => 77, 'provider_id' => 'ys_ecpay' ] == ( $state[ $credit_id ] ?? null ),
	[ $query, $state[ $credit_id ] ?? null ] );

// CAS-03：物流頁同理：別的物流供應商在綠界讀完之後關掉自己的列。
$reset( $base );
$wpdb->hooks['fence'] = [ other_writer( $ship_key, static function ( array $s ) use ( $paynow ): array { $s[ $paynow ]['enabled'] = false; return $s; } ) ];
$query = save_tab( [ 'ys_ec_ecpay_tab' => 'shipping', 'ys_ec_ecpay_enabled' => '1', 'ys_ec_ecpay_' . $ship_alias . '_enabled' => '1' ] );
$state = state_of( $ship_key );
check( 'CAS-03 shipping tab: another provider disabled its shipping row after ECPay read the state → kept disabled, ECPay ' . $ship_alias . ' enabled',
	'' !== $ship_id && $is_saved($query ) && true === ( $state[ $ship_id ]['enabled'] ?? null ) && false === ( $state[ $paynow ]['enabled'] ?? null ),
	[ $query, $state[ $paynow ] ?? null, $state[ $ship_id ] ?? null ] );

// CAS-04：從「串接資訊」頁開啟綠界（只送 provider 開關）：補上綠界的列，別人剛改的列照留（兩個 domain）。
$reset( $disabled );
$wpdb->hooks['fence'] = [ static function ( V092Db $db ) use ( $pay_key, $ship_key, $shop, $paynow ): void {
	other_writer( $pay_key, static function ( array $s ) use ( $shop ): array { $s[ $shop ]['enabled'] = false; return $s; } )( $db );
	other_writer( $ship_key, static function ( array $s ) use ( $paynow ): array { $s[ $paynow ]['order'] = 61; return $s; } )( $db );
} ];
$query = save_tab( [ 'ys_ec_ecpay_tab' => 'diagnostics', 'ys_ec_ecpay_enabled' => '1' ] );
$pay   = state_of( $pay_key );
$ship  = state_of( $ship_key );
check( 'CAS-04 provider switch on (diagnostics tab): ECPay rows initialised in both domains, the rows other requests changed meanwhile stay as they left them',
	$is_saved($query ) && '1' === ( $wpdb->rows['ys_provider_ys_ecpay_enabled'] ?? '' )
		&& false === ( $pay[ $shop ]['enabled'] ?? null ) && 61 === ( $ship[ $paynow ]['order'] ?? null )
		&& true === ( $pay[ $credit_id ]['enabled'] ?? null ) && 'ys_ecpay' === ( $pay[ $credit_id ]['provider_id'] ?? null )
		&& [] === array_diff( $payment_ids, array_keys( $pay ) ) && [] === array_diff( $shipping_ids, array_keys( $ship ) ),
	[ $query, $pay[ $shop ] ?? null, $ship[ $paynow ] ?? null ] );

// CAS-05：API 頁開啟綠界：同樣補列、不蓋掉別人。
$reset( $disabled );
$wpdb->hooks['fence'] = [ other_writer( $pay_key, static function ( array $s ) use ( $shop ): array { $s[ $shop ]['enabled'] = false; return $s; } ) ];
$query = save_tab( [ 'ys_ec_ecpay_tab' => 'api', 'ys_ec_ecpay_enabled' => '1' ] );
$pay   = state_of( $pay_key );
check( 'CAS-05 API tab switches ECPay on: ECPay rows initialised, the SHOPLINE row disabled meanwhile stays disabled',
	$is_saved($query ) && false === ( $pay[ $shop ]['enabled'] ?? null ) && true === ( $pay[ $credit_id ]['enabled'] ?? null )
		&& [] === array_diff( $payment_ids, array_keys( $pay ) ),
	[ $query, $pay[ $shop ] ?? null ] );

// CAS-05b：API 頁開啟綠界，方式狀態寫好之後物流能力鍵寫入失敗；這中間別的供應商又改了自己的列。整次回滾：綠界補的列撤回，別人的變更照留。
$reset( $disabled );
$wpdb->update_fail = [ 'ys_capability_ys_ecpay_shipping_enabled' ];
$wpdb->hooks['update:ys_capability_ys_ecpay_shipping_enabled'] = [ other_writer( $pay_key, static function ( array $s ) use ( $shop ): array { $s[ $shop ]['enabled'] = false; return $s; } ) ];
$query = save_tab( [ 'ys_ec_ecpay_tab' => 'api', 'ys_ec_ecpay_enabled' => '1' ] );
check( 'CAS-05b API tab: a later key fails after the methods CAS → settings_commit_failed_rolled_back; the rows ECPay added are removed, the SHOPLINE change made meanwhile stays',
	$is_failed( $query, 'settings_commit_failed_rolled_back' ) && [ $shop => [ 'enabled' => false, 'order' => 50, 'provider_id' => 'ys_shopline' ] ] == state_of( $pay_key )
		&& '0' === ( $wpdb->rows['ys_provider_ys_ecpay_enabled'] ?? '' ),
	[ $query, state_of( $pay_key ) ] );

// ── 核心條件寫入回 false ───────────────────────────────────────────────────────
// CAS-06：條件寫入一直輸到核心放棄＝存檔失敗：已寫的開關回滾，方式狀態是最後那個請求留下的。
$reset( $base );
// 別人的列原本 order 是 50；每次寫入都改成不同的值，最後一次是 150。
$wpdb->hooks['cas:' . $pay_key] = always_lose( $pay_key, $shop, 150, [ 'enabled' => false ] );
$query = save_tab( $pay_post );
$state = state_of( $pay_key );
check( 'CAS-06 core CAS lost until it gives up → method_lifecycle_commit_failed_rolled_back, ECPay credit switch back to 0, the state is what the other request left (ECPay row untouched)',
	$is_failed($query, 'method_lifecycle_commit_failed_rolled_back' ) && '0' === $wpdb->rows[ $credit_key ]
		&& [ 'enabled' => false, 'order' => 150, 'provider_id' => 'ys_shopline' ] == ( $state[ $shop ] ?? null )
		&& $seed_pay[ $credit_id ] == ( $state[ $credit_id ] ?? null ) && core_write_attempts() === count( $writes_of( $pay_key ) ),
	[ $query, $state[ $shop ] ?? null, $state[ $credit_id ] ?? null, $writes_of( $pay_key ) ] );

// CAS-07：核心讀方式狀態失敗＝存檔失敗，全部回滾、方式狀態不動。
$reset( $base );
$wpdb->core_read_fail = 1;
$query = save_tab( $pay_post );
check( 'CAS-07 core read of the methods state fails → method_lifecycle_commit_failed_rolled_back, switch back to 0, state unchanged',
	$is_failed($query, 'method_lifecycle_commit_failed_rolled_back' ) && '0' === $wpdb->rows[ $credit_key ] && $base[ $pay_key ] === $wpdb->rows[ $pay_key ],
	[ $query, $wpdb->log ] );

// CAS-08：開啟綠界時第二個 domain（物流）的條件寫入失敗：第一個 domain（金流）已補的列要撤回，別人的列照留。
$reset( $disabled );
$wpdb->hooks['cas:' . $ship_key] = always_lose( $ship_key, $paynow, 160 );
$query = save_tab( [ 'ys_ec_ecpay_tab' => 'diagnostics', 'ys_ec_ecpay_enabled' => '1' ] );
$pay   = state_of( $pay_key );
$ship  = state_of( $ship_key );
check( 'CAS-08 enabling ECPay: the shipping CAS fails → provider_lifecycle_commit_failed_rolled_back; the payment rows ECPay had just added are removed again, SHOPLINE row intact, shipping state is the other request\'s',
	$is_failed($query, 'provider_lifecycle_commit_failed_rolled_back' ) && '0' === ( $wpdb->rows['ys_provider_ys_ecpay_enabled'] ?? '' )
		&& [ $shop => $shop_row ] == $pay && [ $paynow => [ 'enabled' => true, 'order' => 160, 'provider_id' => 'ys_paynow' ] ] == $ship
		&& core_write_attempts() === count( $writes_of( $ship_key ) ) && 2 <= count( $writes_of( $pay_key ) ),
	[ $query, $pay, $ship ] );

// ── 寫入之後、回滾之前 ─────────────────────────────────────────────────────────
// CAS-09：方式狀態寫好之後，後面的分期期數寫入失敗；這中間別的供應商又改了自己的列。回滾只撤回綠界這一列，不蓋掉別人。
$reset( $base );
$wpdb->update_fail = [ $instalments ];
$wpdb->hooks[ 'update:' . $instalments ] = [ other_writer( $pay_key, static function ( array $s ) use ( $shop ): array { $s[ $shop ]['enabled'] = false; return $s; } ) ];
$query = save_tab( $pay_post + [ $instalments => '3,6' ] );
$state = state_of( $pay_key );
check( 'CAS-09 a later key fails after the methods CAS; another provider changed its row meanwhile → rolled back: ECPay credit row restored, SHOPLINE row keeps the other request\'s change',
	$is_failed($query, 'method_lifecycle_commit_failed_rolled_back' ) && '0' === $wpdb->rows[ $credit_key ]
		&& $seed_pay[ $credit_id ] == ( $state[ $credit_id ] ?? null ) && false === ( $state[ $shop ]['enabled'] ?? null ),
	[ $query, $state[ $credit_id ] ?? null, $state[ $shop ] ?? null ] );

// CAS-10：同上，但別人改的是綠界自己這一列的另一個欄位（順序）。回滾撤回綠界改的 enabled，順序照別人的。
$reset( $base );
$wpdb->update_fail = [ $instalments ];
$wpdb->hooks[ 'update:' . $instalments ] = [ other_writer( $pay_key, static function ( array $s ) use ( $credit_id ): array { $s[ $credit_id ]['order'] = 9; return $s; } ) ];
$query = save_tab( $pay_post + [ $instalments => '3,6' ] );
$state = state_of( $pay_key );
check( 'CAS-10 rollback reverts only the fields ECPay wrote and nobody changed since: enabled back to false, the order another request set (9) stays',
	$is_failed($query, 'method_lifecycle_commit_failed_rolled_back' ) && [ 'enabled' => false, 'order' => 9, 'provider_id' => 'ys_ecpay' ] == ( $state[ $credit_id ] ?? null ),
	[ $query, $state[ $credit_id ] ?? null ] );

// CAS-11：綠界寫的欄位在回滾前又被別人改寫（後寫者；'later' 代表那個請求寫的任何值）：回滾不碰這個欄位。
$reset( $base );
$wpdb->update_fail = [ $instalments ];
$wpdb->hooks[ 'update:' . $instalments ] = [ other_writer( $pay_key, static function ( array $s ) use ( $credit_id ): array { $s[ $credit_id ]['enabled'] = 'later'; return $s; } ) ];
$query = save_tab( $pay_post + [ $instalments => '3,6' ] );
$state = state_of( $pay_key );
check( 'CAS-11 a field another request rewrote after ECPay\'s write is not rolled back over (later writer wins)',
	$is_failed($query, 'method_lifecycle_commit_failed_rolled_back' ) && 'later' === ( $state[ $credit_id ]['enabled'] ?? null ),
	[ $query, $state[ $credit_id ] ?? null ] );

// CAS-11b：開啟綠界時補的列，在回滾前被別人改過（例如核心排序）：回滾不刪這一列；沒被碰過的補列照樣撤回。
$reset( $disabled );
$wpdb->update_fail = [ 'ys_capability_ys_ecpay_shipping_enabled' ];
$wpdb->hooks['update:ys_capability_ys_ecpay_shipping_enabled'] = [ other_writer( $pay_key, static function ( array $s ) use ( $credit_id ): array { $s[ $credit_id ]['order'] = 99; return $s; } ) ];
$query = save_tab( [ 'ys_ec_ecpay_tab' => 'diagnostics', 'ys_ec_ecpay_enabled' => '1' ] );
$pay   = state_of( $pay_key );
check( 'CAS-11b a row ECPay added and another request then changed survives the rollback; the untouched added rows are removed',
	$is_failed($query, 'provider_lifecycle_commit_failed_rolled_back' ) && 99 === ( $pay[ $credit_id ]['order'] ?? null )
		&& [ $shop, $credit_id ] === array_keys( array_intersect_key( $pay, [ $shop => 1, $credit_id => 1 ] ) ) && 2 === count( $pay ),
	[ $query, $pay ] );

// CAS-12：回滾的條件寫入失敗＝回滾失敗：留下 fail-closed 記號（mark_crashed），回報 rollback_failed。
$reset( $base );
$wpdb->update_fail = [ $instalments ];
$wpdb->hooks[ 'core_read:' . $pay_key ] = [ static function (): void {}, static function ( V092Db $db ): void { $db->core_read_fail = 2; } ];
$query = save_tab( $pay_post + [ $instalments => '3,6' ] );
check( 'CAS-12 the rollback CAS fails → method_lifecycle_rollback_failed with the crash marker',
	'method_lifecycle_rollback_failed' === ( $query['settings_error'] ?? '' ) && [ 'fixture-owner' ] === ProviderMaintenanceLock::$crashed,
	[ $query, ProviderMaintenanceLock::$crashed ] );

// CAS-13：寫完方式狀態後維護鎖已不在：不准再寫（包括撤回方式狀態），回報 rollback_failed。
$reset( $base );
$wpdb->hooks['cas:' . $pay_key] = [ static function (): void { ProviderMaintenanceLock::$lost = true; } ];
$query = save_tab( $pay_post );
check( 'CAS-13 the lock is lost after the methods CAS → no further write (no rollback CAS), method_lifecycle_rollback_failed',
	'method_lifecycle_rollback_failed' === ( $query['settings_error'] ?? '' ) && [ 'cas:' . $pay_key ] === $writes_of( $pay_key )
		&& true === ( state_of( $pay_key )[ $credit_id ]['enabled'] ?? null ),
	[ $query, $writes_of( $pay_key ) ] );

// ── 沒有變更、順序、死碼 ─────────────────────────────────────────────────────
// CAS-14：方式狀態已經是要的值：不寫方式狀態。
$reset( array_replace( $base, [ $credit_key => '1', $pay_key => (string) json_encode( (object) array_replace( $seed_pay, [ $credit_id => [ 'enabled' => true, 'order' => (int) $credit_order, 'provider_id' => 'ys_ecpay' ] ] ) ) ] ) );
$query = save_tab( $pay_post );
check( 'CAS-14 nothing to change → saved without writing the methods state',
	$is_saved($query ) && [] === $writes_of( $pay_key ), [ $query, $wpdb->log ] );

// CAS-15：方式狀態仍在原本的寫入位置（開關之後、分期期數之前）。
$reset( $base );
$query    = save_tab( $pay_post + [ $instalments => '3,6' ] );
$sequence = array_values( array_filter( array_map(
	static fn ( string $e ): string => (string) preg_replace( '/^(update|cas|insert):/', '', $e ),
	array_filter( $wpdb->log, static fn ( string $e ): bool => (bool) preg_match( '/^(update|cas|insert):/', $e ) )
), static fn ( string $k ): bool => in_array( $k, [ $credit_key, $pay_key, $instalments ], true ) ) );
check( 'CAS-15 write order unchanged: method switch, then the methods state, then the instalment periods',
	$is_saved($query ) && [ $credit_key, $pay_key, $instalments ] === $sequence, [ $query, $sequence ] );

check( 'CAS-16 the dead sync_lifecycle_methods() is gone (it called the deprecated whole-state shim)',
	! method_exists( EcpaySettings::class, 'sync_lifecycle_methods' ) );

echo 'Result: ' . $GLOBALS['v092_pass'] . ' passed, ' . $GLOBALS['v092_fail'] . " failed\n";
exit( $GLOBALS['v092_fail'] > 0 || 0 === $GLOBALS['v092_pass'] ? 1 : 0 );
}
