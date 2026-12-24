<?php
/**
 * 綠界送來「已付款」，但金額或編號和訂單對不上：交給核心留訂單備註、寄店家信（YS CART 3.0.6
 * YSPaymentSettlementPolicy::notify_unmatched_payment()），不用等查單排程。
 *
 * 一般綠界通知（/ecpay/notify）與站內付（EcpgSettlement::apply()，ReturnURL／OrderResultURL）各一段。期望（全部手寫）：
 *   - 只有 RtnCode 1、不是模擬付款才交給核心；付款失敗、取號通知、模擬付款的金額不符照舊，只回覆。
 *   - 通知的 MerchantTradeNo 不是訂單目前那一次時帶 earlier_attempt＝true，核心才不會因為目前這一次失敗就開放重新付款。
 *   - 給綠界的回覆與原本相同；核心沒有這支時也相同。
 *   - 核心沒有這支（3.0.5.x）時外掛在訂單加一則備註，重送不重複；連 with_note() 都沒有的更舊核心什麼都不寫。
 * 控制器、站內付入帳、晚到通知、付款嘗試的歸屬判斷都是真的；核心、查單、寫入是替身。每格各開一個子程序（控制器會 exit）。
 *
 * Run: php -n -d sys_temp_dir=<暫存目錄> tests/regression/v111_ecpay_received_unmatched_notice_behavior.php
 */
