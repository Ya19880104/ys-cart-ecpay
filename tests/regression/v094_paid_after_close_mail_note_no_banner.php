<?php
/**
 * v094 — 已結束訂單收到付款、店家通知信沒有寄出：不做後台全頁提示，只寫在那張訂單的訂單紀錄
 *
 * 使用者 12-10：後台設定頁最上方的紅色提示（「綠界：已結束的訂單收到付款，店家通知信沒有寄出。…清除提示」）造成困擾，
 * 這種提示不要做成全頁橫幅。拿掉後台提示（admin_notices 與清除入口），也不再寫提示用的 option；事件照樣留在那張訂單的訂單紀錄
 * （外掛那一則訂單備註後面接一句一般文字的說明，見 v081／v082／v085 的流程格），並記一筆 error log。
 *   B-*  後台提示整個拿掉：類別檔不在、沒有提示 option 與清除入口的鍵、Plugin::init() 不註冊。src 只有一處用到 admin_notices：
 *        綠界設定存檔後回到「供應商管理」說明結果（v119），不是這種提示。
 *   N-*  接在訂單備註後面的說明（期望值全部手寫，一般文字、不寫「核心」）。
 *   R-*  店家信沒寄出時的原因判斷（核心範本服務替身）。
 *   L-*  report_mail_not_sent()：只記 error log（寫明已記在訂單紀錄、不提後台提示），不碰任何 option。
 * 舊版沒有新方法時記 FAIL，不讓整支停掉。
 *
 * Run: php tests/regression/v094_paid_after_close_mail_note_no_banner.php
 */

declare(strict_types=1);

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}
	$GLOBALS['v094_option_calls'] = [];
	function __( $text, $domain = '' ) { return $text; }
	function get_option( string $name, $default = false ) { $GLOBALS['v094_option_calls'][] = [ 'get', $name ]; return $default; }
	function update_option( string $name, $value, $autoload = null ): bool { $GLOBALS['v094_option_calls'][] = [ 'update', $name ]; return true; }
	function delete_option( string $name ): bool { $GLOBALS['v094_option_calls'][] = [ 'delete', $name ]; return true; }
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static array $entries = [];
		public static function error( string $channel, string $message, array $context = [] ): void { self::$entries[] = [ 'error', $message, $context ]; }
		public static function warning( string $channel, string $message, array $context = [] ): void { self::$entries[] = [ 'warning', $message, $context ]; }
		public static function info( string $channel, string $message, array $context = [] ): void { self::$entries[] = [ 'info', $message, $context ]; }
	}
}

namespace YangSheep\Ecommerce\Email {
	/** 核心範本服務替身：$present＝「訂單結束後收到款項」範本在不在；$throws＝查範本丟例外。 */
	final class YSEmailManager {
		public static bool $present = true;
		public static bool $throws  = false;
		public static array $asked  = [];
		public static function get_instance(): self { return new self(); }
		public function get_template( string $key ): ?object {
			self::$asked[] = $key;
			if ( self::$throws ) {
				throw new \RuntimeException( 'db down' );
			}
			return self::$present ? (object) [ 'email_key' => $key ] : null;
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	final class YSPaymentSettlementPolicy {
		public const TEMPLATE_PAID_AFTER_CLOSE = 'admin_payment_received_after_close';
	}
}

namespace {
	use YangSheep\Ecommerce\Email\YSEmailManager;
	use YangSheep\Ecommerce\Utils\YSLogger;
	use YangSheep\YSCartEcpay\Ecpg\EcpgSettlement;

	$root = str_replace( '\\', '/', dirname( __DIR__, 2 ) );
	require_once $root . '/src/Ecpg/EcpgSettlement.php';

