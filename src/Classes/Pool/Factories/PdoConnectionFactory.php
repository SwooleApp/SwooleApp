<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Pool\Factories;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Sidalex\SwooleApp\Classes\Pool\ConfigurableConnectionFactoryInterface;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolConfigException;

/**
 * Opens PDO connections (PostgreSQL, MySQL, SQLite and any other PDO driver).
 *
 * Config (`connectionPools.<name>`):
 * - `factory`: `"pdo"`;
 * - `dsn` (required), `username`, `password`;
 * - `attributes`: PDO attributes, keyed by the constant name (`"ATTR_TIMEOUT"`) or its value;
 *   `PDO::ATTR_ERRMODE` defaults to `PDO::ERRMODE_EXCEPTION`;
 * - `initCommands`: SQL statements run once after the connection opens (`SET search_path ...`);
 * - `pingOnBorrow`: run `SELECT 1` before an idle connection is given out again (default false).
 *
 * A connection returned with an open transaction is rolled back and a warning is logged:
 * the transaction of one request must never leak into the next one.
 */
final class PdoConnectionFactory implements ConfigurableConnectionFactoryInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * @param array<int, mixed> $attributes
     * @param list<string>      $initCommands
     */
    public function __construct(
        private readonly string $dsn,
        private readonly ?string $username = null,
        #[\SensitiveParameter]
        private readonly ?string $password = null,
        private readonly array $attributes = [],
        private readonly array $initCommands = [],
        private readonly bool $pingOnBorrow = false,
    ) {
        if ($dsn === '') {
            throw new PoolConfigException('PdoConnectionFactory: the DSN must not be empty.');
        }
    }

    public static function fromConfig(array $options): static
    {
        $reader = new OptionReader($options, 'PdoConnectionFactory');

        $initCommands = [];
        foreach ($reader->array('initCommands') as $command) {
            if (!is_string($command) || $command === '') {
                throw new PoolConfigException('PdoConnectionFactory: option "initCommands" must be a list of SQL strings.');
            }
            $initCommands[] = $command;
        }

        return new static(
            $reader->requiredString('dsn'),
            $reader->string('username', null),
            $reader->string('password', null),
            self::attributes($reader->array('attributes')),
            $initCommands,
            $reader->bool('pingOnBorrow', false),
        );
    }

    public function create(): object
    {
        $attributes = $this->attributes + [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION];
        $pdo = new \PDO($this->dsn, $this->username, $this->password, $attributes);

        foreach ($this->initCommands as $command) {
            $pdo->exec($command);
        }

        return $pdo;
    }

    public function isUsable(object $connection): bool
    {
        if (!$connection instanceof \PDO) {
            return false;
        }
        if (!$this->pingOnBorrow) {
            return true;
        }

        try {
            return $connection->query('SELECT 1') !== false;
        } catch (\PDOException) {
            return false;
        }
    }

    public function reset(object $connection): void
    {
        if (!$connection instanceof \PDO || !$connection->inTransaction()) {
            return;
        }

        $message = 'PDO connection returned to the pool with an open transaction; it was rolled back.';
        if ($this->logger !== null) {
            $this->logger->warning($message);
        } else {
            error_log('[SwooleApp] ' . $message);
        }

        $connection->rollBack();
    }

    public function close(object $connection): void
    {
        // PDO has no close method: the connection closes when the last reference is gone,
        // and the pool drops its reference right after this call.
    }

    /**
     * @param array<mixed> $configured
     * @return array<int, mixed>
     */
    private static function attributes(array $configured): array
    {
        $attributes = [];
        foreach ($configured as $key => $value) {
            $attributes[self::constant((string) $key, 'attribute')] = is_string($value) && str_starts_with($value, 'PDO::')
                ? self::constant($value, 'attribute value')
                : $value;
        }

        return $attributes;
    }

    private static function constant(string $name, string $what): int
    {
        if (preg_match('/^\d+$/', $name) === 1) {
            return (int) $name;
        }

        $constant = 'PDO::' . preg_replace('/^PDO::/', '', $name);
        if (!defined($constant)) {
            throw new PoolConfigException(sprintf('PdoConnectionFactory: unknown PDO %s "%s".', $what, $name));
        }

        $value = constant($constant);
        if (!is_int($value)) {
            throw new PoolConfigException(sprintf('PdoConnectionFactory: PDO %s "%s" is not an integer constant.', $what, $name));
        }

        return $value;
    }
}