declare(strict_types=1);

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );

	final class WP_REST_Request {
		public function __construct( private array $params ) {}
		public function get_params(): array { return $this->params; }
		public function get_body_params(): array { return $this->params; }
	}
	function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
	function __( string $text, string $domain = '' ): string { unset( $domain ); return $text; }
	function current_time( string $type ): string { unset( $type ); return '2026-12-22 08:00:00'; }
	function do_action( string $hook, mixed ...$args ): void { unset( $hook, $args ); }
	function status_header( int $status ): void { $GLOBALS['v111']['http'] = $status; }

	/** 目前那一次＝NOWMTN、建單 100；先前那一次＝OLDMTN、建單 100。值＝和預設不同的部分。 */
	function v111_cells(): array {
		$facts = static fn ( string $trade, string $mer, mixed $amount, bool $earlier ): array => [
			'provider_name' => '綠界', 'trade_no' => $trade, 'mer_trade_no' => $mer, 'paid_amount_raw' => $amount, 'currency' => 'TWD', 'earlier_attempt' => $earlier,
		];
		$aio  = static fn ( string $body, int $http, ?array $told, array $params, array $more = [] ): array => [ 'expect' => [ 'body' => $body, 'http' => $http, 'told' => $told ], 'params' => $params ] + $more;
		$ecpg = static fn ( string $status, ?array $told, array $data, array $more = [] ): array => [ 'expect' => [ 'body' => $status, 'http' => 0, 'told' => $told ], 'data' => $data ] + $more;
		$mismatch = '0|Amount Mismatch';
		$note     = static fn ( string $amount ): string => '綠界回報付款成功（綠界訂單編號 NOWMTN，交易編號 TRADE-1，金額 ' . $amount . '），但金額或編號和這張訂單對不上，沒有入帳，訂單狀態沒有改變，也不會自動退款。請到綠界後台核對並人工處理。';
		return [
			'N1 the current payment, another amount'           => $aio( $mismatch, 400, $facts( 'TRADE-1', 'NOWMTN', '90', false ), [ 'TradeAmt' => '90' ] ),
			'N2 an earlier payment, another amount'            => $aio( $mismatch, 400, $facts( 'TRADE-1', 'OLDMTN', '90', true ), [ 'MerchantTradeNo' => 'OLDMTN', 'TradeAmt' => '90' ] ),
			'N3 paid without an amount'                        => $aio( $mismatch, 400, $facts( 'TRADE-1', 'NOWMTN', null, false ), [ 'TradeAmt' => null ] ),
			'N4 a failed payment, another amount'              => $aio( $mismatch, 400, null, [ 'RtnCode' => '10100058', 'TradeAmt' => '90' ] ),
			'N5 a simulated payment, another amount'           => $aio( '1|OK', 200, null, [ 'SimulatePaid' => '1', 'TradeAmt' => '90' ] ),
			'N6 a payment code issued, another amount'         => $aio( $mismatch, 400, null, [ 'RtnCode' => '2', 'TradeAmt' => '90', 'PaymentType' => 'ATM_TAISHIN' ], [ 'route' => 'payment_info' ] ),
			'N7 the amount matches'                            => $aio( '1|OK', 200, null, [], [ 'history' => false, 'paid' => 1 ] ),
			'N8 paid without a transaction number'             => $aio( '0|Persist Failed', 500, $facts( '', 'NOWMTN', '100', false ), [ 'TradeNo' => '' ], [ 'history' => false ] ),
			'N9 an earlier bank transfer, another amount'      => $aio( '1|OK', 200, $facts( 'TRADE-1', 'OLDMTN', '90', true ), [ 'MerchantTradeNo' => 'OLDMTN', 'TradeAmt' => '90', 'PaymentType' => 'ATM_TAISHIN' ], [ 'ledger' => true ] ),
			'N10 the earlier bank transfer failed'             => $aio( '1|OK', 200, null, [ 'MerchantTradeNo' => 'OLDMTN', 'RtnCode' => '10100058', 'TradeAmt' => '90', 'PaymentType' => 'ATM_TAISHIN' ], [ 'ledger' => true ] ),
			'N11 an earlier payment, the query says otherwise' => $aio( '0|Persist Failed', 500, $facts( 'TRADE-1', 'OLDMTN', '100', true ), [ 'MerchantTradeNo' => 'OLDMTN' ], [ 'query' => [ 'TradeAmt' => '90' ] ] ),
			'N12 an earlier payment, the query says unpaid'    => $aio( '0|Verification Pending', 500, null, [ 'MerchantTradeNo' => 'OLDMTN' ], [ 'query' => [ 'TradeStatus' => '0' ] ] ),
			'N13 a Core without the entry'                     => $aio( $mismatch, 400, null, [ 'TradeAmt' => '90' ], [ 'legacy' => true, 'notes' => [ $note( '90' ) ] ] ),
			'N14 Core leaves no note'                          => $aio( $mismatch, 400, $facts( 'TRADE-1', 'NOWMTN', '90', false ), [ 'TradeAmt' => '90' ], [ 'noted' => false, 'warned' => true ] ),
			'N15 a Core without the entry, sent again'         => $aio( $mismatch, 400, null, [ 'TradeAmt' => '90' ], [ 'legacy' => true, 'noted_before' => $note( '90' ), 'notes' => [ $note( '90' ) ] ] ),
			'N16 a Core without the entry, no amount'          => $aio( $mismatch, 400, null, [ 'TradeAmt' => null ], [ 'legacy' => true, 'notes' => [ $note( '不明' ) ] ] ),
			'N17 a Core without the entry, a failed payment'   => $aio( $mismatch, 400, null, [ 'RtnCode' => '10100058', 'TradeAmt' => '90' ], [ 'legacy' => true ] ),
			'N18 an older Core without order notes'            => $aio( $mismatch, 400, null, [ 'TradeAmt' => '90' ], [ 'older' => true ] ),
			'N19 the order note cannot be written'             => $aio( $mismatch, 400, null, [ 'TradeAmt' => '90' ], [ 'legacy' => true, 'unwritable' => true, 'warned' => true ] ),

			'E1 the current payment, another amount'           => $ecpg( 'unapplied', $facts( 'TRADE-1', 'NOWMTN', 90, false ), [ 'TradeAmt' => 90 ] ),
			'E2 an earlier payment, another amount'            => $ecpg( 'unapplied', $facts( 'TRADE-1', 'OLDMTN', 90, true ), [ 'MerchantTradeNo' => 'OLDMTN', 'TradeAmt' => 90 ] ),
			'E3 the order is already closed'                   => $ecpg( 'unapplied', $facts( 'TRADE-1', 'NOWMTN', 90, false ), [ 'TradeAmt' => 90 ], [ 'status' => 'timeout' ] ),
			'E4 a failed payment, another amount'              => $ecpg( 'rejected', null, [ 'RtnCode' => 10100058, 'TradeAmt' => 90 ] ),
			'E5 a simulated payment, another amount'           => $ecpg( 'unapplied', null, [ 'SimulatePaid' => 1, 'TradeAmt' => 90 ] ),
			'E6 the trade exists but is not paid'              => $ecpg( 'rejected', null, [ 'TradeStatus' => '0', 'TradeAmt' => 90 ] ),
			'E7 the reply to our own request'                  => $ecpg( 'unapplied', null, [ 'TradeAmt' => 90 ], [ 'source' => 'ecpg_confirm' ] ),
			'E8 the query says otherwise'                      => $ecpg( 'unapplied', $facts( 'TRADE-1', 'NOWMTN', 100, false ), [], [ 'history' => false, 'query' => [ 'TradeAmt' => 90 ] ] ),
			'E9 paid without a transaction number'             => $ecpg( 'unapplied', $facts( '', 'NOWMTN', 100, false ), [ 'TradeNo' => '' ], [ 'history' => false ] ),
			'E10 an earlier payment, the query says otherwise' => $ecpg( 'unapplied', $facts( 'TRADE-1', 'OLDMTN', 100, true ), [ 'MerchantTradeNo' => 'OLDMTN' ], [ 'query' => [ 'TradeAmt' => 90 ] ] ),
			'E11 the browser comes back with the result'       => $ecpg( 'unapplied', $facts( 'TRADE-1', 'NOWMTN', 90, false ), [ 'TradeAmt' => 90 ], [ 'source' => 'ecpg_result' ] ),
			'E12 the query has no answer'                      => $ecpg( 'unverified', null, [], [ 'history' => false, 'query' => null ] ),
			'E13 a Core without the entry'                     => $ecpg( 'unapplied', null, [ 'TradeAmt' => 90 ], [ 'legacy' => true, 'notes' => [ $note( '90' ) ] ] ),
		];
	}
	$GLOBALS['v111_cell'] = '--child' === ( $argv[1] ?? '' ) ? ( v111_cells()[ (string) ( $argv[2] ?? '' ) ] ?? null ) : null;
}

