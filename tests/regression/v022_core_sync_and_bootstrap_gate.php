<?php
/**
 * v0.3.0（#2G）— 核心核定同步的 terminal tuple ＋ bootstrap 版本 gate
 *
 * ## 為什麼同步只能接受 Core 實際寫得出來的那一個 tuple
 *
 * #2F 為了解開「provider ledger 永遠留在 pending」的死結，把接受清單放寬成一整排
 * 狀態（paid／submitting／provider_done…）。那太寬：
 *
 *   - `submitting` 代表核定**還沒完成**。這時候把 provider ledger 標成終態，等於
 *     在核心還沒下結論之前就解除凍結。
 *   - `paid`／`failed`／`aborted` 這些名稱核心根本不會寫進 `status`——接受它們只是
 *     接受一份不知道從哪來的值。
 *
 * 核心的兩個終態是**成對**的（見 `YSRefundHandler::resolve_finalization()`）：
 *
 *   paid    → status = 'provider_done'             ＋ provider_done === true
 *   aborted → status = 'aborted_provider_rejected' ＋ finalized === true
 *
 * 狀態對了而旗標沒設起來，代表核定寫入只完成一半——那時候同步會讓兩套帳本永久
 * 互相矛盾。
 *
 * ## 為什麼 bootstrap 要有版本 gate
 *
 * 本外掛沒有自己的 payment_detail 寫入器，全部走核心的
 * `YSPaymentDetailStore`，並依賴 `YSPaymentDispatch`、typed replay reservation 與
 * deferred shipping hook。核心太舊時
 * 註冊 gateway 只會得到一個「收得到錢、寫不了帳」的 provider——比明顯缺席危險得多。
 *
 * Run: php tests/regression/v022_core_sync_and_bootstrap_gate.php
 */

declare(strict_types=1);

namespace {
    if ( ! defined( 'ABSPATH' ) ) {
        define( 'ABSPATH', __DIR__ );
    }

    function wp_json_encode( $data ) {
        return json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    }

    function current_time( string $type ): string {
        return '2026-08-12 00:00:00';
    }

    function apply_filters( string $tag, $value, ...$rest ) {
        foreach ( $GLOBALS['ys_filter_callbacks'][ $tag ] ?? [] as $cb ) {
            $value = $cb( $value, ...$rest );
        }
        return $value;
    }

    function do_action( string $tag, ...$rest ): void {}

    /** WP-CLI 的替身：記下印出的警告與訊息；error() 和真的一樣會中止，這裡用例外代替。 */
    final class WP_CLI {
        /** @var list<string> */
        public static array $warnings = [];
        /** @var list<string> */
        public static array $logs = [];

        public static function warning( string $message ): void {
            self::$warnings[] = $message;
        }

        public static function log( string $message ): void {
            self::$logs[] = $message;
        }

        public static function error( string $message ): void {
            throw new \RuntimeException( $message );
        }
    }

    function sanitize_text_field( $v ): string {
        return trim( strip_tags( (string) $v ) );
    }

    function esc_html( $v ): string {
        return htmlspecialchars( (string) $v, ENT_QUOTES );
    }

    function esc_html__( string $t, string $d = '' ): string {
        return $t;
    }

    function __( string $t, string $d = '' ): string {
        return $t;
    }

    /** 記錄 init() 期間註冊了哪些 hook。 */
    $GLOBALS['ys_hooks'] = [];

    function add_action( string $tag, $cb = null, int $p = 10, int $n = 1 ): void {
        $GLOBALS['ys_hooks'][] = [ 'action', $tag ];
    }

    function add_filter( string $tag, $cb = null, int $p = 10, int $n = 1 ): void {
        $GLOBALS['ys_hooks'][] = [ 'filter', $tag ];
    }

    final class SyncFakeWpdb {
        public string $prefix     = 'wp_';
        public string $last_error = '';
        public string|null|false $value = '{}';
        /** true＝每次寫入都輸給別人（CAS 落敗），值不變。 */
        public bool $lose_cas = false;

        public function prepare( string $sql, ...$args ): string {
            foreach ( $args as $a ) {
                $rep = is_int( $a ) ? (string) $a : "'" . str_replace( "'", "''", (string) $a ) . "'";
                $sql = preg_replace( '/%[ds]/', $rep, $sql, 1 ) ?? $sql;
            }
            return $sql;
        }

        public function get_row( string $sql ) {
            return (object) [ 'payment_detail' => $this->value ];
        }

