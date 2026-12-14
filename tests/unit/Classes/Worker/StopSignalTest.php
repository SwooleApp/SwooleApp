<?php

declare(strict_types=1);

namespace tests\Classes\Worker;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Sidalex\SwooleApp\Classes\Worker\StopSignal;
use Swoole\Coroutine;
use tests\TestData\Pool\Co;

#[CoversClass(StopSignal::class)]
#[RequiresPhpExtension('swoole')]
final class StopSignalTest extends TestCase
{
    public function testSleepsTheFullTimeWhileNotStopped(): void
    {
        $signal = new StopSignal();

        [$result, $elapsed] = Co::run(function () use ($signal): array {
            $started = microtime(true);
            return [$signal->sleep(0.03), microtime(true) - $started];
        });

        $this->assertTrue($result);
        $this->assertGreaterThanOrEqual(0.025, $elapsed);
        $this->assertFalse($signal->isStopping());
    }

    public function testStopWakesEverySleepingCoroutineAtOnce(): void
    {
        $signal = new StopSignal();
        $results = [];

        $elapsed = Co::run(function () use ($signal, &$results): float {
            $started = microtime(true);
            for ($i = 0; $i < 3; $i++) {
                Co::go(function () use ($signal, &$results): void {
                    $results[] = $signal->sleep(60.0);
                });
            }
            Coroutine::sleep(0.01);
            $signal->stop();
            Coroutine::sleep(0.01);
            return microtime(true) - $started;
        });

        $this->assertSame([false, false, false], $results);
        $this->assertLessThan(1.0, $elapsed);
        $this->assertTrue($signal->isStopping());
    }

    public function testZeroOrNegativeSleepReturnsImmediatelyWithoutSwooleWarnings(): void
    {
        $signal = new StopSignal();

        $results = Co::run(fn(): array => [$signal->sleep(0.0), $signal->sleep(-1.0)]);

        $this->assertSame([true, true], $results);
    }

    public function testAfterStopSleepReturnsFalseImmediately(): void
    {
        $signal = new StopSignal();
        $signal->stop();
        $signal->stop(); // idempotent, works outside a coroutine

        $elapsed = Co::run(function () use ($signal): float {
            $started = microtime(true);
            $this->assertFalse($signal->sleep(60.0));
            return microtime(true) - $started;
        });

        $this->assertLessThan(0.1, $elapsed);
        $this->assertFalse($signal->sleep(1.0), 'Outside a coroutine too.');
    }

    public function testSleepsOutsideACoroutine(): void
    {
        $signal = new StopSignal();
        $started = microtime(true);

        $this->assertTrue($signal->sleep(0.02));
        $this->assertGreaterThanOrEqual(0.015, microtime(true) - $started);
    }
}