namespace YangSheep\Ecommerce\DTOs {
	final class YSPaymentDetailDTO {
		private function __construct( private array $data ) {}
		public static function from_legacy_array( array $detail, string $fallback ): self { unset( $fallback ); return new self( $detail ); }
	}
}

namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		public static function forget( int $id ): void { unset( $id ); }
		public static function find( int $id ): ?object {
			$cell = $GLOBALS['v111_cell'];
			return 7 !== $id ? null : (object) [
				'id' => 7, 'status' => $cell['status'] ?? 'pending', 'total' => '100.00', 'currency' => 'TWD', 'gateway_id' => $GLOBALS['v111']['gateway'],
				'payment_method' => $GLOBALS['v111']['gateway'], 'gateway_trade_no' => '', 'customer_id' => 0, 'payment_detail' => json_encode( $GLOBALS['v111']['detail'] ),
			];
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	final class YSPaymentAttempt {
		public const KEY = 'ys_payment_attempt';
		public const HISTORY_KEY = 'ys_payment_attempt_history';
		public static function current( array $detail ): array { return is_array( $detail[ self::KEY ] ?? null ) ? $detail[ self::KEY ] : []; }
	}
	final class YSPaymentDispatch {
		public const KEY = 'ys_payment_dispatch';
		public const STATE_SUBMITTED = 'submitted';
		public const STATE_INDETERMINATE = 'indeterminate';
		public const STATE_TERMINAL = 'terminal';
		public static function current( array $detail ): array { return is_array( $detail[ self::KEY ] ?? null ) ? $detail[ self::KEY ] : []; }
		public static function state( array $detail ): string { return (string) ( self::current( $detail )['state'] ?? '' ); }
	}
	final class YSPaymentLifecycleService {
		public static function mark_paid( int $order_id, object $detail, string $source, ?callable $guard = null, array $options = [] ): array {
			unset( $order_id, $detail, $source, $guard, $options );
			++$GLOBALS['v111']['paid'];
			return [ 'success' => true, 'retryable' => false, 'outcome' => 'won', 'from' => 'pending', 'to' => 'processing' ];
		}
	}
	abstract class V111SettlementPolicy { public const CLOSED_UNPAID_STATUSES = [ 'cancelled', 'failed', 'timeout', 'abnormal', 'trash', 'refunded' ]; }
	if ( true === ( $GLOBALS['v111_cell']['older'] ?? false ) ) {
		final class YSPaymentSettlementPolicy extends V111SettlementPolicy {}
	} elseif ( true === ( $GLOBALS['v111_cell']['legacy'] ?? false ) ) {
		final class YSPaymentSettlementPolicy extends V111SettlementPolicy {
			public static function with_note( array $detail, string $note, string $type = 'warning' ): array {
				$detail['notes'][] = [ 'note' => $note, 'type' => $type, 'time' => current_time( 'mysql' ) ];
				return $detail;
			}
		}
	} else {
		final class YSPaymentSettlementPolicy extends V111SettlementPolicy {
			public static function notify_unmatched_payment( int $order_id, array $payment ): bool {
				$GLOBALS['v111']['told'][] = [ $order_id, $payment ];
				return $GLOBALS['v111_cell']['noted'] ?? true;
			}
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static function __callStatic( string $level, array $args ): void {
			if ( 'warning' === $level && str_contains( (string) $args[1], '核心沒有留下這一筆的訂單備註' ) ) { $GLOBALS['v111']['warned'] = true; }
		}
	}
}

namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		public static function payment_credentials(): array { return [ 'merchant_id' => 'SHOP', 'hash_key' => 'local-hash-key', 'hash_iv' => 'local-hash-iv', 'test_mode' => true ]; }
	}
	final class ProviderMaintenanceLock {
		public static function reader_lease(): object { return (object) [ 'token' => 'reader' ]; }
		public static function reader_fence( string $token ): bool { return 'reader' === $token; }
	}
	final class V111Write {
		public function __construct( private bool $written, private string $decision ) {}
		public function is_persisted(): bool { return $this->written; }
		public function is_aborted(): bool { return ! $this->written; }
		public function get_decision(): string { return $this->decision; }
	}
	final class OrderPaymentDetail {
		public static function read( int $order_id ): ?array { return 7 === $order_id ? $GLOBALS['v111']['detail'] : null; }
		public static function mutate( int $order_id, callable $mutator, mixed ...$rest ): V111Write {
			unset( $order_id, $rest );
			$decision = '';
			$next     = $mutator( $GLOBALS['v111']['detail'], 1, $decision );
			if ( true === ( $GLOBALS['v111_cell']['unwritable'] ?? false ) && isset( $next['notes'] ) ) { return new V111Write( false, '' ); }
			if ( is_array( $next ) ) { $GLOBALS['v111']['detail'] = $next; }
			return new V111Write( is_array( $next ), (string) $decision );
		}
	}
}

