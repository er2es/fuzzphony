<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Training\TrainingResult;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Fuzzphony\Tests\Integration\PostgresTestCase;

/**
 * 1 200 people in two tenants and a weights store, for the train and weights command mutation tests (the shape of the weights storage test).
 * The weights table is emptied before every test.
 */
trait MutationWeightsWorld
{
    private const array PERSON = [
        'index' => 'lkmw_people', 'locales' => ['hu'],
        'compare' => ['name' => 'person_name', 'birth_date' => 'date', 'tax_id' => 'identifier'],
        'block' => ['tax_id', 'name'],
    ];

    private static Connection $connection;
    private static Fuzzphony $fuzzphony;
    private static ProfileRegistry $profiles;
    private static Names $names;
    private static WeightsStore $store;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$connection = PostgresTestCase::connect();
        self::$names = new Names();
        self::dropAll();
        self::$connection->execute(<<<'SQL'
            CREATE TABLE fz_lkmw_person AS
            SELECT i AS id, CASE WHEN i <= 1100 THEN 'a' ELSE 'b' END AS tenant,
                   CASE WHEN i <= 60 THEN 'Nagy ' WHEN i <= 109 THEN 'Bodrogközy ' ELSE (ARRAY['Kovács','Szabó','Tóth','Varga','Kiss','Molnár','Farkas','Balogh','Papp','Takács','Juhász','Lakatos','Mészáros','Oláh','Simon','Rácz','Fekete','Szilágyi','Török','Fehér'])[1 + k % 20] || ' ' END
                     || (ARRAY['János','István','Éva','Mária','Péter','Anna','László','Katalin','Zoltán','Ilona','Gábor','Erzsébet','Tamás','Judit','Attila','Zsuzsanna','Ferenc','Ágnes','Sándor','Andrea'])[1 + (k / 20) % 20] AS name,
                   date '1940-01-01' + k * 13 AS birth_date,
                   'T' || lpad(k::text, 7, '0') AS tax_id,
                   'U' || i AS uid
            FROM (SELECT i, CASE WHEN i > 700 AND i <= 890 THEN i - 600 ELSE i END AS k FROM generate_series(1, 1200) i) s
            SQL);
        $source = 'SELECT id, tenant, name, birth_date, tax_id, uid FROM fz_lkmw_person';
        $people = IndexDefinition::builder('lkmw_people')->fromQuery($source)->field('name', 'A', fuzzy: true)
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('uid', 'string')->language('simple')->sync('manual')->build();
        $tenants = IndexDefinition::builder('lkmw_tenants')->fromQuery($source)->field('name', 'A', fuzzy: true)
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('tenant', 'string')->tenant('tenant')->language('simple')->sync('manual')->build();
        // tenant a has only 100 rows (too few to train), tenant b the other 1 100
        $source2 = "SELECT id, CASE WHEN id <= 100 THEN 'a' ELSE 'b' END AS tenant, name, birth_date, tax_id, uid FROM fz_lkmw_person";
        $tenants2 = IndexDefinition::builder('lkmw_tenants2')->fromQuery($source2)->field('name', 'A', fuzzy: true)
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('tenant', 'string')->tenant('tenant')->language('simple')->sync('manual')->build();
        self::$fuzzphony = Fuzzphony::postgres(self::$connection, [$people, $tenants, $tenants2]);
        self::$fuzzphony->schema()->apply(self::$connection);
        self::$fuzzphony->reindex('lkmw_people');
        self::$fuzzphony->reindex('lkmw_tenants');
        self::$fuzzphony->reindex('lkmw_tenants2');
        self::$profiles = new ProfileRegistry(self::$fuzzphony->registry());
        self::$profiles->register(ProfileLoader::fromArray('person', self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('tenants', ['index' => 'lkmw_tenants'] + self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('tenants2', ['index' => 'lkmw_tenants2'] + self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('ids', ['compare' => ['birth_date' => 'date', 'tax_id' => 'identifier'], 'block' => ['tax_id']] + self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('unique', ['compare' => ['name' => 'person_name', 'uid' => 'exact'], 'block' => ['uid']] + self::PERSON), 'test');
        self::$store = new WeightsStore(self::$connection, self::$names);
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::dropAll();
    }

    #[\Override]
    protected function setUp(): void
    {
        self::$connection->execute(sprintf('DROP TABLE IF EXISTS %s', self::$names->linkageWeights()));
        WeightsStore::schema(self::$names)->apply(self::$connection);
    }

    private static function dropAll(): void
    {
        self::$connection->execute('DROP TABLE IF EXISTS fz_lkmw_person CASCADE');
        self::$connection->execute(sprintf('DROP TABLE IF EXISTS %s', self::$names->linkageWeights()));
        self::$connection->execute('DROP TABLE IF EXISTS fuzzphony_lkmw_people, fuzzphony_lkmw_people__vocab, fuzzphony_lkmw_people__next, fuzzphony_lkmw_people__changes, fuzzphony_lkmw_tenants, fuzzphony_lkmw_tenants__vocab, fuzzphony_lkmw_tenants__next, fuzzphony_lkmw_tenants__changes, fuzzphony_lkmw_tenants2, fuzzphony_lkmw_tenants2__vocab, fuzzphony_lkmw_tenants2__next, fuzzphony_lkmw_tenants2__changes CASCADE');
    }

    private static function trainer(): Trainer
    {
        return new Trainer(self::$fuzzphony, self::$connection, self::$profiles);
    }

    /**
     * @param array<string, string> $fallbacks
     * @param list<string>          $warnings
     * @param array<string, array{pairs: int, lambda: float, iterations: int, converged: bool, free: list<string>}> $passes
     */
    private static function trained(string $profile = 'person', string $tenant = '', float $lambda = 0.1, bool $converged = true, array $fallbacks = [], array $warnings = [], ?array $passes = null): TrainingResult
    {
        $definition = self::$profiles->get($profile);
        $comparators = ComparatorFactory::build($definition, PackLoader::load($definition->locales));
        $stats = ['rows' => 1200, 'sample' => 100, 'random_pairs' => 100, 'union_pairs' => 10, 'passes' => $passes ?? ['name' => ['pairs' => 10, 'lambda' => $lambda, 'iterations' => 3, 'converged' => $converged, 'free' => []]], 'lambda_iterations' => 2, 'converged' => $converged, 'fallbacks' => $fallbacks, 'capped' => [], 'frequent_values' => [], 'warnings' => $warnings];

        return new TrainingResult($profile, $definition->index, $tenant, Model::fromPriors($comparators, $lambda), Weights::hashes($definition, $comparators), 1200, 42, $stats);
    }

    /** @return list<array{int, bool}> version, active */
    private static function rows(string $profile = 'person'): array
    {
        return array_map(static fn(array $r): array => [Coerce::int($r['version']), $r['active'] === true], self::$connection->fetchAll(sprintf('SELECT version, active FROM %s WHERE profile = :p ORDER BY version', self::$names->linkageWeights()), ['p' => $profile]));
    }
}
