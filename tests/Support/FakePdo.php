<?php

namespace PdoPool\Test\Support;

/**
 * A stand-in for \PDO that needs no database driver. It records calls and can
 * be toggled "unhealthy" so the pool's health-check path can be exercised
 * without a real server.
 */
final class FakeStatement
{
    public function fetchAll(int $mode = 0): array
    {
        return [];
    }

    public function fetch(int $mode = 0): mixed
    {
        return null;
    }

    public function execute(array $params = []): bool
    {
        return true;
    }

    public function closeCursor(): bool
    {
        return true;
    }
}

final class FakePdo
{
    public bool $closed = false;

    public int $queryCalls = 0;

    private bool $healthy;

    /** @var array<int,mixed> */
    public array $options;

    public function __construct(array $options = [], bool $healthy = true)
    {
        $this->options = $options;
        $this->healthy = $healthy;
    }

    public function query(string $sql): mixed
    {
        $this->queryCalls++;
        if ($this->closed || !$this->healthy) {
            throw new \RuntimeException('query on dead connection');
        }
        return new FakeStatement();
    }

    public function exec(string $sql): int
    {
        return 0;
    }

    public function prepare(string $sql, array $options = []): FakeStatement
    {
        return new FakeStatement();
    }

    public function beginTransaction(): bool
    {
        return true;
    }

    public function commit(): bool
    {
        return true;
    }

    public function rollBack(): bool
    {
        return true;
    }

    public function inTransaction(): bool
    {
        return false;
    }

    public function lastInsertId(): string
    {
        return '0';
    }

    /** @return array<int,mixed> */
    public function errorInfo(): array
    {
        return [];
    }

    public function getAttribute(int $attribute): mixed
    {
        return null;
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        return true;
    }

    public function quote(string $string, int $type = 0): string
    {
        return "'" . str_replace("'", "\\'", $string) . "'";
    }

    public function markUnhealthy(): void
    {
        $this->healthy = false;
    }
}
