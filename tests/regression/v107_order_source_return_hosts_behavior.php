<?php
declare(strict_types=1);

/**
 * 訂單來源的回跳網域：核心 3.0.6 起用 `ys_ec_order_source_return_hosts` 收集「顧客付款或選門市後導回本站時，
 * 不當成訂單來源」的主機。綠界宣告主網域 `ecpay.com.tw`（子網域一起算）：付款頁、超商門市地圖，以及站內付 2.0
 * 的 3D 驗證頁（主機綠界沒有固定，外掛只放行 `.ecpay.com.tw` 底下的網址）都在這個網域底下。
 * 核心在 init 優先順序 20 整理清單，所以要在 plugins_loaded 掛上；核心沒有這個 filter 時沒有作用。
 * 掛法與藍新、街口、TapPay 相同：`Plugin::init()` 直接 `add_filter( …, [ 類別::class, 'declare_hosts' ] )`，類別等核心套用時才載入。
 *
 * Run: php tests/regression/v107_order_source_return_hosts_behavior.php
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	$GLOBALS['v107_filters'] = [];

	function add_filter( string $tag, $cb = null, int $priority = 10, int $args = 1 ): bool {
		$GLOBALS['v107_filters'][] = [ $tag, $cb, $priority, $args ];
		return true;
	}

	$root  = dirname( __DIR__, 2 );
	$pass  = 0;
	$fail  = 0;
	$check = static function ( string $label, bool $ok, mixed $context = null ) use ( &$pass, &$fail ): void {
		if ( $ok ) {
			++$pass;
			echo "PASS {$label}\n";
			return;
		}
		++$fail;
		echo "FAIL {$label} -- " . json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
	};

	$class = 'YangSheep\\YSCartEcpay\\Support\\OrderSourceReturnHosts';
	$file  = $root . '/src/Support/OrderSourceReturnHosts.php';

	// 外掛的類別照 PSR-4 自動載入，並記下載入了哪些類別：宣告類別要等核心真的套用 filter 時才載入。
	$GLOBALS['v107_loaded'] = [];
	spl_autoload_register( static function ( string $name ) use ( $root ): void {
		$prefix = 'YangSheep\\YSCartEcpay\\';
		if ( ! str_starts_with( $name, $prefix ) ) {
			return;
		}
		$GLOBALS['v107_loaded'][] = $name;
		$path = $root . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	} );

	// 掛上的那一行在 Plugin::init()（plugins_loaded 30）：取出來在同一個命名空間執行（init() 其他註冊要整套核心，這裡不跑）。
	$plugin = (string) file_get_contents( $root . '/src/Plugin.php' );
	$main   = (string) file_get_contents( $root . '/ys-cart-ecpay.php' );
	$init   = preg_match( '~public function init\(\): void \{(.*?)\n\t\}~s', $plugin, $body ) ? $body[1] : '';
	$lines  = preg_match_all( "~add_filter\\(\\s*'ys_ec_order_source_return_hosts'[^;]*;~", $init, $found ) ? $found[0] : [];
	if ( 1 === count( $lines ) ) {
		eval( 'namespace YangSheep\\YSCartEcpay; ' . $lines[0] );
	}
	$hooked = array_values( array_filter( $GLOBALS['v107_filters'], static fn( array $f ): bool => 'ys_ec_order_source_return_hosts' === $f[0] ) );
	$check( 'R1 Plugin::init() 掛一個 ys_ec_order_source_return_hosts：[ OrderSourceReturnHosts::class, \'declare_hosts\' ]，優先順序 10',
		1 === count( $lines ) && 1 === count( $hooked ) && [ $class, 'declare_hosts' ] === $hooked[0][1] && 10 === $hooked[0][2], [ 'lines' => $lines, 'hooked' => $hooked ] );
	$check( 'R1b 掛上時還沒載入宣告類別（核心套用 filter 時才載入；核心沒有這個 filter 就不載入）',
		1 === count( $hooked ) && ! class_exists( $class, false ) && ! in_array( $class, $GLOBALS['v107_loaded'], true ), $GLOBALS['v107_loaded'] );
	$check( 'R1c Plugin.php 只用 OrderSourceReturnHosts::class 指名這個類別（沒有別的地方先載入它）',
		substr_count( $plugin, 'OrderSourceReturnHosts' ) === substr_count( $plugin, 'Support\\OrderSourceReturnHosts::class' ) && 1 === substr_count( $plugin, 'Support\\OrderSourceReturnHosts::class' ), null );

	$builtin = [ 'payuni.com.tw', 'shoplinepayments.com' ];
	$out     = 1 === count( $hooked ) && is_callable( $hooked[0][1] ) ? ( $hooked[0][1] )( $builtin ) : null;
	if ( ! class_exists( $class ) ) {
		$check( 'R2 宣告回跳網域的類別存在', false, $file );
	} else {
		$check( 'R1d 類別只有 declare_hosts()，沒有另外的 register()', ! method_exists( $class, 'register' ), get_class_methods( $class ) );
		require_once $root . '/src/Ecpg/EcpgClient.php';
		$check( 'R2 核心內建的保留，後面加上 ecpay.com.tw，只加這一筆', [ 'payuni.com.tw', 'shoplinepayments.com', 'ecpay.com.tw' ] === $out, $out );
		$check( 'R3 傳進來的不是陣列：原樣交回', 'not-a-list' === $class::declare_hosts( 'not-a-list' ) );

		// 顧客瀏覽器實際會到的綠界主機：付款頁（AioCheckOut）、超商門市地圖，以及站內付 3D 驗證頁的放行字尾。
		$browser = [];
		foreach ( [ 'src/Support/Settings.php', 'src/Payment/EcpayPaymentClient.php', 'src/Support/ExactSettingsReader.php' ] as $path ) {
			$source = (string) file_get_contents( $root . '/' . $path );
			preg_match_all( '~https://([a-z0-9.-]+)/Cashier/AioCheckOut/~', $source, $m );
			preg_match_all( "~'https://(logistics(?:-stage)?\\.ecpay\\.com\\.tw)'~", $source, $n );
			$browser = array_merge( $browser, $m[1], $n[1] );
		}
		$browser   = array_values( array_unique( $browser ) );
		$three_d   = \YangSheep\YSCartEcpay\Ecpg\EcpgClient::THREE_D_HOST_SUFFIX;
		$covers    = static function ( string $host ) use ( $out ): bool {
			foreach ( is_array( $out ) ? $out : [] as $declared ) {
				if ( $host === $declared || str_ends_with( $host, '.' . $declared ) ) {
					return true;
				}
			}
			return false;
		};
		$uncovered = array_values( array_filter( $browser, static fn( string $h ): bool => ! $covers( $h ) ) );
		$check(
			'R4 付款頁與門市地圖的主機（payment、payment-stage、logistics、logistics-stage）和 3D 驗證頁的放行字尾都在宣告的網域底下',
			4 === count( $browser ) && [] === $uncovered && $covers( 'x' . $three_d ) && '.ecpay.com.tw' === $three_d,
			[ 'browser' => $browser, 'uncovered' => $uncovered, 'three_d' => $three_d ]
		);
	}

	// 掛上的時間：Plugin::init() 在 plugins_loaded（優先順序 30）執行，早於 init 20。
	$check(
		'R5 掛上的那一行在 Plugin::init() 裡，init() 由 plugins_loaded 呼叫',
		1 === count( $lines ) && 1 === preg_match( "~add_action\\(\\s*'plugins_loaded',.*?Plugin::instance\\(\\)->init\\(\\);~s", $main ),
		null
	);

	echo "v107_order_source_return_hosts: {$pass} PASS / {$fail} FAIL\n";
	exit( 0 === $fail ? 0 : 1 );
}
