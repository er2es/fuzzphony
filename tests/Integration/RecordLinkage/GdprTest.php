<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageAuditCommand;
use Fuzzphony\Bundle\Command\LinkageErasedCommand;
use Fuzzphony\Bundle\Command\LinkageForgetCommand;
use Fuzzphony\Bundle\Command\LinkagePurgeCommand;
use Fuzzphony\Bundle\Command\LinkageSubjectCommand;
use Fuzzphony\Core\Analytics\SearchRecord;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\AccessDenied;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Observability\NullMetricsCollector;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\GrantRole;
use Fuzzphony\Engine\Postgres\Schema\Grants;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Dedupe\Fingerprint;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Doctor\DecisionDoctor;
use Fuzzphony\RecordLinkage\Doctor\PrivacyDoctor;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Maintenance\PurgeJob;
use Fuzzphony\RecordLinkage\Maintenance\RetrainSchedule;
use Fuzzphony\RecordLinkage\Privacy\ErasureOptions;
use Fuzzphony\RecordLinkage\Privacy\LinkagePrivacy;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use Fuzzphony\RecordLinkage\Privacy\Retention;
use Fuzzphony\RecordLinkage\Review\AuditChain;
use Fuzzphony\RecordLinkage\Review\ReviewDecision;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Security\LinkAuthorizer;
use Fuzzphony\RecordLinkage\Weights\PostgresWeights;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Fuzzphony\Tests\Integration\InterceptingConnection;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use Fuzzphony\Tests\Support\ChildProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * GDPR / data protection of record linkage end to end (spec-linkage-gdpr.md section 10): forget leaves nothing in any linkage table (key
 * and fingerprint), the block list survives reruns, decisions, a forget during a run and a restore with the erasure-log import; the
 * remaining cluster is re-clustered; audit redaction keeps the chain valid; the subject report; retention purge and its job; the
 * FUZZPHONY_LINK_ERASE attribute, real roles, tenant isolation and offboarding, idempotence, concurrency, forged keys and injection.
 */
