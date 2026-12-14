# Changelog

## 0.4.1 — unreleased

### Fixed
- `globalMiddlewares` from the config were read but never run. They now wrap every request handled by the router, around the controller and its own middlewares, including requests without a route (the not-found controller).
- Entries of `globalMiddlewares` decoded from JSON as objects (`{"class": ..., "options": ...}`) were silently ignored by the application and rejected by `MiddlewareConfigValidator`.
- `$server->task()` without waiting printed "require 'onFinish' callback": the application now registers an empty `finish` callback when there are task workers. Register your own after `createServer()` to receive the results.
- README: connection pools do work in task executors when `task_enable_coroutine` is on.

### Changed
- A global middleware that is not found or does not implement `MiddlewareInterface` now stops the application at start-up (it used to be ignored, as were all global middlewares).

### Deprecated
- The `#[GlobalMiddleware]` attribute: it has never been read by the framework. Use the `globalMiddlewares` config key.

## 0.4.0 — unreleased

### Added
- Connection pools: `connectionPools` config, `Application::getConnectionPools()`, PDO and Redis factories, your own factories via `ConnectionFactoryInterface`. Each worker opens its own connections after the fork; pools close on `workerStop`.
- Worker coroutines: `workerCoroutines` config and `Application::addWorkerCoroutine()` start long-running loops in every HTTP worker. They get a `StopSignal` (`sleep()`, `isStopping()`) that wakes them as soon as the worker stops. `Application::getStopSignal()` returns the signal of the current worker.
- `workerExit` event for custom event handlers; it runs once per worker while the event loop still works.
- Request handler: `requestHandler` config and `Application::setRequestHandler()` take every request instead of the router (`RequestHandlerInterface`).
- PSR-3 logging: fifth constructor argument `?LoggerInterface $logger`, `logger` config key, `Application::getLogger()` / `setLogger()`. The default `ErrorLogLogger` writes `[SwooleApp] LEVEL: message` with `error_log()`.
- Support for `task_enable_coroutine`: the task handler takes the `Swoole\Server\Task` object and returns the result with `$task->finish()`.
- `SWOOLE.hook_flags` accepts the names of Swoole constants joined with `|`, e.g. `"SWOOLE_HOOK_ALL|SWOOLE_HOOK_CURL"`.

### Changed
- Swoole defaults when the config does not set them: `hook_flags = SWOOLE_HOOK_ALL` (was Swoole's `0`, no coroutine hooks), `reload_async = true`, `max_wait_time = 10`. Set them explicitly to keep the old behaviour.
- `ConfigBuilder` reads environment variables with `getenv()` as well as `$_ENV`; `$_ENV` wins on conflicts. Docker variables no longer need `variables_order = "EGPCS"`.
- Routes match only paths with the same number of segments; a trailing slash is ignored. `/api/{v}/items` no longer answers `/api/v1/items/extra`.
- Framework messages go to the logger instead of `echo` and `error_log()`. "Process started/stopping" lines are now `INFO` log records, not standard output.
- The router is built once and reused for every request.

### Fixed
- Stopping or reloading a server with cyclic jobs ended with "all coroutines are asleep - deadlock" after `max_wait_time`: the jobs now stop on `workerExit` (SwooleApp issue #8).
- `startupSleep = 0` in a cyclic job caused the warning "Timer must be >= 0.001".
- `task_enable_coroutine = true` broke every task with `ArgumentCountError`.
- A request path shorter than a route pattern caused the warning "Undefined array key".

### Removed
- Deprecated `Application::initCyclicJobs()`; cyclic jobs start in `workerStart` (`initCyclicJobsWithWorker()`).

### Upgrade notes
- If your code relied on blocking I/O outside coroutines staying blocking, set `"hook_flags": 0`.
- Code that parsed "Process started" lines from standard output must read the log instead.
- Long loops started in `workerStart` handlers should sleep with `$app->getStopSignal()->sleep()` instead of `Coroutine::sleep()`, or move to `workerCoroutines`.
