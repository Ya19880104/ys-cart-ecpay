<?php
/**
 * v081 — 站內付 2.0 成功方向的通知沒記到本筆付款就不准回 1|OK（W6 普查 M05，CTRL1015-ADDON-ECPAY-ECPG-NOTIFY-ACK-FIX-1203）
 *
 * 綠界回報已付款（RtnCode 1，TradeStatus 1 或沒帶）的通知，若這次沒有建立本筆已付款收據，ReturnURL 只有在
 * 「同一筆付款已經入帳」能重讀證明時才可以回 1|OK；其餘一律回可重試的失敗（HTTP 500），讓綠界重送並留 CRITICAL
 * 給人工核對。非 retryable 的失敗不得稱 already_paid。本檔對著 production `EcpgSettlement` 與
 * `EcpgPaymentController` 驗證：
 *
 *   紅格（修前會回 rejected／already_paid 並 ACK）
 *     E-MISSING-TRADE   成功結果沒帶 TradeNo。
 *     E-ROTATE          claim 綁得上、查單已付款，進核心 CAS 前付款嘗試輪替（核心回 stale）；訂單列已記著這個 TradeNo
 *                       但訂單仍待付款（E-ROTATE-2）也一樣。
 *     E-ARCHIVED        成功結果屬於已歸檔的付款嘗試。
 *     E-UNBOUND         成功結果綁不上目前付款嘗試（金額不符）。E-UNBOUND-2（派送已收尾成失敗、訂單待付款）自主控 CTRL1015
 *                       12-04 裁定 J-04(1) 起改為借失敗方向的 claim、查單核實後推成已付款（具名的期望變更）。
 *     E-QUERY-MISMATCH  成功結果與綠界查單不符。
 *     E-FAIL-QUERY-PAID 失敗回呼、查單卻已付款，但成功方向的 claim 綁不上。
 *     E-ALREADY         核心以訂單狀態拒絕（舊核心形狀）或回非陣列，訂單在已付款／履約狀態，但不是這一筆付款
 *                       （訂單列或付款明細記的 TradeNo 不同、沒有本筆收據）：不得稱 already_paid。
 *     E-FOREIGN         成功結果的 MerchantID 不是本站：ReturnURL 不 ACK。
 *   正控
 *     K-NORMAL          正常付款 ACK，重送只入帳一次。
 *     K-SAME            真正已付清的同一筆（狀態已付款／履約、TradeNo 相同、有本筆收據）可 ACK。
 *     K-RACE            CAS 前另一條路已把同一筆付款記好（核心回 stale）：重讀證明成立，可 ACK。
 *     K-RACE-CRON       同上，但先記好的是核心收尾排程（交易編號只在付款明細，訂單列沒有 gateway_trade_no）。
 *     K-RACE-CARD       同上但這份 payload 帶的卡還沒存好：不 ACK（BindCardID 只在這份 payload 裡）。
 *     K-UNVERIFIED      查單不明照舊 500（0|Verification Pending）。
 *     K-CLOSED          已結束訂單查單證實付款、記號落盤：照舊 ACK（paid_after_close）。
 *     K-FAILURE         失敗方向的拒絕照舊 ACK（不涉及收款）。
 *   終審補格（CTRL1015-ADDON-ECPAY-ECPG-NOTIFY-J-FIX-1204；終審 J-01、J-02，原樣搬自終審者的探針測具，標籤 X-…）
 *     X-EDGE-UNBOUND／X-EDGE-ARCHIVED（含 X-G-）  J-02：已歸檔或綁不上的成功結果，即使付款明細記著同一個 TradeNo、
 *                       訂單已由別的路徑付清、收據也在，也不做同一筆證明，一律 unapplied、ReturnURL 不 ACK。
 *     X-COL-PRECEDENCE  訂單列的 gateway_trade_no 有值時只看欄位（明細記著這一筆也不算）。
 *     X-DETAIL-EMPTY／X-DETAIL-SPLIT-1／-2  付款明細兩個鍵都沒值、或兩鍵不一致時不算同一筆。
 *     X-NO-TRADESTATUS  沒帶 TradeStatus 的成功結果也算回報已付款（reports_paid()）。
 *     X-PENDING         RtnCode 1、TradeStatus 0 是 pending，ReturnURL 照舊 ACK。
 *     X-RECEIPT-TARGET  收據列的 target 不是 processing 不算本筆收據。
 *     X-GUEST-CARD      訪客訂單（沒有會員）的 payload 帶卡，不因存卡回 500。
 *     X-FRESH-REREAD／X-FROM-CORE  YSOrder 替身開每請求快取：同一筆證明要 forget() 後重讀，from 用核心回報的值。
 *   主控 CTRL1015 12-04 裁定（站內付 success_not_applied() 的已歸檔／重複付款；依據：使用者 12-04 重複付款定案「訂單保留兩筆
 *   收款備註，通知店家檢查並退款，不自動退款」，做法比照 AIO 的 J-04(2)）
 *     具名的期望變更：E-ARCHIVED、E-ALREADY-1／-3／-5、X-EDGE-UNBOUND、X-EDGE-ARCHIVED、X-COL-PRECEDENCE、X-DETAIL-EMPTY、
 *                       X-DETAIL-SPLIT-1／-2、X-NO-TRADESTATUS，以及 ReturnURL 的 G-ARCHIVED、G-ALREADY、X-G-NO-TRADESTATUS-ARCHIVED、
 *                       X-G-COL-PRECEDENCE、X-G-DETAIL-EMPTY、X-G-EDGE-UNBOUND、X-G-EDGE-ARCHIVED。原本斷言 unapplied／HTTP 500；改成
 *                       要查單的來源先查單核實，在付款明細的 ecpay_ecpg_late_paid 留記錄、用核心 with_note() 加訂單備註（同一次
 *                       寫入，訂單狀態 CAS），回 recorded、ReturnURL 回 1|OK。各格註解寫原斷言與依據。
 *     不變（12-04 當時）：E-ALREADY-2、X-RECEIPT-TARGET（訂單列記的就是這一筆，不是重複付款）、E-ALREADY-4（confirm 不查單）、
 *                       沒帶 TradeNo、查單不符、stale、金額綁不上而訂單待付款、失敗回呼查單已付款而綁不上（訂單待付款）。
 *                       其中 E-ALREADY-2、X-RECEIPT-TARGET 與失敗回呼那格在 12-05 R5 改了，見下段。
 *     新格 L-…          已歸檔＋訂單已由別筆付清（duplicate）、已歸檔＋訂單列記的就是這一筆（J-02 照舊）、已歸檔＋已結束（核心
 *                       通知＋記號）、已歸檔＋其他狀態（unattributed）、已歸檔用回呼金額查單、查單不明／不符、記錄讀不懂、
 *                       訂單狀態 CAS 落敗、記過的重送不查單、confirm 不記、OrderResultURL 也記、綁不上＋已付款別筆／同一筆；
 *                       ReturnURL 對應格。
 *   主控 CTRL1015 12-05 裁定 R5（CTRL1015-ADDON-ECPAY-ECPG-NOTIFY-J-FIX-R5-1205）
 *     R5-1 訂單已付款、訂單列記的就是這一筆、卻沒有這次付款嘗試的收據可以證明時，不准直接當重送回 OK：要查單的來源先查單，在寫入的
 *          訂單狀態 CAS 裡看最新付款明細，記的交易編號就是這一筆、實付金額 paid_amount 等於查單金額＝同一筆（ecpay_ecpg_late_paid
 *          留 same_payment、不加備註、不記 CRITICAL，回 already_paid）；證明不了＝possible_duplicate（記錄＋備註＋CRITICAL，recorded）。
 *          具名的期望變更：E-ALREADY-2、X-RECEIPT-TARGET、L-ARCHIVED-SAME、L-UNBOUND-SAME、L-G-ARCHIVED-SAME（原本 unapplied／
 *          不查單／HTTP 500）。新格 R1-…：證明成立（已歸檔、綁不上、核心拒絕三條路）、金額不同／交易編號不同／沒有實付金額、查單
 *          不明／不符、重送、CAS 落敗、並行、兩次、帶卡、confirm、有收據照舊不查單；ReturnURL 對應格。
 *     R5-2 失敗回呼、查單已付款而成功方向綁不上：借失敗方向的綁定，待付款訂單照一般流程推成已付款。具名的期望變更：E-FAIL-QUERY-PAID、
 *          G-FAIL-QUERY-PAID（原本 unapplied／HTTP 500）。新格 R2-…：查單不明、查單不符、CAS 前付款嘗試輪替。
 *     R5-3 已結束訂單：核心的備註照舊，外掛在留記號的同一次寫入另加一則備註（綠界訂單編號、交易編號、金額）；只有確定重複付款（已退款、
 *          訂單列是另一筆、付款明細記的付清交易也不是這一筆）才寫「重複付款，請到綠界後台人工退款」。新格 R3-…（舊格的斷言不動）。
 *   主控 CTRL1015 12-05 第六顆裁定
 *     2／3 確定重複付款＝訂單上已有另一筆成功付款的紀錄（已付款／履約中，或已退款而記的是別筆）而這次是不同交易；已取消、已關閉的訂單
 *          不算重複；站內付已退款訂單照舊要訂單列與付款明細都記別筆（續約扣款被拒的列不算）。CRITICAL 照同一個判準：已結束訂單只有確定
 *          重複才寫重複付款；已付款訂單判不出由哪一筆付清（possible_duplicate）寫「可能重複付款」。具名的期望變更：L-ARCHIVED-REFUNDED、
 *          R3-REFUNDED-NO-COLUMN 與 R3-REFUNDED-DETAIL-*／R3-REFUNDED-NO-COLUMN-DETAIL-OTHER／R3-CANCELLED-OTHER／R3-REFUNDED-SAME-COLUMN
 *          （原本斷言 CRITICAL 寫重複付款）。
 *     4    一筆款只留一則備註：核心已為這一筆寫過「已結束訂單收到付款」的備註（收款事實或通知認領在付款明細裡），外掛不再寫同性質的一則，
 *          改寫一則「補充說明（同一筆付款，不是另一筆）」，補核心缺的綠界訂單編號與金額；確定重複時補充說明寫付清的那一筆並請店家退款。
 *          核心沒寫才寫外掛自己完整的一則。新格 R6-…（核心替身照 b571dfb 的現金道寫事實＋備註＋認領）。
 *     5    錢的紀錄（外掛記號）寫好就回 OK；核心沒有為這一筆認領通知（＝店家信沒寄：範本不存在、核心沒通知或丟例外）時記一筆 error
 *          （不是 CRITICAL）並記進後台中央提示（EcpayPaidAfterCloseMailNotice），原因 template_missing／not_notified；提示寫不進去也照樣
 *          回 OK。只有記號沒寫成才回 500。新格 R6-…。提示只在「這一次是我們寫下記號」時發：核心 CAS 衝突重跑 mutator 時每次重新判斷
 *          （R6-CAS-RETRY-…；$GLOBALS['ys_cas_conflict'] 模擬衝突一次）。
 *   主控 CTRL1015 12-05 非作者終審（CTRL1015-ADDON-ECPAY-ECPG-K01K02-1205）
 *     K-01 付款明細記著這一筆、金額也對，還要是綠界回報付款成功的形狀（trade_status '1'，或沒有 trade_status 而 response_code '1'；
 *          response_code 有值就要是 '1'；不是人工收款登記）才算同一筆／付清訂單的交易。具名的夾具變更（斷言不變）：$detail_paid() 預設
 *          補上站內付回呼的成功欄位，r3_refunded_other 的核心付款明細也補上。新格 K01-…：被拒的續約扣款＋人工收款登記／手動改已付款、
 *          同一筆晚到成功＝possible_duplicate（備註＋CRITICAL）；正常續約成功的重送仍是 same_payment；已結束路徑不把被拒的那一筆當成
 *          付清訂單的交易；ReturnURL 對應格。
 *     K-02 店家信沒寄出的提示只在核心刻意不通知（原付款的重送：核心有 original_payment_recorded() 而且回真、訂單在核心現金道、訂單列
 *          就是這一筆、核心收款狀態讀得懂、站內付的付款明細是付款成功的形狀）時免除。核心替身多一個 YSOrderRefundEligibility（子程序帶
 *          --old-core 時不宣告，模擬 2.67.11～3.0.1），YSEmailManager 多一個 $throws。具名的期望變更：R6-SAME-ROW（原本斷言不提示，
 *          改成提示 not_notified；該格的核心付款明細沒有付款成功的形狀、original_payment_recorded() 回假）。新格 K02-…（含舊核心、
 *          b571dfb 的 cash_fact_conflict、例外、現金道以外、收款狀態讀不懂）；刻意不通知時外掛備註寫明是原付款的再次通知（O-06）。
 *     T-01 站內付已結束記號的寫入釘進來時讀到的訂單狀態：查單到寫入之間店家把已取消的訂單改回已付款，CAS 落敗、什麼都不寫、500（T01-…）。
 *     T-02 查範本丟例外＝原因 not_notified（T02-…）。
 *   使用者 12-10（具名的期望變更：後台全頁提示造成困擾，拿掉）：上面裁定 5 的「後台中央提示」不再有，也不再寫提示用的 option。店家信
 *     沒寄出時，說明接在同一則外掛備註的最後面（同一次寫入；範本不存在／其他原因各一句，期望值手寫在 $mail_note），error log 照記
 *     （訊息改寫「已寫在訂單紀錄」）。$mail_alert()／$no_mail_alert() 改看備註與 log、要求 option 始終沒有寫；R6-ALERT-THROWS 改成
 *     「option 寫入會丟例外也碰不到」；ReturnURL 版 R6-G-…、K02-G-… 的 alerts 一律 null，改看備註裡的說明。
 *   主控 CTRL1015 12-05 K01K02 R2 裁定 (4)：原付款重送（核心刻意不通知）是核心預期的重送，店家不用做事：log 改記 info，寫「同一筆付款
 *     重送，已確認為訂單記錄的原付款，無需處理」，不再記 CRITICAL、不寫人工處理。具名的期望變更：K02-REPLAY 原本斷言剛好一筆不寫重複付款的
 *     CRITICAL，改成沒有 CRITICAL。新格 K02-LOG-…、K02-G-LOG-LEVEL：原付款重送記 info 與字樣；不確定、確定重複、已付款的可能重複付款
 *     照舊 CRITICAL 與人工處理／退款字樣。
 *   主控 CTRL1015 12-05 K01K02 R3：原付款重送時回給呼叫端的結果也要準確：狀態照舊 paid_after_close，訊息改成「同一筆付款重送，已確認為
 *     訂單記錄的原付款，無需處理。」並帶 original_replay；同一筆的重送（記號已在）與已歸檔付款嘗試的路徑也一樣。OrderResultURL（顧客的
 *     結果頁）據此顯示「付款已完成」。其他已結束訂單收到的付款訊息一字不改。新情境 k02_*_resend、k02_archived_*；子程序帶 --result 時
 *     走 OrderResultURL。新格 K02-OUTCOME-…、K02-G-RESULT-PAGE。
 *   主控 CTRL1015 12-06 R3 非作者審（CTRL1015-ADDON-ECPAY-ECPG-R3-K01-CELLS-1206，只補格、產品碼不動）
 *     K-01 記號已在的重送（apply() 的記號已在分支）與已歸檔付款嘗試的重送（late_paid() 的記號已在分支）重新判斷原付款重送時，站內付也只認
 *          正面證據（row_proves_payment＝false：付款明細要是綠界回報付款成功的形狀）。訂單列的 R 是被拒的續約扣款、或被拒後人工收款登記，
 *          即使核心說原付款有收款依據，回給呼叫端的仍是「…請到綠界後台核對這筆款項。」、沒有 original_replay；顧客頁「付款結果確認中」；ReturnURL 1|OK。
 *          新情境 r3k01_*；新格 R3K01-…。
 *     O-01 「付款已完成」頁唯一的按鈕是「查看訂單」、連到這張訂單的感謝頁，不是重新付款（K02-G-RESULT-PAGE-BUTTON）。
 *     O-03 原付款重送的判斷用 forget() 後重讀的訂單：YSOrder 替身開每請求快取，快取與資料庫的訂單不同時以資料庫為準，問核心的也是重讀的
 *          訂單（R3-REREAD-CACHE）。
 *
 * 期望值全部手寫。controller 會 exit，ReturnURL 各格各開一個子程序。
 *
 * Run: php tests/regression/v081_ecpg_success_notify_ack.php
 */

declare(strict_types=1);

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	define( 'YS_CART_ECPAY_DIR', str_replace( '\\', '/', dirname( __DIR__, 2 ) ) . '/' );
	define( 'YS_CART_ECPAY_URL', 'https://shop.invalid/wp-content/plugins/ys-cart-ecpay/' );
	define( 'YS_CART_ECPAY_VERSION', 'test' );
	define( 'V078_KEY', 'pwFHCqoQZGmho4w6' );
	define( 'V078_IV', 'EkRm7iFT261dpevs' );
	define( 'V078_MTN', 'YSABCDEF1234567890' );
	define( 'V078_TRADE_NO', '2609101200001234' );
	define( 'V078_OTHER_TRADE_NO', '2609101299990000' );
	define( 'V078_BIND_CARD_ID', 'bindcardSECRET0123456789' );

	$GLOBALS['ys_marker']     = null;
	$GLOBALS['ys_queries']    = [];
	$GLOBALS['ys_query_mode'] = 'paid';
	/** 主控 12-04 格：查單送出後、回應回來前要做的事（模擬查單期間訂單被別的路徑改了狀態）。 */
	$GLOBALS['ys_on_query']   = null;
	/**
	 * 主控 12-05 第六顆：核心 CAS 版本衝突一次（YSPaymentDetailStore 最多跑 5 次 mutator）。設成 callable 時，下一次 mutate 先跑一次
	 * mutator 並丟掉結果，呼叫它（並行的寫入者先寫好），再用最新的付款明細跑第二次。只作用一次。
	 */
	$GLOBALS['ys_cas_conflict'] = null;

	function ys_mark( string $line ): void {
		if ( is_string( $GLOBALS['ys_marker'] ) ) {
			file_put_contents( $GLOBALS['ys_marker'], $line . "\n", FILE_APPEND );
		}
	}

	function __( $text, $domain = '' ) { return $text; }
	function esc_html__( $text, $domain = '' ) { return $text; }
	function esc_html_e( $text, $domain = '' ) { echo $text; }
	function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( $url ) { return (string) $url; }
	function rest_url( string $path = '' ): string { return 'https://shop.invalid/wp-json/' . ltrim( $path, '/' ); }
	function home_url( string $path = '' ): string { return 'https://shop.invalid' . $path; }
	function add_query_arg( array $args, string $url ): string { return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args ); }
	function current_time( string $format ): string { return '2026/09/10 12:00:00'; }
	function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
	function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
	function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
	function wp_json_encode( $data ) { return json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }
	function wp_specialchars_decode( $text, $quote = 0 ) { return (string) $text; }
	function get_bloginfo( string $show = '' ): string { return 'Fixture Shop'; }
	function status_header( int $status ): void { ys_mark( 'status:' . $status ); }
	function do_action( string $hook, mixed ...$args ): void {
		if ( 'ys_ec_payment_late_success_recorded' !== $hook ) {
			return;
		}
		$detail = \YangSheep\YSCartEcpay\Support\OrderPaymentDetail::$details[ $args[0] ?? 0 ] ?? [];
		$GLOBALS['ys_late_success_actions'][] = [
			'args'    => $args,
			'records' => $detail['ecpay_ecpg_late_paid'] ?? null,
			'notes'   => $detail['notes'] ?? null,
		];
	}
	function wp_safe_redirect( string $url, int $status = 302 ): void { ys_mark( 'redirect:' . $url ); }
	/** 主控 12-05 第六顆裁定 5：中央提示存在 option 裡（記憶體替身；$GLOBALS['ys_option_throws'] 模擬寫入丟例外）。 */
	$GLOBALS['ys_options']       = [];
	$GLOBALS['ys_option_throws'] = false;
	function get_option( string $name, $default = false ) { return array_key_exists( $name, $GLOBALS['ys_options'] ) ? $GLOBALS['ys_options'][ $name ] : $default; }
	function update_option( string $name, $value, $autoload = null ): bool {
		if ( true === $GLOBALS['ys_option_throws'] ) {
			throw new \RuntimeException( 'option write failed' );
		}
		$GLOBALS['ys_options'][ $name ] = $value;
		ys_mark( 'option:' . $name . ':' . json_encode( $value ) );
		return true;
	}
	function delete_option( string $name ): bool { unset( $GLOBALS['ys_options'][ $name ] ); return true; }

	final class WP_Error {
		public function __construct( public string $code = '', public string $message = '', public mixed $data = null ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): mixed { return $this->data; }
	}
	function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }

	/**
	 * 綠界 QueryTrade 替身（同 v071）。模式：paid（已付款、全部相符）、amount（金額不符）、timeout（連線逾時）。
	 */
	function wp_remote_post( string $url, array $args ) {
		$sent = json_decode( (string) ( $args['body'] ?? '' ), true );
		$data = is_array( $sent ) ? \YangSheep\YSCartEcpay\Ecpg\EcpgAesCodec::decrypt( (string) ( $sent['Data'] ?? '' ), V078_KEY, V078_IV ) : null;
		$GLOBALS['ys_queries'][] = [ 'url' => $url, 'data' => $data ];
		ys_mark( 'query:' . (string) ( $data['MerchantTradeNo'] ?? '' ) );
		if ( is_callable( $GLOBALS['ys_on_query'] ?? null ) ) {
			( $GLOBALS['ys_on_query'] )();
		}
		$mode = (string) ( $GLOBALS['ys_query_mode'] ?? 'paid' );
		if ( 'timeout' === $mode ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		}
		$requested = (string) ( $data['MerchantTradeNo'] ?? '' );
		$query = [
			'RtnCode'    => 1,
			'RtnMsg'     => 'Success',
			'PlatformID' => '',
			'MerchantID' => '3002607',
			'OrderInfo'  => [ 'MerchantTradeNo' => $requested, 'TradeNo' => V078_TRADE_NO, 'TradeAmt' => 1290, 'TradeDate' => '2026/09/10 12:00:00', 'PaymentType' => 'Credit', 'PaymentDate' => '2026/09/10 12:00:05', 'ChargeFee' => 30, 'ProcessFee' => 0, 'TradeStatus' => '1' ],
			'CardInfo'   => [ 'AuthCode' => '777777', 'Gwsr' => 12345678, 'ProcessDate' => '2026/09/10 12:00:05', 'Amount' => 1290, 'Stage' => 0, 'Stast' => 0, 'Staed' => 0, 'Eci' => 5, 'Card6No' => '431195', 'Card4No' => '9876' ],
			'CustomField' => '',
		];
		if ( 'amount' === $mode ) {
			$query['OrderInfo']['TradeAmt'] = 990;
			$query['CardInfo']['Amount']    = 990;
		}
		return [
			'code' => 200,
			'body' => json_encode( [ 'MerchantID' => '3002607', 'RpHeader' => [ 'Timestamp' => 1234567890 ], 'TransCode' => 1, 'TransMsg' => 'Success', 'Data' => \YangSheep\YSCartEcpay\Ecpg\EcpgAesCodec::encrypt( $query, V078_KEY, V078_IV ) ] ),
		];
	}
	function wp_remote_retrieve_response_code( $response ): int { return (int) ( $response['code'] ?? 0 ); }
	function wp_remote_retrieve_body( $response ): string { return (string) ( $response['body'] ?? '' ); }

	final class WP_REST_Request {
		public function __construct( private array $params, private string $body = '' ) {}
		public function get_param( string $key ) { return $this->params[ $key ] ?? null; }
		public function get_params(): array { return $this->params; }
		public function get_body_params(): array { return $this->params; }
		public function get_json_params(): array { $d = json_decode( $this->body, true ); return is_array( $d ) ? $d : []; }
		public function get_body(): string { return $this->body; }
	}

	final class FakeWpdb {
		public string $prefix = 'wp_';
		public ?object $row = null;
		public function prepare( string $sql, ...$args ): string { return vsprintf( str_replace( '%s', "'%s'", $sql ), $args ); }
		public function get_row( string $sql ): ?object { unset( $sql ); return $this->row; }
	}
	$GLOBALS['wpdb'] = new FakeWpdb();
}

namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		public static array $orders = [];
		public static int $finds = 0;
		public static array $cache = [];
		public static bool $model_cache = false;
		public static function find( int $id ): ?object {
			++self::$finds;
			if ( ! self::$model_cache ) { return self::$orders[ $id ] ?? null; }
			if ( ! array_key_exists( $id, self::$cache ) ) { self::$cache[ $id ] = isset( self::$orders[ $id ] ) ? clone self::$orders[ $id ] : null; }
			return self::$cache[ $id ];
		}
		public static function forget( int $id ): void { unset( self::$cache[ $id ] ); }
		public static function get_items( int $order_id ): array { unset( $order_id ); return []; }
		public static function generate_order_key( int $order_id, string $order_number ): string { unset( $order_number ); return 'key-' . $order_id; }
		public static function verify_order_key( int $order_id, string $key ): bool { return 'key-' . $order_id === $key; }
		public static function is_repayable( string $status ): bool { return in_array( $status, [ 'timeout', 'failed', 'pending', 'offline_payment' ], true ); }
	}
	final class YSCreditCard {
		public static array $created = [];
		public static function create_or_get( array $data ): int|false {
			self::$created[] = $data;
			\ys_mark( 'vault:' . (string) ( $data['customer_id'] ?? '' ) );
			return 77;
		}
	}
	final class YSSubscription {
		public static function bind_initial_order_card( int $order_id, int $customer_id, int $user_id, string $gateway_id, int $card_id ): bool {
			unset( $order_id, $customer_id, $user_id, $gateway_id, $card_id );
			return true;
		}
	}
}

