<?php
/** Real logistics controller with finite offline model/DB/lease doubles. */
declare(strict_types=1);

$options = getopt('', ['source-root:', 'fixture-root:', 'two-slot', 'emit-initial-state', 'competing-workers-dir:']);
$source = (string) ($options['source-root'] ?? dirname(__DIR__, 2));
$explicit_root = isset($options['fixture-root']);
$sandbox = (string) ($options['fixture-root'] ?? (sys_get_temp_dir() . '/ys-ecpay-v087-' . bin2hex(random_bytes(8))));
$two_slot = array_key_exists('two-slot', $options);
$competing_dir = $options['competing-workers-dir'] ?? '';
$probe = __DIR__ . '/fixtures/v087_logistics_notify_probe.php';
$pass = $fail = 0;
$all_runs = [];
$check = static function (string $name, bool $ok) use (&$pass, &$fail): void {
    $ok ? ++$pass : ++$fail;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
};
$fresh = static function (): array {
    return [
        'clock' => '2026-12-05 10:30:00', 'clock_epoch' => 1807007400,
        'label' => ['id' => 9, 'order_id' => 42, 'provider' => 'ecpay', 'provider_trade_no' => 'LOCAL-LGS-1',
            'merchant_trade_no' => 'LOCAL-ORDER-1', 'shipping_method' => 'ys_ec_ecpay_ship_unimart_c2c',
            'logistics_subtype' => 'UNIMARTC2C', 'is_cancelled' => 0, 'status' => 'in_transit', 'status_code' => '3001',
            'status_updated_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
            'tracking_number' => '', 'cvs_payment_no' => '', 'validation_no' => ''],
        'order' => ['id' => 42, 'shipping_status' => 'in_transit', 'tracking_number' => '',
            'payment_detail' => json_encode(['refund_ledger' => ['receipt' => 'KEEP-REFUND-RECEIPT']], JSON_THROW_ON_ERROR)],
        'events' => [], 'replay' => [], 'lease_calls' => [], 'responses' => [], 'exited' => [], 'fatal' => [],
        'updates' => [], 'published' => [], 'label_reads' => 0, 'readbacks' => 0, 'update_attempts' => 0,
        'peer_cas_wins' => 0, 'label_state_cas_wins' => 0, 'pipeline_calls' => 0,
        'pipeline_cas_attempts' => 0, 'pipeline_cas_wins' => 0, 'publish_calls' => 0, 'effects' => 0,
        'detail_calls' => 0, 'verification_entries' => 0,
        'order_update_attempts' => 0, 'legacy_order_updates' => 0, 'case_only_overwrites' => 0,
        'advance_event_ids' => [],
    ];
};
if (array_key_exists('emit-initial-state', $options)) {
    echo json_encode($fresh(), JSON_THROW_ON_ERROR);
    exit(0);
}
if ($two_slot && !is_dir($competing_dir)) {
    fwrite(STDERR, "Two-slot mode requires worker receipts from v087_two_slot.py.\n");
    exit(2);
}
if (file_exists($sandbox) || !mkdir($sandbox, 0777, true)) { throw new RuntimeException('fresh owned fixture root required'); }
$read_competing_workers = static function (string $directory) use (&$all_runs): array {
    $read = static function (string $filename) use ($directory): string {
        $path = $directory . '/' . $filename;
        if (!is_file($path) || false === ($data = file_get_contents($path))) {
            throw new RuntimeException('Missing competing worker receipt: ' . $filename);
        }
        return $data;
    };
    $exits = json_decode($read('worker-exits.json'), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($exits) || ['A', 'B'] !== array_keys($exits) || !is_int($exits['A']) || !is_int($exits['B'])) {
        throw new RuntimeException('Competing worker receipts must include both exit codes.');
    }
    $workers = [];
    foreach ($exits as $worker => $exit) {
        $workers[] = [
            'exit' => $exit,
            'stdout' => $read('worker-' . $worker . '.stdout.txt'),
            'stderr' => $read('worker-' . $worker . '.stderr.txt'),
        ];
    }
    $result = [
        'name' => 'competing-workers',
        'state' => json_decode($read('state.json'), true, 512, JSON_THROW_ON_ERROR),
        'children' => $workers,
    ];
    $all_runs[] = $result;
    return $result;
};
$run = static function (string $name, string $scenario, int $workers = 1, bool $parallel = false, ?callable $change = null, bool $four_days = false) use ($sandbox, $probe, $source, $fresh, &$all_runs): array {
    $directory = $sandbox . '/' . $name;
    mkdir($directory);
    $state_file = $directory . '/state.json';
    $state = $fresh();
    if ($change) { $change($state); }
    file_put_contents($state_file, json_encode($state, JSON_THROW_ON_ERROR));
    $processes = $results = [];
    $finish = static function (array $entry): array {
        [$process, $pipes] = $entry;
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    };
    for ($i = 0; $i < $workers; ++$i) {
        if ($four_days && 1 === $i) {
            $state = json_decode((string) file_get_contents($state_file), true, 512, JSON_THROW_ON_ERROR);
            $state['clock'] = '2026-12-09 10:30:01';
            $state['clock_epoch'] += 345601;
            file_put_contents($state_file, json_encode($state, JSON_THROW_ON_ERROR));
        }
        $command = [PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', $probe, '--source-root=' . $source,
            '--state-file=' . $state_file, '--scenario=' . $scenario, '--worker=' . chr(65 + $i)];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) { throw new RuntimeException('offline child could not start'); }
        fclose($pipes[0]);
        if ($parallel) { $processes[] = [$process, $pipes]; }
        else { $results[] = $finish([$process, $pipes]); }
    }
    foreach ($processes as $entry) { $results[] = $finish($entry); }
    foreach ($results as $i => $result) {
        file_put_contents($directory . '/worker-' . chr(65 + $i) . '.stdout.txt', $result['stdout']);
        file_put_contents($directory . '/worker-' . chr(65 + $i) . '.stderr.txt', $result['stderr']);
    }
    $result = ['name' => $name, 'state' => json_decode((string) file_get_contents($state_file), true, 512, JSON_THROW_ON_ERROR), 'children' => $results];
    $all_runs[] = $result;
    return $result;
};
$protocol = static function (array $run): bool {
    return [] === $run['state']['fatal'] && !array_filter($run['children'], static fn(array $child): bool => 0 !== $child['exit'] || '' !== $child['stderr'] || str_contains($child['stdout'], 'CONTROLLER_DID_NOT_EXIT'));
};
$target = static function (array $state): bool {
    $detail = json_decode($state['order']['payment_detail'], true);
    return 'delivered' === $state['order']['shipping_status'] && 'BOOK-001' === $state['order']['tracking_number']
        && 'delivered' === $state['label']['status'] && '3003' === $state['label']['status_code']
        && 'BOOK-001' === $state['label']['tracking_number'] && 'CVS-001' === $state['label']['cvs_payment_no']
        && 'VAL-001' === $state['label']['validation_no'] && '3003' === ($detail['shipping']['logistics_status'] ?? null)
        && 'BOOK-001' === ($detail['shipping']['tracking_number'] ?? null)
        && 'KEEP-REFUND-RECEIPT' === ($detail['refund_ledger']['receipt'] ?? null);
};
$ack = static fn(array $r): bool => !array_filter(array_values($r['state']['responses']), static fn(int $status): bool => 200 !== $status)
    && count($r['children']) === count($r['state']['responses'])
    && !array_filter($r['children'], static fn(array $child): bool => '1|OK' !== $child['stdout']);
