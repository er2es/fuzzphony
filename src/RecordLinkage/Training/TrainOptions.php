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
    /** A frequent value is stored only when at least this many rows share it (k-anonymity, GDPR spec 5.2). */
    public const int MIN_FREQUENCY_FLOOR = 20;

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
        /** The floor of every trained m (Em::MIN_M): a level never seen among the sampled matches must not veto a match over one typo. */
        public float $minM = Em::MIN_M,
        /**
         * A trained lambda above this is reported (train output, stats warnings, doctor): a match share that high among the blocking
         * candidates usually means EM took look-alikes (same name and city, other identifiers) for matches, not that the data has them.
         */
        public float $lambdaWarning = 0.3,
        /**
         * Store frequent values (normalised names shared by at least frequencyFloor rows) with a u multiplier: the one place linkage
         * keeps values (GDPR spec 5.2); false = none stored, the lookup uses the level's average u (`training.frequent_values`).
         */
        public bool $frequentValues = true,
    ) {
        foreach (['sample' => $sample, 'random pairs' => $randomPairs, 'max iterations' => $maxIterations, 'min rows' => $minRows, 'frequency sample' => $frequencySample, 'frequency top' => $frequencyTop] as $name => $value) {
            if ($value < 1) {
                throw new InvalidConfiguration(sprintf('Linkage training: %s must be at least 1, got %d.', $name, $value));
            }
        }
        if (!($minM > 0.0 && $minM < 0.1)) {
            throw new InvalidConfiguration(sprintf('Linkage training: the m floor must be above 0 and below 0.1, got %s.', $minM));
        }
        if (!($lambdaWarning > 0.0 && $lambdaWarning <= 1.0)) {
            throw new InvalidConfiguration(sprintf('Linkage training: the lambda warning must be above 0 and at most 1, got %s.', $lambdaWarning));
        }
        if ($frequencyFloor < self::MIN_FREQUENCY_FLOOR) {
            throw new InvalidConfiguration(sprintf('Linkage training: the frequency floor must be at least %d (a value fewer rows share points at individuals), got %d.', self::MIN_FREQUENCY_FLOOR, $frequencyFloor));
        }
    }
}
