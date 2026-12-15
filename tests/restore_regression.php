<?php

declare(strict_types=1);

// Exercise the production restore method against an isolated SQLite ledger.
namespace think\facade {
    final class Db
    {
        public static $pdo;

        public static function name($table): Query
        {
            return new Query(self::$pdo, $table);
        }

        public static function transaction(callable $action)
        {
            self::$pdo->beginTransaction();
            try {
                $result = $action();
                self::$pdo->commit();
                return $result;
            } catch (\Throwable $error) {
                self::$pdo->rollBack();
                throw $error;
            }
        }
    }

    final class Query
    {
        private $pdo;
        private $table;
        private $where = [];
        private $values = [];
        private $fields = '*';
        private $order = '';

        public function __construct(\PDO $pdo, string $table)
        {
            $this->pdo = $pdo;
            $this->table = $table;
        }

        public function where($field, $value): self
        {
            $this->where[] = $field . ' = ?';
            $this->values[] = $value;
            return $this;
        }

        public function lock($enabled): self { return $this; }
        public function order($field): self { $this->order = ' ORDER BY ' . $field; return $this; }
        public function field($fields): self { $this->fields = $fields; return $this; }

        private function selectSql(): string
        {
            return 'SELECT ' . $this->fields . ' FROM "' . $this->table . '"'
                . ($this->where ? ' WHERE ' . implode(' AND ', $this->where) : '') . $this->order;
        }

        public function find()
        {
            $statement = $this->pdo->prepare($this->selectSql() . ' LIMIT 1');
            $statement->execute($this->values);
            return $statement->fetch(\PDO::FETCH_ASSOC) ?: null;
        }

        public function value($field)
        {
            $this->fields = $field;
            $row = $this->find();
            return $row[$field] ?? null;
        }

        public function select(): Rows
        {
            $statement = $this->pdo->prepare($this->selectSql());
            $statement->execute($this->values);
            return new Rows($statement->fetchAll(\PDO::FETCH_ASSOC));
        }

        public function insert(array $row): void
        {
            $fields = array_keys($row);
            $sql = 'INSERT INTO "' . $this->table . '" (' . implode(',', $fields) . ') VALUES ('
                . implode(',', array_fill(0, count($fields), '?')) . ')';
            $this->pdo->prepare($sql)->execute(array_values($row));
        }

        public function update(array $row): void
        {
            $fields = array_keys($row);
            $sql = 'UPDATE "' . $this->table . '" SET ' . implode(',', array_map(static function ($field) {
                return $field . ' = ?';
            }, $fields)) . ($this->where ? ' WHERE ' . implode(' AND ', $this->where) : '');
            $this->pdo->prepare($sql)->execute(array_merge(array_values($row), $this->values));
        }
    }

    final class Rows
    {
        private $rows;
        public function __construct(array $rows) { $this->rows = $rows; }
        public function toArray(): array { return $this->rows; }
    }
}

namespace {
    use addon\six_distribution\service\Ledger;
    use addon\six_distribution\service\Money;
    use think\facade\Db;

    $root = dirname(__DIR__) . '/public/plugins/addon/six_distribution/service/';
    foreach (['Storage', 'Money', 'OrderFacts', 'Ledger'] as $name) {
        require $root . $name . '.php';
    }
    Db::$pdo = new \PDO('sqlite::memory:');
    Db::$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    foreach ([
        'admin (id integer primary key, status integer)',
        'addon_six_distribution_basic_staff (id integer primary key)',
        '"order" (id integer primary key, client_id integer, status text, amount text, type text, pay_time integer)',
        'order_item (id integer primary key, order_id integer, client_id integer, host_id integer, product_id integer, type text, amount text)',
        'addon_six_distribution_basic_order_snapshot (order_id integer primary key, staff_id integer, client_id integer, paid_at integer, amount_cents integer, items_json text, issue text)',
        'addon_six_distribution_basic_recovery (order_id integer primary key, staff_id integer, rates_json text, reference text, actor_id integer, recovered_at integer)',
    ] as $definition) {
        Db::$pdo->exec('CREATE TABLE ' . $definition);
    }
    Db::$pdo->exec('INSERT INTO admin VALUES (900,1)');
    Db::$pdo->exec('INSERT INTO addon_six_distribution_basic_staff VALUES (101),(102)');
    Db::$pdo->exec("INSERT INTO \"order\" VALUES (404,200,'Paid','50.00','new',1000)");
    Db::$pdo->exec("INSERT INTO order_item VALUES (504,404,200,604,300,'host','45.00')");
    Db::$pdo->exec("INSERT INTO addon_six_distribution_basic_order_snapshot VALUES (404,101,200,1000,5000,'[]','order_lines')");
    $evidence = 'synthetic payment-time owner and rate evidence';
    $checks = 0;
    function check($expected, $actual, string $message): void
    {
        global $checks;
        if ($expected !== $actual) {
            throw new \RuntimeException($message . ': ' . var_export($actual, true));
        }
        ++$checks;
    }
    function rejected(callable $action, string $message): void
    {
        try { $action(); } catch (\DomainException $error) { return; }
        throw new \RuntimeException('Accepted unexpectedly: ' . $message);
    }
    rejected(static function () use ($evidence) { Ledger::restore(900,404,101,[300=>2500],$evidence); }, 'lines still incomplete');
    Db::$pdo->exec("INSERT INTO order_item VALUES (505,404,200,604,300,'host','5.00')");
    rejected(static function () use ($evidence) { Ledger::restore(900,404,102,[300=>2500],$evidence); }, 'frozen owner');
    Db::name('order')->where('id',404)->update(['amount'=>'51.00']);
    rejected(static function () use ($evidence) { Ledger::restore(900,404,101,[300=>2500],$evidence); }, 'frozen amount');
    Db::name('order')->where('id',404)->update(['amount'=>'50.00','pay_time'=>1001]);
    rejected(static function () use ($evidence) { Ledger::restore(900,404,101,[300=>2500],$evidence); }, 'frozen payment time');
    Db::name('order')->where('id',404)->update(['pay_time'=>1000]);
    rejected(static function () use ($evidence) { Ledger::restore(900,404,101,[300=>2500,301=>0],$evidence); }, 'product rates');
    Ledger::restore(900,404,101,[300=>2500],$evidence);
    Ledger::restore(900,404,101,[300=>2500],$evidence);
    $snapshot = Db::name('addon_six_distribution_basic_order_snapshot')->where('order_id',404)->find();
    check('', $snapshot['issue'], 'restored issue');
    check(1250, array_sum(array_map(static function ($item) {
        return Money::commission($item['net'], $item['rate']);
    }, json_decode($snapshot['items_json'], true))), 'confirmed commission cents');
    check(1, (int) Db::$pdo->query('SELECT count(*) FROM addon_six_distribution_basic_recovery')->fetchColumn(), 'one evidence row');
    check(101, (int) $snapshot['staff_id'], 'original owner unchanged');
    check(5000, (int) $snapshot['amount_cents'], 'original amount unchanged');
    rejected(static function () use ($evidence) { Ledger::restore(900,404,101,[300=>5000],$evidence); }, 'confirmed rate immutable');
    rejected(static function () use ($evidence) { Ledger::restore(900,404,102,[300=>2500],$evidence); }, 'confirmed owner immutable');
    check(1, (int) Db::$pdo->query('SELECT count(*) FROM addon_six_distribution_basic_order_snapshot')->fetchColumn(), 'no duplicate snapshot');
    echo "Passed {$checks} hostless restore assertions.\n";
}
