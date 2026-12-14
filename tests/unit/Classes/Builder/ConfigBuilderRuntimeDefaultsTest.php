<?php

declare(strict_types=1);

namespace tests\Classes\Builder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Sidalex\SwooleApp\Classes\Builder\ConfigBuilder;
use tests\TestData\Pool\CollectingLogger;

#[CoversClass(ConfigBuilder::class)]
#[RequiresPhpExtension('swoole')]
final class ConfigBuilderRuntimeDefaultsTest extends TestCase
{
    public function testReadsTheProcessEnvironmentWhenEnvIsNotPopulated(): void
    {
        putenv('SWOOLE_APP_RUNTIME_TEST__port=8081');
        putenv('SWOOLE_APP_RUNTIME_TEST__host=from-getenv');
        $_ENV['SWOOLE_APP_RUNTIME_TEST__host'] = 'from-env-array';
        try {
            $config = (new ConfigBuilder(null, null, '/nonexistent/.env'))->getConfig();
        } finally {
            putenv('SWOOLE_APP_RUNTIME_TEST__port');
            putenv('SWOOLE_APP_RUNTIME_TEST__host');
            unset($_ENV['SWOOLE_APP_RUNTIME_TEST__host']);
        }

        $this->assertSame(8081, $config->RUNTIME_TEST->port);
        $this->assertSame('from-env-array', $config->RUNTIME_TEST->host, '$_ENV wins over getenv().');
    }

    public function testServerDefaultsEnableHooksAndGracefulStop(): void
    {
        $settings = (new ConfigBuilder(new \stdClass(), []))->buildServerConfig();

        $this->assertSame(SWOOLE_HOOK_ALL, $settings['hook_flags']);
        $this->assertTrue($settings['reload_async']);
        $this->assertSame(10, $settings['max_wait_time']);
    }

    public function testExplicitSettingsWin(): void
    {
        $config = (object) ['SWOOLE' => (object) ['hook_flags' => 0, 'reload_async' => false, 'max_wait_time' => 3]];

        $settings = (new ConfigBuilder($config, []))->buildServerConfig();

        $this->assertSame(0, $settings['hook_flags']);
        $this->assertFalse($settings['reload_async']);
        $this->assertSame(3, $settings['max_wait_time']);
    }

    public function testHookFlagsByConstantNames(): void
    {
        $config = (object) ['SWOOLE' => (object) ['hook_flags' => 'SWOOLE_HOOK_ALL | SWOOLE_HOOK_CURL']];
        $fromEnv = new ConfigBuilder(new \stdClass(), ['SWOOLE_APP_SWOOLE__hook_flags' => (string) SWOOLE_HOOK_TCP]);

        $this->assertSame(SWOOLE_HOOK_ALL | SWOOLE_HOOK_CURL, (new ConfigBuilder($config, []))->buildServerConfig()['hook_flags']);
        $this->assertSame(SWOOLE_HOOK_TCP, $fromEnv->buildServerConfig()['hook_flags']);
    }

    public function testRejectsUnknownHookFlags(): void
    {
        $config = (object) ['SWOOLE' => (object) ['hook_flags' => 'SWOOLE_HOOK_EVERYTHING']];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown Swoole hook flag "SWOOLE_HOOK_EVERYTHING"');

        (new ConfigBuilder($config, []))->buildServerConfig();
    }

    public function testDispatcherMessagesGoToTheLogger(): void
    {
        $logger = new CollectingLogger();
        $builder = new ConfigBuilder((object) ['SWOOLE' => (object) ['worker_num' => 1]], ['SWOOLE_APP_CYCLIC_JOBS_STRATEGY' => 'DEDICATED_WORKER']);
        $builder->setLogger($logger);

        $builder->buildServerConfig();

        $this->assertStringContainsString('DEDICATED_WORKER', $logger->records[0]['message']);
    }
}
