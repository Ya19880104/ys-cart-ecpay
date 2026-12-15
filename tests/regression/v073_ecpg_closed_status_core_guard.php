<?php
/**
 * v073 — 站內付「已結束、未付款」狀態集對真核心的守門（D-0821；D-0822 改寫）。
 *
 * EcpgSettlement 判斷「已結束的訂單收到查單證實的付款」時，狀態集是外掛的手列備援（CLOSED_UNPAID_FALLBACK）
 * 併入核心 YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES（2.69.9 起有），再排除待付款與已付款狀態。
 * D-0821 是用核心清單「取代」備援；已發布的 2.69.9～3.0.1 清單沒有 refunded，refunded 因此掉出集合（裁定 F-A），
 * D-0822 改成「併入」。本檔對著真核心守住下面幾件事，核心新增狀態或改清單時會轉紅：
 *
 *   K1.  載入真核心時，外掛解析出來的狀態集包含核心清單，也包含備援（剛好是兩者的併集）。
 *   K2.  核心清單的每個值都在備援裡（核心新增已結束狀態時轉紅，提醒補備援）。
 *   K2b. 備援有、核心清單沒有的值，只能是本檔明列的例外（目前只有 refunded：2.69.9～3.0.1 的清單沒有它）。
 *        核心從清單拿掉別的狀態時轉紅。
 *   K3.  核心訂單狀態列舉（YSOrderStatus）的每一個值，剛好落在「待付款（核心 mark_paid 允許的來源）」「已付款」
 *        「已結束、未付款（解析出來的集合）」「顧客已回報轉帳、店家待確認」其中一組；合起來剛好是列舉的全部值。
 *   K4.  外掛的已付款狀態集等於核心的已付款狀態（YSOrderStatus::is_paid()，有 YSOrderStatusSets 時也要等於 PAID_VALUES）。
 *
 * 核心沒有 YSPaymentSettlementPolicy.php（或沒有這個常數，例如 2.67.11～2.69.8）時，K1、K2、K2b 印 SKIP，K3、K4 照跑
 * （這時解析出來的集合就是備援）。期望值取自核心本身；只有 K2b 的例外清單是手寫。
 *
 * Run: YS_CORE_ROOT=<core> php tests/regression/v073_ecpg_closed_status_core_guard.php
 */
declare(strict_types=1);

namespace {
	use YangSheep\Ecommerce\Enums\YSOrderStatus;
	use YangSheep\Ecommerce\Services\Order\YSOrderStatusSets;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentSettlementPolicy;
	use YangSheep\YSCartEcpay\Ecpg\EcpgSettlement;

	define( 'ABSPATH', __DIR__ . '/' );

	$core = (string) getenv( 'YS_CORE_ROOT' );
	if ( '' === $core || ! is_file( $core . '/src/Enums/YSOrderStatus.php' ) ) {
		fwrite( STDERR, "YS_CORE_ROOT must name a Core with src/Enums/YSOrderStatus.php.\n" );
		exit( 2 );
	}
	require_once $core . '/src/Enums/YSOrderStatus.php';
	if ( is_file( $core . '/src/Services/Payment/YSPaymentSettlementPolicy.php' ) ) {
		require_once $core . '/src/Services/Payment/YSPaymentSettlementPolicy.php';
	}
	if ( is_file( $core . '/src/Services/Order/YSOrderStatusSets.php' ) ) {
		require_once $core . '/src/Services/Order/YSOrderStatusSets.php';
	}
	require_once dirname( __DIR__, 2 ) . '/src/Ecpg/EcpgSettlement.php';

	/** K2b：備援有、核心清單沒有時可以接受的值（2.69.9～3.0.1 的清單沒有 refunded）。 */
	const V073_FALLBACK_ONLY_EXCEPTIONS = [ 'refunded' ];

