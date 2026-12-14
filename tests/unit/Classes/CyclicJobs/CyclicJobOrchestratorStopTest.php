<?php

declare(strict_types=1);

namespace tests\Classes\CyclicJobs;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Sidalex\SwooleApp\Application;
use Sidalex\SwooleApp\Classes\CyclicJobs\AbstractCyclicJob;
use Sidalex\SwooleApp\Classes\CyclicJobs\CyclicJobOrchestrator;
use Sidalex\SwooleApp\Classes\Worker\StopSignal;
use Sidalex\SwooleApp\Classes\Wrapper\ConfigWrapper;
use Swoole\Coroutine;
use tests\TestData\Pool\CallbackCapturingServer;
use tests\TestData\Pool\Co;
use tests\TestData\Pool\CollectingLogger;

#[CoversClass(CyclicJobOrchestrator::class)]
#[RequiresPhpExtension('swoole')]
final class CyclicJobOrchestratorStopTest extends TestCase
{
    /**
     * The coroutine scheduler only returns when every coroutine has finished, exactly like a
     * worker that exits: before the fix the monitoring loop and the job slept with
     * Coroutine::sleep() and could not be woken.
     */
    public function testShutdownEndsEveryJobCoroutineWithoutWaitingForTheirInterval(): void
    {
        $server = CallbackCapturingServer::shared();
        $logger = new CollectingLogger();
        $app = new Application((object) ['controllers' => []], logger: $logger);
        $job = new OrchestratorTestJob($app, $server);
        $stop = new StopSignal();
        $orchestrator = new CyclicJobOrchestrator([$job], new ConfigWrapper(new \stdClass()), 0, $server, $stop, $logger);

        $started = microtime(true);
        Co::run(function () use ($orchestrator, $job): void {
            $orchestrator->start();
            Coroutine::sleep(0.02);
            $this->assertSame(1, $job->runs, 'A job with startupSleep 0 runs at once.');
            $this->assertSame(1, $orchestrator->getRunningJobsCount());
            $orchestrator->shutdown();
        });
        $elapsed = microtime(true) - $started;

        $this->assertLessThan(1.0, $elapsed, 'The job interval is 60 s and the monitoring interval 60 s.');
        $this->assertTrue($stop->isStopping());
        $this->assertSame(0, $orchestrator->getRunningJobsCount());
        $messages = implode("\n", array_column($logger->records, 'message'));
        $this->assertStringContainsString('остановлен', $messages);
    }

    public function testShutdownWorksOutsideACoroutine(): void
    {
        $server = CallbackCapturingServer::shared();
        $app = new Application((object) ['controllers' => []], logger: new CollectingLogger());
        $orchestrator = new CyclicJobOrchestrator([], new ConfigWrapper(new \stdClass()), 0, $server, null, new CollectingLogger());

        $started = microtime(true);
        $orchestrator->shutdown(); // workerStop runs outside a coroutine

        $this->assertLessThan(0.1, microtime(true) - $started);
        unset($app);
    }
}

final class OrchestratorTestJob extends AbstractCyclicJob
{
    public int $runs = 0;
    protected float $timeSleep = 60;
    protected float $startupSleep = 0;

    public function runJob(): void
    {
        $this->runs++;
    }
}
