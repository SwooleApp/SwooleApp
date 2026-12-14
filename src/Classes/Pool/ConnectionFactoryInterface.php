<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Pool;

/**
 * Opens, checks, resets and closes the connections of one pool.
 *
 * The pool calls the factory only inside the worker process that owns the pool,
 * so a connection is never created before the Swoole server forks its workers.
 */
interface ConnectionFactoryInterface
{
    /**
     * Opens a new connection. An exception means the connection could not be opened;
     * the pool frees the slot and passes the exception to the caller.
     */
    public function create(): object;

    /**
     * Called before an idle connection is given out again. Returning false makes the
     * pool close the connection and open a new one instead.
     */
    public function isUsable(object $connection): bool;

    /**
     * Called when a connection returns to the pool: brings it back to a clean state
     * (for example rolls back a transaction left open). An exception makes the pool
     * discard the connection instead of reusing it.
     */
    public function reset(object $connection): void;

    /**
     * Closes a connection the pool no longer keeps. Must not throw.
     */
    public function close(object $connection): void;
}
