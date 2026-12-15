<?php

declare(strict_types=1);

// Load a separately installed V10 distribution, but use only an in-memory database.
$host = $argv[1] ?? '';
$socket = $argv[2] ?? '';
if ($host === '' || !is_file($host . '/vendor/autoload.php') || !extension_loaded($socket === '' ? 'pdo_sqlite' : 'pdo_mysql')) {
    fwrite(STDERR, "Usage: php tests/v10-ledger.php /path/to/v10 [/path/to/disposable-mysql.sock].\n");
    exit(2);
}
if ($socket !== '' && !preg_match('~^(?:/private)?/tmp/[^\x00]+\.sock$~D', $socket)) {
    throw new RuntimeException('MySQL tests require a disposable local socket under /tmp.');
}
$testDb = getenv('V10_SALES_TEST_DB') ?: 'sales_test_native';
if (!preg_match('/^sales_test_[a-z0-9_]+$/D', $testDb)) {
    throw new RuntimeException('Use a dedicated sales_test_ database only.');
}

require $host . '/vendor/autoload.php';
require $host . '/app/common.php';
require_once $host . '/vendor/topthink/framework/src/helper.php';

$plugin = dirname(__DIR__) . '/public/plugins/addon/six_distribution';
spl_autoload_register(static function (string $class) use ($plugin): void {
    $prefix = 'addon\\six_distribution\\';
    if (strpos($class, $prefix) === 0) {
        require $plugin . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

use addon\six_distribution\controller\CenterController;
use addon\six_distribution\service\Invitations;
use addon\six_distribution\service\Ledger;
use addon\six_distribution\service\OrderFacts;
use addon\six_distribution\service\SalesScope;
use addon\six_distribution\SixDistribution;
use addon\six_distribution\service\Payouts;
use addon\six_distribution\service\Staff;
use addon\six_distribution\service\Storage;
use think\facade\Db;

$app = new \think\App($host);
$db = new \think\DbManager();
$db->setConfig([
    'default' => 'fixture',
    'connections' => ['fixture' => $socket === ''
        ? ['type' => 'sqlite', 'database' => ':memory:']
        : ['type' => 'mysql', 'socket' => $socket, 'database' => $testDb,
            'username' => getenv('V10_TEST_MYSQL_USER') ?: 'root',
            'password' => getenv('V10_TEST_MYSQL_PASSWORD') ?: '', 'charset' => 'utf8mb4']],
]);
$app->instance(\think\Db::class, $db);
$app->config->set([], 'cookie');
$app->config->set([], 'view');
$app->config->set([], 'app');
// Response formatting needs the prefix to be set even when no MySQL connection is used.
$app->config->set(['connections' => ['mysql' => ['prefix' => 'synthetic_ledger_']]], 'database');
define('AUTHCODE', 'synthetic-test-signing-value');

$ddl = [
    'plugin (id integer primary key, name text, module text, status integer, version text)',
    'admin (id integer primary key, name text, status integer)',
    'client (id integer primary key, username text, create_time integer)',
    'auth_rule (id integer primary key, name text)',
    'auth_rule_link (auth_rule_id integer, auth_id integer)',
    'auth (id integer primary key)',
    'auth_link (auth_id integer, admin_role_id integer)',
    'admin_role (id integer primary key)',
    'admin_role_link (admin_role_id integer, admin_id integer)',
    'product (id integer primary key, name text)',
    'host (id integer primary key, client_id integer, product_id integer, billing_cycle_name text, billing_cycle_time integer)',
    '`order` (id integer primary key, client_id integer, status text, amount text, refund_amount text, type text, pay_time integer)',
    'order_item (id integer primary key, order_id integer, client_id integer, product_id integer, host_id integer, type text, amount text)',
    'refund_record (id integer primary key, client_id integer, order_id integer, host_id integer, refund_type text,
        status text, amount text, refund_credit text, refund_gateway text, create_time integer)',
    'addon_six_distribution_basic_staff (id integer primary key, enabled integer, invite_code text unique)',
    'addon_six_distribution_basic_owner (client_id integer primary key, staff_id integer, assigned_at integer)',
    'addon_six_distribution_basic_rate (product_id integer primary key, basis_points integer)',
    'addon_six_distribution_basic_rate_policy (product_id integer primary key, first_bp integer,
        repeat_bp integer, renew_bp integer, upgrade_bp integer, confirm_days integer)',
    'addon_six_distribution_basic_cycle_policy (product_id integer, cycle_name text, scene text,
        basis_points integer, reward_cents integer, enabled integer, primary key(product_id,cycle_name,scene))',
    'addon_six_distribution_basic_stack_policy (id integer primary key, exclude_discounted integer, exclude_other_owner integer, actor_id integer, effective_at integer)',
    'addon_six_distribution_basic_order_snapshot (order_id integer primary key, staff_id integer, client_id integer,
        paid_at integer, amount_cents integer, items_json text, issue text)',
    'addon_six_distribution_basic_refund_resolution (order_id integer primary key, refund_hash text,
        commission_cents integer, reference text, actor_id integer, resolved_at integer)',
    'addon_six_distribution_basic_recovery (order_id integer primary key, staff_id integer, rates_json text,
        reference text, actor_id integer, recovered_at integer)',
    "addon_six_distribution_basic_withdrawal (id integer primary key, staff_id integer, request_key text, amount_cents integer,
        account text, state text, requested_at integer, updated_at integer, reference text default '',
        reviewer_id integer, paid_by integer, unique (staff_id,request_key))",
];
if ($socket !== '') {
    if (Db::query('SHOW TABLES')) {
        throw new RuntimeException('MySQL tests require the empty v10_public_sales_test database.');
    }
    foreach (array_slice($ddl, 0, -10) as $table) {
        $table = str_replace('integer primary key', 'bigint primary key', $table);
        Db::execute('CREATE TEMPORARY TABLE ' . $table . ' ENGINE=InnoDB');
    }
    $edition = (new ReflectionClass(SixDistribution::class))->newInstanceWithoutConstructor();
    if (!$edition->checkInfo() || !$edition->install() || !$edition->install()) {
        throw new RuntimeException('Native plugin entry rejected installation or retry.');
    }
} else {
    foreach ($ddl as $table) {
        Db::execute('CREATE TABLE ' . $table);
    }
}

