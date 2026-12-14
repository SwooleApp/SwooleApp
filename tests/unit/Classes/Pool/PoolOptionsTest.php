<?php

declare(strict_types=1);

namespace tests\Classes\Pool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sidalex\SwooleApp\Classes\Pool\Exceptions\PoolConfigException;
use Sidalex\SwooleApp\Classes\Pool\PoolOptions;

#[CoversClass(PoolOptions::class)]
final class PoolOptionsTest extends TestCase
{
    public function testDefaults(): void
    {
        $options = new PoolOptions();

        $this->assertSame(8, $options->size);
        $this->assertSame(3.0, $options->waitTimeout);
        $this->assertSame(60.0, $options->maxIdleTime);
        $this->assertSame(0.0, $options->maxLifetime);
    }

    public function testFromArrayAcceptsNumbersAndNumericStringsAndIgnoresFactoryKeys(): void
    {
        $options = PoolOptions::fromArray([
            'size' => '4',
            'waitTimeout' => '1.5',
            'maxIdleTime' => 30,
            'maxLifetime' => 3600.0,
            'dsn' => 'sqlite::memory:',
        ]);

        $this->assertSame(4, $options->size);
        $this->assertSame(1.5, $options->waitTimeout);
        $this->assertSame(30.0, $options->maxIdleTime);
        $this->assertSame(3600.0, $options->maxLifetime);
    }

    public function testFromArrayUsesDefaultsForMissingKeys(): void
    {
        $this->assertEquals(new PoolOptions(), PoolOptions::fromArray([]));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidDefinitions(): array
    {
        return [
            'zero size' => [['size' => 0], 'size must be a positive integer'],
            'fractional size' => [['size' => '2.5'], 'size must be an integer'],
            'zero wait timeout' => [['waitTimeout' => 0], 'waitTimeout must be greater than 0'],
            'text wait timeout' => [['waitTimeout' => 'soon'], 'waitTimeout must be a number'],
            'negative idle time' => [['maxIdleTime' => -1], 'maxIdleTime must not be negative'],
            'negative lifetime' => [['maxLifetime' => -1], 'maxLifetime must not be negative'],
        ];
    }

    /**
     * @param array<string, mixed> $definition
     */
    #[DataProvider('invalidDefinitions')]
    public function testRejectsInvalidValues(array $definition, string $message): void
    {
        $this->expectException(PoolConfigException::class);
        $this->expectExceptionMessage($message);

        PoolOptions::fromArray($definition);
    }
}
