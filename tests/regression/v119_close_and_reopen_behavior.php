<?php
/**
 * 綠界與綠界的付款方式關掉之後，店家要在看得到的頁面上打得開。
 *
 * 店家有三個地方會動到開關：綠界設定頁、YS CART「供應商管理」、YS CART「金流設置」。這裡照店家的操作順序走一遍，每一步都重新開
 * 一個請求，看存檔後回到哪一頁、那一頁說什麼、「金流設置」有沒有那一列與按不按得動、結帳列出哪些方式。
 *
 * 跑外掛真碼（Plugin::init()、EcpaySettings、各付款方式的閘道）加 YS CART 真碼：供應商與方式開關、「供應商管理」的按鈕
 * （YSProviderAdmin::render()）、「金流設置」每一列的鎖定判斷（gateway_setup_status()）、結帳可選清單、右下浮出通知。
 * 設定表是記憶體裡的陣列、維護鎖是替身；「金流設置」存檔只照它寫進設定表的結果重現（結帳清單與方式開關一起改）。
 * 不連資料庫、不連綠界。需要環境變數 YS_CORE_SOURCE_ROOT；第一個參數可以另外指定外掛根目錄。
 *
 * Run: php -n -d sys_temp_dir=<暫存目錄> tests/regression/v119_close_and_reopen_behavior.php
 */
declare(strict_types=1);

namespace {
	final class Shop {
		/** @var array<string,string> 設定表 */
		public static array $settings = [];
		/** @var array<string,mixed> WordPress 選項 */
		public static array $options = [];
		/** @var array<string,list<callable>> */
		public static array $hooks = [];
		/** @var array<string,string> 設定鍵 => 寫不進去的那個值（復原成原值照樣寫得進去） */
		public static array $broken = [];
		public static bool $admin      = false;
		public static string $referer  = '';
		/** 這個請求走到 WordPress 的 wp_loaded 之前（before）、正在裡面（during）、過了（after）。 */
		public static string $loaded   = 'after';

		public static function write( string $key, string $value ): bool {
			if ( ( self::$broken[ $key ] ?? null ) === $value ) {
				return false;
			}
			self::$settings[ $key ] = $value;
			return true;
		}
	}
	final class ShopRedirect extends \RuntimeException {}

	/** 設定表的 SELECT 與 DELETE；每一句都只帶設定鍵。 */
	final class ShopDb {
		public string $prefix     = 'wp_';
		public string $options    = 'wp_options';
		public string $last_error = '';
		public function prepare( string $sql, mixed ...$args ): array { unset( $sql ); return $args; }
		public function get_row( array $args ): ?object {
			return array_key_exists( $args[0], Shop::$settings ) ? (object) [ 'setting_value' => Shop::$settings[ $args[0] ] ] : null;
		}
		public function get_var( array $args ): ?string { return Shop::$settings[ $args[0] ] ?? null; }
		public function delete( string $table, array $where ): int { unset( $table, Shop::$settings[ $where['setting_key'] ] ); return 1; }
	}