function expect($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': ' . var_export($actual, true));
    }
}

function denied(callable $action, string $message): void
{
    try {
        $action();
    } catch (DomainException $e) {
        return;
    }
    throw new RuntimeException('Accepted unexpectedly: ' . $message);
}

Db::name('plugin')->insert(['id' => 1, 'name' => 'SixDistribution', 'module' => 'addon', 'status' => 1, 'version' => SixDistribution::VERSION]);
expect(true, Storage::enabled(), 'basic edition enabled');
Db::name('plugin')->insert(['id' => 2, 'name' => 'IdcsmartSale', 'module' => 'addon', 'status' => 1, 'version' => '9.9.9']);
expect(false, Storage::enabled(), 'official sales provider suppresses basic edition');
$view = ['page_type'=>'clientarea_index','view_html'=>'regist','public_themes'=>'pc/default'];
$provider = (new ReflectionClass(SixDistribution::class))->newInstanceWithoutConstructor();
expect([], $provider->clientareaViewAppend($view), 'official sale keeps its registration controls');
expect(null, $provider->beforeClientRegister(['customfield'=>['sale_number'=>'native']]), 'official sale accepts its own code');
Db::name('plugin')->where('id', 2)->update(['status' => 0]);
expect(true, Storage::enabled(), 'basic edition resumes after official provider disabled');
$assets=$provider->clientareaViewAppend($view);
expect(true, strpos($assets['body'] ?? '', 'registration.js') !== false, 'stock registration script');
expect(true, strpos($assets['head'] ?? '', 'media="(max-width: 750px)"') !== false
    && strpos($assets['head'], 'registration.css') !== false, 'registration styles for small screens only');
foreach (['public_themes'=>'mobile/default','page_type'=>'clientarea_plugin','view_html'=>'login'] as $field=>$other) {
    expect([], $provider->clientareaViewAppend([$field=>$other]+$view), 'skip unrelated page '.$other);
}

$edition = (new ReflectionClass(SixDistribution::class))->newInstanceWithoutConstructor();
foreach (['0.9.9' => false, '1.0.0' => true, '1.0.1' => false, '3.0.0' => false, '3.0.1' => false, '3.0.11' => false] as $version => $compatible) {
    Db::name('plugin')->where('id', 1)->update(['version' => $version]);
    expect($compatible, Storage::enabled(), 'schema compatibility during upload ' . $version);
}
Db::name('plugin')->where('id', 1)->update(['version' => SixDistribution::VERSION]);

Db::name('admin')->insertAll([['id' => 101, 'name' => '销售甲', 'status' => 1], ['id' => 102, 'name' => '销售乙', 'status' => 1], ['id' => 900, 'name' => '财务', 'status' => 1]]);
Db::name('client')->insert(['id' => 200, 'username' => '客户甲', 'create_time' => time()]);
Db::name('product')->insert(['id' => 300, 'name' => '云主机']);
Staff::setStatus(101, true);
Staff::setStatus(102, true);
Staff::assign(200, 101);
Staff::rate(300, 2500);
Db::name('order')->insert(['id' => 400, 'client_id' => 200, 'status' => 'Paid', 'amount' => '100.00',
    'refund_amount' => '0.00', 'type' => 'new', 'pay_time' => time() + 1]);
Db::name('order_item')->insert(['id' => 500, 'order_id' => 400, 'client_id' => 200, 'product_id' => 300,
    'host_id' => 600, 'type' => 'host', 'amount' => '100.00']);
if ($socket !== '') {
    $rules = Storage::table('stack_policy')->getTable();
    $cycles = Storage::table('cycle_policy')->getTable();
    Db::execute("RENAME TABLE $rules TO stack_before_upgrade, $cycles TO cycle_before_upgrade");
}
$edition->orderPaid(['id' => 400]);
if ($socket !== '') Db::execute("RENAME TABLE stack_before_upgrade TO $rules, cycle_before_upgrade TO $cycles");
expect(1, Storage::table('order_snapshot')->count(), 'capture before local upgrade');

