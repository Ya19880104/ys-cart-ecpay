<?php
/**
 * ECPay payment reconciliation contract.
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$pass = 0;
$fail = 0;

function v011_read(string $relative): string {
    global $root;
    $path = $root . '/' . ltrim($relative, '/\\');
    if (!is_file($path)) {
        fwrite(STDERR, "Missing required file: {$relative}\n");
        exit(1);
    }
    return (string) file_get_contents($path);
}

function v011_check(string $label, bool $ok): void {
    global $pass, $fail;
    if ($ok) {
        echo "[PASS] {$label}\n";
        $pass++;
        return;
    }
    echo "[FAIL] {$label}\n";
    $fail++;
}

$main = v011_read('ys-cart-ecpay.php');
$plugin = v011_read('src/Plugin.php');
$settings = v011_read('src/Support/Settings.php');
$client = v011_read('src/Payment/EcpayPaymentClient.php');
$reconciler = v011_read('src/Payment/EcpayPaymentReconciler.php');
$ecpg_reconciler = v011_read('src/Payment/EcpgPaymentReconciler.php');

echo "## ECPay payment reconciliation contract\n";

v011_check(
    'Provider registers a payment reconciler only through the YS CART hook',
    str_contains($plugin, "add_action( 'ys_ec_register_payment_reconcilers'")
        && str_contains($plugin, 'public function register_payment_reconcilers')
        && str_contains($plugin, '$registry->register( new EcpayPaymentReconciler() );')
);

v011_check(
    'ECPG has a dedicated AES-JSON reconciler registered before the AIO reconciler',
    str_contains($plugin, '$registry->register( new EcpgPaymentReconciler() );')
        && strpos($plugin, '$registry->register( new EcpgPaymentReconciler() );') < strpos($plugin, '$registry->register( new EcpayPaymentReconciler() );')
        && str_contains($ecpg_reconciler, '( new EcpgClient() )->query_trade')
        && str_contains($reconciler, 'self::ECPG_GATEWAY_ID === $gateway_id')
);

// 具名的期望變更（D-0822，主控裁定「ECPay 通知路由解綁」）：原本斷言對帳器要「有付款方式開著」加憑證才註冊。方式全關
// 之後舊單仍要能由收尾排程對帳，改成只看憑證（行為由 v074 守）。
// D-0823（修後窄核觀察 N-1）：原本對整個 Plugin.php 找 Settings::has_payment_credentials()，register_public_routes 的同名
// 字串就能滿足，拿掉對帳器的憑證條件（窄核變異 J4）這格照樣綠。改成只看 register_payment_reconcilers() 的函式本體：
// 開頭的提早 return 條件要以 ! Settings::has_payment_credentials() 起頭、而且在第一個 $registry->register( 之前，
// 本體不得出現任何方式或 provider 開關。
$v011_reconcilers_body = '';
if (1 === preg_match('/public function register_payment_reconcilers\(\s*\$registry\s*\)\s*:\s*void\s*\{(.*?)\R\t\}/s', $plugin, $v011_body_match)) {
    $v011_reconcilers_body = (string) $v011_body_match[1];
}
$v011_guard_ok = 1 === preg_match('/if \(\s*! Settings::has_payment_credentials\(\)\s*\|\|[^{]*\)\s*\{\s*return;\s*\}/', $v011_reconcilers_body, $v011_guard_match, PREG_OFFSET_CAPTURE);
$v011_first_register = strpos($v011_reconcilers_body, '$registry->register(');
v011_check(
    'Reconciler registration is gated by credentials only, not by payment method toggles (D-0822 named expectation change; D-0823 checks the register_payment_reconcilers() body only)',
    '' !== $v011_reconcilers_body
        && ! str_contains($plugin, 'has_enabled_payment_methods')
        && $v011_guard_ok
        && false !== $v011_first_register
        && (int) $v011_guard_match[0][1] < $v011_first_register
        && str_contains($v011_reconcilers_body, "interface_exists( '\\YangSheep\\Ecommerce\\Services\\Payment\\YSPaymentReconcilerInterface' )")
        && ! str_contains($v011_reconcilers_body, 'is_method_enabled')
        && ! str_contains($v011_reconcilers_body, 'is_payment_enabled')
        && ! str_contains($v011_reconcilers_body, 'Settings::enabled')
        && ! str_contains($v011_reconcilers_body, 'gateway_enabled')
);

v011_check(
    'Client implements ECPay QueryTradeInfo V5 with CheckMacValue verification',
    str_contains($settings, 'payment_query_endpoint')
        && str_contains($settings, 'QueryTradeInfo/V5')
        && str_contains($client, 'public function query_trade')
        && str_contains($client, "CheckMacValue::generate")
        && str_contains($client, "CheckMacValue::verify")
);

v011_check(
    'Reconciler maps ECPay query states to normalized YS CART actions',
    str_contains($reconciler, 'implements YSPaymentReconcilerInterface')
        && str_contains($reconciler, "YSPaymentReconcileResult::paid")
        && str_contains($reconciler, "YSPaymentReconcileResult::offline_pending")
        && str_contains($reconciler, "YSPaymentReconcileResult::failed")
        && str_contains($reconciler, "YSPaymentReconcileResult::hold")
);

v011_check(
    'Reconciler recognizes only ECPay-owned orders',
    str_contains($reconciler, "payment_provider'] ?? ''")
        && str_contains($reconciler, 'ecpay_merchant_trade_no')
        && str_contains($reconciler, "str_starts_with( \$gateway_id, 'ys_ec_ecpay_' )")
);

preg_match('/Version:\s*([0-9.]+)/', $main, $version_match);
preg_match("/YS_CART_ECPAY_VERSION', '([0-9.]+)'/", $main, $constant_match);
v011_check(
    'Plugin version is bumped for payment reconciliation',
    version_compare((string) ($version_match[1] ?? ''), '0.2.6', '>=')
        && version_compare((string) ($constant_match[1] ?? ''), '0.2.6', '>=')
);

v011_check(
    'Reconcile path feeds paid_amount from TradeAmt for core amount verification',
    1 === preg_match('/[\'"]paid_amount[\'"]\s*=>[\s\S]{0,80}TradeAmt/', $reconciler)
);

echo "\nREGRESSION v011_payment_reconciler_contract PASS={$pass} FAIL={$fail}\n";
exit($fail > 0 ? 1 : 0);
