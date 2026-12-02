<?php

declare(strict_types=1);

/*
 * The index and profile definitions of scale-bench.php (the same as lookup-bench.php / dedupe-bench.php use on the generator's tables),
 * plus the trigger-synced copy used by the write-cost step. A dev tool, not shipped (/tools is export-ignore).
 */

use Fuzzphony\Core\Database\PdoConnection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Lookup\LinkageIndexes;

/** @return array{pdo: PDO, connection: PdoConnection, fuzzphony: Fuzzphony, registry: ProfileRegistry, definitions: list<ProfileDefinition>, names: Names} */
function scale_bootstrap(string $dsn, bool $trigram = false, bool $withWrites = false, bool $incremental = false): array
{
    $pdo = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $connection = new PdoConnection($pdo);
    $indexes = [
        IndexDefinition::builder('lk_people')
            ->fromQuery("SELECT id, name, birth_name, mother_name, birth_place, birth_date, regexp_replace(coalesce(tax_id, ''), '[^0-9]', '', 'g') AS tax_id FROM lk_person")
            ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('mother_name', 'C', fuzzy: true)->field('birth_place', 'C', fuzzy: true)
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->language('simple')->sync('manual')->build(),
        IndexDefinition::builder('lk_companies')
            ->fromQuery("SELECT id, name, city, regexp_replace(coalesce(tax_number, ''), '[^0-9]', '', 'g') AS tax_number, upper(regexp_replace(coalesce(reg_number, ''), '[^0-9A-Za-z]', '', 'g')) AS reg_number FROM lk_company")
            ->field('name', 'A', fuzzy: true)->field('city', 'C', fuzzy: true)
            ->filter('tax_number', 'string')->filter('reg_number', 'string')->language('simple')->sync('manual')->build(),
    ];
    if ($withWrites) {
        // a plain-table copy with the trigger sync (the write path of a real install); lk_person_c is the control without any index
        $indexes[] = IndexDefinition::builder('lk_people_w')
            ->fromTable('lk_person_w')
            ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('mother_name', 'C', fuzzy: true)->field('birth_place', 'C', fuzzy: true)
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->language('simple')->sync('trigger')->build();
    }
    $dedupe = ['max_cluster_size' => 50, 'veto' => 0.5, 'block_cap' => 500];
    $thresholds = ['match' => 0.95, 'review' => 0.5];
    $profiles = [
        'person' => [
            'index' => 'lk_people', 'locales' => ['hu', 'en'],
            'compare' => [
                'name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'], 'mother_name' => 'person_name',
                'birth_date' => 'date', 'birth_place' => 'place', 'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id'],
            ],
            'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
            'thresholds' => $thresholds, 'dedupe' => $dedupe, 'trigram_index' => $trigram,
        ],
        'company' => [
            'index' => 'lk_companies', 'locales' => ['hu', 'en'],
            'compare' => ['name' => 'company_name', 'tax_number' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_number'], 'reg_number' => ['comparator' => 'identifier', 'scheme' => 'hu.company_reg'], 'city' => 'place'],
            'block' => ['tax_number', 'reg_number', 'name'],
            'thresholds' => $thresholds, 'dedupe' => $dedupe, 'trigram_index' => $trigram,
        ],
    ];
    if ($incremental) { // incremental-bench.php: the person profile with incremental linkage, and a plain copy as the batch reference
        $profiles['person_inc'] = $profiles['person'];
        $profiles['person_inc']['dedupe'] = $dedupe + ['incremental' => ['max_backlog' => 0, 'slice' => 600, 'batch' => 20]];
        $profiles['person_ref'] = $profiles['person'];
    }
    $definitions = array_values(array_map(static fn(string $name, array $config): ProfileDefinition => ProfileLoader::fromArray($name, $config), array_keys($profiles), $profiles));
    $fuzzphony = new Fuzzphony(new PostgresEngine($connection, indexRequirements: new LinkageIndexes(static fn(): array => $definitions)), new IndexRegistry($indexes));
    $registry = new ProfileRegistry($fuzzphony->registry());
    foreach ($definitions as $definition) {
        $registry->register($definition, 'scale-bench');
    }

    return ['pdo' => $pdo, 'connection' => $connection, 'fuzzphony' => $fuzzphony, 'registry' => $registry, 'definitions' => $definitions, 'names' => new Names()];
}
