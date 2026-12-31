<?php
/**
 * v125 — 店家處理過的那筆付款，綠界又通知一次：回 1|OK、不查單、不寫訂單、不通知店家（YS CART 3.0.7 起）。
 *
 * 一般綠界（EcpayPaymentController::notify()／payment_info()）與站內付（EcpgSettlement::apply()）都經過。訂單列是測試站的真列
 * （fixtures/used_code_repay_rows.json），寫入走真核心 YSPaymentDetailStore 加記憶體資料庫，writes 數的是真的 UPDATE。
 * 每一格開一個子行程（控制器回覆後會結束行程），事件只記：query＝向綠界查單、mark_paid／credit＝交核心入帳。
 *
 * 沒有 YSUsedPaymentCode 的核心：每一格都和 0.5.19 相同（會查單、留記錄）。
 *
 * Run: YS_CORE_ROOT=<YS CART 原始碼> php tests/regression/v125_used_code_notify_behavior.php
 */

declare(strict_types=1);

namespace {
	require_once __DIR__ . '/fixtures/used_code_core.php';
	require_once __DIR__ . '/fixtures/child_output.php';

	$GLOBALS['used_code_events'] = [];
	function used_code_event( string $event ): void { $GLOBALS['used_code_events'][] = $event; }
	function status_header( int $status ): void { $GLOBALS['used_code_status'] = $status; }
	function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
	function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function wp_remote_post( string $url, array $args = [] ): WP_Error { unset( $url, $args ); used_code_event( 'query' ); return new WP_Error(); }

	final class WP_Error {
		public function get_error_message(): string { return 'fixture: 沒有連線'; }
	}
	final class WP_REST_Request {
		/** @param array<string,string> $params */
		public function __construct( private array $params ) {}
		/** @return array<string,string> */
		public function get_params(): array { return $this->params; }
		/** @return array<string,string> */
		public function get_body_params(): array { return $this->params; }
	}
}

namespace YangSheep\YSCartEcpay\Support {
	final class ProviderMaintenanceLock {
		public static function reader_lease(): object { return (object) [ 'token' => 'fixture-reader' ]; }
		public static function reader_fence( string $token ): bool { return 'fixture-reader' === $token; }
	}
}

namespace YangSheep\YSCartEcpay\Payment {
	final class EcpayPaymentClient {
		/** @return array<string,mixed> */
		public function query_trade( string $mtn ): array {
			\used_code_event( 'query' );
			return [ 'success' => true, 'mac_verified' => true, 'message' => '', 'data' => [ 'MerchantID' => '3002607', 'MerchantTradeNo' => $mtn, 'TradeStatus' => '1', 'TradeAmt' => '500', 'TradeNo' => $GLOBALS['used_code_params']['TradeNo'] ] ];
		}
	}
	final class EcpayPaymentOrderLookup {
		public static function find( string $mtn, bool $include_history = true ): ?object {
			unset( $include_history );
			$order = \YangSheep\Ecommerce\Models\YSOrder::find( (int) $GLOBALS['wpdb']->columns['id'] );
			return EcpayPaymentAttempt::identity_is_discoverable( json_decode( $order->payment_detail, true ), $mtn, (int) $order->id ) ? $order : null;
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	final class YSPaymentLifecycleService {
		/** @return array<string,mixed> */
		public static function mark_paid( int $order_id, object $detail, string $source, ?callable $guard = null, array $options = [] ): array {
			unset( $order_id, $source, $guard, $options );
			\used_code_event( 'mark_paid ' . (string) $detail->get( 'trade_no', '' ) );
			if ( isset( $GLOBALS['used_code_race'] ) ) {
				// 讀到付款明細之後、寫入之前，店家改回等候付款而且顧客已經換了新號。
				$GLOBALS['wpdb'] = new \UsedCodeWpdb( $GLOBALS['used_code_race'] );
				return [ 'success' => false, 'retryable' => false, 'outcome' => 'stale', 'from' => 'processing' ];
			}
			return [ 'success' => true, 'retryable' => false, 'outcome' => 'won', 'from' => 'offline_payment', 'to' => 'processing' ];
		}
		/** @return array<string,mixed> */
		public static function credit_superseded_payment( ...$args ): array {
			unset( $args );
			\used_code_event( 'credit' );
			return [ 'success' => true, 'retryable' => false, 'outcome' => 'idempotent' ];
		}
	}
}

namespace {
	use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt as Attempt;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch as Dispatch;
	use YangSheep\YSCartEcpay\Api\EcpayPaymentController;
	use YangSheep\YSCartEcpay\Ecpg\EcpgSettlement;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt as EcpayAttempt;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;

