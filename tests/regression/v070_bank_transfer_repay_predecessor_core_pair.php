<?php
/**
 * ECPAY-BANKID-302：用真核心與真綠界外掛測 OPEN 歷史繳費碼下的轉帳重付。
 *
 * YS_CORE_ROOT 指向要驗的核心。若該樹的 bank-family 測具已改版，
 * YS_CORE_BANK_FAMILY_FIXTURE 可另指原 b8deb183 的測具檔。只借用通過固定雜湊
 * 的 namespace 替身宣告（含 wpdb），程式與可用性判斷一律載入 YS_CORE_ROOT。
 * 沒有實際資料庫、WordPress 或供應商請求。
 */

declare(strict_types=1);

use YangSheep\Ecommerce\Gateways\Shopline\YSShoplineAttempt as ShoplineAttempt;
use YangSheep\Ecommerce\Gateways\Test\YSBankTransferGateway as BankGateway;
use YangSheep\Ecommerce\Gateways\YSGatewayRegistry as Registry;
use YangSheep\Ecommerce\Handlers\YSCheckoutHandler as Checkout;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Payment\YSBankTransferMethodId;
use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt as Attempt;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch as Dispatch;
use YangSheep\Ecommerce\YSEcommerce;
use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt as EcpayAttempt;
use YangSheep\YSCartEcpay\Support\Settings;

function bankid_pair_fixture( string $path ): void {
	$source = is_readable( $path ) ? file_get_contents( $path ) : false;
	if ( false === $source || '73b8822c60da8d9382fdf4200ec58bfa3aa6da82805619fc2a45cb2660a73be6' !== hash( 'sha256', $source ) ) {
		throw new RuntimeException( 'YS_CORE_BANK_FAMILY_FIXTURE 必須是 b8deb183 的原版測具' );
	}

	$source = str_replace( "\r\n", "\n", $source );
	$start = strpos( $source, 'declare(strict_types=1);' );
	$end = strpos( $source, "namespace {\n    \$root = dirname( __DIR__, 2 );" );
	$stub_start = strpos( $source, "\tfinal class YSCheckoutAvailabilityService {" );
	$stub_end = strpos( $source, "\tfinal class YSCheckoutOrderService {" );
	if ( false === $start || false === $end || false === $stub_start || false === $stub_end
		|| ! ( $start < $stub_start && $stub_start < $stub_end && $stub_end < $end ) ) {
		throw new RuntimeException( '核心測具的 namespace 或可用性替身錨點漂移' );
	}

	// Leave out the Core availability stub so S2 exercises the real listing.
	$fixture = substr( $source, $start, $stub_start - $start ) . substr( $source, $stub_end, $end - $stub_end );
	$row_reader = 'public function get_row( string $sql ) {';
	$order_model = 'class YSOrder {';
	if ( 1 !== substr_count( $fixture, $row_reader ) || 1 !== substr_count( $fixture, $order_model ) ) {
		throw new RuntimeException( '核心測具的訂單讀取替身錨點漂移' );
	}

	// 完整訂單讀取應含同一位會員與訂單資料，讓核心自己核對重付資格。
	$customer_order_read = <<<'PHP'
			if ( 'SELECT * FROM `wp_ys_ec_orders` WHERE id = 7 LIMIT 1' === $sql ) {
				return \YangSheep\Ecommerce\Models\YSOrder::find( 7 );
			}
PHP;
	$checked_order_read = <<<'PHP'
		public static function find_checked( int $id ): array {
			$order = self::find( $id );
			return $order ? [ 'status' => 'found', 'order' => $order ] : [ 'status' => 'missing' ];
		}
PHP;
	eval( str_replace(
		[ $row_reader, $order_model ],
		[ $row_reader . "\n" . $customer_order_read, $order_model . "\n" . $checked_order_read ],
		$fixture
	) );
}

