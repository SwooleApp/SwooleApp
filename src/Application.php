<?php

namespace Sidalex\SwooleApp;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Sidalex\SwooleApp\Classes\Builder\ConfigBuilder;
use Sidalex\SwooleApp\Classes\Constants\ApplicationConstants;
use Sidalex\SwooleApp\Classes\Controllers\ControllerInterface;
use Sidalex\SwooleApp\Classes\Http\RequestHandlerInterface;
use Sidalex\SwooleApp\Classes\Middleware\ConfigurableMiddlewareInterface;
use Sidalex\SwooleApp\Classes\Middleware\MiddlewareInterface;
use Sidalex\SwooleApp\Classes\Logger\ErrorLogLogger;
use Sidalex\SwooleApp\Classes\Tasks\Executors\TaskExecutorInterface;
use Sidalex\SwooleApp\Classes\Builder\NotFoundControllerBuilder;
use Sidalex\SwooleApp\Classes\Builder\RoutesCollectionBuilder;
use Sidalex\SwooleApp\Classes\CyclicJobs\CyclicJobsBuilder;
use Sidalex\SwooleApp\Classes\CyclicJobs\CyclicJobOrchestrator;
use Sidalex\SwooleApp\Classes\Dispatcher\DispatcherInterface;
use Sidalex\SwooleApp\Classes\Initiation\StateContainerInitiationInterface;
use Sidalex\SwooleApp\Classes\Tasks\Data\TaskDataInterface;
use Sidalex\SwooleApp\Classes\Tasks\TaskResulted;
use Sidalex\SwooleApp\Classes\Utils\Utilities;
use Sidalex\SwooleApp\Classes\Worker\StopSignal;
use Sidalex\SwooleApp\Classes\Worker\WorkerCoroutineInterface;
use Sidalex\SwooleApp\Classes\Wrapper\ConfigWrapper;
use Sidalex\SwooleApp\Classes\Wrapper\StateContainerWrapper;
use Sidalex\SwooleApp\Classes\Events\SwooleEventHandlersBuilder;
use Sidalex\SwooleApp\Classes\Events\SwooleEventHandlersRegistry;
use Sidalex\SwooleApp\Classes\Events\EventHandlerExecutor;
use Sidalex\SwooleApp\Classes\Events\EventContext;
use Sidalex\SwooleApp\Classes\Pool\PoolRegistry;
use Swoole\Coroutine;
use Swoole\Http\Server;

class Application implements LoggerAwareInterface {
    private static ?Application $instance = null;

    protected SwooleEventHandlersRegistry $eventHandlersRegistry;
    protected EventHandlerExecutor $eventHandlerExecutor;
    protected ConfigWrapper $config;
    protected ConfigBuilder $configBuilder;
    /**
     * @var array<mixed>
     */
    protected array $routesCollection;
    protected RoutesCollectionBuilder $routesCollectionBuilder;
    protected StateContainerWrapper $stateContainer;
    protected PoolRegistry $connectionPools;
    protected LoggerInterface $logger;
    protected ?RequestHandlerInterface $requestHandler = null;

    /**
     * Stop signal of the current worker; created on workerStart, stopped on workerExit.
     */
    protected ?StopSignal $stopSignal = null;

    /**
     * @var list<WorkerCoroutineInterface|callable(StopSignal, Application, Server): void>
     */
    protected array $workerCoroutines = [];

    /**
     * @var array<array{class: string, options: array<mixed>}>
     */
    protected array $globalMiddlewares = [];
    protected ?CyclicJobOrchestrator $cyclicJobOrchestrator = null;
    protected ?Server $server = null;
    protected ?DispatcherInterface $dispatcher = null;

