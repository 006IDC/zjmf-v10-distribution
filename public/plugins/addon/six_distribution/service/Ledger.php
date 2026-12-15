<?php

namespace addon\six_distribution\service;

use think\facade\Db;

final class Ledger
{
    private const STATEMENT_BATCH = 100;
    private const REFUND_FIELDS = 'id,order_id,client_id,host_id,refund_type,status,amount,refund_credit,refund_gateway,create_time';

    private const EXCLUDED = ['excluded_discount', 'excluded_referral'];

    public static function hasOwner(array $order): bool
    {
        $owner = Storage::table('owner')->where('client_id', $order['client_id'])->find();
        return $owner && (int) $owner['assigned_at'] <= (int) $order['pay_time']
            && self::activeStaff((int) $owner['staff_id']);
    }

    private static function activeStaff(int $id): bool
    {
        return Storage::table('staff')->where('id', $id)->where('enabled', 1)->value('id')
            && Db::name('admin')->where('id', $id)->where('status', 1)->value('id');
    }

    private static function exclusion(array $order, array $lines): string
    {
        $rules = Staff::stacking((int) $order['pay_time']);
        $event = ['order_id' => (int) $order['id']];
        if ($rules['exclude_discounted']) {
            foreach ($lines as $line) {
                if (Money::cents($line['amount']) < 0) return 'excluded_discount';
            }
            if ($order['type'] === 'renew' && in_array(true, (array) hook('six_grade_discount_at_payment', $event), true)) {
                return 'excluded_discount';
            }
        }
        if ($rules['exclude_other_owner'] && in_array(true, (array) hook('six_referral_owner_at_payment', $event), true)) {
            return 'excluded_referral';
        }
        return '';
    }

    public static function capture(int $orderId): void
    {
        if ($orderId < 1) {
            return;
        }

        Db::transaction(static function () use ($orderId) {
            $order = Db::name('order')->where('id', $orderId)->where('status', 'Paid')->where('pay_time', '>', 0)
                ->field('id,client_id,amount,type,pay_time')->find();
            if (!$order || in_array($order['type'], ['recharge', 'on_demand'], true)) {
                return;
            }

            $clientId = (int) $order['client_id'];
            // Ownership writes lock the same row, so a retry cannot retarget a frozen order.
            $owner = Storage::table('owner')->where('client_id', $clientId)->lock(true)->find();
            if (!$owner || (int) $owner['assigned_at'] > (int) $order['pay_time']
                || Storage::table('order_snapshot')->where('order_id', $orderId)->find()) {
                return;
            }
            $staffId = (int) $owner['staff_id'];
            if (!self::activeStaff($staffId)) {
                return;
            }

            $lines = Db::name('order_item')->where('order_id', $orderId)->order('id')
                ->field('id,client_id,host_id,product_id,type,amount')->select()->toArray();
            $products = array_filter(array_unique(array_map('intval', array_column($lines, 'product_id'))));
            $rates = $products ? Storage::table('rate')->whereIn('product_id', $products)->where('basis_points', '>', 0)
                ->column('basis_points', 'product_id') : [];
            if ($products) {
                foreach (Storage::table('rate_policy')->whereIn('product_id', $products)->select()->toArray() as $policy) {
                    $rates[(int) $policy['product_id']] = $policy;
                }
            }
            if (Money::cents($order['amount']) <= 0) {
                return;
            }

            $amount = Money::cents($order['amount']);
            $repeat = [];
            $hostIds = array_values(array_unique(array_filter(array_map('intval', array_column($lines, 'host_id')))));
            $hosts = $hostIds ? Db::name('host')->whereIn('id', $hostIds)
                ->field('id,client_id,product_id,billing_cycle_name,billing_cycle_time')->select()->toArray() : [];
            $hosts = array_column($hosts, null, 'id');
            $durations = [];
            foreach ($lines as $line) {
                $host = $hosts[(int) $line['host_id']] ?? null;
                if ($host && (int) $host['client_id'] === $clientId
                    && (int) $host['product_id'] === (int) $line['product_id']) {
                    $durations[(int) $line['host_id']] = ['name' => trim((string) $host['billing_cycle_name']),
                        'seconds' => max(0, (int) $host['billing_cycle_time'])];
                }
            }
            $cycleRules = [];
            if ($products) {
                try {
                    $cycles = Storage::table('cycle_policy')->whereIn('product_id', $products)->select()->toArray();
                } catch (\Throwable $e) {
                    // The first public build only had product-level rules.
                    if (strpos($e->getMessage(), '42S02') === false || strpos($e->getMessage(), 'cycle_policy') === false) throw $e;
                    $cycles = [];
                }
                foreach ($cycles as $cycleRule) {
                    $cycleRules[(int) $cycleRule['product_id']][$cycleRule['cycle_name']][$cycleRule['scene']] = $cycleRule;
                }
            }
            if (!$rates && !$cycleRules) return;
            foreach ($lines as $line) {
                if ($line['type'] === 'host' && (int) $line['product_id'] > 0) {
                    $productId = (int) $line['product_id'];
                    $repeat[$productId] = self::priorPaidPurchase($clientId, $productId, (int) $order['pay_time'], $orderId);
                }
            }
            $items = OrderFacts::snapshot($lines, $rates, $amount, $clientId, (int) $order['pay_time'],
                $repeat, $durations, $cycleRules);
            // Record even a zero result to block replays, manual recovery and refund adjustments.
            $reason = self::exclusion($order, $lines);
            Storage::table('order_snapshot')->insert([
                'order_id' => $orderId, 'staff_id' => $staffId, 'client_id' => $clientId,
                'paid_at' => (int) $order['pay_time'], 'amount_cents' => $amount,
                'items_json' => json_encode($items ?? [], JSON_THROW_ON_ERROR),
                'issue' => $reason !== '' ? $reason : ($items === null ? 'order_lines' : ''),
            ]);
        });
    }

