<?php
/**
 * v074 — 綠界付款通知路由與對帳器不綁付款方式開關（D-0822，裁定「ECPay 通知路由解綁」）。
 *
 * 店家關掉某個（或全部）付款方式之後，之前用那個方式下的單仍會收到綠界的付款通知、取號通知、站內付回呼，收尾排程
 * 也要能對帳。0.5.13 以前這些路由與對帳器綁「有沒有任何付款方式開著」（站內付回呼綁站內付方式），方式全關時路由不存在，
 * 綠界通知打到 404、舊單永遠停在待付款。本檔對著 production Plugin::register_public_routes()、
 * register_payment_reconcilers()、register_gateways() 與 EcpgPaymentController 的路由拆分驗證：
 *
 *   (a) 方式全關、憑證已設：AIO 三條通知路由（notify、payment-info、return）、站內付兩條回呼路由（return、result）、
 *       兩個對帳器都註冊；舊單通知能入帳（handler 層的入帳見 v024 的 route-off 格）。
 *   (b) 憑證未設：上面全部不註冊（沒有憑證就驗不了簽章、查不了單）。
 *   (c) 簽章錯誤：v024 的 route-off-invalid-cmv 格（handler 照舊擋）。
 *   (d) 方式全關不准建新單：閘道不註冊、站內付付款頁與建立付款的四條路（pay、token、confirm、charge-saved）不註冊。
 *       例外：能從本站線上退款的一般綠界信用卡照樣註冊，關掉以前收的款才退得了（結帳用付款方式清單擋，不會列出來）；
 *       站內付會自動續扣，關掉後不註冊。
 *   (e) 重送冪等：v024 的 route-off-replay 格。
 *   另外：provider 關閉、核心 lifecycle 把 provider／capability／method 全關時照樣註冊（只看外掛有在跑與憑證）；
 *   站內付核心能力不足時，站內付回呼照舊不註冊（站內付本來就不能用）。
 *
 * 子程序載入真的 Plugin.php，周邊以替身提供；期望值全部手寫。
 *
 * Run: php tests/regression/v074_payment_notify_route_ungate.php
 */

declare(strict_types=1);

namespace {
	$v074_case = isset( $argv[1] ) && '--case' === $argv[1] ? (string) ( $argv[2] ?? '' ) : '';
	define( 'ABSPATH', __DIR__ );
	define( 'YS_CART_ECPAY_DIR', str_replace( '\\', '/', dirname( __DIR__, 2 ) ) . '/' );
	define( 'YS_CART_ECPAY_VERSION', 'test' );
	define( 'YS_CART_ECPAY_BASENAME', 'ys-cart-ecpay/ys-cart-ecpay.php' );
	define( 'YS_ECOMMERCE_VERSION', '2.67.11' );

	/** 每個情境的開關：provider（Settings::enabled）、methods（Settings::gateway_enabled）、credentials、ecpg_caps、lifecycle。 */
	$GLOBALS['v074'] = match ( $v074_case ) {
		'methods-off-creds'    => [ 'provider' => true, 'methods' => false, 'credentials' => true, 'ecpg_caps' => true, 'lifecycle' => false ],
		'methods-off-no-creds' => [ 'provider' => true, 'methods' => false, 'credentials' => false, 'ecpg_caps' => true, 'lifecycle' => false ],
		'methods-on-no-creds'  => [ 'provider' => true, 'methods' => true, 'credentials' => false, 'ecpg_caps' => true, 'lifecycle' => false ],
		'methods-on-creds'     => [ 'provider' => true, 'methods' => true, 'credentials' => true, 'ecpg_caps' => true, 'lifecycle' => false ],
		'provider-off-creds'   => [ 'provider' => false, 'methods' => false, 'credentials' => true, 'ecpg_caps' => true, 'lifecycle' => false ],
		'lifecycle-off-creds'  => [ 'provider' => true, 'methods' => true, 'credentials' => true, 'ecpg_caps' => true, 'lifecycle' => true ],
		'methods-off-refund'   => [ 'provider' => true, 'methods' => false, 'credentials' => true, 'ecpg_caps' => true, 'lifecycle' => false, 'refund' => true ],
		'provider-off-refund'  => [ 'provider' => false, 'methods' => false, 'credentials' => true, 'ecpg_caps' => true, 'lifecycle' => false, 'refund' => true ],
		'refund-no-creds'      => [ 'provider' => true, 'methods' => false, 'credentials' => false, 'ecpg_caps' => true, 'lifecycle' => false, 'refund' => true ],
		'ecpg-caps-missing'    => [ 'provider' => true, 'methods' => false, 'credentials' => true, 'ecpg_caps' => false, 'lifecycle' => false ],
		default                => [ 'provider' => true, 'methods' => false, 'credentials' => true, 'ecpg_caps' => true, 'lifecycle' => false ],
	};
	$GLOBALS['v074_routes'] = [];

