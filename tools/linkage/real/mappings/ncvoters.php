<?php

declare(strict_types=1);

/** North Carolina Voters 5M (Leipzig DB group): real NC voter names and places, duplicates generated synthetically (GeCo). */
return [
    'title' => 'NC Voters (5 sources, subsampled by whole clusters)',
    'attribution' => 'North Carolina Voters 5M, Database Group Prof. Rahm, Leipzig University (https://dbs.uni-leipzig.de/research/projects/benchmark-datasets-for-entity-resolution), CC BY 4.0; Saeedi, Peukert, Rahm: Comparative Evaluation of Distributed Clustering Schemes for Multi-source Entity Resolution, ADBIS 2017.',
    'truth' => 'cluster id `recid` of the benchmark (entities with the same recid are the same person)',
    'synthetic' => 'real voter-registry names and places, synthetic duplicates (generated corruption)',
    'default_rows' => 100000,
    'archive' => ['url' => 'https://dbs.uni-leipzig.de/files/datasets/saeedi/5Party-ocp20.tar.gz', 'sha256' => '4cecc0ddba08793befbc448696268bcf8a26e22e7fd7ff20a3cba327d9e1fd6c', 'file' => '5Party-ocp20.tar.gz'],
    'columns' => ['givenname', 'surname', 'suburb', 'postcode'],
    'rows' => static function (string $extract): iterable {
        $files = glob($extract . '/*/*.csv') ?: [];
        sort($files);
        foreach ($files as $source => $file) {
            $handle = fopen($file, 'rb');
            if ($handle === false) {
                throw new RuntimeException('cannot read ' . $file);
            }
            fgetcsv($handle, null, ',', '"', '');
            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                if (count($row) >= 5) {
                    yield [(string) $row[0], $source + 1, $row[1], $row[2], $row[3], $row[4]];
                }
            }
            fclose($handle);
        }
    },
    'index' => [
        'query' => "SELECT id, btrim(coalesce(givenname, '') || ' ' || coalesce(surname, '')) AS name, suburb, postcode FROM rb_data",
        'fields' => ['name' => ['A', true], 'suburb' => ['C', true]],
        'filters' => ['postcode' => 'string'],
    ],
    'profile' => [
        'locales' => ['en'],
        'compare' => ['name' => 'person_name', 'suburb' => 'place', 'postcode' => 'identifier'],
        'block' => ['postcode', 'name'],
    ],
];