    /** Finance attests missing payment-time owner and rates from an original record. */
    public static function restore(int $actor, int $orderId, int $staffId, array $rates, string $reference): void
    {
        if ($actor < 1 || $orderId < 1 || $staffId < 1 || strlen($reference) < 10 || strlen($reference) > 200
            || !$rates) {
            throw new \DomainException('请提供原付款时归属、比例和可追溯的核对依据。');
        }
        $frozenRates = [];
        foreach ($rates as $product => $basisPoints) {
            if (!is_numeric($product) || (int) $product < 1 || !is_int($basisPoints)
                || $basisPoints < 0 || $basisPoints > 10000) {
                throw new \DomainException('原商品比例格式无效。');
            }
            $frozenRates[(int) $product] = $basisPoints;
        }
        if (!array_filter($frozenRates)) {
            throw new \DomainException('没有可补记的计佣商品。');
        }
        Db::transaction(static function () use ($actor, $orderId, $staffId, $frozenRates, $reference) {
            if (!Db::name('admin')->where('id', $actor)->where('status', 1)->value('id')
                || !Storage::table('staff')->where('id', $staffId)->value('id')) {
                throw new \DomainException('处理人或原销售员工不存在。');
            }
            $order = Db::name('order')->where('id', $orderId)->lock(true)->find();
            if (!$order || !in_array($order['status'], ['Paid', 'Refunded'], true)
                || (int) $order['pay_time'] <= 0 || in_array($order['type'], ['recharge', 'on_demand'], true)) {
                throw new \DomainException('原生订单没有可核的付款事实。');
            }
            $existing = Storage::table('order_snapshot')->where('order_id', $orderId)->lock(true)->find();
            if ($existing) {
                $recovery = Storage::table('recovery')->where('order_id', $orderId)->find();
                if ($existing['issue'] === '' && $recovery && (int) $existing['staff_id'] === $staffId
                    && $recovery['rates_json'] === json_encode($frozenRates, JSON_THROW_ON_ERROR)
                    && $recovery['reference'] === $reference) {
                    return;
                }
                if ($existing['issue'] !== 'order_lines' || $recovery
                    || (int) $existing['staff_id'] !== $staffId
                    || (int) $existing['client_id'] !== (int) $order['client_id']
                    || (int) $existing['paid_at'] !== (int) $order['pay_time']
                    || (int) $existing['amount_cents'] !== Money::cents($order['amount'])
                    || $existing['items_json'] !== '[]') {
                    throw new \DomainException('该订单已有不同的冻结事实或提成记录，不可覆盖。');
                }
            }
            $clientId = (int) $order['client_id'];
            $amount = Money::cents($order['amount']);
            $lines = Db::name('order_item')->where('order_id', $orderId)->order('id')
                ->field('id,client_id,host_id,product_id,type,amount')->select()->toArray();
            $products = [];
            foreach ($lines as $line) {
                if (in_array($line['type'], OrderFacts::PRODUCT_TYPES, true) && (int) $line['product_id'] > 0) {
                    $products[(int) $line['product_id']] = true;
                }
            }
            if (array_diff(array_keys($products), array_keys($frozenRates))
                || array_diff(array_keys($frozenRates), array_keys($products))) {
                throw new \DomainException('请核对订单中每个商品在付款时的提成比例，包括 0%。');
            }
            $items = $amount > 0 ? OrderFacts::snapshot($lines, $frozenRates, $amount, $clientId) : null;
            if ($items === null) {
                throw new \DomainException('原订单金额与订单项无法核实，继续保留待核。');
            }
            $snapshot = [
                'order_id' => $orderId, 'staff_id' => $staffId, 'client_id' => $clientId,
                'paid_at' => (int) $order['pay_time'], 'amount_cents' => $amount,
                'items_json' => json_encode($items, JSON_THROW_ON_ERROR), 'issue' => '',
            ];
            if ($existing) {
                Storage::table('order_snapshot')->where('order_id', $orderId)->update([
                    'items_json' => $snapshot['items_json'], 'issue' => '',
                ]);
            } else {
                Storage::table('order_snapshot')->insert($snapshot);
            }
            Storage::table('recovery')->insert([
                'order_id' => $orderId, 'staff_id' => $staffId,
                'rates_json' => json_encode($frozenRates, JSON_THROW_ON_ERROR),
                'reference' => $reference, 'actor_id' => $actor, 'recovered_at' => time(),
            ]);
        });
    }