	function register_rest_route( string $namespace, string $route, array $args = [] ): bool {
		$GLOBALS['v074_routes'][] = $namespace . $route;
		return true;
	}
}

namespace YangSheep\Ecommerce\Gateways {
	final class YSGatewayRegistry {
		public static array $registered = [];
		public static function register( object $gateway ): void { self::$registered[] = get_class( $gateway ); }
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	interface YSPaymentReconcilerInterface {}
}

namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		public static function enabled(): bool { return (bool) $GLOBALS['v074']['provider']; }
		public static function gateway_enabled( string $alias ): bool { unset( $alias ); return (bool) $GLOBALS['v074']['methods']; }
		public static function has_payment_credentials(): bool { return (bool) $GLOBALS['v074']['credentials']; }
		/** O-2：物流通知路由只在任一物流憑證已設時註冊；本檔只看付款，物流憑證一律未設（子程序不載物流控制器）。 */
		public static function has_any_logistics_credentials(): bool { return false; }
	}
	final class ShippingMethodOperability {
		public static function has_operable_method(): bool { return false; }
		public static function is_operable( string $method_id ): bool { unset( $method_id ); return false; }
	}
}

namespace YangSheep\YSCartEcpay\Payment {
	/** refund＝兩個付款方式都說自己能線上退款（真的站內付不能；這裡放寬，證明關掉後不註冊靠的不只是退款能力）。 */
	abstract class EcpayGatewayBase {
		public function supports_gateway_refund(): bool { return (bool) ( $GLOBALS['v074']['refund'] ?? false ); }
	}
	final class V074AioGateway extends EcpayGatewayBase {}
	final class V074EcpgGateway extends EcpayGatewayBase {}
	final class EcpayPaymentCatalog {
		public static function all(): array {
			return [
				'ys_ec_ecpay_credit'      => [ 'class' => V074AioGateway::class ],
				'ys_ec_ecpay_ecpg_credit' => [ 'class' => V074EcpgGateway::class ],
			];
		}
		public static function id_to_alias(): array {
			return [ 'ys_ec_ecpay_credit' => 'credit', 'ys_ec_ecpay_ecpg_credit' => 'ecpg_credit' ];
		}
		/** manifest.php 用（lifecycle 情境會讀 manifest）。 */
		public static function manifest_methods(): array { return []; }
	}
	final class EcpgPaymentReconciler implements \YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface {}
	final class EcpayPaymentReconciler implements \YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface {}
}

namespace YangSheep\YSCartEcpay\Shipping\Ecpay {
	/** manifest.php 用（lifecycle 情境會讀 manifest）。 */
	final class EcpayShippingCatalog {
		public static function manifest_methods(): array { return []; }
		public static function temperature_layer_mapping_capability(): array { return []; }
	}
}

namespace YangSheep\YSCartEcpay\Ecpg {
	final class EcpgOrderContext {
		public const GATEWAY_ID = 'ys_ec_ecpay_ecpg_credit';
	}
}

namespace {
	if ( '--case' === ( $argv[1] ?? '' ) && 'route-split' === $v074_case ) {
		// 真的 EcpgPaymentController：付款頁與建立付款四條、回呼兩條分開註冊。
		require dirname( __DIR__, 2 ) . '/src/Api/EcpgPaymentController.php';
		$controller = \YangSheep\YSCartEcpay\Api\EcpgPaymentController::class;
		$GLOBALS['v074_routes'] = [];
		if ( method_exists( $controller, 'register_checkout_routes' ) ) {
			$controller::register_checkout_routes();
		}
		$checkout = $GLOBALS['v074_routes'];
		$GLOBALS['v074_routes'] = [];
		if ( method_exists( $controller, 'register_callback_routes' ) ) {
			$controller::register_callback_routes();
		}
		$callbacks = $GLOBALS['v074_routes'];
		echo json_encode( [ 'checkout' => $checkout, 'callbacks' => $callbacks, 'legacy_register_routes' => method_exists( $controller, 'register_routes' ) ], JSON_UNESCAPED_SLASHES );
		exit;
	}

