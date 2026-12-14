<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Pool;

use Psr\Log\LoggerInterface;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolClosedException;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolTimeoutException;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolUsageException;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

/**
 * A pool of connections of one worker process.
 *
 * Connections are opened lazily, up to {@see PoolOptions::$size}. A coroutine that finds
 * every connection borrowed waits up to {@see PoolOptions::$waitTimeout} seconds for one to
 * be returned. Idle connections older than `maxIdleTime`, connections older than
 * `maxLifetime` and connections the factory reports as unusable are closed and replaced
 * when they would be given out again.
 *
 * A pool belongs to the process where it opened its first connection. Using it in another
 * process (a worker forked after the pool was used in the master) raises
 * {@see PoolUsageException}: a socket shared by two processes mixes their traffic.
 * {@see PoolRegistry} creates a separate pool in every process, which is the usual way to
 * use pools in a Swoole server.
 */
final class ConnectionPool
{
    /** @var list<object> idle connections, the most recently returned last */
    private array $idle = [];

    /** @var \SplObjectStorage<object, PooledConnectionState> every open connection */
    private \SplObjectStorage $connections;

    /** @var array<int, Channel> coroutines waiting for a connection, in arrival order */
    private array $waiters = [];

    private bool $closed = false;

    private ?int $ownerPid = null;

    private readonly \Closure $clock;

    private readonly \Closure $pid;

    private readonly object $slotReleased;

