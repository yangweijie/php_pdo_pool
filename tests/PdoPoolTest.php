<?php

use PdoPool\ConnectionException;
use PdoPool\PdoPool;
use PdoPool\PoolConfig;
use PdoPool\PoolExhaustedException;
use PdoPool\Test\Support\FakePdo;

beforeEach(function () {
    $this->created = [];
    $this->closed = [];

    $this->factory = function (string $dsn, string $username, string $password, array $options): object {
        $conn = new FakePdo($options);
        $this->created[] = $conn;
        return $conn;
    };

    $this->closer = function (object $conn): void {
        $this->closed[] = $conn;
    };

    $this->pool = new PdoPool(
        new PoolConfig(dsn: 'sqlite::memory:'),
        $this->factory,
        $this->closer,
    );
});

test('acquires a brand new connection when the pool is empty', function () {
    $conn = $this->pool->get();

    expect($conn)->toBeInstanceOf(FakePdo::class);
    expect($this->pool->getInfo()['idle'])->toBe(0);
    expect($this->pool->getInfo()['in_use'])->toBe(1);
    expect($this->created)->toHaveCount(1);
});

test('reuses an idle connection after it is released', function () {
    $first = $this->pool->get();
    $this->pool->put($first);

    expect($this->pool->getInfo()['idle'])->toBe(1);

    $second = $this->pool->get();

    expect($second)->toBe($first);
    expect($this->created)->toHaveCount(1);
    expect($this->pool->getInfo()['in_use'])->toBe(1);
});

test('throws PoolExhaustedException when maxConnections is reached', function () {
    $pool = new PdoPool(
        new PoolConfig(dsn: 'sqlite::memory:', maxConnections: 1),
        $this->factory,
        $this->closer,
    );

    $pool->get();
    expect(fn () => $pool->get())->toThrow(PoolExhaustedException::class);
});

test('run() returns the callback result and always releases the connection', function () {
    $result = $this->pool->run(function (object $conn): string {
        return $conn->query('SELECT 1') !== false ? 'ok' : 'no';
    });

    expect($result)->toBe('ok');
    expect($this->pool->getInfo()['in_use'])->toBe(0);
    expect($this->pool->getInfo()['idle'])->toBe(1);
});

test('discards an unhealthy connection on release instead of pooling it', function () {
    $dead = new FakePdo([], healthy: false);

    $this->pool->put($dead);

    expect($this->pool->getInfo()['idle'])->toBe(0);
    expect($this->closed)->toContain($dead);
});

test('discards an idle connection that goes bad before reuse', function () {
    $healthy = new FakePdo([], healthy: true);
    $this->pool->put($healthy);
    $healthy->markUnhealthy();

    $conn = $this->pool->get();

    expect($conn)->not->toBe($healthy);
    expect($this->closed)->toContain($healthy);
    expect($this->pool->getInfo()['in_use'])->toBe(1);
});

test('evicts idle connections that exceeded the idle timeout', function () {
    $pool = new PdoPool(
        new PoolConfig(dsn: 'sqlite::memory:', idleTimeoutSeconds: 1),
        $this->factory,
        $this->closer,
    );

    $old = $pool->get();
    $pool->put($old);

    sleep(2);

    $fresh = $pool->get();

    expect($fresh)->not->toBe($old);
    expect($this->closed)->toContain($old);
});

test('close() removes a single connection from the pool', function () {
    $conn = $this->pool->get();
    $this->pool->close($conn);

    expect($this->closed)->toContain($conn);
    expect($this->pool->getInfo()['in_use'])->toBe(0);
});

test('closeAll() physically closes every held connection', function () {
    $a = $this->pool->get();
    $b = $this->pool->get();
    $this->pool->put($a);

    $this->pool->closeAll();

    expect($this->closed)->toContain($a);
    expect($this->closed)->toContain($b);
    expect($this->pool->getInfo()['in_use'])->toBe(0);
    expect($this->pool->getInfo()['idle'])->toBe(0);
});

test('rejects invalid pool configuration', function () {
    expect(fn () => new PoolConfig(dsn: 'x', maxConnections: 0))
        ->toThrow(\InvalidArgumentException::class);
});

test('wraps factory failures in ConnectionException', function () {
    $failing = function (): object {
        throw new \RuntimeException('connection refused');
    };

    $pool = new PdoPool(
        new PoolConfig(dsn: 'sqlite::memory:'),
        \Closure::fromCallable($failing),
        $this->closer,
    );

    expect(fn () => $pool->get())->toThrow(ConnectionException::class);
});

test('integration: real PDO connection works end to end', function () {
    if (!extension_loaded('pdo_sqlite')) {
        $this->markTestSkipped('pdo_sqlite is not available');
    }

    $pool = new PdoPool(new PoolConfig(dsn: 'sqlite::memory:'));

    // All SQL must run on the same borrowed connection: an in-memory SQLite
    // database is per-connection, so a second connection would be empty.
    $rows = $pool->run(function (\PDO $c): array {
        $c->exec('CREATE TABLE t (id INTEGER)');
        $c->exec('INSERT INTO t VALUES (1), (2)');
        return $c->query('SELECT id FROM t ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    });

    expect($rows)->toBe([['id' => 1], ['id' => 2]]);
});