function bankid_pair_setup( string $merchant ): void {
	global $wpdb;
	$wpdb = new wpdb();
	$GLOBALS['ys_current_user_id'] = 7;
	$GLOBALS['ys_actions'] = [];
	$GLOBALS['ys_options'] = [];
	$GLOBALS['v25700_c1_events'] = [];
	$GLOBALS['v25700_filters'] = [
		'ys_ec_repay_attempt_history_keys' => [ [ EcpayAttempt::class, 'contribute_history_keys' ] ],
	];
	YSOrder::$status = 'offline_payment';
	YSOrder::$status_writes = [];
	YSOrder::$update_calls = 0;
	YSOrder::$transition_calls = 0;
	YSOrder::$tks_calls = 0;

	$old = 'ys_ec_ecpay_atm';
	$order_id = 7;
	$mtn = 'YS7TATMOPEN1';
	$detail = Attempt::begin( [], 'ecpay', $old, [], $mtn );
	$made = Dispatch::make( $order_id, Attempt::current( $detail ), $old );
	$record = $made['record'];
	$record['state'] = Dispatch::STATE_SUBMITTED;
	$record['submitted_at'] = 1770000000;
	$record['payable_handoff'] = [
		'kind'          => 'provider',
		'operation_key' => $made['operation_key'],
		'nonce'         => str_repeat( 'c', 32 ),
		'claimed_at'    => 1770000001,
	];
	$detail[ Dispatch::KEY ] = $record;
	$detail += [
		'mer_trade_no'            => $mtn,
		'ecpay_merchant_trade_no' => $mtn,
		'ecpay_operation_key'     => $made['operation_key'],
		'ecpay_charged_amount'    => 100,
		'ecpay_environment'       => 'stage',
		'ecpay_merchant_id'       => $merchant,
		'payment_provider'        => 'ecpay',
		'payment_method'          => $old,
		'payment_type'            => 'ATM_TAISHIN',
		'trade_status'            => '2',
		'pay_no'                  => '0012345678901234',
		'expire_date'             => '2026/09/30 23:59:59',
		'bank_type'               => '812',
	];
	$wpdb->status = 'offline_payment';
	$wpdb->payment_method = $old;
	$wpdb->gateway_id = $old;
	$wpdb->gateway_trade_no = '';
	$wpdb->value = wp_json_encode( $detail );
}

function bankid_pair_submit( string $id ): array {
	return ( new ReflectionMethod( Checkout::class, 'process_repay' ) )->invoke( null, 7, [ 'payment_method' => $id ] );
}

function bankid_pair_begin( string $id ): array {
	// Match process_repay() rotation inputs while calling the locked gate directly.
	$order = YSOrder::find( 7 );
	$checkout = new ReflectionClass( Checkout::class );
	$history_keys = $checkout->getMethod( 'repay_attempt_identity_keys' )->invoke(
		null,
		array_values( array_unique( array_merge( $checkout->getConstant( 'REPAY_ATTEMPT_IDENTITY_KEYS' ), ShoplineAttempt::RECONCILIATION_IDENTITY_KEYS ) ) ),
		$order->gateway_id,
		$id,
		7
	);
	$purge_keys = array_values( array_unique( array_merge(
		$checkout->getConstant( 'REPAY_ATTEMPT_PURGE_KEYS' ),
		array_diff( ShoplineAttempt::PER_ATTEMPT_KEYS, ShoplineAttempt::RECONCILIATION_IDENTITY_KEYS )
	) ) );

	return $checkout->getMethod( 'begin_payment_dispatch' )->invoke(
		null,
		7,
		$id,
		$history_keys,
		$order->status,
		'pending',
		[ 'payment_method' => $id, 'gateway_id' => $id, 'gateway_trade_no' => '' ],
		$purge_keys,
		null,
		null,
		false,
		true,
		''
	);
}

function bankid_pair_snapshot(): array {
	global $wpdb;
	return [
		$wpdb->status,
		$wpdb->value,
		$wpdb->payment_method,
		$wpdb->gateway_id,
		$wpdb->gateway_trade_no,
		YSOrder::$status_writes,
		YSOrder::$update_calls,
		YSOrder::$transition_calls,
		YSOrder::$tks_calls,
	];
}

