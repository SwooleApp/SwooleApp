<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Pool\Exceptions;

/**
 * Every connection of the pool is borrowed and none was returned within the wait timeout.
 */
class PoolTimeoutException extends PoolException
{
}