Staff::assign(200, 102);
Staff::rate(300, 5000);
Ledger::capture(400);
expect(1, Storage::table('order_snapshot')->count(), 'repeat event is idempotent');
expect(2500, Ledger::statement(101)['earned'], 'first sale owner and rate are frozen');
expect(0, Ledger::statement(102)['earned'], 'ownership change preserves first owner’s commission');
$code = (string) Storage::table('staff')->where('id', 101)->value('invite_code');
request()->withMiddleware(['client_id' => 0, 'admin_id' => 0]);
Invitations::remember($code);
$cookies = app('cookie')->getCookie();
$token = $cookies['six_distribution_basic_invite'][0];
Db::name('client')->insertAll([['id' => 201, 'username' => '客户乙', 'create_time' => time()], ['id' => 202, 'username' => '客户丙', 'create_time' => time()]]);
request()->withCookie(['six_distribution_basic_invite' => $token]);
$secondCode = Storage::table('staff')->where('id', 102)->value('invite_code');
$reg = static function ($value) { return ['customfield'=>['sale_number'=>$value]]; };
expect(null, $edition->beforeClientRegister([]), 'ordinary registration is optional');
expect(null, $edition->beforeClientRegister($reg($code)), 'matching token accepted');
expect(400, $edition->beforeClientRegister($reg($secondCode))['status'], 'conflicting sales link rejected');
expect(400, $edition->beforeClientRegister($reg(['invalid']))['status'], 'malformed code rejected');
expect(400, $edition->beforeClientRegister($reg('101'))['status'], 'staff ID is not an invitation');
$edition->afterClientRegister(['id' => 201]);
expect(101, (int) Storage::table('owner')->where('client_id', 201)->value('staff_id'), 'valid link binds the new native client');
request()->withCookie([]);
$edition->afterClientRegister(['id'=>201] + $reg($secondCode));
expect(101, (int)Storage::table('owner')->where('client_id',201)->value('staff_id'), 'existing owner never overwritten');
$edition->afterClientRegister(['id'=>202] + $reg($secondCode));
expect(102, (int)Storage::table('owner')->where('client_id',202)->value('staff_id'), 'manual code assigns enabled staff');
Storage::table('owner')->where('client_id',202)->delete();
Staff::setStatus(102,false);
expect(400, $edition->beforeClientRegister($reg($secondCode))['status'], 'disabled code rejected');
Staff::setStatus(102,true);
request()->withCookie(['six_distribution_basic_invite' => $token . '0']);
$edition->afterClientRegister(['id' => 202]);
expect(0, (int) Storage::table('owner')->where('client_id', 202)->value('staff_id'), 'cookie signature rejects forged invitation');
request()->withCookie(['six_distribution_basic_invite' => $token])->withMiddleware(['admin_id' => 900]);
$edition->afterClientRegister(['id' => 202]);
expect(0, (int) Storage::table('owner')->where('client_id', 202)->value('staff_id'), 'staff-created client cannot consume a public invitation');
request()->withCookie([]);

Db::name('plugin')->where('id', 1)->update(['version' => SixDistribution::VERSION]);
$key = str_repeat('a', 32);
$id = Payouts::request(101, 2000, 'synthetic-account', $key);
expect($id, Payouts::request(101, 2000, 'synthetic-account', $key), 'request retry returns same row');
denied(static function () { Payouts::request(101, 600, 'synthetic-account', str_repeat('b', 32)); }, 'available balance is reserved');
denied(static function () use ($id) { Payouts::review(101, $id, 'approved', ''); }, 'employees cannot approve their own request');

Db::name('refund_record')->insert(['id' => 700, 'client_id' => 200, 'order_id' => 400, 'host_id' => 600,
    'refund_type' => 'order', 'status' => 'Refunding', 'amount' => '40.00',
    'refund_credit' => '40.00', 'refund_gateway' => '0.00', 'create_time' => time() + 2]);
expect(1, Ledger::statement(101)['holds'], 'pending refund marks commission for review');
denied(static function () use ($id) { Payouts::review(900, $id, 'approved', ''); }, 'pending refund blocks approval');
Db::name('refund_record')->where('id', 700)->update(['status' => 'Refunded']);
Db::name('order')->where('id', 400)->update(['refund_amount' => '40.00', 'status' => 'Refunded']);
expect(1500, Ledger::statement(101)['earned'], 'native refund reduced accumulated commission');
denied(static function () use ($id) { Payouts::review(900, $id, 'approved', ''); }, 'refund-reduced earnings cannot fund an old request');

Payouts::review(900, $id, 'rejected', '');
expect(0, Payouts::reserved(101), 'rejection releases reservation');
$id = Payouts::request(101, 1500, 'synthetic-account', str_repeat('c', 32));
Payouts::review(900, $id, 'approved', '');
Payouts::review(900, $id, 'paid', 'synthetic-reference');
expect('paid', (string) Storage::table('withdrawal')->where('id', $id)->value('state'), 'payment reference records final state');
expect(1500, Payouts::reserved(101), 'paid amount remains reserved');

