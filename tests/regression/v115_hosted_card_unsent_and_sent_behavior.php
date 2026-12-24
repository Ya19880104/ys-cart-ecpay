<?php
/**
 * 站內付在本站頁面刷卡：付款確認有沒有送到綠界，回報給核心（YS CART 3.0.6 的 ys_ec_page_payment_unsent、ys_ec_payment_charge_sent）。
 *
 *   U. 從來沒有送過付款確認 → 沒有送出；只要這一次付款有佔用或送出的紀錄、紀錄讀不懂，就不可以說沒有送出。
 *      續約單、自動扣款、別的付款方式、舊版開的付款、對不上目前這次付款的，一律原樣回傳。
 *   S. 付款確認送出後、還沒有結果 → 回報送出時間；已經交給銀行驗證、還沒送出、續約單等一律原樣回傳。
 *   L. 訂單已取消或逾時、或已經重新付款之後才送到的付款確認，不會呼叫綠界。
 *   C. 核心有 YSPaymentReturnCheck 時，用真的核心判斷能不能重新付款；沒有的核心不跑這一段。
 *
 * 核心的付款嘗試、派送、寫入與外掛的 EcpayPaymentAttempt、EcpgClient 都是真的，只有資料庫、設定與 HTTP 是替身。
 *
 * Run: YS_CORE_ROOT=<YS CART> php tests/regression/v115_hosted_card_unsent_and_sent_behavior.php
 */
declare(strict_types=1);

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	function wp_json_encode( $value ) { return json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }
	function current_time( string $type ): string { unset( $type ); return '2026-12-25 12:00:00'; }
	function __( string $text, string $domain = '' ): string { unset( $domain ); return $text; }
	function is_wp_error( mixed $value ): bool { unset( $value ); return false; }
	function wp_remote_retrieve_response_code( array $response ): int { return (int) $response['code']; }
	function wp_remote_retrieve_body( array $response ): string { return (string) $response['body']; }
	$GLOBALS['v115_remote'] = 0;
	function wp_remote_post( string $url, array $args ): array { unset( $url, $args ); ++$GLOBALS['v115_remote']; return [ 'code' => 500, 'body' => '' ]; }
	$GLOBALS['v115_filters'] = [];
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		foreach ( $GLOBALS['v115_filters'][ $hook ] ?? [] as $callback ) { $value = $callback( $value, ...$args ); }
		return $value;
	}

	require_once __DIR__ . '/fixtures/payment_detail_wpdb_adapter.php';

	/** 訂單列的狀態、付款方式、金額不同時，寫入條件不成立。 */
	final class V115Wpdb extends PaymentDetailWpdbAdapter {
		public function query( string $sql ): int|false {
			if ( preg_match( "/AND\\s+(?:BINARY\\s+)?status\\s*=\\s*(?:BINARY\\s+)?'([^']*)'/i", $sql, $match ) && $match[1] !== $this->columns['status'] ) {
				return 0;
			}
			return parent::query( $sql );
		}
	}
}

namespace YangSheep\Ecommerce\Models {
	class YSOrder {
		public static function table(): string { return 'wp_ys_ec_orders'; }
		public static function forget( int $id ): void { unset( $id ); }
		public static function find( int $id ): ?object {
			global $wpdb;
			return (object) ( [ 'id' => $id, 'payment_detail' => $wpdb->value ] + $wpdb->columns );
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	class YSLogger {
		public static function __callStatic( string $name, array $arguments ): void { unset( $name, $arguments ); }
	}
}

namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		// 固定的合成密碼材料；不讀環境、檔案或真實設定。
		public static array $credentials = [ 'merchant_id' => '3002607', 'hash_key' => '0123456789abcdef', 'hash_iv' => 'fedcba9876543210', 'test_mode' => true ];
		public static function payment_credentials(): array { return self::$credentials; }
	}
	final class ProviderMaintenanceLock {
		public static bool $ready = true;
		public static function reader_lease(): ?object { return self::$ready ? (object) [ 'token' => 'fixture-reader' ] : null; }
		public static function reader_fence( string $token ): bool { return self::$ready && 'fixture-reader' === $token; }
	}
}

