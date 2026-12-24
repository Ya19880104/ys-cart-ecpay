<?php
/** Retried logistics callbacks: Core-recovered events are published once, ordering never swallows Core, no frozen label preimage (offline). */
declare(strict_types=1);

$options = getopt('', ['source-root:', 'fixture-root:', 'core-root:', 'two-slot']);
$source = (string) ($options['source-root'] ?? dirname(__DIR__, 2));
$sandbox = (string) ($options['fixture-root'] ?? (sys_get_temp_dir() . '/ys-ecpay-v089-' . bin2hex(random_bytes(8))));
if (file_exists($sandbox) || !mkdir($sandbox, 0777, true)) { throw new RuntimeException('fresh owned fixture root required'); }
$probe = __DIR__ . '/fixtures/v087_logistics_notify_probe.php';
$core_root = (string) ($options['core-root'] ?? '');
require __DIR__ . '/fixtures/child_output.php';
$pass = $fail = 0;
$runs = [];
$recent = []; // 目前這一組（同一個夾）的子行程。
$check = static function (string $name, bool $ok) use (&$pass, &$fail, &$recent): void {
    $ok ? ++$pass : ++$fail;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n" . ($ok ? '' : ecpay_child_output(reset($recent) ?: []));
};
$fresh = static function (): array {
    return [
        'clock' => '2026-12-05 10:30:00', 'clock_epoch' => 1807007400,
        'label' => ['id' => 9, 'order_id' => 42, 'provider' => 'ecpay', 'provider_trade_no' => 'LOCAL-LGS-1',
            'merchant_trade_no' => 'LOCAL-ORDER-1', 'shipping_method' => 'ys_ec_ecpay_ship_unimart_c2c',
            'logistics_subtype' => 'UNIMARTC2C', 'is_cancelled' => 0, 'status' => 'in_transit', 'status_code' => '3001',
            'status_updated_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
            'tracking_number' => '', 'cvs_payment_no' => '', 'validation_no' => ''],
        'order' => ['id' => 42, 'shipping_status' => 'in_transit', 'shipping_status_detail' => '{}', 'shipping_provider' => 'ecpay', 'tracking_number' => '',
            'payment_detail' => json_encode(['refund_ledger' => ['receipt' => 'KEEP-REFUND-RECEIPT']], JSON_THROW_ON_ERROR)],
        'events' => [], 'replay' => [], 'lease_calls' => [], 'responses' => [], 'exited' => [], 'fatal' => [],
        'updates' => [], 'published' => [], 'label_reads' => 0, 'readbacks' => 0, 'update_attempts' => 0,
        'peer_cas_wins' => 0, 'label_state_cas_wins' => 0, 'pipeline_calls' => 0,
        'pipeline_cas_attempts' => 0, 'pipeline_cas_wins' => 0, 'publish_calls' => 0, 'effects' => 0,
        'detail_calls' => 0, 'verification_entries' => 0, 'advance_event_ids' => [],
        'order_update_attempts' => 0, 'legacy_order_updates' => 0, 'case_only_overwrites' => 0,
    ];
};
$request = static function (string $directory, string $worker, string $scenario = 'normal', string $core = '') use ($probe, $source, &$recent): array {
    $command = [PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', $probe, '--source-root=' . $source,
        '--state-file=' . $directory . '/state.json', '--scenario=' . $scenario, '--worker=' . $worker];
    if ('' !== $core) { $command[] = '--core-root=' . $core; }
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('offline child could not start'); }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $result = ['command' => $command, 'exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    file_put_contents($directory . '/worker-' . $worker . '.stdout.txt', $stdout);
    file_put_contents($directory . '/worker-' . $worker . '.stderr.txt', $stderr);
    $state = json_decode((string) file_get_contents($directory . '/state.json'), true) ?? [];
    $errors = array_filter($state['events'] ?? [], static fn(array $e): bool => $worker === $e[0] && 'error' === $e[1]);
    $group = ($recent[$directory] ?? []) + (isset($state['peer_child']) ? ['peer' => $state['peer_child']] : []);
    $recent = [$directory => [...$group, $worker => $result + ['log' => array_map(static fn(array $e): string => trim($e[2] . ' ' . ($e[3] ?? '')), array_values($errors))]]];
    return $result;
};
$read = static fn(string $dir): array => json_decode((string) file_get_contents($dir . '/state.json'), true, 512, JSON_THROW_ON_ERROR);
$write = static function (string $dir, array $state): void { file_put_contents($dir . '/state.json', json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)); };
$protocol = static fn(array $results): bool => !array_filter($results, static fn(array $r): bool => 0 !== $r['exit'] || '' !== $r['stderr'] || str_contains($r['stdout'], 'CONTROLLER_DID_NOT_EXIT'));
$detail = static fn(array $s): array => json_decode($s['order']['payment_detail'], true, 512, JSON_THROW_ON_ERROR);
$receipt_for = static function (array $s, string $tracking) use ($detail): array {
    foreach ($detail($s)['shipping']['ecpay_notify']['events'] ?? [] as $record) { if ($tracking === ($record['intent']['tracking_number'] ?? null)) { return $record; } }
    return [];
};
$history = static function (array $s): array {
    $decoded = json_decode((string) ($s['order']['shipping_status_detail'] ?? '{}'), true);
    return is_array($decoded) && is_array($decoded['history'] ?? null) ? $decoded['history'] : [];
};
// Modern Core marks the transition published only after dispatch; legacy Core has no hook_state.
$published_once = static function (array $s, string $from, string $to, bool $modern) use ($history): bool {
    $rows = array_values(array_filter($history($s), static fn(mixed $h): bool => is_array($h) && $from === ($h['from'] ?? null) && $to === ($h['to'] ?? null)));
    if (1 !== count($rows) || 1 !== $s['effects']) { return false; }
    return $modern ? 'published' === ($rows[0]['hook_state'] ?? null) : !array_key_exists('hook_state', $rows[0]);
};
$logged = static fn(array $s, string $prefix): bool => [] !== array_filter($s['events'], static fn(array $e): bool => 'error' === $e[1] && is_string($e[2]) && str_starts_with($e[2], $prefix));
// 整合（K-08 審件 O-K08-2）：A 的 CRITICAL 先記、再發布（listener 造成致命錯誤時，先記的才留得下）。
$critical_first = static function (array $s, string $prefix): bool {
    $critical = $dispatch = null;
    foreach (array_values($s['events']) as $i => $e) {
        if ('A' !== ($e[0] ?? null)) { continue; }
        if (null === $critical && 'error' === $e[1] && is_string($e[2]) && str_starts_with($e[2], $prefix)) { $critical = $i; }
        if (null === $dispatch && in_array($e[1], ['model_dispatch', 'core_dispatch_before_mark'], true)) { $dispatch = $i; }
    }
    return null !== $critical && null !== $dispatch && $critical < $dispatch;
};
$a3003 = ['LogisticsStatus' => '3003', 'LogisticsStatusName' => 'Delivered A', 'BookingNote' => 'BOOK-001'];
$b3006 = ['LogisticsStatus' => '3006', 'LogisticsStatusName' => 'Transit B', 'BookingNote' => 'BOOK-B'];
$a3001 = ['LogisticsStatus' => '3001', 'LogisticsStatusName' => 'Transit A', 'BookingNote' => 'BOOK-A'];

