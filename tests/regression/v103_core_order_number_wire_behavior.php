<?php
declare(strict_types=1);

/**
 * 送給綠界的物流編號用核心給的編號：第一次是訂單編號，放掉舊單重建是訂單編號加 S1、S2。
 *
 * 真的：核心的 YSShippingHandler、YSShippingDispatchAuthority、YSShippingAbandonment，本外掛的 EcpayShippingRequester、
 * HttpFormClient、CheckMacValue。wp_remote_post 是替身，照綠界的格式回簽過章的建單結果；不連線、不開資料庫。
 *
 * Run: YS_CORE_SOURCE_ROOT=<核心 3.0.5> php tests/regression/v103_core_order_number_wire_behavior.php
 */
namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		public const SENDER_KEYS = [ 'name' => 'sender_name', 'phone' => 'sender_phone', 'zipcode' => 'sender_zip', 'address' => 'sender_address' ];
		public static function logistics_credentials_for_method( string $method ): array {
			return [ 'merchant_id' => '2000132', 'hash_key' => '1234567890123456', 'hash_iv' => '6543210987654321', 'test_mode' => true ];
		}
		public static function logistics_endpoint( string $path = '', string $method = '' ): string { return 'https://fixture.invalid' . $path; }
		public static function shipping_method_option( string $method, string $suffix, $default = '' ) { return $default; }
		public static function get( string $key, $default = '' ) { return 'sender_phone' === $key ? '0987654321' : ( 'sender_name' === $key ? '寄件人' : $default ); }
	}
	final class ShippingMethodOperability {
		public static function is_operable( string $method ): bool { return 'ys_ec_ecpay_ship_unimart_c2c' === $method; }
	}
	final class ProviderMaintenanceLock {
		public static function reader_lease(): object { return (object) [ 'token' => 'fixture' ]; }
		public static function reader_fence( string $token ): bool { return 'fixture' === $token; }
	}
}

