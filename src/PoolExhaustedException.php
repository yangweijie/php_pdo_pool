<?php

declare(strict_types=1);

namespace PdoPool;

/**
 * Thrown when every pooled connection is in use and the pool has reached
 * maxConnections, so a new connection cannot be created.
 */
final class PoolExhaustedException extends \RuntimeException
{
}
