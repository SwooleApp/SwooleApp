<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Worker;

use Sidalex\SwooleApp\Application;
use Swoole\Http\Server;

/**
 * A long-running coroutine started in every HTTP worker (`workerCoroutines` config key),
 * for example a consumer of a message stream or an outbox relay.
 *
 * `run()` must return soon after `$stop->isStopping()` becomes true. Sleep with
 * `$stop->sleep()` and use timeouts on blocking reads, so the worker can exit cleanly.
 */
interface WorkerCoroutineInterface
{
    public function run(StopSignal $stop, Application $application, Server $server): void;
}
