<?php

declare(strict_types=1);

namespace tests\Classes\Pool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolConfigException;
use Sidalex\SwooleApp\Classes\Pool\Factories\OptionReader;
use Sidalex\SwooleApp\Classes\Pool\Factories\PdoConnectionFactory;
use Sidalex\SwooleApp\Classes\Pool\PoolOptions;
use Sidalex\SwooleApp\Classes\Pool\PoolRegistry;
use tests\TestData\Pool\Co;
use tests\TestData\Pool\CollectingLogger;

#[CoversClass(PdoConnectionFactory::class)]
#[CoversClass(OptionReader::class)]
#[RequiresPhpExtension('pdo_sqlite')]
final class PdoConnectionFactoryTest extends TestCase
{
    private string $databaseFile;

    protected function setUp(): void
    {
        $this->databaseFile = sys_get_temp_dir() . '/swoole-app-pool-' . bin2hex(random_bytes(4)) . '.sqlite';
        $pdo = new \PDO('sqlite:' . $this->databaseFile);
        $pdo->exec('CREATE TABLE item (name TEXT NOT NULL)');
    }

    protected function tearDown(): void
    {
        @unlink($this->databaseFile);
    }

    public function testOpensAConnectionThatThrowsOnErrorsAndRunsInitCommands(): void
    {
        $factory = new PdoConnectionFactory('sqlite:' . $this->databaseFile, initCommands: ['PRAGMA foreign_keys = ON']);

        $pdo = $factory->create();

        $this->assertInstanceOf(\PDO::class, $pdo);
        $this->assertSame(\PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(\PDO::ATTR_ERRMODE));
        $this->assertSame(1, (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn());
    }

    public function testResetRollsBackAnOpenTransactionAndWarns(): void
    {
        $factory = new PdoConnectionFactory('sqlite:' . $this->databaseFile);
        $logger = new CollectingLogger();
        $factory->setLogger($logger);
        $pdo = $factory->create();
        $this->assertInstanceOf(\PDO::class, $pdo);

        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO item VALUES ('left open')");
        $factory->reset($pdo);

        $this->assertFalse($pdo->inTransaction());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM item')->fetchColumn());
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertStringContainsString('open transaction', $logger->records[0]['message']);
    }

    public function testResetLeavesACleanConnectionAlone(): void
    {
        $factory = new PdoConnectionFactory('sqlite:' . $this->databaseFile);
        $logger = new CollectingLogger();
        $factory->setLogger($logger);
        $pdo = $factory->create();

        $factory->reset($pdo);
        $factory->close($pdo);

        $this->assertSame([], $logger->records);
    }

    public function testPingOnBorrowChecksTheConnection(): void
    {
        $lazy = new PdoConnectionFactory('sqlite:' . $this->databaseFile);
        $pinging = new PdoConnectionFactory('sqlite:' . $this->databaseFile, pingOnBorrow: true);

        $this->assertTrue($lazy->isUsable($lazy->create()));
        $this->assertTrue($pinging->isUsable($pinging->create()));
        $this->assertFalse($pinging->isUsable(new \stdClass()));
    }

    public function testFromConfigReadsCredentialsAttributesAndCommands(): void
    {
        $factory = PdoConnectionFactory::fromConfig([
            'dsn' => 'sqlite:' . $this->databaseFile,
            'username' => 'app',
            'password' => 12345, // the config builder turns numeric env values into integers
            'attributes' => (object) ['ATTR_CASE' => 'PDO::CASE_UPPER', (string) \PDO::ATTR_ORACLE_NULLS => \PDO::NULL_EMPTY_STRING],
            'initCommands' => ['PRAGMA foreign_keys = ON'],
            'pingOnBorrow' => true,
        ]);

        $pdo = $factory->create();
        $this->assertInstanceOf(\PDO::class, $pdo);
        $this->assertSame(\PDO::CASE_UPPER, $pdo->getAttribute(\PDO::ATTR_CASE));
        $this->assertSame(\PDO::NULL_EMPTY_STRING, $pdo->getAttribute(\PDO::ATTR_ORACLE_NULLS));
        $this->assertSame('12345', (new \ReflectionProperty(PdoConnectionFactory::class, 'password'))->getValue($factory));
    }

    public function testFromConfigRejectsInvalidOptions(): void
    {
        foreach ([
            [[], 'option "dsn" is required'],
            [['dsn' => 'sqlite::memory:', 'attributes' => ['ATTR_NOPE' => 1]], 'unknown PDO attribute "ATTR_NOPE"'],
            [['dsn' => 'sqlite::memory:', 'initCommands' => [1]], '"initCommands" must be a list of SQL strings'],
            [['dsn' => 'sqlite::memory:', 'pingOnBorrow' => 'yes'], '"pingOnBorrow" must be true or false'],
            [['dsn' => ['x']], '"dsn" must be a string'],
            [['dsn' => 'sqlite::memory:', 'attributes' => 'x'], '"attributes" must be a list or an object'],
        ] as [$options, $message]) {
            try {
                PdoConnectionFactory::fromConfig($options);
                $this->fail("Expected an error: {$message}");
            } catch (PoolConfigException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testRejectsAnEmptyDsn(): void
    {
        $this->expectException(PoolConfigException::class);
        new PdoConnectionFactory('');
    }

    /**
     * The failure this package exists to prevent: a request ends with its transaction open,
     * and the next request on the same connection must not see or commit its changes.
     */
    #[RequiresPhpExtension('swoole')]
    public function testTransactionLeftOpenByACoroutineIsRolledBackBeforeTheNextOne(): void
    {
        $registry = new PoolRegistry(new CollectingLogger());
        $registry->define('db', new PdoConnectionFactory('sqlite:' . $this->databaseFile), new PoolOptions(size: 1));

        $count = Co::run(function () use ($registry): int {
            Co::go(function () use ($registry): void {
                $pdo = $registry->connection('db');
                $this->assertInstanceOf(\PDO::class, $pdo);
                $pdo->beginTransaction();
                $pdo->exec("INSERT INTO item VALUES ('from a failed request')");
                // the coroutine ends here without commit or rollback
            });

            return $registry->withConnection('db', function (object $pdo): int {
                $this->assertInstanceOf(\PDO::class, $pdo);
                $this->assertFalse($pdo->inTransaction());
                return (int) $pdo->query('SELECT COUNT(*) FROM item')->fetchColumn();
            });
        });

        $this->assertSame(0, $count);
        $this->assertSame(1, $registry->stats()['db']->open, 'The same connection was reused.');
    }
}
