<?php

namespace addon\six_distribution\service;

use addon\six_distribution\SixDistribution;
use think\facade\Db;

final class Staff
{
    public static function cycleOptions(int $productId): array
    {
        if (!Db::name('product')->where('id', $productId)->value('id')) return [];
        $rows = Db::name('host')->where('product_id', $productId)->where('billing_cycle_time', '>', 0)
            ->field('billing_cycle_time,billing_cycle_name')->order('id', 'desc')->limit(100)->select()->toArray();
        $options = [];
        foreach ($rows as $row) {
            $seconds = (int) $row['billing_cycle_time'];
            $name = trim((string) $row['billing_cycle_name']);
            if ($name !== '' && !isset($options[$name])) {
                $options[$name] = ['seconds' => $seconds, 'name' => $name];
            }
        }
        return array_slice(array_values($options), 0, 30);
    }

    public static function lookup(string $type, string $keyword): array
    {
        $config = [
            'staff' => ['table' => 'admin', 'label' => 'name', 'status' => true],
            'client' => ['table' => 'client', 'label' => 'username', 'status' => false],
            'product' => ['table' => 'product', 'label' => 'name', 'status' => false],
        ][$type];
        $query = Db::name($config['table'])->field('id,' . $config['label']);
        if ($config['status']) $query->where('status', 1)->where('id', '>', 1);
        if ($keyword !== '') {
            if (ctype_digit($keyword)) {
                $query->where('id', (int) $keyword);
            } else {
                $literal = str_replace(['%', '_', '\\'], '', $keyword);
                if ($literal === '') return [];
                $query->whereLike($config['label'], '%' . $literal . '%');
            }
        }
        $rows = $query->order('id', 'desc')->limit(30)->select()->toArray();
        if ($type === 'client') {
            $rows = array_values(array_filter($rows, static fn(array $row): bool => self::clientAllowed((int) $row['id'])));
        }
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'], 'name' => (string) $row[$config['label']],
        ], $rows);
    }

    public static function assignMany(array $clientIds, int $staffId): void
    {
        $ids = array_values(array_unique($clientIds));
        if (!$ids || count($ids) > 100 || count($ids) !== count($clientIds) || min($ids) < 1) {
            throw new \DomainException('每次请选择 1 至 100 位不同的客户。');
        }
        Db::transaction(static function () use ($ids, $staffId): void {
            if ($staffId > 0 && (!Storage::table('staff')->where('id', $staffId)->where('enabled', 1)->value('id')
                || !Db::name('admin')->where('id', $staffId)->where('status', 1)->value('id'))) {
                throw new \DomainException('请选择已启用的销售员工。');
            }
            $found = Db::name('client')->whereIn('id', $ids)->lock(true)->column('id');
            if (count($found) !== count($ids)) throw new \DomainException('选择的客户已变化，请重新搜索。');
            foreach ($ids as $clientId) {
                if (!self::clientAllowed($clientId)) throw new \DomainException('当前账号无权分配所选客户。');
            }
            foreach ($ids as $clientId) {
                $prior = Storage::table('owner')->where('client_id', $clientId)->lock(true)->find();
                if ($staffId === 0) {
                    if ($prior) Storage::table('owner')->where('client_id', $clientId)->delete();
                } elseif (!$prior) {
                    Storage::table('owner')->insert(['client_id' => $clientId, 'staff_id' => $staffId, 'assigned_at' => time()]);
                } elseif ((int) $prior['staff_id'] !== $staffId) {
                    Storage::table('owner')->where('client_id', $clientId)->update(['staff_id' => $staffId, 'assigned_at' => time()]);
                }
            }
        });
    }

    public static function setStatus(int $id, bool $enabled): void
    {
        if ($id < 2) {
            throw new \DomainException('请选择有效的非主管理员账号。');
        }

        Db::transaction(static function () use ($id, $enabled) {
            $account = Db::name('admin')->where('id', $id)->lock(true)->field('id,status')->find();
            if (!$account || ($enabled && (int) $account['status'] !== 1)) {
                throw new \DomainException('启用销售前，请先启用 V10 管理员账号。');
            }

            $row = Storage::table('staff')->where('id', $id)->lock(true)->find();
            if ($row) {
                Storage::table('staff')->where('id', $id)->update(['enabled' => (int) $enabled]);
            } elseif ($enabled) {
                Storage::table('staff')->insert(['id' => $id, 'enabled' => 1, 'invite_code' => bin2hex(random_bytes(16))]);
            }
        });
    }

    public static function assign(int $clientId, int $staffId): void
    {
        if (!self::clientAllowed($clientId)) throw new \DomainException('当前账号无权分配该客户。');
        Db::transaction(static function () use ($clientId, $staffId) {
            $client = Db::name('client')->where('id', $clientId)->lock(true)->value('id');
            if (!$client) {
                throw new \DomainException('客户不存在。');
            }
            $previous = Storage::table('owner')->where('client_id', $clientId)->lock(true)->find();
            if ($staffId === 0) {
                Storage::table('owner')->where('client_id', $clientId)->delete();
                return;
            }
            if (!Storage::table('staff')->where('id', $staffId)->where('enabled', 1)->value('id')
                || !Db::name('admin')->where('id', $staffId)->where('status', 1)->value('id')) {
                throw new \DomainException('请选择已启用的销售员工。');
            }

            $changes = ['staff_id' => $staffId, 'assigned_at' => time()];
            if (!$previous) {
                Storage::table('owner')->insert($changes + ['client_id' => $clientId]);
            } elseif ((int) $previous['staff_id'] !== $staffId) {
                Storage::table('owner')->where('client_id', $clientId)->update($changes);
            }
        });
    }

    public static function rate(int $productId, int $basisPoints): void
    {
        if ($basisPoints < 0 || $basisPoints > 10000) {
            throw new \DomainException('提成比例须在 0% 至 100% 之间。');
        }
        Db::transaction(static function () use ($productId, $basisPoints) {
            if (!Db::name('product')->where('id', $productId)->lock(true)->value('id')) {
                throw new \DomainException('商品不存在。');
            }
            $rate = Storage::table('rate')->where('product_id', $productId)->lock(true)->find();
            if ($rate) {
                Storage::table('rate')->where('product_id', $productId)->update(['basis_points' => $basisPoints]);
            } else {
                Storage::table('rate')->insert(['product_id' => $productId, 'basis_points' => $basisPoints]);
            }
        });
    }

    public static function policy(int $productId, array $percent, int $confirmDays): void
    {
        if ($confirmDays < 0 || $confirmDays > 365) throw new \DomainException('确认期须在 0 至 365 天之间。');
        $record = ['product_id' => $productId, 'confirm_days' => $confirmDays];
        foreach (['first', 'repeat', 'renew', 'upgrade'] as $kind) {
            $value = $percent[$kind] ?? null;
            if (!is_string($value) || !preg_match('/^[0-9]{1,3}(?:\.[0-9]{1,2})?$/D', $value)) {
                throw new \DomainException('请填写四种订单场景的提成比例。');
            }
            $basisPoints = Money::cents($value);
            if ($basisPoints > 10000) throw new \DomainException('提成比例不可超过 100%。');
            $record[$kind . '_bp'] = $basisPoints;
        }
        Db::transaction(static function () use ($productId, $record): void {
            if (!Db::name('product')->where('id', $productId)->lock(true)->value('id')) {
                throw new \DomainException('商品不存在。');
            }
            if (Storage::table('rate_policy')->where('product_id', $productId)->lock(true)->value('product_id')) {
                Storage::table('rate_policy')->where('product_id', $productId)->update($record);
            } else {
                Storage::table('rate_policy')->insert($record);
            }
        });
    }

    public static function cyclePolicy(int $productId, string $cycleName, string $scene, string $percent,
        string $reward, bool $enabled): void
    {
        $cycleName = trim($cycleName);
        if ($cycleName === '' || mb_strlen($cycleName) > 120
            || !in_array($scene, ['first', 'repeat', 'renew', 'upgrade'], true)
            || !preg_match('/^[0-9]{1,3}(?:\.[0-9]{1,2})?$/D', $percent)) {
            throw new \DomainException('请选择商品、有效计费周期和订单场景。');
        }
        $basisPoints = Money::cents($percent);
        $rewardCents = Money::cents($reward);
        if ($basisPoints > 10000 || $rewardCents < 0 || $rewardCents > 1000000) {
            throw new \DomainException('比例须在 0% 至 100%，每订单项奖励不超过 10000 元。');
        }
        Db::transaction(static function () use ($productId, $cycleName, $scene, $basisPoints, $rewardCents, $enabled): void {
            if (!Db::name('product')->where('id', $productId)->lock(true)->value('id')) {
                throw new \DomainException('商品不存在。');
            }
            $key = ['product_id' => $productId, 'cycle_name' => $cycleName, 'scene' => $scene];
            $record = ['basis_points' => $basisPoints, 'reward_cents' => $rewardCents, 'enabled' => (int) $enabled];
            if (Storage::table('cycle_policy')->where($key)->lock(true)->value('product_id')) {
                Storage::table('cycle_policy')->where($key)->update($record);
            } else {
                Storage::table('cycle_policy')->insert($key + $record);
            }
        });
    }

    public static function personal(int $id, string $month = '', int $page = 1): ?array
    {
        $staff = Storage::table('staff')->where('id', $id)->where('enabled', 1)->find();
        $personal = null;
        if ($staff) {
            $statement = Ledger::statement($id, $month, $page);
            $statement['available'] = (string) ($statement['earned'] - Payouts::reserved($id));
            $statement['earned'] = (string) $statement['earned'];
            $personal = [
                'staff_id' => $id,
                'invite' => '/six-distribution/invite/' . $staff['invite_code'],
                'customers' => Storage::table('owner')->where('staff_id', $id)->order('client_id', 'desc')
                    ->column('client_id'),
                'statement' => $statement,
                'requests' => Storage::table('withdrawal')->where('staff_id', $id)->order('id', 'desc')
                    ->field('id,amount_cents,state,reference')->limit(30)->select()->toArray(),
            ];
        }
        return $personal;
    }

    // Only inspect V10's active add-ons and registered events. Never open another add-on's tables.
    public static function referralAvailable(): bool
    {
        $peer = 'SixRecommend';
        $event = 'six_referral_owner_at_payment';
        $active = Db::name('plugin')->where('module', 'addon')->where('status', 1)
            ->whereIn('name', [$peer, 'IdcsmartRecommend'])->column('name');
        if (count($active) !== 1 || !in_array($peer, $active, true)) return false;
        return (bool) Db::name('plugin_hook')->where([
            'module' => 'addon', 'plugin' => $peer, 'name' => $event, 'status' => 1,
        ])->value('id') && method_exists(get_plugin_class($peer, 'addon'), parse_name($event, 1));
    }

    public static function stacking(int $paidAt): array
    {
        // During a local upgrade the previous schema may still be active.
        $defaults = ['exclude_discounted' => 0, 'exclude_other_owner' => 0];
        if (Storage::installedVersion() !== SixDistribution::VERSION) return $defaults;
        try {
            $row = Storage::table('stack_policy')->where('effective_at', '<=', $paidAt)
                ->order('effective_at', 'desc')->order('id', 'desc')->find();
        } catch (\Throwable $error) {
            // An in-flight payment can still run the old schema after file upload.
            if (strpos($error->getMessage(), '42S02') !== false && strpos($error->getMessage(), 'stack_policy') !== false) {
                return $defaults;
            }
            throw $error;
        }
        if (!$row) return $defaults;
        return ['exclude_discounted' => (int) $row['exclude_discounted'],
            'exclude_other_owner' => (int) $row['exclude_other_owner']];
    }

    public static function saveStacking(int $actor, string $discounted, string $other): void
    {
        if ($actor < 1 || !in_array($discounted, ['0', '1'], true) || !in_array($other, ['0', '1'], true)) {
            throw new \DomainException('请选择有效的计提规则。');
        }
        Storage::table('stack_policy')->insert([
            'exclude_discounted' => (int) $discounted, 'exclude_other_owner' => (int) $other,
            'actor_id' => $actor, 'effective_at' => time(),
        ]);
    }

    public static function management(): array
    {
        $staff = Storage::table('staff')->field('id,enabled')->order('id', 'desc')->limit(50)->select()->toArray();
        $owners = Storage::table('owner')->field('client_id,staff_id')->order('client_id', 'desc')->limit(50)->select()->toArray();
        $owners = array_values(array_filter($owners, static fn(array $row): bool => self::clientAllowed((int) $row['client_id'])));
        $rates = Storage::table('rate')->order('product_id', 'desc')->limit(50)->select()->toArray();
        $policies = Storage::table('rate_policy')->order('product_id', 'desc')->limit(50)->select()->toArray();
        $cycles = Storage::table('cycle_policy')->order('product_id', 'desc')->limit(100)->select()->toArray();
        $adminIds = array_unique(array_merge(array_column($staff, 'id'), array_column($owners, 'staff_id')));
        $admins = $adminIds ? Db::name('admin')->whereIn('id', $adminIds)->column('name', 'id') : [];
        $clientIds = array_column($owners, 'client_id');
        $clients = $clientIds ? Db::name('client')->whereIn('id', $clientIds)->column('username', 'id') : [];
        $productIds = array_unique(array_merge(array_column($rates, 'product_id'), array_column($policies, 'product_id'), array_column($cycles, 'product_id')));
        $products = $productIds ? Db::name('product')->whereIn('id', $productIds)->column('name', 'id') : [];
        foreach ($staff as &$row) $row['name'] = $admins[$row['id']] ?? '已删除管理员';
        unset($row);
        foreach ($owners as &$row) {
            $row['client_name'] = $clients[$row['client_id']] ?? '已删除客户';
            $row['staff_name'] = $admins[$row['staff_id']] ?? '已删除管理员';
        }
        unset($row);
        foreach ($rates as &$row) $row['product_name'] = $products[$row['product_id']] ?? '已删除商品';
        unset($row);
        foreach ($policies as &$row) $row['product_name'] = $products[$row['product_id']] ?? '已删除商品';
        unset($row);
        foreach ($cycles as &$row) {
            $row['product_name'] = $products[$row['product_id']] ?? '已删除商品';
            $row['key'] = $row['product_id'] . ':' . $row['cycle_name'] . ':' . $row['scene'];
        }
        unset($row);
        return [
            'staff' => $staff, 'owners' => $owners, 'rates' => $rates, 'policies' => $policies, 'cycles' => $cycles,
            'referral_available' => self::referralAvailable(),
            'stacking' => self::stacking(time()),
        ];
    }

    private static function clientAllowed(int $clientId): bool
    {
        foreach (hook('plugin_check_client_limit', ['client_id' => $clientId]) as $response) {
            if (is_array($response) && isset($response['status']) && (int) $response['status'] === 400) return false;
        }
        return true;
    }
}
