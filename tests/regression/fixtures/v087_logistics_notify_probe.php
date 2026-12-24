<?php
/** Finite offline model/DB doubles around the real logistics controller. */
declare(strict_types=1);

namespace V087 {
    final class State {
        public static string $path;
        public static string $worker;
        public static string $scenario;
        public static string $core_root = '';
        public static string $source_root = '';
        public static function edit(callable $callback): mixed {
            $stream = fopen(self::$path, 'c+');
            if (!is_resource($stream) || !flock($stream, LOCK_EX)) { throw new \RuntimeException('synthetic state unavailable'); }
            try {
                rewind($stream);
                $state = json_decode((string) stream_get_contents($stream), true, 512, JSON_THROW_ON_ERROR);
                $result = $callback($state);
                rewind($stream);
                ftruncate($stream, 0);
                fwrite($stream, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                fflush($stream);
                return $result;
            } finally { flock($stream, LOCK_UN); fclose($stream); }
        }
        public static function read(): array { return self::edit(static fn(array &$s): array => $s); }
        public static function event(string $name, mixed $value = null): void {
            self::edit(static function (array &$s) use ($name, $value): void { $s['events'][] = [self::$worker, $name, $value]; });
        }
        public static function peer(): void {
            $command = [PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', __FILE__, '--source-root=' . self::$source_root,
                '--core-root=' . self::$core_root, '--state-file=' . self::$path, '--scenario=' . self::$scenario, '--worker=B'];
            $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($process)) { throw new \RuntimeException('interleaved offline child unavailable'); }
            fclose($pipes[0]); $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process);
            file_put_contents(dirname(self::$path) . '/worker-B.stdout.txt', $stdout);
            file_put_contents(dirname(self::$path) . '/worker-B.stderr.txt', $stderr);
            self::edit(static function (array &$s) use ($command, $stdout, $stderr, $exit): void { $s['peer_child'] = compact('command', 'stdout', 'stderr', 'exit'); });
        }
    }
    final class DB {
        public string $prefix = 'fixture_';
        public string $last_error = '';
        public function prepare(string $query, mixed ...$args): string {
            $offset = 0;
            return preg_replace_callback('/%[sdf]/', static function (array $match) use (&$offset, $args): string {
                $value = $args[$offset++] ?? null;
                return '%s' === $match[0] ? "'" . str_replace("'", "''", (string) $value) . "'" : (string) (int) $value;
            }, $query);
        }
        private function unknown(string $query): never { State::event('unexpected_sql', $query); throw new \RuntimeException('unexpected synthetic SQL'); }
        public function get_var(string $query): mixed {
            $this->last_error = '';
            if (str_contains($query, 'SHOW TABLES LIKE')) {
                if ('read-error' === State::$scenario) { $this->last_error = 'synthetic lookup error'; return null; }
                return 'fixture_ys_ec_shipping_label_attempts';
            }
            if (str_contains($query, 'SELECT order_id FROM fixture_ys_ec_shipping_label_attempts')) { return 42; }
            if (str_contains($query, 'SELECT id FROM fixture_ys_ec_shipping_labels')) {
                return State::edit(static function (array &$s) use ($query): mixed {
                    return str_contains($query, "'LOCAL-LGS-1'") && 'LOCAL-LGS-1' === $s['label']['provider_trade_no'] ? 9 : null;
                });
            }
            return $this->unknown($query);
        }
        public function get_row(string $query): ?object {
            $this->last_error = '';
            if (str_contains($query, 'FROM fixture_ys_ec_orders')) {
                return (object) State::read()['order'];
            }
            if (!str_contains($query, 'FROM fixture_ys_ec_shipping_labels')) { return $this->unknown($query); }
            $data = State::edit(static function (array &$s) use ($query): ?array {
                ++$s['label_reads'];
                if ($s['update_attempts'] > 0) {
                    ++$s['readbacks'];
                    $s['events'][] = [State::$worker, 'label_readback', null];
                    if ('readback-error' === State::$scenario) { return null; }
                }
                $row = $s['label'];
                foreach (['id', 'order_id', 'provider', 'provider_trade_no', 'merchant_trade_no'] as $field) {
                    if (preg_match('/(?:WHERE|AND)\s+`?' . $field . '`?\s*=\s*(?:\x27([^\x27]*)\x27|([0-9]+))/i', $query, $match)) {
                        $want = '' !== ($match[1] ?? '') ? $match[1] : ($match[2] ?? '');
                        if ((string) ($row[$field] ?? '') !== $want) { return null; }
                    }
                }
                preg_match('/SELECT\s+(.+?)\s+FROM/s', $query, $match);
                $fields = trim($match[1] ?? '*');
                if ('*' === $fields) { return $row; }
                $selected = [];
                foreach (explode(',', $fields) as $field) {
                    $field = trim(str_replace('`', '', $field));
                    $field = str_contains($field, '.') ? substr($field, strrpos($field, '.') + 1) : $field;
                    if (array_key_exists($field, $row)) { $selected[$field] = $row[$field]; }
                }
                return $selected;
            });
            if ('readback-error' === State::$scenario && State::read()['update_attempts'] > 0) { $this->last_error = 'synthetic fresh read error'; }
            return null === $data ? null : (object) $data;
        }
        public function update(string $table, array $data, array $where, mixed ...$formats): int|false {
            return $this->write($table, $data, $where, []);
        }
        private function write(string $table, array $data, array $where, array $binary): int|false {
            $this->last_error = '';
            if ('fixture_ys_ec_orders' === $table) {
                $result = State::edit(static function (array &$s) use ($data, $where, $binary): int|false {
                    ++$s['order_update_attempts'];
                    if ('scalar-error' === State::$scenario) { return false; }
                    foreach ($where as $field => $value) {
                        $actual = $s['order'][$field] ?? null;
                        if (!self::equal($actual, $value, !empty($binary[$field]))) { return 0; }
                    }
                    $changed = array_filter($data, static fn(mixed $value, string $field): bool => ($s['order'][$field] ?? null) !== $value, ARRAY_FILTER_USE_BOTH);
                    $s['order'] = array_merge($s['order'], $data);
                    return [] === $changed ? 0 : 1;
                });
                if (false === $result) { $this->last_error = 'synthetic scalar write error'; }
                return $result;
            }
            if ('fixture_ys_ec_shipping_labels' !== $table) { return $this->unknown($table); }
            $result = State::edit(static function (array &$s) use ($data, $where, $binary): int|false {
                ++$s['update_attempts'];
                $s['events'][] = [State::$worker, 'label_write_attempt', null];
                $before = $s['label'];
                $required = array_unique(array_merge(['id', 'order_id', 'provider', 'provider_trade_no', 'merchant_trade_no', 'shipping_method', 'logistics_subtype', 'is_cancelled', 'status'], array_keys($data)));
                $complete = true;
                foreach ($required as $field) {
                    $old = $before[$field] ?? null;
                    if (!array_key_exists($field, $where) || (null === $old ? null !== $where[$field] : (null === $where[$field] || (string) $where[$field] !== (string) $old))) { $complete = false; }
                }
                $s['updates'][] = ['worker' => State::$worker, 'data' => $data, 'where' => $where, 'binary' => $binary, 'complete_expected_where' => $complete];
                if ('shipping-foreign-once' === State::$scenario && 1 === $s['update_attempts']) {
                    // A foreign payment_detail writer replaces the projected shipping status between project() and finish().
                    $detail = json_decode($s['order']['payment_detail'], true, 512, JSON_THROW_ON_ERROR);
                    $detail['shipping']['logistics_status'] = 'FOREIGN';
                    $s['order']['payment_detail'] = json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    $s['shipping_foreign_injected'] = true;
                }
                if (str_starts_with(State::$scenario, 'case-ci:') && empty($s['case_injected'])) {
                    $field = substr(State::$scenario, strlen('case-ci:'));
                    $s['label'][$field] = 'provider' === $field ? strtoupper((string) $s['label'][$field]) : strtolower((string) $s['label'][$field]);
                    $s['case_injected'] = true; $s['case_peer_snapshot'] = $s['label'];
                }
                if ('write-error' === State::$scenario || ('label-fail-once' === State::$scenario && 1 === $s['update_attempts'])) { return false; }
                if ('silent-noop' === State::$scenario) { return 0; }
                if ('conflict-same' === State::$scenario || str_starts_with(State::$scenario, 'mismatch:')
                    || in_array(State::$scenario, ['subtype-empty-to-null', 'subtype-null-to-empty'], true)) {
                    $s['label'] = array_merge($s['label'], $data);
                    ++$s['peer_cas_wins'];
                    if (str_starts_with(State::$scenario, 'mismatch:')) {
                        $field = substr(State::$scenario, strlen('mismatch:'));
                        $s['label'][$field] = in_array($field, ['id', 'order_id'], true) ? 999 : ('is_cancelled' === $field ? 1 : 'DIFFERENT');
                    }
                    if ('subtype-empty-to-null' === State::$scenario) { $s['label']['logistics_subtype'] = null; }
                    if ('subtype-null-to-empty' === State::$scenario) { $s['label']['logistics_subtype'] = ''; }
                    return 0;
                }
                foreach ($where as $field => $value) {
                    $actual = $s['label'][$field] ?? null;
                    if (!self::equal($actual, $value, !empty($binary[$field]))) { return 0; }
                }
                $changed = false;
                foreach ($data as $field => $value) {
                    if (($s['label'][$field] ?? null) !== $value) { $changed = true; }
                }
                if ($changed && isset($data['status']) && $data['status'] !== ($s['label']['status'] ?? null)) { ++$s['label_state_cas_wins']; }
                $s['label'] = array_merge($s['label'], $data);
                if (!empty($s['case_injected']) && $s['label'] !== $s['case_peer_snapshot']) { ++$s['case_only_overwrites']; }
                return $changed ? 1 : 0;
            });
            if (false === $result) { $this->last_error = 'synthetic write error'; }
            return $result;
        }
        private static function equal(mixed $actual, mixed $expected, bool $binary): bool {
            if (null === $actual || null === $expected) { return $actual === $expected; }
            return $binary ? (string) $actual === (string) $expected : 0 === strcasecmp((string) $actual, (string) $expected);
        }
        private static function literal(string $text): mixed {
            $text = trim($text);
            if ('NULL' === strtoupper($text)) { return null; }
            if (preg_match('/^\x27((?:[^\x27]|\x27\x27)*)\x27$/sD', $text, $match)) { return str_replace("''", "'", $match[1]); }
            if (preg_match('/^-?[0-9]+$/D', $text)) { return (int) $text; }
            throw new \RuntimeException('unmodelled SQL literal');
        }
        public function query(string $query): int|false {
            if (!preg_match('/^\s*UPDATE\s+`?([a-zA-Z0-9_]+)`?\s+SET\s+(.+?)\s+WHERE\s+(.+?)\s*;?$/isD', $query, $parts)) { return $this->unknown($query); }
            $data = $where = $binary = [];
            foreach (preg_split('/,\s*(?=(?:[^\x27]*\x27[^\x27]*\x27)*[^\x27]*$)/', $parts[2]) as $assignment) {
                if (!preg_match('/^\s*`?(\w+)`?\s*=\s*(.+)$/sD', $assignment, $match)) { return $this->unknown($query); }
                $data[$match[1]] = self::literal($match[2]);
            }
            foreach (preg_split('/\s+AND\s+(?=(?:[^\x27]*\x27[^\x27]*\x27)*[^\x27]*$)/i', $parts[3]) as $predicate) {
                if (preg_match('/^\s*CAST\(\s*`?(\w+)`?\s+AS\s+BINARY\s*\)\s*=\s*CAST\(\s*(.+?)\s+AS\s+BINARY\s*\)\s*$/isD', $predicate, $match)) {
                    $where[$match[1]] = self::literal($match[2]); $binary[$match[1]] = true;
                } elseif (preg_match('/^\s*`?(\w+)`?\s+IS\s+NULL\s*$/iD', $predicate, $match)) {
                    $where[$match[1]] = null;
                } elseif (preg_match('/^\s*`?(\w+)`?\s*=\s*(.+?)\s*$/sD', $predicate, $match)) {
                    $where[$match[1]] = self::literal($match[2]);
                } else { return $this->unknown($query); }
            }
            State::event('prepared_update', $query);
            if ('order-shipping-race-once' === State::$scenario && 'fixture_ys_ec_orders' === $parts[1] && empty(State::read()['order_race_injected'])) {
                // A concurrent shipping-state writer lands between the fresh order read and the tracking UPDATE.
                State::edit(static function (array &$s): void { $s['order']['shipping_status_detail'] = '{"foreign":true}'; $s['order_race_injected'] = true; });
            }
            if ('race-no-lock' === State::$scenario && 'A' === State::$worker && 'fixture_ys_ec_shipping_labels' === $parts[1]
                && empty(State::read()['race_peer_started'])) {
                // Serialization is deliberately absent: the identical callback B runs to completion
                // after A read its label preimage and before A's UPDATE reaches the row.
                State::edit(static function (array &$s): void { $s['race_peer_started'] = true; $s['events'][] = ['A', 'race_peer_before_label_update', null]; });
                State::peer();
            }
            return $this->write($parts[1], $data, $where, $binary);
        }
    }
    $options = getopt('', ['source-root:', 'core-root:', 'state-file:', 'scenario:', 'worker:']);
    State::$path = (string) $options['state-file'];
    State::$scenario = (string) ($options['scenario'] ?? 'normal');
    State::$worker = (string) ($options['worker'] ?? 'A');
    State::$core_root = (string) ($options['core-root'] ?? '');
    State::$source_root = (string) $options['source-root'];
}

