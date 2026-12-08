<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\RecordLinkage\Exception\DedupeRefused;

/**
 * @internal Runs the score partitions of a run as child processes (proc_open, no pcntl: it runs on Windows too) and waits for all of
 * them. The first failed child stops the others (a killed batch rolls back, its partition resumes from its committed cursor).
 */
final class ScoreWorkers
{
    /**
     * @throws InvalidConfiguration proc_open is disabled (disable_functions) or missing: parallel scoring is refused, the serial run still works
     */
    public static function assertAvailable(?bool $has = null): void
    {
        if (!($has ?? function_exists('proc_open'))) {
            throw new InvalidConfiguration('dedupe: parallel scoring (workers > 1) starts child processes with proc_open, which this PHP has disabled (disable_functions); run with workers 1 (serial scoring works without it).');
        }
    }

    /**
     * @param list<int>                         $parts   the 0-based partitions to run
     * @param \Closure(int, int): list<string>  $command part, of => argv of the child
     * @param (\Closure(): void)|null           $tick    called about every two seconds while waiting
     *
     * @param int                               $timeout seconds the children may run in all before they are stopped and the run fails (0 = no limit)
     *
     * @throws DedupeRefused a child could not start, did not exit with 0 or ran past the timeout
     */
    public static function run(array $parts, int $of, \Closure $command, ?\Closure $tick = null, int $timeout = 0): void
    {
        self::assertAvailable();
        $deadline = $timeout > 0 ? hrtime(true) + $timeout * 1_000_000_000 : null;
        $null = \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $running = [];
        $failure = null;
        $env = getenv(); // the console's environment is in $_SERVER when a runtime or the dotenv set it
        foreach (['APP_ENV', 'APP_DEBUG'] as $key) {
            if (is_string($_SERVER[$key] ?? null)) {
                $env[$key] = $_SERVER[$key];
            }
        }
        try {
            foreach ($parts as $part) {
                $process = proc_open($command($part, $of), [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => \STDERR], $pipes, null, $env);
                if (!is_resource($process)) {
                    $failure = sprintf('Scoring worker %d of %d could not be started.', $part + 1, $of);
                    break;
                }
                $running[$part] = $process;
            }
            $next = hrtime(true) + 2_000_000_000;
            while ($running !== [] && $failure === null) {
                foreach ($running as $part => $process) {
                    $status = proc_get_status($process);
                    if ($status['running']) {
                        continue;
                    }
                    // proc_get_status reports the exit code of a finished child only once: proc_close then gives -1
                    if ($status['exitcode'] !== 0) {
                        $failure = sprintf('Scoring worker %d of %d failed (exit code %d, its message is above).', $part + 1, $of, $status['exitcode']);
                    }
                    proc_close($process);
                    unset($running[$part]);
                }
                if ($deadline !== null && $running !== [] && $failure === null && hrtime(true) >= $deadline) {
                    $failure = sprintf('Scoring ran past the worker timeout of %d seconds (dedupe.worker_timeout); the workers were stopped.', $timeout);
                }
                if ($tick !== null && hrtime(true) >= $next) {
                    $tick();
                    $next = hrtime(true) + 2_000_000_000;
                }
                if ($running !== [] && $failure === null) {
                    usleep(100_000);
                }
            }
        } finally {
            foreach ($running as $process) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        if ($failure !== null) {
            throw new DedupeRefused($failure . ' Run again with --resume: only the unfinished partitions are scored again.');
        }
    }
}
