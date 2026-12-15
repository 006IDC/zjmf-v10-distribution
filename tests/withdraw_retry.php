<?php
declare(strict_types=1);

namespace think\facade {
    final class Db
    {
        public static $pdo;
        public static function name($table) { return new Query($table); }
        public static function transaction($fn)
        {
            self::$pdo->beginTransaction();
            try { $result = $fn(); self::$pdo->commit(); return $result; }
            catch (\Throwable $e) { self::$pdo->rollBack(); throw $e; }
        }
    }
    final class Query
    {
        private $table;
        private $where = ['1'];
        public function __construct($table) { $this->table = $table; }
        public function where($field, $value) { $this->where[] = $field.'='.Db::$pdo->quote((string) $value); return $this; }
        public function whereIn($field, $values)
        {
            $this->where[] = $field.' IN ('.implode(',', array_map([Db::$pdo, 'quote'], $values)).')'; return $this;
        }
        public function lock($yes) { return $this; }
        public function find() { return Db::$pdo->query($this->sql('*'))->fetch(\PDO::FETCH_ASSOC); }
        public function sum($field) { return Db::$pdo->query($this->sql('SUM('.$field.')'))->fetchColumn(); }
        private function sql($columns) { return 'SELECT '.$columns.' FROM '.$this->table.' WHERE '.implode(' AND ', $this->where); }
        public function insertGetId($row)
        {
            $fields = array_keys($row);
            $statement = Db::$pdo->prepare('INSERT INTO '.$this->table.' ('.implode(',', $fields).') VALUES ('.implode(',', array_fill(0, count($fields), '?')).')');
            $statement->execute(array_values($row));
            return (int) Db::$pdo->lastInsertId();
        }
    }
}
namespace addon\six_distribution\service {
    use think\facade\Db;
    final class Storage { public static function table(string $name) { return Db::name('addon_six_distribution_basic_'.$name); } }
    final class Ledger { public static function statement(int $staffId) { return ['earned' => 10000]; } }
    require dirname(__DIR__).'/public/plugins/addon/six_distribution/service/Payouts.php';

    Db::$pdo = new \PDO('sqlite::memory:');
    Db::$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    Db::$pdo->exec('CREATE TABLE addon_six_distribution_basic_staff(id int primary key, enabled int); INSERT INTO addon_six_distribution_basic_staff VALUES (7,1)');
    Db::$pdo->exec('CREATE TABLE addon_six_distribution_basic_withdrawal(id integer primary key, staff_id int, request_key text, amount_cents int, account text, state text, requested_at int, updated_at int, unique(staff_id,request_key))');
    $key = str_repeat('a', 32);
    $first = Payouts::request(7, 4000, 'sample-account', $key);
    if (Payouts::request(7, 4000, 'sample-account', $key) !== $first || Payouts::reserved(7) !== 4000) {
        throw new \RuntimeException('Unknown result retry must return the pending application once');
    }
    Db::$pdo->exec("UPDATE addon_six_distribution_basic_withdrawal SET state='rejected' WHERE id=".$first);
    $rejected = false;
    try { Payouts::request(7, 4000, 'sample-account', $key); }
    catch (\DomainException $e) { $rejected = $e->getCode() === 409 && strpos($e->getMessage(), '已驳回') !== false; }
    if (!$rejected || Payouts::reserved(7) !== 0) {
        throw new \RuntimeException('A rejected application must not appear to be a new pending application');
    }
    $changedAfterRejection = false;
    try { Payouts::request(7, 3900, 'sample-account', $key); }
    catch (\DomainException $e) { $changedAfterRejection = $e->getCode() === 409; }
    if (!$changedAfterRejection) throw new \RuntimeException('A rejected request must release its old number even after the entered amount changed');
    $second = Payouts::request(7, 4000, 'sample-account', str_repeat('b', 32));
    if ($second === $first || Payouts::reserved(7) !== 4000) {
        throw new \RuntimeException('A new application after rejection must reserve funds');
    }
    foreach (['approved', 'paid'] as $state) {
        Db::$pdo->exec("UPDATE addon_six_distribution_basic_withdrawal SET state='".$state."' WHERE id=".$second);
        $closed = false;
        try { Payouts::request(7, 4000, 'sample-account', str_repeat('b', 32)); }
        catch (\DomainException $e) { $closed = $e->getCode() === 409 && strpos($e->getMessage(), $state === 'approved' ? '已批准' : '已打款') !== false; }
        if (!$closed) throw new \RuntimeException('A processed application must not claim a fresh submission');
    }
    echo "PASS withdrawal pending retry, rejection, approval, payment and fresh request\n";
}
