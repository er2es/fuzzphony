<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Evaluate;

/**
 * @internal (experimental) The result of Evaluator: counts, the confusion at the profile's thresholds (and at hypothetical ones), the sweep, the
 * worst errors. Deterministic: the same file and data give the same JSON (only `took_ms` differs).
 *
 * @phpstan-type Skipped array{malformed: int, same_key: int, unavailable: int, tenant_mismatch: int}
 * @phpstan-type Error array{a: string, b: string, probability: float, bits: float, similarity: float, fields: list<array{name: string, level: string, bits: float}>}
 * @phpstan-type At array{match: array<string, mixed>, review: array<string, mixed>, band: array{size: int, same: int, different: int}}
 */
final readonly class EvaluationReport implements \JsonSerializable
{
    /**
     * @param array{lines: int, labelled_same: int, labelled_different: int, scored: int, scored_same: int, scored_different: int, skipped: Skipped} $counts
     * @param list<int>                                                                                                                                  $malformedLines the first malformed line numbers
     * @param array{match: float, review: float}                                                                                                         $thresholds     the profile's
     * @param At                                                                                                                                         $current
     * @param array{match: float, review: float}|null                                                                                                    $whatIfThresholds
     * @param At|null                                                                                                                                    $whatIf
     * @param list<Confusion>                                                                                                                            $sweep
     * @param list<Error>                                                                                                                                $falsePositives
     * @param list<Error>                                                                                                                                $falseNegatives
     */
    public function __construct(
        public string $profile,
        public int $weightsVersion,
        public array $counts,
        public array $malformedLines,
        public array $thresholds,
        public array $current,
        public ?array $whatIfThresholds,
        public ?array $whatIf,
        public array $sweep,
        public ?float $bestThreshold,
        public array $falsePositives,
        public array $falseNegatives,
        public float $tookMs,
    ) {}

    public function scored(): int
    {
        return $this->counts['scored'];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'profile' => $this->profile,
            'weights_version' => $this->weightsVersion,
            'counts' => $this->counts,
            'malformed_lines' => $this->malformedLines,
            'thresholds' => $this->thresholds,
            'at_thresholds' => $this->current,
            'what_if' => $this->whatIf === null ? null : ['thresholds' => $this->whatIfThresholds] + $this->whatIf,
            'sweep' => array_map(static fn(Confusion $c): array => $c->toArray(), $this->sweep),
            'best_f1_threshold' => $this->bestThreshold,
            'false_positives' => $this->falsePositives,
            'false_negatives' => $this->falseNegatives,
            'took_ms' => $this->tookMs,
        ];
    }

    /** @return array<string, mixed> */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
