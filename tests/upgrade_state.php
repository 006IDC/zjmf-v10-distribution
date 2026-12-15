<?php
// Run the actual upgrade with a synthetic registry. Unexpected writes fail the test.
namespace app\common\lib { class Plugin {} }
namespace think\facade {
    final class Db
    {
        public static $registry;
        public static $official = false;
        private $table;
        private $filters = [];
        public static function name($table)
        {
            $query = new self();
            $query->table = $table;
            return $query;
        }
        public static $hooks = [];
        public static function transaction($callback) { return $callback(); }
        public function lock($lock) { return $this; }
        public function where($key, $value=null) {
            if (is_array($key)) $this->filters=$key;
            else $this->filters[$key]=$value;
            return $this;
        }
        public static $legacyHook = true;
        public function delete() {
            if ($this->table !== 'plugin_hook' || $this->filters !== [
                'module'=>'addon', 'plugin'=>'SixDistribution', 'name'=>'six_sales_owner_at_payment',
            ]) throw new \RuntimeException('Unsafe hook removal');
            $removed = self::$legacyHook;
            self::$legacyHook = false;
            return (int) $removed;
        }
        public function insert($row) {
            if ($this->table !== 'plugin_hook' || $row['plugin'] !== self::$registry['name']
                || $row['status'] !== self::$registry['status'] || isset(self::$hooks[$row['name']]))
                throw new \RuntimeException('Unexpected hook write');
            self::$hooks[$row['name']]=$row;
        }
        public function value($field)
        {
            if ($this->table === 'plugin_hook') return isset(self::$hooks[$this->filters['name']]) ? 1 : null;
            if ($this->table === 'plugin' && ($this->filters['name'] ?? '') === 'IdcsmartSale') {
                return self::$official ? 9 : null;
            }
            if ($this->table !== 'plugin' || $this->filters['name'] !== self::$registry['name']) return null;
            if (isset($this->filters['status']) && $this->filters['status'] !== self::$registry['status']) return null;
            return self::$registry[$field];
        }
        public function getTable() { return 'test_' . $this->table; }
        public static function execute($sql, $params = [])
        {
            if (!preg_match('/^(?:CREATE TABLE IF NOT EXISTS)\b/i', ltrim($sql))
                || strpos($sql, 'addon_six_distribution') === false) {
                throw new \RuntimeException('Unexpected upgrade SQL');
            }
        }
    }
}
namespace {
    use think\facade\Db;
    function config($key) { return 'test_'; }
    require __DIR__ . '/../public/plugins/addon/six_distribution/service/Storage.php';
    require __DIR__ . '/../public/plugins/addon/six_distribution/SixDistribution.php';

    $plugin = new \addon\six_distribution\SixDistribution();
    foreach ([0, 1] as $enabled) {
        Db::$legacyHook = true;
        Db::$hooks=[];
        $custom = ['custom' => 'site-specific'];
        $expected = ['id' => 7, 'name' => 'SixDistribution', 'version' => $plugin::VERSION,
            'status' => $enabled, 'config' => json_encode($custom)];
        Db::$registry = $expected;
        for ($pass = 0; $pass < 2; $pass++) {
            if ($plugin->upgrade() !== true || Db::$legacyHook || array_keys(Db::$hooks) !== ['clientarea_view_append','before_client_register',
                'plugin_check_client_limit', 'client_list_where_query_append', 'client_search_where_query_append', 'order_list_where_query_append', 'host_list_where_query_append', 'host_search_where_query_append'] || Db::$registry !== $expected) {
                throw new RuntimeException('Upgrade changed status or custom settings');
            }
        }
    }
    Db::$official = true;
    Db::$registry['version'] = $plugin::VERSION;
    Db::$registry['status'] = 0;
    if ($plugin->upgrade() !== true || Db::$legacyHook || Db::$registry['status'] !== 0
        || \addon\six_distribution\service\Storage::enabled()) {
        throw new RuntimeException('Disabled plugin must upgrade after official sale takes over');
    }
    try {
        $plugin->install();
        throw new LogicException('Fresh install must reject official sale');
    } catch (RuntimeException $e) {
        if (strpos($e->getMessage(), '官方销售管理') === false) throw $e;
    }
    Db::$registry['status'] = 1;
    if (\addon\six_distribution\service\Storage::enabled()) {
        throw new RuntimeException('Dual activation must not process commissions twice');
    }
    Db::$official = false;
    if (!\addon\six_distribution\service\Storage::enabled()) {
        throw new RuntimeException('Sales must resume after switching back');
    }
    Db::$registry['version'] = '3.0.0';
    try {
        $plugin->upgrade();
        throw new LogicException('An incomplete ledger schema cannot be silently upgraded');
    } catch (RuntimeException $e) {
        if (strpos($e->getMessage(), '安装') === false) throw $e;
    }
    echo "PASS enabled and disabled upgrades preserve configuration\n";
}
