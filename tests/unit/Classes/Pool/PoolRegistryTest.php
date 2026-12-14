<?php

declare(strict_types=1);

namespace tests\Classes\Pool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Sidalex\SwooleApp\Classes\Pool\BoundConnections;
use Sidalex\SwooleApp\Classes\Pool\ConnectionPool;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolClosedException;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolConfigException;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolUsageException;
use Sidalex\SwooleApp\Classes\Pool\Factories\PdoConnectionFactory;
use Sidalex\SwooleApp\Classes\Pool\Factories\RedisConnectionFactory;
use Sidalex\SwooleApp\Classes\Pool\PoolOptions;
use Sidalex\SwooleApp\Classes\Pool\PoolRegistry;
use Swoole\Coroutine;
use tests\TestData\Pool\Co;
use tests\TestData\Pool\CollectingLogger;
use tests\TestData\Pool\FakeConfigurableFactory;
use tests\TestData\Pool\FakeConnectionFactory;
use tests\TestData\Pool\NotAFactory;

#[CoversClass(PoolRegistry::class)]
#[CoversClass(BoundConnections::class)]
#[RequiresPhpExtension('swoole')]
final class PoolRegistryTest extends TestCase
{
    private FakeConnectionFactory $factory;
    private PoolRegistry $registry;

    protected function setUp(): void
    {
        $this->factory = new FakeConnectionFactory();
        $this->registry = new PoolRegistry(new CollectingLogger());
        $this->registry->define('db', $this->factory, new PoolOptions(size: 4, waitTimeout: 0.5));
    }

    public function testDefinesPools(): void
    {
        $this->registry->define('cache', new FakeConnectionFactory());

        $this->assertTrue($this->registry->has('db'));
        $this->assertFalse($this->registry->has('missing'));
        $this->assertSame(['db', 'cache'], $this->registry->getNames());
        $this->assertSame(4, $this->registry->pool('db')->getOptions()->size);
        $this->assertSame(PoolOptions::DEFAULT_SIZE, $this->registry->pool('cache')->getOptions()->size);
    }

    public function testRejectsDuplicateAndEmptyNames(): void
    {
        try {
            $this->registry->define('db', new FakeConnectionFactory());
            $this->fail('A duplicate name must be rejected.');
        } catch (PoolConfigException $e) {
            $this->assertStringContainsString('already defined', $e->getMessage());
        }

        $this->expectException(PoolConfigException::class);
        $this->registry->define('', new FakeConnectionFactory());
    }

    public function testUnknownPoolNamesTheDefinedOnes(): void
    {
        $this->expectException(PoolConfigException::class);
        $this->expectExceptionMessage('Connection pool "cache" is not defined. Defined pools: db.');

        $this->registry->pool('cache');
    }

    public function testCoroutineKeepsOneConnectionUntilItEnds(): void
    {
        Co::run(function (): void {
            $first = $this->registry->connection('db');
            $this->assertSame($first, $this->registry->connection('db'));
            $this->assertSame(1, $this->registry->stats()['db']->borrowed);
        });

        $this->assertCount(1, $this->factory->created);
        $this->assertSame(1, $this->registry->stats()['db']->idle, 'The connection returns when the coroutine ends.');
    }

    public function testConcurrentAndChildCoroutinesGetTheirOwnConnections(): void
    {
        $seen = [];

        Co::run(function () use (&$seen): void {
            $seen['parent'] = $this->registry->connection('db');
            for ($i = 0; $i < 2; $i++) {
                Co::go(function () use (&$seen, $i): void {
                    $seen["child{$i}"] = $this->registry->connection('db');
                    Coroutine::sleep(0.01);
                });
            }
        });

        $ids = array_map('spl_object_id', $seen);
        $this->assertCount(3, array_unique($ids));
        $this->assertSame(3, $this->registry->stats()['db']->idle);
    }

    public function testReleaseReturnsTheConnectionEarly(): void
    {
        Co::run(function (): void {
            $first = $this->registry->connection('db');
            $this->registry->release('db');
            $this->assertSame(1, $this->registry->stats()['db']->idle);
            $this->registry->release('db'); // nothing bound: no error
            $this->assertSame($first, $this->registry->connection('db'), 'The next call borrows again.');
        });

        $this->assertSame(1, $this->registry->stats()['db']->idle);
    }

    public function testDiscardConnectionClosesItAndTheNextCallGetsANewOne(): void
    {
        Co::run(function (): void {
            $broken = $this->registry->connection('db');
            $this->registry->discardConnection('db');
            $this->assertNotSame($broken, $this->registry->connection('db'));
        });

        $this->assertTrue($this->factory->created[0]->closed);
        $this->assertSame(1, $this->registry->stats()['db']->open);
    }

    public function testWithConnectionReturnsTheConnectionAfterTheCallback(): void
    {
        $result = Co::run(function (): string {
            $value = $this->registry->withConnection('db', function (object $connection): string {
                $this->assertSame(1, $this->registry->stats()['db']->borrowed);
                return 'done';
            });
            $this->assertSame(1, $this->registry->stats()['db']->idle);
            return $value;
        });

        $this->assertSame('done', $result);
    }

    public function testWithConnectionReturnsTheConnectionWhenTheCallbackThrows(): void
    {
        $this->expectException(\DomainException::class);

        try {
            Co::run(function (): void {
                $this->registry->withConnection('db', function (): void {
                    throw new \DomainException('query failed');
                });
            });
        } finally {
            $this->assertSame(1, $this->registry->stats()['db']->idle);
        }
    }

    public function testWithConnectionJoinsTheConnectionOfTheCoroutine(): void
    {
        Co::run(function (): void {
            $bound = $this->registry->connection('db');
            $inner = $this->registry->withConnection('db', fn(object $connection): object => $connection);
            $this->assertSame($bound, $inner);
            $this->assertSame(1, $this->registry->stats()['db']->borrowed, 'The bound connection stays borrowed.');
        });
    }

