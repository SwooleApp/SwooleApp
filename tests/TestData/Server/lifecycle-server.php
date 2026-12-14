<?php
// Started by ApplicationLifecycleServerTest in its own PHP process:
// php tests/TestData/Server/lifecycle-server.php <port> <coroutine-tasks: 0|1>
//
// Starts a server with a cyclic job (interval 60 s), a worker coroutine (sleeps 60 s per loop)
// and a task worker; runs one task, reports the coroutine hooks and stops the server 0.3 s later.
// Before 0.4.0 this ended with "all coroutines are asleep - deadlock" after max_wait_time.
declare(strict_types=1);

require __DIR__ . '/../../../vendor/autoload.php';

use Sidalex\SwooleApp\Application;
use Sidalex\SwooleApp\Classes\CyclicJobs\AbstractCyclicJob;
use Sidalex\SwooleApp\Classes\Logger\ErrorLogLogger;
use Sidalex\SwooleApp\Classes\Tasks\Data\BasicTaskData;
use Sidalex\SwooleApp\Classes\Tasks\Executors\AbstractTaskExecutor;
use Sidalex\SwooleApp\Classes\Tasks\TaskResulted;
use Sidalex\SwooleApp\Classes\Worker\StopSignal;
use Swoole\Http\Server;

final class LifecycleJob extends AbstractCyclicJob
{
    protected float $timeSleep = 60;
    protected float $startupSleep = 0;

    public function runJob(): void
    {
        echo "cyclic job ran\n";
    }
}

final class LifecycleTask extends AbstractTaskExecutor
{
    public function execute(): TaskResulted
    {
        return new TaskResulted(['done' => true, 'inCoroutine' => Swoole\Coroutine::getCid() > 0]);
    }
}

$coroutineTasks = ($argv[2] ?? '1') === '1';

$config = new stdClass();
$config->controllers = [];
$config->CyclicJobs = [LifecycleJob::class];
$config->SWOOLE = (object) [
    'worker_num' => 1,
    'task_worker_num' => 1,
    'task_enable_coroutine' => $coroutineTasks,
    'log_level' => SWOOLE_LOG_WARNING,
];
$config->events = [
    'workerStart' => [
        'after' => [
            0 => function (Application $app, Server $server, int $workerId): void {
                if ($server->taskworker) {
                    return;
                }
                echo 'hook flags: ', Swoole\Runtime::getHookFlags(), "\n";
                go(function () use ($server): void {
                    // Fire and forget: Swoole needs an onFinish callback for it.
                    $server->task(new BasicTaskData(LifecycleTask::class, []));
                    $result = $server->taskwait(new BasicTaskData(LifecycleTask::class, []), 5);
                    echo 'task result: ', $result instanceof TaskResulted ? json_encode([$result->isSuccess(), $result->getResult()]) : var_export($result, true), "\n";
                    Swoole\Timer::after(300, fn() => $server->shutdown());
                });
            },
        ],
    ],
    'workerExit' => [
        'before' => [
            0 => function (Application $app, Server $server, int $workerId): void {
                echo "workerExit handler, worker {$workerId}\n";
            },
        ],
    ],
];

$app = new Application($config, logger: new ErrorLogLogger(function (string $line): void {
    echo $line, "\n";
}));
$app->addWorkerCoroutine(function (StopSignal $stop): void {
    echo "worker coroutine started\n";
    while ($stop->sleep(60.0)) {
        echo "worker coroutine tick\n";
    }
    echo "worker coroutine stopped\n";
});

$started = microtime(true);
$app->createServer('127.0.0.1', (int) $argv[1])->start();
printf("server stopped after %.1f s\n", microtime(true) - $started);