	function __( string $text, string $domain = 'default' ): string { unset( $domain ); return $text; }
	function esc_html( mixed $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function esc_html__( string $text, string $domain = 'default' ): string { unset( $domain ); return esc_html( $text ); }
	function esc_attr( mixed $text ): string { return esc_html( $text ); }
	function esc_url( mixed $url ): string { return esc_html( $url ); }
	function sanitize_key( mixed $key ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
	function sanitize_text_field( mixed $text ): string { return trim( strip_tags( (string) $text ) ); }
	function wp_unslash( mixed $value ): mixed { return is_string( $value ) ? stripslashes( $value ) : $value; }
	function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $value, $flags, $depth ); }
	function is_admin(): bool { return Shop::$admin; }
	function did_action( string $hook ): int { return 'wp_loaded' === $hook && 'before' !== Shop::$loaded ? 1 : 0; }
	function doing_action( ?string $hook = null ): bool { return 'wp_loaded' === $hook && 'during' === Shop::$loaded; }
	function current_user_can( string $cap ): bool { return 'manage_options' === $cap; }
	function check_admin_referer( mixed $action = -1 ): int { unset( $action ); return 1; }
	function wp_safe_redirect( string $url ): void { throw new ShopRedirect( $url ); }
	function wp_get_referer(): string|false { return '' !== Shop::$referer ? Shop::$referer : false; }
	function admin_url( string $path = '' ): string { return 'https://shop.fixture.invalid/wp-admin/' . $path; }
	function rest_url( string $path = '' ): string { return 'https://shop.fixture.invalid/wp-json/' . $path; }
	function home_url( string $path = '' ): string { return 'https://shop.fixture.invalid' . $path; }
	function get_option( string $name, mixed $default = false ): mixed { return Shop::$options[ $name ] ?? $default; }
	function update_option( string $name, mixed $value, mixed $autoload = null ): bool { unset( $autoload ); Shop::$options[ $name ] = $value; return true; }
	function add_query_arg( mixed ...$args ): string {
		[ $pairs, $url ] = is_array( $args[0] ) ? [ $args[0], (string) $args[1] ] : [ [ $args[0] => $args[1] ], (string) $args[2] ];
		$parts = explode( '?', $url, 2 );
		parse_str( $parts[1] ?? '', $query );
		$query = array_filter( array_replace( $query, $pairs ), static fn ( mixed $value ): bool => false !== $value );
		return $parts[0] . ( [] === $query ? '' : '?' . http_build_query( $query ) );
	}
	function remove_query_arg( array|string $keys, string $url ): string { return add_query_arg( array_fill_keys( (array) $keys, false ), $url ); }
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): bool {
		unset( $priority );
		Shop::$hooks[ $hook ][] = static fn ( mixed ...$args ): mixed => $callback( ...array_slice( $args, 0, $accepted ) );
		return true;
	}
	function add_action( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): bool { return add_filter( $hook, $callback, $priority, $accepted ); }
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		foreach ( Shop::$hooks[ $hook ] ?? [] as $callback ) {
			$value = $callback( $value, ...$args );
		}
		return $value;
	}
	function do_action( string $hook, mixed ...$args ): void {
		foreach ( Shop::$hooks[ $hook ] ?? [] as $callback ) {
			$callback( ...$args );
		}
	}
}

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		private static ?self $instance = null;
		public static function get_instance(): self { return self::$instance ??= new self(); }
		public function get_setting( string $key, mixed $default = null ): mixed { return \Shop::$settings[ $key ] ?? $default; }
		public function update_setting( string $key, mixed $value ): bool { return \Shop::write( $key, (string) $value ); }
		public function forget_setting( string $key ): void { unset( $key ); }
		public function forget_setting_for_table( string $table, string $key ): void { unset( $table, $key ); }
		public function read_setting_for_update( string $key ): array {
			return array_key_exists( $key, \Shop::$settings ) ? [ 'status' => 'value', 'value' => \Shop::$settings[ $key ] ] : [ 'status' => 'missing', 'value' => null ];
		}
		public function read_checkout_payment_list_setting(): array { return $this->read_setting_for_update( 'gateway_enabled_list' ); }
		public function insert_setting_if_absent( string $key, string $value ): string {
			return array_key_exists( $key, \Shop::$settings ) ? 'lost' : ( \Shop::write( $key, $value ) ? 'written' : 'failed' );
		}
		public function compare_and_set_setting( string $key, ?string $expected, string $value ): string {
			return ( \Shop::$settings[ $key ] ?? null ) !== $expected ? 'lost' : ( \Shop::write( $key, $value ) ? 'written' : 'failed' );
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSCrypto {
		public static function encrypt_for_storage( string $value ): string { return 'sealed:' . $value; }
		public static function decrypt_from_storage( string $value ): string { return str_starts_with( $value, 'sealed:' ) ? substr( $value, 7 ) : ''; }
	}
}

namespace YangSheep\Ecommerce\Admin {
	/** 只留通知元件會問的：這一頁走新版後台。 */
	final class YSAdminAssets {
		public static function is_rebuilt_request(): bool { return true; }
	}
}

namespace YangSheep\Ecommerce\Handlers {
	/** 商品、國家、分類限制不在本測具範圍：一律放行。 */
	final class YSRestrictionEngine {
		public static function is_available( mixed ...$unused ): bool { unset( $unused ); return true; }
	}
}

namespace YangSheep\YSCartEcpay\Support {
	/** 維護鎖本身由別的測具守；這裡只要拿得到、還得掉，並能標出上一次沒存完。 */
	final class ProviderMaintenanceLock {
		public static bool $crashed = false;
		public static function acquire(): ?string { return 'fixture-owner'; }
		public static function fence( string $owner ): bool { return 'fixture-owner' === $owner; }
		public static function release( string $owner ): void { unset( $owner ); }
		public static function crashed_flag_present(): bool { return self::$crashed; }
		public static function mark_crashed( string $owner ): bool { unset( $owner ); return self::$crashed = true; }
		public static function clear_crashed_flag( string $owner ): bool { unset( $owner ); self::$crashed = false; return true; }
	}
}

namespace {
	use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
	use YangSheep\Ecommerce\Admin\YSPaymentSetupAdmin;
	use YangSheep\Ecommerce\Admin\YSProviderAdmin;
	use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleRegistry as Providers;
	use YangSheep\Ecommerce\Gateways\YSGatewayRegistry as Gateways;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentMethodSwitch;
	use YangSheep\Ecommerce\YSEcommerce;
	use YangSheep\YSCartEcpay\Admin\EcpaySettings;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentCatalog;
	use YangSheep\YSCartEcpay\Plugin;
	use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;
	use YangSheep\YSCartEcpay\Support\Settings;

