<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Pool;

/**
 * A connection factory that can be described in the application config
 * (`connectionPools.<name>.factory`) and built from the options of that pool.
 */
interface ConfigurableConnectionFactoryInterface extends ConnectionFactoryInterface
{
    /**
     * @param array<string, mixed> $options the pool definition without the pool options
     *                                      (`size`, `waitTimeout`, `maxIdleTime`, `maxLifetime`)
     * @throws Exceptions\PoolConfigException when a required option is missing or invalid
     */
    public static function fromConfig(array $options): static;
}
