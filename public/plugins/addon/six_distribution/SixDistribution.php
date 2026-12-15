<?php

namespace addon\six_distribution;

use addon\six_distribution\service\Invitations;
use addon\six_distribution\service\Ledger;
use addon\six_distribution\service\SalesScope;
use addon\six_distribution\service\Storage;
use app\common\lib\Plugin;

class SixDistribution extends Plugin
{
    public const VERSION = '1.0.0';
    public $noNav = true;
    public $info = [
        'name' => 'SixDistribution',
        'title' => '销售中心基础版',
        'description' => '员工、客户归属、商品提成与提现审核',
        'author' => '006IDC',
        'version' => self::VERSION,
    ];

    public function install()
    {
        Storage::install();
        return true;
    }

    public function upgrade()
    {
        if (!Storage::supportsLedger(Storage::installedVersion())) {
            throw new \RuntimeException('基础版仅支持独立安装，请先备份并使用干净的销售中心目录。');
        }
        Storage::ensureTables();
        return true;
    }

    public function uninstall()
    {
        if (Storage::installedVersion() !== self::VERSION) {
            throw new \RuntimeException('请使用当前已登记的销售中心版本完成卸载。');
        }
        return true;
    }

    public function afterClientRegister($event)
    {
        try {
            if (Storage::enabled()) {
                Invitations::bindNewClient((int) ($event['id'] ?? 0));
            }
        } catch (\Throwable $e) {
            error_log('[SixDistribution] Registration attribution failed');
        }
    }

    public function orderPaid($event)
    {
        try {
            if (Storage::enabled()) {
                Ledger::capture((int) ($event['id'] ?? 0));
            }
        } catch (\Throwable $e) {
            error_log('[SixDistribution] Commission capture failed for native order #' . (int) ($event['id'] ?? 0));
        }
    }

    public function pluginCheckClientLimit($event)
    {
        return SalesScope::allowed((int) ($event['client_id'] ?? 0)) ? null
            : ['status' => 400, 'msg' => '只能访问本人归属客户。'];
    }

    public function clientListWhereQueryAppend($event)
    {
        SalesScope::restrictClientQuery($event);
    }

    public function clientSearchWhereQueryAppend($event)
    {
        SalesScope::restrictClientQuery($event);
    }

    public function orderListWhereQueryAppend($event)
    {
        SalesScope::restrictQuery($event, 'o');
    }

    public function hostListWhereQueryAppend($event)
    {
        SalesScope::restrictQuery($event, 'h');
    }

    public function hostSearchWhereQueryAppend($event)
    {
        SalesScope::restrictQuery($event, 'h');
    }
}