if ('' === $core_root) {
    $check('v089 explicit pinned real Core fixture root is required', false);
} else {
    foreach (['modern', 'legacy'] as $flavour) {
        $core = $core_root . '/' . $flavour;
        $modern = 'modern' === $flavour;

        // P1 (K-05): Core already advanced and recorded the event; the label write failed; ECPay retries the same bytes.
        $dir = $sandbox . '/P1-same-event-partial-retry-' . $flavour; mkdir($dir); $state = $fresh();
        $state['requests'] = ['A' => $a3003, 'B' => $a3003, 'C' => $a3003]; $write($dir, $state);
        $children = [$request($dir, 'A', 'label-fail-once', $core)]; $first = $read($dir);
        $children[] = $request($dir, 'B', 'normal', $core); $retry = $read($dir);
        $children[] = $request($dir, 'C', 'normal', $core); $after = $read($dir);
        $check("K-05 P1 {$flavour}: interrupted winner is non-2xx and publishes nothing yet", $protocol(array_slice($children, 0, 1))
            && 503 === ($first['responses']['A'] ?? null) && 0 === $first['effects'] && 'projected' === ($receipt_for($first, 'BOOK-001')['phase'] ?? null));
        $check("K-05 P1 {$flavour}: same-bytes retry completes projections and publishes the recovered Core event exactly once", $protocol($children)
            && 200 === ($retry['responses']['B'] ?? null) && 'delivered' === $retry['label']['status'] && '3003' === $retry['label']['status_code']
            && 'BOOK-001' === $retry['label']['tracking_number'] && 'complete' === ($receipt_for($retry, 'BOOK-001')['phase'] ?? null)
            && $published_once($retry, 'in_transit', 'delivered', $modern));
        $check("K-05 P1 {$flavour}: completed exact replay stays out of Core and never republishes", $protocol($children)
            && 200 === ($after['responses']['C'] ?? null) && ($retry['core_reads']['B'] ?? 0) > 0 && 0 === ($after['core_reads']['C'] ?? 0) && 1 === $after['effects']);
        $runs[] = ['name' => 'P1-' . $flavour, 'children' => $children, 'first' => $first, 'retry' => $retry, 'final' => $after];

        // P2 (K-05/K-06): A (preparing->in_transit) won Core then failed the label; newer same-canonical B completes; ECPay retries A.
        $dir = $sandbox . '/P2-pending-A-B-A-' . $flavour; mkdir($dir); $state = $fresh();
        $state['order']['shipping_status'] = 'preparing'; $state['label']['status'] = 'label_created'; $state['label']['status_code'] = '300';
        $state['requests'] = ['A' => $a3001, 'B' => $b3006, 'C' => $a3001, 'D' => $a3001]; $write($dir, $state);
        $children = [$request($dir, 'A', 'label-fail-once', $core)]; $first = $read($dir);
        $children[] = $request($dir, 'B', 'normal', $core); $after_b = $read($dir);
        $children[] = $request($dir, 'C', 'normal', $core); $after_c = $read($dir);
        $children[] = $request($dir, 'D', 'normal', $core); $after = $read($dir);
        $check("K-06 P2 {$flavour}: older retry re-enters Core instead of being swallowed at admission", $protocol($children)
            && 503 === ($first['responses']['A'] ?? null) && 200 === ($after_b['responses']['B'] ?? null) && 200 === ($after_c['responses']['C'] ?? null)
            && ($after_c['core_reads']['C'] ?? 0) > 0);
        $check("K-05 P2 {$flavour}: superseded older projection still publishes its own Core event exactly once", $protocol($children)
            && 'superseded' === ($receipt_for($after_c, 'BOOK-A')['phase'] ?? null) && $published_once($after_c, 'preparing', 'in_transit', $modern));
        $check("K-01 P2 {$flavour}: newer same-canonical B projection is kept", 'in_transit' === $after_c['order']['shipping_status']
            && 'in_transit' === $after_c['label']['status'] && '3006' === $after_c['label']['status_code'] && 'BOOK-B' === $after_c['label']['tracking_number']
            && 'BOOK-B' === $after_c['order']['tracking_number'] && '3006' === ($detail($after_c)['shipping']['logistics_status'] ?? null));
        $check("K-06 P2 {$flavour}: terminal superseded replay stays out of Core and never republishes", 200 === ($after['responses']['D'] ?? null)
            && 0 === ($after['core_reads']['D'] ?? 0) && 1 === $after['effects'] && $after_c['label'] === $after['label']);
        $runs[] = ['name' => 'P2-' . $flavour, 'children' => $children, 'first' => $first, 'after_B' => $after_b, 'after_C' => $after_c, 'final' => $after];

        // P3 (K-06): A=3003 admitted but Core did not commit; same-canonical B=3006 completes; ECPay retries A.
        $dir = $sandbox . '/P3-core-lost-forward-' . $flavour; mkdir($dir); $state = $fresh();
        $state['requests'] = ['A' => $a3003, 'B' => $b3006, 'C' => $a3003]; $write($dir, $state);
        $children = [$request($dir, 'A', 'core-lost', $core)]; $first = $read($dir);
        $children[] = $request($dir, 'B', 'normal', $core); $after_b = $read($dir);
        $children[] = $request($dir, 'C', 'normal', $core); $after = $read($dir);
        $check("K-06 P3 {$flavour}: uncommitted A stays pending and non-2xx", $protocol(array_slice($children, 0, 1)) && 503 === ($first['responses']['A'] ?? null)
            && 'pending' === ($receipt_for($first, 'BOOK-001')['phase'] ?? null) && 'in_transit' === $first['order']['shipping_status'] && 0 === $first['effects']);
        $check("K-06 P3 {$flavour}: A retry reaches Core and the order ends delivered", $protocol($children) && 200 === ($after_b['responses']['B'] ?? null)
            && 200 === ($after['responses']['C'] ?? null) && ($after['core_reads']['C'] ?? 0) > 0 && 'delivered' === $after['order']['shipping_status']);
        $check("K-06 P3 {$flavour}: delivered event is published exactly once", $published_once($after, 'in_transit', 'delivered', $modern));
        $check("K-06 P3 {$flavour}: label and payment_detail follow the canonical delivered state", 'delivered' === $after['label']['status']
            && '3003' === $after['label']['status_code'] && 'BOOK-001' === $after['label']['tracking_number'] && 'BOOK-001' === $after['order']['tracking_number']
            && '3003' === ($detail($after)['shipping']['logistics_status'] ?? null) && 'complete' === ($receipt_for($after, 'BOOK-001')['phase'] ?? null)
            && 'KEEP-REFUND-RECEIPT' === ($detail($after)['refund_ledger']['receipt'] ?? null));
        $runs[] = ['name' => 'P3-' . $flavour, 'children' => $children, 'first' => $first, 'after_B' => $after_b, 'final' => $after];

        // P4 (K-07): A won Core then failed the label; the merchant prints the label (unrelated columns change); ECPay retries twice.
        $dir = $sandbox . '/P4-label-touched-' . $flavour; mkdir($dir); $state = $fresh();
        $state['requests'] = ['A' => $a3003, 'B' => $a3003, 'C' => $a3003]; $write($dir, $state);
        $children = [$request($dir, 'A', 'label-fail-once', $core)]; $first = $read($dir);
        $touched = $first;
        $touched['label']['updated_at'] = '2026-12-05 10:45:00';
        $touched['label']['label_printed'] = 1;
        $touched['label']['label_printed_at'] = '2026-12-05 10:45:00';
        $write($dir, $touched);
        $children[] = $request($dir, 'B', 'normal', $core); $retry = $read($dir);
        $children[] = $request($dir, 'C', 'normal', $core); $after = $read($dir);
        $check("K-07 P4 {$flavour}: unrelated label write between retries does not block the retry", $protocol($children)
            && 503 === ($first['responses']['A'] ?? null) && 200 === ($retry['responses']['B'] ?? null) && 200 === ($after['responses']['C'] ?? null));
        $check("K-07 P4 {$flavour}: retry projects the label and keeps the merchant print columns", 'delivered' === $after['label']['status']
            && '3003' === $after['label']['status_code'] && 'BOOK-001' === $after['label']['tracking_number']
            && 1 === ($after['label']['label_printed'] ?? null) && '2026-12-05 10:45:00' === ($after['label']['label_printed_at'] ?? null)
            && 'complete' === ($receipt_for($after, 'BOOK-001')['phase'] ?? null));
        $check("K-07 P4 {$flavour}: the recovered event is published exactly once", $published_once($after, 'in_transit', 'delivered', $modern));
        $intent = $receipt_for($first, 'BOOK-001')['intent'] ?? [];
        $check("K-07 P4 {$flavour}: admission stores no frozen label, order or shipping preimage", [] !== $intent
            && !array_key_exists('label_before', $intent) && !array_key_exists('shipping_before', $intent) && !array_key_exists('order_tracking_before', $intent));
        $runs[] = ['name' => 'P4-' . $flavour, 'children' => $children, 'first' => $first, 'retry' => $retry, 'final' => $after];

        // Receipt CAS is the second publisher guard when the order serialization does not exclude an identical callback.
        if (array_key_exists('two-slot', $options)) {
            echo "NOT_RUN race-no-lock-{$flavour} needs three PHP processes (one assertion)\n";
        } else {
            $dir = $sandbox . '/race-no-lock-' . $flavour; mkdir($dir); $write($dir, $fresh());
            $children = [$request($dir, 'A', 'race-no-lock', $core)]; $after = $read($dir);
            if (isset($after['peer_child'])) { $children[] = $after['peer_child']; }
            $check("K-02 {$flavour}: without serialization only the request that makes the receipt terminal publishes", $protocol($children)
                && 2 === count($children) && !empty($after['race_peer_started']) && 200 === ($after['responses']['A'] ?? null) && 200 === ($after['responses']['B'] ?? null)
                && $published_once($after, 'in_transit', 'delivered', $modern) && ['B'] === array_column($after['hook_dispatches'] ?? [], 'worker'));
            $runs[] = ['name' => 'race-no-lock-' . $flavour, 'children' => $children, 'final' => $after];
        }

        // K-08（審者探針 S01）：callback 已在鎖內跑完、收據已被這個請求推成終態，放鎖結果卻是 unknown／not_owned → 503。
        // 發布權只由收據 CAS 決定；重送打到終態收據只回 1|OK、不再進 Core，所以回 503 之前就得發，重送不得再發。
        foreach (['release-lost' => 'unknown', 'release-not-owned' => 'not_owned'] as $scenario => $release) {
            $dir = $sandbox . '/K08-' . $scenario . '-' . $flavour; mkdir($dir); $state = $fresh();
            $state['requests'] = ['A' => $a3003, 'B' => $a3003]; $write($dir, $state);
            $children = [$request($dir, 'A', $scenario, $core)]; $first = $read($dir);
            $children[] = $request($dir, 'B', 'normal', $core); $after = $read($dir);
            $injected = [] !== array_filter($first['events'], static fn(array $e): bool => 'release_lost_after_callback' === $e[1] && $release === $e[2]);
            $check("K-08 {$scenario} {$flavour}: terminal-receipt owner publishes once before the logged 503", $protocol(array_slice($children, 0, 1)) && $injected
                && 503 === ($first['responses']['A'] ?? null) && $logged($first, 'CRITICAL: 物流 callback 無法取得訂單序列化')
                && 'complete' === ($receipt_for($first, 'BOOK-001')['phase'] ?? null) && 'delivered' === $first['label']['status']
                && $published_once($first, 'in_transit', 'delivered', $modern) && ['A'] === array_column($first['hook_dispatches'] ?? [], 'worker'));
            $check("K-08 {$scenario} {$flavour}: same-bytes retry is ACKed from the terminal receipt without Core and never republishes", $protocol($children)
                && 200 === ($after['responses']['B'] ?? null) && 0 === ($after['core_reads']['B'] ?? 0)
                && $published_once($after, 'in_transit', 'delivered', $modern) && ['A'] === array_column($after['hook_dispatches'] ?? [], 'worker'));
            $check("K-08 {$scenario} {$flavour}: the CRITICAL is logged before the owed event is dispatched (O-K08-2)", $critical_first($first, 'CRITICAL: 物流 callback 無法取得訂單序列化'));
            $runs[] = ['name' => 'K08-' . $scenario . '-' . $flavour, 'children' => $children, 'first' => $first, 'final' => $after];
        }

        // K-08（審者探針 S02）：收據已推成終態之後，序列化包裝才拋例外 → 500；同樣要在回應前發布、重送不再發。
        $dir = $sandbox . '/K08-wrapper-throw-' . $flavour; mkdir($dir); $state = $fresh();
        $state['requests'] = ['A' => $a3003, 'B' => $a3003]; $write($dir, $state);
        $children = [$request($dir, 'A', 'core-interrupt', $core)]; $first = $read($dir);
        $children[] = $request($dir, 'B', 'normal', $core); $after = $read($dir);
        $check("K-08 wrapper-throw {$flavour}: terminal-receipt owner publishes once before the logged 500", $protocol(array_slice($children, 0, 1))
            && 500 === ($first['responses']['A'] ?? null) && $logged($first, 'CRITICAL: 物流 callback 處理拋出例外')
            && 'complete' === ($receipt_for($first, 'BOOK-001')['phase'] ?? null)
            && $published_once($first, 'in_transit', 'delivered', $modern) && ['A'] === array_column($first['hook_dispatches'] ?? [], 'worker'));
        $check("K-08 wrapper-throw {$flavour}: same-bytes retry is ACKed without Core and never republishes", $protocol($children)
            && 200 === ($after['responses']['B'] ?? null) && 0 === ($after['core_reads']['B'] ?? 0)
            && $published_once($after, 'in_transit', 'delivered', $modern) && ['A'] === array_column($after['hook_dispatches'] ?? [], 'worker'));
        $check("K-08 wrapper-throw {$flavour}: the CRITICAL is logged before the owed event is dispatched (O-K08-2)", $critical_first($first, 'CRITICAL: 物流 callback 處理拋出例外'));
        $runs[] = ['name' => 'K08-wrapper-throw-' . $flavour, 'children' => $children, 'first' => $first, 'final' => $after];

        // 整合（K-08 審件 O-K08-1）：放鎖結果不明的 503 路徑上 status_header() 拋例外，落進 catch 回 500。發布 helper 進來就清空，
        // catch 的第二個發布點什麼都不做：同一請求只發一次（舊 Core 不會派送兩次），重送不再發。
        $dir = $sandbox . '/K08-release-lost-status-throws-' . $flavour; mkdir($dir); $state = $fresh();
        $state['requests'] = ['A' => $a3003, 'B' => $a3003]; $write($dir, $state);
        $children = [$request($dir, 'A', 'release-lost-status-throws', $core)]; $first = $read($dir);
        $children[] = $request($dir, 'B', 'normal', $core); $after = $read($dir);
        $thrown = [] !== array_filter($first['events'], static fn(array $e): bool => 'A' === $e[0] && 'status_header_throw' === $e[1] && 503 === $e[2]);
        $check("K-08 release-lost-status-throws {$flavour}: status_header throws on the 503 → caught, 500, the owed event is dispatched exactly once (O-K08-1)", $protocol(array_slice($children, 0, 1)) && $thrown
            && 500 === ($first['responses']['A'] ?? null) && $logged($first, 'CRITICAL: 物流 callback 無法取得訂單序列化') && $logged($first, 'CRITICAL: 物流 callback 處理拋出例外')
            && $published_once($first, 'in_transit', 'delivered', $modern) && ['A'] === array_column($first['hook_dispatches'] ?? [], 'worker'));
        $check("K-08 release-lost-status-throws {$flavour}: same-bytes retry is ACKed without Core and never republishes (O-K08-1)", $protocol($children)
            && 200 === ($after['responses']['B'] ?? null) && 0 === ($after['core_reads']['B'] ?? 0)
            && $published_once($after, 'in_transit', 'delivered', $modern) && ['A'] === array_column($after['hook_dispatches'] ?? [], 'worker'));
        $runs[] = ['name' => 'K08-release-lost-status-throws-' . $flavour, 'children' => $children, 'first' => $first, 'final' => $after];

        // K-07（審者探針 S08b）：closure 開頭讀物流單之後、寫物流單的現讀之前，訂單鎖外有人作廢這張物流單。
        // 窗口跨過 Core 推進、project、訂單欄位寫入；鎖內前像對現讀的比較是唯一擋得住的地方。
        $dir = $sandbox . '/K07-cancel-before-label-write-' . $flavour; mkdir($dir); $state = $fresh();
        $state['requests'] = ['A' => $a3003]; $write($dir, $state);
        $children = [$request($dir, 'A', 'cancel-early', $core)]; $after = $read($dir);
        $cancel_injected = [] !== array_filter($after['events'], static fn(array $e): bool => 'cancel_before_label_write' === $e[1]);
        $check("K-07 cancel-before-label-write {$flavour}: a label cancelled after the closure-start read is never overwritten; non-2xx and logged", $protocol($children)
            && $cancel_injected && 503 === ($after['responses']['A'] ?? null) && 1 === (int) ($after['label']['is_cancelled'] ?? 0)
            && 'in_transit' === $after['label']['status'] && '3001' === $after['label']['status_code'] && '' === $after['label']['tracking_number']
            && [] === array_filter($after['updates'], static fn(array $u): bool => 'A' === $u['worker'])
            && 0 === $after['effects'] && $logged($after, 'CRITICAL: 物流 callback 的物流單寫入失敗'));
        $runs[] = ['name' => 'K07-cancel-before-label-write-' . $flavour, 'children' => $children, 'final' => $after];

        // K-05（審者探針 S12）：A（preparing→in_transit）贏了 Core 但寫物流單失敗；B（→delivered）完成；綠界重送 A。
        // A 的收據在 finish() 被擠成 superseded，仍是把它推成終態的那一次：新 Core 交回的 A 事件要由這次補發。
        $dir = $sandbox . '/K05-owed-older-event-after-advance-' . $flavour; mkdir($dir); $state = $fresh();
        $state['order']['shipping_status'] = 'preparing'; $state['label']['status'] = 'label_created'; $state['label']['status_code'] = '300';
        $state['requests'] = ['A' => $a3001, 'B' => $a3003, 'C' => $a3001]; $write($dir, $state);
        $children = [$request($dir, 'A', 'label-fail-once', $core)]; $first = $read($dir);
        $children[] = $request($dir, 'B', 'normal', $core); $after_b = $read($dir);
        $children[] = $request($dir, 'C', 'normal', $core); $after = $read($dir);
        $rows = $history($after);
        $all_published = 2 === count($rows) && [] === array_filter($rows, static fn(mixed $h): bool => !is_array($h) || 'published' !== ($h['hook_state'] ?? null));
        $check("K-05 owed-older-event {$flavour}: projections follow the delivered head after the older retry", $protocol($children)
            && 503 === ($first['responses']['A'] ?? null) && 200 === ($after_b['responses']['B'] ?? null) && 200 === ($after['responses']['C'] ?? null)
            && ($after['core_reads']['C'] ?? 0) > 0 && 'delivered' === $after['order']['shipping_status']
            && 'delivered' === $after['label']['status'] && '3003' === $after['label']['status_code'] && 'BOOK-001' === $after['label']['tracking_number']
            && '3003' === ($detail($after)['shipping']['logistics_status'] ?? null)
            && 'superseded' === ($receipt_for($after, 'BOOK-A')['phase'] ?? null) && 'complete' === ($receipt_for($after, 'BOOK-001')['phase'] ?? null));
        $check("K-05 owed-older-event {$flavour}: the displaced older receipt publishes its own Core event exactly once" . ($modern ? '' : ' (legacy Core hands back no other-state event)'),
            $modern
                ? 2 === $after['effects'] && $all_published && ['B', 'C'] === array_column($after['hook_dispatches'] ?? [], 'worker')
                : 1 === $after['effects'] && ['B'] === array_column($after['hook_dispatches'] ?? [], 'worker'));
        $runs[] = ['name' => 'K05-owed-older-event-after-advance-' . $flavour, 'children' => $children, 'first' => $first, 'after_B' => $after_b, 'final' => $after];
    }
}