        public function query( string $sql ) {
            if ( $this->lose_cas ) {
                return 0;
            }
            $where = strrpos( $sql, ' WHERE ' );
            $tail  = false === $where ? '' : substr( $sql, $where );

            if ( preg_match( "/AND payment_detail = '(.*)'\\s*$/s", $tail, $w ) ) {
                if ( str_replace( "''", "'", $w[1] ) !== (string) $this->value ) {
                    return 0;
                }
            }
            if ( ! preg_match( "/SET payment_detail = '(.*?)', updated_at = /s", $sql, $m ) ) {
                return 0;
            }

            $this->value = str_replace( "''", "'", $m[1] );
            return 1;
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    class YSOrder {
        public static function table(): string {
            return 'wp_ys_ec_orders';
        }
        public static function forget( int $id ): void {}
        public static function find( int $id ): ?object {
            global $wpdb;
            return (object) [ 'id' => $id, 'payment_detail' => $wpdb->value ];
        }
    }
}

namespace YangSheep\Ecommerce\Utils {
    class YSLogger {
        public static function error( string $c, string $m, array $x = [] ): void {}
        public static function warning( string $c, string $m, array $x = [] ): void {}
        public static function info( string $c, string $m, array $x = [] ): void {}
        public static function debug( string $c, string $m, array $x = [] ): void {}
    }
}

namespace YangSheep\Ecommerce\Gateways {
    /** 核心的 gateway 介面替身（只需存在，供 EcpayGatewayBase implements）。 */
    interface YSGatewayInterface {}
}

namespace YangSheep\YSCartEcpay\Support {
    class Settings {
        public static function payment_credentials(): array {
            return [ 'merchant_id' => 'M1', 'test_mode' => false ];
        }
        public static function has_payment_credentials(): bool {
            return true;
        }
        public static function gateway_enabled( string $k ): bool {
            return true;
        }
    }

    class ScalarColumnWriter {
        public static function write( int $id, array $data ): array {
            return [ 'state' => 'VERIFIED' ];
        }
        public static function is_persisted( array $r ): bool {
            return true;
        }
    }
}

namespace {
    $core_root = (string) ( getenv( 'YS_CORE_ROOT' ) ?: dirname( __DIR__, 3 ) . '/ys-cart' );
    $core = $core_root . '/src/Services/Payment/';
    require_once $core . 'YSPaymentDetailResult.php';
    require_once $core . 'YSPaymentDispatch.php';
    // 核心 3.0.5 起讀付款明細會用到 YSPaymentDetailJson；更早的核心沒有這個檔。
    if ( is_file( $core . 'YSPaymentDetailJson.php' ) ) { require_once $core . 'YSPaymentDetailJson.php'; }
    require_once $core . 'YSPaymentDetailStore.php';
    require_once dirname( __DIR__, 2 ) . '/src/Support/DetailWriteOutcome.php';
    require_once dirname( __DIR__, 2 ) . '/src/Support/OrderPaymentDetail.php';
    require_once dirname( __DIR__, 2 ) . '/src/Payment/CoreRefundAuthorization.php';
    require_once dirname( __DIR__, 2 ) . '/src/Cli/EcpayRefundAttemptCommand.php';

    use YangSheep\YSCartEcpay\Cli\EcpayRefundAttemptCommand as Sync;

    $pass   = 0;
    $fail   = 0;
    $assert = static function ( bool $ok, string $label ) use ( &$pass, &$fail ): void {
        if ( $ok ) {
            ++$pass;
            echo "  PASS  {$label}\n";
            return;
        }
        ++$fail;
        echo "  FAIL  {$label}\n";
    };

    $fingerprint = [
        'amount'            => 1000,
        'charged_amount'    => 1000,
        'trade_no'          => 'TN-1',
        'merchant_trade_no' => 'YS7Tabc',
        'gwsr'              => 'GW-1',
        'merchant_id'       => 'M1',
        'environment'       => 'live',
    ];

    /** 造出「provider attempt 仍 pending、core entry 為指定形狀」的訂單。 */
    $seed = static function ( array $core_entry ) use ( $fingerprint ): void {
        global $wpdb;
        $wpdb = new SyncFakeWpdb();
        $wpdb->value = wp_json_encode( [
            'trade_no'                => 'TN-1',
            'mer_trade_no'            => 'YS7Tabc',
            'gwsr'                    => 'GW-1',
            'ecpay_merchant_id'       => 'M1',
            'ecpay_environment'       => 'live',
            'ecpay_charged_amount'    => 1000,
            '_ys_ecpay_refunds'       => [
                'req-1' => array_merge( $fingerprint, [ 'status' => 'pending' ] ),
            ],
            '_ys_refund_finalization' => [ 'req-1' => $core_entry ],
        ] );
    };

