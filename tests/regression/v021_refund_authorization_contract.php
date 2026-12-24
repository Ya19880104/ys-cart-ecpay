<?php
/**
 * v021 — 退款授權的單一驗證器、查詢採信條件、終態 readback（審查 #2E B7–B12）
 *
 * 六個缺口，共同的形狀是「同一個問題有好幾個寬鬆程度不同的答案」：
 *
 *   7.  「這筆退款可以送 DoAction 嗎」在三個地方各有一份判定：reservation 完整
 *       檢查、`mark_attempt()` 只看 gateway、core sync 只看 gateway 與金額。
 *       reserve 通過之後核心把請求核定、改派、改金額，後續完全看不出來。
 *       旗標缺欄位也被當成 false 放行——那不是「沒被設定」，是「無法證明」。
 *   8.  QueryTradeInfo 只看 `is_array( data )`：非 2xx、CheckMacValue 不符、
 *       「查無此交易」的錯誤回應全都帶著 populated data，於是一份無法證明來源
 *       （甚至不是這筆交易）的回應被拿來當退款依據。
 *   9.  core sync 拿 CAS **之外**的快照比對 gateway 與金額。
 *   10. `YSOrder::update()` 回 true 不代表寫進去了（affected=0 也是 true，而那
 *       可能是「訂單不存在」）。TradeNo 空字串也照寫。
 *   11. 終態冪等只比 status：一筆 `executed=E` 的 done 會讓 `executed=E,N` 的
 *       請求被當成「已經落盤過」。
 *   12. CLI 看不到 operation token、送出的步驟、RtnCode、商店與環境。
 *
 * 全部以**執行 production 程式碼**驗證，並以 DoAction 呼叫次數作為「有沒有真的
 * 送出金流」的量測。
 *
 * Run: php tests/regression/v021_refund_authorization_contract.php
 */

declare(strict_types=1);

namespace {
    if (!defined('ABSPATH')) {
        define('ABSPATH', __DIR__);
    }

    function wp_json_encode($data)
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    function current_time(string $type): string
    {
        return '2026-08-11 00:00:00';
    }

    function sanitize_text_field($value): string
    {
        return trim(strip_tags((string) $value));
    }

    function __($text, $domain = '')
    {
        return $text;
    }

    require_once __DIR__ . '/fixtures/payment_detail_wpdb_adapter.php';

    final class FakeWpdb extends PaymentDetailWpdbAdapter {}
}

namespace YangSheep\Ecommerce\Gateways {
    interface YSGatewayInterface {}
}

namespace YangSheep\Ecommerce\Models {
    class YSOrder
    {
        public static float $total = 1000.0;
        public static float $refunded = 0.0;

        public static function table(): string
        {
            return 'wp_ys_ec_orders';
        }

        public static function forget(int $id): void {}

        public static function find(int $id): ?object
        {
            global $wpdb;
            if (false === $wpdb->value) {
                return null;
            }
            return (object) [
                'id' => $id,
                'total' => self::$total,
                'refunded_amount' => self::$refunded,
                'payment_detail' => $wpdb->value,
                'gateway_trade_no' => 'TN-1',
            ];
        }

        public static function update(int $id, array $data): bool
        {
            return true;
        }
    }
}

namespace YangSheep\Ecommerce\Utils {
    class YSLogger
    {
        public static array $errors = [];
        public static function error(string $c, string $m, array $ctx = []): void { self::$errors[] = [$c, $m, $ctx]; }
        public static function warning(string $c, string $m, array $ctx = []): void {}
        public static function info(string $c, string $m, array $ctx = []): void {}
    }
}

namespace YangSheep\YSCartEcpay {
    final class Plugin
    {
        public static function manifest(): array { return []; }
    }
}

namespace YangSheep\YSCartEcpay\Support {
    class Settings
    {
        public static bool $test_mode = false;

        public static function payment_credentials(): array
        {
            return [
                'merchant_id' => 'M1',
                'hash_key' => 'K',
                'hash_iv' => 'I',
                'test_mode' => self::$test_mode,
            ];
        }

        public static function has_payment_credentials(): bool { return true; }
        public static function gateway_enabled(string $k): bool { return true; }
    }
}

namespace YangSheep\YSCartEcpay\Payment {
    class EcpayPaymentClient
    {
        /** @var list<array{0:string,1:mixed}> */
        public static array $calls = [];
        public static array $close = ['state' => 'closed', 'message' => ''];
        public static array $query = [
            'success' => true,
            'mac_verified' => true,
            'data' => ['MerchantTradeNo' => 'YS7Tabc', 'TradeNo' => 'TN-1'],
        ];
        public static array $do_action_results = [];
        /** 每次 do_action 呼叫當下的 ledger 快照（證明「送出前已落盤」）。 */
        public static array $ledger_at_send = [];

        public static function is_canonical_twd($amount): bool
        {
            if (is_int($amount)) {
                return $amount > 0;
            }
            if (!is_float($amount) || !is_finite($amount) || $amount <= 0) {
                return false;
            }
            return abs($amount - round($amount)) < 1e-9;
        }

        public function query_trade(string $mtn): array
        {
            self::$calls[] = ['query_trade', $mtn];
            return self::$query;
        }

        public function query_credit_close_status(string $gwsr, int $amount): array
        {
            self::$calls[] = ['query_close', $gwsr];
            return self::$close;
        }

        public function do_action_refund(string $mtn, string $tn, float $amount, string $action = 'R'): array
        {
            global $wpdb;
            self::$calls[] = ['do_action', $action];

            $detail = json_decode((string) $wpdb->value, true);
            self::$ledger_at_send[] = is_array($detail['_ys_ecpay_refunds'] ?? null)
                ? $detail['_ys_ecpay_refunds']
                : [];

            $next = array_shift(self::$do_action_results);
            return $next ?? ['success' => true, 'indeterminate' => false, 'data' => ['TradeNo' => $tn], 'message' => ''];
        }

        public static function do_action_count(): int
        {
            return count(array_filter(self::$calls, static fn(array $c): bool => 'do_action' === $c[0]));
        }

        public static function query_count(): int
        {
            return count(array_filter(self::$calls, static fn(array $c): bool => 'query_trade' === $c[0]));
        }
    }
}

namespace {
    $core_root = (string) ( getenv( 'YS_CORE_ROOT' ) ?: dirname(__DIR__, 3) . '/ys-cart' );
    $core = $core_root . '/src/Services/Payment/';
    require_once $core . 'YSPaymentDetailResult.php';
    // 核心 3.0.5 起讀付款明細會用到 YSPaymentDetailJson；更早的核心沒有這個檔。
    if ( is_file( $core . 'YSPaymentDetailJson.php' ) ) { require_once $core . 'YSPaymentDetailJson.php'; }
    require_once $core . 'YSPaymentDetailStore.php';
    require_once $core . 'YSPaymentDispatch.php';
    require_once $core . 'YSRefundFreezeNotice.php';
    require_once dirname(__DIR__, 2) . '/src/Support/DetailWriteOutcome.php';
    require_once dirname(__DIR__, 2) . '/src/Support/OrderPaymentDetail.php';
    require_once dirname(__DIR__, 2) . '/src/Support/ScalarColumnWriter.php';
    require_once dirname(__DIR__, 2) . '/src/Support/Utf8Text.php';
    require_once dirname(__DIR__, 2) . '/src/Payment/CoreRefundAuthorization.php';
    require_once dirname(__DIR__, 2) . '/src/Payment/EcpayGatewayBase.php';
    require_once dirname(__DIR__, 2) . '/src/Payment/EcpayCreditGateway.php';

    use YangSheep\Ecommerce\Models\YSOrder;
    use YangSheep\Ecommerce\Services\Payment\YSRefundFreezeNotice;
    use YangSheep\YSCartEcpay\Payment\EcpayCreditGateway;
    use YangSheep\YSCartEcpay\Payment\EcpayPaymentClient;
    use YangSheep\YSCartEcpay\Support\Settings;

    $pass = 0;
    $fail = 0;
    $assert = static function (bool $ok, string $label) use (&$pass, &$fail): void {
        if ($ok) {
            ++$pass;
            echo "  PASS  {$label}\n";
            return;
        }
        ++$fail;
        echo "  FAIL  {$label}\n";
    };

