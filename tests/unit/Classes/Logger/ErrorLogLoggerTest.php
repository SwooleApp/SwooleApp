<?php

declare(strict_types=1);

namespace tests\Classes\Logger;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sidalex\SwooleApp\Classes\Logger\ErrorLogLogger;

#[CoversClass(ErrorLogLogger::class)]
final class ErrorLogLoggerTest extends TestCase
{
    public function testFormatsLevelPlaceholdersAndRemainingContext(): void
    {
        $lines = [];
        $logger = new ErrorLogLogger(function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $logger->warning('Worker {id} stopped', ['id' => 3, 'reason' => 'reload']);
        $logger->error('Job failed', ['exception' => new \RuntimeException('boom')]);

        $this->assertSame([
            '[SwooleApp] WARNING: Worker 3 stopped {"reason":"reload"}',
            '[SwooleApp] ERROR: Job failed {"exception":"RuntimeException: boom"}',
        ], $lines);
    }
}