namespace YangSheep\Ecommerce\DTOs {
	final class YSPaymentDetailDTO {
		public function __construct( public array $fields ) {}
		public static function from_legacy_array( array $stored, string $hint = '' ): self { unset( $hint ); return new self( $stored ); }
		public function get( string $key, $default = null ) { return $this->fields[ $key ] ?? $default; }
		public function get_gateway_trade_no(): string { return (string) ( $this->fields['gateway_trade_no'] ?? '' ); }
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	/**
	 * 有狀態的核心 lifecycle 替身（同 v071）：只有 pending／offline_payment 能轉 processing，只有 pending 能轉 failed；
	 * 其他狀態回舊核心「禁止的 transition」形狀（rejected、非 retryable、from＝訂單狀態）。
	 *
	 * $before_paid：mark_paid 進 CAS 前先跑，模擬另一條路（confirm／收尾排程）同時把訂單推進。
	 * $paid_shape＝'nonarray'：模擬核心回傳契約外的非陣列結果。
	 */
	final class YSPaymentLifecycleService {
		public static array $calls = [];
		/** @var null|callable */
		public static $before_paid = null;
		public static string $paid_shape = '';
		private static function transition( string $kind, int $order_id, object $detail, string $reason, ?callable $guard, array $options, array $from_allowed, string $to ): array {
			$current = \YangSheep\YSCartEcpay\Support\OrderPaymentDetail::read( $order_id ) ?? [];
			$order   = \YangSheep\Ecommerce\Models\YSOrder::$orders[ $order_id ] ?? null;
			$from    = is_object( $order ) ? (string) ( $order->status ?? '' ) : '';
			if ( null !== $guard && ! $guard( $current ) ) {
				self::$calls[] = [ $kind, $order_id, $detail->fields, $reason, false ];
				return [ 'success' => false, 'retryable' => false, 'outcome' => 'stale', 'from' => $from ];
			}
			if ( ! is_object( $order ) || ! in_array( $from, $from_allowed, true ) ) {
				self::$calls[] = [ $kind, $order_id, $detail->fields, $reason, false ];
				return [ 'success' => false, 'retryable' => false, 'outcome' => 'rejected', 'from' => $from, 'to' => $to, 'message' => 'not allowed', 'receipt_id' => '' ];
			}
			$order->status = $to;
			foreach ( (array) ( $options['columns'] ?? [] ) as $column => $value ) {
				$order->{$column} = $value;
			}
			$patch = $options['detail_patch'] ?? null;
			if ( is_callable( $patch ) ) {
				\YangSheep\YSCartEcpay\Support\OrderPaymentDetail::$details[ $order_id ] = $patch( $current );
			}
			self::$calls[] = [ $kind, $order_id, $detail->fields, $reason, true ];
			return [ 'success' => true, 'retryable' => false, 'from' => $from, 'to' => $to, 'message' => '', 'receipt_id' => 'paid' === $kind ? 'receipt-42' : '' ];
		}
		public static function mark_paid( int $order_id, object $detail, string $reason = '', ?callable $guard = null, array $options = [] ) {
			if ( is_callable( self::$before_paid ) ) {
				( self::$before_paid )( $order_id );
			}
			if ( 'nonarray' === self::$paid_shape ) {
				self::$calls[] = [ 'paid', $order_id, $detail->fields, $reason, false ];
				\ys_mark( 'lifecycle:paid:refused:' . (string) ( $detail->fields['trade_no'] ?? '' ) );
				return null;
			}
			$r = self::transition( 'paid', $order_id, $detail, $reason, $guard, $options, [ 'pending', 'offline_payment' ], 'processing' );
			\ys_mark( 'lifecycle:paid:' . ( ! empty( $r['success'] ) ? 'ok' : 'refused' ) . ':' . (string) ( $detail->fields['trade_no'] ?? '' ) );
			// 主控 12-05 第六顆：真核心（b571dfb YSPaymentLifecycleService:1760）以訂單狀態拒絕已結束訂單時自己呼叫已結束訂單收款通知。
			// 只在 R6 格設了 core_mode 時模擬，舊格照舊（核心替身不寫任何東西）。
			if ( '' !== YSPaymentSettlementPolicy::$core_mode && 'rejected' === ( $r['outcome'] ?? '' )
				&& in_array( (string) ( $r['from'] ?? '' ), YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES, true ) ) {
				try {
					YSPaymentSettlementPolicy::notify_paid_after_close( $order_id, 'payment', (string) ( $detail->fields['trade_no'] ?? '' ), [] );
				} catch ( \Throwable $error ) {
					unset( $error );
				}
			}
			return $r;
		}
		public static function mark_failed( int $order_id, object $detail, string $reason = '', string $target = 'failed', ?callable $guard = null, array $options = [] ): array {
			unset( $target );
			$r = self::transition( 'failed', $order_id, $detail, $reason, $guard, $options, [ 'pending' ], 'failed' );
			\ys_mark( 'lifecycle:failed:' . ( ! empty( $r['success'] ) ? 'ok' : 'refused' ) );
			return $r;
		}
		public static function successes( string $kind ): int {
			return count( array_filter( self::$calls, static fn ( array $c ): bool => $kind === $c[0] && true === $c[4] ) );
		}
	}
	final class YSPaymentEffects {
		public const STATE_DONE = 'done';
		public static array $effects = [];
		public static function enroll( int $order_id, string $receipt, string $effect ): bool {
			unset( $order_id );
			if ( '' === $receipt || ! isset( YSPaymentDetailStore::$detail['_ys_payment_effects'][ $receipt ] ) ) { return false; }
			self::$effects[ $effect ] ??= [ 'state' => 'pending' ];
			return true;
		}
		public static function run( int $order_id, string $receipt, array $runners ): array {
			unset( $order_id );
			foreach ( $runners as $effect => $runner ) {
				if ( self::STATE_DONE === ( self::$effects[ $effect ]['state'] ?? '' ) ) { continue; }
				self::$effects[ $effect ] = [ 'state' => true === $runner( 'yspe-' . $receipt . '-' . $effect ) ? self::STATE_DONE : 'failed' ];
			}
			YSPaymentDetailStore::$detail['_ys_payment_effects'][ $receipt ]['effects'] = self::$effects;
			return [];
		}
		public static function receipt_id( int $order_id, string $target, array $detail ): string { unset( $order_id, $target, $detail ); return 'receipt-42'; }
		public static function receipt( array $detail, string $receipt ): array { return is_array( $detail['_ys_payment_effects'][ $receipt ] ?? null ) ? $detail['_ys_payment_effects'][ $receipt ] : []; }
	}
	final class YSPaymentDetailStore {
		public static array $detail = [ '_ys_payment_effects' => [ 'receipt-42' => [ 'target' => 'processing', 'effects' => [] ] ] ];
		public static function read( int $order_id ): ?array { unset( $order_id ); return self::$detail; }
	}
	final class YSPaymentSettlementPolicy {
		public const CLOSED_UNPAID_STATUSES = [ 'cancelled', 'failed', 'timeout', 'abnormal', 'trash', 'refunded' ];
		/**
		 * 主控 12-04 格：記下外掛交給核心的訂單備註與已結束訂單收款通知。with_note() 照核心 b571dfb 的形狀
		 * （payment_detail.notes[] 加 note、type、time）；notify_paid_after_close() 只記呼叫。
		 */
		public static array $with_note_calls = [];
		public static array $notified        = [];
		public static function with_note( array $detail, string $note, string $type = 'warning' ): array {
			self::$with_note_calls[] = [ $note, $type ];
			$notes           = is_array( $detail['notes'] ?? null ) ? $detail['notes'] : [];
			$notes[]         = [ 'note' => $note, 'type' => $type, 'time' => '2026/09/10 12:00:00' ];
			$detail['notes'] = $notes;
			return $detail;
		}
		public static function notify_paid_after_close( int $order_id, string $source, string $trade_no, array $facts ): bool {
			self::$notified[] = [ $order_id, $source, $trade_no, $facts ];
			\ys_mark( 'core-notify:' . $trade_no );
			if ( 'throw' === self::$core_mode ) {
				throw new \RuntimeException( 'core notify failed' );
			}
			if ( 'claim' !== self::$core_mode && 'note_only' !== self::$core_mode ) {
				return true;
			}
			// 照 b571dfb 現金道：收款事實與核心備註同一次寫入；範本在才認領（notices）。note_only＝範本不存在，有事實與備註、沒有認領。
			$key    = hash( 'sha256', $source . '|' . $trade_no );
			$detail = \YangSheep\YSCartEcpay\Support\OrderPaymentDetail::$details[ $order_id ] ?? [];
			$root   = is_array( $detail[ self::STATE_KEY ] ?? null ) ? $detail[ self::STATE_KEY ] : [];
			$root['paid_after_close'][ $key ] = [ 'source' => $source, 'trade_no' => $trade_no, 'mer_trade_no' => (string) ( $facts['mer_trade_no'] ?? '' ), 'amount' => '1290.00', 'detected_at' => 1 ];
			if ( 'claim' === self::$core_mode ) {
				$root['notices']['paid_after_close'][ $key ] = 1;
			}
			$detail[ self::STATE_KEY ] = $root;
			$notes   = is_array( $detail['notes'] ?? null ) ? $detail['notes'] : [];
			$notes[] = [ 'note' => '訂單狀態是「已取消」時收到付款通知（金流回報付款成功，交易 ' . $trade_no . '）。訂單沒有改回已付款、系統不會自動退款；請到金流後台核對並人工處理。', 'type' => 'warning', 'time' => '2026/09/10 12:00:00' ];
			$detail['notes'] = $notes;
			\YangSheep\YSCartEcpay\Support\OrderPaymentDetail::$details[ $order_id ] = $detail;
			return 'claim' === self::$core_mode;
		}
		/** 主控 12-05 第六顆：核心替身模式（''＝只記呼叫、claim、note_only、throw）。 */
		public static string $core_mode = '';
		public const STATE_KEY                 = '_ys_payment_settlement';
		public const TEMPLATE_PAID_AFTER_CLOSE = 'admin_payment_received_after_close';
	}
}

namespace YangSheep\Ecommerce\Services\Order {
	if ( ! in_array( '--old-core', (array) ( $GLOBALS['argv'] ?? [] ), true ) ) {
		/**
		 * 主控 CTRL1015 12-05 非作者終審 K-02：核心 YSOrderRefundEligibility::original_payment_recorded()（核心 3.0.2，和核心刻意不通知的
		 * original_payment_replayed 同一顆提交）。$mode＝'false'（預設：原付款沒有收款依據，核心不會刻意不通知）、'true'、'throw'。
		 * $asked 記下被問到的訂單（id、狀態、訂單列）。子程序帶 --old-core 時不宣告（2.67.11～3.0.1 的核心沒有這個判斷）。
		 */
		final class YSOrderRefundEligibility {
			public static string $mode  = 'false';
			public static array $asked  = [];
			public static function original_payment_recorded( object $order ): bool {
				self::$asked[] = [ (int) ( $order->id ?? 0 ), (string) ( $order->status ?? '' ), (string) ( $order->gateway_trade_no ?? '' ) ];
				if ( 'throw' === self::$mode ) {
					throw new \RuntimeException( 'eligibility failed' );
				}
				return 'true' === self::$mode;
			}
		}
	}
}

namespace YangSheep\Ecommerce\Email {
	/**
	 * 主控 12-05 第六顆：核心信件範本替身（$present＝false 模擬「訂單結束後收到款項」範本不存在）。
	 * 主控 CTRL1015 12-05 非作者終審 T-02：$throws＝true 模擬查範本丟例外（外掛當成查不到核心範本服務，原因 not_notified）。
	 */
	final class YSEmailManager {
		public static bool $present = true;
		public static bool $throws  = false;
		public static array $asked  = [];
		private static ?self $instance = null;
		public static function get_instance(): self { return self::$instance ??= new self(); }
		public function get_template( string $key ): ?object {
			self::$asked[] = $key;
			if ( self::$throws ) {
				throw new \RuntimeException( 'template lookup failed' );
			}
			return self::$present ? (object) [ 'email_key' => $key ] : null;
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static array $entries = [];
		private static function add( string $level, string $m, array $ctx ): void {
			self::$entries[] = [ $level, $m, $ctx ];
			\ys_mark( 'log:' . $level . ':' . $m . ' ' . json_encode( $ctx, JSON_UNESCAPED_UNICODE ) );
		}
		public static function error( string $c, string $m, array $ctx = [] ): void { unset( $c ); self::add( 'error', $m, $ctx ); }
		public static function warning( string $c, string $m, array $ctx = [] ): void { unset( $c ); self::add( 'warning', $m, $ctx ); }
		public static function info( string $c, string $m, array $ctx = [] ): void { unset( $c ); self::add( 'info', $m, $ctx ); }
	}
}

namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		public static function payment_credentials(): array { return [ 'test_mode' => true, 'merchant_id' => '3002607', 'hash_key' => V078_KEY, 'hash_iv' => V078_IV ]; }
	}
	final class ProviderMaintenanceLock {
		public static function reader_lease(): ?object { return (object) [ 'token' => 'fixture-lease' ]; }
		public static function reader_fence( string $token ): bool { unset( $token ); return true; }
	}
	final class OrderPaymentDetail {
		public static array $details = [];
		public static function read( int $order_id ): ?array { return self::$details[ $order_id ] ?? []; }
		public static function mutate( int $order_id, callable $mutator, ?int $max_attempts = null, bool $ambient_dispatch_guard = true, array $columns = [], ?string $expected_status = null, array $compare_columns = [], array $expected_column_values = [] ): object {
			unset( $max_attempts, $ambient_dispatch_guard, $columns, $compare_columns, $expected_column_values );
			$order    = \YangSheep\Ecommerce\Models\YSOrder::$orders[ $order_id ] ?? null;
			$decision = null;
			$updated  = false;
			$ok       = is_object( $order ) && ( null === $expected_status || $expected_status === (string) ( $order->status ?? '' ) );
			if ( $ok ) {
				$attempt = 1;
				if ( is_callable( $GLOBALS['ys_cas_conflict'] ?? null ) ) {
					$conflict                   = $GLOBALS['ys_cas_conflict'];
					$GLOBALS['ys_cas_conflict'] = null;
					$discarded                  = null;
					$mutator( self::$details[ $order_id ] ?? [], $attempt, $discarded );
					$conflict();
					\ys_mark( 'cas-conflict' );
					$attempt = 2;
				}
				$before = self::$details[ $order_id ] ?? [];
				$next   = $mutator( $before, $attempt, $decision );
				$ok   = is_array( $next );
				if ( $ok ) {
					$updated                    = $before !== $next;
					self::$details[ $order_id ] = $next;
					\ys_mark( 'detail-write' );
				}
			}
			return new class( $ok, $updated ) {
				public function __construct( private bool $ok, private bool $updated ) {}
				public function is_persisted(): bool { return $this->ok; }
				public function get_outcome(): string { return ! $this->ok ? 'db_error' : ( $this->updated ? 'updated' : 'no_op' ); }
			};
		}
	}
}

namespace YangSheep\YSCartEcpay\Payment {
	/**
	 * 回呼歸屬替身（真正的 attempt／CAS 由 v063 對真 Core 驗）。
	 *
	 * $terminal：'failed'＝派送已收尾成失敗（只放行失敗方向）、'success'＝只放行成功方向、''＝兩個方向都放行。
	 * $historical：這份回呼屬於已歸檔的付款嘗試。
	 * $rotate_at_cas：claim 之後、核心 CAS 之前付款嘗試輪替，核心以 guard 判 stale。
	 */
	final class EcpayPaymentAttempt {
		public const ACTION_SUCCESS = 'success';
		public const ACTION_FAILURE = 'failure';
		public static string $terminal = '';
		public static bool $historical = false;
		public static bool $rotate_at_cas = false;
		public static function identity_is_discoverable( array $detail, string $mtn ): bool {
			return hash_equals( (string) ( $detail['ecpay_merchant_trade_no'] ?? '' ), $mtn );
		}
		public static function historical_callback_matches( ...$args ): bool { unset( $args ); return self::$historical; }
		public static function callback_claim( object $order, array $detail, string $mtn, int $amount, string $merchant_id, string $environment = '', string $action = self::ACTION_SUCCESS ): ?array {
			if ( ( 'failed' === self::$terminal && self::ACTION_SUCCESS === $action )
				|| ( 'success' === self::$terminal && self::ACTION_FAILURE === $action ) ) {
				return null;
			}
			return '' !== $mtn
				&& hash_equals( (string) ( $detail['ecpay_merchant_trade_no'] ?? '' ), $mtn )
				&& (int) ( $detail['ecpay_charged_amount'] ?? 0 ) === $amount
				&& hash_equals( (string) ( $detail['ecpay_merchant_id'] ?? '' ), $merchant_id )
				? [ 'gateway_id' => (string) ( $order->gateway_id ?? '' ), 'merchant_trade_no' => $mtn, 'charged_amount' => $amount, 'merchant_id' => $merchant_id, 'environment' => $environment, 'action' => $action, 'scalar_gateway_bound' => true ]
				: null;
		}
		public static function callback_guard( array $claim ): callable {
			return static fn ( array $detail ): bool => ! self::$rotate_at_cas
				&& hash_equals( (string) ( $detail['ecpay_merchant_trade_no'] ?? '' ), (string) ( $claim['merchant_trade_no'] ?? '' ) );
		}
		public static function callback_detail_patch( array $claim, array $fields = [] ): callable {
			unset( $claim );
			return static fn ( array $detail ): array => array_merge( $detail, $fields );
		}
		public static function callback_lifecycle_options( array $claim, callable $patch, array $columns = [] ): array {
			$columns['gateway_id'] = (string) ( $claim['gateway_id'] ?? '' );
			return [ 'detail_patch' => $patch, 'columns' => $columns, 'expected_column_values' => [ 'gateway_id' => $columns['gateway_id'] ] ];
		}
		public static function browser_owner_is_current( int $order_id, string $gateway_id, string $mtn, string $fingerprint, ?array $verified_identity = null ): bool {
			unset( $order_id, $gateway_id, $mtn, $fingerprint, $verified_identity );
			return true;
		}
	}
}

namespace {
	$root = str_replace( '\\', '/', dirname( __DIR__, 2 ) );
	require_once $root . '/src/Support/Utf8Text.php';
	require_once $root . '/src/Support/CheckMacValue.php';
	// 整合（27db9384）：金額解析改走 EcpayAmount。
	require_once $root . '/src/Support/EcpayAmount.php';
	require_once $root . '/src/Payment/EcpayPaymentClient.php';
	require_once $root . '/src/Ecpg/EcpgAesCodec.php';
	require_once $root . '/src/Ecpg/EcpgClient.php';
	require_once $root . '/src/Ecpg/EcpgOrderContext.php';
	require_once $root . '/src/Ecpg/EcpgSettlement.php';
	// 整合（0cf577c0，比照 R3 I-3 對 v071）：ReturnURL 驗章失敗改走 InboundVerification。
	require_once $root . '/src/Support/InboundVerification.php';
	require_once $root . '/src/Api/EcpgPaymentController.php';
	// 主控 12-05 第六顆裁定 5：後台中央提示（新檔；舊碼沒有這個檔時只有 R6 格會紅）。
	if ( is_file( $root . '/src/Admin/EcpayPaidAfterCloseMailNotice.php' ) ) {
		require_once $root . '/src/Admin/EcpayPaidAfterCloseMailNotice.php';
	}

	use YangSheep\Ecommerce\Email\YSEmailManager;
	use YangSheep\Ecommerce\Models\YSCreditCard;
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentEffects;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentSettlementPolicy;
	use YangSheep\Ecommerce\Services\Order\YSOrderRefundEligibility;
	use YangSheep\Ecommerce\Utils\YSLogger;
	use YangSheep\YSCartEcpay\Api\EcpgPaymentController;
	use YangSheep\YSCartEcpay\Ecpg\EcpgAesCodec;
	use YangSheep\YSCartEcpay\Ecpg\EcpgSettlement;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt;
	use YangSheep\YSCartEcpay\Support\OrderPaymentDetail;

	$IDENTITY = [ 'merchant_id' => '3002607', 'environment' => 'stage' ];

	$reset = static function ( string $mode = 'paid', string $status = 'pending' ): object {
		$detail = [ 'mer_trade_no' => V078_MTN, 'ecpay_merchant_trade_no' => V078_MTN, 'ecpay_charged_amount' => 1290, 'payment_provider' => 'ecpay', 'payment_method' => 'ys_ec_ecpay_ecpg_credit', 'ecpay_merchant_id' => '3002607', 'ecpay_environment' => 'stage', 'ecpay_ecpg_flow' => 'bind', 'ecpay_ecpg_member_id' => 'YSC7' ];
		$order  = (object) [ 'id' => 42, 'order_number' => 'YS-42', 'total' => '1290', 'status' => $status, 'customer_id' => 7, 'user_id' => 70, 'gateway_id' => 'ys_ec_ecpay_ecpg_credit', 'payment_method' => 'ys_ec_ecpay_ecpg_credit', 'payment_detail' => json_encode( $detail ) ];
		YSOrder::$orders                         = [ 42 => $order ];
		YSOrder::$finds                          = 0;
		YSOrder::$cache                          = [];
		YSOrder::$model_cache                    = false;
		OrderPaymentDetail::$details             = [ 42 => $detail ];
		EcpayPaymentAttempt::$terminal           = '';
		EcpayPaymentAttempt::$historical         = false;
		EcpayPaymentAttempt::$rotate_at_cas      = false;
		YSPaymentLifecycleService::$calls        = [];
		YSPaymentLifecycleService::$before_paid  = null;
		YSPaymentLifecycleService::$paid_shape   = '';
		YSPaymentEffects::$effects               = [];
		YSPaymentDetailStore::$detail            = [ '_ys_payment_effects' => [ 'receipt-42' => [ 'target' => 'processing', 'effects' => [] ] ] ];
		YSCreditCard::$created                   = [];
		YSLogger::$entries                       = [];
		YSPaymentSettlementPolicy::$with_note_calls = [];
		YSPaymentSettlementPolicy::$notified     = [];
		YSPaymentSettlementPolicy::$core_mode    = '';
		YSEmailManager::$present                 = true;
		YSEmailManager::$throws                  = false;
		YSEmailManager::$asked                   = [];
		if ( class_exists( YSOrderRefundEligibility::class, false ) ) {
			YSOrderRefundEligibility::$mode  = 'false';
			YSOrderRefundEligibility::$asked = [];
		}
		$GLOBALS['ys_options']                   = [];
		$GLOBALS['ys_option_throws']             = false;
		$GLOBALS['ys_queries']                   = [];
		$GLOBALS['ys_query_mode']                = $mode;
		$GLOBALS['ys_on_query']                  = null;
		$GLOBALS['ys_cas_conflict']              = null;
		$GLOBALS['ys_late_success_actions']      = [];
		$GLOBALS['wpdb']->row                    = (object) [ 'id' => 42 ];
		return $order;
	};
	$success = static function ( array $overrides = [], bool $card = false ): array {
		$data = array_replace_recursive( [
			'RtnCode'          => 1,
			'RtnMsg'           => 'Success',
			'PlatformID'       => '',
			'MerchantID'       => '3002607',
			'MerchantMemberID' => 'YSC7',
			'BindCardID'       => V078_BIND_CARD_ID,
			'CardInfo'         => [ 'Card6No' => '431195', 'Card4No' => '9876', 'CardValidYY' => '28', 'CardValidMM' => '12', 'AuthCode' => '777777', 'Gwsr' => 12345678, 'Amount' => 1290, 'Eci' => 5 ],
			'OrderInfo'        => [ 'MerchantTradeNo' => V078_MTN, 'TradeNo' => V078_TRADE_NO, 'TradeAmt' => 1290, 'PaymentType' => 'Credit', 'TradeDate' => '2026/09/10 12:00:00', 'TradeStatus' => '1' ],
		], $overrides );
		if ( ! $card ) {
			unset( $data['BindCardID'] );
		}
		return $data;
	};
	$failure = static function ( array $overrides = [] ) use ( $success ): array {
		return $success( array_replace_recursive( [ 'RtnCode' => 10100252, 'RtnMsg' => '額度不足', 'OrderInfo' => [ 'TradeStatus' => '0' ] ], $overrides ) );
	};
	$envelope = static function ( array $data ): string {
		return json_encode( [ 'MerchantID' => '3002607', 'RpHeader' => [ 'Timestamp' => 1234564848 ], 'TransCode' => 1, 'TransMsg' => 'Success', 'Data' => EcpgAesCodec::encrypt( $data, V078_KEY, V078_IV ) ] );
	};
	/** 「這一筆已入帳」的現實形狀：訂單在已付款／履約狀態、訂單上的 gateway_trade_no 是這一筆（核心已付款 CAS 一起寫的）。 */
	$settle_same = static function ( object $order, string $status = 'processing' ): void {
		$order->status           = $status;
		$order->gateway_trade_no = V078_TRADE_NO;
	};

