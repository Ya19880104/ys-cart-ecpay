<?php
/**
 * v071 — 站內付 2.0 回呼改訂單狀態前必須向綠界查單（H-4，0.5.14）
 *
 * `/ecpay/ecpg/return`、`/ecpay/ecpg/result` 的資料只有 AES-CBC（固定 IV、沒有 MAC）。HashKey 一旦外洩，
 * 任何人都能把任一訂單偽造成已付款，或偽造「失敗」把正在付款的訂單推成 failed。本檔對著 production
 * `EcpgSettlement` 與 `EcpgPaymentController` 驗證：
 *
 *   A. 成功回呼：先 QueryTrade；查單確認已付款、金額等於建單金額、MerchantTradeNo／MerchantID／TradeNo
 *      都相符才標已付款。查單不符不標並記警告；查單未付款、逾時、HTTP 錯誤一律不改狀態。
 *   B. 失敗回呼：也先查單。只有查單 TradeStatus 是有出處的「交易未成立」（10200095）才標失敗；
 *      查單 0（未付款／處理中，含 3D 驗證未完成）或其他狀態都不准標失敗，回 unverified 交給重送或
 *      收尾排程（B-0050）；查單顯示已付款就照成功處理；查單失敗不改狀態。
 *   C. 重放與並行：同一回呼兩次、回呼與收尾排程同時到，只會有一次狀態轉移。
 *   D. ecpg_confirm／ecpg_charge_saved 是我方主動呼叫綠界的 TLS 回應，不再查單。
 *   E. fail closed：查單能力不存在時不照回呼內容改狀態；核心入站權限類別不存在時拒絕回呼。
 *   F. log 不得出現 HashKey、HashIV、卡號片段、BindCardID。
 *   G. controller：查單不明時 ReturnURL 回 500（讓綠界重送）、OrderResultURL 顯示確認中。
 *   P. 訂單已有定論時不再查單（D-0820，P2-1）：已付款訂單的重送（同一 TradeNo、卡已存好）不查單；已結束訂單
 *      收到失敗回呼不查單；已結束訂單收到成功回呼時查單，已付款就交核心既有路徑（訂單不改回已付款）並留下
 *      記號，同一份回呼重送不再查單。
 *   Q. 其他已結束、未付款的狀態比照（D-0821）：狀態集取自核心 YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES
 *      （本檔的核心替身多列一個虛構的 v071_archived，證明外掛跟著核心的定義走；子程序帶 --old-core 模擬沒有這份
 *      清單的舊核心，走外掛的備援清單）。查單證實的付款一律 paid_after_close、ReturnURL 回 1|OK；訂單之前已有另一筆
 *      付款（已退款，或已存的 TradeNo 不同）時 CRITICAL 寫明重複付款。已存 TradeNo 等於回呼的（審件 P3-11）＝當初
 *      那筆付款重送：不查單、不交核心、不記 CRITICAL，回 already_paid（P15 是具名的期望變更）。
 *   R. D-0822（裁定 H4 複核 第 6 節；格名加前綴避免和上面撞名）：
 *      - FA1／FA2（F-A）：狀態集是「外掛備援併入核心清單」，不是用核心清單取代。子程序帶 --published-core 模擬 2.69.9～
 *        3.0.1 的核心清單（五個，沒有 refunded）：refunded 訂單重送當初那筆付款仍回 already_paid、不查單；refunded 訂單
 *        收到另一筆查單證實的付款仍走 paid_after_close、CRITICAL 寫明重複付款、ReturnURL 回 1|OK。
 *      - FB1～FB3（F-B）：已存 TradeNo 相同，還要成功方向的 claim 綁得上才算重送。核心續約扣款被拒時 mark_failed 會寫
 *        gateway_trade_no、派送收尾成 failed（v063 B4 對真核心證明這個形狀只綁得上失敗方向）：照樣查單，查單已付款走
 *        paid_after_close、CRITICAL 不寫重複付款；查單不明回 unverified；同一份回呼重送走記號短路。P15 的 failed 格
 *        （派送沒收尾的 failed＋已存 TradeNo，現實裡不存在）刪掉，改由這三格守。
 *      - N7a～N7c：子程序帶 --n7-core 模擬核心清單混進待付款與已付款狀態（pending、offline_payment、processing），外掛
 *        照樣排除；待付款單不會被退回失敗方向的 claim 而查單入帳，已付款單的存卡不會被重送短路跳過。
 *   S. D-0823（修後複核 H4 第二次複核 觀察 N-2）：
 *      - FA3：子程序帶 --old-core（2.67.11～2.69.8，沒有核心清單），refunded 訂單收到另一筆查單證實的付款。refunded 只有
 *        外掛的備援清單有，這格證明舊核心上照樣走 paid_after_close、CRITICAL 寫明重複付款、ReturnURL 回 1|OK。
 *   T. 12-04 裁定（站內付 success_not_applied() 的已歸檔／重複付款；依據：使用者 12-04 重複付款定案「訂單保留
 *      兩筆收款備註，通知店家檢查並退款，不自動退款」）：N9 格。已歸檔付款嘗試回報已付款時，要查單的來源先查單；查單不明、
 *      未付款、交易未成立或狀態無法判定＝unverified，查單不符＝unapplied，都不寫；查單核實才在付款明細記錄並加訂單備註
 *      （本檔的核心替身沒有 with_note()，走外掛照 payment_detail.notes 形狀附加的那條）；寫不進去＝persist_failed。ReturnURL
 *      對應 1|OK 與 HTTP 500。替身多一個 $historical（預設 false，本檔原有的格不受影響、也沒有改）。
 *
 * 期望值全部手寫。controller 會 exit，所以 G 與 E 的查單能力形狀各開一個子程序。
 *   12-05 第六顆裁定 2／3（具名的期望變更）：已結束訂單的 CRITICAL 只在確定重複付款時寫重複付款（站內付已退款要訂單列與
 *   付款明細都記另一筆；已取消不算）。Q3、FA2／FA3 的夾具補付款明細記另一筆（斷言不變）；Q4（已取消）、FA2b（已退款、沒有已存 TradeNo）
 *   改成 CRITICAL 不寫重複付款。
 *   12-05 非作者終審 K-01（具名的夾具變更，斷言不變）：站內付已退款的確定重複付款還要付款明細是綠界回報付款成功的形狀
 *   （被拒的續約扣款、人工收款登記不算）。Q3、FA2／FA3 的付款明細補上付清那一筆的成功欄位（trade_status '1'、response_code '1'、
 *   payment_type credit_card、paid_amount）。
 *
 * Run: php tests/regression/v071_ecpg_callback_provider_query.php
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
	define( 'V071_KEY', 'pwFHCqoQZGmho4w6' );
	define( 'V071_IV', 'EkRm7iFT261dpevs' );
	define( 'V071_MTN', 'YSABCDEF1234567890' );
	define( 'V071_TRADE_NO', '2609101200001234' );
	define( 'V071_BIND_CARD_ID', 'bindcardSECRET0123456789' );

	$GLOBALS['ys_marker']  = null;
	$GLOBALS['ys_events']  = [];
	$GLOBALS['ys_queries'] = [];
	$GLOBALS['ys_query_mode'] = 'paid';

	function ys_mark( string $line ): void {
		if ( is_string( $GLOBALS['ys_marker'] ) ) {
			file_put_contents( $GLOBALS['ys_marker'], $line . "\n", FILE_APPEND );
		}
	}
	function v071_event( string $event ): void {
		$GLOBALS['ys_events'][] = $event;
		ys_mark( 'event:' . $event );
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
	function wp_safe_redirect( string $url, int $status = 302 ): void { ys_mark( 'redirect:' . $url ); }

	final class WP_Error {
		public function __construct( public string $code = '', public string $message = '', public mixed $data = null ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): mixed { return $this->data; }
	}
	function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }

	/**
	 * 綠界 QueryTrade 替身。只接受查單端點；其他端點代表本檔情境外的網路呼叫，直接當失敗記下。
	 *
	 * 模式：paid（已付款、全部相符）、unpaid（TradeStatus 0）、failed（TradeStatus 10200095）、odd_state（TradeStatus 2，沒有出處的值）、
	 * amount（金額不符）、mtn（MerchantTradeNo 不符）、merchant（MerchantID 不符）、trade_no（TradeNo 不符）、
	 * timeout（連線逾時）、http500、not_found（綠界查無訂單）、race_paid（查單途中收尾排程已把訂單標成已付款）。
	 */
	function wp_remote_post( string $url, array $args ) {
		$sent = json_decode( (string) ( $args['body'] ?? '' ), true );
		$data = is_array( $sent ) ? \YangSheep\YSCartEcpay\Ecpg\EcpgAesCodec::decrypt( (string) ( $sent['Data'] ?? '' ), V071_KEY, V071_IV ) : null;
		$GLOBALS['ys_queries'][] = [ 'url' => $url, 'data' => $data ];
		ys_mark( 'query:' . json_encode( [ 'url' => $url, 'data' => $data ] ) );
		v071_event( str_ends_with( $url, '/1.0.0/Cashier/QueryTrade' ) ? 'query' : 'remote' );
		$mode = (string) ( $GLOBALS['ys_query_mode'] ?? 'paid' );
		if ( 'timeout' === $mode ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		}
		if ( 'http500' === $mode ) {
			return [ 'code' => 500, 'body' => '' ];
		}
		if ( 'race_paid' === $mode && isset( \YangSheep\Ecommerce\Models\YSOrder::$orders[42] ) ) {
			// 收尾排程在我們查單的同時已經以核心 CAS 把訂單推成 processing。
			\YangSheep\Ecommerce\Models\YSOrder::$orders[42]->status = 'processing';
			// 具名的夾具變更（M05）：核心收尾排程（cron_payment_reconcile）的已付款 CAS 會把查單 DTO 的交易編號併進付款明細
			// （不寫訂單列的 gateway_trade_no）。原替身只改狀態，修正後無法證明是同一筆已入帳；補上這一步，C2 的期望值不變。
			\YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore::$detail['trade_no']         = V071_TRADE_NO;
			\YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore::$detail['gateway_trade_no'] = V071_TRADE_NO;
			v071_event( 'cron_paid' );
		}
		$requested = (string) ( $data['MerchantTradeNo'] ?? '' );
		$query = [
			'RtnCode'    => 1,
			'RtnMsg'     => 'Success',
			'PlatformID' => '',
			'MerchantID' => '3002607',
			'OrderInfo'  => [ 'MerchantTradeNo' => $requested, 'TradeNo' => V071_TRADE_NO, 'TradeAmt' => 1290, 'TradeDate' => '2026/09/10 12:00:00', 'PaymentType' => 'Credit', 'PaymentDate' => '2026/09/10 12:00:05', 'ChargeFee' => 30, 'ProcessFee' => 0, 'TradeStatus' => '1' ],
			'CardInfo'   => [ 'AuthCode' => '777777', 'Gwsr' => 12345678, 'ProcessDate' => '2026/09/10 12:00:05', 'Amount' => 1290, 'Stage' => 0, 'Stast' => 0, 'Staed' => 0, 'Eci' => 5, 'Card6No' => '431195', 'Card4No' => '9876' ],
			'CustomField' => '',
		];
		switch ( $mode ) {
			case 'unpaid':
				$query['OrderInfo']['TradeStatus'] = '0';
				$query['OrderInfo']['PaymentDate'] = '';
				break;
			case 'failed':
				$query['OrderInfo']['TradeStatus'] = '10200095';
				break;
			case 'odd_state':
				$query['OrderInfo']['TradeStatus'] = '2';
				$query['OrderInfo']['PaymentDate'] = '';
				break;
			case 'amount':
				$query['OrderInfo']['TradeAmt'] = 990;
				$query['CardInfo']['Amount']    = 990;
				break;
			case 'mtn':
				$query['OrderInfo']['MerchantTradeNo'] = 'YSOTHER00000000001';
				break;
			case 'merchant':
				$query['MerchantID'] = '2000132';
				break;
			case 'trade_no':
				$query['OrderInfo']['TradeNo'] = '2609101299999999';
				break;
			case 'not_found':
				$query = [ 'RtnCode' => 10200047, 'RtnMsg' => '查無此筆交易', 'MerchantID' => '3002607' ];
				break;
		}
		return [
			'code' => 200,
			'body' => json_encode( [ 'MerchantID' => '3002607', 'RpHeader' => [ 'Timestamp' => 1234567890 ], 'TransCode' => 1, 'TransMsg' => 'Success', 'Data' => \YangSheep\YSCartEcpay\Ecpg\EcpgAesCodec::encrypt( $query, V071_KEY, V071_IV ) ] ),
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
		public static function find( int $id ): ?object { return self::$orders[ $id ] ?? null; }
		public static function forget( int $id ): void { unset( $id ); }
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
	/** 有狀態的核心 lifecycle 替身：只有 pending／offline_payment 能轉 processing，只有 pending 能轉 failed。 */
	final class YSPaymentLifecycleService {
		public static array $calls = [];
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
			// 同一筆 CAS 寫下的純量欄位（gateway_trade_no 等）也落到訂單列上，與核心相同（D-0820）。
			foreach ( (array) ( $options['columns'] ?? [] ) as $column => $value ) {
				$order->{$column} = $value;
			}
			$patch = $options['detail_patch'] ?? null;
			if ( is_callable( $patch ) ) {
				\YangSheep\YSCartEcpay\Support\OrderPaymentDetail::$details[ $order_id ] = $patch( $current );
			}
			self::$calls[] = [ $kind, $order_id, $detail->fields, $reason, true ];
			\v071_event( $kind );
			return [ 'success' => true, 'retryable' => false, 'from' => $from, 'to' => $to, 'message' => '', 'receipt_id' => 'paid' === $kind ? 'receipt-42' : '' ];
		}
		public static function mark_paid( int $order_id, object $detail, string $reason = '', ?callable $guard = null, array $options = [] ): array {
			$r = self::transition( 'paid', $order_id, $detail, $reason, $guard, $options, [ 'pending', 'offline_payment' ], 'processing' );
			\ys_mark( 'lifecycle:paid:' . ( ! empty( $r['success'] ) ? 'ok' : 'refused' ) . ':' . (string) ( $detail->fields['trade_no'] ?? '' ) );
			return $r;
		}
		public static function mark_failed( int $order_id, object $detail, string $reason = '', string $target = 'failed', ?callable $guard = null, array $options = [] ): array {
			unset( $target );
			$r = self::transition( 'failed', $order_id, $detail, $reason, $guard, $options, [ 'pending' ], 'failed' );
			\ys_mark( 'lifecycle:failed:' . ( ! empty( $r['success'] ) ? 'ok' : 'refused' ) );
			return $r;
		}
		/** @return int 某一種成功轉移的次數 */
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
	if ( in_array( '--published-core', (array) ( $GLOBALS['argv'] ?? [] ), true ) ) {
		/** D-0822（F-A）：已發布核心 2.69.9～3.0.1 的清單（v3.0.1 YSPaymentSettlementPolicy.php:109），五個，沒有 refunded。 */
		final class YSPaymentSettlementPolicy {
			public const CLOSED_UNPAID_STATUSES = [ 'cancelled', 'failed', 'timeout', 'abnormal', 'trash' ];
		}
	} elseif ( in_array( '--n7-core', (array) ( $GLOBALS['argv'] ?? [] ), true ) ) {
		/** D-0822（N7）：核心清單混進待付款（pending、offline_payment）與已付款（processing）狀態；外掛要照樣排除。 */
		final class YSPaymentSettlementPolicy {
			public const CLOSED_UNPAID_STATUSES = [ 'cancelled', 'failed', 'timeout', 'abnormal', 'trash', 'refunded', 'pending', 'offline_payment', 'processing' ];
		}
	} elseif ( ! in_array( '--old-core', (array) ( $GLOBALS['argv'] ?? [] ), true ) ) {
		/**
		 * D-0821：核心的「已結束、未付款」清單（2.69.9 起有）。前六個與核心 ac408f4b 相同，多列一個本檔虛構的
		 * v071_archived，證明外掛跟著核心的定義走、不是自己手列。子程序帶 --old-core 時不宣告，模擬沒有這份清單的舊核心。
		 */
		final class YSPaymentSettlementPolicy {
			public const CLOSED_UNPAID_STATUSES = [ 'cancelled', 'failed', 'timeout', 'abnormal', 'trash', 'refunded', 'v071_archived' ];
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	/** 記下完整 context，供 F 段檢查秘密值有沒有進 log。 */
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
		public static function payment_credentials(): array { return [ 'test_mode' => true, 'merchant_id' => '3002607', 'hash_key' => V071_KEY, 'hash_iv' => V071_IV ]; }
	}
	final class ProviderMaintenanceLock {
		public static function reader_lease(): ?object { return (object) [ 'token' => 'fixture-lease' ]; }
		public static function reader_fence( string $token ): bool { unset( $token ); return true; }
	}
	final class OrderPaymentDetail {
		public static array $details = [];
		/** D-0820：true＝模擬 CAS 寫不進去。 */
		public static bool $fail_writes = false;
		public static function read( int $order_id ): ?array { return self::$details[ $order_id ] ?? []; }
		/** 與正式薄層同簽名；有帶預期狀態時，訂單狀態不同就不寫（核心 CAS 的狀態釘選）。 */
		public static function mutate( int $order_id, callable $mutator, ?int $max_attempts = null, bool $ambient_dispatch_guard = true, array $columns = [], ?string $expected_status = null, array $compare_columns = [], array $expected_column_values = [] ): object {
			unset( $max_attempts, $ambient_dispatch_guard, $columns, $compare_columns, $expected_column_values );
			$order    = \YangSheep\Ecommerce\Models\YSOrder::$orders[ $order_id ] ?? null;
			$decision = null;
			$ok       = ! self::$fail_writes
				&& is_object( $order )
				&& ( null === $expected_status || $expected_status === (string) ( $order->status ?? '' ) );
			if ( $ok ) {
				$old = self::$details[ $order_id ] ?? [];
				$next = $mutator( $old, 1, $decision, $order );
				$ok   = is_array( $next );
				if ( $ok ) {
					self::$details[ $order_id ] = $next;
					\ys_mark( 'detail-write' );
				}
			}
			return new class( $ok, isset( $next, $old ) && $next === $old ? 'no_op' : 'updated' ) {
				public function __construct( private bool $ok, private string $outcome ) {}
				public function is_persisted(): bool { return $this->ok; }
				public function get_outcome(): string { return $this->ok ? $this->outcome : 'db_error'; }
			};
		}
	}
}

namespace YangSheep\YSCartEcpay\Payment {
	/**
	 * 回呼歸屬替身（真正的 attempt／CAS 由 v063 對真 Core 驗）；動作別寫進 claim 供斷言。
	 *
	 * D-0820：`$terminal` 模擬派送已收尾。真的 `callback_action_allows_record()` 在派送終態 failed 時只放行
	 * 失敗方向的 claim、終態 success 只放行成功方向（v063 :495-499 對真 Core 斷言過這個形狀）；'' 表示派送
	 * 還開著或舊資料沒有派送紀錄，兩個方向都放行。
	 */
	final class EcpayPaymentAttempt {
		/** 測試裡的訂單都沒有店家處理過的付款；真的那一支由 v124、v125 檢查。 */
		public static function payment_handled_by_store( array $detail, mixed $trade_no, string $merchant_trade_no ): bool { return false; }
		public const ACTION_SUCCESS = 'success';
		public const ACTION_FAILURE = 'failure';
		public static array $claims = [];
		public static string $terminal = '';
		/** 12-04（N9）：這份回呼屬於已歸檔的付款嘗試。 */
		public static bool $historical = false;
		public static function identity_is_discoverable( array $detail, string $mtn ): bool {
			return hash_equals( (string) ( $detail['ecpay_merchant_trade_no'] ?? '' ), $mtn );
		}
		public static function historical_callback_matches( ...$args ): bool { unset( $args ); return self::$historical; }
		public static function callback_claim( object $order, array $detail, string $mtn, int $amount, string $merchant_id, string $environment = '', string $action = self::ACTION_SUCCESS ): ?array {
			self::$claims[] = $action;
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
			return static fn ( array $detail ): bool => hash_equals( (string) ( $detail['ecpay_merchant_trade_no'] ?? '' ), (string) ( $claim['merchant_trade_no'] ?? '' ) );
		}
		public static function callback_detail_patch( array $claim, array $fields = [] ): callable {
			unset( $claim );
			return static fn ( array $detail ): array => array_merge( $detail, $fields );
		}
		public static function callback_lifecycle_options( array $claim, callable $patch, array $columns = [] ): array {
			$columns['gateway_id'] = (string) ( $claim['gateway_id'] ?? '' );
			return [ 'detail_patch' => $patch, 'columns' => $columns, 'expected_column_values' => [ 'gateway_id' => $columns['gateway_id'] ] ];
		}
	}
}

namespace YangSheep\YSCartEcpay\Ecpg {
	if ( in_array( '--no-query-client', (array) ( $GLOBALS['argv'] ?? [] ), true ) ) {
		/** 查單能力不存在的形狀：只有回呼判讀要用的純函式，沒有 query_trade()。 */
		final class EcpgClient {
			public const OUTCOME_SUCCESS          = 'success';
			public const OUTCOME_PROVIDER_FAILED  = 'provider_failed';
			public const OUTCOME_INDETERMINATE    = 'indeterminate';
			public const OUTCOME_REJECTED         = 'rejected';
			public const RTN_PENDING_CONFIRMATION = 10300066;
			public static function parse_result_code( mixed $value ): ?int {
				if ( is_int( $value ) ) {
					return $value >= 0 ? $value : null;
				}
				return is_string( $value ) && 1 === preg_match( '/^(?:0|[1-9][0-9]{0,17})$/D', $value ) ? (int) $value : null;
			}
			public static function trade_status( array $data ): ?string {
				$order_info = $data['OrderInfo'] ?? null;
				return is_array( $order_info ) && array_key_exists( 'TradeStatus', $order_info ) ? (string) $order_info['TradeStatus'] : null;
			}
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
	if ( ! class_exists( \YangSheep\YSCartEcpay\Ecpg\EcpgClient::class, false ) ) {
		require_once $root . '/src/Ecpg/EcpgClient.php';
	}
	require_once $root . '/src/Ecpg/EcpgOrderContext.php';
	require_once $root . '/src/Ecpg/EcpgSettlement.php';
	require_once $root . '/src/Support/InboundVerification.php';
	require_once $root . '/src/Api/EcpgPaymentController.php';

	use YangSheep\Ecommerce\Models\YSCreditCard;
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentEffects;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService;
	use YangSheep\Ecommerce\Utils\YSLogger;
	use YangSheep\YSCartEcpay\Api\EcpgPaymentController;
	use YangSheep\YSCartEcpay\Ecpg\EcpgAesCodec;
	use YangSheep\YSCartEcpay\Ecpg\EcpgSettlement;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt;
	use YangSheep\YSCartEcpay\Support\OrderPaymentDetail;

	$reset = static function ( string $mode = 'paid', string $status = 'pending' ): object {
		$detail = [ 'mer_trade_no' => V071_MTN, 'ecpay_merchant_trade_no' => V071_MTN, 'ecpay_charged_amount' => 1290, 'payment_provider' => 'ecpay', 'payment_method' => 'ys_ec_ecpay_ecpg_credit', 'ecpay_merchant_id' => '3002607', 'ecpay_environment' => 'stage', 'ecpay_ecpg_flow' => 'bind', 'ecpay_ecpg_member_id' => 'YSC7' ];
		$order  = (object) [ 'id' => 42, 'order_number' => 'YS-42', 'total' => '1290', 'status' => $status, 'customer_id' => 7, 'user_id' => 70, 'gateway_id' => 'ys_ec_ecpay_ecpg_credit', 'payment_method' => 'ys_ec_ecpay_ecpg_credit', 'payment_detail' => json_encode( $detail ) ];
		YSOrder::$orders                  = [ 42 => $order ];
		OrderPaymentDetail::$details      = [ 42 => $detail ];
		OrderPaymentDetail::$fail_writes  = false;
		EcpayPaymentAttempt::$terminal    = '';
		EcpayPaymentAttempt::$historical  = false;
		YSPaymentLifecycleService::$calls = [];
		YSPaymentEffects::$effects        = [];
		YSPaymentDetailStore::$detail     = [ '_ys_payment_effects' => [ 'receipt-42' => [ 'target' => 'processing', 'effects' => [] ] ] ];
		YSCreditCard::$created            = [];
		YSLogger::$entries                = [];
		EcpayPaymentAttempt::$claims      = [];
		$GLOBALS['ys_events']             = [];
		$GLOBALS['ys_queries']            = [];
		$GLOBALS['ys_query_mode']         = $mode;
		$GLOBALS['wpdb']->row             = (object) [ 'id' => 42 ];
		return $order;
	};
	$success = static function ( array $overrides = [] ): array {
		return array_replace_recursive( [
			'RtnCode'          => 1,
			'RtnMsg'           => 'Success',
			'PlatformID'       => '',
			'MerchantID'       => '3002607',
			'MerchantMemberID' => 'YSC7',
			'BindCardID'       => V071_BIND_CARD_ID,
			'CardInfo'         => [ 'Card6No' => '431195', 'Card4No' => '9876', 'CardValidYY' => '28', 'CardValidMM' => '12', 'AuthCode' => '777777', 'Gwsr' => 12345678, 'Amount' => 1290, 'Eci' => 5 ],
			'OrderInfo'        => [ 'MerchantTradeNo' => V071_MTN, 'TradeNo' => V071_TRADE_NO, 'TradeAmt' => 1290, 'PaymentType' => 'Credit', 'TradeDate' => '2026/09/10 12:00:00', 'TradeStatus' => '1' ],
		], $overrides );
	};
	$failure = static function () use ( $success ): array {
		$data = $success( [ 'RtnCode' => 10100252, 'RtnMsg' => '額度不足', 'OrderInfo' => [ 'TradeStatus' => '0' ] ] );
		unset( $data['BindCardID'] );
		return $data;
	};
	$envelope = static function ( array $data ): string {
		return json_encode( [ 'MerchantID' => '3002607', 'RpHeader' => [ 'Timestamp' => 1234564848 ], 'TransCode' => 1, 'TransMsg' => 'Success', 'Data' => EcpgAesCodec::encrypt( $data, V071_KEY, V071_IV ) ] );
	};
	$query_urls = static fn (): array => array_values( array_map( static fn ( array $q ): string => (string) $q['url'], $GLOBALS['ys_queries'] ) );
	$warnings   = static fn (): int => count( array_filter( YSLogger::$entries, static fn ( array $e ): bool => 'warning' === $e[0] || 'error' === $e[0] ) );
	$QUERY_URL  = 'https://ecpayment-stage.ecpay.com.tw/1.0.0/Cashier/QueryTrade';

	// ── 子程序 ─────────────────────────────────────────────────────────────────
	if ( isset( $argv[1] ) && '--child' === $argv[1] ) {
		$scenario             = (string) $argv[2];
		$GLOBALS['ys_marker'] = (string) $argv[3];
		// D-0822：記下這個子程序載入的核心清單（沒有＝absent），結束時（controller 會 exit）記下記號的最終內容。
		ys_mark( 'core:' . ( class_exists( \YangSheep\Ecommerce\Services\Payment\YSPaymentSettlementPolicy::class, false ) ? implode( ',', \YangSheep\Ecommerce\Services\Payment\YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES ) : 'absent' ) );
		register_shutdown_function( static function (): void {
			ys_mark( 'end-marker:' . json_encode( OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? null ) );
			// 12-04（N9）：結束時「沒有套用到訂單的付款」記錄。
			ys_mark( 'end-late:' . json_encode( OrderPaymentDetail::$details[42]['ecpay_ecpg_late_paid'] ?? null ) );
		} );
		switch ( $scenario ) {
			case 'no-query-success':
			case 'no-query-failure':
				$order = $reset( 'paid' );
				$r = EcpgSettlement::apply( $order, 'no-query-success' === $scenario ? $success() : $failure(), 'ecpg_return', [ 'merchant_id' => '3002607', 'environment' => 'stage' ] );
				ys_mark( 'result:' . json_encode( $r ) );
				ys_mark( 'calls:' . count( YSPaymentLifecycleService::$calls ) );
				exit( 0 );
			case 'return-paid':
			case 'return-timeout':
			case 'return-unpaid':
			case 'return-amount':
				$reset( substr( $scenario, 7 ) );
				( new EcpgPaymentController() )->return_notify( new WP_REST_Request( [], $envelope( $success() ) ) );
				exit( 97 );
			case 'result-timeout':
				$reset( 'timeout' );
				( new EcpgPaymentController() )->order_result( new WP_REST_Request( [ 'ResultData' => $envelope( $success() ) ] ) );
				exit( 97 );
			case 'result-fail-but-paid':
				$reset( 'paid' );
				( new EcpgPaymentController() )->order_result( new WP_REST_Request( [ 'ResultData' => $envelope( $failure() ) ] ) );
				exit( 97 );
			case 'result-fail-not-established':
				$reset( 'failed' );
				( new EcpgPaymentController() )->order_result( new WP_REST_Request( [ 'ResultData' => $envelope( $failure() ) ] ) );
				exit( 97 );
			case 'result-fail-processing':
				$reset( 'unpaid' );
				( new EcpgPaymentController() )->order_result( new WP_REST_Request( [ 'ResultData' => $envelope( $failure() ) ] ) );
				exit( 97 );
			case 'return-fail-processing':
				$reset( 'unpaid' );
				( new EcpgPaymentController() )->return_notify( new WP_REST_Request( [], $envelope( $failure() ) ) );
				exit( 97 );
			// D-0820（P2-1）：已失敗訂單（派送已收尾成失敗）收到成功回呼、查單已付款；已失敗訂單收到失敗回呼。
			case 'return-closed-paid':
				$reset( 'paid', 'failed' );
				EcpayPaymentAttempt::$terminal = 'failed';
				( new EcpgPaymentController() )->return_notify( new WP_REST_Request( [], $envelope( $success() ) ) );
				exit( 97 );
			case 'result-closed-paid':
				$reset( 'paid', 'failed' );
				EcpayPaymentAttempt::$terminal = 'failed';
				( new EcpgPaymentController() )->order_result( new WP_REST_Request( [ 'ResultData' => $envelope( $success() ) ] ) );
				exit( 97 );
			case 'return-closed-failure':
				$reset( 'failed', 'failed' );
				EcpayPaymentAttempt::$terminal = 'failed';
				( new EcpgPaymentController() )->return_notify( new WP_REST_Request( [], $envelope( $failure() ) ) );
				exit( 97 );
			// D-0821：已取消訂單收到查單證實的付款；已退款訂單重送當初那筆付款（P3-11）。
			case 'return-cancelled-paid':
				$reset( 'paid', 'cancelled' );
				EcpayPaymentAttempt::$terminal = 'failed';
				( new EcpgPaymentController() )->return_notify( new WP_REST_Request( [], $envelope( $success() ) ) );
				exit( 97 );
			case 'return-closed-replay':
			case 'result-closed-replay':
				$order = $reset( 'paid', 'refunded' );
				$order->gateway_trade_no = V071_TRADE_NO;
				EcpayPaymentAttempt::$terminal = 'success';
				if ( 'return-closed-replay' === $scenario ) {
					( new EcpgPaymentController() )->return_notify( new WP_REST_Request( [], $envelope( $success() ) ) );
				} else {
					( new EcpgPaymentController() )->order_result( new WP_REST_Request( [ 'ResultData' => $envelope( $success() ) ] ) );
				}
				exit( 97 );
			// D-0821：舊核心（--old-core，沒有核心清單）走外掛的備援清單。
			case 'old-core-cancelled-paid':
			case 'old-core-archived-paid':
				$order = $reset( 'paid', 'old-core-cancelled-paid' === $scenario ? 'cancelled' : 'v071_archived' );
				$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
				ys_mark( 'result:' . json_encode( $r ) );
				ys_mark( 'marker:' . json_encode( OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? null ) );
				ys_mark( 'policy:' . ( class_exists( \YangSheep\Ecommerce\Services\Payment\YSPaymentSettlementPolicy::class, false ) ? 'present' : 'absent' ) );
				exit( 0 );
			// D-0822（F-A）：配 --published-core（清單沒有 refunded）。refunded 訂單收到另一筆付款（已存不同 TradeNo／沒有已存）。
			// D-0823（N-2）：return-refunded-other-trade 另配 --old-core（沒有核心清單）跑 FA3。
			case 'return-refunded-other-trade':
			case 'return-refunded-no-trade':
				$order = $reset( 'paid', 'refunded' );
				$order->gateway_trade_no       = 'return-refunded-other-trade' === $scenario ? '2609101299990000' : '';
				EcpayPaymentAttempt::$terminal = 'return-refunded-other-trade' === $scenario ? 'success' : '';
				if ( 'return-refunded-other-trade' === $scenario ) {
					// 12-05 第六顆裁定 2：站內付已退款訂單要訂單列與付款明細都記另一筆才算確定重複付款（續約扣款被拒的列不算）。
					// 具名的夾具變更：付款明細補記付清的那一筆（另一筆），FA2／FA3 的斷言（CRITICAL 寫重複付款）不變。
					YSPaymentDetailStore::$detail['trade_no']         = '2609101299990000';
					YSPaymentDetailStore::$detail['gateway_trade_no'] = '2609101299990000';
					// 具名的夾具變更（12-05 非作者終審 K-01）：付清那一筆的成功欄位。
					YSPaymentDetailStore::$detail = array_merge( YSPaymentDetailStore::$detail, [ 'trade_status' => '1', 'response_code' => '1', 'payment_type' => 'credit_card', 'paid_amount' => 1290.0 ] );
				}
				( new EcpgPaymentController() )->return_notify( new WP_REST_Request( [], $envelope( $success() ) ) );
				exit( 97 );
			// D-0822（F-B）：核心續約扣款被拒的形狀——failed、已存 TradeNo 等於回呼（mark_failed 寫的）、派送收尾成 failed。
			case 'return-renewal-declined-paid':
			case 'result-renewal-declined-paid':
			case 'return-renewal-declined-timeout':
				$order = $reset( 'return-renewal-declined-timeout' === $scenario ? 'timeout' : 'paid', 'failed' );
				$order->gateway_trade_no       = V071_TRADE_NO;
				EcpayPaymentAttempt::$terminal = 'failed';
				if ( 'result-renewal-declined-paid' === $scenario ) {
					( new EcpgPaymentController() )->order_result( new WP_REST_Request( [ 'ResultData' => $envelope( $success() ) ] ) );
				} else {
					( new EcpgPaymentController() )->return_notify( new WP_REST_Request( [], $envelope( $success() ) ) );
				}
				exit( 97 );
			// D-0822（N7）：配 --n7-core（核心清單混進 pending、offline_payment、processing）。
			case 'n7-states':
				$states = ( new ReflectionMethod( EcpgSettlement::class, 'closed_unpaid_states' ) )->invoke( null );
				ys_mark( 'states:' . json_encode( array_keys( (array) $states ) ) );
				exit( 0 );
			case 'n7-pending-closed-dispatch':
				$order = $reset( 'paid', 'pending' );
				EcpayPaymentAttempt::$terminal = 'failed';
				$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
				ys_mark( 'result:' . json_encode( $r ) );
				ys_mark( 'calls:' . count( YSPaymentLifecycleService::$calls ) );
				ys_mark( 'order:' . (string) $order->status );
				ys_mark( 'claims:' . implode( ',', EcpayPaymentAttempt::$claims ) );
				ys_mark( 'marker:' . json_encode( OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? null ) );
				exit( 0 );
			// 12-04 裁定 J-04(1)：派送已結算成失敗、訂單還在待付款時的晚到成功回呼（ReturnURL）。
			case 'return-pending-closed-dispatch':
			case 'return-pending-closed-dispatch-unpaid':
				$reset( 'return-pending-closed-dispatch' === $scenario ? 'paid' : 'unpaid', 'pending' );
				EcpayPaymentAttempt::$terminal = 'failed';
				( new EcpgPaymentController() )->return_notify( new WP_REST_Request( [], $envelope( $success() ) ) );
				exit( 97 );
			// 12-04 裁定（N9）：已歸檔付款嘗試回報已付款（ReturnURL）。
			case 'return-archived-paid':
			case 'return-archived-timeout':
			case 'return-archived-write-fails':
				$reset( 'return-archived-timeout' === $scenario ? 'timeout' : 'paid', 'pending' );
				EcpayPaymentAttempt::$historical = true;
				OrderPaymentDetail::$fail_writes = 'return-archived-write-fails' === $scenario;
				( new EcpgPaymentController() )->return_notify( new WP_REST_Request( [], $envelope( $success() ) ) );
				exit( 97 );
			case 'n7-processing-vault-pending':
				$order = $reset( 'paid', 'processing' );
				$order->gateway_trade_no       = V071_TRADE_NO;
				EcpayPaymentAttempt::$terminal = 'success';
				$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
				ys_mark( 'result:' . json_encode( $r ) );
				ys_mark( 'calls:' . count( YSPaymentLifecycleService::$calls ) );
				ys_mark( 'order:' . (string) $order->status );
				exit( 0 );
		}
		fwrite( STDERR, 'unknown scenario' );
		exit( 98 );
	}

	$pass   = 0;
	$fail   = 0;
	require_once __DIR__ . '/fixtures/child_output.php';
	$child  = []; // 最近一個子行程；檢查沒過時印一次。
	$assert = static function ( bool $ok, string $label, mixed $detail = null ) use ( &$pass, &$fail, &$child ): void {
		if ( $ok ) { ++$pass; echo "  PASS  {$label}\n"; return; }
		++$fail; echo "  FAIL  {$label}" . ( null === $detail ? '' : ' -- ' . json_encode( $detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n" . ecpay_child_output( $child );
		$child = [];
	};
	// D-0822：第三個參數由 bool $old_core 改成核心替身的變體名（''＝本檔預設、'old'、'published'、'n7'）。
	$run = static function ( string $scenario, bool $no_query_client = false, string $core = '' ) use ( &$child ): array {
		$marker = tempnam( sys_get_temp_dir(), 'ys-v071-' );
		file_put_contents( $marker, '' );
		$command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir() ];
		// 子行程用 -n 起，父行程外掛載入的 openssl 要再載一次；內建在 PHP 裡的（Linux 找不到 openssl.so）不用。
		if ( extension_loaded( 'openssl' ) && ( 'Windows' === PHP_OS_FAMILY || is_file( ini_get( 'extension_dir' ) . '/openssl.so' ) ) ) {
			$command = array_merge( $command, [ '-d', 'extension_dir="' . (string) ini_get( 'extension_dir' ) . '"', '-d', 'extension=openssl' ] );
		}
		$command = array_merge( $command, [ '-d', 'display_errors=stderr', '-d', 'error_reporting=' . E_ALL, __FILE__, '--child', $scenario, $marker ] );
		if ( $no_query_client ) {
			$command[] = '--no-query-client';
		}
		if ( '' !== $core ) {
			$command[] = '--' . $core . '-core';
		}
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
		$child = [ $scenario => [ 'exit' => $exit, 'stderr' => $stderr, 'log' => $find( 'log:' ), 'stdout' => $stdout ] ];
		return [ 'stdout' => $stdout, 'stderr' => $stderr, 'exit' => $exit, 'lines' => $lines, 'claims' => $find( 'claims:' ), 'status' => $find( 'status:' ), 'paid_ok' => $find( 'lifecycle:paid:ok' ), 'failed_ok' => $find( 'lifecycle:failed:ok' ), 'lifecycle' => $find( 'lifecycle:' ), 'redirect' => $find( 'redirect:' ), 'query' => $find( 'query:' ), 'result' => $find( 'result:' ), 'calls' => $find( 'calls:' ), 'logs' => $find( 'log:' ), 'marker' => $find( 'marker:' ), 'policy' => $find( 'policy:' ), 'core' => $find( 'core:' ), 'end_marker' => $find( 'end-marker:' ), 'states' => $find( 'states:' ), 'order' => $find( 'order:' ), 'vault' => $find( 'vault:' ), 'end_late' => $find( 'end-late:' ) ];
	};
	$all_logs = [];
	$keep_logs = static function () use ( &$all_logs ): void {
		foreach ( YSLogger::$entries as $entry ) {
			$all_logs[] = $entry;
		}
	};

	echo "## v071 ECPG callback provider query (H-4)\n";

	// ── A. 成功回呼 ─────────────────────────────────────────────────────────────
	$order = $reset( 'paid' );
	$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	$assert( 'paid' === $r['status'] && 1 === YSPaymentLifecycleService::successes( 'paid' ), 'A1 ReturnURL success + QueryTrade paid → paid once', $r );
	$assert( [ $QUERY_URL ] === $query_urls() && V071_MTN === ( $GLOBALS['ys_queries'][0]['data']['MerchantTradeNo'] ?? null ) && '3002607' === ( $GLOBALS['ys_queries'][0]['data']['MerchantID'] ?? null ), 'A2 exactly one QueryTrade on the ecpayment domain for this MerchantTradeNo', $GLOBALS['ys_queries'] );
	$assert( [ 'query', 'paid' ] === $GLOBALS['ys_events'], 'A3 the query happens before mark_paid', $GLOBALS['ys_events'] );
	$keep_logs();

	$order = $reset( 'paid' );
	$r = EcpgSettlement::apply( $order, $success(), 'ecpg_result' );
	$assert( 'paid' === $r['status'] && [ 'query', 'paid' ] === $GLOBALS['ys_events'], 'A4 OrderResultURL success is also verified by QueryTrade before mark_paid', [ $r, $GLOBALS['ys_events'] ] );
	$keep_logs();

	foreach ( [ 'amount' => 'A5 query amount ≠ charged amount', 'mtn' => 'A6 query MerchantTradeNo differs', 'merchant' => 'A7 query MerchantID differs', 'trade_no' => 'A8 query TradeNo differs from the callback' ] as $mode => $label ) {
		$order = $reset( $mode );
		$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
		// 具名的期望變更（M05）：原本斷言 rejected（ReturnURL 照樣 ACK）。回報已付款、查單卻不符，不是業務拒絕：
		// 改成 unapplied（可重送）。不轉移、不存卡、訂單仍 pending、記 warning 不變。
		$assert( 'unapplied' === $r['status'] && true === $r['retryable'] && [] === YSPaymentLifecycleService::$calls && [] === YSCreditCard::$created && 'pending' === $order->status && $warnings() >= 1, $label . ' → not marked paid (M05 named change: unapplied, retryable), no vault, warning logged', [ $r, YSPaymentLifecycleService::$calls, YSLogger::$entries ] );
		$keep_logs();
	}

	foreach ( [ 'unpaid' => 'A9 query says unpaid (TradeStatus 0)', 'timeout' => 'A10 query timed out', 'http500' => 'A11 query HTTP 500', 'not_found' => 'A12 provider cannot find the trade' ] as $mode => $label ) {
		$order = $reset( $mode );
		$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
		$assert( 'unverified' === $r['status'] && true === $r['retryable'] && [] === YSPaymentLifecycleService::$calls && [] === YSCreditCard::$created && 'pending' === $order->status, $label . ' → unverified (retryable), order untouched for the settlement job', [ $r, YSPaymentLifecycleService::$calls ] );
		$keep_logs();
	}

	// ── B. 失敗回呼 ─────────────────────────────────────────────────────────────
	// B-0050：偽造（或過早）的失敗回呼遇到查單 0（未付款／處理中，例如 3D 驗證未完成）不准標失敗。
	foreach ( [ 'ecpg_return' => 'B1 forged failure (ReturnURL) + query TradeStatus 0', 'ecpg_result' => 'B1r forged failure (OrderResultURL) + query TradeStatus 0' ] as $source => $label ) {
		$order = $reset( 'unpaid' );
		$r = EcpgSettlement::apply( $order, $failure(), $source );
		$assert( 'unverified' === $r['status'] && true === $r['retryable'] && [] === YSPaymentLifecycleService::$calls && 'pending' === $order->status && [ 'query' ] === $GLOBALS['ys_events'], $label . ' (still processing) → never failed, unverified for resend or the settlement job', [ $r, YSPaymentLifecycleService::$calls, $GLOBALS['ys_events'] ] );
		$keep_logs();
	}
	$order = $reset( 'failed' );
	$r = EcpgSettlement::apply( $order, $failure(), 'ecpg_return' );
	$assert( 'failed' === $r['status'] && 1 === YSPaymentLifecycleService::successes( 'failed' ) && 0 === YSPaymentLifecycleService::successes( 'paid' ) && [ 'query', 'failed' ] === $GLOBALS['ys_events'], 'B2 failure + query TradeStatus 10200095 (not established) → marked failed after the query', [ $r, $GLOBALS['ys_events'] ] );
	$keep_logs();
	$order = $reset( 'odd_state' );
	$r = EcpgSettlement::apply( $order, $failure(), 'ecpg_return' );
	$assert( 'unverified' === $r['status'] && true === $r['retryable'] && [] === YSPaymentLifecycleService::$calls && 'pending' === $order->status, 'B9 failure + a TradeStatus with no documented meaning → never failed, unverified', [ $r, YSPaymentLifecycleService::$calls ] );
	$keep_logs();

	$order = $reset( 'paid' );
	$r = EcpgSettlement::apply( $order, $failure(), 'ecpg_result' );
	$paid_call = YSPaymentLifecycleService::$calls[0] ?? [];
	$assert( 'paid' === $r['status'] && 1 === YSPaymentLifecycleService::successes( 'paid' ) && 0 === YSPaymentLifecycleService::successes( 'failed' ) && 'processing' === $order->status, 'B3 forged/stale failure while the provider says paid → handled as success, never failed', [ $r, YSPaymentLifecycleService::$calls ] );
	$assert( 'paid' === ( $paid_call[0] ?? '' ) && V071_TRADE_NO === ( $paid_call[2]['trade_no'] ?? null ) && 1290.0 === ( $paid_call[2]['paid_amount'] ?? null ) && in_array( EcpayPaymentAttempt::ACTION_SUCCESS, EcpayPaymentAttempt::$claims, true ), 'B4 the paid transition uses the provider trade number/amount and a success claim', [ $paid_call, EcpayPaymentAttempt::$claims ] );
	$keep_logs();

	foreach ( [ 'timeout' => 'B5 failure + query timed out', 'http500' => 'B6 failure + query HTTP 500' ] as $mode => $label ) {
		$order = $reset( $mode );
		$r = EcpgSettlement::apply( $order, $failure(), 'ecpg_return' );
		$assert( 'unverified' === $r['status'] && true === $r['retryable'] && [] === YSPaymentLifecycleService::$calls && 'pending' === $order->status, $label . ' → no status change, left to the settlement job', [ $r, YSPaymentLifecycleService::$calls ] );
		$keep_logs();
	}
	foreach ( [ 'amount' => 'B7 failure + query amount mismatch', 'mtn' => 'B8 failure + query MerchantTradeNo mismatch' ] as $mode => $label ) {
		$order = $reset( $mode );
		$r = EcpgSettlement::apply( $order, $failure(), 'ecpg_return' );
		$assert( 'failed' !== $r['status'] && 'paid' !== $r['status'] && [] === YSPaymentLifecycleService::$calls && 'pending' === $order->status && $warnings() >= 1, $label . ' → not marked failed, warning logged', [ $r, YSPaymentLifecycleService::$calls ] );
		$keep_logs();
	}

	// ── C. 重放與並行 ───────────────────────────────────────────────────────────
	$order = $reset( 'paid' );
	$r1 = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	$r2 = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	// 具名的期望變更（D-0820 P2-1）：原本斷言兩次回呼各查一次單（2 次）。訂單已付款、TradeNo 與已存的相同、
	// 卡也存好了，第二次就是重送，不再查單，所以改成只有第一次查單（1 次）。轉移次數與存卡次數不變。
	$assert( 'paid' === $r1['status'] && 'already_paid' === $r2['status'] && 1 === YSPaymentLifecycleService::successes( 'paid' ) && 1 === count( YSCreditCard::$created ) && [ $QUERY_URL ] === $query_urls(), 'C1 the same callback twice → only the first is verified (D-0820: the replay of a settled payment is not re-queried), one paid transition, one vaulted card', [ $r1, $r2, YSPaymentLifecycleService::$calls, $query_urls() ] );
	$keep_logs();

	$order = $reset( 'race_paid' );
	$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	$assert( 'already_paid' === $r['status'] && 0 === YSPaymentLifecycleService::successes( 'paid' ) && 'processing' === $order->status && [ 'query', 'cron_paid' ] === $GLOBALS['ys_events'], 'C2 callback racing the settlement job → the job wins, the callback does not transition again', [ $r, $GLOBALS['ys_events'] ] );
	$keep_logs();

	$order = $reset( 'race_paid' );
	$r = EcpgSettlement::apply( $order, $failure(), 'ecpg_return' );
	$assert( 'failed' !== $r['status'] && 0 === YSPaymentLifecycleService::successes( 'failed' ) && 'processing' === $order->status, 'C3 a failure callback racing a paid settlement never pushes the order to failed', [ $r, YSPaymentLifecycleService::$calls ] );
	$keep_logs();

	// ── P. D-0820（P2-1）：訂單已有定論時不再查單 ─────────────────────────────────
	// 已付款：狀態在已付款／履約、gateway_trade_no 等於回呼 TradeNo；$vaulted＝這張收據的存卡已完成。
	$settle_paid = static function ( object $order, bool $vaulted = true ): void {
		$order->status           = 'processing';
		$order->gateway_trade_no = V071_TRADE_NO;
		if ( $vaulted ) {
			YSPaymentEffects::$effects = [ 'ecpg_card_vault' => [ 'state' => 'done' ] ];
			YSPaymentDetailStore::$detail['_ys_payment_effects']['receipt-42']['effects'] = YSPaymentEffects::$effects;
		}
	};
	$criticals = static fn (): array => array_values( array_filter( YSLogger::$entries, static fn ( array $e ): bool => 'error' === $e[0] && str_starts_with( $e[1], 'CRITICAL' ) ) );
	$marker_of = static fn (): mixed => OrderPaymentDetail::$details[42]['ecpay_ecpg_paid_after_close'] ?? null;

	$order = $reset( 'paid' );
	$settle_paid( $order );
	$replays = [];
	foreach ( [ 'ecpg_return', 'ecpg_result', 'ecpg_return' ] as $source ) {
		$replays[] = EcpgSettlement::apply( $order, $success(), $source )['status'];
	}
	$assert( [ 'already_paid', 'already_paid', 'already_paid' ] === $replays && [] === $query_urls() && 0 === YSPaymentLifecycleService::successes( 'paid' ) && [] === YSCreditCard::$created && 'processing' === $order->status, 'P1 paid order (same TradeNo, card already vaulted) replayed 3 times → 0 queries, 0 transitions, 0 cards', [ $replays, $query_urls(), YSPaymentLifecycleService::$calls, YSCreditCard::$created ] );
	$keep_logs();

	$order = $reset( 'paid' );
	$settle_paid( $order, false );
	$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	$assert( 'already_paid' === $r['status'] && 'done' === $r['vault'] && [ $QUERY_URL ] === $query_urls() && 1 === count( YSCreditCard::$created ), 'P2 paid order whose card vault is not done yet → still queried and vaulted (keeps v058 A8d/A8e/B7)', [ $r, $query_urls(), YSCreditCard::$created ] );
	$keep_logs();

	$order = $reset( 'paid' );
	$settle_paid( $order );
	$order->gateway_trade_no = '2609101299990000';
	$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	$assert( [ $QUERY_URL ] === $query_urls() && 0 === YSPaymentLifecycleService::successes( 'paid' ), 'P3 paid order but the callback TradeNo differs from the stored one → still queried', [ $r, $query_urls() ] );
	$keep_logs();

	$order = $reset( 'paid' );
	$settle_paid( $order, false );
	$no_card = $success();
	unset( $no_card['BindCardID'] );
	$r = EcpgSettlement::apply( $order, $no_card, 'ecpg_return' );
	$assert( 'already_paid' === $r['status'] && [] === $query_urls() && [] === YSCreditCard::$created, 'P4 paid order replay that carries no card to vault → no query', [ $r, $query_urls() ] );
	$keep_logs();

	foreach ( [ 'failed', 'timeout', 'cancelled' ] as $status ) {
		$order = $reset( 'failed', $status );
		$r1 = EcpgSettlement::apply( $order, $failure(), 'ecpg_return' );
		$r2 = EcpgSettlement::apply( $order, $failure(), 'ecpg_result' );
		$assert( 'rejected' === $r1['status'] && 'rejected' === $r2['status'] && false === $r1['retryable'] && [] === $query_urls() && [] === YSPaymentLifecycleService::$calls && $status === $order->status, "P5 {$status} order + failure callback (twice) → no query, rejected (ReturnURL answers 1|OK as before H-4)", [ $r1, $r2, $query_urls() ] );
		$keep_logs();
	}

	$order = $reset( 'paid' );
	$settle_paid( $order );
	$r = EcpgSettlement::apply( $order, $failure(), 'ecpg_result' );
	$assert( 'already_paid' === $r['status'] && [] === $query_urls() && [] === YSPaymentLifecycleService::$calls && [] === YSCreditCard::$created && 'processing' === $order->status, 'P6 paid order + failure callback → already paid (idempotent), no query, no transition', [ $r, $query_urls(), YSPaymentLifecycleService::$calls ] );
	$keep_logs();

	$order = $reset( 'paid', 'failed' );
	EcpayPaymentAttempt::$terminal = 'failed';
	$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	$paid_call = YSPaymentLifecycleService::$calls[0] ?? [];
	$marker    = $marker_of();
	$assert( 'paid_after_close' === $r['status'] && false === $r['retryable'] && 'skipped' === $r['vault'] && [ $QUERY_URL ] === $query_urls() && 'failed' === $order->status && 0 === YSPaymentLifecycleService::successes( 'paid' ) && [] === YSCreditCard::$created, 'P7 failed order (attempt closed as failed) + success callback + query paid → paid_after_close, order stays failed, no card', [ $r, $query_urls(), YSPaymentLifecycleService::$calls ] );
	$assert( 1 === count( YSPaymentLifecycleService::$calls ) && 'paid' === ( $paid_call[0] ?? '' ) && false === ( $paid_call[4] ?? null ) && V071_TRADE_NO === ( $paid_call[2]['trade_no'] ?? null ) && 1290.0 === ( $paid_call[2]['paid_amount'] ?? null ), 'P8 the verified payment goes through the core mark_paid path, which the closed status refuses (the core keeps its own late-payment record)', [ YSPaymentLifecycleService::$calls ] );
	$assert( is_array( $marker ) && 1 === count( $marker ) && V071_TRADE_NO === ( $marker[0]['trade_no'] ?? null ) && 1290 === ( $marker[0]['amount'] ?? null ) && 'ecpg_return' === ( $marker[0]['source'] ?? null ) && 1 === count( $criticals() ), 'P9 a durable replay marker is saved and one CRITICAL log asks for manual reconciliation', [ $marker, YSLogger::$entries ] );
	$keep_logs();
	$r2 = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	$r3 = EcpgSettlement::apply( $order, $success(), 'ecpg_result' );
	$assert( 'paid_after_close' === $r2['status'] && 'paid_after_close' === $r3['status'] && [ $QUERY_URL ] === $query_urls() && 1 === count( YSPaymentLifecycleService::$calls ) && 1 === count( (array) $marker_of() ) && 1 === count( $criticals() ), 'P10 the same callback replayed twice → no further query, lifecycle call, marker or CRITICAL log', [ $r2, $r3, $query_urls(), YSPaymentLifecycleService::$calls ] );
	$keep_logs();

	foreach ( [ 'unpaid' => 'query TradeStatus 0', 'timeout' => 'query timed out', 'failed' => 'query 10200095' ] as $mode => $label ) {
		$order = $reset( $mode, 'failed' );
		EcpayPaymentAttempt::$terminal = 'failed';
		$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
		$assert( 'unverified' === $r['status'] && true === $r['retryable'] && [ $QUERY_URL ] === $query_urls() && [] === YSPaymentLifecycleService::$calls && null === $marker_of() && 'failed' === $order->status, "P11 failed order + success callback + {$label} → unverified, nothing recorded", [ $r, YSPaymentLifecycleService::$calls, $marker_of() ] );
		$keep_logs();
	}

	$order = $reset( 'amount', 'failed' );
	EcpayPaymentAttempt::$terminal = 'failed';
	$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	// 具名的期望變更（M05）：原本斷言 rejected。已結束訂單收到回報已付款的回呼、查單金額不符：沒有記到這張訂單，
	// 改成 unapplied（可重送，ReturnURL 不 ACK）。查一次單、不轉移、不留記號不變。
	$assert( 'unapplied' === $r['status'] && true === $r['retryable'] && [ $QUERY_URL ] === $query_urls() && [] === YSPaymentLifecycleService::$calls && null === $marker_of(), 'P12 failed order + success callback + query amount mismatch → unapplied (M05 named change), nothing recorded', [ $r, $marker_of() ] );
	$keep_logs();

	$order = $reset( 'paid', 'timeout' );
	$r = EcpgSettlement::apply( $order, $success(), 'ecpg_result' );
	$assert( 'paid_after_close' === $r['status'] && 'timeout' === $order->status && 1 === count( (array) $marker_of() ) && [ $QUERY_URL ] === $query_urls(), 'P13 timed-out order whose claim still binds (no closed dispatch) + success + query paid → the same paid_after_close handling', [ $r, $marker_of() ] );
	$keep_logs();

	$order = $reset( 'paid', 'failed' );
	EcpayPaymentAttempt::$terminal = 'failed';
	OrderPaymentDetail::$fail_writes = true;
	$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	$assert( 'persist_failed' === $r['status'] && true === $r['retryable'] && 'failed' === $order->status && null === $marker_of(), 'P14 replay marker cannot be saved → persist_failed so ECPay resends', [ $r ] );
	$keep_logs();

	// 具名的期望變更（D-0821，審件 P3-11）：D-0820 時這格斷言「已存 TradeNo 等於回呼的已結束訂單」照原本的路徑走
	// （查單、記 CRITICAL、persist_failed），ReturnURL 回 500，綠界會一直重送。gateway_trade_no 只有核心已付款的 CAS
	// 會寫，相同就是當初那筆已入帳的付款重送：改成不查單、不交核心、不記 CRITICAL，回 already_paid（ReturnURL 1|OK）。
	// 具名的期望變更（D-0822，裁定 6.2）：刪掉 failed 那一格（$terminal = ''，派送沒收尾的 failed 加已存 TradeNo）。核心
	// 續約扣款被拒時 mark_failed 也會寫 gateway_trade_no，現實裡 failed 加已存 TradeNo 的派送一定收尾成 failed，這一格
	// 釘的是不存在的形狀；改由下面 FB1～FB3 用現實形狀守。cancelled、refunded（派送終局 success）兩格保留。
	foreach ( [ 'cancelled' => 'success', 'refunded' => 'success' ] as $status => $terminal ) {
		$order = $reset( 'paid', $status );
		$order->gateway_trade_no       = V071_TRADE_NO;
		EcpayPaymentAttempt::$terminal = $terminal;
		$r1 = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
		$r2 = EcpgSettlement::apply( $order, $success(), 'ecpg_result' );
		$assert( 'already_paid' === $r1['status'] && 'already_paid' === $r2['status'] && 'skipped' === $r1['vault'] && false === $r1['retryable'] && [] === $query_urls() && [] === YSPaymentLifecycleService::$calls && null === $marker_of() && 0 === $warnings() && [] === YSCreditCard::$created && $status === $order->status, "P15 {$status} order replaying its original payment (stored TradeNo equals the callback) → already_paid, no query, no core call, no CRITICAL (D-0821 P3-11: named expectation change)", [ $r1, $r2, $query_urls(), YSPaymentLifecycleService::$calls, YSLogger::$entries ] );
		$keep_logs();
	}

	// ── FB. D-0822（F-B）：已存 TradeNo 相同、但成功方向的 claim 綁不上（核心續約扣款被拒的形狀）─────────────
	$order = $reset( 'paid', 'failed' );
	$order->gateway_trade_no       = V071_TRADE_NO;
	EcpayPaymentAttempt::$terminal = 'failed';
	$r         = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	$paid_call = YSPaymentLifecycleService::$calls[0] ?? [];
	$marker    = $marker_of();
	$fb_text   = (string) ( $criticals()[0][1] ?? '' );
	$assert(
		'paid_after_close' === $r['status'] && false === $r['retryable'] && 'skipped' === $r['vault']
		&& [ $QUERY_URL ] === $query_urls() && 1 === count( YSPaymentLifecycleService::$calls ) && 'paid' === ( $paid_call[0] ?? '' ) && false === ( $paid_call[4] ?? null )
		&& is_array( $marker ) && 1 === count( $marker ) && V071_TRADE_NO === ( $marker[0]['trade_no'] ?? null )
		&& 1 === count( $criticals() ) && str_starts_with( $fb_text, 'CRITICAL' ) && ! str_contains( $fb_text, '重複付款' )
		&& 'failed' === $order->status && [] === YSCreditCard::$created,
		'FB1 renewal-declined shape (failed, stored TradeNo equals the callback, dispatch closed as failed) + success + query paid → queried, core mark_paid refused once, paid_after_close, one marker, one CRITICAL that is not the duplicate-payment sentence',
		[ $r, $query_urls(), YSPaymentLifecycleService::$calls, $marker, YSLogger::$entries ]
	);
	$keep_logs();
	$r2 = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	$r3 = EcpgSettlement::apply( $order, $success(), 'ecpg_result' );
	$assert( 'paid_after_close' === $r2['status'] && 'paid_after_close' === $r3['status'] && [ $QUERY_URL ] === $query_urls() && 1 === count( YSPaymentLifecycleService::$calls ) && 1 === count( (array) $marker_of() ) && 1 === count( $criticals() ), 'FB3 the same renewal-declined callback replayed (ReturnURL, OrderResultURL) → marker short-circuit: no further query, lifecycle call, marker or CRITICAL', [ $r2, $r3, $query_urls(), YSPaymentLifecycleService::$calls, $marker_of() ] );
	$keep_logs();
	foreach ( [ 'timeout' => 'query timed out', 'unpaid' => 'query TradeStatus 0' ] as $mode => $label ) {
		$order = $reset( $mode, 'failed' );
		$order->gateway_trade_no       = V071_TRADE_NO;
		EcpayPaymentAttempt::$terminal = 'failed';
		$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
		$assert( 'unverified' === $r['status'] && true === $r['retryable'] && [ $QUERY_URL ] === $query_urls() && [] === YSPaymentLifecycleService::$calls && null === $marker_of() && 'failed' === $order->status, "FB2 renewal-declined shape + success + {$label} → unverified, nothing recorded", [ $r, $query_urls(), YSPaymentLifecycleService::$calls, $marker_of() ] );
		$keep_logs();
	}

	// ── Q. D-0821：其他已結束、未付款的狀態比照（狀態集取自核心清單）──────────────────
	$critical_text = static fn (): string => (string) ( $criticals()[0][1] ?? '' );
	foreach ( [ 'cancelled' => 'failed', 'trash' => '', 'abnormal' => '', 'v071_archived' => '' ] as $status => $terminal ) {
		$order = $reset( 'paid', $status );
		EcpayPaymentAttempt::$terminal = $terminal;
		$r1        = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
		$paid_call = YSPaymentLifecycleService::$calls[0] ?? [];
		$marker    = $marker_of();
		$first     = [ $query_urls(), count( YSPaymentLifecycleService::$calls ), $critical_text() ];
		$r2        = EcpgSettlement::apply( $order, $success(), 'ecpg_result' );
		$label     = 'v071_archived' === $status
			? 'Q2 a closed status that only the core list declares (v071_archived) gets the same handling → the set is derived from the core, not hand-listed'
			: "Q1 {$status} order + success + query paid → paid_after_close (core mark_paid refused), marker, one CRITICAL; the replay is not re-queried";
		$assert(
			'paid_after_close' === $r1['status'] && false === $r1['retryable'] && 'skipped' === $r1['vault']
			&& [ $QUERY_URL ] === $first[0] && 1 === $first[1] && 'paid' === ( $paid_call[0] ?? '' ) && false === ( $paid_call[4] ?? null )
			&& is_array( $marker ) && 1 === count( $marker ) && V071_TRADE_NO === ( $marker[0]['trade_no'] ?? null )
			&& str_starts_with( $first[2], 'CRITICAL' ) && ! str_contains( $first[2], '重複付款' )
			&& 'paid_after_close' === $r2['status'] && [ $QUERY_URL ] === $query_urls() && 1 === count( YSPaymentLifecycleService::$calls ) && 1 === count( $criticals() )
			&& $status === $order->status && [] === YSCreditCard::$created,
			$label,
			[ $r1, $r2, $first, $marker, YSPaymentLifecycleService::$calls ]
		);
		$keep_logs();
	}

	// 訂單之前已經有一筆付款（已退款；或已存另一個 TradeNo）又收到查單證實的付款＝重複付款，CRITICAL 要寫明。
	// 12-05 第六顆裁定 2／3（具名的期望變更）：確定重複付款＝已付款／處理中／已完成，或已退款而記的是別筆（站內付要訂單列與
	// 付款明細都記別筆，續約扣款被拒的列不算）；已取消不算。Q3 夾具補付款明細記另一筆，斷言不變；Q4（已取消）原本斷言 CRITICAL 寫重複付款，
	// 改成不寫。
	foreach ( [ 'refunded' => [ 'Q3 refunded order + a different TradeNo (row and detail)', true ], 'cancelled' => [ 'Q4 cancelled-after-paid order + a different TradeNo (named change: not a certain duplicate)', false ] ] as $status => [ $label, $duplicate ] ) {
		$order = $reset( 'paid', $status );
		$order->gateway_trade_no       = '2609101299990000';
		YSPaymentDetailStore::$detail['trade_no']         = '2609101299990000';
		YSPaymentDetailStore::$detail['gateway_trade_no'] = '2609101299990000';
		// 具名的夾具變更（12-05 非作者終審 K-01）：付清那一筆的成功欄位。
		YSPaymentDetailStore::$detail = array_merge( YSPaymentDetailStore::$detail, [ 'trade_status' => '1', 'response_code' => '1', 'payment_type' => 'credit_card', 'paid_amount' => 1290.0 ] );
		EcpayPaymentAttempt::$terminal = 'success';
		$r      = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
		$marker = $marker_of();
		$assert( 'paid_after_close' === $r['status'] && false === $r['retryable'] && [ $QUERY_URL ] === $query_urls() && 1 === count( YSPaymentLifecycleService::$calls ) && is_array( $marker ) && V071_TRADE_NO === ( $marker[0]['trade_no'] ?? null ) && 1 === count( $criticals() ) && $duplicate === str_contains( $critical_text(), '重複付款' ) && $status === $order->status && [] === YSCreditCard::$created, $label . ' + query paid → paid_after_close, CRITICAL ' . ( $duplicate ? 'names it a duplicate payment (重複付款)' : 'does not say duplicate' ), [ $r, $marker, YSLogger::$entries ] );
		$keep_logs();
	}

	// 查單結果不明時照舊 unverified（D-0821 前後相同，守住「不明就不寫」）。
	foreach ( [ 'unpaid' => 'query TradeStatus 0', 'timeout' => 'query timed out', 'failed' => 'query 10200095' ] as $mode => $label ) {
		$order = $reset( $mode, 'cancelled' );
		EcpayPaymentAttempt::$terminal = 'failed';
		$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
		$assert( 'unverified' === $r['status'] && true === $r['retryable'] && [ $QUERY_URL ] === $query_urls() && [] === YSPaymentLifecycleService::$calls && null === $marker_of() && 'cancelled' === $order->status, "Q5 cancelled order + success callback + {$label} → unverified, nothing recorded", [ $r, YSPaymentLifecycleService::$calls, $marker_of() ] );
		$keep_logs();
	}

	// 沒有核心清單的舊核心：走外掛的備援清單（與核心 ac408f4b 相同的六個狀態）。
	$res    = $run( 'old-core-cancelled-paid', false, 'old' );
	$result = json_decode( (string) ( $res['result'][0] ?? '' ), true );
	$marker = json_decode( (string) ( $res['marker'][0] ?? 'null' ), true );
	$assert( 0 === $res['exit'] && '' === $res['stderr'] && [ 'absent' ] === $res['policy'] && 'paid_after_close' === ( $result['status'] ?? '' ) && is_array( $marker ) && 1 === count( $marker ), 'Q6 Core without CLOSED_UNPAID_STATUSES (before 2.69.9): cancelled order + success + query paid → the fallback list gives the same paid_after_close', [ $res['exit'], substr( $res['stderr'], 0, 300 ), $res['policy'], $result, $marker ] );
	$res    = $run( 'old-core-archived-paid', false, 'old' );
	$result = json_decode( (string) ( $res['result'][0] ?? '' ), true );
	$assert( 0 === $res['exit'] && '' === $res['stderr'] && [ 'absent' ] === $res['policy'] && 'persist_failed' === ( $result['status'] ?? '' ) && [ 'null' ] === $res['marker'], 'Q7 Core without the list: a status outside the fallback (v071_archived) keeps the conflict path → the fallback is the only source then', [ $res['exit'], substr( $res['stderr'], 0, 300 ), $res['policy'], $result, $res['marker'] ] );

	// ── FA. D-0822（F-A）：已發布核心（2.69.9～3.0.1）的清單沒有 refunded；外掛的備援要併進去，不是被取代 ─────
	$published  = 'cancelled,failed,timeout,abnormal,trash';
	$criticals_of = static fn ( array $res ): array => array_values( array_filter( $res['logs'], static fn ( string $l ): bool => str_starts_with( $l, 'error:CRITICAL' ) ) );
	$res = $run( 'return-closed-replay', false, 'published' );
	$assert( [ $published ] === $res['core'] && '1|OK' === $res['stdout'] && [ '200' ] === $res['status'] && [] === $res['query'] && [] === $res['lifecycle'] && [] === $criticals_of( $res ) && [ 'null' ] === $res['end_marker'] && '' === $res['stderr'], 'FA1 published Core list (no refunded): refunded order replaying its original payment (dispatch terminal success, stored TradeNo equal) via ReturnURL → 1|OK, no query, no core call, no CRITICAL', [ $res['core'], $res['stdout'], $res['status'], $res['query'], $res['lifecycle'], $res['logs'], substr( $res['stderr'], 0, 200 ) ] );
	$res = $run( 'result-closed-replay', false, 'published' );
	$assert( [ $published ] === $res['core'] && [ 'https://shop.invalid/thankyou/?order=42&key=key-42' ] === $res['redirect'] && [] === $res['query'] && [] === $res['lifecycle'] && [] === $criticals_of( $res ) && '' === $res['stderr'], 'FA1r published Core list: the same replay via OrderResultURL → order page, no query, no core call, no CRITICAL', [ $res['core'], $res['redirect'], $res['query'], $res['lifecycle'], $res['logs'], substr( $res['stdout'], 0, 200 ), substr( $res['stderr'], 0, 200 ) ] );
	// 12-05 第六顆裁定 2／3（具名的期望變更）：FA2b（已退款、沒有已存 TradeNo）原本斷言 CRITICAL 寫重複付款；判不出退掉的是
	// 哪一筆，不算確定重複，改成不寫。FA2 的夾具補付款明細記另一筆（見子程序），斷言不變。
	foreach ( [ 'return-refunded-other-trade' => [ 'FA2 published Core list: refunded order (stored a different TradeNo, dispatch terminal success)', true ], 'return-refunded-no-trade' => [ 'FA2b published Core list: refunded order with no stored TradeNo (no dispatch record; named change: not a certain duplicate)', false ] ] as $scenario => [ $label, $duplicate ] ) {
		$res    = $run( $scenario, false, 'published' );
		$marker = json_decode( (string) ( $res['end_marker'][0] ?? 'null' ), true );
		$crit   = $criticals_of( $res );
		$assert( [ $published ] === $res['core'] && '1|OK' === $res['stdout'] && [ '200' ] === $res['status'] && 1 === count( $res['query'] ) && [ 'paid:refused:' . V071_TRADE_NO ] === $res['lifecycle'] && is_array( $marker ) && 1 === count( $marker ) && V071_TRADE_NO === ( $marker[0]['trade_no'] ?? null ) && 1 === count( $crit ) && $duplicate === str_contains( (string) ( $crit[0] ?? '' ), '重複付款' ) && '' === $res['stderr'], $label . ' + success + query paid → core mark_paid refused once, paid_after_close marker, CRITICAL ' . ( $duplicate ? 'names a duplicate payment (重複付款)' : 'does not say duplicate' ) . ', ReturnURL 1|OK', [ $res['core'], $res['stdout'], $res['status'], $res['query'], $res['lifecycle'], $marker, $res['logs'], substr( $res['stderr'], 0, 200 ) ] );
	}
	// D-0823（N-2）：舊核心（沒有核心清單）上的 refunded。refunded 只在外掛備援清單裡，拿掉它這格會轉成「終局狀態衝突」加 500。
	$res    = $run( 'return-refunded-other-trade', false, 'old' );
	$marker = json_decode( (string) ( $res['end_marker'][0] ?? 'null' ), true );
	$crit   = $criticals_of( $res );
	$assert( [ 'absent' ] === $res['core'] && '1|OK' === $res['stdout'] && [ '200' ] === $res['status'] && 1 === count( $res['query'] ) && [ 'paid:refused:' . V071_TRADE_NO ] === $res['lifecycle'] && is_array( $marker ) && 1 === count( $marker ) && V071_TRADE_NO === ( $marker[0]['trade_no'] ?? null ) && 1 === count( $crit ) && str_contains( (string) ( $crit[0] ?? '' ), '重複付款' ) && '' === $res['stderr'], 'FA3 old Core without CLOSED_UNPAID_STATUSES (2.67.11–2.69.8): refunded order (stored a different TradeNo, dispatch terminal success) + success + query paid → core mark_paid refused once, paid_after_close marker, CRITICAL names a duplicate payment (重複付款), ReturnURL 1|OK', [ $res['core'], $res['stdout'], $res['status'], $res['query'], $res['lifecycle'], $marker, $res['logs'], substr( $res['stderr'], 0, 200 ) ] );

	// ── FB（controller）. D-0822（F-B）：續約被拒的形狀走 ReturnURL／OrderResultURL ─────────────────────────────
	$res    = $run( 'return-renewal-declined-paid' );
	$marker = json_decode( (string) ( $res['end_marker'][0] ?? 'null' ), true );
	$crit   = $criticals_of( $res );
	$assert( '1|OK' === $res['stdout'] && [ '200' ] === $res['status'] && 1 === count( $res['query'] ) && [ 'paid:refused:' . V071_TRADE_NO ] === $res['lifecycle'] && is_array( $marker ) && 1 === count( $marker ) && 1 === count( $crit ) && ! str_contains( (string) ( $crit[0] ?? '' ), '重複付款' ) && '' === $res['stderr'], 'FB1g ReturnURL: renewal-declined shape + success + query paid → queried, marker saved, one non-duplicate CRITICAL, 1|OK', [ $res['stdout'], $res['status'], $res['query'], $res['lifecycle'], $marker, $res['logs'], substr( $res['stderr'], 0, 200 ) ] );
	$res = $run( 'result-renewal-declined-paid' );
	$assert( [] === $res['redirect'] && 1 === count( $res['query'] ) && [] === $res['paid_ok'] && str_contains( $res['stdout'], '付款結果確認中' ) && '' === $res['stderr'], 'FB1r OrderResultURL: renewal-declined shape + success + query paid → "確認中" notice, queried, order not reopened', [ $res['redirect'], $res['query'], $res['lifecycle'], substr( $res['stdout'], 0, 200 ), substr( $res['stderr'], 0, 200 ) ] );
	$res = $run( 'return-renewal-declined-timeout' );
	$assert( [ '500' ] === $res['status'] && '1|OK' !== $res['stdout'] && 1 === count( $res['query'] ) && [] === $res['lifecycle'] && [ 'null' ] === $res['end_marker'] && '' === $res['stderr'], 'FB2g ReturnURL: renewal-declined shape + success + query timed out → 500 so ECPay resends, no marker', [ $res['stdout'], $res['status'], $res['query'], $res['lifecycle'], $res['end_marker'], substr( $res['stderr'], 0, 200 ) ] );

	// ── N7. D-0822（F-C）：核心清單混進待付款／已付款狀態時，外掛照樣排除（EcpgSettlement::closed_unpaid_states 的兩個排除條件）──
	$res    = $run( 'n7-states', false, 'n7' );
	$states = json_decode( (string) ( $res['states'][0] ?? '[]' ), true );
	$states = is_array( $states ) ? $states : [];
	$sorted_states = $states;
	sort( $sorted_states );
	$assert( 0 === $res['exit'] && '' === $res['stderr'] && [ 'cancelled,failed,timeout,abnormal,trash,refunded,pending,offline_payment,processing' ] === $res['core'] && [ 'abnormal', 'cancelled', 'failed', 'refunded', 'timeout', 'trash' ] === $sorted_states && [] === array_intersect( [ 'pending', 'offline_payment', 'processing' ], $states ), 'N7a Core list carrying pending/offline_payment/processing → the resolved closed-unpaid set still excludes all three', [ $res['exit'], substr( $res['stderr'], 0, 300 ), $res['core'], $states ] );
	$res    = $run( 'n7-pending-closed-dispatch', false, 'n7' );
	$result = json_decode( (string) ( $res['result'][0] ?? '' ), true );
	// 具名的期望變更（M05）：原本斷言 rejected。回報已付款卻綁不上目前付款嘗試，改成 unapplied（可重送）。
	// 具名的期望變更（12-04 裁定 J-04(1)，依使用者 12-04 原則「晚到的成功付款要繼續流程」）：原本斷言
	// 「不查單、不呼叫生命週期、訂單仍 pending（不借失敗方向的 claim）」。派送被核心結算成失敗、訂單還在待付款時，
	// 成功回呼改用失敗方向的 claim 確認歸屬，先向綠界查單核實已付款，再交核心 mark_paid（guard 用同一個 claim），
	// 訂單推成已付款、流程繼續；與 AIO 一般綠界通知（EcpayLatePaidNotify）同一套。這一格原本要守的「核心清單混進
	// pending 時不把待付款訂單當成已結束」照樣守：沒有 paid_after_close 記號、不是 paid_after_close 結果。
	$n7_marker = json_decode( (string) ( $res['marker'][0] ?? 'false' ), true );
	$assert( 0 === $res['exit'] && '' === $res['stderr'] && 'paid' === ( $result['status'] ?? '' ) && 1 === count( $res['query'] ) && [ '1' ] === $res['calls'] && [ 'processing' ] === $res['order'] && [ 'success,failure' ] === $res['claims'] && null === $n7_marker, 'N7b n7 Core list: pending order whose dispatch closed as failed + success callback → borrows the failure claim, queries once, core mark_paid → paid (named change: J-04(1) ruling, late paid continues the flow); still not treated as closed (no paid_after_close marker)', [ $res['exit'], substr( $res['stderr'], 0, 300 ), $result, $res['query'], $res['calls'], $res['order'], $res['claims'], $n7_marker ] );
	$res    = $run( 'n7-processing-vault-pending', false, 'n7' );
	$result = json_decode( (string) ( $res['result'][0] ?? '' ), true );
	$assert( 0 === $res['exit'] && '' === $res['stderr'] && 'already_paid' === ( $result['status'] ?? '' ) && 'done' === ( $result['vault'] ?? '' ) && 1 === count( $res['query'] ) && [ '7' ] === $res['vault'] && [ 'processing' ] === $res['order'], 'N7c n7 Core list: processing order (stored TradeNo equal) with the card vault not done → still queried and the card vaulted (no replay short-circuit)', [ $res['exit'], substr( $res['stderr'], 0, 300 ), $result, $res['query'], $res['vault'], $res['order'] ] );

	// ── N8. 12-04 裁定 J-04(1)：派送已被核心結算成失敗、訂單還在待付款時的晚到成功回呼 ──────────────
	// 借失敗方向的 claim 確認歸屬（成功方向綁不上），一定先查單；查單核實才交核心 mark_paid（guard 用同一個 claim），
	// 流程繼續（存卡照一般付款）。查單不明／未付款不寫；查單不符不寫；我方主動呼叫的來源（不查單）不借 claim。
	$order = $reset( 'paid', 'pending' );
	EcpayPaymentAttempt::$terminal = 'failed';
	$r         = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	$paid_call = YSPaymentLifecycleService::$calls[0] ?? [];
	$assert( 'paid' === $r['status'] && false === $r['retryable'] && [ 'query', 'paid' ] === $GLOBALS['ys_events'] && [ $QUERY_URL ] === $query_urls() && 1 === YSPaymentLifecycleService::successes( 'paid' ) && 'processing' === $order->status && [ 'success', 'failure' ] === EcpayPaymentAttempt::$claims && V071_TRADE_NO === ( $paid_call[2]['trade_no'] ?? null ) && V071_TRADE_NO === ( $order->gateway_trade_no ?? null ) && null === $marker_of() && 0 === count( $criticals() ), 'N8a pending order + dispatch closed as failed + success + query paid → failure claim borrowed, queried before mark_paid, paid, no paid_after_close marker, no CRITICAL', [ $r, $GLOBALS['ys_events'], EcpayPaymentAttempt::$claims, YSPaymentLifecycleService::$calls, YSLogger::$entries ] );
	$assert( 'done' === $r['vault'] && 1 === count( YSCreditCard::$created ), 'N8b the borrowed-claim payment vaults the card like any paid callback (flow continues)', [ $r, YSCreditCard::$created ] );
	$keep_logs();
	foreach ( [ 'unpaid' => 'query TradeStatus 0', 'timeout' => 'query timed out' ] as $mode => $label ) {
		$order = $reset( $mode, 'pending' );
		EcpayPaymentAttempt::$terminal = 'failed';
		$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
		$assert( 'unverified' === $r['status'] && true === $r['retryable'] && [ $QUERY_URL ] === $query_urls() && [] === YSPaymentLifecycleService::$calls && 'pending' === $order->status && [] === YSCreditCard::$created, "N8c pending order + dispatch closed as failed + success + {$label} → unverified, no lifecycle call", [ $r, YSPaymentLifecycleService::$calls ] );
		$keep_logs();
	}
	$order = $reset( 'amount', 'pending' );
	EcpayPaymentAttempt::$terminal = 'failed';
	$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	$assert( 'unapplied' === $r['status'] && true === $r['retryable'] && [ $QUERY_URL ] === $query_urls() && [] === YSPaymentLifecycleService::$calls && 'pending' === $order->status && [] === YSCreditCard::$created, 'N8d pending order + dispatch closed as failed + success + query amount mismatch → unapplied, no lifecycle call', [ $r, YSPaymentLifecycleService::$calls ] );
	$keep_logs();
	$order = $reset( 'paid', 'pending' );
	EcpayPaymentAttempt::$terminal = 'failed';
	$r = EcpgSettlement::apply( $order, $success(), 'ecpg_confirm', [ 'merchant_id' => '3002607', 'environment' => 'stage' ] );
	$assert( 'unapplied' === $r['status'] && [] === $query_urls() && [] === YSPaymentLifecycleService::$calls && [ 'success' ] === EcpayPaymentAttempt::$claims && 'pending' === $order->status, 'N8e our own TLS response (ecpg_confirm, never queried) + pending order + dispatch closed as failed → the failure claim is not borrowed, unapplied, no lifecycle call', [ $r, EcpayPaymentAttempt::$claims, YSPaymentLifecycleService::$calls ] );
	$keep_logs();
	$order = $reset( 'paid', 'pending' );
	EcpayPaymentAttempt::$terminal = 'failed';
	$r = EcpgSettlement::apply( $order, $success( [ 'OrderInfo' => [ 'TradeStatus' => '0' ] ] ), 'ecpg_return' );
	$assert( 'pending' === $r['status'] && [] === $query_urls() && [] === YSPaymentLifecycleService::$calls && 'pending' === $order->status, 'N8f RtnCode 1 but TradeStatus 0 (not paid yet) on the borrowed claim → pending, no query, no lifecycle call', [ $r, YSPaymentLifecycleService::$calls ] );
	$keep_logs();
	$res = $run( 'return-pending-closed-dispatch' );
	$assert( '1|OK' === $res['stdout'] && [ '200' ] === $res['status'] && [ 'paid:ok:' . V071_TRADE_NO ] === $res['lifecycle'] && 1 === count( $res['query'] ) && '' === $res['stderr'], 'N8g ReturnURL: pending order + dispatch closed as failed + success + query paid → marked paid, 1|OK', [ $res['stdout'], $res['status'], $res['lifecycle'], $res['query'], substr( $res['stderr'], 0, 200 ) ] );
	$res = $run( 'return-pending-closed-dispatch-unpaid' );
	$assert( [ '500' ] === $res['status'] && '1|OK' !== $res['stdout'] && [] === $res['lifecycle'] && 1 === count( $res['query'] ) && '' === $res['stderr'], 'N8h ReturnURL: same but query still unpaid → 500 so ECPay resends, no status change', [ $res['stdout'], $res['status'], $res['lifecycle'], substr( $res['stderr'], 0, 200 ) ] );

	// ── N9. 12-04 裁定（使用者 12-04 重複付款定案）：已歸檔付款嘗試回報已付款 ────────────────────────────
	// 要查單的來源先查單；查單核實才在付款明細記錄並加訂單備註（同一次寫入、訂單狀態 CAS），落盤才 recorded（可 ACK）。
	// 查單不明／未付款／交易未成立／狀態無法判定＝unverified、查單不符＝unapplied，都不寫；寫不進去＝persist_failed。
	$late_of  = static fn (): mixed => OrderPaymentDetail::$details[42]['ecpay_ecpg_late_paid'] ?? null;
	$notes_of = static fn (): mixed => OrderPaymentDetail::$details[42]['notes'] ?? null;
	$order = $reset( 'paid', 'pending' );
	EcpayPaymentAttempt::$historical = true;
	$r     = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	$late  = $late_of();
	$notes = $notes_of();
	$note  = is_array( $notes ) ? (string) ( $notes[0]['note'] ?? '' ) : '';
	$assert( 'recorded' === $r['status'] && false === $r['retryable'] && 'skipped' === $r['vault'] && [ 'query' ] === $GLOBALS['ys_events'] && [ $QUERY_URL ] === $query_urls() && V071_MTN === ( $GLOBALS['ys_queries'][0]['data']['MerchantTradeNo'] ?? null ) && [] === YSPaymentLifecycleService::$calls && [] === YSCreditCard::$created && 'pending' === $order->status
		&& is_array( $late ) && 1 === count( $late ) && V071_TRADE_NO === ( $late[0]['trade_no'] ?? null ) && 1290 === ( $late[0]['amount'] ?? null ) && 'ecpg_return' === ( $late[0]['source'] ?? null ) && 'archived_attempt' === ( $late[0]['attempt'] ?? null ) && 'open_order' === ( $late[0]['kind'] ?? null )
		&& is_array( $notes ) && 1 === count( $notes ) && 'warning' === ( $notes[0]['type'] ?? null ) && '2026/09/10 12:00:00' === ( $notes[0]['time'] ?? null ) && str_contains( $note, V071_MTN ) && str_contains( $note, V071_TRADE_NO ) && str_contains( $note, '1290' ) && str_contains( $note, '重複付款，請到綠界後台人工退款' )
		&& 1 === count( $criticals() ),
		'N9a archived attempt + success + query paid → queried once for that MerchantTradeNo, record and order note written in the payment_detail.notes shape (core without with_note()), recorded, no lifecycle call', [ $r, $GLOBALS['ys_events'], $late, $notes, YSLogger::$entries ] );
	$keep_logs();
	foreach ( [ 'unpaid' => 'query TradeStatus 0', 'failed' => 'query 10200095 (not established)', 'odd_state' => 'query TradeStatus 2', 'timeout' => 'query timed out', 'http500' => 'query HTTP 500', 'not_found' => 'provider cannot find the trade' ] as $mode => $label ) {
		$order = $reset( $mode, 'pending' );
		EcpayPaymentAttempt::$historical = true;
		$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
		$assert( 'unverified' === $r['status'] && true === $r['retryable'] && [ $QUERY_URL ] === $query_urls() && null === $late_of() && null === $notes_of() && [] === YSPaymentLifecycleService::$calls && 'pending' === $order->status, "N9b archived attempt + success + {$label} → unverified (retryable), nothing written", [ $r, $late_of(), $notes_of() ] );
		$keep_logs();
	}
	foreach ( [ 'amount' => 'query amount differs', 'mtn' => 'query MerchantTradeNo differs', 'merchant' => 'query MerchantID differs', 'trade_no' => 'query TradeNo differs' ] as $mode => $label ) {
		$order = $reset( $mode, 'pending' );
		EcpayPaymentAttempt::$historical = true;
		$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
		$assert( 'unapplied' === $r['status'] && true === $r['retryable'] && [ $QUERY_URL ] === $query_urls() && null === $late_of() && null === $notes_of() && [] === YSPaymentLifecycleService::$calls, "N9c archived attempt + success + {$label} → unapplied (retryable), nothing written", [ $r, $late_of(), $notes_of() ] );
		$keep_logs();
	}
	$order = $reset( 'paid', 'pending' );
	EcpayPaymentAttempt::$historical = true;
	OrderPaymentDetail::$fail_writes = true;
	$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	$assert( 'persist_failed' === $r['status'] && true === $r['retryable'] && [ $QUERY_URL ] === $query_urls() && null === $late_of() && null === $notes_of() && 1 === count( $criticals() ), 'N9d archived attempt + query paid but the order-status CAS write fails → persist_failed (retryable), one CRITICAL, nothing written', [ $r, YSLogger::$entries ] );
	$keep_logs();
	$order = $reset( 'paid', 'pending' );
	EcpayPaymentAttempt::$historical = true;
	OrderPaymentDetail::$details[42]['ecpay_ecpg_late_paid'] = 'unreadable';
	$r = EcpgSettlement::apply( $order, $success(), 'ecpg_return' );
	$assert( 'persist_failed' === $r['status'] && true === $r['retryable'] && 'unreadable' === $late_of() && null === $notes_of(), 'N9e the record field is a string → not overwritten, no order note, persist_failed', [ $r, $late_of(), $notes_of() ] );
	$keep_logs();
	$res  = $run( 'return-archived-paid' );
	$late = json_decode( (string) ( $res['end_late'][0] ?? 'null' ), true );
	$assert( '1|OK' === $res['stdout'] && [ '200' ] === $res['status'] && 1 === count( $res['query'] ) && [] === $res['lifecycle'] && is_array( $late ) && 1 === count( $late ) && '' === $res['stderr'], 'N9f ReturnURL: archived attempt + query paid → record persisted, 1|OK', [ $res['stdout'], $res['status'], $res['query'], $res['end_late'], substr( $res['stderr'], 0, 200 ) ] );
	$res = $run( 'return-archived-timeout' );
	$assert( '0|Verification Pending' === $res['stdout'] && [ '500' ] === $res['status'] && [ 'null' ] === $res['end_late'] && '' === $res['stderr'], 'N9g ReturnURL: archived attempt + query timed out → 500 0|Verification Pending, nothing recorded', [ $res['stdout'], $res['status'], $res['end_late'], substr( $res['stderr'], 0, 200 ) ] );
	$res = $run( 'return-archived-write-fails' );
	$assert( '0|Persist Failed' === $res['stdout'] && [ '500' ] === $res['status'] && [ 'null' ] === $res['end_late'] && '' === $res['stderr'], 'N9h ReturnURL: archived attempt + query paid but the write fails → 500 0|Persist Failed', [ $res['stdout'], $res['status'], $res['end_late'], substr( $res['stderr'], 0, 200 ) ] );

	// ── D. 我方主動呼叫綠界的 TLS 回應不查單 ────────────────────────────────────
	foreach ( [ 'ecpg_confirm', 'ecpg_charge_saved' ] as $source ) {
		$order = $reset( 'timeout' );
		$r = EcpgSettlement::apply( $order, $success(), $source, [ 'merchant_id' => '3002607', 'environment' => 'stage' ] );
		$assert( 'paid' === $r['status'] && [] === $query_urls(), "D {$source} result comes from our own TLS call → settled without QueryTrade", [ $r, $query_urls() ] );
		$keep_logs();
	}

	// ── E. fail closed ─────────────────────────────────────────────────────────
	foreach ( [ 'no-query-success' => 'E1 query capability missing + success callback', 'no-query-failure' => 'E2 query capability missing + failure callback' ] as $scenario => $label ) {
		$res = $run( $scenario, true );
		$result = json_decode( (string) ( $res['result'][0] ?? '' ), true );
		$assert( 0 === $res['exit'] && '' === $res['stderr'] && 'unverified' === ( $result['status'] ?? '' ) && [ '0' ] === $res['calls'] && [] === $res['query'], $label . ' → unverified, no lifecycle write, nothing trusted from the callback', [ $res['exit'], substr( $res['stderr'], 0, 300 ), $result, $res['calls'] ] );
	}
	$permission_return = EcpgPaymentController::return_permission( new WP_REST_Request( [] ) );
	$permission_result = EcpgPaymentController::result_permission( new WP_REST_Request( [] ) );
	$assert( $permission_return instanceof WP_Error && $permission_result instanceof WP_Error, 'E3 core inbound permission class missing → callback routes refuse instead of allowing', [ $permission_return, $permission_result ] );

	// ── F. log 不得含秘密值 ───────────────────────────────────────────────────
	$log_text = json_encode( $all_logs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	$leaks = [];
	foreach ( [ V071_KEY, V071_IV, V071_BIND_CARD_ID, '431195', '9876', 'Card6No', 'Card4No', 'BindCardID' ] as $secret ) {
		if ( str_contains( (string) $log_text, $secret ) ) {
			$leaks[] = $secret;
		}
	}
	$assert( [] !== $all_logs && [] === $leaks, 'F1 warnings/errors written during verification carry no HashKey, HashIV, card digits or BindCardID', $leaks );

	// ── G. controller（子程序）──────────────────────────────────────────────────
	$res = $run( 'return-paid' );
	$assert( '1|OK' === $res['stdout'] && [ '200' ] === $res['status'] && 1 === count( $res['paid_ok'] ) && 1 === count( $res['query'] ) && '' === $res['stderr'], 'G1 ReturnURL verified paid → 1|OK', [ $res['stdout'], $res['status'], $res['stderr'] ] );
	$res = $run( 'return-timeout' );
	$assert( '1|OK' !== $res['stdout'] && [ '500' ] === $res['status'] && [] === $res['lifecycle'] && '' === $res['stderr'], 'G2 ReturnURL with an indeterminate query → 500 so ECPay resends, no status change', [ $res['stdout'], $res['status'], $res['lifecycle'] ] );
	$res = $run( 'return-unpaid' );
	$assert( [ '500' ] === $res['status'] && [] === $res['lifecycle'], 'G3 ReturnURL success while the provider still says unpaid → 500, no status change', [ $res['stdout'], $res['status'], $res['lifecycle'] ] );
	$res = $run( 'return-amount' );
	$assert( [] === $res['paid_ok'] && [] === $res['lifecycle'] && [] !== array_filter( $res['logs'], static fn ( string $l ): bool => str_starts_with( $l, 'warning:' ) ), 'G4 ReturnURL whose query amount differs → no paid transition, warning logged', [ $res['stdout'], $res['logs'] ] );
	$res = $run( 'result-timeout' );
	$assert( [] === $res['redirect'] && [] === $res['lifecycle'] && str_contains( $res['stdout'], '付款結果確認中' ), 'G5 OrderResultURL with an indeterminate query → "確認中" notice, no redirect, no status change', [ $res['redirect'], $res['lifecycle'], substr( $res['stdout'], 0, 200 ) ] );
	$res = $run( 'result-fail-but-paid' );
	$assert( [ 'https://shop.invalid/thankyou/?order=42&key=key-42' ] === $res['redirect'] && 1 === count( $res['paid_ok'] ) && [] === $res['failed_ok'], 'G6 OrderResultURL failure while the provider says paid → settled as paid, thank-you redirect', [ $res['redirect'], $res['lifecycle'] ] );
	$res = $run( 'result-fail-not-established' );
	$assert( 1 === count( $res['failed_ok'] ) && [] === $res['paid_ok'] && str_contains( $res['stdout'], 'repay_order=42' ), 'G7 OrderResultURL failure confirmed not established (10200095) → failed notice with the repay link', [ $res['lifecycle'], substr( $res['stdout'], 0, 200 ) ] );
	$res = $run( 'result-fail-processing' );
	$assert( [] === $res['failed_ok'] && [] === $res['paid_ok'] && [] === $res['redirect'] && str_contains( $res['stdout'], '付款結果確認中' ) && '' === $res['stderr'], 'G8 OrderResultURL forged failure while the query says 0 → "確認中", never failed', [ $res['lifecycle'], $res['redirect'], substr( $res['stdout'], 0, 200 ), substr( $res['stderr'], 0, 200 ) ] );
	$res = $run( 'return-fail-processing' );
	$assert( [ '500' ] === $res['status'] && [] === $res['lifecycle'] && '1|OK' !== $res['stdout'] && '' === $res['stderr'], 'G9 ReturnURL forged failure while the query says 0 → 500 so ECPay resends, never failed', [ $res['stdout'], $res['status'], $res['lifecycle'], substr( $res['stderr'], 0, 200 ) ] );
	// D-0820（P2-1）
	$res = $run( 'return-closed-paid' );
	$assert( '1|OK' === $res['stdout'] && [ '200' ] === $res['status'] && 1 === count( $res['query'] ) && [] === $res['paid_ok'] && in_array( 'detail-write', $res['lines'], true ) && '' === $res['stderr'], 'G10 ReturnURL: failed order + success + query paid → marker saved, 1|OK (no endless resend)', [ $res['stdout'], $res['status'], $res['lifecycle'], substr( $res['stderr'], 0, 200 ) ] );
	$res = $run( 'result-closed-paid' );
	$assert( [] === $res['redirect'] && [] === $res['paid_ok'] && str_contains( $res['stdout'], '付款結果確認中' ) && '' === $res['stderr'], 'G11 OrderResultURL: failed order + success + query paid → "確認中" notice (no repay link), order not reopened', [ $res['redirect'], $res['lifecycle'], substr( $res['stdout'], 0, 200 ), substr( $res['stderr'], 0, 200 ) ] );
	$res = $run( 'return-closed-failure' );
	$assert( '1|OK' === $res['stdout'] && [ '200' ] === $res['status'] && [] === $res['query'] && [] === $res['lifecycle'] && '' === $res['stderr'], 'G12 ReturnURL: failed order + failure callback → 1|OK without querying', [ $res['stdout'], $res['status'], $res['query'], substr( $res['stderr'], 0, 200 ) ] );
	// D-0821
	$res = $run( 'return-cancelled-paid' );
	$assert( '1|OK' === $res['stdout'] && [ '200' ] === $res['status'] && 1 === count( $res['query'] ) && [] === $res['paid_ok'] && in_array( 'detail-write', $res['lines'], true ) && '' === $res['stderr'], 'G13 ReturnURL: cancelled order (attempt closed as failed) + success → queried; query paid → marker saved, 1|OK', [ $res['stdout'], $res['status'], $res['lifecycle'], substr( $res['stderr'], 0, 200 ) ] );
	$res = $run( 'return-closed-replay' );
	$assert( '1|OK' === $res['stdout'] && [ '200' ] === $res['status'] && [] === $res['query'] && [] === $res['lifecycle'] && '' === $res['stderr'], 'G14 ReturnURL: refunded order replaying its original payment → 1|OK without querying (P3-11)', [ $res['stdout'], $res['status'], $res['query'], $res['lifecycle'], substr( $res['stderr'], 0, 200 ) ] );
	$res = $run( 'result-closed-replay' );
	$assert( [ 'https://shop.invalid/thankyou/?order=42&key=key-42' ] === $res['redirect'] && [] === $res['query'] && [] === $res['lifecycle'] && '' === $res['stderr'], 'G15 OrderResultURL: refunded order replaying its original payment → order page, no query, no core call (P3-11)', [ $res['redirect'], $res['query'], $res['lifecycle'], substr( $res['stdout'], 0, 200 ), substr( $res['stderr'], 0, 200 ) ] );

	echo "\nv071: {$pass} PASS / {$fail} FAIL\n";
	exit( $fail > 0 || 0 === $pass ? 1 : 0 );
}
