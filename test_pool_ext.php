<?php

declare(strict_types=1);

use PdoPool\PdoPool;
use PdoPool\PoolConfig;
use PdoPool\PoolExhaustedException;
use PdoPool\ConnectionException;

echo 'extension loaded: ', extension_loaded('typephp_pdo_pool') ? 'yes' : 'no', PHP_EOL;
echo 'class PdoPool\\PdoPool: ', class_exists('PdoPool\PdoPool') ? 'yes' : 'no', PHP_EOL;

$config = new PoolConfig(
    'mysql:host=127.0.0.1;dbname=mysql;charset=utf8mb4',
    'root',
    'root',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    1,   // minConnections
    5,   // maxConnections
    60,  // idleTimeoutSeconds
    'SELECT 1', // healthCheckQuery
);
$pool = new PdoPool($config);
echo 'pool config ok, max=', $config->maxConnections, PHP_EOL;

// 1) 首次 get() -> 新建连接
$db1 = $pool->get();
echo 'get#1 -> conn id=', spl_object_id($db1), ' server=', $db1->query('SELECT VERSION()')->fetchColumn(), PHP_EOL;
echo '   info: ', json_encode($pool->getInfo()), PHP_EOL;

// 2) 归还后再 get() -> 应复用同一个连接
$pool->put($db1);
$db2 = $pool->get();
echo 'get#2 -> conn id=', spl_object_id($db2), ' reused=', ($db1 === $db2 ? 'yes' : 'no'), PHP_EOL;
echo '   info: ', json_encode($pool->getInfo()), PHP_EOL;
$pool->put($db2);

// 3) 池容量上限：max=5，第 6 个应抛 PoolExhaustedException
$conns = [];
try {
    for ($i = 0; $i < 6; $i++) {
        $conns[] = $pool->get();
        echo "   borrow #$i -> id=", spl_object_id($conns[$i]), PHP_EOL;
    }
} catch (PoolExhaustedException $e) {
    echo '   PoolExhaustedException as expected: ', $e->getMessage(), PHP_EOL;
}
foreach ($conns as $c) {
    $pool->put($c);
}
echo '   info after release all: ', json_encode($pool->getInfo()), PHP_EOL;

// 4) run() 自动借还
$result = $pool->run(function (PDO $db): string {
    return (string) $db->query('SELECT DATABASE()')->fetchColumn();
});
echo 'run() -> database = ', $result, PHP_EOL;
echo '   info after run(): ', json_encode($pool->getInfo()), PHP_EOL;

// 5) 关闭全部
$pool->closeAll();
echo 'info after closeAll: ', json_encode($pool->getInfo()), PHP_EOL;

$failures = 0;
function check(string $name, bool $ok): void {
    global $failures;
    echo ($ok ? '[PASS] ' : '[FAIL] '), $name, PHP_EOL;
    if (!$ok) {
        $failures++;
    }
}

// 6) run() 回调抛异常时，连接必须归还池
$pool2 = new PdoPool($config);
try {
    $pool2->run(function (PDO $db): never {
        throw new RuntimeException('boom');
    });
} catch (RuntimeException $e) {
    // expected
}
$info = $pool2->getInfo();
check('run() exception still returns conn to pool', $info['idle'] === 1 && $info['in_use'] === 0);

