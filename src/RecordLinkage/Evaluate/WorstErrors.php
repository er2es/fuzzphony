<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Evaluate;

use Fuzzphony\RecordLinkage\Scoring\Score;

/**
 * @internal (experimental) The N worst errors of one kind, kept while streaming: the false positives with the highest probability, the false
 * negatives with the lowest, ties by bits, then by the keys (deterministic).
 *
 * @phpstan-import-type Error from EvaluationReport
 */
final class WorstErrors
{
    /** @var list<Error> */
    private array $items = [];

    public function __construct(private readonly int $limit, private readonly bool $highest) {}

    public function offer(string $a, string $b, Score $score, float $similarity, PairScorer $scorer): void
    {
        if ($this->limit === 0) {
            return;
        }
        $this->items[] = ['a' => $a, 'b' => $b, 'probability' => round($score->probability, 6), 'bits' => round($score->weight, 4), 'similarity' => round($similarity, 4), 'fields' => $scorer->explain($score)];
        if (count($this->items) >= 2 * $this->limit + 16) {
            $this->trim();
        }
    }

    /** @return list<Error> */
    public function all(): array
    {
        $this->trim();

        return $this->items;
    }

    private function trim(): void
    {
        $sign = $this->highest ? -1 : 1;
        usort($this->items, static fn(array $x, array $y): int => [$sign * $x['probability'], $sign * $x['bits'], $x['a'], $x['b']] <=> [$sign * $y['probability'], $sign * $y['bits'], $y['a'], $y['b']]);
        $this->items = array_slice($this->items, 0, $this->limit);
    }
}
