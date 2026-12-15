<?php

namespace addon\six_distribution\service;

use addon\six_distribution\SixDistribution;
use think\facade\Db;

final class Storage
{
    private const TABLE_PREFIX = 'addon_six_distribution_basic_';

    public static function table(string $name)
    {
        return Db::name(self::TABLE_PREFIX . $name);
    }

    public static function installedVersion(): string
    {
        return (string) Db::name('plugin')->where('module', 'addon')
            ->where('name', 'SixDistribution')->value('version');
    }

    // Keep recording events between uploading a compatible update and applying it in V10.
    public static function supportsLedger(string $version): bool
    {
        return $version === SixDistribution::VERSION || $version === '1.0.0';
    }

    public static function enabled(): bool
    {
        $version = Db::name('plugin')->where('module', 'addon')->where('name', 'SixDistribution')
            ->where('status', 1)->value('version');
        return self::supportsLedger((string) $version) && !self::officialSalesEnabled();
    }

    private static function officialSalesEnabled(): bool
    {
        return (bool) Db::name('plugin')->where('module', 'addon')->where('name', 'IdcsmartSale')
            ->where('status', 1)->value('id');
    }

    public static function install(): void
    {
        if (self::officialSalesEnabled()) {
            throw new \RuntimeException('请先停用 V10 官方销售管理，再启用本基础版。');
        }

        self::ensureTables();
    }

    public static function ensureTables(): void
    {
        if (PHP_INT_SIZE < 8 || !extension_loaded('bcmath')) {
            throw new \RuntimeException('请启用 64 位 PHP 和 BCMath 扩展。');
        }

        $definitions = [
            'staff' => "id int unsigned PRIMARY KEY COMMENT 'V10管理员编号', enabled tinyint NOT NULL COMMENT '是否启用',
                invite_code char(32) NOT NULL COMMENT '邀请码', UNIQUE KEY invite (invite_code)",
            'owner' => "client_id int unsigned PRIMARY KEY COMMENT '客户编号', staff_id int unsigned NOT NULL COMMENT '销售员工编号',
                assigned_at bigint unsigned NOT NULL COMMENT '分配时间', KEY staff_clients (staff_id,client_id)",
            'rate' => "product_id int unsigned PRIMARY KEY COMMENT '商品编号', basis_points smallint unsigned NOT NULL COMMENT '提成比例（基点）'",
            'rate_policy' => "product_id int unsigned PRIMARY KEY COMMENT '商品编号', first_bp smallint unsigned NOT NULL,
                repeat_bp smallint unsigned NOT NULL, renew_bp smallint unsigned NOT NULL,
                upgrade_bp smallint unsigned NOT NULL, confirm_days smallint unsigned NOT NULL DEFAULT 0",
            'stack_policy' => "id bigint unsigned AUTO_INCREMENT PRIMARY KEY,
                exclude_discounted tinyint unsigned NOT NULL, exclude_other_owner tinyint unsigned NOT NULL,
                actor_id int unsigned NOT NULL, effective_at bigint unsigned NOT NULL, KEY effective (effective_at,id)",
            'cycle_policy' => "product_id int unsigned NOT NULL, cycle_name varchar(120) NOT NULL,
                scene varchar(12) NOT NULL, basis_points smallint unsigned NOT NULL,
                reward_cents bigint unsigned NOT NULL DEFAULT 0, enabled tinyint NOT NULL DEFAULT 1,
                PRIMARY KEY (product_id,cycle_name,scene)",
            'order_snapshot' => "order_id int unsigned PRIMARY KEY COMMENT '订单编号', staff_id int unsigned NOT NULL COMMENT '销售员工编号',
                client_id int unsigned NOT NULL COMMENT '客户编号', paid_at bigint unsigned NOT NULL COMMENT '付款时间', amount_cents bigint unsigned NOT NULL COMMENT '金额（分）',
                items_json longtext NOT NULL COMMENT '商品明细快照', issue varchar(64) NOT NULL COMMENT '待核对原因', KEY staff_orders (staff_id,order_id)",
            'refund_resolution' => "order_id int unsigned PRIMARY KEY COMMENT '订单编号', refund_hash char(64) NOT NULL COMMENT '退款快照摘要',
                commission_cents bigint unsigned NOT NULL COMMENT '提成金额（分）', reference varchar(200) NOT NULL COMMENT '处理凭据',
                actor_id int unsigned NOT NULL COMMENT '操作人编号', resolved_at bigint unsigned NOT NULL COMMENT '核对时间'",
            'recovery' => "order_id int unsigned PRIMARY KEY COMMENT '订单编号', staff_id int unsigned NOT NULL COMMENT '销售员工编号',
                rates_json longtext NOT NULL COMMENT '提成比例快照', reference varchar(200) NOT NULL COMMENT '处理凭据',
                actor_id int unsigned NOT NULL COMMENT '操作人编号', recovered_at bigint unsigned NOT NULL COMMENT '恢复时间'",
            'withdrawal' => "id bigint unsigned AUTO_INCREMENT PRIMARY KEY COMMENT '记录编号', staff_id int unsigned NOT NULL COMMENT '销售员工编号',
                request_key char(32) NOT NULL COMMENT '请求去重标识', amount_cents bigint unsigned NOT NULL COMMENT '金额（分）', account varchar(64) NOT NULL COMMENT '收款档案编号',
                state varchar(12) NOT NULL COMMENT '提现状态', reference varchar(120) NOT NULL DEFAULT '' COMMENT '处理凭据',
                reviewer_id int unsigned DEFAULT NULL COMMENT '审核人编号', paid_by int unsigned DEFAULT NULL COMMENT '打款登记人编号',
                requested_at bigint unsigned NOT NULL COMMENT '申请时间', updated_at bigint unsigned NOT NULL COMMENT '更新时间',
                UNIQUE KEY request_once (staff_id,request_key), KEY staff_state (staff_id,state), KEY state_list (state,id)",
        ];

        foreach ($definitions as $name => $definition) {
            $table = self::table($name)->getTable();
            if (!preg_match('/^[a-zA-Z0-9_]+$/D', $table)) {
                throw new \RuntimeException('数据库表前缀格式无效。');
            }
            Db::execute("CREATE TABLE IF NOT EXISTS `{$table}` ({$definition}) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
    }
}
