# sidalex/swoole-app


[![Latest Stable Version](http://poser.pugx.org/sidalex/swoole-app/v)](https://packagist.org/packages/sidalex/swoole-app) [![Total Downloads](http://poser.pugx.org/sidalex/swoole-app/downloads)](https://packagist.org/packages/sidalex/swoole-app) [![Latest Unstable Version](http://poser.pugx.org/sidalex/swoole-app/v/unstable)](https://packagist.org/packages/sidalex/swoole-app) [![License](http://poser.pugx.org/sidalex/swoole-app/license)](https://packagist.org/packages/sidalex/swoole-app) [![PHP Version Require](http://poser.pugx.org/sidalex/swoole-app/require/php)](https://packagist.org/packages/sidalex/swoole-app)

[en](#sidalexswoole-app-framework-for-working-with-swoole) | [ru](#sidalexswoole-app-фреймворк-для-работы-со-swoole)
# Swoole-app Framework for Working with Swoole
<!-- TOC -->
* [Install](#install)
* [Config](#config)
* [List of config parameters](#list-of-config-parameters)
    * [.env File Format or environment variables in docker](#env-file-format-or-environment-variables-in-docker)
    * [Server Configuration](#server-configuration)
        * [Server Mode](#server-mode)
        * [Server Host and Port](#server-host-and-port)
        * [Defaults Set by SwooleApp](#defaults-set-by-swooleapp)
    * [Configuration Validation](#configuration-validation)
* [Task](#task)
    * [Methods:](#methods-)
        * [task](#task-1)
        * [taskwait](#taskwait)
    * [Coroutine Tasks](#coroutine-tasks)
* [BasicTaskData](#basictaskdata)
    * [Parameters](#parameters)
* [TaskResulted](#taskresulted)
    * [Properties:](#properties-)
* [Cyclic Job](#cyclic-job)
    * [Stopping Cyclic Jobs](#stopping-cyclic-jobs)
* [Middleware](#middleware)
    * [Global Middleware](#global-middleware)
    * [Controller-specific Middleware](#controller-specific-middleware)
    * [Creating Custom Middleware](#creating-custom-middleware)
    * [Configurable Middleware](#configurable-middleware)
    * [Middleware Configuration Validation](#middleware-configuration-validation)
* [Controller](#controller)
    * [uri attribute parameter](#uri-attribute-parameter)
    * [method attribute parameter](#method-attribute-parameter)
    * [Request processing](#request-processing)
    * [Response](#response)
    * [Request](#request)
* [notFoundController](#notfoundcontroller)
* [State Containers](#state-containers)
    * [Creating a State Container](#creating-a-state-container)
    * [Accessing State Containers](#accessing-state-containers)
    * [Best Practices State Containers](#best-practices-state-containers)
* [Custom Event Handlers](#custom-event-handlers)
    * [Events](#events)
    * [Handler Format](#handler-format)
    * [Priority](#priority)
    * [Error Handling](#error-handling)
    * [Examples](#examples)
* [Connection Pools](#connection-pools)
    * [Defining Pools in the Config](#defining-pools-in-the-config)
    * [Using a Connection](#using-a-connection)
    * [Your Own Connection Factory](#your-own-connection-factory)
    * [Errors](#errors)
* [Worker Coroutines](#worker-coroutines)
* [Request Handler](#request-handler)
* [Logging](#logging)
<!-- TOC -->


## Install

To install, execute the following commands:

```
composer require sidalex/swoole-app
```

To run the Swoole application, you need to create a script named server.php with the following content:

```php
<?php
declare(strict_types=1);
require_once "./vendor/autoload.php";

$config = json_decode(file_get_contents('./config.json'));

$app = new \Sidalex\SwooleApp\Application($config);
$server = $app->createServer();
$server->start();
```

The `$config` variable should be `\stdClass` and can contain parameters described [here](#config).

By default, the server runs on `0.0.0.0:9501`. You can override these values via environment variables or config.json:

To run background processes that should execute periodically (not triggered by user action but by scheduler), the CyclicJobsInterface is implemented. For a more detailed description of its usage, see here. To automatically start background cyclic processes, they need to be specified in the config here.

To create application endpoints, you need to create controllers classes. For each endpoint, you need to create your own class. Alternatively, create your own routing rule via notFoundController.

All operations inside CyclicJobs and controllers must be non-blocking. Otherwise, instead of increasing performance, you may lose it significantly, and the next request will not be processed until the blocking operation is completed.

All blocking operations must be wrapped in TaskExecutorInterface and executed as separate Task.

## Config
To run the application, you need to create a stdClass with a set of properties (described in more detail below).

The intended use is to initiate configuration data from a json file, see example server.php




```php
$config = json_decode(file_get_contents('./config.json'));
```

## List of config parameters
```php
$config = new stdClass();
$config->notFoundController = 'appNameSpaceMyApp\MyNotFoundController';
$config->controllers = [
'appNameSpaseMyApp\MyFirstControllerNamespace',
'appNameSpaseMyApp\MySecondControllerNamespace',
'appNameSpaseMyApp\MyThreeControllerNamespace',
];
$config->CyclicJobs =[
'appNameSpaseMyApp\MyFirstCyclicJobsClass',
'appNameSpaseMyApp\MySecondCyclicJobsClass',
'appNameSpaseMyApp\MyThreeCyclicJobsClass',
];
```


### .env File Format or environment variables in docker

Variables must start with `SWOOLE_APP_` prefix. Example:

```ini
SWOOLE_APP_DEBUG=true
SWOOLE_APP_DB__HOST=localhost
SWOOLE_APP_DB__PORT=3306
```

Gets converted to:

```php
object(stdClass) {
  ["DEBUG"] => true
  ["DB"] => object(stdClass) {
    ["HOST"] => "localhost"
    ["PORT"] => 3306
  }
}
```

**Priority order:**
1. Variables from `.env` file are loaded first
2. Environment variables of the process (`getenv()` and `$_ENV`, `$_ENV` wins) or passed to constructor override `.env` values

The process environment is read with `getenv()` as well, so variables set by Docker work without `variables_order = "EGPCS"` in php.ini.

This allows you to define default values in `.env` file and override them via Docker or system environment variables.
```

### Server Configuration

The framework allows configuring Swoole server parameters either through environment variables or via config.json.

#### Server Mode

You can configure the server to run in different modes:

- `SWOOLE_PROCESS` (default) - Multi-process mode (recommended for production)
- `SWOOLE_BASE` - Single worker mode (simpler, useful for debugging)

Configuration via environment variables:
```ini
SWOOLE_APP_SERVER_MODE=PROCESS
# or
SWOOLE_APP_SERVER_MODE=BASE
```

Configuration via config.json:
```json
{
    "server": {
        "mode": "PROCESS"
    }
}
```
or
```json
{
    "server": {
        "mode": "BASE"
    }
}
```

#### Server Host and Port

You can configure the server host and port:

Configuration via environment variables:
```ini
SWOOLE_APP_SERVER_HOST=0.0.0.0
SWOOLE_APP_SERVER_PORT=9501
```

Configuration via config.json:
```json
{
    "server": {
        "host": "0.0.0.0",
        "port": 9501
    }
}
```

When using the Application class, you can create and start the server:

```php
$app = new \Sidalex\SwooleApp\Application($config);
$server = $app->createServer(); // Uses configured host/port/mode
$server->start();
```

#### Swoole Server Parameters

You can configure additional Swoole server parameters via environment variables using the `SWOOLE__` prefix:

```ini
SWOOLE_APP_DEBUG=true
SWOOLE_APP_SWOOLE__WORKER_NUM=4
SWOOLE_APP_SWOOLE__TASK_WORKER_NUM=8
SWOOLE_APP_SWOOLE__DAEMONIZE=false
SWOOLE_APP_SWOOLE__LOG_FILE=/var/log/swoole.log
SWOOLE_APP_SWOOLE__REACTOR_NUM=2
SWOOLE_APP_SWOOLE__MAX_REQUEST=1000
SWOOLE_APP_SWOOLE__TASK_ENABLE_COROUTINE=true
SWOOLE_APP_SWOOLE__PACKAGE_MAX_LENGTH=1048576
SWOOLE_APP_SWOOLE__BUFFER_OUTPUT_SIZE=1048576
```

Or via config.json:

```json
{
    "SWOOLE": {
        "worker_num": 4,
        "task_worker_num": 8,
        "daemonize": false,
        "log_file": "/var/log/swoole.log",
        "reactor_num": 2,
        "max_request": 1000,
        "task_enable_coroutine": true,
        "package_max_length": 1048576,
        "buffer_output_size": 1048576
    }
}
```

**Parameters:**
- `worker_num` - Number of worker processes (default: CPU cores)
- `task_worker_num` - Number of task worker processes (default: CPU cores * 10)
- `daemonize` - Run server in daemon mode
- `log_file` - Path to log file
- `reactor_num` - Number of reactor threads
- `max_request` - Max requests per worker before recycling
- `task_enable_coroutine` - Enable coroutines in task workers
- `package_max_length` - Maximum packet size
- `buffer_output_size` - Output buffer size

For full list of parameters, see [Swoole Documentation](https://wiki.swoole.com/ru/#/server/setting)

#### Defaults Set by SwooleApp

SwooleApp sets these Swoole settings unless your config sets them:

| Setting | Default | Why |
|---|---|---|
| `hook_flags` | `SWOOLE_HOOK_ALL` | Blocking I/O (PDO, phpredis, curl, sockets, `sleep`) switches coroutines instead of stopping the worker. Swoole's own default is `0` |
| `reload_async` | `true` | A stopping worker calls `workerExit` and lets running coroutines finish |
| `max_wait_time` | `10` | Seconds a stopping worker waits for its coroutines before it is killed |

`hook_flags` accepts an integer or the names of the Swoole constants joined with `|`, which is handy in JSON and environment variables:

```json
{ "SWOOLE": { "hook_flags": "SWOOLE_HOOK_ALL|SWOOLE_HOOK_CURL" } }
```

Set `"hook_flags": 0` to turn the hooks off. In Swoole 6 `SWOOLE_HOOK_ALL` includes `SWOOLE_HOOK_NATIVE_CURL`; `SWOOLE_HOOK_CURL` is a separate, older curl hook.

`max_request` is not set: Swoole's default `0` never restarts a worker. If you set it, a worker restarts after that many requests; with `reload_async` the restart is graceful, background coroutines get the stop signal and pools close their connections.

#### Complete Configuration Example

See `config.json.example` for a complete configuration file with all application and Swoole server parameters.

### Configuration Validation

1. Create validator class:
```php
use Sidalex\SwooleApp\Classes\Validators\ConfigValidatorInterface;

class DatabaseConfigValidator implements ConfigValidatorInterface
{
    public function validate(\stdClass $config): void
    {
        if (!isset($config->DB->HOST)) {
            throw new \RuntimeException("Database host required");
        }
    }
}
```

2. Validate config:
```php
if (!$builder->validate([DatabaseConfigValidator::class])) {
    $errors = $builder->getErrors();
    // Handle errors
}
```

notFoundController - a string with the class that handles routes not found by the default flow. This class must implement Sidalex\SwooleApp\Classes\Controllers\ControllerInterface.

controllers - an array of namespaces in which the search for Controller classes (implementing the Sidalex\SwooleApp\Classes\Controllers\ControllerInterface interface) will be carried out recursively. Additionally, for controller class implementation, inheritance from AbstractController can be used. For more details, see here.

CyclicJobs - an array of classes implementing the CyclicJobsInterface interface which are launched when the application starts and executed cyclically at a certain interval of time. For more details, see here.


## Task

Tasks represent processes that run outside of the asynchronous execution process and can be invoked from any part of the application.

These processes may contain blocking operations.

To run a task, you need to create an object of the BasicTaskData class or use your own class implementing the TaskDataInterface interface. Learn more here.

### Methods:
#### task
Task Runs a task without waiting for its completion.
```php
Swoole\Server->task(Sidalex\SwooleApp\Classes\Tasks\Data\TaskDataInterface $data, int $dstWorkerId = -1, callable $finishCallback = null);
```
$data: An object implementing the Sidalex\SwooleApp\Classes\Tasks\Data\TaskDataInterface. By default, the BasicTaskData class is recommended. Learn more here.

$dstWorkerId: Worker process ID. If not provided, Swoole server will choose a random and unoccupied worker process for you.

$finishCallback: A callback to be executed before the task finishes. This parameter is optional.

#### taskwait
Taskwait Runs a task with waiting for its completion and getting the result. Result waiting is done in a non-blocking manner. Tasks can be launched from the controller.
```php
$result = Swoole\Server->taskwait((Sidalex\SwooleApp\Classes\Tasks\Data\TaskDataInterface $data, float $timeout = 0.5, int $dstWorkerId = -1) :TaskResulted
```

$data: An object implementing the Sidalex\SwooleApp\Classes\Tasks\Data\TaskDataInterface. By default, the BasicTaskData class is recommended. Learn more here.

$timeout: Timeout period for task completion in seconds. If the timeout is reached, false will be returned. Minimum value is 1 ms.

$dstWorkerId: Worker process ID. If not provided, Swoole server will choose a random and unoccupied worker process for you.

$result: The result of the task execution, should be an instance of the TaskResulted class. Learn more here.

### Coroutine Tasks

With `"task_enable_coroutine": true` Swoole runs every task in a coroutine and passes a `Swoole\Server\Task` object instead of the task arguments. SwooleApp registers the matching handler itself and sends the `TaskResulted` back with `$task->finish()`, so `task()` and `taskwait()` work the same in both modes. In coroutine mode a task executor may use coroutine I/O (`Coroutine::sleep`, hooked PDO or Redis) without blocking other tasks of the same task worker.

In coroutine mode task executors can use [connection pools](#connection-pools): every task worker has pools of its own, opened after the fork. Use `withConnection()`, so the connection goes back to the pool when the task ends. Without `task_enable_coroutine` tasks run outside a coroutine and pools are not available.

`$server->task()` without waiting needs a `finish` callback in Swoole. SwooleApp registers an empty one when there are task workers; register your own after `createServer()` if you need the results.

## BasicTaskData
The BasicTaskData class is a part of Sidalex\SwooleApp framework and can be found in the Classes\Tasks\Data directory. It is used for creating task data to be executed by Swoole Task Worker.

Usage
Create an instance of BasicTaskData and pass two parameters to the constructor:

The name of the class that will be created in the task for execution. This class must implement the TaskExecutorInterface interface.
An array of context data required for executing the logic contained in the task class.
```php
$taskData = new BasicTaskData('Sidalex\TestSwoole\Tasks\TestTaskExecutor', ['test' => 'test1']);
```

$taskData object can then be passed to the taskwait() method of the Swoole Server to execute the task synchronously and get the result.
```php
$taskResult = $this->server->taskwait($taskData);
var_export($taskResult->getResult());
```

### Parameters
Class Name - The first parameter is a string representing the name of the class that will be created in the task for execution. This class must implement the TaskExecutorInterface interface.

Context Data - The second parameter is an associative array of data required for executing the logic contained in the task class.

Example
```php
$taskData = new BasicTaskData('Sidalex\TestSwoole\Tasks\TestTaskExecutor', ['test' => 'test1']);
        /**
         * @var $taskResult TaskResulted
         */
        $taskResult =  $this->server->taskwait($taskData);
        var_export($taskResult->getResult());

```

## TaskResulted
Description: The TaskResulted class represents the result of task execution. It contains information about whether the task was successfully executed and its result.

### Properties:

$success - a private property containing information about the success of the task execution.

$result - a private property containing the result of the task execution.

__construct(mixed $inData, bool $success = true) - the class constructor, accepting input data and information about the success of the task execution.

Methods:

getResult(): mixed - a method returning the result of the task execution. It may throw a TaskException exception.

isSuccess(): bool - a method returning information about the success of the task execution.

Example:
```php
$taskData = new BasicTaskData('Sidalex\TestSwoole\Tasks\TestTaskExecutor', ['test' => 'test1']);
/**
* @var $taskResult TaskResulted
*/
$taskResult =  $this->server->taskwait($taskData);
var_export($taskResult->getResult());
```

## Cyclic Job
This is the code that requires periodic execution. This mechanism allows you to run scripts at regular intervals. It replaces cron.

To initialize Cyclic Job, you need to declare the CyclicJobs parameter in the configuration file.

Example initialization of config using stdClass:
```php
$config = new stdClass();
$config->CyclicJobs =[
"Sidalex\TestSwoole\CyclicJobs\TestCyclicJobs",
];
```
Example initialization of config using a json file:
```php
{
"CyclicJobs": [
"Sidalex\\TestSwoole\\CyclicJobs\\TestCyclicJobs"
]
}
```

Example class for Cyclic Job:
```php
class MyCyclicJob implements CyclicJobsInterface
{
private $application;
private $server;

    public function __construct(Application $application, Server $server)
    {
        $this->application = $application;
        $this->server = $server;
    }

    public function getTimeSleepSecond(): float
    {
        // Returns the sleep time in seconds
        return 5.0;
    }

    public function runJob(): void
    {
        $arr = [1,2,3,4,5,6,7,8,9];
        foreach ($arr as $value){
            if($value % 3 == 0)
            {
                echo "example";
            }
        }
    }
}
```
Any class specified in the config must implement the CyclicJobsInterface interface.

getTimeSleepSecond - returns the time in seconds at which the runJob method will be executed periodically.

runJob - a method that contains the useful payload in terms of business logic. This is the code that contains the main business logic that should be executed cyclically.



### Stopping Cyclic Jobs

The orchestrator sleeps between runs with the worker's [stop signal](#worker-coroutines). When the worker exits (shutdown, reload, `max_request`), the sleeps end at once and the job coroutines return, so the worker does not hang until `max_wait_time`. A run that is in progress is finished, not interrupted. `startupSleep` may be `0`.

## Middleware

The application supports a Middleware system for HTTP request processing.

### Global Middleware

Global Middleware are configured in the application configuration:

```php
$config = new \stdClass();
$config->globalMiddlewares = [
    // Simple string - middleware class
    'App\Middleware\AuthMiddleware',
    
    // Or array with class and options
    [
        'class' => 'App\Middleware\CorsMiddleware',
        'options' => ['origins' => ['https://example.com']]
    ]
];
```

In `config.json` an entry with options is an object:

```json
"globalMiddlewares": [
    "App\\Middleware\\AuthMiddleware",
    {"class": "App\\Middleware\\CorsMiddleware", "options": {"origins": ["https://example.com"]}}
]
```

Global middlewares wrap every request the router handles, in the order they are listed, around the controller and its own middlewares: `Global1 → Global2 → controller middlewares → controller`. They also run for requests without a route (the not-found controller), so a CORS or authentication middleware covers every path. A global middleware that does not call `$next` stops the request. With a [request handler](#request-handler) the router is not used, and global middlewares do not run.

A global middleware that is not found or does not implement `MiddlewareInterface` stops the application at start-up. The `#[GlobalMiddleware]` attribute is deprecated: it never had any effect.

### Controller-specific Middleware

Middleware can be attached to specific controllers using attributes:

```php
use Sidalex\SwooleApp\Classes\Controllers\Route;
use Sidalex\SwooleApp\Classes\Middleware\Middleware;

#[Route(uri: '/api/protected', method: 'GET')]
#[Middleware(middlewareClass: 'App\Middleware\AuthMiddleware')]
#[Middleware(middlewareClass: 'App\Middleware\LogMiddleware', options: ['level' => 'info'])]
class ProtectedController extends AbstractController
{
    public function execute(): \Swoole\Http\Response
    {
        // Controller logic
    }
}
```

### Creating Custom Middleware

Middleware must implement `MiddlewareInterface`:

```php
use Sidalex\SwooleApp\Classes\Middleware\MiddlewareInterface;
use Sidalex\SwooleApp\Application;

class AuthMiddleware implements MiddlewareInterface
{
    public function process(
        \Swoole\Http\Request $request,
        \Swoole\Http\Response $response,
        Application $application,
        callable $next
    ): \Swoole\Http\Response {
        // Authentication check
        if (!$this->isAuthenticated($request)) {
            $response->setStatusCode(401);
            $response->end('Unauthorized');
            return $response;
        }
        
        // Continue middleware chain
        return $next($request, $response);
    }
}
```

### Configurable Middleware

For middleware that requires configuration, implement `ConfigurableMiddlewareInterface`:

```php
use Sidalex\SwooleApp\Classes\Middleware\ConfigurableMiddlewareInterface;

class CorsMiddleware implements ConfigurableMiddlewareInterface
{
    private array $options;
    
    public function __construct(array $options = [])
    {
        $this->options = $options;
    }
    
    public function process(/* ... */): \Swoole\Http\Response
    {
        // Use configuration options
        $allowedOrigins = $this->options['origins'] ?? ['*'];
        // ...
    }
}
```

### Middleware Configuration Validation

To validate middleware configuration, use `MiddlewareConfigValidator`:

```php
use Sidalex\SwooleApp\Classes\Validators\MiddlewareConfigValidator;

$validators = [MiddlewareConfigValidator::class];
$app = new Application($config, $validators);
```

The validator checks:
- Configuration format correctness
- Middleware class existence
- MiddlewareInterface implementation

## Controller
To create new routes, the Controller class is used. To add a new route, you need to create a class that implements the ControllerInterface interface and add the namespace in which this class is contained to the configuration file with the key "controllers". More details here

Also, the framework has a special abstract class AbstractController that can simplify the creation of a Controller class.

To create a Route for the Controller class, you need to specify an attribute of the following form:
```php
#[\Sidalex\SwooleApp\Classes\Controllers\Route(uri: '/api/{v1}/get_resume',method:"POST")]
class TestController extends AbstractController
{
```
or
```php
use Sidalex\SwooleApp\Classes\Controllers\Route;

#[Route(uri: '/api/{v1}/get_resume',method:"POST")]
class TestController extends AbstractController
{
```
It is critically important that the attribute be specified first for this class.

A route matches only a path with the same number of segments: `/api/{v1}/items` answers `/api/v2/items` and `/api/v2/items/`, but not `/api/v2/items/42` or `/api/v2`. A trailing slash is ignored.

If no suitable controller is found, the NotFoundController will be called.

### uri attribute parameter
uri - this parameter determines for which route this controller will be used.

If you specify a * in the route, for example, /test/version/*/items, then this controller will work for uris corresponding to /test/version/(any string)/items.

If you specify /test/version/{version_number}/items in the route, the behavior will be similar to the behavior with *, but $uri_params['version_number'] will be added to the controller constructor.

### method attribute parameter
method - shows which method will be relevant for calling this controller.

### Request processing
The Controller class execute method contains the main business logic that the application should perform for this request. This method must return a response (\Swoole\Http\Response), which is contained in

$this->response

### Response
In the Controller class:

$this->response

For a more detailed description of the methods of this class, see the official documentation Swoole

Example of use:
```php
$this->response->setHeader('Content-Type', 'application/json');
$this->response->end(
                json_encode(
                 [
                     'status' => 'error',
                     'message' => 'collection '.$this->uri_params['collection_name'] . 'not found in collectionList',
                 ]
                )
            );
```
### Request
In the Controller class:

$this->request;

For a more detailed description of the methods of this class, see the official documentation Swoole

Example of use:

$obj = json_decode($this->request->getContent());
## notFoundController

It is designed to process routes that have not been found by the framework router, to issue a 404 response, or to organize the unique routing logic of the application.

To initialize, you need to pass the class name in the config. more details about this [here](#config)

The notFoundController must implement the ControllerInterface

example:
```php
class NotFoundController implements ControllerInterface
{

    private \Swoole\Http\Request $request;
    private \Swoole\Http\Response $responce;
    /**
     * @var array|string[]
     */
    private array $uri_params;

    public function __construct(\Swoole\Http\Request $request, \Swoole\Http\Response $response, array $uri_params=[])
    {
        $this->request = $request;
        $this->responce = $response;
        $this->uri_params = $uri_params;
    }

    public function execute(): \Swoole\Http\Response
    {
        $this->responce->setStatusCode(404);
        $this->responce->setHeader('Content-Type', 'application/json');
        $this->responce->end(json_encode(
            [
                'codeStatus' => '404',
                'text' => 'Page not found'
            ]
        ));
        return $this->responce;
    }

    public function setApplication(Application $application, Server $server)
    {

    }
}
```

## State Containers

State containers provide a way to manage and share application state across different components. They are initialized during application startup and can be accessed throughout the application lifecycle.

> **Do not open connections in a state container.** Initiators run in the master process before the server forks its workers, so a database or Redis connection created there is shared by every worker and breaks under parallel requests. Use [Connection Pools](#connection-pools) instead.

### Creating a State Container
To create a new state container:
Create a class that extends AbstractContainerInitiator or implements StateContainerInitiationInterface

Implement the required methods:

init() - Initializes your state

getKey() - Returns the key under which your state will be stored

getResultInitiation() - Returns the initialized state

```php
<?php
namespace YourApp\StateContainers;

use Sidalex\SwooleApp\Classes\Initiation\AbstractContainerInitiator;
use Sidalex\SwooleApp\Application;

class FeatureFlagsContainer extends AbstractContainerInitiator
{
    protected string $key = 'featureFlags';

    public function init(Application $app): void
    {
        // Load read-only data that every worker can share
        $path = $app->getConfig()->getConfigFromKey('featureFlagsFile');

        $this->result = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }
}
```
JSON config:
```json
{
    "StateContainerInitiation": [
        "YourApp\\StateContainers\\FeatureFlagsContainer"
    ]
}
```

### Accessing State Containers
State containers can be accessed anywhere you have access to the Application instance:

```php
// In a controller:
$flags = $this->application->getStateContainer()->getContainer('featureFlags');

// In a task executor:
$flags = $this->app->getStateContainer()->getContainer('featureFlags');

// In a cyclic job:
$flags = $this->application->getStateContainer()->getContainer('featureFlags');
```
### Best Practices State Containers
Initialization: State containers are initialized once during application startup. Make sure all required resources are available at this time.

Thread Safety: Since Swoole runs in a multi-process environment, ensure your state containers are either:

Stateless

Process-isolated

Properly synchronized for shared resources

Resource Management: Do not keep database, Redis or other network connections in state containers; use [Connection Pools](#connection-pools), which open connections in every worker after the fork and close them on `workerStop`.

Key Naming: Use descriptive and unique keys for your containers to avoid collisions.

## Custom Event Handlers

Custom Event Handlers allow you to add custom logic before and after standard Swoole event handlers.

### Events

Available events for interception:

| Event | Description | Worker Type |
|-------|------------|-------------|
| `workerStart` | Worker start | HTTP / Task |
| `workerExit` | Worker begins to exit; the event loop still runs. Called once per worker | HTTP / Task |
| `workerStop` | Worker stop | HTTP / Task |
| `request` | Each HTTP request | HTTP |
| `task` | Async task execution | Task |
| `connect` | Client connection | HTTP |
| `close` | Client disconnection | HTTP |

### Handler Format

Handlers can be defined as closures, class methods, or invokable classes. **Important**: All handlers receive `Application` as the first parameter.

```php
$config = new \stdClass();
$config->events = [
    'workerStart' => [
        'before' => [
            // Closure handler
            0 => function(\Sidalex\SwooleApp\Application $app, \Swoole\Http\Server $server, int $workerId) {
                error_log("Worker {$workerId} starting");
            },
        ],
        'after' => [
            // Class method handler
            0 => [MyHandler::class, 'handle'],
        ],
    ],
    'request' => [
        'before' => [
            0 => [RequestLogger::class, 'log'],
        ],
    ],
];
```

### Priority

- Default priority: `0`
- Lower numbers execute first
- Duplicate priorities are not allowed (throws exception at startup)

### Error Handling

- Duplicate priority: throws `RuntimeException` at startup
- Non-existent class: throws `RuntimeException` at startup
- Non-existent method: throws `RuntimeException` at startup
- Handler exceptions: logged, execution continues

### Examples

```php
// Logging worker start
class StartupLogger {
    public function handle(\Sidalex\SwooleApp\Application $app, \Swoole\Http\Server $server, int $workerId): void
    {
        $type = $server->taskworker ? 'Task Worker' : 'HTTP Worker';
        error_log("[{$type}] Worker #{$workerId} started");
    }
}

// Request validation
class RequestValidator {
    public function handle(\Sidalex\SwooleApp\Application $app, \Swoole\Http\Request $request, \Swoole\Http\Response $response): void
    {
        $uri = $request->server['request_uri'] ?? '/';
        if (str_starts_with($uri, '/admin') && !$this->hasAdminToken($request)) {
            $response->status(403);
            $response->end(json_encode(['error' => 'Forbidden']));
        }
    }

    private function hasAdminToken(\Swoole\Http\Request $request): bool
    {
        return isset($request->header['x-admin-token']);
    }
}

// Config
$config = new \stdClass();
$config->events = [
    'workerStart' => [
        'after' => [
            0 => [StartupLogger::class, 'handle'],
        ],
    ],
    'request' => [
        'before' => [
            0 => [RequestValidator::class, 'handle'],
        ],
    ],
];

$app = new \Sidalex\SwooleApp\Application($config);
$server = $app->createServer();
$server->start();
```

## Connection Pools

Connection pools give every coroutine its own database or Redis connection and reuse connections between requests.

**Why not one connection in a state container?** State container initiators run in the master process, before the Swoole server forks its workers. A connection opened there is inherited by every worker: several processes write to one socket, responses get mixed up, and parallel requests break. A single connection shared by the coroutines of one worker breaks in the same way. Pools solve both problems:

- a pool is **defined** once (usually in the config), and **created lazily in every process** that uses it. Each worker and task worker opens its own connections, after the fork;
- a coroutine borrows a connection and **keeps it until the coroutine ends** (one transaction for the whole request), then the connection returns to the pool;
- a connection returned with an open transaction is rolled back before anyone else gets it.

The pool size, the timeouts and every other limit apply **to each worker process separately**: with `worker_num` = 4 and `size` = 8, a service may open up to 32 connections. Keep the total below the server limit (`max_connections` in PostgreSQL).

### Defining Pools in the Config

```json
{
    "connectionPools": {
        "db": {
            "factory": "pdo",
            "dsn": "pgsql:host=postgres;port=5432;dbname=app",
            "username": "app",
            "password": "secret",
            "size": 8,
            "waitTimeout": 3,
            "maxIdleTime": 60
        },
        "cache": {
            "factory": "redis",
            "host": "redis",
            "port": 6379,
            "size": 16
        }
    }
}
```

Every value can be overridden by environment variables, as anywhere in the config. Keep passwords out of `config.json`:

```env
SWOOLE_APP_connectionPools__db__password=secret
SWOOLE_APP_connectionPools__db__size=4
```

Pool options (the same for every factory):

| Option | Default | Meaning |
|---|---|---|
| `size` | `8` | Maximum number of connections per worker process |
| `waitTimeout` | `3` | Seconds to wait for a free connection when all are borrowed; then `PoolTimeoutException` |
| `maxIdleTime` | `60` | Seconds an idle connection is kept; an older one is closed and replaced. `0` keeps it forever |
| `maxLifetime` | `0` | Seconds after which a connection is replaced, however busy. `0` keeps it forever |

`factory` is `pdo`, `redis` or the class name of your own factory (see below). Every other key goes to the factory.

**`pdo`** (`PdoConnectionFactory`, any PDO driver):

| Option | Meaning |
|---|---|
| `dsn` | Required. PDO DSN |
| `username`, `password` | Credentials |
| `attributes` | PDO attributes keyed by the constant name or value: `{"ATTR_TIMEOUT": 5, "ATTR_CASE": "PDO::CASE_LOWER"}`. `ATTR_ERRMODE` defaults to `ERRMODE_EXCEPTION` |
| `initCommands` | SQL statements run once after connecting, e.g. `["SET search_path TO app"]` |
| `pingOnBorrow` | `true` runs `SELECT 1` before an idle connection is given out again (default `false`) |

**`redis`** (`RedisConnectionFactory`, requires `ext-redis`):

| Option | Default | Meaning |
|---|---|---|
| `host`, `port` | `127.0.0.1`, `6379` | Server address |
| `timeout` | `1.0` | Connect timeout, seconds |
| `readTimeout` | `0` | Read timeout, seconds; `0` keeps the phpredis default |
| `username`, `password` | — | Credentials (`username` for Redis 6 ACL) |
| `database` | `0` | Database number |

A Redis connection returned inside `MULTI`/`PIPELINE` or with another database selected is closed instead of being reused. Blocking commands (`BLPOP`, `XREAD BLOCK`, `SUBSCRIBE`) hold a connection for the whole wait: give them a separate pool.

An invalid pool definition stops the application at startup with `PoolConfigException`. No connection is opened at startup.

### Using a Connection

```php
use Sidalex\SwooleApp\Classes\Controllers\AbstractController;
use Sidalex\SwooleApp\Classes\Controllers\Route;

#[Route(uri: '/api/v1/orders', method: 'POST')]
class CreateOrderController extends AbstractController
{
    public function execute(): \Swoole\Http\Response
    {
        $pools = $this->application->getConnectionPools();

        /** @var \PDO $pdo */
        $pdo = $pools->connection('db');   // the same connection for the rest of this request
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO orders (number) VALUES (?)')->execute([$this->request->post['number'] ?? '']);
        $pdo->commit();

        $count = $pools->withConnection('cache', fn (\Redis $redis) => $redis->incr('orders:created'));

        $this->response->end(json_encode(['created' => $count]));
        return $this->response;
    }
}
```

`PoolRegistry` (`$app->getConnectionPools()`) methods:

| Method | What it does |
|---|---|
| `connection(string $name): object` | The connection of the current coroutine. The first call borrows one; later calls in the same coroutine return the same connection. It returns to the pool when the coroutine ends. A child coroutine (`go()`) gets its own |
| `withConnection(string $name, callable $callback): mixed` | Runs the callback with a connection and returns its result. Joins the coroutine's connection if there is one; otherwise borrows one for the callback and returns it afterwards, also on exception |
| `release(string $name): void` | Returns the coroutine's connection before the coroutine ends (for example before a slow HTTP call) |
| `discardConnection(string $name): void` | Closes the coroutine's connection instead of returning it, after a network error. The next `connection()` opens a new one |
| `pool(string $name): ConnectionPool` | The pool of the current process, for manual `get()`/`put()`/`discard()` |
| `stats(): array<string, PoolStats>` | `size`, `open`, `idle`, `borrowed`, `waiting`, `closed` of every pool in the current process |
| `define(string $name, ConnectionFactoryInterface $factory, PoolOptions $options)` | Defines a pool in code instead of the config |
| `has()`, `getNames()`, `closeAll()` | Introspection; `closeAll()` is called by the application on `workerStop` |

Connections are only available inside a coroutine: in controllers, middleware, cyclic jobs, worker coroutines, `workerStart` handlers and, with `"task_enable_coroutine": true`, task executors. Outside a coroutine, `connection()` and `get()` throw `PoolUsageException`. This covers the master process before `start()` and task executors without `task_enable_coroutine`, which run tasks outside a coroutine.

A cyclic job runs in one coroutine that never ends, so `connection()` there would hold the connection forever. Use `withConnection()` for each run of the job instead.

Using `ConnectionPool` directly, always return what you borrow:

```php
$pool = $app->getConnectionPools()->pool('db');
$pdo = $pool->get();          // waits up to waitTimeout, then PoolTimeoutException
try {
    // ...
} finally {
    $pool->put($pdo);         // or $pool->discard($pdo) if the connection is broken
}
```

### Your Own Connection Factory

Implement `ConnectionFactoryInterface` to pool any client, or `ConfigurableConnectionFactoryInterface` to describe it in the config:

```php
use Sidalex\SwooleApp\Classes\Pool\ConfigurableConnectionFactoryInterface;

final class ClickHouseConnectionFactory implements ConfigurableConnectionFactoryInterface
{
    public function __construct(private string $url) {}

    public static function fromConfig(array $options): static
    {
        return new static((string) ($options['url'] ?? 'http://clickhouse:8123'));
    }

    public function create(): object { return new ClickHouseClient($this->url); }   // open a connection
    public function isUsable(object $connection): bool { return $connection->isAlive(); } // before reuse
    public function reset(object $connection): void {}                                // on return; throw to discard
    public function close(object $connection): void { $connection->disconnect(); }     // must not throw
}
```

```json
{"connectionPools": {"analytics": {"factory": "App\\Pool\\ClickHouseConnectionFactory", "url": "http://clickhouse:8123", "size": 4}}}
```

For a quick pool in code, `CallbackConnectionFactory` takes closures:

```php
$app->getConnectionPools()->define('mail', new CallbackConnectionFactory(
    create: fn () => new SmtpClient('mail', 25),
    close: fn (SmtpClient $client) => $client->quit(),
), new PoolOptions(size: 2));
```

Define pools in code before `createServer()`, or in a state container initiator (`$app->getConnectionPools()->define(...)`).

### Errors

All exceptions extend `Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolException`:

| Exception | When |
|---|---|
| `PoolConfigException` | Invalid pool definition (at startup) or an undefined pool name |
| `PoolTimeoutException` | Every connection is borrowed and none was returned within `waitTimeout` |
| `PoolClosedException` | The pool is closed: the worker is stopping |
| `PoolUsageException` | Borrowing outside a coroutine, using a pool in another process after a fork, returning a connection that was not borrowed from this pool |

An exception thrown by the factory while connecting (for example `PDOException`) is passed to the caller as is; the slot is freed.



## Worker Coroutines

A worker coroutine is a long-running loop started in every HTTP worker after `workerStart`: a queue consumer, a cache refresher, an outbox relay. Each one gets the worker's `StopSignal` and must return soon after it is set:

```php
use Sidalex\SwooleApp\Application;
use Sidalex\SwooleApp\Classes\Worker\StopSignal;
use Sidalex\SwooleApp\Classes\Worker\WorkerCoroutineInterface;
use Swoole\Http\Server;

final class OutboxRelay implements WorkerCoroutineInterface
{
    public function run(StopSignal $stop, Application $application, Server $server): void
    {
        do {
            $application->getConnectionPools()->withConnection('db', fn(\PDO $db) => $this->relay($db));
        } while ($stop->sleep(1.0)); // false as soon as the worker stops
    }
}
```

Register classes in the config or callables in code (before `createServer()`):

```php
$config->workerCoroutines = [OutboxRelay::class];

$app->addWorkerCoroutine(function (StopSignal $stop, Application $app, Server $server): void {
    while ($stop->sleep(30.0)) {
        // ...
    }
});
```

`StopSignal` methods:

| Method | Description |
|---|---|
| `sleep(float $seconds): bool` | Sleeps; returns `false` immediately when the worker stops. `0` or less returns `true` at once |
| `isStopping(): bool` | Whether the worker is stopping |
| `stop(): void` | Wakes every sleeper; called by the application on `workerExit` and `workerStop` |

`$app->getStopSignal()` returns the signal of the current worker, for loops you start yourself. Do not use `Coroutine::sleep()` for long waits in background loops: a sleeping coroutine keeps a stopping worker alive until `max_wait_time` and ends with "all coroutines are asleep - deadlock". An exception thrown by a worker coroutine is logged; the coroutine is not restarted.

## Request Handler

A request handler receives every HTTP request instead of the router, controllers and global middleware: use it to plug in a PSR-15 stack or another framework.

```php
use Sidalex\SwooleApp\Classes\Http\RequestHandlerInterface;

final class KernelHandler implements RequestHandlerInterface
{
    public function handle(\Swoole\Http\Request $request, \Swoole\Http\Response $response, Application $application, \Swoole\Http\Server $server): void
    {
        $response->end('handled');
    }
}

$config->requestHandler = KernelHandler::class;   // or
$app->setRequestHandler(new KernelHandler());       // before the server starts
```

The `request` event handlers still run before and after it; global middlewares and controllers do not.

## Logging

SwooleApp writes its messages through a PSR-3 logger. By default it is `ErrorLogLogger`, which writes `[SwooleApp] LEVEL: message` lines with `error_log()`. Pass your own logger to the constructor or name its class in the config (the class must have a constructor without required arguments):

```php
$app = new Application($config, logger: $monolog);

$config->logger = \App\Logging\AppLogger::class;
```

`$app->getLogger()` returns the logger, `$app->setLogger()` replaces it (call it before `createServer()`). The logger is also given to connection pools and to connection factories that implement `LoggerAwareInterface`.

# swoole-app фреймворк для работы со swoole

<!-- TOC -->
* [Установка](#установка)
* [Конфиг](#конфиг)
   * [Список параметров конфига](#список-параметров-конфига)
   * [Формат .env файла или переменных окружения в docker](#формат-env-файла-или-переменных-окружения-в-docker)
   * [Конфигурация сервера](#конфигурациясервера)
       * [Режим работы сервера](#режим-работы-сервера)
       * [Хост и порт сервера](#хост-и-порт-сервера)
   * [Валидация конфигурации](#валидация-конфигурации)
* [Task Задача](#task-задача)
    * [Задачи в корутинах](#задачи-в-корутинах)
   * [Методы Task:](#методы-task-)
* [Класс BasicTaskData](#класс-basictaskdata)
* [Класс TaskResulted](#класс-taskresulted)
   * [Свойства TaskResulted:](#свойства-taskresulted-)
   * [Методы TaskResulted:](#методы-taskresulted-)
* [Класс Cyclic Job](#класс-cyclic-job)
    * [Остановка циклических задач](#остановка-циклических-задач)
* [Middleware](#middleware)
   * [Глобальные Middleware](#глобальные-middleware)
   * [Middleware для контроллеров](#middleware-для-контроллеров)
   * [Создание собственного Middleware](#создание-собственного-middleware)
   * [Конфигурируемые Middleware](#конфигурируемые-middleware)
   * [Валидация конфигурации Middleware](#валидация-конфигурации-middleware)
* [Класс Controller](#класс-controller)
   * [uri атрибутивный параметр](#uri-атрибутивный-параметр)
   * [параметр атрибута](#параметр-атрибута)
   * [Обработка запроса](#обработка-запроса)
   * [Response](#response)
   * [Запрос](#запрос)
* [notFoundController](#notfoundcontroller)
* [Контейнеры состояний](#контейнеры-состояний)
   * [Создание контейнера состояний](#создание-контейнера-состояний)
* [Доступ к контейнерам состояний](#доступ-к-контейнерам-состояний)
    * [Лучшие практики использования Контейнеров состояний](#лучшие-практики-использования-контейнеров-состояний)
* [Пользовательские обработчики событий](#пользовательские-обработчики-событий)
    * [События](#события)
    * [Формат обработчика](#формат-обработчика)
    * [Приоритет](#приоритет)
    * [Обработка ошибок](#обработка-ошибок)
    * [Примеры](#примеры)
* [Пулы соединений](#пулы-соединений)
    * [Описание пулов в конфиге](#описание-пулов-в-конфиге)
    * [Использование соединения](#использование-соединения)
    * [Собственная фабрика соединений](#собственная-фабрика-соединений)
    * [Ошибки](#ошибки)
* [Фоновые корутины воркера](#фоновые-корутины-воркера)
* [Обработчик запросов](#обработчик-запросов)
* [Логирование](#логирование)
<!-- TOC -->

## Установка

Для утсановки выполните следующие команды:

```
composer require sidalex/swoole-app
```
Для запуска приложения свули необходимо создать скрипт server.php следующего содержания:

```php
<?php
declare(strict_types=1);
require_once "./vendor/autoload.php";

$config = json_decode(file_get_contents('./config.json'));

$app = new \Sidalex\SwooleApp\Application($config);
$server = $app->createServer();
$server->start();
```

Переменная `$config` должна быть `\stdClass` и может содержать параметры писанные [тут](#config).

По умолчанию сервер запускается на `0.0.0.0:9501`. Вы можете переопределить эти значения через переменные окружения или config.json:

Для запуска фоновых процессов, которые должны исполняться периодичски (не от действия пользователя а по планировщику)
реализован интерфейс CyclicJobsInterface более подробное описание его использования [тут](#cyclic-job). Для Автоматического запуска фоновых циклических процессов их необходимо указать в конфиге [тут]().

Для создания Эндпойнов приложения необходимо создать классы [контроллеры](#controller), для каждого эндпойнта необходимо создать свой класс. Либо создать свое правило маршрутизации через [notFoundController](#notfoundcontroller).

Все операции внутри CyclicJobs и controllers должны быть не блокирующими в противном случае вместо прироста производительности вы можете сильно потерять в ней и следующий запрос не будет обработан, пока блокирующая операция не будет выполнена.

Все блокирующие операции необходимо оборачивать в TaskExecutorInterface и выполнять отдельными [Task](#task).
## Конфиг

Для запуска приложения необходимо создать stdClass с набором свойств(далее описаны более поробно)

Целевым использованием считается инициация конфигурационных данных из файла json смоттри пример server.php
```php
$config = json_decode(file_get_contents('./config.json'));
```

### Список параметров конфига

```php
$config = new stdClass();
$config->notFoundController = 'appNameSpaceMyApp\MyNotFoundController';
$config->controllers = [
    'appNameSpaseMyApp\MyFirstControllerNamespace',
    'appNameSpaseMyApp\MySecondControllerNamespace',
    'appNameSpaseMyApp\MyThreeControllerNamespace',
];
$config->CyclicJobs =[
    'appNameSpaseMyApp\MyFirstCyclicJobsClass',
    'appNameSpaseMyApp\MySecondCyclicJobsClass',
    'appNameSpaseMyApp\MyThreeCyclicJobsClass',
];
```
### Формат .env файла или переменных окружения в docker

Переменные должны начинаться с префикса `SWOOLE_APP_`. Пример:

```ini
SWOOLE_APP_DEBUG=true
SWOOLE_APP_DB__HOST=localhost
SWOOLE_APP_DB__PORT=3306
```

Преобразуется в структуру:

```php
object(stdClass) {
["DEBUG"] => true
["DB"] => object(stdClass) {
    ["HOST"] => "localhost"
    ["PORT"] => 3306
}
}
```

**Порядок приоритета:**
1. Переменные из файла `.env` загружаются первыми
2. Переменные окружения процесса (`getenv()` и `$_ENV`, при совпадении побеждает `$_ENV`) или переданные в конструктор переопределяют значения из `.env`

Окружение процесса читается и через `getenv()`, поэтому переменные из Docker работают без `variables_order = "EGPCS"` в php.ini.

Это позволяет определить значения по умолчанию в файле `.env` и переопределять их через Docker или системные переменные окружения.
```

### Конфигурация сервера

Фреймворк позволяет настраивать параметры сервера Swoole через переменные окружения или config.json.

#### Режим работы сервера

Вы можете настроить сервер для работы в разных режимах:

- `SWOOLE_PROCESS` (по умолчанию) - Многопроцессорный режим (рекомендуется для продакшена)
- `SWOOLE_BASE` - Одноворкерный режим (проще, полезно для отладки)

Конфигурация через переменные окружения:
```ini
SWOOLE_APP_SERVER_MODE=PROCESS
# или
SWOOLE_APP_SERVER_MODE=BASE
```

Конфигурация через config.json:
```json
{
    "server": {
        "mode": "PROCESS"
    }
}
```
или
```json
{
    "server": {
        "mode": "BASE"
    }
}
```

#### Хост и порт сервера

Вы можете настроить хост и порт сервера:

Конфигурация через переменные окружения:
```ini
SWOOLE_APP_SERVER_HOST=0.0.0.0
SWOOLE_APP_SERVER_PORT=9501
```

Конфигурация через config.json:
```json
{
    "server": {
        "host": "0.0.0.0",
        "port": 9501
    }
}
```

При использовании класса Application вы можете создать и запустить сервер:

```php
$app = new \Sidalex\SwooleApp\Application($config);
$server = $app->createServer(); // Использует настроенные host/port/mode
$server->start();
```

#### Параметры сервера Swoole

Вы можете настроить дополнительные параметры сервера Swoole через переменные окружения с префиксом `SWOOLE__`:

```ini
SWOOLE_APP_DEBUG=true
SWOOLE_APP_SWOOLE__WORKER_NUM=4
SWOOLE_APP_SWOOLE__TASK_WORKER_NUM=8
SWOOLE_APP_SWOOLE__DAEMONIZE=false
SWOOLE_APP_SWOOLE__LOG_FILE=/var/log/swoole.log
SWOOLE_APP_SWOOLE__REACTOR_NUM=2
SWOOLE_APP_SWOOLE__MAX_REQUEST=1000
SWOOLE_APP_SWOOLE__TASK_ENABLE_COROUTINE=true
SWOOLE_APP_SWOOLE__PACKAGE_MAX_LENGTH=1048576
SWOOLE_APP_SWOOLE__BUFFER_OUTPUT_SIZE=1048576
```

Или через config.json:

```json
{
    "SWOOLE": {
        "worker_num": 4,
        "task_worker_num": 8,
        "daemonize": false,
        "log_file": "/var/log/swoole.log",
        "reactor_num": 2,
        "max_request": 1000,
        "task_enable_coroutine": true,
        "package_max_length": 1048576,
        "buffer_output_size": 1048576
    }
}
```

**Параметры:**
- `worker_num` - Количество рабочих процессов (по умолчанию: ядра CPU)
- `task_worker_num` - Количество процессов для задач (по умолчанию: ядра CPU * 10)
- `daemonize` - Запуск сервера в режиме демона
- `log_file` - Путь к файлу логов
- `reactor_num` - Количество потоков reactor
- `max_request` - Максимум запросов на воркер перед перезапуском
- `task_enable_coroutine` - Включить корутины в task-воркерах
- `package_max_length` - Максимальный размер пакета
- `buffer_output_size` - Размер буфера вывода

Полный список параметров см. в [Документации Swoole](https://wiki.swoole.com/ru/#/server/setting)

#### Значения по умолчанию от SwooleApp

Если конфиг их не задаёт, SwooleApp устанавливает такие настройки Swoole:

| Настройка | Значение | Зачем |
|---|---|---|
| `hook_flags` | `SWOOLE_HOOK_ALL` | Блокирующий ввод-вывод (PDO, phpredis, curl, сокеты, `sleep`) переключает корутины, а не останавливает воркер. У самого Swoole по умолчанию `0` |
| `reload_async` | `true` | Останавливающийся воркер вызывает `workerExit` и даёт корутинам завершиться |
| `max_wait_time` | `10` | Сколько секунд останавливающийся воркер ждёт корутины, прежде чем его убьют |

`hook_flags` принимает число или имена констант Swoole через `|` — это удобно в JSON и переменных окружения:

```json
{ "SWOOLE": { "hook_flags": "SWOOLE_HOOK_ALL|SWOOLE_HOOK_CURL" } }
```

`"hook_flags": 0` выключает хуки. В Swoole 6 `SWOOLE_HOOK_ALL` включает `SWOOLE_HOOK_NATIVE_CURL`; `SWOOLE_HOOK_CURL` — отдельный, более старый хук curl.

`max_request` не задаётся: значение Swoole по умолчанию `0` воркер не перезапускает. Если задать его, воркер перезапустится после указанного числа запросов; с `reload_async` перезапуск мягкий: фоновые корутины получают сигнал остановки, пулы закрывают соединения.

#### Полный пример конфигурации

См. `config.json.example` для полного примера конфигурационного файла со всеми параметрами приложения и сервера Swoole.

### Валидация конфигурации

1. Создайте класс-валидатор:
```php
use Sidalex\SwooleApp\Classes\Validators\ConfigValidatorInterface;

class DatabaseConfigValidator implements ConfigValidatorInterface
{
    public function validate(\stdClass $config): void
    {
        if (!isset($config->DB->HOST)) {
            throw new \RuntimeException("Требуется хост базы данных");
        }
    }
}
```

2. Проверка конфигурации:
```php
if (!$builder->validate([DatabaseConfigValidator::class])) {
    $errors = $builder->getErrors();
    // Обработка ошибок
}
```


notFoundController - строка класс с классом , который обрабатывает роуты не найденные по стандартному флоу, данный клас должен имплементировать Sidalex\SwooleApp\Classes\Controllers\ControllerInterface 

controllers - массив namespace в которых рекурсивно удет осуществляться поиск классов Контроллеров(имплементирующих интерфейс Sidalex\SwooleApp\Classes\Controllers\ControllerInterface) так же для реализации класса контроллера можно испрользовать наследование AbstractController более подробно [тут](#controller).

CyclicJobs - мкассив слассов , которые имплементируют интерфейс CyclicJobsInterface которы запускаются при стапрте приложения и выполняются циклично раз в определенный интервал времени подробнее [тут](#cyclic-job)

## Task Задача
Tasks (задачи) представляют собой процессы, которые выполняются вне асинхронного процесса выполнения и могут быть вызваны в любой части приложения.

В этих процессах могут содержаться блокирующие операции.

Для запуска задачи необходимо создать объект класса BasicTaskData или использовать собственный класс, реализующий интерфейс TaskDataInterface. Подробнее [здесь](#basictaskdata).

### Методы Task:

task: запускает задачу без ожидания её завершения.
```php
Swoole\Server->task(Sidalex\SwooleApp\Classes\Tasks\Data\TaskDataInterface $data, int $dstWorkerId = -1, callable $finishCallback = null)
```

$data: объект, реализующий интерфейс Sidalex\SwooleApp\Classes\Tasks\Data\TaskDataInterface. По умолчанию предлагается использовать класс BasicTaskData. Подробнее здесь.

$dstWorkerId: идентификационный номер рабочего процесса. Если параметр не передан, сервер Swoole выберет для вас случайный и незанятый рабочий процесс.

$finishCallback: колбэк, который будет выполнен перед завершением задачи. Параметр необязателен.

taskwait - запуск ззадачи с ожитанием завершения и получения результата. ожидание результата происходит неблокирующим образом. задачи можно запускать из контоллера.
```php
$result = Swoole\Server->taskwait((Sidalex\SwooleApp\Classes\Tasks\Data\TaskDataInterface $data, float $timeout = 0.5, int $dstWorkerId = -1) :TaskResulted
```

$data: объект, реализующий интерфейс Sidalex\SwooleApp\Classes\Tasks\Data\TaskDataInterface. По умолчанию предлагается использовать класс BasicTaskData. Подробнее здесь.

$timeout: время ожидания завершения задачи в секундах. Если истекает время ожидания, будет возвращено значение false. Минимальное значение - 1 мс.

$dstWorkerId: идентификационный номер рабочего процесса. Если параметр не передан, сервер Swoole выберет для вас случайный и незанятый рабочий процесс.

$result: результат выполнения задачи, должен быть экземпляром класса TaskResulted. Подробнее здесь.

### Задачи в корутинах

С `"task_enable_coroutine": true` Swoole выполняет каждую задачу в корутине и передаёт объект `Swoole\Server\Task` вместо аргументов задачи. SwooleApp сам регистрирует подходящий обработчик и возвращает `TaskResulted` через `$task->finish()`, поэтому `task()` и `taskwait()` работают одинаково в обоих режимах. В режиме корутин исполнитель задачи может использовать корутинный ввод-вывод (`Coroutine::sleep`, PDO или Redis с хуками), не блокируя другие задачи того же task-воркера.

В режиме корутин исполнители задач могут использовать [пулы соединений](#пулы-соединений): у каждого task-воркера свои пулы, открытые после fork. Используйте `withConnection()`, чтобы соединение вернулось в пул по окончании задачи. Без `task_enable_coroutine` задачи выполняются вне корутины, и пулы недоступны.

Для `$server->task()` без ожидания Swoole нужен колбэк `finish`. SwooleApp регистрирует пустой, если есть task-воркеры; если вам нужны результаты, зарегистрируйте свой после `createServer()`.

## Класс BasicTaskData

```php
#Sidalex\SwooleApp\Classes\Tasks\Data\BasicTaskData
$taskData = new BasicTaskData('Sidalex\TestSwoole\Tasks\TestTaskExecutor', ['test' => 'test1']);
```
В котором в конструкторе передается 2 параметра

1 параметр ('Sidalex\TestSwoole\Tasks\TestTaskExecutor') - это название класса, который будет создан в задаче для исполнения. Он должен имплементировать интерфейс TaskExecutorInterface

2 параметр ( ['test' => 'test1'] ) - это массив с данными контекста, который необходим для исполнения логики содержащейся в классе задачи ('Sidalex\TestSwoole\Tasks\TestTaskExecutor' для примера)

Пример применения например в контроллере или в Cyclic Job:

```php
$taskData = new BasicTaskData('Sidalex\TestSwoole\Tasks\TestTaskExecutor', ['test' => 'test1']);
        /**
         * @var $taskResult TaskResulted
         */
        $taskResult =  $this->server->taskwait($taskData);
        var_export($taskResult->getResult());
```

## Класс TaskResulted
Описание: Класс TaskResulted представляет собой результат выполнения задачи. Он содержит информацию о успешном выполнении задачи и её результате.

### Свойства TaskResulted:

$success - приватное свойство, содержащее информацию о успешном выполнении задачи.

$result - приватное свойство, содержащее результат выполнения задачи.

__construct(mixed $inData, bool $success = true) - конструктор класса, принимающий входные данные и информацию о успешном выполнении задачи.

### Методы TaskResulted:

getResult(): mixed - метод, возвращающий результат выполнения задачи. Может выбрасывать исключение типа TaskException.

isSuccess(): bool - метод, возвращающий информацию о успешном выполнении задачи.

Пример:
```php
$taskData = new BasicTaskData('Sidalex\TestSwoole\Tasks\TestTaskExecutor', ['test' => 'test1']);
/**
* @var $taskResult TaskResulted
*/
$taskResult =  $this->server->taskwait($taskData);
var_export($taskResult->getResult());
```
## Класс Cyclic Job
Этот код требует периодического выполнения. Этот механизм позволяет запускать скрипты с регулярными интервалами. Он заменяет cron.

Для инициализации Cyclic Job необходимо объявить параметр CyclicJobs в файле конфигурации.

Пример инициализации конфига с использованием stdClass:
```php
$config = new stdClass();
$config->CyclicJobs = [
    "Sidalex\TestSwoole\CyclicJobs\TestCyclicJobs",
];
```
Пример инициализации конфига с использованием файла json:
```php
{
"CyclicJobs": [
    "Sidalex\\TestSwoole\\CyclicJobs\\TestCyclicJobs"
]
}
```
Пример класса для Cyclic Job:
```php
class MyCyclicJob implements CyclicJobsInterface
{
    private $application;
    private $server;

    public function __construct(Application $application, Server $server)
    {
        $this->application = $application;
        $this->server = $server;
    }

    public function getTimeSleepSecond(): float
    {
        // Возвращает время задержки в секундах
        return 5.0;
    }

    public function runJob(): void
    {
        $arr = [1,2,3,4,5,6,7,8,9];
        foreach ($arr as $value){
            if($value % 3 == 0)
            {
                echo "example";
            }
        }
    }
}
```
Любой класс, указанный в конфиге, должен реализовывать интерфейс CyclicJobsInterface.

Метод getTimeSleepSecond возвращает время в секундах, через которое будет выполняться метод runJob периодически.

Метод runJob содержит полезную нагрузку в плане бизнес-логики. Это метод содержит бизнес-логику, которая должна выполняться циклически.

### Остановка циклических задач

Между запусками оркестратор спит через [сигнал остановки](#фоновые-корутины-воркера) воркера. Когда воркер выходит (остановка, reload, `max_request`), ожидание сразу прерывается и корутины задач завершаются, поэтому воркер не висит до `max_wait_time`. Уже начатый запуск доводится до конца, а не прерывается. `startupSleep` может быть `0`.

## Middleware

Приложение поддерживает систему Middleware для обработки HTTP-запросов.

### Глобальные Middleware

Глобальные Middleware настраиваются в конфигурации приложения:

```php
$config = new \stdClass();
$config->globalMiddlewares = [
    // Простая строка - класс Middleware
    'App\Middleware\AuthMiddleware',
    
    // Или массив с классом и опциями
    [
        'class' => 'App\Middleware\CorsMiddleware',
        'options' => ['origins' => ['https://example.com']]
    ]
];
```

В `config.json` элемент с опциями записывается объектом:

```json
"globalMiddlewares": [
    "App\\Middleware\\AuthMiddleware",
    {"class": "App\\Middleware\\CorsMiddleware", "options": {"origins": ["https://example.com"]}}
]
```

Глобальные middleware оборачивают каждый запрос, который обрабатывает маршрутизатор, в порядке перечисления, снаружи от контроллера и его собственных middleware: `Global1 → Global2 → middleware контроллера → контроллер`. Они выполняются и для запросов без маршрута (контроллер 404), поэтому CORS или аутентификация покрывают все пути. Глобальный middleware, который не вызывает `$next`, завершает запрос. С [обработчиком запросов](#обработчик-запросов) маршрутизатор не используется, и глобальные middleware не выполняются.

Если глобальный middleware не найден или не реализует `MiddlewareInterface`, приложение не запускается. Атрибут `#[GlobalMiddleware]` устарел: он никогда ни на что не влиял.

### Middleware для контроллеров

Middleware можно прикреплять к конкретным контроллерам с помощью атрибутов:

```php
use Sidalex\SwooleApp\Classes\Controllers\Route;
use Sidalex\SwooleApp\Classes\Middleware\Middleware;

#[Route(uri: '/api/protected', method: 'GET')]
#[Middleware(middlewareClass: 'App\Middleware\AuthMiddleware')]
#[Middleware(middlewareClass: 'App\Middleware\LogMiddleware', options: ['level' => 'info'])]
class ProtectedController extends AbstractController
{
    public function execute(): \Swoole\Http\Response
    {
        // Логика контроллера
    }
}
```

### Создание собственного Middleware

Middleware должен реализовывать `MiddlewareInterface`:

```php
use Sidalex\SwooleApp\Classes\Middleware\MiddlewareInterface;
use Sidalex\SwooleApp\Application;

class AuthMiddleware implements MiddlewareInterface
{
    public function process(
        \Swoole\Http\Request $request,
        \Swoole\Http\Response $response,
        Application $application,
        callable $next
    ): \Swoole\Http\Response {
        // Проверка аутентификации
        if (!$this->isAuthenticated($request)) {
            $response->setStatusCode(401);
            $response->end('Unauthorized');
            return $response;
        }
        
        // Продолжение цепочки Middleware
        return $next($request, $response);
    }
}
```

### Конфигурируемые Middleware

Для Middleware, требующих конфигурации, реализуйте `ConfigurableMiddlewareInterface`:

```php
use Sidalex\SwooleApp\Classes\Middleware\ConfigurableMiddlewareInterface;

class CorsMiddleware implements ConfigurableMiddlewareInterface
{
    private array $options;
    
    public function __construct(array $options = [])
    {
        $this->options = $options;
    }
    
    public function process(/* ... */): \Swoole\Http\Response
    {
        // Использование опций конфигурации
        $allowedOrigins = $this->options['origins'] ?? ['*'];
        // ...
    }
}
```

### Валидация конфигурации Middleware

Для проверки корректности конфигурации Middleware используйте `MiddlewareConfigValidator`:

```php
use Sidalex\SwooleApp\Classes\Validators\MiddlewareConfigValidator;

$validators = [MiddlewareConfigValidator::class];
$app = new Application($config, $validators);
```

Валидатор проверяет:
- Корректность формата конфигурации
- Существование классов Middleware
- Реализацию MiddlewareInterface


## Класс Controller
Для создания новых маршрутов используется класс Controller. Чтобы добавить новый маршрут, вам необходимо создать класс, реализующий интерфейс ControllerInterface, и добавить пространство имен, в котором содержится этот класс, в файл конфигурации с ключом "controllers". Подробнее здесь

Также в фреймворке есть специальный абстрактный класс AbstractController, который может упростить создание класса Controller.

Чтобы создать маршрут для класса Controller, вам необходимо указать атрибут следующего вида:
```php
#[\Sidalex\SwooleApp\Classes\Controllers\Route(uri: '/api/{v1}/get_resume',method:"POST")]
class TestController extends AbstractController
{
```
или
```php
use Sidalex\SwooleApp\Classes\Controllers\Route;

#[Route(uri: '/api/{v1}/get_resume',method:"POST")]
class TestController extends AbstractController
{
```
Крайне важно, чтобы сначала был указан атрибут для этого класса.

Маршрут совпадает только с путём из того же числа сегментов: `/api/{v1}/items` отвечает на `/api/v2/items` и `/api/v2/items/`, но не на `/api/v2/items/42` и не на `/api/v2`. Завершающий слэш не учитывается.

Если подходящий контроллер не найден, будет вызван NotFoundController.

### uri атрибутивный параметр
uri - этот параметр определяет, для какого маршрута будет использоваться данный контроллер.

Если вы укажете * в маршруте, например, /test/version/*/items, то этот контроллер будет работать для uri, соответствующих /test/version/(любая строка)/items.

Если вы укажете /test/version/{version_number}/элементы в маршруте, поведение будет аналогично поведению с *, но $uri_params['version_number'] будет добавлен в конструктор контроллера.

### параметр атрибута
method - показывает, какой метод будет уместен для вызова данного контроллера.

### Обработка запроса
Метод execute класса Controller содержит основную бизнес-логику, которую приложение должно выполнить для этого запроса. Этот метод должен возвращать ответ (\Swoole\Http\Response), который содержится в

$this->response

### Response
В классе Controller:

$this->response

Более подробное описание методов этого класса смотрите в официальной документации Swoole

Пример использования:
```php
$this->response->setHeader('Content-Type', 'application/json');
$this->response->end(
                json_encode(
                 [
                     'status' => 'error',
                     'message' => 'collection '.$this->uri_params['collection_name'] . 'not found in collectionList',
                 ]
                )
            );
```
### Запрос
В классе контроллера:

$this->request;

Более подробное описание методов этого класса смотрите в официальной документации Swoole

Пример использования:
```php
$obj = json_decode($this->request->getContent());
```
## notFoundController

Предназначен для обработки роутов, которые не были найдены роутером фреймворка, для выдачи ответа 404 или организации уникальной логики роутинга приложения.

Для инициализации необходимо передать имя класса в конфиге более подробно об этом [тут](#config)

notFoundController должен имплементировать ControllerInterface

пример:
```php
class NotFoundController implements ControllerInterface
{

    private \Swoole\Http\Request $request;
    private \Swoole\Http\Response $responce;
    /**
     * @var array|string[]
     */
    private array $uri_params;

    public function __construct(\Swoole\Http\Request $request, \Swoole\Http\Response $response, array $uri_params=[])
    {
        $this->request = $request;
        $this->responce = $response;
        $this->uri_params = $uri_params;
    }

    public function execute(): \Swoole\Http\Response
    {
        $this->responce->setStatusCode(404);
        $this->responce->setHeader('Content-Type', 'application/json');
        $this->responce->end(json_encode(
            [
                'codeStatus' => '404',
                'text' => 'Page not found'
            ]
        ));
        return $this->responce;
    }

    public function setApplication(Application $application, Server $server)
    {

    }
}
```

## Контейнеры состояний

Контейнеры состояний предоставляют способ управления и совместного использования состояния приложения между различными компонентами. Они инициализируются во время запуска приложения и могут быть доступны на протяжении всего жизненного цикла приложения.

> **Не открывайте соединения в контейнере состояний.** Инициаторы выполняются в master-процессе до того, как сервер создаст воркеры, поэтому созданное там соединение с базой данных или Redis разделяют все воркеры, и оно ломается при параллельных запросах. Используйте [пулы соединений](#пулы-соединений).

### Создание контейнера состояний
Чтобы создать новый контейнер состояний:
Создайте класс, который расширяет AbstractContainerInitiator или реализует StateContainerInitiationInterface

Реализуйте требуемые методы:

init() — инициализирует ваше состояние

getKey() — возвращает ключ, под которым будет храниться ваше состояние

getResultInitiation() — возвращает инициализированное состояние

```php
<?php
namespace YourApp\StateContainers;

use Sidalex\SwooleApp\Classes\Initiation\AbstractContainerInitiator;

use Sidalex\SwooleApp\Application;

class FeatureFlagsContainer extends AbstractContainerInitiator
{
    protected string $key = 'featureFlags';

    public function init(Application $app): void
    {
        // Загрузите данные только для чтения, которые могут разделять все воркеры
        $path = $app->getConfig()->getConfigFromKey('featureFlagsFile');

        $this->result = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }
}
```
Конфигурация JSON:
```json
{
    "StateContainerInitiation": [
        "YourApp\\StateContainers\\FeatureFlagsContainer"
    ]
}
```

### Доступ к контейнерам состояний
Доступ к контейнерам состояний возможен из любого места, где у вас есть доступ к экземпляру приложения:

```php
// В контроллере:
$flags = $this->application->getStateContainer()->getContainer('featureFlags');

// В исполнителе задач:
$flags = $this->app->getStateContainer()->getContainer('featureFlags');

// В циклическом задании:
$flags = $this->application->getStateContainer()->getContainer('featureFlags');
```
### Лучшие практики использования Контейнеров состояний
Инициализация: Контейнеры состояний инициализируются один раз во время запуска приложения. Убедитесь, что все необходимые ресурсы доступны в это время.

Безопасность потоков: Поскольку Swoole работает в многопроцессорной среде, убедитесь, что ваши контейнеры состояний:

Без сохранения состояния

Изолированы от процессов

Правильно синхронизированы для общих ресурсов

Управление ресурсами: Не храните в контейнерах состояний соединения с базой данных, Redis и другими сетевыми сервисами; используйте [пулы соединений](#пулы-соединений): они открывают соединения в каждом воркере после fork и закрывают их на `workerStop`.

Именование ключей: Используйте описательные и уникальные ключи для ваших контейнеров, чтобы избежать конфликтов.

## Пользовательские обработчики событий

Пользовательские обработчики событий позволяют добавить собственную логику до и после стандартных обработчиков событий Swoole.

### События

Доступные события для перехвата:

| Событие | Описание | Тип воркера |
|--------|----------|-------------|
| `workerStart` | Запуск воркера | HTTP / Task |
| `workerExit` | Воркер начал выходить, event loop ещё работает. Вызывается один раз на воркер | HTTP / Task |
| `workerStop` | Остановка воркера | HTTP / Task |
| `request` | Каждый HTTP запрос | HTTP |
| `task` | Выполнение асинхронной задачи | Task |
| `connect` | Установка соединения | HTTP |
| `close` | Закрытие соединения | HTTP |

### Формат обработчика

Обработчики могут быть определены как замыкания, методы классов или вызываемые классы. **Важно**: Все обработчики получают `Application` первым параметром.

```php
$config = new \stdClass();
$config->events = [
    'workerStart' => [
        'before' => [
            // Обработчик-замыкание
            0 => function(\Sidalex\SwooleApp\Application $app, \Swoole\Http\Server $server, int $workerId) {
                error_log("Worker {$workerId} starting");
            },
        ],
        'after' => [
            // Обработчик с методом класса
            0 => [MyHandler::class, 'handle'],
        ],
    ],
    'request' => [
        'before' => [
            0 => [RequestLogger::class, 'log'],
        ],
    ],
];
```

### Приоритет

- Приоритет по умолчанию: `0`
- Меньшие числа выполняются первыми
- Дубликаты приоритетов запрещены (выбрасывается исключение при старте)

### Обработка ошибок

- Дубликат приоритета: выбрасывает `RuntimeException` при старте
- Несуществующий класс: выбрасывает `RuntimeException` при старте
- Несуществующий метод: выбрасывает `RuntimeException` при старте
- Исключения в обработчиках: логируются, выполнение продолжается

### Примеры

```php
// Логирование старта воркера
class StartupLogger {
    public function handle(\Sidalex\SwooleApp\Application $app, \Swoole\Http\Server $server, int $workerId): void
    {
        $type = $server->taskworker ? 'Task Worker' : 'HTTP Worker';
        error_log("[{$type}] Worker #{$workerId} started");
    }
}

// Валидация запроса
class RequestValidator {
    public function handle(\Sidalex\SwooleApp\Application $app, \Swoole\Http\Request $request, \Swoole\Http\Response $response): void
    {
        $uri = $request->server['request_uri'] ?? '/';
        if (str_starts_with($uri, '/admin') && !$this->hasAdminToken($request)) {
            $response->status(403);
            $response->end(json_encode(['error' => 'Forbidden']));
        }
    }

    private function hasAdminToken(\Swoole\Http\Request $request): bool
    {
        return isset($request->header['x-admin-token']);
    }
}

// Конфиг
$config = new \stdClass();
$config->events = [
    'workerStart' => [
        'after' => [
            0 => [StartupLogger::class, 'handle'],
        ],
    ],
    'request' => [
        'before' => [
            0 => [RequestValidator::class, 'handle'],
        ],
    ],
];

$app = new \Sidalex\SwooleApp\Application($config);
$server = $app->createServer();
$server->start();
```

## Пулы соединений

Пулы соединений дают каждой корутине собственное соединение с базой данных или Redis и переиспользуют соединения между запросами.

**Почему не одно соединение в контейнере состояний?** Инициаторы контейнеров состояний выполняются в master-процессе, до того как сервер Swoole создаст воркеры (fork). Открытое там соединение наследуют все воркеры: несколько процессов пишут в один сокет, ответы перемешиваются, параллельные запросы ломаются. Так же ломается одно соединение, общее для корутин одного воркера. Пулы решают обе проблемы:

- пул **описывается** один раз (обычно в конфиге), а **создаётся лениво в каждом процессе**, который его использует. Каждый воркер и task-воркер открывает свои соединения после fork;
- корутина берёт соединение и **держит его до своего завершения** (одна транзакция на весь запрос), после чего соединение возвращается в пул;
- соединение, возвращённое с открытой транзакцией, откатывается до того, как его получит кто-то другой.

Размер пула, таймауты и остальные ограничения действуют **для каждого процесса-воркера отдельно**: при `worker_num` = 4 и `size` = 8 сервис может открыть до 32 соединений. Сумма должна оставаться ниже лимита сервера (`max_connections` в PostgreSQL).

### Описание пулов в конфиге

```json
{
    "connectionPools": {
        "db": {
            "factory": "pdo",
            "dsn": "pgsql:host=postgres;port=5432;dbname=app",
            "username": "app",
            "password": "secret",
            "size": 8,
            "waitTimeout": 3,
            "maxIdleTime": 60
        },
        "cache": {
            "factory": "redis",
            "host": "redis",
            "port": 6379,
            "size": 16
        }
    }
}
```

Любое значение переопределяется переменными окружения, как и везде в конфиге. Пароли лучше не хранить в `config.json`:

```env
SWOOLE_APP_connectionPools__db__password=secret
SWOOLE_APP_connectionPools__db__size=4
```

Параметры пула (одинаковые для всех фабрик):

| Параметр | По умолчанию | Значение |
|---|---|---|
| `size` | `8` | Максимум соединений на один процесс-воркер |
| `waitTimeout` | `3` | Сколько секунд ждать свободное соединение, когда заняты все; затем `PoolTimeoutException` |
| `maxIdleTime` | `60` | Сколько секунд хранится простаивающее соединение; более старое закрывается и заменяется. `0` — без ограничения |
| `maxLifetime` | `0` | Через сколько секунд соединение заменяется независимо от нагрузки. `0` — без ограничения |

`factory` — `pdo`, `redis` или имя класса собственной фабрики (см. ниже). Остальные ключи передаются фабрике.

**`pdo`** (`PdoConnectionFactory`, любой драйвер PDO):

| Параметр | Значение |
|---|---|
| `dsn` | Обязательный. DSN для PDO |
| `username`, `password` | Учётные данные |
| `attributes` | Атрибуты PDO по имени или значению константы: `{"ATTR_TIMEOUT": 5, "ATTR_CASE": "PDO::CASE_LOWER"}`. `ATTR_ERRMODE` по умолчанию `ERRMODE_EXCEPTION` |
| `initCommands` | SQL-команды, которые выполняются один раз после подключения, например `["SET search_path TO app"]` |
| `pingOnBorrow` | `true` — выполнять `SELECT 1` перед повторной выдачей простаивавшего соединения (по умолчанию `false`) |

**`redis`** (`RedisConnectionFactory`, нужно расширение `ext-redis`):

| Параметр | По умолчанию | Значение |
|---|---|---|
| `host`, `port` | `127.0.0.1`, `6379` | Адрес сервера |
| `timeout` | `1.0` | Таймаут подключения, секунды |
| `readTimeout` | `0` | Таймаут чтения, секунды; `0` — значение phpredis по умолчанию |
| `username`, `password` | — | Учётные данные (`username` — для ACL Redis 6) |
| `database` | `0` | Номер базы |

Соединение Redis, возвращённое внутри `MULTI`/`PIPELINE` или с выбранной другой базой, закрывается, а не переиспользуется. Блокирующие команды (`BLPOP`, `XREAD BLOCK`, `SUBSCRIBE`) держат соединение всё время ожидания: для них заведите отдельный пул.

Ошибка в описании пула останавливает приложение при старте с `PoolConfigException`. При старте соединения не открываются.

### Использование соединения

```php
use Sidalex\SwooleApp\Classes\Controllers\AbstractController;
use Sidalex\SwooleApp\Classes\Controllers\Route;

#[Route(uri: '/api/v1/orders', method: 'POST')]
class CreateOrderController extends AbstractController
{
    public function execute(): \Swoole\Http\Response
    {
        $pools = $this->application->getConnectionPools();

        /** @var \PDO $pdo */
        $pdo = $pools->connection('db');   // одно и то же соединение до конца запроса
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO orders (number) VALUES (?)')->execute([$this->request->post['number'] ?? '']);
        $pdo->commit();

        $count = $pools->withConnection('cache', fn (\Redis $redis) => $redis->incr('orders:created'));

        $this->response->end(json_encode(['created' => $count]));
        return $this->response;
    }
}
```

Методы `PoolRegistry` (`$app->getConnectionPools()`):

| Метод | Что делает |
|---|---|
| `connection(string $name): object` | Соединение текущей корутины. Первый вызов берёт соединение из пула, следующие в той же корутине возвращают его же. Соединение возвращается в пул по завершении корутины. Дочерняя корутина (`go()`) получает своё |
| `withConnection(string $name, callable $callback): mixed` | Выполняет callback с соединением и возвращает его результат. Если у корутины уже есть соединение, использует его; иначе берёт соединение только на время callback и возвращает его, в том числе при исключении |
| `release(string $name): void` | Возвращает соединение корутины раньше её завершения (например, перед долгим HTTP-вызовом) |
| `discardConnection(string $name): void` | Закрывает соединение корутины вместо возврата, после сетевой ошибки. Следующий `connection()` откроет новое |
| `pool(string $name): ConnectionPool` | Пул текущего процесса для ручных `get()`/`put()`/`discard()` |
| `stats(): array<string, PoolStats>` | `size`, `open`, `idle`, `borrowed`, `waiting`, `closed` каждого пула текущего процесса |
| `define(string $name, ConnectionFactoryInterface $factory, PoolOptions $options)` | Описывает пул в коде вместо конфига |
| `has()`, `getNames()`, `closeAll()` | Служебные; `closeAll()` приложение вызывает на `workerStop` |

Соединения доступны только внутри корутины: в контроллерах, middleware, циклических задачах, фоновых корутинах, обработчиках `workerStart` и, при `"task_enable_coroutine": true`, в исполнителях задач. Вне корутины `connection()` и `get()` выбрасывают `PoolUsageException`. Это касается master-процесса до `start()` и исполнителей задач без `task_enable_coroutine`: тогда задачи выполняются вне корутины.

Циклическая задача работает в одной корутине, которая не завершается, поэтому `connection()` в ней держал бы соединение вечно. Вместо этого используйте `withConnection()` на каждый запуск задачи.

При работе с `ConnectionPool` напрямую всегда возвращайте взятое соединение:

```php
$pool = $app->getConnectionPools()->pool('db');
$pdo = $pool->get();          // ждёт до waitTimeout, затем PoolTimeoutException
try {
    // ...
} finally {
    $pool->put($pdo);         // или $pool->discard($pdo), если соединение сломано
}
```

### Собственная фабрика соединений

Реализуйте `ConnectionFactoryInterface`, чтобы поместить в пул любой клиент, или `ConfigurableConnectionFactoryInterface`, чтобы описывать его в конфиге:

```php
use Sidalex\SwooleApp\Classes\Pool\ConfigurableConnectionFactoryInterface;

final class ClickHouseConnectionFactory implements ConfigurableConnectionFactoryInterface
{
    public function __construct(private string $url) {}

    public static function fromConfig(array $options): static
    {
        return new static((string) ($options['url'] ?? 'http://clickhouse:8123'));
    }

    public function create(): object { return new ClickHouseClient($this->url); }   // открыть соединение
    public function isUsable(object $connection): bool { return $connection->isAlive(); } // перед повторной выдачей
    public function reset(object $connection): void {}                                // при возврате; исключение — закрыть
    public function close(object $connection): void { $connection->disconnect(); }     // не должен бросать исключений
}
```

```json
{"connectionPools": {"analytics": {"factory": "App\\Pool\\ClickHouseConnectionFactory", "url": "http://clickhouse:8123", "size": 4}}}
```

Для быстрого пула в коде есть `CallbackConnectionFactory` на замыканиях:

```php
$app->getConnectionPools()->define('mail', new CallbackConnectionFactory(
    create: fn () => new SmtpClient('mail', 25),
    close: fn (SmtpClient $client) => $client->quit(),
), new PoolOptions(size: 2));
```

Описывайте пулы в коде до `createServer()` или в инициаторе контейнера состояний (`$app->getConnectionPools()->define(...)`).

### Ошибки

Все исключения наследуют `Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolException`:

| Исключение | Когда |
|---|---|
| `PoolConfigException` | Ошибка в описании пула (при старте) или неизвестное имя пула |
| `PoolTimeoutException` | Все соединения заняты, и ни одно не вернулось за `waitTimeout` |
| `PoolClosedException` | Пул закрыт: воркер останавливается |
| `PoolUsageException` | Попытка взять соединение вне корутины, использовать пул в другом процессе после fork или вернуть соединение, взятое не из этого пула |

Исключение фабрики при подключении (например, `PDOException`) передаётся вызывающему как есть; место в пуле освобождается.

## Фоновые корутины воркера

Фоновая корутина — долгоживущий цикл, который запускается в каждом HTTP-воркере после `workerStart`: потребитель очереди, обновление кэша, отправка outbox. Каждая получает `StopSignal` воркера и должна вернуться вскоре после того, как он выставлен:

```php
use Sidalex\SwooleApp\Application;
use Sidalex\SwooleApp\Classes\Worker\StopSignal;
use Sidalex\SwooleApp\Classes\Worker\WorkerCoroutineInterface;
use Swoole\Http\Server;

final class OutboxRelay implements WorkerCoroutineInterface
{
    public function run(StopSignal $stop, Application $application, Server $server): void
    {
        do {
            $application->getConnectionPools()->withConnection('db', fn(\PDO $db) => $this->relay($db));
        } while ($stop->sleep(1.0)); // false, как только воркер останавливается
    }
}
```

Классы регистрируются в конфиге, callable — в коде (до `createServer()`):

```php
$config->workerCoroutines = [OutboxRelay::class];

$app->addWorkerCoroutine(function (StopSignal $stop, Application $app, Server $server): void {
    while ($stop->sleep(30.0)) {
        // ...
    }
});
```

Методы `StopSignal`:

| Метод | Описание |
|---|---|
| `sleep(float $seconds): bool` | Спит; сразу возвращает `false`, когда воркер останавливается. При `0` и меньше сразу возвращает `true` |
| `isStopping(): bool` | Останавливается ли воркер |
| `stop(): void` | Будит всех спящих; приложение вызывает его на `workerExit` и `workerStop` |

`$app->getStopSignal()` возвращает сигнал текущего воркера — для циклов, которые вы запускаете сами. Не используйте `Coroutine::sleep()` для долгих ожиданий в фоновых циклах: спящая корутина держит останавливающийся воркер до `max_wait_time`, и он завершается с "all coroutines are asleep - deadlock". Исключение из фоновой корутины пишется в лог; корутина не перезапускается.

## Обработчик запросов

Обработчик запросов получает каждый HTTP-запрос вместо маршрутизатора, контроллеров и глобальных middleware — так подключается стек PSR-15 или другой фреймворк.

```php
use Sidalex\SwooleApp\Classes\Http\RequestHandlerInterface;

final class KernelHandler implements RequestHandlerInterface
{
    public function handle(\Swoole\Http\Request $request, \Swoole\Http\Response $response, Application $application, \Swoole\Http\Server $server): void
    {
        $response->end('handled');
    }
}

$config->requestHandler = KernelHandler::class;   // или
$app->setRequestHandler(new KernelHandler());       // до старта сервера
```

Обработчики события `request` по-прежнему вызываются до и после него; глобальные middleware и контроллеры — нет.

## Логирование

SwooleApp пишет свои сообщения через логгер PSR-3. По умолчанию это `ErrorLogLogger`: строки `[SwooleApp] LEVEL: message` через `error_log()`. Свой логгер передаётся в конструктор или указывается классом в конфиге (у класса должен быть конструктор без обязательных аргументов):

```php
$app = new Application($config, logger: $monolog);

$config->logger = \App\Logging\AppLogger::class;
```

`$app->getLogger()` возвращает логгер, `$app->setLogger()` заменяет его (вызывайте до `createServer()`). Логгер также передаётся пулам соединений и фабрикам соединений, реализующим `LoggerAwareInterface`.
