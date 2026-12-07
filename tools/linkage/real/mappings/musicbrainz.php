<?php

declare(strict_types=1);

/** MusicBrainz 200K (Leipzig DB group): real track records from five sources with real duplicate noise. Not person or company data: a generality and scale row. */
return [
    'title' => 'MusicBrainz 200K (5 sources, tracks)',
    'attribution' => 'MusicBrainz 200K, Database Group Prof. Rahm, Leipzig University (https://dbs.uni-leipzig.de/research/projects/benchmark-datasets-for-entity-resolution), CC BY 4.0; Saeedi, Peukert, Rahm: Comparative Evaluation of Distributed Clustering Schemes for Multi-source Entity Resolution, ADBIS 2017.',
    'truth' => 'cluster id `CID` of the benchmark',
    'synthetic' => 'real records and real duplicate noise from five sources (not person or company data)',
    'default_rows' => 0,
    'archive' => ['url' => 'https://dbs.uni-leipzig.de/files/datasets/saeedi/musicbrainz-200-A01.csv.dapo', 'sha256' => '5b6811e75530438e511e4b6f64213e6f99987551d3f32d4ce9f1333d7ebf76e2', 'file' => 'musicbrainz-200-A01.csv.dapo'],
    'columns' => ['number', 'title', 'length', 'artist', 'album', 'year', 'language'],
    'rows' => static function (string $extract, string $archive): iterable {
        $handle = fopen($archive, 'rb');
        if ($handle === false) {
            throw new RuntimeException('cannot read ' . $archive);
        }
        fgetcsv($handle, null, ',', '"', '');
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if (count($row) >= 12) { // TID,CID,CTID,SourceID,id,number,title,length,artist,album,year,language
                yield [(string) $row[1], (int) $row[3], $row[5], $row[6], $row[7], $row[8], $row[9], $row[10], $row[11]];
            }
        }
        fclose($handle);
    },
    'plain_file' => true,
    'index' => [
        'query' => 'SELECT id, title, artist, album, number, length, year, language FROM rb_data',
        'fields' => ['title' => ['A', true], 'artist' => ['B', true], 'album' => ['C', true]],
        'filters' => ['number' => 'string', 'length' => 'string', 'year' => 'string', 'language' => 'string'],
    ],
    'profile' => [
        'locales' => ['en'],
        'compare' => ['title' => 'string', 'artist' => 'string', 'album' => 'string', 'year' => 'exact', 'language' => 'exact', 'number' => 'exact', 'length' => 'string'],
        'block' => ['title', 'artist'],
    ],
];
