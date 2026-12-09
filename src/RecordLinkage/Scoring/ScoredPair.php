<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Scoring;

use Fuzzphony\RecordLinkage\Compare\Comparison;

/** @internal One scored pair (after the rules) and everything derived from it: the verdict, the similarity, the compared count, the lines, the stored levels. */
final readonly class ScoredPair
{
    public function __construct(
        public Score $score,
        private ?Score $self,
        private Scorer $scorer,
    ) {}

    /** The only probability-to-verdict mapping. */
    public function verdict(MatchThresholds $thresholds): Verdict
    {
        return $thresholds->verdict($this->score->probability);
    }

    public function similarity(): float
    {
        return $this->scorer->similarity($this->score, $this->self());
    }

    public function compared(): int
    {
        return $this->scorer->compared($this->score, $this->self());
    }

    public function probeCompared(): int
    {
        return $this->scorer->compared($this->self(), $this->self());
    }

    /**
     * @param list<string> $visible
     *
     * @return list<FieldComparison> the visible fields' lines and the rules' (a rule reads visible comparisons only)
     */
    public function lines(array $visible): array
    {
        return array_values(array_filter($this->score->fields, static fn(FieldComparison $f): bool => in_array($f->name, $visible, true) || str_starts_with($f->name, 'rule:')));
    }

    /**
     * @param list<string> $fields the compared fields in profile order
     *
     * @return array{list<int>, int} the level codes in $fields order, and how many of them are present
     */
    public function levels(LevelCodec $codec, array $fields): array
    {
        $byField = [];
        foreach ($this->score->fields as $f) {
            $byField[$f->name] = $f->level;
        }
        $levels = [];
        $present = 0;
        foreach ($fields as $field) {
            $level = $byField[$field] ?? Comparison::MISSING;
            $levels[] = $codec->encode($field, $level);
            $present += $level === Comparison::MISSING ? 0 : 1;
        }

        return [$levels, $present];
    }

    private function self(): Score
    {
        return $this->self ?? throw new \LogicException('A pair scored without the probe own score has no similarity.');
    }
}
