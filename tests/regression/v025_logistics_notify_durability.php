<?php
/** Real public logistics callback: durable projections precede publication. */
declare(strict_types=1);

$options = getopt('', ['source-root:', 'fixture-root:']);
$source = (string) ($options['source-root'] ?? dirname(__DIR__, 2));
$sandbox = (string) ($options['fixture-root'] ?? (sys_get_temp_dir() . '/ys-ecpay-v025-' . bin2hex(random_bytes(8))));
if (file_exists($sandbox) || !mkdir($sandbox, 0777, true)) { throw new RuntimeException('fresh owned fixture root required'); }
$probe = __DIR__ . '/fixtures/v087_logistics_notify_probe.php';
$pass = $fail = 0; $runs = [];
$check = static function (string $name, bool $ok) use (&$pass, &$fail): void {
    $ok ? ++$pass : ++$fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
};
$fresh = static fn(): array => [
    'clock' => '2026-12-05 10:30:00', 'clock_epoch' => 1807007400,
    'label' => ['id' => 9, 'order_id' => 42, 'provider' => 'ecpay', 'provider_trade_no' => 'LOCAL-LGS-1',
        'merchant_trade_no' => 'LOCAL-ORDER-1', 'shipping_method' => 'ys_ec_ecpay_ship_unimart_c2c',
        'logistics_subtype' => 'UNIMARTC2C', 'is_cancelled' => 0, 'status' => 'in_transit', 'status_code' => '3001',
        'status_updated_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        'tracking_number' => '', 'cvs_payment_no' => '', 'validation_no' => ''],
    'order' => ['id' => 42, 'shipping_status' => 'in_transit', 'tracking_number' => '',
        'payment_detail' => json_encode(['refund_ledger' => ['receipt' => 'KEEP-REFUND-RECEIPT']], JSON_THROW_ON_ERROR)],
    'requests' => ['A' => ['LogisticsStatusName' => '  Path C:\Temp %2F  ']],
    'events' => [], 'replay' => [], 'lease_calls' => [], 'responses' => [], 'exited' => [], 'fatal' => [],
    'updates' => [], 'published' => [], 'label_reads' => 0, 'readbacks' => 0, 'update_attempts' => 0,
    'peer_cas_wins' => 0, 'label_state_cas_wins' => 0, 'pipeline_calls' => 0,
    'pipeline_cas_attempts' => 0, 'pipeline_cas_wins' => 0, 'publish_calls' => 0, 'effects' => 0,
    'detail_calls' => 0, 'verification_entries' => 0, 'advance_event_ids' => [],
    'order_update_attempts' => 0, 'legacy_order_updates' => 0, 'case_only_overwrites' => 0,
];
$run = static function (string $scenario) use ($source, $sandbox, $probe, $fresh, &$runs): array {
    $dir = $sandbox . '/' . $scenario; mkdir($dir);
    file_put_contents($dir . '/state.json', json_encode($fresh(), JSON_THROW_ON_ERROR));
    $command = [PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', $probe, '--source-root=' . $source,
        '--state-file=' . $dir . '/state.json', '--scenario=' . $scenario, '--worker=A'];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('offline child unavailable'); }
    fclose($pipes[0]); $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process);
    file_put_contents($dir . '/stdout.txt', $stdout); file_put_contents($dir . '/stderr.txt', $stderr);
    $state = json_decode((string) file_get_contents($dir . '/state.json'), true, 512, JSON_THROW_ON_ERROR);
    $runs[] = $result = compact('scenario', 'command', 'stdout', 'stderr', 'exit', 'state'); return $result;
};
$protocol = static fn(array $r): bool => 0 === $r['exit'] && '' === $r['stderr'] && [] === $r['state']['fatal'];
$normal = $run('normal'); $events = array_column($normal['state']['events'], 1);
$check('raw REST whitespace, backslash and percent bytes verify before sanitization', $protocol($normal) && '1|OK' === $normal['stdout'] && 1 === $normal['state']['verification_entries']);
$check('all provider projections are durable and read back before the first public hook', $protocol($normal) && 200 === ($normal['state']['responses']['A'] ?? null)
    && 1 === $normal['state']['effects'] && false !== array_search('label_readback', $events, true)
    && array_search('label_readback', $events, true) < array_search('model_dispatch', $events, true));
