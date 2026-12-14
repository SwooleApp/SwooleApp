<?php

declare(strict_types=1);

namespace tests\Application;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sidalex\SwooleApp\Application;
use Sidalex\SwooleApp\Classes\Events\EventContext;
use Sidalex\SwooleApp\Classes\Events\EventHandlerExecutor;
use Sidalex\SwooleApp\Classes\Events\SwooleEventHandlersBuilder;
use Sidalex\SwooleApp\Classes\Http\RequestHandlerInterface;
use Sidalex\SwooleApp\Classes\Logger\ErrorLogLogger;
use Sidalex\SwooleApp\Classes\Worker\StopSignal;
use Sidalex\SwooleApp\Classes\Worker\WorkerCoroutineInterface;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;
use tests\TestData\Pool\CallbackCapturingServer;
use tests\TestData\Pool\CollectingLogger;

#[CoversClass(Application::class)]
#[CoversClass(EventContext::class)]
#[CoversClass(EventHandlerExecutor::class)]
#[CoversClass(SwooleEventHandlersBuilder::class)]
#[RequiresPhpExtension('swoole')]
final class ApplicationRuntimeTest extends TestCase
{
    public function testDefaultLoggerAndInjectedLogger(): void
    {
        $this->assertInstanceOf(ErrorLogLogger::class, (new Application((object) ['controllers' => []]))->getLogger());

        $logger = new CollectingLogger();
        $app = new Application((object) ['controllers' => []], logger: $logger);
        $this->assertSame($logger, $app->getLogger());

        $other = new NullLogger();
        $app->setLogger($other);
        $this->assertSame($other, $app->getLogger());
    }

    public function testLoggerFromConfig(): void
    {
        $app = new Application((object) ['controllers' => [], 'logger' => CollectingLogger::class]);

        $this->assertInstanceOf(CollectingLogger::class, $app->getLogger());
    }

    public function testRejectsAnInvalidLoggerClass(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must implement');

        $this->quietly(fn() => new Application((object) ['controllers' => [], 'logger' => \stdClass::class]));
    }

    public function testRequestHandlerReceivesEveryRequestInsteadOfTheRouter(): void
    {
        $app = new Application((object) ['controllers' => [], 'requestHandler' => RecordingRequestHandler::class], logger: new NullLogger());
        $handler = $app->getRequestHandler();
        $this->assertInstanceOf(RecordingRequestHandler::class, $handler);

        $request = $this->createStub(Request::class);
        $response = $this->createStub(Response::class);
        $server = $this->createStub(Server::class);
        $app->execute($request, $response, $server);

        $this->assertSame([$request, $response, $app, $server], $handler->calls[0]);
    }

    public function testRequestHandlerCanBeSetInCode(): void
    {
        $app = new Application((object) ['controllers' => []], logger: new NullLogger());
        $handler = new RecordingRequestHandler();
        $app->setRequestHandler($handler);

        $app->execute($this->createStub(Request::class), $this->createStub(Response::class), $this->createStub(Server::class));

        $this->assertCount(1, $handler->calls);
    }

    public function testRejectsAnInvalidRequestHandler(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must be a class implementing');

        $this->quietly(fn() => new Application((object) ['controllers' => [], 'requestHandler' => \stdClass::class]));
    }

    public function testRejectsAnInvalidWorkerCoroutineClass(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must be a class implementing');

        $this->quietly(fn() => new Application((object) ['controllers' => [], 'workerCoroutines' => [\stdClass::class]]));
    }

    public function testStateContainerIsEmptyWithoutInitiators(): void
    {
        $app = new Application((object) ['controllers' => []], logger: new NullLogger());

        $this->assertNull($app->getStateContainer()->getContainer('anything'));
    }

    public function testDeprecatedInitCyclicJobsIsRemoved(): void
    {
        $this->assertFalse(method_exists(Application::class, 'initCyclicJobs'));
    }

    public function testWorkerExitStopsTheWorkerAndRunsHandlersOnce(): void
    {
        $calls = [];
        $config = (object) [
            'controllers' => [],
            'workerCoroutines' => [ConfigWorkerCoroutine::class],
            'events' => [
                'workerExit' => [
                    'before' => [0 => function (Application $app, Server $server, int $workerId) use (&$calls): void {
                        $calls[] = $workerId;
                    }],
                ],
            ],
        ];
        $app = new Application($config, logger: new CollectingLogger());
        $server = CallbackCapturingServer::shared();
        (new \ReflectionProperty(Application::class, 'server'))->setValue($app, $server);
        (new \ReflectionMethod(Application::class, 'registerServerHandlers'))->invoke($app);

        $stop = $app->getStopSignal();
        $server->callbacks['workerExit']($server, 2);
        $server->callbacks['workerExit']($server, 2); // Swoole repeats workerExit while coroutines remain

        $this->assertTrue($stop->isStopping());
        $this->assertSame([2], $calls);
    }

    public function testRegistersTheTaskHandlerForTheConfiguredTaskMode(): void
    {
        foreach ([false => 4, true => 2] as $coroutineTasks => $parameters) {
            $config = (object) ['controllers' => [], 'SWOOLE' => (object) ['task_enable_coroutine' => (bool) $coroutineTasks]];
            $app = new Application($config, logger: new NullLogger());
            $server = CallbackCapturingServer::shared();
            $server->set(['task_enable_coroutine' => (bool) $coroutineTasks]);
            (new \ReflectionProperty(Application::class, 'server'))->setValue($app, $server);
            (new \ReflectionMethod(Application::class, 'registerServerHandlers'))->invoke($app);

            $task = new \ReflectionFunction(\Closure::fromCallable($server->callbacks['task']));
            $this->assertSame($parameters, $task->getNumberOfParameters());
        }
    }

    public function testRegistersAFinishHandlerWhenThereAreTaskWorkers(): void
    {
        foreach ([2 => true, 0 => false] as $taskWorkers => $expected) {
            $config = (object) ['controllers' => [], 'SWOOLE' => (object) ['task_worker_num' => $taskWorkers]];
            $app = new Application($config, logger: new NullLogger());
            $server = CallbackCapturingServer::shared();
            $server->set(['task_worker_num' => $taskWorkers]);
            (new \ReflectionProperty(Application::class, 'server'))->setValue($app, $server);
            (new \ReflectionMethod(Application::class, 'registerServerHandlers'))->invoke($app);

            $this->assertSame($expected, isset($server->callbacks['finish']), "task_worker_num = {$taskWorkers}");
        }
    }

    private function quietly(callable $callback): mixed
    {
        $previous = ini_set('error_log', '/dev/null');
        try {
            return $callback();
        } finally {
            ini_set('error_log', (string) $previous);
        }
    }
}

final class RecordingRequestHandler implements RequestHandlerInterface
{
    /** @var list<array{Request, Response, Application, Server}> */
    public array $calls = [];

    public function handle(Request $request, Response $response, Application $application, Server $server): void
    {
        $this->calls[] = [$request, $response, $application, $server];
    }
}

final class ConfigWorkerCoroutine implements WorkerCoroutineInterface
{
    public function run(StopSignal $stop, Application $application, Server $server): void
    {
    }
}