namespace {
	use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt as Attempt;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch as Dispatch;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo as References;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentReturnCheck as ReturnCheck;
	use YangSheep\YSCartEcpay\Ecpg\EcpgClient;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt as Ecpay;
	use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;

	$core = (string) getenv( 'YS_CORE_ROOT' );
	if ( '' === $core || ! is_file( $core . '/src/Services/Payment/YSPaymentAttempt.php' ) ) {
		fwrite( STDERR, "YS_CORE_ROOT must name a YS CART source tree.\n" );
		exit( 2 );
	}
	$provider = dirname( __DIR__, 2 );
	spl_autoload_register( static function ( string $class ) use ( $core, $provider ): void {
		foreach ( [ 'YangSheep\\YSCartEcpay\\' => $provider, 'YangSheep\\Ecommerce\\' => $core ] as $prefix => $root ) {
			if ( ! str_starts_with( $class, $prefix ) ) { continue; }
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) { require_once $file; }
			return;
		}
	} );

	$gateway      = 'ys_ec_ecpay_ecpg_credit';
	$mtn          = 'YS20261225001';
	$has_ledger   = class_exists( References::class );
	$has_check    = class_exists( ReturnCheck::class ) && defined( Dispatch::class . '::PAGE_PAYMENT_UNSENT_FILTER' );
	$history_keys = Ecpay::contribute_history_keys( [], $gateway );
	echo 'CORE issued-number ledger: ' . ( $has_ledger ? 'yes' : 'no' ) . ', hosted-card return check: ' . ( $has_check ? 'yes' : 'no' ) . "\n";

	$pass  = 0;
	$fail  = 0;
	$check = static function ( string $label, bool $ok, mixed $diag = null ) use ( &$pass, &$fail ): void {
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' ' . json_encode( $diag, JSON_UNESCAPED_UNICODE ) ) . "\n";
		$ok ? ++$pass : ++$fail;
	};

	/** 顧客剛被送到本站付款頁、還沒按付款的那張訂單；$issued：編號由有登記的版本發出。 */
	$make = static function ( string $number, array $before = [], bool $issued = true ) use ( $gateway, $has_ledger, $history_keys ): array {
		$detail = Attempt::begin( $before, 'ecpay', $gateway, $history_keys, $number );
		$made   = Dispatch::make( 7, Attempt::current( $detail ), $gateway );
		$now    = time();
		$detail[ Dispatch::KEY ] = [ 'state' => Dispatch::STATE_SUBMITTED, 'submitted_at' => $now, 'payable_handoff' => [
			'kind' => 'provider', 'operation_key' => $made['operation_key'], 'nonce' => str_repeat( 'a', 32 ), 'claimed_at' => $now,
		] ] + $made['record'];
		if ( $has_ledger && $issued && ! References::remember( $detail, 'ecpay', $made['operation_key'], $number ) ) {
			throw new RuntimeException( 'The fixture number was not recorded.' );
		}
		return array_replace( $detail, [
			'mer_trade_no'            => $number,
			'ecpay_merchant_trade_no' => $number,
			'ecpay_operation_key'     => $made['operation_key'],
			'ecpay_charged_amount'    => 100,
			'ecpay_environment'       => 'stage',
			'ecpay_merchant_id'       => '3002607',
			'payment_provider'        => 'ecpay',
			'payment_method'          => $gateway,
			'ecpay_ecpg_flow'         => 'pay',
			'ecpay_ecpg_member_id'    => '',
		] );
	};
	$seed = static function ( array $detail, string $status = 'pending' ) use ( $gateway ): V115Wpdb {
		global $wpdb;
		$wpdb = new V115Wpdb();
		$wpdb->value   = wp_json_encode( $detail );
		$wpdb->columns = [ 'status' => $status, 'gateway_id' => $gateway, 'payment_method' => $gateway, 'gateway_trade_no' => '', 'total' => '100', 'currency' => 'TWD' ];
		return $wpdb;
	};
	$stored = static fn (): array => json_decode( (string) $GLOBALS['wpdb']->value, true );
	$with   = static function ( array $detail, mixed $authorization ): array {
		$detail[ Dispatch::KEY ]['ecpay_browser_authorization'] = $authorization;
		return $detail;
	};
	$unsent = static fn ( array $detail, string $name = 'ecpay', string $id = 'ys_ec_ecpay_ecpg_credit' ): array => [
		Ecpay::hosted_card_unsent( false, $detail, $name, $id ), Ecpay::hosted_card_unsent( 'kept', $detail, $name, $id ),
	];
	$charge = static fn ( array $detail, string $name = 'ecpay', string $id = 'ys_ec_ecpay_ecpg_credit' ): array => [
		Ecpay::hosted_card_charge_sent( null, $detail, $name, $id ), Ecpay::hosted_card_charge_sent( 'kept', $detail, $name, $id ),
	];
	$kept_unsent = [ false, 'kept' ];
	$kept_charge = [ null, 'kept' ];

	$fresh   = $make( $mtn );
	$fp      = Ecpay::browser_fingerprint( $fresh );
	$sent_at = time() - 30;
	$claim   = [ 'nonce' => str_repeat( 'b', 32 ), 'kind' => 'confirm', 'fingerprint' => $fp, 'operation_key' => $fresh['ecpay_operation_key'], 'claimed_at' => $sent_at ];
	$sent    = $with( $fresh, $claim + [ 'state' => 'sent', 'sent_at' => $sent_at ] );

	// U. 有沒有送出過付款確認。沒有登記功能的核心沒有這個接點，證明不了是哪一版開的付款，所以一律原樣回傳。
	$yes = $has_ledger ? [ true, true ] : $kept_unsent;
	$check( 'U the card page was opened and nothing was confirmed: reported as not sent', $yes === $unsent( $fresh ), $unsent( $fresh ) );
	$check( 'U a first subscription order that also binds the card is reported the same way', $yes === $unsent( [ 'ecpay_ecpg_flow' => 'bind' ] + $fresh ), $unsent( [ 'ecpay_ecpg_flow' => 'bind' ] + $fresh ) );
	foreach ( [
		'the confirmation is being prepared' => $claim + [ 'state' => 'reserved' ],
		'the confirmation was sent'          => $claim + [ 'state' => 'sent', 'sent_at' => $sent_at ],
		'the customer is at the bank'        => $claim + [ 'state' => 'handed_off', 'sent_at' => $sent_at ],
		'an unknown state'                   => $claim + [ 'state' => 'later' ],
		'a record without a state'           => $claim,
		'an empty record'                    => [],
		'a record that is text'              => 'sent',
		'a record that is null'              => null,
	] as $name => $authorization ) {
		$answer = $unsent( $with( $fresh, $authorization ) );
		$check( "U {$name}: never reported as not sent", $kept_unsent === $answer, $answer );
	}
	$renewal = [ 'type' => 'subscription_renewal' ] + $fresh;
	foreach ( [
		'a renewal order the customer pays'   => [ $renewal ],
		'an automatic renewal charge'         => [ [ 'ecpay_ecpg_flow' => 'token_charge' ] + $fresh ],
		'a payment without a hosted flow'     => [ array_diff_key( $fresh, [ 'ecpay_ecpg_flow' => 1 ] ) ],
		'an ECPay payment on their own page'  => [ $fresh, 'ecpay', 'ys_ec_ecpay_credit' ],
		'another provider'                    => [ $fresh, 'payuni', 'ys_ec_payuni_credit' ],
		'another provider, same method id'    => [ $fresh, 'other' ],
		'a payment opened by an older version' => [ $make( $mtn, [], false ) ],
		'facts from another payment attempt'  => [ [ 'ecpay_operation_key' => str_repeat( 'c', 64 ) ] + $fresh ],
		'a number from another attempt'       => [ [ 'ecpay_merchant_trade_no' => 'YS20261225009' ] + $fresh ],
		'an empty payment record'             => [ [] ],
	] as $name => $arguments ) {
		$answer = $unsent( ...$arguments );
		$check( "U {$name}: the value from Core is returned unchanged", $kept_unsent === $answer, $answer );
	}

	// 舊版開的付款頁，顧客升級後再打開：補上這次付款的編號，但仍證明不了沒有送出過。
	$legacy = $make( $mtn, [], false );
	$legacy[ Attempt::KEY ]['id'] = '';
	$seed( $legacy );
	$migrated = Ecpay::migrate_hosted_identity( 7, $gateway );
	$check( 'U an older payment page reopened after the update is still not reported as not sent', $mtn === ( $migrated['merchant_trade_no'] ?? null ) && $kept_unsent === $unsent( $stored() ), [ $migrated, $unsent( $stored() ) ] );

	// S. 送出時間。
	$expected = [ 'first' => $sent_at, 'last' => $sent_at, 'name' => '' ];
	$check( 'S the confirmation was sent and there is no result: the time is reported', [ $expected, $expected ] === $charge( $sent ), $charge( $sent ) );
	foreach ( [
		'nothing was confirmed'              => [ $fresh ],
		'the confirmation is being prepared' => [ $with( $fresh, $claim + [ 'state' => 'reserved' ] ) ],
		'the customer is at the bank'        => [ $with( $fresh, $claim + [ 'state' => 'handed_off', 'sent_at' => $sent_at ] ) ],
		'the time is missing'                => [ $with( $fresh, $claim + [ 'state' => 'sent' ] ) ],
		'the time is text'                   => [ $with( $fresh, $claim + [ 'state' => 'sent', 'sent_at' => (string) $sent_at ] ) ],
		'the time is zero'                   => [ $with( $fresh, $claim + [ 'state' => 'sent', 'sent_at' => 0 ] ) ],
		'the record is text'                 => [ $with( $fresh, 'sent' ) ],
		'a renewal order the customer pays'  => [ [ 'type' => 'subscription_renewal' ] + $sent ],
		'another ECPay method'               => [ $sent, 'ecpay', 'ys_ec_ecpay_credit' ],
		'another provider'                   => [ $sent, 'other' ],
	] as $name => $arguments ) {
		$answer = $charge( ...$arguments );
		$check( "S {$name}: the value from Core is returned unchanged", $kept_charge === $answer, $answer );
	}
	$check( 'S arguments that are not a payment are returned unchanged', false === Ecpay::hosted_card_unsent( false, 'x', null, [] ) && null === Ecpay::hosted_card_charge_sent( null, null, 'ecpay', $gateway ) );

	// L. 用真的佔用、送出與客戶端走一次；$between：佔用之後、送出之前發生的事。
	$confirm = static function ( ?callable $between = null, ?callable $at_send = null ) use ( $gateway, $mtn, $fp ): array {
		$GLOBALS['v115_remote'] = 0;
		$nonce = Ecpay::claim_browser_authorization( 7, $gateway, $mtn, $fp, 'confirm' );
		if ( null !== $between ) { $between( $GLOBALS['wpdb'] ); }
		if ( '' === $nonce ) { return [ 'claimed' => false, 'sent' => false, 'remote' => $GLOBALS['v115_remote'] ]; }
		$result = ( new EcpgClient() )->create_payment( 'fixture-pay-token', $mtn, static function () use ( $gateway, $mtn, $fp, $nonce, $at_send ): bool {
			if ( null !== $at_send ) { $at_send( $GLOBALS['wpdb'] ); }
			return Ecpay::authorize_browser_send( 7, $gateway, $mtn, $fp, $nonce );
		} );
		if ( empty( $result['sent'] ) && EcpgClient::OUTCOME_REJECTED === $result['outcome'] ) {
			Ecpay::release_browser_authorization( 7, $gateway, $mtn, $fp, $nonce );
		}
		return [ 'claimed' => true, 'sent' => (bool) $result['sent'], 'remote' => $GLOBALS['v115_remote'] ];
	};
	$seed( $fresh );
	$answer = $confirm();
	$state  = $stored()[ Dispatch::KEY ]['ecpay_browser_authorization'] ?? [];
	$check( 'L a normal confirmation reaches ECPay once, and the sending time was written first', [ 'claimed' => true, 'sent' => true, 'remote' => 1 ] === $answer && 'sent' === ( $state['state'] ?? null ) && is_int( $state['sent_at'] ?? null ) && $kept_unsent === $unsent( $stored() ) && $state['sent_at'] === ( $charge( $stored() )[0]['first'] ?? null ), [ $answer, $state ] );

	$seed( $fresh );
	ProviderMaintenanceLock::$ready = false;
	$answer = $confirm();
	ProviderMaintenanceLock::$ready = true;
	$check( 'L a confirmation stopped before ECPay leaves no trace and is reported as not sent', [ 'claimed' => true, 'sent' => false, 'remote' => 0 ] === $answer && $yes === $unsent( $stored() ), [ $answer, $unsent( $stored() ) ] );

	$successor = $make( 'YS20261225002', $fresh );
	$repaid    = static function ( V115Wpdb $db ) use ( $successor ): void { $db->value = wp_json_encode( $successor ); };
	foreach ( [ 'cancelled', 'timeout' ] as $status ) {
		$close = static function ( V115Wpdb $db ) use ( $status ): void { $db->columns['status'] = $status; };
		$seed( $fresh, $status );
		$answer = $confirm();
		$check( "L the order is already {$status}: the confirmation is refused without calling ECPay", [ 'claimed' => false, 'sent' => false, 'remote' => 0 ] === $answer && $fresh === $stored(), $answer );
		foreach ( [ 'before sending' => [ $close, null ], 'at the moment of sending' => [ null, $close ] ] as $when => $hooks ) {
			$seed( $fresh );
			$answer = $confirm( ...$hooks );
			$check( "L the order becomes {$status} {$when}: ECPay is not called", [ 'claimed' => true, 'sent' => false, 'remote' => 0 ] === $answer, $answer );
		}
	}
	$seed( $successor );
	$answer = $confirm();
	$check( 'L the customer already started another payment: the earlier page is refused without calling ECPay', [ 'claimed' => false, 'sent' => false, 'remote' => 0 ] === $answer && $successor === $stored(), $answer );
	foreach ( [ 'before sending' => [ $repaid, null ], 'at the moment of sending' => [ null, $repaid ] ] as $when => $hooks ) {
		$seed( $fresh );
		$answer = $confirm( ...$hooks );
		$check( "L the customer starts another payment {$when}: ECPay is not called and the new payment is untouched", [ 'claimed' => true, 'sent' => false, 'remote' => 0 ] === $answer && $successor === $stored(), $answer );
	}

	// C. 真的核心怎麼用這兩個回報。
	if ( $has_check ) {
		$view = static fn ( array $detail, ?int $now = null ): ?array => ReturnCheck::view( $detail, 7, '', $now );
		$hold = $fresh[ Dispatch::KEY ]['expires_at'];
		$check( 'C without the plugin answers Core has nothing to say about this payment', null === $view( $fresh ) && null === $view( $sent ), [ $view( $fresh ), $view( $sent ) ] );
		$GLOBALS['v115_filters'] = [
			Dispatch::PAGE_PAYMENT_UNSENT_FILTER => [ [ Ecpay::class, 'hosted_card_unsent' ] ],
			Dispatch::PAYMENT_CHARGE_SENT_FILTER => [ [ Ecpay::class, 'hosted_card_charge_sent' ] ],
			Dispatch::REDIRECT_LATE_SUCCESS_DECLARE_FILTER => [ static fn ( $declared, $name ) => 'ecpay' === $name ? true : $declared ],
		];
		$waiting = $view( $fresh, $hold - 1 );
		$open    = $view( $fresh, $hold );
		$check( 'C nothing was confirmed: paying again opens when the reservation ends', [ false, ReturnCheck::STATE_UNSENT, 1 ] === [ $waiting['open'] ?? null, $waiting['state'] ?? null, $waiting['retry_after'] ?? null ] && [ true, ReturnCheck::STATE_UNSENT ] === [ $open['open'] ?? null, $open['state'] ?? null ], [ $waiting, $open ] );
		$asked = $fresh;
		$asked[ ReturnCheck::KEY ] = [ 'schema' => 1, 'operation_key' => $fresh['ecpay_operation_key'], 'queries' => 1, 'queried_at' => $hold - 100, 'answered_at' => $hold - 100, 'state' => ReturnCheck::STATE_UNKNOWN ];
		$answer = $view( $asked, $hold - 99 );
		$check( 'C nothing was confirmed and ECPay has no such trade: paying again opens at once', [ true, ReturnCheck::STATE_UNSENT ] === [ $answer['open'] ?? null, $answer['state'] ?? null ], $answer );

		$sent_asked = $with( $asked, $sent[ Dispatch::KEY ]['ecpay_browser_authorization'] );
		$early      = $view( $sent_asked, $sent_at + 60 );
		$check( 'C the confirmation was sent and the result is not known: paying again stays closed', [ false, ReturnCheck::STATE_PROCESSING, '' ] === [ $early['open'] ?? null, $early['state'] ?? null, $early['charge'] ?? null ], $early );
		$answered = $sent_asked;
		$answered[ ReturnCheck::KEY ] = [ 'state' => ReturnCheck::STATE_UNPAID, 'queried_at' => $sent_at + 101, 'answered_at' => $sent_at + 101 ] + $answered[ ReturnCheck::KEY ];
		$answer = $view( $answered, $sent_at + 102 );
		$check( 'C ECPay says it is still unpaid after the sending has settled: paying again opens', [ true, ReturnCheck::STATE_UNPAID ] === [ $answer['open'] ?? null, $answer['state'] ?? null ], $answer );
		$bank = $view( $with( $asked, $claim + [ 'state' => 'handed_off', 'sent_at' => $sent_at ] ), $hold - 99 );
		$check( 'C the customer came back from the bank page: the ordinary rule, neither unsent nor waiting for a charge', [ true, ReturnCheck::STATE_UNKNOWN, null ] === [ $bank['open'] ?? null, $bank['state'] ?? null, $bank['charge'] ?? null ], $bank );

		// 續約單：核心原本的重新開放時間一格不變。
		$renewal_sent = [ 'type' => 'subscription_renewal' ] + $sent;
		$with_answers = [ $view( $renewal, $hold ), $view( $renewal_sent, $hold ), Dispatch::redirect_handoff( $renewal, 7, '' ), Dispatch::redirect_handoff( $renewal_sent, 7, '' ) ];
		$declared     = $GLOBALS['v115_filters'][ Dispatch::REDIRECT_LATE_SUCCESS_DECLARE_FILTER ];
		$GLOBALS['v115_filters'] = [ Dispatch::REDIRECT_LATE_SUCCESS_DECLARE_FILTER => $declared ];
		$without      = [ $view( $renewal, $hold ), $view( $renewal_sent, $hold ), Dispatch::redirect_handoff( $renewal, 7, '' ), Dispatch::redirect_handoff( $renewal_sent, 7, '' ) ];
		$check( 'C renewal orders the customer pays: exactly the same as before', $without === $with_answers && is_int( $without[2]['auto_reopen_at'] ?? null ), [ $without, $with_answers ] );
	}

	echo "v115 hosted card unsent and sent PASS={$pass} FAIL={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