    $status_of = static function (): string {
        global $wpdb;
        $d = json_decode( (string) $wpdb->value, true ) ?: [];
        return (string) ( $d['_ys_ecpay_refunds']['req-1']['status'] ?? '?' );
    };

    $snapshot = [ 'gateway_id' => 'ys_ec_ecpay_credit' ];

    // ── (a) paid 的**唯一**合法 tuple ──────────────────────────────────────
    $seed( [
        'gateway_id'    => 'ys_ec_ecpay_credit',
        'amount'        => 1000,
        'status'        => 'provider_done',
        'provider_done' => true,
        'finalized'     => false,
        'record_only'   => false,
    ] );
    $r = Sync::on_core_resolved( [], 7, 'req-1', 'paid', $snapshot );
    $assert(
        1 === count( $r ) && ! empty( $r[0]['success'] ) && 'done' === $status_of(),
        '(a) paid + provider_done(status) + provider_done(flag)=true → 同步為 done'
    );

    // ── (b) 🔴 status 對但旗標沒設起來 → 拒絕 ──────────────────────────────
    $seed( [
        'gateway_id'    => 'ys_ec_ecpay_credit',
        'amount'        => 1000,
        'status'        => 'provider_done',
        'provider_done' => false, // 核定寫入只完成一半
        'finalized'     => false,
        'record_only'   => false,
    ] );
    $r = Sync::on_core_resolved( [], 7, 'req-1', 'paid', $snapshot );
    $assert(
        1 === count( $r ) && empty( $r[0]['success'] ) && 'pending' === $status_of(),
        '(b) 🔴 status=provider_done 但旗標 false → 拒絕同步（核定只完成一半）'
    );

    // ── (c) 🔴 submitting 不再被接受（核定還沒完成）────────────────────────
    foreach ( [ 'submitting', 'paid', 'provider_pending', '' ] as $bad_status ) {
        $seed( [
            'gateway_id'    => 'ys_ec_ecpay_credit',
            'amount'        => 1000,
            'status'        => $bad_status,
            'provider_done' => true,
            'finalized'     => false,
            'record_only'   => false,
        ] );
        $r = Sync::on_core_resolved( [], 7, 'req-1', 'paid', $snapshot );
        $assert(
            1 === count( $r ) && empty( $r[0]['success'] ) && 'pending' === $status_of(),
            '(c:' . ( '' === $bad_status ? '(空)' : $bad_status ) . ') 🔴 非 provider_done 的狀態一律拒絕'
        );
    }

    // ── (d) aborted 的**唯一**合法 tuple ───────────────────────────────────
    $seed( [
        'gateway_id'    => 'ys_ec_ecpay_credit',
        'amount'        => 1000,
        'status'        => 'aborted_provider_rejected',
        'finalized'     => true,
        'provider_done' => false,
        'record_only'   => false,
    ] );
    $r = Sync::on_core_resolved( [], 7, 'req-1', 'aborted', $snapshot );
    $assert(
        1 === count( $r ) && ! empty( $r[0]['success'] ) && 'failed' === $status_of(),
        '(d) aborted + aborted_provider_rejected + finalized=true → 同步為 failed'
    );

    // ── (e) 🔴 aborted 但 finalized 沒設 → 拒絕 ────────────────────────────
    $seed( [
        'gateway_id'    => 'ys_ec_ecpay_credit',
        'amount'        => 1000,
        'status'        => 'aborted_provider_rejected',
        'finalized'     => false,
        'provider_done' => false,
        'record_only'   => false,
    ] );
    $r = Sync::on_core_resolved( [], 7, 'req-1', 'aborted', $snapshot );
    $assert(
        1 === count( $r ) && empty( $r[0]['success'] ) && 'pending' === $status_of(),
        '(e) 🔴 aborted 但 finalized 沒設起來 → 拒絕同步'
    );

