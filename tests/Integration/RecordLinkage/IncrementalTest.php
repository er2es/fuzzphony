<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageIncrementalCommand;
use Fuzzphony\Bundle\Command\LinkageSubjectCommand;
use Fuzzphony\Bundle\Command\LinkageWhyCommand;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Doctor\IncrementalDoctor;
use Fuzzphony\RecordLinkage\Incremental\IncrementalRun;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Lookup\LinkageIndexes;
use Fuzzphony\RecordLinkage\Maintenance\LinkageIncrementalJob;
use Fuzzphony\RecordLinkage\Review\ReviewDecision;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\Tests\Integration\InterceptingConnection;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Incremental linkage end to end on the generator's people (about 1 800 persons, seed 42; the comparators' priors as weights): from empty it lands close to
 * a batch run, a new / changed / deleted row joins, leaves, splits and merges clusters with stable ids, an unchanged row is a no-op, decisions and the erasure
 * block list are honoured, tenants stay apart, and a batch run takes over (ledger, watermark) and later changes are replayed on top of it.
 */
final class IncrementalTest extends TestCase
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
    private const array PROFILES = ['inp', 'inp_batch', 'inp_susp', 'inp_t', 'inp_cap', 'inp_auto'];

    private static Connection $connection;
    private static Fuzzphony $fuzzphony;
    private static ProfileRegistry $profiles;
    private static InMemoryWeights $weights;
    private static Names $names;
    private static int $persons = 0;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$connection = PostgresTestCase::connect();
        LinkageGenerator::run(self::$connection, 2400, 42);
        self::$persons = Coerce::int(self::$connection->fetchValue("SELECT count(*) FROM lk_person"));
        self::$connection->execute('DROP TABLE IF EXISTS lk_person_orig');
        self::$connection->execute('CREATE TABLE lk_person_orig AS SELECT * FROM lk_person');
        $build = static function (string $name, bool $tenant = false): IndexDefinition {
            $b = IndexDefinition::builder($name)->fromQuery(self::SOURCE)
                ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('mother_name', 'C', fuzzy: true)->field('birth_place', 'C', fuzzy: true)
                ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('locale', 'string');

            return ($tenant ? $b->tenant('locale') : $b)->language('simple')->sync('manual')->build();
        };
        $indexes = [$build('lkin_people'), $build('lkin_tenants', true)];
        $definitions = [
            ProfileLoader::fromArray('inp', self::PERSON),
            ProfileLoader::fromArray('inp_batch', ['dedupe' => ['max_cluster_size' => 20]] + self::PERSON),
            ProfileLoader::fromArray('inp_susp', ['dedupe' => ['max_cluster_size' => 20, 'on_change' => 'suspend', 'incremental' => ['max_backlog' => 0, 'slice' => 60]]] + self::PERSON),
            ProfileLoader::fromArray('inp_t', ['index' => 'lkin_tenants'] + self::PERSON),
            ProfileLoader::fromArray('inp_cap', ['dedupe' => ['max_cluster_size' => 20, 'incremental' => ['max_backlog' => 5]]] + self::PERSON),
            ProfileLoader::fromArray('inp_auto', ['dedupe' => ['max_cluster_size' => 20, 'incremental' => ['slice' => 60]]] + self::PERSON),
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
        self::$weights->set('inp_t', 'hu', $weights)->set('inp_t', 'en', $weights);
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
        foreach (['lkin_people', 'lkin_tenants'] as $index) {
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
        self::$fuzzphony->reindex('lkin_tenants');
    }

    /** @return list<string> */
    private static function objects(string $profile): array
    {
        return $profile === 'inp_batch' ? DedupeSchema::objects() : [...DedupeSchema::objects(), ...DedupeSchema::incrementalObjects()];
    }

    private static function inc(): IncrementalRun
    {
        return new IncrementalRun(self::$fuzzphony, self::$connection, self::$profiles, self::$weights);
    }

    private static function batch(string $profile = 'inp_batch'): void
    {
        new DedupeRun(self::$fuzzphony, self::$connection, self::$profiles, self::$weights)->run($profile, null);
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
     * @param array<int, int> $map
     *
     * @return list<string> the partition as sorted member lists, one string per cluster
     */
    private static function partition(array $map): array
    {
        $by = [];
        foreach ($map as $id => $cluster) {
            $by[$cluster][] = $id;
        }
        $out = array_map(static function (array $ids): string {
            sort($ids);

            return implode(',', $ids);
        }, array_values($by));
        sort($out);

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

    /**
     * @param array<int, int> $map
     *
     * @return array{float, float, float} pairwise precision, recall, F1 of a clustering against the truth
     */
    private static function score(array $map): array
    {
        $truth = [];
        foreach (self::$connection->fetchAll('SELECT id, entity_id FROM lk_person') as $r) {
            $truth[Coerce::int($r['id'])] = Coerce::int($r['entity_id']);
        }
        $by = [];
        foreach ($map as $id => $cluster) {
            $by[$cluster][] = $truth[$id];
        }
        $predicted = $correct = 0;
        foreach ($by as $entities) {
            $n = count($entities);
            $predicted += $n * ($n - 1) / 2;
            foreach (array_count_values($entities) as $k) {
                $correct += $k * ($k - 1) / 2;
            }
        }
        $true = 0;
        foreach (array_count_values($truth) as $k) {
            $true += $k * ($k - 1) / 2;
        }
        $p = $predicted > 0 ? $correct / $predicted : 0.0;
        $r = $true > 0 ? $correct / $true : 0.0;

        return [$p, $r, $p + $r > 0 ? 2 * $p * $r / ($p + $r) : 0.0];
    }

    public function testFromEmptyLandsCloseToABatchRun(): void
    {
        self::drain();
        $incremental = self::clusters('inp');
        self::batch();
        $batch = self::clusters('inp_batch');
        self::assertNotSame([], $batch);
        [, , $f1Inc] = self::score($incremental);
        [, , $f1Batch] = self::score($batch);
        self::assertEqualsWithDelta($f1Batch, $f1Inc, 0.005, 'F1 gap incremental-from-empty vs batch');
        $same = count(array_intersect(self::partition($incremental), self::partition($batch)));
        self::assertGreaterThan(0.97 * count(self::partition($batch)), $same, 'clusters identical to the batch ones');
        self::assertSame(0, self::rows('inp', 'rows', 'fp IS NULL'));
        self::assertSame(self::$persons, self::rows('inp', 'rows'), 'the ledger holds every person');
    }

    public function testANewRowJoinsItsClusterAndAnUnchangedOneIsANoOp(): void
    {
        self::drain();
        $before = self::clusters('inp');
        self::assertSame(0, self::inc()->cycle('inp', null)->changed(), 'a second cycle changes nothing');
        // a clustered person's exact copy (same entity, new id)
        [$cluster, $members] = self::pick($before, 2, true);
        $member = $members[0];
        self::$connection->execute('INSERT INTO lk_person OVERRIDING SYSTEM VALUE SELECT 900001, locale, name, birth_name, mother_name, birth_place, birth_date, tax_id, entity_id, flags FROM lk_person WHERE id = :m', ['m' => $member]);
        self::$fuzzphony->refresh('lkin_people', [900001]);
        self::assertSame(1, self::drain());
        $after = self::clusters('inp');
        self::assertSame($cluster, $after[900001], 'the copy joins the cluster of its original');
        self::assertSame($cluster, $after[$member], 'whose id is stable');
        self::assertSame(count(array_filter($before, static fn(int $c): bool => $c === $cluster)) + 1, count(array_filter($after, static fn(int $c): bool => $c === $cluster)));
        $log = self::$connection->fetchAll(sprintf("SELECT action, event, CAST(other AS text) AS other FROM %s WHERE id = 900001", self::$names->linkageDedupe('inp', 'membership_log')));
        self::assertSame('join', $log[0]['action']);
        self::assertSame('new', $log[0]['event']);
        self::assertNotNull($log[0]['other'], 'the deciding edge is named');
        // the subject access (Art. 15) names the membership trail and the ledger row too, never a value
        $report = new Linker(self::$fuzzphony, self::$profiles, self::$weights, connection: self::$connection, writer: self::$connection)->profile('inp')->asSystem()->subjectReport(900001);
        self::assertSame(['join', 'new'], [$report->membership[0]['action'] ?? null, $report->membership[0]['event'] ?? null]);
        self::assertSame(false, $report->ledger['pending'] ?? null);
        $other = self::$connection->fetchValue(sprintf('SELECT CAST(other AS text) FROM %s WHERE id = 900001', self::$names->linkageDedupe('inp', 'membership_log')));
        $viaOther = new Linker(self::$fuzzphony, self::$profiles, self::$weights, connection: self::$connection, writer: self::$connection)->profile('inp')->asSystem()->subjectReport(Coerce::int($other));
        self::assertContains(900001, array_column($viaOther->membership, 'other'), 'the deciding row sees the step too');
        // refreshing the row again (indexed_at moves, nothing compared changes) is a no-op
        self::$fuzzphony->refresh('lkin_people', [900001]);
        self::assertSame(0, self::drain());
        self::assertSame($after, self::clusters('inp'));
    }

    public function testADeletedBridgeRowSplitsAndALonelyRowLeaves(): void
    {
        self::drain();
        $before = self::clusters('inp');
        [$cluster, $pair] = self::pick($before, 2, false);
        self::$connection->execute('DELETE FROM lk_person WHERE id = :m', ['m' => $pair[0]]);
        self::$fuzzphony->refresh('lkin_people', [$pair[0]]);
        // the delete scan runs at most every delete_every seconds: ask for it
        self::$connection->execute(sprintf("UPDATE %s SET deletes_at = NULL", self::$names->linkageDedupe('inp', 'state')));
        self::drain();
        $after = self::clusters('inp');
        self::assertArrayNotHasKey($pair[0], $after);
        self::assertArrayNotHasKey($pair[1], $after, 'the other one is alone now: no cluster of one');
        self::assertSame('gone', self::$connection->fetchValue(sprintf('SELECT status FROM %s WHERE cluster_id = :c', self::$names->linkageDedupe('inp', 'cluster_ids')), ['c' => $cluster]));
        self::assertSame(0, self::rows('inp', 'pairs', sprintf('a = %1$d OR b = %1$d', $pair[0])));
        self::assertSame(0, self::rows('inp', 'rows', sprintf('id = %d', $pair[0])));
        self::assertSame(1, self::rows('inp', 'membership_log', sprintf("id = %d AND action = 'delete'", $pair[0])));
    }

    public function testADecisionIsAnEventAndDifferentWinsInTheLocalMerge(): void
    {
        self::drain();
        $before = self::clusters('inp');
        [$cluster, $pair] = self::pick($before, 2, false);
        $linker = new Linker(self::$fuzzphony, self::$profiles, self::$weights, connection: self::$connection, writer: self::$connection);
        $linker->profile('inp')->asSystem()->decide($pair[0], $pair[1], ReviewDecision::Different);
        self::assertSame(2, self::rows('inp', 'rows', 'fp IS NULL'), 'a decision marks both rows to be processed again');
        self::drain();
        $after = self::clusters('inp');
        self::assertArrayNotHasKey($pair[0], $after, 'kept apart by the human decision');
        self::assertArrayNotHasKey($pair[1], $after);
        $linker->profile('inp')->asSystem()->decide($pair[0], $pair[1], ReviewDecision::Same);
        self::drain();
        $again = self::clusters('inp');
        self::assertSame($again[$pair[0]], $again[$pair[1]], 'and together again by the opposite one');
    }

    public function testThePurgeDeletesMembershipStepsPastTheirRetention(): void
    {
        self::drain();
        $log = self::$names->linkageDedupe('inp', 'membership_log');
        $total = Coerce::int(self::$connection->fetchValue(sprintf('SELECT count(*) FROM %s', $log)));
        self::assertGreaterThan(2, $total);
        self::$connection->execute(sprintf("UPDATE %s SET at = now() - interval '400 days' WHERE seq IN (SELECT seq FROM %s ORDER BY seq LIMIT 2)", $log, $log));
        $privacy = new \Fuzzphony\RecordLinkage\Privacy\LinkagePrivacy(self::$fuzzphony, self::$connection, self::$profiles, new \Fuzzphony\RecordLinkage\Privacy\Retention());
        $profile = self::$profiles->get('inp');
        $overdue = 0;
        foreach ($privacy->tenants($profile) as $tenant) {
            $overdue += $privacy->overdue($profile, $tenant)['membership'];
        }
        self::assertSame(2, $overdue);
        $dry = array_sum(array_column(array_column($privacy->purge('inp', true), 'counts'), 'membership'));
        self::assertSame(2, $dry);
        self::assertSame($total, Coerce::int(self::$connection->fetchValue(sprintf('SELECT count(*) FROM %s', $log))), 'a dry purge changes nothing');
        self::assertSame(2, array_sum(array_column(array_column($privacy->purge('inp'), 'counts'), 'membership')));
        self::assertSame($total - 2, Coerce::int(self::$connection->fetchValue(sprintf('SELECT count(*) FROM %s', $log))));
        self::assertSame(0, array_sum(array_column(array_column($privacy->purge('inp'), 'counts'), 'membership')), 'nothing left to purge');
    }

    public function testTheBlockListKeepsAForgottenKeyOut(): void
    {
        self::drain();
        $before = self::clusters('inp');
        [$cluster, $members] = self::pick($before, 2, true);
        $member = $members[0];
        $linker = new Linker(self::$fuzzphony, self::$profiles, self::$weights, connection: self::$connection, writer: self::$connection);
        $linker->profile('inp')->asSystem()->forget($member);
        self::assertSame(0, self::rows('inp', 'rows', sprintf('id = %d', $member)), 'the ledger row goes with the forget');
        self::assertSame(0, self::rows('inp', 'membership_log', sprintf('id = %1$d OR other = %1$d', $member)));
        // the source row is still there and gets refreshed: it never enters again
        self::$fuzzphony->refresh('lkin_people', [$member]);
        self::drain();
        self::assertArrayNotHasKey($member, self::clusters('inp'));
        self::assertSame(0, self::rows('inp', 'pairs', sprintf('a = %1$d OR b = %1$d', $member)));
        self::assertSame(0, self::rows('inp', 'rows', sprintf('id = %d', $member)));
        // another row that looks like it does not pair with it either
        self::$connection->execute('INSERT INTO lk_person OVERRIDING SYSTEM VALUE SELECT 900002, locale, name, birth_name, mother_name, birth_place, birth_date, tax_id, entity_id, flags FROM lk_person WHERE id = :m', ['m' => $member]);
        self::$fuzzphony->refresh('lkin_people', [900002]);
        self::drain();
        self::assertSame(0, self::rows('inp', 'pairs', sprintf('a = %1$d OR b = %1$d', $member)));
        // a mistaken objection: the key is off the block list and the next cycle looks at its row again
        $privacy = new \Fuzzphony\RecordLinkage\Privacy\LinkagePrivacy(self::$fuzzphony, self::$connection, self::$profiles);
        self::assertTrue($privacy->erasure(self::$profiles->get('inp'), '')->unforget($member, 'system:test', 'command'));
        self::drain();
        self::assertArrayHasKey($member, self::clusters('inp'), 'the row is clustered again');
    }

    public function testABatchRunTakesOverAndLaterChangesAreReplayedOnTopOfIt(): void
    {
        self::batch('inp');
        self::assertSame(self::$persons, self::rows('inp', 'rows'));
        self::assertSame(0, self::rows('inp', 'rows_next'));
        self::assertNotNull(self::$connection->fetchValue(sprintf('SELECT watermark FROM %s', self::$names->linkageDedupe('inp', 'state'))));
        $ids = self::clusters('inp');
        self::assertSame(0, self::drain(), 'right after a batch run there is nothing to do');
        // a row is added after the batch
        [$cluster, $members] = self::pick($ids, 2, true);
        $member = $members[0];
        self::$connection->execute('INSERT INTO lk_person OVERRIDING SYSTEM VALUE SELECT 900003, locale, name, birth_name, mother_name, birth_place, birth_date, tax_id, entity_id, flags FROM lk_person WHERE id = :m', ['m' => $member]);
        self::$fuzzphony->refresh('lkin_people', [900003]);
        self::assertSame(1, self::drain());
        self::assertSame($cluster, self::clusters('inp')[900003]);
        // a second batch run keeps every cluster id (the carry-over) and the new row is in the batch's ledger
        $before = self::clusters('inp');
        self::batch('inp');
        $after = self::clusters('inp');
        self::assertSame(self::partition($before), self::partition($after));
        self::assertSame($before, $after, 'ids carried over');
        self::assertSame(self::$persons + 1, self::rows('inp', 'rows'));
        self::assertSame(0, self::drain());
    }

    public function testAProfileWithoutIncrementalIsRefusedAndTheJobIsInert(): void
    {
        try {
            self::inc()->cycle('inp_batch', null);
            self::fail('not incremental');
        } catch (InvalidQuery $e) {
            self::assertStringContainsString('not incremental', $e->getMessage());
        }
        self::assertSame(['inp', 'inp_susp', 'inp_t', 'inp_cap', 'inp_auto'], array_values(self::inc()->profiles()));
    }

    public function testTenantsStayApart(): void
    {
        foreach (['hu', 'en'] as $tenant) {
            self::drain('inp_t', $tenant);
        }
        $locales = [];
        foreach (self::$connection->fetchAll('SELECT id, locale FROM lk_person') as $r) {
            $locales[Coerce::int($r['id'])] = Coerce::str($r['locale']);
        }
        $total = 0;
        foreach (['hu', 'en'] as $tenant) {
            $key = Weights::tenantKey($tenant);
            $total += self::rows('inp_t', 'rows', sprintf("tenant = '%s'", $key));
            $by = [];
            foreach (self::clusters('inp_t', $key) as $id => $cluster) {
                self::assertSame($tenant, $locales[$id], 'a member of another tenant in a cluster');
                $by[$cluster] = true;
            }
            if ($tenant === 'hu') {
                self::assertNotSame([], $by, 'hu rows cluster (the en ones may have too few identifiers for the priors)');
            }
            self::assertSame(0, self::rows('inp_t', 'pairs', sprintf("tenant = '%s' AND (a IN (SELECT id FROM lk_person WHERE locale <> '%s') OR b IN (SELECT id FROM lk_person WHERE locale <> '%s'))", $key, $tenant, $tenant)), 'no pair across tenants');
        }
        self::assertSame(self::$persons, $total);
        self::assertSame(0, self::inc()->cycle('inp_t', 'hu')->changed(), 'a cycle of one tenant leaves the other alone');
    }

    public function testASuspendedDecisionReturnsThePairToReviewAfterAChange(): void
    {
        self::drain('inp_susp');
        $before = self::clusters('inp_susp');
        [$cluster, $pair] = self::pick($before, 2, false);
        sort($pair);
        $linker = new Linker(self::$fuzzphony, self::$profiles, self::$weights, connection: self::$connection, writer: self::$connection);
        $linker->profile('inp_susp')->asSystem()->decide($pair[0], $pair[1], ReviewDecision::Different);
        self::drain('inp_susp');
        self::assertArrayNotHasKey($pair[0], self::clusters('inp_susp'));
        // the first row's compared values change (its name gets a second given name): the human's judgement was about other data
        self::$connection->execute("UPDATE lk_person SET name = name || ' Zsolt' WHERE id = :a", ['a' => $pair[0]]);
        self::$fuzzphony->refresh('lkin_people', [$pair[0]]);
        self::drain('inp_susp');
        $review = self::$connection->fetchAll(sprintf('SELECT previous FROM %s WHERE a = :a AND b = :b', self::$names->linkageDedupe('inp_susp', 'review')), ['a' => $pair[0], 'b' => $pair[1]]);
        self::assertSame('d', $review[0]['previous'] ?? null, 'the stale decision is in the queue with its previous value');
    }

    public function testABacklogAboveTheLimitParksTheTenantAndTheDoctorSaysSo(): void
    {
        $result = self::inc()->cycle('inp_cap', null);
        self::assertSame('backlog', $result->parked);
        self::assertGreaterThan(5, $result->backlog);
        self::assertSame(0, self::rows('inp_cap', 'rows'), 'nothing was processed');
        self::assertSame('backlog', self::$connection->fetchValue(sprintf('SELECT parked FROM %s', self::$names->linkageDedupe('inp_cap', 'state'))));
        $checks = new IncrementalDoctor(self::$connection, self::$names)->checks(self::$profiles->get('inp_cap'));
        self::assertSame(CheckStatus::Warning, $checks[0]->status);
        self::assertStringContainsString('fuzzphony:linkage:dedupe', (string) $checks[0]->fix);
        // a batch run gives it its ledger and clears the park
        self::batch('inp_cap');
        self::assertSame(self::$persons, self::rows('inp_cap', 'rows'));
        self::assertNull(self::inc()->cycle('inp_cap', null)->parked);
    }

    public function testWithoutAMaxBacklogTheLimitComesFromTheSizeOfTheIndex(): void
    {
        $result = self::inc()->cycle('inp_auto', null);

        self::assertSame('backlog', $result->parked, 'about 1 800 changes from empty: more than the default floor of 1 000');
        self::assertGreaterThan(1000, $result->backlog);
        self::assertSame(0, self::rows('inp_auto', 'rows'));

        self::batch('inp_auto');
        $connection = new InterceptingConnection(self::$connection);
        self::assertNull(new IncrementalRun(self::$fuzzphony, $connection, self::$profiles, self::$weights)->cycle('inp_auto', null)->parked);
        self::assertSame([], preg_grep('/^SELECT count\(\*\) FROM \S+ s WHERE/', array_column($connection->log, 0)), 'Few changes: nothing depends on the size of the index, so its rows are not counted.');
    }

    public function testAnUnchangedKeyIsNoOpAndARowWithNothingToLookUpLeavesItsCluster(): void
    {
        self::drain();
        $clusters = self::clusters('inp');
        $members = array_keys($clusters);
        self::assertSame(1, self::inc()->events('inp', null, [(string) $members[0]])['unchanged']);

        // no value at all: no probe can be made; only the mother's name: no block can be made
        foreach ([[$members[0], '', '', '', ''], [$members[1], '', '', 'Kiss Anna', '']] as [$id, $name, $birthName, $mother, $place]) {
            self::$connection->execute("UPDATE lk_person SET name = :n, birth_name = :b, mother_name = :m, birth_place = :p, birth_date = NULL, tax_id = '' WHERE id = :i", ['n' => $name, 'b' => $birthName, 'm' => $mother, 'p' => $place, 'i' => $id]);
        }
        self::$fuzzphony->reindex('lkin_people');
        self::assertSame(2, array_sum(self::inc()->events('inp', null, [(string) $members[0], (string) $members[1]])));
        $after = self::clusters('inp');
        self::assertArrayNotHasKey($members[0], $after);
        self::assertArrayNotHasKey($members[1], $after);
    }

    public function testACycleThatRunsOutOfItsSliceKeepsTheWatermarkBack(): void
    {
        $result = self::inc()->cycle('inp', null, 0.5);

        self::assertGreaterThan(0, $result->changed(), 'the first page was processed');
        self::assertLessThan(self::$persons, self::rows('inp', 'rows'), 'but not every row: the slice was over');
        self::assertNull(self::inc()->status('inp', null)['watermark'], 'the scan is not finished, so the watermark did not move');
        self::assertSame(self::$persons - self::rows('inp', 'rows'), self::drain(), 'the next cycles do the rest');
    }

    public function testAnEventThatFailsEveryTimeIsCountedAndItsRetryMarkMayFailToo(): void
    {
        $x = Coerce::int(self::$connection->fetchValue('SELECT min(id) FROM lk_person'));
        $rows = self::$names->linkageDedupe('inp', 'rows');
        self::$connection->execute("CREATE OR REPLACE FUNCTION incfix_fail() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF NEW.id = $x THEN RAISE EXCEPTION 'always'; END IF; RETURN NEW; END \$\$");
        self::$connection->execute("CREATE TRIGGER incfix_fail BEFORE INSERT OR UPDATE ON $rows FOR EACH ROW EXECUTE FUNCTION incfix_fail()");
        try {
            $result = self::inc()->cycle('inp', null, 3600.0);
            self::assertGreaterThan(0, $result->failures);
            self::assertGreaterThan(0, $result->changed(), 'the other rows of the chunk were processed one by one');
        } finally {
            self::$connection->execute("DROP TRIGGER incfix_fail ON $rows");
            self::$connection->execute('DROP FUNCTION incfix_fail()');
        }
        self::assertSame(1, self::inc()->cycle('inp', null)->changed(), 'the failed row comes back when the fault is gone');
    }

    public function testALostDatabaseStopsTheCycleInsteadOfFailingEveryKey(): void
    {
        $rows = self::$names->linkageDedupe('inp', 'rows');
        self::$connection->execute("CREATE OR REPLACE FUNCTION incfix_fatal() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'shutting down' USING ERRCODE = '57P01'; END \$\$");
        self::$connection->execute("CREATE TRIGGER incfix_fatal BEFORE INSERT ON $rows FOR EACH ROW EXECUTE FUNCTION incfix_fatal()");
        try {
            self::inc()->cycle('inp', null, 3600.0);
            self::fail('a shutdown is not counted as a failed event');
        } catch (\Throwable $e) {
            self::assertStringContainsString('57P01', \Fuzzphony\Core\Support\ErrorSummary::describe($e));
        } finally {
            self::$connection->execute("DROP TRIGGER incfix_fatal ON $rows");
            self::$connection->execute('DROP FUNCTION incfix_fatal()');
        }
    }

    public function testWeightsTrainedForAnotherComparatorStopTheCycle(): void
    {
        $good = self::$weights->active('inp', null);
        self::assertNotNull($good);
        self::$weights->set('inp', null, new Weights(2, $good->model, ['name' => 'bogus']));
        try {
            self::assertSame('no active weights', self::inc()->cycle('inp', null)->parked, 'a cycle parks');
            self::inc()->runner('inp', null);
            self::fail('stale weights');
        } catch (\Fuzzphony\RecordLinkage\Exception\LinkageNotTrained $e) {
            self::assertStringContainsString('the comparator changed since the training', $e->getMessage());
        } finally {
            self::$weights->set('inp', null, $good);
        }
    }

    public function testThePrivacyServiceOnAnIndexWithoutTenantsAndAProfileWithoutTables(): void
    {
        $profiles = new ProfileRegistry(self::$fuzzphony->registry());
        $profiles->register(ProfileLoader::fromArray('inp_fresh', self::PERSON), 'test');
        $profiles->register(ProfileLoader::fromArray('inp_plain', array_diff_key(self::PERSON, ['dedupe' => 1])), 'test');
        $privacy = new \Fuzzphony\RecordLinkage\Privacy\LinkagePrivacy(self::$fuzzphony, self::$connection, $profiles);

        $fresh = $privacy->dedupeProfiles('inp_fresh')[0];
        self::assertSame('', $privacy->tenantKey($fresh, null));
        try {
            $privacy->tenantKey($fresh, 'a');
            self::fail('an index without tenants takes no tenant');
        } catch (InvalidQuery) {
        }
        self::assertSame([], $privacy->tenants($fresh), 'its tables do not exist yet');
        self::assertSame(['inp_fresh'], array_map(static fn($p): string => $p->name, array_filter($privacy->dedupeProfiles(), static fn($p): bool => $p->name === 'inp_fresh')));
        self::assertNotContains('inp_plain', array_map(static fn($p): string => $p->name, $privacy->dedupeProfiles()));
        try {
            $privacy->dedupeProfiles('inp_plain');
            self::fail('a profile without dedupe');
        } catch (InvalidQuery $e) {
            self::assertStringContainsString('has no dedupe', $e->getMessage());
        }
        self::assertSame($privacy->pepper(), $privacy->pepper());
        $this->expectException(\Fuzzphony\Core\Exception\InvalidConfiguration::class);
        $privacy->erasure($fresh, '')->unforget(1, 'system:test', 'test');
    }

    public function testAReplayAndAReindexAreIdempotent(): void
    {
        self::drain();
        $before = self::clusters('inp');
        $steps = self::rows('inp', 'membership_log');
        $marked = self::inc()->reset('inp', null, new \DateTimeImmutable('-1 day'), true);
        self::assertSame(self::$persons, $marked);
        self::assertSame(self::$persons, self::drain(), 'every marked row is processed again');
        self::assertSame($before, self::clusters('inp'), 'to the same clusters under the same ids');
        self::assertSame($steps, self::rows('inp', 'membership_log'), 'and no membership step is invented');
        self::$fuzzphony->reindex('lkin_people');
        self::assertSame(0, self::drain(), 'a reindex rewrites indexed_at, but nothing compared changed');
        self::assertSame($before, self::clusters('inp'));
        self::assertNotNull(self::$connection->fetchValue(sprintf('SELECT reindexed_seen FROM %s', self::$names->linkageDedupe('inp', 'state'))));
    }

    public function testTheWorkerJobKeepsClustersCurrentAndWhyExplainsTheJoin(): void
    {
        $now = 1000.0;
        $job = new LinkageIncrementalJob(self::inc(), clock: static function () use (&$now): float {
            return $now;
        });
        $report = $job->run();
        self::assertNotNull($report);
        self::assertStringContainsString('new', $report);
        self::assertNull($job->run(), 'not due again within the interval');
        $before = self::clusters('inp');
        [$cluster, $members] = self::pick($before, 2, true);
        $member = $members[0];
        self::$connection->execute('INSERT INTO lk_person OVERRIDING SYSTEM VALUE SELECT 900004, locale, name, birth_name, mother_name, birth_place, birth_date, tax_id, entity_id, flags FROM lk_person WHERE id = :m', ['m' => $member]);
        self::$fuzzphony->refresh('lkin_people', [900004]);
        $now += 10.0;
        self::assertStringContainsString('1 new', (string) $job->run());
        self::assertSame($cluster, self::clusters('inp')[900004]);
        $linker = new Linker(self::$fuzzphony, self::$profiles, self::$weights, connection: self::$connection, writer: self::$connection);
        $trail = $linker->profile('inp')->asSystem()->unlogged()->whyClustered(900004)->steps;
        self::assertCount(1, $trail);
        self::assertSame('join', $trail[0]->action);
        self::assertSame($cluster, $trail[0]->clusterId);
        self::assertSame($member, $trail[0]->other);
        self::assertGreaterThan(0.9, $trail[0]->probability);
        self::assertSame(1, $trail[0]->weightsVersion);
        self::assertSame('i', $trail[0]->origin);
    }

    public function testASameDecisionOnAReviewPairMerges(): void
    {
        self::drain();
        $clusters = self::$names->linkageDedupe('inp', 'clusters');
        $pair = self::$connection->fetchAll(sprintf('SELECT CAST(a AS text) a, CAST(b AS text) b FROM %s r WHERE NOT guard_cut AND NOT EXISTS (SELECT 1 FROM %s c WHERE c.id IN (r.a, r.b)) ORDER BY a, b LIMIT 1', self::$names->linkageDedupe('inp', 'review'), $clusters))[0] ?? null;
        self::assertNotNull($pair, 'no review pair of two unclustered rows');
        $linker = new Linker(self::$fuzzphony, self::$profiles, self::$weights, connection: self::$connection, writer: self::$connection);
        $linker->profile('inp')->asSystem()->decide(Coerce::int($pair['a']), Coerce::int($pair['b']), ReviewDecision::Same);
        self::drain();
        $after = self::clusters('inp');
        $a = Coerce::int($pair['a']);
        self::assertArrayHasKey($a, $after, 'the same decision merges the pair');
        self::assertSame($after[$a], $after[Coerce::int($pair['b'])] ?? -1);
    }

    public function testAFailedNewEventIsRetried(): void
    {
        $x = Coerce::int(self::$connection->fetchValue('SELECT min(id) FROM lk_person'));
        self::$connection->execute(sprintf("UPDATE fuzzphony_lkin_people SET indexed_at = indexed_at - interval '1 hour' WHERE id = %d", $x));
        $rows = self::$names->linkageDedupe('inp', 'rows');
        self::$connection->execute("CREATE OR REPLACE FUNCTION incfix_fail() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF NEW.id = $x AND NEW.fp IS NOT NULL THEN RAISE EXCEPTION 'once'; END IF; RETURN NEW; END \$\$");
        self::$connection->execute("CREATE TRIGGER incfix_fail BEFORE INSERT OR UPDATE ON $rows FOR EACH ROW EXECUTE FUNCTION incfix_fail()");
        try {
            self::assertGreaterThan(0, self::inc()->cycle('inp', null, 3600.0)->failures);
        } finally {
            self::$connection->execute("DROP TRIGGER incfix_fail ON $rows");
            self::$connection->execute('DROP FUNCTION incfix_fail()');
        }
        self::drain();
        self::assertSame(1, self::rows('inp', 'rows', "id = $x AND fp IS NOT NULL"), 'the failed row is processed by a later cycle');
    }

    public function testRowsThatAlwaysFailDoNotKeepTheOthersWaiting(): void
    {
        self::batch('inp');
        $rows = self::$names->linkageDedupe('inp', 'rows');
        $last = Coerce::int(self::$connection->fetchValue(sprintf('SELECT max(id) FROM %s', $rows)));
        self::$connection->execute(sprintf('UPDATE %1$s SET fp = NULL WHERE id = %2$d OR id IN (SELECT id FROM %1$s ORDER BY id LIMIT 500)', $rows, $last));
        // out of the window of the changed rows: only the marks lead to them
        self::$connection->execute("UPDATE fuzzphony_lkin_people SET indexed_at = indexed_at - interval '1 hour'");

        $this->whileEventsFail("NEW.id < $last", static function () use ($last): void {
            self::assertSame(500, self::inc()->cycle('inp', null, 3600.0)->failures, 'a page of rows that fail, each tried once');
            self::assertSame(1, self::rows('inp', 'rows', "id = $last AND fp IS NOT NULL"), 'the row behind them is processed');
        });
    }

    public function testARowThatKeepsFailingIsTriedAgainAfterAPauseThatGrows(): void
    {
        self::batch('inp');
        $rows = self::$names->linkageDedupe('inp', 'rows');
        $x = Coerce::int(self::$connection->fetchValue(sprintf('SELECT min(id) FROM %s', $rows)));
        self::$connection->execute("UPDATE $rows SET fp = NULL WHERE id = $x");
        self::$connection->execute("UPDATE fuzzphony_lkin_people SET indexed_at = indexed_at - interval '1 minute' WHERE id = $x");

        $this->whileEventsFail("NEW.id = $x", static function () use ($rows, $x): void {
            self::assertSame(1, self::failures());
            self::assertSame(1, self::failures(), 'a first failure can be a passing one: the next cycle tries again');

            // five failures in a row, the last one just now: the next try is 15 seconds away, also for the scan of the changed rows
            self::$connection->execute("UPDATE $rows SET fp_version = -5, seen_at = now() WHERE id = $x");
            self::assertSame(0, self::failures());
            self::assertSame(1, self::inc()->status('inp', null)['dirty'], 'it still counts as waiting');
            self::$connection->execute("UPDATE $rows SET seen_at = now() - interval '16 seconds' WHERE id = $x");
            self::assertSame(1, self::failures());
            self::assertSame(1, self::rows('inp', 'rows', "id = $x AND fp_version = -6"));

            // a change of the row itself is looked at right away
            self::$connection->execute("UPDATE fuzzphony_lkin_people SET indexed_at = clock_timestamp() WHERE id = $x");
            self::assertSame(1, self::failures());
            // and so is a decision about it, or a forced replay
            self::inc()->reset('inp', null, new \DateTimeImmutable('-1 minute'), true);
            self::assertSame(1, self::failures());
        });

        self::$connection->execute("UPDATE $rows SET seen_at = now() - interval '2 hours' WHERE id = $x");
        self::drain();
        self::assertSame(1, self::rows('inp', 'rows', "id = $x AND fp IS NOT NULL AND fp_version = 1"), 'processed once the fault is gone, the failures forgotten');
    }

    public function testADeleteThatFailsIsTriedOncePerCycle(): void
    {
        self::batch('inp');
        $rows = self::$names->linkageDedupe('inp', 'rows');
        $x = Coerce::int(self::$connection->fetchValue(sprintf('SELECT min(id) FROM %s', $rows)));
        self::$connection->execute("DELETE FROM lk_person WHERE id = $x");
        self::$connection->execute("DELETE FROM fuzzphony_lkin_people WHERE id = $x");
        self::$connection->execute("CREATE OR REPLACE FUNCTION incfix_delete() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'always'; END $$");
        self::$connection->execute("CREATE TRIGGER incfix_delete BEFORE DELETE ON $rows FOR EACH ROW EXECUTE FUNCTION incfix_delete()");
        try {
            self::assertSame(1, self::inc()->cycle('inp', null, 2.0)->failures, 'not again and again until the slice is over');
            self::assertSame(1, self::inc()->cycle('inp', null, 2.0)->failures, 'the next cycle tries it again');
        } finally {
            self::$connection->execute("DROP TRIGGER incfix_delete ON $rows");
            self::$connection->execute('DROP FUNCTION incfix_delete()');
        }
        self::$connection->execute("UPDATE $rows SET seen_at = now() - interval '2 hours' WHERE id = $x");
        self::drain();
        self::assertSame(0, self::rows('inp', 'rows', "id = $x"));
    }

    /** @phpstan-impure how many events of a whole cycle failed */
    private static function failures(): int
    {
        return self::inc()->cycle('inp', null, 3600.0)->failures;
    }

    /** @param \Closure(): void $work runs while every event of a row that matches $when fails (marking the row as failed still works) */
    private function whileEventsFail(string $when, \Closure $work): void
    {
        $rows = self::$names->linkageDedupe('inp', 'rows');
        self::$connection->execute("CREATE OR REPLACE FUNCTION incfix_always() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'always'; END $$");
        self::$connection->execute("CREATE TRIGGER incfix_always BEFORE INSERT OR UPDATE ON $rows FOR EACH ROW WHEN (NEW.fp IS NOT NULL AND $when) EXECUTE FUNCTION incfix_always()");
        try {
            $work();
        } finally {
            self::$connection->execute("DROP TRIGGER incfix_always ON $rows");
            self::$connection->execute('DROP FUNCTION incfix_always()');
        }
    }

    public function testABatchSwapKeepsADirtyMark(): void
    {
        self::drain();
        $x = Coerce::int(self::$connection->fetchValue('SELECT min(id) FROM lk_person'));
        self::$connection->execute(sprintf('UPDATE %s SET fp = NULL WHERE id = %d', self::$names->linkageDedupe('inp', 'rows'), $x));
        self::batch('inp');
        self::assertSame(1, self::rows('inp', 'rows', 'fp IS NULL'), 'the mark made during the run survives the swap');
        self::drain();
        self::assertSame(0, self::rows('inp', 'rows', 'fp IS NULL'));
    }

    public function testATenantScopedProfileWithAnEmptyIndexIsSkippedQuietly(): void
    {
        self::$connection->execute('TRUNCATE fuzzphony_lkin_tenants');
        $job = new LinkageIncrementalJob(self::inc(), clock: static fn(): float => 1000.0);
        self::assertStringNotContainsString('failed', (string) $job->run());
    }
    public function testTheStatusTheRunnerAndAResetWithoutForceSpeakForTheLedger(): void
    {
        self::drain();
        $status = self::inc()->status('inp', null);
        self::assertSame(self::$persons, $status['rows']);
        self::assertSame(0, $status['dirty']);
        self::assertNull($status['parked']);
        self::assertNotNull($status['watermark']);

        $id = Coerce::int(self::$connection->fetchValue('SELECT min(id) FROM lk_person'));
        self::$connection->execute("UPDATE lk_person SET name = 'Zzyzx Qwerty' WHERE id = :i", ['i' => $id]);
        self::$fuzzphony->reindex('lkin_people');
        $counts = self::inc()->events('inp', null, [(string) $id]);
        self::assertSame(1, array_sum($counts), 'one key, one event');
        $again = self::inc()->runner('inp', null)([(string) $id]);
        self::assertSame(1, array_sum($again));
        self::assertSame(0, self::inc()->status('inp', null)['dirty']);

        self::assertSame(0, self::inc()->reset('inp', null), 'without force nothing is marked dirty');
        self::assertNull(self::inc()->status('inp', null)['watermark'], 'the watermark is forgotten: the next cycle compares every row');

        try {
            self::inc()->status('inp', 'a');
            self::fail('a tenant on an index without tenants');
        } catch (InvalidQuery $e) {
            self::assertStringContainsString('inp', $e->getMessage() . 'inp');
        }
        $this->expectException(InvalidQuery::class);
        self::inc()->status('inp_t', null);
    }

    public function testAProfileWithoutActiveWeightsParksTheCycle(): void
    {
        $run = new IncrementalRun(self::$fuzzphony, self::$connection, self::$profiles, new InMemoryWeights());

        $result = $run->cycle('inp', null);

        self::assertSame('no active weights', $result->parked);
        self::assertSame('no active weights', self::$connection->fetchValue(sprintf('SELECT parked FROM %s', self::$names->linkageDedupe('inp', 'state'))));
        $this->expectException(\Fuzzphony\RecordLinkage\Exception\LinkageNotTrained::class);
        $run->runner('inp', null);
    }

    public function testACycleThatFindsTheTenantLockedReportsBusyAndDoesNothing(): void
    {
        $other = PostgresTestCase::connect();
        $key = DedupeRun::mutationLock(self::$names, 'inp', Weights::tenantKey(null));
        $other->fetchValue('SELECT pg_advisory_lock(hashtextextended(:k, 0))', ['k' => $key]);
        try {
            $result = self::inc()->cycle('inp', null);
            self::assertTrue($result->busy);
            self::assertSame(0, self::rows('inp', 'rows'), 'nothing was processed under the lock');
            self::assertSame(0, array_sum(self::inc()->events('inp', null, ['1'])), 'the keys of a locked tenant are not processed either');
        } finally {
            $other->fetchValue('SELECT pg_advisory_unlock(hashtextextended(:k, 0))', ['k' => $key]);
        }
        self::assertSame(self::$persons, self::drain());
    }

    public function testADeleteSweepThatFindsTheTenantLockedStaysDue(): void
    {
        self::drain();
        $sidecar = self::$names->sidecar(self::$fuzzphony->definition('lkin_people'));
        $id = Coerce::int(self::$connection->fetchValue(sprintf('SELECT min(id) FROM %s', $sidecar)));
        self::$connection->execute(sprintf('DELETE FROM %s WHERE id = :i', $sidecar), ['i' => $id]);
        $state = self::$names->linkageDedupe('inp', 'state');
        self::$connection->execute(sprintf('UPDATE %s SET deletes_at = NULL', $state));
        $other = PostgresTestCase::connect();
        $key = DedupeRun::mutationLock(self::$names, 'inp', Weights::tenantKey(null));
        $other->fetchValue('SELECT pg_advisory_lock(hashtextextended(:k, 0))', ['k' => $key]);
        try {
            self::assertSame(0, self::inc()->cycle('inp', null)->changed());
            self::assertNull(self::$connection->fetchValue(sprintf('SELECT deletes_at FROM %s', $state)), 'the sweep did not finish: it is still due');
        } finally {
            $other->fetchValue('SELECT pg_advisory_unlock(hashtextextended(:k, 0))', ['k' => $key]);
        }
        self::assertSame(1, self::inc()->cycle('inp', null)->counts['delete'] ?? 0);
        self::assertNotNull(self::$connection->fetchValue(sprintf('SELECT deletes_at FROM %s', $state)));
    }

    public function testThePlanOfTheIncrementalTablesIsIdempotent(): void
    {
        $plan = DedupeSchema::plan(self::$names, self::$profiles, self::$fuzzphony);
        $sql = implode("\n", array_map(static fn(\Fuzzphony\Core\Schema\Statement $s): string => $s->sql, $plan->statements));

        self::assertStringContainsString(self::$names->linkageDedupe('inp', 'membership_log'), $sql);
        self::assertStringContainsString('rows_next', $sql);
        $plan->apply(self::$connection);
        self::assertSame(0, self::rows('inp', 'rows'), 'applying the plan again keeps the (empty) ledger');
    }

    public function testTheIncrementalCommandRunsTheCyclesReplaysAndRefusesBadInput(): void
    {
        $command = new LinkageIncrementalCommand(self::inc(), self::$profiles);
        $tester = new CommandTester($command);
        self::assertSame(2, $tester->execute(["profile" => "inp", "--slice" => "0"]));
        self::assertStringContainsString("--slice takes a positive number of seconds.", $tester->getDisplay());
        self::assertSame(2, $tester->execute(["profile" => "inp", "--slice" => "soon"]));
        self::assertSame(2, $tester->execute(["profile" => "inp", "--since" => "not a date at all"]));
        self::assertStringContainsString("--since is not a date or time PHP can read.", $tester->getDisplay());
        self::assertSame(1, $tester->execute(["profile" => "nope"]));
        self::assertStringContainsString("unknown profile \"nope\"", $tester->getDisplay());
        self::assertSame(0, self::rows("inp", "rows"), "a refusal changed nothing");

        self::assertSame(0, $tester->execute(["profile" => "inp"]));
        self::assertMatchesRegularExpression("/Linkage \"inp\": \d+ new/", $tester->getDisplay());
        self::assertSame(self::$persons, self::rows("inp", "rows"));
        self::assertSame(0, $tester->execute(["profile" => "inp"]));
        self::assertStringContainsString("Linkage \"inp\": up to date", $tester->getDisplay());
        self::assertSame(0, $tester->execute(["profile" => "inp", "--since" => "-1 day", "--force" => true, "--slice" => "30"]));
        self::assertStringContainsString(self::$persons . " row(s) marked to be processed again.", $tester->getDisplay());
        self::assertStringContainsString("Linkage \"inp\":", $tester->getDisplay());

        self::assertSame(["inp", "inp_susp", "inp_t", "inp_cap", "inp_auto"], new CommandCompletionTester($command)->complete([""]));
    }

    public function testTheIncrementalCommandSaysWhenATenantIsParkedAndWhenAnEventFailed(): void
    {
        $tester = new CommandTester(new LinkageIncrementalCommand(self::inc(), self::$profiles));
        self::assertSame(1, $tester->execute(["profile" => "inp_cap"]));
        self::assertMatchesRegularExpression("/Linkage \"inp_cap\" is parked: backlog\.\s+\d+ changes wait; run bin\/console fuzzphony:linkage:dedupe inp_cap/", preg_replace("/\s*\n\s*/", " ", $tester->getDisplay()) ?? "");

        // per tenant on a tenant-scoped index
        self::assertSame(0, $tester->execute(["profile" => "inp_t", "--tenant" => "hu"]));
        self::assertStringContainsString("Linkage \"inp_t\" tenant hu:", $tester->getDisplay());
        self::assertStringNotContainsString("tenant en", $tester->getDisplay());

        $x = Coerce::int(self::$connection->fetchValue("SELECT min(id) FROM lk_person"));
        $rows = self::$names->linkageDedupe("inp", "rows");
        self::drain();
        self::$connection->execute(sprintf("UPDATE fuzzphony_lkin_people SET indexed_at = indexed_at - interval \x271 hour\x27 WHERE id = %d", $x));
        self::$connection->execute("CREATE OR REPLACE FUNCTION incfix_fail2() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN IF NEW.id = $x AND NEW.fp IS NOT NULL THEN RAISE EXCEPTION \x27once\x27; END IF; RETURN NEW; END $$");
        self::$connection->execute("CREATE TRIGGER incfix_fail2 BEFORE INSERT OR UPDATE ON $rows FOR EACH ROW EXECUTE FUNCTION incfix_fail2()");
        try {
            self::assertSame(1, $tester->execute(["profile" => "inp", "--since" => "-1 day", "--force" => true, "--slice" => "3600"]));
        } finally {
            self::$connection->execute("DROP TRIGGER incfix_fail2 ON $rows");
            self::$connection->execute("DROP FUNCTION incfix_fail2()");
        }
        self::assertMatchesRegularExpression("/\d+ event\(s\) failed: /", preg_replace("/\s*\n\s*/", " ", $tester->getDisplay()) ?? "");
    }

    public function testTheWhyAndSubjectCommandsShowTheMembershipTrailAndTheLedger(): void
    {
        self::drain();
        $linker = new Linker(self::$fuzzphony, self::$profiles, self::$weights, connection: self::$connection, writer: self::$connection);
        [$cluster, $members] = self::pick(self::clusters("inp"), 2, true);
        $member = $members[0];
        self::$connection->execute("INSERT INTO lk_person OVERRIDING SYSTEM VALUE SELECT 900005, locale, name, birth_name, mother_name, birth_place, birth_date, tax_id, entity_id, flags FROM lk_person WHERE id = :m", ["m" => $member]);
        self::$fuzzphony->refresh("lkin_people", [900005]);
        self::drain();

        $why = new CommandTester(new LinkageWhyCommand($linker));
        self::assertSame(0, $why->execute(["profile" => "inp", "key" => "900005"]));
        self::assertMatchesRegularExpression("/seq\s+at\s+action\s+cluster\s+event\s+other\s+P\s+weights\s+origin/", $why->getDisplay());
        self::assertMatchesRegularExpression("/join\s+" . $cluster . "\s+/", $why->getDisplay());
        self::assertStringContainsString((string) $member, $why->getDisplay());
        self::assertSame(0, $why->execute(["profile" => "inp", "key" => "900005", "--json" => true]));
        $json = json_decode($why->getDisplay(), true);
        self::assertIsArray($json);
        self::assertIsArray($json[0]);
        self::assertSame("join", $json[0]["action"]);
        self::assertSame(0, $why->execute(["profile" => "inp", "key" => "999999"]));
        self::assertStringContainsString("No incremental step: the row only ever was in batch clusters", $why->getDisplay());
        self::assertSame(1, $why->execute(["profile" => "nope", "key" => "1"]));
        self::assertStringContainsString("unknown profile", $why->getDisplay());
        self::assertSame(0, $why->execute(["profile" => "inp_t", "key" => "900005", "--tenant" => "hu"]));

        $subject = new CommandTester(new LinkageSubjectCommand($linker));
        self::assertSame(0, $subject->execute(["profile" => "inp", "key" => "900005"]));
        self::assertStringContainsString("Membership trail", $subject->getDisplay());
        self::assertStringContainsString("Incremental ledger: seen ", $subject->getDisplay());
        self::assertSame(1, $subject->execute(["profile" => "inp", "key" => "not-a-number"]));
    }
    public function testTheWorkerJobReportsFailedEventsAndACycleThatThrows(): void
    {
        $x = Coerce::int(self::$connection->fetchValue("SELECT min(id) FROM lk_person"));
        self::drain();
        self::$connection->execute(sprintf("UPDATE fuzzphony_lkin_people SET indexed_at = indexed_at - interval \x271 hour\x27 WHERE id = %d", $x));
        $rows = self::$names->linkageDedupe("inp", "rows");
        self::$connection->execute("UPDATE $rows SET fp = NULL WHERE id = $x");
        self::$connection->execute("CREATE OR REPLACE FUNCTION incfix_fail3() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN IF NEW.id = $x AND NEW.fp IS NOT NULL THEN RAISE EXCEPTION \x27once\x27; END IF; RETURN NEW; END $$");
        self::$connection->execute("CREATE TRIGGER incfix_fail3 BEFORE INSERT OR UPDATE ON $rows FOR EACH ROW EXECUTE FUNCTION incfix_fail3()");
        $state = self::$names->linkageDedupe("inp_susp", "state");
        $away = "fz_inp_state_away";
        self::$connection->execute("ALTER TABLE $state RENAME TO $away");
        $logged = [];
        $logger = new class ($logged) extends \Psr\Log\AbstractLogger {
            /** @param list<string> $logged */
            public function __construct(private array &$logged) {}

            #[\Override]
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->logged[] = (is_string($level) ? $level : "?") . ": " . $message;
            }
        };
        try {
            $report = (string) new LinkageIncrementalJob(self::inc(), logger: $logger, clock: static fn(): float => 1000.0)->run();
        } finally {
            self::$connection->execute("ALTER TABLE $away RENAME TO " . substr($state, (int) strrpos($state, ".") + ($state === "" ? 0 : (str_contains($state, ".") ? 1 : 0))));
            self::$connection->execute("DROP TRIGGER incfix_fail3 ON $rows");
            self::$connection->execute("DROP FUNCTION incfix_fail3()");
        }

        self::assertMatchesRegularExpression("/Linkage \"inp\" incremental: \d+ event\(s\) failed \(/", $report);
        self::assertStringContainsString("Linkage \"inp_susp\" incremental cycle failed: ", $report);
        self::assertContains("error: Linkage \"{profile}\" incremental cycle failed: {why}", $logged);
        self::assertContains("error: {label}: {n} event(s) failed", $logged);
    }
}
