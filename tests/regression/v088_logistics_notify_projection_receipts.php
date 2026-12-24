<?php
/** Named counterexamples for durable logistics projection receipts (offline). */
declare(strict_types=1);

$options = getopt('', ['source-root:', 'fixture-root:', 'core-root:', 'two-slot']);
$source = (string) ($options['source-root'] ?? dirname(__DIR__, 2));
$sandbox = (string) ($options['fixture-root'] ?? (sys_get_temp_dir() . '/ys-ecpay-v088-' . bin2hex(random_bytes(8))));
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
$projections = static fn(array $state): array => ['label' => $state['label'], 'order' => $state['order']];
$clean = static fn(array $results): bool => !array_filter($results, static fn(array $r): bool => 0 !== $r['exit'] || '' !== $r['stderr'] || '1|OK' !== $r['stdout']);
$protocol = static fn(array $results): bool => !array_filter($results, static fn(array $r): bool => 0 !== $r['exit'] || '' !== $r['stderr'] || str_contains($r['stdout'], 'CONTROLLER_DID_NOT_EXIT'));
$business = static function (array $state): array {
    $detail = json_decode($state['order']['payment_detail'], true, 512, JSON_THROW_ON_ERROR);
    unset($detail['shipping']['ecpay_notify']);
    if ([] === ($detail['shipping'] ?? null)) { unset($detail['shipping']); }
    $order = $state['order']; $order['payment_detail'] = $detail;
    return ['label' => $state['label'], 'order' => $order];
};