namespace {
	$core = getenv( 'YS_CORE_SOURCE_ROOT' );
	if ( ! is_string( $core ) || ! is_file( $core . '/tests/regression/fixtures/shipping-rebuild-runtime.php' ) ) {
		fwrite( STDERR, "HARNESS YS_CORE_SOURCE_ROOT must name a Core 3.0.5 source tree\n" );
		exit( 2 );
	}
	require_once $core . '/tests/regression/fixtures/shipping-rebuild-runtime.php';
	$addon = dirname( __DIR__, 2 );
	spl_autoload_register( static function ( string $class ) use ( $addon ): void {
		$prefix = 'YangSheep\\YSCartEcpay\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = $addon . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	} );
	if ( ! function_exists( 'wp_strip_all_tags' ) ) { function wp_strip_all_tags( mixed $value ): string { return strip_tags( (string) $value ); } }
	if ( ! function_exists( 'rest_url' ) ) { function rest_url( string $path = '' ): string { return 'https://fixture.invalid/wp-json/' . $path; } }
	if ( ! function_exists( 'get_current_user_id' ) ) { function get_current_user_id(): int { return 7; } }
	function is_wp_error( mixed $value ): bool { return false; }
	function wp_remote_retrieve_response_code( array $value ): int { return $value['code']; }
	function wp_remote_retrieve_body( array $value ): string { return $value['body']; }

	use YangSheep\Ecommerce\Handlers\YSShippingHandler as Handler;
	use YangSheep\Ecommerce\Models\YSOrder as Order;
	use YangSheep\Ecommerce\Services\Shipping\YSShippingAbandonment as Local;
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingRequester as Requester;
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingUnimartC2C as Method;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;
	use YangSheep\YSCartEcpay\Support\Settings;

	$GLOBALS['v103_sent'] = [];
	/** 綠界的建單回應：帶回同一個編號並簽章。 */
	function wp_remote_post( string $url, array $args = [] ): array {
		if ( 'https://fixture.invalid/Express/Create' !== $url ) {
			throw new RuntimeException( 'HARNESS unexpected endpoint ' . $url );
		}
		$fields                 = $args['body'];
		$GLOBALS['v103_sent'][] = (string) ( $fields['MerchantTradeNo'] ?? '' );
		$n                      = count( $GLOBALS['v103_sent'] );
		$reply                  = [ 'MerchantID' => $fields['MerchantID'], 'MerchantTradeNo' => $fields['MerchantTradeNo'], 'AllPayLogisticsID' => (string) ( 910000000 + $n ),
			'RtnCode' => '300', 'RtnMsg' => '訂單處理中', 'LogisticsType' => 'CVS', 'LogisticsSubType' => 'UNIMARTC2C', 'BookingNote' => '',
			'CVSPaymentNo' => 'C' . ( 88000000000 + $n ), 'CVSValidationNo' => '1234' ];
		$credentials            = Settings::logistics_credentials_for_method( '' );
		$reply['CheckMacValue'] = CheckMacValue::generate( $reply, $credentials['hash_key'], $credentials['hash_iv'], 'md5' );
		return [ 'code' => 200, 'body' => '1|' . http_build_query( $reply, '', '&', PHP_QUERY_RFC1738 ) ];
	}

	$passed = 0;
	$failed = 0;
	$check  = static function ( string $label, bool $ok, mixed $detail = null ) use ( &$passed, &$failed ): void {
		$ok ? ++$passed : ++$failed;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || null === $detail ? '' : ' ' . json_encode( $detail, JSON_UNESCAPED_UNICODE ) ) . "\n";
	};
	if ( ! Local::provider_supported( 'ecpay' ) ) {
		echo "FEATURE_ABSENT this add-on does not declare the local-abandonment contract\n";
		exit( 2 );
	}

	/** 依序建一張、放掉重建兩次，回每一步的結果。 */
	$run = static function ( string $order_number ): array {
		v30502_rebuild_reset( new Method() );
		$GLOBALS['ys_requester'] = new Requester( new Method() );
		$GLOBALS['v103_sent']    = [];
		$row                     = &$GLOBALS['wpdb']->rows['wp_ys_ec_orders'][0];
		$row['order_number']     = $order_number;
		$row['shipping_provider'] = ''; // 沒有快照的舊單：核心照訂單欄位送。
		$GLOBALS['wpdb']->sync_model_source();
		Order::forget( 42 );
		$results = [ Handler::create_shipping_label( 42 ) ];
		for ( $i = 0; $i < 2; $i++ ) {
			$scope     = Local::capture_scope( $GLOBALS['wpdb'] );
			$expected  = null === $scope ? null : Local::expected_for_order( $GLOBALS['wpdb'], $scope, 42 );
			$results[] = is_array( $expected ) ? Handler::rebuild_shipping_label( 42, $expected ) : [ 'success' => false, 'message' => 'nothing to replace' ];
		}
		return $results;
	};

	foreach ( [ 'plain' => [ 'YS20260812001', 'YS20260812001' ], 'with characters ECPay does not accept' => [ 'YS-2026-0812', 'YS20260812' ] ] as $label => [ $order_number, $wire ] ) {
		$results  = $run( $order_number );
		$expected = [ $wire, $wire . 'S1', $wire . 'S2' ];
		$check( "{$label}: the numbers sent are the order number, then S1 and S2 for each rebuild",
			$expected === $GLOBALS['v103_sent'] && [ true, true, true ] === array_column( $results, 'success' ), [ $GLOBALS['v103_sent'], array_column( $results, 'message' ) ] );
		$check( "{$label}: the attempts and labels keep exactly what was sent",
			$expected === array_column( $GLOBALS['wpdb']->rows['wp_ys_ec_shipping_label_attempts'], 'merchant_trade_no' )
			&& $expected === array_column( $GLOBALS['wpdb']->rows['wp_ys_ec_shipping_labels'], 'merchant_trade_no' ),
			array_column( $GLOBALS['wpdb']->rows['wp_ys_ec_shipping_labels'], 'merchant_trade_no' ) );
	}

	echo "RESULT {$passed} PASS / {$failed} FAIL\n";
	exit( $failed > 0 || ! empty( $GLOBALS['v30502_harness'] ) ? 1 : 0 );
}
