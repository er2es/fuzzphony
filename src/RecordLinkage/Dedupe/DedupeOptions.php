<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;

/**
 * @internal (experimental) The options of a dedupe run: rows per key batch and pairs per scoring batch (each batch commits with the
 * cursor), continue (`resume`) or discard (`restart`) an unfinished run, `dryRun` (everything but the swap: the live clusters stay) and
 * `workers` (the score phase in that many child processes, the same output; needs `workerCommand`, which gives the argv of the child
 * for a partition: the console command passes one, the PHP API has none and stays serial, so workers > 1 without it is refused).
 */
final readonly class DedupeOptions
{
    /** The most workers one run takes (each is a PHP process and a database connection). */
    public const int MAX_WORKERS = 64;

    /**
     * @param (\Closure(int, int): list<string>)|null $workerCommand part (0-based), of => the argv that scores that partition of the run
     */
    public function __construct(
        public int $batch = 20000,
        public bool $resume = false,
        public bool $restart = false,
        public bool $dryRun = false,
        public int $workers = 1,
        public ?\Closure $workerCommand = null,
        /** seconds a score child may run before the run fails (0 = no limit) */
        public int $workerTimeout = 0,
    ) {
        if ($batch < 1) {
            throw new InvalidQuery('dedupe: the batch size must be at least 1.');
        }
        if ($resume && $restart) {
            throw new InvalidQuery('dedupe: --resume and --restart exclude each other.');
        }
        if ($workers < 1 || $workers > self::MAX_WORKERS) {
            throw new InvalidQuery(sprintf('dedupe: workers must be between 1 and %d.', self::MAX_WORKERS));
        }
        if ($workerTimeout < 0) {
            throw new InvalidQuery('dedupe: the worker timeout must be 0 (no limit) or a number of seconds.');
        }
        if ($workers > 1 && $workerCommand !== null) {
            ScoreWorkers::assertAvailable();
        }
        if ($workers > 1 && $workerCommand === null) {
            throw new InvalidConfiguration('dedupe: workers > 1 needs child processes to score in, which only the fuzzphony:linkage:dedupe command starts; the PHP API runs the score phase serially (leave workers at 1).');
        }
    }
}
