<?php
/**
 * 綠界設定頁的核心升級提示：核心不足時四個分頁都有，核心足夠時一個字都不多。
 *
 * 實際渲染兩份設定頁（核心有新後台元件、沒有新後台元件），用外掛主檔宣告的核心版本。
 * Run: YS_CORE_ROOT=<核心原始碼> php tests/regression/v104_core_upgrade_notice_behavior.php
 */
declare(strict_types=1);

$root = dirname( __DIR__, 2 );
$core = (string) getenv( 'YS_CORE_ROOT' );
if ( '' === $core || ! is_dir( $core . '/src/Admin/Partials' ) ) {
	fwrite( STDERR, "需要 YS_CORE_ROOT\n" );
	exit( 2 );
}

if ( '--render' === ( $argv[1] ?? '' ) ) {
	[ , , $mode, $core_kind, $version ] = $argv;
	define( 'YS_ECOMMERCE_VERSION', $version );
	preg_match_all( "/^define\( '(YS_CART_ECPAY_(?:REQUIRES|RUNTIME_MIN)_CORE)', '([0-9.]+)' \);$/m", (string) file_get_contents( $root . '/ys-cart-ecpay.php' ), $core_pins, PREG_SET_ORDER );
	foreach ( $core_pins as $core_pin ) {
		define( $core_pin[1], $core_pin[2] );
	}
	if ( 'without-contract' === $core_kind ) {
		// 沒有「放掉舊物流單」功能的核心：同名類別存在，但沒有這組方法。
		eval( 'namespace YangSheep\\Ecommerce\\Services\\Shipping; final class YSShippingDispatchAuthority { public static function active_attempt( mixed ...$a ): mixed { return null; } }' );
	}
	$argv = [ __FILE__, $mode, $core, $root ];
	require $root . '/tests/fixtures/unify_a9_render.php';
	exit( 0 );
}

$pass = 0;
$fail = 0;
$check = static function ( string $label, bool $ok, mixed $context = null ) use ( &$pass, &$fail ): void {
	if ( $ok ) {
		++$pass;
		echo "PASS {$label}\n";
		return;
	}
	++$fail;
	echo "FAIL {$label} -- " . json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
};
$render = static function ( string $mode, string $core_kind, string $version ): array {
	$out = tempnam( sys_get_temp_dir(), 'ecup' );
	$err = tempnam( sys_get_temp_dir(), 'ecup' );
	$cmd = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), '-d', 'extension_dir=' . ini_get( 'extension_dir' ) ];
	foreach ( [ 'mbstring', 'openssl' ] as $extension ) {
		if ( extension_loaded( $extension ) ) {
			array_push( $cmd, '-d', 'extension=' . $extension );
		}
	}
	array_push( $cmd, __FILE__, '--render', $mode, $core_kind, $version );
	$process = proc_open( $cmd, [ 1 => [ 'file', $out, 'w' ], 2 => [ 'file', $err, 'w' ] ], $pipes );
	$exit    = is_resource( $process ) ? proc_close( $process ) : -1;
	$raw     = (string) file_get_contents( $out );
	$stderr  = (string) file_get_contents( $err );
	unlink( $out );
	unlink( $err );
	$decoded = json_decode( $raw, true );

	return [ 'exit' => $exit, 'error' => substr( $stderr . ( is_array( $decoded ) ? '' : $raw ), 0, 600 ), 'rows' => is_array( $decoded ) ? $decoded['rows'] : [] ];
};
/** 每一頁的提示：數量、文字、class、外層有沒有提示框。 */
$notices = static function ( array $rows ): array {
	$found = [];
	foreach ( $rows as $row ) {
		$doc      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8">' . $row['page'], LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xpath = new DOMXPath( $doc );
		$nodes = $xpath->query( '//*[@id="ys-ec-ecpay-core-upgrade"]' );
		$node  = $nodes->item( 0 );
		$found[ $row['id'] ] = [
			'count' => $nodes->length,
			'text'  => $node instanceof DOMElement ? trim( $node->textContent ) : '',
			'class' => $node instanceof DOMElement ? $node->getAttribute( 'class' ) : '',
			'boxed' => $xpath->query( '//*[@id="ys-ec-ecpay-core-upgrade"]/ancestor-or-self::*[contains(@class,"alert") or contains(@class,"notice") or contains(@class,"card") or contains(@class,"border")]' )->length,
		];
	}
	return $found;
};

$paired_source = (string) @file_get_contents( $core . '/src/Services/Shipping/YSShippingDispatchAuthority.php' );
$paired_core   = str_contains( $paired_source, 'function local_abandonment_contract' );
$too_old       = '這個版本的綠界外掛要搭配 YS CART 3.0.5 以上，目前是 3.0.2.1.7。收款與物流照常使用，但不能放掉舊物流單直接重新建立；請到外掛頁把 YS CART 更新到 3.0.5 以上。';
$incomplete    = '目前的 YS CART 3.0.5 缺少放掉舊物流單、直接重新建立的功能檔案。收款與物流照常使用；請重新安裝 YS CART，補齊檔案後就能使用這個功能。';
$modes         = [ 'core2' => '原後台樣式' ];
if ( is_file( $core . '/src/Admin/Partials/YSAdminTextPartial.php' ) ) {
	$modes['core3'] = '新後台樣式';
}

foreach ( $modes as $mode => $mode_label ) {
	foreach ( [ '3.0.2.1.7' => $too_old, '3.0.5' => $incomplete ] as $version => $expected ) {
		$result = $render( $mode, 'without-contract', (string) $version );
		$found  = $notices( $result['rows'] );
		$check( "{$mode_label}：核心 {$version} 沒有這個功能，32 頁都只有一則提示", 0 === $result['exit'] && 32 === count( $found ) && [ 1 ] === array_values( array_unique( array_column( $found, 'count' ) ) ), [ $result['exit'], $result['error'], array_count_values( array_column( $found, 'count' ) ) ] );
		$check( "{$mode_label}：核心 {$version} 的提示句子", [ $expected ] === array_values( array_unique( array_column( $found, 'text' ) ) ), array_unique( array_column( $found, 'text' ) ) );
		$check( "{$mode_label}：核心 {$version} 的提示只有文字、沒有外框", [] !== $found && 0 === array_sum( array_column( $found, 'boxed' ) ), array_unique( array_column( $found, 'class' ) ) );
	}
	if ( $paired_core ) {
		$result = $render( $mode, 'real', '3.0.5' );
		$found  = $notices( $result['rows'] );
		$check( "{$mode_label}：核心有這個功能時沒有提示", 0 === $result['exit'] && 32 === count( $found ) && 0 === array_sum( array_column( $found, 'count' ) ), [ $result['exit'], $result['error'] ] );
	}
}
foreach ( [ $too_old, $incomplete ] as $copy ) {
	$check( '提示句沒有叫人等、叫人聯絡或含糊的說法', 0 === preg_match( '/稍後|等待|請等|聯絡|洽詢|不確定|無法確認|待確認|可能/u', $copy ), $copy );
}

echo "\nRESULT {$pass} PASS / {$fail} FAIL\n";
exit( $fail > 0 ? 1 : 0 );