	/**
	 * 情境：設好替身狀態，回傳 [order, data]。同一份設定給同 process 的 EcpgSettlement 格與子程序的 ReturnURL 格共用。
	 *
	 * @var array<string,callable():array{0:object,1:array<string,mixed>}>
	 */
	$scenarios = [
		// ── 紅格 ──
		'missing_trade' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'pending' );
			return [ $order, $success( [ 'OrderInfo' => [ 'TradeNo' => '' ] ] ) ];
		},
		'rotate' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'pending' );
			EcpayPaymentAttempt::$rotate_at_cas = true;
			return [ $order, $success() ];
		},
		'rotate_pending_same_trade' => static function () use ( $reset, $success ): array {
			// 待付款訂單的訂單列已記著這個 TradeNo（D-0822：核心續約扣款被拒時 mark_failed 也會寫），收據列也在；
			// 付款嘗試在 CAS 前輪替：狀態不是已付款，不能算同一筆已入帳。
			$order = $reset( 'paid', 'pending' );
			$order->gateway_trade_no = V078_TRADE_NO;
			EcpayPaymentAttempt::$rotate_at_cas = true;
			return [ $order, $success() ];
		},
		'archived_success' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'pending' );
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $success() ];
		},
		'amount_unbound' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'pending' );
			return [ $order, $success( [ 'OrderInfo' => [ 'TradeAmt' => 990 ], 'CardInfo' => [ 'Amount' => 990 ] ] ) ];
		},
		'dispatch_failed_pending' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'pending' );
			EcpayPaymentAttempt::$terminal = 'failed';
			return [ $order, $success() ];
		},
		'query_mismatch' => static function () use ( $reset, $success ): array {
			$order = $reset( 'amount', 'pending' );
			return [ $order, $success() ];
		},
		'failure_query_paid_unbound' => static function () use ( $reset, $failure ): array {
			$order = $reset( 'paid', 'pending' );
			EcpayPaymentAttempt::$terminal = 'failed';
			return [ $order, $failure() ];
		},
		'paid_state_other_trade' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'shipped' );
			$order->gateway_trade_no = V078_OTHER_TRADE_NO;
			return [ $order, $success() ];
		},
		'paid_state_no_receipt' => static function () use ( $reset, $success, $settle_same ): array {
			$order = $reset( 'paid', 'shipped' );
			$settle_same( $order, 'shipped' );
			YSPaymentDetailStore::$detail = [];
			return [ $order, $success() ];
		},
		'paid_state_detail_other_trade' => static function () use ( $reset, $success ): array {
			// 訂單列沒有 gateway_trade_no（收尾排程的已付款 CAS 不寫這個欄位），付款明細記的是另一筆。
			$order = $reset( 'paid', 'shipped' );
			YSPaymentDetailStore::$detail['trade_no']         = V078_OTHER_TRADE_NO;
			YSPaymentDetailStore::$detail['gateway_trade_no'] = V078_OTHER_TRADE_NO;
			return [ $order, $success() ];
		},
		'nonarray_transition' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'processing' );
			$order->gateway_trade_no = V078_OTHER_TRADE_NO;
			YSPaymentLifecycleService::$paid_shape = 'nonarray';
			return [ $order, $success() ];
		},
		'foreign_merchant_success' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'pending' );
			return [ $order, $success( [ 'MerchantID' => '2000132' ] ) ];
		},
		// ── 正控 ──
		'normal' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'pending' );
			return [ $order, $success() ];
		},
		'same_payment_old_core' => static function () use ( $reset, $success, $settle_same ): array {
			$order = $reset( 'paid', 'shipped' );
			$settle_same( $order, 'shipped' );
			return [ $order, $success() ];
		},
		'race_same_payment' => static function () use ( $reset, $success, $settle_same ): array {
			$order = $reset( 'paid', 'pending' );
			YSPaymentLifecycleService::$before_paid = static function () use ( $order, $settle_same ): void {
				// 另一條路（confirm 同步回應或收尾排程）以核心 CAS 把同一筆付款記好，付款明細跟著換版：本回呼的 guard 判 stale。
				$settle_same( $order, 'processing' );
				EcpayPaymentAttempt::$rotate_at_cas = true;
			};
			return [ $order, $success() ];
		},
		'race_cron_same_payment' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'pending' );
			YSPaymentLifecycleService::$before_paid = static function () use ( $order ): void {
				// 核心收尾排程（cron_payment_reconcile）的已付款 CAS：交易編號只併進付款明細，不寫訂單列的 gateway_trade_no。
				$order->status = 'processing';
				YSPaymentDetailStore::$detail['trade_no']         = V078_TRADE_NO;
				YSPaymentDetailStore::$detail['gateway_trade_no'] = V078_TRADE_NO;
				EcpayPaymentAttempt::$rotate_at_cas = true;
			};
			return [ $order, $success() ];
		},
		'race_same_payment_card' => static function () use ( $reset, $success, $settle_same ): array {
			$order = $reset( 'paid', 'pending' );
			YSPaymentLifecycleService::$before_paid = static function () use ( $order, $settle_same ): void {
				$settle_same( $order, 'processing' );
				EcpayPaymentAttempt::$rotate_at_cas = true;
			};
			return [ $order, $success( [], true ) ];
		},
		'query_timeout' => static function () use ( $reset, $success ): array {
			$order = $reset( 'timeout', 'pending' );
			return [ $order, $success() ];
		},
		'closed_paid' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'failed' );
			EcpayPaymentAttempt::$terminal = 'failed';
			return [ $order, $success() ];
		},
		'archived_failure' => static function () use ( $reset, $failure ): array {
			$order = $reset( 'paid', 'pending' );
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $failure() ];
		},
		'failed_order_failure' => static function () use ( $reset, $failure ): array {
			$order = $reset( 'paid', 'failed' );
			EcpayPaymentAttempt::$terminal = 'failed';
			return [ $order, $failure() ];
		},
		'foreign_merchant_failure' => static function () use ( $reset, $failure ): array {
			$order = $reset( 'paid', 'pending' );
			return [ $order, $failure( [ 'MerchantID' => '2000132' ] ) ];
		},
		// ── 終審補格（J-01、J-02）──
		'x_edge_unbound_failure_trade' => static function () use ( $reset, $success ): array {
			// 同一個付款嘗試先被回報失敗：mark_failure 把這個 TradeNo 併進付款明細、派送收尾成失敗。之後訂單由別的路徑以核心
			// lifecycle 標成已付款（有這次嘗試的收據；訂單列沒有 gateway_trade_no）。綠界再對同一個 TradeNo 回報成功。
			$order = $reset( 'paid', 'processing' );
			YSPaymentDetailStore::$detail['trade_no']         = V078_TRADE_NO;
			YSPaymentDetailStore::$detail['gateway_trade_no'] = V078_TRADE_NO;
			EcpayPaymentAttempt::$terminal = 'failed';
			return [ $order, $success() ];
		},
		'x_edge_archived_sticky_trade' => static function () use ( $reset, $success ): array {
			// 已歸檔付款嘗試的 TradeNo 還留在付款明細根層（輪替沒有清掉的核心），訂單已由後來的嘗試經收尾排程付清
			// （訂單列沒有 gateway_trade_no，收據是後來那次嘗試的）。綠界對已歸檔的那一筆回報成功。
			$order = $reset( 'paid', 'shipped' );
			YSPaymentDetailStore::$detail['trade_no']         = V078_TRADE_NO;
			YSPaymentDetailStore::$detail['gateway_trade_no'] = V078_TRADE_NO;
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $success() ];
		},
		'x_col_other_detail_this' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'shipped' );
			$order->gateway_trade_no = V078_OTHER_TRADE_NO;
			YSPaymentDetailStore::$detail['trade_no']         = V078_TRADE_NO;
			YSPaymentDetailStore::$detail['gateway_trade_no'] = V078_TRADE_NO;
			return [ $order, $success() ];
		},
		'x_detail_empty' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'shipped' );
			return [ $order, $success() ];
		},
		'x_detail_split_gw_other' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'shipped' );
			YSPaymentDetailStore::$detail['trade_no']         = V078_TRADE_NO;
			YSPaymentDetailStore::$detail['gateway_trade_no'] = V078_OTHER_TRADE_NO;
			return [ $order, $success() ];
		},
		'x_detail_split_trade_other' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'shipped' );
			YSPaymentDetailStore::$detail['trade_no']         = V078_OTHER_TRADE_NO;
			YSPaymentDetailStore::$detail['gateway_trade_no'] = V078_TRADE_NO;
			return [ $order, $success() ];
		},
		'x_no_trade_status_archived' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'pending' );
			EcpayPaymentAttempt::$historical = true;
			$data = $success();
			unset( $data['OrderInfo']['TradeStatus'] );
			return [ $order, $data ];
		},
		'x_no_trade_status_foreign' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'pending' );
			$data  = $success( [ 'MerchantID' => '2000132' ] );
			unset( $data['OrderInfo']['TradeStatus'] );
			return [ $order, $data ];
		},
		'x_pending_status' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'pending' );
			return [ $order, $success( [ 'OrderInfo' => [ 'TradeStatus' => '0' ] ] ) ];
		},
		'x_receipt_other_target' => static function () use ( $reset, $success, $settle_same ): array {
			$order = $reset( 'paid', 'shipped' );
			$settle_same( $order, 'shipped' );
			YSPaymentDetailStore::$detail = [ '_ys_payment_effects' => [ 'receipt-42' => [ 'target' => 'completed', 'effects' => [] ] ] ];
			return [ $order, $success() ];
		},
		'x_guest_card_race' => static function () use ( $reset, $success, $settle_same ): array {
			$order = $reset( 'paid', 'pending' );
			$order->customer_id = 0;
			YSPaymentLifecycleService::$before_paid = static function () use ( $order, $settle_same ): void {
				$settle_same( $order, 'processing' );
				EcpayPaymentAttempt::$rotate_at_cas = true;
			};
			return [ $order, $success( [], true ) ];
		},
		// ── 主控 CTRL1015 12-04 裁定：已歸檔／重複付款（使用者 12-04 重複付款定案）──
		'archived_paid_other' => static function () use ( $reset, $success ): array {
			// 已歸檔付款嘗試的付款晚到，訂單已由另一筆付款付清（訂單列記著別的 TradeNo）：重複付款。
			$order = $reset( 'paid', 'shipped' );
			$order->gateway_trade_no = V078_OTHER_TRADE_NO;
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $success() ];
		},
		'archived_paid_same' => static function () use ( $reset, $success, $settle_same ): array {
			// 訂單列記的就是這一筆（收據也在）：不是重複付款。已歸檔照終審 J-02 不做同一筆證明，照舊 unapplied。
			$order = $reset( 'paid', 'shipped' );
			$settle_same( $order, 'shipped' );
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $success() ];
		},
		'archived_closed' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'cancelled' );
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $success() ];
		},
		'archived_other_status' => static function () use ( $reset, $success ): array {
			// 不是待付款、已付款，也不是已結束未付款的狀態（本檔虛構）。
			$order = $reset( 'paid', 'v078_odd' );
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $success() ];
		},
		'archived_new_amount' => static function () use ( $reset, $success ): array {
			// 顧客重新付款時金額變了：目前付款嘗試的建單金額是 1500，已歸檔那次是 1290（回呼與查單都是 1290）。
			$order = $reset( 'paid', 'pending' );
			OrderPaymentDetail::$details[42]['ecpay_charged_amount'] = 1500;
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $success() ];
		},
		'archived_timeout' => static function () use ( $reset, $success ): array {
			$order = $reset( 'timeout', 'pending' );
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $success() ];
		},
		'archived_query_amount' => static function () use ( $reset, $success ): array {
			$order = $reset( 'amount', 'pending' );
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $success() ];
		},
		'archived_unreadable' => static function () use ( $reset, $success ): array {
			// 記錄欄位是讀不懂的形狀（不是清單）：不覆寫，也不加備註。
			$order = $reset( 'paid', 'pending' );
			OrderPaymentDetail::$details[42]['ecpay_ecpg_late_paid'] = [ 'k' => [ 'trade_no' => V078_OTHER_TRADE_NO ] ];
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $success() ];
		},
		'archived_status_moves' => static function () use ( $reset, $success ): array {
			// 查單期間另一條路把訂單推成已付款：記錄釘的是進來時讀到的 pending，CAS 落敗。
			$order = $reset( 'paid', 'pending' );
			EcpayPaymentAttempt::$historical = true;
			$GLOBALS['ys_on_query'] = static function () use ( $order ): void {
				$order->status = 'processing';
			};
			return [ $order, $success() ];
		},
		'archived_replay' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'pending' );
			OrderPaymentDetail::$details[42]['ecpay_ecpg_late_paid'] = [ [ 'trade_no' => V078_TRADE_NO, 'amount' => 1290, 'source' => 'ecpg_return', 'attempt' => 'archived_attempt', 'kind' => 'open_order' ] ];
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $success() ];
		},
		'archived_no_trade' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'pending' );
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $success( [ 'OrderInfo' => [ 'TradeNo' => '' ] ] ) ];
		},
		'unbound_paid_other' => static function () use ( $reset, $success ): array {
			// 派送已收尾成失敗（成功方向綁不上），訂單已由另一筆付款付清：重複付款。
			$order = $reset( 'paid', 'shipped' );
			$order->gateway_trade_no = V078_OTHER_TRADE_NO;
			EcpayPaymentAttempt::$terminal = 'failed';
			return [ $order, $success() ];
		},
		'unbound_paid_same' => static function () use ( $reset, $success, $settle_same ): array {
			$order = $reset( 'paid', 'shipped' );
			$settle_same( $order, 'shipped' );
			EcpayPaymentAttempt::$terminal = 'failed';
			return [ $order, $success() ];
		},
		'failure_race_other' => static function () use ( $reset, $failure ): array {
			// 失敗回呼、查單已付款，改走成功路徑；交核心之前另一筆付款已把訂單付清（訂單列記著別的 TradeNo）：重複付款。
			$order = $reset( 'paid', 'pending' );
			YSPaymentLifecycleService::$before_paid = static function () use ( $order ): void {
				$order->status           = 'shipped';
				$order->gateway_trade_no = V078_OTHER_TRADE_NO;
			};
			return [ $order, $failure() ];
		},
		'archived_closed_replay' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'cancelled' );
			OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] = [ [ 'trade_no' => V078_TRADE_NO, 'amount' => 1290, 'source' => 'ecpg_return', 'detected_at' => 1 ] ];
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $success() ];
		},
		'archived_refunded' => static function () use ( $reset, $success ): array {
			$order = $reset( 'paid', 'refunded' );
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $success() ];
		},
		'archived_concurrent' => static function () use ( $reset, $success ): array {
			// 查單期間另一個行程已把同一筆記好：寫入時（CAS 內）看到就不再加一筆、不再加備註。
			$order = $reset( 'paid', 'pending' );
			EcpayPaymentAttempt::$historical = true;
			$GLOBALS['ys_on_query'] = static function (): void {
				OrderPaymentDetail::$details[42]['ecpay_ecpg_late_paid'] = [ [ 'trade_no' => V078_TRADE_NO, 'amount' => 1290, 'source' => 'ecpg_result', 'attempt' => 'archived_attempt', 'kind' => 'open_order' ] ];
			};
			return [ $order, $success() ];
		},
		'duplicate_replay' => static function () use ( $reset, $success ): array {
			// E-ALREADY-1 的形狀，這一筆已經記過（重複付款）：重送不再查單。
			$order = $reset( 'paid', 'shipped' );
			$order->gateway_trade_no = V078_OTHER_TRADE_NO;
			OrderPaymentDetail::$details[42]['ecpay_ecpg_late_paid'] = [ [ 'trade_no' => V078_TRADE_NO, 'amount' => 1290, 'source' => 'ecpg_return', 'attempt' => 'current_attempt', 'kind' => 'duplicate' ] ];
			return [ $order, $success() ];
		},
	];

	// ── 主控 CTRL1015 12-05 裁定 R5 的情境 ──
	/**
	 * 「同一筆已入帳」在付款明細上的形狀：核心已付款的 CAS 把 DTO 的 trade_no、gateway_trade_no、paid_amount 併進 payment_detail
	 * （外掛寫入時 mutate 交給 mutator 的就是這一份）。$paid 是 paid_amount 的原值（int、float、字串都可能）。
	 *
	 * 具名的夾具變更（主控 CTRL1015 12-05 非作者終審 K-01）：$shape 是付款明細的狀態欄位，預設是站內付回呼 detail_dto() 寫的成功形狀
	 * （trade_status '1'、response_code '1'、payment_type credit_card；核心已付款的 CAS 會一起併進付款明細）。原本只放交易編號與金額；
	 * K-01 起同一筆證明還要付款明細是綠界回報付款成功的形狀，R1 各格的斷言不變。K01-… 格傳被拒續約／人工收款登記的形狀。
	 */
	$paid_shape  = [ 'trade_status' => '1', 'response_code' => '1', 'payment_type' => 'credit_card' ];
	$detail_paid = static function ( mixed $paid, string $trade = V078_TRADE_NO, string $gateway_trade = V078_TRADE_NO, ?array $shape = null ) use ( $paid_shape ): void {
		OrderPaymentDetail::$details[42]['trade_no']         = $trade;
		OrderPaymentDetail::$details[42]['gateway_trade_no'] = $gateway_trade;
		if ( null !== $paid ) {
			OrderPaymentDetail::$details[42]['paid_amount'] = $paid;
		}
		foreach ( $shape ?? $paid_shape as $key => $value ) {
			OrderPaymentDetail::$details[42][ $key ] = $value;
		}
	};
	$same_entry = static fn ( string $kind, string $source = 'ecpg_return', string $attempt = 'current_attempt' ): array => [ [ 'trade_no' => V078_TRADE_NO, 'amount' => 1290, 'source' => $source, 'attempt' => $attempt, 'kind' => $kind ] ];
	$scenarios += [
		// R5-1：證明成立（三條路）
		'r1_archived_same' => static function () use ( &$scenarios, $detail_paid ): array {
			[ $order, $data ] = $scenarios['archived_paid_same']();
			$detail_paid( 1290 );
			return [ $order, $data ];
		},
		'r1_unbound_same' => static function () use ( &$scenarios, $detail_paid ): array {
			[ $order, $data ] = $scenarios['unbound_paid_same']();
			$detail_paid( '1290.00' );
			return [ $order, $data ];
		},
		'r1_core_same' => static function () use ( &$scenarios, $detail_paid ): array {
			[ $order, $data ] = $scenarios['paid_state_no_receipt']();
			$detail_paid( 1290.0 );
			return [ $order, $data ];
		},
		// R5-1：證明不了
		'r1_core_amount_diff' => static function () use ( &$scenarios, $detail_paid ): array {
			[ $order, $data ] = $scenarios['paid_state_no_receipt']();
			$detail_paid( 990.0 );
			return [ $order, $data ];
		},
		'r1_core_trade_diff' => static function () use ( &$scenarios, $detail_paid ): array {
			// 付款明細的 trade_no 是另一筆（例如之後別的付款併進來的），gateway_trade_no 還是這一筆。
			[ $order, $data ] = $scenarios['paid_state_no_receipt']();
			$detail_paid( 1290.0, V078_OTHER_TRADE_NO, V078_TRADE_NO );
			return [ $order, $data ];
		},
		'r1_core_no_paid_amount' => static function () use ( &$scenarios, $detail_paid ): array {
			[ $order, $data ] = $scenarios['paid_state_no_receipt']();
			$detail_paid( null );
			return [ $order, $data ];
		},
		'r1_core_bad_amount' => static function () use ( &$scenarios, $detail_paid ): array {
			// 不是數字的字串，但轉成浮點數會是 1290：只有「必須是數字」那一條擋得住。
			[ $order, $data ] = $scenarios['paid_state_no_receipt']();
			$detail_paid( '1290abc' );
			return [ $order, $data ];
		},
		// R5-1：查單不明／不符
		'r1_core_timeout' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['r1_core_same']();
			$GLOBALS['ys_query_mode'] = 'timeout';
			return [ $order, $data ];
		},
		'r1_core_query_amount' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['r1_core_same']();
			$GLOBALS['ys_query_mode'] = 'amount';
			return [ $order, $data ];
		},
		'r1_archived_timeout' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['r1_archived_same']();
			$GLOBALS['ys_query_mode'] = 'timeout';
			return [ $order, $data ];
		},
		// R5-1：重送、CAS、並行、帶卡
		'r1_archived_replay' => static function () use ( &$scenarios, $same_entry ): array {
			[ $order, $data ] = $scenarios['archived_paid_same']();
			OrderPaymentDetail::$details[42]['ecpay_ecpg_late_paid'] = $same_entry( 'same_payment', 'ecpg_return', 'archived_attempt' );
			return [ $order, $data ];
		},
		'r1_core_replay' => static function () use ( &$scenarios, $same_entry ): array {
			[ $order, $data ] = $scenarios['paid_state_no_receipt']();
			OrderPaymentDetail::$details[42]['ecpay_ecpg_late_paid'] = $same_entry( 'same_payment' );
			return [ $order, $data ];
		},
		'r1_archived_cas' => static function () use ( &$scenarios ): array {
			// 查單期間訂單由 shipped 走到 completed：記錄釘的是進來時讀到的 shipped，CAS 落敗。
			[ $order, $data ] = $scenarios['r1_archived_same']();
			$GLOBALS['ys_on_query'] = static function () use ( $order ): void {
				$order->status = 'completed';
			};
			return [ $order, $data ];
		},
		'r1_archived_concurrent' => static function () use ( &$scenarios, $same_entry ): array {
			// 付款明細本身證明不了，但查單期間另一個行程已把同一筆記成 same_payment：寫入時看到就照它回，不再加一筆。
			[ $order, $data ] = $scenarios['archived_paid_same']();
			$GLOBALS['ys_on_query'] = static function () use ( $same_entry ): void {
				OrderPaymentDetail::$details[42]['ecpay_ecpg_late_paid'] = $same_entry( 'same_payment', 'ecpg_result', 'archived_attempt' );
			};
			return [ $order, $data ];
		},
		'late_success_cas_retry_seen' => static function () use ( &$scenarios, $same_entry ): array {
			[ $order, $data ] = $scenarios['archived_paid_same']();
			$GLOBALS['ys_cas_conflict'] = static function () use ( $same_entry ): void {
				OrderPaymentDetail::$details[42]['ecpay_ecpg_late_paid'] = $same_entry( 'same_payment', 'ecpg_result', 'archived_attempt' );
			};
			return [ $order, $data ];
		},
		'late_success_cas_retry_other' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['archived_success']();
			$GLOBALS['ys_cas_conflict'] = static function (): void {
				OrderPaymentDetail::$details[42]['v081_concurrent'] = 'other writer';
			};
			return [ $order, $data ];
		},
		'r1_core_concurrent_dup' => static function () use ( &$scenarios, $same_entry ): array {
			// 付款明細證明得了，但查單期間另一個行程已把同一筆記成 possible_duplicate：照它記的回 recorded，不再加一筆、不再加備註。
			[ $order, $data ] = $scenarios['r1_core_same']();
			$GLOBALS['ys_on_query'] = static function () use ( $same_entry ): void {
				OrderPaymentDetail::$details[42]['ecpay_ecpg_late_paid'] = $same_entry( 'possible_duplicate', 'ecpg_result' );
			};
			return [ $order, $data ];
		},
		'r1_core_card' => static function () use ( &$scenarios, $success ): array {
			[ $order ] = $scenarios['r1_core_same']();
			return [ $order, $success( [], true ) ];
		},
		'r1_archived_card' => static function () use ( &$scenarios, $success ): array {
			[ $order ] = $scenarios['r1_archived_same']();
			return [ $order, $success( [], true ) ];
		},
		'r1_core_guest_card' => static function () use ( &$scenarios, $success ): array {
			[ $order ] = $scenarios['r1_core_same']();
			$order->customer_id = 0;
			return [ $order, $success( [], true ) ];
		},
		// R5-2：借失敗方向的綁定
		'r2_timeout' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['failure_query_paid_unbound']();
			$GLOBALS['ys_query_mode'] = 'timeout';
			return [ $order, $data ];
		},
		'r2_query_amount' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['failure_query_paid_unbound']();
			$GLOBALS['ys_query_mode'] = 'amount';
			return [ $order, $data ];
		},
		'r2_rotate' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['failure_query_paid_unbound']();
			EcpayPaymentAttempt::$rotate_at_cas = true;
			return [ $order, $data ];
		},
		// R5-3：已結束訂單的外掛備註
		'r3_refunded_other' => static function () use ( $reset, $success, $paid_shape ): array {
			// 已退款訂單，訂單列與付款明細記的付清交易都是另一筆：確定重複付款。
			// 具名的夾具變更（主控 CTRL1015 12-05 非作者終審 K-01）：付款明細補上付清那一筆的成功形狀（$paid_shape；核心已付款 CAS 併進來的
			// detail_dto() 欄位）。K-01 起已結束路徑的確定重複也要付款明細是綠界回報付款成功的形狀；衍生的 R3／R6 格斷言不變。
			$order = $reset( 'paid', 'refunded' );
			$order->gateway_trade_no = V078_OTHER_TRADE_NO;
			YSPaymentDetailStore::$detail['trade_no']         = V078_OTHER_TRADE_NO;
			YSPaymentDetailStore::$detail['gateway_trade_no'] = V078_OTHER_TRADE_NO;
			YSPaymentDetailStore::$detail['paid_amount']      = 1290.0;
			foreach ( $paid_shape as $key => $value ) {
				YSPaymentDetailStore::$detail[ $key ] = $value;
			}
			return [ $order, $success() ];
		},
		'r3_refunded_other_archived' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['r3_refunded_other']();
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $data ];
		},
		'r3_refunded_detail_this' => static function () use ( &$scenarios ): array {
			// 續約扣款被拒時訂單列寫成另一筆（D-0822），之後由這一筆付清（付款明細記這一筆）再退款：這次是退掉的那一筆晚到的重送。
			[ $order, $data ] = $scenarios['r3_refunded_other']();
			YSPaymentDetailStore::$detail['trade_no']         = V078_TRADE_NO;
			YSPaymentDetailStore::$detail['gateway_trade_no'] = V078_TRADE_NO;
			return [ $order, $data ];
		},
		'r3_refunded_detail_empty' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['r3_refunded_other']();
			unset( YSPaymentDetailStore::$detail['trade_no'], YSPaymentDetailStore::$detail['gateway_trade_no'] );
			return [ $order, $data ];
		},
		'r3_refunded_detail_split' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['r3_refunded_other']();
			YSPaymentDetailStore::$detail['trade_no'] = '2609101288887777';
			return [ $order, $data ];
		},
		'r3_refunded_no_column' => static function () use ( &$scenarios ): array {
			// 已退款、訂單列沒有值（例如由核心收尾排程付清），付款明細記著另一筆：只靠付款明細不夠，不確定。
			[ $order, $data ] = $scenarios['r3_refunded_other']();
			unset( $order->gateway_trade_no );
			return [ $order, $data ];
		},
		'r3_cancelled_other' => static function () use ( &$scenarios ): array {
			// 已取消（沒有退款）、訂單列與付款明細記著另一筆：站內付訂單列可能只是被拒的續約扣款，不確定。
			[ $order, $data ] = $scenarios['r3_refunded_other']();
			$order->status = 'cancelled';
			return [ $order, $data ];
		},
		'r3_refunded_same_column' => static function () use ( $reset, $success ): array {
			// 已退款、訂單列就是這一筆（派送已收尾成失敗，成功方向綁不上，不是 P3-11 的重送）。
			$order = $reset( 'paid', 'refunded' );
			$order->gateway_trade_no = V078_TRADE_NO;
			EcpayPaymentAttempt::$terminal = 'failed';
			return [ $order, $success() ];
		},
		'r3_closed_concurrent' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['closed_paid']();
			$GLOBALS['ys_on_query'] = static function (): void {
				OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] = [ [ 'trade_no' => V078_TRADE_NO, 'amount' => 1290, 'source' => 'ecpg_result', 'detected_at' => 1 ] ];
			};
			return [ $order, $data ];
		},
		'r3_closed_unreadable' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['closed_paid']();
			OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] = [ 'k' => [ 'trade_no' => V078_OTHER_TRADE_NO ] ];
			return [ $order, $data ];
		},
		// 主控 12-05 第六顆裁定 4／5：核心已為這一筆寫過備註或認領通知、店家信沒寄出
		'r6_claim_archived' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['archived_closed']();
			YSPaymentSettlementPolicy::$core_mode = 'claim';
			return [ $order, $data ];
		},
		'r6_claim_lifecycle' => static function () use ( &$scenarios ): array {
			// 已取消、成功方向綁得上：核心以訂單狀態拒絕時自己通知（訂單列記別筆，不算確定重複）。
			[ $order, $data ] = $scenarios['r3_cancelled_other']();
			YSPaymentSettlementPolicy::$core_mode = 'claim';
			return [ $order, $data ];
		},
		'r6_claim_refunded_other' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['r3_refunded_other']();
			YSPaymentSettlementPolicy::$core_mode = 'claim';
			return [ $order, $data ];
		},
		'r6_claim_refunded_other_archived' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['r3_refunded_other_archived']();
			YSPaymentSettlementPolicy::$core_mode = 'claim';
			return [ $order, $data ];
		},
		'r6_template_missing' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['archived_closed']();
			YSPaymentSettlementPolicy::$core_mode = 'note_only';
			YSEmailManager::$present              = false;
			return [ $order, $data ];
		},
		'r6_template_missing_lifecycle' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['r3_cancelled_other']();
			YSPaymentSettlementPolicy::$core_mode = 'note_only';
			YSEmailManager::$present              = false;
			return [ $order, $data ];
		},
		'r6_fact_same_trade' => static function () use ( &$scenarios ): array {
			// 核心的收款事實記在別的來源鍵（例如前手通知），交易編號就是這一筆：核心已為這一筆寫過備註。
			[ $order, $data ] = $scenarios['closed_paid']();
			OrderPaymentDetail::$details[42]['_ys_payment_settlement'] = [ 'schema' => 1, 'paid_after_close' => [ hash( 'sha256', 'payuni_predecessor|' . V078_MTN ) => [ 'source' => 'payuni_predecessor', 'trade_no' => V078_TRADE_NO, 'mer_trade_no' => V078_MTN, 'amount' => '1290.00', 'detected_at' => 1 ] ] ];
			return [ $order, $data ];
		},
		'r6_fact_key_only' => static function () use ( &$scenarios ): array {
			// 核心的收款事實在這一筆的鍵上，但事實沒有交易編號（核心拿到的 facts 沒帶 trade_no 時只記 mer_trade_no）：仍是核心已寫備註。
			[ $order, $data ] = $scenarios['closed_paid']();
			OrderPaymentDetail::$details[42]['_ys_payment_settlement'] = [ 'schema' => 1, 'paid_after_close' => [ hash( 'sha256', 'payment|' . V078_TRADE_NO ) => [ 'source' => 'payment', 'trade_no' => '', 'mer_trade_no' => V078_MTN, 'amount' => '1290.00', 'detected_at' => 1 ] ] ];
			return [ $order, $data ];
		},
		'r6_archived_refunded_detail_this' => static function () use ( &$scenarios ): array {
			// 已歸檔路徑：已退款、訂單列記另一筆、付款明細記這一筆（續約被拒後由這一筆付清再退款）：不算確定重複。
			[ $order, $data ] = $scenarios['r3_refunded_detail_this']();
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $data ];
		},
		'r6_cas_retry_marker' => static function () use ( &$scenarios ): array {
			// 核心 CAS 衝突：第一次跑 mutator 時記號還不在；並行的重送先寫好同一筆記號，核心用最新的付款明細再跑一次 → 這一次不是我們寫的。
			[ $order, $data ] = $scenarios['closed_paid']();
			$GLOBALS['ys_cas_conflict'] = static function (): void {
				OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] = [ [ 'trade_no' => V078_TRADE_NO, 'amount' => 1290, 'source' => 'ecpg_result', 'detected_at' => 1 ] ];
			};
			return [ $order, $data ];
		},
		'r6_cas_retry_other' => static function () use ( &$scenarios ): array {
			// 核心 CAS 衝突：並行的寫入者只改了付款明細別的欄位，第二次跑照樣由我們寫下記號。
			[ $order, $data ] = $scenarios['closed_paid']();
			$GLOBALS['ys_cas_conflict'] = static function (): void {
				OrderPaymentDetail::$details[42]['v081_concurrent'] = 'other writer';
			};
			return [ $order, $data ];
		},
		'r6_fact_other_trade' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['closed_paid']();
			OrderPaymentDetail::$details[42]['_ys_payment_settlement'] = [ 'schema' => 1, 'paid_after_close' => [ hash( 'sha256', 'payment|' . V078_OTHER_TRADE_NO ) => [ 'source' => 'payment', 'trade_no' => V078_OTHER_TRADE_NO, 'mer_trade_no' => V078_MTN, 'amount' => '1290.00', 'detected_at' => 1 ] ] ];
			return [ $order, $data ];
		},
		'r6_claim_only' => static function () use ( &$scenarios ): array {
			// 非現金道（例如訂單異常）：核心的備註跟認領同一次寫，沒有收款事實。
			[ $order, $data ] = $scenarios['closed_paid']();
			OrderPaymentDetail::$details[42]['_ys_payment_settlement'] = [ 'schema' => 1, 'notices' => [ 'paid_after_close' => [ hash( 'sha256', 'payment|' . V078_TRADE_NO ) => 1 ] ] ];
			return [ $order, $data ];
		},
		'r6_claim_other' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['closed_paid']();
			OrderPaymentDetail::$details[42]['_ys_payment_settlement'] = [ 'schema' => 1, 'notices' => [ 'paid_after_close' => [ hash( 'sha256', 'payment|' . V078_OTHER_TRADE_NO ) => 1 ] ] ];
			return [ $order, $data ];
		},
		'r6_throw' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['archived_closed']();
			YSPaymentSettlementPolicy::$core_mode = 'throw';
			return [ $order, $data ];
		},
		'r6_alert_throws' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['closed_paid']();
			$GLOBALS['ys_option_throws'] = true;
			return [ $order, $data ];
		},
		'r6_same_row_template_missing' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['r3_refunded_same_column']();
			YSEmailManager::$present = false;
			return [ $order, $data ];
		},
	];

	// ── 主控 CTRL1015 12-05 非作者終審 K-01／K-02／T-01／T-02 的情境 ──
	/** 被拒的續約扣款（核心 mark_failed，EcpayEcpgCreditGateway 的 DTO：TradeStatus 沒帶、response_code 是綠界失敗碼、paid_amount＝TradeAmt）。 */
	$rejected_shape = [ 'trade_status' => '', 'response_code' => '10100252', 'payment_type' => 'credit_card' ];
	/** 被拒之後店家人工收款登記（核心 from_manual_collection()：payment_type manual、trade_status manual_collection、留 ys_manual_collection）。 */
	$manual_shape = [ 'trade_status' => 'manual_collection', 'response_code' => '10100252', 'payment_type' => 'manual', 'ys_manual_collection' => [ 'schema' => 1, 'amount' => '1290.00' ] ];
	/** 核心付款明細（YSPaymentDetailStore）記著 $trade 與 $shape 的狀態欄位。 */
	$core_detail = static function ( string $trade, array $shape ): void {
		YSPaymentDetailStore::$detail['trade_no']         = $trade;
		YSPaymentDetailStore::$detail['gateway_trade_no'] = $trade;
		YSPaymentDetailStore::$detail['paid_amount']      = 1290.0;
		foreach ( $shape as $key => $value ) {
			YSPaymentDetailStore::$detail[ $key ] = $value;
		}
	};
	/** 核心 original_payment_recorded() 的替身模式；--old-core 的子程序沒有這個類別（舊核心），不設。 */
	$eligibility = static function ( string $mode ): void {
		if ( class_exists( YSOrderRefundEligibility::class, false ) ) {
			YSOrderRefundEligibility::$mode = $mode;
		}
	};
	$scenarios += [
		// K-01：已付款路徑（派送已收尾成失敗、訂單已出貨、訂單列＝這一筆 R）。付款明細的交易編號與金額都對得上。
		'k01_manual_collection' => static function () use ( &$scenarios, $detail_paid, $manual_shape ): array {
			// 續約扣款 R 被拒，店家人工收款登記；R 之後在綠界真的付款成功、晚到：顧客付了兩次。
			[ $order, $data ] = $scenarios['unbound_paid_same']();
			$detail_paid( '1290.00', V078_TRADE_NO, V078_TRADE_NO, $manual_shape );
			return [ $order, $data ];
		},
		'k01_hand_paid' => static function () use ( &$scenarios, $detail_paid, $rejected_shape ): array {
			// 續約扣款 R 被拒，店家直接把訂單改成已付款（付款明細還是被拒的形狀）；R 之後付款成功、晚到。
			[ $order, $data ] = $scenarios['unbound_paid_same']();
			$detail_paid( 1290.0, V078_TRADE_NO, V078_TRADE_NO, $rejected_shape );
			return [ $order, $data ];
		},
		'k01_hand_paid_status0' => static function () use ( &$scenarios, $detail_paid ): array {
			[ $order, $data ] = $scenarios['unbound_paid_same']();
			$detail_paid( 1290.0, V078_TRADE_NO, V078_TRADE_NO, [ 'trade_status' => '0', 'response_code' => '10100252', 'payment_type' => 'credit_card' ] );
			return [ $order, $data ];
		},
		'k01_status0_code1' => static function () use ( &$scenarios, $detail_paid ): array {
			// 綠界回應成功（RtnCode 1）但交易還沒付款（TradeStatus 0）。
			[ $order, $data ] = $scenarios['unbound_paid_same']();
			$detail_paid( 1290.0, V078_TRADE_NO, V078_TRADE_NO, [ 'trade_status' => '0', 'response_code' => '1', 'payment_type' => 'credit_card' ] );
			return [ $order, $data ];
		},
		'k01_status1_code_fail' => static function () use ( &$scenarios, $detail_paid ): array {
			// TradeStatus 1 卻配綠界失敗碼：互相矛盾的形狀，不當證據。
			[ $order, $data ] = $scenarios['unbound_paid_same']();
			$detail_paid( 1290.0, V078_TRADE_NO, V078_TRADE_NO, [ 'trade_status' => '1', 'response_code' => '10100252', 'payment_type' => 'credit_card' ] );
			return [ $order, $data ];
		},
		'k01_manual_type_only' => static function () use ( &$scenarios, $detail_paid ): array {
			[ $order, $data ] = $scenarios['unbound_paid_same']();
			$detail_paid( 1290.0, V078_TRADE_NO, V078_TRADE_NO, [ 'trade_status' => '1', 'response_code' => '1', 'payment_type' => 'manual' ] );
			return [ $order, $data ];
		},
		'k01_manual_key_only' => static function () use ( &$scenarios, $detail_paid ): array {
			[ $order, $data ] = $scenarios['unbound_paid_same']();
			$detail_paid( 1290.0, V078_TRADE_NO, V078_TRADE_NO, [ 'trade_status' => '1', 'response_code' => '1', 'payment_type' => 'credit_card', 'ys_manual_collection' => [ 'schema' => 1 ] ] );
			return [ $order, $data ];
		},
		'k01_no_status_fields' => static function () use ( &$scenarios, $detail_paid ): array {
			// 付款明細只有交易編號與金額（沒有任何狀態欄位）：沒有正面證據，不算。
			[ $order, $data ] = $scenarios['unbound_paid_same']();
			$detail_paid( 1290.0, V078_TRADE_NO, V078_TRADE_NO, [] );
			return [ $order, $data ];
		},
		'k01_renewal_success' => static function () use ( &$scenarios, $detail_paid ): array {
			// 正常的續約扣款成功（EcpayEcpgCreditGateway：TradeStatus 沒帶、response_code＝RtnCode 1）的重送：仍是同一筆。
			[ $order, $data ] = $scenarios['unbound_paid_same']();
			$detail_paid( 1290.0, V078_TRADE_NO, V078_TRADE_NO, [ 'trade_status' => '', 'response_code' => '1', 'payment_type' => 'credit_card' ] );
			return [ $order, $data ];
		},
		'k01_renewal_success_int' => static function () use ( &$scenarios, $detail_paid ): array {
			// 同上，response_code 存成整數 1、trade_status 是 null。
			[ $order, $data ] = $scenarios['unbound_paid_same']();
			$detail_paid( 1290, V078_TRADE_NO, V078_TRADE_NO, [ 'trade_status' => null, 'response_code' => 1, 'payment_type' => 'credit_card' ] );
			return [ $order, $data ];
		},
		// K-01：已結束路徑（已退款、訂單列＝另一筆 OTHER）。OTHER 是被拒的續約扣款，之後人工收款登記或手動改已付款、再退款；這一筆是另一筆款。
		'k01_closed_manual' => static function () use ( $reset, $success, $core_detail, $manual_shape ): array {
			$order = $reset( 'paid', 'refunded' );
			$order->gateway_trade_no = V078_OTHER_TRADE_NO;
			$core_detail( V078_OTHER_TRADE_NO, $manual_shape );
			return [ $order, $success() ];
		},
		'k01_closed_rejected' => static function () use ( $reset, $success, $core_detail, $rejected_shape ): array {
			$order = $reset( 'paid', 'refunded' );
			$order->gateway_trade_no = V078_OTHER_TRADE_NO;
			$core_detail( V078_OTHER_TRADE_NO, $rejected_shape );
			return [ $order, $success() ];
		},
		// K-02：已退款、訂單列＝這一筆（派送已收尾成失敗、成功方向綁不上）。核心付款明細是綠界回報付款成功的形狀。
		'k02_replay' => static function () use ( &$scenarios, $core_detail, $paid_shape, $eligibility ): array {
			// 核心刻意不通知的條件全部成立（原付款有收款依據）：核心把它當成原付款的重送。
			[ $order, $data ] = $scenarios['r3_refunded_same_column']();
			$core_detail( V078_TRADE_NO, $paid_shape );
			$eligibility( 'true' );
			return [ $order, $data ];
		},
		'k02_replay_template_missing' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['k02_replay']();
			YSEmailManager::$present = false;
			return [ $order, $data ];
		},
		'k02_recorded_false' => static function () use ( &$scenarios, $eligibility ): array {
			// 原付款沒有收款依據（original_payment_recorded() 回 false）：b571dfb 核心不會刻意不通知，會走現金道（通知或因其他理由放棄）。
			[ $order, $data ] = $scenarios['k02_replay']();
			$eligibility( 'false' );
			return [ $order, $data ];
		},
		'k02_recorded_throws' => static function () use ( &$scenarios, $eligibility ): array {
			[ $order, $data ] = $scenarios['k02_replay']();
			$eligibility( 'throw' );
			return [ $order, $data ];
		},
		'k02_rejected_row' => static function () use ( &$scenarios, $core_detail, $rejected_shape ): array {
			// 訂單列的 R 是被拒的續約扣款（之後手動改已付款再退款，原付款看起來有收款依據）：核心誤當原付款、不通知；外掛要提示。
			[ $order, $data ] = $scenarios['k02_replay']();
			$core_detail( V078_TRADE_NO, $rejected_shape );
			return [ $order, $data ];
		},
		'k02_manual_row' => static function () use ( &$scenarios, $core_detail, $manual_shape ): array {
			[ $order, $data ] = $scenarios['k02_replay']();
			$core_detail( V078_TRADE_NO, $manual_shape );
			return [ $order, $data ];
		},
		'k02_abnormal' => static function () use ( &$scenarios ): array {
			// 訂單異常不在核心現金道：核心不做原付款重送的判斷。
			[ $order, $data ] = $scenarios['k02_replay']();
			$order->status = 'abnormal';
			return [ $order, $data ];
		},
		'k02_state_unreadable' => static function () use ( &$scenarios ): array {
			// 核心的收款狀態讀不懂（非空的 list）：核心在原付款重送的判斷之前就放棄（cash_identity_changed），沒有通知。
			[ $order, $data ] = $scenarios['k02_replay']();
			YSPaymentDetailStore::$detail['_ys_payment_settlement'] = [ 'broken' ];
			return [ $order, $data ];
		},
		'k02_facts_unreadable' => static function () use ( &$scenarios ): array {
			// 收款事實欄位讀不懂（非空的 list）：核心 cash_facts_unreadable，沒有通知。
			[ $order, $data ] = $scenarios['k02_replay']();
			YSPaymentDetailStore::$detail['_ys_payment_settlement'] = [ 'schema' => 1, 'paid_after_close' => [ [ 'trade_no' => V078_OTHER_TRADE_NO ] ] ];
			return [ $order, $data ];
		},
		'k02_state_readable' => static function () use ( &$scenarios ): array {
			// 讀得懂的收款狀態（物件形狀、別筆的事實）：照樣是核心刻意不通知。
			[ $order, $data ] = $scenarios['k02_replay']();
			YSPaymentDetailStore::$detail['_ys_payment_settlement'] = [ 'schema' => 1, 'paid_after_close' => [ hash( 'sha256', 'payment|' . V078_OTHER_TRADE_NO ) => [ 'trade_no' => V078_OTHER_TRADE_NO ] ] ];
			return [ $order, $data ];
		},
		'k02_cash_fact_conflict' => static function () use ( &$scenarios, $core_detail, $paid_shape ): array {
			// b571dfb 核心的其他放棄理由（cash_fact_conflict：同一筆已有金額不同的收款事實）：原付款沒有收款依據，核心走到現金道、事實衝突、
			// 沒有通知。外掛看到核心的事實＝只加補充說明，店家信沒寄要提示。
			[ $order, $data ] = $scenarios['r3_refunded_same_column']();
			$core_detail( V078_TRADE_NO, $paid_shape );
			OrderPaymentDetail::$details[42]['_ys_payment_settlement'] = [ 'schema' => 1, 'paid_after_close' => [ hash( 'sha256', 'payment|' . V078_TRADE_NO ) => [ 'source' => 'payment', 'trade_no' => V078_TRADE_NO, 'mer_trade_no' => V078_MTN, 'amount' => '990.00', 'detected_at' => 1 ] ] ];
			return [ $order, $data ];
		},
		'k02_row_other_recorded' => static function () use ( &$scenarios, $eligibility ): array {
			// 訂單列是另一筆（確定重複），原付款有收款依據：不是原付款的重送，照樣提示。
			[ $order, $data ] = $scenarios['r3_refunded_other']();
			$eligibility( 'true' );
			return [ $order, $data ];
		},
		'k02_no_row_recorded' => static function () use ( $reset, $success, $core_detail, $paid_shape, $eligibility ): array {
			// 已退款、訂單列沒有值：不是原付款的重送。
			$order = $reset( 'paid', 'refunded' );
			EcpayPaymentAttempt::$terminal = 'failed';
			$core_detail( V078_TRADE_NO, $paid_shape );
			$eligibility( 'true' );
			return [ $order, $success() ];
		},
		// 主控 CTRL1015 12-05 K01K02 R3：同一筆的重送（已結束記號已在：ReturnURL 先到、或綠界重送）與已歸檔付款嘗試（late_paid）的路徑。
		'k02_replay_resend' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['k02_replay']();
			OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] = [ [ 'trade_no' => V078_TRADE_NO, 'amount' => 1290, 'source' => 'ecpg_return', 'detected_at' => 1 ] ];
			return [ $order, $data ];
		},
		'k02_recorded_false_resend' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['k02_recorded_false']();
			OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] = [ [ 'trade_no' => V078_TRADE_NO, 'amount' => 1290, 'source' => 'ecpg_return', 'detected_at' => 1 ] ];
			return [ $order, $data ];
		},
		'k02_archived_replay' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['k02_replay']();
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $data ];
		},
		'k02_archived_replay_resend' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['k02_replay_resend']();
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $data ];
		},
		'k02_archived_recorded_false_resend' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['k02_recorded_false_resend']();
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $data ];
		},
		// 主控 CTRL1015 12-06 R3 非作者審 K-01：記號已在的重送也只認正面證據。已退款、訂單列＝這一筆 R，核心說原付款有收款依據
		// （original_payment_recorded() 回真），但核心付款明細記的 R 是被拒的續約扣款（或被拒後人工收款登記），同一筆的記號已在。
		// 前兩個走 apply() 的記號已在分支，已歸檔的兩個走 late_paid() 的記號已在分支。
		'r3k01_rejected_row_resend' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['k02_rejected_row']();
			OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] = [ [ 'trade_no' => V078_TRADE_NO, 'amount' => 1290, 'source' => 'ecpg_return', 'detected_at' => 1 ] ];
			return [ $order, $data ];
		},
		'r3k01_manual_row_resend' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['k02_manual_row']();
			OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] = [ [ 'trade_no' => V078_TRADE_NO, 'amount' => 1290, 'source' => 'ecpg_return', 'detected_at' => 1 ] ];
			return [ $order, $data ];
		},
		'r3k01_archived_rejected_row_resend' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['r3k01_rejected_row_resend']();
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $data ];
		},
		'r3k01_archived_manual_row_resend' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['r3k01_manual_row_resend']();
			EcpayPaymentAttempt::$historical = true;
			return [ $order, $data ];
		},
		// 整合（R3 §6.2 步驟 5，K01 審件 O-K5）：記號已在的原付款重送，回呼金額是解析線讀不懂的寫法（前導 0、帶小數；from_wire 回 null、當 0）。
		'integ_ok5_resend_leading_zero' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['k02_replay_resend']();
			$data['OrderInfo']['TradeAmt'] = '01290';
			return [ $order, $data ];
		},
		'integ_ok5_resend_decimal' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['k02_replay_resend']();
			$data['OrderInfo']['TradeAmt'] = '1290.00';
			return [ $order, $data ];
		},
		// T-01：查單到寫入之間店家把已取消的訂單改回已付款：已結束記號釘進來時讀到的 cancelled，CAS 落敗。
		't01_closed_cas' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['archived_closed']();
			$GLOBALS['ys_on_query'] = static function () use ( $order ): void {
				$order->status = 'processing';
			};
			return [ $order, $data ];
		},
		// T-02：查範本丟例外：外掛當成查不到核心範本服務，原因 not_notified。
		't02_template_throws' => static function () use ( &$scenarios ): array {
			[ $order, $data ] = $scenarios['closed_paid']();
			YSEmailManager::$throws = true;
			return [ $order, $data ];
		},
	];

	// ── 子程序：ReturnURL（controller 會 exit）─────────────────────────────────
	if ( isset( $argv[1] ) && '--child' === $argv[1] ) {
		$scenario             = (string) $argv[2];
		$GLOBALS['ys_marker'] = (string) $argv[3];
		if ( ! isset( $scenarios[ $scenario ] ) ) {
			fwrite( STDERR, 'unknown scenario' );
			exit( 98 );
		}
		[ $order, $data ] = $scenarios[ $scenario ]();
		register_shutdown_function( static function () use ( $order ): void {
			ys_mark( 'order:' . (string) ( $order->status ?? '' ) );
			// 主控 12-04 格：子程序結束時付款明細裡「沒有套用到訂單的付款」記錄（controller 會 exit）。
			ys_mark( 'late:' . json_encode( OrderPaymentDetail::$details[42]['ecpay_ecpg_late_paid'] ?? null ) );
			// 主控 12-05 R5-3 格：已結束訂單的記號與訂單備註（ReturnURL 版也要看得到外掛自己的備註）。
			ys_mark( 'pac:' . json_encode( OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? null ) );
			ys_mark( 'notes:' . json_encode( OrderPaymentDetail::$details[42]['notes'] ?? null, JSON_UNESCAPED_UNICODE ) );
			// 主控 12-05 第六顆格：子程序結束時後台提示清單（店家信沒寄出）。
			ys_mark( 'alerts:' . json_encode( $GLOBALS['ys_options']['ys_cart_ecpay_paid_after_close_mail_alerts'] ?? null ) );
			// 主控 12-05 非作者終審 K-02 格：這個子程序有沒有核心 original_payment_recorded()（--old-core 沒有）。
			ys_mark( 'eligibility:' . ( class_exists( YSOrderRefundEligibility::class, false ) ? 'present' : 'absent' ) );
		} );
		// 主控 CTRL1015 12-05 K01K02 R3：帶 --result 時走 OrderResultURL（顧客瀏覽器回來的結果頁，render_notice 會 exit）。
		if ( in_array( '--result', $argv, true ) ) {
			( new EcpgPaymentController() )->order_result( new WP_REST_Request( [ 'ResultData' => $envelope( $data ) ] ) );
			exit( 97 );
		}
		( new EcpgPaymentController() )->return_notify( new WP_REST_Request( [], $envelope( $data ) ) );
		exit( 97 );
	}

	$pass   = 0;
	$fail   = 0;
	$assert = static function ( bool $ok, string $label, mixed $detail = null ) use ( &$pass, &$fail ): void {
		if ( $ok ) { ++$pass; echo "  PASS  {$label}\n"; return; }
		++$fail; echo "  FAIL  {$label}" . ( null === $detail ? '' : ' -- ' . json_encode( $detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n";
	};
	/** $old_core＝true：子程序帶 --old-core，不宣告核心 YSOrderRefundEligibility（2.67.11～3.0.1 的核心，主控 12-05 非作者終審 K-02）。 */
	/** $result_url＝true（主控 CTRL1015 12-05 K01K02 R3）：子程序帶 --result，走 OrderResultURL 而不是 ReturnURL。 */
	$run = static function ( string $scenario, bool $old_core = false, bool $result_url = false ): array {
		$marker = tempnam( sys_get_temp_dir(), 'ys-v078-' );
		file_put_contents( $marker, '' );
		$command = [ PHP_BINARY ];
		if ( 'Windows' === PHP_OS_FAMILY && extension_loaded( 'openssl' ) ) {
			$command = array_merge( $command, [ '-n', '-d', 'extension_dir="' . (string) ini_get( 'extension_dir' ) . '"', '-d', 'extension=php_openssl.dll' ] );
		}
		$command = array_merge( $command, [ '-d', 'display_errors=stderr', '-d', 'error_reporting=' . E_ALL, __FILE__, '--child', $scenario, $marker ], $old_core ? [ '--old-core' ] : [], $result_url ? [ '--result' ] : [] );
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'cannot start child' );
		}
		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit  = proc_close( $process );
		$lines = array_values( array_filter( explode( "\n", (string) file_get_contents( $marker ) ) ) );
		@unlink( $marker );
		$find = static function ( string $prefix ) use ( $lines ): array {
			$out = [];
			foreach ( $lines as $line ) {
				if ( str_starts_with( $line, $prefix ) ) {
					$out[] = substr( $line, strlen( $prefix ) );
				}
			}
			return $out;
		};
		return [ 'stdout' => $stdout, 'stderr' => $stderr, 'exit' => $exit, 'status' => $find( 'status:' ), 'paid_ok' => $find( 'lifecycle:paid:ok' ), 'vault' => $find( 'vault:' ), 'order' => $find( 'order:' ), 'logs' => $find( 'log:' ), 'late' => $find( 'late:' ), 'query' => $find( 'query:' ), 'pac' => $find( 'pac:' ), 'notes' => $find( 'notes:' ), 'alerts' => $find( 'alerts:' ), 'eligibility' => $find( 'eligibility:' ), 'redirect' => $find( 'redirect:' ) ];
	};
	$apply = static function ( string $scenario, string $source = 'ecpg_return' ) use ( $scenarios, $IDENTITY ): array {
		[ $order, $data ] = $scenarios[ $scenario ]();
		$r = EcpgSettlement::apply( $order, $data, $source, $IDENTITY );
		return [ $r, $order ];
	};
	$criticals = static fn (): array => array_values( array_filter( YSLogger::$entries, static fn ( array $e ): bool => 'error' === $e[0] && str_starts_with( $e[1], 'CRITICAL' ) ) );
	$all_logs  = [];
	$keep_logs = static function () use ( &$all_logs ): void {
		foreach ( YSLogger::$entries as $entry ) {
			$all_logs[] = $entry;
		}
	};
	/** 成功方向沒記到本筆付款的共同期望：可重試、不是 rejected／already_paid／paid、沒有新的已付款轉移、沒存卡、留 CRITICAL。 */
	$not_applied = static function ( array $r ) use ( $criticals ): bool {
		return 'unapplied' === ( $r['status'] ?? '' )
			&& true === ( $r['retryable'] ?? null )
			&& 'skipped' === ( $r['vault'] ?? '' )
			&& 0 === YSPaymentLifecycleService::successes( 'paid' )
			&& [] === YSCreditCard::$created
			&& 1 === count( $criticals() );
	};
	/**
	 * 主控 CTRL1015 12-04 裁定（使用者 12-04 重複付款定案）：查單核實、沒有套用到訂單的付款已落盤的共同期望。recorded、不可重送、
	 * 不存卡、沒有新的已付款轉移；付款明細的 ecpay_ecpg_late_paid 剛好一筆（這個 TradeNo、查單金額 1290、$kind）；同一次寫入
	 * 經核心 with_note() 加一則 warning 訂單備註，寫明綠界訂單編號、交易編號、金額；重複付款類（duplicate、possible_duplicate、
	 * open_order）的備註寫「重複付款，請到綠界後台人工退款」；記一筆 CRITICAL。
	 */
	$late_of  = static fn (): mixed => OrderPaymentDetail::$details[42]['ecpay_ecpg_late_paid'] ?? null;
	$late_actions = static fn (): array => $GLOBALS['ys_late_success_actions'];
	$notes_of = static fn (): mixed => OrderPaymentDetail::$details[42]['notes'] ?? null;
	$recorded = static function ( array $r, string $kind, string $attempt ) use ( $criticals, $late_of, $notes_of ): bool {
		$late  = $late_of();
		$notes = $notes_of();
		$note  = is_array( $notes ) ? (string) ( $notes[0]['note'] ?? '' ) : '';
		return 'recorded' === ( $r['status'] ?? '' )
			&& false === ( $r['retryable'] ?? null )
			&& 'skipped' === ( $r['vault'] ?? '' )
			&& 0 === YSPaymentLifecycleService::successes( 'paid' )
			&& [] === YSCreditCard::$created
			&& is_array( $late ) && 1 === count( $late )
			&& V078_TRADE_NO === ( $late[0]['trade_no'] ?? null )
			&& 1290 === ( $late[0]['amount'] ?? null )
			&& $kind === ( $late[0]['kind'] ?? null )
			&& $attempt === ( $late[0]['attempt'] ?? null )
			&& is_array( $notes ) && 1 === count( $notes )
			&& 'warning' === ( $notes[0]['type'] ?? null )
			&& 1 === count( YSPaymentSettlementPolicy::$with_note_calls )
			&& str_contains( $note, V078_MTN ) && str_contains( $note, V078_TRADE_NO ) && str_contains( $note, '1290' )
			&& ( 'unattributed' === $kind ) !== str_contains( $note, '重複付款，請到綠界後台人工退款' )
			&& 1 === count( $criticals() );
	};

	echo "## v081 ECPG success notify ACK (W6 M05)\n";

	// ── 紅格：EcpgSettlement::apply ───────────────────────────────────────────
	[ $r, $order ] = $apply( 'missing_trade' );
	$assert( $not_applied( $r ) && [] === YSPaymentLifecycleService::$calls && [] === $GLOBALS['ys_queries'] && 'pending' === $order->status, 'E-MISSING-TRADE success result without TradeNo → unapplied (retryable), never rejected, no lifecycle call, CRITICAL logged', [ $r, YSPaymentLifecycleService::$calls, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'rotate' );
	$assert( $not_applied( $r ) && 1 === count( YSPaymentLifecycleService::$calls ) && 1 === count( $GLOBALS['ys_queries'] ) && 'pending' === $order->status, 'E-ROTATE claim bound, query paid, attempt rotated before the core CAS (stale) → unapplied, the stale refusal is not treated as saved', [ $r, YSPaymentLifecycleService::$calls, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'rotate_pending_same_trade' );
	$assert( $not_applied( $r ) && 'pending' === $order->status, 'E-ROTATE-2 stale on a pending order whose row already carries this TradeNo and whose receipt row exists → unapplied (the proof needs a paid state, re-read fresh)', [ $r, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_success' );
	// 具名的期望變更（主控 CTRL1015 12-04 裁定；依據：使用者 12-04 重複付款定案「訂單保留兩筆收款備註，通知店家檢查並退款，
	// 不自動退款」，做法比照 AIO 的 J-04(2)）：原本斷言 unapplied、不查單。已歸檔付款嘗試回報已付款，要查單的來源改成先查單
	// 核實，再在付款明細留記錄、用 with_note() 加訂單備註（訂單狀態 CAS），回 recorded。訂單還在等另一次付款＝open_order。
	// 不是業務拒絕、不呼叫生命週期、訂單狀態不變這三點不變。
	$assert( $recorded( $r, 'open_order', 'archived_attempt' ) && [] === YSPaymentLifecycleService::$calls && 1 === count( $GLOBALS['ys_queries'] ) && 'pending' === $order->status, 'E-ARCHIVED success result for an archived payment attempt (order still pending) → queried, recorded as open_order with an order note, no lifecycle call (named change: CTRL1015 12-04 ruling)', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'amount_unbound' );
	$assert( $not_applied( $r ) && [] === YSPaymentLifecycleService::$calls, 'E-UNBOUND-1 success result whose amount does not bind the current attempt → unapplied', [ $r, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'dispatch_failed_pending' );
	// 具名的期望變更（主控 CTRL1015 12-04 裁定 J-04(1)，使用者 12-04「晚到的成功付款要繼續流程」）：原本斷言 unapplied、
	// 不查單、不借失敗方向的 claim。改成借失敗方向的 claim、先查單核實，再交核心 mark_paid，訂單推成已付款。
	// 查單不明／不符時不寫，見 v071 N8c、N8d。
	$assert( 'paid' === $r['status'] && 1 === count( $GLOBALS['ys_queries'] ) && 1 === count( YSPaymentLifecycleService::$calls ) && 'processing' === $order->status, 'E-UNBOUND-2 pending order whose dispatch closed as failed + success result + query paid → borrows the failure claim, queried, marked paid (named change: CTRL1015 J-04(1))', [ $r, $GLOBALS['ys_queries'], YSPaymentLifecycleService::$calls, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'query_mismatch' );
	$assert( $not_applied( $r ) && [] === YSPaymentLifecycleService::$calls && 1 === count( $GLOBALS['ys_queries'] ), 'E-QUERY-MISMATCH success result that the provider query contradicts (amount) → unapplied', [ $r, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'failure_query_paid_unbound' );
	// 具名的期望變更（主控 CTRL1015 12-05 裁定 R5-2，比照 J-04(1)；依據：使用者 12-04 原則「晚到的成功付款要繼續流程」）：原本斷言
	// unapplied、訂單留在 pending。失敗回呼、查單已付款而成功方向綁不上（派送已收尾成失敗）時借失敗方向的綁定，照一般流程交核心
	// mark_paid，訂單推成已付款。「絕不標失敗」「只查單一次」不變；查單不明照舊 500，見 R2-UNVERIFIED。
	$assert( 'paid' === ( $r['status'] ?? '' ) && false === ( $r['retryable'] ?? null ) && 1 === YSPaymentLifecycleService::successes( 'paid' ) && 0 === YSPaymentLifecycleService::successes( 'failed' ) && 1 === count( $GLOBALS['ys_queries'] ) && 'processing' === $order->status && V078_TRADE_NO === ( $order->gateway_trade_no ?? null ) && [] === $criticals(), 'E-FAIL-QUERY-PAID failure callback, provider says paid, success claim unbound → borrows the failure-direction binding, marked paid, never failed (named change: CTRL1015 12-05 R5-2)', [ $r, YSPaymentLifecycleService::$calls, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'paid_state_other_trade' );
	// 具名的期望變更（主控 CTRL1015 12-04 裁定；依據同 E-ARCHIVED）：原本斷言 unapplied。訂單已由另一筆付款付清（訂單列記著
	// 別的 TradeNo），綠界查單又證實這一筆＝重複付款：留記錄＋訂單備註（寫「重複付款，請到綠界後台人工退款」），回 recorded。
	// 不得稱 already_paid、訂單狀態不變這兩點不變。
	$assert( $recorded( $r, 'duplicate', 'current_attempt' ) && 1 === count( $GLOBALS['ys_queries'] ) && 'shipped' === $order->status, 'E-ALREADY-1 core refuses (old core shape) on a shipped order paid by another TradeNo → recorded as duplicate with the refund note, never already_paid (named change: CTRL1015 12-04 ruling)', [ $r, YSPaymentLifecycleService::$calls, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'paid_state_no_receipt' );
	// 具名的期望變更（主控 CTRL1015 12-05 裁定 R5-1）：原本斷言 unapplied、不查單也算（D-0820 的「重送不查單」只看訂單列）。訂單列記的
	// 就是這一筆、但沒有收據：不准直接當重送，先查單；付款明細沒有記交易編號與實付金額，同一筆證明不了＝possible_duplicate（記錄＋
	// 備註＋CRITICAL），回 recorded。「不得稱 already_paid」「訂單狀態不變」不變。證明成立的對照格見 R1-CORE-SAME。
	$assert( $recorded( $r, 'possible_duplicate', 'current_attempt' ) && 1 === count( $GLOBALS['ys_queries'] ) && 'shipped' === $order->status, 'E-ALREADY-2 shipped order with the same TradeNo but no paid receipt for this attempt → queried first; the detail cannot prove the same payment → recorded as possible_duplicate, never already_paid (named change: CTRL1015 12-05 R5-1)', [ $r, YSPaymentLifecycleService::$calls, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'paid_state_detail_other_trade' );
	// 具名的期望變更（主控 CTRL1015 12-04 裁定；依據同 E-ARCHIVED）：原本斷言 unapplied。訂單列沒有 gateway_trade_no、付款明細
	// 記的都是別筆＝重複付款：留記錄＋訂單備註，回 recorded。不得稱 already_paid 不變。
	$assert( $recorded( $r, 'duplicate', 'current_attempt' ) && 'shipped' === $order->status, 'E-ALREADY-5 shipped order without a gateway_trade_no column whose payment detail records another TradeNo → recorded as duplicate, never already_paid (named change: CTRL1015 12-04 ruling)', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'nonarray_transition' );
	// 具名的期望變更（主控 CTRL1015 12-04 裁定；依據同 E-ARCHIVED）：原本斷言 unapplied。核心回契約外的非陣列，重讀訂單在已付款
	// 狀態、訂單列記著別的 TradeNo＝重複付款：留記錄＋訂單備註（釘重讀到的 processing），回 recorded。不得稱 already_paid 不變。
	$assert( $recorded( $r, 'duplicate', 'current_attempt' ) && 'processing' === $order->status, 'E-ALREADY-3 core returns a non-array result while the order is processing under another TradeNo → recorded as duplicate, never already_paid (named change: CTRL1015 12-04 ruling)', [ $r, YSPaymentLifecycleService::$calls, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'paid_state_other_trade', 'ecpg_confirm' );
	$assert( $not_applied( $r ) && [] === $GLOBALS['ys_queries'], 'E-ALREADY-4 confirm (own TLS response) on a shipped order paid by another TradeNo → unapplied, so the browser is never told "paid"', [ $r, YSLogger::$entries ] );
	$keep_logs();

	// ── 正控：EcpgSettlement::apply ───────────────────────────────────────────
	[ $r, $order ] = $apply( 'normal' );
	$data = $success();
	$r2   = EcpgSettlement::apply( $order, $data, 'ecpg_return', $IDENTITY );
	$r3   = EcpgSettlement::apply( $order, $data, 'ecpg_result', $IDENTITY );
	$assert( 'paid' === $r['status'] && 'already_paid' === $r2['status'] && 'already_paid' === $r3['status'] && 1 === YSPaymentLifecycleService::successes( 'paid' ) && 'processing' === $order->status && V078_TRADE_NO === ( $order->gateway_trade_no ?? null ) && [] === $criticals(), 'K-NORMAL verified payment → paid once; the same notification replayed twice → already_paid, still exactly one paid transition', [ $r, $r2, $r3, YSPaymentLifecycleService::$calls, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'same_payment_old_core' );
	$assert( 'already_paid' === $r['status'] && false === $r['retryable'] && 'skipped' === $r['vault'] && 0 === YSPaymentLifecycleService::successes( 'paid' ) && 'shipped' === $order->status && [] === $criticals(), 'K-SAME shipped order already paid by this TradeNo with its paid receipt (old core refuses the transition) → already_paid (may ACK)', [ $r, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'race_same_payment' );
	$assert( 'already_paid' === $r['status'] && false === $r['retryable'] && 'skipped' === $r['vault'] && 'processing' === $order->status && [] === $criticals(), 'K-RACE another path recorded this same payment just before our CAS (stale) → fresh re-read proves it, already_paid', [ $r, YSPaymentLifecycleService::$calls, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'race_cron_same_payment' );
	$assert( 'already_paid' === $r['status'] && false === $r['retryable'] && 'skipped' === $r['vault'] && 'processing' === $order->status && ! isset( $order->gateway_trade_no ) && [] === $criticals(), 'K-RACE-CRON the settlement job recorded this same payment just before our CAS (trade number only in the payment detail, no gateway_trade_no column) → already_paid', [ $r, YSPaymentLifecycleService::$calls, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'race_same_payment_card' );
	$assert( 'already_paid' === $r['status'] && 'failed' === $r['vault'] && [] === YSCreditCard::$created, 'K-RACE-CARD same race, but this payload carries a card whose vault is not done on the receipt → already_paid with vault failed (ReturnURL must not ACK), no card vaulted from an unbound payload', [ $r, YSCreditCard::$created ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'query_timeout' );
	$assert( 'unverified' === $r['status'] && true === $r['retryable'] && [] === YSPaymentLifecycleService::$calls, 'K-UNVERIFIED query timed out → unverified (unchanged)', [ $r ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'closed_paid' );
	$assert( 'paid_after_close' === $r['status'] && false === $r['retryable'] && is_array( OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? null ) && 'failed' === $order->status, 'K-CLOSED closed order + query paid + marker persisted → paid_after_close (unchanged)', [ $r ] );
	$keep_logs();

	foreach ( [ 'archived_failure' => 'K-FAILURE-1 archived attempt failure callback', 'failed_order_failure' => 'K-FAILURE-2 failed order + failure callback', 'foreign_merchant_failure' => 'K-FAILURE-3 foreign MerchantID failure callback' ] as $scenario => $label ) {
		[ $r, $order ] = $apply( $scenario );
		$assert( 'rejected' === $r['status'] && false === $r['retryable'] && 0 === YSPaymentLifecycleService::successes( 'paid' ) && [] === $criticals(), $label . ' → rejected (failure direction, nothing received; unchanged)', [ $r, YSLogger::$entries ] );
		$keep_logs();
	}

	[ $r, $order ] = $apply( 'foreign_merchant_success' );
	$assert( 'rejected' === $r['status'] && [] === YSPaymentLifecycleService::$calls, 'K-FOREIGN success result with a foreign MerchantID stays rejected in the settlement (the ACK decision is the controller\'s)', [ $r ] );
	$keep_logs();

	// ── confirm／charge-saved 對瀏覽器的回應：沒記到本筆付款不得說 paid ──────────────
	[ $order, $data ] = $scenarios['missing_trade']();
	$controller = new EcpgPaymentController();
	$respond    = new ReflectionMethod( EcpgPaymentController::class, 'authorization_response' );
	$response   = $respond->invoke( $controller, $order, [ 'outcome' => 'success', 'sent' => true, 'data' => $data, 'credential_context' => $IDENTITY ], 'ecpg_confirm', V078_MTN, 'fingerprint', str_repeat( 'a', 32 ) );
	$assert( is_array( $response ) && 202 === ( $response[1] ?? null ) && false === ( $response[0]['ok'] ?? null ) && 'pending' === ( $response[0]['status'] ?? null ), 'K-CONFIRM confirm whose success result cannot be applied → 202 pending, never "paid"', $response );
	$keep_logs();

	// ── log 不得含秘密值 ──────────────────────────────────────────────────────
	$log_text = json_encode( $all_logs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	$leaks    = [];
	foreach ( [ V078_KEY, V078_IV, V078_BIND_CARD_ID, '431195', '9876', 'Card6No', 'Card4No', 'BindCardID' ] as $secret ) {
		if ( str_contains( (string) $log_text, $secret ) ) {
			$leaks[] = $secret;
		}
	}
	$assert( [] !== $all_logs && [] === $leaks, 'F1 logs written by these cells carry no HashKey, HashIV, card digits or BindCardID', $leaks );

	// ── ReturnURL（子程序）──────────────────────────────────────────────────────
	$nack = static fn ( array $res ): bool => [ '500' ] === $res['status'] && '1|OK' !== $res['stdout'] && str_starts_with( $res['stdout'], '0|' ) && [] === $res['paid_ok'] && '' === $res['stderr'];
	$ack  = static fn ( array $res ): bool => [ '200' ] === $res['status'] && '1|OK' === $res['stdout'] && '' === $res['stderr'];
	foreach ( [
		'missing_trade'              => 'G-MISSING-TRADE',
		'rotate'                     => 'G-ROTATE',
		'amount_unbound'             => 'G-UNBOUND',
		'query_mismatch'             => 'G-QUERY-MISMATCH',
		'foreign_merchant_success'   => 'G-FOREIGN',
	] as $scenario => $label ) {
		$res = $run( $scenario );
		$assert( $nack( $res ), $label . ' ReturnURL: success-direction notification not applied to this payment → HTTP 500 with a 0| body, never 1|OK', [ $res['stdout'], $res['status'], $res['paid_ok'], substr( $res['stderr'], 0, 300 ) ] );
	}
	// 具名的期望變更（主控 CTRL1015 12-05 裁定 R5-2，依據同 E-FAIL-QUERY-PAID）：G-FAIL-QUERY-PAID 原本在上面的 HTTP 500 清單。借失敗方向
	// 的綁定推成已付款後回 1|OK，剛好一次已付款轉移。
	$res = $run( 'failure_query_paid_unbound' );
	$assert( $ack( $res ) && 1 === count( $res['paid_ok'] ) && [ 'processing' ] === $res['order'] && 1 === count( $res['query'] ), 'G-FAIL-QUERY-PAID ReturnURL: failure callback, provider says paid, success claim unbound → borrowed binding, one paid transition, 1|OK (named change: CTRL1015 12-05 R5-2)', [ $res['stdout'], $res['status'], $res['paid_ok'], $res['order'], substr( $res['stderr'], 0, 300 ) ] );
	// 主控 12-04 格：子程序結束時 ecpay_ecpg_late_paid 的筆數（沒有記錄＝0）。
	$late_count = static fn ( array $res ): int => count( (array) json_decode( (string) ( $res['late'][0] ?? 'null' ), true ) );
	// 具名的期望變更（主控 CTRL1015 12-04 裁定；依據同 E-ARCHIVED）：G-ARCHIVED、G-ALREADY 原本斷言 HTTP 500（0|…）、不 ACK。
	// 查單核實、記錄與訂單備註落盤（recorded）後回 1|OK，綠界不再重送；沒有已付款轉移不變。
	foreach ( [ 'archived_success' => 'G-ARCHIVED', 'paid_state_other_trade' => 'G-ALREADY' ] as $scenario => $label ) {
		$res = $run( $scenario );
		$assert( $ack( $res ) && [] === $res['paid_ok'] && 1 === $late_count( $res ) && 1 === count( $res['query'] ), $label . ' ReturnURL: verified payment not applied to this order, record and order note persisted → 1|OK (named change: CTRL1015 12-04 ruling)', [ $res['stdout'], $res['status'], $res['late'], $res['query'], substr( $res['stderr'], 0, 300 ) ] );
	}
	$res = $run( 'normal' );
	$assert( $ack( $res ) && 1 === count( $res['paid_ok'] ) && [ 'processing' ] === $res['order'], 'G-K-NORMAL ReturnURL verified payment → 1|OK, one paid transition', [ $res['stdout'], $res['status'], $res['paid_ok'], substr( $res['stderr'], 0, 300 ) ] );
	foreach ( [ 'same_payment_old_core' => 'G-K-SAME', 'race_same_payment' => 'G-K-RACE', 'race_cron_same_payment' => 'G-K-RACE-CRON', 'closed_paid' => 'G-K-CLOSED', 'archived_failure' => 'G-K-FAILURE-1', 'failed_order_failure' => 'G-K-FAILURE-2', 'foreign_merchant_failure' => 'G-K-FAILURE-3' ] as $scenario => $label ) {
		$res = $run( $scenario );
		$assert( $ack( $res ) && [] === $res['paid_ok'], $label . ' ReturnURL → 1|OK (same payment already recorded, persisted closed-order marker, or failure direction)', [ $res['stdout'], $res['status'], $res['paid_ok'], substr( $res['stderr'], 0, 300 ) ] );
	}
	$res = $run( 'race_same_payment_card' );
	$assert( $nack( $res ) && [] === $res['vault'], 'G-K-RACE-CARD ReturnURL: same payment recorded but this payload\'s card is not vaulted → 500 (BindCardID exists only in this payload)', [ $res['stdout'], $res['status'], $res['vault'], substr( $res['stderr'], 0, 300 ) ] );
	$res = $run( 'query_timeout' );
	$assert( [ '500' ] === $res['status'] && '0|Verification Pending' === $res['stdout'] && '' === $res['stderr'], 'G-K-UNVERIFIED ReturnURL: query not confirmed → 500 0|Verification Pending (unchanged)', [ $res['stdout'], $res['status'], substr( $res['stderr'], 0, 300 ) ] );

	// ── 終審補格（J-01、J-02）───────────────────────────────────────────────────
	echo "## final-review cells (J-01, J-02)\n";
	// 具名的期望變更（終審 J-02 的兩格；主控 CTRL1015 12-04 裁定，依據：使用者 12-04 重複付款定案「訂單保留兩筆收款備註，通知
	// 店家檢查並退款，不自動退款」）：X-EDGE-UNBOUND、X-EDGE-ARCHIVED 原本斷言 unapplied。J-02 要守的「付款明細記著同一個
	// TradeNo、收據也在，也不做同一筆證明、不得稱 already_paid」照樣守；改的是後半：查單核實後留記錄＋訂單備註，回 recorded。
	// 付款明細的 TradeNo 可能是先前失敗時寫下的（J-02），訂單列又沒有 gateway_trade_no，判不出由哪一筆付清＝possible_duplicate
	// （備註寫「可能是重複付款…確認是重複付款，請到綠界後台人工退款」）。
	[ $r, $order ] = $apply( 'x_edge_unbound_failure_trade' );
	$assert( $recorded( $r, 'possible_duplicate', 'attempt_unbound' ) && 1 === count( $GLOBALS['ys_queries'] ) && [] === YSPaymentLifecycleService::$calls && 'processing' === $order->status, 'X-EDGE-UNBOUND success result that cannot bind the current attempt (dispatch closed as failed) while the detail trade number was written by the earlier failure and the order was paid by another path → queried, recorded as possible_duplicate, never already_paid (named change: CTRL1015 12-04 ruling)', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	[ $r, $order ] = $apply( 'x_edge_archived_sticky_trade' );
	$assert( $recorded( $r, 'possible_duplicate', 'archived_attempt' ) && 1 === count( $GLOBALS['ys_queries'] ) && [] === YSPaymentLifecycleService::$calls && 'shipped' === $order->status, 'X-EDGE-ARCHIVED success result for an archived attempt whose trade number is still in the detail root while a later attempt paid the order → queried, recorded as possible_duplicate, never already_paid (named change: CTRL1015 12-04 ruling)', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	// 具名的期望變更（主控 CTRL1015 12-04 裁定；依據同上）：下面四格原本斷言 unapplied。同一筆證明照樣不成立（不得稱
	// already_paid）；查單已核實，改成留記錄＋訂單備註、回 recorded。訂單列有值只看訂單列（X-COL-PRECEDENCE：別筆＝duplicate）；
	// 訂單列沒有值時付款明細都沒有、或有一個是這一筆＝判不出（possible_duplicate）。
	[ $r, $order ] = $apply( 'x_col_other_detail_this' );
	$assert( $recorded( $r, 'duplicate', 'current_attempt' ), 'X-COL-PRECEDENCE order row carries another TradeNo while the detail carries this one → recorded as duplicate (the row column wins), never already_paid (named change: CTRL1015 12-04 ruling)', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	[ $r, $order ] = $apply( 'x_detail_empty' );
	$assert( $recorded( $r, 'possible_duplicate', 'current_attempt' ), 'X-DETAIL-EMPTY paid order with no gateway_trade_no column and no trade number in the detail (receipt present) → recorded as possible_duplicate, never already_paid (named change: CTRL1015 12-04 ruling)', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	[ $r, $order ] = $apply( 'x_detail_split_gw_other' );
	$assert( $recorded( $r, 'possible_duplicate', 'current_attempt' ), 'X-DETAIL-SPLIT-1 detail gateway_trade_no is another trade, trade_no is this one → recorded as possible_duplicate, never already_paid (named change: CTRL1015 12-04 ruling)', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	[ $r, $order ] = $apply( 'x_detail_split_trade_other' );
	$assert( $recorded( $r, 'possible_duplicate', 'current_attempt' ), 'X-DETAIL-SPLIT-2 detail trade_no is another trade, gateway_trade_no is this one → recorded as possible_duplicate, never already_paid (named change: CTRL1015 12-04 ruling)', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	[ $r, $order ] = $apply( 'x_no_trade_status_archived' );
	// 具名的期望變更（主控 CTRL1015 12-04 裁定；依據同上）：原本斷言 unapplied。這格守的是「沒帶 TradeStatus 也算回報已付款」：
	// 算的話走已歸檔的記錄路徑（查單一次、recorded），不算的話會是 rejected、不查單。
	$assert( $recorded( $r, 'open_order', 'archived_attempt' ) && 1 === count( $GLOBALS['ys_queries'] ), 'X-NO-TRADESTATUS success result without TradeStatus for an archived attempt → still a paid report: queried and recorded, not rejected (named change: CTRL1015 12-04 ruling)', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	[ $r, $order ] = $apply( 'x_pending_status' );
	$assert( 'pending' === $r['status'] && false === $r['retryable'] && [] === YSPaymentLifecycleService::$calls, 'X-PENDING RtnCode 1 with TradeStatus 0 → pending, no lifecycle call', [ $r ] );
	[ $r, $order ] = $apply( 'x_receipt_other_target' );
	// 具名的期望變更（主控 CTRL1015 12-05 裁定 R5-1，依據同 E-ALREADY-2）：原本斷言 unapplied。這格守的「target 不是 processing 的收據不算
	// 本筆收據」照樣守：算的話會當重送、不查單回 already_paid。不算＝先查單，付款明細證明不了同一筆＝possible_duplicate，回 recorded。
	$assert( $recorded( $r, 'possible_duplicate', 'current_attempt' ) && 1 === count( $GLOBALS['ys_queries'] ), 'X-RECEIPT-TARGET receipt row exists but its target is not processing → not this payment\'s receipt: queried, recorded as possible_duplicate, never already_paid (named change: CTRL1015 12-05 R5-1)', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	[ $r, $order ] = $apply( 'x_guest_card_race' );
	$assert( 'already_paid' === $r['status'] && 'skipped' === $r['vault'], 'X-GUEST-CARD same payment already recorded, payload carries a card but the order has no customer → already_paid, vault skipped (may ACK)', [ $r ] );

	// 每請求快取模型：呼叫端手上的物件是 CAS 前讀到的（待付款），另一個行程把同一筆付款寫進資料庫。
	$order = $reset( 'paid', 'pending' );
	YSOrder::$model_cache = true;
	$stale = YSOrder::find( 42 );
	YSPaymentLifecycleService::$before_paid = static function () use ( $order, $settle_same ): void {
		$settle_same( $order, 'processing' );
		EcpayPaymentAttempt::$rotate_at_cas = true;
	};
	$r = EcpgSettlement::apply( $stale, $success(), 'ecpg_return', $IDENTITY );
	$assert( 'already_paid' === $r['status'] && 'pending' === $stale->status && 'processing' === $order->status, 'X-FRESH-REREAD stale caller object (pending) + another process recorded this payment (core says stale) → proof re-reads past the request cache → already_paid', [ $r, $stale->status, $order->status ] );

	$order = $reset( 'paid', 'pending' );
	YSOrder::$model_cache = true;
	$stale = YSOrder::find( 42 );
	YSPaymentLifecycleService::$before_paid = static function () use ( $order, $settle_same ): void {
		$settle_same( $order, 'processing' );
	};
	$r = EcpgSettlement::apply( $stale, $success(), 'ecpg_return', $IDENTITY );
	$assert( 'already_paid' === $r['status'] && 'pending' === $stale->status, 'X-FROM-CORE stale caller object (pending) + core refuses by status with from=processing → uses the core-reported state, proof holds → already_paid', [ $r, $stale->status ] );

	$res = $run( 'x_no_trade_status_foreign' );
	$assert( $nack( $res ), 'X-G-NO-TRADESTATUS-FOREIGN ReturnURL → HTTP 500 with a 0| body, never 1|OK', [ $res['stdout'], $res['status'], substr( $res['stderr'], 0, 300 ) ] );
	// 具名的期望變更（主控 CTRL1015 12-04 裁定；依據同 E-ARCHIVED）：下面三格原本斷言 HTTP 500（0|…）。查單核實、記錄與訂單備註
	// 落盤後回 1|OK；沒有已付款轉移不變。
	foreach ( [ 'x_no_trade_status_archived' => 'X-G-NO-TRADESTATUS-ARCHIVED', 'x_col_other_detail_this' => 'X-G-COL-PRECEDENCE', 'x_detail_empty' => 'X-G-DETAIL-EMPTY' ] as $scenario => $label ) {
		$res = $run( $scenario );
		$assert( $ack( $res ) && [] === $res['paid_ok'] && 1 === $late_count( $res ), $label . ' ReturnURL → record and order note persisted, 1|OK (named change: CTRL1015 12-04 ruling)', [ $res['stdout'], $res['status'], $res['late'], substr( $res['stderr'], 0, 300 ) ] );
	}
	// 具名的期望變更（終審 J-02 的兩格；主控 CTRL1015 12-04 裁定，依據同 X-EDGE-UNBOUND）：原本斷言 HTTP 500（0|…）。查單核實、
	// 記錄與訂單備註落盤後回 1|OK；沒有已付款轉移、不稱 already_paid 不變。
	foreach ( [ 'x_edge_unbound_failure_trade' => 'X-G-EDGE-UNBOUND', 'x_edge_archived_sticky_trade' => 'X-G-EDGE-ARCHIVED' ] as $scenario => $label ) {
		$res = $run( $scenario );
		$assert( $ack( $res ) && [] === $res['paid_ok'] && 1 === $late_count( $res ) && 1 === count( $res['query'] ), $label . ' ReturnURL → queried, record and order note persisted, 1|OK (named change: CTRL1015 12-04 ruling)', [ $res['stdout'], $res['status'], $res['late'], $res['query'], substr( $res['stderr'], 0, 300 ) ] );
	}
	$res = $run( 'x_pending_status' );
	$assert( $ack( $res ) && [] === $res['paid_ok'], 'X-G-PENDING ReturnURL: RtnCode 1 with TradeStatus 0 → 1|OK (pending is not a payment report)', [ $res['stdout'], $res['status'], substr( $res['stderr'], 0, 300 ) ] );
	$res = $run( 'x_guest_card_race' );
	$assert( $ack( $res ), 'X-G-GUEST-CARD ReturnURL: same payment recorded, guest order with a card in the payload → 1|OK', [ $res['stdout'], $res['status'], substr( $res['stderr'], 0, 300 ) ] );

	// ── 主控 CTRL1015 12-04 裁定：站內付已歸檔／重複付款（使用者 12-04 重複付款定案；做法比照 AIO 的 J-04(2)）──────────
	echo "## CTRL1015 12-04 ruling cells (archived / duplicate payments)\n";
	$all_logs = [];
	$crit_text = static fn (): string => (string) ( $criticals()[0][1] ?? '' );

	[ $r, $order ] = $apply( 'archived_paid_other' );
	$assert( $recorded( $r, 'duplicate', 'archived_attempt' ) && 1 === count( $GLOBALS['ys_queries'] ) && [] === YSPaymentLifecycleService::$calls && 'shipped' === $order->status && str_contains( $crit_text(), '重複付款' ), 'L-ARCHIVED-DUP archived attempt paid late, order already paid by another TradeNo → queried, recorded as duplicate with the refund note, CRITICAL says duplicate payment, order untouched', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_paid_same' );
	// 具名的期望變更（主控 CTRL1015 12-05 裁定 R5-1）：原本斷言 unapplied、不查單、什麼都不寫。訂單列記的就是這一筆也不准直接當重送：
	// 先查單，付款明細證明不了同一筆＝possible_duplicate（記錄＋備註＋CRITICAL），回 recorded。J-02 的「已歸檔不用收據做同一筆證明」
	// 照守（收據在也不算）。證明成立的對照格見 R1-ARCHIVED-SAME。
	$assert( $recorded( $r, 'possible_duplicate', 'archived_attempt' ) && 1 === count( $GLOBALS['ys_queries'] ) && [] === YSPaymentLifecycleService::$calls && 'shipped' === $order->status, 'L-ARCHIVED-SAME archived attempt whose TradeNo is the one on the order row (receipt present) → queried; the detail cannot prove the same payment → recorded as possible_duplicate (named change: CTRL1015 12-05 R5-1)', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_closed' );
	$marker = OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? null;
	$facts  = YSPaymentSettlementPolicy::$notified[0][3] ?? [];
	$assert( 'paid_after_close' === $r['status'] && false === $r['retryable'] && 1 === count( $GLOBALS['ys_queries'] ) && [] === YSPaymentLifecycleService::$calls && 1 === count( YSPaymentSettlementPolicy::$notified ) && 42 === ( YSPaymentSettlementPolicy::$notified[0][0] ?? null ) && 'payment' === ( YSPaymentSettlementPolicy::$notified[0][1] ?? null ) && V078_TRADE_NO === ( YSPaymentSettlementPolicy::$notified[0][2] ?? null ) && V078_MTN === ( $facts['mer_trade_no'] ?? null ) && '1290' === ( $facts['paid_amount'] ?? null ) && is_array( $marker ) && 1 === count( $marker ) && V078_TRADE_NO === ( $marker[0]['trade_no'] ?? null ) && null === $late_of() && 'cancelled' === $order->status, 'L-ARCHIVED-CLOSED archived attempt paid late on a cancelled order → queried, handed to the core closed-order notice (store notice + order note), marker persisted → paid_after_close', [ $r, YSPaymentSettlementPolicy::$notified, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_other_status' );
	$assert( $recorded( $r, 'unattributed', 'archived_attempt' ) && 'v078_odd' === $order->status, 'L-ARCHIVED-ODD archived attempt paid late on an order in a status that is neither open, paid nor closed → recorded as unattributed (no refund instruction)', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_new_amount' );
	$assert( $recorded( $r, 'open_order', 'archived_attempt' ) && V078_MTN === ( $GLOBALS['ys_queries'][0]['data']['MerchantTradeNo'] ?? null ), 'L-ARCHIVED-AMOUNT the current attempt now charges 1500, the archived one charged 1290 → the query is checked against the archived attempt\'s amount (the callback\'s, matched by historical_callback_matches), recorded', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_timeout' );
	$assert( 'unverified' === $r['status'] && true === $r['retryable'] && 1 === count( $GLOBALS['ys_queries'] ) && null === $late_of() && null === $notes_of() && [] === YSPaymentSettlementPolicy::$with_note_calls, 'L-ARCHIVED-UNVERIFIED archived attempt + query timed out → unverified (retryable), nothing written', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_query_amount' );
	$assert( $not_applied( $r ) && 1 === count( $GLOBALS['ys_queries'] ) && null === $late_of() && null === $notes_of(), 'L-ARCHIVED-MISMATCH archived attempt + query amount differs → unapplied (retryable), nothing written', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_unreadable' );
	$assert( 'persist_failed' === $r['status'] && true === $r['retryable'] && [ 'k' => [ 'trade_no' => V078_OTHER_TRADE_NO ] ] === $late_of() && null === $notes_of() && 1 === count( $criticals() ), 'L-ARCHIVED-UNREADABLE the record field is not a list → not overwritten, no order note, persist_failed (retryable)', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_status_moves' );
	$assert( 'persist_failed' === $r['status'] && true === $r['retryable'] && null === $late_of() && null === $notes_of() && 'processing' === $order->status, 'L-ARCHIVED-CAS the order moved to processing while we queried → the write pinned to pending loses the order-status CAS, nothing written, persist_failed (retryable)', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$assert( [] === $late_actions(), 'L-HOOK-FAILED-CAS order status changed before the write, no late-success action', $late_actions() );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_replay' );
	$assert( 'recorded' === $r['status'] && false === $r['retryable'] && [] === $GLOBALS['ys_queries'] && 1 === count( (array) $late_of() ) && null === $notes_of() && [] === $criticals(), 'L-ARCHIVED-REPLAY the same archived payment already recorded → recorded again without a query, no second note, no CRITICAL', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$assert( [] === $late_actions(), 'L-HOOK-LEGACY-REPLAY existing record without the new fields has no late-success action', $late_actions() );
	$keep_logs();

	$received_at = time();
	[ $r, $order ] = $apply( 'archived_success' );
	$r2 = EcpgSettlement::apply( $order, $success(), 'ecpg_return', $IDENTITY );
	$assert( 'recorded' === $r['status'] && 'recorded' === $r2['status'] && 1 === count( $GLOBALS['ys_queries'] ) && 1 === count( (array) $late_of() ) && 1 === count( (array) $notes_of() ), 'L-ARCHIVED-TWICE the same archived payment applied twice → one query, one record, one order note', [ $r, $r2, OrderPaymentDetail::$details[42] ?? null ] );
	$entry = $late_of()[0] ?? [];
	$assert( V078_MTN === ( $entry['mer_trade_no'] ?? null ), 'L-HOOK-MER-TRADE-NO record keeps the provider merchant order number', $entry );
	$detected_at = $entry['detected_at'] ?? null;
	$assert( is_int( $detected_at ) && $received_at <= $detected_at && $detected_at <= time(), 'L-HOOK-DETECTED-AT record keeps the notification time', $entry );
	$assert( [ [ 'args' => [ 42 ], 'records' => $late_of(), 'notes' => $notes_of() ] ] === $late_actions(), 'L-HOOK-AFTER-CAS-ONCE the listener sees the saved record and note once across both deliveries', $late_actions() );
	$keep_logs();

	[ $r, $order ] = $apply( 'late_success_cas_retry_other' );
	$assert( 'recorded' === $r['status'] && 'other writer' === ( OrderPaymentDetail::$details[42]['v081_concurrent'] ?? null ) && [ [ 'args' => [ 42 ], 'records' => $late_of(), 'notes' => $notes_of() ] ] === $late_actions(), 'L-HOOK-CAS-RETRY losing one attempt still notifies once after the winning write', [ $r, $late_actions() ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'late_success_cas_retry_seen' );
	$assert( 'already_paid' === $r['status'] && 'ecpg_result' === ( $late_of()[0]['source'] ?? null ) && 1 === count( (array) $late_of() ) && [] === $late_actions(), 'L-HOOK-CAS-RETRY-SEEN another writer saved the record before our retry, no late-success action', [ $r, $late_actions() ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_no_trade' );
	$assert( $not_applied( $r ) && [] === $GLOBALS['ys_queries'] && null === $late_of(), 'L-ARCHIVED-NO-TRADE archived attempt without TradeNo → unapplied, no query, nothing written', [ $r ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_success', 'ecpg_confirm' );
	$assert( $not_applied( $r ) && [] === $GLOBALS['ys_queries'] && null === $late_of(), 'L-ARCHIVED-CONFIRM our own TLS response (confirm, never queried) for an archived attempt → unapplied, nothing written (ReturnURL records it)', [ $r ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_success', 'ecpg_result' );
	$assert( $recorded( $r, 'open_order', 'archived_attempt' ) && 1 === count( $GLOBALS['ys_queries'] ) && 'ecpg_result' === ( $late_of()[0]['source'] ?? null ), 'L-ARCHIVED-RESULT OrderResultURL is also queried → recorded with source ecpg_result', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'unbound_paid_other' );
	$assert( $recorded( $r, 'duplicate', 'attempt_unbound' ) && 1 === count( $GLOBALS['ys_queries'] ) && [] === YSPaymentLifecycleService::$calls && 'shipped' === $order->status, 'L-UNBOUND-DUP dispatch closed as failed, order already paid by another TradeNo → queried, recorded as duplicate, no lifecycle call', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'unbound_paid_same' );
	// 具名的期望變更（主控 CTRL1015 12-05 裁定 R5-1，依據同 L-ARCHIVED-SAME）：原本斷言 unapplied、不查單、什麼都不寫。改成先查單，證明
	// 不了同一筆＝possible_duplicate，回 recorded。證明成立的對照格見 R1-UNBOUND-SAME。
	$assert( $recorded( $r, 'possible_duplicate', 'attempt_unbound' ) && 1 === count( $GLOBALS['ys_queries'] ) && [] === YSPaymentLifecycleService::$calls && 'shipped' === $order->status, 'L-UNBOUND-SAME dispatch closed as failed, the order row carries this TradeNo → queried; the detail cannot prove the same payment → recorded as possible_duplicate (named change: CTRL1015 12-05 R5-1)', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'duplicate_replay' );
	$assert( 'recorded' === $r['status'] && [] === $GLOBALS['ys_queries'] && [] === YSPaymentLifecycleService::$calls && 1 === count( (array) $late_of() ) && null === $notes_of() && [] === $criticals(), 'L-DUP-REPLAY a duplicate payment already recorded → recorded without a query or a lifecycle call, no second note', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'paid_state_other_trade' );
	$r2 = EcpgSettlement::apply( $order, $success(), 'ecpg_return', $IDENTITY );
	$assert( 'recorded' === $r['status'] && 'recorded' === $r2['status'] && 1 === count( $GLOBALS['ys_queries'] ) && 1 === count( YSPaymentLifecycleService::$calls ) && 1 === count( (array) $late_of() ) && 1 === count( (array) $notes_of() ), 'L-DUP-TWICE the same duplicate applied twice → the replay is short-circuited before the query, one record, one order note', [ $r, $r2, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'duplicate_replay', 'ecpg_confirm' );
	$assert( $not_applied( $r ) && [] === $GLOBALS['ys_queries'], 'L-DUP-REPLAY-CONFIRM our own TLS response for a trade already recorded → no replay short-circuit for a never-queried source: core refuses, unapplied as before', [ $r, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'unbound_paid_other', 'ecpg_confirm' );
	$assert( $not_applied( $r ) && [] === $GLOBALS['ys_queries'] && null === $late_of(), 'L-UNBOUND-CONFIRM our own TLS response, dispatch closed as failed, order paid by another TradeNo → never queried, nothing written, unapplied', [ $r ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'failure_race_other' );
	$assert( $recorded( $r, 'duplicate', 'current_attempt' ) && 1 === count( $GLOBALS['ys_queries'] ) && 0 === YSPaymentLifecycleService::successes( 'failed' ) && 'shipped' === $order->status, 'L-FAILURE-RACE-DUP failure callback, query paid, another payment settled the order just before our CAS → the query verified this payment, recorded as duplicate, never failed', [ $r, YSPaymentLifecycleService::$calls, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_closed_replay' );
	$assert( 'paid_after_close' === $r['status'] && [] === $GLOBALS['ys_queries'] && [] === YSPaymentSettlementPolicy::$notified && [] === $criticals(), 'L-ARCHIVED-CLOSED-REPLAY archived payment on a closed order whose marker is already saved → paid_after_close without a query or a second core notice', [ $r, YSPaymentSettlementPolicy::$notified ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_refunded' );
	// 具名的期望變更（主控 CTRL1015 12-05 第六顆裁定 2／3）：原本斷言 CRITICAL 寫重複付款。已退款但訂單列沒有記另一筆成功付款，
	// 判不出退掉的是不是這一筆，不算確定重複；CRITICAL 照同一個判準不寫重複付款。核心通知、記號照舊。
	$assert( 'paid_after_close' === $r['status'] && 1 === count( YSPaymentSettlementPolicy::$notified ) && 1 === count( $criticals() ) && ! str_contains( $crit_text(), '重複付款' ) && 'refunded' === $order->status, 'L-ARCHIVED-REFUNDED archived payment on a refunded order without a recorded other payment → core notice, marker, CRITICAL does not say duplicate (named change: CTRL1015 12-05 ruling 2/3)', [ $r, YSLogger::$entries ] );
	$keep_logs();

	[ $r, $order ] = $apply( 'archived_concurrent' );
	$late = $late_of();
	$assert( 'recorded' === $r['status'] && is_array( $late ) && 1 === count( $late ) && 'ecpg_result' === ( $late[0]['source'] ?? null ) && null === $notes_of() && [] === YSPaymentSettlementPolicy::$with_note_calls, 'L-ARCHIVED-CONCURRENT another process recorded the same payment while we queried → inside the CAS the record is seen, no second entry, no second note', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();

	// 每請求快取模型：呼叫端手上的物件是已付款（processing、訂單列別筆），資料庫裡的訂單已經退款；核心回非陣列。
	$order = $reset( 'paid', 'processing' );
	$order->gateway_trade_no = V078_OTHER_TRADE_NO;
	YSOrder::$model_cache = true;
	$stale = YSOrder::find( 42 );
	$order->status = 'refunded';
	YSPaymentLifecycleService::$paid_shape = 'nonarray';
	$r = EcpgSettlement::apply( $stale, $success(), 'ecpg_return', $IDENTITY );
	$assert( $not_applied( $r ) && null === $late_of() && 'refunded' === $order->status, 'L-REREAD-NOT-PAID the re-read order is no longer paid (refunded) → no duplicate record pinned to a stale state, unapplied', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();

	$log_text = json_encode( $all_logs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	$leaks    = [];
	foreach ( [ V078_KEY, V078_IV, V078_BIND_CARD_ID, '431195', '9876', 'Card6No', 'Card4No', 'BindCardID', '777777' ] as $secret ) {
		if ( str_contains( (string) $log_text, $secret ) ) {
			$leaks[] = $secret;
		}
	}
	$assert( [] !== $all_logs && [] === $leaks, 'L-F2 logs written by the ruling cells carry no HashKey, HashIV, card digits, auth code or BindCardID', $leaks );

	foreach ( [ 'archived_paid_other' => 'L-G-ARCHIVED-DUP', 'archived_closed' => 'L-G-ARCHIVED-CLOSED', 'unbound_paid_other' => 'L-G-UNBOUND-DUP', 'duplicate_replay' => 'L-G-DUP-REPLAY' ] as $scenario => $label ) {
		$res = $run( $scenario );
		$assert( $ack( $res ) && [] === $res['paid_ok'], $label . ' ReturnURL → 1|OK (record, order note or closed-order marker persisted, or already recorded)', [ $res['stdout'], $res['status'], $res['late'], substr( $res['stderr'], 0, 300 ) ] );
	}
	// 第三欄：子程序結束時 ecpay_ecpg_late_paid 的筆數（讀不懂的那格是夾具原本放的那一個鍵，沒被覆寫）。
	foreach ( [
		'archived_timeout'      => [ 'L-G-ARCHIVED-UNVERIFIED', '0|Verification Pending', 0 ],
		'archived_query_amount' => [ 'L-G-ARCHIVED-MISMATCH', '0|Payment Not Applied', 0 ],
		'archived_unreadable'   => [ 'L-G-ARCHIVED-UNREADABLE', '0|Persist Failed', 1 ],
		'archived_status_moves' => [ 'L-G-ARCHIVED-CAS', '0|Persist Failed', 0 ],
	] as $scenario => [ $label, $body, $late_expected ] ) {
		$res = $run( $scenario );
		$assert( $nack( $res ) && $body === $res['stdout'] && $late_expected === $late_count( $res ), $label . ' ReturnURL → HTTP 500 ' . $body . ', nothing recorded', [ $res['stdout'], $res['status'], $res['late'], substr( $res['stderr'], 0, 300 ) ] );
	}
	// 具名的期望變更（主控 CTRL1015 12-05 裁定 R5-1，依據同 L-ARCHIVED-SAME）：L-G-ARCHIVED-SAME 原本在上面的清單（HTTP 500
	// 0|Payment Not Applied、沒有記錄）。查單後記錄與備註落盤（possible_duplicate）才回 1|OK；沒有已付款轉移不變。
	$res = $run( 'archived_paid_same' );
	$assert( $ack( $res ) && [] === $res['paid_ok'] && 1 === $late_count( $res ) && 1 === count( $res['query'] ), 'L-G-ARCHIVED-SAME ReturnURL → queried, possible_duplicate record and order note persisted, 1|OK (named change: CTRL1015 12-05 R5-1)', [ $res['stdout'], $res['status'], $res['late'], $res['query'], substr( $res['stderr'], 0, 300 ) ] );

	// ── 主控 CTRL1015 12-05 裁定 R5（CTRL1015-ADDON-ECPAY-ECPG-NOTIFY-J-FIX-R5-1205）────────────────────────────
	echo "## CTRL1015 12-05 R5 cells\n";
	$all_logs = [];
	/**
	 * R5-1 同一筆證明成立的共同期望：already_paid、不可重送、不存卡、沒有新的已付款轉移；ecpay_ecpg_late_paid 剛好一筆 same_payment
	 * （這個 TradeNo、查單金額 1290、$attempt）；沒有訂單備註、沒有呼叫 with_note()、沒有 CRITICAL。
	 */
	$same_payment = static function ( array $r, string $attempt ) use ( $criticals, $late_of, $notes_of ): bool {
		$late = $late_of();
		return 'already_paid' === ( $r['status'] ?? '' )
			&& false === ( $r['retryable'] ?? null )
			&& 'skipped' === ( $r['vault'] ?? '' )
			&& 0 === YSPaymentLifecycleService::successes( 'paid' )
			&& [] === YSCreditCard::$created
			&& is_array( $late ) && 1 === count( $late )
			&& V078_TRADE_NO === ( $late[0]['trade_no'] ?? null )
			&& 1290 === ( $late[0]['amount'] ?? null )
			&& 'same_payment' === ( $late[0]['kind'] ?? null )
			&& $attempt === ( $late[0]['attempt'] ?? null )
			&& null === $notes_of()
			&& [] === YSPaymentSettlementPolicy::$with_note_calls
			&& [] === $criticals();
	};
	/**
	 * R5-3 已結束訂單外掛備註的共同期望：剛好一則 warning 備註（同一次寫入，經 with_note()），寫明綠界訂單編號、交易編號、金額、
	 * 不會自動退款；確定重複付款時寫「重複付款，請到綠界後台人工退款」與付清訂單的那一筆交易編號，否則寫「請到綠界後台核對並人工處理」。
	 */
	$closed_note = static function ( bool $certain, string $paid_by = '' ) use ( $notes_of ): bool {
		$notes = $notes_of();
		$note  = is_array( $notes ) ? (string) ( $notes[0]['note'] ?? '' ) : '';
		return is_array( $notes ) && 1 === count( $notes )
			&& 'warning' === ( $notes[0]['type'] ?? null )
			&& 1 === count( YSPaymentSettlementPolicy::$with_note_calls )
			&& str_contains( $note, V078_MTN ) && str_contains( $note, V078_TRADE_NO ) && str_contains( $note, '1290' )
			&& str_contains( $note, '不會自動退款' )
			&& $certain === str_contains( $note, '重複付款，請到綠界後台人工退款' )
			&& ( ! $certain || ( '' !== $paid_by && str_contains( $note, $paid_by ) ) )
			&& $certain !== str_contains( $note, '請到綠界後台核對並人工處理' );
	};
	$crit_text = static fn (): string => (string) ( $criticals()[0][1] ?? '' );

	// R5-1：訂單已付款、訂單列記的就是這一筆
	[ $r, $order ] = $apply( 'r1_archived_same' );
	$assert( $same_payment( $r, 'archived_attempt' ) && 1 === count( $GLOBALS['ys_queries'] ) && [] === YSPaymentLifecycleService::$calls && 'shipped' === $order->status, 'R1-ARCHIVED-SAME archived attempt, order row = this TradeNo, detail records this TradeNo and paid_amount 1290 (int) → queried, same_payment recorded without a note, already_paid', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r1_unbound_same' );
	$assert( $same_payment( $r, 'attempt_unbound' ) && 1 === count( $GLOBALS['ys_queries'] ) && [] === YSPaymentLifecycleService::$calls, 'R1-UNBOUND-SAME dispatch closed as failed, order row = this TradeNo, detail paid_amount "1290.00" (string) → queried, same_payment, already_paid', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r1_core_same' );
	$assert( $same_payment( $r, 'current_attempt' ) && 1 === count( $GLOBALS['ys_queries'] ) && 1 === count( YSPaymentLifecycleService::$calls ) && 'shipped' === $order->status, 'R1-CORE-SAME core refuses by status, no paid receipt, detail records this TradeNo and paid_amount 1290.0 (float) → queried before the core call, same_payment, already_paid', [ $r, YSPaymentLifecycleService::$calls, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();
	foreach ( [
		'r1_core_amount_diff'    => 'R1-AMOUNT-DIFF detail paid_amount 990 differs from the queried 1290',
		'r1_core_trade_diff'     => 'R1-TRADE-DIFF detail trade_no is another trade (gateway_trade_no is this one)',
		'r1_core_no_paid_amount' => 'R1-NO-PAID-AMOUNT detail records this TradeNo but no paid_amount',
		'r1_core_bad_amount'     => 'R1-BAD-AMOUNT detail paid_amount is not numeric',
	] as $scenario => $label ) {
		[ $r, $order ] = $apply( $scenario );
		$assert( $recorded( $r, 'possible_duplicate', 'current_attempt' ) && 1 === count( $GLOBALS['ys_queries'] ), $label . ' → the same payment is not proven: recorded as possible_duplicate with the order note, never already_paid', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
		$keep_logs();
	}
	[ $r, $order ] = $apply( 'r1_core_timeout' );
	$assert( 'unverified' === $r['status'] && true === $r['retryable'] && [] === YSPaymentLifecycleService::$calls && null === $late_of() && null === $notes_of(), 'R1-CORE-UNVERIFIED proof-ready detail but the query timed out → unverified (retryable) before any core call, nothing written', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r1_archived_timeout' );
	$assert( 'unverified' === $r['status'] && true === $r['retryable'] && 1 === count( $GLOBALS['ys_queries'] ) && null === $late_of() && null === $notes_of(), 'R1-ARCHIVED-UNVERIFIED archived, proof-ready detail, query timed out → unverified, nothing written', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r1_core_query_amount' );
	$assert( $not_applied( $r ) && [] === YSPaymentLifecycleService::$calls && null === $late_of() && null === $notes_of(), 'R1-CORE-MISMATCH proof-ready detail but the query amount differs → unapplied (retryable), nothing written', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r1_archived_replay' );
	$assert( 'already_paid' === $r['status'] && false === $r['retryable'] && [] === $GLOBALS['ys_queries'] && 1 === count( (array) $late_of() ) && null === $notes_of() && [] === $criticals(), 'R1-ARCHIVED-REPLAY the same payment already recorded as same_payment → already_paid without a query, nothing new written', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r1_core_replay' );
	$assert( 'already_paid' === $r['status'] && false === $r['retryable'] && [] === $GLOBALS['ys_queries'] && [] === YSPaymentLifecycleService::$calls && 1 === count( (array) $late_of() ) && null === $notes_of() && [] === $criticals(), 'R1-CORE-REPLAY current attempt, the same payment already recorded as same_payment → already_paid without a query or a core call', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r1_core_same' );
	$r2 = EcpgSettlement::apply( $order, $success(), 'ecpg_result', $IDENTITY );
	$assert( 'already_paid' === $r['status'] && 'already_paid' === $r2['status'] && 1 === count( $GLOBALS['ys_queries'] ) && 1 === count( YSPaymentLifecycleService::$calls ) && 1 === count( (array) $late_of() ) && null === $notes_of() && [] === $criticals(), 'R1-TWICE the same payment applied twice → one query, one core call, one same_payment record, no note', [ $r, $r2, OrderPaymentDetail::$details[42] ?? null ] );
	$assert( [ [ 'args' => [ 42 ], 'records' => $late_of(), 'notes' => null ] ] === $late_actions(), 'R1-HOOK-SAME-PAYMENT records the action once even when the original payment is proven', $late_actions() );
	$keep_logs();
	[ $r, $order ] = $apply( 'r1_archived_cas' );
	$assert( 'persist_failed' === $r['status'] && true === $r['retryable'] && null === $late_of() && null === $notes_of() && 1 === count( $criticals() ) && 'completed' === $order->status, 'R1-ARCHIVED-CAS the order moved from shipped to completed while we queried → the write pinned to shipped loses the CAS, nothing written, persist_failed', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r1_archived_concurrent' );
	$late = $late_of();
	$assert( 'already_paid' === $r['status'] && is_array( $late ) && 1 === count( $late ) && 'ecpg_result' === ( $late[0]['source'] ?? null ) && null === $notes_of() && [] === $criticals(), 'R1-CONCURRENT-SAME another process recorded this payment as same_payment while we queried → inside the CAS the record is seen, already_paid, no second entry', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r1_core_concurrent_dup' );
	$late = $late_of();
	$assert( 'recorded' === $r['status'] && is_array( $late ) && 1 === count( $late ) && 'possible_duplicate' === ( $late[0]['kind'] ?? null ) && 'ecpg_result' === ( $late[0]['source'] ?? null ) && null === $notes_of() && [] === YSPaymentSettlementPolicy::$with_note_calls, 'R1-CONCURRENT-DUP another process recorded this payment as possible_duplicate while we queried → follows that record (recorded), no second entry, no second note', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r1_core_card' );
	$warnings = array_values( array_filter( YSLogger::$entries, static fn ( array $e ): bool => 'warning' === $e[0] && str_contains( $e[1], '卡片庫' ) ) );
	$assert( $same_payment( $r, 'current_attempt' ) && 1 === count( $warnings ) && 42 === ( $warnings[0][2]['order_id'] ?? null ), 'R1-CARD payload carries a card for a member, same payment proven without a paid receipt → already_paid, card not vaulted (no receipt to hang the effect on), one warning', [ $r, YSCreditCard::$created, YSLogger::$entries ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r1_archived_card' );
	$warnings = array_values( array_filter( YSLogger::$entries, static fn ( array $e ): bool => 'warning' === $e[0] && str_contains( $e[1], '卡片庫' ) ) );
	$assert( $same_payment( $r, 'archived_attempt' ) && 1 === count( $warnings ), 'R1-ARCHIVED-CARD same on the archived path → already_paid, card not vaulted, one warning', [ $r, YSCreditCard::$created, YSLogger::$entries ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r1_core_guest_card' );
	$warnings = array_values( array_filter( YSLogger::$entries, static fn ( array $e ): bool => 'warning' === $e[0] && str_contains( $e[1], '卡片庫' ) ) );
	$assert( $same_payment( $r, 'current_attempt' ) && [] === $warnings, 'R1-GUEST-CARD same, but a guest order (no member) → already_paid, no card warning', [ $r, YSLogger::$entries ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r1_archived_same' );
	$warnings = array_values( array_filter( YSLogger::$entries, static fn ( array $e ): bool => 'warning' === $e[0] && str_contains( $e[1], '卡片庫' ) ) );
	$assert( 'already_paid' === $r['status'] && [] === $warnings, 'R1-NO-CARD payload without a card → no card warning', [ $r, YSLogger::$entries ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r1_core_same', 'ecpg_confirm' );
	$assert( $not_applied( $r ) && [] === $GLOBALS['ys_queries'] && null === $late_of(), 'R1-CONFIRM our own TLS response (never queried) with a proof-ready detail and no receipt → not treated as a replay: unapplied, nothing written', [ $r, YSLogger::$entries ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'same_payment_old_core' );
	$assert( 'already_paid' === $r['status'] && [] === $GLOBALS['ys_queries'] && null === $late_of(), 'R1-RECEIPT-NO-QUERY order row = this TradeNo and the paid receipt is present → still a replay without a query (D-0820), nothing recorded', [ $r, $GLOBALS['ys_queries'] ] );
	$keep_logs();

	// R5-2：失敗回呼、查單已付款而成功方向綁不上
	[ $r, $order ] = $apply( 'r2_timeout' );
	$assert( 'unverified' === $r['status'] && true === $r['retryable'] && [] === YSPaymentLifecycleService::$calls && 'pending' === $order->status, 'R2-UNVERIFIED failure callback, success claim unbound, query timed out → unverified (retryable), no core call, order stays pending', [ $r, YSPaymentLifecycleService::$calls ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r2_query_amount' );
	$assert( 'rejected' === $r['status'] && [] === YSPaymentLifecycleService::$calls && 'pending' === $order->status, 'R2-MISMATCH failure callback, query contradicts it (amount) → rejected as before (failure direction), no core call', [ $r, YSPaymentLifecycleService::$calls ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r2_rotate' );
	$assert( $not_applied( $r ) && 1 === count( YSPaymentLifecycleService::$calls ) && 'pending' === $order->status, 'R2-ROTATE borrowed binding, attempt rotated before the core CAS → the guard of the borrowed claim still holds the line: stale, unapplied', [ $r, YSPaymentLifecycleService::$calls, YSLogger::$entries ] );
	$keep_logs();

	// R5-3：已結束訂單的外掛備註
	[ $r, $order ] = $apply( 'closed_paid' );
	$assert( 'paid_after_close' === $r['status'] && $closed_note( false ) && ! str_contains( $crit_text(), '重複付款' ), 'R3-CLOSED-NEUTRAL failed order (no prior payment) → marker plus one plugin note with MerchantTradeNo, TradeNo and amount, no duplicate phrase', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'archived_closed' );
	$assert( 'paid_after_close' === $r['status'] && 1 === count( YSPaymentSettlementPolicy::$notified ) && $closed_note( false ), 'R3-ARCHIVED-CLOSED archived payment on a cancelled order → core notice kept, plus one plugin note (neutral)', [ $r, YSPaymentSettlementPolicy::$notified, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'archived_refunded' );
	// 具名的期望變更（主控 CTRL1015 12-05 第六顆裁定 3）：原本斷言 CRITICAL 仍寫重複付款。CRITICAL 改照備註同一個判準，不確定就不寫。
	$assert( 'paid_after_close' === $r['status'] && $closed_note( false ) && 1 === count( $criticals() ) && ! str_contains( $crit_text(), '重複付款' ), 'R3-REFUNDED-NO-COLUMN refunded order without a gateway_trade_no column → cannot tell which payment was refunded: neutral note, CRITICAL does not say duplicate (named change: CTRL1015 12-05 ruling 3)', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r3_refunded_other' );
	$assert( 'paid_after_close' === $r['status'] && $closed_note( true, V078_OTHER_TRADE_NO ) && str_contains( $crit_text(), '重複付款' ) && 'refunded' === $order->status, 'R3-REFUNDED-OTHER refunded order, row and detail record another trade → certain duplicate: the note says duplicate payment, refund manually, and names the trade that paid the order', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r3_refunded_other_archived' );
	$assert( 'paid_after_close' === $r['status'] && 1 === count( YSPaymentSettlementPolicy::$notified ) && $closed_note( true, V078_OTHER_TRADE_NO ), 'R3-REFUNDED-OTHER-ARCHIVED same on the archived path → core notice plus the certain plugin note', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();
	foreach ( [
		'r3_refunded_detail_this'  => 'R3-REFUNDED-DETAIL-THIS refunded, row is another trade but the detail records this one (it is the refunded payment arriving late)',
		'r3_refunded_detail_empty' => 'R3-REFUNDED-DETAIL-EMPTY refunded, row is another trade, the detail records no trade number',
		'r3_refunded_detail_split' => 'R3-REFUNDED-DETAIL-SPLIT refunded, row is another trade, the detail keys disagree',
		'r3_refunded_no_column'    => 'R3-REFUNDED-NO-COLUMN-DETAIL-OTHER refunded, no row value, the detail records another trade',
		'r3_cancelled_other'       => 'R3-CANCELLED-OTHER cancelled (not refunded), row and detail record another trade (may be a rejected renewal charge)',
		'r3_refunded_same_column'  => 'R3-REFUNDED-SAME-COLUMN refunded, row is this trade',
	] as $scenario => $label ) {
		[ $r, $order ] = $apply( $scenario );
		// 具名的期望變更（主控 CTRL1015 12-05 第六顆裁定 2／3）：原本斷言 CRITICAL 仍寫重複付款（備註不寫）。CRITICAL 改照備註同一個
		// 判準：已取消（不論訂單列記什麼）、已退款而判不出付清的是別筆，都不寫重複付款。
		$assert( 'paid_after_close' === $r['status'] && $closed_note( false ) && 1 === count( $criticals() ) && ! str_contains( $crit_text(), '重複付款' ), $label . ' → not certain: neutral plugin note, CRITICAL does not say duplicate either (named change: CTRL1015 12-05 ruling 2/3)', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
		$keep_logs();
	}
	[ $r, $order ] = $apply( 'archived_closed_replay' );
	$assert( 'paid_after_close' === $r['status'] && null === $notes_of() && [] === YSPaymentSettlementPolicy::$with_note_calls, 'R3-REPLAY marker already saved → no second plugin note', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'closed_paid' );
	$r2 = EcpgSettlement::apply( $order, $success(), 'ecpg_return', $IDENTITY );
	$assert( 'paid_after_close' === $r['status'] && 'paid_after_close' === $r2['status'] && 1 === count( $GLOBALS['ys_queries'] ) && 1 === count( (array) $notes_of() ), 'R3-TWICE the same closed-order payment applied twice → one query, one marker, one plugin note', [ $r, $r2, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r3_closed_concurrent' );
	$assert( 'paid_after_close' === $r['status'] && null === $notes_of() && [] === YSPaymentSettlementPolicy::$with_note_calls && 'ecpg_result' === ( OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'][0]['source'] ?? null ), 'R3-CONCURRENT another process saved the marker while we queried → inside the CAS the marker is seen, no plugin note', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r3_closed_unreadable' );
	$assert( 'persist_failed' === $r['status'] && true === $r['retryable'] && null === $notes_of() && [ 'k' => [ 'trade_no' => V078_OTHER_TRADE_NO ] ] === ( OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? null ), 'R3-UNREADABLE marker field is not a list → not overwritten, no plugin note, persist_failed', [ $r, OrderPaymentDetail::$details[42] ?? null ] );
	$keep_logs();

	// ── 主控 CTRL1015 12-05 第六顆裁定（CTRL1015 第六令）；R-F3 也看這一段的 log ─────────────────────────────
	echo "## CTRL1015 12-05 sixth-commit cells (R6)\n";
	$alerts_of   = static fn (): mixed => $GLOBALS['ys_options']['ys_cart_ecpay_paid_after_close_mail_alerts'] ?? null;
	$mail_errors = static fn (): array => array_values( array_filter( YSLogger::$entries, static fn ( array $e ): bool => 'error' === $e[0] && ! str_starts_with( $e[1], 'CRITICAL' ) && array_key_exists( 'reason', $e[2] ) ) );
	/** 店家信沒寄出時接在外掛備註最後面的說明（手寫）。 */
	$mail_note = [
		'template_missing' => '店家通知信沒有寄出：找不到「訂單結束後收到款項」信件範本，請到信件設定補上。',
		'not_notified'     => '店家通知信沒有寄出，請確認 YS CART 版本與信件設定。',
	];
	$note_texts = static fn (): array => array_map( static fn ( $n ): string => is_array( $n ) ? (string) ( $n['note'] ?? '' ) : '', is_array( $notes_of() ) ? $notes_of() : [] );
	/**
	 * 裁定 5：店家信沒寄出＝一筆 error（不是 CRITICAL、不寫重複付款、帶原因與訂單編號）。
	 * 具名的期望變更（使用者 12-10）：原本另加「後台中央提示記一筆（訂單 42＝原因）」。改成：不寫 option；外掛那一則備註（最後一則）以該原因的
	 * 說明結尾，全部備註只出現一次「店家通知信沒有寄出」；error 訊息寫已記在訂單紀錄、不提後台。
	 */
	$mail_alert = static function ( string $reason ) use ( $mail_errors, $alerts_of, $note_texts, $mail_note ): bool {
		$errors = $mail_errors();
		$texts  = $note_texts();
		$last   = (string) ( end( $texts ) ?: '' );
		return 1 === count( $errors )
			&& $reason === ( $errors[0][2]['reason'] ?? null )
			&& 42 === ( $errors[0][2]['order_id'] ?? null )
			&& str_contains( $errors[0][1], '店家通知信沒有寄出' )
			&& str_contains( $errors[0][1], '訂單紀錄' ) && ! str_contains( $errors[0][1], '後台' )
			&& ! str_contains( $errors[0][1], '重複付款' )
			&& str_ends_with( $last, $mail_note[ $reason ] )
			&& 1 === substr_count( implode( "\n", $texts ), '店家通知信沒有寄出' )
			&& null === $alerts_of();
	};
	$no_mail_alert = static fn (): bool => [] === $mail_errors() && null === $alerts_of() && ! str_contains( implode( "\n", $note_texts() ), '店家通知信沒有寄出' );
	/**
	 * 裁定 4：核心已為這一筆寫過備註＝外掛只加一則補充說明（同一筆付款，不是另一筆），補綠界訂單編號、交易編號、金額；不再寫外掛完整的
	 * 「訂單已結束後，綠界回報一筆付款成功」那一則。$core_notes＝付款明細裡核心那則備註的數量（替身寫的核心備註以「訂單狀態是「」開頭）。
	 */
	$supplement = static function ( bool $certain, int $core_notes = 1 ) use ( $notes_of ): bool {
		$notes = is_array( $notes_of() ) ? $notes_of() : [];
		$core  = array_values( array_filter( $notes, static fn ( $n ): bool => str_starts_with( (string) ( $n['note'] ?? '' ), '訂單狀態是「' ) ) );
		$mine  = array_values( array_filter( $notes, static fn ( $n ): bool => ! str_starts_with( (string) ( $n['note'] ?? '' ), '訂單狀態是「' ) ) );
		$note  = (string) ( $mine[0]['note'] ?? '' );
		return $core_notes === count( $core ) && 1 === count( $mine )
			&& 'warning' === ( $mine[0]['type'] ?? null )
			&& 1 === count( YSPaymentSettlementPolicy::$with_note_calls )
			&& str_starts_with( $note, '補充說明（同一筆付款，不是另一筆）' )
			&& str_contains( $note, V078_MTN ) && str_contains( $note, V078_TRADE_NO ) && str_contains( $note, '1290' )
			&& ! str_contains( $note, '訂單已結束後，綠界回報一筆付款成功' )
			&& $certain === str_contains( $note, '重複付款，請到綠界後台人工退款' )
			&& ( ! $certain || str_contains( $note, V078_OTHER_TRADE_NO ) );
	};

	// 裁定 4：核心已寫備註（現金道：事實＋備註＋認領）
	[ $r, $order ] = $apply( 'r6_claim_archived' );
	$assert( 'paid_after_close' === $r['status'] && false === $r['retryable'] && 1 === count( YSPaymentSettlementPolicy::$notified ) && $supplement( false ) && $no_mail_alert() && 1 === count( $criticals() ) && ! str_contains( $crit_text(), '重複付款' ), 'R6-NOTED-ARCHIVED archived payment on a cancelled order, core wrote its note and claimed the mail → one core note plus one plugin supplement (same payment, not another), no mail line, neutral CRITICAL', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r6_claim_lifecycle' );
	$assert( 'paid_after_close' === $r['status'] && 1 === count( YSPaymentSettlementPolicy::$notified ) && 1 === count( YSPaymentLifecycleService::$calls ) && $supplement( false ) && $no_mail_alert() && ! str_contains( $crit_text(), '重複付款' ) && 'cancelled' === $order->status, 'R6-NOTED-LIFECYCLE core refuses the cancelled order and notifies itself → plugin writes the supplement only, no mail line; cancelled with another row trade is not a certain duplicate', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();
	foreach ( [ 'r6_claim_refunded_other' => 'R6-NOTED-CERTAIN', 'r6_claim_refunded_other_archived' => 'R6-NOTED-CERTAIN-ARCHIVED' ] as $scenario => $label ) {
		[ $r, $order ] = $apply( $scenario );
		$assert( 'paid_after_close' === $r['status'] && $supplement( true ) && $no_mail_alert() && 1 === count( $criticals() ) && str_contains( $crit_text(), '重複付款' ) && 'refunded' === $order->status, $label . ' refunded order paid by another trade, core noted → the supplement carries the certain duplicate tail (names the paying trade, asks for a manual refund); CRITICAL says duplicate', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
		$keep_logs();
	}
	// 裁定 5：範本不存在（核心寫了事實與備註，沒有認領）
	foreach ( [ 'r6_template_missing' => 'R6-TEMPLATE-MISSING', 'r6_template_missing_lifecycle' => 'R6-TEMPLATE-MISSING-LIFECYCLE' ] as $scenario => $label ) {
		[ $r, $order ] = $apply( $scenario );
		$assert( 'paid_after_close' === $r['status'] && false === $r['retryable'] && 1 === count( (array) ( OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? null ) ) && $supplement( false ) && $mail_alert( 'template_missing' ) && [ 'admin_payment_received_after_close' ] === YSEmailManager::$asked, $label . ' the merchant template is missing → money facts saved, paid_after_close (ACK), supplement note ending with the template_missing mail line, one error log, no admin alert', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries, $alerts_of(), YSEmailManager::$asked ] );
		$keep_logs();
	}
	[ $r, $order ] = $apply( 'r6_fact_same_trade' );
	$assert( 'paid_after_close' === $r['status'] && $supplement( false, 0 ) && $mail_alert( 'not_notified' ), 'R6-FACT-SAME-TRADE core money fact for this TradeNo under another source key, no claim → core noted it: supplement only; mail not sent: mail line not_notified', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries, $alerts_of() ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r6_fact_key_only' );
	$assert( 'paid_after_close' === $r['status'] && $supplement( false, 0 ) && $mail_alert( 'not_notified' ), 'R6-FACT-KEY-ONLY core money fact under this payment key without a trade number → core noted it: supplement only; no claim: mail line not_notified', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r6_archived_refunded_detail_this' );
	$assert( 'paid_after_close' === $r['status'] && 1 === count( YSPaymentSettlementPolicy::$notified ) && $closed_note( false ) && 1 === count( $criticals() ) && ! str_contains( $crit_text(), '重複付款' ), 'R6-ARCHIVED-REFUNDED-DETAIL-THIS archived path, refunded, row is another trade but the detail records this one → not a certain duplicate (the ECPG row alone does not prove a payment): neutral note and CRITICAL', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r6_cas_retry_marker' );
	$assert( 'paid_after_close' === $r['status'] && false === $r['retryable'] && null === $notes_of() && $no_mail_alert() && [ 'ecpg_result' ] === array_column( (array) ( OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? [] ), 'source' ), 'R6-CAS-RETRY-MARKER CAS conflict: the first mutator run would have written, the retry sees the marker a concurrent replay saved → nothing written by us: no note, no mail line (the per-run flags are reset)', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries, $alerts_of() ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r6_cas_retry_other' );
	$assert( 'paid_after_close' === $r['status'] && 1 === count( (array) $notes_of() ) && $mail_alert( 'not_notified' ) && 1 === count( (array) ( OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? [] ) ) && 'other writer' === ( OrderPaymentDetail::$details[42]['v081_concurrent'] ?? null ), 'R6-CAS-RETRY-OTHER CAS conflict on an unrelated field: the retry writes the marker → one plugin note, one mail line in the note', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries, $alerts_of() ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r6_fact_other_trade' );
	$assert( 'paid_after_close' === $r['status'] && $closed_note( false ) && $mail_alert( 'not_notified' ), 'R6-FACT-OTHER-TRADE core money fact only for another trade → core did not note this one: full plugin note, mail line not_notified', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r6_claim_only' );
	$assert( 'paid_after_close' === $r['status'] && $supplement( false, 0 ) && $no_mail_alert(), 'R6-CLAIM-ONLY core claimed the mail for this TradeNo (non-cash lane, note written with the claim) → supplement only, no mail line', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r6_claim_other' );
	$assert( 'paid_after_close' === $r['status'] && $closed_note( false ) && $mail_alert( 'not_notified' ), 'R6-CLAIM-OTHER core claimed the mail only for another trade → full plugin note, mail line not_notified', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r6_throw' );
	$assert( 'paid_after_close' === $r['status'] && false === $r['retryable'] && 1 === count( YSPaymentSettlementPolicy::$notified ) && $closed_note( false ) && $mail_alert( 'not_notified' ), 'R6-THROW the core notice throws → marker and full plugin note saved, paid_after_close (ACK), mail line not_notified', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'closed_paid' );
	$assert( 'paid_after_close' === $r['status'] && $closed_note( false ) && $mail_alert( 'not_notified' ), 'R6-NOT-NOTIFIED core wrote nothing for this payment → full plugin note, mail line not_notified, still paid_after_close', [ $r, YSLogger::$entries, $alerts_of() ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r6_alert_throws' );
	// 具名的期望變更（使用者 12-10）：原本「後台提示寫不進去（option 丟例外）：error log 照記、照樣 ACK」。外掛不再寫 option，丟例外的 option
	// 碰不到：說明照樣接在外掛備註後面、error log 照記、ACK。
	$assert( 'paid_after_close' === $r['status'] && false === $r['retryable'] && 1 === count( (array) ( OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? null ) ) && $closed_note( false ) && $mail_alert( 'not_notified' ), 'R6-ALERT-THROWS an option write would throw, but the plugin no longer writes the admin-alert option → the mail line is appended to the plugin note, the error log is kept and the money record ACKs (named change: user 12-10, admin banner removed)', [ $r, YSLogger::$entries, $alerts_of(), $note_texts() ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r3_refunded_other' );
	$assert( 'paid_after_close' === $r['status'] && $closed_note( true, V078_OTHER_TRADE_NO ) && $mail_alert( 'not_notified' ), 'R6-CERTAIN-NOT-NOTIFIED certain duplicate on a refunded order, core wrote nothing → full certain plugin note and mail line not_notified', [ $r, YSLogger::$entries, $alerts_of() ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r3_refunded_same_column' );
	// 具名的期望變更（主控 CTRL1015 12-05 非作者終審 K-02）：原本斷言不提示（「訂單列就是這一筆、原因 not_notified」一律當成核心刻意
	// 不通知）。核心只在條件全部成立時才刻意不通知（站內付還要付款明細是綠界回報付款成功的形狀、原付款有收款依據）；這格的核心付款明細
	// 沒有任何狀態欄位、核心替身的 original_payment_recorded() 回 false，核心不會刻意不通知，店家信沒寄出要提示 not_notified。條件成立的
	// 對照格見 K02-REPLAY。
	$assert( 'paid_after_close' === $r['status'] && $closed_note( false ) && $mail_alert( 'not_notified' ), 'R6-SAME-ROW refunded order whose row is this trade, but the core\'s deliberate-skip condition does not hold → full plugin note, mail line not_notified (named change: CTRL1015 12-05 final review K-02)', [ $r, YSLogger::$entries, $alerts_of(), YSOrderRefundEligibility::$asked ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'r6_same_row_template_missing' );
	$assert( 'paid_after_close' === $r['status'] && $mail_alert( 'template_missing' ), 'R6-SAME-ROW-TEMPLATE-MISSING the same row, but the merchant template is missing → mail line template_missing', [ $r, YSLogger::$entries, $alerts_of() ] );
	$keep_logs();
	foreach ( [ 'archived_closed_replay' => 'R6-REPLAY-NO-ALERT marker already saved', 'r3_closed_concurrent' => 'R6-CONCURRENT-NO-ALERT another process saved the marker while we queried' ] as $scenario => $label ) {
		[ $r, $order ] = $apply( $scenario );
		$assert( 'paid_after_close' === $r['status'] && $no_mail_alert(), $label . ' → nothing written by us, no second mail alert', [ $r, YSLogger::$entries, $alerts_of() ] );
		$keep_logs();
	}
	[ $r, $order ] = $apply( 'r3_closed_unreadable' );
	$assert( 'persist_failed' === $r['status'] && $no_mail_alert(), 'R6-PERSIST-FAILED-NO-ALERT marker not saved → persist_failed (500), no mail line', [ $r, YSLogger::$entries ] );
	$keep_logs();
	// 裁定 2／3：已付款訂單的 CRITICAL 跟著 kind
	[ $r, $order ] = $apply( 'archived_paid_other' );
	$assert( 'recorded' === $r['status'] && 1 === count( $criticals() ) && str_contains( $crit_text(), '重複付款' ) && ! str_contains( $crit_text(), '可能重複付款' ) && $no_mail_alert(), 'R6-PAID-DUP-CRITICAL paid order, row records another trade → CRITICAL says duplicate (not "possible"); no mail line on a paid order', [ $r, YSLogger::$entries ] );
	$keep_logs();
	foreach ( [ 'archived_paid_same' => 'R6-POSSIBLE-ARCHIVED', 'r1_core_amount_diff' => 'R6-POSSIBLE-CORE', 'unbound_paid_same' => 'R6-POSSIBLE-UNBOUND' ] as $scenario => $label ) {
		[ $r, $order ] = $apply( $scenario );
		$assert( 'recorded' === $r['status'] && 'possible_duplicate' === ( $late_of()[0]['kind'] ?? null ) && 1 === count( $criticals() ) && str_contains( $crit_text(), '可能重複付款' ), $label . ' paid order, cannot tell which payment paid it (possible_duplicate) → CRITICAL says possible duplicate, consistent with the note', [ $r, YSLogger::$entries ] );
		$keep_logs();
	}

	// ── 主控 CTRL1015 12-05 非作者終審 K-01／K-02／T-01／T-02（CTRL1015-ADDON-ECPAY-ECPG-K01K02-1205）─────────────────────
	echo "## CTRL1015 12-05 final-review cells (K-01, K-02, T-01, T-02)\n";
	/**
	 * K-02（O-06）：核心刻意不通知（原付款的重送）時外掛的備註：剛好一則 warning（同一次寫入），寫明是訂單原付款的再次通知、不是另一筆
	 * 新的款項、不會自動退款，帶綠界訂單編號、交易編號、金額；不寫任何退款或「核對並人工處理」的指示。
	 */
	$replay_text = static fn ( string $note ): bool => str_starts_with( $note, '綠界再次回報這張訂單原付款的付款成功' )
		&& str_contains( $note, V078_MTN ) && str_contains( $note, V078_TRADE_NO ) && str_contains( $note, '1290' )
		&& str_contains( $note, '不是另一筆新的款項' ) && str_contains( $note, '不會自動退款' )
		&& ! str_contains( $note, '人工退款' ) && ! str_contains( $note, '核對並人工處理' );
	$replay_note = static function () use ( $notes_of, $replay_text ): bool {
		$notes = $notes_of();
		return is_array( $notes ) && 1 === count( $notes )
			&& 'warning' === ( $notes[0]['type'] ?? null )
			&& 1 === count( YSPaymentSettlementPolicy::$with_note_calls )
			&& $replay_text( (string) ( $notes[0]['note'] ?? '' ) );
	};

	// K-01：已付款路徑。付款明細記著這一筆、金額也對，但不是綠界回報付款成功的形狀＝證明不了同一筆。
	foreach ( [
		'k01_manual_collection' => 'K01-MANUAL-COLLECTION rejected renewal R, then a manual collection (payment_type manual, trade_status manual_collection, ys_manual_collection; trade_no still R, paid_amount = order total), then R really succeeds late',
		'k01_hand_paid'         => 'K01-HAND-PAID rejected renewal R (no TradeStatus, failure RtnCode, paid_amount = TradeAmt), the status changed to paid by hand, then R succeeds late',
		'k01_hand_paid_status0' => 'K01-HAND-PAID-STATUS0 the same with TradeStatus 0 and a failure RtnCode',
		'k01_status0_code1'     => 'K01-STATUS0-CODE1 RtnCode 1 but TradeStatus 0 (not paid)',
		'k01_status1_code_fail' => 'K01-STATUS1-CODE-FAIL TradeStatus 1 with a failure RtnCode (contradictory, not evidence)',
		'k01_manual_type_only'  => 'K01-MANUAL-TYPE success status fields but payment_type manual',
		'k01_manual_key_only'   => 'K01-MANUAL-KEY success status fields but a ys_manual_collection record',
		'k01_no_status_fields'  => 'K01-NO-STATUS the trade number and amount match but there are no status fields',
	] as $scenario => $label ) {
		[ $r, $order ] = $apply( $scenario );
		$assert( $recorded( $r, 'possible_duplicate', 'attempt_unbound' ) && 1 === count( $GLOBALS['ys_queries'] ) && [] === YSPaymentLifecycleService::$calls && str_contains( $crit_text(), '可能重複付款' ) && str_contains( (string) ( $notes_of()[0]['note'] ?? '' ), '可能是重複付款' ) && 'shipped' === $order->status, $label . ' → the detail does not show a provider payment: possible_duplicate with the order note and a "possible duplicate" CRITICAL, never already_paid', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
		$keep_logs();
	}
	foreach ( [
		'k01_renewal_success'     => 'K01-RENEWAL-SUCCESS a normal renewal charge that succeeded (no TradeStatus, RtnCode "1") replayed',
		'k01_renewal_success_int' => 'K01-RENEWAL-SUCCESS-INT the same with RtnCode stored as int 1 and TradeStatus null',
	] as $scenario => $label ) {
		[ $r, $order ] = $apply( $scenario );
		$assert( $same_payment( $r, 'attempt_unbound' ) && 1 === count( $GLOBALS['ys_queries'] ), $label . ' → still the same payment: same_payment record, no note, no CRITICAL, already_paid', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
		$keep_logs();
	}
	// K-01：已結束路徑。已退款、訂單列與付款明細記的 R 是被拒的續約扣款（之後人工收款登記或手動改已付款再退款）：R 不是付清訂單的交易。
	foreach ( [
		'k01_closed_manual'   => 'K01-CLOSED-MANUAL refunded, row and core detail record another trade R that was a rejected renewal later covered by a manual collection',
		'k01_closed_rejected' => 'K01-CLOSED-REJECTED refunded, row and core detail record another trade R that was a rejected renewal (status changed by hand)',
	] as $scenario => $label ) {
		[ $r, $order ] = $apply( $scenario );
		$assert( 'paid_after_close' === $r['status'] && $closed_note( false ) && 1 === count( $criticals() ) && ! str_contains( $crit_text(), '重複付款' ) && $mail_alert( 'not_notified' ) && 'refunded' === $order->status, $label . ' → not a certain duplicate: neutral plugin note, CRITICAL does not say duplicate, mail line not_notified', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
		$keep_logs();
	}

	// K-02：只有核心刻意不通知（原付款的重送）才不提示。
	[ $r, $order ] = $apply( 'k02_replay' );
	$assert( 'paid_after_close' === $r['status'] && false === $r['retryable'] && $replay_note() && $no_mail_alert() && [ [ 42, 'refunded', V078_TRADE_NO ] ] === YSOrderRefundEligibility::$asked && [] === YSEmailManager::$asked && [] === $criticals(), 'K02-REPLAY refunded, row = this trade, the core detail shows the provider payment and original_payment_recorded() is true → the core deliberately does not notify: no mail line, the plugin note says it is the original payment notified again (O-06), no CRITICAL (named change: CTRL1015 12-05 K01K02 R2 ruling 4)', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries, $alerts_of(), YSOrderRefundEligibility::$asked ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'k02_replay_template_missing' );
	$assert( 'paid_after_close' === $r['status'] && $replay_note() && $no_mail_alert() && [] === YSEmailManager::$asked, 'K02-REPLAY-TEMPLATE-MISSING the same with the merchant template missing → still no mail line (the core gives up before its template check)', [ $r, YSLogger::$entries, $alerts_of(), YSEmailManager::$asked ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'k02_state_readable' );
	$assert( 'paid_after_close' === $r['status'] && $replay_note() && $no_mail_alert(), 'K02-STATE-READABLE the same with a readable core settlement state (another trade\'s fact) → still the deliberate skip, no alert', [ $r, YSLogger::$entries, $alerts_of() ] );
	$keep_logs();
	foreach ( [
		'k02_recorded_false'   => [ 'K02-RECORDED-FALSE original_payment_recorded() false (the b571dfb core goes on in its cash lane: it notifies or gives up for another reason)', true ],
		'k02_recorded_throws'  => [ 'K02-RECORDED-THROWS original_payment_recorded() throws', true ],
		'k02_rejected_row'     => [ 'K02-REJECTED-ROW the row trade R is a rejected renewal (core detail: no TradeStatus, failure RtnCode) although the original payment looks recorded', false ],
		'k02_manual_row'       => [ 'K02-MANUAL-ROW the row trade R was covered by a manual collection', false ],
		'k02_abnormal'         => [ 'K02-ABNORMAL abnormal order (outside the core cash lane)', false ],
		'k02_state_unreadable' => [ 'K02-STATE-UNREADABLE the core settlement state is an unreadable list (the core gives up: cash_identity_changed)', false ],
		'k02_facts_unreadable' => [ 'K02-FACTS-UNREADABLE the core money facts are an unreadable list (cash_facts_unreadable)', false ],
		'k02_no_row_recorded'  => [ 'K02-NO-ROW refunded without a row value, original payment recorded', false ],
	] as $scenario => [ $label, $asks ] ) {
		[ $r, $order ] = $apply( $scenario );
		$assert( 'paid_after_close' === $r['status'] && $closed_note( false ) && $mail_alert( 'not_notified' ) && $asks === ( [] !== YSOrderRefundEligibility::$asked ), $label . ' → not the core\'s deliberate skip: full plugin note, mail line not_notified', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries, $alerts_of(), YSOrderRefundEligibility::$asked ] );
		$keep_logs();
	}
	[ $r, $order ] = $apply( 'k02_cash_fact_conflict' );
	$assert( 'paid_after_close' === $r['status'] && $supplement( false, 0 ) && $mail_alert( 'not_notified' ), 'K02-CASH-FACT-CONFLICT the b571dfb core gave up with cash_fact_conflict (a fact for this trade with another amount, original payment not recorded) → supplement note, mail line not_notified', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries, $alerts_of() ] );
	$keep_logs();
	[ $r, $order ] = $apply( 'k02_row_other_recorded' );
	$assert( 'paid_after_close' === $r['status'] && $closed_note( true, V078_OTHER_TRADE_NO ) && $mail_alert( 'not_notified' ) && [] === YSOrderRefundEligibility::$asked, 'K02-ROW-OTHER refunded, the row records another (paying) trade, original payment recorded → not a replay of the original payment: certain duplicate note, mail line not_notified', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries, $alerts_of() ] );
	$keep_logs();

	// 主控 CTRL1015 12-05 K01K02 R2 裁定 (4)：原付款重送是核心預期的重送、店家不用做事＝記 info（同檔已付款訂單同一筆付款的重送也是 info），
	// 寫「同一筆付款重送，已確認為原付款，無需處理」；不記 CRITICAL、不寫人工處理或退款。其他路徑照舊 CRITICAL 與人工處理／退款字樣。
	$closed_infos = static fn (): array => array_values( array_filter( YSLogger::$entries, static fn ( array $e ): bool => 'info' === $e[0] && str_contains( $e[1], '已結束訂單' ) ) );
	$no_action    = static fn ( string $m ): bool => str_contains( $m, '同一筆付款重送' ) && str_contains( $m, '原付款' ) && str_contains( $m, '無需處理' )
		&& ! str_contains( $m, '人工' ) && ! str_contains( $m, '退款' ) && ! str_contains( $m, '重複付款' ) && ! str_starts_with( $m, 'CRITICAL' );
	[ $r, $order ] = $apply( 'k02_replay' );
	$info = $closed_infos();
	$assert( 'paid_after_close' === $r['status'] && [] === $criticals() && 1 === count( $info ) && $no_action( (string) $info[0][1] ) && 42 === ( $info[0][2]['order_id'] ?? null ) && 'refunded' === ( $info[0][2]['status'] ?? null ) && 'ecpg_return' === ( $info[0][2]['source'] ?? null ), 'K02-LOG-REPLAY-INFO the core\'s deliberate skip (original payment notified again) → exactly one info log "same payment replayed, confirmed as the original payment, nothing to do", no CRITICAL, no manual-handling or refund wording', [ $r, YSLogger::$entries ] );
	$keep_logs();
	$other = [];
	foreach ( [
		'k02_recorded_false'     => [ '請到綠界後台核對並人工處理', '重複付款' ],
		'k02_row_other_recorded' => [ '（重複付款）；', '' ],
		'k01_manual_collection'  => [ '可能重複付款', '' ],
	] as $scenario => [ $must, $must_not ] ) {
		[ $r, $order ] = $apply( $scenario );
		$crit    = $criticals();
		$text    = (string) ( $crit[0][1] ?? '' );
		$other[] = 1 === count( $crit ) && str_contains( $text, $must ) && ( '' === $must_not || ! str_contains( $text, $must_not ) )
			&& ( str_contains( $text, '人工處理' ) || str_contains( $text, '人工退款' ) ) && [] === $closed_infos();
		$keep_logs();
	}
	$assert( [ true, true, true ] === $other, 'K02-LOG-OTHER-CRITICAL not the deliberate skip → the CRITICAL and its manual-handling wording are unchanged: closed and not certain (請到綠界後台核對並人工處理), closed certain duplicate (人工退款或處理), paid possible duplicate (確認是重複付款再人工退款); no "nothing to do" info', $other );

	// 主控 CTRL1015 12-05 K01K02 R3：原付款重送時回給呼叫端的結果訊息也要準確、不叫人處理，另帶 original_replay（OrderResultURL 據此給顧客看
	// 「付款已完成」）。第一次寫、同一筆的重送（記號已在，不查單）、已歸檔付款嘗試的兩條路都一樣；狀態照舊 paid_after_close（ReturnURL 照舊 ACK）。
	// 其他已結束訂單收到的付款（可能是重複付款、要人工核對）訊息一字不改、不帶 original_replay。
	$pac_wait       = '綠界已收款，但訂單已結束。請到綠界後台核對這筆款項。';
	$replay_outcome = static function ( array $r ): bool {
		$m = (string) ( $r['message'] ?? '' );
		return 'paid_after_close' === ( $r['status'] ?? null ) && true === ( $r['original_replay'] ?? null )
			&& false === ( $r['retryable'] ?? null ) && 'skipped' === ( $r['vault'] ?? null )
			&& str_contains( $m, '同一筆付款重送' ) && str_contains( $m, '原付款' ) && str_contains( $m, '無需處理' )
			&& ! str_contains( $m, '人工' ) && ! str_contains( $m, '等待' ) && ! str_contains( $m, '核對' );
	};
	$replay_ok = [];
	foreach ( [ 'k02_replay' => false, 'k02_replay_resend' => true, 'k02_archived_replay' => false, 'k02_archived_replay_resend' => true ] as $scenario => $resend ) {
		[ $r, $order ] = $apply( $scenario );
		$replay_ok[ $scenario ] = $replay_outcome( $r ) && [] === $criticals() && ( ! $resend || ( [] === $GLOBALS['ys_queries'] && [] === YSLogger::$entries ) );
		$keep_logs();
	}
	$assert( [ 'k02_replay' => true, 'k02_replay_resend' => true, 'k02_archived_replay' => true, 'k02_archived_replay_resend' => true ] === $replay_ok, 'K02-OUTCOME-REPLAY the core\'s deliberate skip → result paid_after_close with original_replay and the message "same payment replayed, confirmed as the original payment, nothing to do" (no 人工／等待／核對), on the first write, on the resend with the marker already saved (no query, no log), and on both archived-attempt paths', [ $replay_ok ] );
	$other_ok = [];
	foreach ( [ 'k02_recorded_false', 'k02_recorded_false_resend', 'k02_archived_recorded_false_resend', 'k02_row_other_recorded', 'k02_rejected_row', 'closed_paid' ] as $scenario ) {
		[ $r, $order ] = $apply( $scenario );
		$other_ok[ $scenario ] = 'paid_after_close' === $r['status'] && $pac_wait === $r['message'] && [ 'status', 'message', 'vault', 'retryable' ] === array_keys( $r );
		$keep_logs();
	}
	$assert( array_fill_keys( [ 'k02_recorded_false', 'k02_recorded_false_resend', 'k02_archived_recorded_false_resend', 'k02_row_other_recorded', 'k02_rejected_row', 'closed_paid' ], true ) === $other_ok, 'K02-OUTCOME-OTHER not the deliberate skip (original_payment_recorded() false, its resend and archived resend, certain duplicate, rejected-renewal row, failed order) → the message is unchanged ("…請到綠界後台核對這筆款項。") and there is no original_replay key', [ $other_ok ] );

	// 主控 CTRL1015 12-06 R3 非作者審 O-03：原付款重送的判斷用 forget() 後重讀的訂單。YSOrder 替身開每請求快取：呼叫端手上的物件與快取是
	// 之前讀到的，資料庫裡的訂單已經變了。兩條都走記號已在的重送（不查單）。
	//   (a) 快取是已退款、訂單列＝這一筆（原付款重送的形狀），資料庫裡店家已把訂單改回已付款（不在核心現金道）→ 不是核心刻意不通知，訊息照舊；
	//   (b) 快取的訂單列是別筆，資料庫裡就是這一筆 → 是原付款重送，問核心的是重讀的訂單（已退款、訂單列＝這一筆）。
	[ $order, $data ] = $scenarios['k02_replay_resend']();
	YSOrder::$model_cache = true;
	$stale         = YSOrder::find( 42 );
	$order->status = 'processing';
	$r_changed     = EcpgSettlement::apply( $stale, $data, 'ecpg_return', $IDENTITY );
	$changed_ok    = 'paid_after_close' === ( $r_changed['status'] ?? null ) && $pac_wait === ( $r_changed['message'] ?? null )
		&& [ 'status', 'message', 'vault', 'retryable' ] === array_keys( $r_changed ) && 'refunded' === $stale->status && [] === $GLOBALS['ys_queries'];
	[ $order, $data ] = $scenarios['k02_replay_resend']();
	$order->gateway_trade_no = V078_OTHER_TRADE_NO;
	YSOrder::$model_cache    = true;
	$stale                   = YSOrder::find( 42 );
	$order->gateway_trade_no = V078_TRADE_NO;
	$r_fresh                 = EcpgSettlement::apply( $stale, $data, 'ecpg_return', $IDENTITY );
	$fresh_asked             = YSOrderRefundEligibility::$asked;
	$fresh_ok                = $replay_outcome( $r_fresh ) && [ [ 42, 'refunded', V078_TRADE_NO ] ] === $fresh_asked
		&& V078_OTHER_TRADE_NO === $stale->gateway_trade_no && [] === $GLOBALS['ys_queries'];
	$assert( $changed_ok && $fresh_ok, 'R3-REREAD-CACHE the original-payment replay decision re-reads the order past the request cache: (a) cached refunded/row = this trade but the stored order was changed back to paid → not the deliberate skip, message unchanged; (b) cached row = another trade but the stored row is this trade → original_replay, and the core is asked about the re-read order (CTRL1015 12-06 R3 review O-03)', [ $r_changed, $r_fresh, $fresh_asked ] );

	// T-01：站內付已結束記號的寫入釘訂單狀態（使用者定案：notify 只准訂單狀態 CAS）。
	[ $r, $order ] = $apply( 't01_closed_cas' );
	$assert( 'persist_failed' === $r['status'] && true === $r['retryable'] && null === ( OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? null ) && null === $notes_of() && [] === YSPaymentSettlementPolicy::$with_note_calls && $no_mail_alert() && 'processing' === $order->status, 'T01-CLOSED-CAS the cancelled order was changed back to paid between the query and the write → the closed-order marker pinned to cancelled loses the CAS: no marker, no note, no mail line, persist_failed', [ $r, OrderPaymentDetail::$details[42] ?? null, YSLogger::$entries ] );
	$keep_logs();
	// T-02：查範本丟例外＝查不到核心範本服務，原因 not_notified（不是 template_missing）。
	[ $r, $order ] = $apply( 't02_template_throws' );
	$assert( 'paid_after_close' === $r['status'] && $closed_note( false ) && $mail_alert( 'not_notified' ) && [ 'admin_payment_received_after_close' ] === YSEmailManager::$asked, 'T02-TEMPLATE-THROWS the template lookup throws → mail line not_notified', [ $r, YSLogger::$entries, $alerts_of(), YSEmailManager::$asked ] );
	$keep_logs();

	$log_text = json_encode( $all_logs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	$leaks    = [];
	foreach ( [ V078_KEY, V078_IV, V078_BIND_CARD_ID, '431195', '9876', 'Card6No', 'Card4No', 'BindCardID', '777777' ] as $secret ) {
		if ( str_contains( (string) $log_text, $secret ) ) {
			$leaks[] = $secret;
		}
	}
	$assert( [] !== $all_logs && [] === $leaks, 'R-F3 logs written by the R5 cells carry no HashKey, HashIV, card digits, auth code or BindCardID', $leaks );

	foreach ( [ 'r1_archived_same' => 'R1-G-ARCHIVED-SAME', 'r1_core_same' => 'R1-G-CORE-SAME', 'r1_core_card' => 'R1-G-CARD' ] as $scenario => $label ) {
		$res  = $run( $scenario );
		$late = (array) json_decode( (string) ( $res['late'][0] ?? 'null' ), true );
		$assert( $ack( $res ) && [] === $res['paid_ok'] && [] === $res['vault'] && 1 === count( $late ) && 'same_payment' === ( $late[0]['kind'] ?? null ) && [ 'null' ] === $res['notes'] && 1 === count( $res['query'] ), $label . ' ReturnURL → queried, same_payment recorded, 1|OK, nothing vaulted, no order note', [ $res['stdout'], $res['status'], $res['late'], $res['notes'], $res['query'], substr( $res['stderr'], 0, 300 ) ] );
	}
	$res = $run( 'r1_core_replay' );
	$assert( $ack( $res ) && [] === $res['query'] && 1 === $late_count( $res ), 'R1-G-REPLAY ReturnURL → same_payment already recorded, 1|OK without a query', [ $res['stdout'], $res['status'], $res['query'], substr( $res['stderr'], 0, 300 ) ] );
	foreach ( [
		'r1_core_timeout'      => [ 'R1-G-UNVERIFIED', '0|Verification Pending' ],
		'r1_core_query_amount' => [ 'R1-G-MISMATCH', '0|Payment Not Applied' ],
		'r1_archived_cas'      => [ 'R1-G-CAS', '0|Persist Failed' ],
		'r2_timeout'           => [ 'R2-G-UNVERIFIED', '0|Verification Pending' ],
		'r2_rotate'            => [ 'R2-G-ROTATE', '0|Payment Not Applied' ],
		'r3_closed_unreadable' => [ 'R3-G-UNREADABLE', '0|Persist Failed' ],
	] as $scenario => [ $label, $body ] ) {
		$res = $run( $scenario );
		$assert( $nack( $res ) && $body === $res['stdout'] && 0 === $late_count( $res ), $label . ' ReturnURL → HTTP 500 ' . $body . ', nothing recorded', [ $res['stdout'], $res['status'], $res['late'], substr( $res['stderr'], 0, 300 ) ] );
	}
	// R3 的 ReturnURL 版：子程序結束時的記號（pac）與訂單備註（notes）也要看：記號一筆、外掛備註一則，確定／不確定的字樣與 E 版相同。
	foreach ( [ 'r3_refunded_other' => [ 'R3-G-REFUNDED-OTHER', true ], 'r3_cancelled_other' => [ 'R3-G-CANCELLED-OTHER', false ] ] as $scenario => [ $label, $certain ] ) {
		$res   = $run( $scenario );
		$pac   = (array) json_decode( (string) ( $res['pac'][0] ?? 'null' ), true );
		$notes = (array) json_decode( (string) ( $res['notes'][0] ?? 'null' ), true );
		$note  = (string) ( $notes[0]['note'] ?? '' );
		$assert(
			$ack( $res ) && [] === $res['paid_ok'] && 0 === $late_count( $res )
				&& 1 === count( $pac ) && V078_TRADE_NO === ( $pac[0]['trade_no'] ?? null )
				&& 1 === count( $notes ) && 'warning' === ( $notes[0]['type'] ?? null )
				&& str_contains( $note, V078_MTN ) && str_contains( $note, V078_TRADE_NO ) && str_contains( $note, '1290' )
				&& $certain === str_contains( $note, '重複付款，請到綠界後台人工退款' )
				&& ( ! $certain || str_contains( $note, V078_OTHER_TRADE_NO ) ),
			$label . ' ReturnURL → marker and plugin note persisted, 1|OK',
			[ $res['stdout'], $res['status'], $res['pac'], $res['notes'], substr( $res['stderr'], 0, 300 ) ]
		);
	}
	// 主控 12-05 第六顆裁定 5 的 ReturnURL 版：錢的紀錄寫好就 1|OK；店家信沒寄出只記 log，不回 500。裁定 4：核心已寫備註＝補充說明。
	// 具名的期望變更（使用者 12-10）：原本另看後台提示清單（{"42":"…"}）。提示拿掉後 alerts 一律 null，改看最後一則（外掛）備註結尾的說明
	// （$mail＝null＝寄出了，備註裡沒有「店家通知信沒有寄出」）。
	foreach ( [
		'closed_paid'                   => [ 'R6-G-NOT-NOTIFIED', 'not_notified', 1 ],
		'r6_template_missing_lifecycle' => [ 'R6-G-TEMPLATE-MISSING', 'template_missing', 2 ],
		'r6_alert_throws'               => [ 'R6-G-ALERT-THROWS', 'not_notified', 1 ],
		'r6_claim_lifecycle'            => [ 'R6-G-NOTED', null, 2 ],
	] as $scenario => [ $label, $mail, $note_count ] ) {
		$res   = $run( $scenario );
		$pac   = (array) json_decode( (string) ( $res['pac'][0] ?? 'null' ), true );
		$notes = (array) json_decode( (string) ( $res['notes'][0] ?? 'null' ), true );
		$last  = (string) ( $notes[ count( $notes ) - 1 ]['note'] ?? '' );
		$all   = implode( "\n", array_map( static fn ( $n ): string => is_array( $n ) ? (string) ( $n['note'] ?? '' ) : '', $notes ) );
		$assert(
			$ack( $res ) && [] === $res['paid_ok'] && 1 === count( $pac ) && V078_TRADE_NO === ( $pac[0]['trade_no'] ?? null )
				&& [ 'null' ] === $res['alerts'] && $note_count === count( $notes )
				&& ( 2 === $note_count ) === str_starts_with( $last, '補充說明（同一筆付款，不是另一筆）' )
				&& ( null === $mail ? ! str_contains( $all, '店家通知信沒有寄出' ) : ( str_ends_with( $last, $mail_note[ $mail ] ) && 1 === substr_count( $all, '店家通知信沒有寄出' ) ) ),
			$label . ' ReturnURL → money record saved, 1|OK; no admin alert option; ' . $note_count . ' note(s)' . ( null === $mail ? ', no mail line' : ', the plugin note ends with the ' . $mail . ' mail line' ),
			[ $res['stdout'], $res['status'], $res['pac'], $res['notes'], $res['alerts'], substr( $res['stderr'], 0, 300 ) ]
		);
	}

	// 主控 CTRL1015 12-05 非作者終審 K-01／K-02／T-01 的 ReturnURL 版（子程序；--old-core＝沒有核心 original_payment_recorded()）。
	$crit_lines = static fn ( array $res ): array => array_values( array_filter( $res['logs'], static fn ( string $l ): bool => str_starts_with( $l, 'error:CRITICAL' ) ) );
	$res   = $run( 'k01_manual_collection' );
	$late  = (array) json_decode( (string) ( $res['late'][0] ?? 'null' ), true );
	$notes = (array) json_decode( (string) ( $res['notes'][0] ?? 'null' ), true );
	$crit  = $crit_lines( $res );
	$assert( $ack( $res ) && [] === $res['paid_ok'] && 1 === count( $res['query'] ) && 1 === count( $late ) && 'possible_duplicate' === ( $late[0]['kind'] ?? null ) && 1 === count( $notes ) && str_contains( (string) ( $notes[0]['note'] ?? '' ), '可能是重複付款' ) && 1 === count( $crit ) && str_contains( (string) $crit[0], '可能重複付款' ), 'K01-G-MANUAL-COLLECTION ReturnURL: rejected renewal + manual collection + the same R succeeds late → possible_duplicate record, order note and CRITICAL persisted, then 1|OK', [ $res['stdout'], $res['status'], $res['late'], $res['notes'], $res['logs'], substr( $res['stderr'], 0, 300 ) ] );
	// 具名的期望變更（使用者 12-10）：原本另看後台提示清單（{"42":"not_notified"}／null）。提示拿掉後 alerts 一律 null；不是刻意不通知的格，
	// 外掛完整備註以 not_notified 的說明結尾，刻意不通知（原付款重送）的備註裡沒有這句。
	foreach ( [
		[ 'r3_refunded_same_column', true, 'K02-G-OLD-CORE-SAME-ROW old core (no original_payment_recorded(), 2.67.11–3.0.1): refunded, row = this trade', 'absent', false ],
		[ 'k02_replay', true, 'K02-G-OLD-CORE-REPLAY-SHAPE old core with the full replay shape (provider-paid detail): the old core never skips deliberately', 'absent', false ],
		[ 'k02_replay', false, 'K02-G-REPLAY core with original_payment_recorded() true: the deliberate skip', 'present', true ],
		[ 'k02_recorded_false', false, 'K02-G-RECORDED-FALSE core with original_payment_recorded() false', 'present', false ],
	] as [ $scenario, $old_core, $label, $eligibility_seen, $replay ] ) {
		$res   = $run( $scenario, $old_core );
		$pac   = (array) json_decode( (string) ( $res['pac'][0] ?? 'null' ), true );
		$notes = (array) json_decode( (string) ( $res['notes'][0] ?? 'null' ), true );
		$note  = (string) ( $notes[0]['note'] ?? '' );
		$assert(
			$ack( $res ) && [] === $res['paid_ok'] && [ $eligibility_seen ] === $res['eligibility']
				&& 1 === count( $pac ) && V078_TRADE_NO === ( $pac[0]['trade_no'] ?? null ) && 1 === count( $notes )
				&& [ 'null' ] === $res['alerts']
				&& $replay === $replay_text( $note ) && ( $replay || str_contains( $note, '請到綠界後台核對並人工處理' ) )
				&& ( $replay ? ! str_contains( $note, '店家通知信沒有寄出' ) : str_ends_with( $note, $mail_note['not_notified'] ) ),
			$label . ' ReturnURL → money record saved, 1|OK; no admin alert option' . ( $replay ? ', original-payment replay note without a mail line' : ', full plugin note ending with the not_notified mail line' ),
			[ $res['stdout'], $res['status'], $res['eligibility'], $res['pac'], $res['notes'], $res['alerts'], substr( $res['stderr'], 0, 300 ) ]
		);
	}
	// 主控 CTRL1015 12-05 K01K02 R2 裁定 (4) 的 ReturnURL 版：子程序結束時的 log（「等級:訊息 情境」逐行）。
	$replay_res = $run( 'k02_replay' );
	$other_res  = $run( 'k02_recorded_false' );
	$infos_of   = static fn ( array $res ): array => array_values( array_filter( $res['logs'], static fn ( string $l ): bool => str_starts_with( $l, 'info:' ) && str_contains( $l, '已結束訂單' ) ) );
	$replay_inf = $infos_of( $replay_res );
	$other_crit = $crit_lines( $other_res );
	$assert(
		$ack( $replay_res ) && [ 'present' ] === $replay_res['eligibility'] && [] === $crit_lines( $replay_res ) && 1 === count( $replay_inf )
			&& str_contains( $replay_inf[0], '同一筆付款重送' ) && str_contains( $replay_inf[0], '無需處理' ) && ! str_contains( $replay_inf[0], '人工' )
			&& $ack( $other_res ) && 1 === count( $other_crit ) && str_contains( $other_crit[0], '請到綠界後台核對並人工處理' ) && [] === $infos_of( $other_res ),
		'K02-G-LOG-LEVEL ReturnURL: original-payment replay → info "same payment replayed … nothing to do", no CRITICAL; original_payment_recorded() false → CRITICAL with the manual-handling wording, no such info',
		[ $replay_res['logs'], $other_res['logs'], substr( $replay_res['stderr'] . $other_res['stderr'], 0, 300 ) ]
	);
	// 主控 CTRL1015 12-05 K01K02 R3 的 OrderResultURL 版（顧客看得到的結果頁）：原付款重送＝「付款已完成」、不用再付款，第一次寫與記號已在
	// （ReturnURL 先到）都一樣；其他已結束訂單收到的付款照舊「付款結果確認中」。都不轉址到感謝頁、不重開訂單。
	$page_of = static function ( array $res ): array {
		return [
			'done'    => str_contains( $res['stdout'], '<h1>付款已完成</h1>' ) && str_contains( $res['stdout'], '不需要再付款' ),
			'pending' => str_contains( $res['stdout'], '付款結果確認中' ),
			'manual'  => str_contains( $res['stdout'], '人工' ) || str_contains( $res['stdout'], '無需處理' ),
			'clean'   => [] === $res['redirect'] && [] === $res['paid_ok'] && [ 'refunded' ] === $res['order'] && 0 === $res['exit'] && '' === $res['stderr'],
		];
	};
	$pages     = [];
	$page_runs = [];
	foreach ( [ 'k02_replay', 'k02_replay_resend', 'k02_recorded_false', 'k02_recorded_false_resend' ] as $scenario ) {
		$page_runs[ $scenario ] = $run( $scenario, false, true );
		$pages[ $scenario ]     = $page_of( $page_runs[ $scenario ] );
	}
	$done    = [ 'done' => true, 'pending' => false, 'manual' => false, 'clean' => true ];
	$pending = [ 'done' => false, 'pending' => true, 'manual' => false, 'clean' => true ];
	$assert(
		[ 'k02_replay' => $done, 'k02_replay_resend' => $done, 'k02_recorded_false' => $pending, 'k02_recorded_false_resend' => $pending ] === $pages,
		'K02-G-RESULT-PAGE OrderResultURL: original-payment replay (first write, or the marker already saved by ReturnURL) → customer page "付款已完成 … 不需要再付款", no merchant wording; not the deliberate skip → unchanged "付款結果確認中"; no redirect, order stays refunded',
		$pages
	);
	// 主控 CTRL1015 12-06 R3 非作者審 O-01：「付款已完成」頁唯一的按鈕是「查看訂單」，連到這張訂單的感謝頁（替身：home_url('/thankyou/')
	// 加 order 與 key-42），不是重新付款（repay_order）：已付過的人不能被帶去再付一次。
	$buttons_of = static function ( array $res ): array {
		preg_match_all( '#<a class="ys-ecpg__btn" href="([^"]*)">([^<]*)</a>#u', $res['stdout'], $m, PREG_SET_ORDER );
		return array_map( static fn ( array $hit ): array => [ $hit[1], $hit[2] ], $m );
	};
	$thank_you = 'https://shop.invalid/thankyou/?order=42&key=key-42';
	$buttons   = [];
	foreach ( [ 'k02_replay', 'k02_replay_resend' ] as $scenario ) {
		$buttons[ $scenario ] = [ $buttons_of( $page_runs[ $scenario ] ), str_contains( $page_runs[ $scenario ]['stdout'], 'repay_order' ) ];
	}
	$assert(
		[ 'k02_replay' => [ [ [ $thank_you, '查看訂單' ] ], false ], 'k02_replay_resend' => [ [ [ $thank_you, '查看訂單' ] ], false ] ] === $buttons,
		'K02-G-RESULT-PAGE-BUTTON OrderResultURL "付款已完成" page (first write and marker already saved): the only button is 查看訂單 linking to this order\'s thank-you page, never the repay link (CTRL1015 12-06 R3 review O-01)',
		$buttons
	);
	// 主控 CTRL1015 12-06 R3 非作者審 K-01：記號已在的重送重新判斷原付款重送時也只認正面證據（站內付傳 row_proves_payment＝false：付款明細
	// 要是綠界回報付款成功的形狀）。訂單列的 R 是被拒的續約扣款、或被拒後人工收款登記，即使核心說原付款有收款依據，也不是核心刻意不通知的
	// 原付款重送。每格三件事：回給呼叫端的仍是「…請到綠界後台核對這筆款項。」、沒有 original_replay；OrderResultURL 的 h1 是「付款結果確認中」；ReturnURL
	// 回 1|OK。另看走的是重送分支：不查單、不寫 log、記號仍是一筆。apply() 的記號已在分支與已歸檔付款嘗試 late_paid() 的記號已在分支各兩格。
	$h1_of = static fn ( array $res ): string => preg_match( '#<h1>(.*?)</h1>#u', $res['stdout'], $m ) ? $m[1] : '';
	foreach ( [
		'r3k01_rejected_row_resend'          => 'R3K01-RESEND-REJECTED-ROW marker already saved, the row trade R is a rejected renewal (apply())',
		'r3k01_manual_row_resend'            => 'R3K01-RESEND-MANUAL-ROW marker already saved, the row trade R was covered by a manual collection (apply())',
		'r3k01_archived_rejected_row_resend' => 'R3K01-ARCHIVED-RESEND-REJECTED-ROW archived attempt, marker already saved, the row trade R is a rejected renewal (late_paid())',
		'r3k01_archived_manual_row_resend'   => 'R3K01-ARCHIVED-RESEND-MANUAL-ROW archived attempt, marker already saved, the row trade R was covered by a manual collection (late_paid())',
	] as $scenario => $label ) {
		[ $r, $order ] = $apply( $scenario );
		$pac      = OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? null;
		$outcome  = 'paid_after_close' === ( $r['status'] ?? null ) && $pac_wait === ( $r['message'] ?? null )
			&& [ 'status', 'message', 'vault', 'retryable' ] === array_keys( $r );
		$path     = [] === $GLOBALS['ys_queries'] && [] === YSLogger::$entries && is_array( $pac ) && 1 === count( $pac ) && 'refunded' === $order->status;
		$page     = $run( $scenario, false, true );
		$returned = $run( $scenario );
		$assert(
			$outcome && $path
				&& '付款結果確認中' === $h1_of( $page ) && $pending === $page_of( $page ) && [] === $page['query']
				&& $ack( $returned ) && [] === $returned['paid_ok'] && [] === $returned['query'],
			$label . ' → not the core\'s deliberate skip: result message unchanged ("…請到綠界後台核對這筆款項。") without original_replay, customer page h1 "付款結果確認中", ReturnURL 1|OK; no query, no log (CTRL1015 12-06 R3 review K-01)',
			[ $r, $path, $h1_of( $page ), $page_of( $page ), $returned['stdout'], $returned['status'], substr( $page['stderr'] . $returned['stderr'], 0, 300 ) ]
		);
	}
	$res = $run( 't01_closed_cas' );
	$assert( $nack( $res ) && '0|Persist Failed' === $res['stdout'] && [ 'null' ] === $res['pac'] && [ 'null' ] === $res['notes'] && [ 'null' ] === $res['alerts'] && [ 'processing' ] === $res['order'], 'T01-G-CLOSED-CAS ReturnURL: the closed order changed between the query and the write → HTTP 500 0|Persist Failed, no marker, no note, no alert', [ $res['stdout'], $res['status'], $res['pac'], $res['notes'], $res['alerts'], $res['order'], substr( $res['stderr'], 0, 300 ) ] );

	// 整合（R3 §6.2 步驟 5，K01 審件 O-K5）：W5 沒有合併，記號已在的判斷 paid_after_close_recorded() 只比交易編號、不比金額。解析線讓讀不懂
	// 的回呼金額變 0（from_wire(...) ?? 0），0 綁不上付款嘗試：不冒認原付款重送（沒有 original_replay、不回 paid_after_close／already_paid），
	// 先記金額不符 error、再走 unapplied（可重送、CRITICAL 原因 attempt_unbound），不查單、不交核心、訂單仍是已退款、記號仍是一筆；ReturnURL 不 ACK。
	// 金額合法的同一份重送照樣認得（上面 K02-OUTCOME-REPLAY 的 k02_replay_resend）。
	foreach ( [ 'integ_ok5_resend_leading_zero' => '01290', 'integ_ok5_resend_decimal' => '1290.00' ] as $scenario => $wire ) {
		[ $r, $order ] = $apply( $scenario );
		$pac     = OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? null;
		$levels  = array_map( static fn ( array $e ): string => $e[0] . ':' . $e[1], YSLogger::$entries );
		$crit    = $criticals();
		$in_proc = $not_applied( $r ) && ! array_key_exists( 'original_replay', $r )
			&& [] === $GLOBALS['ys_queries'] && 'refunded' === $order->status && is_array( $pac ) && 1 === count( $pac )
			&& 2 === count( $levels ) && 'error:ECPG 授權金額與建單金額不符，拒絕標記已付' === $levels[0]
			&& $wire === ( YSLogger::$entries[0][2]['reported'] ?? null )
			&& 'attempt_unbound' === ( $crit[0][2]['reason'] ?? null );
		$keep_logs();
		$res = $run( $scenario );
		$assert(
			$in_proc && $nack( $res ) && [] === $res['query'] && [ 'refunded' ] === $res['order'],
			'INTEG-OK5-' . $wire . ' marker already saved, the resend carries TradeAmt "' . $wire . '" (parse line reads it as 0) → not taken for the original-payment replay: amount-mismatch error then unapplied (retryable, CRITICAL attempt_unbound), no query, no core call, order stays refunded, marker still one entry; ReturnURL HTTP 500 (R3 §6.2 step 5, K01 review O-K5)',
			[ $r, $levels, $res['stdout'], $res['status'], $res['query'], $res['order'], substr( $res['stderr'], 0, 300 ) ]
		);
	}

	echo "\nv081: {$pass} PASS / {$fail} FAIL\n";
	exit( $fail > 0 || 0 === $pass ? 1 : 0 );
}