namespace YangSheep\YSCartEcpay\Payment {
	final class EcpayPaymentClient {
		public function query_trade( string $merchant_trade_no ): array {
			return [ 'success' => true, 'data' => ( $GLOBALS['v111_cell']['query'] ?? [] ) + [ 'MerchantID' => 'SHOP', 'MerchantTradeNo' => $merchant_trade_no, 'TradeStatus' => '1', 'TradeAmt' => '100', 'TradeNo' => 'TRADE-1' ] ];
		}
	}
}

namespace YangSheep\YSCartEcpay\Ecpg {
	final class EcpgClient {
		public const OUTCOME_SUCCESS = 'success';
		public const RTN_PENDING_CONFIRMATION = 10300066;
		public static function parse_result_code( mixed $value ): ?int { return is_int( $value ) ? $value : null; }
		public static function trade_status( array $data ): ?string { return isset( $data['OrderInfo']['TradeStatus'] ) ? (string) $data['OrderInfo']['TradeStatus'] : null; }
		public function query_trade( string $merchant_trade_no ): array {
			$cell = $GLOBALS['v111_cell'];
			if ( array_key_exists( 'query', $cell ) && null === $cell['query'] ) { return [ 'outcome' => 'indeterminate' ]; }
			return [ 'outcome' => self::OUTCOME_SUCCESS, 'credential_context' => [ 'merchant_id' => 'SHOP', 'environment' => 'stage' ],
				'data' => [ 'MerchantID' => 'SHOP', 'RtnCode' => 1, 'OrderInfo' => ( $cell['query'] ?? [] ) + [ 'MerchantTradeNo' => $merchant_trade_no, 'TradeNo' => 'TRADE-1', 'TradeAmt' => 100, 'TradeStatus' => '1' ] ] ];
		}
	}
}

