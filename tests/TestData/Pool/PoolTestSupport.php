<?php

declare(strict_types=1);

namespace tests\TestData\Pool;

use Psr\Log\AbstractLogger;
use Sidalex\SwooleApp\Classes\Pool\ConfigurableConnectionFactoryInterface;
use Sidalex\SwooleApp\Classes\Pool\ConnectionFactoryInterface;
use Swoole\Coroutine;

final class FakeConnection
{
    public bool $closed = false;
    public bool $usable = true;
    public bool $failReset = false;
    public int $resets = 0;

    public function __construct(public readonly int $id, public readonly int $pid)
    {
    }
}

class FakeConnectionFactory implements ConnectionFactoryInterface
{
    /** @var list<FakeConnection> */
    public array $created = [];
    /** @var list<FakeConnection> */
    public array $closed = [];
    /** Number of next create() calls that fail. */
    public int $failCreates = 0;
    /** Seconds create() spends "connecting" (yields to other coroutines). */
    public float $createDelay = 0.0;

    public function create(): object
    {
        if ($this->createDelay > 0) {
            Coroutine::sleep($this->createDelay);
        }
        if ($this->failCreates > 0) {
            $this->failCreates--;
            throw new \RuntimeException('connection refused');
        }

        return $this->created[] = new FakeConnection(count($this->created) + 1, (int) getmypid());
    }

    public function isUsable(object $connection): bool
    {
        return $connection instanceof FakeConnection && $connection->usable;
    }

    public function reset(object $connection): void
    {
        if (!$connection instanceof FakeConnection) {
            return;
        }
        $connection->resets++;
        if ($connection->failReset) {
            throw new \RuntimeException('reset failed');
        }
    }

    public function close(object $connection): void
    {
        if ($connection instanceof FakeConnection) {
            $connection->closed = true;
            $this->closed[] = $connection;
        }
    }
}

final class FakeConfigurableFactory extends FakeConnectionFactory implements ConfigurableConnectionFactoryInterface
{
    /** @var array<string, mixed> */
    public array $options = [];

    public static function fromConfig(array $options): static
    {
        $factory = new static();
        $factory->options = $options;

        return $factory;
    }
}

final class NotAFactory
{
}

final class CollectingLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string}> */
    public array $records = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message];
    }
}

/**
 * Runs code in a Swoole coroutine scheduler and rethrows what it threw. An exception left
 * uncaught inside a coroutine would otherwise abort the whole PHPUnit process.
 */
final class Co
{
    /** @var list<\Throwable> */
    private static array $errors = [];

    public static function run(callable $callback): mixed
    {
        self::$errors = [];
        $result = null;
        Coroutine\run(static function () use ($callback, &$result): void {
            try {
                $result = $callback();
            } catch (\Throwable $e) {
                self::$errors[] = $e;
            }
        });

        if (self::$errors !== []) {
            throw self::$errors[0];
        }

        return $result;
    }

    /**
     * Starts a child coroutine whose exceptions are reported by {@see run()}.
     */
    public static function go(callable $callback): void
    {
        Coroutine::create(static function () use ($callback): void {
            try {
                $callback();
            } catch (\Throwable $e) {
                self::$errors[] = $e;
            }
        });
    }
}

/**
 * Keeps the handlers the application registers, so a test can call them without starting the server.
 * Swoole allows one server object per process, so tests share {@see self::shared()}.
 */
final class CallbackCapturingServer extends \Swoole\Http\Server
{
    private static ?self $shared = null;

    /** @var array<string, callable> */
    public array $callbacks = [];

    public static function shared(): self
    {
        self::$shared ??= new self('127.0.0.1', 0);
        self::$shared->callbacks = [];

        return self::$shared;
    }

    public function on(string $event_name, callable $callback): bool
    {
        $this->callbacks[$event_name] = $callback;

        return true;
    }
}
