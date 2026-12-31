<?php
/**
 * v124 — 已經繳過的轉帳帳號或繳費代碼：重新付款的閘門（EcpayPaymentAttempt::repay_gate()）與新付款送出前的檢查
 * （successor_dispatch_allows()）。真外掛＋真核心純函式＋測試站的真訂單列（fixtures/used_code_repay_rows.json）。
 *
 * YS CART 3.0.7（有 YSUsedPaymentCode）的期望：
 *   剛取號沒繳            照舊：記住舊的那一組、可以換一次。
 *   已繳、店家處理過      不再當成要保管的一組（recognized＝false），交核心換號。
 *   ＋還有一組沒繳的      轉帳帳號、超商代碼類照舊擋；信用卡放行。沒有指定付款方式時，那一組還沒過期就照舊擋（核心列出那一組），
 *                         都過期了才放行。
 *   ＋前一組已收款        那筆款就是店家處理過的那一筆才放行；另外的款、店家沒處理過的、讀不懂的照舊擋。
 *   改回時沒有確認        照舊擋。
 *   人工收款後改回        代碼沒有繳過：同剛取號，記住、可以換一次；綠界另外收過這一組的錢就照舊擋。
 * 沒有 YSUsedPaymentCode 的核心：每一格都和 0.5.19 相同（期望值寫在 $legacy）。
 *
 * Run: YS_CORE_ROOT=<YS CART 原始碼> php tests/regression/v124_used_code_repay_pair.php
 */

declare(strict_types=1);

namespace {
	require_once __DIR__ . '/fixtures/used_code_core.php';

	use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt as Attempt;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch as Dispatch;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt as EcpayAttempt;

	const ATM    = 'ys_ec_ecpay_atm';
	const CVS    = 'ys_ec_ecpay_cvs';
	const CREDIT = 'ys_ec_ecpay_credit';
	const ECPG   = 'ys_ec_ecpay_ecpg_credit';

	$new  = used_code_core_supported();
	$pass = 0;
	$fail = 0;
	$check = static function ( bool $ok, string $label, mixed $got = null ) use ( &$pass, &$fail ): void {
		if ( $ok ) { ++$pass; echo "PASS {$label}\n"; return; }
		++$fail; echo "FAIL {$label}" . ( null === $got ? '' : ' 實際 ' . wp_json_encode( $got ) ) . "\n";
	};
	/** 閘門結果寫成一個字：allow＝換號並記住舊的一組；core＝不認得、交核心；其他＝擋下的原因（other＝只是不能改用這個方式）。 */
	$gate = static function ( array $row, string $method ): string {
		$g = EcpayAttempt::repay_gate( used_code_order( $row ), $row['payment_detail'], $method );
		if ( true === $g['actionable'] ) {
			return is_array( $g['candidate'] ) ? 'allow' : 'allow-without-candidate';
		}
		if ( false === $g['recognized'] ) {
			return 'core' . ( '' === $g['warning'] ? '' : '+note' );
		}
		return str_replace( 'ecpay_predecessor_', '', $g['reason'] ) . ( str_contains( $g['message'], '或改選其他付款方式' ) ? '/other' : '' );
	};
	$all    = static fn ( array $row ): array => array_map( static fn ( string $m ): string => $gate( $row, $m ), [ '' => '', 'atm' => ATM, 'cvs' => CVS, 'credit' => CREDIT, 'ecpg' => ECPG ] );
	$same   = static fn ( string $v ): array => [ '' => $v, 'atm' => $v, 'cvs' => $v, 'credit' => $v, 'ecpg' => $v ];
	$expect = static function ( array $row, array $modern, array $legacy, string $label ) use ( $all, $check, $new ): void {
		$got = $all( $row );
		$check( ( $new ? $modern : $legacy ) === $got, $label, $got );
	};
	/** 照核心 begin_payment_dispatch() 的順序換號；$candidate 是閘門給的憑據。 */
	$rotate = static function ( array $row, string $method, ?array $candidate = null ): ?array {
		$next = Attempt::begin( $row['payment_detail'], 'ecpay', $method, EcpayAttempt::contribute_history_keys( [], $row['gateway_id'] ) );
		foreach ( [ 'pay_no', 'bank_type', 'expire_date' ] as $key ) {
			unset( $next[ $key ] );
		}
		$made = Dispatch::make( $row['id'], Attempt::current( $next ), $method );
		$next[ Dispatch::KEY ] = $made['record'];
		return null === $candidate ? $next : EcpayAttempt::append_for_rotation( $next, $candidate, Attempt::current( $next ), $made['record'], $method );
	};

	// 1. 剛取號、還沒繳：兩種核心都照舊。
	$issued = used_code_row( 'issued' );
	$expect( $issued, $same( 'allow' ), $same( 'allow' ), 'G1 剛取號沒繳：可以換一次，舊的那一組記住' );