namespace YangSheep\Ecommerce\Models {
    abstract class V087Order {
        public static function forget(int $id): void { \V087\State::event('forget', $id); }
        public static function find(int $id): ?object {
            if (42 !== $id) { return null; }
            // Only Core reads orders through the model; the controller uses its own SELECT. Per-worker count = entered Core.
            \V087\State::edit(static function (array &$s): void { $s['core_reads'][\V087\State::$worker] = ($s['core_reads'][\V087\State::$worker] ?? 0) + 1; });
            $snapshot = \V087\State::read();
            // This is the actual Core publisher's pending SELECT. Retain its
            // returned snapshot, run B to completion, then let A use that snapshot.
            if ('core-d02' === \V087\State::$scenario && 'A' === \V087\State::$worker
                && empty($snapshot['serial_active']['A']) && !empty($snapshot['pipeline_cas_wins']) && empty($snapshot['d02_interleaved'])) {
                \V087\State::edit(static function (array &$s): void { $s['d02_interleaved'] = true; $s['events'][] = ['A', 'core_pending_read_before_peer', null]; });
                \V087\State::peer();
            }
            return (object) $snapshot['order'];
        }
        public static function update(int $id, array $columns): bool {
            return \V087\State::edit(static function (array &$s) use ($columns): bool {
                ++$s['legacy_order_updates'];
                if ('core-lost' === \V087\State::$scenario) { return false; }
                if (isset($columns['shipping_status']) && $columns['shipping_status'] !== $s['order']['shipping_status']) { ++$s['pipeline_cas_wins']; }
                $s['order'] = array_merge($s['order'], $columns); return true;
            });
        }
    }
    if (str_ends_with(str_replace('\\', '/', \V087\State::$core_root), '/legacy')) {
        // Old Core already has payment-transition constants; they do not prove
        // that compare_and_set_shipping_status() exists.
        final class YSOrder extends V087Order { public const TRANSITION_WON = 'won'; }
    } else {
        final class YSOrder extends V087Order {
            public const TRANSITION_WON = 'won';
            public const TRANSITION_LOST = 'lost';
            public const TRANSITION_ERROR = 'error';
            public static function compare_and_set_shipping_status(int $id, ?string $status, ?string $detail, array $columns): string {
                return \V087\State::edit(static function (array &$s) use ($status, $detail, $columns): string {
                    ++$s['pipeline_cas_attempts'];
                    if ('core-lost' === \V087\State::$scenario) { return self::TRANSITION_LOST; }
                    if (($s['order']['shipping_status'] ?? null) !== $status || ($s['order']['shipping_status_detail'] ?? null) !== $detail) { return self::TRANSITION_LOST; }
                    if (isset($columns['shipping_status']) && $columns['shipping_status'] !== $s['order']['shipping_status']) {
                        ++$s['pipeline_cas_wins']; $s['cas_winner_workers'][] = \V087\State::$worker;
                    }
                    $s['order'] = array_merge($s['order'], $columns);
                    return self::TRANSITION_WON;
                });
            }
        }
    }
}

