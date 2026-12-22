<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Incremental\IncrementalRun;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Lookup\LinkageIndexes;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;

/**
 * The membership log of the incremental linker (generated people, seed 42): a new row that ties two clusters together logs the moved members as merged, the
 * delete of that row logs the members that left as split, and a block-listed key leaves no trail.
 */
final class IncrementalMembershipLogTest extends TestCase
{
    private const array PERSON = [
        'index' => 'lkin_people', 'locales' => ['hu', 'en'],
        'compare' => [
            'name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'], 'mother_name' => 'person_name',
            'birth_date' => 'date', 'birth_place' => 'place', 'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id'],
        ],
        'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
        'thresholds' => ['match' => 0.95, 'review' => 0.5],
        'dedupe' => ['max_cluster_size' => 20, 'incremental' => ['max_backlog' => 0, 'slice' => 60]],
    ];
    private const string SOURCE = 'SELECT id, locale, name, birth_name, mother_name, birth_place, birth_date, regexp_replace(coalesce(tax_id, \'\'), \'[^0-9]\', \'\', \'g\') AS tax_id FROM lk_person';
    private const array PROFILES = ['inp'];

    private static Connection $connection;
    private static Fuzzphony $fuzzphony;
    private static ProfileRegistry $profiles;
    private static InMemoryWeights $weights;
    private static Names $names;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$connection = PostgresTestCase::connect();
        LinkageGenerator::run(self::$connection, 2400, 42);
        self::$connection->execute('DROP TABLE IF EXISTS lk_person_orig');
        self::$connection->execute('CREATE TABLE lk_person_orig AS SELECT * FROM lk_person');
        $build = static function (string $name, bool $tenant = false): IndexDefinition {
            $b = IndexDefinition::builder($name)->fromQuery(self::SOURCE)
                ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('mother_name', 'C', fuzzy: true)->field('birth_place', 'C', fuzzy: true)
                ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('locale', 'string');

            return ($tenant ? $b->tenant('locale') : $b)->language('simple')->sync('manual')->build();
        };
        $indexes = [$build('lkin_people')];
        $definitions = [
            ProfileLoader::fromArray('inp', self::PERSON),
        ];
        self::$fuzzphony = new Fuzzphony(new PostgresEngine(self::$connection, indexRequirements: new LinkageIndexes(static fn(): array => $definitions)), new IndexRegistry($indexes));
        self::$fuzzphony->schema()->apply(self::$connection);
        foreach ($indexes as $index) {
            self::$fuzzphony->reindex($index->name);
        }
        self::$profiles = new ProfileRegistry(self::$fuzzphony->registry());
        foreach ($definitions as $definition) {
            self::$profiles->register($definition, 'test');
        }
        self::$names = new Names();
        DedupeSchema::plan(self::$names, self::$profiles, self::$fuzzphony)->apply(self::$connection);
        self::$weights = new InMemoryWeights();
        $profile = self::$profiles->get('inp');
        $weights = new Weights(1, Model::fromPriors(ComparatorFactory::build($profile, PackLoader::load($profile->locales)), 0.2));
        foreach (self::PROFILES as $name) {
            self::$weights->set($name, null, $weights);
        }
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        $tables = ['lk_person', 'lk_person_orig', 'lk_company', 'lk_corruption_rates', 'lk_h'];
        foreach (self::PROFILES as $profile) {
            foreach (self::objects($profile) as $object) {
                $tables[] = self::$names->linkageDedupe($profile, $object);
            }
            self::$connection->execute(sprintf('DROP SEQUENCE IF EXISTS %s', self::$names->linkageDedupe($profile, 'cluster_seq')));
        }
        self::$connection->execute('DROP TABLE IF EXISTS ' . implode(', ', $tables) . ', ' . self::$names->linkageMeta() . ', ' . self::$names->linkageWeights() . ' CASCADE');
        foreach (['lkin_people'] as $index) {
            foreach (self::$fuzzphony->engine()->dropSchema(self::$fuzzphony->definition($index))->statements as $statement) {
                self::$connection->execute($statement->sql);
            }
        }
    }

    /** Every test starts from the generated people, no linkage state and a current index. */
    #[\Override]
    protected function setUp(): void
    {
        foreach (self::$connection->fetchAll("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename ~ '^fuzzphony_lk_inp.*__(keys|cand|veto|parts)_'") as $row) {
            self::$connection->execute('DROP TABLE IF EXISTS ' . Coerce::str($row['tablename']));
        }
        foreach (self::PROFILES as $profile) {
            self::$connection->execute('TRUNCATE ' . implode(', ', array_map(static fn(string $o): string => self::$names->linkageDedupe($profile, $o), self::objects($profile))) . ' RESTART IDENTITY');
            self::$connection->execute(sprintf('ALTER SEQUENCE %s RESTART', self::$names->linkageDedupe($profile, 'cluster_seq')));
        }
        self::$connection->execute('DELETE FROM lk_person WHERE id >= 900000');
        self::$connection->execute('INSERT INTO lk_person OVERRIDING SYSTEM VALUE SELECT o.* FROM lk_person_orig o WHERE NOT EXISTS (SELECT 1 FROM lk_person p WHERE p.id = o.id)');
        self::$connection->execute('UPDATE lk_person p SET name = o.name, birth_name = o.birth_name, mother_name = o.mother_name, birth_place = o.birth_place, birth_date = o.birth_date, tax_id = o.tax_id FROM lk_person_orig o WHERE o.id = p.id');
        self::$fuzzphony->reindex('lkin_people');
    }

    /** @return list<string> */
    private static function objects(string $profile): array
    {
        return [...DedupeSchema::objects(), ...DedupeSchema::incrementalObjects()];
    }

    private static function inc(): IncrementalRun
    {
        return new IncrementalRun(self::$fuzzphony, self::$connection, self::$profiles, self::$weights);
    }

    /** Cycles until a cycle finds nothing to do. */
    private static function drain(string $profile = 'inp', ?string $tenant = null): int
    {
        $total = 0;
        for ($i = 0; $i < 100; ++$i) {
            $r = self::inc()->cycle($profile, $tenant);
            self::assertNull($r->parked, 'parked: ' . (string) $r->parked);
            self::assertSame(0, $r->failures, 'a failed event: ' . implode(',', array_keys($r->failureClasses)));
            $total += $r->changed();
            if ($r->changed() === 0 && !$r->busy) {
                return $total;
            }
        }
        self::fail('the cycles do not drain');
    }

    /** @return array<int, int> member id => cluster id */
    private static function clusters(string $profile, string $tenant = ''): array
    {
        $out = [];
        foreach (self::$connection->fetchAll(sprintf('SELECT CAST(id AS text) AS id, cluster_id FROM %s WHERE tenant = :t ORDER BY id', self::$names->linkageDedupe($profile, 'clusters')), ['t' => $tenant]) as $row) {
            $out[Coerce::int($row['id'])] = Coerce::int($row['cluster_id']);
        }

        return $out;
    }

    /**
     * A cluster of the given size (or at least that size), its members in key order.
     *
     * @param array<int, int> $map
     *
     * @return array{int, list<int>}
     */
    private static function pick(array $map, int $size, bool $atLeast): array
    {
        $by = [];
        foreach ($map as $id => $cluster) {
            $by[$cluster][] = $id;
        }
        ksort($by);
        foreach ($by as $cluster => $ids) {
            if ($atLeast ? count($ids) >= $size : count($ids) === $size) {
                sort($ids);

                return [$cluster, $ids];
            }
        }
        self::fail('no such cluster');
    }

    private static function rows(string $profile, string $object, string $where = 'TRUE'): int
    {
        return Coerce::int(self::$connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE %s', self::$names->linkageDedupe($profile, $object), $where)));
    }

    private const int BRIDGE = 900101;

    /** Two clusters of the generated people that a new row (the first one's data, the second one's tax id) ties together. */
    public function testANewRowThatTiesTwoClustersTogetherMergesThemAndLogsTheMergedMembers(): void
    {
        self::drain();
        $before = self::clusters('inp');
        [$p, $q] = [292, 1587];
        self::assertNotSame($before[$p], $before[$q], 'two clusters to start with');
        $members = array_keys(array_filter($before, static fn(int $c): bool => $c === $before[$p] || $c === $before[$q]));
        $logged = self::log();

        self::bridge($p, $q);
        self::drain();

        $after = self::clusters('inp');
        self::assertSame($after[$p], $after[$q], 'one cluster now');
        self::assertSame($after[$p], $after[self::BRIDGE]);
        $moved = array_values(array_filter($members, static fn(int $m): bool => $after[$m] !== $before[$m]));
        self::assertNotSame([], $moved, 'the members of the retired cluster moved to the successor');
        $steps = array_values(array_filter(self::log(), static fn(array $r): bool => !isset($logged[$r['seq']])));
        $merged = array_values(array_filter($steps, static fn(array $r): bool => $r['action'] === 'merge'));
        self::assertEqualsCanonicalizing($moved, array_map(static fn(array $r): int => (int) $r['id'], $merged), 'exactly the moved members are logged as merged');
        foreach ($merged as $r) {
            self::assertSame($after[(int) $r['id']], (int) $r['cluster_id'], 'with the id of the cluster they joined');
            self::assertSame('new', $r['event']);
            self::assertSame('i', $r['origin']);
        }
        $own = array_values(array_filter($steps, static fn(array $r): bool => (int) $r['id'] === self::BRIDGE));
        self::assertCount(1, $own);
        self::assertSame('join', $own[0]['action']);
        self::assertSame($after[self::BRIDGE], (int) $own[0]['cluster_id']);
        self::assertNotNull($own[0]['other'], 'the bridge row names the member that decided');
        self::assertSame([], array_values(array_filter($steps, static fn(array $r): bool => $r['action'] === 'split')));
    }

    /** The bridge row goes: the cluster falls apart again and the members that left the successor are logged as split. */
    public function testDeletingTheBridgeRowSplitsTheClusterAndLogsTheSplitMembers(): void
    {
        self::drain();
        [$p, $q] = [292, 1587];
        self::bridge($p, $q);
        self::drain();
        $merged = self::clusters('inp');
        self::assertSame($merged[$p], $merged[$q]);
        $logged = self::log();

        self::$connection->execute('DELETE FROM lk_person WHERE id = :m', ['m' => self::BRIDGE]);
        self::$fuzzphony->refresh('lkin_people', [self::BRIDGE]);
        self::$connection->execute(sprintf('UPDATE %s SET deletes_at = NULL', self::$names->linkageDedupe('inp', 'state')));
        self::drain();

        $after = self::clusters('inp');
        self::assertNotSame($after[$p], $after[$q], 'two clusters again');
        self::assertArrayNotHasKey(self::BRIDGE, $after);
        $moved = array_values(array_filter(array_keys($after), static fn(int $m): bool => $after[$m] !== $merged[$m]));
        self::assertNotSame([], $moved);
        $steps = array_values(array_filter(self::log(), static fn(array $r): bool => !isset($logged[$r['seq']])));
        $split = array_values(array_filter($steps, static fn(array $r): bool => $r['action'] === 'split'));
        self::assertEqualsCanonicalizing($moved, array_map(static fn(array $r): int => (int) $r['id'], $split), 'exactly the members that went to a new cluster');
        foreach ($split as $r) {
            self::assertSame($after[(int) $r['id']], (int) $r['cluster_id']);
            self::assertSame('delete', $r['event']);
        }
        $gone = array_values(array_filter($steps, static fn(array $r): bool => $r['action'] === 'delete'));
        self::assertCount(1, $gone);
        self::assertSame(self::BRIDGE, (int) $gone[0]['id']);
        self::assertSame($merged[self::BRIDGE], (int) $gone[0]['cluster_id'], 'the delete names the cluster the row left');
        self::assertSame([], array_values(array_filter($steps, static fn(array $r): bool => $r['action'] === 'merge')));
    }

    /** A row on the block list leaves no trail: the steps naming it (as the row or as the deciding one) are removed when its source row is processed, the others stay. */
    public function testABlockListedKeyLeavesNoTrailInTheMembershipLog(): void
    {
        self::drain();
        [, $members] = self::pick(self::clusters('inp'), 2, true);
        [$member, $mate] = $members;
        $log = self::$names->linkageDedupe('inp', 'membership_log');
        $linker = new Linker(self::$fuzzphony, self::$profiles, self::$weights, connection: self::$connection, writer: self::$connection);
        $linker->profile('inp')->asSystem()->forget($member);
        self::assertSame(0, self::rows('inp', 'membership_log', sprintf('id = %1$d OR other = %1$d', $member)));
        // steps the forget did not see (planted): one about the key, one naming it as the deciding row, one that has nothing to do with it
        self::$connection->execute(sprintf("INSERT INTO %s (id, cluster_id, action, event) VALUES (:a, 1, 'join', 'new')", $log), ['a' => $member]);
        self::$connection->execute(sprintf("INSERT INTO %s (id, cluster_id, action, other, event) VALUES (:a, 1, 'join', :o, 'new')", $log), ['a' => $mate, 'o' => $member]);
        self::$connection->execute(sprintf("INSERT INTO %s (id, cluster_id, action, event) VALUES (:a, 1, 'join', 'new')", $log), ['a' => $mate]);
        // and a ledger row of the key (a cycle that began before the forget), so the delete scan finds the listed key
        self::$connection->execute(sprintf('INSERT INTO %s (id) VALUES (:a)', self::$names->linkageDedupe('inp', 'rows')), ['a' => $member]);
        self::$connection->execute(sprintf('UPDATE %s SET deletes_at = NULL', self::$names->linkageDedupe('inp', 'state')));
        $kept = self::rows('inp', 'membership_log', sprintf("id = %d AND action = 'join' AND other IS NULL AND event = 'new' AND cluster_id = 1", $mate));

        self::drain();

        self::assertSame(0, self::rows('inp', 'rows', sprintf('id = %d', $member)), 'the ledger row went');
        self::assertSame(0, self::rows('inp', 'membership_log', sprintf('id = %1$d OR other = %1$d', $member)), 'nothing names the forgotten key');
        self::assertSame($kept, self::rows('inp', 'membership_log', sprintf("id = %d AND action = 'join' AND other IS NULL AND event = 'new' AND cluster_id = 1", $mate)), 'the other steps stay');
        self::assertGreaterThanOrEqual(1, $kept);
    }

    /** A new row with the first person's data and the second person's tax id. */
    private static function bridge(int $p, int $q): void
    {
        self::$connection->execute('INSERT INTO lk_person OVERRIDING SYSTEM VALUE SELECT :n, p.locale, p.name, p.birth_name, p.mother_name, p.birth_place, p.birth_date, q.tax_id, p.entity_id, p.flags FROM lk_person p, lk_person q WHERE p.id = :p AND q.id = :q', ['n' => self::BRIDGE, 'p' => $p, 'q' => $q]);
        self::$fuzzphony->refresh('lkin_people', [self::BRIDGE]);
    }

    /** @return array<int, array{seq: int, id: int, cluster_id: int|null, action: string, other: int|null, event: string, origin: string}> the log by seq */
    private static function log(): array
    {
        $out = [];
        foreach (self::$connection->fetchAll(sprintf('SELECT seq, id, cluster_id, action, other, event, origin FROM %s ORDER BY seq', self::$names->linkageDedupe('inp', 'membership_log'))) as $r) {
            $out[Coerce::int($r['seq'])] = ['seq' => Coerce::int($r['seq']), 'id' => Coerce::int($r['id']), 'cluster_id' => $r['cluster_id'] === null ? null : Coerce::int($r['cluster_id']), 'action' => Coerce::str($r['action']), 'other' => $r['other'] === null ? null : Coerce::int($r['other']), 'event' => Coerce::str($r['event']), 'origin' => Coerce::str($r['origin'])];
        }

        return $out;
    }
}
