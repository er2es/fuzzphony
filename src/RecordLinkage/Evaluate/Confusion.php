<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Evaluate;

/**
 * @internal (experimental) The confusion counts of the pairs at one probability threshold (a pair is predicted "same" at probability >= threshold),
 * with the measures. An undefined measure (no predicted or no true positives) is null, never 0 or NaN.
 */
final readonly class Confusion
{
    public function __construct(
        public float $threshold,
        public int $tp,
        public int $fp,
        public int $fn,
        public int $tn,
    ) {}

    public function precision(): ?float
    {
        return $this->tp + $this->fp === 0 ? null : $this->tp / ($this->tp + $this->fp);
    }

    public function recall(): ?float
    {
        return $this->tp + $this->fn === 0 ? null : $this->tp / ($this->tp + $this->fn);
    }

    public function f1(): ?float
    {
        $p = $this->precision();
        $r = $this->recall();
        if ($p === null || $r === null) {
            return null;
        }

        return $p + $r === 0.0 ? 0.0 : 2 * $p * $r / ($p + $r);
    }

    /** @return array{threshold: float, tp: int, fp: int, fn: int, tn: int, precision: float|null, recall: float|null, f1: float|null} */
    public function toArray(): array
    {
        $round = static fn(?float $v): ?float => $v === null ? null : round($v, 6);

        return ['threshold' => $this->threshold, 'tp' => $this->tp, 'fp' => $this->fp, 'fn' => $this->fn, 'tn' => $this->tn, 'precision' => $round($this->precision()), 'recall' => $round($this->recall()), 'f1' => $round($this->f1())];
    }
}