    public function testBindingOutsideACoroutineIsRejected(): void
    {
        $this->expectException(PoolUsageException::class);
        $this->expectExceptionMessage('inside a Swoole coroutine');

        $this->registry->connection('db');
    }

    public function testEveryProcessGetsItsOwnPools(): void
    {
        $pid = 100;
        $registry = new PoolRegistry(null, function () use (&$pid): int {
            return $pid;
        });
        $registry->define('db', $this->factory);

        $parentPool = $registry->pool('db');
        Co::run(fn() => $registry->connection('db'));

        $pid = 200;
        $childPool = $registry->pool('db');
        Co::run(fn() => $registry->connection('db'));

        $this->assertNotSame($parentPool, $childPool);
        $this->assertSame($childPool, $registry->pool('db'));
        $this->assertCount(2, $this->factory->created, 'The child opened its own connection.');

        $registry->closeAll();
        $this->assertTrue($childPool->isClosed());
        $this->assertFalse($parentPool->isClosed(), 'The child never closes connections of its parent.');
        $this->assertFalse($this->factory->created[0]->closed);
        $this->assertSame(['db'], array_keys($registry->stats()));
    }

    public function testCloseAllClosesPoolsOfTheCurrentProcess(): void
    {
        Co::run(fn() => $this->registry->connection('db'));

        $this->registry->closeAll();

        $this->assertTrue($this->factory->created[0]->closed);
        $this->expectException(PoolClosedException::class);
        Co::run(fn() => $this->registry->connection('db'));
    }

    public function testCloseAllAndStatsBeforeAnyPoolIsCreated(): void
    {
        $registry = new PoolRegistry();
        $registry->define('db', $this->factory);

        $registry->closeAll();

        $this->assertSame([], $registry->stats());
    }

    public function testBuildsPoolsFromConfigObjects(): void
    {
        $config = json_decode(json_encode([
            'db' => ['factory' => 'pdo', 'dsn' => 'sqlite::memory:', 'size' => 3],
            'cache' => ['factory' => 'Redis', 'host' => 'redis', 'port' => '6380', 'waitTimeout' => 1.5],
            'custom' => ['factory' => FakeConfigurableFactory::class, 'endpoint' => 'tcp://x', 'maxIdleTime' => 5],
        ], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);

        $registry = PoolRegistry::fromConfig($config);

        $this->assertSame(['db', 'cache', 'custom'], $registry->getNames());
        $this->assertSame(3, $registry->pool('db')->getOptions()->size);
        $this->assertSame(1.5, $registry->pool('cache')->getOptions()->waitTimeout);
        $this->assertSame(5.0, $registry->pool('custom')->getOptions()->maxIdleTime);

        $custom = Co::run(fn() => $registry->connection('custom'));
        $this->assertNotNull($custom);
    }

    public function testPassesOnlyFactoryOptionsToTheFactory(): void
    {
        $registry = PoolRegistry::fromConfig([
            'custom' => ['factory' => FakeConfigurableFactory::class, 'endpoint' => 'tcp://x', 'size' => 2, 'waitTimeout' => 1],
        ]);

        $factory = (new \ReflectionProperty(ConnectionPool::class, 'factory'))->getValue($registry->pool('custom'));
        $this->assertInstanceOf(FakeConfigurableFactory::class, $factory);
        $this->assertSame(['endpoint' => 'tcp://x'], $factory->options);
    }

    public function testBundledFactoryAliases(): void
    {
        $this->assertSame(PdoConnectionFactory::class, PoolRegistry::FACTORY_ALIASES['pdo']);
        $this->assertSame(RedisConnectionFactory::class, PoolRegistry::FACTORY_ALIASES['redis']);
    }

    public function testEmptyConfigGivesAnEmptyRegistry(): void
    {
        $this->assertSame([], PoolRegistry::fromConfig(null)->getNames());
        $this->assertSame([], PoolRegistry::fromConfig(new \stdClass())->getNames());
    }

    public function testInjectsTheLoggerIntoLoggerAwareFactories(): void
    {
        $logger = new CollectingLogger();
        $registry = PoolRegistry::fromConfig(['db' => ['factory' => 'pdo', 'dsn' => 'sqlite::memory:']], $logger);

        $factory = (new \ReflectionProperty(ConnectionPool::class, 'factory'))->getValue($registry->pool('db'));
        $this->assertSame($logger, (new \ReflectionProperty(PdoConnectionFactory::class, 'logger'))->getValue($factory));
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function invalidConfigs(): array
    {
        return [
            'not an object' => ['pdo', 'connectionPools must be an object'],
            'definition not an object' => [['db' => 'pdo'], 'connectionPools.db must be an object'],
            'missing factory' => [['db' => ['dsn' => 'x']], 'connectionPools.db: "factory" is required'],
            'unknown class' => [['db' => ['factory' => 'App\\Missing']], 'factory class "App\\Missing" not found'],
            'not a factory' => [['db' => ['factory' => NotAFactory::class]], 'must implement'],
            'invalid pool option' => [['db' => ['factory' => 'pdo', 'dsn' => 'x', 'size' => 0]], 'connectionPools.db: Pool size'],
            'invalid factory option' => [['db' => ['factory' => 'pdo']], 'connectionPools.db: PdoConnectionFactory: option "dsn" is required'],
        ];
    }

    #[DataProvider('invalidConfigs')]
    public function testRejectsInvalidConfig(mixed $config, string $message): void
    {
        $this->expectException(PoolConfigException::class);
        $this->expectExceptionMessage($message);

        PoolRegistry::fromConfig($config);
    }
}
