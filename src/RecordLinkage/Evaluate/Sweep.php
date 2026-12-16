<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Evaluate;

/**
 * @internal (experimental) Streaming confusion counts over a fixed set of probability thresholds: a pair is counted once (in the bucket
 * between two thresholds), so the memory is O(thresholds) however many pairs are scored, and every measure at every threshold is exact.
 */
final class Sweep
{
    /** @var list<float> ascending, distinct */
    private readonly array $thresholds;
    /** @var array<int, int> labelled-same pairs per bucket: bucket i holds p with thresholds[i-1] <= p < thresholds[i] (bucket 0: below the first) */
    private array $same;
    /** @var array<int, int> */
    private array $different;
    private int $totalSame = 0;
    private int $totalDifferent = 0;

    /** @param list<float> $thresholds */
    public function __construct(array $thresholds)
    {
        $unique = array_values(array_unique($thresholds));
        sort($unique);
        $this->thresholds = $unique;
        $this->same = $this->different = array_values(array_fill(0, count($unique) + 1, 0));
    }

    public function add(float $probability, bool $same): void
    {
        $bucket = 0;
        foreach ($this->thresholds as $threshold) {
            if ($probability < $threshold) {
                break;
            }
            ++$bucket;
        }
        if ($same) {
            ++$this->same[$bucket];
            ++$this->totalSame;
        } else {
            ++$this->different[$bucket];
            ++$this->totalDifferent;
        }
    }

    public function totalSame(): int
    {
        return $this->totalSame;
    }

    public function totalDifferent(): int
    {
        return $this->totalDifferent;
    }

    /** @return list<float> */
    public function thresholds(): array
    {
        return $this->thresholds;
    }

    /** @throws \Fuzzphony\Core\Exception\InvalidArgument a threshold the sweep was not built with */
    public function at(float $threshold): Confusion
    {
        $i = array_search($threshold, $this->thresholds, true);
        if ($i === false) {
            throw new \Fuzzphony\Core\Exception\InvalidArgument('The sweep has no such threshold.');
        }
        $tp = array_sum(array_slice($this->same, $i + 1));
        $fp = array_sum(array_slice($this->different, $i + 1));

        return new Confusion($threshold, $tp, $fp, $this->totalSame - $tp, $this->totalDifferent - $fp);
    }

    /** @return list<Confusion> ascending by threshold */
    public function rows(): array
    {
        return array_map($this->at(...), $this->thresholds);
    }

    /**
     * The pairs with review <= p < match, and how many of them are labelled same.
     *
     * @return array{size: int, same: int, different: int}
     */
    public function band(float $review, float $match): array
    {
        $low = $this->at($review);
        $high = $this->at($match);
        $same = $low->tp - $high->tp;
        $different = $low->fp - $high->fp;

        return ['size' => $same + $different, 'same' => $same, 'different' => $different];
    }

    /** The threshold with the best F1 (the highest one on a tie: the more cautious), null when no threshold has a defined F1. */
    public function best(): ?Confusion
    {
        $best = null;
        foreach ($this->rows() as $row) {
            $f1 = $row->f1();
            if ($f1 !== null && ($best === null || $f1 >= ($best->f1() ?? -1.0))) {
                $best = $row;
            }
        }

        return $best;
    }
}
