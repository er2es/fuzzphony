<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Exception\InvalidQuery;

/**
 * @internal One of N disjoint partitions of a run's candidate pairs, by a hash of the pair's first row id: all pairs of one row a go to
 * one partition (the scoring reads that row's probe once), the ids hash evenly, so the partitions are about equal. Every pair is in
 * exactly one partition, whatever N.
 */
final readonly class ScorePartition
{
    public function __construct(public int $part, public int $of)
    {
        if ($of < 2 || $of > DedupeOptions::MAX_WORKERS || $part < 0 || $part >= $of) {
            throw new InvalidQuery(sprintf('dedupe: score partition %d of %d does not exist.', $part, $of));
        }
    }

    /** "i/N" with i from 1 (the command line form) => the partition. */
    public static function parse(string $spec): self
    {
        if (preg_match('/^([1-9]\d?)\/([1-9]\d?)$/', $spec, $m) !== 1) {
            throw new InvalidQuery('dedupe: --score-part takes i/N, e.g. 2/4.');
        }

        return new self((int) $m[1] - 1, (int) $m[2]);
    }

    public function spec(): string
    {
        return ($this->part + 1) . '/' . $this->of;
    }

    /** The SQL condition on the candidate column `a` (a bare column name or alias.column). */
    public function condition(string $column): string
    {
        return sprintf('(hashtext(CAST(%s AS text)) & 2147483647) %% %d = %d', $column, $this->of, $this->part);
    }
}