namespace YangSheep\Ecommerce\Security {
    final class YSReplayReservation {
        public function __construct(private bool $acquired, private bool $ack) {}
        public function is_acquired(): bool { return $this->acquired; }
        public function can_acknowledge(): bool { return $this->ack; }
        public function get_token(): string { return 'fixture-replay-owner'; }
    }
    final class YSWebhookGuard {
        public static function reserve(string $scope, string $signature, int $ttl = 120): YSReplayReservation {
            return \V087\State::edit(static function (array &$s) use ($scope, $signature, $ttl): YSReplayReservation {
                $s['lease_calls'][] = ['reserve', $scope, $ttl];
                if ('legacy-complete' === \V087\State::$scenario) { return new YSReplayReservation(false, true); }
                if ('legacy-busy' === \V087\State::$scenario) { return new YSReplayReservation(false, false); }
                $key = $scope . '|' . $signature;
                $row = $s['replay'][$key] ?? null;
                if (is_array($row) && $row['expires'] > $s['clock_epoch']) { return new YSReplayReservation(false, 'complete' === $row['state']); }
                $s['replay'][$key] = ['state' => 'processing', 'expires' => $s['clock_epoch'] + $ttl];
                return new YSReplayReservation(true, false);
            });
        }
        public static function commit_replay(string $scope, string $signature, string $token, int $ttl = 120): bool {
            \V087\State::edit(static function (array &$s) use ($scope, $signature, $ttl): void {
                $s['lease_calls'][] = ['commit', $scope, $ttl];
                $s['replay'][$scope . '|' . $signature] = ['state' => 'complete', 'expires' => $s['clock_epoch'] + $ttl];
            });
            return true;
        }
        public static function release_replay(string $scope, string $signature, string $token): bool {
            \V087\State::edit(static function (array &$s) use ($scope, $signature): void { $s['lease_calls'][] = ['release', $scope, 0]; unset($s['replay'][$scope . '|' . $signature]); });
            return true;
        }
    }
}

