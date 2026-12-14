<?php

namespace Sidalex\SwooleApp\Classes\CyclicJobs;

use Psr\Log\LoggerInterface;
use Sidalex\SwooleApp\Classes\Constants\CyclicJobsDistributionStrategy;
use Sidalex\SwooleApp\Classes\Logger\ErrorLogLogger;
use Sidalex\SwooleApp\Classes\Worker\StopSignal;
use Sidalex\SwooleApp\Classes\Wrapper\ConfigWrapper;
use Swoole\Coroutine;
use Swoole\Http\Server;

class CyclicJobOrchestrator {
    /**
     * @var CyclicJobsInterface[]
     */
    private array $jobs;
    private ConfigWrapper $config;
    private int $workerId;
    private Server $server;
    /**
     * @var int[]
     */
    private array $runningJobs = [];
    private StopSignal $stop;
    private LoggerInterface $logger;
    private bool $shutdownRequested = false;
    /**
     * @var array<int|string, mixed>
     */
    private array $jobStats = [];
    private bool $isTaskWorker;
    private string $workerType;

    private const DEFAULT_MONITORING_INTERVAL = 60;
    private const ERROR_RETRY_DELAY = 5;

    /**
     * @param CyclicJobsInterface[] $jobs
     */
    public function __construct(
        array $jobs,
        ConfigWrapper $config,
        int $workerId,
        Server $server,
        ?StopSignal $stop = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->stop = $stop ?? new StopSignal();
        $this->logger = $logger ?? new ErrorLogLogger();
        $this->jobs = $jobs;
        $this->config = $config;
        $this->workerId = $workerId;
        $this->server = $server;
        $this->isTaskWorker = $server->taskworker;
        $this->workerType = $this->isTaskWorker ? 'task_worker' : 'http_worker';
    }

    /**
     * Запуск циклических задач
     */
    public function start(): void {
        // Критическая проверка: НЕ запускаем в task-воркерах
        if ($this->isTaskWorker) {
            $this->logger->info(sprintf(
                "[Worker %d][task_worker] Циклические задачи не запускаются в task-воркерах",
                $this->workerId
            ));
            return;
        }

        $strategy = $this->getDistributionStrategy();

        // Безопасно получаем количество HTTP воркеров
        $totalWorkers = (int)($this->server->setting['worker_num'] ?? swoole_cpu_num());

        $this->logStrategyInfo($strategy, $totalWorkers);

        $jobsStarted = 0;
        foreach ($this->jobs as $index => $job) {
            if ($this->shouldRunJob($strategy, $index, $totalWorkers)) {
                $this->startJob($job, $index);
                $jobsStarted++;
            }
        }

        if ($jobsStarted > 0) {
            $this->logger->info(sprintf(
                "[Worker %d][http_worker] Запущено циклических задач: %d",
                $this->workerId,
                $jobsStarted
            ));
            $this->startMonitoring();
        }
    }

    /**
     * Логирование информации о стратегии
     */
    private function logStrategyInfo(CyclicJobsDistributionStrategy $strategy, int $totalWorkers): void {
        $strategyName = match ($strategy) {
            CyclicJobsDistributionStrategy::ALL_WORKERS => 'ALL_WORKERS',
            CyclicJobsDistributionStrategy::DEDICATED_WORKER => 'DEDICATED_WORKER',
            CyclicJobsDistributionStrategy::ROUND_ROBIN => 'ROUND_ROBIN',
        };

        $logMsg = sprintf(
            "[Worker %d][http_worker] Стратегия: %s, всего HTTP воркеров: %d",
            $this->workerId,
            $strategyName,
            $totalWorkers
        );

        if ($strategy === CyclicJobsDistributionStrategy::DEDICATED_WORKER) {
            if ($this->workerId === 0) {
                $logMsg .= " - ВЫДЕЛЕННЫЙ ВОРКЕР (только циклические задачи, HTTP запросы не обрабатывает)";
            } else {
                $logMsg .= " - HTTP воркер для запросов";
            }
        }

        $this->logger->info($logMsg);
    }

    /**
     * Проверка, должен ли воркер запускать задачу
     */
    private function shouldRunJob(
        CyclicJobsDistributionStrategy $strategy,
        int $jobIndex,
        int $totalWorkers
    ): bool {
        // Всегда проверяем, что это не task воркер
        if ($this->isTaskWorker) {
            return false;
        }

        return match ($strategy) {
            CyclicJobsDistributionStrategy::ALL_WORKERS => true,

            CyclicJobsDistributionStrategy::DEDICATED_WORKER =>
                $this->workerId === 0, // Только worker 0

            CyclicJobsDistributionStrategy::ROUND_ROBIN =>
                ($this->workerId % max(1, $totalWorkers)) === ($jobIndex % max(1, $totalWorkers)),
        };
    }

