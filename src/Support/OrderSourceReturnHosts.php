<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Support;

defined( 'ABSPATH' ) || exit;

/**
 * 訂單來源的回跳網域（YS CART 3.0.6 起的 `ys_ec_order_source_return_hosts` filter）。
 *
 * 顧客付款或選門市時，瀏覽器會到綠界的付款頁（AioCheckOut，payment／payment-stage.ecpay.com.tw）、
 * 超商門市地圖（logistics／logistics-stage.ecpay.com.tw），或站內付 2.0 的 3D 驗證頁，再被導回本站；
 * 這幾次回到本站不是新的訂單來源。3D 驗證頁的主機綠界沒有固定，外掛只放行 `.ecpay.com.tw` 底下的網址
 * （`Ecpg\EcpgClient::THREE_D_HOST_SUFFIX`），所以宣告主網域 `ecpay.com.tw`（核心把子網域一起算）。
 * 伺服器對伺服器的 API 不會出現在顧客瀏覽器的來源網址裡。
 *
 * 核心在 init 優先順序 20 整理這份清單，由 `Plugin::init()`（plugins_loaded）直接掛 `[ self::class, 'declare_hosts' ]`；
 * 這個類別等核心套用 filter 時才載入，核心沒有這個 filter 時不載入、也沒有作用。
 */
final class OrderSourceReturnHosts {
	/** @var list<string> */
	public const HOSTS = [ 'ecpay.com.tw' ];

	/**
	 * @param mixed $hosts 核心傳入的清單（核心內建的回跳網域）
	 * @return mixed 是陣列就在後面加上綠界的網域；不是陣列原樣交回，由核心處理
	 */
	public static function declare_hosts( mixed $hosts ): mixed {
		if ( ! is_array( $hosts ) ) {
			return $hosts;
		}
		foreach ( self::HOSTS as $host ) {
			$hosts[] = $host;
		}
		return $hosts;
	}
}
