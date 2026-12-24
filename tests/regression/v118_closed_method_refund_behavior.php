<?php
/**
 * 關掉綠界信用卡或整個綠界金流之後：關掉以前收的款還能線上退款，結帳不列關掉的方式，會自動續扣的站內付不登記。
 *
 * 真的：核心的 YSGatewayRegistry（登記、結帳清單、退款能力）與 YSProviderLifecycleState；本外掛的 Plugin、型錄、閘道、Settings。
 * 替身：設定值、加解密、限制規則、WordPress 函式。不連線、不開資料庫。需要環境變數 YS_CORE_SOURCE_ROOT。
 *
 * Run: php -n -d sys_temp_dir=<暫存目錄> tests/regression/v118_closed_method_refund_behavior.php
 */
declare(strict_types=1);

namespace {
	$core  = getenv( 'YS_CORE_SOURCE_ROOT' );
	$addon = dirname( __DIR__, 2 );
	if ( ! is_string( $core ) || ! is_file( $core . '/src/Gateways/YSGatewayRegistry.php' ) ) {
		fwrite( STDERR, "HARNESS YS_CORE_SOURCE_ROOT must name a Core source tree\n" );
		exit( 2 );
	}
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	define( 'YS_ECOMMERCE_VERSION', '3.0.5' );
	define( 'YS_CART_ECPAY_DIR', $addon . '/' );
	define( 'YS_CART_ECPAY_VERSION', 'test' );
	define( 'YS_CART_ECPAY_BASENAME', 'ys-cart-ecpay/ys-cart-ecpay.php' );
	$GLOBALS['v118_settings'] = [];
	$GLOBALS['v118_hooks']    = [];
	function sanitize_key( mixed $value ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
	function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
	function __( string $text, string $domain = '' ): string { unset( $domain ); return $text; }
	function get_option( string $key, mixed $default = false ): mixed { return $GLOBALS['v118_settings'][ $key ] ?? $default; }
	function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool { unset( $priority, $args ); $GLOBALS['v118_hooks'][ $hook ][] = $callback; return true; }
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		foreach ( $GLOBALS['v118_hooks'][ $hook ] ?? [] as $callback ) { $value = $callback( $value, ...$args ); }
		return $value;
	}
	function do_action( string $hook, mixed ...$args ): void { foreach ( $GLOBALS['v118_hooks'][ $hook ] ?? [] as $callback ) { $callback( ...$args ); } }
	spl_autoload_register( static function ( string $class ) use ( $core, $addon ): void {
		foreach ( [ 'YangSheep\\Ecommerce\\' => $core, 'YangSheep\\YSCartEcpay\\' => $addon ] as $prefix => $root ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) { require_once $file; }
		}
	} );
}

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		private static ?self $instance = null;
		public static function get_instance(): self { return self::$instance ??= new self(); }
		public function get_setting( string $key, mixed $default = null ): mixed { return $GLOBALS['v118_settings'][ $key ] ?? $default; }
		public function forget_setting( string $key ): void { unset( $key ); }
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSCrypto { public static function decrypt_from_storage( string $value ): string { return $value; } }
}

namespace YangSheep\Ecommerce\Handlers {
	final class YSRestrictionEngine { public static function is_available( mixed ...$args ): bool { unset( $args ); return true; } }
}

namespace {
	use YangSheep\Ecommerce\Gateways\YSGatewayRegistry;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentCatalog;
	use YangSheep\YSCartEcpay\Plugin;

	const V118_CREDIT = 'ys_ec_ecpay_credit';
	const V118_ATM    = 'ys_ec_ecpay_atm';
	const V118_ECPG   = 'ys_ec_ecpay_ecpg_credit';

