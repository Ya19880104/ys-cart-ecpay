<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Api;

defined( 'ABSPATH' ) || exit;

use YangSheep\YSCartEcpay\Support\ShippingMethodOperability;
use YangSheep\YSCartEcpay\Support\CoreShippingContract;
use YangSheep\YSCartEcpay\Support\CheckMacValue;
use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;
use YangSheep\YSCartEcpay\Support\Settings;
use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingCatalog;

final class EcpayPrintController {
	public static function register(): void {
		add_action( 'admin_post_ys_cart_ecpay_print', [ __CLASS__, 'handle' ] );
	}

	public static function unregister(): void {
		remove_action( 'admin_post_ys_cart_ecpay_print', [ __CLASS__, 'handle' ] );
	}

	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '目前的帳號沒有列印物流單的權限。請改用有權限的管理員帳號登入後再列印。', 'ys-cart-ecpay' ), 403 );
		}
		// 核心支援「放掉舊單」時，列印資料綁定訂單目前使用的物流單；較舊的核心沒有這份資料，走原本的列印流程。
		$paired = CoreShippingContract::available();
		$reader = CoreShippingContract::READER;
		$db     = $paired ? ( $GLOBALS['wpdb'] ?? null ) : null;
		$scope  = is_object( $db ) ? $reader::capture_scope( $db ) : null;
		if ( $paired && null === $scope ) {
			wp_die( '資料庫連線讀不到物流單資料，沒有送出列印。請回訂單頁重新按列印。', 503 );
		}

		// 🔴 key 的**確切格式**要在碰任何 transient 或送出任何 header 之前驗完。
		//
		// 舊版直接 `(string)` 轉型：`?key[]=x` 會發 array-to-string warning（而且是在輸出
		// 之前），並以捏造出來的識別碼 `Array` 去對 transient 做讀取**與無條件刪除**。
		// key 又沒有格式檢查，於是任何輸入都變成一次 transient 往返。
		//
		// 真實格式由鑄造端決定：`EcpayShippingRequester` 用
		// `wp_generate_password( 24, false, false )`，即 24 個 `[A-Za-z0-9]`。
		// 錯誤訊息維持既有那一句，不回顯 key、也不回顯 transient 名稱。
		// 驗的是 **unslash 後的原值**，不先 sanitize：這條 regex 比任何 sanitizer 都嚴格，
		// 讓閘門成為唯一權威。先 `sanitize_text_field()` 的話，`…01%0A` 會被 trim 成合法
		// 長度而通過——但鑄造端從來不會產生帶換行的 key。
		$raw_key = $_GET['key'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key     = is_string( $raw_key ) ? wp_unslash( $raw_key ) : null;
		if ( is_string( $key ) && 1 === preg_match( '/\Ays_ec_print_verified_ecpay_[a-f0-9]{32}\z/D', $key ) ) {
			if ( ! $paired || ! CoreShippingContract::print_available() || ! $reader::scope_matches( $db, $scope )
				|| ! \YangSheep\Ecommerce\Admin\YSShippingPrint::render_verified_ecpay_handoff( $key ) ) {
				wp_die( '這份列印資料已經用過、過期，或訂單的物流單已經更換。請回訂單頁重新按列印。', 410 );
			}
			exit;
		}
		if ( ! is_string( $key ) || 1 !== preg_match( '/^[A-Za-z0-9]{24}$/D', $key ) ) {
			wp_die( esc_html__( '列印網址不完整，沒有送出列印。請回訂單頁重新按列印。', 'ys-cart-ecpay' ), 400 );
		}

		$payload = get_transient( 'ys_ec_ecpay_print_' . $key );
		if ( ! $paired ) {
			delete_transient( 'ys_ec_ecpay_print_' . $key );
		} elseif ( ! $reader::scope_matches( $db, $scope ) ) {
			wp_die( '資料庫連線在列印途中更換，沒有送出列印。請回訂單頁重新按列印。', 503 );
		}

		if ( ! is_array( $payload ) || empty( $payload['api_url'] ) || empty( $payload['fields'] ) || ! is_array( $payload['fields'] ) ) {
			if ( $paired ) {
				delete_transient( 'ys_ec_ecpay_print_' . $key );
			}
			wp_die( esc_html__( '這份列印資料已經用過或過期，沒有送出列印。請回訂單頁重新按列印。', 'ys-cart-ecpay' ), 410 );
		}

		$method_id = sanitize_key( (string) ( $payload['method_id'] ?? '' ) );
		if ( $paired && ! CoreShippingContract::print_binding_valid( $payload['local_binding'] ?? null, $db, $scope, $method_id ) ) {
			wp_die( '訂單的物流單已經更換，這份列印資料不能再用。請回訂單頁重新按列印。', 410 );
		}
		if ( ! ShippingMethodOperability::is_operable( $method_id ) ) {
			wp_die( esc_html__( '這個綠界物流方式目前不能用（沒有啟用、物流憑證不完整，或中華郵政沒有設定包裹預設重量），沒有送出列印。請到綠界設定頁核對物流方式。', 'ys-cart-ecpay' ), 403 );
		}
		// 🔴 reader lease：本頁輸出的表單會直接 POST 給綠界，且下方以當下
		// 憑證重驗 payload——設定 commit 期間不服務（維護結束後重按列印即可）。
		$lease = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			wp_die( esc_html__( '綠界設定維護中：設定正在儲存，或上一次儲存沒有完成，這次沒有送出列印。請到綠界設定頁確認已儲存，再重新按列印。', 'ys-cart-ecpay' ), 503 );
		}
		$credentials = Settings::logistics_credentials_for_method( $method_id );
		$fields = $payload['fields'];
		$spec = EcpayShippingCatalog::print_spec( $method_id );
		$expected_api_url = null === $spec ? '' : Settings::logistics_endpoint( (string) $spec['path'], $method_id );
		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) || ( $paired && ! $reader::scope_matches( $db, $scope ) ) ) {
			wp_die( esc_html__( '列印途中綠界設定正在儲存，或資料庫連線有變動，沒有送出列印。請回訂單頁重新按列印。', 'ys-cart-ecpay' ), 503 );
		}
		if ( '' === $expected_api_url
			|| ! hash_equals( $expected_api_url, (string) $payload['api_url'] )
			|| '' === $credentials['merchant_id']
			|| ! isset( $fields['MerchantID'], $fields['CheckMacValue'] )
			|| ! hash_equals( $credentials['merchant_id'], (string) $fields['MerchantID'] )
			|| ! CheckMacValue::verify( $fields, $credentials['hash_key'], $credentials['hash_iv'], 'md5' ) ) {
			wp_die( esc_html__( '這份列印資料和目前的綠界物流設定（商店代號、金鑰或測試／正式環境）不符，沒有送出列印。請回訂單頁重新按列印。', 'ys-cart-ecpay' ), 403 );
		}

		$api_url = (string) $payload['api_url'];
		$host    = strtolower( (string) wp_parse_url( $api_url, PHP_URL_HOST ) );
		if ( ! in_array( $host, [ 'logistics.ecpay.com.tw', 'logistics-stage.ecpay.com.tw' ], true ) ) {
			wp_die( esc_html__( '列印網址不是綠界的物流主機，沒有送出列印。請回訂單頁重新按列印。', 'ys-cart-ecpay' ), 400 );
		}
		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) || ( $paired && ! $reader::scope_matches( $db, $scope ) ) ) {
			wp_die( esc_html__( '列印途中綠界設定正在儲存，或資料庫連線有變動，沒有送出列印。請回訂單頁重新按列印。', 'ys-cart-ecpay' ), 503 );
		}
		// 送出表單前再核對一次目前使用的物流單；刪得掉這份資料的那一次才送，重複開啟不會送兩次。
		if ( $paired && ( ! CoreShippingContract::print_binding_valid( $payload['local_binding'], $db, $scope, $method_id )
			|| ! delete_transient( 'ys_ec_ecpay_print_' . $key ) || ! $reader::scope_matches( $db, $scope ) ) ) {
			wp_die( '這份列印資料已經用過，或訂單的物流單已經更換。請回訂單頁重新按列印。', 409 );
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		status_header( 200 );
		header_remove( 'Content-Type' );
		header( 'Content-Type: text/html; charset=UTF-8' );
		nocache_headers();

		?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
	<meta charset="utf-8">
	<title>列印綠界物流單</title>
	<meta name="viewport" content="width=device-width, initial-scale=1">
</head>
<body>
	<form id="ys-cart-ecpay-print" method="post" action="<?php echo esc_url( $api_url ); ?>">
		<?php foreach ( $payload['fields'] as $name => $value ) : ?>
			<input type="hidden" name="<?php echo esc_attr( (string) $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>">
		<?php endforeach; ?>
		<noscript><button type="submit">列印</button></noscript>
	</form>
	<script>document.getElementById('ys-cart-ecpay-print').submit();</script>
</body>
</html>
		<?php
		exit;
	}
}
