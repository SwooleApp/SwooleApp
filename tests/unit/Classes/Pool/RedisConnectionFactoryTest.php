<?php

declare(strict_types=1);

namespace tests\Classes\Pool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolConfigException;
use Sidalex\SwooleApp\Classes\Pool\Factories\OptionReader;
use Sidalex\SwooleApp\Classes\Pool\Factories\RedisConnectionFactory;
use Sidalex\SwooleApp\Classes\Pool\PoolOptions;
use Sidalex\SwooleApp\Classes\Pool\PoolRegistry;
use tests\TestData\Pool\Co;

/**
 * Tests that talk to Redis run only when TEST_REDIS_HOST is set, for example:
 * `docker run -d --name redis redis:7` and `TEST_REDIS_HOST=redis` in the test container.
 */
#[CoversClass(RedisConnectionFactory::class)]
#[CoversClass(OptionReader::class)]
final class RedisConnectionFactoryTest extends TestCase
{
    public function testFromConfigReadsOptionsAndDefaults(): void
    {
        $defaults = RedisConnectionFactory::fromConfig([]);
        $configured = RedisConnectionFactory::fromConfig([
            'host' => 'redis', 'port' => '6380', 'timeout' => '0.5', 'readTimeout' => 2,
            'username' => 'app', 'password' => 4242, 'database' => 3,
        ]);

        $this->assertSame(
            ['127.0.0.1', 6379, 1.0, 0.0, null, null, 0],
            $this->properties($defaults),
        );
        $this->assertSame(
            ['redis', 6380, 0.5, 2.0, 'app', '4242', 3],
            $this->properties($configured),
        );
    }

    public function testRejectsInvalidOptions(): void
    {
        foreach ([
            [['port' => 'http'], '"port" must be an integer'],
            [['timeout' => 'long'], '"timeout" must be a number'],
            [['database' => -1], 'database must not be negative'],
            [['host' => ''], 'host must not be empty'],
        ] as [$options, $message]) {
            try {
                RedisConnectionFactory::fromConfig($options);
                $this->fail("Expected an error: {$message}");
            } catch (PoolConfigException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[RequiresPhpExtension('redis')]
    public function testOpensAUsableConnectionToTheConfiguredDatabase(): void
    {
        $factory = $this->liveFactory(database: 2);

        $redis = $factory->create();

        $this->assertInstanceOf(\Redis::class, $redis);
        $this->assertTrue($factory->isUsable($redis));
        $this->assertSame(2, $redis->getDbNum());
        $factory->reset($redis);

        $factory->close($redis);
        $this->assertFalse($factory->isUsable($redis));
    }

    #[RequiresPhpExtension('redis')]
    public function testConnectionLeftInMultiOrOnAnotherDatabaseIsNotReused(): void
    {
        $factory = $this->liveFactory();

        $inMulti = $factory->create();
        $this->assertInstanceOf(\Redis::class, $inMulti);
        $inMulti->multi();
        try {
            $factory->reset($inMulti);
            $this->fail('A connection inside MULTI must not be reset as clean.');
        } catch (\RedisException $e) {
            $this->assertStringContainsString('MULTI', $e->getMessage());
        }

        $otherDb = $factory->create();
        $this->assertInstanceOf(\Redis::class, $otherDb);
        $otherDb->select(5);
        $this->expectException(\RedisException::class);
        $this->expectExceptionMessage('database 5 selected instead of 0');
        $factory->reset($otherDb);
    }

    #[RequiresPhpExtension('redis')]
    public function testUnreachableServerRaisesAnError(): void
    {
        $this->liveFactory(); // skips without a test Redis
        $factory = new RedisConnectionFactory('127.0.0.1', 1, 0.2);

        $this->expectException(\RedisException::class);
        $factory->create();
    }

    #[RequiresPhpExtension('redis')]
    #[RequiresPhpExtension('swoole')]
    public function testCoroutinesShareThePoolButNeverAConnection(): void
    {
        $registry = new PoolRegistry();
        $registry->define('redis', $this->liveFactory(), new PoolOptions(size: 2));
        $key = 'swoole-app-test:' . bin2hex(random_bytes(4));
        $results = [];

        Co::run(function () use ($registry, $key, &$results): void {
            for ($i = 0; $i < 10; $i++) {
                Co::go(function () use ($registry, $key, $i, &$results): void {
                    $redis = $registry->connection('redis');
                    $this->assertInstanceOf(\Redis::class, $redis);
                    $results[$i] = $redis->incr($key);
                });
            }
        });
        Co::run(fn() => $registry->withConnection('redis', fn(object $redis) => $redis instanceof \Redis ? $redis->del($key) : 0));

        sort($results);
        $this->assertSame(range(1, 10), $results);
        $this->assertSame(2, $registry->stats()['redis']->open, 'Coroutines waited on Redis concurrently and used both connections.');
    }

    private function liveFactory(int $database = 0): RedisConnectionFactory
    {
        $host = getenv('TEST_REDIS_HOST');
        if ($host === false || $host === '') {
            $this->markTestSkipped('Set TEST_REDIS_HOST to run tests against a real Redis.');
        }

        return new RedisConnectionFactory($host, (int) (getenv('TEST_REDIS_PORT') ?: 6379), database: $database);
    }

    /**
     * @return list<mixed>
     */
    private function properties(RedisConnectionFactory $factory): array
    {
        $values = [];
        foreach (['host', 'port', 'timeout', 'readTimeout', 'username', 'password', 'database'] as $name) {
            $values[] = (new \ReflectionProperty(RedisConnectionFactory::class, $name))->getValue($factory);
        }

        return $values;
    }
}
