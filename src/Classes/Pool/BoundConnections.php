<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Pool;

/**
 * Connections bound to one coroutine by {@see PoolRegistry::connection()}.
 *
 * @internal
 */
final class BoundConnections
{
    /** @var array<string, array{pool: ConnectionPool, connection: object}> */
    public array $connections = [];
}