Db::name('refund_record')->insert(['id' => 701, 'client_id' => 200, 'order_id' => 0, 'host_id' => 600,
    'refund_type' => 'addon', 'status' => 'Refunded', 'amount' => '10.00',
    'refund_credit' => '10.00', 'refund_gateway' => '0.00', 'create_time' => time() + 3]);
expect(1, Ledger::statement(101)['holds'], 'cross-period product refund stays held before finance review');
Ledger::resolveRefund(900, 400, 1200, 'synthetic native refund reconciliation #701');
expect(1200, Ledger::statement(101)['earned'], 'reviewed refund freezes conservative commission');
expect(0, Ledger::statement(101)['holds'], 'resolved refund no longer blocks unrelated orders');
Db::name('refund_record')->where('id', 701)->update(['refund_credit' => '20.00', 'amount' => '20.00']);
expect(1, Ledger::statement(101)['holds'], 'changed native refund invalidates old resolution');
Db::name('refund_record')->where('id', 701)->update(['refund_credit' => '0.00', 'refund_gateway' => '0.00']);
denied(static function () { Ledger::resolveRefund(900, 400, 1000, 'synthetic unresolved refund channels #701'); },
    'completed refund with unknown credit and gateway amounts cannot be resolved');
expect(1, Ledger::statement(101)['holds'], 'unknown refund destination keeps commission held');

$controllerName = CenterController::class;
$rules = [
    ['id' => 1, 'name' => $controllerName . '::overview'],
    ['id' => 2, 'name' => $controllerName . '::withdraw'],
    ['id' => 3, 'name' => $controllerName . '::review'],
];
Db::name('auth_rule')->insertAll($rules);
Db::name('auth')->insertAll([['id' => 1], ['id' => 2]]);
Db::name('auth_rule_link')->insertAll([
    ['auth_rule_id' => 1, 'auth_id' => 1], ['auth_rule_id' => 2, 'auth_id' => 1],
    ['auth_rule_id' => 1, 'auth_id' => 2], ['auth_rule_id' => 3, 'auth_id' => 2],
]);
Db::name('auth_link')->insertAll([['auth_id' => 1, 'admin_role_id' => 1], ['auth_id' => 2, 'admin_role_id' => 2]]);
Db::name('admin_role')->insertAll([['id' => 1], ['id' => 2]]);
Db::name('admin_role_link')->insertAll([
    ['admin_role_id' => 1, 'admin_id' => 101], ['admin_role_id' => 1, 'admin_id' => 102], ['admin_role_id' => 2, 'admin_id' => 900],
]);
$reflection = new ReflectionClass(CenterController::class);
$catalogGuard = $reflection->getMethod('nativeCatalogAccess');
expect(false, $catalogGuard->invoke($reflection->newInstanceWithoutConstructor(), 101), 'employee without native lists cannot gain customer search through plugin');

$controller = $reflection->newInstanceWithoutConstructor();
$requestField = $reflection->getProperty('request');
if (PHP_VERSION_ID < 80100) {
    $requestField->setAccessible(true);
}
$requestField->setValue($controller, request());

request()->withMiddleware(['admin_id' => 101])->withGet(['employee' => '102']);
$view = $controller->overview()->getData();
expect(200, $view['status'], 'employee sees personal page');
expect(101, $view['data']['personal']['staff_id'], 'request retry is scoped to the signed-in employee');
expect(null, $view['data']['review'], 'employee cannot inspect finance data through a request parameter');
expect([201], array_map('intval', $view['data']['personal']['customers']), 'employee only sees assigned customer');
expect(404, $controller->review()->getData()['status'], 'employee cannot call review directly');
expect(400, $edition->pluginCheckClientLimit(['client_id' => 200])['status'], 'staff cannot open another employee client detail');
expect(null, $edition->pluginCheckClientLimit(['client_id' => 201]), 'staff can open own client detail');
$clientQuery = Db::name('client')->alias('c')->field('c.id');
SalesScope::restrictClientQuery(['app' => 'admin', 'query' => $clientQuery]);
expect([201], array_map('intval', $clientQuery->column('id')), 'native client list is limited to assigned customers');
$orderQuery = Db::name('order')->alias('o')->field('o.id');
SalesScope::restrictQuery(['app' => 'admin', 'query' => $orderQuery], 'o');
expect(false, in_array(400, array_map('intval', $orderQuery->column('id')), true), 'native order list hides another employee order');

