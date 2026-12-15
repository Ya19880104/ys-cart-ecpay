<?php
declare(strict_types=1);

/** 付款端每一支連到綠界的請求，送出時的逾時都是 30 秒；重新導向、憑證驗證與送出前的步驟不變。
 * 查單、關帳查詢、請退款（R／N／E）與站內付 2.0 的八支端點都走正式客戶端；網路邊界是本地替身，不連綠界、不連資料庫。
 *
 * Run: php tests/regression/v105_payment_http_timeout_behavior.php
 */
namespace {
	define( 'ABSPATH', __DIR__ );
	$GLOBALS['v105_events']   = [];
	$GLOBALS['v105_calls']    = [];
	$GLOBALS['v105_response'] = [];
	function wp_remote_post( string $url, array $args = [] ): array {
		$GLOBALS['v105_events'][] = 'remote';
		$GLOBALS['v105_calls'][]  = [ 'url' => $url, 'args' => $args ];
		return $GLOBALS['v105_response'];
	}
	function is_wp_error( $response ): bool { return false; }
	function wp_remote_retrieve_response_code( array $response ): int { return $response['code']; }
	function wp_remote_retrieve_body( array $response ): string { return $response['body']; }
}

namespace YangSheep\YSCartEcpay\Support {
	/** 只有設定與維護鎖是替身；客戶端、簽章與加解密都是正式程式。 */
	final class Settings {
		public static function payment_credentials(): array {
			return [ 'merchant_id' => '3002607', 'test_mode' => true, 'hash_key' => '0123456789abcdef', 'hash_iv' => 'fedcba9876543210', 'credit_check_code' => 'fixture-check' ];
		}
		public static function payment_query_endpoint(): string { return 'https://payment-stage.ecpay.com.tw/Cashier/QueryTradeInfo/V5'; }
		public static function payment_credit_query_endpoint(): string { return 'https://payment-stage.ecpay.com.tw/CreditDetail/QueryTrade/V2'; }
		public static function payment_do_action_endpoint(): string { return 'https://payment-stage.ecpay.com.tw/CreditDetail/DoAction'; }
	}
	final class ProviderMaintenanceLock {
		public static function reader_lease(): object {
			$GLOBALS['v105_events'][] = 'lease';
			return (object) [ 'token' => 'local-fixture' ];
		}
		public static function reader_fence( string $token ): bool {
			$GLOBALS['v105_events'][] = 'fence';
			return 'local-fixture' === $token;
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	final class YSPaymentDispatch {
		public static function mark_submitted_from_context(): bool {
			$GLOBALS['v105_events'][] = 'submitted';
			return true;
		}
	}
}

namespace {
	use YangSheep\YSCartEcpay\Ecpg\EcpgAesCodec;
	use YangSheep\YSCartEcpay\Ecpg\EcpgClient;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentClient;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;
	use YangSheep\YSCartEcpay\Support\Settings;

	$root = dirname( __DIR__, 2 );
	foreach ( [ 'Support/EcpayAmount.php', 'Support/CheckMacValue.php', 'Support/HttpFormClient.php',
		'Ecpg/EcpgAesCodec.php', 'Ecpg/EcpgClient.php', 'Payment/EcpayPaymentClient.php' ] as $file ) {
		require_once $root . '/src/' . $file;
	}

	$pass   = 0;
	$fail   = 0;
	$assert = static function ( bool $condition, string $label, string $note = '' ) use ( &$pass, &$fail ): void {
		if ( $condition ) { ++$pass; echo "PASS {$label}\n"; return; }
		++$fail;
		echo "FAIL {$label}" . ( '' !== $note ? " ({$note})" : '' ) . "\n";
	};
	$credentials = Settings::payment_credentials();
	$respond     = static function ( string $body ): void {
		$GLOBALS['v105_events']   = [];
		$GLOBALS['v105_calls']    = [];
		$GLOBALS['v105_response'] = [ 'code' => 200, 'body' => $body ];
	};
	/** 恰好送出一次、網址正確、逾時 30 秒，其他連線參數與送出前的步驟都照舊。 */
	$sent = static function ( string $url, array $events ): array {
		$calls = $GLOBALS['v105_calls'];
		$args  = $calls[0]['args'] ?? [];
		return [
			1 === count( $calls ) && $url === $calls[0]['url']
				&& 30 === ( $args['timeout'] ?? null )
				&& 0 === ( $args['redirection'] ?? null ) && true === ( $args['sslverify'] ?? null )
				&& $events === $GLOBALS['v105_events'],
			'calls=' . count( $calls ) . ' timeout=' . var_export( $args['timeout'] ?? null, true ) . ' events=' . implode( ',', $GLOBALS['v105_events'] ),
		];
	};

	echo "## v105 payment HTTP timeout\n";

