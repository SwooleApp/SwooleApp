<?php

declare(strict_types=1);

namespace tests\Application;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Sidalex\SwooleApp\Application;
use Sidalex\SwooleApp\Classes\CyclicJobs\CyclicJobOrchestrator;
use Sidalex\SwooleApp\Classes\Worker\StopSignal;
use tests\TestData\Server\ServerProcess;

/**
 * Runs a real server with a cyclic job, a worker coroutine and a task worker, and stops it.
 */
#[CoversClass(Application::class)]
#[CoversClass(CyclicJobOrchestrator::class)]
#[CoversClass(StopSignal::class)]
#[RequiresPhpExtension('swoole')]
final class ApplicationLifecycleServerTest extends TestCase
{
    /**
     * @return array<string, array{bool}>
     */
    public static function taskModes(): array
    {
        return ['classic tasks' => [false], 'coroutine tasks (task_enable_coroutine)' => [true]];
    }

    #[DataProvider('taskModes')]
    public function testServerRunsTasksAndStopsCleanlyWithSleepingBackgroundCoroutines(bool $coroutineTasks): void
    {
        $server = new ServerProcess(__DIR__ . '/../../TestData/Server/lifecycle-server.php', [$coroutineTasks ? '1' : '0']);

        $output = $server->waitForExit(20.0);

        $this->assertStringNotContainsString('[killed', $output, $output);
        $this->assertStringNotContainsString('deadlock', $output, $output);
        $this->assertStringNotContainsString('Warning', $output, $output);
        $this->assertStringNotContainsString('onFinish', $output, 'task() needs a finish callback.');
        $this->assertStringNotContainsString('Fatal', $output, $output);
        $this->assertStringNotContainsString('forced termination', $output, $output);

        $this->assertStringContainsString('cyclic job ran', $output, 'A job with startupSleep 0 runs at once.');
        $this->assertStringContainsString(
            'task result: ' . json_encode([true, ['done' => true, 'inCoroutine' => $coroutineTasks]]),
            $output,
        );
        $this->assertStringContainsString('hook flags: ' . SWOOLE_HOOK_ALL, $output, 'Coroutine hooks are on by default.');
        $this->assertStringContainsString('worker coroutine started', $output);
        $this->assertStringContainsString('worker coroutine stopped', $output);
        $this->assertStringContainsString('workerExit handler, worker 0', $output);
        $this->assertSame(1, substr_count($output, 'workerExit handler, worker 0'), 'workerExit handlers run once.');

        $this->assertMatchesRegularExpression('/server stopped after (\d+\.\d) s/', $output);
        preg_match('/server stopped after (\d+\.\d) s/', $output, $m);
        $this->assertLessThan(5.0, (float) $m[1], 'The worker exits without waiting for max_wait_time.');
    }
}
