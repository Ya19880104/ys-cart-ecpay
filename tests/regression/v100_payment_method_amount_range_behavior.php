<?php
/** Payment visibility keeps unknown estimates; submission still requires a positive amount. */
declare(strict_types=1);

namespace {
	define( 'ABSPATH', __DIR__ );
	function __( $text, $domain = '' ) { return $text; }
}

namespace YangSheep\Ecommerce\Gateways {
	interface YSGatewayInterface {}
}

namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		public static $total = 0;
		public static function find( int $id ): object {
			return (object) [ 'id' => $id, 'total' => self::$total ];
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	final class YSPaymentDispatch {
		public static function current_operation_key(): string { return 'fixture-operation'; }
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static function error( string $channel, string $message, array $context = [] ): void {}
	}
}

namespace YangSheep\YSCartEcpay {
	final class Plugin {
		public static function manifest(): array { return []; }
	}
}

namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		public static bool $enabled = true;
		public static bool $credentials = true;
		public static function gateway_enabled( string $alias ): bool { return self::$enabled; }
		public static function has_payment_credentials(): bool { return self::$credentials; }
		public static function payment_credentials(): array { return [ 'test_mode' => true ]; }
	}
	final class OrderPaymentDetail {
		public static function read( int $id ): array { return []; }
	}
	final class ProviderMaintenanceLock {
		public static function reader_lease(): object { return (object) [ 'token' => 'fixture-lease' ]; }
	}
}

namespace {
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\YSCartEcpay\Payment\EcpayAtmGateway;
	use YangSheep\YSCartEcpay\Payment\EcpayBnplGateway;
	use YangSheep\YSCartEcpay\Payment\EcpayGatewayBase;
	use YangSheep\YSCartEcpay\Support\Settings;

	$root = dirname( __DIR__, 2 );
	require_once $root . '/src/Support/EcpayAmount.php';
	foreach ( [ 'EcpayPaymentCatalog', 'EcpayGatewayBase', 'EcpayAtmGateway', 'EcpayBnplGateway', 'EcpayPaymentClient' ] as $class ) {
		require_once $root . '/src/Payment/' . $class . '.php';
	}
	// Exercise the shared maximum branch even though current catalog gateways have no maximum.
	$bounded = new class extends EcpayGatewayBase {
		public function get_id(): string { return 'ys_ec_ecpay_atm'; }
		public function get_min_amount(): float { return 100.0; }
		public function get_max_amount(): float { return 1000.0; }
	};
	$atm = new EcpayAtmGateway();
	$bnpl = new EcpayBnplGateway();
	$pass = $fail = 0;
	$check = static function ( bool $ok, string $label ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	};
	$unknown = [
		'missing' => [], 'null' => [ 'total' => null ], 'zero' => [ 'total' => 0 ],
		'float-zero' => [ 'total' => 0.0 ], 'string-zero' => [ 'total' => '0.00' ],
		'empty' => [ 'total' => '' ], 'text' => [ 'total' => 'unknown' ],
		'partly-numeric' => [ 'total' => '50unknown' ], 'array' => [ 'total' => [] ],
		'object' => [ 'total' => (object) [] ], 'boolean' => [ 'total' => true ],
		'fallback-null' => [ 'order_total' => null ], 'fallback-zero' => [ 'order_total' => 0 ],
		'fallback-text' => [ 'order_total' => 'unknown' ],
	];
	foreach ( $unknown as $label => $data ) {
		$check( $atm->is_available( $data ) && $bnpl->is_available( $data ) && $bounded->is_available( $data ), 'unknown estimate remains visible: ' . $label );
	}
	foreach ( [ 99 => false, 100 => true, 101 => true, 999 => true, 1000 => true, 1001 => false ] as $amount => $expected ) {
		$check( $expected === $bounded->is_available( [ 'total' => $amount ] ), 'bounded amount ' . $amount );
	}
	$check( ! $bnpl->is_available( [ 'total' => 2999 ] ) && $bnpl->is_available( [ 'total' => 3000 ] ) && $bnpl->is_available( [ 'total' => 3001 ] ), 'catalog BNPL minimum remains inclusive' );
	$check( $atm->is_available( [ 'total' => 1000000 ] ), 'zero maximum remains unlimited' );
	$check( $bounded->is_available( [ 'total' => '500.50' ] ) && ! $bounded->is_available( [ 'total' => '1000.01' ] ), 'numeric strings keep range checks' );
	$check( $bounded->is_available( [ 'order_total' => 500 ] ) && ! $bounded->is_available( [ 'order_total' => 1001 ] ), 'order_total fallback keeps range checks' );
	$check( ! $bounded->is_available( [ 'total' => 99, 'order_total' => 500 ] ) && $bounded->is_available( [ 'total' => null, 'order_total' => 500 ] ), 'total and null fallback retain precedence' );
	Settings::$enabled = false;
	$check( ! $atm->is_available( [ 'total' => null ] ), 'unknown estimate cannot enable a disabled method' );
	Settings::$enabled = true;
	Settings::$credentials = false;
	$check( ! $atm->is_available( [ 'total' => 0 ] ), 'unknown estimate cannot bypass missing credentials' );
	Settings::$credentials = true;
	foreach ( [ 0, 0.0, '0', null, 'unknown' ] as $index => $total ) {
		YSOrder::$total = $total;
		$result = $atm->process_payment( 7 );
		$check( false === ( $result['success'] ?? null ) && 'rejected_terminal' === ( $result['outcome'] ?? '' ) && false === ( $result['retryable'] ?? null ) && ! isset( $result['form_data'] ) && str_contains( $result['message'] ?? '', '大於 0 的整數' ), 'actual order rejects invalid submission ' . $index );
	}
	echo "{$pass} PASS / {$fail} FAIL\n";
	exit( $fail ? 1 : 0 );
}
