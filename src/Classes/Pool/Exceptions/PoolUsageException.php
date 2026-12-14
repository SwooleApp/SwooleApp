<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Pool\Exceptions;

/**
 * The pool is used in a way that would share or leak connections: outside a coroutine,
 * in another process after a fork, or with a connection that does not belong to it.
 */
class PoolUsageException extends PoolException
{
}