    // ── (f) 🔴 aborted 卻同時 provider_done=true → 兩個事實矛盾，拒絕 ───────
    $seed( [
        'gateway_id'    => 'ys_ec_ecpay_credit',
        'amount'        => 1000,
        'status'        => 'aborted_provider_rejected',
        'finalized'     => true,
        'provider_done' => true, // 說沒退成，又說 provider 完成了
        'record_only'   => false,
    ] );
    $r = Sync::on_core_resolved( [], 7, 'req-1', 'aborted', $snapshot );
    $assert(
        1 === count( $r ) && empty( $r[0]['success'] ) && 'pending' === $status_of(),
        '(f) 🔴 aborted 卻標著 provider_done → 互相矛盾，拒絕同步'
    );

    // ── (g) 旗標型別必須是 exact bool（1／"1" 不算）─────────────────────────
    $seed( [
        'gateway_id'    => 'ys_ec_ecpay_credit',
        'amount'        => 1000,
        'status'        => 'provider_done',
        'provider_done' => 1, // 不是 true
        'finalized'     => false,
        'record_only'   => false,
    ] );
    $r = Sync::on_core_resolved( [], 7, 'req-1', 'paid', $snapshot );
    $assert(
        1 === count( $r ) && empty( $r[0]['success'] ) && 'pending' === $status_of(),
        '(g) 🔴 旗標是 1 而不是 true → 拒絕（型別敏感）'
    );

    // ══ bootstrap 版本 gate（合流後：gate 在 bootstrap 以 core_requirements()
    // 執行——版本＋能力＋schema 三層；常數改為 YS_CART_ECPAY_REQUIRES_CORE）══
    require_once dirname( __DIR__, 2 ) . '/src/Plugin.php';

    use YangSheep\YSCartEcpay\Plugin;

    $bootstrap_src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/ys-cart-ecpay.php' );
    $assert(
		str_contains( $bootstrap_src, "define( 'YS_CART_ECPAY_REQUIRES_CORE', '3.0.5' );" )
		&& str_contains( $bootstrap_src, "define( 'YS_CART_ECPAY_RUNTIME_MIN_CORE', '2.67.11' );" ),
		'(h) 宣告搭配核心 3.0.5；執行的最低門檻仍是 2.67.11（attempt-safe callback 與 payable handoff 契約）'
    );

    // 模擬 bootstrap 的常數（測試 process 不載入主檔；上一個斷言已證明主檔
    // 定義的就是這個值）。
    define( 'YS_CART_ECPAY_REQUIRES_CORE', '3.0.5' );
    define( 'YS_CART_ECPAY_RUNTIME_MIN_CORE', '2.67.11' );

    // 核心常數不存在（外掛單獨啟用、或核心未載入）→ met=false／core_missing，
    // 不得當成「可能沒問題」。
    $gate_missing = Plugin::core_requirements();
    $assert(
        ! defined( 'YS_ECOMMERCE_VERSION' )
        && false === $gate_missing['met']
        && 'core_missing' === $gate_missing['reason'],
        '(h2) 核心版本常數缺席 → 不滿足（不得當成「可能沒問題」）'
    );

    // 版本不符時：bootstrap 在 Plugin::instance()->init() **之前**就以 gate 擋下、
    // 只掛 admin_notices 後 return——gateway／物流／REST／CLI（在 init 內註冊）
    // 一律不會被註冊。以來源順序斷言（gate 分支必須先於 init 呼叫）。
    $pos_gate   = strpos( $bootstrap_src, 'Plugin::core_requirements()' );
    $pos_notice = strpos( $bootstrap_src, "add_action(\n\t\t\t\t'admin_notices'" );
    if ( false === $pos_notice ) {
        $pos_notice = strpos( $bootstrap_src, "'admin_notices'" );
    }
    $pos_init = strpos( $bootstrap_src, 'Plugin::instance()->init()' );
    $assert(
        false !== $pos_gate && false !== $pos_notice && false !== $pos_init
        && $pos_gate < $pos_init && $pos_notice < $pos_init
        && 1 === preg_match( '/if \( ! \$ys_cart_ecpay_gate\[\'met\'\] \) \{.*?return;/s', $bootstrap_src ),
        '(h3) 🔴 gate 不符 → admin_notices＋return 先於 init()，gateway／物流／REST／CLI 一律不註冊'
    );

