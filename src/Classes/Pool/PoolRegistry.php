<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Pool;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolConfigException;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolUsageException;
use Sidalex\SwooleApp\Classes\Pool\Factories\PdoConnectionFactory;
use Sidalex\SwooleApp\Classes\Pool\Factories\RedisConnectionFactory;
use Swoole\Coroutine;

/**
 * Named connection pools of the application, one set per process.
 *
 * Pools are defined once, usually from the `connectionPools` config before the server starts,
 * and created lazily in the process that uses them. Every worker and task worker therefore
 * gets its own pools and its own connections, even though the definitions were made in the
 * master process before the fork.
 *
 * Two ways to use a connection:
 * - {@see connection()} binds a connection to the current coroutine: every call in the same
 *   coroutine returns the same connection (one transaction for the whole request), and the
 *   connection returns to the pool when the coroutine ends;
 * - {@see withConnection()} borrows a connection for the callback only.
 */
final class PoolRegistry
{
    public const CONFIG_FACTORY_KEY = 'factory';

    /** Short names of the bundled factories usable in the `factory` config key. */
    public const FACTORY_ALIASES = [
        'pdo' => PdoConnectionFactory::class,
        'redis' => RedisConnectionFactory::class,
    ];

    /** @var array<string, array{factory: ConnectionFactoryInterface, options: PoolOptions}> */
    private array $definitions = [];

    /** @var array<string, ConnectionPool> pools of the process {@see $poolsPid} */
    private array $pools = [];

    private ?int $poolsPid = null;

    /**
     * Pools inherited from the parent process. They are kept referenced but never used or
     * closed: closing them in a child would close sockets the parent still uses.
     *
     * @var list<ConnectionPool>
     */
    private array $inherited = [];

    private readonly string $contextKey;

    private readonly \Closure $pid;

    /**
     * @param (\Closure(): int)|null $pid id of the current process; replaceable in tests
     */
    public function __construct(
        private readonly ?LoggerInterface $logger = null,
        ?\Closure $pid = null,
    ) {
        $this->pid = $pid ?? static fn(): int => (int) getmypid();
        $this->contextKey = 'sidalex.swoole_app.pools.' . spl_object_id($this);
    }

    /**
     * Builds the registry from the `connectionPools` config:
     *
     * ```json
     * {"connectionPools": {
     *     "db": {"factory": "pdo", "dsn": "pgsql:host=db;dbname=app", "username": "app", "password": "secret", "size": 8},
     *     "cache": {"factory": "redis", "host": "redis", "size": 16, "waitTimeout": 1.5}
     * }}
     * ```
     *
     * `factory` is `pdo`, `redis` or the class name of a {@see ConfigurableConnectionFactoryInterface}.
     * The pool options are `size`, `waitTimeout`, `maxIdleTime` and `maxLifetime`; every other key
     * goes to the factory.
     *
     * @throws PoolConfigException the config is invalid
     */
    public static function fromConfig(mixed $config, ?LoggerInterface $logger = null): self
    {
        $registry = new self($logger);
        if ($config === null) {
            return $registry;
        }

        foreach (self::toArray($config, 'connectionPools') as $name => $definition) {
            $name = (string) $name;
            $definition = self::toArray($definition, "connectionPools.{$name}");

            $factoryClass = $definition[self::CONFIG_FACTORY_KEY] ?? null;
            if (!is_string($factoryClass) || $factoryClass === '') {
                throw new PoolConfigException(sprintf(
                    'connectionPools.%s: "factory" is required (pdo, redis or a class implementing %s).',
                    $name,
                    ConfigurableConnectionFactoryInterface::class,
                ));
            }
            $factoryClass = self::FACTORY_ALIASES[strtolower($factoryClass)] ?? $factoryClass;
            if (!class_exists($factoryClass)) {
                throw new PoolConfigException(sprintf('connectionPools.%s: factory class "%s" not found.', $name, $factoryClass));
            }
            if (!is_subclass_of($factoryClass, ConfigurableConnectionFactoryInterface::class)) {
                throw new PoolConfigException(sprintf(
                    'connectionPools.%s: factory class "%s" must implement %s.',
                    $name,
                    $factoryClass,
                    ConfigurableConnectionFactoryInterface::class,
                ));
            }

            $factoryOptions = array_diff_key($definition, array_flip([...PoolOptions::KEYS, self::CONFIG_FACTORY_KEY]));

            try {
                $options = PoolOptions::fromArray($definition);
                $factory = $factoryClass::fromConfig($factoryOptions);
            } catch (PoolConfigException $e) {
                throw new PoolConfigException(sprintf('connectionPools.%s: %s', $name, $e->getMessage()), 0, $e);
            }

            $registry->define($name, $factory, $options);
        }

        return $registry;
    }

    /**
     * Defines a pool. Must be called before the pool is used; usually before the server starts.
     *
     * @throws PoolConfigException the name is empty or already defined
     */
    public function define(string $name, ConnectionFactoryInterface $factory, PoolOptions $options = new PoolOptions()): void
    {
        if ($name === '') {
            throw new PoolConfigException('A connection pool name must not be empty.');
        }
        if (isset($this->definitions[$name])) {
            throw new PoolConfigException(sprintf('Connection pool "%s" is already defined.', $name));
        }

        if ($factory instanceof LoggerAwareInterface && $this->logger !== null) {
            $factory->setLogger($this->logger);
        }

        $this->definitions[$name] = ['factory' => $factory, 'options' => $options];
    }

    public function has(string $name): bool
    {
        return isset($this->definitions[$name]);
    }

    /**
     * @return list<string>
     */
    public function getNames(): array
    {
        return array_keys($this->definitions);
    }

