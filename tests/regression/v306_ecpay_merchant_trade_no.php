<?php
declare( strict_types=1 );

namespace YangSheep\Ecommerce\Gateways {
	interface YSGatewayInterface {}
}
namespace YangSheep\Ecommerce\Services\Payment {
	final class YSPaymentDispatch {
		public static string $key = 'operation-1';
		public static function current_operation_key(): string { return self::$key; }
	}
	final class YSPaymentAttempt {
		public const HISTORY_KEY = 'ys_payment_attempt_history';
	}
}
namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		public static array $rows = [];
		public static function find( int $id ): ?object { return self::$rows[ $id ] ?? null; }
		public static function forget( int $id ): void {}
	}
}
namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static function warning( mixed ...$args ): void {}
		public static function error( mixed ...$args ): void {}
	}
}
namespace YangSheep\YSCartEcpay\Payment {
	use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;

	final class EcpayPaymentAttempt {
		public static array $fresh_detail = [];
		public static function reserve_merchant_trade_no( int $order_id, string $gateway, string $order_number, string $legacy ): array {
			$detail = self::$fresh_detail;
			$key = YSPaymentDispatch::$key;
			if ( '' === $key || $gateway !== ( $detail['ys_payment_attempt']['gateway_id'] ?? null ) ) {
				return [ 'number' => '', 'fallback' => false ];
			}
			if ( $key === ( $detail['ecpay_operation_key'] ?? null ) ) {
				return [ 'number' => $detail['mer_trade_no'], 'fallback' => false ];
			}
			$number = YSPaymentMerchantTradeNo::for_issue( $detail, $order_number, 'ecpay', $key, 20, 'S' );
			return [ 'number' => $number ?: $legacy, 'fallback' => '' === $number ];
		}
		public static function identity_is_discoverable( array $detail, string $number, int $order_id ): bool {
			return $number === ( $detail['ecpay_merchant_trade_no'] ?? null )
				|| YSPaymentMerchantTradeNo::issued( $detail, 'ecpay', $number )
				|| $number === ( $detail['ys_payment_attempt_history'][0]['fields']['ecpay_merchant_trade_no'] ?? null );
		}
	}
}
namespace {
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
	use YangSheep\YSCartEcpay\Api\EcpayPaymentController;
	use YangSheep\YSCartEcpay\Ecpg\EcpgSettlement;
	use YangSheep\YSCartEcpay\Payment\EcpayGatewayBase;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt;

	define( 'ABSPATH', __DIR__ );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	$core = getenv( 'YS_CORE_ROOT' );
	if ( ! is_string( $core ) || ! is_file( $core . '/src/Services/Payment/YSPaymentMerchantTradeNo.php' ) ) {
		throw new RuntimeException( 'Set YS_CORE_ROOT to the paired core worktree.' );
	}
	require $core . '/src/Services/Payment/YSPaymentDetailJson.php';
	require $core . '/src/Services/Payment/YSPaymentMerchantTradeNo.php';
	$src = dirname( __DIR__, 2 ) . '/src/';
	require $src . 'Payment/EcpayGatewayBase.php';
	require $src . 'Payment/EcpayPaymentOrderLookup.php';
	require $src . 'Api/EcpayPaymentController.php';
	require $src . 'Ecpg/EcpgSettlement.php';
	$gateway = new class extends EcpayGatewayBase {
		public function get_id(): string { return 'ys_ec_ecpay_credit'; }
		public function trade_number( array $detail, string $order_number = 'EC261214005' ): string {
			EcpayPaymentAttempt::$fresh_detail = $detail;
			return $this->make_merchant_trade_no( 8, $detail, $order_number );
		}
	};
	$attempt = static fn( int $generation ): array => [
		'ys_payment_attempt' => [ 'generation' => $generation, 'provider' => 'ecpay', 'gateway_id' => 'ys_ec_ecpay_credit' ],
	];
	$cases = [
		'first attempt uses order number' => [ $gateway->trade_number( $attempt( 1 ) ), 'EC261214005' ],
		'unsent generations keep the bare order number' => [ $gateway->trade_number( $attempt( 8 ) ), 'EC261214005' ],
		'issued reference for another provider advances the sequence' => [ $gateway->trade_number( $attempt( 8 ) + [ '_ys_payment_ref_seq' => 1 ] ), 'EC261214005S1' ],
		'third issued reference appends S2' => [ $gateway->trade_number( $attempt( 9 ) + [ '_ys_payment_ref_seq' => 2 ] ), 'EC261214005S2' ],
		'old formatted references contribute their suffix' => [
			$gateway->trade_number( $attempt( 1 ) + [ 'ys_payment_attempt_history' => [ [ 'fields' => [ 'ecpay_merchant_trade_no' => 'EC261214005S3' ] ] ] ] ),
			'EC261214005S4',
		],
		'same operation preserves the original number' => [
			$gateway->trade_number( $attempt( 3 ) + [ 'ecpay_operation_key' => 'operation-1', 'mer_trade_no' => 'YSLEGACY123' ] ),
			'YSLEGACY123',
		],
		'different operation does not reuse the former alias' => [
			$gateway->trade_number( $attempt( 2 ) + [ 'ecpay_operation_key' => 'operation-0', 'mer_trade_no' => 'YSLEGACY123', '_ys_payment_ref_seq' => 1 ] ),
			'EC261214005S1',
		],
		'oversize candidate falls back to the stable operation hash' => [
			$gateway->trade_number( $attempt( 2 ), str_repeat( 'X', 21 ) ),
			'YS' . strtoupper( substr( hash( 'sha256', 'operation-1' ), 0, 18 ) ),
		],
		'missing attempt does not acquire a new canonical number' => [ $gateway->trade_number( [] ), '' ],
	];
	YSPaymentDispatch::$key = '';
	$cases['absent dispatch context cannot claim a number'] = [ $gateway->trade_number( $attempt( 1 ) ), '' ];

