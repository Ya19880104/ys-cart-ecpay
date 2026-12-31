<?php
/**
 * 已繳過的繳費代碼重新取號測試（v124、v125）共用：真核心（YS_CORE_ROOT）的純函式＋真外掛＋從測試站資料庫讀出來的訂單列。
 *
 * 核心的訂單讀寫（YSOrder）換成一列記憶體資料，寫入走 payment_detail_wpdb_adapter.php，所以「零寫入」數的是真的 UPDATE。
 * used_code_repay_rows.json 是測試站（YS CART 3.0.7＋綠界測試商店 3002607）上照顧客流程做出來的列，只留付款判斷會讀的欄位：
 *   issued 剛取號；paid 已繳；used 已繳、店家在「訂單異常」確認處理過改回等候付款；used_rotated／used_reissued 之後換成新號／新號取好；
 *   direct 店家直接把已付款改成等候付款、沒有確認；manual 登記人工收款之後改回；open_used 換過一次方式、第二組繳掉後改回，第一組
 *   還能繳；ledger_paid 換成信用卡之後第一組才繳掉，記在前一組付款紀錄；ledger_used 同上、店家確認處理過之後改回。
 */

declare(strict_types=1);

namespace {
	defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ );
	defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) || define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );

	function __( string $text, string $domain = '' ): string { unset( $domain ); return $text; }
	function esc_html( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function wp_json_encode( $value, int $flags = 0 ) { return json_encode( $value, $flags | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }
	function current_time( string $type ): string { unset( $type ); return '2026-12-27 12:00:00'; }
	function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
	function wp_timezone(): DateTimeZone { return new DateTimeZone( 'Asia/Taipei' ); }
	function apply_filters( string $hook, $value, ...$args ) { unset( $hook, $args ); return $value; }
	function do_action( string $hook, ...$args ): void { unset( $hook, $args ); }

	require_once __DIR__ . '/payment_detail_wpdb_adapter.php';

	/** 一列訂單；付款明細以外的欄位也照 WHERE 比對。 */
	final class UsedCodeWpdb extends PaymentDetailWpdbAdapter {
		/** @param array<string,mixed> $row */
		public function __construct( array $row ) {
			$this->value = is_array( $row['payment_detail'] ) ? wp_json_encode( $row['payment_detail'] ) : $row['payment_detail'];
			unset( $row['payment_detail'] );
			$this->columns = $row;
		}
	}

	$used_code_core = (string) getenv( 'YS_CORE_ROOT' );
	if ( '' === $used_code_core || ! is_file( $used_code_core . '/src/Services/Payment/YSPaymentAttempt.php' ) ) {
		fwrite( STDERR, "YS_CORE_ROOT 要指到配對的 YS CART 原始碼。\n" );
		exit( 2 );
	}
	spl_autoload_register( static function ( string $class ) use ( $used_code_core ): void {
		foreach ( [ 'YangSheep\\YSCartEcpay\\' => dirname( __DIR__, 3 ) . '/src/', 'YangSheep\\Ecommerce\\' => $used_code_core . '/src/' ] as $prefix => $root ) {
			$file = $root . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) {
				require_once $file;
				return;
			}
		}
	} );

	/** 這個核心有沒有「已繳過的代碼」（3.0.7 起）；外掛的新行為跟著它開關。 */
	function used_code_core_supported(): bool {
		return is_file( getenv( 'YS_CORE_ROOT' ) . '/src/Services/Payment/YSUsedPaymentCode.php' );
	}

	/**
	 * 一列測試資料；還能繳的那一組期限改成三天後（資料裡的是取號當天算的日期）。
	 *
	 * @return array<string,mixed>
	 */
	function used_code_row( string $name, string $retired_expires = '+3 days' ): array {
		static $rows = null;
		$rows ??= json_decode( (string) file_get_contents( __DIR__ . '/used_code_repay_rows.json' ), true, 512, JSON_THROW_ON_ERROR );
		$row = $rows[ $name ];
		foreach ( $row['payment_detail']['_ys_retired_payment_codes'] ?? [] as $key => $code ) {
			unset( $code );
			$row['payment_detail']['_ys_retired_payment_codes'][ $key ]['expires'] = date( 'Y/m/d', (int) strtotime( $retired_expires ) );
		}
		return $row;
	}

	/** @param array<string,mixed> $row */
	function used_code_order( array $row ): object {
		$row['payment_detail'] = wp_json_encode( $row['payment_detail'] );
		return (object) $row;
	}
}

namespace YangSheep\Ecommerce\Models {
	class YSOrder {
		public static function table(): string { return 'wp_ys_ec_orders'; }
		public static function forget( int $id ): void { unset( $id ); }
		public static function find( int $id ): ?object {
			global $wpdb;
			return $id === (int) ( $wpdb->columns['id'] ?? 0 ) && is_string( $wpdb->value ) ? (object) ( $wpdb->columns + [ 'payment_detail' => $wpdb->value ] ) : null;
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	class YSLogger {
		/** @var list<string> */
		public static array $lines = [];
		public static function error( string $channel, string $message, array $context = [] ): void { unset( $channel, $context ); self::$lines[] = 'error ' . $message; }
		public static function warning( string $channel, string $message, array $context = [] ): void { unset( $channel, $context ); self::$lines[] = 'warning ' . $message; }
		public static function info( string $channel, string $message, array $context = [] ): void { unset( $channel, $context ); self::$lines[] = 'info ' . $message; }
	}
}

namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		/** @return array{merchant_id:string,hash_key:string,hash_iv:string,test_mode:bool} */
		public static function payment_credentials(): array {
			return [ 'merchant_id' => '3002607', 'hash_key' => 'fixture-hash-key', 'hash_iv' => 'fixture-hash--iv', 'test_mode' => true ];
		}
	}
}
