<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Http;

use Sidalex\SwooleApp\Application;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;

/**
 * Handles every HTTP request instead of the built-in router (`requestHandler` config key or
 * {@see Application::setRequestHandler()}), for applications with their own routing, such as
 * a framework built on top of SwooleApp.
 *
 * Controllers, route attributes, global middleware and `notFoundController` are not used when
 * a request handler is set. The handler must finish the response (`$response->end()`).
 */
interface RequestHandlerInterface
{
    public function handle(Request $request, Response $response, Application $application, Server $server): void;
}