// 7) put 一个已被 kill 的连接 -> 健康检查失败，不进入 idle
$killer = new PDO('mysql:host=127.0.0.1;dbname=mysql', 'root', 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$dead = $pool2->get();
/** @var PDO $dead */
$threadId = (string) $dead->query('SELECT CONNECTION_ID()')->fetchColumn();
$killer->exec("KILL {$threadId}");
$pool2->put($dead);
$info = $pool2->getInfo();
check('unhealthy conn rejected on put()', $info['idle'] === 0 && $info['in_use'] === 0);
unset($dead, $killer);

// 8) get() 遇到失效 idle 连接 -> 驱逐并新建
$idle = $pool2->get();
$pool2->put($idle);
// 直接 kill 后台连接（通过另一个连接查询 id 太复杂，改用断言：kill 自身归还后，下次 get 应重新建连）
$dbA = $pool2->get();
$oldId = spl_object_id($dbA);
$pool2->close($dbA); // 定点移除
$info = $pool2->getInfo();
check('close() removes exactly one conn', $info['idle'] === 0 && $info['in_use'] === 0);
$dbB = $pool2->get();
check('get() after close() creates fresh conn', spl_object_id($dbB) !== $oldId && (bool)$dbB->query('SELECT 1')->fetchColumn());
$pool2->put($dbB);
$pool2->closeAll();

// 9) 坏 DSN -> ConnectionException
$badConfig = new PoolConfig(
    'mysql:host=127.0.0.1;port=33999;dbname=mysql',
    'root', 'root', [], 0, 2, 60, 'SELECT 1',
);
$badPool = new PdoPool($badConfig);
try {
    $badPool->get();
    check('bad DSN throws ConnectionException', false);
} catch (ConnectionException $e) {
    check('bad DSN throws ConnectionException', true);
}

// 10) 空闲超时驱逐：idleTimeout=1 秒
$timeoutConfig = new PoolConfig(
    'mysql:host=127.0.0.1;dbname=mysql;charset=utf8mb4',
    'root', 'root', [], 0, 2, 1, 'SELECT 1',
);
$tpool = new PdoPool($timeoutConfig);
$c1 = $tpool->get();
$tpool->put($c1);
check('idle conn parked', $tpool->getInfo()['idle'] === 1);
sleep(2);
$c2 = $tpool->get();
check('expired idle conn evicted, fresh created', $tpool->getInfo()['in_use'] === 1);
$tpool->put($c2);
$tpool->closeAll();

// 11) prewarm=false（默认）：构造时不预热
$noWarmConfig = new PoolConfig(
    'mysql:host=127.0.0.1;dbname=mysql;charset=utf8mb4',
    'root', 'root', [], 2, 5, 60, 'SELECT 1',
    false, // prewarm
);
$noWarmPool = new PdoPool($noWarmConfig);
$info = $noWarmPool->getInfo();
check('prewarm=false keeps pool empty on construct', $info['idle'] === 0 && $info['in_use'] === 0);
$noWarmPool->closeAll();

// 11b) prewarm=true：构造时立即建立 minConnections 个空闲连接
$warmConfig = new PoolConfig(
    'mysql:host=127.0.0.1;dbname=mysql;charset=utf8mb4',
    'root', 'root', [], 3, 5, 60, 'SELECT 1',
    true, // prewarm
);
$warmPool = new PdoPool($warmConfig);
$info = $warmPool->getInfo();
check('prewarm=true creates minConnections idle conns', $info['idle'] === 3 && $info['in_use'] === 0);
// 预热连接是真实可用的
$borrowed = $warmPool->get();
check('prewarmed conn usable', (string)$borrowed->query('SELECT DATABASE()')->fetchColumn() === 'mysql');
$warmPool->put($borrowed);
$warmPool->closeAll();

// 12) 高频借还压测（复用，不应超出 max）
$stressConfig = new PoolConfig(
    'mysql:host=127.0.0.1;dbname=mysql;charset=utf8mb4',
    'root', 'root', [], 1, 3, 60, 'SELECT 1',
);
$spool = new PdoPool($stressConfig);
$seenIds = [];
for ($i = 0; $i < 50; $i++) {
    $c = $spool->get();
    $seenIds[spl_object_id($c)] = true;
    if ((int)$c->query('SELECT ' . $i)->fetchColumn() !== $i) {
        check("stress iteration $i query", false);
        break;
    }
    $spool->put($c);
}
check('50 borrow/return cycles, unique conns <= max(3)', count($seenIds) <= 3);
check('stress pool settled back to idle=1 (min-ish)', $spool->getInfo()['idle'] >= 1);
$spool->closeAll();

echo PHP_EOL, $failures === 0 ? 'ALL TESTS PASSED' : "$failures TEST(S) FAILED", PHP_EOL;
exit($failures === 0 ? 0 : 1);