// Stub Core cells (no core root): contract edges that the real Core never produces.
$dir = $sandbox . '/foreign-winner-hook'; mkdir($dir); $write($dir, $fresh());
$children = [$request($dir, 'A', 'foreign-hook')]; $after = $read($dir);
$check('winner handing back another delivery event is non-2xx, logged and never published', $protocol($children)
    && 503 === ($after['responses']['A'] ?? null) && 0 === $after['effects'] && $logged($after, 'CRITICAL: 物流 callback 的 pipeline 結果無法確認'));
$runs[] = ['name' => 'foreign-winner-hook', 'children' => $children, 'final' => $after];

$dir = $sandbox . '/foreign-recovered-hook'; mkdir($dir); $state = $fresh();
$state['order']['shipping_status'] = 'returned'; $state['label']['status'] = 'returned'; $write($dir, $state);
$children = [$request($dir, 'A', 'foreign-recovered-hook')]; $after = $read($dir);
$check('recovered event of another delivery is never published', $protocol($children) && 0 === $after['effects']
    && 'returned' === $after['order']['shipping_status'] && 'returned' === $after['label']['status']);
$runs[] = ['name' => 'foreign-recovered-hook', 'children' => $children, 'final' => $after];

$dir = $sandbox . '/detail-unpersisted-decision'; mkdir($dir); $write($dir, $fresh());
$children = [$request($dir, 'A', 'detail-unpersisted-decision')]; $after = $read($dir);
$check('receipt decision echoed by a failed payment_detail write is not durable: non-2xx before Core', $protocol($children)
    && 503 === ($after['responses']['A'] ?? null) && 0 === $after['pipeline_calls'] && 0 === $after['effects']
    && $logged($after, 'CRITICAL: 物流 callback 的 payment_detail 寫入失敗'));