namespace YangSheep\Ecommerce\Services\Shipping {
    final class YSShippingDispatchAuthority {
        public static function active_attempt(int $order_id, string $shipping_method): object { return (object) ['label_id' => 9, 'legacy' => false]; }
        // I-S1（整合標籤接縫）：外掛傳 label_id 之後，真核心的 callback_guard 會讀出貨單歸屬；替身照核心簽名回「本單最新有效出貨單＝9」。
        public static function newest_active_label_id(int $order_id): ?int { \V087\State::event('label_authority_read', $order_id); return 9; }
        public static function label_callback_authority(int $order_id, int $label_id, ?int &$current_label_id = null): string {
            $current_label_id = 9;
            return 9 === $label_id ? 'current' : 'stale';
        }
        public static function with_order_serialization(int $order_id, callable $callback): array {
            if ('serialization-fail' === \V087\State::$scenario) {
                return ['guard' => false, 'reason' => 'synthetic serialization unavailable', 'result' => null, 'serialization_release' => 'released'];
            }
            if ('race-no-lock' === \V087\State::$scenario) {
                // Models a re-entrant/ineffective order guard: only the receipt CAS can arbitrate.
                return ['guard' => true, 'reason' => 'ok', 'result' => $callback(), 'serialization_release' => 'reentrant'];
            }
            $lost_release = ['release-lost' => 'unknown', 'release-not-owned' => 'not_owned', 'release-lost-hook-throws' => 'unknown', 'release-lost-status-throws' => 'unknown'][\V087\State::$scenario] ?? null;
            if (null !== $lost_release && 'A' === \V087\State::$worker) {
                // K-08：callback 已在鎖內跑完（收據可能已被推成終態），放鎖結果卻是不明（RELEASE_LOCK 回 NULL）或鎖已不屬本連線。
                $stream = fopen(\V087\State::$path . '.orderlock', 'c+');
                if (!is_resource($stream) || !flock($stream, LOCK_EX)) { throw new \RuntimeException('synthetic order guard unavailable'); }
                try { $result = $callback(); } finally { flock($stream, LOCK_UN); fclose($stream); }
                \V087\State::event('release_lost_after_callback', $lost_release);
                return ['guard' => true, 'reason' => 'ok', 'result' => $result, 'serialization_release' => $lost_release];
            }
            $stream = fopen(\V087\State::$path . '.orderlock', 'c+');
            if (!is_resource($stream) || !flock($stream, LOCK_EX)) { throw new \RuntimeException('synthetic order guard unavailable'); }
            \V087\State::edit(static function (array &$s): void { $s['serial_active'][\V087\State::$worker] = true; });
            try { return ['guard' => true, 'reason' => 'ok', 'result' => $callback(), 'serialization_release' => 'released']; }
            finally {
                \V087\State::edit(static function (array &$s): void { $s['serial_active'][\V087\State::$worker] = false; });
                flock($stream, LOCK_UN); fclose($stream);
                if (in_array(\V087\State::$scenario, ['core-interrupt', 'core-interrupt-hook-throws'], true) && 'A' === \V087\State::$worker) {
                    \V087\State::event('synthetic_interrupt_after_projection');
                    throw new \RuntimeException('synthetic interruption after durable callback, before publication');
                }
            }
        }
    }
    /** YS CART 3.0.6 發布物流進度後會順便更新訂單狀態；這支測具只看物流通知，訂單當成已經不在等待出貨。舊核心用不到。 */
    final class YSShippingOrderStatusLink {
        public static function is_waiting(object $order): bool { return false; }
        public static function sync(int $order_id, bool $changed, string $seen_state = '', ?string $seen_raw = null): string { return ''; }
    }
    if ('core-absent' !== \V087\State::$scenario && '' === \V087\State::$core_root) {
    final class YSShippingPipelineService {
        public static function advance_from_carrier_status(int $order_id, string $status, string $reason = '', array $extra = [], bool $publish_hook = true): array {
            return \V087\State::edit(static function (array &$s) use ($order_id, $status, $reason, $extra, $publish_hook): array {
                ++$s['pipeline_calls'];
                $s['events'][] = [\V087\State::$worker, 'pipeline_advance', null];
                $s['advance_event_ids'][] = (string) ($extra['event_id'] ?? '');
                // I-S2（由 v30400 S01～S04 搬來）：記下外掛交給 Core 的完整參數，核對已驗出貨單身分、物流商與延後發布。
                $s['advance_calls'][] = ['order_id' => $order_id, 'status' => $status, 'reason' => $reason, 'extra' => $extra, 'publish' => $publish_hook];
                if ('malformed-pipeline' === \V087\State::$scenario) { return ['success' => 'unexpected']; }
                $current = $s['order']['shipping_status'];
                $base = ['success' => true, 'from' => $current, 'to' => 'delivered'];
                if ('persisted-null' === \V087\State::$scenario) { return $base + ['persisted' => null]; }
                if ('persisted-zero' === \V087\State::$scenario) { return $base + ['persisted' => 0]; }
                if ('persisted-string-false' === \V087\State::$scenario) { return $base + ['persisted' => 'false']; }
                if ('from-not-string' === \V087\State::$scenario) { return ['success' => false, 'persisted' => true, 'from' => 17, 'to' => 'delivered']; }
                if ('to-not-string' === \V087\State::$scenario) { return ['success' => false, 'persisted' => true, 'from' => $current, 'to' => 17]; }
                if ('missing-order' === \V087\State::$scenario) { return ['success' => false, 'from' => '', 'to' => '', 'message' => '訂單不存在']; }
                if ('pipeline-lost' === \V087\State::$scenario) { return ['success' => false, 'persisted' => false, 'from' => $current, 'to' => 'delivered', 'reason' => 'cas_lost']; }
                if ('recovered-hook' === \V087\State::$scenario) {
                    $event = ['order_id' => $order_id, 'from' => 'in_transit', 'to' => 'delivered', 'reason' => $reason, 'extra' => $extra, 'event_id' => (string) ($extra['event_id'] ?? '')];
                    return ['success' => false, 'from' => $current, 'to' => 'delivered', 'already_applied' => true, 'hook_event' => $event];
                }
                $foreign = str_repeat('f', 64);
                if ('foreign-hook' === \V087\State::$scenario) {
                    // A CAS winner whose returned event belongs to another delivery.
                    $s['order']['shipping_status'] = 'delivered'; ++$s['pipeline_cas_wins'];
                    $event = ['order_id' => $order_id, 'from' => $current, 'to' => 'delivered', 'reason' => $reason, 'extra' => ['event_id' => $foreign], 'event_id' => $foreign];
                    return ['success' => true, 'persisted' => true, 'from' => $current, 'to' => 'delivered', 'hook_event' => $event];
                }
                if ('foreign-recovered-hook' === \V087\State::$scenario) {
                    $event = ['order_id' => $order_id, 'from' => 'in_transit', 'to' => 'delivered', 'reason' => $reason, 'extra' => ['event_id' => $foreign], 'event_id' => $foreign];
                    return ['success' => false, 'from' => $current, 'to' => 'delivered', 'already_applied' => true, 'hook_event' => $event];
                }
                $target = \YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingCatalog::pipeline_state_for_logistics_status($status);
                if (null === $target) { return ['success' => false, 'from' => $s['order']['shipping_status'], 'to' => '', 'message' => 'unmapped']; }
                ++$s['pipeline_cas_attempts'];
                $from = $s['order']['shipping_status'];
                if ($from !== $target) {
                    $s['order']['shipping_status'] = $target;
                    ++$s['pipeline_cas_wins'];
                    $s['pipeline_event'] = ['order_id' => $order_id, 'from' => $from, 'to' => $target, 'reason' => $reason, 'extra' => $extra, 'event_id' => (string) ($extra['event_id'] ?? '')];
                }
                $result = ['success' => true, 'persisted' => true, 'from' => $from, 'to' => $target, 'hook_event' => $s['pipeline_event'] ?? []];
                if ('normal-no-persisted' === \V087\State::$scenario) { unset($result['persisted']); }
                return $result;
            });
        }
        public static function publish_advance_hook(array $event): bool {
            $id = (string) ($event['event_id'] ?? '');
            $pending = \V087\State::edit(static function (array &$s) use ($id): bool {
                ++$s['publish_calls'];
                return !isset($s['published'][$id]);
            });
            if (!$pending) { return false; }
            \V087\State::event('model_pending_read', $id);
            \V087\State::edit(static function (array &$s): void { ++$s['effects']; $s['events'][] = [\V087\State::$worker, 'model_dispatch', null]; });
            if (in_array(\V087\State::$scenario, ['hook-throws', 'release-lost-hook-throws', 'core-interrupt-hook-throws'], true)) { throw new \RuntimeException('synthetic listener exception'); }
            \V087\State::edit(static function (array &$s) use ($id): void { $s['published'][$id] = true; });
            return true;
        }
    }
    }
}

