<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageDecideCommand;
use Fuzzphony\Bundle\Command\LinkageDecideWhereCommand;
use Fuzzphony\Bundle\Command\LinkageReviewCommand;
use Fuzzphony\Core\Analytics\SearchRecord;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\AccessDenied;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Observability\NullMetricsCollector;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Grant;
use Fuzzphony\Engine\Postgres\Schema\GrantRole;
use Fuzzphony\Engine\Postgres\Schema\Grants;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Doctor\DecisionDoctor;
use Fuzzphony\RecordLinkage\Doctor\LinkageDoctor;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\LinkQuery;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Review\AuditChain;
use Fuzzphony\RecordLinkage\Review\BulkCriteria;
use Fuzzphony\RecordLinkage\Review\BulkOptions;
use Fuzzphony\RecordLinkage\Review\ReviewDecision;
use Fuzzphony\RecordLinkage\Review\ReviewPair;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Security\LinkAuthorizer;
use Fuzzphony\RecordLinkage\Weights\PostgresWeights;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use Fuzzphony\Tests\Support\ChildProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The review queue, decisions and clusterOf() end to end on a small tenant-scoped corpus with real dedupe runs: the gate (tenant,
 * authorization attributes, restricted viewers, forged keys), the stored decision (fingerprints, what the reviewer saw, the actor), the
 * audit hash chain (also under concurrent writers), idempotence, decisions applied at the next swap, on_change keep and suspend, conflicts.
 */
