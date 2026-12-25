<?php
/**
 * 查單時由哪一家回答，只看訂單目前的付款方式。
 *
 * 訂單先用綠界、後來改用別家付款時，付款明細最上層可能還留著綠界的編號（改用別家的當時，外掛是 0.5.9 以前或停用中）。
 * YS CART 依登記順序問第一個說「是我」的外掛；這種訂單綠界不能再說是。
 * 兩個付款方式欄位都空的舊訂單沒有別的依據，照舊看付款明細。
 *
 * 真的程式：兩個對帳器，以及 YS CART 的 YSPaymentReconcileRegistry。替身：後面登記的另一家。
 * 用法：YS_CORE_ROOT=<YS CART 原始碼> php v122_reconciler_current_payment_method_behavior.php
 */
declare(strict_types=1);

use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcileRegistry;
use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface;
use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcileResult;
use YangSheep\YSCartEcpay\Payment\EcpayPaymentReconciler;
use YangSheep\YSCartEcpay\Payment\EcpgPaymentReconciler;
use YangSheep\YSCartEcpay\Support\Settings;

define( 'ABSPATH', __DIR__ . '/' );
$core = rtrim( str_replace( '\\', '/', (string) getenv( 'YS_CORE_ROOT' ) ), '/' );
if ( ! is_file( $core . '/src/Services/Payment/YSPaymentReconcileRegistry.php' ) ) {
	fwrite( STDERR, "請用 YS_CORE_ROOT 指定 YS CART 原始碼。\n" );
	exit( 2 );
}
spl_autoload_register( static function ( string $class ) use ( $core ): void {
	foreach ( [ 'YangSheep\\YSCartEcpay\\' => dirname( __DIR__, 2 ), 'YangSheep\\Ecommerce\\' => $core ] as $prefix => $root ) {
		$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) {
			require_once $file;
		}
	}
} );

$registry = new YSPaymentReconcileRegistry();
$registry->register( new EcpgPaymentReconciler() );
$registry->register( new EcpayPaymentReconciler() );
$registry->register( new class() implements YSPaymentReconcilerInterface {
	public function supports( object $order ): bool { return true; }
	public function reconcile( object $order ): YSPaymentReconcileResult { throw new LogicException( '這支測試不查詢' ); }
} );
$who = static fn ( ?string $gateway_id, ?string $payment_method, array $detail ): string => match ( get_class( $registry->match( (object) [
	'id' => 7, 'gateway_id' => $gateway_id, 'payment_method' => $payment_method, 'payment_detail' => json_encode( $detail ),
] ) ) ) {
	EcpgPaymentReconciler::class  => '站內付',
	EcpayPaymentReconciler::class => '綠界',
	default                       => '別家',
};

$pass = $fail = 0;
$check = static function ( string $want, string $got, string $label ) use ( &$pass, &$fail ): void {
	$want === $got ? ++$pass : ++$fail;
	echo ( $want === $got ? 'PASS ' : 'FAIL ' ) . $label . ( $want === $got ? '' : "（要由{$want}回答，現在是{$got}）" ) . "\n";
};
const CREDIT = 'ys_ec_ecpay_credit';
const HOSTED = 'ys_ec_ecpay_ecpg_credit';
/** 付款明細最上層的綠界資料。 */
$ecpay = static fn ( string $method ): array => [ 'mer_trade_no' => 'YSNOW2', 'ecpay_merchant_trade_no' => 'YSOLD1', 'payment_provider' => 'ecpay', 'payment_method' => $method ];

foreach ( [ CREDIT => '一般綠界', HOSTED => '站內付' ] as $before => $name ) {
	foreach ( [ 'ys_ec_jkopay', 'ys_ec_payuni_credit', 'bank_transfer' ] as $now ) {
		$check( '別家', $who( $now, $now, $ecpay( $before ) ), "A 先前是{$name}、目前是 {$now}，付款明細還留著綠界編號" );
	}
	$check( '別家', $who( null, 'ys_ec_jkopay', $ecpay( $before ) ), "A 先前是{$name}，目前的付款方式只記在 payment_method" );
	$check( '別家', $who( '', 'ys_ec_jkopay', $ecpay( $before ) ), "A 先前是{$name}，gateway_id 是空字串、payment_method 是別家" );
}

foreach ( array_keys( Settings::payment_method_keys() ) as $alias ) {
	$id = 'ys_ec_ecpay_' . $alias;
	$check( HOSTED === $id ? '站內付' : '綠界', $who( $id, $id, $ecpay( $id ) ), "B 目前是 {$id}" );
}
$check( '綠界', $who( CREDIT, CREDIT, [] ), 'B 目前是綠界，付款明細還沒有資料' );
$check( '綠界', $who( null, 'ys_ec_ecpay_atm', [] ), 'B 目前是綠界，只記在 payment_method' );
$check( '綠界', $who( CREDIT, CREDIT, $ecpay( HOSTED ) ), 'B 從站內付改成一般綠界，付款明細還寫站內付' );
$check( '站內付', $who( HOSTED, HOSTED, $ecpay( CREDIT ) ), 'B 從一般綠界改成站內付，付款明細還寫一般綠界' );

foreach ( [ 'NULL' => null, '空字串' => '', '空白' => ' ' ] as $name => $empty ) {
	$check( '綠界', $who( $empty, $empty, [ 'ecpay_merchant_trade_no' => 'YSOLD1' ] ), "C 兩個付款方式欄位都是{$name}，付款明細只有綠界編號" );
	$check( '綠界', $who( $empty, $empty, [ 'payment_provider' => 'ecpay' ] ), "C 兩個付款方式欄位都是{$name}，付款明細寫綠界" );
	$check( '站內付', $who( $empty, $empty, $ecpay( HOSTED ) ), "C 兩個付款方式欄位都是{$name}，付款明細寫站內付" );
	$check( '別家', $who( $empty, $empty, [ 'mer_trade_no' => 'YSNOW2' ] ), "C 兩個付款方式欄位都是{$name}，付款明細沒有綠界的資料" );
}

echo "v122 reconciler current payment method PASS={$pass} FAIL={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
