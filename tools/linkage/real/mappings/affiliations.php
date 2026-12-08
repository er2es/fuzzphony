<?php

declare(strict_types=1);

/** Affiliations (Leipzig DB group): 2,260 real organisation/affiliation strings in 330 clusters. The closest public thing to company-name matching. */
return [
    'title' => 'Affiliations (organisation strings)',
    'attribution' => 'Affiliation strings, Database Group Prof. Rahm, Leipzig University (https://dbs.uni-leipzig.de/research/projects/benchmark-datasets-for-entity-resolution), CC BY 4.0.',
    'truth' => 'cluster of the benchmark mapping file (connected components of the match pairs)',
    'synthetic' => 'real strings with real variation (nothing synthetic); tiny: 330 clusters, wide error bars',
    'default_rows' => 0,
    'archive' => ['url' => 'https://dbs.uni-leipzig.de/files/datasets/affiliationstrings.zip', 'sha256' => 'cc611eb36dc276967dd1b832859f9f1adc6a725d1b0924ad6ae24b3b17f73219', 'file' => 'affiliationstrings.zip'],
    'columns' => ['affiliation'],
    'rows' => static function (string $extract): iterable {
        $parent = [];
        $find = static function (string $x) use (&$parent): string {
            while (($parent[$x] ?? $x) !== $x) {
                $parent[$x] = $parent[$parent[$x]] ?? $parent[$x];
                $x = $parent[$x];
            }

            return $x;
        };
        $map = fopen($extract . '/affiliationstrings_mapping.csv', 'rb');
        $ids = fopen($extract . '/affiliationstrings_ids.csv', 'rb');
        if ($map === false || $ids === false) {
            throw new RuntimeException('cannot read the affiliation files in ' . $extract);
        }
        fgetcsv($ids, null, ',', '"', '');
        $strings = [];
        while (($row = fgetcsv($ids, null, ',', '"', '')) !== false) {
            $strings[(string) $row[0]] = (string) ($row[1] ?? '');
            $parent[(string) $row[0]] ??= (string) $row[0];
        }
        while (($row = fgetcsv($map, null, ',', '"', '')) !== false) {
            if (isset($parent[(string) $row[0]], $parent[(string) ($row[1] ?? '')])) {
                $a = $find((string) $row[0]);
                $b = $find((string) $row[1]);
                if ($a !== $b) {
                    $parent[max($a, $b)] = min($a, $b);
                }
            }
        }
        fclose($map);
        fclose($ids);
        foreach ($strings as $id => $text) {
            yield [$find((string) $id), 1, $text];
        }
    },
    // one text column cannot be evidence twice: the organisation is the first comma segment, the place is the rest (a mapping choice, not an engine change)
    'index' => [
        'query' => "SELECT id, btrim(split_part(btrim(affiliation, ', '), ',', 1)) AS org, btrim(substr(btrim(affiliation, ', '), length(split_part(btrim(affiliation, ', '), ',', 1)) + 2)) AS place FROM rb_data",
        'fields' => ['org' => ['A', true], 'place' => ['C', true]],
        'filters' => [],
    ],
    'profile' => [
        'locales' => ['en'],
        'compare' => ['org' => 'company_name', 'place' => 'place'],
        'block' => ['org'],
    ],
];