	// ── 查單 ───────────────────────────────────────────────────────────────
	$client = new EcpayPaymentClient();
	$reply  = [ 'MerchantID' => '3002607', 'MerchantTradeNo' => 'YSFIXTURE105', 'TradeNo' => 'PROVIDER105', 'TradeAmt' => '100', 'TradeStatus' => '1', 'gwsr' => '105105' ];
	$reply['CheckMacValue'] = CheckMacValue::generate( $reply, $credentials['hash_key'], $credentials['hash_iv'], 'sha256' );
	$respond( http_build_query( $reply ) );
	$result = $client->query_trade( 'YSFIXTURE105' );
	[ $ok, $note ] = $sent( Settings::payment_query_endpoint(), [ 'lease', 'fence', 'remote' ] );
	$assert( $ok && true === $result['success'] && '1' === ( $result['data']['TradeStatus'] ?? null ), 'QueryTradeInfo waits 30 seconds and still reads a verified answer', $note );

	// ── 關帳查詢 ───────────────────────────────────────────────────────────
	$respond( (string) json_encode( [ 'RtnMsg' => '', 'RtnValue' => [ 'TradeID' => '105105', 'amount' => 100, 'status' => '已授權', 'close_data' => [] ] ] ) );
	$result = $client->query_credit_close_status( '105105', 100 );
	[ $ok, $note ] = $sent( Settings::payment_credit_query_endpoint(), [ 'lease', 'fence', 'remote' ] );
	$assert( $ok && true === $result['success'] && 'authorized' === $result['state'], 'credit close query waits 30 seconds and still maps its state', $note );

	// ── 請退款 ─────────────────────────────────────────────────────────────
	foreach ( [ 'R', 'N', 'E' ] as $action ) {
		$respond( http_build_query( [ 'MerchantID' => '3002607', 'MerchantTradeNo' => 'YSFIXTURE105', 'TradeNo' => 'PROVIDER105', 'RtnCode' => '1', 'RtnMsg' => '' ] ) );
		$result = $client->do_action_refund( 'YSFIXTURE105', 'PROVIDER105', 100.0, $action );
		[ $ok, $note ] = $sent( Settings::payment_do_action_endpoint(), [ 'lease', 'fence', 'remote' ] );
		$body = [];
		parse_str( (string) ( $GLOBALS['v105_calls'][0]['args']['body'] ?? '' ), $body );
		$assert( $ok && true === $result['success'] && $action === ( $body['Action'] ?? null ), "DoAction {$action} waits 30 seconds and is sent once", $note );
	}

	// ── 站內付 2.0 ─────────────────────────────────────────────────────────
	$ecpg      = new EcpgClient();
	$token     = 'https://ecpg-stage.ecpay.com.tw';
	$trade     = 'https://ecpayment-stage.ecpay.com.tw';
	$plain     = [ 'lease', 'fence', 'remote' ];
	$authorize = [ 'lease', 'fence', 'submitted', 'remote' ];
	foreach ( [
		'GetTokenbyTrade'         => [ $token . '/Merchant/GetTokenbyTrade', $plain, static fn (): array => $ecpg->get_token_by_trade( [ 'RememberCard' => 0 ] ) ],
		'GetTokenbyBindingCard'   => [ $token . '/Merchant/GetTokenbyBindingCard', $plain, static fn (): array => $ecpg->get_token_by_binding_card( [ 'RememberCard' => 1 ] ) ],
		'CreatePayment'           => [ $token . '/Merchant/CreatePayment', $authorize, static fn (): array => $ecpg->create_payment( 'pay-token', 'YSFIXTURE105' ) ],
		'CreateBindCard'          => [ $token . '/Merchant/CreateBindCard', $authorize, static fn (): array => $ecpg->create_bind_card( 'bind-token', 'YSC105' ) ],
		'CreatePaymentWithCardID' => [ $token . '/Merchant/CreatePaymentWithCardID', $authorize, static fn (): array => $ecpg->create_payment_with_card_id( [ 'BindCardID' => 'card-105' ] ) ],
		'GetMemberBindCard'       => [ $token . '/Merchant/GetMemberBindCard', $plain, static fn (): array => $ecpg->get_member_bind_card( 'YSC105' ) ],
		'DeleteMemberBindCard'    => [ $token . '/Merchant/DeleteMemberBindCard', $plain, static fn (): array => $ecpg->delete_member_bind_card( 'card-105' ) ],
		'QueryTrade'              => [ $trade . '/1.0.0/Cashier/QueryTrade', $plain, static fn (): array => $ecpg->query_trade( 'YSFIXTURE105' ) ],
	] as $name => [ $url, $events, $call ] ) {
		$respond( (string) json_encode( [ 'MerchantID' => '3002607', 'TransCode' => 1, 'TransMsg' => 'Success',
			'Data' => EcpgAesCodec::encrypt( [ 'RtnCode' => 1, 'RtnMsg' => 'Success' ], $credentials['hash_key'], $credentials['hash_iv'] ) ] ) );
		$result = $call();
		[ $ok, $note ] = $sent( $url, $events );
		$assert( $ok && EcpgClient::OUTCOME_SUCCESS === $result['outcome'], "ECPG {$name} waits 30 seconds with its original pre-send steps", $note );
	}

	echo "RESULT {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