final class GdprTest extends TestCase
{
    use LinkageFixture;
    private const array PROFILE = [
        'index' => 'lkgd_people', 'locales' => ['hu', 'en'],
        'compare' => [
            'name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'], 'mother_name' => 'person_name',
            'birth_place' => 'place', 'birth_date' => 'date', 'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id'],
        ],
        'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
        'thresholds' => ['match' => 0.9, 'review' => 0.3],
        'dedupe' => true,
    ];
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
    }

    /** Every test gets its own pristine data (the build takes well under a second): no test depends on what another one erased, decided or ran. */
    private static function build(): void
    {
        self::$names = new Names();
        self::dropAll();
        self::$connection->execute('CREATE TABLE fz_lkgd_person (id bigint PRIMARY KEY, tenant text NOT NULL, name text, birth_name text, mother_name text, birth_place text, birth_date date, tax_id text)');
        $rows = [
            [1, 'a', 'Kovács János', '', 'Szabó Mária', 'Budapest', '1975-03-12', '8123456786'],
            [2, 'a', 'Kovacs Janos', '', 'Szabo Maria', 'Budapest', '1975-03-12', '8123456786'],
            [3, 'a', 'Kovács János', '', 'Szabó Mária', 'Budapest', '1975-03-12', ''],
            [5, 'a', 'Szabó István', '', 'Tóth Anna', 'Szeged', '1990-01-01', ''],
            [6, 'a', 'Szabo Pista', '', '', 'Szeged', '1990-01-01', ''],
            [1001, 'b', 'Kovács János', '', 'Szabó Mária', 'Budapest', '1975-03-12', '8123456786'],
            [1002, 'b', 'Kovacs Janos', '', 'Szabo Maria', 'Budapest', '1975-03-12', '8123456786'],
        ];
        mt_srand(20261130);
        for ($id = 8; $id < 120; ++$id) {
            $rows[] = [$id, 'a', self::FAMILIES[mt_rand(0, 9)] . ' ' . self::GIVENS[mt_rand(0, 9)], '', self::FAMILIES[mt_rand(0, 9)] . ' ' . self::GIVENS[mt_rand(0, 9)], self::PLACES[mt_rand(0, 4)], sprintf('19%02d-%02d-%02d', mt_rand(40, 99), mt_rand(1, 12), mt_rand(1, 28)), ''];
        }
        foreach ($rows as $row) {
            self::$connection->execute('INSERT INTO fz_lkgd_person VALUES (:a, :b, :c, :d, :e, :f, CAST(:g AS date), :h)', ['a' => $row[0], 'b' => $row[1], 'c' => $row[2], 'd' => $row[3], 'e' => $row[4], 'f' => $row[5], 'g' => $row[6], 'h' => $row[7]]);
        }
        $fz = self::fuzzphony();
        $fz->schema()->apply(self::$connection);
        $fz->reindex('lkgd_people');
        $profiles = self::profiles($fz);
        DedupeSchema::plan(self::$names, $profiles, $fz)->apply(self::$connection);
        $definition = $profiles->get('gdp');
        $model = Model::fromPriors(ComparatorFactory::build($definition, PackLoader::load($definition->locales)), 0.1);
        foreach (['string:a', 'string:b'] as $tenant) {
            self::$connection->execute(
                sprintf("INSERT INTO %s (profile, tenant, version, active, index_name, rows_at_train, seed, params, stats) VALUES ('gdp', :t, 3, true, 'lkgd_people', 120, 1, CAST(:j AS jsonb), '{}')", self::$names->linkageWeights()),
                ['t' => $tenant, 'j' => json_encode(WeightsStore::encode($model, []), \JSON_THROW_ON_ERROR)],
            );
        }
        self::dedupe('a');
        self::dedupe('b');
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::dropAll();
    }

    #[\Override]
    protected function setUp(): void
    {
        self::build();
        self::$access = null;
        self::$records = [];
    }

    private static function dropAll(): void
    {
        $tables = ['fz_lkgd_person', self::$names->linkageWeights(), self::$names->linkageMeta()];
        foreach (DedupeSchema::objects() as $object) {
            $tables[] = self::t($object);
        }
        foreach (self::$connection->fetchAll("SELECT tablename FROM pg_tables WHERE tablename LIKE 'fuzzphony\\_lk\\_gdp\\_\\_%'") as $runtime) {
            $tables[] = Coerce::str($runtime['tablename']);
        }
        self::$connection->execute(sprintf('DROP SEQUENCE IF EXISTS %s', self::t('cluster_seq')));
        self::$connection->execute('DROP TABLE IF EXISTS ' . implode(', ', array_unique($tables)) . ' CASCADE');
        self::$connection->execute('DROP TABLE IF EXISTS fuzzphony_lkgd_people, fuzzphony_lkgd_people__vocab, fuzzphony_lkgd_people__next, fuzzphony_lkgd_people__changes CASCADE');
    }

    #[\Override]
    private static function index(): IndexDefinition
    {
        return IndexDefinition::builder('lkgd_people')->fromTable('fz_lkgd_person')
            ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('mother_name', 'C', fuzzy: true)
            ->field('birth_place', 'C', fuzzy: true)->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('tenant', 'string')->tenant('tenant')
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
        $profiles->register(ProfileLoader::fromArray('gdp', self::PROFILE), 'test');

        return $profiles;
    }

    /** A child process's own connection (gdpr_bridge_child.php). */
    public static function useConnection(Connection $connection): void
    {
        self::$connection = $connection;
        self::$names = new Names();
    }

    public static function linker(Connection $connection, ?LinkAuthorizer $authorizer = null, ?Connection $writer = null, string $pepper = ''): Linker
    {
        $fz = self::fuzzphony();

        return new Linker($fz, self::profiles($fz), new PostgresWeights($connection, self::$names ?? new Names()), new NullMetricsCollector(), $authorizer, $connection, $writer, new Pepper($pepper));
    }

    private static function privacy(Retention $retention = new Retention(), string $pepper = ''): LinkagePrivacy
    {
        $fz = self::fuzzphony();

        return new LinkagePrivacy($fz, self::$connection, self::profiles($fz), $retention, new Pepper($pepper));
    }

    private static function dedupe(string $tenant, ?\Closure $progress = null): void
    {
        $fz = self::fuzzphony();
        $result = new DedupeRun($fz, self::$connection, self::profiles($fz), new PostgresWeights(self::$connection, self::$names))->run('gdp', $tenant, progress: $progress);
        self::assertSame('done', $result->status);
    }

    private static function t(string $object): string
    {
        return self::$names->linkageDedupe('gdp', $object);
    }

    /** @param array<string, scalar|null> $params */
    private static function scalar(string $sql, array $params = []): int
    {
        return Coerce::int(self::$connection->fetchValue($sql, $params));
    }

    private static function digest(string $tenantKey, string $key): string
    {
        return Coerce::str(self::$connection->fetchValue(sprintf("SELECT encode(%s, 'hex')", Fingerprint::digestSql(sprintf("(SELECT value FROM %s WHERE name = 'salt')", self::$names->linkageMeta()), 'CAST(:t AS text)', 'CAST(:k AS text)')), ['t' => $tenantKey, 'k' => $key]));
    }

    /**
     * Every column of every linkage table of the profile that can name the key or hold one of the given byte strings (fingerprints, the
     * digest): the tables the schema generator creates (DedupeSchema::objects()) and any run-time table of a run; key columns (id, a, b)
     * by equality, bytea by value, text by equality or as the hex of a byte string, jsonb by a key-named member (last, key, id, a, b) or
     * the hex, arrays by the hex. The block list's own digest is the one expected remnant. table.column => count.
     *
     * @param list<string> $bytes hex
     *
     * @return array<string, int>
     */
    private static function remnants(string $tenantKey, string $key, array $bytes): array
    {
        // the exact list: the dedupe tables of the profile, the run-time tables, and the shared weights and meta tables (which must hold no key either)
        $tables = ['fuzzphony_linkage_meta', 'fuzzphony_linkage_weights', ...array_map(static fn(string $o): string => self::$names->linkageDedupeName('gdp', $o), DedupeSchema::objects())];
        foreach (self::$connection->fetchAll("SELECT relname FROM pg_class WHERE relkind = 'r' AND relname ~ '^fuzzphony_lk_gdp__(keys|cand|veto|parts)_[0-9]+$'") as $runtime) {
            $tables[] = Coerce::str($runtime['relname']);
        }
        $hexes = '{' . implode(',', $bytes) . '}';
        $found = [];
        foreach ($tables as $table) {
            $columns = self::$connection->fetchAll('SELECT column_name AS c, data_type AS d FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :t ORDER BY 1', ['t' => $table]);
            self::assertNotSame([], $columns, $table . ' exists');
            $hasTenant = in_array('tenant', array_column($columns, 'c'), true);
            $where = $hasTenant ? 'tenant = :tk AND ' : '';
            $params = $hasTenant ? ['tk' => $tenantKey] : [];
            foreach ($columns as $col) {
                $column = Coerce::str($col['c']);
                $type = Coerce::str($col['d']);
                $sql = match (true) {
                    $column === 'tenant' => null,
                    in_array($column, ['id', 'a', 'b'], true) => 'CAST(%s AS text) = :k',
                    $type === 'bytea' => $table === self::$names->linkageDedupeName('gdp', 'erased') && $column === 'digest' ? null : "encode(%s, 'hex') = ANY(CAST(:h AS text[]))",
                    $type === 'text', $type === 'character' => "(%1\$s = :k OR %1\$s ~* ANY(CAST(:h AS text[])))",
                    $type === 'jsonb' => "(CAST(%1\$s AS text) ~ :j OR CAST(%1\$s AS text) ~* ANY(CAST(:h AS text[])))",
                    $type === 'ARRAY' => 'CAST(%s AS text) ~* ANY(CAST(:h AS text[]))',
                    default => null, // numbers, booleans, times: no key, no value
                };
                if ($sql === null) {
                    continue;
                }
                $bind = $params + (str_contains($sql, ':k') ? ['k' => $key] : []) + (str_contains($sql, ':h') ? ['h' => $bytes === [] ? '{}' : $hexes] : [])
                    + (str_contains($sql, ':j') ? ['j' => '("(last|key|id|a|b)": *"?' . preg_quote($key, '/') . '"?[,} ]|"at": *\[[^]]*\y' . preg_quote($key, '/') . '\y)'] : []);
                $n = self::scalar(sprintf('SELECT count(*) FROM %s WHERE %s%s', $table, $where, sprintf($sql, '"' . $column . '"')), $bind);
                if ($n > 0) {
                    $found[$table . '.' . $column] = $n;
                }
            }
        }

        return $found;
    }

    public function testForgetLeavesNothingInAnyLinkageTableAndKeepsTheChainValid(): void
    {
        $a = self::linker(self::$connection)->profile('gdp')->asActor(new Actor('a', 'dpo'));
        self::assertNotNull($a->clusterOf(2), 'rows 1, 2 and 3 are one person');
        $a->decide(2, 5, ReviewDecision::Different, 'not the same');
        $a->decide(1, 2, ReviewDecision::Same);
        $fps = array_map(static fn(array $r): string => Coerce::str($r['f']), self::$connection->fetchAll(sprintf("SELECT encode(fp, 'hex') AS f FROM %s WHERE tenant = 'string:a' AND id = 2 UNION SELECT encode(fp_a, 'hex') FROM %s WHERE tenant = 'string:a' AND a = 2 UNION SELECT encode(fp_b, 'hex') FROM %s WHERE tenant = 'string:a' AND b = 2", self::t('clusters'), self::t('decisions'), self::t('decisions'))));
        self::assertNotSame([], $fps);
        $digest = self::digest('string:a', '2');
        self::assertNotSame([], self::remnants('string:a', '2', $fps));

        $dry = $a->forget(2, options: new ErasureOptions(dryRun: true));
        self::assertTrue($dry->dryRun);
        self::assertSame(2, $dry->decisions);
        self::assertNotSame([], self::remnants('string:a', '2', $fps), 'a dry run changes nothing');
        $report = $a->forget(2);
        self::assertEquals(['reason' => 'erasure', 'listed' => true, 'changed' => true, 'decisions' => 2, 'members' => 1, 'dry_run' => false] + $report->toArray(), $report->toArray());
        self::assertGreaterThan(0, $report->pairs);
        self::assertGreaterThanOrEqual(2, $report->auditRedacted, 'the two decide rows');
        self::assertSame([], self::remnants('string:a', '2', [...$fps, $digest]), 'nothing names the key or holds its fingerprint (the digest only in the block list)');
        self::assertSame(1, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND digest = decode(:d, 'hex')", self::t('erased')), ['d' => $digest]));
        self::assertNull(AuditChain::verify(self::$connection, self::t('decision_log'), 'string:a')['broken'], 'redaction keeps the chain valid');
        $forget = self::$connection->fetchAll(sprintf("SELECT a, b, nonce, actor, via FROM %s WHERE tenant = 'string:a' ORDER BY seq DESC LIMIT 1", self::t('decision_log')))[0];
        self::assertSame(['a' => null, 'b' => null, 'nonce' => null, 'actor' => 'user:dpo', 'via' => 'api'], $forget, 'the forget row names nobody');
        // the rest of the cluster stays (1 and 3 are still the same person)
        self::assertSame([1, 3], $a->clusterOf(1)->members ?? []);
        // idempotent: a second forget changes and logs nothing
        $rows = self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a'", self::t('decision_log')));
        $again = $a->forget('2');
        self::assertFalse($again->changed);
        self::assertFalse($again->listed);
        self::assertSame($rows, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a'", self::t('decision_log'))));
        // a decision on an erased key is refused like a key that is no row
        try {
            $a->decide(1, 2, ReviewDecision::Same);
            self::fail('refused');
        } catch (InvalidQuery $e) {
            self::assertStringContainsString('a key given is not one of them', $e->getMessage());
        }
        // the block list survives a rerun: the key never comes back
        self::dedupe('a');
        self::assertSame([], self::remnants('string:a', '2', [...$fps, $digest]));
        self::assertNull($a->clusterOf(2));
        // the search log has the action, never a key
        self::assertSame([], array_values(array_filter(array_map(static fn(SearchRecord $r): string => $r->query, self::$records), static fn(string $q): bool => !in_array($q, ['forget:gdp', 'cluster:gdp', 'decide:gdp'], true))));
    }

    public function testADecisionRestoredWithAnErasedKeyNeverBringsItBack(): void
    {
        // a backup restored the decision (with the key) after the forget: the run ignores it and the key stays out
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, decision, actor) VALUES ('string:a', 2, 3, 's', 'user:x') ON CONFLICT DO NOTHING", self::t('decisions')));
        self::linker(self::$connection)->profile('gdp')->asSystem()->forTenant('a')->forget(2);
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, decision, actor) VALUES ('string:a', 2, 3, 's', 'user:x') ON CONFLICT DO NOTHING", self::t('decisions')));
        self::dedupe('a');
        self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND id = 2", self::t('clusters'))));
        // the doctor names the restored row of an erased key
        $errors = array_filter(new PrivacyDoctor(self::$connection, self::$names, self::privacy())->checks(self::profiles(self::fuzzphony())->get('gdp'), self::index()), static fn(Check $c): bool => str_ends_with($c->name, ': erased keys'));
        self::assertCount(1, $errors);
        self::$connection->execute(sprintf("DELETE FROM %s WHERE tenant = 'string:a' AND a = 2", self::t('decisions')));
    }

    public function testAForgetDuringARunIsHonouredAtTheSwap(): void
    {
        $other = PostgresTestCase::connect();
        $done = false;
        self::dedupe('a', static function (string $phase) use ($other, &$done): void {
            if ($phase === 'score' && !$done) {
                $done = true;
                self::linker($other)->profile('gdp')->asSystem()->forTenant('a')->forget(3, 'objection');
            }
        });
        self::assertTrue($done);
        self::assertSame([], self::remnants('string:a', '3', []), 'the run that took 3 in before the forget does not resurrect it');
        self::assertSame('objection', self::linker(self::$connection)->profile('gdp')->asSystem()->forTenant('a')->subjectReport(3)->erased['reason'] ?? null);
        self::assertNotContains(3, self::linker(self::$connection)->profile('gdp')->asSystem()->forTenant('a')->clusterOf(1)->members ?? [], 'the erased row is in no cluster');
        // unforget (a mistaken objection): logged; the next run takes the row in again
        $erasure = self::privacy()->erasure(self::profiles(self::fuzzphony())->get('gdp'), 'string:a');
        self::assertTrue($erasure->unforget(3, 'system:test', 'command'));
        self::assertFalse($erasure->unforget(3, 'system:test', 'command'));
        self::assertSame('unforget', self::$connection->fetchValue(sprintf("SELECT action FROM %s WHERE tenant = 'string:a' ORDER BY seq DESC LIMIT 1", self::t('decision_log'))));
        self::dedupe('a');
        self::assertContains(3, self::linker(self::$connection)->profile('gdp')->asSystem()->forTenant('a')->clusterOf(3)->members ?? [], 'after the unforget the row is in a cluster again');
    }

    public function testTheRemainingMembersAreReclusteredLocally(): void
    {
        // a chain 401-402-403-404-405 of match edges in the last run's cluster 9001: forgetting 403 splits it in two
        $run = self::scalar(sprintf("SELECT max(run_id) FROM %s WHERE tenant = 'string:a' AND status = 'done'", self::t('runs')));
        foreach ([401, 402, 403, 404, 405] as $id) {
            self::$connection->execute(sprintf("INSERT INTO %s (tenant, id, cluster_id, run_id) VALUES ('string:a', :i, 9001, :r)", self::t('clusters')), ['i' => $id, 'r' => $run]);
        }
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, cluster_id) VALUES ('string:a', 9001)", self::t('cluster_ids')));
        foreach ([[401, 402], [402, 403], [403, 404], [404, 405]] as [$x, $y]) {
            self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, run_id, probability, verdict, levels, weights_version) VALUES ('string:a', :a, :b, :r, 0.99, 'm', '{0,0,0,0,0}', 3)", self::t('pairs')), ['a' => $x, 'b' => $y, 'r' => $run]);
        }
        $q = self::linker(self::$connection)->profile('gdp')->asSystem()->forTenant('a');
        $report = $q->forget(403);
        self::assertSame(1, $report->clustersSplit);
        self::assertFalse($report->clusterDissolved);
        self::assertSame(2, $report->pairs);
        $left = $q->clusterOf(401);
        $right = $q->clusterOf(404);
        self::assertNotNull($left);
        self::assertNotNull($right);
        self::assertSame([401, 402], $left->members);
        self::assertSame([404, 405], $right->members);
        self::assertNotSame($left->clusterId, $right->clusterId);
        self::assertContains(9001, [$left->clusterId, $right->clusterId], 'one part keeps the id');
        self::assertNotContains(403, [$left->clusterId, $right->clusterId], 'no id derives from the erased key');
        // a part of one row is dissolved
        $report = $q->forget(402);
        self::assertSame(0, $report->clustersSplit);
        self::assertTrue($report->clusterDissolved);
        self::assertNull($q->clusterOf(401));
        foreach ([401, 404, 405] as $id) {
            $q->forget($id);
        }
        self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND id BETWEEN 401 AND 405", self::t('clusters'))));
    }

    /** @param list<int> $members */
    private static function seedCluster(mixed $run, int $id, array $members): void
    {
        foreach ($members as $m) {
            self::$connection->execute(sprintf("INSERT INTO %s (tenant, id, cluster_id, run_id) VALUES ('string:a', :i, :c, :r)", self::t('clusters')), ['i' => $m, 'c' => $id, 'r' => Coerce::int($run)]);
        }
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, cluster_id) VALUES ('string:a', :c)", self::t('cluster_ids')), ['c' => $id]);
    }

    /** @param list<string> $body */
    private static function signed(LinkagePrivacy $privacy, array $body): string
    {
        $mac = Coerce::str(new \ReflectionMethod($privacy, 'mac')->invoke($privacy, hash('sha256', implode("\n", $body) . "\n", true)));

        return implode("\n", $body) . "\n" . json_encode(['mac' => $mac]) . "\n";
    }

    public function testReclusteringHonoursVetoesAndDecisionsAndDissolvesWhatIsLeftAlone(): void
    {
        $run = self::scalar(sprintf("SELECT max(run_id) FROM %s WHERE tenant = 'string:a' AND status = 'done'", self::t('runs')));
        self::$connection->execute(sprintf("DELETE FROM %s WHERE tenant = 'string:a' AND id BETWEEN 61 AND 73 OR id >= 100001", self::t('clusters')));
        $pair = static function (int $x, int $y, string $verdict) use ($run): void {
            self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, run_id, probability, verdict, levels, weights_version) VALUES ('string:a', :a, :b, :r, 0.99, :v, '{0,0,0,0,0}', 3)", self::t('pairs')), ['a' => $x, 'b' => $y, 'r' => $run, 'v' => $verdict]);
        };
        // 61 ~ 62 ~ 63 ~ 64, 64 vetoed against 65, 900061 is a row that is gone with a decision naming it; forgetting 63 leaves 61-62 together
        self::seedCluster($run, 9002, [61, 62, 63, 64, 65, 900061]);
        foreach ([[61, 62], [62, 63], [63, 64], [61, 900061]] as [$x, $y]) {
            $pair($x, $y, 'm');
        }
        $pair(64, 65, 'v');
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, decision, actor) VALUES ('string:a', 61, 900061, 's', 'system:test')", self::t('decisions')));
        $q = self::linker(self::$connection)->profile('gdp')->asSystem()->forTenant('a');
        $q->decide(61, 62, ReviewDecision::Same);
        // 71 and 72 are linked through 73 only
        self::seedCluster($run, 9003, [71, 72, 73]);
        $pair(71, 73, 'm');
        $pair(72, 73, 'm');
        // a chain of 55 rows is more than the largest cluster (50): what is left after a forget is cut again
        self::seedCluster($run, 9004, range(100001, 100055));
        for ($i = 100001; $i < 100055; ++$i) {
            $pair($i, $i + 1, 'm');
        }
        try {
            $report = $q->forget(63);
            self::assertFalse($report->clusterDissolved);
            self::assertSame([61, 62, 900061], $q->clusterOf(61)?->members, 'the edge to the row that is gone still links; its decision is not applied');
            self::assertNull($q->clusterOf(64), 'a row left alone leaves its cluster');
            self::assertNull($q->clusterOf(65));
            $dissolved = $q->forget(73);
            self::assertTrue($dissolved->clusterDissolved, 'two rows with nothing between them are no cluster');
            self::assertNull($q->clusterOf(71));
            $q->forget(100055);
            self::assertGreaterThan(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND guard_cut", self::t('clusters'))), 'the rows of a cut edge are marked');
        } finally {
            self::$connection->execute(sprintf("DELETE FROM %s WHERE tenant = 'string:a' AND cluster_id IN (9002, 9003, 9004)", self::t('clusters')));
            self::$connection->execute(sprintf("DELETE FROM %s WHERE tenant = 'string:a' AND cluster_id IN (9002, 9003, 9004)", self::t('cluster_ids')));
            self::$connection->execute(sprintf("DELETE FROM %s WHERE tenant = 'string:a' AND (a >= 61 AND a <= 73 OR a = 900061 OR a >= 100001)", self::t('pairs')));
            self::$connection->execute(sprintf("DELETE FROM %s WHERE tenant = 'string:a' AND (a >= 61 AND a <= 73 OR a = 900061 OR a >= 100001)", self::t('decisions')));
            self::$connection->execute(sprintf("DELETE FROM %s WHERE tenant = 'string:a' AND digest IN (decode(:d1, 'hex'), decode(:d2, 'hex'), decode(:d3, 'hex'))", self::t('erased')), ['d1' => self::digest('string:a', '63'), 'd2' => self::digest('string:a', '73'), 'd3' => self::digest('string:a', '100055')]);
        }
    }

    public function testRestoreDetectionAndTheErasureLogImport(): void
    {
        $privacy = self::privacy();
        $profile = self::profiles(self::fuzzphony())->get('gdp');
        $q = self::linker(self::$connection)->profile('gdp')->asSystem()->forTenant('a');
        $q->forget(6);
        $out = fopen('php://memory', 'w+b');
        self::assertIsResource($out);
        $count = $privacy->export($profile, null, $out);
        rewind($out);
        $file = (string) stream_get_contents($out);
        self::assertSame($count + 2, substr_count($file, "\n"));
        self::assertStringNotContainsString('"6"', $file, 'digests only, never a key');
        self::assertStringNotContainsString('actor', $file);
        // the restore: an older block list (6 not on it), the row back in the clusters after a run, the database identity changed
        $erased = self::$connection->fetchAll(sprintf("SELECT tenant, encode(digest, 'hex') AS d, at, actor, reason FROM %s", self::t('erased')));
        self::$connection->execute(sprintf('DELETE FROM %s', self::t('erased')));
        self::$connection->execute(sprintf("UPDATE %s SET value = convert_to('other:1:1', 'UTF8') WHERE name = :n", self::$names->linkageMeta()), ['n' => DedupeSchema::identityName('gdp')]);
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, decision, actor) VALUES ('string:a', 5, 6, 's', 'user:x')", self::t('decisions')));
        self::dedupe('a');
        self::assertNotSame([], self::remnants('string:a', '6', []), 'resurrected by the restore');
        $doctor = static fn(): array => new PrivacyDoctor(self::$connection, self::$names, $privacy)->checks($profile, self::index());
        // a leftover run-time table is reported
        self::$connection->execute(sprintf('CREATE TABLE %s (id bigint)', self::t('keys_999999')));
        try {
            self::assertCount(1, array_filter($doctor(), static fn(Check $c): bool => str_ends_with($c->name, ': run-time tables')));
        } finally {
            self::$connection->execute(sprintf('DROP TABLE %s', self::t('keys_999999')));
        }
        $restore = array_values(array_filter($doctor(), static fn(Check $c): bool => str_ends_with($c->name, ': restore')));
        self::assertCount(1, $restore);
        self::assertSame(CheckStatus::Warning, $restore[0]->status);
        // a tampered or foreign file is refused before any write
        foreach ([str_replace('"erasure"', '"objection"', $file), preg_replace('/"profile":"gdp"/', '"profile":"other"', $file), "{}\n{\"mac\":\"00\"}\n", ''] as $bad) {
            try {
                $privacy->import($profile, (string) $bad, 'system:test');
                self::fail('refused');
            } catch (InvalidQuery $e) {
                self::assertStringStartsWith('Not a valid erasure-log export', $e->getMessage());
            }
        }
        self::assertSame(0, self::scalar(sprintf('SELECT count(*) FROM %s', self::t('erased'))));
        // the restored block list itself is back with the export only: before the import, put the entries back and the doctor sees the rows
        $result = $privacy->import($profile, $file, 'system:test');
        self::assertSame($count, $result['entries']);
        self::assertSame($count, $result['listed']);
        self::assertGreaterThanOrEqual(1, $result['keys']);
        self::assertSame([], self::remnants('string:a', '6', []), 'the restored rows are erased again');
        self::assertSame([], array_values(array_filter($doctor(), static fn(Check $c): bool => str_ends_with($c->name, ': erased keys'))));
        self::assertSame([], array_values(array_filter($doctor(), static fn(Check $c): bool => str_ends_with($c->name, ': restore'))), 'the import stores the current identity');
        self::assertSame(count($erased), self::scalar(sprintf('SELECT count(*) FROM %s', self::t('erased'))));
        // idempotent
        self::assertSame(0, $privacy->import($profile, $file, 'system:test')['listed']);
        self::assertNull(AuditChain::verify(self::$connection, self::t('decision_log'), 'string:a')['broken']);
    }

    public function testRetentionPurgesAPrefixOfTheChainOrphansAndOldReview(): void
    {
        $q = self::linker(self::$connection)->profile('gdp')->asSystem()->forTenant('a');
        $q->decide(8, 9, ReviewDecision::Different);
        $q->decide(10, 11, ReviewDecision::Different);
        $q->decide(12, 13, ReviewDecision::Different);
        $log = self::t('decision_log');
        // the oldest three rows are past the 730 days (their hash is invalid now, but they are the ones that go)
        $oldest = array_map(static fn(array $r): int => Coerce::int($r['seq']), self::$connection->fetchAll(sprintf("SELECT seq FROM %s WHERE tenant = 'string:a' ORDER BY seq LIMIT 3", $log)));
        self::$connection->execute(sprintf("UPDATE %s SET at = now() - interval '800 days' WHERE tenant = 'string:a' AND seq = ANY(CAST(:s AS bigint[]))", $log), ['s' => '{' . implode(',', $oldest) . '}']);
        // row 11 is deleted at the source: its decision becomes an orphan
        self::$connection->execute('DELETE FROM fz_lkgd_person WHERE id = 11');
        self::fuzzphony()->reindex('lkgd_people');
        $privacy = self::privacy();
        $profile = self::profiles(self::fuzzphony())->get('gdp');
        $retention = array_values(array_filter(new PrivacyDoctor(self::$connection, self::$names, $privacy)->checks($profile, self::index()), static fn(Check $c): bool => str_ends_with($c->name, ': retention')));
        self::assertSame(CheckStatus::Warning, $retention[0]->status);
        self::assertStringContainsString('3 audit row(s)', $retention[0]->message);

        $dry = $privacy->purge('gdp', true);
        self::assertSame(3, $dry[0]['counts']['audit'] ?? null);
        self::assertSame(3, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND at < now() - interval '700 days'", $log)), 'a dry run deletes nothing');
        $purgeCommand = new CommandTester(new LinkagePurgeCommand($privacy));
        self::assertSame(0, $purgeCommand->execute(['profile' => 'gdp', '--dry-run' => true]));
        self::assertStringContainsString('"gdp" (string:a): 1 orphans marked, 0 orphan decisions, 0 decisions, 0 review, 0 clusters, 3 audit', $purgeCommand->getDisplay());
        self::assertStringContainsString('Dry run: nothing was changed. Purged.', $purgeCommand->getDisplay());
        // the oldest rows were edited, so the chain no longer verifies: the audit command says where it breaks
        $auditCommand = new CommandTester(new LinkageAuditCommand($privacy));
        self::assertSame(1, $auditCommand->execute(['profile' => 'gdp', '--tenant' => 'a']));
        self::assertStringContainsString('The audit chain is BROKEN at seq', $auditCommand->getDisplay());
        $capped = self::privacy(new Retention(maxRows: 1))->purge('gdp')[0]['counts'];
        self::assertSame(1, $capped['audit'], 'max_rows caps a purge');
        self::assertSame(1, $capped['orphans_marked'], 'the orphan is marked, deleted only 30 days later');
        self::assertSame(0, $capped['orphan_decisions']);
        $job = new PurgeJob($privacy, new RetrainSchedule(60, 1, '02:00-05:00', 'fuzzphony.linkage.retention'), null, static fn(): float => (float) mktime(3, 0, 0, 1, 1, 2027));
        self::assertSame('Linkage retention purge: 2 audit.', $job->run(), 'the worker job reports the totals of what it purged');
        self::assertNull(AuditChain::verify(self::$connection, $log, 'string:a')['broken'], 'the rest of the chain verifies from its first row');
        self::assertSame('purge', self::$connection->fetchValue(sprintf("SELECT action FROM %s WHERE tenant = 'string:a' ORDER BY seq DESC LIMIT 1", $log)));
        self::$connection->execute(sprintf("UPDATE %s SET orphan_since = now() - interval '31 days' WHERE tenant = 'string:a' AND b = 11", self::t('decisions')));
        $purged = $privacy->purge('gdp');
        self::assertSame(1, $purged[0]['counts']['orphan_decisions']);
        self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND b = 11", self::t('decisions'))));
        self::assertSame(['purge', 'system:retention'], array_values(self::$connection->fetchAll(sprintf("SELECT action, actor FROM %s WHERE tenant = 'string:a' AND b = 11 ORDER BY seq DESC LIMIT 1", $log))[0]));
        // the last run finished 181 days ago: its open queue is kept (never silently dropped), the doctor says dedupe should run again
        $runs = self::t('runs');
        $finished = self::$connection->fetchValue(sprintf("SELECT finished_at FROM %s WHERE tenant = 'string:a' AND status = 'done' ORDER BY run_id DESC LIMIT 1", $runs));
        $review = self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a'", self::t('review')));
        self::assertGreaterThan(0, $review);
        self::$connection->execute(sprintf("UPDATE %s SET finished_at = now() - interval '181 days' WHERE tenant = 'string:a' AND status = 'done'", $runs));
        $rows = self::$connection->fetchValue(sprintf("SELECT CAST(stats AS text) FROM %s WHERE tenant = 'string:a' AND status = 'done' ORDER BY run_id DESC LIMIT 1", $runs));
        try {
            self::assertSame(0, $privacy->purge('gdp')[0]['counts']['review'] ?? 0);
            self::assertSame($review, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a'", self::t('review'))));
            $retention = array_values(array_filter(new PrivacyDoctor(self::$connection, self::$names, $privacy)->checks($profile, self::index()), static fn(Check $c): bool => str_ends_with($c->name, ': retention')));
            self::assertStringContainsString('older than review_days', $retention[0]->message);
            // the index looks rebuilt (far fewer rows than the last run saw): no decision is marked orphan
            self::$connection->execute(sprintf("UPDATE %s SET stats = jsonb_set(stats, '{rows}', '100000') WHERE tenant = 'string:a' AND status = 'done'", $runs));
            $q->decide(8, 9, ReviewDecision::Same);
            self::$connection->execute('DELETE FROM fz_lkgd_person WHERE id = 9');
            self::fuzzphony()->reindex('lkgd_people');
            $guarded = $privacy->purge('gdp')[0]['counts'];
            self::assertSame(1, $guarded['orphan_guard']);
            self::assertSame(0, $guarded['orphans_marked']);
            self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND orphan_since IS NOT NULL", self::t('decisions'))));
        } finally {
            self::$connection->execute(sprintf('UPDATE %s SET stats = CAST(:s AS jsonb) WHERE tenant = \'string:a\' AND status = \'done\'', $runs), ['s' => Coerce::str($rows)]);
            self::$connection->execute(sprintf("UPDATE %s SET finished_at = CAST(:f AS timestamptz) WHERE tenant = 'string:a' AND status = 'done'", $runs), ['f' => Coerce::str($finished)]);
            $q->undo(8, 9);
            $q->undo(10, 11);
        }
        self::assertSame([], self::privacy()->purge('gdp', true), 'nothing left past its retention');
    }

    public function testAnErasureLogWithAFaultyHeaderOrEntryIsRefusedEvenWhenSigned(): void
    {
        $privacy = self::privacy();
        $profile = self::profiles(self::fuzzphony())->get('gdp');
        $stream = fopen('php://memory', 'w+b');
        self::assertNotFalse($stream);
        $privacy->export($profile, null, $stream);
        rewind($stream);
        $lines = explode("\n", rtrim((string) stream_get_contents($stream), "\n"));
        array_pop($lines); // its MAC
        $header = Coerce::json($lines[0]);
        self::assertIsArray($header);
        $entry = json_encode(['tenant' => 'string:a', 'digest' => str_repeat('a', 64), 'at' => '2026-01-01T00:00:00.000000Z', 'reason' => 'erasure']);
        $cases = [
            'the header is not' => [json_encode(['format' => 'other'] + $header)],
            'exported for another profile' => [json_encode(['profile' => 'someone_else'] + $header)],
            'entry 1 is malformed' => [json_encode(['entries' => 1] + $header), '{"tenant":1}'],
            'the entry count does not match' => [json_encode(['entries' => 2] + $header), (string) $entry],
        ];
        foreach ($cases as $why => $body) {
            try {
                $privacy->import($profile, self::signed($privacy, array_map(strval(...), $body)), 'system:test');
                self::fail($why);
            } catch (InvalidQuery $e) {
                self::assertStringContainsString($why, $e->getMessage());
            }
        }
    }

    public function testATenantIsNotOffboardedWhileItsDedupeRunRuns(): void
    {
        $refused = null;
        self::dedupe('a', static function (string $phase) use (&$refused): void {
            if ($phase !== 'score' || $refused !== null) {
                return;
            }
            $other = new LinkagePrivacy(self::fuzzphony(), PostgresTestCase::connect(), self::profiles(self::fuzzphony()));
            try {
                $other->erasure(self::profiles(self::fuzzphony())->get('gdp'), 'string:a')->offboard('system:test', 'command', true);
                $refused = '';
            } catch (InvalidQuery $e) {
                $refused = $e->getMessage();
            }
        });

        self::assertStringContainsString('is running for this tenant: offboard after it ends', (string) $refused);
    }

    public function testAPurgeOfDecisionsAndClustersByAgeIsCountedAndADryRunChangesNothing(): void
    {
        $runs = self::t('runs');
        $finished = self::$connection->fetchValue(sprintf("SELECT finished_at FROM %s WHERE tenant = 'string:a' AND status = 'done' ORDER BY run_id DESC LIMIT 1", $runs));
        $q = self::linker(self::$connection)->profile('gdp')->asSystem()->forTenant('a');
        $q->decide(8, 9, ReviewDecision::Same);
        self::$connection->execute(sprintf("UPDATE %s SET decided_at = now() - interval '5 days' WHERE tenant = 'string:a' AND a = 8 AND b = 9", self::t('decisions')));
        self::$connection->execute(sprintf("UPDATE %s SET finished_at = now() - interval '5 days' WHERE tenant = 'string:a' AND status = 'done'", $runs));
        $before = [self::scalar(sprintf('SELECT count(*) FROM %s', self::t('decisions'))), self::scalar(sprintf('SELECT count(*) FROM %s', self::t('clusters')))];
        try {
            $counts = self::privacy(new Retention(decisionDays: 1, clusterDays: 1))->purge('gdp', true)[0]['counts'] ?? [];

            self::assertSame(1, $counts['decisions'] ?? null);
            self::assertGreaterThan(0, $counts['clusters'] ?? 0);
            self::assertSame($before, [self::scalar(sprintf('SELECT count(*) FROM %s', self::t('decisions'))), self::scalar(sprintf('SELECT count(*) FROM %s', self::t('clusters')))], 'a dry run changes nothing');
        } finally {
            self::$connection->execute(sprintf("UPDATE %s SET finished_at = CAST(:f AS timestamptz) WHERE tenant = 'string:a' AND status = 'done'", $runs), ['f' => Coerce::str($finished)]);
            $q->undo(8, 9);
        }
    }

    public function testThePurgeJobRunsAtMostDailyInsideItsWindowAndNeverThrows(): void
    {
        $now = (float) mktime(3, 0, 0, 1, 1, 2027);
        $clock = static function () use (&$now): float {
            return $now;
        };
        $job = new PurgeJob(self::privacy(), new RetrainSchedule(60, 1, '02:00-05:00', 'fuzzphony.linkage.retention'), null, $clock);
        self::assertNull($job->run(), 'nothing past its retention: no report');
        $now += 3600;
        self::assertNull($job->run(), 'once a day');
        $now += 86_400 + 3600 * 20; // 1 am the next day: outside the window
        self::assertNull($job->run());
        $broken = new PurgeJob(new LinkagePrivacy(self::fuzzphony(), new class (self::$connection) implements Connection {
            public function __construct(private Connection $inner) {}

            #[\Override]
            public function fetchAll(string $sql, array $params = []): array
            {
                throw new \RuntimeException('down');
            }

            #[\Override]
            public function fetchValue(string $sql, array $params = []): mixed
            {
                return $this->inner->fetchValue($sql, $params);
            }

            #[\Override]
            public function execute(string $sql, array $params = []): int
            {
                return $this->inner->execute($sql, $params);
            }

            #[\Override]
            public function transactional(callable $callback): mixed
            {
                return $this->inner->transactional($callback);
            }

            #[\Override]
            public function inTransaction(): bool
            {
                return false;
            }
        }, self::profiles(self::fuzzphony())), new RetrainSchedule(config: 'fuzzphony.linkage.retention'));
        self::assertStringStartsWith('Linkage retention purge failed: ', (string) $broken->run());
    }

    public function testTheEraseAttributeIsSeparateAndAnIdentifiedActorIsNeeded(): void
    {
        $authorizer = new class implements LinkAuthorizer {
            /** @var list<string> */
            public array $granted = [LinkAuthorizer::LINK, LinkAuthorizer::REVIEW, LinkAuthorizer::DECIDE];

            #[\Override]
            public function check(ProfileDefinition $profile, Actor $actor, string $attribute = self::LINK): void
            {
                if (!in_array($attribute, $this->granted, true)) {
                    throw new AccessDenied('not granted: ' . $attribute);
                }
            }
        };
        $q = self::linker(self::$connection, $authorizer)->profile('gdp')->asActor(new Actor('a', 'clerk'));
        foreach ([static fn() => $q->forget(8), static fn() => $q->subjectReport(8)] as $call) {
            try {
                $call();
                self::fail('DECIDE is not ERASE');
            } catch (AccessDenied $e) {
                self::assertSame('not granted: FUZZPHONY_LINK_ERASE', $e->getMessage());
            }
        }
        self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND digest = decode(:d, 'hex')", self::t('erased')), ['d' => self::digest('string:a', '8')]));
        $authorizer->granted[] = LinkAuthorizer::ERASE;
        self::assertSame(8, $q->subjectReport(8)->key);
        // an anonymous actor (no user) is refused, a hidden compared field too
        foreach ([[new Actor('a'), null], [new Actor('a', 'dpo'), ['name', 'birth_name', 'birth_place', 'birth_date', 'tax_id', 'tenant']]] as [$actor, $access]) {
            self::$access = $access;
            try {
                self::linker(self::$connection, $authorizer)->profile('gdp')->asActor($actor)->forget(8);
                self::fail('refused');
            } catch (AccessDenied) {
                self::addToAssertionCount(1);
            }
        }
        self::$access = null;
        self::assertSame(['forget:gdp denied', 'forget:gdp denied'], array_map(static fn(SearchRecord $r): string => $r->query . ' ' . $r->status->value, array_slice(self::$records, -2)), 'refusals are in the search log');
    }

    public function testTenantIsolationForgedKeysAndInjection(): void
    {
        $a = self::linker(self::$connection)->profile('gdp')->asSystem()->forTenant('a');
        $b = self::linker(self::$connection)->profile('gdp')->asSystem()->forTenant('b');
        $before = $b->clusterOf(1001);
        self::assertNotNull($before);
        // forgetting 1001 in tenant a lists a digest of tenant a only: tenant b's row stays linked
        $a->forget(1001);
        self::assertEquals($before, $b->clusterOf(1001));
        foreach (['1 OR 1=1', "1'; DROP TABLE fz_lkgd_person; --", '', '1.5', "12\n", "1\0", '99999999999999999999'] as $forged) {
            foreach ([static fn() => $a->forget($forged), static fn() => $a->subjectReport($forged)] as $call) {
                try {
                    $call();
                    self::fail('refused');
                } catch (InvalidQuery $e) {
                    self::assertSame('A key of index "lkgd_people" must be an integer.', $e->getMessage());
                }
            }
        }
        try {
            $a->forget(8, 'curiosity'); // @phpstan-ignore argument.type
            self::fail('refused');
        } catch (InvalidQuery $e) {
            self::assertStringContainsString('erasure, objection', $e->getMessage());
        }
        try {
            self::linker(self::$connection)->profile('gdp')->asSystem()->forget(8);
            self::fail('a tenant-scoped index needs the tenant');
        } catch (InvalidQuery|AccessDenied) {
            self::addToAssertionCount(1);
        }
        self::assertSame(1, self::scalar('SELECT count(*) FROM fz_lkgd_person WHERE id = 1'), 'the source table is never touched');
        // offboarding tenant b touches nothing of tenant a
        $aRows = self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a'", self::t('clusters')));
        $privacy = self::privacy();
        $profile = self::profiles(self::fuzzphony())->get('gdp');
        $dry = $privacy->erasure($profile, 'string:b')->offboard('system:test', 'command', true);
        self::assertGreaterThan(0, $dry['clusters']);
        self::assertSame(2, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:b'", self::t('clusters'))));
        $bRun = self::scalar("SELECT max(run_id) FROM " . self::t('runs') . " WHERE tenant = 'string:b'");
        self::$connection->execute(sprintf('CREATE TABLE %s (part int PRIMARY KEY, of int NOT NULL, done boolean NOT NULL DEFAULT false, cursor jsonb NOT NULL)', self::t('parts_' . $bRun)));
        $counts = $privacy->erasure($profile, 'string:b')->offboard('system:test', 'command');
        self::assertNotSame(true, self::$connection->fetchValue('SELECT to_regclass(:t) IS NOT NULL', ['t' => self::t('parts_' . $bRun)]), 'the score partitions of the runs of the tenant go too');
        self::assertSame(2, $counts['clusters']);
        self::assertSame(1, $counts['weights']);
        foreach (['pairs', 'clusters', 'review', 'decisions', 'runs', 'cluster_ids'] as $table) {
            self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:b'", self::t($table))), $table);
        }
        self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:b' AND (a IS NOT NULL OR b IS NOT NULL OR nonce IS NOT NULL)", self::t('decision_log'))));
        self::assertSame($aRows, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a'", self::t('clusters'))));
        self::assertNull(AuditChain::verify(self::$connection, self::t('decision_log'), 'string:b')['broken']);
    }

    public function testTheSubjectReportHoldsKeysAndLevelsOnly(): void
    {
        $q = self::linker(self::$connection)->profile('gdp')->asSystem()->forTenant('a');
        $q->decide(1, 12, ReviewDecision::Different, 'checked the papers');
        try {
            $report = $q->subjectReport(1);
            self::assertNull($report->erased);
            self::assertSame(1, $report->key);
            self::assertNotNull($report->cluster);
            self::assertNotSame([], $report->pairs);
            self::assertSame(['name', 'mother_name', 'birth_place', 'birth_date', 'tax_id'], array_keys($report->pairs[0]['fields']));
            self::assertSame([['other' => 12, 'decision' => 'different', 'decided_at' => $report->decisions[0]['decided_at'], 'actor' => 'system:api', 'has_note' => true]], $report->decisions);
            self::assertSame('decide', $report->audit[count($report->audit) - 1]['action']);
            $json = json_encode($report, \JSON_THROW_ON_ERROR);
            foreach (['Kov', 'Szab', 'Budapest', '1975', '8123456786'] as $value) {
                self::assertStringNotContainsString($value, $json);
            }
        } finally {
            $q->undo(1, 12);
        }
    }

    public function testTheWorkerRoleForgetsTheSearchRoleCannot(): void
    {
        $grants = new Grants(self::$names, false, true, ['gdp']);
        $roles = ['search' => PostgresTestCase::role('fz_gd_search'), 'worker' => PostgresTestCase::role('fz_gd_worker')];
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
                    if (!str_contains($grant->object, '__drain') && !str_contains($grant->object, 'drain_')) {
                        self::$connection->execute($grant->sql($role));
                    }
                }
                $sessions[$kind] = PostgresTestCase::connect();
                $sessions[$kind]->execute(sprintf('SET ROLE %s', $role));
            }
            $q = self::linker($sessions['search'], null, $sessions['worker'])->profile('gdp')->asActor(new Actor('a', 'dpo'));
            self::assertSame(13, $q->subjectReport(13)->key);
            $report = $q->forget(13);
            self::assertTrue($report->listed);
            self::assertTrue(self::privacy()->erasure(self::profiles(self::fuzzphony())->get('gdp'), 'string:a')->unforget(13, 'system:test', 'command'), 'unforget is the admin\'s');
            foreach ([
                sprintf('DELETE FROM %s', self::t('erased')),
                sprintf("UPDATE %s SET tenant = 'x'", self::t('clusters')),
                sprintf("UPDATE %s SET tenant = 'x'", self::t('cluster_ids')),
            ] as $sql) {
                try {
                    $sessions['worker']->execute($sql);
                    self::fail('the worker may not: ' . $sql);
                } catch (\Throwable $e) {
                    self::assertStringContainsString('42501', $e->getMessage() . ($e->getPrevious()?->getMessage() ?? ''));
                }
            }
            self::assertNull(AuditChain::verify(self::$connection, self::t('decision_log'), 'string:a')['broken']);
            foreach ([
                sprintf("INSERT INTO %s (tenant, digest, actor, reason) VALUES ('x', '\\x00', 'm', 'erasure')", self::t('erased')),
                sprintf('DELETE FROM %s', self::t('pairs')),
                sprintf('UPDATE %s SET a = NULL', self::t('decision_log')),
            ] as $sql) {
                try {
                    $sessions['search']->execute($sql);
                    self::fail('the search role may not: ' . $sql);
                } catch (\Throwable $e) {
                    self::assertStringContainsString('42501', $e->getMessage() . ($e->getPrevious()?->getMessage() ?? ''));
                }
            }
            // the worker may redact the keys; a rewritten subject is caught by verify() (GDPR review M1)
            $q->decide(30, 31, ReviewDecision::Different);
            $seq = self::scalar(sprintf("SELECT max(seq) FROM %s WHERE tenant = 'string:a'", self::t('decision_log')));
            $sessions['worker']->execute(sprintf('UPDATE %s SET a = 32, b = 33 WHERE seq = :s', self::t('decision_log')), ['s' => $seq]);
            self::assertSame($seq, AuditChain::verify(self::$connection, self::t('decision_log'), 'string:a')['broken']);
            $sessions['worker']->execute(sprintf('UPDATE %s SET a = 30, b = 31, nonce = NULL WHERE seq = :s', self::t('decision_log')), ['s' => $seq]);
            self::assertSame($seq, AuditChain::verify(self::$connection, self::t('decision_log'), 'string:a')['broken'], 'keys without a nonce');
            $sessions['worker']->execute(sprintf('UPDATE %s SET a = NULL, b = NULL WHERE seq = :s', self::t('decision_log')), ['s' => $seq]);
            self::assertNull(AuditChain::verify(self::$connection, self::t('decision_log'), 'string:a')['broken'], 'a redaction');
            $q->undo(30, 31);
            try {
                $sessions['worker']->execute(sprintf("UPDATE %s SET actor = 'x'", self::t('decision_log')));
                self::fail('the worker redacts keys, it never rewrites an audit row');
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

    public function testForgetDecideAndDedupeRunConcurrently(): void
    {
        $processes = [];
        foreach (['dedupe', 'decide', 'forget'] as $role) {
            $processes[] = new ChildProcess([\PHP_BINARY, __DIR__ . '/gdpr_child.php', $role], dirname(__DIR__, 3), PostgresTestCase::childEnv());
        }
        foreach ($processes as $process) {
            self::assertSame(0, $process->wait(), $process->output());
        }
        self::assertSame([], self::remnants('string:a', '14', []), 'a decide racing the forget is refused or erased, the run filters at its swap');
        self::assertNull(AuditChain::verify(self::$connection, self::t('decision_log'), 'string:a')['broken']);
    }

    /** The children of testForgetDecideAndDedupeRunConcurrently(). */
    public static function child(string $role): void
    {
        self::$connection = PostgresTestCase::connect();
        self::$names = new Names();
        $q = self::linker(self::$connection)->profile('gdp')->asSystem()->forTenant('a');
        match ($role) {
            'dedupe' => self::dedupe('a'),
            'forget' => (static function () use ($q): void {
                usleep(150_000);
                $q->forget(14);
            })(),
            default => (static function () use ($q): void {
                for ($i = 0; $i < 20; ++$i) {
                    try {
                        $q->decide(14, 15 + $i, $i % 2 === 0 ? ReviewDecision::Same : ReviewDecision::Different);
                    } catch (InvalidQuery) {
                        return; // erased meanwhile
                    }
                    usleep(10_000);
                }
            })(),
        };
    }

    public function testTheCommands(): void
    {
        $linker = self::linker(self::$connection);
        $privacy = self::privacy();
        $forget = new CommandTester(new LinkageForgetCommand($linker, $privacy));
        self::assertSame(0, $forget->execute(['profile' => 'gdp', 'keys' => ['16', '17'], '--tenant' => 'a', '--dry-run' => true]));
        self::assertStringContainsString('Dry run', $forget->getDisplay());
        self::assertSame(0, $forget->execute(['profile' => 'gdp', 'keys' => ['16'], '--tenant' => 'a', '--format' => 'json']));
        $json = json_decode($forget->getDisplay(), true);
        self::assertIsArray($json);
        self::assertIsArray($json[0]);
        self::assertTrue($json[0]['listed']);
        self::assertSame('system:fuzzphony:linkage:forget', self::$connection->fetchValue(sprintf("SELECT actor FROM %s WHERE tenant = 'string:a' ORDER BY seq DESC LIMIT 1", self::t('decision_log'))));
        self::assertSame(0, $forget->execute(['profile' => 'gdp', 'keys' => ['16'], '--tenant' => 'a', '--undo' => true]));
        self::assertSame(2, $forget->execute(['profile' => 'gdp', '--tenant' => 'a']), 'keys or --all');
        self::assertSame(2, $forget->execute(['profile' => 'gdp', 'keys' => ['16'], '--tenant' => 'a', '--reason' => 'x']));
        self::assertSame(1, $forget->execute(['profile' => 'gdp', 'keys' => ['x'], '--tenant' => 'a']));
        self::assertStringNotContainsString('16', (string) preg_replace('/key #\d+/', '', $forget->getDisplay()));

        // --all without --yes is a dry run
        $clusters = self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a'", self::t('clusters')));
        self::assertSame(0, $forget->execute(['profile' => 'gdp', '--offboard' => true, '--tenant' => 'a']));
        self::assertStringContainsString('with --yes to do it', $forget->getDisplay());
        self::assertSame(0, $forget->execute(['profile' => 'gdp', '--all' => true, '--tenant' => 'a']), 'the old spelling');
        self::assertStringContainsString('with --yes to do it', $forget->getDisplay());
        self::assertSame($clusters, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a'", self::t('clusters'))));

        $subject = new CommandTester(new LinkageSubjectCommand($linker));
        self::assertSame(0, $subject->execute(['profile' => 'gdp', 'key' => '1', '--tenant' => 'a']));
        self::assertStringContainsString('Cluster', $subject->getDisplay());
        self::assertSame(0, $subject->execute(['profile' => 'gdp', 'key' => '1', '--tenant' => 'a', '--json' => true]));
        $json = json_decode($subject->getDisplay(), true);
        self::assertIsArray($json);
        self::assertSame(1, $json['key']);

        $purge = new CommandTester(new LinkagePurgeCommand($privacy));
        self::assertSame(0, $purge->execute(['--dry-run' => true]));
        self::assertStringContainsString('Dry run', $purge->getDisplay());
        self::assertSame(1, $purge->execute(['profile' => 'nope_none']));

        $file = sys_get_temp_dir() . '/fz-gdpr-' . bin2hex(random_bytes(4)) . '.jsonl';
        try {
            $erased = new CommandTester(new LinkageErasedCommand($privacy));
            self::assertSame(0, $erased->execute(['profile' => 'gdp', '--export' => $file]));
            self::assertSame(1, $erased->execute(['profile' => 'gdp', '--export' => $file]), 'never overwrites');
            self::assertSame(0, $erased->execute(['profile' => 'gdp', '--import' => $file]));
            self::assertStringContainsString('listed again', $erased->getDisplay());
            self::assertSame(2, $erased->execute(['profile' => 'gdp']));
            self::assertSame(1, $erased->execute(['profile' => 'gdp', '--import' => $file . '.missing']));
            self::assertStringContainsString('Cannot read', $erased->getDisplay());
            file_put_contents($file . '.bad', "this is not a list of entries\n");
            self::assertSame(1, $erased->execute(['profile' => 'gdp', '--import' => $file . '.bad']));
        } finally {
            @unlink($file);
            @unlink($file . '.bad');
        }

        $audit = new CommandTester(new LinkageAuditCommand($privacy));
        self::assertSame(0, $audit->execute(['profile' => 'gdp', '--tenant' => 'a', '--anchor' => true]));
        $anchor = trim($audit->getDisplay());
        self::assertMatchesRegularExpression('/^\d+:[0-9a-f]{64}$/', $anchor);
        self::assertSame(0, $audit->execute(['profile' => 'gdp', '--tenant' => 'a', '--check-anchor' => $anchor]));
        self::assertStringContainsString('the anchor holds', $audit->getDisplay());
        self::assertSame(1, $audit->execute(['profile' => 'gdp', '--tenant' => 'a', '--check-anchor' => explode(':', $anchor)[0] . ':' . str_repeat('0', 64)]));
        self::assertSame(2, $audit->execute(['profile' => 'gdp', '--tenant' => 'a', '--check-anchor' => 'x']));
        self::assertSame(1, $audit->execute(['profile' => 'gdp']), 'the tenant is needed');
        self::assertSame(0, $audit->execute(['profile' => 'gdp', '--tenant' => 'nobody', '--anchor' => true]));
        self::assertStringContainsString('No chained audit row yet.', $audit->getDisplay());
    }

    public function testADatabaseFailureInTheAuditAndPurgeCommandsIsWrappedWithoutTheDriverText(): void
    {
        $privacy = self::privacy();
        $log = self::t('decision_log');
        self::$connection->execute(sprintf('ALTER TABLE %s RENAME TO fz_gdp_log_away', $log));
        try {
            foreach ([
                [new LinkageAuditCommand($privacy), ['profile' => 'gdp', '--tenant' => 'a']],
                [new LinkageAuditCommand($privacy), ['profile' => 'gdp', '--tenant' => 'a', '--anchor' => true]],
                [new LinkagePurgeCommand($privacy), []],
            ] as [$command, $input]) {
                $tester = new CommandTester($command);
                self::assertSame(1, $tester->execute($input), $command::class);
                self::assertStringContainsString('PDOException (SQLSTATE 42P01)', $tester->getDisplay());
                self::assertStringNotContainsString('does not exist', $tester->getDisplay(), 'the driver text can carry row values');
            }
        } finally {
            self::$connection->execute(sprintf('ALTER TABLE fz_gdp_log_away RENAME TO %s', substr($log, strrpos($log, '.') === false ? 0 : strrpos($log, '.') + 1)));
        }
    }

    public function testAnErasureListedLongBeforeTheRunCommitsIsHonouredAtTheSwap(): void
    {
        // the state of an erasure whose transaction began an hour before the run (listed_at = now() of that transaction) and committed
        // after the run's key phase had read the block list: no time window lets it through (GDPR review H1)
        $key = self::scalar(sprintf("SELECT min(id) FROM %s WHERE tenant = 'string:a'", self::t('clusters')));
        $done = false;
        try {
            self::dedupe('a', static function (string $phase) use ($key, &$done): void {
                if ($phase !== 'score' || $done) {
                    return;
                }
                $done = true;
                $other = PostgresTestCase::connect();
                $other->execute(sprintf("INSERT INTO %s (tenant, digest, actor, reason, at, listed_at) VALUES ('string:a', decode(:d, 'hex'), 'system:x', 'erasure', now() - interval '1 hour', now() - interval '1 hour')", self::t('erased')), ['d' => self::digest('string:a', (string) $key)]);
            });
            self::assertTrue($done);
            foreach (['clusters' => 'id = :k', 'pairs' => '(a = :k OR b = :k2)', 'review' => '(a = :k OR b = :k2)'] as $table => $where) {
                self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND %s", self::t($table), $where), ['k' => $key] + (str_contains($where, ':k2') ? ['k2' => $key] : [])), $table . ': not resurrected by the swap');
            }
        } finally {
            self::$connection->execute(sprintf("DELETE FROM %s WHERE tenant = 'string:a' AND digest = decode(:d, 'hex')", self::t('erased')), ['d' => self::digest('string:a', (string) $key)]);
            self::dedupe('a');
        }
    }

    public function testABridgeForgottenDuringARunLeavesItsNeighboursUnlinked(): void
    {
        // 111 ~ 112 ~ 113 linked only through 112; 112 is forgotten after the run built its clusters, before its swap (GDPR review H2)
        $child = null;
        self::dedupe('a', static function (string $phase) use (&$child): void {
            if ($phase !== 'score' || $child !== null) {
                return;
            }
            $run = self::scalar(sprintf("SELECT max(run_id) FROM %s WHERE tenant = 'string:a'", self::t('runs')));
            foreach ([[109, 111], [111, 112], [112, 113], [113, 114]] as [$x, $y]) {
                self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, run_id, probability, verdict, levels, weights_version) VALUES ('string:a', :a, :b, :r, 0.99, 'm', '{0,0,0,0,0}', 3)", self::t('pairs')), ['a' => $x, 'b' => $y, 'r' => $run]);
            }
            self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, run_id, probability, verdict, levels, weights_version) VALUES ('string:a', 109, 114, :r, 0.01, 'v', '{0,0,0,0,0}', 3)", self::t('pairs')), ['r' => $run]);
            $child = new ChildProcess([\PHP_BINARY, __DIR__ . '/gdpr_bridge_child.php', '112'], dirname(__DIR__, 3), PostgresTestCase::childEnv());
            $child->waitForOutput("locked\n");
        });
        self::assertInstanceOf(ChildProcess::class, $child);
        self::assertSame(0, $child->wait(), $child->output());
        $out = $child->output();
        self::assertStringContainsString('forgot', $out);
        $cluster = static fn(int $id): ?int => ($v = self::$connection->fetchValue(sprintf("SELECT cluster_id FROM %s WHERE tenant = 'string:a' AND id = :i", self::t('clusters')), ['i' => $id])) === null ? null : Coerce::int($v);
        self::assertNull($cluster(112));
        self::assertTrue($cluster(111) === null || $cluster(111) !== $cluster(113), 'no link through the erased person survives');
        self::assertSame([$cluster(109), $cluster(113)], [$cluster(111), $cluster(114)], 'each side of the bridge stays together');
        self::assertSame([], self::remnants('string:a', '112', []));
        self::$connection->execute(sprintf("DELETE FROM %s WHERE tenant = 'string:a' AND digest = decode(:d, 'hex')", self::t('erased')), ['d' => self::digest('string:a', '112')]);
    }

    public function testThePepperKeepsDigestsUnguessableAndCannotChange(): void
    {
        $meta = self::$names->linkageMeta();
        $check = static fn() => self::$connection->fetchValue(sprintf("SELECT encode(value, 'hex') FROM %s WHERE name = 'pepper_check'", $meta));
        $before = $check();
        $profile = self::profiles(self::fuzzphony())->get('gdp');
        $fz = self::fuzzphony();
        $peppered = new Linker($fz, self::profiles($fz), new PostgresWeights(self::$connection, self::$names), new NullMetricsCollector(), null, self::$connection, null, new Pepper('app secret'));
        if ($before !== null) {
            // the block list was made without a pepper: a pepper now would no longer recognise the erased keys: refused
            try {
                $peppered->profile('gdp')->asSystem()->forTenant('a')->forget(18);
                self::fail('a changed pepper is refused');
            } catch (InvalidConfiguration $e) {
                self::assertStringContainsString('not the one the erasure block list was made with', $e->getMessage());
            }
            $doctor = new PrivacyDoctor(self::$connection, self::$names, null, new Pepper('app secret'))->checks($profile, self::index());
            self::assertSame(CheckStatus::Error, $doctor[0]->status);
        }
        $plain = new PrivacyDoctor(self::$connection, self::$names)->checks($profile, self::index());
        self::assertSame(CheckStatus::Warning, array_values(array_filter($plain, static fn(Check $c): bool => str_ends_with($c->name, ': pepper')))[0]->status ?? null);
        // with a pepper from the start: the digest is not the salted one, so a copy of the database cannot guess the key back
        self::$connection->execute(sprintf("DELETE FROM %s WHERE name = 'pepper_check'", $meta));
        try {
            new Pepper('app secret')->assert(self::$connection, self::$names, true);
            $peppered->profile('gdp')->asSystem()->forTenant('a')->forget(18);
            self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND digest = decode(:d, 'hex')", self::t('erased')), ['d' => self::digest('string:a', '18')]), 'not the salt-only digest');
            self::assertSame(1, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND digest = %s", self::t('erased'), Fingerprint::digestSql(new Pepper('app secret')->salt(self::$names), "'string:a'", "'18'")), new Pepper('app secret')->params()));
            self::assertSame([], array_values(array_filter(new PrivacyDoctor(self::$connection, self::$names, null, new Pepper('app secret'))->checks($profile, self::index()), static fn(Check $c): bool => str_ends_with($c->name, ': pepper'))));
        } finally {
            self::$connection->execute(sprintf("DELETE FROM %s WHERE tenant = 'string:a' AND digest = %s", self::t('erased'), Fingerprint::digestSql(new Pepper('app secret')->salt(self::$names), "'string:a'", "'18'")), new Pepper('app secret')->params());
            self::$connection->execute(sprintf("DELETE FROM %s WHERE name = 'pepper_check'", $meta));
        }
    }

    /** @return resource */
    private static function memory()
    {
        $stream = fopen('php://memory', 'w+');
        if ($stream === false) {
            throw new \LogicException('php://memory is not available');
        }

        return $stream;
    }

    private static function resetPepperCheck(string $pepper = ''): void
    {
        self::$connection->execute(sprintf("DELETE FROM %s WHERE name = 'pepper_check'", self::$names->linkageMeta()));
        new Pepper($pepper)->assert(self::$connection, self::$names, true);
    }

    public function testAnotherPepperIsRefusedOnEveryPathThatReadsTheBlockList(): void
    {
        $started = self::$connection->fetchValue('SELECT clock_timestamp()');
        self::resetPepperCheck('B');
        try {
            self::linker(self::$connection, pepper: 'B')->profile('gdp')->asSystem()->forTenant('a')->forget(19);
            $gdp = self::profiles(self::fuzzphony())->get('gdp');
            $refused = static function (string $what, \Closure $call): void {
                try {
                    $call();
                    self::fail($what . ' accepted another pepper');
                } catch (InvalidConfiguration $e) {
                    self::assertStringContainsString('not the one the erasure block list was made with', $e->getMessage(), $what);
                }
            };
            $refused('decide', static fn() => self::linker(self::$connection, pepper: 'A')->profile('gdp')->asSystem()->forTenant('a')->decide(19, 24, ReviewDecision::Same));
            $refused('listed', static fn() => self::privacy(pepper: 'A')->erasure($gdp, 'string:a')->listed(19));
            $refused('export', static fn() => self::privacy(pepper: 'A')->export($gdp, null, self::memory()));
            $refused('listedKeys', static fn() => self::privacy(pepper: 'A')->listedKeys($gdp, 'string:a'));
            self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND (a = 19 OR b = 19)", self::t('decisions'))), 'nothing re-entered the decisions');
            $doctor = new DecisionDoctor(self::$connection, self::$names, new Pepper('A'))->checks($gdp, self::index(), PackLoader::load(['hu', 'en']));
            self::assertSame(CheckStatus::Error, $doctor[0]->status);
            self::assertNotNull(self::privacy(pepper: 'B')->erasure($gdp, 'string:a')->listed(19), 'the right pepper still reads it');
        } finally {
            self::$connection->execute(sprintf('DELETE FROM %s WHERE listed_at >= :s', self::t('erased')), ['s' => Coerce::str($started)]);
            self::resetPepperCheck();
        }
    }

    public function testThePepperKeyNeverReachesStatementText(): void
    {
        $secret = 'M3c secret';
        $key = hash_hmac('sha256', 'fuzzphony-linkage-erasure', $secret);
        $started = self::$connection->fetchValue('SELECT clock_timestamp()');
        $spy = new InterceptingConnection(self::$connection);
        self::resetPepperCheck($secret);
        try {
            $fz = self::fuzzphony();
            $pepper = new Pepper($secret);
            $status = new DedupeRun($fz, $spy, self::profiles($fz), new PostgresWeights($spy, self::$names), $pepper)->run('gdp', 'a')->status;
            self::assertSame('done', $status);
            $query = new Linker($fz, self::profiles($fz), new PostgresWeights($spy, self::$names), new NullMetricsCollector(), null, $spy, null, $pepper)->profile('gdp')->asSystem()->forTenant('a');
            $query->decide(102, 103, ReviewDecision::Different);
            $query->forget(100);
            $query->subjectReport(100);
            $privacy = new LinkagePrivacy($fz, $spy, self::profiles($fz), new Retention(), $pepper);
            $gdp = self::profiles($fz)->get('gdp');
            $privacy->listedKeys($gdp, 'string:a');
            $privacy->export($gdp, null, self::memory());
            $privacy->purge('gdp', true);
            new PrivacyDoctor($spy, self::$names, $privacy, $pepper)->checks($gdp, self::index());
            new DecisionDoctor($spy, self::$names, $pepper)->checks($gdp, self::index(), PackLoader::load(['hu', 'en']));
            $bound = 0;
            foreach ($spy->log as [$sql, $params]) {
                self::assertStringNotContainsStringIgnoringCase($key, $sql, 'the derived key is a bound parameter');
                self::assertStringNotContainsString((string) hex2bin($key), $sql);
                self::assertStringNotContainsString($secret, $sql);
                $bound += in_array($key, $params, true) ? 1 : 0;
            }
            self::assertGreaterThan(5, $bound, 'the key is passed as a bound parameter');
            self::assertGreaterThan(30, count($spy->log));
        } finally {
            self::$connection->execute(sprintf('DELETE FROM %s WHERE listed_at >= :s', self::t('erased')), ['s' => Coerce::str($started)]);
            self::resetPepperCheck();
        }
    }

    public function testForgetFailsClosedWithoutAPepperCheckAndTheAdminStoresIt(): void
    {
        $meta = self::$names->linkageMeta();
        $check = static fn(): int => self::scalar(sprintf("SELECT count(*) FROM %s WHERE name = 'pepper_check'", $meta));
        $started = self::$connection->fetchValue('SELECT clock_timestamp()');
        $role = PostgresTestCase::role('fz_gd_m3b');
        $drop = static function () use ($role): void {
            if (self::$connection->fetchValue('SELECT 1 FROM pg_roles WHERE rolname = :r', ['r' => $role]) !== null) {
                self::$connection->execute(sprintf('DROP OWNED BY %s CASCADE', $role));
                self::$connection->execute(sprintf('DROP ROLE %s', $role));
            }
        };
        $drop();
        $worker = null;
        try {
            self::$connection->execute(sprintf('CREATE ROLE %s', $role));
            foreach (new Grants(self::$names, false, true, ['gdp'])->for(GrantRole::Worker, [self::index()]) as $grant) {
                if (!str_contains($grant->object, '__drain') && !str_contains($grant->object, 'drain_')) {
                    self::$connection->execute($grant->sql($role));
                }
            }
            $worker = PostgresTestCase::connect();
            $worker->execute(sprintf('SET ROLE %s', $role));
            self::$connection->execute(sprintf("DELETE FROM %s WHERE name = 'pepper_check'", $meta));
            $before = self::scalar(sprintf('SELECT count(*) FROM %s', self::t('erased')));
            // the worker cannot store the check value: the forget is refused, nothing is listed or deleted
            try {
                self::linker($worker, null, $worker, 'A')->profile('gdp')->asSystem()->forTenant('a')->forget(18);
                self::fail('a forget with no pepper check and a role that cannot write it');
            } catch (InvalidConfiguration $e) {
                self::assertStringContainsString('cannot store it', $e->getMessage());
            }
            self::assertSame($before, self::scalar(sprintf('SELECT count(*) FROM %s', self::t('erased'))));
            self::assertSame(0, $check());
            // the admin stores it with the first forget (and a later forget under another secret is refused: A-then-B)
            self::linker(self::$connection, pepper: 'A')->profile('gdp')->asSystem()->forTenant('a')->forget(18);
            self::assertSame(1, $check(), 'the first forget stores the check value');
            try {
                self::linker(self::$connection, pepper: 'B')->profile('gdp')->asSystem()->forTenant('a')->forget(19);
                self::fail('a forget under another secret');
            } catch (InvalidConfiguration $e) {
                self::assertStringContainsString('not the one the erasure block list was made with', $e->getMessage());
            }
            self::assertSame($before + 1, self::scalar(sprintf('SELECT count(*) FROM %s', self::t('erased'))));
            // with the check stored the worker may forget (under the same secret)
            self::linker($worker, null, $worker, 'A')->profile('gdp')->asSystem()->forTenant('a')->forget(20);
        } finally {
            $worker?->execute('RESET ROLE');
            $drop();
            self::$connection->execute(sprintf('DELETE FROM %s WHERE listed_at >= :s', self::t('erased')), ['s' => Coerce::str($started)]);
            self::resetPepperCheck();
        }
    }

    public function testSchemaApplyStoresThePepperCheckWithoutPutItInSql(): void
    {
        $meta = self::$names->linkageMeta();
        $secret = 'M3b schema secret';
        $key = hash_hmac('sha256', 'fuzzphony-linkage-erasure', $secret);
        self::$connection->execute(sprintf("DELETE FROM %s WHERE name = 'pepper_check'", $meta));
        try {
            $fz = self::fuzzphony();
            $plan = DedupeSchema::plan(self::$names, self::profiles($fz), $fz, new Pepper($secret));
            self::assertStringNotContainsStringIgnoringCase($key, $plan->toSql());
            $spy = new InterceptingConnection(self::$connection);
            $plan->apply($spy);
            foreach ($spy->log as [$sql]) {
                self::assertStringNotContainsStringIgnoringCase($key, $sql);
            }
            self::assertSame(1, self::scalar(sprintf("SELECT count(*) FROM %s WHERE name = 'pepper_check'", $meta)));
            new Pepper($secret)->assert(self::$connection, self::$names);
            try {
                new Pepper('another')->assert(self::$connection, self::$names);
                self::fail('another pepper');
            } catch (InvalidConfiguration) {
                // refused
            }
        } finally {
            self::resetPepperCheck();
        }
    }

    public function testTheRunStatsFollowTheSwapAfterAnErasureDuringTheRun(): void
    {
        $key = self::scalar(sprintf("SELECT min(id) FROM %s WHERE tenant = 'string:a' AND cluster_id = (SELECT cluster_id FROM %s WHERE tenant = 'string:a' GROUP BY cluster_id ORDER BY count(*) DESC, cluster_id LIMIT 1)", self::t('clusters'), self::t('clusters')));
        $other = PostgresTestCase::connect();
        $fz = self::fuzzphony();
        $started = self::$connection->fetchValue('SELECT clock_timestamp()');
        try {
            $forgot = false;
            // the erasure commits after the cluster phase counted, just before the swap takes its lock
            $spy = new InterceptingConnection(self::$connection, fetchValue: static function (string $sql) use ($other, $key, &$forgot): mixed {
                if (!$forgot && str_starts_with($sql, 'SELECT pg_advisory_xact_lock')) {
                    $forgot = true;
                    self::linker($other)->profile('gdp')->asSystem()->forTenant('a')->forget($key);
                }

                return null;
            });
            $result = new DedupeRun($fz, $spy, self::profiles($fz), new PostgresWeights($spy, self::$names))->run('gdp', 'a');
            self::assertTrue($forgot);
            self::assertSame('done', $result->status);
            $sizes = self::$connection->fetchAll(sprintf("SELECT count(*) AS size FROM %s WHERE tenant = 'string:a' GROUP BY cluster_id", self::t('clusters')));
            $stats = self::$connection->fetchValue(sprintf("SELECT CAST(stats AS text) FROM %s WHERE tenant = 'string:a' AND run_id = :r", self::t('runs')), ['r' => $result->runId]);
            self::assertIsString($stats);
            $stats = json_decode($stats, true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($stats);
            self::assertSame(count($sizes), $stats['clusters'], 'clusters');
            self::assertSame(array_sum(array_map(static fn(array $r): int => Coerce::int($r['size']), $sizes)), $stats['clustered_rows'], 'clustered rows');
            self::assertSame(max([0, ...array_map(static fn(array $r): int => Coerce::int($r['size']), $sizes)]), $stats['largest_cluster']);
            $histogram = [];
            foreach ($sizes as $row) {
                $histogram[Coerce::int($row['size'])] = ($histogram[Coerce::int($row['size'])] ?? 0) + 1;
            }
            ksort($histogram);
            self::assertSame($histogram, $stats['histogram']);
            self::assertSame(self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a'", self::t('review'))), $stats['review']);
        } finally {
            self::$connection->execute(sprintf('DELETE FROM %s WHERE listed_at >= :s', self::t('erased')), ['s' => Coerce::str($started)]);
            self::dedupe('a');
        }
    }

    public function testAForgetClearsTheRunTimeTablesAndTheCursorOfAFailedRun(): void
    {
        $failed = false;
        try {
            self::dedupe('a', static function (string $phase) use (&$failed): void {
                if ($phase === 'score' && !$failed) {
                    $failed = true;
                    throw new \RuntimeException('crash in the score phase');
                }
            });
        } catch (\Throwable) {
        }
        self::assertTrue($failed);
        $run = self::scalar("SELECT max(run_id) FROM " . self::t('runs') . " WHERE tenant = 'string:a'");
        self::assertSame('failed', self::$connection->fetchValue(sprintf("SELECT status FROM %s WHERE run_id = :r", self::t('runs')), ['r' => $run]));
        self::assertGreaterThan(0, self::scalar(sprintf('SELECT count(*) FROM %s WHERE CAST(id AS text) = :k', self::t('keys_' . $run)), ['k' => '2']), 'the failed run holds the key of row 2 before the forget');
        self::linker(self::$connection)->profile('gdp')->asSystem()->forTenant('a')->forget(2, 'erasure');
        self::assertSame([], self::remnants('string:a', '2', []), 'nothing of row 2 is left, in the run-time tables of the failed run either');
        self::assertSame('aborted', self::$connection->fetchValue(sprintf('SELECT status FROM %s WHERE run_id = :r', self::t('runs')), ['r' => $run]));
        self::assertSame('{}', self::$connection->fetchValue(sprintf('SELECT CAST(cursor AS text) FROM %s WHERE run_id = :r', self::t('runs')), ['r' => $run]));
        self::dedupe('a'); // the next run starts clean and does not take the key in
        self::assertSame([], self::remnants('string:a', '2', []));
    }

    public function testTheDoctorAndTheImportFindAnErasedKeyInTheRunTimeTablesOfACrashedRun(): void
    {
        $failed = false;
        try {
            self::dedupe('a', static function (string $phase) use (&$failed): void {
                if ($phase === 'score' && !$failed) {
                    $failed = true;
                    throw new \RuntimeException('crash');
                }
            });
        } catch (\Throwable) {
        }
        $privacy = self::privacy();
        $profile = self::profiles(self::fuzzphony())->get('gdp');
        $doctor = static fn(): array => new PrivacyDoctor(self::$connection, self::$names, $privacy)->checks($profile, self::index());
        $named = static fn(string $suffix): array => array_values(array_filter($doctor(), static fn(Check $c): bool => str_ends_with($c->name, $suffix)));
        self::assertSame([], $named(': run-time tables'), 'the tables of a failed run are resumable, not leftovers');
        // the block list lists key 2 (a restored list) while the failed run still holds it in clear text
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, digest, actor, reason) VALUES ('string:a', decode(:d, 'hex'), 'system:test', 'erasure')", self::t('erased')), ['d' => self::digest('string:a', '2')]);
        self::assertContains(['2', 'erasure'], $privacy->listedKeys($profile, 'string:a'));
        $errors = $named(': erased keys');
        self::assertCount(1, $errors);
        self::assertSame(CheckStatus::Error, $errors[0]->status);
        $out = fopen('php://memory', 'w+b');
        self::assertIsResource($out);
        $privacy->export($profile, null, $out);
        rewind($out);
        self::assertGreaterThanOrEqual(1, $privacy->import($profile, (string) stream_get_contents($out), 'system:test')['keys']);
        self::assertSame([], self::remnants('string:a', '2', []));
        self::assertSame([], $named(': erased keys'));
        // the parts table of a run that does not exist is a leftover, whatever the run number ends with
        self::$connection->execute(sprintf('CREATE TABLE %s (part int)', self::t('parts_999999')));
        try {
            self::assertCount(1, $named(': run-time tables'));
        } finally {
            self::$connection->execute(sprintf('DROP TABLE %s', self::t('parts_999999')));
        }
    }

    public function testTheNothingLeftScanCoversTheWeightsAndTheMetaTables(): void
    {
        self::assertSame([], self::remnants('string:a', '777777', []));
        self::$connection->execute(sprintf("INSERT INTO %s (profile, tenant, version, active, index_name, rows_at_train, seed, params, stats) VALUES ('gdp', 'string:a', 98, false, 'lkgd_people', 1, 1, '{}', CAST(:s AS jsonb))", self::$names->linkageWeights()), ['s' => '{"key": "777777"}']);
        self::$connection->execute(sprintf("INSERT INTO %s (name, value) VALUES ('planted', convert_to('x', 'UTF8'))", self::$names->linkageMeta()));
        try {
            self::assertSame(['fuzzphony_linkage_weights.stats' => 1], self::remnants('string:a', '777777', []));
            self::assertArrayHasKey('fuzzphony_linkage_meta.value', self::remnants('string:a', 'zzz', [bin2hex('x')]));
        } finally {
            self::$connection->execute(sprintf('DELETE FROM %s WHERE version = 98', self::$names->linkageWeights()));
            self::$connection->execute(sprintf("DELETE FROM %s WHERE name = 'planted'", self::$names->linkageMeta()));
        }
    }
}
