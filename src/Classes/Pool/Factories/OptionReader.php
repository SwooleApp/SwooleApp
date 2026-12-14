<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Pool\Factories;

use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolConfigException;

/**
 * Reads typed factory options from a pool definition. Values may come from JSON or from
 * environment variables, where the config builder turns "5432" into 5432 and "true" into true.
 *
 * @internal
 */
final class OptionReader
{
    /**
     * @param array<string, mixed> $options
     */
    public function __construct(private readonly array $options, private readonly string $factory)
    {
    }

    public function requiredString(string $key): string
    {
        $value = $this->string($key, null);
        if ($value === null || $value === '') {
            throw new PoolConfigException(sprintf('%s: option "%s" is required.', $this->factory, $key));
        }

        return $value;
    }

    public function string(string $key, ?string $default): ?string
    {
        $value = $this->options[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        if (is_string($value) || is_int($value) || is_float($value)) {
            return (string) $value;
        }

        throw new PoolConfigException(sprintf('%s: option "%s" must be a string, got %s.', $this->factory, $key, get_debug_type($value)));
    }

    public function int(string $key, int $default): int
    {
        $value = $this->options[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) $value;
        }

        throw new PoolConfigException(sprintf('%s: option "%s" must be an integer, got %s.', $this->factory, $key, get_debug_type($value)));
    }

    public function float(string $key, float $default): float
    {
        $value = $this->options[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric(trim($value)))) {
            return (float) $value;
        }

        throw new PoolConfigException(sprintf('%s: option "%s" must be a number, got %s.', $this->factory, $key, get_debug_type($value)));
    }

    public function bool(string $key, bool $default): bool
    {
        $value = $this->options[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }

        throw new PoolConfigException(sprintf('%s: option "%s" must be true or false, got %s.', $this->factory, $key, get_debug_type($value)));
    }

    /**
     * @return array<mixed>
     */
    public function array(string $key): array
    {
        $value = $this->options[$key] ?? null;
        if ($value === null) {
            return [];
        }
        if ($value instanceof \stdClass) {
            return get_object_vars($value);
        }
        if (is_array($value)) {
            return $value;
        }

        throw new PoolConfigException(sprintf('%s: option "%s" must be a list or an object, got %s.', $this->factory, $key, get_debug_type($value)));
    }
}
