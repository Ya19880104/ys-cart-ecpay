<?php
/**
 * The actual AIO mapper supplies Core's actual cash amount check.
 *
 * Set YS_CORE_SOURCE_ROOT to the fixed Core source used by the paired release.
 * This test uses no database, site, or subprocess.
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		public static function get_instance(): self {
			return new self();
		}

		public function get_setting( string $key, mixed $default = '' ): mixed {
			return 'price_rounding' === $key ? 'floor' : $default;
		}
	}
}

namespace {
	use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService;
	use YangSheep\YSCartEcpay\Api\EcpayPaymentController;

	define( 'ABSPATH', __DIR__ . '/' );

	function sanitize_text_field( string $value ): string {
		return trim( strip_tags( $value ) );
	}

	$addon = dirname( __DIR__, 2 );
	$core = getenv( 'YS_CORE_SOURCE_ROOT' );
	if ( ! is_string( $core ) || ! is_file( $core . '/src/Services/Payment/YSRoundedPaidAmount.php' ) ) {
		fwrite( STDERR, "HARNESS YS_CORE_SOURCE_ROOT must name the paired Core source with the rounded payment check.\n" );
		exit( 2 );
	}
	require_once $core . '/src/Enums/YSPaymentType.php';
	require_once $core . '/src/DTOs/YSPaymentDetailDTO.php';
	require_once $core . '/src/Services/Payment/YSPaymentLifecycleService.php';
	require_once $addon . '/src/Support/EcpayAmount.php';
	require_once $addon . '/src/Api/EcpayPaymentController.php';

	$controller = new EcpayPaymentController();
	$mapper = new ReflectionMethod( EcpayPaymentController::class, 'detail_from_payload' );
	$verdict = new ReflectionMethod( YSPaymentLifecycleService::class, 'paid_amount_verdict' );
	$map = static fn ( array $params ): YSPaymentDetailDTO => $mapper->invoke(
		$controller, $params, 'ys_ec_ecpay_credit'
	);
	$check_core = static function ( string $total, string $currency, YSPaymentDetailDTO $detail ) use ( $verdict ): ?array {
		$order = (object) [ 'total' => $total, 'currency' => $currency ];
		return $verdict->invoke( null, $order, $detail, [], $order );
	};

	$pass = 0;
	$fail = 0;
	$check = static function ( string $label, mixed $expected, mixed $actual ) use ( &$pass, &$fail ): void {
		if ( $expected === $actual ) {
			++$pass;
			echo "PASS {$label}\n";
			return;
		}
		++$fail;
		echo "FAIL {$label} expected=" . json_encode( $expected ) . ' actual=' . json_encode( $actual ) . "\n";
	};

	$success = [ 'RtnCode' => '1', 'PaymentType' => 'Credit_CreditCard' ];
	$received_100 = $map( $success + [ 'TradeAmt' => '100' ] );
	$received_101 = $map( $success + [ 'TradeAmt' => 101 ] );
	$check( 'AIO canonical integer text enters the real DTO as paid amount', 100.0, $received_100->get( 'paid_amount' ) );
	$check( 'AIO canonical integer enters the real DTO as paid amount', 101.0, $received_101->get( 'paid_amount' ) );
	$check( 'Core verifies the exact whole amount', [], $check_core( '100.00', 'TWD', $received_100 ) );
	$check(
		'Core records adjacent floor amount without replacing fractional ledger total',
		[ 'ledger_total' => '100.49', 'paid_amount' => 100, 'currency' => 'TWD', 'basis' => 'store_rounding', 'rounding' => 'floor' ],
		$check_core( '100.49', 'TWD', $received_100 )
	);
	$check(
		'Core records adjacent upper amount even when the current store mode is floor',
		[ 'ledger_total' => '100.50', 'paid_amount' => 101, 'currency' => 'TWD', 'basis' => 'adjacent_whole', 'rounding' => 'floor' ],
		$check_core( '100.50', 'TWD', $received_101 )
	);
	$check(
		'Core rejects the non-adjacent whole amount',
		null,
		$check_core( '100.50', 'TWD', $map( $success + [ 'TradeAmt' => '102' ] ) )
	);
	$check( 'Core applies its normal strict check to USD', null, $check_core( '100.49', 'USD', $received_100 ) );
	foreach ( [ '100.0', '100abc', '0100' ] as $malformed ) {
		$check(
			"Invalid AIO numeric spelling {$malformed} stays missing in the DTO",
			0.0,
			$map( $success + [ 'TradeAmt' => $malformed ] )->get( 'paid_amount' )
		);
	}
	$check(
		'Failed notification carries no paid amount even when TradeAmt is positive',
		0.0,
		$map( [ 'RtnCode' => '0', 'TradeAmt' => '100', 'PaymentType' => 'Credit_CreditCard' ] )->get( 'paid_amount' )
	);
	$check(
		'ATM issue information carries no paid amount even when TradeAmt is positive',
		0.0,
		$map( [ 'RtnCode' => '2', 'TradeAmt' => '100', 'PaymentType' => 'ATM_TAISHIN', 'vAccount' => '12345678' ] )->get( 'paid_amount' )
	);
	$check(
		'CVS issue information carries no paid amount even when TradeAmt is positive',
		0.0,
		$map( [ 'RtnCode' => '10100073', 'TradeAmt' => '100', 'PaymentType' => 'CVS_CVS', 'PaymentNo' => '12345678' ] )->get( 'paid_amount' )
	);

	echo "RESULT {$pass} PASS / {$fail} FAIL\n";
	exit( 0 === $fail ? 0 : 1 );
}