    // 核心太舊（2.56.12 < 2.67.11）→ met=false／core_too_old，訊息帶出所需版本。
    define( 'YS_ECOMMERCE_VERSION', '2.56.12' );
    $gate_old = Plugin::core_requirements();
    $assert(
        false === $gate_old['met']
        && 'core_too_old' === $gate_old['reason']
		&& str_contains( $gate_old['message'], '需要 YS CART 3.0.5 以上（目前 2.56.12）' ),
        '(h4) 核心太舊 → core_too_old 且訊息帶出要更新到的版本'
    );

    // 版本足夠時的放行路徑：define 不可重定義，無法在同一 process 內模擬；以來源斷言擋下的門檻是
    // YS_CART_ECPAY_RUNTIME_MIN_CORE。各版本核心的實際放行由 v060 以子行程逐一執行。
    $plugin_src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Plugin.php' );
    $assert(
        str_contains( $plugin_src, "defined( 'YS_CART_ECPAY_REQUIRES_CORE' ) ? YS_CART_ECPAY_REQUIRES_CORE" )
        && str_contains( $plugin_src, "defined( 'YS_CART_ECPAY_RUNTIME_MIN_CORE' ) ? YS_CART_ECPAY_RUNTIME_MIN_CORE" )
        && str_contains( $plugin_src, "version_compare( (string) YS_ECOMMERCE_VERSION, \$minimum, '<' )" ),
        '(h5) 停用門檻以 YS_CART_ECPAY_RUNTIME_MIN_CORE 為準，訊息寫 YS_CART_ECPAY_REQUIRES_CORE'
    );

    $assert(
        str_contains( $plugin_src, "method_exists( '\\YangSheep\\Ecommerce\\Security\\YSWebhookGuard', 'reserve' )" )
        && str_contains( $plugin_src, "method_exists( '\\YangSheep\\Ecommerce\\Security\\YSWebhookGuard', 'commit_replay' )" )
        && str_contains( $plugin_src, "method_exists( '\\YangSheep\\Ecommerce\\Security\\YSReplayReservation', 'get_token' )" )
        && str_contains( $plugin_src, "method_exists( '\\YangSheep\\Ecommerce\\Services\\Shipping\\YSShippingDispatchAuthority', 'with_order_serialization' )" )
        && str_contains( $plugin_src, "method_exists( '\\YangSheep\\Ecommerce\\Services\\Shipping\\YSShippingPipelineService', 'publish_advance_hook' )" ),
        '(h6) runtime capability gate 要求完整 typed replay、order serialization 與 deferred hook，不能 false-green'
    );

    // ══ #2G：MerchantTradeNo 由穩定 operation key 導出 ═══════════════════════
    //
    // 舊版是 `'YS' . $order_id . 'T' . time()`：同一次付款嘗試每被驅動一次就得到
    // 一個新的交易編號。只要 process_payment() 被重新進入（續作、接管、未來新增
    // 的任何路徑），綠界那邊就多出一筆新交易，而顧客手上那張舊表單仍然付得成——
    // 我們的 mer_trade_no 已經指向另一筆，那筆錢因此無人認領。
    require_once dirname( __DIR__, 2 ) . '/src/Payment/EcpayGatewayBase.php';

    use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch as Dispatch;

    $gateway = new class extends \YangSheep\YSCartEcpay\Payment\EcpayGatewayBase {
        public function get_id(): string {
            return 'ys_ec_ecpay_credit';
        }
        public function get_title(): string {
            return 'ECPay';
        }
        protected function gateway_key(): string {
            return 'credit';
        }
        protected function choose_payment(): string {
            return 'Credit';
        }
        /** 讓測試看得到 protected 的導出邏輯。 */
        public function derive( int $order_id, array $detail = [] ): string {
            return $this->make_merchant_trade_no( $order_id, $detail );
        }
    };

    $attempt_a = [ 'generation' => 1, 'nonce' => 'nonce-a' ];
    $attempt_b = [ 'generation' => 2, 'nonce' => 'nonce-b' ];

    $derive = static function ( array $attempt, int $order_id = 7, array $detail = [] ) use ( $gateway ): string {
        return Dispatch::with_context(
            'tok',
            $order_id,
            Dispatch::operation_key( $order_id, $attempt ),
            static fn (): string => $gateway->derive( $order_id, $detail )
        );
    };

    $mtn_1 = $derive( $attempt_a );
    $mtn_2 = $derive( $attempt_a );
    $mtn_3 = $derive( $attempt_b );
    $mtn_4 = $derive( $attempt_a, 8 );