namespace {
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\YSCartEcpay\Api\EcpayPaymentController;
	use YangSheep\YSCartEcpay\Ecpg\EcpgSettlement;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;

	if ( '--child' === ( $argv[1] ?? '' ) ) {
		$cell = $GLOBALS['v111_cell'];
		if ( ! is_array( $cell ) ) { exit( 3 ); }
		$root = dirname( __DIR__, 2 );
		foreach ( [ 'Support/CheckMacValue.php', 'Support/EcpayAmount.php', 'Ecpg/EcpgOrderContext.php', 'Payment/EcpayPaymentAttempt.php', 'Ecpg/EcpgSettlement.php', 'Payment/EcpayLatePaidNotify.php', 'Api/EcpayPaymentController.php' ] as $file ) { require_once $root . '/src/' . $file; }
		$ecpg    = isset( $cell['data'] );
		$gateway = $ecpg ? 'ys_ec_ecpay_ecpg_credit' : 'ys_ec_ecpay_credit';
		$fields  = static fn ( string $mtn, string $method ): array => [
			'mer_trade_no' => $mtn, 'ecpay_merchant_trade_no' => $mtn, 'ecpay_charged_amount' => 100, 'payment_provider' => 'ecpay',
			'payment_method' => $method, 'ecpay_merchant_id' => 'SHOP', 'ecpay_environment' => 'stage',
		];
		$detail = $fields( 'NOWMTN', $gateway );
		if ( false !== ( $cell['history'] ?? true ) ) {
			$detail['ys_payment_attempt_history'] = [ [ 'attempt' => [ 'provider' => 'ecpay', 'gateway_id' => $gateway ], 'fields' => $fields( 'OLDMTN', $gateway ) ] ];
		}
		if ( true === ( $cell['ledger'] ?? false ) ) {
			// 先前那一次是 ATM：外掛在換成另一種付款時留下的憑據。
			$digest = static fn ( string $value ): string => hash( 'sha256', $value );
			$entry  = [
				'schema' => 1, 'order_id' => 7, 'provider' => 'ecpay', 'gateway_id' => 'ys_ec_ecpay_atm', 'payment_family' => 'atm', 'mer_trade_no' => 'OLDMTN',
				'pay_no_digest' => $digest( 'pay' ), 'expire_digest' => $digest( 'expire' ), 'bank_digest' => $digest( 'bank' ), 'amount' => 100, 'currency' => 'TWD',
				'merchant_digest' => $digest( 'SHOP' ), 'environment' => 'stage', 'predecessor_generation' => 1, 'predecessor_nonce_digest' => $digest( 'nonce-1' ),
				'predecessor_dispatch_digest' => $digest( 'dispatch-1' ), 'successor_generation' => 2, 'successor_nonce_digest' => $digest( 'nonce-2' ),
				'successor_dispatch_digest' => $digest( 'dispatch-2' ), 'successor_gateway_id' => $gateway, 'archived_at' => '2026-12-21 08:00:00', 'state' => 'open',
				'last_action' => '', 'last_rtn_code' => '', 'last_trade_no' => '', 'last_trade_no_digest' => '', 'last_callback_evidence_digest' => '', 'last_callback_at' => null, 'anomalies' => [],
			];
			$entry['claim_digest'] = ( new ReflectionMethod( EcpayPaymentAttempt::class, 'late_claim_digest' ) )->invoke( null, $entry );
			$detail[ EcpayPaymentAttempt::LATE_SETTLEMENT_KEY ] = [ 'schema' => 1, 'entries' => [ hash( 'sha256', 'ecpay|7|OLDMTN' ) => $entry ] ];
		}
		if ( isset( $cell['noted_before'] ) ) { $detail['notes'] = [ [ 'note' => $cell['noted_before'], 'type' => 'warning', 'time' => '2026-12-22 07:59:00' ] ]; }
		$GLOBALS['v111'] = [ 'gateway' => $gateway, 'detail' => $detail, 'told' => [], 'paid' => 0, 'http' => 0, 'warned' => false ];
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public function prepare( string $sql, mixed ...$args ): string { unset( $args ); return $sql; }
			public function get_row( string $sql ): ?object { unset( $sql ); return YSOrder::find( 7 ); }
		};
		ob_start();
		register_shutdown_function( static function () use ( $argv ): void {
			file_put_contents( (string) $argv[3], json_encode( array_intersect_key( $GLOBALS['v111'], [ 'told' => 1, 'paid' => 1, 'http' => 1, 'warned' => 1 ] ) + [ 'notes' => array_column( $GLOBALS['v111']['detail']['notes'] ?? [], 'note' ) ], JSON_UNESCAPED_UNICODE ) );
		} );
		if ( $ecpg ) {
			$top    = [ 'RtnCode' => 1, 'SimulatePaid' => 1 ];
			$data   = array_intersect_key( $cell['data'], $top ) + [ 'MerchantID' => 'SHOP', 'RtnCode' => 1 ]
				+ [ 'OrderInfo' => array_diff_key( $cell['data'], $top ) + [ 'MerchantTradeNo' => 'NOWMTN', 'TradeNo' => 'TRADE-1', 'TradeAmt' => 100, 'TradeStatus' => '1' ], 'CardInfo' => [] ];
			$result = EcpgSettlement::apply( YSOrder::find( 7 ), $data, $cell['source'] ?? 'ecpg_return', [ 'merchant_id' => 'SHOP', 'environment' => 'stage' ] );
			ob_end_clean();
			echo $result['status'];
			exit( 0 );
		}
		$params = array_filter( $cell['params'] + [
			'MerchantID' => 'SHOP', 'MerchantTradeNo' => 'NOWMTN', 'TradeNo' => 'TRADE-1', 'TradeAmt' => '100', 'RtnCode' => '1', 'PaymentType' => 'Credit_CreditCard', 'SimulatePaid' => '0',
		], static fn ( mixed $value ): bool => null !== $value );
		$params['CheckMacValue'] = CheckMacValue::generate( $params, 'local-hash-key', 'local-hash-iv', 'sha256' );
		( new EcpayPaymentController() )->{ $cell['route'] ?? 'notify' }( new WP_REST_Request( $params ) );
		exit( 97 );
	}

	$pass = 0;
	$fail = 0;
	foreach ( v111_cells() as $name => $cell ) {
		$file    = (string) tempnam( sys_get_temp_dir(), 'ys-v111-' );
		$process = proc_open( [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), __FILE__, '--child', $name, $file ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		$body    = (string) stream_get_contents( $pipes[1] );
		$errors  = (string) stream_get_contents( $pipes[2] );
		$code    = proc_close( $process );
		$got     = json_decode( (string) file_get_contents( $file ), true );
		unlink( $file );
		$told = null === $cell['expect']['told'] ? [] : [ [ 7, $cell['expect']['told'] ] ];
		$ok   = 0 === $code && '' === $errors && $body === $cell['expect']['body'] && is_array( $got ) && $cell['expect']['http'] === $got['http']
			&& $told === $got['told'] && ( $cell['paid'] ?? 0 ) === $got['paid'] && ( $cell['warned'] ?? false ) === $got['warned']
			&& ( $cell['notes'] ?? [] ) === $got['notes'];
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok ? '' : ' ' . json_encode( [ $body, $code, substr( $errors, 0, 400 ), $got ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n";
	}
	echo "v111 ECPay paid but unmatched PASS={$pass} FAIL={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
