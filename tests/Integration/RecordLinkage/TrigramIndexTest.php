<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\IndexRequirements;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Lookup\Blocking;
use Fuzzphony\RecordLinkage\Lookup\LinkageIndexes;
use Fuzzphony\RecordLinkage\Lookup\Probe;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** The opt-in per-field trigram GIN of a linkage profile (trigram_index): built, kept, checked, dropped; the same candidates with and without it. */
#[Group('integration')]
final class TrigramIndexTest extends TestCase
{
    private const array FAMILIES = ['Kovács', 'Nagy', 'Szabó', 'Tóth', 'Kiss', 'Horváth', 'Varga', 'Molnár'];
    private const array GIVENS = ['János', 'Mária', 'István', 'Éva', 'Péter', 'Anna', 'László', 'Ilona'];

    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->drop();
        $this->connection->execute('CREATE TABLE fz_lktri_person (id bigint PRIMARY KEY, name text, birth_name text, mother_name text, birth_date date)');
        mt_srand(20261127);
        $values = [];
        for ($id = 1; $id <= 300; ++$id) {
            $name = self::FAMILIES[mt_rand(0, 7)] . ' ' . self::GIVENS[mt_rand(0, 7)];
            $values[] = sprintf("(%d, '%s', '%s', '%s', DATE '19%02d-%02d-%02d')", $id, $name, $id % 3 === 0 ? self::FAMILIES[mt_rand(0, 7)] . ' ' . self::GIVENS[mt_rand(0, 7)] : '', self::FAMILIES[mt_rand(0, 7)] . ' ' . self::GIVENS[mt_rand(0, 7)], mt_rand(40, 99), mt_rand(1, 12), mt_rand(1, 28));
        }
        $this->connection->execute('INSERT INTO fz_lktri_person VALUES ' . implode(', ', $values));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->drop();
    }

    private function drop(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_lktri_person, fuzzphony_lktri_people, fuzzphony_lktri_people__vocab, fuzzphony_lktri_people__next, fuzzphony_lktri_people__changes CASCADE');
    }

    private static function index(): IndexDefinition
    {
        return IndexDefinition::builder('lktri_people')->fromTable('fz_lktri_person')
            ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('mother_name', 'C', fuzzy: true)
            ->filter('birth_date', 'date')->language('simple')->sync('manual')->build();
    }

    private static function profile(bool $trigram): ProfileDefinition
    {
        return ProfileLoader::fromArray('person', [
            'index' => 'lktri_people',
            'locales' => ['hu'],
            'compare' => ['name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'], 'mother_name' => 'person_name', 'birth_date' => 'date'],
            'block' => [['key' => 'birth_date', 'with' => 'name'], 'name'],
            'candidates' => 20,
            'trigram_index' => $trigram,
        ]);
    }

    /** @param bool|null $trigram null = an engine without requirements (linkage not configured) */
    private function fuzzphony(?bool $trigram): Fuzzphony
    {
        $requirements = $trigram === null ? null : new LinkageIndexes(static fn(): array => [self::profile($trigram)]);

        return new Fuzzphony(new PostgresEngine($this->connection, indexRequirements: $requirements), new IndexRegistry([self::index()]));
    }

    /** @return list<string> */
    private function linkIndexes(): array
    {
        return array_map(Coerce::str(...), array_column($this->connection->fetchAll("SELECT c.relname FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE i.indrelid = to_regclass('fuzzphony_lktri_people') AND c.relname LIKE '%link_fz_%' ORDER BY 1"), 'relname'));
    }

    /** @return list<Check> */
    private function checks(Fuzzphony $fz, string $needle): array
    {
        return array_values(array_filter($fz->inspect('lktri_people')->checks, static fn(Check $c): bool => str_contains($c->name, $needle)));
    }

    public function testTheIndexIsBuiltKeptByTheShadowRebuildCheckedAndDroppedWhenNoProfileAsks(): void
    {
        $fz = $this->fuzzphony(true);
        $fz->schema()->apply($this->connection);
        $fz->reindex('lktri_people');
        $built = $this->linkIndexes();
        self::assertCount(1, $built);
        self::assertStringContainsString("|| z_birth_name)) gin_trgm_ops)", Coerce::str($this->connection->fetchValue('SELECT pg_get_indexdef(to_regclass(:n))', ['n' => $built[0]])));

        $statistics = 'SELECT coalesce(attstattarget, -1) FROM pg_attribute WHERE attrelid = to_regclass(:n) AND attnum = 1';
        self::assertSame(IndexRequirements::STATISTICS, Coerce::int($this->connection->fetchValue($statistics, ['n' => $built[0]])), 'cheap planning of its <% conditions');
        $this->connection->execute(sprintf('ALTER INDEX %s ALTER COLUMN 1 SET STATISTICS 100', $built[0]));
        $fz->schema()->apply($this->connection); // idempotent, and it puts the statistics target back
        self::assertSame(IndexRequirements::STATISTICS, Coerce::int($this->connection->fetchValue($statistics, ['n' => $built[0]])));
        $fz->reindex('lktri_people'); // the shadow table is built with it
        self::assertSame($built, $this->linkIndexes());
        self::assertSame(IndexRequirements::STATISTICS, Coerce::int($this->connection->fetchValue($statistics, ['n' => $built[0]])), 'the shadow index has it too');
        $checks = $this->checks($fz, 'link_fz_');
        self::assertCount(1, $checks);
        self::assertSame('valid', $checks[0]->message);

        // without linkage configured nothing is dropped by the apply (no statement), the doctor warns that it is stale
        $plain = $this->fuzzphony(null);
        self::assertStringNotContainsString('link_fz', $plain->schema()->toSql());
        $plain->schema()->apply($this->connection);
        self::assertSame($built, $this->linkIndexes());
        self::assertStringContainsString('STALE', $this->checks($plain, 'link_fz_')[0]->message);

        // with linkage configured and the option off, the apply drops it and the doctor has nothing to say about it
        $off = $this->fuzzphony(false);
        $off->schema()->apply($this->connection);
        self::assertSame([], $this->linkIndexes());
        self::assertSame([], $this->checks($off, 'link_fz_'));
    }

    public function testTheCandidatesAreTheSameWithAndWithoutTheIndexAndThePlanUsesIt(): void
    {
        $with = $this->fuzzphony(true);
        $with->schema()->apply($this->connection);
        $with->reindex('lktri_people');
        $results = [];
        foreach ([true, false] as $trigram) {
            $profile = self::profile($trigram);
            $weights = (new InMemoryWeights())->set('person', null, new Weights(1, Model::fromPriors(ComparatorFactory::build($profile, PackLoader::load($profile->locales)), 0.1)));
            $query = Linker::postgres($this->fuzzphony($trigram), [$profile], $weights)->profile('person')->asSystem()->unlogged()->includeNonMatches();
            foreach (['Kovács János', 'Nagy Mária', 'Szabo Istvan', 'Tóth Évi', 'Kiss Lászlóné', 'Varga Peter'] as $name) {
                $array = $query->match(['name' => $name, 'mother_name' => 'Molnár Anna', 'birth_date' => '1975-03-12'])->toArray();
                unset($array['took_ms']);
                $results[$trigram ? 'with' : 'without'][] = $array;
            }
        }
        self::assertSame($results['without'], $results['with']);
        self::assertNotSame([], $results['with'][0]['candidates']);

        $profile = self::profile(true);
        $statement = (new Blocking(self::index(), new Names(), $profile, PackLoader::load(['hu'])))->statement(Probe::of($profile, $profile->fields(), PackLoader::load(['hu']), ['name' => 'Kovács János']), $profile->fields(), null, null, 20);
        self::assertNotNull($statement);
        self::assertStringContainsString("h.\"z_name\" END || ' ' || h.\"z_birth_name\")", $statement['sql']);
        $plan = $this->connection->transactional(static function (Connection $c) use ($statement): string {
            $c->execute('SET LOCAL enable_seqscan = off');
            $c->execute("SELECT set_config('pg_trgm.word_similarity_threshold', '0.5', true)");

            return implode("\n", array_map(static fn(array $r): string => Coerce::str(reset($r)), $c->fetchAll('EXPLAIN ' . $statement['sql'], $statement['params'])));
        });
        self::assertStringContainsString('link_fz_', $plan);
        self::assertStringNotContainsString('lktri_people__fz', $plan);
    }

    public function testABlockingPassOnAPlainFieldColumnIndexesAndReindexesOnEveryPostgres(): void
    {
        // a text pass on a field without also_against indexes the bare z_ column: such an index column takes no ALTER INDEX .. SET STATISTICS (SQLSTATE 0A000)
        $profile = ProfileLoader::fromArray('person', [
            'index' => 'lktri_people',
            'locales' => ['hu'],
            'compare' => ['name' => 'person_name', 'mother_name' => 'person_name'],
            'block' => ['mother_name', 'name'],
            'candidates' => 20,
            'trigram_index' => true,
        ]);
        $fz = new Fuzzphony(new PostgresEngine($this->connection, indexRequirements: new LinkageIndexes(static fn(): array => [$profile])), new IndexRegistry([self::index()]));
        $fz->schema()->apply($this->connection);
        $fz->reindex('lktri_people');
        $fz->schema()->apply($this->connection);
        self::assertCount(2, $this->linkIndexes());
        self::assertSame(['valid', 'valid'], array_map(static fn(Check $c): string => $c->message, $this->checks($fz, 'link_fz_')));
    }
}
