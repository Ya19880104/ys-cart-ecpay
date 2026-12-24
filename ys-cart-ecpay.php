<?php
/**
 * Plugin Name: YS CART - ECPay
 * Plugin URI: https://github.com/Ya19880104/ys-cart-ecpay
 * Description: ECPay AIO payment, ECPG bind-card subscription payment and domestic logistics provider for YS CART.
 * Version: 0.5.16
 * Requires at least: 6.2
 * Requires PHP: 8.2
 * Requires Plugins: ys-cart
 * Author: YangSheep
 * Text Domain: ys-cart-ecpay
 */

defined( 'ABSPATH' ) || exit;

define( 'YS_CART_ECPAY_VERSION', '0.5.16' );
define( 'YS_CART_ECPAY_FILE', __FILE__ );
define( 'YS_CART_ECPAY_DIR', plugin_dir_path( __FILE__ ) );
define( 'YS_CART_ECPAY_URL', plugin_dir_url( __FILE__ ) );
define( 'YS_CART_ECPAY_BASENAME', plugin_basename( __FILE__ ) );

if ( version_compare( PHP_VERSION, '8.2', '<' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( 'YS CART - ECPay 需要 PHP 8.2 以上版本。', 'ys-cart-ecpay' );
			echo '</p></div>';
		}
	);
	return;
}

$ys_cart_ecpay_vendor = YS_CART_ECPAY_DIR . 'vendor/autoload.php';
if ( is_readable( $ys_cart_ecpay_vendor ) ) {
	require_once $ys_cart_ecpay_vendor;
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'YangSheep\\YSCartEcpay\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}

		$relative = substr( $class, strlen( $prefix ) );
		$file     = YS_CART_ECPAY_DIR . 'src/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

/**
 * Pair contract: shared payment_detail CAS, stable payment operation keys,
 * typed replay reservation and deferred shipping hooks. The latter two prevent
 * a logistics callback from publishing effects before all projections persist.
 *
 * v0.5.10 raises the floor to 2.67.11: callback identity, provider metadata,
 * scalar TradeNo, and lifecycle status now share one attempt-guarded CAS; Core
 * also performs a final payable-handoff claim before exposing any form/URL.
 *
 * 搭配的核心是 3.0.5：放掉舊物流單直接重新建立、送給綠界的物流編號照訂單編號，都要核心 3.0.5。
 * 執行的最低門檻仍是 2.67.11：裝在 2.67.11 到 3.0.5 之間的核心時收款與物流照原本的方式運作，
 * 設定頁會寫出要更新到哪一版；低於 2.67.11 才整個不載入。
 */
define( 'YS_CART_ECPAY_REQUIRES_CORE', '3.0.5' );
define( 'YS_CART_ECPAY_RUNTIME_MIN_CORE', '2.67.11' );

add_action(
	'plugins_loaded',
	static function (): void {
		// 🔴 v0.3.0：核心缺席時**仍然要讓後台看得見原因**。
		// 直接靜默 return 的結果是：站方只會看到「綠界不見了」，然後去猜。
		if ( ! class_exists( \YangSheep\Ecommerce\Gateways\YSGatewayRegistry::class )
			&& ! class_exists( \YangSheep\Ecommerce\Shipping\YSShippingRegistry::class ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					printf(
						'<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
						esc_html__( 'YS CART - ECPay 未啟用：', 'ys-cart-ecpay' ),
						esc_html( sprintf(
							/* translators: %s: required core version */
							__( '找不到 YS CART 核心外掛。請先安裝並啟用 YS CART %s 或更新版本。', 'ys-cart-ecpay' ),
							YS_CART_ECPAY_REQUIRES_CORE
						) )
					);
				}
			);

			return;
		}

		// 🔴 核心版本／能力不符時：**一個 hook 都不掛**，只顯示後台提示。
		//
		// 「先發核心再發本外掛」是流程約定，不能取代 runtime gate：降版、部分部署、
		// 安裝順序錯誤都會讓本外掛在缺少物流落盤契約的核心上跑起來——而那個組合的
		// 後果是綠界那邊建好了單、本地寫不進去（孤兒單）。
		$ys_cart_ecpay_gate = \YangSheep\YSCartEcpay\Plugin::core_requirements();
		if ( ! $ys_cart_ecpay_gate['met'] ) {
			add_action(
				'admin_notices',
				static function () use ( $ys_cart_ecpay_gate ): void {
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					echo '<div class="notice notice-error"><p><strong>YS CART - ECPay</strong>：'
						. esc_html( $ys_cart_ecpay_gate['message'] )
						. '</p></div>';
				}
			);
			return;
		}

		if ( class_exists( \YangSheep\PluginHubClient\YSPluginHubClient::class ) ) {
			\YangSheep\PluginHubClient\YSPluginHubClient::register( [
				'slug'        => 'ys-cart-ecpay',
				'version'     => YS_CART_ECPAY_VERSION,
				'plugin_file' => __FILE__,
				'name'        => 'YS CART - ECPay',
			] );
		}

		\YangSheep\YSCartEcpay\Plugin::instance()->init();
	},
	30
);