request()->withMiddleware(['admin_id' => 900])->withGet(['employee' => '101']);
$view = $controller->overview()->getData();
expect(200, $view['status'], 'finance role sees finance page');
expect(null, $edition->pluginCheckClientLimit(['client_id' => 200]), 'non-sales finance role keeps original client access');
expect(null, $view['data']['personal'], 'finance alone gives no employee identity');
expect(101, $view['data']['review']['balance']['employee'], 'finance sees selected employee earnings');
// Fifty older approved requests must not hide the next request awaiting review.
$queueStart = (int) Db::name('addon_six_distribution_basic_withdrawal')->max('id');
$queue = [];
for ($number = 1; $number <= 50; $number++) {
    $queue[] = ['staff_id' => 101, 'request_key' => sprintf('%032d', $number),
        'amount_cents' => 100, 'account' => 'synthetic-account', 'state' => 'approved',
        'requested_at' => $number, 'updated_at' => $number];
}
$queue[] = ['staff_id' => 102, 'request_key' => str_repeat('f', 32),
    'amount_cents' => 100, 'account' => 'synthetic-account', 'state' => 'pending',
    'requested_at' => 51, 'updated_at' => 51];
Db::name('addon_six_distribution_basic_withdrawal')->insertAll($queue);
request()->withGet(['employee' => '0', 'review_state' => 'pending', 'review_page' => '1']);
$view = $controller->overview()->getData();
expect(1, count($view['data']['review']['open']), 'pending request 51 visible on first filtered page');
expect('pending', $view['data']['review']['open'][0]['state'], 'pending state filter applied before limit');
$pendingMore = [];
for ($number = 52; $number <= 101; $number++) {
    $pendingMore[] = ['staff_id' => 102, 'request_key' => sprintf('%032d', $number),
        'amount_cents' => 100, 'account' => 'synthetic-account', 'state' => 'pending',
        'requested_at' => $number, 'updated_at' => $number];
}
Db::name('addon_six_distribution_basic_withdrawal')->insertAll($pendingMore);
request()->withGet(['employee' => '0', 'review_state' => 'pending', 'review_page' => '2']);
$view = $controller->overview()->getData();
expect(2, $view['data']['review']['page'], 'second pending page returned');
expect(1, count($view['data']['review']['open']), 'pending request 51 available on second page');
expect('pending', $view['data']['review']['open'][0]['state'], 'page two keeps the state filter');
request()->withGet(['employee' => '0', 'review_state' => 'approved', 'review_page' => '1']);
$view = $controller->overview()->getData();
expect(50, count($view['data']['review']['open']), 'approved page holds the first fifty');
request()->withGet(['employee' => '0', 'review_state' => 'approved', 'review_page' => '2']);
$view = $controller->overview()->getData();
expect(1, $view['data']['review']['page'], 'empty approved page falls back to last page');
expect(50, count($view['data']['review']['open']), 'fallback shows approved requests');
$closed = [];
for ($number = 102; $number <= 152; $number++) {
    $closed[] = ['staff_id' => 101, 'request_key' => sprintf('%032d', $number),
        'amount_cents' => 100, 'account' => 'synthetic-account', 'state' => 'paid',
        'reference' => 'fixture-receipt-'.$number, 'requested_at' => $number, 'updated_at' => $number];
}
Db::name('addon_six_distribution_basic_withdrawal')->insertAll($closed);
request()->withGet(['employee' => '0', 'review_state' => 'pending', 'review_page' => '1', 'closed_page' => '2']);
$view = $controller->overview()->getData();
expect(2, $view['data']['review']['closed_page'], 'paid history has second page');
expect(53, $view['data']['review']['closed_total'], 'history includes one rejection and 52 payments');
expect(['paid','paid','rejected'], array_column($view['data']['review']['closed'], 'state'), 'last page retains both previous decisions');
expect('fixture-receipt-102', $view['data']['review']['closed'][0]['reference'], 'older receipt is visible');
request()->withMiddleware(['admin_id' => 0]);
expect(401, $controller->overview()->getData()['status'], 'anonymous caller denied');
Db::name('addon_six_distribution_basic_withdrawal')->where('id', '>', $queueStart)->delete();

Db::name('order')->insert(['id' => 401, 'client_id' => 200, 'status' => 'Paid', 'amount' => '100.00',
    'refund_amount' => '0.00', 'type' => 'new', 'pay_time' => time() + 1]);
Db::name('order_item')->insert(['id' => 501, 'order_id' => 401, 'client_id' => 200, 'product_id' => 300,
    'host_id' => 601, 'type' => 'host', 'amount' => '100.00']);
denied(static function () { Ledger::restore(900, 401, 101, [300 => 2500], ''); },
    'missing payment-time evidence cannot be restored');
Ledger::restore(900, 401, 101, [300 => 2500], 'synthetic payment-time assignment and rate audit');
Ledger::restore(900, 401, 101, [300 => 2500], 'synthetic payment-time assignment and rate audit');
expect(10000, (int) Storage::table('order_snapshot')->where('order_id', 401)->value('amount_cents'),
    'restored order keeps its native paid amount in cents');
expect(101, (int) Storage::table('order_snapshot')->where('order_id', 401)->value('staff_id'),
    'recovery uses attested payment-time owner rather than current owner');
expect(2, (int) Storage::table('order_snapshot')->count(), 'repeat restoration is idempotent');

