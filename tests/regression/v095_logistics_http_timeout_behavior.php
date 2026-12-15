<?php
declare(strict_types=1);

/** Four production logistics callers reach the real HTTP client with a 30-second timeout.
 * The WordPress network boundary is local; no provider request, native DB or timer runs.
 */
namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'HOUR_IN_SECONDS', 3600 );
	$GLOBALS['v095_calls'] = [];
	$GLOBALS['v095_response'] = [];
	$GLOBALS['v095_transients'] = [];
	function wp_remote_post( string $url, array $args = [] ): array {
		$GLOBALS['v095_calls'][] = [ 'url' => $url, 'args' => $args ];
		return $GLOBALS['v095_response'];
	}
	function is_wp_error( $response ): bool { return false; }
	function wp_remote_retrieve_response_code( array $response ): int { return $response['code']; }
	function wp_remote_retrieve_body( array $response ): string { return $response['body']; }
	function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
	function current_time( string $type ): string { return '2026/12/12 12:00:00'; }
	function rest_url( string $path ): string { return 'https://example.invalid/wp-json/' . $path; }
	function __( string $value, string $domain = '' ): string { return $value; }
	function apply_filters( string $hook, $value, ...$args ) { return $value; }
	function wp_json_encode( $value, int $flags = 0 ): string { return json_encode( $value, $flags ); }
	function get_transient( string $key ) { return $GLOBALS['v095_transients'][ $key ] ?? false; }
	function set_transient( string $key, $value, int $ttl ): bool {
		$GLOBALS['v095_transients'][ $key ] = $value;
		return true;
	}
}

namespace YangSheep\Ecommerce\Shipping {
	interface YSShippingInterface {}
}

namespace YangSheep\YSCartEcpay\Support {
	/** Only credentials/configuration/lease seams are finite; the HTTP client and callers are real. */
	final class Settings {
		public const SENDER_KEYS = [ 'name' => 'sender_name', 'phone' => 'sender_phone', 'zipcode' => 'sender_zip', 'address' => 'sender_address' ];
		public static function logistics_credentials_for_method( string $method ): array {
			return [ 'merchant_id' => 'timeout-fixture', 'hash_key' => 'fixture-local-key', 'hash_iv' => 'fixture-local-iv', 'test_mode' => true ];
		}
		public static function logistics_credentials_for_subtype( string $subtype ): array { return self::logistics_credentials_for_method( $subtype ); }
		public static function logistics_endpoint( string $path = '', string $method = '' ): string { return 'https://example.invalid' . $path; }
		public static function logistics_endpoint_for_channel( string $path, string $channel ): string { return self::logistics_endpoint( $path, $channel ); }
		public static function get( string $key, $default = '' ) { return $default; }
		public static function shipping_method_option( string $method, string $suffix, $default = '' ) { return $default; }
	}
	final class ProviderMaintenanceLock {
		public static function reader_lease(): object { return (object) [ 'token' => 'local-fixture' ]; }
		public static function reader_fence( string $token ): bool { return $token === 'local-fixture'; }
	}
	final class ShippingMethodOperability {
		public static function is_operable( string $method ): bool { return true; }
		public static function has_operable_store_method( string $subtype = '' ): bool { return true; }
		public static function store_channel( string $subtype ): string { return $subtype === 'FAMI' ? 'FAMI' : ''; }
	}
}

namespace {
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingFamily;
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingUnimartC2C;
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingRequester;
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayStoreDirectory;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;
	use YangSheep\YSCartEcpay\Support\Settings;

	$root = dirname( __DIR__, 2 );
	require_once $root . '/tests/fixtures/core_shipping_real_pair.php';
	ys_ecpay_fixture_require_real_shipping_pair( $root );
	foreach ( [ 'Support/CheckMacValue.php', 'Support/HttpFormClient.php', 'Support/Utf8Text.php',
		'Shipping/Ecpay/EcpayShippingCatalog.php', 'Shipping/Ecpay/EcpayShipping.php',
		'Shipping/Ecpay/EcpayShippingFamily.php', 'Shipping/Ecpay/EcpayShippingUnimartC2C.php',
		'Shipping/Ecpay/EcpayShippingRequester.php', 'Shipping/Ecpay/EcpayStoreDirectory.php' ] as $file ) {
		require_once $root . '/src/' . $file;
	}
	$pass = 0;
	$fail = 0;
	$assert = static function ( bool $condition, string $label ) use ( &$pass, &$fail ): void {
		if ( $condition ) { ++$pass; echo "PASS {$label}\n"; }
		else { ++$fail; echo "FAIL {$label}\n"; }
	};
	$respond = static function ( string $body ): void {
		$GLOBALS['v095_calls'] = [];
		$GLOBALS['v095_response'] = [ 'code' => 200, 'body' => $body ];
	};
	$sent = static function ( string $path ): ?array {
		$calls = $GLOBALS['v095_calls'];
		return count( $calls ) === 1 && $calls[0]['url'] === 'https://example.invalid' . $path
			&& ( $calls[0]['args']['timeout'] ?? null ) === 30 ? $calls[0]['args']['body'] : null;
	};
	$sign = static function ( array $params ): array {
		$credentials = Settings::logistics_credentials_for_method( '' );
		$params['CheckMacValue'] = CheckMacValue::generate( $params, $credentials['hash_key'], $credentials['hash_iv'], 'md5' );
		return $params;
	};

