<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Pool\Exceptions;

/**
 * The pool was closed (usually because the worker is stopping) and gives out no more connections.
 */
class PoolClosedException extends PoolException
{
}