    $seed = static function (array $extra = [], ?array $core_entry = null): FakeWpdb {
        global $wpdb;
        $wpdb = new FakeWpdb();
        $base = [
            'trade_no' => 'TN-1',
            'mer_trade_no' => 'YS7Tabc',
            'gwsr' => 'GW-1',
            'payment_type' => 'Credit_CreditCard',
            'ecpay_payment_type' => 'Credit_CreditCard',
            'ecpay_stage' => '0',
            'ecpay_red_dan' => '0',
            'ecpay_charged_amount' => 1000,
            'ecpay_environment' => 'live',
            'ecpay_merchant_id' => 'M1',
            '_ys_refund_finalization' => [
                'req-1' => null === $core_entry
                    ? ['gateway_id' => 'ys_ec_ecpay_credit', 'amount' => 1000, 'status' => 'submitting', 'finalized' => false, 'provider_done' => false, 'record_only' => false]
                    : $core_entry,
            ],
        ];
        $wpdb->value = json_encode(array_merge($base, $extra), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        YSOrder::$total = 1000.0;
        YSOrder::$refunded = 0.0;
        Settings::$test_mode = false;
        EcpayPaymentClient::$calls = [];
        EcpayPaymentClient::$close = ['state' => 'closed', 'message' => ''];
        EcpayPaymentClient::$query = [
            'success' => true,
            'mac_verified' => true,
            'data' => ['MerchantTradeNo' => 'YS7Tabc', 'TradeNo' => 'TN-1'],
        ];
        EcpayPaymentClient::$do_action_results = [];
        EcpayPaymentClient::$ledger_at_send = [];
        \YangSheep\Ecommerce\Utils\YSLogger::$errors = [];

        return $wpdb;
    };

    $refund = static function (float $amount = 1000.0, string $request_id = 'req-1'): array {
        $gateway = new EcpayCreditGateway();
        return $gateway->process_refund(7, $amount, '', ['refund_request_id' => $request_id]);
    };

    $ledger = static function (string $request_id = 'req-1'): array {
        global $wpdb;
        $detail = json_decode((string) $wpdb->value, true);
        return is_array($detail['_ys_ecpay_refunds'][$request_id] ?? null)
            ? $detail['_ys_ecpay_refunds'][$request_id]
            : [];
    };

    use YangSheep\YSCartEcpay\Payment\CoreRefundAuthorization as Auth;

    $core_entry = static fn( array $over = [] ): array => array_merge( [
        'gateway_id'    => 'ys_ec_ecpay_credit',
        'status'        => 'submitting',
        'amount'        => 1000,
        'finalized'     => false,
        'provider_done' => false,
        'record_only'   => false,
    ], $over );

    // ══ B7：單一 validator ═══════════════════════════════════════════════
    $assert(
        null === Auth::problem( $core_entry(), 1000 ),
        '(a1) 完整且正確的 core entry → 通過'
    );

    // 超界字串不得飽和成 PHP_INT_MAX
    $assert(
        null === Auth::canonical_int( '999999999999999999999999' )
        && null === Auth::canonical_int( '1000abc' )
        && null === Auth::canonical_int( true )
        && 1000 === Auth::canonical_int( 1000 )
        && 1000 === Auth::canonical_int( '1000' ),
        '(a1b) 🔴 canonical_int：超界字串回 null（(int) 轉型會飽和成 PHP_INT_MAX）'
    );

    foreach ( [ 'finalized', 'provider_done', 'record_only' ] as $flag ) {
        $missing = $core_entry();
        unset( $missing[ $flag ] );
        $problem = Auth::problem( $missing, 1000 );
        $assert(
            is_array( $problem ) && 'core_flag_missing' === $problem['action'] && $flag === $problem['flag'],
            "(a2:{$flag}) 🔴 旗標**缺欄位** → 拒絕（缺欄位不是 false，是無法證明）"
        );
    }

    $assert(
        'core_flag_unreadable' === ( Auth::problem( $core_entry( [ 'record_only' => 'no' ] ), 1000 )['action'] ?? '' )
        && 'core_finalized' === ( Auth::problem( $core_entry( [ 'finalized' => true ] ), 1000 )['action'] ?? '' )
        // 🔴 #2F：**只**接受 exact bool。Core 產出的契約是 false／true；`'0'`
        // 不是它寫出來的形狀，接受它等於接受未知來源的值。
        && 'core_flag_unreadable' === ( Auth::problem( $core_entry( [ 'finalized' => '0' ] ), 1000 )['action'] ?? '' )
        && 'core_flag_unreadable' === ( Auth::problem( $core_entry( [ 'finalized' => 0 ] ), 1000 )['action'] ?? '' )
        && 'core_flag_unreadable' === ( Auth::problem( $core_entry( [ 'finalized' => 1 ] ), 1000 )['action'] ?? '' ),
        '(a3) 🔴 旗標只接受 exact bool：0、字串零、1 一律 fail-closed'
    );

    $assert(
        'core_amount_unreadable' === ( Auth::problem( $core_entry( [ 'amount' => '1000abc' ] ), 1000 )['action'] ?? '' )
        && 'core_amount_unreadable' === ( Auth::problem( $core_entry( [ 'amount' => true ] ), 1000 )['action'] ?? '' )
        // 🔴 #2F：只接受 Core 產出的 canonical 正整數；float／string 都不是。
        && 'core_amount_unreadable' === ( Auth::problem( $core_entry( [ 'amount' => 1000.0 ] ), 1000 )['action'] ?? '' )
        && 'core_amount_unreadable' === ( Auth::problem( $core_entry( [ 'amount' => '1000' ] ), 1000 )['action'] ?? '' )
        && 'core_amount_unreadable' === ( Auth::problem( $core_entry( [ 'amount' => 0 ] ), 0 )['action'] ?? '' )
        && 'core_amount_mismatch' === ( Auth::problem( $core_entry( [ 'amount' => 999 ] ), 1000 )['action'] ?? '' ),
        '(a4) 🔴 金額只接受 canonical 正整數（float／string／0 全部拒絕）'
    );

    $assert(
        'core_gateway_mismatch' === ( Auth::problem( $core_entry( [ 'gateway_id' => 'ys_ec_shopline_credit' ] ), 1000 )['action'] ?? '' )
        && 'core_not_submitting' === ( Auth::problem( $core_entry( [ 'status' => 'paid' ] ), 1000 )['action'] ?? '' )
        && 'no_core_request' === ( Auth::problem( null, 1000 )['action'] ?? '' ),
        '(a5) gateway／status／entry 不存在各自有可分辨的拒絕原因'
    );

    // 三個呼叫點共用同一份 validator（不得再各自寬鬆）
    $gateway_src = str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Payment/EcpayCreditGateway.php' ) );
    $assert(
        2 === substr_count( $gateway_src, 'CoreRefundAuthorization::problem_in(' )
        && ! str_contains( $gateway_src, "'ys_ec_ecpay_credit' !== (string) ( \$core_entry['gateway_id'] ?? '' )" ),
        '(a6) reservation 與 mark_attempt 共用同一份 validator，無各自寬鬆的殘留'
    );

    // ══ B7 行為：reserve 之後核心改派 → 終態不得落盤 ═════════════════════
    $seed();
    $wpdb->before_write = static function ( FakeWpdb $db, string $sql ): void {
        // 只在**終態**寫入前插隊：response_trade_no 只出現在那一次。
        if ( ! str_contains( $sql, 'response_trade_no' ) ) {
            return;
        }
        $db->before_write = null;
        $detail = json_decode( (string) $db->value, true ) ?: [];
        $detail['_ys_refund_finalization']['req-1']['status'] = 'paid'; // core 已核定
        $db->value = json_encode( $detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    };
    $r     = $refund();
    $entry = $ledger();
    $assert(
        empty( $r['success'] )
        && 'indeterminate' === ( $r['outcome'] ?? '' )
        && 'pending' === ( $entry['status'] ?? '' ),
        '(b1) 🔴 reserve 之後核心把請求核定 → 終態不落盤、回 indeterminate'
    );

    $orphans = ( json_decode( (string) $wpdb->value, true ) ?: [] )['_ys_ecpay_orphan_facts']['req-1'] ?? [];
    $assert(
        is_array( $orphans ) && [] !== $orphans,
        '(b2) 🔴 失去授權時 provider 事實仍被保存（人工核定唯一的依據）'
    );

    // ══ B8：查詢採信條件 ═════════════════════════════════════════════════
    $bad_queries = [
        'success=false'      => [ 'success' => false, 'mac_verified' => true, 'data' => [ 'MerchantTradeNo' => 'YS7Tabc' ], 'message' => 'x' ],
        'mac 未驗'            => [ 'success' => true, 'mac_verified' => false, 'data' => [ 'MerchantTradeNo' => 'YS7Tabc' ] ],
        'MerchantTradeNo 不符' => [ 'success' => true, 'mac_verified' => true, 'data' => [ 'MerchantTradeNo' => 'OTHER' ] ],
        'TradeNo 不符'        => [ 'success' => true, 'mac_verified' => true, 'data' => [ 'MerchantTradeNo' => 'YS7Tabc', 'TradeNo' => 'TN-OTHER' ] ],
        'data 非陣列'         => [ 'success' => true, 'mac_verified' => true, 'data' => 'oops' ],
    ];

    $all_blocked = true;
    foreach ( $bad_queries as $label => $query ) {
        $seed();
        EcpayPaymentClient::$query = $query;
        $r = $refund();
        if ( ! empty( $r['success'] ) || EcpayPaymentClient::do_action_count() > 0 ) {
            $all_blocked = false;
            echo "        ↳ {$label} 未被擋下\n";
        }
    }
    $assert( $all_blocked, '(c1) 🔴 五種不可採信的查詢回應全部零 DoAction' );

    // ══ B10：typed scalar write ══════════════════════════════════════════
    $assert(
        'TN-1' === \YangSheep\YSCartEcpay\Support\ScalarColumnWriter::required_string( ' TN-1 ' )
        && null === \YangSheep\YSCartEcpay\Support\ScalarColumnWriter::required_string( '' )
        && null === \YangSheep\YSCartEcpay\Support\ScalarColumnWriter::required_string( '   ' )
        && null === \YangSheep\YSCartEcpay\Support\ScalarColumnWriter::required_string( 0 )
        && null === \YangSheep\YSCartEcpay\Support\ScalarColumnWriter::required_string( null ),
        '(d1) required_string：空字串／空白／非字串一律不是識別碼'
    );

    $controller = str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Api/EcpayPaymentController.php' ) );
    $base       = str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Payment/EcpayGatewayBase.php' ) );
    $logistics  = str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Api/EcpayLogisticsController.php' ) );

    // AIO/base now bind scalars with payment_detail in the attempt/lifecycle CAS.
    // Logistics receipts use the same central CAS; separate scalars use exact
    // binary/NULL preimages and verified readback. Inspect the actual methods
    // reached by notify, so a decoy function cannot satisfy the contract.
    // Inspect executable tokens so historical comments cannot satisfy the path
    // assertions, and reject direct writes even when they are not inside an if.
    $code = static function ( string $source ): string {
        $result = '';
        foreach ( token_get_all( $source ) as $token ) {
            if ( is_array( $token ) ) {
                if ( in_array( $token[0], [ T_COMMENT, T_DOC_COMMENT, T_WHITESPACE ], true ) ) {
                    continue;
                }
                $result .= $token[1];
            } else {
                $result .= $token;
            }
        }
        return $result;
    };
    $controller_code = $code( $controller );
    $base_code = $code( $base );
    $logistics_code = $code( $logistics );
    $receipt_source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Support/LogisticsNotifyReceipt.php' );
    $receipt_code = $code( $receipt_source );
    $methods = static function ( string $source, string $class_name ) use ( $code ): array {
        $tokens = token_get_all( $source );
        $class_start = null;
        foreach ( $tokens as $index => $token ) {
            if ( ! is_array( $token ) || T_CLASS !== $token[0] ) {
                continue;
            }
            for ( $next = $index + 1; isset( $tokens[ $next ] ); ++$next ) {
                $candidate = $tokens[ $next ];
                if ( is_array( $candidate ) && in_array( $candidate[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) {
                    continue;
                }
                if ( is_array( $candidate ) && T_STRING === $candidate[0] && $class_name === $candidate[1] ) {
                    $class_start = $next;
                }
                break;
            }
            if ( null !== $class_start ) {
                break;
            }
        }
        if ( null === $class_start ) {
            return [];
        }
        $opens = static fn( mixed $token ): bool => '{' === $token
            || ( is_array( $token ) && in_array( $token[0], [ T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ], true ) );
        $result = [];
        $depth = 0;
        for ( $index = $class_start + 1; isset( $tokens[ $index ] ); ++$index ) {
            $token = $tokens[ $index ];
            if ( $opens( $token ) ) {
                ++$depth;
                continue;
            }
            if ( '}' === $token ) {
                if ( 0 === --$depth ) {
                    break;
                }
                continue;
            }
            if ( 1 !== $depth || ! is_array( $token ) || T_FUNCTION !== $token[0] ) {
                continue;
            }
            $name = null;
            for ( $next = $index + 1; isset( $tokens[ $next ] ) && '(' !== $tokens[ $next ]; ++$next ) {
                if ( is_array( $tokens[ $next ] ) && T_STRING === $tokens[ $next ][0] ) {
                    $name = $tokens[ $next ][1];
                }
            }
            for ( ; isset( $tokens[ $next ] ) && '{' !== $tokens[ $next ] && ';' !== $tokens[ $next ]; ++$next ) {}
            if ( null === $name || ! isset( $tokens[ $next ] ) || '{' !== $tokens[ $next ] ) {
                continue;
            }
            $body = '';
            $body_depth = 1;
            for ( ++$next; isset( $tokens[ $next ] ); ++$next ) {
                $part = $tokens[ $next ];
                if ( $opens( $part ) ) {
                    ++$body_depth;
                } elseif ( '}' === $part && 0 === --$body_depth ) {
                    break;
                }
                $body .= is_array( $part ) ? $part[1] : $part;
            }
            if ( 0 !== $body_depth || isset( $result[ $name ] ) ) {
                return [];
            }
            $result[ $name ] = $code( '<?php ' . $body );
            $index = $next;
        }
        return $result;
    };
    $logistics_methods = $methods( $logistics, 'EcpayLogisticsController' );
    $receipt_methods = $methods( $receipt_source, 'LogisticsNotifyReceipt' );
    $notify_code = $logistics_methods['notify'] ?? '';
    $shipping_code = $logistics_methods['update_order_shipping'] ?? '';
    $exact_code = $logistics_methods['write_exact_projection'] ?? '';
    $receipt_write = $receipt_methods['write'] ?? '';
    $query_at = strpos( $exact_code, '$affected=$wpdb->query(' );
    $readback_at = false === $query_at ? false : strpos( $exact_code, '$persisted=$wpdb->get_row(', $query_at );
    $verify_at = false === $readback_at ? false : strpos( $exact_code, 'foreach(array_merge($expected,$update)as$column=>$value)', $readback_at );
    $compare_at = false === $verify_at ? false : strpos( $exact_code, '!$this->same_raw_value($persisted->{$column},$value)', $verify_at );
    $failure_at = false === $compare_at ? false : strpos( $exact_code, 'returnfalse;', $compare_at );
    $success_at = strpos( $exact_code, 'returntrue;' );
    $receipt_routes = true;
    foreach ( [ 'admit', 'project', 'finish' ] as $method_name ) {
        $receipt_routes = $receipt_routes
            && str_contains( $receipt_methods[ $method_name ] ?? '', 'returnself::write(' )
            && str_contains( $shipping_code, 'LogisticsNotifyReceipt::' . $method_name . '(' );
    }
    $logistics_durable = $receipt_routes
        && str_contains( $notify_code, 'if(!$this->update_order_shipping(' )
        && str_contains( $receipt_write, '$result=OrderPaymentDetail::mutate($order_id,$mutator);' )
        && str_contains( $receipt_write, '$decision=$result->get_decision();' )
        && str_contains( $receipt_write, "return\$result->is_persisted()&&is_array(\$decision)?\$decision:['status'=>'error'];" )
        && str_contains( $receipt_methods['is_terminal'] ?? '', 'returnin_array($phase,self::TERMINAL,true);' )
        && preg_match( '/privateconstTERMINAL=(\[[^;]*\]);/', $receipt_code, $terminal_match )
        && ! str_contains( $terminal_match[1], "'error'" )
        && str_contains( $shipping_code, '$this->write_order_tracking(' )
        && str_contains( $shipping_code, '$this->sync_label(' )
        && str_contains( $logistics_methods['write_order_tracking'] ?? '', '$this->write_exact_projection(' )
        && str_contains( $logistics_methods['sync_label'] ?? '', 'return$this->write_exact_projection(' )
        && str_contains( $exact_code, ' IS NULL' ) && str_contains( $exact_code, 'null===$value' )
        && str_contains( $exact_code, 'AS BINARY) = CAST(%s AS BINARY)' )
        && str_contains( $exact_code, 'false===$affected||$affected<0||$affected>1||' )
        && false !== $query_at && false !== $readback_at && false !== $verify_at
        && false !== $compare_at && false !== $failure_at && false !== $success_at
        && $query_at < $readback_at && $readback_at < $verify_at && $verify_at < $compare_at
        && $compare_at < $failure_at && $failure_at < $success_at
        && 1 === substr_count( $exact_code, 'returntrue;' )
        && ! str_contains( $receipt_code, '$wpdb->query(' ) && ! str_contains( $receipt_code, '$wpdb->update(' );
    $attempt_code = $code( (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Payment/EcpayPaymentAttempt.php' ) );
    $detail_code = $code( (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Support/OrderPaymentDetail.php' ) );
    $lifecycle_code = $code( (string) file_get_contents( $core_root . '/src/Services/Payment/YSPaymentLifecycleService.php' ) );
    $bind_start = strpos( $attempt_code, 'publicstaticfunctionbind_payment_identity(' );
    $bind_end = false === $bind_start ? false : strpos( $attempt_code, 'publicstaticfunctioncallback_claim(', $bind_start );
    $bind_code = false === $bind_start || false === $bind_end ? '' : substr( $attempt_code, $bind_start, $bind_end - $bind_start );
    $direct_writes = false;
    foreach ( [ $controller_code, $base_code, $logistics_code, $receipt_code, $attempt_code, $detail_code ] as $writer_code ) {
        $direct_writes = $direct_writes || str_contains( $writer_code, 'YSOrder::update(' );
    }
    $assert(
        str_contains( $controller_code, 'YSPaymentLifecycleService::mark_paid(' )
        && str_contains( $controller_code, 'YSPaymentLifecycleService::mark_failed(' )
        && str_contains( $controller_code, 'YSPaymentLifecycleService::mark_pending_offline(' )
        && str_contains( $controller_code, 'EcpayPaymentAttempt::callback_lifecycle_options(' )
        && str_contains( $controller_code, "['gateway_trade_no'=>\$trade_no]" )
        && str_contains( $attempt_code, "\$options['columns']=\$columns;" )
        && str_contains( $lifecycle_code, 'YSPaymentDetailStore::mutate(' )
        && str_contains( $base_code, 'EcpayPaymentAttempt::bind_payment_identity(' )
        && str_contains( $base_code, 'if(!$persisted->is_persisted())' )
        && str_contains( $bind_code, 'returnOrderPaymentDetail::mutate(' )
        && str_contains( $bind_code, "['gateway_id'=>\$gateway_id,'payment_method'=>\$gateway_id]" )
        && str_contains( $detail_code, 'YSPaymentDetailStore::mutate(' )
        && str_contains( $detail_code, 'DetailWriteOutcome::from_core($result)' )
        && $logistics_durable
        && ! $direct_writes,
        '(d2) AIO／base 保留中央 CAS；物流 Receipt typed CAS 與 binary／NULL readback，無直接 YSOrder::update'
    );

    $writer_src = str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Support/ScalarColumnWriter.php' ) );
    $assert(
        str_contains( $writer_src, "public const VERIFIED" )
        && ! str_contains( $writer_src, "public const UPDATED" )
        && str_contains( $writer_src, "public const MISSING" )
        && str_contains( $writer_src, "public const CONFLICT" )
        && str_contains( $writer_src, "public const DB_ERROR" )
        && str_contains( $writer_src, 'YSOrder::find( $order_id )' )
        && str_contains( $writer_src, "(string) \$actual[ \$column ] !== (string) \$expected" ),
        '(d3) affected=0 一律回頭讀一次；只有逐字元相符才算成功的 no-op'
    );

    // ══ B11：終態 exact readback ═════════════════════════════════════════
    $assert(
        str_contains( $gateway_src, 'self::patch_readback_matches( $entry, $patch )' )
        && str_contains( $gateway_src, 'private static function patch_readback_matches(' )
        && str_contains( $gateway_src, "\$entry[ \$key ] !== \$expected" ),
        '(e1) 終態冪等要求逐欄 readback（含 executed／response_trade_no）'
    );

    // 行為：🔴 #2G — 既有 done 的 executed 與本次計畫不同 → **不得**當成冪等
    //
    // 這一筆只執行了 `E`（取消關帳），本次的計畫是 `R`。指紋相符只證明「講的是
    // 同一筆交易」，不證明「該做的都做完了」。#2F 在這裡回成功，於是核心會把一筆
    // 只做了一半的退款結案。
    $seed( [ '_ys_ecpay_refunds' => [ 'req-1' => [
        'status'            => 'done',
        'plan'              => 'E,N',
        'executed'          => 'E',
        'response_trade_no' => 'ECPAY-OLD',
        'amount'            => 1000,
        'charged_amount'    => 1000,
        'trade_no'          => 'TN-1',
        'merchant_trade_no' => 'YS7Tabc',
        'gwsr'              => 'GW-1',
        'merchant_id'       => 'M1',
        'environment'       => 'live',
        'signature'         => 'x',
    ] ] ] );
    $r = $refund();
    $assert(
        empty( $r['success'] )
        && 'indeterminate' === ( $r['outcome'] ?? '' )
        && 0 === EcpayPaymentClient::do_action_count(),
        '(e2) 🔴 既有 done 但 executed ≠ plan → 不得冪等成功，且不送金流'
    );

    // 行為：完整的 done（plan／executed／operations／response_trade_no 齊備）
    // → 才是真正的冪等重放，而且回報的是**綠界確認的**交易編號。
    $seed( [ '_ys_ecpay_refunds' => [ 'req-1' => [
        'status'            => 'done',
        'plan'              => 'R',
        'executed'          => 'R',
        'operations'        => [
            [ 'step' => 'R', 'token' => 'op-1', 'sent_at' => '2026-08-12 00:00:00', 'result' => 'sent' ],
        ],
        'response_trade_no' => 'ECPAY-OK',
        'amount'            => 1000,
        'charged_amount'    => 1000,
        'trade_no'          => 'TN-1',
        'merchant_trade_no' => 'YS7Tabc',
        'gwsr'              => 'GW-1',
        'merchant_id'       => 'M1',
        'environment'       => 'live',
        'signature'         => 'x',
    ] ] ] );
    $r = $refund();
    $assert(
        ! empty( $r['success'] )
        && 'ECPAY-OK' === ( $r['transaction_id'] ?? '' )
        && 0 === EcpayPaymentClient::do_action_count(),
        '(e3) 完整的 done → 冪等重放，回報 response_trade_no（禁止 fallback 成 trade_no）'
    );

    // ══ B12：CLI forensic 欄位 ═══════════════════════════════════════════
    $cli = str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Cli/EcpayRefundAttemptCommand.php' ) );
    $missing_fields = [];
    foreach ( [
        'operation_token', 'sent_at', 'pending_step', 'attempted_step', 'failed_step',
        'response_trade_no', 'rtn_code', 'rtn_msg', 'merchant_id', 'environment',
        'merchant_trade_no', 'gwsr', 'resolved_by', '_ys_ecpay_orphan_facts',
    ] as $field ) {
        if ( ! str_contains( $cli, $field ) ) {
            $missing_fields[] = $field;
        }
    }
    foreach ( $missing_fields as $field ) {
        echo "        ↳ CLI 未顯示 {$field}\n";
    }
    $assert( [] === $missing_fields, '(f1) CLI list 顯示完整鑑識資料' );

    // resolve 子命令本身不得寫入；on_core_resolved 是 core 核定的同步 listener，
    // 它**必須**寫（那是唯一被授權的寫入路徑），因此只掃 resolve 的方法本體。
    $resolve_start = strpos( $cli, 'public function resolve(' );
    $resolve_end   = strpos( $cli, 'public static function register_core_sync(' );
    $resolve_body  = substr( $cli, (int) $resolve_start, (int) $resolve_end - (int) $resolve_start );
    $assert(
        false !== $resolve_start
        && ! str_contains( $resolve_body, 'OrderPaymentDetail::mutate' )
        && str_contains( $resolve_body, 'wp ys-cart refund-finalization resolve' ),
        '(f2) CLI resolve 只讀不寫（核心 CLI 是唯一 writer）'
    );

    // ══ #2F：identity drift → DoAction = 0 ═══════════════════════════════
    //
    // 交易證據在 process_refund 開頭讀一次；CAS 重試時舊版完全沒有再看它們。
    // 期間 detail 被改寫（webhook 寫入另一筆交易、資料修復、換商店設定）之後，
    // 我們仍會以 A 的身分呼叫 DoAction。
    $drift_cases = [
        'trade_no'             => [ 'trade_no' => 'TN-OTHER' ],
        'mer_trade_no'         => [ 'mer_trade_no' => 'YS7Tzzz' ],
        'ecpay_merchant_id'    => [ 'ecpay_merchant_id' => 'M2' ],
        'ecpay_environment'    => [ 'ecpay_environment' => 'stage' ],
        'gwsr'                 => [ 'gwsr' => 'GW-OTHER' ],
        'ecpay_charged_amount' => [ 'ecpay_charged_amount' => 2000 ],
    ];

    $all_blocked = true;
    foreach ( $drift_cases as $label => $mutation ) {
        $seed();
        $wpdb->before_write = static function ( FakeWpdb $db, string $sql ) use ( $mutation ): void {
            // 在 reservation 落盤前把身分改掉（模擬併發改寫）。
            $db->before_write = null;
            $detail = json_decode( (string) $db->value, true ) ?: [];
            foreach ( $mutation as $k => $v ) {
                $detail[ $k ] = $v;
            }
            $db->value = json_encode( $detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        };

        $r = $refund();
        if ( ! empty( $r['success'] ) || EcpayPaymentClient::do_action_count() > 0 ) {
            $all_blocked = false;
            echo "        ↳ {$label} drift 未被擋下\n";
        }
    }
    $assert( $all_blocked, '(g1) 🔴 六種 identity drift 全部 DoAction=0' );

    // 不相關欄位的變動只會讓 CAS 落敗重試，不得被誤判成 drift
    $seed();
    $wpdb->before_write = static function ( FakeWpdb $db, string $sql ): void {
        $db->before_write = null;
        $detail = json_decode( (string) $db->value, true ) ?: [];
        $detail['_ys_shopline_refunds'] = [ 'other' => [ 'status' => 'pending' ] ];
        $db->value = json_encode( $detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    };
    $r = $refund();
    $assert(
        ! empty( $r['success'] ) && 1 === EcpayPaymentClient::do_action_count(),
        '(g2) 不相關欄位變動 → CAS 重試後仍然成功（不得被誤判成 drift）'
    );

    // ══ #2F：QueryTrade 缺 TradeNo ═══════════════════════════════════════
    $seed();
    EcpayPaymentClient::$query = [
        'success'      => true,
        'mac_verified' => true,
        'data'         => [ 'MerchantTradeNo' => 'YS7Tabc' ], // 缺 TradeNo
    ];
    $r = $refund();
    $assert(
        empty( $r['success'] ) && 0 === EcpayPaymentClient::do_action_count(),
        '(h1) 🔴 QueryTrade 缺 TradeNo → 拒絕（先前只在有值時比對）'
    );

    // ══ #2F：每步 operation append-only ══════════════════════════════════
    $seed();
    EcpayPaymentClient::$close = [ 'state' => 'to_close', 'message' => '' ];
    EcpayPaymentClient::$do_action_results = [
        [ 'success' => true, 'indeterminate' => false, 'data' => [ 'TradeNo' => 'TN-1' ], 'message' => '' ],
        [ 'success' => true, 'indeterminate' => false, 'data' => [ 'TradeNo' => 'TN-1' ], 'message' => '' ],
    ];
    $r     = $refund();
    $entry = $ledger();
    $ops   = is_array( $entry['operations'] ?? null ) ? $entry['operations'] : [];

    // 🔴 #2G：每一步都有**兩筆**事件——送出前的 `sent`，以及送出後不可變的
    // `result`。#2F 只有前者，於是「綠界回了什麼」只存在於 log 檔裡，而人工核定
    // 看的是訂單。
    $by_result = static function ( array $ops, string $kind ): array {
        return array_values( array_filter( $ops, static function ( $op ) use ( $kind ): bool {
            return is_array( $op ) && $kind === ( $op['result'] ?? '' );
        } ) );
    };
    $sent    = $by_result( $ops, 'sent' );
    $results = $by_result( $ops, 'result' );

    $assert(
        ! empty( $r['success'] )
        && 4 === count( $ops )
        && 2 === count( $sent )
        && 2 === count( $results )
        && 'E' === ( $sent[0]['step'] ?? '' )
        && 'N' === ( $sent[1]['step'] ?? '' )
        && ( $sent[0]['token'] ?? '' ) !== ( $sent[1]['token'] ?? '' ),
        '(i1) 🔴 E→N 每一步都 append sent＋result（舊版只留最後一步的 token）'
    );

    // (i2) result event 必須帶得出人工核定需要的全部事實。
    $missing_fields = [];
    foreach ( $results as $index => $event ) {
        foreach ( [ 'step', 'token', 'transport', 'attempted', 'executed', 'rtn_code', 'rtn_msg', 'response_trade_no', 'sent_at', 'digest', 'recorded_at' ] as $field ) {
            if ( ! array_key_exists( $field, $event ) ) {
                $missing_fields[] = $index . ':' . $field;
            }
        }
    }
    $assert(
        [] === $missing_fields
        && 'ok' === ( $results[0]['transport'] ?? '' )
        && 'ok' === ( $results[1]['transport'] ?? '' )
        && 'TN-1' === ( $results[0]['response_trade_no'] ?? '' )
        && 'TN-1' === ( $results[1]['response_trade_no'] ?? '' )
        // executed 是**這一步之前**已完成的步驟；attempted 含這一步。
        && '' === ( $results[0]['executed'] ?? 'x' )
        && 'E' === ( $results[0]['attempted'] ?? '' )
        && 'E' === ( $results[1]['executed'] ?? '' )
        && 'E,N' === ( $results[1]['attempted'] ?? '' )
        // 兩筆事件屬於同一個交易身分 → digest 相同
        && ( $results[0]['digest'] ?? 'a' ) === ( $results[1]['digest'] ?? 'b' ),
        '(i2) 🔴 result event 保存 token／step／attempted／executed／transport／RtnCode／RtnMsg／'
            . 'response id／digest／timestamp（缺：' . ( implode( ', ', $missing_fields ) ?: '無' ) . '）'
    );

    // (i3) 🔴 傳輸不確定與明確拒絕必須分成**不同的** transport 分類：
    //      前者不得重送（可能已生效），後者可以。
    $seed();
    EcpayPaymentClient::$close = [ 'state' => 'closed', 'message' => '' ];
    EcpayPaymentClient::$do_action_results = [
        [ 'success' => false, 'indeterminate' => true, 'data' => [], 'message' => 'timeout' ],
    ];
    $r   = $refund();
    $ops = is_array( $ledger()['operations'] ?? null ) ? $ledger()['operations'] : [];
    $ind = $by_result( $ops, 'result' );
    $assert(
        'indeterminate' === ( $r['outcome'] ?? '' )
        && 1 === count( $ind )
        && 'indeterminate' === ( $ind[0]['transport'] ?? '' )
        && '' === ( $ind[0]['rtn_msg'] ?? null )
        && 'timeout' === ( $ind[0]['note'] ?? null ),
        '(i3) [修前紅] 🔴 傳輸中斷記為 transport=indeterminate（與 rejected 分開）；沒有綠界回覆，rtn_msg 留空、本站的說明放 note'
    );

    $seed();
    EcpayPaymentClient::$do_action_results = [
        [ 'success' => false, 'indeterminate' => false, 'data' => [ 'RtnCode' => '10200047' ], 'message' => '拒絕' ],
    ];
    $r   = $refund();
    $ops = is_array( $ledger()['operations'] ?? null ) ? $ledger()['operations'] : [];
    $rej = $by_result( $ops, 'result' );
    $assert(
        'rejected_terminal' === ( $r['outcome'] ?? '' )
        && 1 === count( $rej )
        && 'rejected' === ( $rej[0]['transport'] ?? '' )
        && '10200047' === ( $rej[0]['rtn_code'] ?? '' )
        && '' === ( $rej[0]['rtn_msg'] ?? null )
        && '拒絕' === ( $rej[0]['note'] ?? null ),
        '(i4) [修前紅] 🔴 明確拒絕記為 transport=rejected，並保存 RtnCode；綠界沒有附 RtnMsg 時 rtn_msg 留空'
    );

    // (i5) 綠界有附 RtnMsg → rtn_msg 是綠界原文；本站另外寫的說明放 note。
    $seed();
    EcpayPaymentClient::$do_action_results = [
        [ 'success' => false, 'indeterminate' => true, 'data' => [ 'RtnMsg' => '系統忙碌' ], 'message' => '綠界的回覆裡沒有結果代碼。' ],
    ];
    $r   = $refund();
    $ops = is_array( $ledger()['operations'] ?? null ) ? $ledger()['operations'] : [];
    $ind = $by_result( $ops, 'result' );
    $assert(
        1 === count( $ind )
        && '系統忙碌' === ( $ind[0]['rtn_msg'] ?? null )
        && '綠界的回覆裡沒有結果代碼。' === ( $ind[0]['note'] ?? null ),
        '(i5) [修前紅] 綠界有附 RtnMsg → rtn_msg 是綠界原文，本站的說明放 note'
    );

    // (i6) 多步退款部分完成：帳本的 rtn_msg 同一個規則。
    $seed();
    EcpayPaymentClient::$close = [ 'state' => 'to_close', 'message' => '' ];
    EcpayPaymentClient::$do_action_results = [
        [ 'success' => true, 'indeterminate' => false, 'data' => [ 'TradeNo' => 'TN-1' ], 'message' => '' ],
        [ 'success' => false, 'indeterminate' => false, 'data' => [ 'RtnCode' => '10200047' ], 'message' => '綠界沒有附上原因。' ],
    ];
    $r     = $refund();
    $entry = $ledger();
    $assert(
        'indeterminate' === ( $r['outcome'] ?? '' )
        && 'N' === ( $entry['failed_step'] ?? '' )
        && '' === ( $entry['rtn_msg'] ?? null )
        && '部分完成：E 成功、N 失敗（綠界沒有附上原因。）' === ( $entry['note'] ?? null ),
        '(i6) [修前紅] 部分完成而綠界沒有附原因 → 帳本的 rtn_msg 留空'
    );

    // ══ #2F：post-send 失敗一律 append orphan fact ═══════════════════════
    $cli_src = str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Cli/EcpayRefundAttemptCommand.php' ) );
    $gw_src  = str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Payment/EcpayCreditGateway.php' ) );

    $assert(
        str_contains( $gw_src, "self::record_orphan_facts( \$order_id, \$request_id, array_merge( \$patch," ),
        '(j1) note_attempt 寫入失敗時把完整 patch 存成 orphan fact（不只 log）'
    );

    // ══ #2F：core sync 接受 Core 真正的狀態 ══════════════════════════════
    $assert(
        str_contains( $cli_src, "'provider_done'" )
        && str_contains( $cli_src, "'aborted_provider_rejected'" )
        && str_contains( $cli_src, "'paid' === \$mark" ),
        '(k1) 🔴 core sync 接受 provider_done／aborted_provider_rejected（否則人工核定必然被拒）'
    );

    // ══ #2F：CLI 三來源聯集 + corrupt JSON 明確報錯 ══════════════════════
    $assert(
        str_contains( $cli_src, '$request_ids = array_values( array_unique( array_merge(' )
        && str_contains( $cli_src, '$orphan_ids' )
        && str_contains( $cli_src, '$core_ledger_ids' )
        && str_contains( $cli_src, 'payment_detail 無法解析為 JSON' )
        && str_contains( $cli_src, "\$operations = is_array( \$entry['operations'] ?? null )" ),
        '(k2) CLI 以 provider／core／orphan 聯集輸出、corrupt JSON 明確報錯、每步歷史可見'
    );

    // ══ #2G：身分必須 typed-present——gwsr 不得消失 ═══════════════════════
    //
    // #2F 的 identity_drift 對 gwsr 有一條例外：「當下缺值不算漂移」。於是期間有人
    // 把 gwsr 刪掉、或資料修復把欄位清空，比對就自動跳過，DoAction 照送。
    $seed();
    $wpdb->before_write = static function ( FakeWpdb $db, string $sql ): void {
        if ( ! str_contains( $sql, '_ys_ecpay_refunds' ) ) {
            return;
        }
        $db->before_write = null;
        $detail = json_decode( (string) $db->value, true ) ?: [];
        unset( $detail['gwsr'], $detail['ecpay_gwsr'] ); // 有人把 gwsr 刪了
        $db->value = json_encode( $detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    };
    $r = $refund();
    $assert(
        empty( $r['success'] ) && 0 === EcpayPaymentClient::do_action_count(),
        '(j1) 🔴 gwsr 在準備期間消失 → identity drift，DoAction 呼叫次數 0'
    );

    // 其他身分欄位同樣不得消失
    foreach ( [ 'trade_no', 'mer_trade_no', 'ecpay_merchant_id', 'ecpay_environment' ] as $field ) {
        $seed();
        $wpdb->before_write = static function ( FakeWpdb $db, string $sql ) use ( $field ): void {
            if ( ! str_contains( $sql, '_ys_ecpay_refunds' ) ) {
                return;
            }
            $db->before_write = null;
            $detail = json_decode( (string) $db->value, true ) ?: [];
            unset( $detail[ $field ] );
            $db->value = json_encode( $detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        };
        $r = $refund();
        $assert(
            empty( $r['success'] ) && 0 === EcpayPaymentClient::do_action_count(),
            '(j2:' . $field . ') 🔴 身分欄位消失 → 拒絕，DoAction 0'
        );
    }

    // 型別不對（null／數字）也算缺
    $seed( [ 'gwsr' => 0 ] );
    $r = $refund();
    $assert(
        empty( $r['success'] ) && 0 === EcpayPaymentClient::do_action_count(),
        '(j3) 🔴 身分欄位型別不是非空字串 → 拒絕（`(string)` 轉型會把 0 變成看得下去的值）'
    );

    // ══ #2G：授權身分用 raw bytes 比較，不做 trim ═════════════════════════
    //
    // MAC 驗證可以依綠界的正規化規則；但「這份回應講的是不是我送出去的那一筆」
    // 不能靠正規化拉近。padding 只可能來自兩件事：回應不是我們以為的那一筆，
    // 或中間有東西改過它。
    $seed();
    EcpayPaymentClient::$query = [
        'success'      => true,
        'mac_verified' => true,
        'data'         => [ 'MerchantTradeNo' => ' YS7Tabc', 'TradeNo' => 'TN-1' ],
    ];
    $r = $refund();
    $assert(
        empty( $r['success'] ) && 0 === EcpayPaymentClient::do_action_count(),
        '(k1) 🔴 MerchantTradeNo 前後有空白 → 拒絕（不得 trim 之後視為相符）'
    );

    $seed();
    EcpayPaymentClient::$query = [
        'success'      => true,
        'mac_verified' => true,
        'data'         => [ 'MerchantTradeNo' => 'YS7Tabc', 'TradeNo' => "TN-1\n" ],
    ];
    $r = $refund();
    $assert(
        empty( $r['success'] ) && 0 === EcpayPaymentClient::do_action_count(),
        '(k2) 🔴 TradeNo 帶換行 → 拒絕'
    );

    // 正常（逐位元相符）仍要放行，否則這道 gate 就是壞的
    $seed();
    $r = $refund();
    $assert(
        ! empty( $r['success'] ) && 1 === EcpayPaymentClient::do_action_count(),
        '(k3) 逐位元相符 → 正常放行（gate 不是一律否決）'
    );

    // ══ #2G：charged_amount 禁止 string-cast alias ════════════════════════
    $seed( [ 'ecpay_charged_amount' => '1000abc' ] );
    $r = $refund();
    $assert(
        empty( $r['success'] ) && 0 === EcpayPaymentClient::do_action_count(),
        '(l1) 🔴 請款金額為 "1000abc" → 拒絕（`(int)` 會把它變成 1000）'
    );

    $seed( [ 'ecpay_charged_amount' => '1e3' ] );
    $r = $refund();
    $assert(
        empty( $r['success'] ) && 0 === EcpayPaymentClient::do_action_count(),
        '(l2) 🔴 請款金額為 "1e3" → 拒絕（`(int)` 會把它變成 1）'
    );

    $seed( [ 'ecpay_charged_amount' => '1000' ] );
    $r = $refund();
    $assert(
        ! empty( $r['success'] ),
        '(l3) canonical 整數字串 "1000" 仍可解讀（不是一律否決）'
    );

    // ══ 退款凍結的說明要附上可以直接執行的指令 ═══════════════════════════
    //
    // 訂單頁沒有按鈕能核對綠界的退款結果，只能請主機管理者執行 YS CART 的指令。所以每一種凍結都要寫出完整指令：
    // 訂單 ID、請求編號，以及核對之後要記成哪一種結果。
    // 每個參數都用單引號包住，貼進終端機時不會被當成別的指令或參數。
    $command = static fn ( string $request_id, string $mark ): string =>
        "wp ys-cart refund-finalization resolve --order='7' --request='{$request_id}' --mark='{$mark}'";
    $instruction = static fn ( string $request_id ): string => '綠界後台已經完成這筆退款（或取消授權）時，請主機管理者執行 '
        . $command( $request_id, 'paid' ) . '；沒有完成時，把指令裡的 paid 改成 aborted 再執行。';
    // 先前標為完成但內容不完整：本外掛這筆記成完成，記成 aborted 時同步會判成兩邊衝突，所以只附記成已退款的指令。
    $done_instruction = static fn ( string $request_id ): string => '綠界後台已經完成這筆退款（或取消授權）時，請主機管理者執行 '
        . $command( $request_id, 'paid' ) . "。沒有完成時不能記成 aborted（本站這筆已記成完成），請主機管理者執行 wp ys-ecpay refund-attempts list --order='7' 查看紀錄。";
    $bad_id = '請求編號格式不對，請主機管理者到綠界後台核對後再處理。';
    $accepted = [ 'success' => true, 'indeterminate' => false, 'data' => [ 'TradeNo' => 'TN-1' ], 'message' => '' ];
    $pending  = [ 'status' => 'pending', 'amount' => 1000 ];
    $frozen   = [
        '沒有收到退款結果' => [ 'req-1', static function () use ( $seed ): void {
            $seed();
            EcpayPaymentClient::$do_action_results = [ [ 'success' => false, 'indeterminate' => true, 'data' => null, 'message' => 'timeout' ] ];
        } ],
        '部分完成' => [ 'req-1', static function () use ( $seed, $accepted ): void {
            $seed();
            EcpayPaymentClient::$close = [ 'state' => 'to_close', 'message' => '' ];
            EcpayPaymentClient::$do_action_results = [ $accepted, [ 'success' => false, 'indeterminate' => false, 'data' => [ 'RtnCode' => '2' ], 'message' => '拒絕' ] ];
        } ],
        '下一步送出前的紀錄寫不進去' => [ 'req-1', static function () use ( $seed, $accepted ): void {
            $seed()->fail_write_containing = '"pending_step":"N"';
            EcpayPaymentClient::$close = [ 'state' => 'to_close', 'message' => '' ];
            EcpayPaymentClient::$do_action_results = [ $accepted ];
        } ],
        '回覆的交易編號不符' => [ 'req-1', static function () use ( $seed ): void {
            $seed();
            EcpayPaymentClient::$do_action_results = [ [ 'success' => true, 'indeterminate' => false, 'data' => [ 'TradeNo' => 'OTHER' ], 'message' => '' ] ];
        } ],
        '退款結果寫不進去' => [ 'req-1', static function () use ( $seed ): void {
            $seed()->fail_write_containing = '"status":"done"';
        } ],
        '先前標為完成但內容不完整' => [ 'req-1', static function () use ( $seed ): void {
            $seed( [ '_ys_ecpay_refunds' => [ 'req-1' => [
                'status' => 'done', 'amount' => 1000, 'charged_amount' => 1000, 'trade_no' => 'TN-1', 'merchant_trade_no' => 'YS7Tabc',
                'gwsr' => 'GW-1', 'merchant_id' => 'M1', 'environment' => 'live', 'plan' => 'R', 'executed' => '',
            ] ] ] );
        } ],
        '先前那一筆沒有結果' => [ 'other-req', static function () use ( $seed, $pending ): void {
            $seed( [ '_ys_ecpay_refunds' => [ 'other-req' => $pending ] ] );
        } ],
        '同一筆請求沒有結果' => [ 'req-1', static function () use ( $seed, $pending ): void {
            $seed( [ '_ys_ecpay_refunds' => [ 'req-1' => $pending ] ] );
        } ],
    ];
    // message 只進記錄檔；店家在訂單頁看到的是 frozen_message。YS CART 會去掉標籤、把空白收成一個、最多留 300 字（從後面截掉），
    // 所以先寫發生什麼、先到綠界後台查什麼，指令放後面，而且整理之後要一字不差，指令才不會被截掉一半。
    $kept     = static fn ( string $text ): bool => '' !== $text && $text === YSRefundFreezeNotice::sanitize_note( $text );
    $messages = [];
    $shown    = [];
    foreach ( $frozen as $label => [ $request_id, $arrange ] ) {
        $arrange();
        $r                  = $refund();
        $messages[ $label ] = (string) ( $r['message'] ?? '' );
        $shown[ $label ]    = (string) ( $r['frozen_message'] ?? '' );
        $next               = '先前標為完成但內容不完整' === $label ? $done_instruction( $request_id ) : $instruction( $request_id );
        $facts              = (string) strstr( $shown[ $label ], $next, true );
        $assert(
            str_contains( $facts, '先到綠界後台查' ) && ! str_contains( $facts, 'wp ys-cart' ) && $kept( $shown[ $label ] ),
            "(m5:{$label}) [修前紅] 訂單頁看得到事實、先到綠界後台查，完整指令放後面（請求 {$request_id}）"
        );
        $assert(
            'indeterminate' === ( $r['outcome'] ?? '' ) && str_contains( $messages[ $label ], $next ),
            "(m1:{$label}) [修前紅] 退款凍結的說明附上完整指令（請求 {$request_id}）"
        );
        if ( '回覆的交易編號不符' === $label ) {
            $assert( str_ends_with( (string) ( $ledger()['note'] ?? '' ), $instruction( 'req-1' ) ), '(m2) [修前紅] 帳本的註記附上同一段指令' );
        }
    }
    $assert(
        str_ends_with( $messages['先前那一筆沒有結果'], '這次的退款要求沒有送到綠界，請主機管理者再執行 ' . $command( 'req-1', 'aborted' ) . '。' ),
        '(m3) [修前紅] 凍結的是先前那一筆 → 這次沒有送出的請求也附上自己的指令'
    );
    $assert(
        ! str_contains( $messages['同一筆請求沒有結果'], '沒有送到綠界' ) && ! str_contains( $messages['同一筆請求沒有結果'], "--mark='aborted'" ),
        '(m4) 凍結的就是這一筆 → 不得說它沒有送到綠界，也不得直接附上 aborted 的指令'
    );
    $last = static fn ( string $request_id ): string => '再把請求編號換成這次的 ' . $request_id . '、paid 換成 aborted 執行一次。';
    $assert(
        str_ends_with( $shown['先前那一筆沒有結果'], $last( 'req-1' ) )
        && '' !== $shown['同一筆請求沒有結果'] && ! str_contains( $shown['同一筆請求沒有結果'], '再把請求編號' ),
        '(m6) [修前紅] 訂單頁的說明：凍結的是先前那一筆才附上這次請求的指令'
    );

    // (m7) 綠界有附上原因 → 照原文附上並註明；步驟寫中文名稱，不寫代碼。
    $reject_second = static function ( string $reply ) use ( $seed, $accepted, $refund ): string {
        $seed();
        EcpayPaymentClient::$close = [ 'state' => 'to_close', 'message' => '' ];
        EcpayPaymentClient::$do_action_results = [ $accepted, [ 'success' => false, 'indeterminate' => false, 'data' => [ 'RtnCode' => '2', 'RtnMsg' => $reply ], 'message' => $reply ] ];
        return (string) ( $refund()['frozen_message'] ?? '' );
    };
    $partial = $reject_second( '<b>額度不足</b>' );
    $assert(
        str_starts_with( $partial, '退款要分兩步，綠界已經接受取消關帳，但取消授權沒有完成。' )
        && str_contains( $partial, '綠界回覆的內容：「額度不足」。' . $instruction( 'req-1' ) ) && $kept( $partial ),
        '(m7) [修前紅] 部分完成 → 寫出哪一步完成、哪一步沒有，附上綠界回覆的原文'
    );

    // (m8) 放不下 300 字時先拿掉綠界的原文，再拿掉指令；不留下被截掉一半的指令。
    $partial = $reject_second( str_repeat( '字', 200 ) );
    $assert(
        ! str_contains( $partial, '綠界回覆的內容' ) && str_ends_with( $partial, $instruction( 'req-1' ) ) && $kept( $partial ),
        '(m8) [修前紅] 綠界的原文太長 → 不附原文，指令保持完整'
    );
    $show_frozen = static function ( string $frozen_id, string $request_id ) use ( $seed, $core_entry, $pending ): array {
        $seed( [ '_ys_refund_finalization' => [ $request_id => $core_entry() ], '_ys_ecpay_refunds' => [ $frozen_id => $pending ] ] );
        $r = ( new EcpayCreditGateway() )->process_refund( 4294967295, 1000.0, '', [ 'refund_request_id' => $request_id ] );
        return [ (string) ( $r['frozen_message'] ?? '' ), (string) ( $r['message'] ?? '' ) ];
    };
    $ids = [ '1a2b3c4d-5e6f-4a8b-9c0d-1e2f3a4b5c6d', '9f8e7d6c-5b4a-4928-8706-f5e4d3c2b1a0' ];
    [ $text ] = $show_frozen( $ids[0], $ids[1] );
    $assert(
        str_contains( $text, "--order='4294967295' --request='{$ids[0]}' --mark='paid'" ) && str_ends_with( $text, $last( $ids[1] ) ) && $kept( $text ),
        '(m9) [修前紅] 10 位數的訂單 ID、兩個 36 字的請求編號 → 兩道指令都完整留著'
    );
    [ $text, $log ] = $show_frozen( str_repeat( 'a', 120 ), 'req-1' );
    $assert(
        '先前有一筆退款還沒有記下結果，這次沒有送出退款。請先到綠界後台查先前那一筆有沒有退成功。' === $text
        && str_contains( $log, "--request='" . str_repeat( 'a', 120 ) . "' --mark='paid'" ),
        '(m10) [修前紅] 請求編號太長、指令放不下 → 訂單頁只寫事實與下一步，記錄檔照舊有完整指令'
    );
    $assert(
        ! str_contains( $messages['先前標為完成但內容不完整'], "--mark='aborted'" )
        && ! str_contains( $messages['先前標為完成但內容不完整'], '改成 aborted 再執行' )
        && ! str_contains( $shown['先前標為完成但內容不完整'], '改成 aborted 再執行' ),
        '(m11) [修前紅] 先前標為完成但內容不完整 → 不附記成 aborted 的做法（同步會判成兩邊衝突），改成查看本外掛的退款紀錄'
    );

    // (m12～m16) 請求編號可能由呼叫端自己帶。格式不對就不組指令；放進指令的只有核對過的編號，每個參數都用單引號包住。
    $safe_command = "~wp ys-cart refund-finalization resolve --order='[0-9]+' --request='([A-Za-z0-9][A-Za-z0-9._:-]{0,190})' --mark='(?:paid|aborted)'|wp ys-ecpay refund-attempts list --order='[0-9]+'~";
    $commands_ok  = static function ( string $text, array $ids ) use ( $safe_command ): bool {
        preg_match_all( $safe_command, $text, $found );
        return ! str_contains( (string) preg_replace( $safe_command, '', $text ), 'wp ys-' ) && [] === array_diff( array_filter( $found[1] ), $ids );
    };
    $timeout  = [ 'success' => false, 'indeterminate' => true, 'data' => null, 'message' => 'timeout' ];
    $payloads = [
        '分號'       => 'req-1; rm -rf ~',
        '管線'       => 'req-1 | cat /etc/passwd',
        '且'         => 'req-1 && id',
        '指令替換'   => '$(id)',
        '反引號'     => '`id`',
        '單引號'     => "req-1' --mark='paid",
        '多塞參數'   => 'req-1 --mark=paid',
        '換行'       => "req-1\nid",
        '重導'       => 'req-1>/tmp/x',
        '開頭是減號' => '-req-1',
        '中文'       => '請求一',
        '太長'       => str_repeat( 'a', 192 ),
    ];
    foreach ( $payloads as $label => $bad ) {
        // 這一筆的請求編號格式不對，送出後沒有收到結果。
        $seed( [ '_ys_refund_finalization' => [ $bad => $core_entry() ] ] );
        EcpayPaymentClient::$do_action_results = [ $timeout ];
        $r    = $refund( 1000.0, $bad );
        $show = (string) ( $r['frozen_message'] ?? '' );
        $assert(
            'indeterminate' === ( $r['outcome'] ?? '' ) && ! str_contains( (string) ( $r['message'] ?? '' ) . $show, 'wp ys-' )
            && str_ends_with( $show, $bad_id ) && ! str_contains( $show, $bad ),
            "(m12:{$label}) [修前紅] 這一筆的請求編號格式不對 → 不組指令，請主機管理者到綠界後台核對"
        );

        // 先前那一筆的請求編號格式不對，這一筆正常。
        $seed( [ '_ys_ecpay_refunds' => [ $bad => $pending ] ] );
        $r = $refund();
        $assert(
            '先前有一筆退款還沒有記下結果，這次沒有送出退款。請先到綠界後台查先前那一筆有沒有退成功。' . $bad_id === ( $r['frozen_message'] ?? null )
            && $commands_ok( (string) ( $r['message'] ?? '' ), [ 'req-1' ] ),
            "(m13:{$label}) [修前紅] 先前那一筆的請求編號格式不對 → 不組那一筆的指令，這一筆的指令照常"
        );

        // 先前那一筆正常，這一筆的請求編號格式不對。
        $seed( [ '_ys_refund_finalization' => [ $bad => $core_entry() ], '_ys_ecpay_refunds' => [ 'other-req' => $pending ] ] );
        $r = $refund( 1000.0, $bad );
        $assert(
            '先前有一筆退款還沒有記下結果，這次沒有送出退款。請先到綠界後台查先前那一筆有沒有退成功。' . $instruction( 'other-req' ) . '這次的' . $bad_id === ( $r['frozen_message'] ?? null )
            && str_ends_with( (string) ( $r['message'] ?? '' ), '這次的退款要求沒有送到綠界，但這次的' . $bad_id )
            && $commands_ok( (string) ( $r['message'] ?? '' ), [ 'other-req' ] ),
            "(m14:{$label}) [修前紅] 這一筆的請求編號格式不對 → 只組先前那一筆的指令"
        );

        // 兩筆的請求編號格式都不對。
        $seed( [ '_ys_refund_finalization' => [ $bad . 'x' => $core_entry() ], '_ys_ecpay_refunds' => [ $bad => $pending ] ] );
        $r = $refund( 1000.0, $bad . 'x' );
        $assert(
            '先前有一筆退款還沒有記下結果，這次沒有送出退款。請先到綠界後台查先前那一筆有沒有退成功。' . $bad_id === ( $r['frozen_message'] ?? null )
            && ! str_contains( (string) ( $r['message'] ?? '' ), 'wp ys-' )
            && str_ends_with( (string) ( $r['message'] ?? '' ), '這次的退款要求沒有送到綠界，但這次的' . $bad_id ),
            "(m15:{$label}) [修前紅] 兩筆的請求編號格式都不對 → 都不組指令"
        );
    }
    $edge = str_repeat( 'a', 191 );
    $seed( [ '_ys_refund_finalization' => [ $edge => $core_entry() ] ] );
    EcpayPaymentClient::$do_action_results = [ $timeout ];
    $r = $refund( 1000.0, $edge );
    $assert(
        str_contains( (string) ( $r['message'] ?? '' ), $command( $edge, 'paid' ) ) && $commands_ok( (string) ( $r['message'] ?? '' ), [ $edge ] ),
        '(m16) [修前紅] 191 字的請求編號仍符合格式 → 照常附上加了引號的指令'
    );

    echo "\nrefund authorization contract: {$pass} PASS / {$fail} FAIL\n";
    exit( $fail > 0 ? 1 : 0 );
}
