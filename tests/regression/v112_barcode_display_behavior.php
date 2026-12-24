<?php
/**
 * v112：綠界超商條碼在感謝頁與會員訂單明細畫出掃得到的條碼（EcpayBarcodeDisplay）。
 *
 * 綠界的取號通知只有三段號碼、沒有條碼圖，超商櫃檯要掃條碼才能收款。期望（全部手寫）：
 *   B1 核心 3.0.6 以前的頁面（三段接在一起當繳費代碼）：清單後面多三張 Code 39，掃回來就是三段號碼，另有一句到櫃檯繳費的說明。
 *   B2 核心 3.0.6 的頁面（三段各一列、已有櫃檯說明、另留不顯示的 template）：多三張條碼，不再重複說明。
 *   B3 會員訂單明細（網址參數 view）同樣有條碼。
 *   B4 不是這組代碼、不是綠界超商條碼的訂單、或別的短代碼：頁面一字不動。
 *   B5 Code 39 畫不出來的字不畫；標點都掃得回來。
 *   B7 三段號碼（圖下文字與讀屏字）標明不翻譯；說明句照樣可以翻譯。
 *   B8 每張條碼左右兩側都留至少 10 倍窄線的空白。
 *   B6 Plugin::init() 把它掛在 WordPress 的 do_shortcode_tag，短代碼輸出時才載入類別。
 *
 * Run: php tests/regression/v112_barcode_display_behavior.php
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		/** @var array<int,object> */
		public static array $rows = [];
		public static int $reads  = 0;
		public static function find( int $id ): ?object {
			++self::$reads;
			return self::$rows[ $id ] ?? null;
		}
	}
}

namespace {
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\YSCartEcpay\Payment\EcpayBarcodeDisplay as Barcode;