$runs[] = ['name' => 'detail-unpersisted-decision', 'children' => $children, 'final' => $after];

$dir = $sandbox . '/shipping-foreign-once'; mkdir($dir); $write($dir, $fresh());
$children = [$request($dir, 'A', 'shipping-foreign-once')]; $first = $read($dir);
$children[] = $request($dir, 'B', 'shipping-foreign-once'); $after = $read($dir);
$check('completion re-reads the shipping projection: a foreign rewrite before finish is non-2xx, logged and unpublished', $protocol(array_slice($children, 0, 1))
    && !empty($first['shipping_foreign_injected']) && 503 === ($first['responses']['A'] ?? null) && 0 === $first['effects']
    && 'projected' === ($receipt_for($first, 'BOOK-001')['phase'] ?? null) && $logged($first, 'CRITICAL: 物流 callback 的 payment_detail 寫入失敗'));
$check('the projection head retry restores its own shipping projection, completes and publishes once', $protocol($children)
    && 200 === ($after['responses']['B'] ?? null) && '3003' === ($detail($after)['shipping']['logistics_status'] ?? null)
    && 'complete' === ($receipt_for($after, 'BOOK-001')['phase'] ?? null) && 1 === $after['effects']);
$runs[] = ['name' => 'shipping-foreign-once', 'children' => $children, 'first' => $first, 'final' => $after];

