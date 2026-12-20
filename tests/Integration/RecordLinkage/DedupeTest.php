<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageDedupeCommand;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\DedupeOptions;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Dedupe\Fingerprint;
use Fuzzphony\RecordLinkage\Dedupe\RunContext;
use Fuzzphony\RecordLinkage\Dedupe\ScorePartition;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Doctor\DedupeDoctor;
use Fuzzphony\RecordLinkage\Exception\DedupeRefused;
use Fuzzphony\RecordLinkage\Exception\LinkageNotTrained;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Lookup\Blocking;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Batch dedupe end to end on the generator's people (tools/linkage/generate.sql, 8 000 rows, seed 42), with the comparators' priors as
 * weights: consistency with match(), stable cluster ids, resume = an uninterrupted run, tenant separation, decisions (split, join,
 * conflicts, suspend), the erasure block list, hidden-field independence, the run lock and readers during a run. `entity_id` (the truth)
 * is read only by the measurements here.
 */
final class DedupeTest extends TestCase
{
    /** Seconds after which a parallel scoring run fails instead of waiting on idle child processes (a stalled suite is worse than a failed test). */
    private const int WORKER_TIMEOUT = 300;

    private const array PERSON = [
        'index' => 'lkdd_people', 'locales' => ['hu', 'en'],
        'compare' => [
            'name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'], 'mother_name' => 'person_name',
            'birth_date' => 'date', 'birth_place' => 'place', 'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id'],
        ],
        'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
        'thresholds' => ['match' => 0.95, 'review' => 0.5],
        'dedupe' => ['max_cluster_size' => 20],
    ];
    private const string SOURCE = "SELECT id, locale, name, birth_name, mother_name, birth_place, birth_date, regexp_replace(coalesce(tax_id, ''), '[^0-9]', '', 'g') AS tax_id, entity_id::text AS secret FROM lk_person";

    private static Connection $connection;
    private static Fuzzphony $fuzzphony;
    private static ProfileRegistry $profiles;
    private static InMemoryWeights $weights;
    private static Names $names;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$connection = PostgresTestCase::connect();
        LinkageGenerator::run(self::$connection, 8000, 42);
        self::wire(true);
    }

    /** The registry, profiles and weights; $setup also applies the schema, reindexes and creates the dedupe tables (the child process of a parallel run only reads). */
    private static function wire(bool $setup): void
    {
        $build = static function (string $name, bool $tenant = false, bool $secret = false): IndexDefinition {
            $b = IndexDefinition::builder($name)->fromQuery(self::SOURCE)
                ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('mother_name', 'C', fuzzy: true)->field('birth_place', 'C', fuzzy: true)
                ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('locale', 'string');
            if ($secret) {
                $b = $b->field('secret', 'D', fuzzy: true, granted: 'ROLE_SECRET'); // the truth itself, hidden: must change nothing
            }
            if ($tenant) {
                $b = $b->tenant('locale');
            }

            return $b->language('simple')->sync('manual')->build();
        };
        $indexes = [$build('lkdd_people'), $build('lkdd_tenants', tenant: true), $build('lkdd_secret', secret: true)];
        self::$fuzzphony = new Fuzzphony(new PostgresEngine(self::$connection), new IndexRegistry($indexes));
        if ($setup) {
            self::$fuzzphony->schema()->apply(self::$connection);
            foreach ($indexes as $index) {
                self::$fuzzphony->reindex($index->name);
            }
        }
        self::$profiles = new ProfileRegistry(self::$fuzzphony->registry());
        self::$profiles->register(ProfileLoader::fromArray('ddp', self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('ddp_resume', self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('ddp_par', self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('ddp_keys', self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('ddp_tenant', ['index' => 'lkdd_tenants'] + self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('ddp_secret', ['index' => 'lkdd_secret'] + self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('ddp_suspend', ['dedupe' => ['max_cluster_size' => 20, 'on_change' => 'suspend']] + self::PERSON), 'test');
        $capped = ['rules' => ['everything' => ['all' => ['name' => 'present'], 'cap' => 'non_match']]];
        $floored = ['rules' => ['everything' => ['all' => ['name' => 'present'], 'floor' => 'match']]];
        self::$profiles->register(ProfileLoader::fromArray('ddp_cap', $capped + self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('ddp_floor', $floored + self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('ddp_rules', self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('ddp_off', array_diff_key(self::PERSON, ['dedupe' => true])), 'test');
        self::$names = new Names();
        if ($setup) {
            DedupeSchema::plan(self::$names, self::$profiles, self::$fuzzphony)->apply(self::$connection);
            DedupeSchema::plan(self::$names, self::$profiles, self::$fuzzphony)->apply(self::$connection); // idempotent
        }
        self::$weights = new InMemoryWeights();
        $definition = self::$profiles->get('ddp');
        $weights = new Weights(1, Model::fromPriors(ComparatorFactory::build($definition, PackLoader::load($definition->locales)), 0.2));
        foreach (['ddp', 'ddp_resume', 'ddp_par', 'ddp_keys', 'ddp_secret', 'ddp_suspend', 'ddp_cap', 'ddp_floor', 'ddp_rules'] as $profile) {
            self::$weights->set($profile, null, $weights);
        }
        self::$weights->set('ddp_tenant', 'hu', $weights)->set('ddp_tenant', 'en', $weights);
    }

    /** Every test starts from no run, no decision and no erasure of any profile (the index and the generated people stay: they are what the tests read): none depends on what another one left. */
    #[\Override]
    protected function setUp(): void
    {
        foreach (self::$connection->fetchAll("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename ~ '^fuzzphony_lk_ddp.*__(keys|cand|veto|parts)_'") as $row) {
            self::$connection->execute('DROP TABLE IF EXISTS ' . Coerce::str($row['tablename']));
        }
        foreach (['ddp', 'ddp_resume', 'ddp_par', 'ddp_keys', 'ddp_tenant', 'ddp_secret', 'ddp_suspend', 'ddp_cap', 'ddp_floor', 'ddp_rules'] as $profile) {
            self::$connection->execute('TRUNCATE ' . implode(', ', array_map(static fn(string $o): string => self::$names->linkageDedupe($profile, $o), DedupeSchema::objects())) . ' RESTART IDENTITY');
            self::$connection->execute(sprintf('ALTER SEQUENCE %s RESTART', self::$names->linkageDedupe($profile, 'cluster_seq')));
        }
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        $tables = ['lk_person', 'lk_company', 'lk_corruption_rates', 'lk_h'];
        foreach (['ddp', 'ddp_resume', 'ddp_par', 'ddp_keys', 'ddp_tenant', 'ddp_secret', 'ddp_suspend', 'ddp_cap', 'ddp_floor', 'ddp_rules'] as $profile) {
            foreach (DedupeSchema::objects() as $object) {
                $tables[] = self::$names->linkageDedupe($profile, $object);
            }
            foreach (['keys', 'cand', 'veto', 'parts'] as $runtime) { // the run-time tables a failed run left
                foreach (self::$connection->fetchAll("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename LIKE :p", ['p' => 'fuzzphony_lk_' . $profile . '\_\_' . $runtime . '\_%']) as $row) {
                    $tables[] = Coerce::str($row['tablename']);
                }
            }
            self::$connection->execute(sprintf('DROP SEQUENCE IF EXISTS %s', self::$names->linkageDedupe($profile, 'cluster_seq')));
        }
        self::$connection->execute('DROP TABLE IF EXISTS ' . implode(', ', $tables) . ', ' . self::$names->linkageMeta() . ', ' . self::$names->linkageWeights() . ' CASCADE');
        foreach (['lkdd_people', 'lkdd_tenants', 'lkdd_secret'] as $index) {
            foreach (self::$fuzzphony->engine()->dropSchema(self::$fuzzphony->definition($index))->statements as $statement) {
                self::$connection->execute($statement->sql);
            }
        }
        self::$connection->execute('DISCARD TEMP');
    }

    private static function runner(): DedupeRun
    {
        return new DedupeRun(self::$fuzzphony, self::$connection, self::$profiles, self::$weights);
    }

    /** A completed run of the profile (and tenant) when none is there: each test makes the state it reads, whatever ran before it. */
    private static function ensure(string $profile, ?string $tenant = null): void
    {
        if (Coerce::int(self::$connection->fetchValue(sprintf("SELECT count(*) FROM %s WHERE status = 'done'", self::$names->linkageDedupe($profile, 'runs')))) === 0) {
            self::runner()->run($profile, $tenant);
        }
    }

    /**
     * The clusters of the uninterrupted run of 'ddp': made here when no earlier test left them (a test run that skips or reorders tests).
     *
     * @return array<int, int> member id => cluster id
     */
    private static function reference(): array
    {
        if (self::clusters('ddp') === []) {
            self::runner()->run('ddp', null);
        }

        return self::clusters('ddp');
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

    public function testARunClustersTheTruthWellAndAgreesWithLookup(): void
    {
        $result = self::runner()->run('ddp', null);
        $stats = $result->stats;

        self::assertSame('done', $result->status);
        self::assertSame(6000, $stats['rows']);
        self::assertGreaterThan(0, $stats['clusters']);
        self::assertLessThanOrEqual(20, $stats['largest_cluster'], 'no cluster above the cap');
        self::assertSame($stats['clustered_rows'], count(self::clusters('ddp')));
        self::assertSame('{}', Coerce::str(self::$connection->fetchValue(sprintf('SELECT CAST(cursor AS text) FROM %s WHERE run_id = :r', self::$names->linkageDedupe('ddp', 'runs')), ['r' => $result->runId])), 'the cursor (a key) is cleared at the end');
        self::assertSame(0, Coerce::int(self::$connection->fetchValue("SELECT count(*) FROM pg_tables WHERE tablename LIKE 'fuzzphony_lk_ddp\\_\\_keys\\_%' OR tablename LIKE 'fuzzphony_lk_ddp\\_\\_cand\\_%'")), 'the run-time tables are dropped');

        // pairwise precision and recall against the truth, at the cluster level
        $truth = self::$connection->fetchAll(sprintf('SELECT CAST(c.id AS text) AS id, c.cluster_id, p.entity_id FROM %s c JOIN lk_person p ON p.id = c.id', self::$names->linkageDedupe('ddp', 'clusters')));
        $byCluster = [];
        foreach ($truth as $row) {
            $byCluster[Coerce::int($row['cluster_id'])][] = Coerce::int($row['entity_id']);
        }
        $predicted = $correct = 0;
        foreach ($byCluster as $entities) {
            $n = count($entities);
            $predicted += $n * ($n - 1) / 2;
            foreach (array_count_values($entities) as $k) {
                $correct += $k * ($k - 1) / 2;
            }
        }
        $true = Coerce::int(self::$connection->fetchValue('SELECT sum(n * (n - 1) / 2) FROM (SELECT count(*) AS n FROM lk_person GROUP BY entity_id) g'));
        self::assertGreaterThan(0.9, $correct / $predicted, 'pairwise precision');
        self::assertGreaterThan(0.75, $correct / $true, 'pairwise recall');

        // every stored pair has exactly the probability match() gives row b for a probe of row a's values
        $linker = new Linker(self::$fuzzphony, self::$profiles, self::$weights);
        $pairs = self::$connection->fetchAll(sprintf("SELECT CAST(a AS text) AS a, CAST(b AS text) AS b, probability FROM %s WHERE verdict IN ('m', 'r') ORDER BY md5(CAST(a AS text) || CAST(b AS text)) LIMIT 150", self::$names->linkageDedupe('ddp', 'pairs')));
        $checked = 0;
        foreach ($pairs as $pair) {
            $row = self::$connection->fetchAll('SELECT z_name, z_mother_name, to_char(f_birth_date, \'YYYY-MM-DD\') AS birth_date, z_birth_place, f_tax_id FROM fuzzphony_lkdd_people WHERE id = :id', ['id' => Coerce::int($pair['a'])])[0] ?? null;
            if ($row === null) {
                continue;
            }
            $probe = array_filter(['name' => $row['z_name'], 'mother_name' => $row['z_mother_name'], 'birth_date' => $row['birth_date'], 'birth_place' => $row['z_birth_place'], 'tax_id' => $row['f_tax_id']], static fn(mixed $v): bool => is_string($v) && trim($v) !== '');
            $found = $linker->profile('ddp')->asSystem()->unlogged()->includeNonMatches()->limit(100)->match($probe);
            foreach ($found->candidates as $candidate) {
                if ((string) $candidate->id === $pair['b']) {
                    self::assertEqualsWithDelta($candidate->probability, Coerce::float($pair['probability']), 1e-6, 'pair ' . Coerce::str($pair['a']) . '-' . Coerce::str($pair['b']));
                    ++$checked;
                }
            }
        }
        self::assertGreaterThan(50, $checked, 'stored pairs the lookup finds too (the set-based blocking pairs more widely: a year off by any amount, prefixes)');
    }

    public function testACapRuleVetoesAndAFloorRuleLiftsInTheDedupeLikeInALookup(): void
    {
        $capped = self::runner()->run('ddp_cap', null);
        self::assertSame(0, Coerce::int(self::$connection->fetchValue(sprintf('SELECT count(*) FROM %s', self::$names->linkageDedupe('ddp_cap', 'pairs')))), 'a vetoed pair is neither stored nor queued');
        self::assertSame(0, $capped->stats['clusters'] ?? 0, 'and merges nothing');
        $floored = self::runner()->run('ddp_floor', null);
        $verdicts = self::$connection->fetchAll(sprintf('SELECT verdict, count(*) AS n FROM %s GROUP BY verdict', self::$names->linkageDedupe('ddp_floor', 'pairs')));
        self::assertSame([['verdict' => 'm']], array_map(static fn(array $r): array => ['verdict' => $r['verdict']], $verdicts), 'every pair the rule lifts is a match');
        self::assertGreaterThan(0, $floored->stats['clusters']);
    }

    public function testARunResumesOnlyUnderTheRulesItStartedWith(): void
    {
        $kill = static function (string $phase): void {
            if ($phase === 'score') {
                throw new \RuntimeException('killed');
            }
        };
        try {
            self::runner()->run('ddp_rules', null, new DedupeOptions(batch: 1500), $kill);
            self::fail('the run was killed');
        } catch (\RuntimeException) {
        }
        $changed = new ProfileRegistry(self::$fuzzphony->registry());
        $changed->register(ProfileLoader::fromArray('ddp_rules', ['rules' => ['x' => ['all' => ['name' => 'present'], 'cap' => 'review']]] + self::PERSON), 'test');
        try {
            new DedupeRun(self::$fuzzphony, self::$connection, $changed, self::$weights)->run('ddp_rules', null, new DedupeOptions(resume: true));
            self::fail('a changed rule set must not resume');
        } catch (DedupeRefused $e) {
            self::assertStringContainsString('rules or thresholds', $e->getMessage());
        }
        self::assertSame('done', self::runner()->run('ddp_rules', null, new DedupeOptions(resume: true))->status);
    }

    public function testARerunOnUnchangedDataKeepsEveryClusterId(): void
    {
        $before = self::reference();
        $result = self::runner()->run('ddp', null);

        self::assertSame($before, self::clusters('ddp'));
        self::assertSame(0, $result->stats['ids_new']);
        self::assertSame(0, $result->stats['ids_retired']);
        self::assertSame(1, Coerce::int(self::$connection->fetchValue(sprintf('SELECT count(DISTINCT run_id) FROM %s', self::$names->linkageDedupe('ddp', 'pairs')))), 'only the last run keeps its pairs');
    }

    public function testAResumedRunGivesTheSameClustersAsAnUninterruptedOne(): void
    {
        $calls = 0;
        $kill = static function (string $phase) use (&$calls): void {
            if ($phase === 'score' && ++$calls === 2) {
                throw new \RuntimeException('killed');
            }
        };
        try {
            self::runner()->run('ddp_resume', null, new DedupeOptions(batch: 1500), $kill);
            self::fail('the run was killed');
        } catch (\RuntimeException $e) {
            self::assertSame('killed', $e->getMessage());
        }
        $runs = self::$names->linkageDedupe('ddp_resume', 'runs');
        self::assertSame('failed', self::$connection->fetchValue(sprintf('SELECT status FROM %s', $runs)));
        self::assertStringContainsString('RuntimeException', Coerce::str(self::$connection->fetchValue(sprintf('SELECT CAST(stats AS text) FROM %s', $runs))));
        self::assertSame([], self::clusters('ddp_resume'), 'nothing is visible before the swap');
        try {
            self::runner()->run('ddp_resume', null);
            self::fail('an unfinished run needs --resume or --restart');
        } catch (DedupeRefused $e) {
            self::assertStringContainsString('--resume', $e->getMessage());
        }
        // a crash empties UNLOGGED tables: the resume notices it and redoes what is gone
        $run = Coerce::int(self::$connection->fetchValue(sprintf('SELECT run_id FROM %s', $runs)));
        self::$connection->execute(sprintf('TRUNCATE %s', self::$names->linkageDedupe('ddp_resume', 'cand_' . $run)));
        $calls = 0;
        try {
            self::runner()->run('ddp_resume', null, new DedupeOptions(batch: 1500, resume: true), $kill);
            self::fail('killed again');
        } catch (\RuntimeException) {
            self::assertSame('score', self::$connection->fetchValue(sprintf("SELECT cursor->>'phase' FROM %s", $runs)));
        }
        // the second crash takes only the vetoes: the scoring starts over, the candidates stay
        self::$connection->execute(sprintf('TRUNCATE %s', self::$names->linkageDedupe('ddp_resume', 'veto_' . $run)));

        $result = self::runner()->run('ddp_resume', null, new DedupeOptions(batch: 1500, resume: true));
        self::assertSame($run, $result->runId);
        self::assertSame('done', $result->status);
        self::assertSame(self::reference(), self::clusters('ddp_resume'), 'byte-identical clusters (ids from a fresh sequence in the same order)');
        $pairs = static fn(string $p): array => self::$connection->fetchAll(sprintf('SELECT CAST(a AS text) AS a, CAST(b AS text) AS b, probability, verdict, CAST(levels AS text) AS l FROM %s ORDER BY a, b', self::$names->linkageDedupe($p, 'pairs')));
        self::assertSame($pairs('ddp'), $pairs('ddp_resume'));
    }

    /** The child of the parallel scoring tests: scores one partition of ddp_par (or dies at once, to fail the run). */
    public static function partChild(string $spec, bool $fail, bool $hang = false): void
    {
        if ($fail) {
            exit(3);
        }
        if ($hang) {
            sleep(120);
            exit(0);
        }
        self::$connection = PostgresTestCase::connect();
        // a child that waits on a lock held by the parent must fail (and so fail the run) rather than sit idle
        self::$connection->execute("SET lock_timeout = '60s'");
        self::$names = new Names();
        self::wire(false);
        self::runner()->scorePart('ddp_par', null, ScorePartition::parse($spec), new DedupeOptions(batch: 1500));
    }

    /** @return \Closure(int, int): list<string> the argv of the child scoring a partition; $failing: the partition (0-based) whose child dies */
    private static function worker(?int $failing = null, int &$started = 0, ?int $hanging = null): \Closure
    {
        return static function (int $part, int $of) use ($failing, $hanging, &$started): array {
            ++$started;

            return array_values(array_filter([\PHP_BINARY, __DIR__ . '/dedupe_part_child.php', ($part + 1) . '/' . $of, $part === $failing ? 'fail' : ($part === $hanging ? 'hang' : null)]));
        };
    }

    /** @return array{list<array<string, mixed>>, list<array<string, mixed>>, array<string, mixed>} the stored pairs, the review queue and the run's stats (without the timings), ordered */
    private static function stored(string $profile): array
    {
        $pairs = self::$connection->fetchAll(sprintf('SELECT CAST(a AS text) AS a, CAST(b AS text) AS b, probability, verdict, CAST(levels AS text) AS l, weights_version FROM %s ORDER BY a, b', self::$names->linkageDedupe($profile, 'pairs')));
        $review = self::$connection->fetchAll(sprintf('SELECT CAST(a AS text) AS a, CAST(b AS text) AS b, probability, CAST(levels AS text) AS l, guard_cut, previous FROM %s ORDER BY a, b', self::$names->linkageDedupe($profile, 'review')));
        $stats = RunContext::decode(Coerce::str(self::$connection->fetchValue(sprintf("SELECT CAST(stats AS text) FROM %s WHERE status = 'done'", self::$names->linkageDedupe($profile, 'runs')))));
        unset($stats['seconds'], $stats['error']); // the timings, and the class of an earlier failure a resumed run keeps

        return [$pairs, $review, $stats];
    }

    public function testParallelScoringGivesTheSerialOutput(): void
    {
        $reference = self::reference();
        $started = 0;
        $result = self::runner()->run('ddp_par', null, new DedupeOptions(batch: 1500, workers: 3, workerCommand: self::worker(null, $started), workerTimeout: self::WORKER_TIMEOUT));
        self::assertSame('done', $result->status);
        self::assertSame(3, $started);
        self::assertSame($reference, self::clusters('ddp_par'));
        self::assertSame(self::stored('ddp'), self::stored('ddp_par'), 'pairs, review queue and stats are the serial ones');
        self::assertGreaterThan(0, Coerce::int(self::$connection->fetchValue(sprintf("SELECT count(*) FROM %s WHERE verdict = 'm'", self::$names->linkageDedupe('ddp_par', 'pairs')))));
    }

    public function testAFailedWorkerFailsTheRunAndAResumeScoresOnlyTheUnfinishedPartitions(): void
    {
        $reference = self::reference();
        $started = 0;
        try {
            self::runner()->run('ddp_par', null, new DedupeOptions(batch: 1500, workers: 3, workerCommand: self::worker(1, $started), workerTimeout: self::WORKER_TIMEOUT));
            self::fail('a worker died');
        } catch (DedupeRefused $e) {
            self::assertStringContainsString('worker 2 of 3 failed', $e->getMessage());
            self::assertStringContainsString('--resume', $e->getMessage());
        }
        $runs = self::$names->linkageDedupe('ddp_par', 'runs');
        self::assertSame('failed', self::$connection->fetchValue(sprintf('SELECT status FROM %s', $runs)));
        $run = Coerce::int(self::$connection->fetchValue(sprintf('SELECT run_id FROM %s', $runs)));
        $parts = self::$names->linkageDedupe('ddp_par', 'parts_' . $run);
        $done = Coerce::int(self::$connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE done', $parts)));
        self::assertLessThan(3, $done);
        self::assertSame([], self::clusters('ddp_par'), 'nothing is visible before the swap');
        $started = 0;
        $result = self::runner()->run('ddp_par', null, new DedupeOptions(batch: 1500, resume: true, workers: 3, workerCommand: self::worker(null, $started), workerTimeout: self::WORKER_TIMEOUT));
        self::assertSame($run, $result->runId);
        self::assertSame(3 - $done, $started, 'only the unfinished partitions are scored again');
        self::assertSame($reference, self::clusters('ddp_par'));
        self::assertSame(self::stored('ddp'), self::stored('ddp_par'));
    }

    public function testAHungWorkerPastTheTimeoutFailsTheRunReleasesTheLockAndSwapsNothing(): void
    {
        $reference = self::reference();
        $start = microtime(true);
        try {
            self::runner()->run('ddp_par', null, new DedupeOptions(batch: 1500, workers: 3, workerCommand: self::worker(null, hanging: 1), workerTimeout: 8));
            self::fail('a worker hung');
        } catch (DedupeRefused $e) {
            self::assertStringContainsString('worker timeout of 8 seconds', $e->getMessage());
        }
        self::assertLessThan(60, microtime(true) - $start);
        self::assertSame('failed', self::$connection->fetchValue(sprintf('SELECT status FROM %s', self::$names->linkageDedupe('ddp_par', 'runs'))));
        self::assertSame([], self::clusters('ddp_par'), 'nothing is visible before the swap');
        $result = self::runner()->run('ddp_par', null, new DedupeOptions(batch: 1500, resume: true, workers: 3, workerCommand: self::worker(), workerTimeout: self::WORKER_TIMEOUT));
        self::assertGreaterThan(0, $result->runId, 'the lock was released: the resume runs');
        self::assertSame($reference, self::clusters('ddp_par'));
    }

    public function testAResumeWithAnotherWorkerCountOrSerialScoresAgainCleanAndTheOutputIsTheSame(): void
    {
        $reference = self::reference();
        try {
            self::runner()->run('ddp_par', null, new DedupeOptions(batch: 1500, workers: 3, workerCommand: self::worker(2), workerTimeout: self::WORKER_TIMEOUT));
            self::fail('a worker died');
        } catch (DedupeRefused) {
        }
        $started = 0;
        try {
            self::runner()->run('ddp_par', null, new DedupeOptions(batch: 1500, resume: true, workers: 2, workerCommand: self::worker(0, $started), workerTimeout: self::WORKER_TIMEOUT));
            self::fail('a worker died again');
        } catch (DedupeRefused) {
            self::assertSame(2, $started, 'another worker count: every partition of the new split');
        }
        $result = self::runner()->run('ddp_par', null, new DedupeOptions(batch: 1500, resume: true)); // serial now
        self::assertSame('done', $result->status);
        self::assertSame($reference, self::clusters('ddp_par'));
        self::assertSame(self::stored('ddp'), self::stored('ddp_par'));
    }

    public function testTheApiRefusesWorkersWithoutAWorkerCommand(): void
    {
        $this->expectException(\Fuzzphony\Core\Exception\InvalidConfiguration::class);
        $this->expectExceptionMessage('serially');
        new DedupeOptions(workers: 2);
    }

    public function testACrashInTheKeyPhaseRedoesThePhaseOnResume(): void
    {
        $calls = 0;
        $kill = static function (string $phase) use (&$calls): void {
            if ($phase === 'keys' && ++$calls === 2) {
                throw new \RuntimeException('killed');
            }
        };
        try {
            self::runner()->run('ddp_keys', null, new DedupeOptions(batch: 1500), $kill);
            self::fail('the run was killed');
        } catch (\RuntimeException) {
        }
        $runs = self::$names->linkageDedupe('ddp_keys', 'runs');
        $run = Coerce::int(self::$connection->fetchValue(sprintf('SELECT run_id FROM %s', $runs)));
        self::$connection->execute(sprintf('TRUNCATE %s', self::$names->linkageDedupe('ddp_keys', 'keys_' . $run))); // a crash empties UNLOGGED tables

        $result = self::runner()->run('ddp_keys', null, new DedupeOptions(batch: 1500, resume: true));
        self::assertSame('done', $result->status);
        self::assertSame(6000, $result->stats['rows'], 'every row keyed again, not only those after the cursor');
        self::assertSame(self::reference(), self::clusters('ddp_keys'));
        $veto = self::$connection->fetchValue("SELECT count(*) FROM pg_tables WHERE tablename LIKE 'fuzzphony_lk_ddp_keys\_\_veto\_%'");
        self::assertSame(0, Coerce::int($veto), 'the run-time tables (and their indexes) are gone');
    }

    public function testACrashInTheSwapPhaseClustersAgainOnResume(): void
    {
        $kill = static function (string $phase): void {
            if ($phase === 'swap') {
                throw new \RuntimeException('killed');
            }
        };
        try {
            self::runner()->run('ddp_keys', null, new DedupeOptions(batch: 1500), $kill);
            self::fail('the run was killed');
        } catch (\RuntimeException) {
        }

        $result = self::runner()->run('ddp_keys', null, new DedupeOptions(batch: 1500, resume: true));

        self::assertSame('done', $result->status);
        self::assertSame(self::reference(), self::clusters('ddp_keys'));
    }

    public function testAnErasedKeyNeverReentersThroughADecisionAndStaleRuntimeTablesAreDropped(): void
    {
        self::ensure('ddp_keys');
        $t = static fn(string $o): string => self::$names->linkageDedupe('ddp_keys', $o);
        // a "same" decision between two rows, then key 2 erased before the run (or restored from a backup and imported later)
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, decision, actor) VALUES ('', 1, 2, 's', 'test')", $t('decisions')));
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, digest, actor, reason, at) VALUES ('', %s, 'test', 'test', now() - interval '1 day')", $t('erased'), Fingerprint::digestSql(sprintf("(SELECT value FROM %s WHERE name = 'salt')", self::$names->linkageMeta()), "''", "'2'")));
        // a crash after the last swap's commit left its run-time tables
        $last = Coerce::int(self::$connection->fetchValue(sprintf("SELECT max(run_id) FROM %s WHERE status = 'done'", $t('runs'))));
        self::$connection->execute(sprintf('CREATE UNLOGGED TABLE %s (x int)', $t('cand_' . $last)));
        try {
            $result = self::runner()->run('ddp_keys', null);
            $in = array_column(self::$connection->fetchAll(sprintf("SELECT CAST(id AS text) AS id FROM %s WHERE tenant = '' AND id IN (1, 2)", $t('clusters'))), 'id');
            self::assertNotContains('2', $in, 'the erased key is in no cluster');
            self::assertSame(0, $result->stats['decisions'], 'a decision naming an erased key is not even read');
            self::assertSame(0, Coerce::int(self::$connection->fetchValue('SELECT count(*) FROM pg_tables WHERE tablename = :t', ['t' => 'fuzzphony_lk_ddp_keys__cand_' . $last])), 'the stale run-time table is dropped');
            self::assertSame(0, $result->stats['ids_changed'], 'no kept cluster id changed its members');
        } finally {
            self::$connection->execute(sprintf("DELETE FROM %s WHERE actor = 'test'", $t('erased')));
            self::$connection->execute(sprintf("DELETE FROM %s WHERE actor = 'test'", $t('decisions')));
        }
    }

    public function testNoClusterCrossesTenantsAndEachTenantIsItsOwnRun(): void
    {
        $runner = self::runner();
        self::assertSame(['en', 'hu'], $runner->tenants('ddp_tenant'));
        self::assertSame([], $runner->tenants('ddp'));
        foreach ($runner->tenants('ddp_tenant') as $tenant) {
            self::assertSame('done', $runner->run('ddp_tenant', $tenant)->status);
        }
        $mixed = self::$connection->fetchValue(sprintf('SELECT count(*) FROM (SELECT c.cluster_id FROM %s c JOIN lk_person p ON p.id = c.id GROUP BY c.cluster_id HAVING count(DISTINCT p.locale) > 1 OR count(DISTINCT c.tenant) > 1) x', self::$names->linkageDedupe('ddp_tenant', 'clusters')));
        self::assertSame(0, Coerce::int($mixed));
        $wrong = self::$connection->fetchValue(sprintf("SELECT count(*) FROM %s c JOIN lk_person p ON p.id = c.id WHERE c.tenant <> 'string:' || p.locale", self::$names->linkageDedupe('ddp_tenant', 'clusters')));
        self::assertSame(0, Coerce::int($wrong));
        self::assertSame(0, Coerce::int(self::$connection->fetchValue(sprintf('SELECT count(*) FROM %s r JOIN lk_person a ON a.id = r.a JOIN lk_person b ON b.id = r.b WHERE a.locale <> b.locale', self::$names->linkageDedupe('ddp_tenant', 'pairs')))));

        $this->expectException(InvalidQuery::class);
        $runner->run('ddp_tenant', null);
    }

    public function testAHiddenFieldChangesNothingStored(): void
    {
        self::runner()->run('ddp_secret', null);
        if (self::clusters('ddp') === []) {
            self::runner()->run('ddp', null);
        }
        $pairs = static fn(string $p): array => self::$connection->fetchAll(sprintf('SELECT CAST(a AS text) AS a, CAST(b AS text) AS b, probability, verdict, CAST(levels AS text) AS l FROM %s ORDER BY a, b', self::$names->linkageDedupe($p, 'pairs')));
        $members = static fn(string $p): array => array_values(array_map(static fn(array $r): string => Coerce::str($r['m']), self::$connection->fetchAll(sprintf("SELECT string_agg(CAST(id AS text), ',' ORDER BY id) AS m FROM %s GROUP BY cluster_id ORDER BY 1", self::$names->linkageDedupe($p, 'clusters')))));

        self::assertSame($pairs('ddp'), $pairs('ddp_secret'), 'the granted field (here the truth itself) is never read');
        self::assertSame($members('ddp'), $members('ddp_secret'));
    }

    public function testDecisionsSplitJoinAndConflictsResolveDifferentWins(): void
    {
        $clusters = self::reference();
        $by = [];
        foreach ($clusters as $id => $cluster) {
            $by[$cluster][] = $id;
        }
        $pairsOf = array_values(array_filter($by, static fn(array $m): bool => count($m) === 2));
        self::assertGreaterThanOrEqual(6, count($pairsOf));
        [$split, $j1, $j2] = $pairsOf;
        $decisions = self::$names->linkageDedupe('ddp', 'decisions');
        $put = static function (int $a, int $b, string $d) use ($decisions): void {
            self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, decision, actor) VALUES ('', :a, :b, :d, 'system:test')", $decisions), ['a' => min($a, $b), 'b' => max($a, $b), 'd' => $d]);
        };
        $put($split[0], $split[1], 'd');      // a "different" decision splits a cluster
        $put($j1[0], $j2[0], 's');            // a "same" decision joins two clusters
        // same A-B, same B-C, different A-C (three rows of three other clusters): C stays out of {A, B}
        [$a, $b, $c] = [$pairsOf[3][0], $pairsOf[4][0], $pairsOf[5][0]];
        $put($a, $b, 's');
        $put($b, $c, 's');
        $put($a, $c, 'd');
        $put(990001, 990002, 's');            // rows that are gone: an orphan, skipped
        $result = self::runner()->run('ddp', null);
        $after = self::clusters('ddp');

        self::assertFalse(isset($after[$split[0]], $after[$split[1]]) && $after[$split[0]] === $after[$split[1]], 'split');
        self::assertSame($after[$j1[0]], $after[$j2[0]], 'joined');
        self::assertSame($after[$a], $after[$b]);
        self::assertNotSame($after[$a], $after[$c] ?? -1, '"different" wins over the chain of "same"');
        self::assertSame(1, $result->stats['decision_conflicts']);
        self::assertSame([6, 1], [$result->stats['decisions'], $result->stats['decisions_orphan']]);
        self::assertSame(0, Coerce::int(self::$connection->fetchValue(sprintf('SELECT count(*) FROM %s r JOIN %s d USING (tenant, a, b)', self::$names->linkageDedupe('ddp', 'review'), $decisions))), 'a decided pair is not in the review queue');
        self::assertGreaterThanOrEqual(1, Coerce::int(self::$connection->fetchValue(sprintf("SELECT count(*) FROM %s WHERE status = 'merged' AND successor = :s", self::$names->linkageDedupe('ddp', 'cluster_ids')), ['s' => $after[$j1[0]]])), 'the joined cluster\'s other id is merged into the survivor');
        self::assertGreaterThanOrEqual(1, $result->stats['ids_retired']);
        self::assertGreaterThanOrEqual(1, $result->stats['ids_changed'], 'the cluster that keeps its id lost members');
        // the cluster that kept most of its members kept its id
        self::assertContains($after[$j1[0]], [$clusters[$j1[0]], $clusters[$j2[0]]]);
        self::assertSame(6, Coerce::int(self::$connection->fetchValue(sprintf('SELECT count(*) FROM %s', $decisions))), 'a run never touches the decisions');
        self::$connection->execute(sprintf('DELETE FROM %s', $decisions));
    }

    public function testUnderSuspendAChangedRowSendsItsDecisionBackToReview(): void
    {
        self::runner()->run('ddp_suspend', null);
        $by = [];
        foreach (self::clusters('ddp_suspend') as $id => $cluster) {
            $by[$cluster][] = $id;
        }
        $pair = array_values(array_filter($by, static fn(array $m): bool => count($m) === 2))[0];
        $decisions = self::$names->linkageDedupe('ddp_suspend', 'decisions');
        // fingerprints of the rows as they are now: the decision applies; then one stored fingerprint is stale: suspended
        $salt = Coerce::str(self::$connection->fetchValue(sprintf("SELECT encode(value, 'hex') FROM %s WHERE name = 'salt'", self::$names->linkageMeta())));
        $definition = self::$profiles->get('ddp_suspend');
        [$select, $columns, $alt] = new Blocking(self::$fuzzphony->definition('lkdd_people'), self::$names, $definition, PackLoader::load($definition->locales))->select($definition->fields());
        $values = static function (int $id) use ($salt, $select, $columns, $alt, $definition): string {
            $r = self::$connection->fetchAll(sprintf('SELECT %s FROM fuzzphony_lkdd_people s WHERE s.id = :id', $select), ['id' => $id])[0];
            $list = [];
            foreach ($definition->fields() as $field) {
                $list[] = self::text($r[$columns[$field]]);
                if (isset($alt[$field])) {
                    $list[] = self::text($r[$alt[$field]]);
                }
            }

            return bin2hex(Fingerprint::of((string) hex2bin($salt), '', (string) $id, $list));
        };
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, decision, actor, fp_a, fp_b) VALUES ('', :a, :b, 'd', 'system:test', decode(:fa, 'hex'), decode(:fb, 'hex'))", $decisions), ['a' => $pair[0], 'b' => $pair[1], 'fa' => $values($pair[0]), 'fb' => $values($pair[1])]);
        $applied = self::runner()->run('ddp_suspend', null);
        self::assertSame(0, $applied->stats['decisions_changed'], 'the PHP fingerprint equals the SQL one');
        self::assertNotSame(self::clusters('ddp_suspend')[$pair[0]] ?? -1, self::clusters('ddp_suspend')[$pair[1]] ?? -2);

        self::$connection->execute(sprintf("UPDATE %s SET fp_a = decode('00', 'hex')", $decisions));
        $suspended = self::runner()->run('ddp_suspend', null);
        self::assertSame(1, $suspended->stats['decisions_suspended']);
        self::assertSame('d', self::$connection->fetchValue(sprintf('SELECT previous FROM %s WHERE a = :a AND b = :b', self::$names->linkageDedupe('ddp_suspend', 'review')), ['a' => $pair[0], 'b' => $pair[1]]));
        self::assertSame(self::clusters('ddp_suspend')[$pair[0]], self::clusters('ddp_suspend')[$pair[1]], 'not applied: the model decides again');

        // under the default (keep) the same stale decision is applied and counted as changed
        $keep = self::$names->linkageDedupe('ddp', 'decisions');
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, decision, actor, fp_a) VALUES ('', :a, :b, 'd', 'system:test', decode('00', 'hex'))", $keep), ['a' => $pair[0], 'b' => $pair[1]]);
        $kept = self::runner()->run('ddp', null);
        self::assertSame(1, $kept->stats['decisions_changed']);
        self::assertSame(0, $kept->stats['decisions_suspended']);
        self::$connection->execute(sprintf('DELETE FROM %s', $keep));
    }

    public function testAnErasedKeyNeverReentersAndAForgetDuringARunIsFiltered(): void
    {
        $members = self::reference();
        $victims = array_slice(array_keys($members), 0, 2);
        $erased = self::$names->linkageDedupe('ddp', 'erased');
        $erase = static function (string $key) use ($erased): void {
            self::$connection->execute(sprintf("INSERT INTO %s (tenant, digest, actor, reason) SELECT '', %s, 'system:test', 'erasure'", $erased, Fingerprint::digestSql(sprintf("(SELECT value FROM %s WHERE name = 'salt')", self::$names->linkageMeta()), "''", 'CAST(:k AS text)')), ['k' => $key]);
        };
        $erase((string) $victims[0]);
        // the second key is forgotten while the run is in its scoring phase: the swap filters it
        $once = false;
        self::runner()->run('ddp', null, new DedupeOptions(batch: 3000), static function (string $phase) use (&$once, $erase, $victims): void {
            if ($phase === 'score' && !$once) {
                $once = true;
                $erase((string) $victims[1]);
            }
        });
        foreach ($victims as $key) {
            foreach (['clusters' => 'id = :k', 'pairs' => 'a = :k OR b = :k', 'review' => 'a = :k OR b = :k'] as $table => $where) {
                self::assertSame(0, Coerce::int(self::$connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE %s', self::$names->linkageDedupe('ddp', $table), str_replace(':k', 'CAST(:k AS bigint)', $where)), ['k' => $key])), $table . ' of ' . $key);
            }
        }
        $salt = (string) hex2bin(Coerce::str(self::$connection->fetchValue(sprintf("SELECT encode(value, 'hex') FROM %s WHERE name = 'salt'", self::$names->linkageMeta()))));
        self::assertSame(bin2hex(Fingerprint::digest($salt, '', (string) $victims[0])), Coerce::str(self::$connection->fetchValue(sprintf("SELECT encode(digest, 'hex') FROM %s ORDER BY at LIMIT 1", $erased))), 'the PHP digest equals the SQL one');
        self::$connection->execute(sprintf('DELETE FROM %s', $erased));
    }

    public function testReadersSeeTheLastCompletedRunWhileARunRuns(): void
    {
        $before = self::reference();
        $seen = [];
        self::runner()->run('ddp', null, new DedupeOptions(batch: 2000), static function (string $phase) use (&$seen): void {
            $seen[] = self::clusters('ddp');
        });
        self::assertNotSame([], $seen);
        foreach ($seen as $snapshot) {
            self::assertSame($before, $snapshot);
        }
    }

    public function testTheRunIsRefusedWhenItCannotRun(): void
    {
        $other = PostgresTestCase::connect();
        $other->fetchValue('SELECT pg_advisory_lock(hashtextextended(:k, 0))', ['k' => "fuzzphony:public:linkage-dedupe:ddp_secret\x1f"]);
        try {
            self::runner()->run('ddp_secret', null);
            self::fail('a second run must be refused');
        } catch (DedupeRefused $e) {
            self::assertStringContainsString('already running', $e->getMessage());
        } finally {
            $other->fetchValue('SELECT pg_advisory_unlock(hashtextextended(:k, 0))', ['k' => "fuzzphony:public:linkage-dedupe:ddp_secret\x1f"]);
        }
        try {
            self::runner()->run('ddp_off', null);
            self::fail('a profile without dedupe');
        } catch (InvalidQuery $e) {
            self::assertStringContainsString('has no dedupe', $e->getMessage());
        }
        $untrained = new DedupeRun(self::$fuzzphony, self::$connection, self::$profiles, new InMemoryWeights());
        try {
            $untrained->run('ddp_secret', null, new DedupeOptions(restart: true));
            self::fail('untrained');
        } catch (LinkageNotTrained) {
            $this->addToAssertionCount(1);
        }
        // stale weights (another comparator set) are refused like a lookup's
        $stale = new InMemoryWeights()->set('ddp_secret', null, new Weights(3, new Model(0.1, ['name' => ['exact' => [0.9, 0.1]]])));
        try {
            new DedupeRun(self::$fuzzphony, self::$connection, self::$profiles, $stale)->run('ddp_secret', null);
            self::fail('stale');
        } catch (LinkageNotTrained $e) {
            self::assertStringContainsString('ddp_secret', $e->getMessage());
        }
        try {
            self::runner()->run('ddp', 'hu');
            self::fail('a tenant on an index without tenant scoping');
        } catch (InvalidQuery) {
            $this->addToAssertionCount(1);
        }
        // tables not applied yet
        self::$profiles->register(ProfileLoader::fromArray('ddp_bare', self::PERSON), 'test');
        try {
            self::runner()->run('ddp_bare', null);
            self::fail('no tables');
        } catch (DedupeRefused $e) {
            self::assertStringContainsString('schema --apply', $e->getMessage());
        }
        // an unfinished run whose weights changed since it started needs --restart
        $runs = self::$names->linkageDedupe('ddp_secret', 'runs');
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, weights_version, status, cursor) VALUES ('', 99, 'failed', '{\"phase\": \"keys\", \"last\": null, \"rows\": 0, \"keys\": 0}')", $runs));
        try {
            self::runner()->run('ddp_secret', null, new DedupeOptions(resume: true));
            self::fail('weights changed');
        } catch (DedupeRefused $e) {
            self::assertStringContainsString('--restart', $e->getMessage());
        }
        self::assertSame('done', self::runner()->run('ddp_secret', null, new DedupeOptions(restart: true))->status);
        self::assertSame('aborted', self::$connection->fetchValue(sprintf('SELECT status FROM %s WHERE weights_version = 99', $runs)));

        $this->expectException(InvalidQuery::class);
        new DedupeOptions(resume: true, restart: true);
    }

    public function testWeightsTrainedForOtherComparatorHashesAreRefused(): void
    {
        $definition = self::$profiles->get('ddp');
        $model = Model::fromPriors(ComparatorFactory::build($definition, PackLoader::load($definition->locales)), 0.2);
        $other = new InMemoryWeights()->set('ddp', null, new Weights(4, $model, ['name' => 'not-the-current-hash']));

        try {
            new DedupeRun(self::$fuzzphony, self::$connection, self::$profiles, $other)->run('ddp', null);
            self::fail('weights of other comparators');
        } catch (LinkageNotTrained $e) {
            self::assertStringContainsString('ddp', $e->getMessage());
        }
    }

    public function testAnOverlongValueIsNoProbeAndARowDeletedDuringTheRunIsSkipped(): void
    {
        self::ensure('ddp_tenant', 'hu');
        $sidecar = 'fuzzphony_lkdd_tenants';
        $clusters = self::$names->linkageDedupe('ddp_tenant', 'clusters');
        $long = Coerce::int(self::$connection->fetchValue(sprintf("SELECT min(id) FROM %s WHERE tenant = 'string:hu'", $clusters)));
        $gone = Coerce::int(self::$connection->fetchValue(sprintf("SELECT min(id) FROM %s WHERE tenant = 'string:hu' AND id > :l", $clusters), ['l' => $long]));
        self::$connection->execute(sprintf('CREATE TEMP TABLE dd_backup AS SELECT * FROM %s WHERE id IN (:a, :b)', $sidecar), ['a' => $long, 'b' => $gone]);
        try {
            // a stored value longer than a probe may be: match() could not probe with that row, neither does the run
            self::$connection->execute(sprintf("UPDATE %s SET z_mother_name = repeat('x', 300) WHERE id = :id", $sidecar), ['id' => $long]);
            $deleted = false;
            $result = self::runner()->run('ddp_tenant', 'hu', new DedupeOptions(batch: 500), static function (string $phase) use (&$deleted, $sidecar, $gone): void {
                if ($phase === 'keys' && !$deleted) {
                    $deleted = true;
                    self::$connection->execute(sprintf('DELETE FROM %s WHERE id = :id', $sidecar), ['id' => $gone]);
                }
            });
            self::assertGreaterThan(0, $result->stats['pairs_unprobed']);
            self::assertSame(0, Coerce::int(self::$connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE id = :id', $clusters), ['id' => $gone])), 'a row gone since the key phase is no member');
        } finally {
            self::$connection->execute(sprintf('DELETE FROM %s WHERE id IN (:a, :b)', $sidecar), ['a' => $long, 'b' => $gone]);
            self::$connection->execute(sprintf('INSERT INTO %s SELECT * FROM dd_backup', $sidecar));
            self::$connection->execute('DROP TABLE dd_backup');
        }
    }

    public function testADryRunLeavesTheLiveClustersAndNothingStoredHoldsAValue(): void
    {
        $before = self::reference();
        $result = self::runner()->run('ddp', null, new DedupeOptions(dryRun: true));
        self::assertSame('dry_run', $result->status);
        self::assertSame($before, self::clusters('ddp'));
        self::assertSame(0, Coerce::int(self::$connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE run_id = :r', self::$names->linkageDedupe('ddp', 'pairs')), ['r' => $result->runId])));
        // no name, place or id of the data in the run rows (stats and cursor are counts and phase names)
        $text = Coerce::str(self::$connection->fetchValue(sprintf("SELECT string_agg(CAST(cursor AS text) || CAST(stats AS text), ' ') FROM %s", self::$names->linkageDedupe('ddp', 'runs'))));
        $sample = self::$connection->fetchAll('SELECT name, tax_id FROM lk_person ORDER BY id LIMIT 50');
        foreach ($sample as $row) {
            foreach (explode(' ', mb_strtolower(Coerce::str($row['name']))) as $token) {
                if (mb_strlen($token) >= 4) {
                    self::assertStringNotContainsString($token, mb_strtolower($text));
                }
            }
        }
    }

    public function testTheCommandRunsEveryTenantAndRefusesBadInput(): void
    {
        $tester = new CommandTester(new LinkageDedupeCommand(self::runner(), self::$profiles));
        self::assertSame(0, $tester->execute(['profile' => 'ddp_tenant', '--batch' => '4000'], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]));
        $out = $tester->getDisplay();
        self::assertStringContainsString('tenant en', $out);
        self::assertStringContainsString('tenant hu', $out);
        self::assertStringContainsString('cluster ids', $out);
        self::assertStringContainsString('score:', $out, 'progress in verbose mode');
        self::assertSame(0, $tester->execute(['profile' => 'ddp_tenant', '--tenant' => 'hu', '--dry-run' => true]));
        self::assertStringContainsString('dry_run', $tester->getDisplay());
        self::assertSame(2, $tester->execute(['profile' => 'ddp', '--batch' => '0']));
        self::assertSame(1, $tester->execute(['profile' => 'ddp', '--resume' => true, '--restart' => true]));
        self::assertStringContainsString('exclude each other', $tester->getDisplay());
        self::assertSame(1, $tester->execute(['profile' => 'ddp_off']));
        self::assertSame(2, $tester->execute(['profile' => 'ddp', '--workers' => '0']));
        self::assertSame(2, $tester->execute(['profile' => 'ddp', '--workers' => 'x']));
        self::assertSame(1, $tester->execute(['profile' => 'ddp', '--score-part' => '9/2']));
        self::assertSame(1, $tester->execute(['profile' => 'ddp', '--score-part' => '1/2']), 'no running run to score a partition of');
        self::assertStringContainsString('No running dedupe run', $tester->getDisplay());

        $completion = new CommandCompletionTester(new LinkageDedupeCommand(self::runner(), self::$profiles));
        $suggested = $completion->complete(['']);
        self::assertContains('ddp', $suggested);
        self::assertNotContains('ddp_off', $suggested);
    }

    public function testTheDoctorReportsTablesRunsWeightsAndDecisions(): void
    {
        self::ensure('ddp_resume');
        $doctor = new DedupeDoctor(self::$connection, self::$names);
        self::assertSame([], $doctor->checks(self::$profiles->get('ddp_off')));
        $ok = $doctor->checks(self::$profiles->get('ddp_resume'));
        self::assertCount(1, $ok);
        self::assertSame(CheckStatus::Ok, $ok[0]->status);
        self::assertStringContainsString('clusters', $ok[0]->message);

        // tables missing; tables there but never run
        self::$profiles->register(ProfileLoader::fromArray('ddp_new', self::PERSON), 'test');
        $missing = $doctor->checks(self::$profiles->get('ddp_new'));
        self::assertSame(CheckStatus::Error, $missing[0]->status);
        self::assertStringContainsString('runs', $missing[0]->message);
        DedupeSchema::tables(self::$names, self::$profiles->get('ddp_new'), self::$fuzzphony->definition('lkdd_people'))->apply(self::$connection);
        $never = $doctor->checks(self::$profiles->get('ddp_new'));
        self::assertSame(CheckStatus::Warning, $never[0]->status);
        self::assertStringContainsString('no completed dedupe run', $never[0]->message);

        // an unfinished run (free lock: --resume; held lock: running), newer active weights, conflicts and skipped giant blocks
        $runs = self::$names->linkageDedupe('ddp_resume', 'runs');
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, status, cursor) VALUES ('', 'failed', '{\"phase\": \"score\"}')", $runs));
        $left = $doctor->checks(self::$profiles->get('ddp_resume'));
        self::assertSame(CheckStatus::Warning, $left[0]->status);
        self::assertStringContainsString('left failed in phase score', $left[0]->message);
        $other = PostgresTestCase::connect();
        $other->fetchValue('SELECT pg_advisory_lock(hashtextextended(:k, 0))', ['k' => "fuzzphony:public:linkage-dedupe:ddp_resume"]);
        self::assertSame(CheckStatus::Ok, $doctor->checks(self::$profiles->get('ddp_resume'))[0]->status);
        $other->fetchValue('SELECT pg_advisory_unlock(hashtextextended(:k, 0))', ['k' => "fuzzphony:public:linkage-dedupe:ddp_resume"]);
        self::$connection->execute(sprintf("DELETE FROM %s WHERE status = 'failed'", $runs));
        self::$connection->execute(sprintf("INSERT INTO %s (profile, tenant, version, active, index_name, rows_at_train, seed, params, stats) VALUES ('ddp_resume', '', 7, true, 'lkdd_people', 1, 1, '{}', '{}')", self::$names->linkageWeights()));
        self::$connection->execute(sprintf("UPDATE %s SET stats = stats || '{\"decision_conflicts\": 2, \"giant_blocks_skipped\": 3, \"edges\": 100, \"guard_cuts\": 15}' WHERE status = 'done'", $runs));
        $warn = $doctor->checks(self::$profiles->get('ddp_resume'));
        self::assertSame(CheckStatus::Warning, $warn[0]->status);
        foreach (['weights version 1, version 7 is active', 'conflict', 'skipped', 'cut 15 of 100'] as $part) {
            self::assertStringContainsString($part, $warn[0]->message);
        }
        self::$connection->execute(sprintf("DELETE FROM %s WHERE profile = 'ddp_resume'", self::$names->linkageWeights()));
        foreach (DedupeSchema::objects() as $object) {
            self::$connection->execute(sprintf('DROP TABLE IF EXISTS %s', self::$names->linkageDedupe('ddp_new', $object)));
        }
        self::$connection->execute(sprintf('DROP SEQUENCE IF EXISTS %s', self::$names->linkageDedupe('ddp_new', 'cluster_seq')));
    }

    public function testOneAddedRowKeepsTheOtherClustersIds(): void
    {
        self::runner()->run('ddp', null);
        $before = self::reference();
        $copy = array_key_first($before);
        $ids = self::$names->linkageDedupe('ddp', 'cluster_ids');
        self::$connection->execute('CREATE TEMP TABLE dd_copy AS SELECT * FROM fuzzphony_lkdd_people WHERE id = :id', ['id' => $copy]);
        self::$connection->execute('UPDATE dd_copy SET id = 900000');
        self::$connection->execute('INSERT INTO fuzzphony_lkdd_people SELECT * FROM dd_copy');
        try {
            $result = self::runner()->run('ddp', null);
            $after = self::clusters('ddp');
            self::assertSame($before, array_intersect_key($after, $before), 'every old member keeps its cluster id');
            self::assertSame($before[(int) $copy], $after[900000] ?? null, 'the duplicate joins the cluster of its twin');
            self::assertSame(0, $result->stats['ids_new']);
            self::assertSame(count(array_unique($after)), Coerce::int(self::$connection->fetchValue(sprintf("SELECT count(*) FROM %s WHERE status = 'active' AND cluster_id IN (SELECT cluster_id FROM %s)", $ids, self::$names->linkageDedupe('ddp', 'clusters')))));
        } finally {
            self::$connection->execute('DELETE FROM fuzzphony_lkdd_people WHERE id = 900000');
            self::$connection->execute('DROP TABLE dd_copy');
        }
        // the row is gone again: its cluster keeps its id, a cluster left with one row dissolves and its id is retired
        $back = self::runner()->run('ddp', null);
        self::assertSame($before, self::clusters('ddp'));
        self::assertSame(0, $back->stats['ids_new']);
    }

    private static function text(mixed $value): ?string
    {
        return $value === null ? null : Coerce::str($value);
    }
    public function testAWorkerThatEndsWithoutScoringItsPartitionFailsTheRun(): void
    {
        try {
            self::runner()->run("ddp_par", null, new DedupeOptions(batch: 1500, workers: 2, workerCommand: static fn(int $part, int $of): array => [\PHP_BINARY, "-r", "exit(0);"], workerTimeout: self::WORKER_TIMEOUT));
            self::fail("nobody scored a partition");
        } catch (DedupeRefused $e) {
            self::assertSame("A scoring worker ended without finishing its partition.", $e->getMessage());
        }
        self::assertSame("failed", self::$connection->fetchValue(sprintf("SELECT status FROM %s", self::$names->linkageDedupe("ddp_par", "runs"))));
    }

    public function testAPartitionScoredInTheProcessIsDoneOnceAndAnUnknownOneIsRefused(): void
    {
        $reference = self::reference();
        $refusals = [];
        $codes = [];
        $command = static function (int $part, int $of) use (&$refusals, &$codes): array {
            $options = new DedupeOptions(batch: 1500);
            $spec = ScorePartition::parse(($part + 1) . "/" . $of);
            self::runner()->scorePart("ddp_par", null, $spec, $options);
            self::runner()->scorePart("ddp_par", null, $spec, $options); // already done: nothing is scored again
            // the same thing through the console command a child process runs (prints nothing)
            $tester = new CommandTester(new LinkageDedupeCommand(self::runner(), self::$profiles));
            $codes[] = $tester->execute(["profile" => "ddp_par", "--score-part" => ($part + 1) . "/" . $of, "--batch" => "1500"]);
            self::assertSame("", $tester->getDisplay());
            if ($part === 0) {
                try {
                    self::runner()->scorePart("ddp_par", null, ScorePartition::parse("1/7"), $options);
                } catch (DedupeRefused $e) {
                    $refusals[] = $e->getMessage();
                }
                $active = self::$weights->active('ddp_par', null) ?? throw new \LogicException('no weights');
                $drifted = new InMemoryWeights()->set('ddp_par', null, new Weights($active->version + 1, $active->model));
                try {
                    new DedupeRun(self::$fuzzphony, self::$connection, self::$profiles, $drifted)->scorePart('ddp_par', null, ScorePartition::parse('1/' . $of), $options);
                } catch (DedupeRefused $e) {
                    $refusals[] = $e->getMessage();
                }
            }

            return [\PHP_BINARY, "-r", "exit(0);"];
        };
        $result = self::runner()->run("ddp_par", null, new DedupeOptions(batch: 1500, workers: 3, workerCommand: $command, workerTimeout: self::WORKER_TIMEOUT));

        self::assertSame("done", $result->status);
        self::assertSame($reference, self::clusters("ddp_par"));
        self::assertCount(2, $refusals);
        self::assertStringContainsString('is not in its score phase under the active weights', $refusals[1]);
        self::assertStringContainsString("is not set up: the run was restarted meanwhile.", $refusals[0]);
        self::assertSame([0, 0, 0], $codes);
    }
}