    public static function statement(int $staffId, string $month = '', int $page = 1): array
    {
        $earned = 0;
        $holdCount = 0;
        $monthEarned = 0;
        $monthHoldCount = 0;
        $monthOrderCount = 0;
        $recent = [];
        $before = PHP_INT_MAX;
        do {
            $batch = Storage::table('order_snapshot')->where('staff_id', $staffId)
                ->where('order_id', '<', $before)->order('order_id', 'desc')
                ->limit(self::STATEMENT_BATCH)->select()->toArray();
            if (!$batch) {
                break;
            }
            $before = (int) end($batch)['order_id'];
            $orders = Db::name('order')->whereIn('id', array_column($batch, 'order_id'))
                ->field('id,status,client_id,amount,refund_amount')->select()->toArray();
            $orders = array_column($orders, null, 'id');
            $orderRefunds = [];
            foreach (Db::name('refund_record')->whereIn('order_id', array_keys($orders) ?: [0])
                ->order('id')->field(self::REFUND_FIELDS)->select() as $refund) {
                $orderRefunds[$refund['order_id']][] = $refund;
            }

            $hosts = [];
            foreach ($batch as &$row) {
                $row['items'] = json_decode($row['items_json'], true, 512, JSON_THROW_ON_ERROR);
                foreach ($row['items'] as $item) {
                    $hosts[] = $item['host'];
                }
            }
            unset($row);

            $hostRefunds = [];
            if ($hosts) {
                $earliest = min(array_column($batch, 'paid_at'));
                foreach (Db::name('refund_record')->whereIn('host_id', array_unique($hosts))->where('refund_type', 'addon')
                    ->where('create_time', '>=', $earliest)->whereNotIn('status', ['Reject', 'Cancelled'])
                    ->order('id')->field(self::REFUND_FIELDS)->select() as $refund) {
                    $hostRefunds[$refund['host_id']][] = $refund;
                }
            }
            $resolutions = Storage::table('refund_resolution')->whereIn('order_id', array_column($batch, 'order_id'))
                ->select()->toArray();
            $resolutions = array_column($resolutions, null, 'order_id');

            foreach ($batch as $row) {
                $id = (int) $row['order_id'];
                $issue = $row['issue'];
                $related = [];
                if ($issue === '') {
                    foreach ($row['items'] as $item) {
                        foreach ($hostRefunds[$item['host']] ?? [] as $refund) {
                            if ((int) $refund['create_time'] >= (int) $row['paid_at']) {
                                $related[(int) $refund['id']] = $refund;
                            }
                        }
                    }
                }
                ksort($related);
                $current = $issue === '' ? OrderFacts::current($row['items'], $orderRefunds[$id] ?? [],
                    $orders[$id] ?? [], (int) $row['client_id'], (int) $row['amount_cents']) : null;
                if ($related) {
                    $resolution = $resolutions[$id] ?? null;
                    $hash = self::refundFingerprint($row, $orders[$id] ?? [], $orderRefunds[$id] ?? [], $related);
                    $resolved = $resolution && $resolution['refund_hash'] === $hash && $current['issue'] === ''
                        && self::completedHostRefunds($related)
                        && (int) $resolution['commission_cents'] <= $current['cents'];
                    $value = $resolved ? ['cents' => (int) $resolution['commission_cents'], 'issue' => '']
                        : ['cents' => 0, 'issue' => 'host_refund'];
                } else {
                $value = $issue === ''
                    ? $current
                    : ['cents' => 0, 'issue' => $issue];
                }
                if ($value['issue'] === '' && $value['cents'] > 0) {
                    foreach ($row['items'] as $item) {
                        if ((int) ($item['confirm_until'] ?? 0) > time()) {
                            $value = ['cents' => 0, 'issue' => 'confirming'];
                            break;
                        }
                    }
                }
                $held = $value['issue'] !== '' && !in_array($value['issue'], self::EXCLUDED, true);
                $earned += $value['cents'];
                $holdCount += $held ? 1 : 0;
                $inMonth = $month === '' || date('Y-m', (int) $row['paid_at']) === $month;
                if ($inMonth) {
                    $monthEarned += $value['cents'];
                    $monthHoldCount += $held ? 1 : 0;
                    $monthOrderCount++;
                }
                if ($inMonth && $monthOrderCount > ($page - 1) * 30 && count($recent) < 30) {
                    $recent[] = [
                        'order_id' => $id, 'client_id' => (int) $row['client_id'],
                        'cents' => $value['cents'], 'issue' => $value['issue'],
                        'paid_at' => (int) $row['paid_at'],
                        'kind' => implode('、', array_unique(array_column($row['items'], 'kind'))),
                    ];
                }
            }
        } while (count($batch) === self::STATEMENT_BATCH);

        return ['earned' => $earned, 'holds' => $holdCount, 'orders' => $recent,
            'month' => $month, 'month_earned' => $monthEarned,
            'month_holds' => $monthHoldCount, 'month_orders' => $monthOrderCount];
    }

