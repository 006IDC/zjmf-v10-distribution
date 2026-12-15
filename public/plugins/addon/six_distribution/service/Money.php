<?php

namespace addon\six_distribution\service;

final class Money
{
    public static function cents($amount): int
    {
        if ((!is_scalar($amount)) || !preg_match('/^(-?)([0-9]{1,12})(?:\.([0-9]{1,2}))?$/D', (string) $amount, $matches)) {
            throw new \InvalidArgumentException('金额最多支持 12 位整数与 2 位小数。');
        }
        $cents = (int) $matches[2] * 100 + (int) str_pad($matches[3] ?? '', 2, '0');
        return $matches[1] === '-' ? -$cents : $cents;
    }

    public static function split(int $amount, array $weights): ?array
    {
        $total = array_sum($weights);
        if ($amount < 0 || $amount > $total || min($weights ?: [0]) < 0) {
            return null;
        }
        if ($amount === 0) {
            return array_fill_keys(array_keys($weights), 0);
        }

        $slices = [];
        $remainders = [];
        foreach ($weights as $id => $weight) {
            $product = bcmul((string) $amount, (string) $weight, 0);
            $slices[$id] = (int) bcdiv($product, (string) $total, 0);
            $remainders[$id] = (int) bcmod($product, (string) $total, 0);
        }
        $ids = array_keys($weights);
        usort($ids, static function ($a, $b) use ($remainders) {
            return ($remainders[$b] <=> $remainders[$a]) ?: ($a <=> $b);
        });
        foreach (array_slice($ids, 0, $amount - array_sum($slices)) as $id) {
            ++$slices[$id];
        }
        return $slices;
    }

    public static function commission(int $cents, int $basisPoints): int
    {
        if ($cents < 0 || $basisPoints < 0 || $basisPoints > 10000) {
            throw new \InvalidArgumentException('提成计费基数或费率无效。');
        }
        $numerator = bcadd(bcmul((string) $cents, (string) $basisPoints, 0), '5000', 0);
        return (int) bcdiv($numerator, '10000', 0);
    }
}