$dir = $sandbox . '/K01-A-B-A'; mkdir($dir);
$state = $fresh();
$a = ['LogisticsStatus' => '3001', 'LogisticsStatusName' => 'Offline A', 'BookingNote' => 'BOOK-A'];
$b = ['LogisticsStatus' => '3006', 'LogisticsStatusName' => 'Offline B', 'BookingNote' => 'BOOK-B'];
$state['requests'] = ['A' => $a, 'B' => $b, 'C' => $a];
$write($dir, $state);
$children = [];
$children[] = $request($dir, 'A');
$after_a = $read($dir);
file_put_contents($dir . '/after-A.json', json_encode($after_a, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
$after_a['clock'] = '2026-12-05 11:30:00'; ++$after_a['clock_epoch']; $write($dir, $after_a);
$children[] = $request($dir, 'B');
$after_b = $read($dir);
file_put_contents($dir . '/after-B.json', json_encode($after_b, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
$after_b['clock'] = '2026-12-09 11:30:01'; $after_b['clock_epoch'] += 345601; $write($dir, $after_b);
$children[] = $request($dir, 'C');
$after_c = $read($dir);
$check('K01 A3001/BOOK-A then B3006/BOOK-B are accepted with authentic signatures', $clean(array_slice($children, 0, 2)) && '3006' === $after_b['label']['status_code'] && 'BOOK-B' === $after_b['order']['tracking_number']);
$check('K01 exact A replay is ACKable after B without any projection or timestamp regression', $clean($children) && $projections($after_b) === $projections($after_c));
$runs[] = ['name' => 'K01-A-B-A', 'children' => $children, 'after_A' => $after_a, 'after_B' => $after_b, 'final' => $after_c];

$dir = $sandbox . '/K01-exact-repeat'; mkdir($dir); $state = $fresh(); $write($dir, $state);
$children = [$request($dir, 'A')]; $before = $read($dir);
$state = $before; $state['clock'] = '2026-12-09 12:00:00'; $state['clock_epoch'] += 345601; $write($dir, $state);
$children[] = $request($dir, 'B'); $after = $read($dir);
$check('K01 exact signed retry changes no durable projection including timestamps', $clean($children) && $projections($before) === $projections($after));
$runs[] = ['name' => 'K01-exact-repeat', 'children' => $children, 'before' => $before, 'final' => $after];

$dir = $sandbox . '/K01-partial-resume'; mkdir($dir); $state = $fresh();
$state['requests'] = ['A' => $b, 'B' => $b]; $write($dir, $state);
$children = [$request($dir, 'A', 'label-fail-once')]; $first = $read($dir);
$children[] = $request($dir, 'B', 'label-fail-once'); $after = $read($dir);
$check('K01 same-state first partial failure is non-2xx and publishes no effect', $protocol(array_slice($children, 0, 1)) && 503 === ($first['responses']['A'] ?? null) && 0 === $first['effects']);
$check('K01 same-state partial retry completes its original durable projection', $protocol($children) && 200 === ($after['responses']['B'] ?? null) && '3006' === $after['label']['status_code'] && 'BOOK-B' === $after['order']['tracking_number'] && 'BOOK-B' === $after['label']['tracking_number']);
$runs[] = ['name' => 'K01-partial-resume', 'children' => $children, 'first' => $first, 'final' => $after];

$dir = $sandbox . '/K01-unmapped'; mkdir($dir); $state = $fresh();
$state['requests'] = ['A' => ['LogisticsStatus' => '999999', 'BookingNote' => 'UNMAPPED-BOOK']]; $write($dir, $state);
$children = [$request($dir, 'A', 'unknown')]; $after = $read($dir);
$detail = json_decode($after['order']['payment_detail'], true, 512, JSON_THROW_ON_ERROR);
$records = $detail['shipping']['ecpay_notify']['events'] ?? [];
$recorded = array_filter($records, static fn(array $r): bool => 'ignored_unmapped' === ($r['phase'] ?? null) && '999999' === ($r['intent']['raw_status'] ?? null));
$check('K01 bound unmapped status has a durable original-code disposition before ACK', $clean($children) && 1 === count($recorded));
$check('K01 unmapped disposition preserves all business shipping fields', $business($state) === $business($after) && 0 === $after['effects']);
$runs[] = ['name' => 'K01-unmapped', 'children' => $children, 'before' => $state, 'final' => $after];

foreach (['request-status', 'initial-label-status'] as $missing) {
    $dir = $sandbox . '/M05-missing-' . $missing; mkdir($dir); $state = $fresh();
    if ('request-status' === $missing) { $state['request_unset'] = ['A' => ['LogisticsStatus', 'RtnCode']]; }
    else { unset($state['label']['status']); }
    $write($dir, $state); $children = [$request($dir, 'A')]; $after = $read($dir);
    $check('M05 missing ' . $missing . ' cannot receive an initial successful ACK', $protocol($children)
        && 503 === ($after['responses']['A'] ?? null) && 0 === $after['effects']);
    $runs[] = ['name' => 'M05-missing-' . $missing, 'children' => $children, 'before' => $state, 'final' => $after];
}

$dir = $sandbox . '/M07-existing-c2c-credentials'; mkdir($dir); $state = $fresh();
$state['label']['cvs_payment_no'] = 'KEEP-CVS'; $state['label']['validation_no'] = 'KEEP-VALIDATION'; $write($dir, $state);
$children = [$request($dir, 'A')]; $after = $read($dir);
$check('M07 existing authoritative CVS and validation credentials survive different carried values', $clean($children)
    && 'KEEP-CVS' === $after['label']['cvs_payment_no'] && 'KEEP-VALIDATION' === $after['label']['validation_no']);
$runs[] = ['name' => 'M07-existing-c2c-credentials', 'children' => $children, 'before' => $state, 'final' => $after];

foreach (['tracking_number', 'provider'] as $field) {
    $dir = $sandbox . '/K03-case-ci-' . $field; mkdir($dir); $state = $fresh();
    $state['label']['tracking_number'] = 'BOOK-Old'; $write($dir, $state);
    $children = [$request($dir, 'A', 'case-ci:' . $field)]; $after = $read($dir);
    $check('K03 CI collation case-only ' . $field . ' drift is non-2xx with zero overwrite', $protocol($children) && 503 === ($after['responses']['A'] ?? null)
        && !empty($after['case_injected']) && 0 === $after['case_only_overwrites'] && $after['label'] === ($after['case_peer_snapshot'] ?? null));
    $runs[] = ['name' => 'K03-case-ci-' . $field, 'children' => $children, 'final' => $after];
}

$dir = $sandbox . '/K03-null-preimages'; mkdir($dir); $state = $fresh();
foreach (['status_code', 'status_updated_at', 'updated_at', 'tracking_number', 'cvs_payment_no', 'validation_no'] as $field) { $state['label'][$field] = null; }
$state['order']['tracking_number'] = null; $write($dir, $state);
$children = [$request($dir, 'A')]; $after = $read($dir);
$check('K03 SQL NULL preimages remain distinct and allow the exact intended update', $clean($children) && '3003' === $after['label']['status_code'] && 'BOOK-001' === $after['label']['tracking_number'] && 'BOOK-001' === $after['order']['tracking_number']);
$runs[] = ['name' => 'K03-null-preimages', 'children' => $children, 'final' => $after];

foreach (['maintenance-lease-unavailable', 'maintenance-fence-unavailable'] as $scenario) {
    $dir = $sandbox . '/K04-' . $scenario; mkdir($dir); $write($dir, $fresh());
    $children = [$request($dir, 'A', $scenario)]; $after = $read($dir);
    $check('K04 ' . $scenario . ' returns non-2xx with zero verification, pipeline, projection or hook', $protocol($children) && 503 === ($after['responses']['A'] ?? null)
        && 0 === $after['verification_entries'] && 0 === $after['pipeline_calls'] && 0 === $after['detail_calls'] && 0 === $after['update_attempts'] && 0 === $after['effects']);
    $runs[] = ['name' => 'K04-' . $scenario, 'children' => $children, 'final' => $after];
}

if ('' !== $core_root) {
    $ledger = static fn(array $s): array => json_decode($s['order']['payment_detail'], true, 512, JSON_THROW_ON_ERROR)['shipping']['ecpay_notify'] ?? [];
    $receipt_for = static function (array $s, string $tracking) use ($ledger): array {
        foreach ($ledger($s)['events'] ?? [] as $record) { if ($tracking === ($record['intent']['tracking_number'] ?? null)) { return $record; } }
        return [];
    };

    $dir = $sandbox . '/K01-projected-head-Core-independent-forward'; mkdir($dir); $state = $fresh();
    $state['requests'] = ['A' => $a, 'B' => $a, 'C' => ['LogisticsStatus' => '3003', 'LogisticsStatusName' => 'New delivered', 'BookingNote' => 'BOOK-NEW']]; $write($dir, $state);
    $children = [$request($dir, 'A', 'label-fail-once', $core_root . '/modern')]; $first = $read($dir);
    $children[] = $request($dir, 'M', 'core-manual-forward', $core_root . '/modern'); $manual = $read($dir);
    $children[] = $request($dir, 'B', 'label-fail-once', $core_root . '/modern'); $retry = $read($dir);
    $check('K01 independently advanced real Core rejects pending A without regressing any business field', $protocol($children)
        && 503 === ($first['responses']['A'] ?? null) && 'projected' === ($receipt_for($first, 'BOOK-A')['phase'] ?? null)
        && true === ($manual['core_manual_result']['success'] ?? null) && 'delivered' === $manual['order']['shipping_status']
        && 200 === ($retry['responses']['B'] ?? null) && $business($manual) === $business($retry));
    $children[] = $request($dir, 'C', 'label-fail-once', $core_root . '/modern'); $after = $read($dir);
    $check('K01 historical projected receipt remains valid after ignored_state so the next legal notification completes', $protocol($children)
        && 200 === ($after['responses']['C'] ?? null) && 'delivered' === $after['order']['shipping_status']
        && 'delivered' === $after['label']['status'] && '3003' === $after['label']['status_code']
        && 'BOOK-NEW' === $after['order']['tracking_number'] && 'BOOK-NEW' === $after['label']['tracking_number']
        && 'complete' === ($receipt_for($after, 'BOOK-NEW')['phase'] ?? null));
    $runs[] = ['name' => 'K01-projected-head-Core-independent-forward', 'children' => $children, 'first' => $first, 'after_manual_Core' => $manual, 'after_A_retry' => $retry, 'final' => $after];

    $dir = $sandbox . '/K01-admission-before-core'; mkdir($dir); $write($dir, $fresh());
    $children = [$request($dir, 'A', 'pipeline-lost')]; $first = $read($dir);
    $first_record = $receipt_for($first, 'BOOK-001');
    $check('K01 failed Core transition already has durable pending revision one before retry', $protocol($children)
        && 503 === ($first['responses']['A'] ?? null) && 'pending' === ($first_record['phase'] ?? null)
        && 1 === ($first_record['revision'] ?? null) && 1 === ($ledger($first)['next_revision'] ?? null));
    $children[] = $request($dir, 'B'); $after = $read($dir); $record = $receipt_for($after, 'BOOK-001');
    $check('K01 retry after Core failure retains its original admitted revision', $protocol($children) && 200 === ($after['responses']['B'] ?? null)
        && 'complete' === ($record['phase'] ?? null) && 1 === ($record['revision'] ?? null) && 1 === ($ledger($after)['next_revision'] ?? null));
    $runs[] = ['name' => 'K01-admission-before-core', 'children' => $children, 'first' => $first, 'final' => $after];

    foreach (['complete-empty-intent', 'pending-missing-raw', 'pending-missing-received-at', 'pending-revision-ahead', 'pending-foreign-tracking'] as $corruption) {
        $dir = $sandbox . '/K01-integrity-' . $corruption; mkdir($dir); $write($dir, $fresh());
        $initial = str_starts_with($corruption, 'complete-') ? 'normal' : 'pipeline-lost';
        $children = [$request($dir, 'A', $initial)]; $first = $read($dir);
        $detail = json_decode($first['order']['payment_detail'], true, 512, JSON_THROW_ON_ERROR);
        $key = array_key_first($detail['shipping']['ecpay_notify']['events'] ?? []);
        $setup = null !== $key && (str_starts_with($corruption, 'complete-') ? 200 : 503) === ($first['responses']['A'] ?? null);
        if (null !== $key) {
            $record = &$detail['shipping']['ecpay_notify']['events'][$key];
            if ('complete-empty-intent' === $corruption) { $record['intent'] = []; }
            if ('pending-missing-raw' === $corruption) { unset($record['intent']['raw_status']); }
            if ('pending-missing-received-at' === $corruption) { unset($record['intent']['received_at']); }
            if ('pending-revision-ahead' === $corruption) { $record['revision'] = $detail['shipping']['ecpay_notify']['next_revision'] + 1; }
            if ('pending-foreign-tracking' === $corruption) { $record['intent']['tracking_number'] = 'FOREIGN-BOOK'; }
            unset($record);
        }
        $corrupted = $first; $corrupted['order']['payment_detail'] = json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); $write($dir, $corrupted);
        file_put_contents($dir . '/corrupted-before-retry.json', json_encode($corrupted, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $children[] = $request($dir, 'B'); $after = $read($dir);
        $check('K01 corrupted ' . $corruption . ' fails closed before Core and all projection writes', $setup && $protocol($children)
            && 503 === ($after['responses']['B'] ?? null) && $first['pipeline_calls'] === $after['pipeline_calls']
            && $projections($corrupted) === $projections($after) && $first['effects'] === $after['effects']);
        $runs[] = ['name' => 'K01-integrity-' . $corruption, 'children' => $children, 'first' => $first, 'corrupted' => $corrupted, 'final' => $after];
    }

    $dir = $sandbox . '/K01-pending-A-B-A'; mkdir($dir); $state = $fresh();
    $state['requests'] = ['A' => $a, 'B' => $b, 'C' => $a]; $write($dir, $state);
    $children = [$request($dir, 'A', 'label-fail-once', $core_root . '/modern')]; $first = $read($dir);
    $children[] = $request($dir, 'B', 'label-fail-once', $core_root . '/modern'); $after_b = $read($dir);
    $children[] = $request($dir, 'C', 'label-fail-once', $core_root . '/modern'); $after = $read($dir);
    $check('K01 pending A partial failure permits a newer same-canonical B to complete', $protocol($children) && 503 === ($first['responses']['A'] ?? null)
        && 200 === ($after_b['responses']['B'] ?? null) && '3006' === $after_b['label']['status_code'] && 'BOOK-B' === $after_b['order']['tracking_number']);
    $check('K01 superseded pending A cannot regress any completed B business projection', $protocol($children) && 200 === ($after['responses']['C'] ?? null)
        && $business($after_b) === $business($after) && 'superseded' === ($receipt_for($after, 'BOOK-A')['phase'] ?? null)
        && ($ledger($after)['projection_revision'] ?? null) === ($receipt_for($after, 'BOOK-B')['revision'] ?? null));
    $runs[] = ['name' => 'K01-pending-A-B-A', 'children' => $children, 'first' => $first, 'after_B' => $after_b, 'final' => $after];

    $dir = $sandbox . '/K01-pending-A-unmapped-A'; mkdir($dir); $state = $fresh();
    $state['requests'] = ['A' => $a, 'B' => ['LogisticsStatus' => '999999', 'BookingNote' => 'BOOK-U'], 'C' => $a]; $write($dir, $state);
    $children = [$request($dir, 'A', 'label-fail-once', $core_root . '/modern')]; $first = $read($dir);
    $children[] = $request($dir, 'B', 'label-fail-once', $core_root . '/modern'); $after_u = $read($dir);
    $children[] = $request($dir, 'C', 'label-fail-once', $core_root . '/modern'); $after = $read($dir);
    $check('K01 unmapped U is durably recorded without moving the pending A projection revision', $protocol($children) && 503 === ($first['responses']['A'] ?? null)
        && 200 === ($after_u['responses']['B'] ?? null) && $business($first) === $business($after_u)
        && ($ledger($first)['projection_revision'] ?? -1) === ($ledger($after_u)['projection_revision'] ?? -2)
        && 'ignored_unmapped' === ($receipt_for($after_u, 'BOOK-U')['phase'] ?? null)
        && '999999' === ($receipt_for($after_u, 'BOOK-U')['intent']['raw_status'] ?? null));
    $check('K01 ignored newer U cannot prevent original pending A from completing its projection', $protocol($children) && 200 === ($after['responses']['C'] ?? null)
        && 'complete' === ($receipt_for($after, 'BOOK-A')['phase'] ?? null) && '3001' === $after['label']['status_code']
        && 'BOOK-A' === $after['label']['tracking_number'] && 'BOOK-A' === $after['order']['tracking_number']
        && ($ledger($after)['projection_revision'] ?? null) === ($receipt_for($after, 'BOOK-A')['revision'] ?? null));
    $runs[] = ['name' => 'K01-pending-A-unmapped-A', 'children' => $children, 'first' => $first, 'after_U' => $after_u, 'final' => $after];

    $dir = $sandbox . '/K01-ignored-state-tracking'; mkdir($dir); $state = $fresh();
    $state['label'] = array_merge($state['label'], ['status' => 'delivered', 'status_code' => '3003', 'tracking_number' => 'BOOK-NEW']);
    $state['order'] = array_merge($state['order'], ['shipping_status' => 'delivered', 'tracking_number' => 'BOOK-NEW',
        'payment_detail' => json_encode(['refund_ledger' => ['receipt' => 'KEEP-REFUND-RECEIPT'], 'shipping' => [
            'provider' => 'ecpay', 'allpay_logistics_id' => 'LOCAL-LGS-1', 'updated_at' => '2026-12-01 10:00:00',
            'logistics_status' => '3003', 'logistics_status_msg' => 'New delivered', 'tracking_number' => 'BOOK-NEW']], JSON_THROW_ON_ERROR)]);
    $state['requests'] = ['A' => $a]; $write($dir, $state);
    $children = [$request($dir, 'A', 'normal', $core_root . '/modern')]; $after = $read($dir);
    $check('K01 real Core rejected regression records ignored_state and preserves newer tracking and every business field', $clean($children)
        && $business($state) === $business($after) && 'ignored_state' === ($receipt_for($after, 'BOOK-A')['phase'] ?? null)
        && 0 === ($ledger($after)['projection_revision'] ?? -1) && 0 === $after['effects']);
    $runs[] = ['name' => 'K01-ignored-state-tracking', 'children' => $children, 'before' => $state, 'final' => $after];

    if (array_key_exists('two-slot', $options)) {
        echo "NOT_RUN K02-real-core-D02 needs three PHP processes (two assertions)\n";
    } else {
        $dir = $sandbox . '/K02-real-core-D02'; mkdir($dir); $write($dir, $fresh());
        $children = [$request($dir, 'A', 'core-d02', $core_root . '/modern')]; $after = $read($dir);
        if (isset($after['peer_child'])) { $children[] = $after['peer_child']; }
        $check('K02 D02 uses the real Core pending-read, dispatch, mark interleaving', $protocol($children) && !empty($after['d02_interleaved']) && 2 === count($children) && 1 === $after['pipeline_cas_wins']);
        $check('K02 only this callback order CAS winner publishes; identical loser publishes zero', $clean($children) && 1 === $after['effects'] && ['A'] === array_column($after['hook_dispatches'] ?? [], 'worker'));
        $runs[] = ['name' => 'K02-real-core-D02', 'children' => $children, 'final' => $after];
    }

    $dir = $sandbox . '/K02-interrupted-owner'; mkdir($dir); $write($dir, $fresh());
    $children = [$request($dir, 'A', 'core-interrupt', $core_root . '/modern')]; $interrupted = $read($dir);
    $children[] = $request($dir, 'B', 'core-interrupt', $core_root . '/modern'); $retry = $read($dir);
    // K-08：A 已把收據推成終態、拿到發布權，之後序列化包裝才拋例外。重送打到終態收據只回 1|OK、不再進 Core，
    // 所以 A 必須在回 500 之前就發布；重送不得再發。
    $interrupted_history = json_decode((string) $interrupted['order']['shipping_status_detail'], true)['history'] ?? [];
    $check('K02 interrupted durable winner still publishes its owed Core hook once before the 500', $protocol(array_slice($children, 0, 1))
        && 500 === ($interrupted['responses']['A'] ?? null) && 1 === $interrupted['effects'] && 1 === $interrupted['pipeline_cas_wins']
        && ['A'] === array_column($interrupted['hook_dispatches'] ?? [], 'worker')
        && 1 === count($interrupted_history) && 'published' === ($interrupted_history[0]['hook_state'] ?? null)
        && 'complete' === ($receipt_for($interrupted, 'BOOK-001')['phase'] ?? null));
    $check('K02 retry of the terminal receipt is ACKed without Core and never republishes', $protocol($children)
        && 200 === ($retry['responses']['B'] ?? null) && 1 === $retry['effects'] && 0 === ($retry['core_reads']['B'] ?? 0));
    $children[] = $request($dir, 'C', 'core-pending-owner', $core_root . '/modern'); $after = $read($dir);
    $check('K02 explicit Core pending owner finds the event already published and dispatches nothing', $protocol($children)
        && 1 === $after['effects'] && 'already_published' === ($after['core_recovery_result']['status'] ?? null));
    $runs[] = ['name' => 'K02-interrupted-owner', 'children' => $children, 'interrupted' => $interrupted, 'after_retry' => $retry, 'final' => $after];

    $dir = $sandbox . '/K02-real-modern-partial-recovery'; mkdir($dir); $write($dir, $fresh());
    $children = [$request($dir, 'A', 'label-fail-once', $core_root . '/modern')]; $first = $read($dir);
    $children[] = $request($dir, 'B', 'label-fail-once', $core_root . '/modern'); $retry = $read($dir);
    $check('K02 real modern Core winner with partial provider projection publishes zero hooks', $protocol(array_slice($children, 0, 1))
        && 503 === ($first['responses']['A'] ?? null) && 1 === $first['pipeline_cas_wins'] && 0 === $first['effects']);
    $check('K02 real modern partial retry completes projections and publishes the recovered Core hook once', $protocol($children)
        && 200 === ($retry['responses']['B'] ?? null) && 'delivered' === $retry['label']['status'] && 1 === $retry['effects']);
    $children[] = $request($dir, 'C', 'core-pending-owner', $core_root . '/modern'); $after = $read($dir);
    $check('K02 real modern partial retry leaves nothing pending for explicit Core recovery', $protocol($children)
        && 'already_published' === ($after['core_recovery_result']['status'] ?? null) && 1 === $after['effects']);
    $runs[] = ['name' => 'K02-real-modern-partial-recovery', 'children' => $children, 'first' => $first, 'after_retry' => $retry, 'final' => $after];

    $dir = $sandbox . '/K02-real-legacy-repeat'; mkdir($dir); $write($dir, $fresh());
    $children = [$request($dir, 'A', 'normal', $core_root . '/legacy')]; $before = $read($dir);
    $children[] = $request($dir, 'B', 'normal', $core_root . '/legacy'); $after = $read($dir);
    $check('K02 supported Core 2.67.12 without shipping CAS retains successful first callback', $clean($children) && 200 === ($before['responses']['A'] ?? null) && 'delivered' === $after['order']['shipping_status']);
    $check('K02 legacy exact retry keeps completed projections and only one hook effect', $projections($before) === $projections($after) && 1 === $after['effects']);
    $runs[] = ['name' => 'K02-real-legacy-repeat', 'children' => $children, 'before' => $before, 'final' => $after];

    $dir = $sandbox . '/K02-real-legacy-partial'; mkdir($dir); $write($dir, $fresh());
    $children = [$request($dir, 'A', 'label-fail-once', $core_root . '/legacy')]; $first = $read($dir);
    $children[] = $request($dir, 'B', 'label-fail-once', $core_root . '/legacy'); $after = $read($dir);
    $check('K02 legacy partial failure is retryable before any hook effect', $protocol(array_slice($children, 0, 1)) && 503 === ($first['responses']['A'] ?? null) && 0 === $first['effects']);
    $check('K02 legacy lacking shipping CAS completes partial retry and publishes its original hook once', $protocol($children) && 200 === ($after['responses']['B'] ?? null) && 1 === $after['effects'] && 'delivered' === $after['label']['status']);
    $runs[] = ['name' => 'K02-real-legacy-partial', 'children' => $children, 'first' => $first, 'final' => $after];
} else {
    $check('K02 explicit pinned real Core fixture root is required', false);
}
file_put_contents($sandbox . '/results.json', json_encode(['pass' => $pass, 'fail' => $fail, 'runs' => $runs], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
echo "ECPay logistics projection receipts: {$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