    /**
     * @param (\Closure(): float)|null $clock current time in seconds; replaceable in tests
     * @param (\Closure(): int)|null   $pid   id of the current process; replaceable in tests
     */
    public function __construct(
        private readonly ConnectionFactoryInterface $factory,
        private readonly PoolOptions $options = new PoolOptions(),
        private readonly ?LoggerInterface $logger = null,
        private readonly string $name = 'default',
        ?\Closure $clock = null,
        ?\Closure $pid = null,
    ) {
        $this->connections = new \SplObjectStorage();
        $this->clock = $clock ?? static fn(): float => microtime(true);
        $this->pid = $pid ?? static fn(): int => (int) getmypid();
        $this->slotReleased = new \stdClass();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getOptions(): PoolOptions
    {
        return $this->options;
    }

    /**
     * Borrows a connection. It must be returned with {@see put()} or dropped with
     * {@see discard()}; otherwise its slot stays taken until the pool is closed.
     *
     * @param float|null $timeout seconds to wait when every connection is borrowed;
     *                            null uses {@see PoolOptions::$waitTimeout}
     * @throws PoolTimeoutException no connection was returned in time
     * @throws PoolClosedException  the pool is closed
     * @throws PoolUsageException   called outside a coroutine or in another process
     * @throws \Throwable           the factory could not open a connection
     */
    public function get(?float $timeout = null): object
    {
        if (Coroutine::getCid() <= 0) {
            throw new PoolUsageException(sprintf(
                'Pool "%s": a connection can only be borrowed inside a Swoole coroutine.',
                $this->name,
            ));
        }
        $this->assertOwnerProcess();

        $waitTimeout = $timeout ?? $this->options->waitTimeout;
        $deadline = $this->now() + $waitTimeout;

        while (true) {
            if ($this->closed) {
                throw new PoolClosedException(sprintf('Pool "%s" is closed.', $this->name));
            }

            $connection = array_pop($this->idle);
            if ($connection !== null) {
                if (!$this->isReusable($connection)) {
                    $this->destroy($connection);
                    continue;
                }

                return $this->lend($connection);
            }

            if ($this->connections->count() < $this->options->size) {
                return $this->open();
            }

            $connection = $this->wait($deadline, $waitTimeout);
            if ($connection !== null) {
                return $this->lend($connection);
            }
            // A slot was released by a discarded connection: try again.
        }
    }

    /**
     * Returns a borrowed connection. The factory resets it first; a connection that
     * cannot be reset is closed instead of being reused.
     *
     * @throws PoolUsageException the connection is not borrowed from this pool
     */
    public function put(object $connection): void
    {
        $state = $this->borrowedState($connection);
        $state->borrowed = false;

        if ($this->closed) {
            $this->destroy($connection);
            return;
        }

        try {
            $this->factory->reset($connection);
        } catch (\Throwable $e) {
            $this->log(sprintf(
                'Pool "%s": connection could not be reset and was closed: %s',
                $this->name,
                $e->getMessage(),
            ));
            $this->destroy($connection);
            $this->releaseSlot();
            return;
        }

        $state->lastUsedAt = $this->now();

        $waiter = $this->nextWaiter();
        if ($waiter !== null) {
            $state->borrowed = true;
            $waiter->push($connection);
            return;
        }

        $this->idle[] = $connection;
    }

    /**
     * Closes a borrowed connection instead of returning it, for example after a network
     * error. Its slot becomes free: the pool opens a new connection when needed.
     *
     * @throws PoolUsageException the connection is not borrowed from this pool
     */
    public function discard(object $connection): void
    {
        $this->borrowedState($connection);
        $this->destroy($connection);
        if (!$this->closed) {
            $this->releaseSlot();
        }
    }

    /**
     * Closes idle connections and stops giving out new ones. Coroutines waiting for a
     * connection get {@see PoolClosedException}; borrowed connections are closed when
     * they are returned. Safe to call outside a coroutine, for example in `workerStop`.
     */
    public function close(): void
    {
        $this->closed = true;

        foreach ($this->idle as $connection) {
            $this->destroy($connection);
        }
        $this->idle = [];

        foreach ($this->waiters as $waiter) {
            $waiter->close();
        }
        $this->waiters = [];
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function stats(): PoolStats
    {
        $open = $this->connections->count();
        $idle = count($this->idle);

        return new PoolStats(
            size: $this->options->size,
            open: $open,
            idle: $idle,
            borrowed: $open - $idle,
            waiting: count($this->waiters),
            closed: $this->closed,
        );
    }

    private function open(): object
    {
        // The slot is taken before the factory runs: creating a connection may yield
        // to other coroutines, and they must not exceed the pool size meanwhile.
        $placeholder = new \stdClass();
        $this->connections->attach($placeholder, new PooledConnectionState(0.0, 0.0));

        try {
            $connection = $this->factory->create();
        } catch (\Throwable $e) {
            $this->connections->detach($placeholder);
            $this->releaseSlot();
            throw $e;
        }
        $this->connections->detach($placeholder);

        $now = $this->now();
        $this->connections->attach($connection, new PooledConnectionState($now, $now, true));

        if ($this->closed) {
            $this->destroy($connection);
            throw new PoolClosedException(sprintf('Pool "%s" is closed.', $this->name));
        }

        return $connection;
    }

    /**
     * Waits for a returned connection. Returns null when a slot was released instead.
     */
    private function wait(float $deadline, float $waitTimeout): ?object
    {
        $remaining = $deadline - $this->now();
        if ($remaining <= 0) {
            throw $this->timeout($waitTimeout);
        }

        $channel = new Channel(1);
        $id = spl_object_id($channel);
        $this->waiters[$id] = $channel;

        $item = $channel->pop($remaining);
        unset($this->waiters[$id]);

        if ($item === false) {
            if ($channel->errCode === SWOOLE_CHANNEL_CLOSED || $this->closed) {
                throw new PoolClosedException(sprintf('Pool "%s" is closed.', $this->name));
            }
            throw $this->timeout($waitTimeout);
        }

        if ($item === $this->slotReleased || !is_object($item)) {
            return null;
        }

        return $item;
    }

    private function lend(object $connection): object
    {
        $state = $this->state($connection);
        $state->borrowed = true;

        return $connection;
    }

    private function isReusable(object $connection): bool
    {
        $state = $this->state($connection);
        $now = $this->now();

        if ($this->options->maxIdleTime > 0 && $now - $state->lastUsedAt > $this->options->maxIdleTime) {
            return false;
        }
        if ($this->options->maxLifetime > 0 && $now - $state->createdAt > $this->options->maxLifetime) {
            return false;
        }

        try {
            return $this->factory->isUsable($connection);
        } catch (\Throwable $e) {
            $this->log(sprintf('Pool "%s": connection check failed: %s', $this->name, $e->getMessage()));
            return false;
        }
    }

    private function destroy(object $connection): void
    {
        if ($this->connections->contains($connection)) {
            $this->connections->detach($connection);
        }

        try {
            $this->factory->close($connection);
        } catch (\Throwable $e) {
            $this->log(sprintf('Pool "%s": connection did not close cleanly: %s', $this->name, $e->getMessage()));
        }
    }

    /**
     * Tells the first waiting coroutine that it may open a connection itself.
     */
    private function releaseSlot(): void
    {
        $this->nextWaiter()?->push($this->slotReleased);
    }

    private function nextWaiter(): ?Channel
    {
        foreach ($this->waiters as $id => $waiter) {
            unset($this->waiters[$id]);
            return $waiter;
        }

        return null;
    }

    private function borrowedState(object $connection): PooledConnectionState
    {
        if (!$this->connections->contains($connection) || !$this->connections[$connection]->borrowed) {
            throw new PoolUsageException(sprintf(
                'Pool "%s": the connection %s is not borrowed from this pool.',
                $this->name,
                $connection::class,
            ));
        }

        return $this->connections[$connection];
    }

    private function state(object $connection): PooledConnectionState
    {
        return $this->connections[$connection];
    }

    private function assertOwnerProcess(): void
    {
        $pid = ($this->pid)();
        $this->ownerPid ??= $pid;

        if ($this->ownerPid !== $pid) {
            throw new PoolUsageException(sprintf(
                'Pool "%s" was used in process %d and cannot be used in process %d: its connections would be '
                . 'shared by two processes. Define pools in PoolRegistry: it creates a separate pool in every worker.',
                $this->name,
                $this->ownerPid,
                $pid,
            ));
        }
    }

    private function timeout(float $waitTimeout): PoolTimeoutException
    {
        return new PoolTimeoutException(sprintf(
            'Pool "%s": all %d connections are busy, none was returned within %s s.',
            $this->name,
            $this->options->size,
            $waitTimeout,
        ));
    }

    private function now(): float
    {
        return ($this->clock)();
    }

    private function log(string $message): void
    {
        if ($this->logger !== null) {
            $this->logger->warning($message);
            return;
        }

        error_log('[SwooleApp] ' . $message);
    }
}