    $assert(
        '' !== $mtn_1
        && $mtn_1 === $mtn_2
        && $mtn_1 !== $mtn_3
        && $mtn_1 !== $mtn_4,
        '(i1) 🔴 同一次嘗試導出同一個 MerchantTradeNo；換 attempt／換訂單則不同 — ' . $mtn_1
    );

    $assert(
        20 === strlen( $mtn_1 ) && 1 === preg_match( '/^[A-Za-z0-9]+$/', $mtn_1 ),
        '(i2) 符合綠界格式（20 字元英數） — 長度 ' . strlen( $mtn_1 )
    );

    // 沒有 dispatch context → 空字串（呼叫端據此中止），**不得**退回 time()
    $assert(
        '' === $gateway->derive( 7 ),
        '(i3) 🔴 沒有 dispatch context → 回空字串，不得用時間頂替'
    );

    // 續作：這個 operation 已經有交易編號就沿用（已送到綠界的那一個才是事實）
    $key      = Dispatch::operation_key( 7, $attempt_a );
    $existing = [ 'ecpay_operation_key' => $key, 'mer_trade_no' => 'YSLEGACY0000000001' ];
    $assert(
        'YSLEGACY0000000001' === $derive( $attempt_a, 7, $existing ),
        '(i4) 🔴 同一個 operation 已有交易編號 → 沿用，不另外導出新的'
    );

    // 但別的 operation 的交易編號不得被沿用
    $other = [ 'ecpay_operation_key' => Dispatch::operation_key( 7, $attempt_b ), 'mer_trade_no' => 'YSOTHER00000000001' ];
    $assert(
        $mtn_1 === $derive( $attempt_a, 7, $other ),
        '(i5) 🔴 屬於別的 operation 的交易編號不得沿用'
    );

    // ══ 核定的退款在本外掛沒有送出紀錄 ═══════════════════════════════════
    //
    // 先前那一筆還凍結時又送一次，或還沒寫下送出紀錄就中斷：YS CART 凍結了這個請求，本外掛沒有它的紀錄。先前本外掛這時什麼都不回報，
    // YS CART 就當成沒有同步：指令其實已經解開凍結，畫面卻顯示「尚未解除凍結」，並以失敗結束。下面直接用核心的判讀重現。
    require_once $core_root . '/src/Handlers/YSRefundHandler.php';
    define( 'WP_CLI', true ); // 當成在命令列執行，看外掛印出的警告
    $GLOBALS['ys_filter_callbacks']['ys_ec_refund_finalization_sync'] = [ [ Sync::class, 'on_core_resolved' ] ];
    $core_judge = new ReflectionMethod( \YangSheep\Ecommerce\Handlers\YSRefundHandler::class, 'sync_provider_ledger' );

    /** $core_over 改 YS CART 那一列；$detail_over 換掉 payment_detail 的欄位（預設＝本外掛沒有任何退款紀錄）。 */
    $resolve = static function ( string $mark, array $core_over = [], array $detail_over = [] ) use ( $seed, $core_judge ): array {
        global $wpdb;
        $core_entry = array_merge( [
            'gateway_id'             => 'ys_ec_ecpay_credit',
            'amount'                 => 1000,
            'status'                 => 'paid' === $mark ? 'provider_done' : 'aborted_provider_rejected',
            'provider_done'          => 'paid' === $mark,
            'finalized'              => 'aborted' === $mark,
            'record_only'            => false,
            'requires_provider_sync' => true,
        ], $core_over );
        $seed( $core_entry );
        $wpdb->value = wp_json_encode( array_merge( json_decode( (string) $wpdb->value, true ), [ '_ys_ecpay_refunds' => [] ], $detail_over ) );
        $before      = $wpdb->value;

        \WP_CLI::$warnings = [];
        $report  = Sync::on_core_resolved( [], 7, 'req-1', $mark, $core_entry );
        $printed = \WP_CLI::$warnings;
        $core    = $core_judge->invoke( null, 7, 'req-1', $mark, $core_entry );

        return [
            'report'    => $report,
            'printed'   => $printed,
            'core'      => $core,
            'unchanged' => $before === $wpdb->value,
        ];
    };