    private static function priorPaidPurchase(int $clientId, int $productId, int $paidAt, int $orderId): bool
    {
        $ids = Db::name('order')->where('client_id', $clientId)->whereIn('status', ['Paid', 'Refunded'])
            ->where('pay_time', '<', $paidAt)->column('id');
        $sameSecond = Db::name('order')->where('client_id', $clientId)->whereIn('status', ['Paid', 'Refunded'])
            ->where('pay_time', $paidAt)->where('id', '<', $orderId)->column('id');
        $ids = array_values(array_unique(array_merge($ids, $sameSecond)));
        if (!$ids) return false;
        return (bool) Db::name('order_item')->whereIn('order_id', $ids)
            ->where('product_id', $productId)->where('type', 'host')->value('id');
    }

    public static function resolveRefund(int $actor, int $orderId, int $commission, string $reference): void
    {
        if ($actor < 1 || $orderId < 1 || $commission < 0 || strlen($reference) < 10 || strlen($reference) > 200) {
            throw new \DomainException('请提供订单、核定提成和退款核对依据。');
        }
        Db::transaction(static function () use ($actor, $orderId, $commission, $reference) {
            if (!Db::name('admin')->where('id', $actor)->where('status', 1)->value('id')) {
                throw new \DomainException('处理人已停用。');
            }
            $row = Storage::table('order_snapshot')->where('order_id', $orderId)->lock(true)->find();
            $order = Db::name('order')->where('id', $orderId)->find();
            if (!$row || !$order || $row['issue'] !== '') {
                throw new \DomainException('该订单没有可核定的原始提成快照。');
            }
            $row['items'] = json_decode($row['items_json'], true, 512, JSON_THROW_ON_ERROR);
            $refunds = Db::name('refund_record')->where('order_id', $orderId)->order('id')
                ->field(self::REFUND_FIELDS)->select()->toArray();
            $related = [];
            foreach ($row['items'] as $item) {
                foreach (Db::name('refund_record')->where('host_id', $item['host'])->where('refund_type', 'addon')
                    ->where('create_time', '>=', (int) $row['paid_at'])->whereNotIn('status', ['Reject', 'Cancelled'])
                    ->order('id')->field(self::REFUND_FIELDS)->select() as $refund) {
                    $related[(int) $refund['id']] = $refund;
                }
            }
            ksort($related);
            $current = OrderFacts::current($row['items'], $refunds, $order,
                (int) $row['client_id'], (int) $row['amount_cents']);
            if (!$related || !self::completedHostRefunds($related) || $current['issue'] !== ''
                || $commission > $current['cents']) {
                throw new \DomainException('退款仍在途、原生账目不一致，或核定提成超出已确认金额。');
            }
            $record = ['refund_hash' => self::refundFingerprint($row, $order, $refunds, $related),
                'commission_cents' => $commission, 'reference' => $reference,
                'actor_id' => $actor, 'resolved_at' => time()];
            $existing = Storage::table('refund_resolution')->where('order_id', $orderId)->find();
            if ($existing) {
                if ($existing['refund_hash'] === $record['refund_hash']
                    && (int) $existing['commission_cents'] === $commission
                    && $existing['reference'] === $reference) {
                    return;
                }
                Storage::table('refund_resolution')->where('order_id', $orderId)->update($record);
            } else {
                Storage::table('refund_resolution')->insert(['order_id' => $orderId] + $record);
            }
        });
    }

    private static function completedHostRefunds(array $refunds): bool
    {
        foreach ($refunds as $refund) {
            if ($refund['status'] !== 'Refunded') {
                return false;
            }
            $amount = Money::cents($refund['refund_credit']) + Money::cents($refund['refund_gateway']);
            $recorded = Money::cents($refund['amount']);
            if ($recorded <= 0 || $amount !== $recorded) {
                return false;
            }
        }
        return true;
    }

    private static function refundFingerprint(array $row, array $order, array $refunds, array $hostRefunds): string
    {
        return hash('sha256', json_encode([$row['items_json'], $row['paid_at'],
            $order['status'] ?? '', $order['amount'] ?? '', $order['refund_amount'] ?? '',
            $refunds, array_values($hostRefunds)], JSON_THROW_ON_ERROR));
    }
}
