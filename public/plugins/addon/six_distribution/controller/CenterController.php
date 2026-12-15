<?php

namespace addon\six_distribution\controller;

use addon\six_distribution\service\Ledger;
use addon\six_distribution\service\Money;
use addon\six_distribution\service\Payouts;
use addon\six_distribution\service\Staff;
use addon\six_distribution\service\Storage;
use app\admin\model\AuthRuleModel;
use app\event\controller\PluginAdminBaseController;
use think\facade\Db;

class CenterController extends PluginAdminBaseController
{
    public function overview()
    {
        return $this->respond('overview', function (int $id, array $grants): array {
            $month = $this->string(['month' => $this->request->get('month', '')], 'month');
            if ($month !== '' && !preg_match('/^20[0-9]{2}-(?:0[1-9]|1[0-2])$/D', $month)) {
                throw new \DomainException('请选择有效的统计月份。');
            }
            $monthPage = $this->id(['month_page' => $this->request->get('month_page', '1')], 'month_page');
            $personal = $grants['withdraw'] ? Staff::personal($id, $month, $monthPage) : null;
            $manage = $grants['manage'] && $this->nativeCatalogAccess($id) ? Staff::management() : null;
            $review = null;
            if ($grants['review']) {
                $employeeId = $this->id(['employee' => $this->request->get('employee', '0')], 'employee', true);
                $reviewState = $this->string(['review_state' => $this->request->get('review_state', 'pending')], 'review_state');
                if (!in_array($reviewState, ['pending', 'approved'], true)) {
                    throw new \DomainException('请选择有效的待处理状态。');
                }
                $page = $this->id(['review_page' => $this->request->get('review_page', '1')], 'review_page');
                $closedPage = $this->id(['closed_page' => $this->request->get('closed_page', '1')], 'closed_page');
                $review = Payouts::listing(compact('employeeId', 'reviewState', 'page', 'closedPage'));
            }

            return ['personal' => $personal, 'manage' => $manage, 'review' => $review];
        });
    }

    public function withdraw()
    {
        return $this->respond('withdraw', function (int $id): array {
            $this->requirePost();
            $data = $this->request->post();
            $amount = Money::cents($this->string($data, 'amount'));
            return ['id' => Payouts::request($id, $amount, $this->string($data, 'account'), $this->string($data, 'request_key'))];
        });
    }

    public function manage()
    {
        return $this->respond('manage', function (): array {
            if (!$this->nativeCatalogAccess((int) get_admin_id())) {
                throw new \DomainException('请先取得 V10 原生管理员、客户和商品列表权限。');
            }
            $this->requirePost();
            $data = $this->request->post();
            switch ($this->string($data, 'form')) {
                case 'staff':
                    $enabled = $this->string($data, 'enabled');
                    if (!in_array($enabled, ['0', '1'], true)) {
                        throw new \DomainException('请选择有效的销售状态。');
                    }
                    Staff::setStatus($this->id($data, 'staff_id'), $enabled === '1');
                    break;
                case 'owner':
                    Staff::assign($this->id($data, 'client_id'), $this->id($data, 'staff_id', true));
                    break;
                case 'owners':
                    $clients = $data['client_ids'] ?? [];
                    if (!is_array($clients) || !$clients || count($clients) > 100) {
                        throw new \DomainException('每次请选择 1 至 100 位客户。');
                    }
                    Staff::assignMany(array_map(fn($client) => $this->id(['id' => $client], 'id'), $clients),
                        $this->id($data, 'staff_id', true));
                    break;
                case 'rate':
                    Staff::rate($this->id($data, 'product_id'), Money::cents($this->string($data, 'percentage')));
                    break;
                case 'policy':
                    Staff::policy($this->id($data, 'product_id'), [
                        'first' => $this->string($data, 'first'),
                        'repeat' => $this->string($data, 'repeat'),
                        'renew' => $this->string($data, 'renew'),
                        'upgrade' => $this->string($data, 'upgrade'),
                    ], $this->id($data, 'confirm_days', true));
                    break;
                case 'stacking':
                    // Ignore stale forms after disable. A newly enabled peer may not be in this form yet.
                    $other = array_key_exists('exclude_other_owner', $data) && Staff::referralAvailable()
                        ? $this->string($data, 'exclude_other_owner')
                        : (string) Staff::stacking(time())['exclude_other_owner'];
                    Staff::saveStacking((int) get_admin_id(), $this->string($data, 'exclude_discounted'), $other);
                    break;
                case 'cycle':
                    $enabled = $this->string($data, 'enabled');
                    if (!in_array($enabled, ['0', '1'], true)) throw new \DomainException('请选择有效的启用状态。');
                    Staff::cyclePolicy($this->id($data, 'product_id'), $this->string($data, 'cycle_name'),
                        $this->string($data, 'scene'), $this->string($data, 'percentage'),
                        $this->string($data, 'reward'), $enabled === '1');
                    break;
                default:
                    throw new \DomainException('请从设置表单提交。');
            }
            return [];
        });
    }