	add_filter( 'ys_ec_provider_manifests', [ Plugin::instance(), 'register_manifest' ] );
	add_filter( 'ys_ec_register_gateways', [ Plugin::instance(), 'register_gateways' ] );
	$keys     = array_flip( EcpayPaymentCatalog::id_to_alias() );
	$settings = static function ( array $on, bool $provider = true, bool $refund = true, bool $credentials = true ) use ( $keys ): array {
		$values = [
			'ys_provider_ys_ecpay_enabled' => $provider ? '1' : '0', 'ys_ec_ecpay_enabled' => $provider ? '1' : '0', 'ys_capability_ys_ecpay_payment_enabled' => '1',
			'ys_methods_payment_state' => (string) json_encode( array_map( static fn ( string $id ): array => [ 'enabled' => in_array( $id, $on, true ) ? '1' : '0' ], array_combine( [ V118_CREDIT, V118_ATM, V118_ECPG ], [ V118_CREDIT, V118_ATM, V118_ECPG ] ) ) ),
		];
		foreach ( EcpayPaymentCatalog::enabled_option_by_alias() as $alias => $option ) { $values[ $option ] = in_array( $keys[ $alias ] ?? '', $on, true ) ? '1' : '0'; }
		if ( $refund ) { $values['ys_ec_ecpay_auto_refund_enabled'] = '1'; }
		if ( $credentials ) { $values += [ 'ys_ec_ecpay_payment_merchant_id' => 'SHOP', 'ys_ec_ecpay_payment_hash_key' => 'key', 'ys_ec_ecpay_payment_hash_iv' => 'iv', 'ys_ec_ecpay_payment_test_mode' => '0' ]; }
		return $values;
	};
	$usual   = '使用綠界 ECPay AIO 金流付款。';
	$off_one = '這個付款方式已關閉，只用來處理先前訂單的退款。';
	$off_all = '供應商已關閉，只用來處理先前訂單的退款。';
	$all     = [ V118_CREDIT, V118_ATM, V118_ECPG ];
	// 情境 → 設定、登記的閘道、結帳列出的方式、信用卡訂單的退款能力、後台那一列的說明。
	$cells = [
		'everything on'                                     => [ $settings( $all ), $all, $all, 'auto', $usual ],
		'credit card and hosted card switched off'          => [ $settings( [ V118_ATM ] ), [ V118_CREDIT, V118_ATM ], [ V118_ATM ], 'auto', $off_one ],
		'the provider switched off'                         => [ $settings( $all, false ), [ V118_CREDIT ], [], 'auto', $off_all ],
		'the provider switched off, online refunds not on'  => [ $settings( $all, false, false ), [], [], 'missing', null ],
		'the provider switched off, credentials removed'    => [ $settings( $all, false, true, false ), [], [], 'missing', null ],
		'credit card on, credentials removed'               => [ $settings( $all, true, true, false ), $all, [], 'auto', $usual ],
	];
	$pass = 0;
	$fail = 0;
	foreach ( $cells as $name => [ $values, $registered, $checkout, $refund, $description ] ) {
		$GLOBALS['v118_settings'] = $values;
		( new ReflectionProperty( YSGatewayRegistry::class, 'gateways' ) )->setValue( null, [] );
		( new ReflectionProperty( YSGatewayRegistry::class, 'third_party_loaded' ) )->setValue( null, false );
		$got = [
			array_keys( YSGatewayRegistry::get_all() ),
			array_keys( YSGatewayRegistry::get_available( [ 'order_total' => 500.0, 'total' => 500.0, 'billing_country' => 'TW', 'cart_items' => [] ] ) ),
			YSGatewayRegistry::refund_capability( V118_CREDIT ),
			YSGatewayRegistry::get( V118_CREDIT )?->get_description(),
		];
		sort( $got[1] );
		sort( $checkout );
		$ok = [ $registered, $checkout, $refund, $description ] === $got;
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok ? '' : ' ' . json_encode( $got, JSON_UNESCAPED_UNICODE ) ) . "\n";
	}
	echo "v118 closed ECPay method refunds PASS={$pass} FAIL={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