// A long-lived employee must still see and reconcile every frozen order.
$extraOrders = [];
$extraSnapshots = [];
for ($offset = 1; $offset <= 2500; $offset++) {
    $orderId = 1000 + $offset;
    $extraOrders[] = ['id' => $orderId, 'client_id' => 200, 'status' => 'Paid', 'amount' => '0.00',
        'refund_amount' => '0.00', 'type' => 'new', 'pay_time' => time() + 100];
    $extraSnapshots[] = ['order_id' => $orderId, 'staff_id' => 101, 'client_id' => 200,
        'paid_at' => time() + 100, 'amount_cents' => 0, 'items_json' => '[]', 'issue' => 'order_lines'];
    if (count($extraOrders) === 100) {
        Db::name('order')->insertAll($extraOrders);
        Storage::table('order_snapshot')->insertAll($extraSnapshots);
        $extraOrders = $extraSnapshots = [];
    }
}
$longLedger = Ledger::statement(101);
expect(2501, $longLedger['holds'], 'every historical held order is reconciled after 2500 snapshots');
expect(30, count($longLedger['orders']), 'recent list remains bounded after 2500 snapshots');

// One disputed order must not consume the separate, verified commission of the same employee.
Staff::assign(202, 102);
foreach ([402 => 602, 403 => 603] as $orderId => $hostId) {
    Db::name('order')->insert(['id' => $orderId, 'client_id' => 202, 'status' => 'Paid', 'amount' => '100.00',
        'refund_amount' => '0.00', 'type' => 'new', 'pay_time' => time() + 1]);
    Db::name('order_item')->insert(['id' => $orderId + 100, 'order_id' => $orderId, 'client_id' => 202,
        'product_id' => 300, 'host_id' => $hostId, 'type' => 'host', 'amount' => '100.00']);
    Ledger::capture($orderId);
}
Db::name('refund_record')->insert(['id' => 702, 'client_id' => 202, 'order_id' => 402, 'host_id' => 602,
    'refund_type' => 'order', 'status' => 'Refunding', 'amount' => '40.00',
    'refund_credit' => '40.00', 'refund_gateway' => '0.00', 'create_time' => time() + 2]);
$separate = Ledger::statement(102);
expect(1, $separate['holds'], 'unresolved order is still visible as a hold');
expect(5000, $separate['earned'], 'only the unrelated confirmed order contributes to earnings');
denied(static function () { Payouts::request(102, 5001, 'synthetic-account', str_repeat('d', 32)); },
    'request cannot exceed confirmed net earnings');
$separateId = Payouts::request(102, 4000, 'synthetic-account', str_repeat('e', 32));
expect($separateId, Payouts::request(102, 4000, 'synthetic-account', str_repeat('e', 32)),
    'confirmed earnings request remains idempotent alongside a hold');
Payouts::review(900, $separateId, 'approved', '');
expect(4000, Payouts::reserved(102), 'approved request reserves only confirmed funds');
Payouts::review(900, $separateId, 'paid', 'synthetic-payment-402');
expect(4000, Payouts::reserved(102), 'paid request remains deducted from confirmed funds');
denied(static function () { Payouts::request(102, 1001, 'synthetic-account', str_repeat('f', 32)); },
    'paid reservation prevents spending one cent beyond the remaining confirmed amount');
$remainingId = Payouts::request(102, 1000, 'synthetic-account', str_repeat('f', 32));
Payouts::review(900, $remainingId, 'approved', '');
expect(5000, Payouts::reserved(102), 'pending and paid reservations conserve the full confirmed amount');

// A paid event may freeze the correct owner and total before V10 finishes its order items.
Db::name('order')->insert(['id' => 404, 'client_id' => 200, 'status' => 'Paid', 'amount' => '50.00',
    'refund_amount' => '0.00', 'type' => 'new', 'pay_time' => time() + 1]);
Db::name('order_item')->insert(['id' => 504, 'order_id' => 404, 'client_id' => 200, 'product_id' => 300,
    'host_id' => 604, 'type' => 'host', 'amount' => '45.00']);
Ledger::capture(404);
expect('order_lines', Storage::table('order_snapshot')->where('order_id', 404)->value('issue'),
    'incomplete native lines freeze the payment facts');
Db::name('order_item')->insert(['id' => 505, 'order_id' => 404, 'client_id' => 200, 'product_id' => 300,
    'host_id' => 604, 'type' => 'host', 'amount' => '5.00']);
Ledger::capture(404);
expect('order_lines', Storage::table('order_snapshot')->where('order_id', 404)->value('issue'),
    'event replay cannot invent a historical rate');
$evidence = 'synthetic original payment-time owner and rate evidence';
denied(static function () use ($evidence) { Ledger::restore(900, 404, 101, [300 => 2500], $evidence); },
    'finance cannot retarget a frozen owner');
Db::name('order')->where('id', 404)->update(['amount' => '51.00']);
denied(static function () use ($evidence) { Ledger::restore(900, 404, 102, [300 => 2500], $evidence); },
    'finance cannot change the frozen paid amount');