$dir = $sandbox . '/order-shipping-race-once'; mkdir($dir); $write($dir, $fresh());
$children = [$request($dir, 'A', 'order-shipping-race-once')]; $first = $read($dir);
$children[] = $request($dir, 'B', 'order-shipping-race-once'); $after = $read($dir);
$check('order tracking CAS pins the freshly read shipping state: a concurrent change is non-2xx, logged, not overwritten', $protocol(array_slice($children, 0, 1))
    && !empty($first['order_race_injected']) && 503 === ($first['responses']['A'] ?? null) && '' === $first['order']['tracking_number']
    && 0 === $first['effects'] && $logged($first, 'CRITICAL: 物流 callback 的訂單欄位寫入失敗'));
$check('the retry re-reads the order, writes tracking and publishes once', $protocol($children) && 200 === ($after['responses']['B'] ?? null)
    && 'BOOK-001' === $after['order']['tracking_number'] && '{"foreign":true}' === $after['order']['shipping_status_detail'] && 1 === $after['effects']);
$runs[] = ['name' => 'order-shipping-race-once', 'children' => $children, 'first' => $first, 'final' => $after];

$dir = $sandbox . '/empty-status'; mkdir($dir); $state = $fresh(); $state['request_unset'] = ['A' => ['LogisticsStatus', 'RtnCode']]; $write($dir, $state);
$children = [$request($dir, 'A')]; $after = $read($dir);
$check('missing logistics status is non-2xx, logged, and never touches payment_detail or Core', $protocol($children)
    && 503 === ($after['responses']['A'] ?? null) && 0 === $after['detail_calls'] && 0 === $after['pipeline_calls'] && 0 === $after['effects']
    && $logged($after, 'CRITICAL: 物流 callback 缺少貨態代碼'));