final class ReviewDecisionTest extends TestCase
{
    use LinkageFixture;
    private const array PROFILE = [
        'index' => 'lkrv_people', 'locales' => ['hu', 'en'],
        'compare' => [
            'name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'], 'mother_name' => 'person_name',
            'birth_place' => 'place', 'birth_date' => 'date', 'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id'],
        ],
        'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
        'thresholds' => ['match' => 0.9, 'review' => 0.3],
        'dedupe' => true,
    ];
    private const array PROFILES = ['rvp', 'rvp_suspend', 'rvp_quiet'];
    private const array FAMILIES = ['Kovács', 'Nagy', 'Szabó', 'Tóth', 'Horváth', 'Varga', 'Kiss', 'Molnár', 'Németh', 'Farkas'];
    private const array GIVENS = ['János', 'István', 'Éva', 'Mária', 'Péter', 'Anna', 'László', 'Katalin', 'Zoltán', 'Ilona'];
    private const array PLACES = ['Budapest', 'Debrecen', 'Szeged', 'Pécs', 'Győr'];

    private static Connection $connection;
    private static Names $names;


    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$connection = PostgresTestCase::connect();
        self::$names = new Names();
        self::dropAll();
        self::$connection->execute('CREATE TABLE fz_lkrv_person (id bigint PRIMARY KEY, tenant text NOT NULL, name text, birth_name text, mother_name text, birth_place text, birth_date date, tax_id text, notes text)');
        $rows = [
            [1, 'a', 'Kovács János', '', 'Szabó Mária', 'Budapest', '1975-03-12', '8123456786'],
            [2, 'a', 'Kovacs Janos', '', 'Szabo Maria', 'Budapest', '1975-03-12', '8123456786'],
            [3, 'a', 'Kovácsné Nagy Éva', 'Nagy Éva', 'Kiss Ilona', 'Debrecen', '1980-05-06', ''],
            [4, 'a', 'Nagy Éva', 'Nagy Éva', 'Kiss Ilona', 'Debrecen', '1980-06-05', ''],
            [5, 'a', 'Szabó István', '', 'Tóth Anna', 'Szeged', '1990-01-01', ''],
            [6, 'a', 'Szabo Pista', '', '', 'Szeged', '1990-01-01', ''],
            [7, 'a', 'Szabó István', '', 'Kiss Anna', 'Szeged', '1990-01-02', ''],
            [1001, 'b', 'Kovács János', '', 'Szabó Mária', 'Budapest', '1975-03-12', '8123456786'],
            [1002, 'b', 'Kovacs Janos', '', 'Szabo Maria', 'Budapest', '1975-03-12', '8123456786'],
        ];
        mt_srand(20261129);
        for ($id = 8; $id < 160; ++$id) {
            $rows[] = [$id, 'a', self::FAMILIES[mt_rand(0, 9)] . ' ' . self::GIVENS[mt_rand(0, 9)], '', self::FAMILIES[mt_rand(0, 9)] . ' ' . self::GIVENS[mt_rand(0, 9)], self::PLACES[mt_rand(0, 4)], sprintf('19%02d-%02d-%02d', mt_rand(40, 99), mt_rand(1, 12), mt_rand(1, 28)), ''];
        }
        foreach ($rows as $row) {
            self::$connection->execute('INSERT INTO fz_lkrv_person VALUES (:a, :b, :c, :d, :e, :f, CAST(:g AS date), :h, :i)', ['a' => $row[0], 'b' => $row[1], 'c' => $row[2], 'd' => $row[3], 'e' => $row[4], 'f' => $row[5], 'g' => $row[6], 'h' => $row[7], 'i' => 'secret note ' . $row[0]]);
        }
        $fz = self::fuzzphony();
        $fz->schema()->apply(self::$connection);
        $fz->reindex('lkrv_people');
        $profiles = self::profiles($fz);
        DedupeSchema::plan(self::$names, $profiles, $fz)->apply(self::$connection);
        foreach (self::PROFILES as $name) {
            $definition = $profiles->get($name);
            $model = Model::fromPriors(ComparatorFactory::build($definition, PackLoader::load($definition->locales)), 0.1);
            foreach (['string:a', 'string:b'] as $tenant) {
                self::$connection->execute(
                    sprintf("INSERT INTO %s (profile, tenant, version, active, index_name, rows_at_train, seed, params, stats) VALUES (:p, :t, 3, true, 'lkrv_people', 150, 1, CAST(:j AS jsonb), '{}')", self::$names->linkageWeights()),
                    ['p' => $name, 't' => $tenant, 'j' => json_encode(WeightsStore::encode($model, []), \JSON_THROW_ON_ERROR)],
                );
            }
        }
        foreach (self::PROFILES as $name) {
            self::dedupe($name, 'a');
            self::dedupe($name, 'b');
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
    }

    private static function dropAll(): void
    {
        $tables = ['fz_lkrv_person', self::$names->linkageWeights(), self::$names->linkageMeta()];
        foreach (self::PROFILES as $profile) {
            foreach (DedupeSchema::objects() as $object) {
                $tables[] = self::$names->linkageDedupe($profile, $object);
            }
            self::$connection->execute(sprintf('DROP SEQUENCE IF EXISTS %s', self::$names->linkageDedupe($profile, 'cluster_seq')));
        }
        self::$connection->execute('DROP TABLE IF EXISTS ' . implode(', ', $tables) . ' CASCADE');
        self::$connection->execute('DROP TABLE IF EXISTS fuzzphony_lkrv_people, fuzzphony_lkrv_people__vocab, fuzzphony_lkrv_people__next, fuzzphony_lkrv_people__changes CASCADE');
    }

    #[\Override]
    private static function index(): IndexDefinition
    {
        return IndexDefinition::builder('lkrv_people')->fromTable('fz_lkrv_person')
            ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('mother_name', 'C', fuzzy: true)
            ->field('birth_place', 'C', fuzzy: true)->field('notes', 'D', fuzzy: true, granted: 'ROLE_NOTES')
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('tenant', 'string')->tenant('tenant')
            ->language('hungarian')->sync('manual')->build();
    }

    #[\Override]
    private static function db(): Connection
    {
        return self::$connection;
    }

    private static function profiles(Fuzzphony $fz): ProfileRegistry
    {
        $profiles = new ProfileRegistry($fz->registry());
        $profiles->register(ProfileLoader::fromArray('rvp', self::PROFILE), 'test');
        $profiles->register(ProfileLoader::fromArray('rvp_suspend', ['dedupe' => ['on_change' => 'suspend']] + self::PROFILE), 'test');
        $profiles->register(ProfileLoader::fromArray('rvp_quiet', ['dedupe' => ['notes' => false, 'audit_chain' => false]] + self::PROFILE), 'test');

        return $profiles;
    }

    /** A Linker on its own connection (the reads) and an optional writer. */
    public static function linker(Connection $connection, ?LinkAuthorizer $authorizer = null, ?Connection $writer = null): Linker
    {
        $fz = self::fuzzphony();

        return new Linker($fz, self::profiles($fz), new PostgresWeights($connection, self::$names ?? new Names()), new NullMetricsCollector(), $authorizer, $connection, $writer);
    }

    private static function dedupe(string $profile, string $tenant): void
    {
        $fz = self::fuzzphony();
        $result = new DedupeRun($fz, self::$connection, self::profiles($fz), new PostgresWeights(self::$connection, self::$names))->run($profile, $tenant);
        self::assertSame('done', $result->status);
    }

    private static function t(string $profile, string $object): string
    {
        return self::$names->linkageDedupe($profile, $object);
    }

    /** @param array<string, scalar|null> $params */
    private static function scalar(string $sql, array $params = []): int
    {
        return Coerce::int(self::$connection->fetchValue($sql, $params));
    }

    public function testTheQueueIsOrderedByUncertaintyPagedPerTenantAndExplained(): void
    {
        $linker = self::linker(self::$connection);
        $a = $linker->profile('rvp')->asSystem()->forTenant('a');
        $all = $a->reviewQueue(100);
        self::assertNotSame([], $all->pairs, 'the corpus has pairs in the review band');
        self::assertNull($all->next);
        $distances = array_map(static fn(ReviewPair $p): float => $p->probability === null ? 0.0 : abs($p->probability - 0.9), $all->pairs);
        $sorted = $distances;
        sort($sorted);
        self::assertSame($sorted, $distances, 'closest to the match threshold first');
        foreach ($all->pairs as $pair) {
            self::assertIsInt($pair->a);
            self::assertLessThan($pair->b, $pair->a);
            self::assertLessThan(1000, $pair->b, 'no pair of tenant b');
            self::assertSame(3, $pair->weightsVersion);
            self::assertSame(['name', 'mother_name', 'birth_place', 'birth_date', 'tax_id'], array_map(static fn($f): string => $f->name, $pair->fields), 'rebuilt from the stored levels');
        }
        // paging with the cursor gives the same pairs in the same order
        $paged = [];
        $after = null;
        do {
            $page = $a->reviewQueue(1, $after);
            array_push($paged, ...$page->pairs);
            $after = $page->next;
        } while ($after !== null);
        self::assertEquals($all->pairs, $paged);
        // tenant b sees only its own
        foreach ($linker->profile('rvp')->asSystem()->forTenant('b')->reviewQueue(100)->pairs as $pair) {
            self::assertGreaterThan(1000, $pair->a);
        }
        self::assertSame([], array_values(array_filter(array_map(static fn(SearchRecord $r): string => $r->query, self::$records), static fn(string $q): bool => $q !== 'review:rvp')), 'the search log has the action, never a key');
        // the JSON form carries keys and levels only
        self::assertStringNotContainsString('Kov', json_encode($all, \JSON_THROW_ON_ERROR));
    }

    public function testClusterOfReadsByKeyWithinTheTenant(): void
    {
        $a = self::linker(self::$connection)->profile('rvp')->asSystem()->forTenant('a');
        $cluster = $a->clusterOf(1);
        self::assertNotNull($cluster, 'rows 1 and 2 share the tax id and every other field');
        self::assertContains(2, $cluster->members);
        self::assertSame($cluster->clusterId, $a->clusterOf('2')?->clusterId, 'a key as a string of digits is the same key');
        self::assertNull($a->clusterOf(1001), 'a row of another tenant is in no cluster of this one');
        self::assertNull($a->clusterOf(999999));
        $b = self::linker(self::$connection)->profile('rvp')->asSystem()->forTenant('b')->clusterOf(1001);
        self::assertNotNull($b);
        self::assertSame([1001, 1002], $b->members);
        self::assertNotSame($cluster->clusterId, $b->clusterId);
        self::assertSame(['cluster_id' => $b->clusterId, 'size' => 2, 'members' => [1001, 1002], 'run_id' => $b->runId, 'guard_cut' => false], $b->toArray());
    }

    public function testForgedKeysAndCursorsAreRefusedWithoutSql(): void
    {
        $a = self::linker(self::$connection)->profile('rvp')->asSystem()->forTenant('a');
        foreach (["1 OR 1=1", '1; DROP TABLE fz_lkrv_person', '', '1.5', '99999999999999999999', "1\0", "12\n"] as $forged) {
            try {
                $a->clusterOf($forged);
                self::fail('refused: ' . $forged);
            } catch (InvalidQuery $e) {
                self::assertSame('A key of index "lkrv_people" must be an integer.', $e->getMessage());
            }
        }
        foreach (['not-a-cursor', base64_encode('["0.1","1 OR 1=1","2"]'), base64_encode('[1,2]'), base64_encode('{"a":1}'), base64_encode('["1e999","1","2"]'), base64_encode('["NaN","1","2"]'), base64_encode('["0.1","1\n","2"]')] as $cursor) {
            try {
                $a->reviewQueue(10, $cursor);
                self::fail('refused');
            } catch (InvalidQuery) {
                self::addToAssertionCount(1);
            }
        }
        foreach ([0, 101] as $limit) {
            try {
                $a->reviewQueue($limit);
                self::fail('limit');
            } catch (InvalidQuery $e) {
                self::assertStringContainsString('between 1 and 100', $e->getMessage());
            }
        }
        // a row of another tenant and a row that does not exist get the same refusal
        $messages = [];
        foreach ([1001, 999999] as $other) {
            try {
                $a->decide(1, $other, ReviewDecision::Same);
                self::fail('refused');
            } catch (InvalidQuery $e) {
                $messages[] = $e->getMessage();
            }
        }
        self::assertSame($messages[0], $messages[1]);
        $this->expectException(InvalidQuery::class);
        $a->decide(5, '5', ReviewDecision::Same);
    }

    public function testTheGateTenantAndAuthorizationAttributesApply(): void
    {
        $asked = [];
        $authorizer = new class ($asked) implements LinkAuthorizer {
            /** @param list<string> $asked */
            public function __construct(public array &$asked) {}

            #[\Override]
            public function check(ProfileDefinition $profile, Actor $actor, string $attribute = self::LINK): void
            {
                $this->asked[] = $attribute;
                if ($attribute === self::REVIEW && $actor->user !== 'reviewer') {
                    throw new AccessDenied('no review');
                }
            }
        };
        $linker = self::linker(self::$connection, $authorizer);
        $viewer = $linker->profile('rvp')->asActor(new Actor('a', 'viewer'));
        self::assertNotNull($viewer->clusterOf(1));
        try {
            $viewer->reviewQueue();
            self::fail('FUZZPHONY_LINK_REVIEW refused');
        } catch (AccessDenied) {
            self::assertSame('denied', end(self::$records)->status->value ?? 'denied');
        }
        self::assertNotSame([], $linker->profile('rvp')->asActor(new Actor('a', 'reviewer'))->reviewQueue()->pairs);
        $viewer->decide(3, 4, ReviewDecision::Same, 'checked the papers');
        self::assertSame([LinkAuthorizer::LINK, LinkAuthorizer::REVIEW, LinkAuthorizer::REVIEW, LinkAuthorizer::DECIDE], $authorizer->asked);
        self::assertSame('user:viewer', self::$connection->fetchValue(sprintf("SELECT actor FROM %s WHERE tenant = 'string:a' AND a = 3 AND b = 4", self::t('rvp', 'decisions'))));
        $viewer->undo(3, 4);
        // the actor's tenant is the tenant: another one is refused, no tenant at all too
        try {
            $linker->profile('rvp')->asActor(new Actor('a', 'viewer'))->forTenant('b')->clusterOf(1001);
            self::fail('another tenant');
        } catch (AccessDenied) {
            self::addToAssertionCount(1);
        }
        try {
            $linker->profile('rvp')->asSystem()->clusterOf(1);
            self::fail('no tenant');
        } catch (\Fuzzphony\Core\Exception\FuzzphonyException) {
            self::addToAssertionCount(1);
        }
        // a decision needs an identified actor
        try {
            $linker->profile('rvp')->asActor(new Actor('a'))->decide(3, 4, ReviewDecision::Same);
            self::fail('anonymous');
        } catch (AccessDenied $e) {
            self::assertStringContainsString('identified actor', $e->getMessage());
        }
        // no connection, no dedupe
        $fz = self::fuzzphony();
        try {
            new Linker($fz, self::profiles($fz))->profile('rvp')->asSystem()->forTenant('a')->clusterOf(1);
            self::fail('no connection');
        } catch (InvalidConfiguration) {
            self::addToAssertionCount(1);
        }
    }

    public function testARestrictedViewerIsRefusedAndAHiddenUncomparedFieldChangesNothing(): void
    {
        $linker = self::linker(self::$connection);
        $system = $linker->profile('rvp')->asSystem()->forTenant('a');
        // notes is hidden and not compared: the viewer sees exactly what the system sees
        self::$access = ['name', 'birth_name', 'mother_name', 'birth_place', 'birth_date', 'tax_id', 'tenant'];
        $viewer = $linker->profile('rvp')->asActor(new Actor('a', 'jane'));
        self::assertEquals($system->reviewQueue(100), $viewer->reviewQueue(100));
        self::assertEquals($system->clusterOf(1), $viewer->clusterOf(1));
        // a compared field hidden: the stored output embodies it, so all three are refused (not a filtered view)
        self::$access = ['name', 'birth_name', 'birth_place', 'birth_date', 'tax_id', 'tenant'];
        foreach ([static fn() => $viewer->reviewQueue(), static fn() => $viewer->clusterOf(1), static fn() => $viewer->decide(3, 4, ReviewDecision::Same)] as $call) {
            try {
                $call();
                self::fail('refused');
            } catch (AccessDenied $e) {
                self::assertStringContainsString('computed on fields this actor may not see', $e->getMessage());
            }
        }
        // refused by the gate: each refusal has its row in the search log
        self::assertCount(3, array_filter(self::$records, static fn(SearchRecord $r): bool => $r->status->value !== 'ok'));
        self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND a = 3 AND b = 4", self::t('rvp', 'decisions'))));
    }

    public function testADecisionStoresWhatTheReviewerSawIsIdempotentAndAudited(): void
    {
        $linker = self::linker(self::$connection);
        $a = $linker->profile('rvp')->asActor(new Actor('a', 'jane'));
        $open = $a->reviewQueue(100)->pairs[0];
        $first = $a->decide($open->b, $open->a, ReviewDecision::Different, 'two people');
        self::assertTrue($first->changed);
        self::assertSame([$open->a, $open->b], [$first->a, $first->b], 'ordered a < b whatever the order given');
        self::assertNull($first->previous);
        $stored = self::$connection->fetchAll(sprintf("SELECT decision, actor, note, probability, CAST(levels AS text) AS l, weights_version, length(fp_a) AS fa, length(fp_b) AS fb FROM %s WHERE tenant = 'string:a' AND a = :a AND b = :b", self::t('rvp', 'decisions')), ['a' => $open->a, 'b' => $open->b])[0];
        self::assertSame(['d', 'user:jane', 'two people', 3, 32, 32], [$stored['decision'], $stored['actor'], $stored['note'], $stored['weights_version'], $stored['fa'], $stored['fb']]);
        self::assertEqualsWithDelta($open->probability ?? -1.0, Coerce::float($stored['probability']), 1e-6, 'what the reviewer saw');
        self::assertNotContains([$open->a, $open->b], array_map(static fn(ReviewPair $p): array => [$p->a, $p->b], $a->reviewQueue(100)->pairs), 'a decided pair leaves the queue');

        $log = self::t('rvp', 'decision_log');
        $rows = self::scalar(sprintf('SELECT count(*) FROM %s', $log));
        $again = $a->decide($open->a, $open->b, ReviewDecision::Different, 'two people');
        self::assertFalse($again->changed, 'the same decision again is a no-op');
        self::assertSame($first->decisionId, $again->decisionId);
        self::assertSame($rows, self::scalar(sprintf('SELECT count(*) FROM %s', $log)), 'and logs nothing');
        $flip = $a->decide($open->a, $open->b, ReviewDecision::Same);
        self::assertSame(ReviewDecision::Different, $flip->previous);
        $undo = $a->undo($open->a, $open->b);
        self::assertSame(ReviewDecision::Same, $undo->previous);
        self::assertFalse($a->undo($open->a, $open->b)->changed);
        $audit = self::$connection->fetchAll(sprintf("SELECT action, decision, previous, actor, via, has_note, a IS NOT NULL AS keyed, length(subject_digest) AS d FROM %s WHERE tenant = 'string:a' ORDER BY seq DESC LIMIT 3", $log));
        self::assertSame([
            ['action' => 'undo', 'decision' => null, 'previous' => 's', 'actor' => 'user:jane', 'via' => 'api', 'has_note' => false, 'keyed' => true, 'd' => 32],
            ['action' => 'decide', 'decision' => 's', 'previous' => 'd', 'actor' => 'user:jane', 'via' => 'api', 'has_note' => false, 'keyed' => true, 'd' => 32],
            ['action' => 'decide', 'decision' => 'd', 'previous' => null, 'actor' => 'user:jane', 'via' => 'api', 'has_note' => true, 'keyed' => true, 'd' => 32],
        ], $audit);
        self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE CAST(t.* AS text) LIKE '%%two people%%'", $log . ' t')), 'the note is never copied to the audit log');
        self::assertSame(['checked' => 3, 'unchained' => 0, 'broken' => null], AuditChain::verify(self::$connection, $log, 'string:a', 3));
        // the decision searches leave the keys out of the search log
        foreach (self::$records as $record) {
            self::assertMatchesRegularExpression('/^(review|decide):rvp$/', $record->query);
        }
    }

    public function testNotesAreBoundedOrOffAndTheChainCanBeOff(): void
    {
        $linker = self::linker(self::$connection);
        try {
            $linker->profile('rvp')->asSystem()->forTenant('a')->decide(8, 9, ReviewDecision::Different, str_repeat('x', 501));
            self::fail('too long');
        } catch (InvalidQuery $e) {
            self::assertStringContainsString('500', $e->getMessage());
        }
        foreach (["a\0b", "a\xC3\x28"] as $bad) {
            try {
                $linker->profile('rvp')->asSystem()->forTenant('a')->decide(8, 9, ReviewDecision::Different, $bad);
                self::fail('a note that is not text');
            } catch (InvalidQuery $e) {
                self::assertStringContainsString('valid UTF-8', $e->getMessage());
            }
        }
        $quiet = $linker->profile('rvp_quiet')->asSystem()->forTenant('a');
        try {
            $quiet->decide(8, 9, ReviewDecision::Different, 'a note');
            self::fail('notes off');
        } catch (InvalidQuery $e) {
            self::assertStringContainsString('notes: false', $e->getMessage());
        }
        $quiet->decide(8, 9, ReviewDecision::Different, '   ');
        $row = self::$connection->fetchAll(sprintf("SELECT actor, via, row_hash IS NULL AS unchained FROM %s WHERE tenant = 'string:a' ORDER BY seq DESC LIMIT 1", self::t('rvp_quiet', 'decision_log')))[0];
        self::assertSame(['actor' => 'system:api', 'via' => 'api', 'unchained' => true], $row);
        self::assertSame(['checked' => 0, 'unchained' => 1, 'broken' => null], AuditChain::verify(self::$connection, self::t('rvp_quiet', 'decision_log'), 'string:a'));
        $quiet->undo(8, 9);
    }

    public function testTheAuditChainDetectsAnEdit(): void
    {
        $a = self::linker(self::$connection)->profile('rvp')->asSystem()->forTenant('a');
        $a->decide(10, 11, ReviewDecision::Different);
        $a->decide(10, 12, ReviewDecision::Different);
        $a->undo(10, 11);
        $log = self::t('rvp', 'decision_log');
        self::assertNull(AuditChain::verify(self::$connection, $log, 'string:a')['broken']);
        $seq = self::scalar(sprintf("SELECT max(seq) - 1 FROM %s WHERE tenant = 'string:a'", $log));
        self::$connection->execute(sprintf("UPDATE %s SET actor = 'user:mallory' WHERE seq = :s", $log), ['s' => $seq]);
        self::assertSame($seq, AuditChain::verify(self::$connection, $log, 'string:a')['broken']);
        $fz = self::fuzzphony();
        $checks = new DecisionDoctor(self::$connection, self::$names)->checks(self::profiles($fz)->get('rvp'), self::index(), PackLoader::load(['hu', 'en']));
        $mine = array_values(array_filter($checks, static fn($c): bool => str_contains($c->name, '(string:a)')));
        self::assertSame(CheckStatus::Error, $mine[0]->status);
        self::assertStringContainsString('BROKEN at seq ' . $seq, $mine[0]->message);
        self::$connection->execute(sprintf("UPDATE %s SET actor = 'system:api' WHERE seq = :s", $log), ['s' => $seq]);
        self::assertNull(AuditChain::verify(self::$connection, $log, 'string:a')['broken']);
        // the newest row's hash blanked (a blanked row inside the chain breaks its successor's link: an error): unchained while the
        // chain is on is a warning, not OK
        $newest = $seq + 1;
        $hash = self::$connection->fetchValue(sprintf("SELECT encode(row_hash, 'hex') FROM %s WHERE seq = :s", $log), ['s' => $newest]);
        self::$connection->execute(sprintf('UPDATE %s SET row_hash = NULL WHERE seq = :s', $log), ['s' => $newest]);
        $mine = array_values(array_filter(new DecisionDoctor(self::$connection, self::$names)->checks(self::profiles($fz)->get('rvp'), self::index(), PackLoader::load(['hu', 'en'])), static fn($c): bool => str_contains($c->name, '(string:a)')));
        self::assertSame(CheckStatus::Warning, $mine[0]->status);
        self::assertStringContainsString('1 without a hash (blanked', $mine[0]->message);
        self::$connection->execute(sprintf("UPDATE %s SET row_hash = decode(:h, 'hex') WHERE seq = :s", $log), ['h' => Coerce::str($hash), 's' => $newest]);
        // a removed row breaks the link of its successor
        self::$connection->execute(sprintf('DELETE FROM %s WHERE seq = :s', $log), ['s' => $seq]);
        self::assertSame($seq + 1, AuditChain::verify(self::$connection, $log, 'string:a')['broken']);
        self::$connection->execute(sprintf("DELETE FROM %s WHERE tenant = 'string:a' AND seq >= :s", $log), ['s' => $seq - 1]);
        $a->undo(10, 12);
    }

    public function testConcurrentWritersKeepOneValidChain(): void
    {
        $log = self::t('rvp', 'decision_log');
        $before = self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a'", $log));
        $processes = [];
        foreach ([0, 1, 2] as $worker) {
            $processes[] = new ChildProcess([\PHP_BINARY, __DIR__ . '/review_decide_child.php', (string) $worker], dirname(__DIR__, 3), PostgresTestCase::childEnv());
        }
        foreach ($processes as $process) {
            self::assertSame(0, $process->wait(), $process->output());
        }
        self::assertSame($before + 3 * 12, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a'", $log)));
        self::assertSame(['checked' => $before + 36, 'unchained' => 0, 'broken' => null], AuditChain::verify(self::$connection, $log, 'string:a'));
        self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND a >= 20 AND a < 60", self::t('rvp', 'decisions'))), 'every worker undid what it decided');
    }

    /** The child of testConcurrentWritersKeepOneValidChain(): 6 decides and 6 undos on pairs of its own. */
    public static function child(int $worker): void
    {
        self::$connection = PostgresTestCase::connect();
        self::$names = new Names();
        $a = self::linker(self::$connection)->profile('rvp')->asSystem()->forTenant('a');
        for ($i = 0; $i < 6; ++$i) {
            $a->decide(20 + $worker * 10 + $i, 21 + $worker * 10 + $i, $i % 2 === 0 ? ReviewDecision::Same : ReviewDecision::Different);
        }
        for ($i = 0; $i < 6; ++$i) {
            $a->undo(20 + $worker * 10 + $i, 21 + $worker * 10 + $i);
        }
    }

    public function testDecisionsApplyAtTheNextRunAndConflictsAreExplained(): void
    {
        $a = self::linker(self::$connection)->profile('rvp')->asActor(new Actor('a', 'jane'));
        $cluster = $a->clusterOf(1);
        self::assertNotNull($cluster);
        $split = $a->decide(1, 2, ReviewDecision::Different);
        self::assertSame([], $split->conflicts);
        self::assertContains(2, $a->clusterOf(1)->members ?? [], 'nothing changes before the next run');
        // a chain of "same" against a "different": explained, "different" wins
        $a->decide(5, 6, ReviewDecision::Same);
        $a->decide(6, 7, ReviewDecision::Same);
        $conflict = $a->decide(5, 7, ReviewDecision::Different);
        self::assertSame([[5, 6], [6, 7]], $conflict->conflicts);
        self::assertStringContainsString('"different" decision wins', $conflict->explanation ?? '');
        $same = $a->decide(6, 7, ReviewDecision::Same, 'again, with a note');
        self::assertSame([[5, 7]], $same->conflicts);
        self::assertStringStartsWith('"different" wins', $same->explanation ?? '');

        self::dedupe('rvp', 'a');
        self::assertNull($a->clusterOf(2), 'split at the next swap');
        $c5 = $a->clusterOf(5);
        self::assertNotNull($c5);
        self::assertNotContains(7, $c5->members, '"different" wins over the chain');
        self::assertSame(1, self::scalar(sprintf("SELECT CAST(stats->>'decision_conflicts' AS int) FROM %s WHERE tenant = 'string:a' AND status = 'done' ORDER BY run_id DESC LIMIT 1", self::t('rvp', 'runs'))));
        foreach ([[1, 2], [5, 6], [6, 7], [5, 7]] as [$x, $y]) {
            $a->undo($x, $y);
        }
        self::dedupe('rvp', 'a');
        self::assertContains(2, $a->clusterOf(1)->members ?? [], 'undone: joined again');
    }

    public function testAChangedRowKeepsOrSuspendsItsDecision(): void
    {
        $keep = self::linker(self::$connection)->profile('rvp')->asSystem()->forTenant('a');
        $suspend = self::linker(self::$connection)->profile('rvp_suspend')->asSystem()->forTenant('a');
        $keep->decide(3, 9, ReviewDecision::Same);
        $suspend->decide(3, 9, ReviewDecision::Same);
        $mother = self::$connection->fetchValue('SELECT mother_name FROM fz_lkrv_person WHERE id = 9');
        self::$connection->execute("UPDATE fz_lkrv_person SET mother_name = 'Kiss Ilonka' WHERE id = 9");
        self::fuzzphony()->reindex('lkrv_people');
        try {
            self::dedupe('rvp', 'a');
            self::dedupe('rvp_suspend', 'a');
            self::assertSame($keep->clusterOf(3)?->clusterId, $keep->clusterOf(9)?->clusterId, 'keep: applied all the same');
            self::assertNotNull($keep->clusterOf(9));
            self::assertNull($suspend->clusterOf(9), 'suspend: not applied');
            $back = array_values(array_filter($suspend->reviewQueue(100)->pairs, static fn(ReviewPair $p): bool => [$p->a, $p->b] === [3, 9]));
            self::assertCount(1, $back);
            self::assertSame(ReviewDecision::Same, $back[0]->previous, 'back in review with the previous decision');
            $fz = self::fuzzphony();
            $doctor = static fn(string $p): array => array_values(array_filter(new DecisionDoctor(self::$connection, self::$names)->checks(self::profiles($fz)->get($p), self::index(), PackLoader::load(['hu', 'en'])), static fn($c): bool => str_contains($c->name, '(string:a)')));
            self::assertSame(CheckStatus::Warning, $doctor('rvp')[0]->status);
            self::assertStringContainsString('1 whose rows changed since (kept', $doctor('rvp')[0]->message);
            self::assertStringContainsString('1 whose rows changed since (suspended', $doctor('rvp_suspend')[0]->message);
            // a new decision on the changed rows takes the current fingerprints: applied again
            self::assertTrue($suspend->decide(3, 9, ReviewDecision::Same)->changed, 'the fingerprints differ: not a no-op');
            self::assertStringContainsString('0 whose rows changed', $doctor('rvp_suspend')[0]->message);
            self::assertStringContainsString('1 not applied yet', $doctor('rvp_suspend')[0]->message);
            self::dedupe('rvp_suspend', 'a');
            $joined = $suspend->clusterOf('9');
            self::assertNotNull($joined);
            self::assertSame($suspend->clusterOf(3)?->clusterId, $joined->clusterId);
        } finally {
            $keep->undo(3, 9);
            $suspend->undo(3, 9);
            self::$connection->execute('UPDATE fz_lkrv_person SET mother_name = :m WHERE id = 9', ['m' => Coerce::str($mother)]);
            self::fuzzphony()->reindex('lkrv_people');
        }
    }

    public function testTheSearchRoleOnlyReadsAndTheWorkerRoleDecides(): void
    {
        $grants = new Grants(self::$names, false, true, ['rvp']);
        $roles = ['search' => PostgresTestCase::role('fz_rv_search'), 'worker' => PostgresTestCase::role('fz_rv_worker')];
        $drop = static function () use ($roles): void {
            foreach ($roles as $role) {
                if (self::$connection->fetchValue('SELECT 1 FROM pg_roles WHERE rolname = :r', ['r' => $role]) !== null) {
                    self::$connection->execute(sprintf('DROP OWNED BY %s CASCADE', $role));
                    self::$connection->execute(sprintf('DROP ROLE %s', $role));
                }
            }
        };
        $drop();
        $sessions = [];
        try {
            foreach ($roles as $kind => $role) {
                self::$connection->execute(sprintf('CREATE ROLE %s', $role));
                foreach ($grants->for(GrantRole::from($kind), [self::index()]) as $grant) {
                    if (!str_contains($grant->object, '__drain') && !str_contains($grant->object, 'drain_')) { // sync: manual has no drain function
                        self::$connection->execute($grant->sql($role));
                    }
                }
                $sessions[$kind] = PostgresTestCase::connect();
                $sessions[$kind]->execute(sprintf('SET ROLE %s', $role));
            }
            $search = array_filter($grants->for(GrantRole::Search, [self::index()]), static fn(Grant $g): bool => str_contains($g->object, 'lk_rvp'));
            self::assertSame([self::t('rvp', 'clusters') . ' SELECT', self::t('rvp', 'review') . ' SELECT'], array_values(array_map(static fn(Grant $g): string => $g->object . ' ' . implode(',', $g->privileges), $search)), 'read only, two tables');

            $a = self::linker($sessions['search'], null, $sessions['worker'])->profile('rvp')->asActor(new Actor('a', 'jane'));
            self::assertNotNull($a->clusterOf(1));
            self::assertNotSame([], $a->reviewQueue(1)->pairs[0]->fields, 'the weights are readable for the explanation');
            self::assertTrue($a->decide(14, 15, ReviewDecision::Different, 'roles')->changed);
            self::assertTrue($a->undo(14, 15)->changed);
            self::assertNull(AuditChain::verify(self::$connection, self::t('rvp', 'decision_log'), 'string:a')['broken']);
            foreach ([
                sprintf("INSERT INTO %s (tenant, a, b, decision, actor) VALUES ('x', 1, 2, 's', 'm')", self::t('rvp', 'decisions')),
                sprintf('SELECT note FROM %s', self::t('rvp', 'decisions')),
                sprintf('DELETE FROM %s', self::t('rvp', 'review')),
                sprintf('SELECT * FROM %s', self::t('rvp', 'decision_log')),
            ] as $sql) {
                try {
                    $sessions['search']->fetchAll($sql);
                    self::fail('the search role may not: ' . $sql);
                } catch (\Throwable $e) {
                    self::assertStringContainsString('42501', $e->getMessage() . ($e->getPrevious()?->getMessage() ?? ''));
                }
            }
            try {
                $sessions['worker']->execute(sprintf('UPDATE %s SET row_hash = NULL', self::t('rvp', 'decision_log')));
                self::fail('the worker may not rewrite an audit row');
            } catch (\Throwable $e) {
                self::assertStringContainsString('42501', $e->getMessage() . ($e->getPrevious()?->getMessage() ?? ''));
            }
        } finally {
            foreach ($sessions as $session) {
                $session->execute('RESET ROLE');
            }
            $drop();
        }
    }

    public function testADecidedPairDoesNotStayInTheQueue(): void
    {
        $a = self::linker(self::$connection)->profile('rvp')->asSystem()->forTenant('a');
        $pair = $a->reviewQueue(1)->pairs[0];
        $review = self::t('rvp', 'review');
        $row = self::$connection->fetchAll(sprintf("SELECT run_id, probability, CAST(levels AS text) AS l, weights_version FROM %s WHERE tenant = 'string:a' AND a = :a AND b = :b", $review), ['a' => $pair->a, 'b' => $pair->b])[0];
        $a->decide($pair->a, $pair->b, ReviewDecision::Different);
        try {
            // a run that read the decisions before this decide swapped its queue in: the pair is back; the same decision again takes it out
            self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, run_id, probability, levels, weights_version) VALUES ('string:a', :a, :b, :r, :p, CAST(:l AS smallint[]), :w)", $review), ['a' => $pair->a, 'b' => $pair->b, 'r' => Coerce::int($row['run_id']), 'p' => Coerce::float($row['probability']), 'l' => Coerce::str($row['l']), 'w' => Coerce::int($row['weights_version'])]);
            self::assertFalse($a->decide($pair->a, $pair->b, ReviewDecision::Different)->changed);
            self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND a = :a AND b = :b", $review), ['a' => $pair->a, 'b' => $pair->b]));
            // the swap drops a pair decided since the run started (the run below reads the decision: it never queues the pair)
            self::dedupe('rvp', 'a');
            self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND a = :a AND b = :b", $review), ['a' => $pair->a, 'b' => $pair->b]));
        } finally {
            $a->undo($pair->a, $pair->b);
            self::dedupe('rvp', 'a');
        }
    }

    public function testTheCommandsListDecideAndUndoAsSystem(): void
    {
        $linker = self::linker(self::$connection);
        $review = new CommandTester(new LinkageReviewCommand($linker));
        self::assertSame(0, $review->execute(['profile' => 'rvp', '--tenant' => 'a', '--limit' => '1']));
        self::assertStringContainsString('Next page: --after=', $review->getDisplay());
        self::assertSame(0, $review->execute(['profile' => 'rvp', '--tenant' => 'a', '--json' => true]));
        self::assertIsArray(json_decode($review->getDisplay(), true));
        self::assertSame(2, $review->execute(['profile' => 'rvp', '--limit' => 'x']));
        self::assertSame(1, $review->execute(['profile' => 'rvp']), 'a tenant-scoped index needs --tenant');

        $decide = new CommandTester(new LinkageDecideCommand($linker));
        self::assertSame(0, $decide->execute(['profile' => 'rvp', 'a' => '13', 'b' => '12', 'decision' => 'different', '--tenant' => 'a', '--note' => 'cmd']));
        self::assertStringContainsString('12 ~ 13: decided different', $decide->getDisplay());
        self::assertSame(0, $decide->execute(['profile' => 'rvp', 'a' => '12', 'b' => '13', 'decision' => 'different', '--tenant' => 'a', '--note' => 'cmd']));
        self::assertStringContainsString('nothing to change', $decide->getDisplay());
        $row = self::$connection->fetchAll(sprintf("SELECT actor, via FROM %s WHERE tenant = 'string:a' ORDER BY seq DESC LIMIT 1", self::t('rvp', 'decision_log')))[0];
        self::assertSame(['actor' => 'system:fuzzphony:linkage:decide', 'via' => 'command'], $row);
        self::assertSame(0, $decide->execute(['profile' => 'rvp', 'a' => '12', 'b' => '13', '--undo' => true, '--tenant' => 'a', '--json' => true]));
        self::assertStringContainsString('"previous": "different"', $decide->getDisplay());
        self::assertSame(2, $decide->execute(['profile' => 'rvp', 'a' => '12', 'b' => '13', 'decision' => 'maybe', '--tenant' => 'a']));
        self::assertSame(2, $decide->execute(['profile' => 'rvp', 'a' => '12', 'b' => '13', 'decision' => 'same', '--undo' => true, '--tenant' => 'a']));
        self::assertSame(1, $decide->execute(['profile' => 'rvp', 'a' => 'x', 'b' => '13', 'decision' => 'same', '--tenant' => 'a']));
    }

    /** @return list<array{int, int, float}> the open review pairs of tenant a, in key order */
    private static function openPairs(string $profile = 'rvp'): array
    {
        return array_map(static fn(array $r): array => [Coerce::int($r['a']), Coerce::int($r['b']), Coerce::float($r['probability'])], self::$connection->fetchAll(sprintf("SELECT a, b, probability FROM %s WHERE tenant = 'string:a' ORDER BY a, b", self::t($profile, 'review'))));
    }

    /** @return list<string> "a-b" of the decisions of tenant a, in key order */
    private static function decided(string $profile = 'rvp', string $tenant = 'a'): array
    {
        return array_map(static fn(array $r): string => Coerce::int($r['a']) . '-' . Coerce::int($r['b']), self::$connection->fetchAll(sprintf("SELECT a, b FROM %s WHERE tenant = 'string:%s' ORDER BY a, b", self::t($profile, 'decisions'), $tenant)));
    }

    public function testTheMembershipTrailOfAProfileThatIsNotIncrementalIsRefused(): void
    {
        $this->expectException(InvalidQuery::class);
        $this->expectExceptionMessage('is not incremental');
        self::linker(self::$connection)->profile('rvp')->asSystem()->forTenant('a')->whyClustered(1);
    }

    public function testABulkDecisionPagesThroughManyPairsAndSkipsThoseWhoseRowsAreGone(): void
    {
        $a = self::linker(self::$connection)->profile('rvp')->asSystem()->forTenant('a');
        $review = self::t('rvp', 'review');
        $run = self::scalar(sprintf("SELECT max(run_id) FROM %s WHERE tenant = 'string:a'", $review));
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, run_id, probability) SELECT 'string:a', 700000 + i, 800000 + i, :r, 0.5 FROM generate_series(1, 450) i", $review), ['r' => $run]);
        try {
            $criteria = BulkCriteria::parse(['between:0.49999,0.50001']);
            $done = $a->decideWhere($criteria, ReviewDecision::Different, null, new BulkOptions(5000, true));
            self::assertSame([450, 450], [$done->selected - $done->changed, $done->skipped], 'every pair of a row that is gone is skipped, over three pages of 200');
        } finally {
            self::$connection->execute(sprintf('DELETE FROM %s WHERE a >= 700000', $review));
        }
    }

    public function testABulkDecisionIsADryRunUntilAppliedAndDecidesExactlyTheSelection(): void
    {
        $linker = self::linker(self::$connection);
        $a = $linker->profile('rvp')->asSystem()->forTenant('a');
        $open = self::openPairs();
        self::assertGreaterThan(3, count($open));
        $probabilities = array_column($open, 2);
        sort($probabilities);
        $cut = sprintf('%.9F', $probabilities[intdiv(count($probabilities), 2)]);
        $expected = array_map(static fn(array $p): string => $p[0] . '-' . $p[1], array_values(array_filter($open, static fn(array $p): bool => $p[2] >= (float) $cut)));
        $criteria = BulkCriteria::parse(['>=' . $cut]);
        $log = self::t('rvp', 'decision_log');
        $logged = self::scalar(sprintf('SELECT count(*) FROM %s', $log));
        $before = self::decided();
        $records = count(self::$records);
        try {
            $dry = $a->decideWhere($criteria, ReviewDecision::Different);
            self::assertFalse($dry->applied);
            self::assertSame(count($expected), $dry->selected);
            self::assertLessThanOrEqual(10, count($dry->sample));
            foreach ($dry->sample as [$x, $y]) {
                self::assertContains($x . '-' . $y, $expected);
            }
            self::assertEquals($dry, $a->decideWhere($criteria, ReviewDecision::Different), 'the sample is seeded: the same selection gives the same sample');
            self::assertSame($before, self::decided(), 'a dry run decides nothing');
            self::assertSame($logged, self::scalar(sprintf('SELECT count(*) FROM %s', $log)), 'and logs nothing');
            self::assertStringNotContainsString('Kov', json_encode($dry, \JSON_THROW_ON_ERROR));

            // over --max: refused, never a silent subset
            try {
                $a->decideWhere($criteria, ReviewDecision::Different, null, new BulkOptions(count($expected) - 1, true));
                self::fail('over max');
            } catch (InvalidQuery $e) {
                self::assertStringContainsString('more than --max', $e->getMessage());
            }
            foreach ([0, LinkQuery::BULK_CEILING + 1] as $bad) {
                try {
                    $a->decideWhere($criteria, ReviewDecision::Different, null, new BulkOptions($bad, true));
                    self::fail('max range');
                } catch (InvalidQuery $e) {
                    self::assertStringContainsString('--max between 1 and', $e->getMessage());
                }
            }
            self::assertSame($before, self::decided());
            $mark = count(self::$records);

            $bulkRows = self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND via = 'bulk-api' AND action = 'decide' AND has_note", $log)); // other tests of this class may have left bulk rows in the same log
            $done = $a->decideWhere($criteria, ReviewDecision::Different, 'top of the band', new BulkOptions(5000, true));
            self::assertTrue($done->applied);
            self::assertSame([count($expected), count($expected), 0], [$done->selected, $done->changed, $done->skipped]);
            self::assertSame($expected, array_values(array_diff(self::decided(), $before)), 'exactly the selected pairs');
            self::assertSame([], self::decided('rvp', 'b'), 'tenant b is untouched');
            self::assertSame(count($expected), self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND note = 'bulk: top of the band' AND actor = 'system:api'", self::t('rvp', 'decisions'))));
            self::assertSame(count($expected), self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND via = 'bulk-api' AND action = 'decide' AND has_note", $log)) - $bulkRows, 'one audit row per pair');
            self::assertNull(AuditChain::verify(self::$connection, $log, 'string:a')['broken']);
            self::assertCount(1, array_slice(self::$records, $mark), 'one gated call: one search-log row, one rate-limit token');
            self::assertSame(0, count(self::openPairs()) - (count($open) - count($expected)), 'decided pairs left the queue');

            // the same call again changes nothing; the undo reverts the same selection
            self::assertSame(0, $a->decideWhere($criteria, ReviewDecision::Different, 'top of the band', new BulkOptions(5000, true))->changed);
            $undoRows = self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND via = 'bulk-api' AND action = 'undo'", $log));
            $undo = $a->decideWhere($criteria, ReviewDecision::Different, null, new BulkOptions(5000, true, true));
            self::assertSame([count($expected), count($expected)], [$undo->selected, $undo->changed]);
            self::assertSame($before, self::decided());
            self::assertSame(count($expected), self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND via = 'bulk-api' AND action = 'undo'", $log)) - $undoRows);
            self::assertNull(AuditChain::verify(self::$connection, $log, 'string:a')['broken']);
            self::assertSame(0, $a->decideWhere($criteria, ReviewDecision::Same, null, new BulkOptions(5000, false, true))->selected, 'an undo selects only the decisions of the kind given');
        } finally {
            $a->decideWhere($criteria, ReviewDecision::Different, null, new BulkOptions(5000, true, true));
            self::dedupe('rvp', 'a');
        }
        self::assertGreaterThan($records, count(self::$records));
    }

    public function testBulkFieldRelationsSelectOnTheSourceRowsOfTheTenant(): void
    {
        $a = self::linker(self::$connection)->profile('rvp')->asSystem()->forTenant('a');
        // other tests of the class edit source rows and leave decisions behind (any order): start from a fresh run, only undecided pairs are selectable
        self::dedupe('rvp', 'a');
        $before = self::decided();
        $open = array_values(array_filter(self::openPairs(), static fn(array $p): bool => !in_array($p[0] . '-' . $p[1], $before, true)));
        $place = self::$connection->fetchAll("SELECT id, birth_place AS v FROM fz_lkrv_person WHERE tenant = 'a'");
        $place = array_column($place, 'v', 'id');
        $tax = array_column(self::$connection->fetchAll("SELECT id, tax_id AS v FROM fz_lkrv_person WHERE tenant = 'a'"), 'v', 'id');
        /** @param array{int, int, float} $p */
        $key = static fn(array $p): string => Coerce::int($p[0]) . '-' . Coerce::int($p[1]);
        $equal = array_map($key, array_filter($open, static fn(array $p): bool => $place[$p[0]] !== '' && $place[$p[0]] === $place[$p[1]]));
        $different = array_map($key, array_filter($open, static fn(array $p): bool => $place[$p[0]] !== '' && $place[$p[1]] !== '' && $place[$p[0]] !== $place[$p[1]]));
        $taxPresent = array_map($key, array_filter($open, static fn(array $p): bool => $tax[$p[0]] !== '' && $tax[$p[1]] !== ''));
        self::assertNotSame([], $equal);
        self::assertNotSame([], $different);
        foreach ([['birth_place:equal', $equal], ['birth_place:different', $different], ['tax_id:both-present', $taxPresent]] as [$field, $want]) {
            $criteria = BulkCriteria::parse(['>=0'], [$field]);
            self::assertSame(count($want), $a->decideWhere($criteria, ReviewDecision::Same)->selected, $field);
            try {
                self::assertSame(count($want), $a->decideWhere($criteria, ReviewDecision::Different, null, new BulkOptions(5000, true))->changed);
                self::assertSame(array_values($want), array_values(array_diff(self::decided(), $before)), $field . ': exactly these pairs');
            } finally {
                $a->decideWhere($criteria, ReviewDecision::Different, null, new BulkOptions(5000, true, true));
                self::dedupe('rvp', 'a');
            }
        }
        self::assertSame($before, self::decided());
        // the conditions are ANDed: a field relation and an impossible bound select nothing
        self::assertSame(0, $a->decideWhere(BulkCriteria::parse(['>=0', '<0'], ['birth_place:equal']), ReviewDecision::Same)->selected);
        self::assertSame(count($open), $a->decideWhere(BulkCriteria::parse(['between:0,1']), ReviewDecision::Same)->selected);
        self::assertSame(0, $a->decideWhere(BulkCriteria::parse(['>0.99999']), ReviewDecision::Same)->selected);
    }

    public function testBulkRefusals(): void
    {
        $linker = self::linker(self::$connection);
        $a = $linker->profile('rvp')->asSystem()->forTenant('a');
        $before = self::decided();
        // no probability bound: the same helpful text from the API and the console, before anything is charged
        $mark = count(self::$records);
        foreach ([[], ['tax_id:equal']] as $fields) {
            try {
                $a->decideWhere(BulkCriteria::parse([], $fields), ReviewDecision::Same, null, new BulkOptions(10, true));
                self::fail('unbounded');
            } catch (InvalidQuery $e) {
                self::assertSame('decide-where needs a probability bound, e.g. --p=">=0.97" (review pairs only; see docs/linkage.md#bulk-decisions)', $e->getMessage());
            }
        }
        self::assertCount($mark, self::$records, 'refused before the gate: no rate-limit token');
        // an unknown field, a field that is not compared (hidden or not) and an injection attempt are the same refusal
        $messages = [];
        foreach (['nosuch', 'notes', "tax_id') OR 1=1 --", 'tenant'] as $field) {
            try {
                $a->decideWhere(BulkCriteria::parse(['>=0.5'], [$field . ':equal']), ReviewDecision::Same, null, new BulkOptions(10, true));
                self::fail('field');
            } catch (InvalidQuery $e) {
                $messages[] = str_replace($field, 'F', $e->getMessage());
            }
        }
        self::assertSame([$messages[0], $messages[0], $messages[0], $messages[0]], $messages);
        // a viewer from whom a compared field is hidden is refused wholesale (the selection can never depend on a field he may not see)
        self::$access = ['name', 'birth_name', 'birth_place', 'birth_date', 'tax_id', 'tenant'];
        try {
            $linker->profile('rvp')->asActor(new Actor('a', 'jane'))->decideWhere(BulkCriteria::parse(['>=0.5']), ReviewDecision::Same, null, new BulkOptions(10, true));
            self::fail('hidden');
        } catch (AccessDenied $e) {
            self::assertStringContainsString('computed on fields this actor may not see', $e->getMessage());
        }
        self::$access = null;
        try {
            $linker->profile('rvp')->asActor(new Actor('a'))->decideWhere(BulkCriteria::parse(['>=0.5']), ReviewDecision::Same, null, new BulkOptions(10, true));
            self::fail('anonymous');
        } catch (AccessDenied $e) {
            self::assertStringContainsString('identified actor', $e->getMessage());
        }
        try {
            $linker->profile('rvp')->asSystem()->decideWhere(BulkCriteria::parse(['>=0.5']), ReviewDecision::Same);
            self::fail('no tenant');
        } catch (InvalidQuery) {
            self::addToAssertionCount(1);
        }
        try {
            $linker->profile('rvp_quiet')->asSystem()->forTenant('a')->decideWhere(BulkCriteria::parse(['>=0.5']), ReviewDecision::Same, 'a note');
            self::fail('notes off');
        } catch (InvalidQuery $e) {
            self::assertStringContainsString('notes: false', $e->getMessage());
        }
        try {
            $a->decideWhere(BulkCriteria::parse(['>=0.5']), ReviewDecision::Same, str_repeat('x', 495));
            self::fail('note');
        } catch (InvalidQuery $e) {
            self::assertStringContainsString('494', $e->getMessage());
        }
        try {
            $a->bulkCeiling(0);
            self::fail('ceiling');
        } catch (InvalidQuery) {
            self::addToAssertionCount(1);
        }
        try {
            $a->bulkCeiling(5)->decideWhere(BulkCriteria::parse(['>=0']), ReviewDecision::Same, null, new BulkOptions(6));
            self::fail('over the configured ceiling');
        } catch (InvalidQuery $e) {
            self::assertStringContainsString('at most 5', $e->getMessage());
        }
        self::assertSame($before, self::decided());
        // an actor of the tenant decides in bulk as user:<id>
        $viewer = $linker->profile('rvp')->asActor(new Actor('a', 'jane'));
        $top = sprintf('>=%.9F', max([0.0, ...array_column(self::openPairs(), 2)]));
        $viewer->decideWhere(BulkCriteria::parse([$top]), ReviewDecision::Different, null, new BulkOptions(100, true));
        self::assertSame('user:jane', self::$connection->fetchValue(sprintf("SELECT actor FROM %s WHERE tenant = 'string:a' ORDER BY seq DESC LIMIT 1", self::t('rvp', 'decision_log'))));
        $viewer->decideWhere(BulkCriteria::parse([$top]), ReviewDecision::Different, null, new BulkOptions(100, true, true));
        self::dedupe('rvp', 'a');
    }

    public function testTheBulkCommandIsADryRunUnlessConfirmed(): void
    {
        $linker = self::linker(self::$connection);
        $command = new CommandTester(new LinkageDecideWhereCommand($linker));
        $base = ['profile' => 'rvp', '--tenant' => 'a', '--decision' => 'different'];
        self::assertSame(1, $command->execute($base));
        self::assertStringContainsString('decide-where needs a probability bound, e.g. --p=">=0.97"', $command->getDisplay());
        self::assertSame(2, $command->execute(['profile' => 'rvp', '--tenant' => 'a', '--p' => ['>=0.3']]));
        self::assertSame(2, $command->execute($base + ['--p' => ['>=0.3'], '--max' => 'x']));
        self::assertSame(1, $command->execute($base + ['--p' => ['>=oops']]));
        self::assertSame(1, $command->execute(['profile' => 'rvp', '--decision' => 'different', '--p' => ['>=0.3']]), 'a tenant-scoped index needs --tenant');
        $open = count(self::openPairs());
        $before = self::decided();
        self::assertSame(0, $command->execute($base + ['--probability' => ['>=0', '<=1']]));
        self::assertSame(0, $command->execute($base + ['--p' => ['>=0'], '--probability' => ['<=1']]), 'both spellings combine');
        self::assertStringContainsString('Dry run: ' . $open . ' pair(s) would be decided "different"', $command->getDisplay());
        self::assertSame($before, self::decided());
        self::assertSame(1, $command->execute($base + ['--p' => ['>=0'], '--max' => '1', '--yes' => true]));
        self::assertStringContainsString('more than --max 1', $command->getDisplay());
        self::assertSame(0, $command->execute($base + ['--probability' => ['>=0'], '--apply' => true, '--note' => 'cmd bulk']));
        self::assertStringContainsString($open . ' pair(s) selected', $command->getDisplay());
        self::assertCount($open, array_diff(self::decided(), $before));
        $row = self::$connection->fetchAll(sprintf("SELECT actor, via FROM %s WHERE tenant = 'string:a' ORDER BY seq DESC LIMIT 1", self::t('rvp', 'decision_log')))[0];
        self::assertSame(['actor' => 'system:fuzzphony:linkage:decide-where', 'via' => 'bulk-command'], $row);
        self::assertSame(0, $command->execute($base + ['--p' => ['>=0'], '--yes' => true, '--undo' => true, '--format' => 'json']));
        $json = json_decode($command->getDisplay(), true);
        self::assertIsArray($json);
        self::assertSame([true, true, $open], [$json['applied'], $json['undo'], $json['changed']]);
        self::assertSame($before, self::decided());
        self::dedupe('rvp', 'a');
    }
    public function testTheReviewAndDecideCommandsSayRemovedAndConflictAndCompleteProfiles(): void
    {
        $linker = self::linker(self::$connection);
        $review = new CommandTester(new LinkageReviewCommand($linker));
        self::assertSame(0, $review->execute(["profile" => "rvp", "--tenant" => "nobody"]));
        self::assertStringContainsString("No open review pair.", $review->getDisplay());
        self::assertContains("rvp", new CommandCompletionTester(new LinkageReviewCommand($linker))->complete([""]));

        $decide = new CommandTester(new LinkageDecideCommand($linker));
        $base = ["profile" => "rvp", "--tenant" => "a"];
        self::assertSame(0, $decide->execute($base + ["a" => "5", "b" => "6", "decision" => "same"]));
        self::assertSame(0, $decide->execute($base + ["a" => "6", "b" => "7", "decision" => "same"]));
        self::assertSame(0, $decide->execute($base + ["a" => "5", "b" => "7", "decision" => "different"]));
        self::assertStringContainsString("Conflict: ", $decide->getDisplay());
        self::assertStringContainsString("5 ~ 6, 6 ~ 7", $decide->getDisplay());
        self::assertSame(0, $decide->execute($base + ["a" => "5", "b" => "7", "decision" => "same"]));
        self::assertStringContainsString("5 ~ 7: decided same (was different)", $decide->getDisplay());
        foreach ([[5, 6], [6, 7], [5, 7]] as [$a, $b]) {
            self::assertSame(0, $decide->execute($base + ["a" => (string) $a, "b" => (string) $b, "--undo" => true]));
        }
        self::assertStringContainsString("5 ~ 7: the \"same\" decision is removed; the next dedupe run applies it.", $decide->getDisplay());
        $completion = new CommandCompletionTester(new LinkageDecideCommand($linker));
        self::assertContains("rvp", $completion->complete([""]));
        self::assertSame(["same", "different"], $completion->complete(["rvp", "1", "2", ""]));

        $where = new CommandTester(new LinkageDecideWhereCommand($linker));
        self::assertSame(0, $where->execute($base + ["--decision" => "same", "--p" => [">=0"], "--undo" => true]));
        self::assertStringContainsString("(including decisions made by hand)", $where->getDisplay());
        $whereCompletion = new CommandCompletionTester(new LinkageDecideWhereCommand($linker));
        self::assertContains("rvp", $whereCompletion->complete([""]));
        self::assertSame(["same", "different"], $whereCompletion->complete(["rvp", "--decision", ""]));
    }
    public function testTheLinkageDoctorRunsTheDecisionAndPrivacyChecksOfAProfileWithDedupe(): void
    {
        $fz = self::fuzzphony();
        $names = array_map(static fn($c): string => $c->name, new LinkageDoctor($fz, self::profiles($fz), self::$connection, self::$names)->checks(self::index()));

        self::assertContains("Linkage \"rvp\" profile", $names);
        self::assertNotSame([], array_filter($names, static fn(string $n): bool => str_contains($n, "data protection")), "the privacy checks are part of it");
    }
}