Db::name('order')->where('id', 404)->update(['amount' => '50.00']);
$paidAt = (int) Storage::table('order_snapshot')->where('order_id', 404)->value('paid_at');
Db::name('order')->where('id', 404)->update(['pay_time' => $paidAt + 1]);
denied(static function () use ($evidence) { Ledger::restore(900, 404, 102, [300 => 2500], $evidence); },
    'finance cannot change the frozen payment time');
Db::name('order')->where('id', 404)->update(['pay_time' => $paidAt]);
denied(static function () use ($evidence) { Ledger::restore(900, 404, 102, [300 => 2500, 301 => 0], $evidence); },
    'attested products must match native lines');
Ledger::restore(900, 404, 102, [300 => 2500], $evidence);
Ledger::restore(900, 404, 102, [300 => 2500], $evidence);
expect(1, (int) Storage::table('recovery')->where('order_id', 404)->count(), 'same evidence remains idempotent');
expect(6250, Ledger::statement(102)['earned'], 'recovered 12.50 adds to existing 50.00 without changing it');
denied(static function () use ($evidence) { Ledger::restore(900, 404, 102, [300 => 5000], $evidence); },
    'different evidence cannot rewrite confirmed commission');
expect(2500, Ledger::statement(101)['earned'], 'existing confirmed commission is unchanged');

expect('销售甲', Staff::lookup('staff', '101')[0]['name'], 'native admin selection resolves name');
expect('客户乙', Staff::lookup('client', '客户乙')[0]['name'], 'native client search resolves name');
expect('云主机', Staff::lookup('product', '云主机')[0]['name'], 'native product search resolves name');
Staff::assignMany([201, 202], 101);
expect(101, (int) Storage::table('owner')->where('client_id', 202)->value('staff_id'), 'batch assignment persists');
denied(static function () { Staff::assignMany([201, 999], 102); }, 'batch rejects stale client atomically');
expect(101, (int) Storage::table('owner')->where('client_id', 201)->value('staff_id'), 'failed batch preserves prior owner');
expect('销售甲', Staff::management()['staff'][1]['name'] ?? '', 'configured members include native names');

Staff::policy(300, ['first' => '20', 'repeat' => '10', 'renew' => '5', 'upgrade' => '3'], 2);
Db::name('client')->insert(['id' => 203, 'username' => '客户丁', 'create_time' => time()]);
Staff::assign(203, 101);
foreach ([405 => time() + 1, 406 => time() + 2] as $orderId => $paidAt) {
    Db::name('order')->insert(['id' => $orderId, 'client_id' => 203, 'status' => 'Paid',
        'amount' => '100.00', 'refund_amount' => '0.00', 'type' => 'new', 'pay_time' => $paidAt]);
    Db::name('order_item')->insert(['id' => $orderId + 1000, 'order_id' => $orderId, 'client_id' => 203,
        'product_id' => 300, 'host_id' => $orderId + 200, 'type' => 'host', 'amount' => '100.00']);
    Ledger::capture($orderId);
}
$firstItems = json_decode(Storage::table('order_snapshot')->where('order_id', 405)->value('items_json'), true);
$repeatItems = json_decode(Storage::table('order_snapshot')->where('order_id', 406)->value('items_json'), true);
expect(2000, (int) $firstItems[1405]['rate'], 'first purchase freezes first rate');
expect(1000, (int) $repeatItems[1406]['rate'], 'repeat purchase freezes repeat rate');
Db::name('client')->insert(['id' => 204, 'username' => '客户戊', 'create_time' => time()]);
Staff::assign(204, 101);
$start = time() + 5;
foreach ([408 => $start, 407 => $start + 10] as $orderId => $paidAt) {
    Db::name('order')->insert(['id' => $orderId, 'client_id' => 204, 'status' => 'Paid',
        'amount' => '100.00', 'refund_amount' => '0.00', 'type' => 'new', 'pay_time' => $paidAt]);
    Db::name('order_item')->insert(['id' => $orderId + 1000, 'order_id' => $orderId, 'client_id' => 204,
        'product_id' => 300, 'host_id' => $orderId + 200, 'type' => 'host', 'amount' => '100.00']);
    Ledger::capture($orderId);
}
$laterPaid = json_decode(Storage::table('order_snapshot')->where('order_id', 407)->value('items_json'), true);
expect(1000, (int) $laterPaid[1407]['rate'], 'later payment remains repeat even when order ID is smaller');

expect(true, Ledger::statement(101)['holds'] >= 2, 'unexpired confirmation holds commission');
expect(2500, Ledger::statement(101)['earned'], 'confirmation prevents early withdrawal');
expect(2, Staff::management()['policies'][0]['confirm_days'], 'policy remains visible to manager');
Db::name('client')->insert(['id' => 205, 'username' => '客户己', 'create_time' => time()]);
Staff::assign(205, 101);
Staff::cyclePolicy(300, '月付', 'first', '30', '10', true);
Db::name('host')->insert(['id' => 709, 'client_id' => 205, 'product_id' => 300,
    'billing_cycle_name' => '月付', 'billing_cycle_time' => 2419200]);
