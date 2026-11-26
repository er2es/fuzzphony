<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Training;

use Fuzzphony\Core\Exception\InvalidConfiguration;

/**
 * @internal (experimental) The bounds of a training: every sample is capped and seeded, so its time does not grow with the table and the
 * same data with the same seed gives the same weights.
 */
final readonly class TrainOptions
{
    public function __construct(
        /** Rows whose blocking candidates feed EM. */
        public int $sample = 20000,
        /** Random pairs (of sample rows) that estimate u. */
        public int $randomPairs = 200000,
        public int $maxIterations = 100,
        public int $seed = 42,
        /** A profile (or tenant) with fewer rows is refused: its weights would be noise. */
        public int $minRows = 1000,
        /** Rows whose names are counted for the frequent values. */
        public int $frequencySample = 100000,
        /** A value is stored as frequent only when at least this many sampled rows have it (keeps individuals out of the table). */
        public int $frequencyFloor = 50,
        /** The most frequent values stored per field. */
        public int $frequencyTop = 2000,
    ) {
        foreach (['sample' => $sample, 'random pairs' => $randomPairs, 'max iterations' => $maxIterations, 'min rows' => $minRows, 'frequency sample' => $frequencySample, 'frequency top' => $frequencyTop] as $name => $value) {
            if ($value < 1) {
                throw new InvalidConfiguration(sprintf('Linkage training: %s must be at least 1, got %d.', $name, $value));
            }
        }
        if ($frequencyFloor < 2) {
            throw new InvalidConfiguration(sprintf('Linkage training: the frequency floor must be at least 2 (one row is an individual), got %d.', $frequencyFloor));
        }
    }
}