	$pass   = 0;
	$fail   = 0;
	$assert = static function ( bool $ok, string $label, $evidence = null ) use ( &$pass, &$fail ): void {
		if ( $ok ) {
			++$pass;
			echo "  PASS  {$label}\n";
			return;
		}
		++$fail;
		echo "  FAIL  {$label}" . ( null === $evidence ? '' : ' -- ' . json_encode( $evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n";
	};
	/** @return array<string,string> 相對路徑 => 內容（src 底下全部 .php）。 */
	$src_files = static function () use ( $root ): array {
		$out = [];
		$it  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) ) {
				$path         = str_replace( '\\', '/', $file->getPathname() );
				$out[ substr( $path, strlen( $root ) + 1 ) ] = (string) file_get_contents( $path );
			}
		}
		ksort( $out );
		return $out;
	};
	$matching = static function ( array $files, string $needle ): array {
		return array_keys( array_filter( $files, static fn ( string $text ): bool => str_contains( $text, $needle ) ) );
	};

	echo "## v094 paid-after-close mail not sent: order note only, no admin banner\n";

	// ── B：後台提示整個拿掉 ──
	$src = $src_files();
	$assert( ! is_file( $root . '/src/Admin/EcpayPaidAfterCloseMailNotice.php' ), 'B1 後台提示類別檔已移除（src/Admin/EcpayPaidAfterCloseMailNotice.php 不在）' );
	$assert( [ 'src/Admin/EcpaySettings.php' ] === $matching( $src, 'admin_notices' )
		&& 1 === substr_count( $src['src/Admin/EcpaySettings.php'], 'admin_notices' )
		&& str_contains( $src['src/Admin/EcpaySettings.php'], "add_action( 'admin_notices', [ __CLASS__, 'render_providers_page_notice' ], 10, 0 );" ),
		'B2 src 底下的 admin_notices 只有設定存檔後回供應商管理的那一處，沒有訂單收款的後台提示', $matching( $src, 'admin_notices' ) );
	$templates = [];
	foreach ( glob( $root . '/templates/admin/*.php' ) ?: [] as $path ) {
		$templates[ basename( $path ) ] = (string) file_get_contents( $path );
	}
	$bootstrap = [ 'ys-cart-ecpay.php' => (string) file_get_contents( $root . '/ys-cart-ecpay.php' ) ];
	$option_hits = array_merge( $matching( $src, 'paid_after_close_mail_alerts' ), $matching( $templates, 'paid_after_close_mail_alerts' ), $matching( $bootstrap, 'paid_after_close_mail_alerts' ) );
	$assert( [] === $option_hits, 'B3 不再讀寫提示用的 option，也沒有清除提示的 admin_post 入口（ys_cart_ecpay_paid_after_close_mail_alerts／ys_cart_ecpay_clear_paid_after_close_mail_alerts）', $option_hits );
	$assert( [] === $matching( $src, 'EcpayPaidAfterCloseMailNotice' ), 'B4 src 沒有任何地方再用 EcpayPaidAfterCloseMailNotice（Plugin::init() 不註冊、結算不記提示）', $matching( $src, 'EcpayPaidAfterCloseMailNotice' ) );
	$assert( [] === $matching( $src, 'core_claimed_every_paid_after_close' ), 'B5 只給後台提示自動消失用的 core_claimed_every_paid_after_close() 一併拿掉', $matching( $src, 'core_claimed_every_paid_after_close' ) );

	// ── N：接在訂單備註後面的說明 ──
	$want = [
		'template_missing' => '店家通知信沒有寄出：找不到「訂單結束後收到款項」信件範本，請到信件設定補上。',
		'not_notified'     => '店家通知信沒有寄出，請確認 YS CART 版本與信件設定。',
	];
	$has_note = method_exists( EcpgSettlement::class, 'mail_not_sent_note' );
	$assert( $has_note, 'N0 EcpgSettlement::mail_not_sent_note() 存在' );
	foreach ( $want as $reason => $text ) {
		$got = $has_note ? EcpgSettlement::mail_not_sent_note( $reason ) : null;
		$assert( $text === $got, 'N-' . $reason . ' 說明＝「' . $text . '」', $got );
	}
	$got = $has_note ? EcpgSettlement::mail_not_sent_note( 'something_else' ) : null;
	$assert( $want['not_notified'] === $got, 'N-UNKNOWN 其他原因代碼一律用沒寄出的一般說明', $got );
	$plain = true;
	foreach ( $want as $reason => $text ) {
		$got   = $has_note ? (string) EcpgSettlement::mail_not_sent_note( $reason ) : '<missing>';
		$plain = $plain && $got === strip_tags( $got ) && ! str_contains( $got, '核心' ) && ! str_contains( $got, '後台' ) && ! str_contains( $got, '查單' );
	}
	$assert( $has_note && $plain, 'N-PLAIN 說明是一般文字：沒有 HTML，不寫「核心」「後台」，也不寫查單（K-04／延遲帳本兩條路沒有查單）' );

