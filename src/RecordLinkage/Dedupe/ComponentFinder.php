<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

/** @internal Union-find over the ranks 0..n-1: the smaller root always wins, so the components are the same whatever the order of the unions. */
final class ComponentFinder
{
    /** @var array<int, int> */
    private array $parent;

    public function __construct(int $count)
    {
        $this->parent = range(0, max(0, $count - 1));
    }

    public function find(int $x): int
    {
        while ($this->parent[$x] !== $x) {
            $this->parent[$x] = $this->parent[$this->parent[$x]];
            $x = $this->parent[$x];
        }

        return $x;
    }

    public function union(int $x, int $y): void
    {
        [$x, $y] = [$this->find($x), $this->find($y)];
        if ($x !== $y) {
            $this->parent[max($x, $y)] = min($x, $y);
        }
    }
}
