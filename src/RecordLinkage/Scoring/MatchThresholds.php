<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Scoring;

use Fuzzphony\Core\Exception\InvalidDefinition;

/** @experimental Public, but without a BC promise until declared stable. Verdict cut-offs on the match probability: 0 < review <= match < 1. */
final readonly class MatchThresholds
{
    /** The default match cut-off (0.99 since 1.1.4; 0.95 before): the best F1 on the measured sets, see docs/linkage-accuracy.md. */
    public const float DEFAULT_MATCH = 0.99;

    public function __construct(
        public float $match = self::DEFAULT_MATCH,
        public float $review = 0.50,
    ) {
        if (!($review > 0.0 && $review <= $match && $match < 1.0)) {
            throw new InvalidDefinition('thresholds', ['thresholds need 0 < review <= match < 1']);
        }
    }

    public function verdict(float $probability): Verdict
    {
        return match (true) {
            $probability >= $this->match => Verdict::Match,
            $probability >= $this->review => Verdict::Review,
            default => Verdict::NonMatch,
        };
    }
}
