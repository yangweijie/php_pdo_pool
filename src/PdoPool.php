<?php

declare(strict_types=1);

namespace PdoPool;

use Closure;
use PDO;
use Throwable;

/**
 * A small, dependency-free PDO connection pool.
 *
 * The pool keeps already-open PDO connections idle and hands them out on
 * demand, creating new ones only when the pool is empty and maxConnections has
 * not been reached. Connections are validated with a cheap query before being
 * reused, and idle connections older than idleTimeoutSeconds are dropped on the
 * next acquire.
 *
 * This class is intentionally written as a plain (non-#[Native]) TypePHP class
 * so it can hold PDO objects (Zend objects) and be called dynamically. The same
 * source compiles to a PHP extension via `tpc --mode=ext` and runs unchanged
 * under normal PHP for unit testing.
 */
final class PdoPool
{
    private PoolConfig $config;

    /** @var Closure(string,string,string,array):object */
    private Closure $factory;

    private ?Closure $closer;

    /** Idle connections with the timestamp they were returned. */
    private array $idle = [];

    /** Connections currently handed out, keyed by object id. */
    private array $inUse = [];

    /**
     * @param PoolConfig      $config  Pool settings.
     * @param Closure|null    $factory Creates a connection. Signature:
     *     (string $dsn, string $user, string $pass, array $options): object
     *     Defaults to `new \PDO(...)`.
     * @param Closure|null    $closer  Optional hook called with a connection
     *     when the pool physically closes it (used for tests / custom cleanup).
     */
    public function __construct(
        PoolConfig $config,
        ?Closure   $factory = null,
        ?Closure   $closer = null,
    ) {
        $this->config = $config;
        $this->factory = $factory ?? static function (string $dsn, string $username, string $password, array $options): object {
            return new PDO($dsn, $username, $password, $options);
        };
        $this->closer = $closer;

        if ($this->config->prewarm && $this->config->minConnections > 0) {
            for ($i = 0; $i < $this->config->minConnections; $i++) {
                try {
                    $conn = ($this->factory)(
                        $this->config->dsn,
                        $this->config->username,
                        $this->config->password,
                        $this->config->options,
                    );
                } catch (Throwable $e) {
                    throw new ConnectionException(
                        'Failed to create PDO connection during prewarm: ' . $e->getMessage(),
                        0,
                        $e,
                    );
                }
                $this->idle[] = ['conn' => $conn, 'since' => microtime(true)];
            }
        }
    }

    /**
     * Acquire a connection. Reuses a healthy idle one when possible, otherwise
     * creates a new connection unless the pool is exhausted.
     *
     * @return object A PDO (or whatever the factory returns).
     * @throws PoolExhaustedException When no connection is free.
     * @throws ConnectionException   When the factory fails to connect.
     */
    public function get(): object
    {
        $this->evictExpired();

        while ($this->idle !== []) {
            $entry = array_pop($this->idle);
            $conn = $entry['conn'];
            if ($this->isHealthy($conn)) {
                $this->inUse[$this->id($conn)] = $conn;
                return $conn;
            }
            $this->physicalClose($conn);
        }

        if ($this->openCount() >= $this->config->maxConnections) {
            throw new PoolExhaustedException(
                'Connection pool exhausted: max ' . $this->config->maxConnections . ' reached',
            );
        }

        try {
            $conn = ($this->factory)(
                $this->config->dsn,
                $this->config->username,
                $this->config->password,
                $this->config->options,
            );
        } catch (Throwable $e) {
            throw new ConnectionException(
                'Failed to create PDO connection: ' . $e->getMessage(),
                0,
                $e,
            );
        }

        $this->inUse[$this->id($conn)] = $conn;
        return $conn;
    }

    /**
     * Return a connection to the pool. The connection is validated; an
     * unhealthy one is physically closed instead of being reused.
     */
    public function put(object $conn): void
    {
        $id = $this->id($conn);
        unset($this->inUse[$id]);

        if (!$this->isHealthy($conn)) {
            $this->physicalClose($conn);
            return;
        }

        $this->idle[] = ['conn' => $conn, 'since' => microtime(true)];
    }

    /**
     * Run a callback with a borrowed connection, always returning it to the
     * pool afterwards (even when the callback throws).
     *
     * @template T
     * @param Closure(object):T $fn
     * @return T
     */
    public function run(Closure $fn): mixed
    {
        $conn = $this->get();
        try {
            return $fn($conn);
        } finally {
            $this->put($conn);
        }
    }

    /**
     * Remove a single connection from the pool and physically close it.
     */
    public function close(object $conn): void
    {
        $id = $this->id($conn);
        unset($this->inUse[$id]);
        foreach ($this->idle as $i => $entry) {
            if ($this->id($entry['conn']) === $id) {
                unset($this->idle[$i]);
                $this->idle = array_values($this->idle);
                break;
            }
        }
        $this->physicalClose($conn);
    }

    /**
     * Physically close every connection the pool currently holds.
     */
    public function closeAll(): void
    {
        foreach ($this->inUse as $conn) {
            $this->physicalClose($conn);
        }
        foreach ($this->idle as $entry) {
            $this->physicalClose($entry['conn']);
        }
        $this->inUse = [];
        $this->idle = [];
    }

    /**
     * Snapshot of pool usage, useful for metrics / debugging.
     *
     * @return array{idle:int,in_use:int,max:int}
     */
    public function getInfo(): array
    {
        return [
            'idle' => count($this->idle),
            'in_use' => count($this->inUse),
            'max' => $this->config->maxConnections,
        ];
    }

    private function isHealthy(object $conn): bool
    {
        $sql = $this->config->healthCheckQuery;
        if ($sql === '') {
            return true;
        }
        try {
            $stmt = $conn->query($sql);
            return $stmt !== false;
        } catch (Throwable $e) {
            return false;
        }
    }

    private function evictExpired(): void
    {
        $timeout = $this->config->idleTimeoutSeconds;
        if ($timeout <= 0) {
            return;
        }
        $now = microtime(true);
        $kept = [];
        foreach ($this->idle as $entry) {
            if (($now - $entry['since']) >= $timeout) {
                $this->physicalClose($entry['conn']);
            } else {
                $kept[] = $entry;
            }
        }
        $this->idle = $kept;
    }

    private function physicalClose(object $conn): void
    {
        if ($this->closer !== null) {
            ($this->closer)($conn);
        }
        // PDO has no explicit close(); dropping the last reference lets the
        // driver free the underlying connection during GC.
    }

    private function openCount(): int
    {
        return count($this->idle) + count($this->inUse);
    }

    private function id(object $conn): int
    {
        return spl_object_id($conn);
    }
}