$check('successful callback preserves the concurrent refund ledger', 'KEEP-REFUND-RECEIPT' === (json_decode($normal['state']['order']['payment_detail'], true)['refund_ledger']['receipt'] ?? null));
$check('Core receives a stable SHA256 event identity with publication deferred until readback', 1 === count($normal['state']['advance_event_ids'])
    && 1 === preg_match('/^[a-f0-9]{64}$/D', $normal['state']['advance_event_ids'][0]) && 1 === $normal['state']['effects']);
$tokens = token_get_all((string) file_get_contents($source . '/src/Api/EcpayLogisticsController.php'));
$executable = '';
foreach ($tokens as $token) { $executable .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token; }
$check('all controller branches exclude replay reservation APIs and the old completion TTL', 0 === preg_match('/YSWebhookGuard::(?:reserve|check_replay|commit_replay|release_replay)\s*\(/', $executable)
    && !str_contains($executable, 'LOGISTICS_NOTIFY_REPLAY_TTL'));
// TASK031（標籤接縫）：原來只釘 event_id；接縫新增已驗標籤與物流商，三欄都不可少。整合後改對去掉註解的可執行碼比對。
$check('stable event and verified label/provider are passed to Core with eager publication disabled',
    1 === preg_match_all('/advance_from_carrier_status\s*\(/', $executable)
    && 1 === preg_match('/advance_from_carrier_status\([\s\S]*?\[\s*\'event_id\'\s*=>\s*\$event_id,[\s\S]*?\'label_id\'\s*=>\s*\(int\)\s*\(\s*\$label->id\s*\?\?\s*0\s*\)\s*,[\s\S]*?\'provider\'\s*=>\s*\'ecpay\'[\s\S]*?\]\s*,\s*false\s*\)/', $executable));
$critical = [
    'serialization-fail' => 'CRITICAL: 物流 callback 無法取得訂單序列化',
    'malformed-pipeline' => 'CRITICAL: 物流 callback 的 pipeline 結果無法確認',
    'from-not-string' => 'CRITICAL: 物流 callback 的 pipeline 結果無法確認',
    'detail-error' => 'CRITICAL: 物流 callback 的 payment_detail 寫入失敗',
    'scalar-error' => 'CRITICAL: 物流 callback 的訂單欄位寫入失敗',
    'write-error' => 'CRITICAL: 物流 callback 的物流單寫入失敗',
    'silent-noop' => 'CRITICAL: 物流 callback 的物流單寫入失敗',
    'readback-error' => 'CRITICAL: 物流 callback 的物流單寫入失敗',
    'core-absent' => 'CRITICAL: 物流 callback 缺少貨態代碼或核心物流服務',
];
foreach ($critical as $scenario => $prefix) {
    $r = $run($scenario);
    $check($scenario . ' returns non-2xx with no premature public hook', $protocol($r) && 503 === ($r['state']['responses']['A'] ?? null) && 0 === $r['state']['effects'] && '1|OK' !== $r['stdout']);
    $check($scenario . ' leaves a CRITICAL record of the refused delivery', [] !== array_filter($r['state']['events'], static fn(array $e): bool => 'error' === $e[1] && is_string($e[2]) && str_starts_with($e[2], $prefix)));
}
$listener = $run('hook-throws');
$check('listener exception follows durable projections and keeps the provider ACK', $protocol($listener) && '1|OK' === $listener['stdout'] && 200 === ($listener['state']['responses']['A'] ?? null) && 1 === $listener['state']['effects']);
$forbidden = array_filter($runs, static fn(array $r): bool => [] !== $r['state']['lease_calls']);
$unexpected = [];
foreach ($runs as $r) { foreach ($r['state']['events'] as $event) { if ('unexpected_sql' === $event[1]) { $unexpected[] = $event; } } }
$check('durability matrix uses no replay reserve, completion TTL or unmodelled SQL', [] === $forbidden && [] === $unexpected);
file_put_contents($sandbox . '/results.json', json_encode(compact('pass', 'fail', 'runs'), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
echo "ECPay logistics notify durability: {$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