	// 2. 已繳、店家確認處理過。
	$used = used_code_row( 'used' );
	$expect( $used, $same( 'core' ), $same( 'custody_unavailable' ), 'G2 已繳而且店家處理過：不用保管，交核心換號' );
	$changed = $used;
	$changed['payment_detail']['trade_no'] = '26122699999999999';
	$expect( $changed, $same( 'custody_unavailable' ), $same( 'custody_unavailable' ), 'G2b 訂單上的交易編號不是店家處理過的那一筆：照舊擋' );
	$changed = $used;
	$changed['gateway_trade_no'] = '26122699999999999';
	$expect( $changed, $same( 'custody_unavailable' ), $same( 'custody_unavailable' ), 'G2c 訂單列的交易編號是別筆：照舊擋' );

	// 3. 已繳、處理過，另外還有一組沒繳的。
	$open = used_code_row( 'open_used' );
	$expect(
		$open,
		[ '' => 'unresolved', 'atm' => 'unresolved/other', 'cvs' => 'unresolved/other', 'credit' => 'core+note', 'ecpg' => 'core+note' ],
		$same( 'unresolved' ),
		'G3 還有一組沒過期：不給第三組，信用卡可以付；沒有指定方式時照舊擋，讓核心列出那一組'
	);
	$expect(
		used_code_row( 'open_used', '-3 days' ),
		[ '' => 'core+note', 'atm' => 'unresolved/other', 'cvs' => 'unresolved/other', 'credit' => 'core+note', 'ecpg' => 'core+note' ],
		$same( 'unresolved' ),
		'G3b 另一組已經過期：可以重新付款，轉帳帳號與超商代碼照舊不能再取一組'
	);
	$unhandled = $open;
	unset( $unhandled['payment_detail']['_ys_payment_settlement'] );
	$expect( $unhandled, $same( 'unresolved' ), $same( 'unresolved' ), 'G3c 店家沒有處理過、另有一組沒繳：照舊全部擋' );

	// 4. 前一組付款紀錄已收款。
	$ledger = used_code_row( 'ledger_used' );
	$expect( $ledger, $same( 'core' ), $same( 'unresolved' ), 'G4 前一組收到的款就是店家處理過的那一筆：可以換號' );
	$key       = (string) array_key_first( $ledger['payment_detail'][ EcpayAttempt::LATE_SETTLEMENT_KEY ]['entries'] );
	$unhandled = $ledger;
	unset( $unhandled['payment_detail']['_ys_payment_settlement'] );
	$expect( $unhandled, $same( 'unresolved' ), $same( 'unresolved' ), 'G5 前一組收到款、店家還沒處理：照舊擋' );
	$other = $ledger;
	$entry = &$other['payment_detail'][ EcpayAttempt::LATE_SETTLEMENT_KEY ]['entries'][ $key ];
	$entry['last_trade_no']        = '26122699999999999';
	$entry['last_trade_no_digest'] = hash( 'sha256', '26122699999999999' );
	unset( $entry );
	$expect( $other, $same( 'unresolved' ), $same( 'unresolved' ), 'G5b 前一組收到的是另一筆款：照舊擋' );

	// 前一組在店家處理之後又收到另一筆交易：真的付款紀錄寫入，記成 divergent_after_paid。
	$callback = static function ( array $row, string $trade_no ): array {
		$GLOBALS['wpdb'] = new UsedCodeWpdb( $row );
		$mtn    = (string) current( $row['payment_detail'][ EcpayAttempt::LATE_SETTLEMENT_KEY ]['entries'] )['mer_trade_no'];
		$result = EcpayAttempt::record_historical_callback( used_code_order( $row ), [
			'MerchantID' => '3002607', 'MerchantTradeNo' => $mtn, 'RtnCode' => '1', 'TradeNo' => $trade_no, 'TradeAmt' => '500', 'PaymentType' => 'ATM_LAND', 'PaymentDate' => '2026/12/27 10:00:00',
		], '3002607', 'stage', EcpayAttempt::ACTION_SUCCESS );
		$row['payment_detail'] = json_decode( (string) $GLOBALS['wpdb']->value, true );
		return [ $result, $row ];
	};
	[ $result, $second ] = $callback( $ledger, '26122699999999999' );
	$check( 'anomaly_persisted' === $result, 'G5c-0 同一組又收到另一筆交易：記進付款紀錄', $result );
	$expect( $second, $same( 'unresolved' ), $same( 'unresolved' ), 'G5c 處理過的款之外又收到一筆：照舊擋' );
	$broken = $ledger;
	$broken['payment_detail'][ EcpayAttempt::LATE_SETTLEMENT_KEY ]['entries'][ $key ]['amount'] = 'x';
	$expect( $broken, $same( 'unreadable' ), $same( 'unreadable' ), 'G5d 前一組付款紀錄讀不懂：照舊擋' );

