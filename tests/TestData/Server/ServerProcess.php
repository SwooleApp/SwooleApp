<?php

declare(strict_types=1);

namespace tests\TestData\Server;

/**
 * Runs a test server script in a separate PHP process. A forked child would inherit the Swoole
 * server object other tests created in the PHPUnit process, and Swoole allows only one per process.
 */
final class ServerProcess
{
    /** @var resource */
    private $process;

    /** @var array<int, resource> */
    private array $pipes;

    public readonly int $port;

    private readonly int $pid;

    /**
     * @param list<string> $arguments
     */
    public function __construct(string $script, array $arguments = [])
    {
        $this->port = random_int(20000, 40000);
        $command = array_merge([PHP_BINARY, $script, (string) $this->port], $arguments);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException("Could not start {$script}.");
        }
        $this->process = $process;
        $this->pid = (int) proc_get_status($process)['pid'];
        $this->pipes = $pipes;
        stream_set_blocking($this->pipes[1], false);
    }

    public function pid(): int
    {
        return $this->pid;
    }

    public function isRunning(): bool
    {
        return proc_get_status($this->process)['running'];
    }

    /**
     * Waits until the process exits (or kills it after the timeout) and returns its whole output.
     */
    public function waitForExit(float $timeout): string
    {
        $output = '';
        $deadline = microtime(true) + $timeout;
        while ($this->isRunning() && microtime(true) < $deadline) {
            $output .= (string) stream_get_contents($this->pipes[1]);
            usleep(20_000);
        }
        if ($this->isRunning()) {
            proc_terminate($this->process, SIGKILL);
            $output .= "\n[killed after {$timeout} s]";
        }
        $output .= (string) stream_get_contents($this->pipes[1]);
        fclose($this->pipes[1]);
        proc_close($this->process);

        return $output;
    }

    public function stop(): string
    {
        if ($this->isRunning()) {
            proc_terminate($this->process, SIGTERM);
        }

        return $this->waitForExit(15.0);
    }
}
