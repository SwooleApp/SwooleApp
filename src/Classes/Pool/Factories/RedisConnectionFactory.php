<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Pool\Factories;

use Sidalex\SwooleApp\Classes\Pool\ConfigurableConnectionFactoryInterface;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolConfigException;

/**
 * Opens phpredis (`ext-redis`) connections.
 *
 * Config (`connectionPools.<name>`):
 * - `factory`: `"redis"`;
 * - `host` (default `127.0.0.1`), `port` (default 6379), `timeout` (connect, seconds, default 1.0),
 *   `readTimeout` (seconds, default 0 = the phpredis default);
 * - `username` (Redis 6 ACL) and `password`;
 * - `database` (default 0).
 *
 * A connection returned in the middle of `MULTI` or `PIPELINE`, or with a different database
 * selected, is closed instead of being reused, so the next borrower always starts clean.
 * Connections used for blocking reads (`BLPOP`, `XREAD BLOCK`, `SUBSCRIBE`) should come from a
 * separate pool: they hold the connection for the whole wait.
 */
final class RedisConnectionFactory implements ConfigurableConnectionFactoryInterface
{
    public function __construct(
        private readonly string $host = '127.0.0.1',
        private readonly int $port = 6379,
        private readonly float $timeout = 1.0,
        private readonly float $readTimeout = 0.0,
        private readonly ?string $username = null,
        #[\SensitiveParameter]
        private readonly ?string $password = null,
        private readonly int $database = 0,
    ) {
        if ($host === '') {
            throw new PoolConfigException('RedisConnectionFactory: the host must not be empty.');
        }
        if ($database < 0) {
            throw new PoolConfigException(sprintf('RedisConnectionFactory: the database must not be negative, got %d.', $database));
        }
    }

    public static function fromConfig(array $options): static
    {
        $reader = new OptionReader($options, 'RedisConnectionFactory');

        return new static(
            $reader->string('host', '127.0.0.1') ?? '127.0.0.1',
            $reader->int('port', 6379),
            $reader->float('timeout', 1.0),
            $reader->float('readTimeout', 0.0),
            $reader->string('username', null),
            $reader->string('password', null),
            $reader->int('database', 0),
        );
    }

    public function create(): object
    {
        if (!class_exists(\Redis::class)) {
            throw new PoolConfigException('RedisConnectionFactory requires the ext-redis (phpredis) extension.');
        }

        $redis = new \Redis();
        if (!$redis->connect($this->host, $this->port, $this->timeout)) {
            throw new \RedisException(sprintf('Could not connect to Redis at %s:%d.', $this->host, $this->port));
        }
        if ($this->readTimeout > 0) {
            $redis->setOption(\Redis::OPT_READ_TIMEOUT, $this->readTimeout);
        }
        if ($this->password !== null && $this->password !== '') {
            $credentials = $this->username !== null && $this->username !== ''
                ? [$this->username, $this->password]
                : $this->password;
            if (!$redis->auth($credentials)) {
                $redis->close();
                throw new \RedisException(sprintf('Redis at %s:%d rejected the credentials.', $this->host, $this->port));
            }
        }
        if ($this->database !== 0) {
            $redis->select($this->database);
        }

        return $redis;
    }

    public function isUsable(object $connection): bool
    {
        return $connection instanceof \Redis && $connection->isConnected();
    }

    public function reset(object $connection): void
    {
        if (!$connection instanceof \Redis) {
            return;
        }
        if ($connection->getMode() !== \Redis::ATOMIC) {
            throw new \RedisException('Redis connection returned inside MULTI or PIPELINE.');
        }
        if ($connection->getDbNum() !== $this->database) {
            throw new \RedisException(sprintf(
                'Redis connection returned with database %d selected instead of %d.',
                $connection->getDbNum(),
                $this->database,
            ));
        }
    }

    public function close(object $connection): void
    {
        if (!$connection instanceof \Redis) {
            return;
        }

        try {
            $connection->close();
        } catch (\Throwable) {
            // A connection that already failed cannot always be closed cleanly.
        }
    }
}