	const OTHER_TRADE = '26122699999999999';

	$used      = used_code_row( 'used' );
	$old_mtn   = (string) $used['payment_detail']['mer_trade_no'];
	$old_trade = (string) $used['payment_detail']['trade_no'];
	$reissued  = used_code_row( 'used_reissued' );
	$rotated   = used_code_row( 'used_rotated' );
	$ledger    = used_code_row( 'ledger_used' );
	$ledger_paid = $ledger;
	$next      = Attempt::begin( $ledger['payment_detail'], 'ecpay', $ledger['gateway_id'], EcpayAttempt::contribute_history_keys( [], $ledger['gateway_id'] ) );
	$next[ Dispatch::KEY ] = Dispatch::make( $ledger['id'], Attempt::current( $next ), $ledger['gateway_id'] )['record'];
	$ledger_paid['payment_detail']   = $next;
	$ledger_paid['status']           = 'pending';
	$ledger_paid['gateway_trade_no'] = '';
	/** 站內付信用卡的同一種列：付款方式換成站內付，其他不變。 */
	$ecpg = static fn ( array $row ): array => json_decode( str_replace( '"ys_ec_ecpay_atm"', '"ys_ec_ecpay_ecpg_credit"', wp_json_encode( $row ) ), true );

	$cases = [
		// 名稱 => [ 訂單列, 入口, 通知欄位, 3.0.7 期望（回覆／狀態碼／寫入／事件）, 較早核心期望（寫入為 null＝至少一次）]
		'還沒換號，同一筆再通知'             => [ $used, 'notify', [], [ '1|OK', 200, 0, [] ], [ '1|OK', 200, 0, [ 'mark_paid ' . $old_trade ] ] ],
		'換號中，同一筆再通知'               => [ $rotated, 'notify', [], [ '1|OK', 200, 0, [] ], [ '1|OK', 200, null, [ 'query', 'credit' ] ] ],
		'新號取好，同一筆再通知'             => [ $reissued, 'notify', [], [ '1|OK', 200, 0, [] ], [ '1|OK', 200, null, [ 'query', 'credit' ] ] ],
		'記在前一組付款紀錄的同一筆再通知'   => [ $ledger_paid, 'notify', [ 'MerchantTradeNo' => $ledger['payment_detail']['mer_trade_no'], 'TradeNo' => $ledger['payment_detail']['trade_no'] ], [ '1|OK', 200, 0, [] ], [ '1|OK', 200, null, [ 'credit' ] ] ],
		'舊號另外收到一筆'                   => [ $reissued, 'notify', [ 'TradeNo' => OTHER_TRADE ], [ '1|OK', 200, null, [ 'query', 'credit' ] ], null ],
		'舊號通知沒有交易編號'               => [ $reissued, 'notify', [ 'TradeNo' => '' ], [ '0|Persist Failed', 500, 0, [] ], null ],
		'寫入前訂單剛好換號'                 => [ used_code_row( 'issued' ), 'race', [], [ '1|OK', 200, 0, [ 'mark_paid ' . $old_trade ] ], [ '0|Persist Failed', 500, 0, [ 'mark_paid ' . $old_trade ] ] ],
		'舊號的付款失敗通知'                 => [ $reissued, 'notify', [ 'RtnCode' => '0', 'RtnMsg' => 'Failed' ], [ '1|OK', 200, 0, [] ], null ],
		'舊號的取號通知'                     => [ $reissued, 'payment_info', [ 'RtnCode' => '2', 'BankCode' => '005', 'vAccount' => '9103522175887271', 'ExpireDate' => '2026/12/31' ], [ '1|OK', 200, 0, [] ], null ],
		'新號付款成功'                       => [ $reissued, 'notify', [ 'MerchantTradeNo' => $reissued['payment_detail']['mer_trade_no'], 'TradeNo' => $reissued['payment_detail']['trade_no'] ], [ '1|OK', 200, 0, [ 'mark_paid ' . $reissued['payment_detail']['trade_no'] ] ], null ],
		'站內付：還沒換號，同一筆再通知'     => [ $ecpg( $used ), 'ecpg', [], [ 'already_paid', 0, 0, [] ], [ 'unverified', 0, 0, [ 'query' ] ] ],
		'站內付：換號之後，同一筆再通知'     => [ $ecpg( $reissued ), 'ecpg', [], [ 'already_paid', 0, 0, [] ], [ 'unverified', 0, 0, [ 'query' ] ] ],
		'站內付：舊號另外收到一筆'           => [ $ecpg( $reissued ), 'ecpg', [ 'TradeNo' => OTHER_TRADE ], [ 'unverified', 0, 0, [ 'query' ] ], null ],
	];
	$names  = array_keys( $cases );
	$params = static fn ( array $over ): array => $over + [
		'MerchantID' => '3002607', 'MerchantTradeNo' => $old_mtn, 'TradeAmt' => '500', 'RtnCode' => '1', 'RtnMsg' => 'Succeeded', 'TradeNo' => $old_trade,
		'PaymentType' => 'ATM_LAND', 'PaymentDate' => '2026/12/27 10:00:00', 'SimulatePaid' => '0',
	];