	if ( '--case' === ( $argv[1] ?? '' ) ) {
		eval( 'namespace YangSheep\\Ecommerce\\Services\\Payment; final class YSPaymentEffects { public static function enroll(...$a): bool { return true; } public static function run(...$a): array { return []; } public static function receipt_id(...$a): string { return "receipt"; } public static function receipt(...$a): array { return []; } }' );
		if ( $GLOBALS['v074']['ecpg_caps'] ) {
			eval( 'namespace YangSheep\\Ecommerce\\Models; final class YSSubscription { public static function bind_initial_order_card(int $o,int $c,int $u,string $g,int $card): bool { return true; } }' );
		} else {
			eval( 'namespace YangSheep\\Ecommerce\\Models; final class YSSubscription {}' );
		}
		if ( $GLOBALS['v074']['lifecycle'] ) {
			// 新核心的 provider lifecycle：provider、capability、每個方式全部關閉。
			eval( 'namespace YangSheep\\Ecommerce\\Core\\Provider; final class YSProviderLifecycleState { public static function is_provider_enabled(...$a): bool { return false; } public static function is_capability_enabled(...$a): bool { return false; } public static function is_method_enabled(...$a): bool { return false; } }' );
		}
		eval( 'namespace YangSheep\\YSCartEcpay\\Api; final class EcpayPaymentController { public static int $registrations = 0; public static function register_routes(): void { ++self::$registrations; } }' );
		eval( 'namespace YangSheep\\YSCartEcpay\\Api; final class EcpgPaymentController { public static int $checkout = 0; public static int $callbacks = 0; public static int $legacy = 0; public static function register_checkout_routes(): void { ++self::$checkout; } public static function register_callback_routes(): void { ++self::$callbacks; } public static function register_routes(): void { ++self::$legacy; } }' );

		require dirname( __DIR__, 2 ) . '/src/Plugin.php';
		$registry = new class() {
			public array $registered = [];
			public function register( object $reconciler ): void { $this->registered[] = get_class( $reconciler ); }
		};
		$plugin = \YangSheep\YSCartEcpay\Plugin::instance();
		$plugin->register_gateways();
		$plugin->register_public_routes();
		$plugin->register_payment_reconcilers( $registry );
		echo json_encode( [
			'gateways'      => \YangSheep\Ecommerce\Gateways\YSGatewayRegistry::$registered,
			'aio_routes'    => \YangSheep\YSCartEcpay\Api\EcpayPaymentController::$registrations,
			'ecpg_checkout' => \YangSheep\YSCartEcpay\Api\EcpgPaymentController::$checkout,
			'ecpg_callbacks' => \YangSheep\YSCartEcpay\Api\EcpgPaymentController::$callbacks,
			'ecpg_legacy'   => \YangSheep\YSCartEcpay\Api\EcpgPaymentController::$legacy,
			'reconcilers'   => $registry->registered,
		], JSON_UNESCAPED_SLASHES );
		exit;
	}

