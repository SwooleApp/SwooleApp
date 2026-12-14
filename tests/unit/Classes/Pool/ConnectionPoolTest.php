<?php

declare(strict_types=1);

namespace tests\Classes\Pool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Sidalex\SwooleApp\Classes\Pool\ConnectionPool;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolClosedException;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolTimeoutException;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolUsageException;
use Sidalex\SwooleApp\Classes\Pool\PooledConnectionState;
use Sidalex\SwooleApp\Classes\Pool\PoolOptions;
use Sidalex\SwooleApp\Classes\Pool\PoolStats;
use Swoole\Coroutine;
use tests\TestData\Pool\Co;
use tests\TestData\Pool\CollectingLogger;
use tests\TestData\Pool\FakeConnection;
use tests\TestData\Pool\FakeConnectionFactory;

#[CoversClass(ConnectionPool::class)]
#[CoversClass(PooledConnectionState::class)]
#[CoversClass(PoolStats::class)]
#[RequiresPhpExtension('swoole')]
final class ConnectionPoolTest extends TestCase
{
    private FakeConnectionFactory $factory;
    private CollectingLogger $logger;

    protected function setUp(): void
    {
        $this->factory = new FakeConnectionFactory();
        $this->logger = new CollectingLogger();
    }

    private function pool(int $size = 2, float $waitTimeout = 1.0, float $maxIdleTime = 0.0, float $maxLifetime = 0.0, ?\Closure $clock = null, ?\Closure $pid = null): ConnectionPool
    {
        return new ConnectionPool(
            $this->factory,
            new PoolOptions($size, $waitTimeout, $maxIdleTime, $maxLifetime),
            $this->logger,
            'test',
            $clock,
            $pid,
        );
    }

    public function testOpensConnectionsOnlyWhenBorrowed(): void
    {
        $pool = $this->pool();
        $this->assertSame(0, $pool->stats()->open);

        Co::run(fn() => $pool->get());

        $this->assertCount(1, $this->factory->created);
        $this->assertSame(['size' => 2, 'open' => 1, 'idle' => 0, 'borrowed' => 1, 'waiting' => 0, 'closed' => false], $pool->stats()->toArray());
    }

    public function testReturnedConnectionIsResetAndReused(): void
    {
        $pool = $this->pool();

        [$first, $second] = Co::run(function () use ($pool): array {
            $first = $pool->get();
            $pool->put($first);
            return [$first, $pool->get()];
        });

        $this->assertSame($first, $second);
        $this->assertCount(1, $this->factory->created);
        $this->assertInstanceOf(FakeConnection::class, $first);
        $this->assertSame(1, $first->resets);
    }

    public function testOpensUpToSizeAndThenTimesOut(): void
    {
        $pool = $this->pool(size: 2, waitTimeout: 0.05);

        $error = Co::run(function () use ($pool): ?\Throwable {
            $pool->get();
            $pool->get();
            $started = microtime(true);
            try {
                $pool->get();
            } catch (PoolTimeoutException $e) {
                $this->assertGreaterThanOrEqual(0.04, microtime(true) - $started);
                return $e;
            }
            return null;
        });

        $this->assertInstanceOf(PoolTimeoutException::class, $error);
        $this->assertStringContainsString('all 2 connections are busy', $error->getMessage());
        $this->assertCount(2, $this->factory->created);
    }

    public function testTimeoutArgumentOverridesTheOption(): void
    {
        $pool = $this->pool(size: 1, waitTimeout: 10.0);

        $elapsed = Co::run(function () use ($pool): float {
            $pool->get();
            $started = microtime(true);
            try {
                $pool->get(0.02);
            } catch (PoolTimeoutException) {
            }
            return microtime(true) - $started;
        });

        $this->assertLessThan(1.0, $elapsed);
    }