namespace YangSheep\Ecommerce\Utils {
    final class YSLogger {
        /** 第四格是接住的例外訊息；檢查沒過時印出來才看得到原因。 */
        public static function error(string $channel, string $message, array $context = []): void {
            $reason = is_scalar($context['message'] ?? null) ? (string) $context['message'] : '';
            \V087\State::edit(static function (array &$s) use ($message, $reason): void { $s['events'][] = [\V087\State::$worker, 'error', $message, $reason]; });
        }
        public static function warning(string $channel, string $message, array $context = []): void { \V087\State::event('warning', $message); }
        public static function info(string $channel, string $message, array $context = []): void {}
    }
}

namespace YangSheep\YSCartEcpay\Support {
    final class DetailWrite {
        public function __construct(private bool $persisted, private mixed $decision = null, private ?array $detail = null) {}
        public function is_persisted(): bool { return $this->persisted; }
        public function get_decision(): mixed { return $this->decision; }
        public function get_detail(): ?array { return $this->detail; }
        public function to_log_context(): array { return ['state' => $this->persisted ? 'persisted' : 'failed']; }
    }
    final class OrderPaymentDetail {
        private static int $mutate_calls = 0;
        public static function mutate(int $id, callable $mutation): DetailWrite {
            ++self::$mutate_calls;
            if ('cancel-early' === \V087\State::$scenario && 'A' === \V087\State::$worker && 2 === self::$mutate_calls) {
                // K-07：closure 開頭讀物流單之後、寫物流單前現讀之前，訂單鎖外的寫入者作廢這張物流單
                // （第 2 次 mutate 是 project()；窗口跨過 Core 推進、project、訂單欄位寫入）。
                \V087\State::edit(static function (array &$s): void { $s['label']['is_cancelled'] = 1; $s['events'][] = ['A', 'cancel_before_label_write', null]; });
            }
            return \V087\State::edit(static function (array &$s) use ($mutation): DetailWrite {
                ++$s['detail_calls'];
                $s['events'][] = [\V087\State::$worker, 'detail_mutate', null];
                if ('detail-error' === \V087\State::$scenario) { return new DetailWrite(false); }
                $detail = json_decode($s['order']['payment_detail'], true, 512, JSON_THROW_ON_ERROR);
                $decision = null;
                $next = $mutation($detail, 1, $decision);
                if (null === $next) { return new DetailWrite(false, $decision, $detail); }
                if ('detail-unpersisted-decision' === \V087\State::$scenario) {
                    // A failed store write that still echoes the mutator decision must never count as durable.
                    return new DetailWrite(false, $decision, $next);
                }
                $s['order']['payment_detail'] = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                return new DetailWrite(true, $decision, $next);
            });
        }
        public static function read(int $id): ?array { return json_decode(\V087\State::read()['order']['payment_detail'], true, 512, JSON_THROW_ON_ERROR); }
    }
    final class ScalarColumnWriter {
        public static function write(int $id, array $columns): array {
            return \V087\State::edit(static function (array &$s) use ($columns): array {
                if ('scalar-error' === \V087\State::$scenario) { return ['state' => 'failed']; }
                $s['order'] = array_merge($s['order'], $columns);
                return ['state' => 'persisted'];
            });
        }
        public static function is_persisted(array $result): bool { return 'persisted' === ($result['state'] ?? null); }
    }
    final class ProviderMaintenanceLock {
        public const TTL = 120;
        public static function reader_lease(): ?object { return 'maintenance-lease-unavailable' === \V087\State::$scenario ? null : (object) ['token' => 'fixture-reader']; }
        public static function reader_fence(string $token): bool { return 'maintenance-fence-unavailable' !== \V087\State::$scenario && 'fixture-reader' === $token; }
    }
    final class Settings {
        private static function credentials(): array {
            \V087\State::edit(static function (array &$s): void { ++$s['verification_entries']; });
            return ['test_mode' => true, 'merchant_id' => 'LOCAL-MERCHANT', 'hash_key' => 'fixture-logistics-key', 'hash_iv' => 'fixture-logistics-iv'];
        }
        public static function logistics_credentials_for_method(string $method): array { return self::credentials(); }
        public static function logistics_credentials_for_subtype(string $subtype): array { return self::credentials(); }
    }
}