	define( 'ABSPATH', __DIR__ . '/' );
	function absint( mixed $value ): int { return abs( (int) $value ); }
	function esc_html( mixed $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( mixed $value ): string { return esc_html( $value ); }
	function add_filter( string $tag, mixed $callback, int $priority = 10, int $args = 1 ): bool {
		$GLOBALS['v112_filters'][ $tag ][] = [ $callback, $priority, $args ];
		return true;
	}

	$root = dirname( __DIR__, 2 );
	spl_autoload_register( static function ( string $class ) use ( $root ): void {
		$prefix = 'YangSheep\\YSCartEcpay\\';
		$file   = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) {
			require_once $file;
		}
	} );

	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label, mixed $context = null ) use ( &$pass, &$fail ): void {
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' -- ' . json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n";
		$ok ? ++$pass : ++$fail;
	};

	// B6：init() 其他註冊要整套核心，這裡只取掛 do_shortcode_tag 的那一行在同一個命名空間執行。
	$init  = preg_match( '~public function init\(\): void \{(.*?)\n\t\}~s', (string) file_get_contents( $root . '/src/Plugin.php' ), $body ) ? $body[1] : '';
	$lines = preg_match_all( "~add_filter\\(\\s*'do_shortcode_tag'[^;]*;~", $init, $found ) ? $found[0] : [];
	if ( 1 === count( $lines ) ) {
		eval( 'namespace YangSheep\\YSCartEcpay; ' . $lines[0] );
	}
	$hooked = $GLOBALS['v112_filters']['do_shortcode_tag'] ?? [];
	$check( [ [ [ Barcode::class, 'append_to_shortcode' ], 10, 2 ] ] === $hooked && ! class_exists( Barcode::class, false ),
		'B6 Plugin::init() hooks the barcodes onto do_shortcode_tag and loads the class only when a shortcode prints', $hooked );

	if ( ! class_exists( Barcode::class ) ) {
		$check( false, 'B1-B5 barcodes are drawn for the three segments', 'class missing' );
		echo "v112_barcode_display: {$pass} PASS / {$fail} FAIL\n";
		exit( 1 );
	}

	/** 解回 SVG 裡的 Code 39。字碼表是公開的 Code 39 編碼（九條線，寬＝1），與外掛的表分開寫。 */
	$scan = static function ( string $svg ): string {
		$alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ-. $/+%*';
		$codes    = [ 0x034, 0x121, 0x061, 0x160, 0x031, 0x130, 0x070, 0x025, 0x124, 0x064, 0x109, 0x049, 0x148, 0x019, 0x118, 0x058, 0x00D, 0x10C, 0x04C, 0x01C, 0x103, 0x043, 0x142, 0x013, 0x112, 0x052, 0x007, 0x106, 0x046, 0x016, 0x181, 0x0C1, 0x1C0, 0x091, 0x190, 0x0D0, 0x085, 0x184, 0x0C4, 0x0A8, 0x0A2, 0x08A, 0x02A, 0x094 ];
		preg_match_all( '/M(\d+) 0h(\d+)v/', $svg, $bars, PREG_SET_ORDER );
		$widths = [];
		$end    = null;
		foreach ( $bars as [ , $x, $width ] ) {
			if ( null !== $end ) {
				$widths[] = (int) $x - $end;
			}
			$widths[] = (int) $width;
			$end      = (int) $x + (int) $width;
		}
		if ( [] === $widths || 9 !== count( $widths ) % 10 ) {
			return '?';
		}
		$narrow = min( $widths );
		$text   = '';
		foreach ( array_chunk( $widths, 10 ) as $character ) {
			$value = 0;
			foreach ( array_slice( $character, 0, 9 ) as $width ) {
				$value = $value * 2 + ( $width >= 2 * $narrow ? 1 : 0 );
			}
			$at    = array_search( $value, $codes, true );
			$text .= false === $at ? '?' : $alphabet[ $at ];
		}
		return $text;
	};
	$scanned = static function ( string $html ) use ( $scan ): array {
		preg_match_all( '/<svg.*?<\/svg>/s', $html, $drawn );
		return array_map( $scan, $drawn[0] );
	};
	$without = static fn( string $html ): string => (string) preg_replace( '/<div class="ys-ecpay-barcodes".*?<\/div><\/div><\/div>/s', '', $html );

	$pay_no         = '151230690|0306250000000018|122900000000419';
	$expected       = [ '*151230690*', '*0306250000000018*', '*122900000000419*' ];
	$order          = static fn( string $gateway ): object => (object) [ 'id' => 41, 'gateway_id' => $gateway, 'payment_detail' => json_encode( [ 'pay_no' => $pay_no ] ) ];
	$old_core       = '<dl><div><dt>繳費代碼</dt><dd><code>' . $pay_no . '</code></dd></div></dl><p>後面</p>';
	$new_core       = '<dl><div><dt>第一段條碼</dt><dd><code>151230690</code></dd></div><template>' . $pay_no . '</template></dl><p>到便利商店櫃檯請店員依序掃描</p>';
	$counter        = '請店員依序掃描下面三段條碼';
	YSOrder::$rows  = [ 41 => $order( 'ys_ec_ecpay_barcode' ) ];

	$_GET = [ 'order' => '41' ];
	$old  = (string) Barcode::append_to_shortcode( $old_core, 'ys_ec_thankyou' );
	$check( $expected === $scanned( $old ) && $old_core === $without( $old ) && 1 === substr_count( $old, $counter )
		&& strpos( $old, '</dl>' ) < strpos( $old, '<svg' ) && str_ends_with( $old, '<p>後面</p>' ),
		'B1 older core thank-you page: three Code 39 barcodes after the list scan back to the segments, with one counter instruction', [ $scanned( $old ), $old ] );

	$new = (string) Barcode::append_to_shortcode( $new_core, 'ys_ec_thankyou' );
	$check( $expected === $scanned( $new ) && $new_core === $without( $new ) && ! str_contains( $new, $counter )
		&& strpos( $new, '</dl>' ) < strpos( $new, '<svg' ),
		'B2 a page which already explains the counter payment gets the barcodes without a second instruction', [ $scanned( $new ), $new ] );

	// YS CART 3.0.6 的 template 帶屬性（不翻譯標記），一樣認得出頁面已有櫃檯說明。
	$marked_core = str_replace( '<template>', '<template data-no-translation>', $new_core );
	$marked      = (string) Barcode::append_to_shortcode( $marked_core, 'ys_ec_thankyou' );
	$check( $expected === $scanned( $marked ) && $marked_core === $without( $marked ) && ! str_contains( $marked, $counter ),
		'B2 the same holds when the hidden template carries attributes', $marked );
	$check( 3 === preg_match_all( '/<div data-no-translation style="[^"]*"><svg[^>]* aria-label="繳費條碼 [0-9]+".*?<\/svg><div[^>]*>[0-9]+<\/div><\/div>/s', $new ) && 1 !== preg_match( '/<p[^>]* data-no-translation/', $old ),
		'B7 the three codes and their labels are marked as not translatable; the instruction is not', $new );

	// Code 39 兩側的空白至少要有窄線的 10 倍，掃描器才認得出頭尾。
	preg_match_all( '/<svg.*?<\/svg>/s', $new, $drawn );
	$quiet = array_map( static function ( string $svg ): array {
		preg_match( '/viewBox="0 0 (\d+) /', $svg, $total );
		preg_match_all( '/M(\d+) 0h(\d+)v/', $svg, $bars );
		$last = count( $bars[1] ) - 1;
		return [ (int) $bars[1][0], (int) $total[1] - (int) $bars[1][ $last ] - (int) $bars[2][ $last ], 10 * (int) min( $bars[2] ) ];
	}, $drawn[0] );
	$check( 3 === count( $quiet ) && [] === array_filter( $quiet, static fn( array $side ): bool => $side[0] < $side[2] || $side[1] < $side[2] ),
		'B8 every barcode keeps a quiet zone of ten narrow bars on both sides', $quiet );

	$_GET = [ 'view' => '41' ];
	$check( $expected === $scanned( (string) Barcode::append_to_shortcode( $new_core, 'ys_ec_dashboard' ) ), 'B3 the member order page gets the same barcodes' );

	$_GET           = [ 'order' => '41' ];
	YSOrder::$reads = 0;
	$untouched      = [
		'another shortcode'       => $old_core === Barcode::append_to_shortcode( $old_core, 'ys_ec_cart' ),
		'no codes shown'          => '<p>請重新登入</p>' === Barcode::append_to_shortcode( '<p>請重新登入</p>', 'ys_ec_thankyou' ),
		'not text'                => null === Barcode::append_to_shortcode( null, 'ys_ec_thankyou' ),
		'no order read for these' => 0 === YSOrder::$reads,
		'codes of another order'  => '<dd>111|222|333</dd>' === Barcode::append_to_shortcode( '<dd>111|222|333</dd>', 'ys_ec_thankyou' ),
	];
	$_GET                         = [ 'order' => [ '41' ] ];
	$untouched['array order id']  = $old_core === Barcode::append_to_shortcode( $old_core, 'ys_ec_thankyou' );
	$_GET                         = [ 'order' => '41' ];
	foreach ( [ 'ys_ec_ecpay_cvs', 'ys_ec_newebpay_barcode', '' ] as $gateway ) {
		YSOrder::$rows[41]                 = $order( $gateway );
		$untouched[ 'gateway ' . $gateway ] = $old_core === Barcode::append_to_shortcode( $old_core, 'ys_ec_thankyou' );
	}
	YSOrder::$rows[41]                 = $order( 'ys_ec_ecpay_barcode' );
	YSOrder::$rows[41]->payment_detail = 'not json';
	$untouched['unreadable detail']    = $old_core === Barcode::append_to_shortcode( $old_core, 'ys_ec_thankyou' );
	$check( ! in_array( false, $untouched, true ), 'B4 nothing is added where these codes are not already shown for an ECPay barcode order', $untouched );

	$punctuation = Barcode::svg( 'A-Z .$/+%0' );
	$check( '' === Barcode::render( [ '151230690', '<script>', '122900000000419' ], true ) && '' === Barcode::svg( 'abc' ) && '' === Barcode::svg( '' )
		&& '*A-Z .$/+%0*' === $scan( $punctuation ), 'B5 characters Code 39 cannot carry draw nothing; every punctuation mark it has scans back', $scan( $punctuation ) );

	echo "v112_barcode_display: {$pass} PASS / {$fail} FAIL\n";
	exit( $fail > 0 ? 1 : 0 );
}
