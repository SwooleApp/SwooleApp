<?php

declare(strict_types=1);

namespace tests\Application;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Sidalex\SwooleApp\Application;
use Sidalex\SwooleApp\Classes\Builder\RoutesCollectionBuilder;
use Sidalex\SwooleApp\Classes\Controllers\AbstractController;
use Sidalex\SwooleApp\Classes\Controllers\Route;
use Sidalex\SwooleApp\Classes\Pool\ConnectionPool;
use Sidalex\SwooleApp\Classes\Pool\PoolRegistry;
use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client;
use Swoole\Process;
use tests\TestData\Pool\Co;
use tests\TestData\Pool\FakeConfigurableFactory;
use tests\TestData\Pool\FakeConnection;

/**
 * Starts a real Swoole HTTP server with two workers and sends concurrent requests: every
 * worker must serve them with connections it opened itself, after the fork, even though the
 * pool was defined and used in the master process before the server started.
 */
#[CoversClass(Application::class)]
#[CoversClass(PoolRegistry::class)]
#[CoversClass(ConnectionPool::class)]
#[RequiresPhpExtension('swoole')]
final class ApplicationConnectionPoolsServerTest extends TestCase
{
    public function testEveryWorkerUsesConnectionsOpenedInItsOwnProcess(): void
    {
        $port = random_int(20000, 40000);

        $serverProcess = new Process(static function () use ($port): void {
            $config = new \stdClass();
            $config->controllers = [];
            $config->SWOOLE = (object) ['worker_num' => 2, 'task_worker_num' => 0, 'log_level' => SWOOLE_LOG_ERROR];
            $config->connectionPools = (object) [
                'db' => (object) ['factory' => FakeConfigurableFactory::class, 'size' => 2],
            ];
            $app = new Application($config, [], null, new PoolStatusRoutes(new \Sidalex\SwooleApp\Classes\Wrapper\ConfigWrapper($config)));

            // The master touches the pool before the fork, which used to leak its socket into every worker.
            Co::run(fn() => $app->getConnectionPools()->connection('db'));

            $app->createServer('127.0.0.1', $port)->start();
        }, true);
        $serverProcess->start();

        try {
            $responses = $this->requestConcurrently($port, 40);
        } finally {
            Process::kill($serverProcess->pid, SIGTERM);
            Process::wait(true);
        }

        $this->assertCount(40, $responses);
        $workerPids = array_unique(array_column($responses, 'workerPid'));
        $this->assertCount(2, $workerPids, 'Both workers served requests.');
        $this->assertNotContains($serverProcess->pid, $workerPids);

        foreach ($responses as $response) {
            $this->assertSame($response['workerPid'], $response['connectionPid'], 'A worker used a connection of another process.');
            $this->assertLessThanOrEqual(2, $response['open'], 'A worker opened more connections than the pool size.');
        }
    }

    /**
     * @return list<array{workerPid: int, connectionPid: int, open: int}>
     */
    private function requestConcurrently(int $port, int $count): array
    {
        $responses = [];
        Co::run(function () use ($port, $count, &$responses): void {
            $this->waitForServer($port);
            for ($i = 0; $i < $count; $i++) {
                Co::go(function () use ($port, &$responses): void {
                    $client = new Client('127.0.0.1', $port);
                    $client->get('/pool-status');
                    $this->assertSame(200, $client->statusCode, (string) $client->body);
                    $responses[] = json_decode((string) $client->body, true, 512, JSON_THROW_ON_ERROR);
                    $client->close();
                });
            }
        });

        return $responses;
    }

    private function waitForServer(int $port): void
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $client = new Client('127.0.0.1', $port);
            $client->set(['timeout' => 0.2]);
            if ($client->get('/pool-status') && $client->statusCode === 200) {
                return;
            }
            Coroutine::sleep(0.05);
        }
        $this->fail("The test server did not start on port {$port}.");
    }
}

#[Route(uri: '/pool-status', method: 'GET')]
final class PoolStatusController extends AbstractController
{
    public function execute(): \Swoole\Http\Response
    {
        $pools = $this->application->getConnectionPools();
        $connection = $pools->connection('db');
        Coroutine::sleep(0.005); // keep the connection busy so concurrent requests need more of them

        $this->response->header('Content-Type', 'application/json');
        $this->response->end(json_encode([
            'workerPid' => getmypid(),
            'connectionPid' => $connection instanceof FakeConnection ? $connection->pid : null,
            'open' => $pools->stats()['db']->open,
        ], JSON_THROW_ON_ERROR));

        return $this->response;
    }
}

final class PoolStatusRoutes extends RoutesCollectionBuilder
{
    public function buildRoutesCollection(?array $controllerClassesList = null): array
    {
        return parent::buildRoutesCollection([PoolStatusController::class]);
    }
}
