<?php

namespace addon\six_distribution\service;

use think\facade\Db;

final class Payouts
{
    public static function reserved(int $staffId): int
    {
        return (int) Storage::table('withdrawal')->where('staff_id', $staffId)
            ->whereIn('state', ['pending', 'approved', 'paid'])->sum('amount_cents');
    }

    public static function request(int $staffId, int $amount, string $account, string $requestKey): int
    {
        if ($amount <= 0 || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $account) || !preg_match('/^[0-9a-f]{32}$/D', $requestKey)) {
            throw new \DomainException('请填写有效金额和线下收款档案编号。');
        }

        return Db::transaction(static function () use ($staffId, $amount, $account, $requestKey): int {
            $staff = Storage::table('staff')->where('id', $staffId)->lock(true)->find();
            if (!$staff || (int) $staff['enabled'] !== 1) {
                throw new \DomainException('销售员工账号尚未启用。');
            }
            $existing = Storage::table('withdrawal')->where('staff_id', $staffId)->where('request_key', $requestKey)->find();
            if ($existing) {
                if ($existing['state'] !== 'pending') {
                    $messages = [
                        'rejected' => '原提现申请已驳回，未生成新申请。核对记录后可重新提交。',
                        'approved' => '原提现申请已批准，未生成新申请，请核对提现记录。',
                        'paid' => '原提现申请已打款，未生成新申请，请核对提现记录。',
                    ];
                    throw new \DomainException($messages[$existing['state']] ?? '原提现申请已处理，请核对提现记录。', 409);
                }
                if ((int) $existing['amount_cents'] !== $amount || $existing['account'] !== $account) {
                    throw new \DomainException('申请内容已变化，请刷新并检查已有记录。');
                }
                return (int) $existing['id'];
            }

            self::requireFunds($staffId, $amount);
            $now = time();
            return (int) Storage::table('withdrawal')->insertGetId([
                'staff_id' => $staffId, 'request_key' => $requestKey, 'amount_cents' => $amount,
                'account' => $account, 'state' => 'pending', 'requested_at' => $now, 'updated_at' => $now,
            ]);
        });
    }

    public static function review(int $actor, int $id, string $next, string $reference): void
    {
        if (!in_array($next, ['approved', 'rejected', 'paid'], true)
            || ($next === 'paid' && ($reference === '' || strlen($reference) > 120))) {
            throw new \DomainException('请提交有效状态和打款凭证。');
        }
        $staffId = (int) Storage::table('withdrawal')->where('id', $id)->value('staff_id');
        if ($staffId < 1 || $staffId === $actor) {
            throw new \DomainException('申请不可处理，请由其他有权限的管理员审核。');
        }

        Db::transaction(static function () use ($actor, $id, $next, $reference, $staffId) {
            if (!Storage::table('staff')->where('id', $staffId)->lock(true)->find()) {
                throw new \DomainException('未找到该申请所属员工。');
            }
            $row = Storage::table('withdrawal')->where('id', $id)->lock(true)->find();
            if (!$row || (int) $row['staff_id'] !== $staffId) {
                throw new \DomainException('申请已变化，请刷新。');
            }
            if ($row['state'] === $next && ($next !== 'paid' || $row['reference'] === $reference)) {
                return;
            }
            if (!self::validTransition($row['state'], $next)) {
                throw new \DomainException('申请状态已变化，请刷新。');
            }

            $changes = ['state' => $next, 'updated_at' => time()];
            if ($next === 'approved') {
                self::requireFunds($staffId, 0);
                $changes['reviewer_id'] = $actor;
            } elseif ($next === 'paid') {
                // Record an external event even if a refund has since created a deficit.
                $changes += ['reference' => $reference, 'paid_by' => $actor];
            } else {
                $changes['reviewer_id'] = $actor;
            }

            Storage::table('withdrawal')->where('id', $id)->update($changes);
        });
    }

    public static function validTransition(string $from, string $to): bool
    {
        return in_array($to, ['approved', 'rejected'], true) && $from === 'pending'
            || in_array($to, ['paid', 'rejected'], true) && $from === 'approved';
    }

    private static function requireFunds(int $staffId, int $amount): void
    {
        $ledger = Ledger::statement($staffId);
        if ($ledger['earned'] - self::reserved($staffId) < $amount) {
            throw new \DomainException('可提现佣金不足，请重新核对收益与退款。');
        }
    }

    /** Pending and completed withdrawals have independent page numbers. */
    public static function listing(array $filters): array
    {
        ['employeeId' => $employeeId, 'reviewState' => $reviewState, 'page' => $page, 'closedPage' => $closedPage] = $filters;
        $openQuery = Storage::table('withdrawal')->where('state', $reviewState);
        $total = (int) $openQuery->count();
        $pages = max(1, (int) ceil($total / 50));
        $page = min($page, $pages);
        $closedQuery = Storage::table('withdrawal')->whereIn('state', ['rejected', 'paid']);
        $closedTotal = (int) $closedQuery->count();
        $closedPages = max(1, (int) ceil($closedTotal / 50));
        $closedPage = min($closedPage, $closedPages);
        $balance = null;
        if ($employeeId > 0 && Storage::table('staff')->where('id', $employeeId)->value('id')) {
            $ledger = Ledger::statement($employeeId);
            $balance = [
                'employee' => $employeeId, 'holds' => $ledger['holds'],
                'earned' => (string) $ledger['earned'],
                'available' => (string) ($ledger['earned'] - Payouts::reserved($employeeId)),
            ];
        }
        return [
            'balance' => $balance,
            'state' => $reviewState, 'page' => $page, 'pages' => $pages, 'total' => $total,
            'open' => Storage::table('withdrawal')->where('state', $reviewState)
                ->field('id,staff_id,amount_cents,account,state')->order('id')
                ->limit(($page - 1) * 50, 50)->select()->toArray(),
            'closed' => Storage::table('withdrawal')->whereIn('state', ['rejected', 'paid'])
                ->field('id,staff_id,amount_cents,state,reference')->order('id', 'desc')
                ->limit(($closedPage - 1) * 50, 50)->select()->toArray(),
            'closed_page' => $closedPage, 'closed_pages' => $closedPages, 'closed_total' => $closedTotal,
        ];
    }
}