    public function lookup()
    {
        return $this->respond('manage', function (): array {
            if (!$this->nativeCatalogAccess((int) get_admin_id())) {
                throw new \DomainException('请先取得 V10 原生管理员、客户和商品列表权限。');
            }
            $type = $this->string(['type' => $this->request->get('type', '')], 'type');
            $keyword = $this->string(['keyword' => $this->request->get('keyword', '')], 'keyword');
            if (mb_strlen($keyword) > 80 || !in_array($type, ['staff', 'client', 'product', 'cycle'], true)) {
                throw new \DomainException('请选择有效的搜索条件。');
            }
            if ($type === 'cycle') {
                return Staff::cycleOptions($this->id(['product_id' => $this->request->get('product_id', '')], 'product_id'));
            }
            return Staff::lookup($type, $keyword);
        });
    }

    public function review()
    {
        return $this->respond('review', function (int $actor): array {
            $this->requirePost();
            $data = $this->request->post();
            if (($data['form'] ?? '') === 'recovery') {
                Ledger::restore($actor, $this->id($data, 'order_id'), $this->id($data, 'staff_id'),
                    $this->paymentRates($this->string($data, 'rates')),
                    $this->string($data, 'reference'));
                return [];
            }
            if (($data['form'] ?? '') === 'refund') {
                Ledger::resolveRefund($actor, $this->id($data, 'order_id'),
                    Money::cents($this->string($data, 'commission')),
                    $this->string($data, 'reference'));
                return [];
            }
            Payouts::review($actor, $this->id($data, 'id'), $this->string($data, 'state'), $this->string($data, 'reference'));
            return [];
        });
    }

    private function nativeCatalogAccess(int $adminId): bool
    {
        if ($adminId === 1) return true;
        $rules = (new AuthRuleModel())->getAdminAuthRule($adminId);
        foreach (['AdminController::adminList', 'ClientController::clientList', 'ProductController::productList'] as $suffix) {
            if (!in_array('app\\admin\\controller\\' . $suffix, $rules, true)) return false;
        }
        return true;
    }

    private function respond(string $action, callable $callback)
    {
        try {
            $adminId = (int) get_admin_id();
            if (!$adminId) return json(['status' => 401, 'msg' => '请先登录']);
            if (!Db::name('admin')->where('id', $adminId)->where('status', 1)->value('id')
                || !Storage::enabled()) {
                return json(['status' => 404, 'msg' => '请使用有权限的管理员账号访问已启用的销售中心。']);
            }

            $rules = (new AuthRuleModel())->getAdminAuthRule($adminId);
            if ($adminId !== 1 && !in_array(__CLASS__ . '::' . $action, $rules, true)) {
                return json(['status' => 404, 'msg' => '当前角色没有所需权限。']);
            }

            $grants = [];
            foreach (['manage', 'review', 'withdraw'] as $right) {
                $grants[$right] = $adminId === 1 || in_array(__CLASS__ . '::' . $right, $rules, true);
            }
            return json(['status' => 200, 'msg' => '操作成功', 'data' => $callback($adminId, $grants)]);
        } catch (\DomainException | \InvalidArgumentException $e) {
            return json(['status' => 400, 'msg' => $e->getMessage(),
                'data' => ['application_closed' => $action === 'withdraw' && $e->getCode() === 409]]);
        } catch (\Throwable $e) {
            error_log('[SixDistribution] Administrative request failed at ' . $action);
            return json(['status' => 500, 'msg' => '操作未完成，请稍后重试。']);
        }
    }

    private function requirePost(): void
    {
        if (!$this->request->isPost()) {
            throw new \DomainException('请通过页面表单提交。');
        }
    }

    private function string(array $data, string $key): string
    {
        $value = $data[$key] ?? '';
        if (!is_string($value) && !is_int($value)) {
            throw new \DomainException('请求参数格式无效。');
        }
        return trim((string) $value);
    }

    private function id(array $data, string $key, bool $allowZero = false): int
    {
        $value = $this->string($data, $key);
        if (!preg_match('/^(?:0|[1-9][0-9]{0,14})$/D', $value) || (!$allowZero && $value === '0')) {
            throw new \DomainException('请填写有效的编号。');
        }
        return (int) $value;
    }

    private function paymentRates(string $input): array
    {
        $rates = [];
        foreach (preg_split('/[,，\n]+/', $input) as $entry) {
            $entry = trim($entry);
            if (!preg_match('/^([1-9][0-9]*):([0-9]{1,3}(?:\.[0-9]{1,2})?)$/D', $entry, $match)) {
                throw new \DomainException('原商品比例请按「商品编号:百分比」逐项填写。');
            }
            $product = (int) $match[1];
            if (isset($rates[$product])) {
                throw new \DomainException('原商品比例有重复商品。');
            }
            $rates[$product] = Money::cents($match[2]);
            if ($rates[$product] > 10000) {
                throw new \DomainException('提成比例不可超过 100%。');
            }
        }
        return $rates;
    }
}
