<?php

declare(strict_types=1);

namespace tests\Application;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Sidalex\SwooleApp\Application;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolConfigException;
use Sidalex\SwooleApp\Classes\Pool\PoolRegistry;
use tests\TestData\Pool\Co;
use tests\TestData\Pool\FakeConfigurableFactory;

#[CoversClass(Application::class)]
final class ApplicationConnectionPoolsTest extends TestCase
{
    private function config(mixed $pools): \stdClass
    {
        $config = new \stdClass();
        $config->controllers = [];
        if ($pools !== null) {
            $config->connectionPools = $pools;
        }

        return $config;
    }

    public function testWithoutConfigTheRegistryIsEmpty(): void
    {
        $app = new Application($this->config(null));

        $this->assertInstanceOf(PoolRegistry::class, $app->getConnectionPools());
        $this->assertSame([], $app->getConnectionPools()->getNames());
    }

    public function testDefinesPoolsFromConfigWithoutOpeningConnections(): void
    {
        $app = new Application($this->config([
            'db' => ['factory' => FakeConfigurableFactory::class, 'size' => 2],
        ]));

        $pools = $app->getConnectionPools();
        $this->assertTrue($pools->has('db'));
        $this->assertSame([], $pools->stats(), 'No pool is created in the master process.');
    }

    public function testEnvironmentVariablesOverridePoolOptions(): void
    {
        $config = $this->config(['db' => ['factory' => FakeConfigurableFactory::class, 'size' => 2]]);
        $builder = new \Sidalex\SwooleApp\Classes\Builder\ConfigBuilder(
            json_decode(json_encode($config, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR),
            ['SWOOLE_APP_connectionPools__db__size' => '5'],
            '/nonexistent/.env',
        );

        $app = new Application(null, [], $builder);

        $this->assertSame(5, $app->getConnectionPools()->pool('db')->getOptions()->size);
    }

    public function testInvalidPoolConfigStopsTheApplicationAtStartup(): void
    {
        $this->expectException(PoolConfigException::class);
        $this->expectExceptionMessage('connectionPools.db: "factory" is required');

        $previous = ini_set('error_log', '/dev/null');
        try {
            new Application($this->config(['db' => ['size' => 2]]));
        } finally {
            ini_set('error_log', (string) $previous);
        }
    }

    #[RequiresPhpExtension('swoole')]
    public function testWorkerStopClosesThePoolsOfTheWorker(): void
    {
        $app = new Application($this->config([
            'db' => ['factory' => FakeConfigurableFactory::class],
        ]));
        Co::run(fn() => $app->getConnectionPools()->connection('db'));

        $server = new CallbackCapturingServer('127.0.0.1', 0);
        (new \ReflectionProperty(Application::class, 'server'))->setValue($app, $server);
        (new \ReflectionMethod(Application::class, 'registerServerHandlers'))->invoke($app);

        $workerStop = $server->callbacks['workerStop'] ?? null;
        $this->assertIsCallable($workerStop);
        $this->expectOutputRegex('/Process stopping: type=worker, workerId=0/');
        $workerStop($server, 0);

        $this->assertTrue($app->getConnectionPools()->stats()['db']->closed);
    }
}

/**
 * Keeps the handlers the application registers, so a test can call them without starting the server.
 */
final class CallbackCapturingServer extends \Swoole\Http\Server
{
    /** @var array<string, callable> */
    public array $callbacks = [];

    public function on(string $event_name, callable $callback): bool
    {
        $this->callbacks[$event_name] = $callback;

        return true;
    }
}
