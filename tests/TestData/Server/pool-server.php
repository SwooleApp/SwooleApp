<?php
// Started by ApplicationConnectionPoolsServerTest in its own PHP process:
// php tests/TestData/Server/pool-server.php <port>
declare(strict_types=1);

require __DIR__ . '/../../../vendor/autoload.php';
require __DIR__ . '/../Pool/PoolTestSupport.php';

use Sidalex\SwooleApp\Application;
use Sidalex\SwooleApp\Classes\Builder\RoutesCollectionBuilder;
use Sidalex\SwooleApp\Classes\Controllers\AbstractController;
use Sidalex\SwooleApp\Classes\Controllers\Route;
use Sidalex\SwooleApp\Classes\Wrapper\ConfigWrapper;
use Swoole\Coroutine;
use tests\TestData\Pool\Co;
use tests\TestData\Pool\FakeConfigurableFactory;
use tests\TestData\Pool\FakeConnection;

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

$config = new stdClass();
$config->controllers = [];
$config->SWOOLE = (object) ['worker_num' => 2, 'task_worker_num' => 0, 'log_level' => SWOOLE_LOG_ERROR];
$config->connectionPools = (object) [
    'db' => (object) ['factory' => FakeConfigurableFactory::class, 'size' => 2],
];
$app = new Application($config, [], null, new PoolStatusRoutes(new ConfigWrapper($config)), new Psr\Log\NullLogger());

// The master touches the pool before the fork, which used to leak its socket into every worker.
Co::run(fn() => $app->getConnectionPools()->connection('db'));

echo 'master ', getmypid(), "\n";
$app->createServer('127.0.0.1', (int) $argv[1])->start();