	$reply = $sign( [ 'MerchantID' => 'timeout-fixture', 'MerchantTradeNo' => 'TIMEOUT1',
		'AllPayLogisticsID' => '100001', 'RtnCode' => '300', 'RtnMsg' => 'create with spaces', 'BookingNote' => 'BOOKING1' ] );
	$respond( '1|' . http_build_query( $reply, '', '&', PHP_QUERY_RFC1738 ) );
	$requester = new EcpayShippingRequester( new EcpayShippingFamily() );
	$result = $requester->create_order( [ 'merchant_trade_no' => 'TIMEOUT1', 'payment_method' => 'ys_ec_ecpay_credit',
		'product_amount' => 500, 'receiver_store_id' => '001234', 'receiver_name' => '測試收件人',
		'receiver_phone' => '0912345678', 'sender_name' => '測試寄件人', 'sender_phone' => '0987654321', 'product_name' => '測試商品' ] );
	$fields = $sent( '/Express/Create' );
	$assert( null !== $fields && ( $fields['MerchantTradeNo'] ?? null ) === 'TIMEOUT1'
		&& ( $fields['LogisticsSubType'] ?? null ) === 'FAMI' && ( $fields['ReceiverStoreID'] ?? null ) === '001234'
		&& ( $result['success'] ?? false ) === true && ( $result['message'] ?? null ) === 'create with spaces',
		'create sends timeout 30 through the plain decoder with its CVS identity' );

	$reply = $sign( [ 'MerchantID' => 'timeout-fixture', 'MerchantTradeNo' => 'TIMEOUT1',
		'AllPayLogisticsID' => '100001', 'LogisticsType' => 'CVS_FAMI', 'LogisticsStatus' => '300', 'RtnMsg' => 'literal+plus' ] );
	$respond( str_replace( '%2B', '+', http_build_query( $reply, '', '&', PHP_QUERY_RFC3986 ) ) );
	$result = $requester->query_status( '100001', [ 'merchant_trade_no' => 'TIMEOUT1', 'provider' => 'ecpay',
		'shipping_method' => 'ys_ec_ecpay_ship_family', 'logistics_subtype' => 'FAMI' ] );
	$fields = $sent( '/Helper/QueryLogisticsTradeInfo/V5' );
	$assert( null !== $fields && ( $fields['AllPayLogisticsID'] ?? null ) === '100001'
		&& ( $result['success'] ?? false ) === true && ( $result['message'] ?? null ) === 'literal+plus',
		'query sends timeout 30 through the verified decoder and checks the durable tuple' );

	$respond( '1|OK' );
	$requester = new EcpayShippingRequester( new EcpayShippingUnimartC2C() );
	$result = $requester->cancel_order( [ 'merchant_trade_no' => 'TIMEOUT2', 'provider_trade_no' => '100002',
		'provider' => 'ecpay', 'shipping_method' => 'ys_ec_ecpay_ship_unimart_c2c', 'logistics_subtype' => 'UNIMARTC2C',
		'cvs_payment_no' => 'PAYNO2', 'cvs_validation_no' => 'VALID2' ] );
	$fields = $sent( '/Express/CancelC2COrder' );
	$assert( null !== $fields && ( $fields['AllPayLogisticsID'] ?? null ) === '100002'
		&& ( $fields['CVSPaymentNo'] ?? null ) === 'PAYNO2' && ( $fields['CVSValidationNo'] ?? null ) === 'VALID2'
		&& ( $result['outcome'] ?? null ) === 'terminal_cancelled',
		'cancel sends timeout 30 with the original C2C identifiers and exact success response' );

	$respond( json_encode( [ 'RtnCode' => 1, 'StoreList' => [ [ 'StoreId' => '001234', 'StoreName' => '測試門市', 'StoreAddress' => '測試地址' ] ] ] ) );
	$count = EcpayStoreDirectory::refresh( 'FAMI' );
	$fields = $sent( '/Helper/GetStoreList' );
	$assert( null !== $fields && ( $fields['CvsType'] ?? null ) === 'FAMI' && $count === 1
		&& EcpayStoreDirectory::lookup( 'FAMI', '001234' ) === [ 'name' => '測試門市', 'address' => '測試地址', 'phone' => '' ],
		'store directory sends timeout 30 and reads back the exact canonical store' );

	echo "RESULT {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
