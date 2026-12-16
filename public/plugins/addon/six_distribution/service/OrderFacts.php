<?php

namespace addon\six_distribution\service;

final class OrderFacts
{
    public const PRODUCT_TYPES = ['host', 'renew', 'upgrade'];

    public static function snapshot(array $lines, array $rates, int $orderAmount, int $clientId,
        int $paidAt = 0, array $repeatByProduct = [], array $durations = [], array $cycleRules = []): ?array
    {
        $items = [];
        $reductions = [];
        foreach ($lines as $line) {
            $value = Money::cents($line['amount']);
            $isProduct = in_array($line['type'], self::PRODUCT_TYPES, true);
            $host = (int) $line['host_id'];
            $product = (int) $line['product_id'];
            if ((int) $line['client_id'] !== 0 && (int) $line['client_id'] !== $clientId) {
                return null;
            }
            if ($isProduct && $host > 0 && $product > 0 && $value >= 0) {
                $rule = $rates[$product] ?? 0;
                $kind = $line['type'] === 'host'
                    ? (empty($repeatByProduct[$product]) ? 'first' : 'repeat') : $line['type'];
                $cycle = $durations[$host] ?? [];
                $cycleName = trim((string) ($cycle['name'] ?? ''));
                $cycleSeconds = (int) ($cycle['seconds'] ?? 0);
                $cycleRule = $cycleName !== '' ? ($cycleRules[$product][$cycleName][$kind] ?? null) : null;
                if (!$cycleRule || !(int) $cycleRule['enabled']) $cycleRule = null;
                $items[(int) $line['id']] = [
                    'host' => $host, 'product' => $product, 'net' => $value,
                    'rate' => $cycleRule ? (int) $cycleRule['basis_points']
                        : (is_array($rule) ? (int) ($rule[$kind . '_bp'] ?? 0) : (int) $rule),
                    'kind' => $kind,
                    'cycle_name' => $cycleName,
                    'cycle_seconds' => $cycleSeconds,
                    'reward_cents' => $cycleRule ? (int) $cycleRule['reward_cents'] : 0,
                    'confirm_until' => $paidAt && is_array($rule)
                        ? $paidAt + (int) ($rule['confirm_days'] ?? 0) * 86400 : 0,
                ];
            } elseif ($value < 0 && !$isProduct) {
                $reductions[] = ['id' => (int) $line['id'], 'host' => $host, 'product' => $product, 'amount' => -$value];
            } elseif ($value !== 0) {
                return null;
            }
        }

        usort($reductions, static function (array $a, array $b): int {
            return (($b['host'] > 0) <=> ($a['host'] > 0))
                ?: (($b['product'] > 0) <=> ($a['product'] > 0))
                ?: ($a['id'] <=> $b['id']);
        });
        foreach ($reductions as $reduction) {
            $weights = self::weights($items, $reduction['host'], $reduction['product']);
            $slices = Money::split($reduction['amount'], $weights);
            if ($slices === null) {
                return null;
            }
            foreach ($slices as $id => $slice) {
                $items[$id]['net'] -= $slice;
            }
        }
        foreach ($items as &$item) {
            $item['reward_base'] = $item['net'];
            $item['reward_cents'] = $item['net'] > 0 ? min($item['reward_cents'], $item['net']) : 0;
        }
        unset($item);
        return $orderAmount === array_sum(array_column($items, 'net')) ? $items : null;
    }

    public static function current(array $items, array $refunds, array $order, int $clientId, int $captured): array
    {
        if (!in_array($order['status'] ?? '', ['Paid', 'Refunded'], true)
            || (int) ($order['client_id'] ?? 0) !== $clientId
            || Money::cents($order['amount'] ?? '0') !== $captured) {
            return ['cents' => 0, 'issue' => 'order_changed'];
        }

        $totalRefund = 0;
        foreach ($refunds as $refund) {
            if (in_array($refund['status'], ['Reject', 'Cancelled'], true)) {
                continue;
            }
            if ($refund['status'] !== 'Refunded') {
                return ['cents' => 0, 'issue' => 'refund_pending'];
            }
            if ($refund['refund_type'] === 'addon' || (int) $refund['client_id'] !== $clientId) {
                return ['cents' => 0, 'issue' => 'refund_scope'];
            }
            $amount = Money::cents($refund['refund_credit']) + Money::cents($refund['refund_gateway']);
            if ($amount !== Money::cents($refund['amount'])) {
                return ['cents' => 0, 'issue' => 'refund_total'];
            }
            $slices = Money::split($amount, self::weights($items, (int) $refund['host_id'], 0));
            if ($slices === null) {
                return ['cents' => 0, 'issue' => 'refund_scope'];
            }
            foreach ($slices as $id => $slice) {
                $items[$id]['net'] -= $slice;
            }
            $totalRefund += $amount;
        }

        if (Money::cents($order['refund_amount']) !== $totalRefund
            || ($order['status'] === 'Refunded' && $totalRefund === 0)) {
            return ['cents' => 0, 'issue' => 'refund_total'];
        }

        $commission = 0;
        foreach ($items as $item) {
            $commission += Money::commission($item['net'], $item['rate']);
            $base = (int) ($item['reward_base'] ?? 0);
            $reward = (int) ($item['reward_cents'] ?? 0);
            if ($base > 0 && $reward > 0 && $item['net'] > 0) {
                $commission += (int) bcdiv(bcmul((string) $reward, (string) $item['net'], 0), (string) $base, 0);
            }
        }
        return ['cents' => $commission, 'issue' => ''];
    }

    private static function weights(array $items, int $host, int $product): array
    {
        $weights = [];
        foreach ($items as $id => $item) {
            if (($host === 0 || $host === $item['host']) && ($product === 0 || $product === $item['product'])) {
                $weights[$id] = $item['net'];
            }
        }
        return $weights;
    }
}