Db::name('order')->insert(['id' => 409, 'client_id' => 205, 'status' => 'Paid', 'amount' => '100.00',
    'refund_amount' => '0.00', 'type' => 'new', 'pay_time' => time() + 2]);
Db::name('order_item')->insert(['id' => 1409, 'order_id' => 409, 'client_id' => 205,
    'product_id' => 300, 'host_id' => 709, 'type' => 'host', 'amount' => '100.00']);
Ledger::capture(409);
$cycleItem = json_decode(Storage::table('order_snapshot')->where('order_id', 409)->value('items_json'), true)[1409];
expect(3000, (int) $cycleItem['rate'], 'month-specific first purchase rate frozen');
expect(1000, (int) $cycleItem['reward_cents'], 'month-specific reward frozen');
expect('月付', $cycleItem['cycle_name'], 'stable host cycle name frozen');
Ledger::capture(409);
expect(1, (int) Storage::table('order_snapshot')->where('order_id', 409)->count(), 'repeated paid event does not duplicate reward');
Staff::cyclePolicy(300, '月付', 'repeat', '40', '10', false);
Db::name('host')->insert(['id' => 710, 'client_id' => 205, 'product_id' => 300,
    'billing_cycle_name' => '月付', 'billing_cycle_time' => 2592000]);
Db::name('order')->insert(['id' => 410, 'client_id' => 205, 'status' => 'Paid', 'amount' => '100.00',
    'refund_amount' => '0.00', 'type' => 'new', 'pay_time' => time() + 3]);
Db::name('order_item')->insert(['id' => 1410, 'order_id' => 410, 'client_id' => 205,
    'product_id' => 300, 'host_id' => 710, 'type' => 'host', 'amount' => '100.00']);
Ledger::capture(410);
$disabledItem = json_decode(Storage::table('order_snapshot')->where('order_id', 410)->value('items_json'), true)[1410];
expect(1000, (int) $disabledItem['rate'], 'disabled cycle rule falls back to repeat rate');
expect(0, (int) $disabledItem['reward_cents'], 'disabled cycle rule grants no new reward');
$refund409 = ['status' => 'Refunded', 'refund_type' => 'order', 'host_id' => 709, 'client_id' => 205,
    'refund_credit' => '50.00', 'refund_gateway' => '0.00', 'amount' => '50.00'];
expect(2000, OrderFacts::current([1409 => $cycleItem], [$refund409], ['status' => 'Refunded',
    'client_id' => 205, 'amount' => '100.00', 'refund_amount' => '50.00'], 205, 10000)['cents'],
    'half refund removes half rate commission and frozen reward');


expect(['exclude_discounted'=>0,'exclude_other_owner'=>0], Staff::stacking(time()), 'default stacks both rewards');
$rejected=false;
try { Staff::saveStacking(900, 'yes', '1'); } catch (DomainException $e) { $rejected=true; }
expect(true, $rejected, 'invalid setting rejected');
Staff::saveStacking(900, '1', '0');
$at = time() + 4;
expect(1, Staff::stacking($at)['exclude_discounted'], 'rule stored');
expect(0, Staff::stacking(1)['exclude_discounted'], 'does not reprice old payments');
$staff = (int) Storage::table('owner')->where('client_id',205)->value('staff_id');
$beforeRule = Ledger::statement($staff);
Db::name('order')->insert(['id'=>411,'client_id'=>205,'status'=>'Paid','amount'=>'90.00',
    'refund_amount'=>'0.00','type'=>'new','pay_time'=>$at]);
foreach (['host'=>'100.00','manual'=>'-10.00'] as $type=>$amount) {
    Db::name('order_item')->insert(['id'=>$type==='host'?1411:1412,'order_id'=>411,'client_id'=>205,
        'product_id'=>300,'host_id'=>710,'type'=>$type,'amount'=>$amount]);
}
Ledger::capture(411);
Staff::saveStacking(900,'0','0');
Ledger::capture(411);
expect('excluded_discount',Storage::table('order_snapshot')->where('order_id',411)->value('issue'),'payment exclusion is final');
$afterRule=Ledger::statement($staff);
expect($beforeRule['holds'],$afterRule['holds'],'excluded order needs no manual review');
expect($beforeRule['earned'],$afterRule['earned'],'excluded order cannot be paid on replay');
echo "PASS merchant exclusions, legacy defaults and frozen payments\n";

if ($socket !== '') {
    $edition->uninstall();
    expect(2512, (int) Storage::table('order_snapshot')->count(), 'uninstall retains plugin records');
    foreach (['withdrawal', 'recovery', 'refund_resolution', 'order_snapshot', 'stack_policy', 'cycle_policy', 'rate_policy', 'rate', 'owner', 'staff'] as $name) {
        Db::execute('DROP TABLE `' . Storage::table($name)->getTable() . '`');
    }
}

echo 'V10 ORM synthetic invitation, accounting and permission flows passed (' . ($socket === '' ? 'SQLite' : 'MySQL') . ").\n";
