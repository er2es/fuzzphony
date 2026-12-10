<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * A PHP child process of a test. Output goes to temp files, not pipes: a pipe nobody drains blocks the child once its buffer
 * is full, stream_select() and non-blocking reads do not work on Windows pipes, and reading stdout before stderr can deadlock.
 * Stdin is the null device (never inherited from phpunit), and every wait has a hard timeout that kills the child and fails
 * with what it printed.
 */
final class ChildProcess
{
    /** @var resource */
    private $process;
    private readonly string $outFile;
    private readonly string $errFile;
    private ?int $exit = null;

    /**
     * @param list<string>               $argv
     * @param array<string, string>|null $env
     */
    public function __construct(array $argv, ?string $cwd = null, ?array $env = null)
    {
        $null = \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $this->outFile = (string) tempnam(sys_get_temp_dir(), 'fzco');
        $this->errFile = (string) tempnam(sys_get_temp_dir(), 'fzce');
        $process = proc_open($argv, [0 => ['file', $null, 'r'], 1 => ['file', $this->outFile, 'w'], 2 => ['file', $this->errFile, 'w']], $pipes, $cwd, $env);
        Assert::assertIsResource($process, 'the child process did not start');
        $this->process = $process;
    }

    public function stdout(): string
    {
        clearstatcache(true, $this->outFile);

        return (string) file_get_contents($this->outFile);
    }

    /** Stdout then stderr, for failure messages and for tests that expect both to be quiet. */
    public function output(): string
    {
        clearstatcache(true, $this->errFile);

        return $this->stdout() . (string) file_get_contents($this->errFile);
    }

    /** Waits until stdout contains $needle; kills the child and fails after $timeout seconds or when it exits without printing it. */
    public function waitForOutput(string $needle, float $timeout = 30.0): void
    {
        $deadline = microtime(true) + $timeout;
        while (!str_contains($this->stdout(), $needle)) {
            if (!$this->running() || microtime(true) > $deadline) {
                $output = $this->output();
                $this->kill();
                Assert::fail(sprintf('the child did not print %s (exit %s); output: %s', var_export($needle, true), (string) $this->exit, $output));
            }
            usleep(20_000);
        }
    }

    /** Waits for the exit and returns the exit code; past $timeout seconds the child is killed and the test fails with its output. */
    public function wait(float $timeout = 120.0): int
    {
        $deadline = microtime(true) + $timeout;
        while ($this->running()) {
            if (microtime(true) > $deadline) {
                $output = $this->output();
                $this->kill();
                Assert::fail(sprintf('the child ran past %s seconds and was killed; output so far: %s', $timeout, $output));
            }
            usleep(20_000);
        }

        return (int) $this->exit;
    }

    public function kill(): void
    {
        if ($this->exit === null) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->exit = -1;
        }
    }

    public function __destruct()
    {
        $this->kill();
        @unlink($this->outFile);
        @unlink($this->errFile);
    }

    private function running(): bool
    {
        if ($this->exit !== null) {
            return false;
        }
        $status = proc_get_status($this->process);
        if ($status['running']) {
            return true;
        }
        $this->exit = $status['exitcode']; // reported once only: proc_close would then give -1
        proc_close($this->process);

        return false;
    }
}
