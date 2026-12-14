<?php

declare(strict_types=1);

namespace tests\Classes\Pool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Sidalex\SwooleApp\Classes\Pool\ConnectionPool;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolUsageException;
use Sidalex\SwooleApp\Classes\Pool\PoolRegistry;
use Swoole\Process;
use tests\TestData\Pool\Co;
use tests\TestData\Pool\FakeConnection;
use tests\TestData\Pool\FakeConnectionFactory;

/**
 * Forks a real child process, as the Swoole server does with its workers, and checks that
 * the child never reuses a connection opened by its parent.
 */
#[CoversClass(PoolRegistry::class)]
#[CoversClass(ConnectionPool::class)]
#[RequiresPhpExtension('swoole')]
final class PoolRegistryForkTest extends TestCase
{
    public function testForkedProcessOpensItsOwnConnection(): void
    {
        $factory = new FakeConnectionFactory();
        $registry = new PoolRegistry();
        $registry->define('db', $factory);

        $parentConnection = Co::run(fn() => $registry->connection('db'));
        $this->assertInstanceOf(FakeConnection::class, $parentConnection);

        $child = $this->inChild(function () use ($registry): array {
            $connection = Co::run(fn() => $registry->connection('db'));
            return [
                'pid' => getmypid(),
                'connectionPid' => $connection instanceof FakeConnection ? $connection->pid : null,
                'open' => $registry->stats()['db']->open,
            ];
        });

        $this->assertNotSame(getmypid(), $child['pid']);
        $this->assertSame($child['pid'], $child['connectionPid'], 'The child opened a connection itself.');
        $this->assertSame(1, $child['open']);
        $this->assertSame(getmypid(), $parentConnection->pid);
        $this->assertFalse($parentConnection->closed);
    }

    public function testPoolUsedBeforeTheForkRefusesToWorkInTheChild(): void
    {
        $registry = new PoolRegistry();
        $registry->define('db', new FakeConnectionFactory());
        $pool = $registry->pool('db');
        Co::run(fn() => $pool->put($pool->get()));

        $child = $this->inChild(function () use ($pool): array {
            try {
                Co::run(fn() => $pool->get());
                return ['error' => null];
            } catch (PoolUsageException $e) {
                return ['error' => $e->getMessage()];
            }
        });

        $this->assertIsString($child['error']);
        $this->assertStringContainsString('cannot be used in process', $child['error']);
    }

    /**
     * @param callable(): array<string, mixed> $callback
     * @return array<string, mixed>
     */
    private function inChild(callable $callback): array
    {
        $process = new Process(static function (Process $worker) use ($callback): void {
            try {
                $result = $callback();
            } catch (\Throwable $e) {
                $result = ['exception' => $e::class . ': ' . $e->getMessage()];
            }
            $worker->write(json_encode($result, JSON_THROW_ON_ERROR));
            // Leave without running the PHPUnit shutdown handlers inherited from the parent.
            Process::kill((int) getmypid(), SIGKILL);
        }, false, SOCK_STREAM);

        $process->start();
        $payload = $process->read();
        Process::wait(true);

        $this->assertIsString($payload);
        $result = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($result);
        $this->assertArrayNotHasKey('exception', $result, (string) ($result['exception'] ?? ''));

        return $result;
    }
}
