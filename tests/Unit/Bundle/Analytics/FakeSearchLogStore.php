<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\Analytics;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Tests\Unit\UnusedEngine;

/** @internal Records the batches it is asked to write; can be told to fail. */
final class FakeSearchLogStore extends UnusedEngine
{
    /** @var list<list<\Fuzzphony\Core\Analytics\SearchRecord>> */
    public array $batches = [];

    public function __construct(public bool $fail = false) {}

    #[\Override]
    public function writeSearchLog(array $records): int
    {
        if ($this->fail) {
            throw new \RuntimeException('disk full');
        }
        $this->batches[] = $records;

        return count($records);
    }

    #[\Override]
    public function forgetSearchLog(?string $user, ?string $ip, ?string $query, bool $dryRun): int
    {
        return 0;
    }

    #[\Override]
    public function purgeSearchLog(\DateTimeInterface $before, bool $dryRun = false): int
    {
        return 0;
    }

    #[\Override]
    public function topQueries(IndexDefinition $index, \DateTimeInterface $from, ?\DateTimeInterface $to, int $limit, int|string|null $tenant, bool $allTenants): array
    {
        return [];
    }

    #[\Override]
    public function zeroResultQueries(IndexDefinition $index, \DateTimeInterface $from, ?\DateTimeInterface $to, int $limit, int|string|null $tenant, bool $allTenants): array
    {
        return [];
    }
}
