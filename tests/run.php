<?php

declare(strict_types=1);

namespace app\common\lib {
    class Plugin {}
}

namespace {
    use addon\six_distribution\service\Money;
    use addon\six_distribution\service\OrderFacts;
    use addon\six_distribution\service\Payouts;
    use addon\six_distribution\SixDistribution;

    $root = dirname(__DIR__) . '/public/plugins/addon/six_distribution';
    spl_autoload_register(static function (string $class) use ($root): void {
        $prefix = 'addon\\six_distribution\\';
        if (strpos($class, $prefix) === 0) {
            require $root . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        }
    });

    $checks = 0;
    function same($expected, $actual, string $check): void
    {
        global $checks;
        if ($expected !== $actual) {
            throw new \RuntimeException($check . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
        ++$checks;
    }

    $lines = [
        ['id' => 1, 'amount' => '20.01', 'host_id' => 11, 'product_id' => 21, 'client_id' => 101, 'type' => 'host'],
        ['id' => 2, 'amount' => '10.00', 'host_id' => 12, 'product_id' => 22, 'client_id' => 101, 'type' => 'renew'],
        ['id' => 3, 'amount' => '-2.00', 'host_id' => 11, 'product_id' => 21, 'client_id' => 101, 'type' => 'discount'],
        ['id' => 4, 'amount' => '-3.00', 'host_id' => 0, 'product_id' => 0, 'client_id' => 101, 'type' => 'discount'],
    ];

    $items = OrderFacts::snapshot($lines, [21 => 1500, 22 => 500], 2501, 101);
    $policy = [21 => ['first_bp' => 2000, 'repeat_bp' => 1000, 'renew_bp' => 500,
        'upgrade_bp' => 300, 'confirm_days' => 7], 22 => ['first_bp' => 2000,
        'repeat_bp' => 1000, 'renew_bp' => 500, 'upgrade_bp' => 300, 'confirm_days' => 7]];
    $policyItems = OrderFacts::snapshot($lines, $policy, 2501, 101, 1700000000, [21 => true]);
    same(1000, $policyItems[1]['rate'], 'repeat purchase uses repeat rate');
    same(500, $policyItems[2]['rate'], 'renewal uses renewal rate');
    same(1700604800, $policyItems[1]['confirm_until'], 'confirmation time is frozen at payment');
    same(2501, array_sum(array_column($items, 'net')), 'net cents conserved');
    same([1608, 893], array_column($items, 'net'), 'scoped discount precedes order discount');
    same(null, OrderFacts::snapshot($lines, [21 => 1500], 2502, 101), 'reject inconsistent native total');
    same(null, OrderFacts::snapshot($lines, [21 => 1500], 2501, 102), 'reject mismatched native client');
    $unknown = array_merge($lines, [['id' => 5, 'amount' => '1.00', 'host_id' => 0, 'product_id' => 0, 'type' => 'fee', 'client_id' => 101]]);
    same(null, OrderFacts::snapshot($unknown, [21 => 1500], 2601, 101), 'hold unsupported positive fee rather than ignore it');

    $order = ['status' => 'Paid', 'amount' => '25.01', 'client_id' => 101, 'refund_amount' => '0.00'];
    same(['cents' => 286, 'issue' => ''], OrderFacts::current($items, [], $order, 101, 2501), 'paid order commission');
    $refund = ['status' => 'Refunded', 'refund_type' => 'order', 'host_id' => 11, 'client_id' => 101,
        'refund_credit' => '3.00', 'refund_gateway' => '1.00', 'amount' => '4.00'];
    $order['status'] = 'Refunded';
    $order['refund_amount'] = '4.00';
    same(['cents' => 226, 'issue' => ''], OrderFacts::current($items, [$refund], $order, 101, 2501), 'partial refund reduces commission');
    same(['cents' => 226, 'issue' => ''], OrderFacts::current($items, [$refund], $order, 101, 2501), 'repeat calculation from the same frozen snapshot');
    $unknownDestination = array_replace($refund, ['refund_credit' => '0.00', 'refund_gateway' => '0.00']);
    same('refund_total', OrderFacts::current($items, [$unknownDestination], $order, 101, 2501)['issue'],
        'completed order refund without reconciled credit or gateway amount remains held');

    $second = array_replace($refund, ['host_id' => 0, 'refund_credit' => '21.01', 'refund_gateway' => '0', 'amount' => '21.01']);
    $order['refund_amount'] = '25.01';
    same(['cents' => 0, 'issue' => ''], OrderFacts::current($items, [$refund, $second], $order, 101, 2501), 'cumulative full refund clears commission');
    $order['refund_amount'] = '4.00';
    same('refund_total', OrderFacts::current($items, [], $order, 101, 2501)['issue'], 'status without refund data remains held');
    same('refund_pending', OrderFacts::current($items, [array_replace($refund, ['status' => 'Refunding'])], $order, 101, 2501)['issue'], 'in-flight refund holds payout');
    same('refund_scope', OrderFacts::current($items, [array_replace($refund, ['refund_type' => 'addon'])], $order, 101, 2501)['issue'], 'cross-period refund remains held');
    same('refund_scope', OrderFacts::current($items, [array_replace($refund, ['host_id' => 111])], $order, 101, 2501)['issue'], 'refund with mismatched host remains held');
    same('refund_scope', OrderFacts::current($items, [array_replace($refund, ['client_id' => 999])], $order, 101, 2501)['issue'], 'refund with mismatched client remains held');

    same([2 => 1, 1 => 2], Money::split(3, [2 => 3, 1 => 3]), 'split remainder goes to stable first item');
    same(99999999999999, Money::commission(99999999999999, 10000), 'largest order amount works without floating-point conversion');
    same(1, Money::commission(5, 1000), 'half cent rounds up');

    $states = ['pending', 'approved', 'paid', 'rejected'];
    foreach ($states as $from) {
        foreach ($states as $to) {
            $legal = in_array([$from, $to], [['pending', 'approved'], ['pending', 'rejected'], ['approved', 'paid'], ['approved', 'rejected']], true);
            same($legal, Payouts::validTransition($from, $to), "withdrawal {$from} -> {$to}");
        }
    }

    $auth = require $root . '/auth.php';
    $actions = array_map(static function (array $entry) {
        return array_map(static function (string $rule): string {
            return substr($rule, strpos($rule, '::') + 2);
        }, $entry['auth_rule']);
    }, $auth[0]['child']);
    same([['overview', 'withdraw'], ['overview', 'manage', 'lookup'], ['overview', 'review']], $actions, 'native permission roles do not imply each other');
    $names = array_map(static function (\ReflectionMethod $method): string {
        return $method->getName();
    }, (new \ReflectionClass(SixDistribution::class))->getMethods(\ReflectionMethod::IS_PUBLIC));
    same(['install', 'upgrade', 'uninstall', 'afterClientRegister', 'orderPaid'], $names, 'only lifecycle and documented hook methods are registered');

    echo "Passed {$checks} synthetic assertions.\n";
}
