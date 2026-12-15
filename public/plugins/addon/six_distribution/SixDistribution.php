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
        // V10 discovers hook methods at installation only. Preserve existing rows and enablement.
        \think\facade\Db::transaction(static function () {
            $status = \think\facade\Db::name('plugin')->where('module','addon')->where('name','SixDistribution')
                ->lock(true)->value('status');
            if ($status === null) return;
            foreach (['clientarea_view_append', 'before_client_register', 'six_sales_owner_at_payment',
                'plugin_check_client_limit', 'client_list_where_query_append', 'client_search_where_query_append', 'order_list_where_query_append', 'host_list_where_query_append', 'host_search_where_query_append'] as $name) {
                $hook = ['module'=>'addon', 'plugin'=>'SixDistribution', 'name'=>$name];
                if (!\think\facade\Db::name('plugin_hook')->where($hook)->value('id')) {
                    \think\facade\Db::name('plugin_hook')->insert($hook + ['status'=>(int)$status]);
                }
            }
        });
        return true;
    }

    public function uninstall()
    {
        if (Storage::installedVersion() !== self::VERSION) {
            throw new \RuntimeException('请使用当前已登记的销售中心版本完成卸载。');
        }
        return true;
    }

    public function clientareaViewAppend($event)
    {
        if (($event['page_type'] ?? '') !== 'clientarea_index' || ($event['view_html'] ?? '') !== 'regist'
            || ($event['public_themes'] ?? '') !== 'pc/default') return [];
        try {
            if (!Storage::enabled()) return [];
            $url = '/plugins/addon/six_distribution/template/registration.';
            return [
                'head'=>'<link rel="stylesheet" media="(max-width: 750px)" href="'.$url.'css?v='.self::VERSION.'">',
                'body'=>'<script defer src="'.$url.'js?v='.self::VERSION.'"></script>',
            ];
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function beforeClientRegister($event)
    {
        $code = $event['customfield']['sale_number'] ?? '';
        if ($code === '') return;
        try {
            if (Storage::enabled()) return Invitations::validateCode($code);
        } catch (\Throwable $e) {
            return ['status'=>400, 'msg'=>'暂时无法验证销售邀请码，请稍后重试或取消勾选。'];
        }
    }

    public function afterClientRegister($event)
    {
        try {
            if (Storage::enabled()) {
                Invitations::bindNewClient((int) ($event['id'] ?? 0), $event['customfield']['sale_number'] ?? '');
            }
        } catch (\Throwable $e) {
            error_log('[SixDistribution] Registration attribution failed');
        }
    }

    public function sixSalesOwnerAtPayment($event): bool
    {
        $id = (int) ($event['order_id'] ?? 0);
        if ($id < 1 || !Storage::enabled()) return false;
        $order = \think\facade\Db::name('order')->where('id', $id)->where('status', 'Paid')
            ->where('pay_time', '>', 0)->find();
        return $order && Ledger::hasOwner($order);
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
