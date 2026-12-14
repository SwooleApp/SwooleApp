<?php

namespace Sidalex\SwooleApp\Classes\Middleware;

use Attribute;

/**
 * @deprecated since 0.4.1: this attribute has never been read by the framework and has no effect.
 *             Configure global middlewares with the "globalMiddlewares" config key.
 */
#[Attribute(Attribute::TARGET_CLASS)]
class GlobalMiddleware
{
    /**
     * @param string $middlewareClass
     * @param array<mixed> $options
     */
    public function __construct(
        public string $middlewareClass,
        public array  $options = []
    )
    {
    }
}