    // 記成已退款時，YS CART 已經把這筆記成退好了，本外掛卻沒有送出過它：要請人到綠界後台確認錢實際有沒有退，
    // 並在命令列印出來（同步成功時 YS CART 不顯示外掛的回報）。
    $no_attempt = [
        'aborted' => '綠界外掛沒有這筆退款的送出紀錄。',
        'paid'    => '綠界外掛沒有送出過這筆退款，請到綠界後台確認這筆錢實際有沒有退。',
    ];
    foreach ( [ 'aborted', 'paid' ] as $mark ) {
        $r = $resolve( $mark );
        $assert(
            1 === count( $r['report'] ) && true === $r['report'][0]['success'] && 'ys_ec_ecpay_credit' === $r['report'][0]['gateway_id']
            && $no_attempt[ $mark ] . '這筆沒有凍結要解除' === $r['report'][0]['message'] && $r['unchanged']
            && ( 'paid' === $mark ? [ $r['report'][0]['message'] ] : [] ) === $r['printed'],
            "(j1:{$mark}) [修前紅] 沒有送出紀錄、也沒有別筆凍結 → 照事實回報沒有凍結要解除，不寫入任何資料；記成已退款時請人到綠界後台確認，並在命令列印出來"
        );
        $assert(
            true === $r['core']['ok'] && '' === $r['core']['warning'],
            "(j2:{$mark}) [修前紅] YS CART 的判讀：同步成功，不顯示「尚未解除凍結」 — " . $r['core']['warning']
        );
    }

    $r = $resolve( 'aborted', [], [ '_ys_ecpay_refunds' => [ 'old-req' => array_merge( $fingerprint, [ 'status' => 'failed' ] ) ] ] );
    $assert( true === $r['core']['ok'], '(j3) [修前紅] 別筆已經有結果 → 不算凍結' );

    // 真的還凍結：另一筆退款還沒有記下結果。維持失敗，但說明是哪一筆、怎麼處理。
    foreach ( [ 'aborted', 'paid' ] as $mark ) {
        $r       = $resolve( $mark, [], [ '_ys_ecpay_refunds' => [ 'old-req' => array_merge( $fingerprint, [ 'status' => 'pending' ] ) ] ] );
        $command = "wp ys-cart refund-finalization resolve --order='7' --request='old-req' --mark='paid'";
        $assert(
            1 === count( $r['report'] ) && false === $r['report'][0]['success'] && $r['unchanged']
            && str_starts_with( $r['report'][0]['message'], $no_attempt[ $mark ] )
            && false === $r['core']['ok'] && str_contains( $r['core']['warning'], '另一筆退款（請求 old-req）' ) && str_contains( $r['core']['warning'], $command ),
            "(j4:{$mark}) [修前紅] 另一筆還凍結 → 照樣回報失敗，寫明是哪一筆並附上指令"
        );
    }

    // 下面這些都不能說「沒有送出紀錄」，或不是本外掛要回報的退款：照舊不回報。
    $silent = [
        '別的付款方式'         => [ 'aborted', [ 'gateway_id' => 'ys_ec_other_credit' ], [] ],
        '舊紀錄沒有付款方式'   => [ 'aborted', [ 'gateway_id' => '' ], [] ],
        '只記在訂單上的退款'   => [ 'paid', [ 'record_only' => true ], [] ],
        '核定還沒有寫完整'     => [ 'aborted', [ 'finalized' => false ], [] ],
        '核定狀態還在送出中'   => [ 'paid', [ 'status' => 'submitting' ], [] ],
        '核定前後矛盾'         => [ 'aborted', [ 'provider_done' => true ], [] ],
        '另外留有送出時的事實' => [ 'aborted', [], [ '_ys_ecpay_orphan_facts' => [ 'req-1' => [ [ 'phase' => 'done' ] ] ] ] ],
        '這一筆的紀錄壞掉'     => [ 'aborted', [], [ '_ys_ecpay_refunds' => [ 'req-1' => 'broken' ] ] ],
        '整份退款紀錄壞掉'     => [ 'aborted', [], [ '_ys_ecpay_refunds' => 'broken' ] ],
    ];
    foreach ( $silent as $label => [ $mark, $core_over, $detail_over ] ) {
        $r = $resolve( $mark, $core_over, $detail_over );
        $assert( [] === $r['report'] && $r['unchanged'], "(j5:{$label}) 不回報" );
    }