	if ( '--child' === ( $argv[1] ?? '' ) ) {
		[ $row, $entry, $over ] = $cases[ $names[ (int) $argv[2] ] ];
		$GLOBALS['wpdb']             = new UsedCodeWpdb( $row );
		$GLOBALS['used_code_params'] = $params( $over );
		$GLOBALS['used_code_status'] = 0;
		$GLOBALS['used_code_race']   = 'race' === $entry ? $rotated : null;
		register_shutdown_function( static function (): void {
			echo "\n@@" . wp_json_encode( [ 'status' => $GLOBALS['used_code_status'], 'writes' => $GLOBALS['wpdb']->updates, 'events' => $GLOBALS['used_code_events'], 'logs' => \YangSheep\Ecommerce\Utils\YSLogger::$lines ] );
		} );
		$wire = $GLOBALS['used_code_params'];
		if ( 'ecpg' === $entry ) {
			$result = EcpgSettlement::apply( \YangSheep\Ecommerce\Models\YSOrder::find( (int) $row['id'] ), [
				'MerchantID' => $wire['MerchantID'], 'RtnCode' => (int) $wire['RtnCode'], 'RtnMsg' => $wire['RtnMsg'],
				'OrderInfo'  => [ 'MerchantTradeNo' => $wire['MerchantTradeNo'], 'TradeNo' => $wire['TradeNo'], 'TradeAmt' => (int) $wire['TradeAmt'], 'TradeStatus' => '1' ],
			], 'ecpg_return', [ 'merchant_id' => '3002607', 'environment' => 'stage' ] );
			echo $result['status'];
			exit( 0 );
		}
		$wire['CheckMacValue'] = CheckMacValue::generate( $wire, 'fixture-hash-key', 'fixture-hash--iv', 'sha256' );
		$request = new WP_REST_Request( $wire );
		'payment_info' === $entry ? ( new EcpayPaymentController() )->payment_info( $request ) : ( new EcpayPaymentController() )->notify( $request );
		exit( 97 );
	}

	$new  = used_code_core_supported();
	$pass = 0;
	$fail = 0;
	$ini  = [];
	foreach ( [ 'extension_dir', 'error_reporting', 'display_errors', 'zend.assertions', 'memory_limit', 'sys_temp_dir' ] as $key ) {
		$ini[] = '-d';
		$ini[] = $key . '=' . ini_get( $key );
	}
	foreach ( [ 'mbstring', 'openssl' ] as $extension ) {
		if ( 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) && extension_loaded( $extension ) ) {
			array_push( $ini, '-d', 'extension=' . $extension );
		}
	}
	foreach ( $names as $index => $name ) {
		$process = proc_open( [ PHP_BINARY, '-n', ...$ini, __FILE__, '--child', (string) $index ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		$stdout  = (string) stream_get_contents( $pipes[1] );
		$stderr  = (string) stream_get_contents( $pipes[2] );
		$exit    = proc_close( $process );
		[ $body, $tail ] = explode( "\n@@", $stdout, 2 ) + [ '', '{}' ];
		$state   = json_decode( $tail, true ) ?: [];
		[ , , , $modern, $legacy ] = $cases[ $name ];
		$want    = $new || null === $legacy ? $modern : $legacy;
		$writes  = $state['writes'] ?? -1;
		$ok      = 0 === $exit && '' === $stderr && $want[0] === trim( $body ) && $want[1] === ( $state['status'] ?? null )
			&& ( null === $want[2] ? $writes > 0 : $want[2] === $writes ) && $want[3] === ( $state['events'] ?? null );
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n";
		if ( ! $ok ) {
			echo '  期望 ' . wp_json_encode( $want ) . "\n" . ecpay_child_output( [ $name => compact( 'exit', 'stderr', 'stdout' ) ] );
		}
	}
	echo "TOTAL {$pass} passed, {$fail} failed (" . ( $new ? 'YS CART 3.0.7' : '較早的 YS CART' ) . ")\n";
	exit( 0 === $fail ? 0 : 1 );
}