    /**
     * @param \stdClass|null $baseConfig
     * @param string[] $configValidators
     * @param ConfigBuilder|null $configBuilder
     * @param RoutesCollectionBuilder|null $routesCollectionBuilder
     * @param LoggerInterface|null $logger logger of the framework; defaults to the `logger` config key,
     *                                     then to {@see ErrorLogLogger}
     * @throws \ReflectionException
     */
    public function __construct(
        ?\stdClass $baseConfig = null,
        array $configValidators = [],
        ?ConfigBuilder $configBuilder = null,
        ?RoutesCollectionBuilder $routesCollectionBuilder = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new ErrorLogLogger();

        try {
            self::$instance = $this;

            $this->configBuilder = $configBuilder ?? new ConfigBuilder($baseConfig);
            if (!empty($configValidators) && !$this->configBuilder->validate($configValidators)) {
                throw new \RuntimeException(
                    "Configuration validation failed:\n" .
                    implode("\n", $this->configBuilder->getErrors())
                );
            }

            $this->config = new ConfigWrapper($this->configBuilder->getConfig());
            if ($logger === null) {
                $this->initializeLogger();
            }
            $this->configBuilder->setLogger($this->logger);
            $this->initGlobalMiddlewares();
            $this->initializeRoutes($routesCollectionBuilder);
            $this->initializeRequestHandler();
            $this->initializeConnectionPools();
            $this->initializeStateContainer();
            $this->initializeWorkerDispatcher();
            $this->initializeWorkerCoroutines();
            $this->initializeEventHandlers();
        } catch (\Exception $e) {
            $this->logger->error('Application initialization failed: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Logger from the `logger` config key: a class implementing PSR-3 LoggerInterface with a
     * constructor without required arguments.
     */
    private function initializeLogger(): void {
        $loggerClass = $this->config->getConfigFromKey(ApplicationConstants::APP_LOGGER_CONFIG_NAME);
        if ($loggerClass === null || $loggerClass === '') {
            return;
        }

        if (!is_string($loggerClass) || !class_exists($loggerClass)) {
            throw new \RuntimeException(sprintf('Logger class "%s" not found.', is_string($loggerClass) ? $loggerClass : get_debug_type($loggerClass)));
        }

        $logger = new $loggerClass();
        if (!$logger instanceof LoggerInterface) {
            throw new \RuntimeException(sprintf('Logger class "%s" must implement %s.', $loggerClass, LoggerInterface::class));
        }

        $this->logger = $logger;
    }

    public function getLogger(): LoggerInterface {
        return $this->logger;
    }

    /**
     * Replaces the framework logger. Call before createServer(): the event handlers and the
     * cyclic jobs take the logger when the workers start.
     */
    public function setLogger(LoggerInterface $logger): void {
        $this->logger = $logger;
        $this->configBuilder->setLogger($logger);
    }

    protected function initializeWorkerDispatcher(): void {
        $dispatcherClass = $this->config->getConfigFromKey('DISPATCHER');

        if (empty($dispatcherClass)) {
            return;
        }

        if (!class_exists($dispatcherClass)) {
            $this->logger->error("[SwooleApp] Класс диспатчера {$dispatcherClass} не найден");
            return;
        }

        $dispatcherInstance = new $dispatcherClass();

        if (!$dispatcherInstance instanceof DispatcherInterface) {
            $this->logger->error("[SwooleApp] Класс {$dispatcherClass} должен реализовать DispatcherInterface");
            return;
        }

        $this->dispatcher = $dispatcherInstance;
        $this->logger->info("[SwooleApp] Загружен пользовательский диспатчер: {$dispatcherClass}");
    }

    private function initializeEventHandlers(): void
    {
        $builder = new SwooleEventHandlersBuilder($this->config);
        $this->eventHandlersRegistry = $builder->build();
        $this->eventHandlerExecutor = new EventHandlerExecutor($this, $this->eventHandlersRegistry, $this->logger);
    }

    public static function getInstance(): ?Application
    {
        return self::$instance;
    }

    public function getEventHandlersRegistry(): SwooleEventHandlersRegistry
    {
        return $this->eventHandlersRegistry;
    }

    /**
     * Создание и настройка Swoole сервера
     */
    public function createServer(?string $host = null, ?int $port = null): Server {
        $host = $host ?? $this->configBuilder->getServerHost();
        $port = $port ?? $this->configBuilder->getServerPort();
        $mode = $this->configBuilder->getServerMode();

        $this->server = new Server($host, $port, $mode);

        $this->server->set($this->configBuilder->buildServerConfig($this->dispatcher));

        $this->registerServerHandlers();

        return $this->server;
    }


    protected function registerServerHandlers(): void {
        if (!$this->server) {
            throw new \RuntimeException("Server not created. Call createServer() first.");
        }

        $app = $this;

        // Обработчик старта воркера с детализацией типа
        $this->server->on("workerStart", function (Server $server, int $workerId) use ($app) {
            $app->stopSignal = new StopSignal();

            $context = EventContext::forWorkerStart($server, $workerId);
            $context->setEventName('workerStart');

            $app->eventHandlerExecutor->executeBeforeHandlers($server, $context);

            // Стандартная логика
            $isTaskWorker = $server->taskworker;
            $processType = $isTaskWorker ? 'task_worker' : 'worker';

            $app->logger->info("Process started: type={$processType}, workerId={$workerId}");

            if (!$isTaskWorker) {
                $app->initCyclicJobsWithWorker($server, $workerId);
                $app->startWorkerCoroutines($server);
            }

            $app->eventHandlerExecutor->executeAfterHandlers($server, $context);
        });

        // Воркер начал выходить: фоновые корутины должны завершиться, пока работает event loop.
        // Без этого спящие корутины держат воркер до max_wait_time ("all coroutines are asleep - deadlock").
        $this->server->on("workerExit", function (Server $server, int $workerId) use ($app) {
            $alreadyStopping = $app->stopSignal?->isStopping() ?? false;
            $app->stopSignal?->stop();
            $app->shutdownCyclicJobs();

            if ($alreadyStopping) {
                // Swoole вызывает workerExit повторно, пока остаются корутины; обработчики — один раз.
                return;
            }

            $context = EventContext::forWorkerExit($server, $workerId);
            $context->setEventName('workerExit');
            $app->eventHandlerExecutor->executeBeforeHandlers($server, $context);
            $app->eventHandlerExecutor->executeAfterHandlers($server, $context);
        });

        // Обработчик остановки воркера
        $this->server->on("workerStop", function (Server $server, int $workerId) use ($app) {
            $context = EventContext::forWorkerStop($server, $workerId);
            $context->setEventName('workerStop');

            $app->eventHandlerExecutor->executeBeforeHandlers($server, $context);

            // Стандартная логика
            $isTaskWorker = $server->taskworker;
            $processType = $isTaskWorker ? 'task_worker' : 'worker';

            $app->logger->info("Process stopping: type={$processType}, workerId={$workerId}");
            $app->stopSignal?->stop();
            $app->shutdownCyclicJobs();

            $app->eventHandlerExecutor->executeAfterHandlers($server, $context);

            // Pools close last, so the "after" handlers can still use them.
            $app->getConnectionPools()->closeAll();
        });

        // Обработчик HTTP запросов
        $this->server->on("request", function ($request, $response) use ($app) {
            $context = EventContext::forRequest($request, $response);
            $context->setEventName('request');

            $app->eventHandlerExecutor->executeBeforeHandlers($this->server, $context);

            $app->execute($request, $response, $this->server);

            $app->eventHandlerExecutor->executeAfterHandlers($this->server, $context);
        });

        // Обработчик задач. С task_enable_coroutine Swoole передаёт объект Task, а результат
        // нужно отдать через $task->finish(): возвращаемое значение в этом режиме теряется.
        if (!empty($this->server->setting['task_enable_coroutine'])) {
            $this->server->on('task', function (Server $server, \Swoole\Server\Task $task) use ($app) {
                $result = $app->handleTask($server, $task->id, $task->worker_id, $task->data);
                $task->finish($result);
            });
        } else {
            $this->server->on('task', function (Server $server, int $taskId, int $reactorId, mixed $data) use ($app) {
                return $app->handleTask($server, $taskId, $reactorId, $data);
            });
        }

        // Swoole needs a finish callback once tasks are sent with $server->task() (fire and forget);
        // without one every such task ends with the warning "require 'onFinish' callback".
        // Applications that need the results may register their own "finish" callback after createServer().
        if (($this->server->setting['task_worker_num'] ?? 0) > 0) {
            $this->server->on('finish', static function (Server $server, int $taskId, mixed $result): void {
            });
        }

        // Обработчик connect
        $this->server->on("connect", function (Server $server, int $fd, int $reactorId) use ($app) {
            $context = EventContext::forConnect($server, $fd, $reactorId);
            $context->setEventName('connect');

            $app->eventHandlerExecutor->executeBeforeHandlers($server, $context);
        });

        // Обработчик close
        $this->server->on("close", function (Server $server, int $fd, int $reactorId) use ($app) {
            $context = EventContext::forClose($server, $fd, $reactorId);
            $context->setEventName('close');

            $app->eventHandlerExecutor->executeBeforeHandlers($server, $context);

            // Стандартная логика (если нужна)

            $app->eventHandlerExecutor->executeAfterHandlers($server, $context);
        });
    }

    /**
     * Runs a task with the "task" event handlers around it.
     */
    private function handleTask(Server $server, int $taskId, int $reactorId, mixed $data): TaskResulted {
        $context = EventContext::forTask($server, $taskId, $reactorId, $data);
        $context->setEventName('task');

        $this->eventHandlerExecutor->executeBeforeHandlers($server, $context);

        $result = $data instanceof TaskDataInterface
            ? $this->taskExecute($server, $taskId, $reactorId, $data)
            : new TaskResulted('Task data must implement ' . TaskDataInterface::class, false);

        $context->setTaskResult($result);
        $this->eventHandlerExecutor->executeAfterHandlers($server, $context);

        return $result;
    }

    /**
     * Инициализация циклических задач в воркере
     */
    public function initCyclicJobsWithWorker(Server $server, int $workerId): void {
        // Проверяем, что это HTTP воркер
        if ($server->taskworker) {
            $this->logger->warning(sprintf(
                "[Worker %d] Попытка запустить циклические задачи в task-воркере - игнорируется",
                $workerId
            ));
            return;
        }

        $builder = new CyclicJobsBuilder($this->config);
        $listCyclicJobs = $builder->buildCyclicJobs($this, $server);

        if (empty($listCyclicJobs)) {
            return;
        }

        $this->cyclicJobOrchestrator = new CyclicJobOrchestrator(
            $listCyclicJobs,
            $this->config,
            $workerId,
            $server,
            $this->getStopSignal(),
            $this->logger,
        );

        $this->cyclicJobOrchestrator->start();
        unset($builder, $listCyclicJobs);
    }

    /**
     * Остановка циклических задач
     */
    public function shutdownCyclicJobs(): void {
        if ($this->cyclicJobOrchestrator) {
            $this->cyclicJobOrchestrator->shutdown();
        }
    }

    /**
     * The stop signal of the current worker. Background loops sleep with `$stop->sleep()` so the
     * worker can exit as soon as it is asked to. Outside a worker a fresh, never stopped signal
     * is returned.
     */
    public function getStopSignal(): StopSignal {
        return $this->stopSignal ??= new StopSignal();
    }

    /**
     * Registers a long-running coroutine started in every HTTP worker after workerStart.
     * Call before createServer(). The coroutine must return soon after the stop signal is set.
     *
     * @param WorkerCoroutineInterface|callable(StopSignal, Application, Server): void $coroutine
     */
    public function addWorkerCoroutine(WorkerCoroutineInterface|callable $coroutine): void {
        $this->workerCoroutines[] = $coroutine;
    }

    /**
     * Coroutines from the `workerCoroutines` config key: classes implementing
     * WorkerCoroutineInterface with a constructor without required arguments.
     */
    private function initializeWorkerCoroutines(): void {
        $classes = $this->config->getConfigFromKey(ApplicationConstants::APP_WORKER_COROUTINES_CONFIG_NAME);
        if (empty($classes)) {
            return;
        }
        if (!is_array($classes)) {
            throw new \RuntimeException('workerCoroutines must be a list of class names.');
        }

        foreach ($classes as $class) {
            if (!is_string($class) || !Utilities::classImplementInterface($class, WorkerCoroutineInterface::class)) {
                throw new \RuntimeException(sprintf(
                    'Worker coroutine "%s" must be a class implementing %s.',
                    is_string($class) ? $class : get_debug_type($class),
                    WorkerCoroutineInterface::class,
                ));
            }
            $instance = new $class();
            if ($instance instanceof WorkerCoroutineInterface) {
                $this->workerCoroutines[] = $instance;
            }
        }
    }

    private function startWorkerCoroutines(Server $server): void {
        $stop = $this->getStopSignal();

        foreach ($this->workerCoroutines as $coroutine) {
            Coroutine::create(function () use ($coroutine, $stop, $server): void {
                try {
                    if ($coroutine instanceof WorkerCoroutineInterface) {
                        $coroutine->run($stop, $this, $server);
                    } else {
                        $coroutine($stop, $this, $server);
                    }
                } catch (\Throwable $e) {
                    $this->logger->error(sprintf(
                        'Worker coroutine %s failed: %s',
                        is_object($coroutine) ? $coroutine::class : 'callable',
                        $e->getMessage(),
                    ), ['exception' => $e]);
                }
            });
        }
    }

    /**
     * Инициализация маршрутов
     */
    private function initializeRoutes(?RoutesCollectionBuilder $routesCollectionBuilder): void {
        $this->routesCollectionBuilder = $routesCollectionBuilder ?? new RoutesCollectionBuilder($this->config);
        $this->routesCollection = $this->routesCollectionBuilder->buildRoutesCollection();
    }

    /**
     * Request handler from the `requestHandler` config key.
     */
    private function initializeRequestHandler(): void {
        $handlerClass = $this->config->getConfigFromKey(ApplicationConstants::APP_REQUEST_HANDLER_CONFIG_NAME);
        if ($handlerClass === null || $handlerClass === '') {
            return;
        }

        if (!is_string($handlerClass) || !Utilities::classImplementInterface($handlerClass, RequestHandlerInterface::class)) {
            throw new \RuntimeException(sprintf(
                'Request handler "%s" must be a class implementing %s.',
                is_string($handlerClass) ? $handlerClass : get_debug_type($handlerClass),
                RequestHandlerInterface::class,
            ));
        }

        $handler = new $handlerClass();
        if ($handler instanceof RequestHandlerInterface) {
            $this->requestHandler = $handler;
        }
    }

    /**
     * Handles every request with the given handler instead of the router. Call before the server starts.
     */
    public function setRequestHandler(?RequestHandlerInterface $requestHandler): void {
        $this->requestHandler = $requestHandler;
    }

    public function getRequestHandler(): ?RequestHandlerInterface {
        return $this->requestHandler;
    }

    /**
     * Connection pools from the `connectionPools` config. Only definitions are created here, in the
     * master process; every worker opens its own connections on first use, after the fork.
     */
    private function initializeConnectionPools(): void {
        $this->connectionPools = PoolRegistry::fromConfig(
            $this->config->getConfigFromKey(ApplicationConstants::APP_CONNECTION_POOLS_CONFIG_NAME),
            $this->logger,
        );
    }

    /**
     * Named connection pools of the application ({@see PoolRegistry}).
     */
    public function getConnectionPools(): PoolRegistry {
        return $this->connectionPools;
    }

    /**
     * Инициализация контейнера состояния
     */
    private function initializeStateContainer(): void {
        $this->stateContainer = new StateContainerWrapper(new \stdClass());

        $stateContainerInit = $this->config->getConfigFromKey(ApplicationConstants::APP_STATE_CONTAINER_INITIATION_CONFIG_NAME) ?? [];
        if (empty($stateContainerInit)) {
            return;
        }

        $stateContainer = new \stdClass();
        foreach ($stateContainerInit as $initiatorClass) {
            if (!Utilities::classImplementInterface($initiatorClass, StateContainerInitiationInterface::class)) {
                $this->logger->warning("Skipping invalid state initiator: {$initiatorClass}");
                continue;
            }

            $initiator = new $initiatorClass();
            if ($initiator instanceof StateContainerInitiationInterface) {
                $initiator->init($this);
                $stateContainer->{$initiator->getKey()} = $initiator->getResultInitiation();
            }
        }

        $this->stateContainer = new StateContainerWrapper($stateContainer);
    }

    /**
     * Global middlewares from the `globalMiddlewares` config key: a class name, or
     * `{"class": ..., "options": {...}}` (an array or, from JSON, an object).
     * They wrap every request handled by the router, including the not-found controller.
     */
    protected function initGlobalMiddlewares(): void {
        $globalMiddlewaresConfig = $this->config->getConfigFromKey('globalMiddlewares');
        if (!is_array($globalMiddlewaresConfig)) {
            return;
        }

        foreach ($globalMiddlewaresConfig as $index => $middlewareConfig) {
            if ($middlewareConfig instanceof \stdClass) {
                // json_decode() without "assoc" gives objects; options may be nested objects too.
                $middlewareConfig = json_decode((string) json_encode($middlewareConfig), true);
            }

            if (is_string($middlewareConfig)) {
                $class = $middlewareConfig;
                $options = [];
            } elseif (is_array($middlewareConfig) && isset($middlewareConfig['class']) && is_string($middlewareConfig['class'])) {
                $class = $middlewareConfig['class'];
                $options = (array) ($middlewareConfig['options'] ?? []);
            } else {
                throw new \RuntimeException(sprintf(
                    'globalMiddlewares[%s] must be a class name or an object with a "class" key.',
                    $index,
                ));
            }

            if (!Utilities::classImplementInterface($class, MiddlewareInterface::class)) {
                throw new \RuntimeException(sprintf(
                    'Global middleware "%s" must implement %s.',
                    $class,
                    MiddlewareInterface::class,
                ));
            }

            $this->globalMiddlewares[] = ['class' => $class, 'options' => $options];
        }
    }

    /**
     * Runs the global middlewares around the controller; the controller runs its own middlewares.
     */
    private function runWithGlobalMiddlewares(
        \Swoole\Http\Request $request,
        \Swoole\Http\Response $response,
        ControllerInterface $controller,
    ): \Swoole\Http\Response {
        $middlewares = $this->globalMiddlewares;

        $runner = function (\Swoole\Http\Request $request, \Swoole\Http\Response $response) use (&$runner, &$middlewares, $controller): \Swoole\Http\Response {
            if ($middlewares === []) {
                return $controller->executeWithMiddlewares();
            }

            ['class' => $class, 'options' => $options] = array_shift($middlewares);
            $middleware = Utilities::classImplementInterface($class, ConfigurableMiddlewareInterface::class)
                ? new $class($options)
                : new $class();
            if (!$middleware instanceof MiddlewareInterface) {
                throw new \RuntimeException("Global middleware {$class} must implement MiddlewareInterface");
            }

            return $middleware->process($request, $response, $this, $runner);
        };

        return $runner($request, $response);
    }

    /**
     * @return array<array{class: string, options: array<mixed>}>
     */
    public function getGlobalMiddlewares(): array {
        return $this->globalMiddlewares;
    }

    /**
     * @return array<mixed>
     */
    public function getRoutesCollection(): array {
        return $this->routesCollection;
    }

    /**
     * Выполнение HTTP запроса
     */
    public function execute(\Swoole\Http\Request $request, \Swoole\Http\Response $response, Server $server): void {
        if ($this->requestHandler !== null) {
            $this->requestHandler->handle($request, $response, $this, $server);
            return;
        }

        $itemRouteCollection = $this->routesCollectionBuilder->searchInRoute($request, $this->routesCollection);

        if (empty($itemRouteCollection)) {
            $controller = (new NotFoundControllerBuilder($request, $response, $this->config))->build();
        } else {
            $controller = $this->routesCollectionBuilder->getController($itemRouteCollection, $request, $response);
        }

        $controller->setApplication($this, $server);
        if ($this->globalMiddlewares === []) {
            $controller->executeWithMiddlewares();
        } else {
            $this->runWithGlobalMiddlewares($request, $response, $controller);
        }
        unset($controller);
    }

    /**
     * Получение конфигурации
     */
    public function getConfig(): ConfigWrapper {
        return $this->config;
    }

    /**
     * Выполнение задачи
     */
    public function taskExecute(\Swoole\Http\Server $server, int $taskId, int $reactorId, TaskDataInterface $data): TaskResulted {
        try {
            if (empty($data->getTaskClassName())) {
                throw new \InvalidArgumentException('Task class name is empty');
            }

            $TaskExecutorClassName = $data->getTaskClassName();
            if (!class_exists($TaskExecutorClassName)) {
                throw new \RuntimeException("Task executor class {$TaskExecutorClassName} not found");
            }

            if (!Utilities::classImplementInterface($TaskExecutorClassName, TaskExecutorInterface::class)) {
                throw new \RuntimeException("Class {$TaskExecutorClassName} must implement TaskExecutorInterface");
            }

            $taskExecutor = new $TaskExecutorClassName($server, $taskId, $reactorId, $data, $this);
            if (!$taskExecutor instanceof TaskExecutorInterface) {
                throw new \RuntimeException("Invalid task executor instance");
            }

            return $taskExecutor->execute();
        } catch (\Throwable $e) {
            if ($this->config->getConfigFromKey('APP_DEBUG')) {
                $this->logger->error("Task execution failed: " . $e->getMessage(), ['exception' => $e]);
            }

            $errorDetails = $this->config->getConfigFromKey('APP_DEBUG')
                ? ['message' => $e->getMessage(), 'trace' => $e->getTraceAsString()]
                : 'Task execution failed';

            return new TaskResulted($errorDetails, false);
        }
    }

    /**
     * Получение контейнера состояния
     */
    public function getStateContainer(): StateContainerWrapper {
        return $this->stateContainer;
    }
}