    public function testWaitingCoroutineReceivesTheReturnedConnection(): void
    {
        $pool = $this->pool(size: 1);
        $received = null;
        $waitingSeen = 0;

        Co::run(function () use ($pool, &$received, &$waitingSeen): void {
            $held = $pool->get();
            Co::go(function () use ($pool, &$received): void {
                $received = $pool->get();
            });
            $waitingSeen = $pool->stats()->waiting;
            Coroutine::sleep(0.01);
            $pool->put($held);
            Coroutine::sleep(0.01);
            $this->assertSame($held, $received);
        });

        $this->assertSame(1, $waitingSeen);
        $this->assertCount(1, $this->factory->created);
        $this->assertSame(1, $pool->stats()->borrowed);
    }

    public function testDiscardClosesTheConnectionAndLetsAWaiterOpenANewOne(): void
    {
        $pool = $this->pool(size: 1);
        $received = null;

        Co::run(function () use ($pool, &$received): void {
            $broken = $pool->get();
            Co::go(function () use ($pool, &$received): void {
                $received = $pool->get();
            });
            Coroutine::sleep(0.01);
            $pool->discard($broken);
            Coroutine::sleep(0.01);
        });

        $this->assertCount(2, $this->factory->created);
        $this->assertTrue($this->factory->created[0]->closed);
        $this->assertSame($this->factory->created[1], $received);
    }

    public function testFailedConnectFreesTheSlot(): void
    {
        $pool = $this->pool(size: 1);
        $this->factory->failCreates = 1;

        $connection = Co::run(function () use ($pool): object {
            try {
                $pool->get();
                $this->fail('The first connect must fail.');
            } catch (\RuntimeException $e) {
                $this->assertSame('connection refused', $e->getMessage());
            }
            return $pool->get();
        });

        $this->assertInstanceOf(FakeConnection::class, $connection);
        $this->assertSame(1, $pool->stats()->open);
    }

    public function testFailedConnectLetsAWaiterTryAgain(): void
    {
        $pool = $this->pool(size: 1);
        $this->factory->failCreates = 1;
        $this->factory->createDelay = 0.01;
        $received = null;

        Co::run(function () use ($pool, &$received): void {
            Co::go(function () use ($pool): void {
                try {
                    $pool->get();
                } catch (\RuntimeException) {
                }
            });
            Co::go(function () use ($pool, &$received): void {
                $received = $pool->get();
            });
        });

        $this->assertInstanceOf(FakeConnection::class, $received);
    }

    public function testSlotIsTakenWhileTheConnectionIsBeingOpened(): void
    {
        $pool = $this->pool(size: 1, waitTimeout: 0.05);
        $this->factory->createDelay = 0.02;
        $errors = [];

        Co::run(function () use ($pool, &$errors): void {
            for ($i = 0; $i < 3; $i++) {
                Co::go(function () use ($pool, &$errors): void {
                    try {
                        $pool->get();
                    } catch (PoolTimeoutException $e) {
                        $errors[] = $e;
                    }
                });
            }
        });

        $this->assertCount(1, $this->factory->created);
        $this->assertCount(2, $errors);
    }

    public function testConnectionThatFailsResetIsClosedInsteadOfReused(): void
    {
        $pool = $this->pool();

        $second = Co::run(function () use ($pool): object {
            $first = $pool->get();
            $this->assertInstanceOf(FakeConnection::class, $first);
            $first->failReset = true;
            $pool->put($first);
            return $pool->get();
        });

        $this->assertTrue($this->factory->created[0]->closed);
        $this->assertSame($this->factory->created[1], $second);
        $this->assertStringContainsString('could not be reset', $this->logger->records[0]['message']);
    }

    public function testUnusableIdleConnectionIsReplaced(): void
    {
        $pool = $this->pool();

        $second = Co::run(function () use ($pool): object {
            $first = $pool->get();
            $pool->put($first);
            $this->assertInstanceOf(FakeConnection::class, $first);
            $first->usable = false;
            return $pool->get();
        });

        $this->assertTrue($this->factory->created[0]->closed);
        $this->assertSame($this->factory->created[1], $second);
    }