$runs[] = ['name' => 'empty-status', 'children' => $children, 'final' => $after];

$dir = $sandbox . '/stuck-label-logged'; mkdir($dir); $write($dir, $fresh());
$children = [$request($dir, 'A', 'write-error'), $request($dir, 'B', 'write-error')]; $after = $read($dir);
$stuck_logs = array_filter($after['events'], static fn(array $e): bool => 'error' === $e[1] && is_string($e[2]) && str_starts_with($e[2], 'CRITICAL: 物流 callback 的物流單寫入失敗'));
$check('a receipt that stays non-terminal leaves one CRITICAL record per refused delivery', $protocol($children)
    && [503, 503] === array_values($after['responses']) && 2 === count($stuck_logs) && 0 === $after['effects']);
$runs[] = ['name' => 'stuck-label-logged', 'children' => $children, 'final' => $after];

// K-08：非 2xx 路徑上的發布若拋例外，只記錄、不改回應碼，也不在同一請求裡再發一次。
foreach (['release-lost-hook-throws' => [503, 'CRITICAL: 物流 callback 無法取得訂單序列化'], 'core-interrupt-hook-throws' => [500, 'CRITICAL: 物流 callback 處理拋出例外']] as $scenario => [$code, $critical]) {
    $dir = $sandbox . '/K08-' . $scenario; mkdir($dir); $write($dir, $fresh());
    $children = [$request($dir, 'A', $scenario)]; $first = $read($dir);
    $children[] = $request($dir, 'B', 'normal'); $after = $read($dir);
    $check("K-08 {$scenario}: a throwing publication is logged, keeps the {$code} and is attempted exactly once", $protocol(array_slice($children, 0, 1))
        && $code === ($first['responses']['A'] ?? null) && $logged($first, $critical) && $logged($first, '物流 pipeline hook 發布例外')
        && 1 === $first['publish_calls'] && 1 === $first['effects'] && 'complete' === ($receipt_for($first, 'BOOK-001')['phase'] ?? null));
    $check("K-08 {$scenario}: retry of the terminal receipt is ACKed and publishes nothing more", $protocol($children)
        && 200 === ($after['responses']['B'] ?? null) && 1 === $after['publish_calls'] && 1 === $after['effects'] && 1 === $after['pipeline_calls']);
    $check("K-08 {$scenario}: the CRITICAL is logged before the throwing listener runs (O-K08-2)", $critical_first($first, $critical));
    $runs[] = ['name' => 'K08-' . $scenario, 'children' => $children, 'first' => $first, 'final' => $after];
}