	$wpdb = new class {
		public string $prefix = 'test_';
		public string $last_error = '';
		public bool $readable = true;
		private array $args = [];
		public function prepare( string $sql, mixed ...$args ): string {
			$this->args = $args;
			return $sql;
		}
		public function get_results( string $sql ): ?array {
			if ( ! str_contains( $sql, 'FROM test_ys_ec_order_payment_reference_index' ) || str_contains( $sql, 'JSON_' ) ) {
				throw new RuntimeException( 'Unified reference lookup must use the provider index.' );
			}
			if ( ! $this->readable ) {
				$this->last_error = 'lookup failed';
				return null;
			}
			$row = YSOrder::$rows[8] ?? null;
			return [ 'ecpay', 'EC261214005' ] === $this->args && $row ? [ $row ] : [];
		}
	};
	$aio = new EcpayPaymentController();
	$locate = new ReflectionMethod( $aio, 'find_order_by_merchant_trade_no' );
	$issued = [];
	YSPaymentMerchantTradeNo::remember( $issued, 'ecpay', 'operation-1', 'EC261214005' );
	$row = (object) [ 'id' => 8, 'gateway_id' => 'ys_ec_ecpay_credit', 'payment_detail' => json_encode( $issued + [ 'ecpay_merchant_trade_no' => 'EC261214005' ] ) ];
	YSOrder::$rows[8] = $row;
	$cases['AIO and ECPG accept one exact row'] = [
		$locate->invoke( $aio, 'EC261214005' ) === $row && EcpgSettlement::find_order_by_merchant_trade_no( 'EC261214005' ) === $row,
		true,
	];
	$wpdb->readable = false;
	$cases['AIO and ECPG both refuse an unconfirmed index result'] = [
		null === $locate->invoke( $aio, 'EC261214005' ) && null === EcpgSettlement::find_order_by_merchant_trade_no( 'EC261214005' ),
		true,
	];
	$wpdb->readable = true;
	$row->payment_detail = json_encode( $issued + [ 'ys_payment_attempt_history' => [ [ 'fields' => [ 'ecpay_merchant_trade_no' => 'EC261214005' ] ] ] ] );
	$cases['historical identity remains available to payment callbacks'] = [
		$locate->invoke( $aio, 'EC261214005' ) === $row && EcpgSettlement::find_order_by_merchant_trade_no( 'EC261214005' ) === $row
			&& null === $locate->invoke( $aio, 'EC261214005', false ),
		true,
	];

	$failures = 0;
	foreach ( $cases as $label => [ $actual, $expected ] ) {
		$ok = $expected === $actual;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
		$failures += (int) ! $ok;
	}
	exit( $failures ? 1 : 0 );
}
