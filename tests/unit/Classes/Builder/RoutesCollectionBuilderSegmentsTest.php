<?php

declare(strict_types=1);

namespace tests\Classes\Builder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sidalex\SwooleApp\Classes\Builder\RoutesCollectionBuilder;
use Sidalex\SwooleApp\Classes\Wrapper\ConfigWrapper;

#[CoversClass(RoutesCollectionBuilder::class)]
final class RoutesCollectionBuilderSegmentsTest extends TestCase
{
    /**
     * @return array<string, array{string, string|null}>
     */
    public static function paths(): array
    {
        return [
            'exact path' => ['/api/v1/items', 'Items'],
            'trailing slash' => ['/api/v1/items/', 'Items'],
            'longer path is not a prefix match' => ['/api/v1/items/extra/segments', null],
            'shorter path (used to warn "Undefined array key")' => ['/api/v1', null],
            'root' => ['/', 'Root'],
            'other path' => ['/api/v1/other', null],
        ];
    }

    #[DataProvider('paths')]
    public function testMatchesOnlyPathsWithTheSameSegments(string $path, ?string $expectedController): void
    {
        $request = $this->createStub(\Swoole\Http\Request::class);
        $request->method('getMethod')->willReturn('GET');
        $request->server['request_uri'] = $path;
        $routes = [
            ['route_pattern_list' => ['', 'api', '*', 'items'], 'parameters_fromURI' => [2 => 'v'], 'method' => 'GET', 'ControllerClass' => 'Items', 'middlewares' => []],
            ['route_pattern_list' => ['', ''], 'parameters_fromURI' => [], 'method' => 'GET', 'ControllerClass' => 'Root', 'middlewares' => []],
        ];

        $previous = set_error_handler(static function (int $errno, string $message): bool {
            throw new \ErrorException($message, 0, $errno);
        });
        try {
            $route = (new RoutesCollectionBuilder(new ConfigWrapper(new \stdClass())))->searchInRoute($request, $routes);
        } finally {
            set_error_handler($previous);
        }

        $this->assertSame($expectedController, $route['ControllerClass'] ?? null);
    }
}
