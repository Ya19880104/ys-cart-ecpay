<?php
/** 真實查單客戶端＋對帳器，HTTP／設定皆替身；查單事實不可由 hold 或現值推定。 */
declare(strict_types=1);

namespace YangSheep\Ecommerce\DTOs {
	final class YSPaymentDetailDTO {
		public function __construct( public array $fields ) {}
		public static function from_legacy_array( array $fields, string $gateway = '' ): self { return new self( $fields + [ 'gateway' => $gateway ] ); }
	}
}
namespace YangSheep\Ecommerce\Services\Payment {
	interface YSPaymentReconcilerInterface { public function supports( object $order ): bool; public function reconcile( object $order ): YSPaymentReconcileResult; }
	class V078ResultBase {
		public function __construct( public string $action, public ?object $detail = null, public string $message = '', public array $raw = [] ) {}
		public static function unsupported( string $message = '' ): static { return new static( 'unsupported', null, $message ); }
		public static function paid( object $detail, string $message = '', array $raw = [] ): static { return new static( 'paid', $detail, $message, $raw ); }
		public static function hold( string $message = '', ?object $detail = null, array $raw = [] ): static { return new static( 'hold', $detail, $message, $raw ); }
		public static function error( string $message = '', ?object $detail = null, array $raw = [] ): static { return new static( 'error', $detail, $message, $raw ); }
		public static function failed( object $detail, string $status = 'failed', string $message = '', array $raw = [] ): static { return new static( 'failed', $detail, $message, $raw ); }
		public static function offline_pending( object $detail, string $message = '', array $raw = [] ): static { return new static( 'offline_pending', $detail, $message, $raw ); }
	}
	if ( in_array( '--legacy-result', $GLOBALS['argv'], true ) ) {
		final class YSPaymentReconcileResult extends V078ResultBase {}
	} else {
		final class YSPaymentReconcileResult extends V078ResultBase {
			private array $observation = [];
			public function with_observation( array $observation ): self { $copy = clone $this; $copy->observation = $observation; return $copy; }
			public function get_observation(): array { return $this->observation; }
		}
	}
}
namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		public static array $credentials = [];
		public static function payment_credentials(): array { return self::$credentials; }
		public static function payment_query_endpoint(): string { return self::$credentials['test_mode'] ? 'https://payment-stage.ecpay.com.tw/Cashier/QueryTradeInfo/V5' : 'https://payment.ecpay.com.tw/Cashier/QueryTradeInfo/V5'; }
	}
	final class ProviderMaintenanceLock {
		public static bool $ready = true;
		public static function reader_lease(): ?object { return self::$ready ? (object) [ 'token' => 'fixture-reader' ] : null; }
		public static function reader_fence( string $token ): bool { return self::$ready && 'fixture-reader' === $token; }
	}
}
namespace YangSheep\YSCartEcpay\Ecpg {
	final class EcpgOrderContext { public const GATEWAY_ID = 'ys_ec_ecpay_ecpg_credit'; }
}
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	use YangSheep\YSCartEcpay\Support\Settings;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;
	use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;
	use YangSheep\YSCartEcpay\Ecpg\EcpgAesCodec;
	use YangSheep\YSCartEcpay\Payment\EcpgPaymentReconciler;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentReconciler;
	final class V078Error { public function get_error_message(): string { return 'fixture timeout'; } }
	function is_wp_error( mixed $value ): bool { return $value instanceof V078Error; }
	function wp_remote_retrieve_response_code( array $response ): int { return $response['code']; }
	function wp_remote_retrieve_body( array $response ): string { return $response['body']; }
	function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
	function wp_remote_post( string $url, array $args ): array|V078Error {
		++$GLOBALS['v078_http'];
		$credentials = Settings::$credentials;
		if ( ! empty( $GLOBALS['v078_rotate'] ) ) { Settings::$credentials = array_replace( $credentials, [ 'merchant_id' => 'ROTATED', 'test_mode' => false ] ); }
		if ( ! empty( $GLOBALS['v078_timeout'] ) ) { return new V078Error(); }
		$data = $GLOBALS['v078_response'];
		if ( str_contains( $url, '/1.0.0/' ) ) {
			$body = json_encode( [ 'TransCode' => 1, 'Data' => ! empty( $GLOBALS['v078_bad_auth'] ) ? 'invalid-cipher' : EcpgAesCodec::encrypt( $data, $credentials['hash_key'], $credentials['hash_iv'] ) ] );
		} else {
			$data['CheckMacValue'] = ! empty( $GLOBALS['v078_bad_auth'] ) ? 'BAD' : CheckMacValue::generate( $data, $credentials['hash_key'], $credentials['hash_iv'], 'sha256' );
			$body = http_build_query( $data );
		}
		return [ 'code' => $GLOBALS['v078_status'], 'body' => $body ];
	}
	$root = dirname( __DIR__, 2 );
	// 整合後：解析線（EcpayAmount::from_wire）是本線金額解析的唯一入口，站內付對帳的觀察也用它。
	foreach ( [ 'Support/EcpayAmount.php', 'Support/CheckMacValue.php', 'Support/HttpFormClient.php', 'Ecpg/EcpgAesCodec.php', 'Ecpg/EcpgClient.php', 'Payment/EcpayPaymentClient.php', 'Payment/EcpgPaymentReconciler.php', 'Payment/EcpayPaymentReconciler.php' ] as $file ) { require_once $root . '/src/' . $file; }
	$pass = 0; $fail = 0;
	$check = static function ( string $label, bool $ok ) use ( &$pass, &$fail ): void { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n"; $ok ? ++$pass : ++$fail; };
	foreach ( [ 'ecpg', 'legacy' ] as $protocol ) {
		$gateway = 'ecpg' === $protocol ? 'ys_ec_ecpay_ecpg_credit' : 'ys_ec_ecpay_credit';
		$pins = [ 'ecpay_merchant_id' => '3002607', 'ecpay_environment' => 'stage', 'ecpay_merchant_trade_no' => 'YSFIXTURE501', 'mer_trade_no' => 'YSFIXTURE501', 'ecpay_charged_amount' => 100, 'payment_provider' => 'ecpay', 'payment_method' => $gateway ];
		$base_data = [ 'MerchantID' => '3002607', 'MerchantTradeNo' => 'YSFIXTURE501', 'TradeNo' => 'PROVIDER501', 'TradeAmt' => '100', 'TradeStatus' => '0', 'PaymentType' => 'Credit', 'RtnCode' => 1 ];
		$run = static function ( array $pin_patch = [], array $data_patch = [], array $options = [] ) use ( $protocol, $gateway, $pins, $base_data ): array {
			Settings::$credentials = [ 'merchant_id' => '3002607', 'test_mode' => true, 'hash_key' => 'FIXTURE-KEY-0001', 'hash_iv' => 'FIXTURE-IV-00001' ];
			// 固定 16-byte 合成密碼材料；不讀環境、檔案或真實設定。
			Settings::$credentials['hash_key'] = '0123456789abcdef'; Settings::$credentials['hash_iv'] = 'fedcba9876543210';
			ProviderMaintenanceLock::$ready = ! ( $options['maintenance'] ?? false );
			$GLOBALS['v078_http'] = 0; $GLOBALS['v078_rotate'] = $options['rotate'] ?? false; $GLOBALS['v078_timeout'] = $options['timeout'] ?? false;
			$GLOBALS['v078_status'] = $options['http_status'] ?? 200; $GLOBALS['v078_bad_auth'] = $options['bad_auth'] ?? false;
			$data = array_replace( $base_data, $data_patch );
			$GLOBALS['v078_response'] = 'ecpg' === $protocol ? [ 'MerchantID' => $data['MerchantID'], 'RtnCode' => $data['RtnCode'], 'OrderInfo' => [ 'MerchantTradeNo' => $data['MerchantTradeNo'], 'TradeNo' => $data['TradeNo'], 'TradeAmt' => $data['TradeAmt'], 'TradeStatus' => $data['TradeStatus'] ] ] : $data;
			$pin_values = array_replace( $pins, $pin_patch );
			if ( ! empty( $options['omit_alias'] ) ) { unset( $pin_values['mer_trade_no'] ); }
			$order = (object) [ 'id' => 501, 'status' => 'pending', 'total' => '100.00', 'currency' => 'TWD', 'gateway_id' => $gateway, 'payment_method' => $gateway, 'payment_detail' => json_encode( $pin_values ) ];
			$reconciler = 'ecpg' === $protocol ? new EcpgPaymentReconciler() : new EcpayPaymentReconciler();
			$result = $reconciler->reconcile( $order );
			$observation = method_exists( $reconciler, 'get_observation' ) ? $reconciler->get_observation() : [];
			return [ $result, $observation, $reconciler, $order, $GLOBALS['v078_http'] ];
		};
		[ $result, $obs ] = $run();
		$check( "$protocol Q01 exact unpaid retains hold and records positive verified fact", 'hold' === $result->action && 'unpaid' === ( $obs['kind'] ?? null ) && true === ( $obs['queried'] ?? null ) && true === ( $obs['identity_verified'] ?? null ) && true === ( $obs['amount_verified'] ?? null ) );
		$check( "$protocol Q02 amount is original currency integer, not minor", 100 === ( $obs['charged_amount'] ?? null ) && '0' === ( $obs['trade_status'] ?? null ) && 'ecpay' === ( $obs['provider'] ?? null ) );
		$check( "$protocol Q03 immutable actual request context has only non-secret identity", [ 'merchant_id' => '3002607', 'environment' => 'stage' ] === ( $obs['credential_context'] ?? null ) && '3002607' === ( $obs['merchant_id'] ?? null ) && 'YSFIXTURE501' === ( $obs['merchant_trade_no'] ?? null ) );
		// 0.5.16：站內付查到「還沒付款」時，把這個答案（只有這兩格）交給核心；商店編號、金額等查詢事實仍不外帶。AIO 不變。
		$core_answer = 'ecpg' === $protocol ? [ 'queried' => true, 'return_state' => 'unpaid' ] : [];
		$check( "$protocol Q04 Core result carries only the unpaid answer while private query facts stay available", ! method_exists( $result, 'get_observation' ) || $core_answer === $result->get_observation() );
		[ $result, $obs ] = $run( [], [ 'TradeStatus' => '1' ] );
		$check( "$protocol Q05 exact paid action DTO raw remain and answer is verified", 'paid' === $result->action && 'answer' === ( $obs['kind'] ?? null ) && '1' === ( $obs['trade_status'] ?? null ) && 100.0 === ( $result->detail->fields['paid_amount'] ?? null ) && 'PROVIDER501' === ( $result->detail->fields['trade_no'] ?? null ) && '3002607' === ( $result->raw['MerchantID'] ?? null ) );
		foreach ( [ 'future', '', '10200095' ] as $status ) {
			[ $result, $obs ] = $run( [], [ 'TradeStatus' => $status ] );
			$check( "$protocol Q06 nonzero-or-unknown status $status never means unpaid", 'unknown' === ( $obs['kind'] ?? null ) );
		}
		foreach ( [ 'timeout' => true, 'bad_auth' => true, 'http_status' => 503 ] as $flag => $value ) {
			[ $result, $obs, , , $calls ] = $run( [], [], [ $flag => $value ] );
			$check( "$protocol Q07 $flag cannot create unpaid from an unverified zero response", 1 === $calls && true === ( $obs['queried'] ?? null ) && 'unknown' === ( $obs['kind'] ?? null ) && false === ( $obs['identity_verified'] ?? null ) );
		}
		if ( 'ecpg' === $protocol ) {
			foreach ( [ 10300066, 100101 ] as $code ) {
				[ $result, $obs ] = $run( [], [ 'RtnCode' => $code ] );
				$check( "ecpg Q07b provider code $code is not a proven unpaid/not-found answer", 'unknown' === ( $obs['kind'] ?? null ) && false === ( $obs['identity_verified'] ?? null ) );
			}
		}
		foreach ( [ 'merchant missing' => [ 'ecpay_merchant_id' => null ], 'merchant rotated' => [ 'ecpay_merchant_id' => 'OLD-MERCHANT' ], 'environment missing' => [ 'ecpay_environment' => null ], 'environment mismatch' => [ 'ecpay_environment' => 'live' ], 'trade alias mismatch' => [ 'mer_trade_no' => 'OTHER501' ] ] as $name => $patch ) {
			[ $result, $obs ] = $run( $patch );
			$check( "$protocol Q08 original pin $name cannot fallback to current settings", 'unknown' === ( $obs['kind'] ?? null ) && false === ( $obs['identity_verified'] ?? null ) );
		}
		foreach ( [ 'foreign merchant' => [ 'MerchantID' => 'OTHER' ], 'foreign trade' => [ 'MerchantTradeNo' => 'OTHER501' ] ] as $name => $patch ) {
			[ $result, $obs ] = $run( [], $patch );
			$check( "$protocol Q09 response $name is not verified query authority", 'unknown' === ( $obs['kind'] ?? null ) && false === ( $obs['identity_verified'] ?? null ) );
		}
		[ $result, $obs ] = $run( [], [ 'MerchantTradeNo' => 'OTHER501' ], [ 'omit_alias' => true ] );
		$check( "$protocol Q09b missing optional alias does not waive original provider trade pin", 'unknown' === ( $obs['kind'] ?? null ) && false === ( $obs['identity_verified'] ?? null ) );
		foreach ( [ 101, 0, '0100', '100.0', '9223372036854775808' ] as $amount ) {
			[ $result, $obs ] = $run( [], [ 'TradeAmt' => $amount ] );
			$check( "$protocol Q10 amount " . (string) $amount . ' is not exact canonical authority', 'unknown' === ( $obs['kind'] ?? null ) && false === ( $obs['amount_verified'] ?? null ) );
		}
		[ $result, $obs ] = $run( [ 'ecpay_charged_amount' => 99 ] );
		$check( "$protocol Q11 original amount mismatch fails closed", 'unknown' === ( $obs['kind'] ?? null ) && false === ( $obs['amount_verified'] ?? null ) );
		[ $result, $obs ] = $run( [], [], [ 'rotate' => true ] );
		$check( "$protocol Q12 settings changed after HTTP cannot rewrite request provenance", 'unpaid' === ( $obs['kind'] ?? null ) && [ 'merchant_id' => '3002607', 'environment' => 'stage' ] === ( $obs['credential_context'] ?? null ) && 'ROTATED' === Settings::$credentials['merchant_id'] );
		[ $result, $obs, , , $calls ] = $run( [], [], [ 'maintenance' => true ] );
		$check( "$protocol Q13 not-sent is not an unpaid or queried result", 0 === $calls && false === ( $obs['queried'] ?? null ) && 'unknown' === ( $obs['kind'] ?? null ) );
		[ $result, $obs, $reconciler, $order ] = $run();
		$order->payment_detail = '{}'; $result = $reconciler->reconcile( $order );
		$obs = method_exists( $reconciler, 'get_observation' ) ? $reconciler->get_observation() : [];
		$check( "$protocol Q14 reusing observer never keeps the previous unpaid fact", 'unsupported' === $result->action && false === ( $obs['queried'] ?? null ) && 'unknown' === ( $obs['kind'] ?? null ) );
		[ $result, $obs ] = $run( [], [ 'TradeStatus' => '1', 'TradeNo' => '' ] );
		$check( "$protocol Q15 paid response without provider trade number is never verified answer", 'error' === $result->action && 'unknown' === ( $obs['kind'] ?? null ) );
		// ME10：直接隔離 request context 的商店核對，避免被回應商店或後台守門重複遮住。
		$reconciler = 'ecpg' === $protocol ? new EcpgPaymentReconciler() : new EcpayPaymentReconciler();
		$observe = new \ReflectionMethod( $reconciler, 'query_observation' );
		$wire = 'ecpg' === $protocol
			? [ 'sent' => true, 'outcome' => \YangSheep\YSCartEcpay\Ecpg\EcpgClient::OUTCOME_SUCCESS ]
			: [ 'queried' => true, 'success' => true, 'mac_verified' => true ];
		$data = 'ecpg' === $protocol ? [ 'MerchantID' => '3002607', 'RtnCode' => 1, 'OrderInfo' => $base_data ] : $base_data;
		foreach ( [ '3002607', 'OTHER-CONTEXT' ] as $request_merchant ) {
			$wire['credential_context'] = [ 'merchant_id' => $request_merchant, 'environment' => 'stage' ];
			$observed = $observe->invoke( $reconciler, $pins, $wire, $data );
			$expected = '3002607' === $request_merchant;
			$check( "$protocol Q16 isolated request merchant $request_merchant must match original pin", $expected === $observed['identity_verified'] && ( $expected ? 'unpaid' : 'unknown' ) === $observed['kind'] );
		}
	}
	echo "v078 query observation PASS={$pass} FAIL={$fail}\n";
	exit( $fail ? 1 : 0 );
}