    // 另一筆還凍結、但它的請求編號格式不對：照樣回報失敗，不組指令。
    $payloads = [ '分號' => 'old; rm -rf ~', '指令替換' => '$(id)', '反引號' => '`id`', '單引號' => "old' --mark='paid", '多塞參數' => 'old --mark=paid', '換行' => "old\nid", '中文' => '請求一' ];
    foreach ( $payloads as $label => $bad ) {
        $r       = $resolve( 'aborted', [], [ '_ys_ecpay_refunds' => [ $bad => array_merge( $fingerprint, [ 'status' => 'pending' ] ) ] ] );
        $message = (string) ( $r['report'][0]['message'] ?? '' );
        $assert(
            1 === count( $r['report'] ) && false === $r['report'][0]['success'] && false === $r['core']['ok'] && $r['unchanged']
            && str_contains( $message, '請求編號格式不對，請主機管理者到綠界後台核對後再處理。' )
            && ! str_contains( $message, 'wp ys-' ) && ! str_contains( $message, $bad ) && ! str_contains( $r['core']['warning'], $bad ),
            "(j6:{$label}) [修前紅] 另一筆的請求編號格式不對 → 照樣回報失敗，不組指令"
        );
    }

    // 命令列的 resolve 子命令、CAS 落敗的回報也只放核對過的請求編號，參數加引號；格式不對就不組指令。
    // 編號可能是操作者自己打的，也可能是後台退款 API 帶進來、寫進兩邊紀錄的。
    $paid_entry = [ 'gateway_id' => 'ys_ec_ecpay_credit', 'amount' => 1000, 'status' => 'provider_done', 'provider_done' => true, 'finalized' => false, 'record_only' => false ];
    $with_id    = static function ( string $request_id ) use ( $seed, $paid_entry ): void {
        global $wpdb;
        $seed( $paid_entry );
        $detail                            = json_decode( (string) $wpdb->value, true );
        $detail['_ys_ecpay_refunds']       = [ $request_id => $detail['_ys_ecpay_refunds']['req-1'] ];
        $detail['_ys_refund_finalization'] = [ $request_id => $detail['_ys_refund_finalization']['req-1'] ];
        $wpdb->value                       = wp_json_encode( $detail );
    };
    $cli_resolve = static function ( string $request_id ) use ( $with_id ): string {
        $with_id( $request_id );
        try {
            ( new Sync() )->resolve( [], [ 'order' => '7', 'request' => $request_id, 'mark' => 'done' ] );
        } catch ( \RuntimeException $stop ) {
            return $stop->getMessage();
        }
        return '（沒有中止）';
    };
    $cas_lost = static function ( string $request_id ) use ( $with_id, $snapshot ): string {
        global $wpdb;
        $with_id( $request_id );
        $wpdb->lose_cas = true;
        $r = Sync::on_core_resolved( [], 7, $request_id, 'paid', $snapshot );
        return 1 === count( $r ) && false === $r[0]['success'] ? (string) $r[0]['message'] : '（沒有回報失敗）';
    };
    $assert(
        str_contains( $cli_resolve( 'req-1' ), PHP_EOL . "  wp ys-cart refund-finalization resolve --order='7' --request='req-1' --mark='paid'" . PHP_EOL ),
        '(j7) [修前紅] resolve 子命令：請求編號格式對 → 印出加了引號的 YS CART 核定指令'
    );
    $assert(
        str_ends_with( $cas_lost( 'req-1' ), "請重新執行 wp ys-cart refund-finalization resolve --order='7' --request='req-1' --mark='paid'" ),
        '(j8) [修前紅] CAS 落敗：請求編號格式對 → 附上加了引號的 YS CART 核定指令'
    );
    $more = [ '管線' => 'old | cat /etc/passwd', '且' => 'old && id', '重導' => 'old>/tmp/x', '開頭是減號' => '-old', '太長' => str_repeat( 'a', 192 ) ];
    foreach ( $payloads + $more as $label => $bad ) {
        foreach ( [ 'j9' => $cli_resolve( $bad ), 'j10' => $cas_lost( $bad ) ] as $cell => $message ) {
            $assert(
                str_contains( $message, '請求編號格式不對，請主機管理者到綠界後台核對後再處理。' ) && ! str_contains( $message, $bad )
                && 1 !== preg_match( '/wp ys-cart refund-finalization resolve --/', $message ),
                "({$cell}:{$label}) [修前紅] " . ( 'j9' === $cell ? 'resolve 子命令' : 'CAS 落敗' ) . '：請求編號格式不對 → 不組指令'
            );
        }
    }

    echo "\ncore sync tuple + bootstrap gate: {$pass} PASS / {$fail} FAIL\n";
    exit( $fail > 0 ? 1 : 0 );
}
