<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Pool;

/**
 * A snapshot of one pool in the current worker process.
 */
final class PoolStats
{
    public function __construct(
        /** Maximum number of connections. */
        public readonly int $size,
        /** Connections currently open: idle plus borrowed. */
        public readonly int $open,
        /** Open connections waiting in the pool. */
        public readonly int $idle,
        /** Connections given out and not yet returned. */
        public readonly int $borrowed,
        /** Coroutines waiting for a free connection. */
        public readonly int $waiting,
        public readonly bool $closed,
    ) {
    }

    /**
     * @return array{size: int, open: int, idle: int, borrowed: int, waiting: int, closed: bool}
     */
    public function toArray(): array
    {
        return [
            'size' => $this->size,
            'open' => $this->open,
            'idle' => $this->idle,
            'borrowed' => $this->borrowed,
            'waiting' => $this->waiting,
            'closed' => $this->closed,
        ];
    }
}