	$pass  = 0;
	$fail  = 0;
	$skip  = 0;
	$check = static function ( bool $ok, string $label, mixed $detail = null ) use ( &$pass, &$fail ): void {
		if ( $ok ) { ++$pass; echo "  PASS  {$label}\n"; return; }
		++$fail; echo "  FAIL  {$label}" . ( null === $detail ? '' : ' -- ' . json_encode( $detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n";
	};
	$skipped = static function ( string $label ) use ( &$skip ): void {
		++$skip;
		echo "  SKIP  {$label}\n";
	};
	$sorted = static function ( array $values ): array {
		$values = array_values( array_unique( array_map( 'strval', $values ) ) );
		sort( $values );
		return $values;
	};

	echo "## v073 ECPG closed-unpaid status set vs. the real Core (D-0821, rewritten in D-0822)\n";

	$settlement = new ReflectionClass( EcpgSettlement::class );
	$constant   = static function ( string $name ) use ( $settlement ): ?array {
		return $settlement->hasConstant( $name ) && is_array( $settlement->getConstant( $name ) ) ? $settlement->getConstant( $name ) : null;
	};
	$policy_constant = YSPaymentSettlementPolicy::class . '::CLOSED_UNPAID_STATUSES';
	$has_core_list   = class_exists( YSPaymentSettlementPolicy::class, false ) && defined( $policy_constant ) && is_array( constant( $policy_constant ) );
	$core_closed     = $has_core_list ? $sorted( constant( $policy_constant ) ) : [];
	$resolved        = $settlement->hasMethod( 'closed_unpaid_states' )
		? $settlement->getMethod( 'closed_unpaid_states' )->invoke( null )
		: null;
	$fallback        = $constant( 'CLOSED_UNPAID_FALLBACK' );
	$fallback_sorted = $sorted( (array) $fallback );
	$awaiting        = array_keys( (array) $constant( 'FAILURE_FROM_STATES' ) );
	$paid            = array_keys( (array) $constant( 'PAID_FULFILLMENT_STATES' ) );
	$closed          = is_array( $resolved ) ? array_keys( $resolved ) : [];
	$enum            = $sorted( array_map( static fn ( YSOrderStatus $s ): string => $s->value, YSOrderStatus::cases() ) );
	$core_paid       = $sorted( array_map( static fn ( YSOrderStatus $s ): string => $s->value, array_filter( YSOrderStatus::cases(), static fn ( YSOrderStatus $s ): bool => $s->is_paid() ) ) );

	echo '  core list: ' . ( $has_core_list ? implode( ',', $core_closed ) : 'absent (Core before 2.69.9)' ) . "\n";

	if ( $has_core_list ) {
		$union = $sorted( array_diff( array_merge( $fallback_sorted, $core_closed ), $awaiting, $paid ) );
		$check(
			is_array( $resolved ) && is_array( $fallback )
			&& [] === array_diff( $core_closed, $closed )
			&& [] === array_diff( $fallback_sorted, $closed )
			&& $union === $sorted( $closed ),
			'K1 with the real Core loaded, the resolved closed-unpaid set contains the Core list and the plugin fallback (exactly their union)',
			[ 'resolved' => $closed, 'core' => $core_closed, 'fallback' => $fallback ]
		);
		$check( is_array( $fallback ) && [] === array_diff( $core_closed, $fallback_sorted ), 'K2 every value of the Core list is in the plugin fallback (a new Core closed status turns this red)', [ 'core' => $core_closed, 'fallback' => $fallback ] );
		$fallback_only = array_values( array_diff( $fallback_sorted, $core_closed ) );
		$check( is_array( $fallback ) && [] === array_diff( $fallback_only, V073_FALLBACK_ONLY_EXCEPTIONS ), 'K2b fallback values missing from the Core list are only the listed exceptions (refunded); the Core dropping another status turns this red', [ 'fallback_only' => $fallback_only, 'exceptions' => V073_FALLBACK_ONLY_EXCEPTIONS ] );
	} else {
		$skipped( 'K1 Core has no YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES (before 2.69.9): nothing to merge' );
		$skipped( 'K2 Core has no closed-unpaid list' );
		$skipped( 'K2b Core has no closed-unpaid list' );
	}
	// 這個核心狀態等待店家核對轉帳，不具備已收款或已結束的證據。
	$manual_review = defined( YSOrderStatus::class . '::REMIT_REPORTED' ) ? [ 'remit_reported' ] : [];
	$all = array_merge( $awaiting, $paid, $closed, $manual_review );
	$check( [] !== $closed && $enum === $sorted( $all ) && count( $all ) === count( array_unique( $all ) ), 'K3 every Core order status is in exactly one of awaiting payment / paid / closed unpaid / manual transfer review (a new Core status turns this red)', [ 'enum' => $enum, 'awaiting' => $awaiting, 'paid' => $paid, 'closed' => $closed, 'manual_review' => $manual_review ] );
	$check( $core_paid === $sorted( $paid ) && ( ! class_exists( YSOrderStatusSets::class, false ) || $sorted( YSOrderStatusSets::PAID_VALUES ) === $core_paid ), 'K4 the plugin paid/fulfillment set equals the Core paid statuses', [ $paid, $core_paid ] );

	echo "\nv073: {$pass} PASS / {$fail} FAIL / {$skip} SKIP\n";
	exit( $fail > 0 || 0 === $pass ? 1 : 0 );
}