namespace {
    $options = getopt('', ['source-root:', 'core-root:', 'state-file:', 'scenario:', 'worker:']);
    \V087\State::$path = (string) $options['state-file'];
    \V087\State::$scenario = (string) ($options['scenario'] ?? 'normal');
    \V087\State::$worker = (string) ($options['worker'] ?? 'A');
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function current_time(string $type): string|int { $s = \V087\State::read(); return 'timestamp' === $type ? $s['clock_epoch'] : $s['clock']; }
    function __(string $text, string $domain = ''): string { return $text; } // YS CART 3.0.6 的物流進度名稱會用到。
    function sanitize_text_field(mixed $value): string { return trim(strip_tags((string) $value)); }
    function wp_unslash(mixed $value): mixed { return is_string($value) ? stripslashes($value) : $value; }
    function wp_json_encode(mixed $value, int $flags = 0): string { return json_encode($value, $flags); }
    function apply_filters(string $hook, mixed $value, mixed ...$arguments): mixed {
        return 'ys_ec_shipping_carrier_adapter' === $hook ? new \YangSheep\YSCartEcpay\Services\Shipping\Adapters\EcpayShippingAdapter() : $value;
    }
    function do_action(string $hook, mixed ...$arguments): void {
        if ('ys_ec_pipeline_state_advanced' !== $hook) { throw new \RuntimeException('unexpected Core action: ' . $hook); }
        \V087\State::edit(static function (array &$s) use ($arguments): void {
            ++$s['effects']; $s['hook_dispatches'][] = ['worker' => \V087\State::$worker, 'args' => $arguments];
            $s['events'][] = [\V087\State::$worker, 'core_dispatch_before_mark', (string) ($arguments[5] ?? '')];
        });
    }
    function status_header(int $status): void {
        static $thrown = false;
        if ('release-lost-status-throws' === \V087\State::$scenario && 'A' === \V087\State::$worker && !$thrown) {
            // 整合（K-08 審件 O-K08-1）：回 503 時 status_header() 拋例外（例如 error handler 把 header 的 warning 轉成例外），
            // 控制流落進 catch、走到第二個發布點；發布 helper 進來就清空，同一請求仍只發一次。
            $thrown = true;
            \V087\State::event('status_header_throw', $status);
            throw new \RuntimeException('synthetic status_header failure');
        }
        \V087\State::edit(static function (array &$s) use ($status): void { $s['responses'][\V087\State::$worker] = $status; });
    }
    function wp_remote_get(mixed ...$args): never { throw new \RuntimeException('network forbidden'); }
    function wp_remote_post(mixed ...$args): never { throw new \RuntimeException('network forbidden'); }
    final class WP_REST_Request {
        public function __construct(private array $params) {}
        public function get_body_params(): array { return $this->params; }
        public function get_params(): array { return $this->params; }
    }
    $GLOBALS['wpdb'] = new \V087\DB();
    register_shutdown_function(static function (): void {
        $error = error_get_last();
        \V087\State::edit(static function (array &$s) use ($error): void {
            $s['exited'][] = \V087\State::$worker;
            if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) { $s['fatal'][] = $error['message']; }
        });
    });
    $source = (string) $options['source-root'];
    spl_autoload_register(static function (string $class) use ($source): void {
        $prefix = 'YangSheep\\YSCartEcpay\\';
        if (str_starts_with($class, $prefix)) {
            $file = $source . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) { require $file; }
        }
    });
    require $source . '/src/Support/CheckMacValue.php';
    require $source . '/src/Shipping/Ecpay/EcpayShippingCatalog.php';
    if ('' !== \V087\State::$core_root) {
        foreach (['src/Enums/YSShippingPipelineState.php', 'src/Services/Shipping/YSCarrierAdapter.php',
            'src/Services/Shipping/Adapters/YSManualAdapter.php', 'src/Services/Shipping/YSShippingPipelineService.php'] as $file) {
            require \V087\State::$core_root . '/' . $file;
        }
    }
    require $source . '/src/Api/EcpayLogisticsController.php';
    if ('core-manual-forward' === \V087\State::$scenario) {
        $result = \YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService::advance(42, 'delivered', 'manual_offline', [], true, true);
        \V087\State::edit(static function (array &$s) use ($result): void { $s['core_manual_result'] = $result; });
        echo json_encode($result, JSON_THROW_ON_ERROR);
        exit(0);
    }
    if ('core-pending-owner' === \V087\State::$scenario) {
        $state = \V087\State::read();
        $history = json_decode($state['order']['shipping_status_detail'], true, 512, JSON_THROW_ON_ERROR)['history'];
        $id = (string) end($history)['extra']['event_id'];
        $result = \YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService::recover_pending_hook(42, $id, true);
        \V087\State::edit(static function (array &$s) use ($result): void { $s['core_recovery_result'] = $result; });
        echo json_encode($result, JSON_THROW_ON_ERROR);
        exit(0);
    }
    $params = [
        'MerchantID' => 'LOCAL-MERCHANT', 'AllPayLogisticsID' => 'LOCAL-LGS-1',
        'MerchantTradeNo' => 'LOCAL-ORDER-1', 'LogisticsSubType' => 'UNIMARTC2C',
        'LogisticsStatus' => 'unknown' === \V087\State::$scenario ? '999999' : '3003',
        'LogisticsStatusName' => 'Offline delivered', 'BookingNote' => 'BOOK-001',
        'CVSPaymentNo' => 'CVS-001', 'CVSValidationNo' => 'VAL-001',
    ];
    // Each request is signed from its own exact bytes. The parent may replay an
    // earlier request after a different notification without replacing DB state.
    $request_state = \V087\State::read();
    $params = array_merge($params, $request_state['requests'][\V087\State::$worker] ?? []);
    foreach ($request_state['request_unset'][\V087\State::$worker] ?? [] as $field) { unset($params[$field]); }
    $params['CheckMacValue'] = \YangSheep\YSCartEcpay\Support\CheckMacValue::generate($params, 'fixture-logistics-key', 'fixture-logistics-iv', 'md5');
    if ('invalid-signature' === \V087\State::$scenario) { $params['CheckMacValue'] = 'NOT-A-VALID-CMV'; }
    (new \YangSheep\YSCartEcpay\Api\EcpayLogisticsController())->notify(new WP_REST_Request($params));
    echo 'CONTROLLER_DID_NOT_EXIT';
    exit(97);
}