    public function testIdleConnectionOlderThanMaxIdleTimeIsReplaced(): void
    {
        $now = 1000.0;
        $pool = $this->pool(maxIdleTime: 60.0, clock: function () use (&$now): float {
            return $now;
        });

        Co::run(function () use ($pool, &$now): void {
            $first = $pool->get();
            $pool->put($first);
            $now += 30;
            $this->assertSame($first, $pool->get(), 'A connection idle for 30 s is still reused.');
            $pool->put($first);
            $now += 61;
            $this->assertNotSame($first, $pool->get(), 'A connection idle for 61 s is replaced.');
        });

        $this->assertTrue($this->factory->created[0]->closed);
    }

    public function testConnectionOlderThanMaxLifetimeIsReplaced(): void
    {
        $now = 1000.0;
        $pool = $this->pool(maxLifetime: 100.0, clock: function () use (&$now): float {
            return $now;
        });

        Co::run(function () use ($pool, &$now): void {
            $first = $pool->get();
            for ($i = 0; $i < 3; $i++) {
                $pool->put($first);
                $now += 30;
                $this->assertSame($first, $pool->get());
            }
            $pool->put($first);
            $now += 30;
            $this->assertNotSame($first, $pool->get());
        });
    }

    public function testRejectsConnectionsItDidNotLend(): void
    {
        $pool = $this->pool();

        Co::run(function () use ($pool): void {
            try {
                $pool->put(new FakeConnection(99, 0));
                $this->fail('A foreign connection must be rejected.');
            } catch (PoolUsageException) {
            }

            $connection = $pool->get();
            $pool->put($connection);
            $this->expectException(PoolUsageException::class);
            $pool->put($connection);
        });
    }

    public function testBorrowingOutsideACoroutineIsRejected(): void
    {
        $this->expectException(PoolUsageException::class);
        $this->expectExceptionMessage('inside a Swoole coroutine');

        $this->pool()->get();
    }

    public function testBorrowingInAnotherProcessIsRejected(): void
    {
        $pid = 100;
        $pool = $this->pool(pid: function () use (&$pid): int {
            return $pid;
        });

        Co::run(fn() => $pool->get());
        $pid = 200;

        $this->expectException(PoolUsageException::class);
        $this->expectExceptionMessage('was used in process 100 and cannot be used in process 200');
        Co::run(fn() => $pool->get());
    }

    public function testCloseWakesWaitersAndClosesConnectionsReturnedLater(): void
    {
        $pool = $this->pool(size: 1);
        $waiterError = null;

        Co::run(function () use ($pool, &$waiterError): void {
            $borrowed = $pool->get();
            Co::go(function () use ($pool, &$waiterError): void {
                try {
                    $pool->get();
                } catch (PoolClosedException $e) {
                    $waiterError = $e;
                }
            });
            Coroutine::sleep(0.01);

            $pool->close();
            Coroutine::sleep(0.01);
            $pool->put($borrowed);

            $this->expectException(PoolClosedException::class);
            $pool->get();
        });

        $this->assertInstanceOf(PoolClosedException::class, $waiterError);
        $this->assertTrue($this->factory->created[0]->closed, 'A connection returned after close is closed.');
        $this->assertTrue($pool->isClosed());
    }

    public function testCloseWorksOutsideACoroutine(): void
    {
        $pool = $this->pool();
        Co::run(function () use ($pool): void {
            $pool->put($pool->get());
        });

        $pool->close();

        $this->assertTrue($this->factory->created[0]->closed);
        $this->assertSame(0, $pool->stats()->open);
        $this->assertTrue($pool->stats()->closed);
    }

    public function testExposesNameAndOptions(): void
    {
        $pool = $this->pool(size: 5);

        $this->assertSame('test', $pool->getName());
        $this->assertSame(5, $pool->getOptions()->size);
    }
}