    /**
     * The pool of the current process. Created on the first call in each process.
     *
     * @throws PoolConfigException the pool is not defined
     */
    public function pool(string $name): ConnectionPool
    {
        if (!isset($this->definitions[$name])) {
            throw new PoolConfigException(sprintf(
                'Connection pool "%s" is not defined. Defined pools: %s.',
                $name,
                $this->definitions === [] ? 'none' : implode(', ', array_keys($this->definitions)),
            ));
        }

        $pid = ($this->pid)();
        if ($this->poolsPid !== $pid) {
            if ($this->pools !== []) {
                array_push($this->inherited, ...array_values($this->pools));
            }
            $this->pools = [];
            $this->poolsPid = $pid;
        }

        return $this->pools[$name] ??= new ConnectionPool(
            $this->definitions[$name]['factory'],
            $this->definitions[$name]['options'],
            $this->logger,
            $name,
            pid: $this->pid,
        );
    }

    /**
     * The connection of the current coroutine. The first call borrows a connection; later calls
     * in the same coroutine return the same one. It returns to the pool when the coroutine ends.
     * A child coroutine (`go()`) gets its own connection.
     *
     * @throws PoolUsageException called outside a coroutine
     */
    public function connection(string $name): object
    {
        $bound = $this->boundConnections(true);
        if (isset($bound->connections[$name])) {
            return $bound->connections[$name]['connection'];
        }

        $pool = $this->pool($name);
        $connection = $pool->get();
        $bound->connections[$name] = ['pool' => $pool, 'connection' => $connection];

        return $connection;
    }

    /**
     * Returns the connection of the current coroutine to the pool before the coroutine ends,
     * for example before a long operation that no longer needs it. Does nothing if the
     * coroutine holds no connection of this pool.
     */
    public function release(string $name): void
    {
        $entry = $this->unbind($name);
        if ($entry !== null) {
            $entry['pool']->put($entry['connection']);
        }
    }

    /**
     * Closes the connection of the current coroutine instead of returning it, for example after
     * a network error. The next {@see connection()} call borrows a new one.
     */
    public function discardConnection(string $name): void
    {
        $entry = $this->unbind($name);
        if ($entry !== null) {
            $entry['pool']->discard($entry['connection']);
        }
    }

    /**
     * Runs the callback with a connection. If the current coroutine already holds a connection
     * of this pool ({@see connection()}), the callback gets that one, so it joins the open
     * transaction. Otherwise a connection is borrowed for the callback only and returned
     * afterwards, also when the callback throws.
     *
     * @template T
     * @param callable(object): T $callback
     * @return T
     */
    public function withConnection(string $name, callable $callback): mixed
    {
        $bound = $this->boundConnections(false);
        if ($bound !== null && isset($bound->connections[$name])) {
            return $callback($bound->connections[$name]['connection']);
        }

        $pool = $this->pool($name);
        $connection = $pool->get();
        try {
            return $callback($connection);
        } finally {
            $pool->put($connection);
        }
    }

    /**
     * Closes every pool of the current process. Called by the application on `workerStop`.
     * Later attempts to borrow from a closed pool raise {@see Exceptions\PoolClosedException}.
     */
    public function closeAll(): void
    {
        if ($this->poolsPid !== ($this->pid)()) {
            return;
        }

        foreach ($this->pools as $pool) {
            $pool->close();
        }
    }

    /**
     * Statistics of the pools created in the current process.
     *
     * @return array<string, PoolStats>
     */
    public function stats(): array
    {
        if ($this->poolsPid !== ($this->pid)()) {
            return [];
        }

        return array_map(static fn(ConnectionPool $pool): PoolStats => $pool->stats(), $this->pools);
    }

    private function boundConnections(bool $create): ?BoundConnections
    {
        if (Coroutine::getCid() <= 0) {
            if (!$create) {
                return null;
            }
            throw new PoolUsageException(
                'A connection can only be bound inside a Swoole coroutine. Use the pool only after the server '
                . 'has started (request handlers, middleware, cyclic jobs, worker coroutines, workerStart handlers). Task workers run tasks in a coroutine only with task_enable_coroutine.',
            );
        }

        $context = Coroutine::getContext();
        if (!$context instanceof \ArrayObject) {
            throw new PoolUsageException('The Swoole coroutine context is not available.');
        }

        $bound = $context[$this->contextKey] ?? null;
        if ($bound instanceof BoundConnections || !$create) {
            return $bound instanceof BoundConnections ? $bound : null;
        }

        $bound = new BoundConnections();
        $context[$this->contextKey] = $bound;

        Coroutine::defer(function () use ($bound): void {
            foreach ($bound->connections as $name => $entry) {
                try {
                    $entry['pool']->put($entry['connection']);
                } catch (\Throwable $e) {
                    $message = sprintf('Pool "%s": connection was not returned at coroutine end: %s', $name, $e->getMessage());
                    $this->logger !== null ? $this->logger->warning($message) : error_log('[SwooleApp] ' . $message);
                }
            }
            $bound->connections = [];
        });

        return $bound;
    }

    /**
     * @return array{pool: ConnectionPool, connection: object}|null
     */
    private function unbind(string $name): ?array
    {
        $bound = $this->boundConnections(false);
        if ($bound === null || !isset($bound->connections[$name])) {
            return null;
        }

        $entry = $bound->connections[$name];
        unset($bound->connections[$name]);

        return $entry;
    }

    /**
     * @return array<mixed>
     */
    private static function toArray(mixed $value, string $path): array
    {
        if ($value instanceof \stdClass) {
            return get_object_vars($value);
        }
        if (is_array($value)) {
            return $value;
        }

        throw new PoolConfigException(sprintf('%s must be an object, got %s.', $path, get_debug_type($value)));
    }
}