try {
	$core = (string) getenv( 'YS_CORE_ROOT' );
	$fixture = (string) getenv( 'YS_CORE_BANK_FAMILY_FIXTURE' );
	if ( '' === $core ) {
		throw new RuntimeException( '必須指定 YS_CORE_ROOT' );
	}
	bankid_pair_fixture( '' !== $fixture ? $fixture : $core . '/tests/regression/v30202_bank_transfer_family_behavior.php' );

	require_once $core . '/src/Services/Payment/YSBankTransferMethodId.php';
	if ( ! class_exists( YSBankTransferMethodId::class, false ) || ! method_exists( YSBankTransferMethodId::class, 'is_bank_transfer_id' ) ) {
		throw new RuntimeException( '新核心行程未載入真銀行轉帳判斷類別' );
	}
	echo "PASS S1 new Core bank transfer family capability loaded\n";

	require_once $core . '/tests/Support/src-autoload.php';
	foreach ( [
		'Services/Payment/YSPaymentDetailResult.php',
		'Services/Payment/YSPaymentDispatch.php',
		'Services/Payment/YSPaymentDetailStore.php',
		'Services/Payment/YSPaymentAttempt.php',
		'Utils/YSPriceHelper.php',
		'Gateways/Payuni/YSPayuniLateSettlement.php',
		'Services/Checkout/YSCheckoutTransactionFence.php',
		'Enums/YSPaymentType.php',
		'DTOs/YSPaymentDetailDTO.php',
		'Enums/YSOrderStatus.php',
		'Services/Payment/YSPaymentLifecycleService.php',
		'Settings/YSSettingsRepository.php',
		'Gateways/YSGatewayInterface.php',
		'Gateways/YSGatewayRegistry.php',
		'Gateways/Test/YSBankTransferGateway.php',
		'Services/Payment/YSOfflinePaymentInfo.php',
		'Services/Checkout/YSStockRestoreService.php',
		'Exceptions/YSCheckoutFieldException.php',
		'Services/Checkout/YSTemperatureLayerAvailabilityContext.php',
		'Services/Checkout/YSCheckoutStockAuthority.php',
		'Services/Checkout/YSCheckoutExtensionRegistryV1.php',
		'Services/Database/YSNativeTransactionTransportFactory.php',
		'Handlers/YSCheckoutHandler.php',
	] as $path ) {
		require_once $core . '/src/' . $path;
	}
	$provider = dirname( __DIR__, 2 );
	foreach ( [
		'Support/DetailWriteOutcome.php',
		'Support/OrderPaymentDetail.php',
		'Support/Settings.php',
		// 整合（27db9384）：付款嘗試的金額比對改走 EcpayAmount。
		'Support/EcpayAmount.php',
		'Payment/EcpayPaymentCatalog.php',
		'Payment/EcpayPaymentAttempt.php',
	] as $path ) {
		require_once $provider . '/src/' . $path;
	}

	$merchant = '3002607';
	$primary = 'ys_ec_bank_transfer';
	$extra = 'ys_ec_bank_transfer_3f9a01c2';
	$unregistered = 'ys_ec_bank_transfer_aaaaaaaa';
	$disabled = 'ys_ec_bank_transfer_bbbbbbbb';
	$first = [
		'bank_name'    => 'First Fixture Bank',
		'bank_code'    => '812',
		'account_no'   => '111000999888',
		'account_name' => 'First Fixture Merchant',
	];
	$second = [
		'bank_name'    => 'Second Fixture Bank',
		'bank_code'    => '822',
		'account_no'   => '222000999888',
		'account_name' => 'Second Fixture Merchant',
	];
	YSEcommerce::$settings = [
		Settings::PAYMENT_KEYS['merchant_id'] => $merchant,
		Settings::PAYMENT_KEYS['test_mode']   => '1',
		BankGateway::DESTINATION_SETTING     => wp_json_encode( $first ),
		'bank_transfer_methods'              => wp_json_encode( [
			'v' => 1,
			'primary' => [ 'title' => 'First transfer' ],
			'extra' => [
				[ 'id' => $extra, 'title' => 'Second transfer', 'created_at' => 1795000000 ] + $second,
				[ 'id' => $disabled, 'title' => 'Archived transfer', 'created_at' => 1795000000, 'archived_at' => 1795100000 ],
			],
		] ),
	];
	Registry::register( new BankGateway( $primary ) );
	Registry::register( new BankGateway( $extra ) );
	Registry::register( new BankGateway( $disabled ) );

	bankid_pair_setup( $merchant );
	$original = bankid_pair_submit( $primary );
	$after_first = json_decode( (string) $GLOBALS['wpdb']->value, true );
	$history = $after_first[ EcpayAttempt::LATE_SETTLEMENT_KEY ] ?? null;
	$entry = is_array( $history['entries'] ?? null ) ? array_values( $history['entries'] ) : [];
	if ( true !== ( $original['success'] ?? false ) || 1 !== count( $entry ) || 'open' !== ( $entry[0]['state'] ?? null )
		|| 'offline_payment' !== YSOrder::$status || $first['account_no'] !== ( $after_first['account_no'] ?? null ) ) {
		throw new RuntimeException( '主要方式正控未能先輪替真綠界 ATM 並交付靜態帳戶：'
			. wp_json_encode( [ 'result' => $original, 'entries' => count( $entry ), 'status' => YSOrder::$status ] ) );
	}
	echo "PASS P0 real Core primary submit generated one open ECPay predecessor and a static bank handoff\n";

	$pass = 2;
	$fail = 0;
	$check = static function ( bool $ok, string $label, array $diagnostic ) use ( &$pass, &$fail ): void {
		if ( $ok ) {
			++$pass;
			echo "PASS {$label}\n";
		} else {
			++$fail;
			echo "FAIL {$label} -- " . wp_json_encode( $diagnostic ) . "\n";
		}
	};

	// 「不要重複付款」的提醒由核心寫，核心 3.0.6 換了句子：舊句有「避免重複繳款」，新句有「請不要再付一次」。
	$warns = static fn( array $state ): bool => 1 === preg_match( '/避免重複繳款|請不要再付一次/u', (string) ( $state['warning'] ?? '' ) );

	$order = YSOrder::find( 7 );
	$before = bankid_pair_snapshot();
	$listing = Checkout::repay_payment_gateways( $order, [], false, false, 7 )['gateways'];
	$primary_view = Checkout::repay_view_state( $order, $primary );
	if ( ! isset( $listing[ $primary ], $listing[ $extra ] ) || true !== ( $primary_view['actionable'] ?? false )
		|| ! $warns( $primary_view ) ) {
		throw new RuntimeException( '主要方式仍須可重付，而且主要／新增方式都已通過真 Core 可用清單：'
			. wp_json_encode( [ 'listing' => array_keys( $listing ), 'view' => $primary_view ] ) );
	}

	$view = Checkout::repay_view_state( $order, $extra );
	$check(
		true === ( $view['actionable'] ?? false ) && 'repay_ready' === ( $view['outcome'] ?? '' )
			&& $warns( $view )
			&& $before === bankid_pair_snapshot(),
		'B1 newly registered bank remains actionable and warns with an OPEN ECPay predecessor without writes',
		$view
	);

	foreach ( [ 'unregistered' => $unregistered, 'archived' => $disabled ] as $case => $id ) {
		$result = bankid_pair_submit( $id );
		$check(
			YSBankTransferMethodId::is_bank_transfer_id( $id )
				&& ! isset( $listing[ $id ] ) && false === ( $result['success'] ?? true )
				&& '所選付款方式無效。' === ( $result['message'] ?? '' )
				&& '' === ( $result['local_warning'] ?? '' )
				&& $before === bankid_pair_snapshot(),
			"S2 syntactically valid {$case} ID is absent from Core listing and refused by Core submit without writes",
			$result
		);
	}

	$prior_tks = YSOrder::$tks_calls;
	$result = bankid_pair_submit( $extra );
	$after = json_decode( (string) $GLOBALS['wpdb']->value, true );
	$actual_order = YSOrder::find( 7 );
	$record = Dispatch::current( $after );
	$attempt = Attempt::current( $after );
	$check(
		true === ( $result['success'] ?? false )
			&& 'offline_payment' === $actual_order->status
			&& $extra === $actual_order->payment_method && $extra === $actual_order->gateway_id
			&& Dispatch::STATE_SUBMITTED === Dispatch::state( $after )
			&& Dispatch::is_presented_manual_bank_handoff( $after, 7 )
			&& 'static_bank' === ( $record['payable_handoff']['kind'] ?? null )
			&& $extra === ( $record['gateway_id'] ?? null )
			&& $extra === ( $attempt['provider'] ?? null ) && $extra === ( $attempt['gateway_id'] ?? null )
			&& $second['account_no'] === ( $after['account_no'] ?? null )
			&& $prior_tks + 1 === YSOrder::$tks_calls
			&& $history === ( $after[ EcpayAttempt::LATE_SETTLEMENT_KEY ] ?? null ),
		'B2 real Core submit, locked dispatch and bank handoff preserve the OPEN ledger and present the selected account',
		[ 'result' => $result, 'status' => $actual_order->status, 'dispatch_id' => $record['gateway_id'] ?? null ]
	);

	// Rebuild the same genuine OPEN predecessor so this probe can reach the
	// locked ECPay gate even when an unfixed full submit stops at preview.
	bankid_pair_setup( $merchant );
	$primary_seed = bankid_pair_submit( $primary );
	$locked_before = bankid_pair_snapshot();
	$locked_before_detail = json_decode( $locked_before[1], true );
	$locked_history = $locked_before_detail[ EcpayAttempt::LATE_SETTLEMENT_KEY ] ?? null;
	if ( true !== ( $primary_seed['success'] ?? false ) || 1 !== count( $locked_history['entries'] ?? [] )
		|| 'open' !== ( array_values( $locked_history['entries'] )[0]['state'] ?? null ) ) {
		throw new RuntimeException( '鎖內守門測試未建立有效的 OPEN 綠界前次付款' );
	}
	$begin = bankid_pair_begin( $extra );
	$locked_after = json_decode( (string) $GLOBALS['wpdb']->value, true );
	$locked_dispatch = Dispatch::current( $locked_after );
	$locked_attempt = Attempt::current( $locked_after );
	$check(
		true === ( $begin['ok'] ?? false )
			&& Dispatch::STATE_RESERVED === ( $locked_dispatch['state'] ?? null )
			&& $extra === ( $locked_dispatch['gateway_id'] ?? null )
			&& $extra === ( $locked_attempt['provider'] ?? null ) && $extra === ( $locked_attempt['gateway_id'] ?? null )
			&& $locked_history === ( $locked_after[ EcpayAttempt::LATE_SETTLEMENT_KEY ] ?? null ),
		'B2 locked begin admits the added bank and preserves the same OPEN ECPay ownership ledger',
		[ 'result' => $begin, 'unchanged' => $locked_before === bankid_pair_snapshot() ]
	);

	// A provider success can be recorded after a page was already rendered.
	// Use the known primary as the control so this guard also runs on BEFORE.
	bankid_pair_setup( $merchant );
	$primary_seed = bankid_pair_submit( $primary );
	$open_preview = Checkout::repay_view_state( YSOrder::find( 7 ), $primary );
	if ( true !== ( $primary_seed['success'] ?? false ) || true !== ( $open_preview['actionable'] ?? false ) ) {
		throw new RuntimeException( '回呼時序格未先建立可重付的 OPEN 綠界前次付款' );
	}
	$callback = EcpayAttempt::record_historical_callback(
		YSOrder::find( 7 ),
		[
			'MerchantID'      => $merchant,
			'MerchantTradeNo' => 'YS7TATMOPEN1',
			'TradeAmt'        => '100',
			'RtnCode'         => '1',
			'PaymentType'     => 'ATM_TAISHIN',
			'TradeNo'         => '2609150000000001',
		],
		$merchant,
		'stage',
		EcpayAttempt::ACTION_SUCCESS
	);
	$paid_before = bankid_pair_snapshot();
	$paid_detail = json_decode( $paid_before[1], true );
	$paid_history = $paid_detail[ EcpayAttempt::LATE_SETTLEMENT_KEY ] ?? [];
	$paid_entries = array_values( $paid_history['entries'] ?? [] );
	$blocked = bankid_pair_begin( $extra );
	$check(
		EcpayAttempt::LATE_CALLBACK_PERSISTED === $callback
			&& 1 === count( $paid_entries ) && EcpayAttempt::LATE_STATE_PAID_MANUAL === ( $paid_entries[0]['state'] ?? null )
			&& false === ( $blocked['ok'] ?? true ) && 'ecpay_predecessor_unresolved' === ( $blocked['reason'] ?? '' )
			&& '綠界回報這張訂單先前有一筆付款成功，要先由本店核對這筆款項。請不要另外再付款，並聯絡本店。' === ( $blocked['message'] ?? '' )
			&& ! EcpayAttempt::successor_dispatch_allows( $paid_detail, 7 )
			&& $paid_before === bankid_pair_snapshot(),
		'B5 the actual ECPay callback records late success after preview and locked begin refuses the added bank without writes',
		[ 'callback' => $callback, 'paid_state' => $paid_entries[0]['state'] ?? null, 'result' => $blocked,
			'unchanged' => $paid_before === bankid_pair_snapshot() ]
	);

	echo "PASS={$pass} FAIL={$fail}\n";
	exit( 0 === $fail ? 0 : 1 );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'CERR: ' . $error->getMessage() . ' at ' . $error->getFile() . ':' . $error->getLine() . "\n" );
	exit( 2 );
}
