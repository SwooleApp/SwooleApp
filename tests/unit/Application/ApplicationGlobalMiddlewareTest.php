<?php

declare(strict_types=1);

namespace tests\Application;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sidalex\SwooleApp\Application;
use Sidalex\SwooleApp\Classes\Builder\RoutesCollectionBuilder;
use Sidalex\SwooleApp\Classes\Controllers\AbstractController;
use Sidalex\SwooleApp\Classes\Controllers\Route;
use Sidalex\SwooleApp\Classes\Middleware\AbstractMiddleware;
use Sidalex\SwooleApp\Classes\Middleware\Middleware;
use Sidalex\SwooleApp\Classes\Middleware\MiddlewareInterface;
use Sidalex\SwooleApp\Classes\Validators\MiddlewareConfigValidator;
use Sidalex\SwooleApp\Classes\Wrapper\ConfigWrapper;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;

#[CoversClass(Application::class)]
#[CoversClass(MiddlewareConfigValidator::class)]
#[RequiresPhpExtension('swoole')]
final class ApplicationGlobalMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        MiddlewareJournal::$calls = [];
    }

    public function testGlobalMiddlewaresWrapTheControllerAndItsOwnMiddlewares(): void
    {
        $app = $this->app([
            GlobalMiddlewareA::class,
            ['class' => GlobalMiddlewareB::class, 'options' => ['tag' => 'b']],
        ]);

        $app->execute($this->request('/global-mw'), $this->createStub(Response::class), $this->createStub(Server::class));

        $this->assertSame([
            'A:before', 'B(b):before', 'controller-mw:before', 'controller',
            'controller-mw:after', 'B(b):after', 'A:after',
        ], MiddlewareJournal::$calls);
    }

    public function testGlobalMiddlewaresAlsoRunForRequestsWithoutARoute(): void
    {
        $app = $this->app([GlobalMiddlewareA::class]);

        $app->execute($this->request('/no/such/route'), $this->createStub(Response::class), $this->createStub(Server::class));

        $this->assertSame(['A:before', 'A:after'], MiddlewareJournal::$calls);
    }

    public function testAGlobalMiddlewareCanStopTheRequest(): void
    {
        $app = $this->app([BlockingMiddleware::class, GlobalMiddlewareA::class]);

        $app->execute($this->request('/global-mw'), $this->createStub(Response::class), $this->createStub(Server::class));

        $this->assertSame(['blocked'], MiddlewareJournal::$calls);
    }

    public function testEntriesDecodedFromJsonAreAccepted(): void
    {
        $config = json_decode(json_encode([
            'controllers' => [],
            'globalMiddlewares' => [
                GlobalMiddlewareA::class,
                ['class' => GlobalMiddlewareB::class, 'options' => ['tag' => 'json']],
            ],
        ]));

        $app = new Application($config, [MiddlewareConfigValidator::class], logger: new NullLogger());

        $this->assertSame([
            ['class' => GlobalMiddlewareA::class, 'options' => []],
            ['class' => GlobalMiddlewareB::class, 'options' => ['tag' => 'json']],
        ], $app->getGlobalMiddlewares());
    }

    public function testAnInvalidGlobalMiddlewareStopsTheStart(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must implement');

        $previous = ini_set('error_log', '/dev/null');
        try {
            $this->app([\stdClass::class]);
        } finally {
            ini_set('error_log', (string) $previous);
        }
    }

    /**
     * @param list<mixed> $globalMiddlewares
     */
    private function app(array $globalMiddlewares): Application
    {
        $config = (object) ['controllers' => [], 'globalMiddlewares' => $globalMiddlewares];

        return new Application($config, [], null, new GlobalMiddlewareRoutes(new ConfigWrapper($config)), new NullLogger());
    }

    private function request(string $path): Request
    {
        $request = $this->createStub(Request::class);
        $request->method('getMethod')->willReturn('GET');
        $request->server = ['request_uri' => $path];

        return $request;
    }
}

final class MiddlewareJournal
{
    /** @var list<string> */
    public static array $calls = [];
}

final class GlobalMiddlewareA implements MiddlewareInterface
{
    public function process(Request $request, Response $response, Application $application, callable $next): Response
    {
        MiddlewareJournal::$calls[] = 'A:before';
        $result = $next($request, $response);
        MiddlewareJournal::$calls[] = 'A:after';

        return $result;
    }
}

final class GlobalMiddlewareB extends AbstractMiddleware
{
    public function process(Request $request, Response $response, Application $application, callable $next): Response
    {
        MiddlewareJournal::$calls[] = "B({$this->options['tag']}):before";
        $result = $next($request, $response);
        MiddlewareJournal::$calls[] = "B({$this->options['tag']}):after";

        return $result;
    }
}

final class BlockingMiddleware implements MiddlewareInterface
{
    public function process(Request $request, Response $response, Application $application, callable $next): Response
    {
        MiddlewareJournal::$calls[] = 'blocked';

        return $response;
    }
}

final class ControllerMiddleware implements MiddlewareInterface
{
    public function process(Request $request, Response $response, Application $application, callable $next): Response
    {
        MiddlewareJournal::$calls[] = 'controller-mw:before';
        $result = $next($request, $response);
        MiddlewareJournal::$calls[] = 'controller-mw:after';

        return $result;
    }
}

#[Route(uri: '/global-mw', method: 'GET')]
#[Middleware(ControllerMiddleware::class)]
final class GlobalMiddlewareTestController extends AbstractController
{
    public function execute(): Response
    {
        MiddlewareJournal::$calls[] = 'controller';

        return $this->response;
    }
}

final class GlobalMiddlewareRoutes extends RoutesCollectionBuilder
{
    public function buildRoutesCollection(?array $controllerClassesList = null): array
    {
        return parent::buildRoutesCollection([GlobalMiddlewareTestController::class]);
    }
}