	// ── R：原因判斷 ──
	$has_reason = method_exists( EcpgSettlement::class, 'mail_not_sent_reason' );
	$assert( $has_reason, 'R0 EcpgSettlement::mail_not_sent_reason() 存在' );
	YSEmailManager::$present = false; YSEmailManager::$throws = false; YSEmailManager::$asked = [];
	$got = $has_reason ? EcpgSettlement::mail_not_sent_reason() : null;
	$assert( 'template_missing' === $got && [ 'admin_payment_received_after_close' ] === YSEmailManager::$asked, 'R1 範本不存在＝template_missing（只查一次「訂單結束後收到款項」範本）', [ $got, YSEmailManager::$asked ] );
	YSEmailManager::$present = true; YSEmailManager::$asked = [];
	$got = $has_reason ? EcpgSettlement::mail_not_sent_reason() : null;
	$assert( 'not_notified' === $got, 'R2 範本在＝not_notified', $got );
	YSEmailManager::$throws = true; YSEmailManager::$asked = [];
	$got = $has_reason ? EcpgSettlement::mail_not_sent_reason() : null;
	$assert( 'not_notified' === $got, 'R3 查範本丟例外＝not_notified（不往外丟）', $got );
	YSEmailManager::$throws = false;

	// ── L：report_mail_not_sent() 只記 log ──
	YSLogger::$entries = []; $GLOBALS['v094_option_calls'] = [];
	$order  = (object) [ 'id' => 42, 'status' => 'cancelled' ];
	$thrown = null;
	try {
		EcpgSettlement::report_mail_not_sent( $order, 'cancelled', 'YS42TMTN', '2612100000000001', 'ecpay_notify', 'template_missing' );
	} catch ( \Throwable $t ) {
		$thrown = get_class( $t ) . ': ' . $t->getMessage();
	}
	$errors = array_values( array_filter( YSLogger::$entries, static fn ( array $e ): bool => 'error' === $e[0] ) );
	$msg    = (string) ( $errors[0][1] ?? '' );
	$assert(
		null === $thrown && 1 === count( YSLogger::$entries ) && 1 === count( $errors )
			&& str_contains( $msg, '店家通知信沒有寄出' ) && str_contains( $msg, '訂單紀錄' ) && ! str_contains( $msg, '後台' ) && ! str_starts_with( $msg, 'CRITICAL' )
			&& 'template_missing' === ( $errors[0][2]['reason'] ?? null ) && 42 === ( $errors[0][2]['order_id'] ?? null ) && 'ecpay_notify' === ( $errors[0][2]['source'] ?? null )
			&& '2612100000000001' === ( $errors[0][2]['trade_no'] ?? null ),
		'L1 report_mail_not_sent()：一筆 error（不是 CRITICAL），寫明店家通知信沒有寄出、已記在訂單紀錄，不提後台提示；context 帶訂單、來源、原因、交易編號',
		[ $thrown, YSLogger::$entries ]
	);
	$assert( [] === $GLOBALS['v094_option_calls'], 'L2 report_mail_not_sent() 不讀寫任何 option', $GLOBALS['v094_option_calls'] );

	echo "\nv094: {$pass} PASS / {$fail} FAIL\n";
	exit( $fail > 0 ? 1 : 0 );
}
