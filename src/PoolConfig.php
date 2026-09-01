<?php

declare(strict_types=1);

namespace PdoPool;

use InvalidArgumentException;

/**
 * Immutable-ish configuration for a PdoPool.
 *
 * Pass it to the PdoPool constructor. All fields have sensible defaults so a
 * minimal `new PoolConfig(dsn: 'mysql:host=...')` is enough for most cases.
 */
final class PoolConfig
{
    public function __construct(
        public string $dsn,
        public string $username = '',
        public string $password = '',
        public array $options = [],
        public int $minConnections = 1,
        public int $maxConnections = 10,
        public int $idleTimeoutSeconds = 60,
        public string $healthCheckQuery = 'SELECT 1',
        public bool $prewarm = false,
    ) {
        if ($maxConnections < 1) {
            throw new InvalidArgumentException('maxConnections must be >= 1');
        }
        if ($minConnections > $maxConnections) {
            throw new InvalidArgumentException('minConnections cannot exceed maxConnections');
        }
    }
}
