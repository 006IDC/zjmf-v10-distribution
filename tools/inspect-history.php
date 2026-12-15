<?php
/** Read-only candidate list for a known enabled interval; never reconstruct old commission. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "CLI and PDO MySQL are required.\n");
    exit(2);
}
$options = getopt('', ['from:', 'to::']);
$from = $options['from'] ?? '';
$to = $options['to'] ?? (string) time();
if (!ctype_digit((string) $from) || (int) $from < 1 || !ctype_digit((string) $to) || (int) $to < (int) $from) {
    fwrite(STDERR, "Usage: php tools/inspect-history.php --from=ENABLED_EPOCH [--to=END_EPOCH]\n");
    exit(2);
}
$socket = getenv('V10_AUDIT_MYSQL_SOCKET') ?: '';
$database = getenv('V10_AUDIT_MYSQL_DATABASE') ?: '';
$prefix = getenv('V10_AUDIT_MYSQL_PREFIX') ?: 'idcsmart_';
$user = getenv('V10_AUDIT_MYSQL_USER') ?: '';
$password = getenv('V10_AUDIT_MYSQL_PASSWORD') ?: '';
if (!preg_match('~^/[A-Za-z0-9_./-]+$~D', $socket)
    || !file_exists($socket) || filetype($socket) !== 'socket' || !preg_match('/^[A-Za-z0-9_]+$/D', $database)
    || !preg_match('/^[A-Za-z0-9_]*$/D', $prefix) || $user === '') {
    fwrite(STDERR, "Set a local Unix socket, database, table prefix and read-only DB user in V10_AUDIT_MYSQL_* environment variables.\n");
    exit(2);
}
try {
    $pdo = new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $database . ';charset=utf8mb4', $user, $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->exec('START TRANSACTION READ ONLY');
} catch (Throwable $error) {
    fwrite(STDERR, 'Read-only database connection failed: ' . get_class($error) . "\n");
    exit(1);
}
try {
    $exists = static function (string $name) use ($pdo, $database, $prefix): bool {
        static $cache = [];
        if (array_key_exists($name, $cache)) { return $cache[$name]; }
        $query = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ?');
        $query->execute([$database, $prefix . $name]);
        return $cache[$name] = (bool) $query->fetchColumn();
    };
    $cents = static function ($value): ?int {
        if (!preg_match('/^([0-9]+)(?:\.([0-9]{1,2}))?$/D', (string) $value, $parts)) { return null; }
        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    };
    $table = static function (string $name) use ($prefix): string { return '`' . $prefix . $name . '`'; };
    $required = ['order', 'addon_six_distribution_basic_order_snapshot'];
    $missing = array_values(array_filter($required, static function (string $name) use ($exists): bool { return !$exists($name); }));
    $report = ['scope' => 'known_enabled_interval_only', 'from_epoch' => (int) $from, 'to_epoch' => (int) $to,
        'read_only' => true, 'skipped_missing_tables' => $missing, 'findings' => []];
    $record = static function (string $reason, int $id) use (&$report): void {
        if (!isset($report['findings'][$reason])) { $report['findings'][$reason] = ['count' => 0, 'order_ids' => []]; }
        ++$report['findings'][$reason]['count'];
        if (count($report['findings'][$reason]['order_ids']) < 100) {
            $report['findings'][$reason]['order_ids'][] = $id;
        }
    };
    if (!$missing) {
        $snapshots = $table('addon_six_distribution_basic_order_snapshot');
        $orders = $table('order');
        $cursor = 0;
        do {
            $query = $pdo->prepare("SELECT s.order_id,s.staff_id,s.client_id,s.paid_at,s.amount_cents,s.issue,s.items_json,
                o.id AS native_id,o.client_id AS native_client_id,o.status,o.amount,o.refund_amount
                FROM {$snapshots} s LEFT JOIN {$orders} o ON o.id=s.order_id
                WHERE s.order_id>? AND s.paid_at BETWEEN ? AND ? ORDER BY s.order_id LIMIT 500");
            $query->execute([$cursor, (int) $from, (int) $to]);
            $rows = $query->fetchAll();
            foreach ($rows as $row) {
                $id = (int) $row['order_id'];
                $cursor = $id;
                if ($row['issue'] !== '') { $record('frozen_snapshot_issue_' . $row['issue'], $id); }
                if ($row['native_id'] === null || !in_array($row['status'], ['Paid', 'Refunded'], true)
                    || (int) $row['native_client_id'] !== (int) $row['client_id']
                    || $cents($row['amount']) !== (int) $row['amount_cents']) {
                    $record('native_order_changed_candidate', $id);
                }
                if ($exists('refund_record')) {
                    $refunds = $table('refund_record');
                    $query = $pdo->prepare("SELECT status,amount,refund_credit,refund_gateway FROM {$refunds}
                        WHERE order_id=? AND refund_type<>'addon' AND status NOT IN ('Reject','Cancelled')");
                    $query->execute([$id]);
                    foreach ($query->fetchAll() as $refund) {
                        if ($refund['status'] !== 'Refunded') { $record('order_refund_pending', $id); break; }
                        $amount = $cents($refund['amount']);
                        $credit = $cents($refund['refund_credit']);
                        $gateway = $cents($refund['refund_gateway']);
                        if ($amount === null || $amount <= 0 || $credit === null || $gateway === null
                            || $credit + $gateway !== $amount) {
                            $record('order_refund_amount_unreconciled', $id); break;
                        }
                    }
                    $items = json_decode((string) $row['items_json'], true);
                    $hosts = [];
                    foreach (is_array($items) ? $items : [] as $item) {
                        if ((int) ($item['host'] ?? 0) > 0) { $hosts[(int) $item['host']] = true; }
                    }
                    if ($hosts) {
                        $holders = implode(',', array_fill(0, count($hosts), '?'));
                        $query = $pdo->prepare("SELECT id,status FROM {$refunds} WHERE refund_type='addon'
                            AND status NOT IN ('Reject','Cancelled') AND create_time>=? AND host_id IN ({$holders}) LIMIT 1");
                        $query->execute(array_merge([(int) $row['paid_at']], array_keys($hosts)));
                        if ($query->fetch()) {
                            if ($exists('addon_six_distribution_basic_refund_resolution')) {
                                $query = $pdo->prepare('SELECT 1 FROM ' . $table('addon_six_distribution_basic_refund_resolution')
                                    . ' WHERE order_id=?');
                                $query->execute([$id]);
                                $record($query->fetchColumn() ? 'product_refund_resolution_needs_readback'
                                    : 'product_refund_without_resolution', $id);
                            } else {
                                $record('product_refund_review_no_resolution_table', $id);
                            }
                        }
                    }
                }
            }
        } while (count($rows) === 500);
        $query = $pdo->prepare("SELECT o.id FROM {$orders} o LEFT JOIN {$snapshots} s ON s.order_id=o.id
            WHERE o.id>? AND o.pay_time BETWEEN ? AND ? AND o.status IN ('Paid','Refunded')
            AND o.type NOT IN ('recharge','on_demand') AND o.amount>0 AND s.order_id IS NULL ORDER BY o.id LIMIT 500");
        $cursor = 0;
        do {
            $query->execute([$cursor, (int) $from, (int) $to]);
            $ids = $query->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) { $cursor = (int) $id; $record('paid_without_snapshot_candidate_not_proven_commissionable', $cursor); }
        } while (count($ids) === 500);
        foreach (['refund_record', 'addon_six_distribution_basic_refund_resolution'] as $name) {
            if (!$exists($name)) { $report['skipped_missing_tables'][] = $name; }
        }
    }
    $pdo->exec('ROLLBACK');
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    $pdo->exec('ROLLBACK');
    fwrite(STDERR, 'History inspection failed: ' . get_class($error) . "\n");
    exit(1);
}