	// 5. 改回時沒有確認處理過。
	$expect( used_code_row( 'direct' ), $same( 'custody_unavailable' ), $same( 'custody_unavailable' ), 'G6 已繳、改回時沒有確認處理過：照舊擋' );

	// 6. 人工收款後改回，代碼沒有繳過。
	$manual = used_code_row( 'manual' );
	$expect( $manual, $same( 'allow' ), $same( 'custody_unavailable' ), 'G7 人工收款後改回、代碼沒繳過：同剛取號，可以換一次' );
	$candidate = EcpayAttempt::repay_gate( used_code_order( $manual ), $manual['payment_detail'], CVS )['candidate'];
	$rotated   = is_array( $candidate ) ? $rotate( $manual, CVS, $candidate ) : null;
	$entries   = is_array( $rotated ) ? array_values( $rotated[ EcpayAttempt::LATE_SETTLEMENT_KEY ]['entries'] ) : [];
	$check(
		$new ? 1 === count( $entries ) && 'open' === $entries[0]['state'] && 'atm' === $entries[0]['payment_family']
			&& $manual['payment_detail']['mer_trade_no'] === $entries[0]['mer_trade_no']
			&& hash( 'sha256', $manual['payment_detail']['pay_no'] ) === $entries[0]['pay_no_digest'] : null === $candidate,
		'G7b 換號時舊的那一組記成還能繳',
		$entries
	);
	$unhandled = $manual;
	unset( $unhandled['payment_detail']['_ys_payment_settlement'] );
	$expect( $unhandled, $same( 'custody_unavailable' ), $same( 'custody_unavailable' ), 'G7c 人工收款、改回時沒有確認處理過：照舊擋' );
	foreach ( [
		'綠界收到這一組的錢，記在訂單的收款紀錄' => [ 'ecpay_late_paid' => [ [ 'trade_no' => $manual['payment_detail']['trade_no'], 'amount' => 500, 'source' => 'ecpay_notify', 'attempt' => 'current_attempt', 'kind' => 'possible_duplicate' ] ] ],
		'關單後收到這一組的錢'                   => [ 'ecpay_paid_after_close' => [ [ 'trade_no' => $manual['payment_detail']['trade_no'], 'amount' => 500, 'source' => 'ecpay_notify', 'attempt' => 'current_attempt' ] ] ],
	] as $label => $record ) {
		$paid = $manual;
		$paid['payment_detail'] = $record + $paid['payment_detail'];
		$expect( $paid, $same( 'custody_unavailable' ), $same( 'custody_unavailable' ), 'G7d 人工收款後 ' . $label . '：照舊擋' );
	}
	$paid = $manual;
	$paid['payment_detail']['_ys_payment_settlement']['blocked_payment']['later'] = [ 'reason' => 'stale_attempt', 'trade_no' => '26122699999999999', 'mer_trade_no' => $manual['payment_detail']['mer_trade_no'], 'amount' => '500.00', 'detected_at' => 1798291700 ];
	$expect( $paid, $same( 'custody_unavailable' ), $same( 'custody_unavailable' ), 'G7e 人工收款後核心記了這一組另外收到的款：照舊擋' );

	// 7. 新的一次送出前。
	$check( true === EcpayAttempt::successor_dispatch_allows( used_code_row( 'used_rotated' )['payment_detail'], used_code_row( 'used_rotated' )['id'] ), 'S1 沒有前一組付款紀錄：可以送出' );
	$check( $new === EcpayAttempt::successor_dispatch_allows( $rotate( $ledger, ATM ), $ledger['id'] ), 'S2 前一組收到的款店家處理過：換號之後送得出去' );
	$check( false === EcpayAttempt::successor_dispatch_allows( $rotate( $second, ATM ), $ledger['id'] ), 'S3 處理過的款之外又收到一筆：不送出' );
	$unpaid = used_code_row( 'ledger_paid' );
	$check( false === EcpayAttempt::successor_dispatch_allows( $rotate( $unpaid, ATM ), $unpaid['id'] ), 'S4 前一組收到款、店家還沒處理：不送出' );

	// 8. 換號之後，前一組付款紀錄裡處理過的款不影響下一次。
	$after = $ledger;
	$after['status']           = 'pending';
	$after['gateway_trade_no'] = '';
	$after['payment_detail']   = $rotate( $ledger, ATM );
	$expect( $after, $same( 'core' ), $same( 'unresolved' ), 'S5 換號之後再打開重新付款頁：處理過的款不擋' );

	echo "TOTAL {$pass} passed, {$fail} failed (" . ( $new ? 'YS CART 3.0.7' : '較早的 YS CART' ) . ")\n";
	exit( 0 === $fail ? 0 : 1 );
}
