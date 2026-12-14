<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Pool;

use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolConfigException;

/**
 * Limits of one connection pool. The values apply to every worker process separately:
 * a service with 4 workers and `size` 8 may open up to 32 connections.
 */
final class PoolOptions
{
    public const DEFAULT_SIZE = 8;
    public const DEFAULT_WAIT_TIMEOUT = 3.0;
    public const DEFAULT_MAX_IDLE_TIME = 60.0;
    public const DEFAULT_MAX_LIFETIME = 0.0;

    /** Keys of a pool definition that belong to the pool, not to its factory. */
    public const KEYS = ['size', 'waitTimeout', 'maxIdleTime', 'maxLifetime'];

    /**
     * @param int   $size        maximum number of connections per worker process
     * @param float $waitTimeout seconds to wait for a free connection when all are borrowed
     * @param float $maxIdleTime seconds an idle connection is kept; 0 keeps it forever
     * @param float $maxLifetime seconds after which a connection is replaced; 0 keeps it forever
     */
    public function __construct(
        public readonly int $size = self::DEFAULT_SIZE,
        public readonly float $waitTimeout = self::DEFAULT_WAIT_TIMEOUT,
        public readonly float $maxIdleTime = self::DEFAULT_MAX_IDLE_TIME,
        public readonly float $maxLifetime = self::DEFAULT_MAX_LIFETIME,
    ) {
        if ($size < 1) {
            throw new PoolConfigException(sprintf('Pool size must be a positive integer, got %d.', $size));
        }
        if ($waitTimeout <= 0) {
            throw new PoolConfigException(sprintf('Pool waitTimeout must be greater than 0 seconds, got %s.', $waitTimeout));
        }
        if ($maxIdleTime < 0) {
            throw new PoolConfigException(sprintf('Pool maxIdleTime must not be negative, got %s.', $maxIdleTime));
        }
        if ($maxLifetime < 0) {
            throw new PoolConfigException(sprintf('Pool maxLifetime must not be negative, got %s.', $maxLifetime));
        }
    }

    /**
     * Builds the options from a pool definition. Keys other than {@see KEYS} are ignored:
     * they belong to the connection factory.
     *
     * @param array<string, mixed> $definition
     */
    public static function fromArray(array $definition): self
    {
        return new self(
            self::intValue($definition, 'size', self::DEFAULT_SIZE),
            self::floatValue($definition, 'waitTimeout', self::DEFAULT_WAIT_TIMEOUT),
            self::floatValue($definition, 'maxIdleTime', self::DEFAULT_MAX_IDLE_TIME),
            self::floatValue($definition, 'maxLifetime', self::DEFAULT_MAX_LIFETIME),
        );
    }

    /**
     * @param array<string, mixed> $definition
     */
    private static function intValue(array $definition, string $key, int $default): int
    {
        $value = $definition[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) $value;
        }

        throw new PoolConfigException(sprintf('Pool option %s must be an integer, got %s.', $key, get_debug_type($value)));
    }

    /**
     * @param array<string, mixed> $definition
     */
    private static function floatValue(array $definition, string $key, float $default): float
    {
        $value = $definition[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric(trim($value)))) {
            return (float) $value;
        }

        throw new PoolConfigException(sprintf('Pool option %s must be a number of seconds, got %s.', $key, get_debug_type($value)));
    }
}