$short = static fn(array $s): bool => !array_filter($s['lease_calls'], static fn(array $call): bool => $call[2] < 1 || $call[2] > 120);
$cas = static fn(array $s): bool => [] !== $s['updates'] && !array_filter($s['updates'], static fn(array $write): bool => !$write['complete_expected_where']);

try {
    $legacy = $run('legacy-complete', 'legacy-complete');
    $check('completed replay marker: real controller exits cleanly', $protocol($legacy));
    $check('completed replay marker: authentic callback still enters verification', 1 === $legacy['state']['verification_entries']);
    $check('completed replay marker cannot skip a pending durable logistics transition', 1 === $legacy['state']['pipeline_calls'] && $target($legacy['state']));
    $check('completed replay marker: ACK follows complete durable projections', [200] === array_values($legacy['state']['responses']) && '1|OK' === $legacy['children'][0]['stdout'] && $target($legacy['state']));

    $busy = $run('legacy-busy', 'legacy-busy');
    $check('inflight replay marker: authentic callback still enters pipeline', $protocol($busy) && 1 === $busy['state']['verification_entries'] && 1 === $busy['state']['pipeline_calls']);
    $check('inflight replay marker cannot block durable logistics processing', $target($busy['state']) && $ack($busy));

    $normal = $run('normal', 'normal');
    $check('normal callback persists all logistics projections before ACK', $protocol($normal) && $ack($normal) && $target($normal['state']));
    $check('label write uses full binding and original value of every written field', $cas($normal['state']));
    $check('normal callback has one pipeline CAS winner and one delivered hook effect', 1 === $normal['state']['pipeline_cas_wins'] && 1 === $normal['state']['effects']);
    $check('side-effect leases never retain completion for more than 120 seconds', $short($normal['state']));

    $repeat = $run('same-window-repeat', 'normal', 2);
    $check('completed exact signature verifies twice and reuses its durable receipt before a second Core call', $protocol($repeat) && 2 === $repeat['state']['verification_entries'] && 1 === $repeat['state']['pipeline_calls']);
    $check('same signature inside window converges to the exact durable target', $ack($repeat) && $target($repeat['state']));
    $check('same signature inside window advances state only once and publishes effects once', 1 === $repeat['state']['pipeline_cas_wins'] && 1 === $repeat['state']['label_state_cas_wins'] && 1 === $repeat['state']['effects']);
    $check('same signature inside window keeps CAS preimages and short leases', $cas($repeat['state']) && $short($repeat['state']));
    $check('completed exact signature uses one stable nonempty Core event identity', 1 === count($repeat['state']['advance_event_ids']) && '' !== $repeat['state']['advance_event_ids'][0]);

    $parallel = $two_slot
        ? $read_competing_workers($competing_dir)
        : $run('competing-workers', 'normal', 2, true);
    $check('two competing children both verify while only the first receipt enters Core', $protocol($parallel) && 2 === $parallel['state']['verification_entries'] && 1 === $parallel['state']['pipeline_calls']);
    $check('two competing children have only one pipeline and label state CAS winner', 1 === $parallel['state']['pipeline_cas_wins'] && 1 === $parallel['state']['label_state_cas_wins']);
    $check('competing callbacks ACK only the same complete durable target', $ack($parallel) && $target($parallel['state']) && $parallel['state']['readbacks'] >= 1);
    $check('competing callbacks retain full CAS predicates and one effect', $cas($parallel['state']) && 1 === $parallel['state']['effects'] && $short($parallel['state']));

    $late = $run('four-days-later', 'normal', 2, false, null, true);
    $check('four days later the same signed callback verifies again and reuses its non-expiring durable receipt', $protocol($late) && 2 === $late['state']['verification_entries'] && 1 === $late['state']['pipeline_calls']);
    $check('four days later exact target remains idempotent and ACKable', $ack($late) && $target($late['state']) && 1 === $late['state']['pipeline_cas_wins'] && 1 === $late['state']['effects']);
    $check('four-day retry does not introduce a long completion TTL', $short($late['state']));
    $check('same signature four days later retains the exact Core event identity', 1 === count($late['state']['advance_event_ids']) && '' !== $late['state']['advance_event_ids'][0]);

    $same = $run('cas-loser-same', 'conflict-same');
    $check('CAS loser ACKs after fresh readback proves every desired field equal', $protocol($same) && $ack($same) && $target($same['state']) && 1 === $same['state']['peer_cas_wins'] && $same['state']['readbacks'] >= 1);
    $check('CAS loser still submits the complete original tuple predicate', $cas($same['state']));

    foreach (['status', 'status_code', 'status_updated_at', 'updated_at', 'tracking_number', 'cvs_payment_no', 'validation_no',
        'id', 'order_id', 'provider', 'provider_trade_no', 'merchant_trade_no', 'shipping_method', 'logistics_subtype', 'is_cancelled'] as $field) {
        $bad = $run('mismatch-' . $field, 'mismatch:' . $field);
        $check("CAS loser with changed {$field} cannot ACK partial or rebound content", $protocol($bad) && [503] === array_values($bad['state']['responses']) && !$ack($bad));
        $check("CAS loser with changed {$field} never publishes pending effects", 0 === $bad['state']['effects']);
    }

    foreach (['write-error', 'silent-noop', 'readback-error', 'read-error', 'pipeline-lost', 'detail-error', 'scalar-error', 'core-absent', 'malformed-pipeline',
        'persisted-null', 'persisted-zero', 'persisted-string-false', 'from-not-string', 'to-not-string', 'missing-order'] as $scenario) {
        $bad = $run($scenario, $scenario);
        $check("{$scenario} returns retryable non-200 instead of ACK", $protocol($bad) && [503] === array_values($bad['state']['responses']) && !$ack($bad));
        $check("{$scenario} never publishes effects before durable completion", 0 === $bad['state']['effects']);
    }

    $nulls = $run('null-preimage', 'normal', 1, false, static function (array &$s): void {
        foreach (['status_code', 'status_updated_at', 'updated_at', 'tracking_number', 'cvs_payment_no', 'validation_no'] as $field) { $s['label'][$field] = null; }
    });
    $check('nullable preimage fields remain NULL in CAS rather than becoming empty strings', $protocol($nulls) && $ack($nulls) && $target($nulls['state']) && $cas($nulls['state']));

    foreach (['subtype-empty-to-null' => '', 'subtype-null-to-empty' => null] as $scenario => $old) {
        $changed = $run($scenario, $scenario, 1, false, static function (array &$s) use ($old): void { $s['label']['logistics_subtype'] = $old; });
        $check("{$scenario}: NULL and empty string are distinct fresh CAS-loser bindings", $protocol($changed) && [503] === array_values($changed['state']['responses']) && !$ack($changed));
        $check("{$scenario}: mismatched fresh binding never publishes an effect", 0 === $changed['state']['effects']);
    }

    $optional = $run('normal-no-persisted', 'normal-no-persisted');
    $check('valid Core result may omit persisted while retaining valid from/to state strings', $protocol($optional) && $ack($optional) && $target($optional['state']));
    $check('valid result without persisted still advances once and publishes one effect', 1 === $optional['state']['pipeline_cas_wins'] && 1 === $optional['state']['effects']);
    $recovered = $run('recovered-hook', 'recovered-hook', 1, false, static function (array &$s): void {
        $s['order']['shipping_status'] = 'returned';
        $s['label']['status'] = 'returned';
    });
    $check('already-applied recovered event does not move the current returned state backwards', $protocol($recovered) && $ack($recovered) && 'returned' === $recovered['state']['order']['shipping_status'] && 'returned' === $recovered['state']['label']['status'] && 0 === $recovered['state']['pipeline_cas_wins']);
    $check('success=false already-applied event still publishes its pending durable hook', 1 === $recovered['state']['effects']);

    // I-S2：v30400 S01～S04 原以反射直呼投影入口、假設沒有收據；整合無鎖收據後改走真 notify() 與真收據流程。
    // 通知自帶偽造的 label_id／provider（一併簽章），Core 只能收到本機已驗的出貨單與固定物流商。
    $forged = static function (array &$s): void { $s['requests'] = ['A' => ['label_id' => '999', 'provider' => 'payuni']]; };
    $seam = $run('seam-identity', 'normal', 1, false, $forged);
    $seam_call = $seam['state']['advance_calls'][0] ?? [];
    $check('S01 Core receives the locally verified label id, not the label_id carried by the notification', $protocol($seam) && $ack($seam)
        && 1 === count($seam['state']['advance_calls'] ?? []) && 9 === ($seam_call['extra']['label_id'] ?? null));
    $check('S02 Core receives carrier provider ecpay, not the provider carried by the notification', 'ecpay' === ($seam_call['extra']['provider'] ?? null));
    $check('S03 event id, order, raw status and webhook reason are preserved with the seam identity', 42 === ($seam_call['order_id'] ?? null)
        && '3003' === ($seam_call['status'] ?? null) && 'webhook_ecpay' === ($seam_call['reason'] ?? null)
        && 1 === preg_match('/^[a-f0-9]{64}$/D', (string) ($seam_call['extra']['event_id'] ?? ''))
        && [$seam_call['extra']['event_id'] ?? null] === $seam['state']['advance_event_ids']);
    $seam_lost = $run('seam-identity-not-persisted', 'pipeline-lost', 1, false, $forged);
    $lost_call = $seam_lost['state']['advance_calls'][0] ?? [];
    $check('S04 Core not persisted with the seam identity: publication stays deferred, retryable 503, zero projection and zero effect',
        $protocol($seam_lost) && [503] === array_values($seam_lost['state']['responses']) && false === ($lost_call['publish'] ?? null)
        && 9 === ($lost_call['extra']['label_id'] ?? null) && 'ecpay' === ($lost_call['extra']['provider'] ?? null)
        && 0 === $seam_lost['state']['effects'] && [] === $seam_lost['state']['updates']
        && 'in_transit' === $seam_lost['state']['label']['status'] && 'in_transit' === $seam_lost['state']['order']['shipping_status']);

    $unknown = $run('unknown-status', 'unknown');
    $check('unknown logistics status remains advisory rather than forced to delivered', $protocol($unknown) && $ack($unknown) && 'in_transit' === $unknown['state']['order']['shipping_status'] && 'in_transit' === $unknown['state']['label']['status'] && 0 === $unknown['state']['pipeline_cas_wins']);
    $check('unknown logistics status publishes no successful transition effect', 0 === $unknown['state']['effects']);

    $invalid = $run('invalid-signature', 'invalid-signature');
    $check('real CheckMacValue verification rejects a forged signature before pipeline', $protocol($invalid) && [400] === array_values($invalid['state']['responses']) && 0 === $invalid['state']['pipeline_calls'] && 0 === $invalid['state']['update_attempts']);
    $unexpected = [];
    foreach ($all_runs as $item) {
        foreach ($item['state']['events'] as $event) { if ('unexpected_sql' === $event[1]) { $unexpected[] = $event[2]; } }
    }
    $check('all SQL was recognized by the finite stateful DB double', [] === $unexpected);
    $replay_users = array_values(array_map(static fn(array $item): string => $item['name'], array_filter($all_runs, static fn(array $item): bool => [] !== $item['state']['lease_calls'])));
    $check('every scenario makes zero replay reserve/commit/release calls: ' . implode(',', $replay_users), [] === $replay_users);
    echo "ECPay logistics notify no-lock behavior: {$pass} passed, {$fail} failed\n";
} finally {
    if (!$explicit_root) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sandbox, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $path) { $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname()); }
        rmdir($sandbox);
    }
}
exit($fail ? 1 : 0);
