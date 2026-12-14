<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Worker;

use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

/**
 * Tells the background coroutines of a worker that the worker is stopping.
 *
 * A worker can only exit when all its coroutines have finished. A coroutine that sleeps with
 * `Coroutine::sleep()` cannot be woken, so the worker waits for `max_wait_time` and is then
 * killed with "all coroutines are asleep - deadlock". Background loops should sleep with
 * {@see sleep()} instead: it returns as soon as the worker starts to stop.
 *
 * ```php
 * while ($stop->sleep(5.0)) {
 *     $this->doWork();
 * }
 * ```
 *
 * The application creates one signal per worker and stops it on `workerExit`.
 */
final class StopSignal
{
    private bool $stopped = false;

    private ?Channel $channel = null;

    /**
     * Sleeps for the given number of seconds, or less if the worker starts to stop.
     *
     * @return bool true if the full time passed, false if the worker is stopping
     */
    public function sleep(float $seconds): bool
    {
        if ($this->stopped) {
            return false;
        }
        if ($seconds <= 0) {
            return true;
        }

        if (Coroutine::getCid() <= 0) {
            usleep((int) ($seconds * 1_000_000));
            return !$this->isStopping();
        }

        $this->channel ??= new Channel(1);
        $this->channel->pop($seconds);

        return !$this->isStopping();
    }

    public function isStopping(): bool
    {
        return $this->stopped;
    }

    /**
     * Marks the worker as stopping and wakes every coroutine sleeping in {@see sleep()}.
     * Safe to call more than once and outside a coroutine.
     */
    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }

        $this->stopped = true;
        $this->channel?->close();
    }
}
