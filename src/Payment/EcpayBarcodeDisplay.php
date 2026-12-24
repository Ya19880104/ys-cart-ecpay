<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Payment;

use YangSheep\Ecommerce\Models\YSOrder;

defined( 'ABSPATH' ) || exit;

/**
 * 綠界超商條碼：在感謝頁與會員訂單明細，把三段條碼文字下面補上掃得到的條碼（Code 39）。
 *
 * 綠界的取號通知只有三段號碼，沒有條碼圖，超商櫃檯要掃條碼才能收款。只加在 YS CART 已經顯示這組代碼的頁面上：
 * 能不能看這張訂單，仍由 YS CART 的感謝頁與會員中心決定，這裡不另開任何頁面或權限。
 */
final class EcpayBarcodeDisplay {
	private const GATEWAY_ID = 'ys_ec_ecpay_barcode';

	/** 顯示繳費資訊的 YS CART 短代碼，與它們放訂單 ID 的網址參數。 */
	private const SHORTCODES = [
		'ys_ec_thankyou'  => 'order',
		'ys_ec_dashboard' => 'view',
	];

	/** 條碼的窄線、寬線與兩側留白（SVG 座標單位；寬窄比 2.5）。 */
	private const NARROW = 2;
	private const WIDE   = 5;
	private const QUIET  = 20;
	private const HEIGHT = 90;

	/** Code 39 每個字的九條線（線、空、線……），1 是寬、0 是窄。 */
	private const CODE39 = [
		'0' => '000110100', '1' => '100100001', '2' => '001100001', '3' => '101100000', '4' => '000110001',
		'5' => '100110000', '6' => '001110000', '7' => '000100101', '8' => '100100100', '9' => '001100100',
		'A' => '100001001', 'B' => '001001001', 'C' => '101001000', 'D' => '000011001', 'E' => '100011000',
		'F' => '001011000', 'G' => '000001101', 'H' => '100001100', 'I' => '001001100', 'J' => '000011100',
		'K' => '100000011', 'L' => '001000011', 'M' => '101000010', 'N' => '000010011', 'O' => '100010010',
		'P' => '001010010', 'Q' => '000000111', 'R' => '100000110', 'S' => '001000110', 'T' => '000010110',
		'U' => '110000001', 'V' => '011000001', 'W' => '111000000', 'X' => '010010001', 'Y' => '110010000',
		'Z' => '011010000', '-' => '010000101', '.' => '110000100', ' ' => '011000100', '*' => '010010100',
		'$' => '010101000', '/' => '010100010', '+' => '010001010', '%' => '000101010',
	];

	/** 掛在 WordPress 的 do_shortcode_tag：每一個短代碼都會經過，不是顯示這組代碼的就原樣交回。 */
	public static function append_to_shortcode( $output, $tag ) {
		$param = is_string( $tag ) ? ( self::SHORTCODES[ $tag ] ?? null ) : null;
		// 頁面上沒有三段條碼文字就不讀訂單。
		if ( null === $param || ! is_string( $output ) || 1 !== preg_match( '/>[0-9A-Z]+(?:\|[0-9A-Z]+){2}</', $output ) ) {
			return $output;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只讀，頁面權限由 YS CART 決定。
		$raw_id   = $_GET[ $param ] ?? null;
		$order_id = is_scalar( $raw_id ) ? absint( $raw_id ) : 0;
		$order    = $order_id > 0 ? YSOrder::find( $order_id ) : null;
		if ( ! is_object( $order ) || self::GATEWAY_ID !== (string) ( $order->gateway_id ?? '' ) ) {
			return $output;
		}

		$detail   = json_decode( (string) ( $order->payment_detail ?? '' ), true );
		$pay_no   = is_array( $detail ) && is_string( $detail['pay_no'] ?? null ) ? $detail['pay_no'] : '';
		$position = '' !== $pay_no ? strpos( $output, '>' . esc_html( $pay_no ) . '<' ) : false;
		if ( false === $position ) {
			return $output;
		}

		// YS CART 3.0.6 起把整組代碼放在不顯示的 <template>，同一頁已有到櫃檯掃條碼的說明；更早的版本把它當繳費代碼直接顯示，說明由這裡補。
		$explained = 1 === preg_match( '/<template[^<>]*$/D', substr( $output, 0, $position ) );
		// 接在這組代碼所在的繳費資訊清單後面。
		$list_end = strpos( $output, '</dl>', $position );
		$insert   = false !== $list_end ? $list_end + strlen( '</dl>' ) : strlen( $output );

		return substr( $output, 0, $insert ) . self::render( explode( '|', $pay_no ), ! $explained ) . substr( $output, $insert );
	}

	/**
	 * 三段條碼的區塊；有任何一段不是 Code 39 畫得出來的字就整塊不畫（文字仍在頁面上）。
	 *
	 * @param list<string> $segments
	 */
	public static function render( array $segments, bool $with_instruction ): string {
		$bars = '';
		foreach ( $segments as $segment ) {
			$svg = self::svg( $segment );
			if ( '' === $svg ) {
				return '';
			}
			// 號碼每張訂單都不同：標明不翻譯，翻譯外掛才不會每張訂單收一批進字典。
			$bars .= '<div data-no-translation style="margin:12px 0;text-align:center;">' . $svg
				. '<div style="font-family:monospace;letter-spacing:1px;color:#000;">' . esc_html( $segment ) . '</div></div>';
		}

		return '<div class="ys-ecpay-barcodes" style="margin:16px 0;padding:12px 16px;background:#fff;color:#000;border:1px solid #e5e7eb;border-radius:8px;">'
			. ( $with_instruction ? '<p style="margin:0;color:#4b5563;">超商條碼請在櫃檯繳費：把這一頁列印出來，請店員依序掃描下面三段條碼。</p>' : '' )
			. $bars . '</div>';
	}

	/** 一段條碼的 SVG；字不在 Code 39 內就回空字串。 */
	public static function svg( string $segment ): string {
		if ( 1 !== preg_match( '/^[0-9A-Z .$\/+%-]+$/D', $segment ) ) {
			return '';
		}

		$x    = self::QUIET;
		$path = '';
		foreach ( str_split( '*' . $segment . '*' ) as $character ) {
			foreach ( str_split( self::CODE39[ $character ] ) as $index => $wide ) {
				$width = '1' === $wide ? self::WIDE : self::NARROW;
				if ( 0 === $index % 2 ) {
					$path .= 'M' . $x . ' 0h' . $width . 'v' . self::HEIGHT . 'h-' . $width . 'z';
				}
				$x += $width;
			}
			$x += self::NARROW;
		}
		$total = $x - self::NARROW + self::QUIET;

		return '<svg xmlns="http://www.w3.org/2000/svg" role="img" aria-label="' . esc_attr( '繳費條碼 ' . $segment ) . '" viewBox="0 0 ' . $total . ' ' . self::HEIGHT . '"'
			. ' preserveAspectRatio="none" shape-rendering="crispEdges" style="display:block;margin:0 auto;width:100%;max-width:' . $total . 'px;height:' . self::HEIGHT . 'px;">'
			. '<rect width="' . $total . '" height="' . self::HEIGHT . '" fill="#fff"/><path d="' . $path . '" fill="#000"/></svg>';
	}
}
