<?php

declare(strict_types=1);

namespace App\Linkage;

use App\Service\LinkageRuns;

/** The Clusters tab: the chips with counts, the page of clusters, and the members of the open one. */
final readonly class ClusterView
{
    public function __construct(private LinkageRuns $runs) {}

    /**
     * @param array{a: array{clusters: list<array<string, mixed>>}}|null $run the last run with its analysis, or null
     *
     * @return array{filters: array<string, int>, rows: list<array<string, mixed>>, pages: int, page: int}
     */
    public function list(?array $run, string $profile, string $filter, int $page, int $open): array
    {
        if ($run === null) {
            return ['filters' => [], 'rows' => [], 'pages' => 1, 'page' => 1];
        }
        $all = $run['a']['clusters'];
        $filters = ['largest' => count($all), 'guard' => 0, 'wrong' => 0, 'split' => 0];
        foreach ($all as $c) {
            $filters['guard'] += $c['guard'] ? 1 : 0;
            $filters['wrong'] += $c['wrong'] ? 1 : 0;
            $filters['split'] += $c['split'] ? 1 : 0;
        }
        $key = isset($filters[$filter]) ? $filter : 'largest';
        $rows = $key === 'largest' ? $all : array_values(array_filter($all, static fn(array $c): bool => $c[$key]));
        $pages = max(1, (int) ceil(count($rows) / LinkageRuns::PAGE));
        $page = clamp($page, 1, $pages); // PHP 8.6
        $rows = array_slice($rows, ($page - 1) * LinkageRuns::PAGE, LinkageRuns::PAGE);
        foreach ($rows as $i => $c) {
            $rows[$i]['members'] = $c['id'] === $open ? $this->runs->members($profile, $c['id']) : [];
        }

        return ['filters' => $filters, 'rows' => $rows, 'pages' => $pages, 'page' => $page];
    }
}
