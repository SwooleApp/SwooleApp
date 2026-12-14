<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Pool;

/**
 * Bookkeeping of one open connection inside {@see ConnectionPool}.
 *
 * @internal
 */
final class PooledConnectionState
{
    public function __construct(
        public float $createdAt,
        public float $lastUsedAt,
        public bool $borrowed = false,
    ) {
    }
}