	$run = static function ( string $scenario ): array {
		$process = proc_open( [ PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=' . E_ALL, __FILE__, '--case', $scenario ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		if ( ! is_resource( $process ) ) { throw new RuntimeException( 'cannot start child process' ); }
		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit    = proc_close( $process );
		$decoded = json_decode( $stdout, true );
		return [ 'exit' => $exit, 'stderr' => substr( $stderr, 0, 400 ), 'stdout' => is_array( $decoded ) ? '' : substr( $stdout, 0, 400 ), 'result' => is_array( $decoded ) ? $decoded : [] ];
	};

	$pass  = 0;
	$fail  = 0;
	$check = static function ( string $label, bool $ok, array $context ) use ( &$pass, &$fail ): void {
		if ( $ok ) { ++$pass; echo "  PASS  {$label}\n"; return; }
		++$fail; echo "  FAIL  {$label} -- " . json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
	};
	$aio         = \YangSheep\YSCartEcpay\Payment\V074AioGateway::class;
	$ecpg        = \YangSheep\YSCartEcpay\Payment\V074EcpgGateway::class;
	$reconcilers = [ \YangSheep\YSCartEcpay\Payment\EcpgPaymentReconciler::class, \YangSheep\YSCartEcpay\Payment\EcpayPaymentReconciler::class ];
	$shape       = static function ( array $res, array $gateways, int $aio_routes, int $checkout, int $callbacks, array $expected_reconcilers ): bool {
		return 0 === $res['exit'] && '' === $res['stderr'] && '' === $res['stdout']
			&& $gateways === ( $res['result']['gateways'] ?? null )
			&& $aio_routes === ( $res['result']['aio_routes'] ?? null )
			&& $checkout === ( $res['result']['ecpg_checkout'] ?? null )
			&& $callbacks === ( $res['result']['ecpg_callbacks'] ?? null )
			&& 0 === ( $res['result']['ecpg_legacy'] ?? null )
			&& $expected_reconcilers === ( $res['result']['reconcilers'] ?? null );
	};

	echo "## v074 ECPay payment notify routes ignore method toggles (D-0822)\n";

	$res = $run( 'methods-off-creds' );
	$check( '(a)(d) every payment method off, credentials saved → AIO notify routes, ECPG callback routes and both reconcilers register; no gateway, no ECPG pay/token/confirm/charge-saved routes', $shape( $res, [], 1, 0, 1, $reconcilers ), $res );

	$res = $run( 'methods-off-no-creds' );
	$check( '(b) every payment method off, credentials not saved → no notify route, no callback route, no reconciler', $shape( $res, [], 0, 0, 0, [] ), $res );

	$res = $run( 'methods-on-no-creds' );
	$check( '(b) methods on but credentials not saved → no notify/callback route, no reconciler; gateways and ECPG checkout routes follow the method toggles as before', $shape( $res, [ $aio, $ecpg ], 0, 1, 0, [] ), $res );

	$res = $run( 'methods-on-creds' );
	$check( 'methods on, credentials saved → everything registers (gateways, AIO routes, ECPG checkout and callback routes, reconcilers)', $shape( $res, [ $aio, $ecpg ], 1, 1, 1, $reconcilers ), $res );

	$res = $run( 'provider-off-creds' );
	$check( 'provider switched off (legacy Settings::enabled), credentials saved → notify/callback routes and reconcilers still register; no gateway', $shape( $res, [], 1, 0, 1, $reconcilers ), $res );

	foreach ( [ 'methods-off-refund' => 'every payment method off', 'provider-off-refund' => 'provider switched off' ] as $scenario => $label ) {
		$res = $run( $scenario );
		$check( "(d) {$label}, credit card can refund online, credentials saved → only the credit gateway registers (refunds of earlier orders), ECPG gateway and checkout routes stay off", $shape( $res, [ $aio ], 1, 0, 1, $reconcilers ), $res );
	}

	$res = $run( 'refund-no-creds' );
	$check( '(d) every payment method off, credit card can refund online but credentials not saved → no gateway', $shape( $res, [], 0, 0, 0, [] ), $res );

	$res = $run( 'lifecycle-off-creds' );
	$check( 'Core provider lifecycle with provider, payment capability and every method off, credentials saved → notify/callback routes and reconcilers still register; no gateway, no ECPG checkout route', $shape( $res, [], 1, 0, 1, $reconcilers ), $res );

	$res = $run( 'ecpg-caps-missing' );
	$check( 'Core without the ECPG receipt/binder APIs, credentials saved → AIO notify routes and reconcilers register, ECPG callback routes stay unregistered', $shape( $res, [], 1, 0, 0, $reconcilers ), $res );

	$res      = $run( 'route-split' );
	$checkout = [ 'ys-ecommerce/v1/ecpay/ecpg/pay', 'ys-ecommerce/v1/ecpay/ecpg/token', 'ys-ecommerce/v1/ecpay/ecpg/confirm', 'ys-ecommerce/v1/ecpay/ecpg/charge-saved' ];
	$callback = [ 'ys-ecommerce/v1/ecpay/ecpg/return', 'ys-ecommerce/v1/ecpay/ecpg/result' ];
	$check(
		'EcpgPaymentController registers the four checkout routes and the two callback routes separately (no combined register_routes left)',
		0 === $res['exit'] && '' === $res['stderr'] && $checkout === ( $res['result']['checkout'] ?? null ) && $callback === ( $res['result']['callbacks'] ?? null ) && false === ( $res['result']['legacy_register_routes'] ?? null ),
		$res
	);

	echo "\nv074: {$pass} PASS / {$fail} FAIL\n";
	exit( $fail > 0 || 0 === $pass ? 1 : 0 );
}