	$core  = rtrim( str_replace( '\\', '/', (string) getenv( 'YS_CORE_SOURCE_ROOT' ) ), '/' );
	$addon = rtrim( str_replace( '\\', '/', $argv[1] ?? dirname( __DIR__, 2 ) ), '/' );
	if ( ! is_file( $core . '/src/Admin/YSProviderAdmin.php' ) ) {
		fwrite( STDERR, "HARNESS YS_CORE_SOURCE_ROOT must name a Core source tree\n" );
		exit( 2 );
	}
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	preg_match( "/define\\(\\s*'YS_ECOMMERCE_VERSION',\\s*'([^']+)'\\s*\\)/", (string) file_get_contents( $core . '/ys-cart.php' ), $version );
	define( 'YS_ECOMMERCE_VERSION', $version[1] ?? '' );
	define( 'YS_CART_ECPAY_DIR', $addon . '/' );
	define( 'YS_CART_ECPAY_URL', '/fixture-ecpay/' );
	define( 'YS_CART_ECPAY_VERSION', 'test' );
	define( 'YS_CART_ECPAY_BASENAME', 'ys-cart-ecpay/ys-cart-ecpay.php' );
	spl_autoload_register( static function ( string $class ) use ( $core, $addon ): void {
		foreach ( [ 'YangSheep\\YSCartEcpay\\' => $addon, 'YangSheep\\Ecommerce\\' => $core ] as $prefix => $root ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) { require_once $file; }
		}
	} );
	$GLOBALS['wpdb'] = new ShopDb();
	// 「供應商管理」要還沒送出輸出才會導頁：結果先收著，最後一起印。
	ob_start();

	const SETUP    = 'ys-ec-payment-setup';
	const PAGE     = 'ys-provider-ecpay';
	const CREDIT   = 'ys_ec_ecpay_credit';
	const ATM      = 'ys_ec_ecpay_atm';
	const HOSTED   = 'ys_ec_ecpay_ecpg_credit';
	const STATE    = 'ys_methods_payment_state';
	const CHECKOUT = 'gateway_enabled_list';
	const PROVIDER = 'ys_provider_ys_ecpay_enabled';
	const USUAL    = '使用綠界 ECPay AIO 金流付款。';
	const LOCKED   = '這個付款方式已關閉，只用來處理先前訂單的退款。';
	const OFF_ALL  = '供應商已關閉，只用來處理先前訂單的退款。';
	const SHIPPING = [ 'ys_methods_shipping_state', 'ys_ec_shipping_enabled_list' ];
	$ids   = EcpayPaymentCatalog::ids();
	$flags = EcpayPaymentCatalog::enabled_option_by_alias();
	$alias = EcpayPaymentCatalog::id_to_alias();
	// 結帳頁還有別的付款方式，任何一步都不准動到它。
	$other = [ 'enabled' => true, 'order' => 90, 'note' => 'keep' ];

	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label, mixed $diag = null ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' ' . json_encode( $diag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ) ) . "\n";
	};

	/** 新的請求：設定表留著，YS CART 的供應商與閘道登記重新來過，外掛重新掛好接點。$page 空字串＝前台。 */
	$request = static function ( string $page = '', string $script = 'admin.php', string $loaded = 'after' ): void {
		Shop::$hooks  = [];
		Shop::$loaded = $loaded;
		Providers::reset();
		foreach ( [ 'gateways' => [], 'third_party_loaded' => false ] as $name => $value ) {
			( new ReflectionProperty( Gateways::class, $name ) )->setValue( null, $value );
		}
		Shop::$admin        = '' !== $page;
		$GLOBALS['pagenow'] = '' !== $page ? $script : 'index.php';
		$_GET               = '' !== $page ? [ 'page' => $page ] : [];
		$_POST              = [];
		Plugin::instance()->init();
	};
	/** 後台做一件事，回導去哪一頁、帶什麼參數。 */
	$act = static function ( callable $do ): array {
		try {
			$do();
		} catch ( ShopRedirect $redirect ) {
			parse_str( (string) parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $query );
			return $query;
		}
		return [ '沒有導頁' ];
	};
	/** 「供應商管理」綠界那張卡片的啟用／停用按鈕。$from＝這時網址上的參數。 */
	$press = static function ( array $from = [ 'page' => 'ys-ec-providers' ] ) use ( $request, $act ): array {
		$request( 'ys-ec-providers' );
		return $act( static function () use ( $from ): void {
			Shop::$referer = add_query_arg( $from, admin_url( 'admin.php' ) );
			$_POST         = [ 'ys_ec_toggle_provider' => 'ys_ecpay' ];
			YSProviderAdmin::render();
		} );
	};
	/** 綠界設定頁按儲存：表單照畫面當下的值送出，只有 $changes 是店家這次改的；null＝取消勾選。 */
	$save = static function ( string $tab, array $changes = [], ?callable $meanwhile = null ) use ( $request, $act, $alias ): array {
		$request( PAGE );
		$view = EcpaySettings::settings_for_render();
		$request( PAGE, 'admin-post.php' );
		$post = [ 'ys_ec_ecpay_tab' => $tab, 'ys_ec_ecpay_enabled' => $view['enabled'] ? '1' : null ];
		if ( 'payment' === $tab ) {
			$post[ Settings::CREDIT_INSTALLMENT_PERIODS ] = $view['credit_installment_periods'];
			foreach ( $alias as $name ) {
				$post[ 'ys_ec_ecpay_' . $name . '_enabled' ] = $view[ $name . '_enabled' ] ? '1' : null;
			}
		} elseif ( 'shipping' === $tab ) {
			foreach ( array_keys( $view['shipping_methods'] ) as $name ) {
				$post[ 'ys_ec_ecpay_' . $name . '_enabled' ]      = $view[ $name . '_enabled' ] ? '1' : null;
				$post[ 'ys_ec_ecpay_' . $name . '_goods_weight' ] = $view['shipping_methods'][ $name ]['goods_weight'] ?? null;
			}
		} elseif ( 'api' === $tab ) {
			$post['ys_ec_ecpay_payment_merchant_id'] = $view['payment_merchant_id'];
			$post['ys_ec_ecpay_payment_test_mode']   = $view['payment_test_mode'] ? '1' : '0';
		}
		$_POST = array_filter( array_replace( $post, $changes ), static fn ( mixed $value ): bool => null !== $value );
		if ( null !== $meanwhile ) {
			$meanwhile();
		}
		return $act( static fn () => EcpaySettings::handle_save() );
	};
	/** 「金流設置」頁上綠界的每一列：按不按得動、開關顯示、說明。 */
	$rows = static function () use ( $request, $ids ): array {
		$request( SETUP );
		$list = YSPaymentMethodSwitch::checkout_list_state( YSEcommerce::get_instance() )['list'];
		$out  = [];
		foreach ( array_intersect_key( Gateways::get_all(), array_flip( $ids ) ) as $id => $gateway ) {
			$status     = ( new ReflectionMethod( YSPaymentSetupAdmin::class, 'gateway_setup_status' ) )->invoke( null, $id, $gateway, YSEcommerce::get_instance() );
			$out[ $id ] = [ (bool) $status['enabled'], YSPaymentMethodSwitch::in_list( $list, $id ), $gateway->get_description() ];
		}
		return $out;
	};
	/** 前台：結帳與重新付款列得出的綠界方式，以及直接用代號拿得到的方式（續扣、退款走這裡）。 */
	$front = static function () use ( $request, $ids ): array {
		$request();
		$order = [ 'total' => 5000.0, 'order_total' => 5000.0, 'currency' => 'TWD', 'billing_country' => 'TW', 'cart_items' => [] ];
		$shown = array_values( array_intersect( $ids, array_keys( Gateways::get_available( $order ) ) ) );
		$fresh = array_values( array_intersect( $ids, array_keys( Gateways::get_available( $order, true ) ) ) );
		$repay = array_values( array_intersect( $ids, array_keys( Gateways::get_available( $order, false, $failed, CREDIT ) ) ) );
		return [ $shown === $fresh && $shown === $repay ? $shown : [ '新單、重新付款與一般清單不同', $shown, $fresh, $repay ], array_values( array_intersect( $ids, array_keys( Gateways::get_all() ) ) ) ];
	};
	/** 綠界設定頁「金流方式」分頁顯示開著的方式。 */
	$ticked = static function () use ( $request, $alias ): array {
		$request( PAGE );
		$view = EcpaySettings::settings_for_render();
		return array_keys( array_filter( $alias, static fn ( string $name ): bool => $view[ $name . '_enabled' ] ) );
	};
	$has_settings_page = static function () use ( $request ): bool {
		$request();
		return in_array( PAGE, array_column( Providers::enabled_admin_pages(), 'slug' ), true );
	};
	$state = static fn (): array => json_decode( Shop::$settings[ STATE ] ?? '[]', true );
	/** 「金流設置」切換一列再儲存：沒有那一列或鎖住就按不動；存檔一定寫出結帳清單，被切換的方式開關寫成一樣。 */
	$setup = static function ( string $id, bool $on ) use ( $rows, $state ): bool {
		$page = $rows();
		if ( ! ( $page[ $id ][0] ?? false ) ) {
			return false;
		}
		$now  = $state();
		$list = isset( Shop::$settings[ CHECKOUT ] ) ? json_decode( Shop::$settings[ CHECKOUT ], true ) : array_values( array_unique( [ ...array_keys( $page ), ...array_keys( $now ) ] ) );
		$list = array_values( array_diff( $list, [ $id ] ) );
		$now[ $id ]['enabled']      = $on;
		Shop::$settings[ STATE ]    = (string) json_encode( $now );
		Shop::$settings[ CHECKOUT ] = (string) json_encode( $on ? [ ...$list, $id ] : $list );
		return true;
	};
	/** 「金流設置」什麼都不動就儲存：沒有改動的列，方式開關不變；沒存過清單時，頁上每一列與方式開關裡的都寫進清單。 */
	$resave = static function () use ( $rows, $state ): void {
		$page = $rows();
		Shop::$settings[ CHECKOUT ] ??= (string) json_encode( array_values( array_unique( [ ...array_keys( $page ), ...array_keys( $state() ) ] ) ) );
	};
	/** 「金流設置」那一列的開關畫成開還是關；3.0.6 起看方式開關，更早的版本只看清單與來源。 */
	$drawn = static function ( string $id ) use ( $rows, $state ): ?bool {
		$row = $rows()[ $id ] ?? null;
		if ( null === $row ) {
			return null;
		}
		$on = ! method_exists( YSPaymentSetupAdmin::class, 'method_on' ) || ( new ReflectionMethod( YSPaymentSetupAdmin::class, 'method_on' ) )->invoke( null, $state(), $id );
		return $row[1] && $on && ( isset( Shop::$settings[ CHECKOUT ] ) || $row[0] );
	};
	/** 外掛在那一頁印的通知。 */
	$notice = static function ( array $query ) use ( $request ): string {
		$request( is_string( $query['page'] ?? null ) ? $query['page'] : 'x' );
		$_GET = $query;
		ob_start();
		do_action( 'admin_notices' );
		return (string) ob_get_clean();
	};
	/** 用了一陣子的商店：$on＝開著的付款方式；$list null＝沒存過「金流設置」。沒開過的方式三處都是關。 */
	$start = static function ( array $on, bool $listed = true, array $more = [] ) use ( $ids, $alias, $flags, $other ): void {
		$rows = [ 'bank_transfer' => $other ];
		foreach ( $ids as $order => $id ) {
			$rows[ $id ] = [ 'enabled' => in_array( $id, $on, true ), 'order' => $order, 'provider_id' => 'ys_ecpay' ];
		}
		Shop::$settings = $more + [
			PROVIDER                                  => '1',
			'ys_ec_ecpay_enabled'                     => '1',
			'ys_capability_ys_ecpay_payment_enabled'  => '1',
			'ys_capability_ys_ecpay_shipping_enabled' => '1',
			STATE                                     => (string) json_encode( $rows ),
			'ys_methods_shipping_state'               => (string) json_encode( [ 'ys_ec_ecpay_fixture' => [ 'enabled' => true, 'order' => 1 ] ] ),
			'ys_ec_shipping_enabled_list'             => '["ys_ec_ecpay_fixture"]',
			'ys_ec_ecpay_payment_merchant_id'         => 'SHOP',
			'ys_ec_ecpay_payment_hash_key'            => 'sealed:key',
			'ys_ec_ecpay_payment_hash_iv'             => 'sealed:iv',
			'ys_ec_ecpay_payment_test_mode'           => '0',
			Settings::CREDIT_INSTALLMENT_PERIODS      => '3,6',
		] + ( $listed ? [ CHECKOUT => (string) json_encode( [ 'bank_transfer', ...$on ] ) ] : [] );
		foreach ( $ids as $id ) {
			Shop::$settings += [ $flags[ $alias[ $id ] ] => in_array( $id, $on, true ) ? '1' : '0' ];
		}
		Shop::$options                    = [ 'ys_ec_ecpay_auto_refund_enabled' => '1' ];
		Shop::$broken                     = [];
		ProviderMaintenanceLock::$crashed = false;
	};
	$without   = static fn ( array $from, string ...$gone ): array => array_values( array_diff( $from, $gone ) );
	$same_set  = static function ( array $a, array $b ): bool { sort( $a ); sort( $b ); return $a === $b; };
	$shipping  = static fn (): array => array_intersect_key( Shop::$settings, array_flip( SHIPPING ) );
	$untouched = static fn (): bool => $other === ( $state()['bank_transfer'] ?? null );
	$toast     = method_exists( YSAdminNoticePartial::class, 'feedback' );
	$saved     = '綠界設定已儲存，綠界已停用。';
	$usual_on  = [ CREDIT, ATM, HOSTED ];

	// ── 在綠界設定頁關閉整個綠界 ──
	foreach ( [ 'api', 'payment', 'shipping', 'diagnostics' ] as $tab ) {
		foreach ( [ '存過「金流設置」' => true, '沒存過「金流設置」' => false ] as $label => $listed ) {
			$start( $usual_on, $listed );
			$before = [ $front(), $rows(), $ticked() ];
			$to     = $save( $tab, [ 'ys_ec_ecpay_enabled' => null ] );
			$check( [ 'page' => 'ys-ec-providers', 'ys_ec_ecpay_disabled' => '1' ] === $to && ! $has_settings_page(), "A1 {$tab} 分頁關閉後儲存（{$label}）：設定頁收起，回到供應商管理", $to );
			$check( '0' === Shop::$settings[ PROVIDER ] && [ [], [ CREDIT ] ] === $front() && 'auto' === Gateways::refund_capability( CREDIT ) && [ CREDIT => [ false, $rows()[ CREDIT ][1], OFF_ALL ] ] === $rows(),
				"A2 {$tab} 分頁關閉後儲存（{$label}）：結帳不列、「金流設置」只留信用卡那一列而且按不動，先前的信用卡訂單照樣能線上退款", [ $front(), $rows() ] );
			$printed = $notice( $to );
			$check( 1 === substr_count( $printed, $saved ) && ( $toast
				? str_contains( $printed, 'data-ysca-operation-feedback="success"' ) && str_contains( $printed, 'ys_ec_ecpay_disabled' ) && ! str_contains( $printed, 'class="notice' )
				: str_contains( $printed, 'notice-success' ) ), "A3 {$tab} 分頁（{$label}）：供應商管理說「{$saved}」", $printed );
			$to = $press( $to );
			$check( $before === [ $front(), $rows(), $ticked() ] && '' === $notice( $to ) && '' === $notice( [ 'page' => 'ys-ec-providers', 'ys_ec_ecpay_disabled' => '1' ] ) && $untouched(),
				"A4 {$tab} 分頁（{$label}）：再從供應商管理按一次啟用，付款方式照關閉前恢復，不再說已停用", [ $before, $front(), $rows(), $ticked(), $notice( $to ) ] );
		}
	}
	$start( $usual_on );
	$press();
	$check( '' === $notice( [ 'page' => 'ys-ec-providers', 'ys_ec_provider_updated' => '1' ] ) && '' === $notice( [ 'page' => 'ys-ec-orders', 'ys_ec_ecpay_disabled' => '1' ] ) && '' === $notice( [ 'page' => [ 'x' ], 'ys_ec_ecpay_disabled' => [ '1' ] ] ),
		'A5 在供應商管理自己停用、不是供應商管理頁、參數不是文字：都不出通知' );

	// ── 沒有存成 ──
	$start( $usual_on );
	Shop::$broken = [ PROVIDER => '0' ];
	$to           = $save( 'payment', [ 'ys_ec_ecpay_enabled' => null ] );
	Shop::$broken = [];
	$check( [ 'page' => PAGE, 'tab' => 'payment', 'settings_error' => 'method_lifecycle_commit_failed_rolled_back' ] === $to && $has_settings_page() && '1' === Shop::$settings[ PROVIDER ],
		'B1 關閉沒有存成、綠界還開著：留在原本的分頁說明', $to );
	$to = $save( 'payment', [], static function (): void { Shop::$settings[ PROVIDER ] = '0'; Shop::$broken = [ PROVIDER => '1' ]; } );
	Shop::$broken = [];
	$check( [ 'page' => 'ys-ec-providers', 'ys_ec_ecpay_error' => 'method_lifecycle_commit_failed_rolled_back' ] === $to && ! $has_settings_page(), 'B2 設定頁已經收起來時沒有存成：回到供應商管理', $to );
	$printed = $notice( $to );
	$check( str_contains( $printed, '綠界設定沒有儲存，綠界目前是停用的。請先在這裡啟用綠界，再到綠界設定頁重新儲存。' ) && ! str_contains( $printed, $saved ) && str_contains( $printed, $toast ? 'data-ysca-operation-feedback="danger"' : 'notice-error' ),
		'B3 供應商管理說明沒有儲存、下一步怎麼做', $printed );
	$start( $usual_on );
	$to = $save( 'payment', [], static function (): void { Shop::$settings[ PROVIDER ] = '0'; ProviderMaintenanceLock::$crashed = true; } );
	$unfinished = '綠界設定沒有存完，綠界目前是停用的。請先在這裡啟用綠界，再到綠界設定頁的「API 設定」重新輸入每一組憑證並儲存。';
	$check( 'ys-ec-providers' === ( $to['page'] ?? '' ) && str_contains( $notice( $to ), $unfinished ),
		'B4 上一次沒有存完：說明要重新輸入憑證', [ $to, $notice( $to ) ] );
	$back = $press( $to );
	$check( '' === $notice( $to ) && isset( $back['ys_ec_ecpay_error'] ) && '' === $notice( $press( $back ) ) && '0' === Shop::$settings[ PROVIDER ], 'B5 綠界啟用之後不再說沒有儲存；在同一頁又按停用，也不會把舊的結果再說一次', [ $back, $notice( $to ) ] );
	$start( $usual_on );
	$to = $save( 'payment', [], static function (): void {
		Shop::$settings = [ PROVIDER => '0', 'ys_ec_ecpay_enabled' => '0' ] + Shop::$settings;
		// 供應商開關寫不進去，先寫好的外掛總開關又復原不了。
		Shop::$broken = [ PROVIDER => '1', 'ys_ec_ecpay_enabled' => '0' ];
	} );
	Shop::$broken = [];
	$printed      = $notice( $to );
	$check( [ 'page' => 'ys-ec-providers', 'ys_ec_ecpay_error' => 'method_lifecycle_rollback_failed' ] === $to && ! $has_settings_page()
		&& str_contains( $printed, $unfinished ) && str_contains( $printed, $toast ? 'data-ysca-operation-feedback="danger"' : 'notice-error' ),
		'B6 這一次存到一半、又復原不了：同樣回到供應商管理，說明沒有存完、要重新輸入憑證', [ $to, $printed ] );

	// ── 只在「金流設置」關掉一種付款方式 ──
	foreach ( [ '存過「金流設置」' => true, '沒存過「金流設置」' => false ] as $label => $listed ) {
		foreach ( $ids as $id ) {
			$start( $ids, $listed );
			$ship   = $shipping();
			$before = [ $front(), $rows() ];
			$closed = $setup( $id, false );
			$page   = $rows();
			$row    = $page[ $id ] ?? null;
			unset( $page[ $id ] );
			$others = $before[1];
			unset( $others[ $id ] );
			$check( $closed && [ true, false ] === array_slice( $row ?? [], 0, 2 ) && $before[1][ $id ][2] === ( $row[2] ?? '' ) && $page == $others, "C1 {$id} 單獨關掉（{$label}）：那一列還在、按得動，說明不變，其他列不變", [ $closed, $row ] );
			$check( [ $without( $before[0][0], $id ), CREDIT === $id ? $before[0][1] : $without( $before[0][1], $id ) ] === $front() && in_array( $id, $before[0][0], true ), "C2 {$id} 關掉後結帳與重新付款只少它一種，前台也拿不到它（信用卡留著退款）", $front() );
			$check( $setup( $id, true ) && $same_set( $before[0][0], $front()[0] ) && $ship === $shipping() && $untouched(), "C3 {$id} 在「金流設置」按回來：結帳又列得出，物流方式不變", $front() );
		}
	}
	$start( $usual_on );
	$setup( CREDIT, false );
	$front();
	$check( 'auto' === Gateways::refund_capability( CREDIT ), 'C4 信用卡關掉之後，先前的訂單照樣能線上退款' );
	$setup( HOSTED, false );
	$no_renewal = static function ( string $name ) use ( $request, $check ): void {
		foreach ( [
			'前台與排程'                   => [ '' ],
			'訂單頁'                       => [ 'ys-ec-orders' ],
			'後台背景請求帶了那一頁的名稱' => [ SETUP, 'admin-ajax.php' ],
			// 網站開了 ALTERNATE_WP_CRON 時，WordPress 在打開那一頁的同一個請求裡、wp_loaded 當中跑排程（續扣也是）；更早的步驟也一樣拿不到。
			'開著那一頁、排程在同一個請求裡跑' => [ SETUP, 'admin.php', 'during' ],
			'開著那一頁、WordPress 還沒載入完' => [ SETUP, 'admin.php', 'before' ],
		] as $label => $where ) {
			$request( ...$where );
			$check( null === Gateways::get( HOSTED ) && false === Gateways::get( CREDIT )?->is_enabled(), "{$name} 站內付關掉後不能再自動續扣：{$label}拿不到，信用卡也不算啟用" );
		}
	};
	$no_renewal( 'C5' );

	// ── 關掉之後又到綠界設定頁儲存 ──
	$start( $usual_on );
	$setup( ATM, false );
	$check( [ CREDIT, HOSTED ] === $ticked(), 'D1 在「金流設置」關掉的方式，綠界設定頁也顯示關', $ticked() );
	$to = $save( 'payment', [ Settings::CREDIT_INSTALLMENT_PERIODS => '12' ] );
	$check( [ 'page' => PAGE, 'tab' => 'payment', 'updated' => '1' ] === $to && '12' === Shop::$settings[ Settings::CREDIT_INSTALLMENT_PERIODS ] && [ CREDIT, HOSTED ] === $front()[0] && [ true, false ] === array_slice( $rows()[ ATM ] ?? [], 0, 2 ),
		'D2 這時在綠界設定頁只改分期期數：關掉的維持關，「金流設置」那一列照樣按得動', [ $to, $front(), $rows()[ ATM ] ?? null ] );
	$check( $setup( ATM, true ) && $same_set( $usual_on, $front()[0] ) && $usual_on === $ticked(), 'D3 再從「金流設置」按回來：結帳與綠界設定頁都是開', [ $front(), $ticked() ] );
	$start( $usual_on, true, [ CHECKOUT => (string) json_encode( $usual_on ) ] );
	foreach ( $usual_on as $id ) {
		$setup( $id, false );
	}
	$check( '[]' === Shop::$settings[ CHECKOUT ] && [] === $ticked(), 'D4 付款方式全部在「金流設置」關掉：綠界設定頁也全部顯示關', $ticked() );
	$save( 'payment' );
	$check( [] === $front()[0] && [ true, true, true ] === array_column( array_intersect_key( $rows(), array_flip( $usual_on ) ), 0 ), 'D5 這時在綠界設定頁直接儲存：不會自己打開，「金流設置」每一列照樣按得動', [ $front(), $rows() ] );

	// ── 在綠界設定頁取消勾選 ──
	foreach ( [ CREDIT, ATM, HOSTED ] as $id ) {
		$start( $usual_on );
		$save( 'payment', [ 'ys_ec_ecpay_' . $alias[ $id ] . '_enabled' => null ] );
		$check( $without( $usual_on, $id ) === $front()[0] && $without( $usual_on, $id ) === $ticked() && [ true, false ] === array_slice( $rows()[ $id ] ?? [], 0, 2 ) && ( HOSTED !== $id || ! in_array( HOSTED, $front()[1], true ) ),
			"E1 {$id} 在綠界設定頁取消勾選：結帳不列，「金流設置」那一列按得動", [ $front(), $ticked(), $rows()[ $id ] ?? null ] );
		$check( $setup( $id, true ) && $same_set( $usual_on, $front()[0] ) && $usual_on === $ticked(), "E2 {$id} 從「金流設置」按回來", $front() );
		$setup( $id, false );
		$save( 'payment', [ 'ys_ec_ecpay_' . $alias[ $id ] . '_enabled' => '1' ] );
		$check( $same_set( $usual_on, $front()[0] ) && $untouched(), "E3 {$id} 改在綠界設定頁勾回來", $front() );
	}
	// 沒存過「金流設置」的商店：3.0.6 起那一頁照方式開關畫，關掉的方式留在那一頁也不會畫成開；更早的版本會，所以連那一列一起收起來。
	if ( version_compare( YS_ECOMMERCE_VERSION, '3.0.6', '<' ) ) {
		$start( $usual_on, false );
		$save( 'payment', [ 'ys_ec_ecpay_atm_enabled' => null, 'ys_ec_ecpay_credit_enabled' => null ] );
		$page = $rows();
		$check( [ HOSTED ] === $front()[0] && ! isset( $page[ ATM ] ) && [ false, LOCKED ] === [ $page[ CREDIT ][0], $page[ CREDIT ][2] ] && ! isset( Shop::$settings[ CHECKOUT ] )
			&& [ '0', '0', '1' ] === array_map( static fn ( string $id ): string => Shop::$settings[ $flags[ $alias[ $id ] ] ], [ CREDIT, ATM, HOSTED ] ),
			'E4 沒存過「金流設置」、' . YS_ECOMMERCE_VERSION . ' 的商店在綠界設定頁取消勾選：照舊，那一列收起來，到綠界設定頁勾回來', $page );
	} else {
		foreach ( $usual_on as $id ) {
			$start( $usual_on, false );
			$save( 'payment' );
			$ship   = $shipping();
			$others = array_diff_key( $rows(), [ $id => true ] );
			$save( 'payment', [ 'ys_ec_ecpay_' . $alias[ $id ] . '_enabled' => null ] );
			$page = $rows();
			$check( [ true, true, USUAL ] === [ $page[ $id ][0] ?? null, $page[ $id ][1] ?? null, CREDIT === $id ? $page[ $id ][2] : USUAL ] && false === $drawn( $id ) && $others === array_diff_key( $page, [ $id => true ] )
				&& [ true, true ] === array_map( $drawn, $without( $usual_on, $id ) ), "E4 沒存過「金流設置」，{$id} 在綠界設定頁取消勾選：「金流設置」那一列還在、按得動、畫成關，其他列不變", $page );
			$check( $without( $usual_on, $id ) === $front()[0] && ( CREDIT === $id || ! in_array( $id, $front()[1], true ) ) && $without( $usual_on, $id ) === $ticked()
				&& ! isset( Shop::$settings[ CHECKOUT ] ) && $ship === $shipping() && $untouched(), "E5 {$id}：結帳與重新付款沒有它，綠界設定頁沒有勾；結帳清單照舊沒有寫出來，物流與別家不變", [ $front(), $ticked(), Shop::$settings[ CHECKOUT ] ?? null, $ship, $shipping(), $state()['bank_transfer'] ?? null ] );
			$save( 'payment', [ Settings::CREDIT_INSTALLMENT_PERIODS => '12' ] );
			$check( $without( $usual_on, $id ) === $front()[0] && true === ( $rows()[ $id ][0] ?? null ) && '12' === Shop::$settings[ Settings::CREDIT_INSTALLMENT_PERIODS ], "E6 {$id}：這時在綠界設定頁只改分期期數，關掉的維持關、那一列照樣按得動", $front() );
			$resave();
			$check( $without( $usual_on, $id ) === $front()[0] && $without( $usual_on, $id ) === $ticked() && false === $drawn( $id ), "E7 {$id}：在「金流設置」什麼都不動就儲存，不會自己打開", [ $front(), $ticked() ] );
			$check( $setup( $id, true ) && $same_set( $usual_on, $front()[0] ) && $usual_on === $ticked() && true === $drawn( $id ), "E8 {$id}：再從「金流設置」打開，結帳列得出，綠界設定頁也變成已勾", [ $front(), $ticked() ] );
			$start( $usual_on, false );
			$save( 'payment', [ 'ys_ec_ecpay_' . $alias[ $id ] . '_enabled' => null ] );
			$check( $setup( $id, true ) && $same_set( $usual_on, $front()[0] ) && $usual_on === $ticked(), "E9 {$id}：第一次用「金流設置」就直接打開它，結帳列得出", $front() );
		}
		$start( $usual_on, false );
		$save( 'payment', [ 'ys_ec_ecpay_ecpg_credit_enabled' => null, 'ys_ec_ecpay_credit_enabled' => null ] );
		$no_renewal( 'E10' );
		$start( $usual_on, false );
		$save( 'payment', array_fill_keys( array_map( static fn ( string $id ): string => 'ys_ec_ecpay_' . $alias[ $id ] . '_enabled', $usual_on ), null ) );
		$save( 'payment' );
		$check( [] === $front()[0] && [] === $ticked() && [ true, true, true ] === array_column( array_intersect_key( $rows(), array_flip( $usual_on ) ), 0 ), 'E11 全部取消勾選後又按一次儲存：不會自己打開，每一列都按得動', [ $front(), $rows() ] );
		$start( [ CREDIT, ATM ], false );
		$save( 'payment', [ 'ys_ec_ecpay_atm_enabled' => null ] );
		$check( [ CREDIT, ATM ] === array_keys( $rows() ), 'E12 從來沒開過的方式（站內付）不多出一列', $rows() );
	}

	// ── 更新前後結帳要一樣 ──
	$start( [ ATM ] );
	$page = $rows();
	$check( [ ATM ] === $front()[0] && [ CREDIT, ATM ] === array_keys( $page ) && [ false, false, LOCKED ] === $page[ CREDIT ], 'F1 沒在綠界設定頁開過的方式：「金流設置」不多出來，信用卡那一列鎖著並寫只用來退款', $page );
	foreach ( [ '存過' => true, '沒存過' => false ] as $label => $listed ) {
		$start( $ids, $listed );
		foreach ( $flags as $flag ) {
			unset( Shop::$settings[ $flag ] );
		}
		$check( [] === $front()[0] && [] === $ticked() && [ false ] === array_values( array_unique( array_column( $rows(), 0 ) ) ), "F2 只從供應商管理啟用過、還沒存過綠界的「金流方式」（{$label}「金流設置」）：更新後不會突然全部出現在結帳", [ $front(), $rows() ] );
	}
	$start( $usual_on );
	$setup( ATM, false );
	Shop::$settings['ys_ec_ecpay_payment_hash_key'] = '';
	$check( [ CREDIT, HOSTED ] === array_keys( $rows() ) && [] === $front()[0], 'F3 沒有付款憑證的商店：關掉的方式不多出一列', $rows() );

	echo "v119 close and reopen ECPay PASS={$pass} FAIL={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
