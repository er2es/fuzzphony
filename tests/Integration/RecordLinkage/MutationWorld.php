<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Core\Analytics\SearchLog;
use Fuzzphony\Core\Analytics\SearchRecord;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Observability\NullMetricsCollector;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Search\Access;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Search\SearchGate;
use Fuzzphony\Core\Search\SearchGuard;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Privacy\LinkagePrivacy;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Weights\PostgresWeights;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Fuzzphony\Tests\Integration\PostgresTestCase;

/**
 * A small tenant-scoped linkage world for the command mutation tests (the same shape as the active learning test): nine people in two tenants,
 * profile `mup` with dedupe, trained priors (version 3, active) per tenant and a finished dedupe run. The using class is a TestCase.
 */
trait MutationWorld
{
    /** @var list<string>|null the index fields the guard lets the viewer see (null = every one) */
    public static ?array $access = null;
    /** @var list<SearchRecord> */
    public static array $records = [];
    /** @var list<Actor> every actor the guard was asked about */
    public static array $actors = [];

    private static function fuzzphony(): Fuzzphony
    {
        $guard = new class (static fn(): ?array => self::$access, static function (Actor $actor): void {
            self::$actors[] = $actor;
        }) implements SearchGuard {
            /**
             * @param \Closure(): (list<string>|null) $access
             * @param \Closure(Actor): void $seen
             */
            public function __construct(private readonly \Closure $access, private readonly \Closure $seen) {}

            #[\Override]
            public function check(IndexDefinition $index, Actor $actor, bool $charge = true): Access
            {
                ($this->seen)($actor);
                $fields = ($this->access)();

                return $fields === null ? Access::all() : Access::only($fields);
            }
        };
        $log = new class (static function (SearchRecord $r): void {
            self::$records[] = $r;
        }) implements SearchLog {
            /** @param \Closure(SearchRecord): void $sink */
            public function __construct(private readonly \Closure $sink) {}

            #[\Override]
            public function record(SearchRecord $record): void
            {
                ($this->sink)($record);
            }
        };

        return new Fuzzphony(new PostgresEngine(self::db()), new IndexRegistry([self::index()]), new SearchGate(new NullMetricsCollector(), null, $log, guards: [$guard]));
    }
    private const array PROFILE = [
        'index' => 'lkmu_people', 'locales' => ['hu', 'en'],
        'compare' => [
            'name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'],
            'birth_place' => 'place', 'birth_date' => 'date', 'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id'],
        ],
        'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
        'thresholds' => ['match' => 0.9, 'review' => 0.3],
        'dedupe' => true,
    ];
    /** the same, with golden records and incremental linkage: its dedupe schema has the override, membership and ledger tables */
    private const array FULL = ['dedupe' => ['golden' => true, 'incremental' => true]] + self::PROFILE;

    private static Connection $connection;
    private static Names $names;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$connection = PostgresTestCase::connect();
        self::$names = new Names();
        self::dropAll();
        self::$connection->execute('CREATE TABLE fz_lkmu_person (id bigint PRIMARY KEY, tenant text NOT NULL, name text, birth_name text, birth_place text, birth_date date, tax_id text)');
        $rows = [
            [1, 'a', 'Kovács János', '', 'Budapest', '1975-03-12', '8123456786'],
            [2, 'a', 'Kovacs Janos', '', 'Budapest', '1975-03-12', '8123456786'],
            [3, 'a', 'Kovácsné Nagy Éva', 'Nagy Éva', 'Debrecen', '1980-05-06', ''],
            [4, 'a', 'Nagy Éva', 'Nagy Éva', 'Debrecen', '1980-06-05', ''],
            [5, 'a', 'Szabó István', '', 'Szeged', '1990-01-01', ''],
            [6, 'a', 'Szabo Pista', '', 'Szeged', '1990-01-01', ''],
            [7, 'a', 'Szabó István', '', 'Szeged', '1990-01-02', ''],
            [1001, 'b', 'Kovács János', '', 'Budapest', '1975-03-12', '8123456786'],
            [1002, 'b', 'Kovacs Janos', '', 'Budapest', '1975-03-12', '8123456786'],
        ];
        foreach ($rows as $row) {
            self::$connection->execute('INSERT INTO fz_lkmu_person VALUES (:a, :b, :c, :d, :e, CAST(:f AS date), :g)', ['a' => $row[0], 'b' => $row[1], 'c' => $row[2], 'd' => $row[3], 'e' => $row[4], 'f' => $row[5], 'g' => $row[6]]);
        }
        $fz = self::fuzzphony();
        $fz->schema()->apply(self::$connection);
        $fz->reindex('lkmu_people');
        $profiles = self::profiles($fz);
        DedupeSchema::plan(self::$names, $profiles, $fz)->apply(self::$connection);
        self::seedWorld();
    }

    /** Wipes everything linkage stored for the profiles `mup` and `mus` and builds it again (weights v3, a finished dedupe run per tenant): a test that changes data starts here. */
    private static function resetWorld(): void
    {
        foreach (['mup' => DedupeSchema::objects(), 'mus' => [...DedupeSchema::objects(), 'rows', 'rows_next', 'state', 'membership_log', 'golden_override']] as $name => $objects) {
            foreach ($objects as $object) {
                self::$connection->execute(sprintf('DELETE FROM %s', self::$names->linkageDedupe($name, $object)));
            }
        }
        self::$connection->execute(sprintf('DELETE FROM %s', self::$names->linkageWeights()));
        self::seedWorld();
    }

    private static function seedWorld(): void
    {
        $fz = self::fuzzphony();
        $profiles = self::profiles($fz);
        $definition = $profiles->get('mup');
        $model = Model::fromPriors(ComparatorFactory::build($definition, PackLoader::load($definition->locales)), 0.1);
        foreach (['mup', 'mus'] as $name) {
            foreach (['string:a', 'string:b'] as $tenant) {
                self::$connection->execute(
                    sprintf("INSERT INTO %s (profile, tenant, version, active, index_name, rows_at_train, seed, params, stats) VALUES (:p, :t, 3, true, 'lkmu_people', 150, 1, CAST(:j AS jsonb), '{}')", self::$names->linkageWeights()),
                    ['p' => $name, 't' => $tenant, 'j' => json_encode(WeightsStore::encode($model, []), \JSON_THROW_ON_ERROR)],
                );
            }
            foreach (['a', 'b'] as $tenant) {
                $result = new DedupeRun($fz, self::$connection, $profiles, new PostgresWeights(self::$connection, self::$names))->run($name, $tenant);
                self::assertSame('done', $result->status);
            }
        }
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::dropAll();
    }

    #[\Override]
    protected function setUp(): void
    {
        self::$access = null;
        self::$records = [];
        self::$actors = [];
    }

    private static function dropAll(): void
    {
        $tables = ['fz_lkmu_person', self::$names->linkageWeights(), self::$names->linkageMeta()];
        foreach (['mup', 'mus'] as $name) {
            foreach ([...DedupeSchema::objects(), 'rows', 'rows_next', 'state', 'membership_log', 'golden_override'] as $object) {
                $tables[] = self::$names->linkageDedupe($name, $object);
            }
            self::$connection->execute(sprintf('DROP SEQUENCE IF EXISTS %s', self::$names->linkageDedupe($name, 'cluster_seq')));
        }
        self::$connection->execute('DROP TABLE IF EXISTS ' . implode(', ', $tables) . ' CASCADE');
        self::$connection->execute('DROP TABLE IF EXISTS fuzzphony_lkmu_people, fuzzphony_lkmu_people__vocab, fuzzphony_lkmu_people__next, fuzzphony_lkmu_people__changes CASCADE');
    }

    private static function index(): IndexDefinition
    {
        return IndexDefinition::builder('lkmu_people')->fromTable('fz_lkmu_person')
            ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('birth_place', 'C', fuzzy: true)
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('tenant', 'string')->tenant('tenant')
            ->language('hungarian')->sync('manual')->build();
    }

    private static function db(): Connection
    {
        return self::$connection;
    }

    private static function profiles(Fuzzphony $fz): ProfileRegistry
    {
        $profiles = new ProfileRegistry($fz->registry());
        $profiles->register(ProfileLoader::fromArray('mup', self::PROFILE), 'test');
        $profiles->register(ProfileLoader::fromArray('mus', self::FULL), 'test');
        $profiles->register(ProfileLoader::fromArray('mup_plain', ['dedupe' => false] + self::PROFILE), 'test');

        return $profiles;
    }

    private static function linker(): Linker
    {
        $fz = self::fuzzphony();

        return new Linker($fz, self::profiles($fz), new PostgresWeights(self::$connection, self::$names), new NullMetricsCollector(), null, self::$connection, self::$connection);
    }

    private static function privacy(): LinkagePrivacy
    {
        $fz = self::fuzzphony();

        return new LinkagePrivacy($fz, self::$connection, self::profiles($fz));
    }

    /** @return array{WeightsStore, Trainer, ProfileRegistry} */
    private static function tuning(): array
    {
        $fz = self::fuzzphony();
        $profiles = self::profiles($fz);

        return [new WeightsStore(self::$connection, self::$names), new Trainer($fz, self::$connection, $profiles), $profiles];
    }

    private static function n(string $sql): int
    {
        return Coerce::int(self::$connection->fetchValue($sql));
    }

    /** Synthetic decisions of tenant a on keys that are no rows (the labels only carry the levels the reviewer saw). */
    private static function seedLabels(int $same, int $different, int $version = 3, int $offset = 0, bool $invert = false): void
    {
        $definition = self::profiles(self::fuzzphony())->get('mup');
        $levels = array_map(static fn($c): array => $c->levels(), array_values(ComparatorFactory::build($definition, PackLoader::load($definition->locales))));
        $best = array_map(static fn(array $l): int => 0, $levels);
        $worst = array_map(static fn(array $l): int => count($l) - 2, $levels);
        $table = self::$names->linkageDedupe('mup', 'decisions');
        for ($i = 0; $i < $same + $different; ++$i) {
            $isSame = $i < $same;
            $pattern = $isSame !== $invert ? $best : $worst;
            if ($i % 4 === 0) {
                $pattern[0] = $isSame !== $invert ? 1 : count($levels[0]) - 3;
            }
            self::$connection->execute(
                sprintf("INSERT INTO %s (tenant, a, b, decision, actor, levels, probability, weights_version) VALUES ('string:a', :a, :b, :d, 'system:test', CAST(:l AS smallint[]), :p, :w)", $table),
                ['a' => 5000 + $offset + 2 * $i, 'b' => 5001 + $offset + 2 * $i, 'd' => $isSame ? 's' : 'd', 'l' => '{' . implode(',', $pattern) . '}', 'p' => $isSame ? 0.95 : 0.05, 'w' => $version],
            );
        }
    }

    private static function clearLabels(): void
    {
        self::$connection->execute(sprintf('DELETE FROM %s WHERE a >= 5000', self::$names->linkageDedupe('mup', 'decisions')));
    }
}