    /**
     * Запуск одной циклической задачи
     */
    private function startJob(CyclicJobsInterface $job, int $index): void {
        $jobClass = get_class($job);

        $this->jobStats[$index] = [
            'class' => $jobClass,
            'started_at' => time(),
            'worker_id' => $this->workerId,
            'worker_type' => $this->workerType,
            'runs' => 0,
            'errors' => 0,
            'restarts' => 0,
        ];

        $cid = Coroutine::create(function () use ($job, $index, $jobClass) {
            $this->logger->info(sprintf(
                "[Worker %d][http_worker] Запущена циклическая задача: %s (интервал: %.1fс, старт через: %.1fс)",
                $this->workerId,
                $jobClass,
                $job->getTimeSleepSecond(),
                $job->getStartupSleepSecond()
            ));

            // Начальная задержка; прерывается остановкой воркера, 0 — без задержки
            $running = $this->stop->sleep($job->getStartupSleepSecond());

            while ($running) {
                try {
                    $startTime = microtime(true);
                    $job->runJob();

                    $this->jobStats[$index]['runs']++;
                    $this->jobStats[$index]['last_run'] = time();
                    $this->jobStats[$index]['last_duration'] = microtime(true) - $startTime;

                    $running = $this->stop->sleep($job->getTimeSleepSecond());

                } catch (\Throwable $e) {
                    $this->handleJobError($e, $jobClass, $index);
                    $running = $this->stop->sleep(self::ERROR_RETRY_DELAY);
                }
            }

            unset($this->runningJobs[$index]);
            $this->logger->info(sprintf(
                "[Worker %d][http_worker] Job %s остановлен",
                $this->workerId,
                $jobClass
            ));
        });

        $this->runningJobs[$index] = $cid;
    }

    /**
     * Обработка ошибки задачи
     */
    private function handleJobError(\Throwable $e, string $jobClass, int $index): void {
        $errorMsg = sprintf(
            "[Worker %d][http_worker] Cyclic job %s failed: %s\n%s",
            $this->workerId,
            $jobClass,
            $e->getMessage(),
            $e->getTraceAsString()
        );
        $this->logger->error($errorMsg);

        $this->jobStats[$index]['errors']++;
        $this->jobStats[$index]['last_error'] = [
            'time' => time(),
            'message' => $e->getMessage(),
        ];
    }

    /**
     * Запуск мониторинга задач
     */
    private function startMonitoring(): void {
        $interval = (int)$this->config->getConfigFromKey('cyclic_jobs.monitoring_interval')
            ?: self::DEFAULT_MONITORING_INTERVAL;

        Coroutine::create(function () use ($interval) {
            while ($this->stop->sleep($interval)) {
                $this->checkJobsHealth();

                if ($this->config->getConfigFromKey('APP_DEBUG')) {
                    $this->logStats();
                }
            }
        });
    }

    /**
     * Проверка здоровья задач
     */
    private function checkJobsHealth(): void {
        foreach ($this->runningJobs as $index => $cid) {
            if (!Coroutine::exists($cid)) {
                $this->logger->warning(sprintf(
                    "[Worker %d][http_worker] Job %s упал, перезапуск...",
                    $this->workerId,
                    $this->jobStats[$index]['class'] ?? 'unknown'
                ));

                $this->jobStats[$index]['restarts']++;

                if (isset($this->jobs[$index])) {
                    $this->startJob($this->jobs[$index], $index);
                }
            }
        }
    }

    /**
     * Логирование статистики
     */
    private function logStats(): void {
        $stats = [
            'worker' => $this->workerId,
            'worker_type' => $this->workerType,
            'timestamp' => date('Y-m-d H:i:s'),
            'jobs' => $this->jobStats
        ];

        $this->logger->debug(sprintf(
            "[Worker %d][http_worker] Cyclic jobs stats: %s",
            $this->workerId,
            json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        ));
    }

    /**
     * Остановка всех задач: будит задачи, которые ждут следующего запуска, и не даёт начать новый.
     * Задача, которая сейчас выполняется, завершает текущий запуск. Не ждёт и не блокирует, поэтому
     * безопасна в workerExit и workerStop (workerStop выполняется вне корутины).
     */
    public function shutdown(): void {
        $this->stop->stop();

        if ($this->shutdownRequested) {
            return;
        }
        $this->shutdownRequested = true;

        $this->logger->info(sprintf(
            "[Worker %d][%s] Cyclic jobs shutdown requested. Jobs running: %d",
            $this->workerId,
            $this->workerType,
            count($this->runningJobs)
        ));
    }

    /**
     * Число задач, которые ещё не завершились.
     */
    public function getRunningJobsCount(): int {
        return count($this->runningJobs);
    }

    /**
     * Получение стратегии распределения
     */
    private function getDistributionStrategy(): CyclicJobsDistributionStrategy {
        // 1. Проверяем переменную окружения
        $envStrategy = getenv('SWOOLE_APP_CYCLIC_JOBS_STRATEGY');
        if ($envStrategy !== false && !empty($envStrategy)) {
            return $this->matchStrategy($envStrategy);
        }

        // 2. Проверяем конфиг
        $cyclicJobsConfig = $this->config->getConfigFromKey('cyclic_jobs');
        if ($cyclicJobsConfig && isset($cyclicJobsConfig->strategy)) {
            return $this->matchStrategy($cyclicJobsConfig->strategy);
        }

        // 3. По умолчанию
        return CyclicJobsDistributionStrategy::ALL_WORKERS;
    }

    /**
     * Преобразование строки в стратегию
     */
    private function matchStrategy(string $strategy): CyclicJobsDistributionStrategy {
        return match (strtoupper(trim($strategy))) {
            'DEDICATED_WORKER' => CyclicJobsDistributionStrategy::DEDICATED_WORKER,
            'ROUND_ROBIN' => CyclicJobsDistributionStrategy::ROUND_ROBIN,
            default => CyclicJobsDistributionStrategy::ALL_WORKERS,
        };
    }

    /**
     * @return array{worker_id: int, worker_type: string, is_task_worker: bool, is_http_worker: bool}
     */
    public function getProcessInfo(): array {
        return [
            'worker_id' => $this->workerId,
            'worker_type' => $this->workerType,
            'is_task_worker' => $this->isTaskWorker,
            'is_http_worker' => !$this->isTaskWorker,
        ];
    }
}