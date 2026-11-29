<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

/**
 * @internal The outcome of one comparator on one pair of values: the agreement level, a raw similarity when there is one, a translatable
 * note key, and the agreed value's frequency term (e.g. `f:nagy`) when the level is an agreement whose strength depends on how common
 * that value is (term-frequency adjustment, Model::$freq). The term never leaves the scoring: explanations do not carry it.
 * `$distance` is a comparator's raw distance where a profile rule can read it (a date: the years between the two, Scoring\RuleSet); like
 * the term it never reaches an explanation.
 */
final readonly class Comparison
{
    public const string MISSING = 'missing';

    public function __construct(
        public string $level,
        public ?float $similarity = null,
        public ?string $note = null,
        public ?string $term = null,
        public ?float $distance = null,
    ) {}

    public static function missing(?string $note = null): self
    {
        return new self(self::MISSING, null, $note);
    }

    public function isMissing(): bool
    {
        return $this->level === self::MISSING;
    }
}
