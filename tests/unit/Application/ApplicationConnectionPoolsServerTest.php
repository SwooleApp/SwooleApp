<?php

declare(strict_types=1);

namespace tests\Application;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Sidalex\SwooleApp\Application;
use Sidalex\SwooleApp\Classes\Pool\ConnectionPool;
use Sidalex\SwooleApp\Classes\Pool\PoolRegistry;
use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client;
use tests\TestData\Pool\Co;
use tests\TestData\Server\ServerProcess;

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
        $server = new ServerProcess(__DIR__ . '/../../TestData/Server/pool-server.php');

        try {
            $responses = $this->requestConcurrently($server->port, 40);
        } finally {
            $output = $server->stop();
        }

        $this->assertCount(40, $responses, $output);
        $workerPids = array_unique(array_column($responses, 'workerPid'));
        $this->assertCount(2, $workerPids, 'Both workers served requests.');
        $this->assertNotContains($server->pid(), $workerPids);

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

