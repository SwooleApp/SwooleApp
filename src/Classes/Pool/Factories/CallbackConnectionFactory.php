<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Pool\Factories;

use Sidalex\SwooleApp\Classes\Pool\ConnectionFactoryInterface;

/**
 * A connection factory built from closures, for clients without a dedicated factory.
 *
 * ```php
 * new CallbackConnectionFactory(
 *     create: fn () => new MyClient($host),
 *     isUsable: fn (MyClient $c) => $c->connected,
 *     close: fn (MyClient $c) => $c->disconnect(),
 * );
 * ```
 */
final class CallbackConnectionFactory implements ConnectionFactoryInterface
{
    /**
     * @param \Closure(): object          $create
     * @param (\Closure(object): bool)|null $isUsable defaults to "always usable"
     * @param (\Closure(object): void)|null $reset    defaults to "nothing to reset"
     * @param (\Closure(object): void)|null $close    defaults to "let the garbage collector close it"
     */
    public function __construct(
        private readonly \Closure $create,
        private readonly ?\Closure $isUsable = null,
        private readonly ?\Closure $reset = null,
        private readonly ?\Closure $close = null,
    ) {
    }

    public function create(): object
    {
        $connection = ($this->create)();
        if (!is_object($connection)) {
            throw new \UnexpectedValueException(sprintf(
                'The connection factory must return an object, got %s.',
                get_debug_type($connection),
            ));
        }

        return $connection;
    }

    public function isUsable(object $connection): bool
    {
        return $this->isUsable === null || (bool) ($this->isUsable)($connection);
    }

    public function reset(object $connection): void
    {
        if ($this->reset !== null) {
            ($this->reset)($connection);
        }
    }

    public function close(object $connection): void
    {
        if ($this->close !== null) {
            ($this->close)($connection);
        }
    }
}