// 整合（K-08 審件 O-K08-1）：503 路徑上 status_header() 拋例外、落進 catch 回 500；第二個發布點拿到的是已清空的事件。
$dir = $sandbox . '/K08-release-lost-status-throws'; mkdir($dir); $write($dir, $fresh());
$children = [$request($dir, 'A', 'release-lost-status-throws')]; $first = $read($dir);
$children[] = $request($dir, 'B', 'normal'); $after = $read($dir);
$thrown = [] !== array_filter($first['events'], static fn(array $e): bool => 'A' === $e[0] && 'status_header_throw' === $e[1] && 503 === $e[2]);
$check('K-08 release-lost-status-throws: status_header throws on the 503 → caught, 500, publication attempted exactly once (O-K08-1)', $protocol(array_slice($children, 0, 1)) && $thrown
    && 500 === ($first['responses']['A'] ?? null) && $logged($first, 'CRITICAL: 物流 callback 無法取得訂單序列化') && $logged($first, 'CRITICAL: 物流 callback 處理拋出例外')
    && 1 === $first['publish_calls'] && 1 === $first['effects'] && 'complete' === ($receipt_for($first, 'BOOK-001')['phase'] ?? null)
    && $critical_first($first, 'CRITICAL: 物流 callback 無法取得訂單序列化'));
$check('K-08 release-lost-status-throws: retry of the terminal receipt is ACKed and publishes nothing more (O-K08-1)', $protocol($children)
    && 200 === ($after['responses']['B'] ?? null) && 1 === $after['publish_calls'] && 1 === $after['effects'] && 1 === $after['pipeline_calls']);
$runs[] = ['name' => 'K08-release-lost-status-throws', 'children' => $children, 'first' => $first, 'final' => $after];

$unexpected = [];
foreach ($runs as $run) {
    foreach (['first', 'retry', 'after_B', 'after_C', 'final'] as $key) {
        foreach ($run[$key]['events'] ?? [] as $event) { if ('unexpected_sql' === $event[1]) { $unexpected[] = $event[2]; } }
    }
}
$check('all SQL was recognized by the finite stateful DB double', [] === $unexpected);
file_put_contents($sandbox . '/results.json', json_encode(['pass' => $pass, 'fail' => $fail, 'runs' => $runs], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
echo "ECPay logistics retry publication: {$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
