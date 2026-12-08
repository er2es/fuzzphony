<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageGoldenCommand;
use Fuzzphony\Core\Analytics\SearchRecord;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\AccessDenied;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Observability\NullMetricsCollector;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\GrantRole;
use Fuzzphony\Engine\Postgres\Schema\Grants;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Doctor\GoldenDoctor;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Privacy\LinkagePrivacy;
use Fuzzphony\RecordLinkage\Privacy\Retention;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Security\LinkAuthorizer;
use Fuzzphony\RecordLinkage\Weights\PostgresWeights;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The golden record end to end (spec-linkage-incremental-golden.md section 6): the survivorship rules and their provenance on a real cluster, manual
 * overrides (idempotent, replaced, audit-logged, following the member), the gate (attributes, tenant, a profile without golden), hidden-field
 * independence (a restricted viewer's golden record is the same whatever a granted field holds), the erasure of a key and the offboarding of a tenant
 * taking the overrides with them, the grants and the doctor.
 */
final class GoldenTest extends TestCase
{
    use LinkageFixture;
    private const array PROFILE = [
        'index' => 'lkgo_people', 'locales' => ['hu', 'en'],
        'compare' => ['name' => ['comparator' => 'person_name'], 'birth_date' => 'date', 'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id']],
        'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
        'thresholds' => ['match' => 0.9, 'review' => 0.3],
        'dedupe' => ['golden' => ['fields' => ['name' => ['manual', 'most_complete'], 'city' => ['manual', 'most_recent']]]],
    ];

    private static Connection $connection;
    private static Names $names;

    public static function setUpBeforeClass(): void
    {
        self::$connection = PostgresTestCase::connect();
        self::$names = new Names();
    }

    public static function tearDownAfterClass(): void
    {
        self::dropAll();
        self::dropMulti();
    }

    protected function setUp(): void
    {
        self::$names = new Names();
        self::dropAll();
        self::$connection->execute('CREATE TABLE fz_lkgo_person (id bigint PRIMARY KEY, tenant text NOT NULL, name text, city text, secret text, birth_date date, tax_id text, seen timestamptz)');
        $rows = [
            [1, 'a', 'Kovács J.', 'Budapest', 'alpha', '1975-03-12', '8123456786', '2024-01-01'],
            [2, 'a', 'Kovács János Károly', 'Debrecen', 'beta', '1975-03-12', '8123456786', '2025-06-01'],
            [3, 'a', 'Kovács János', 'Szeged', 'gamma', '1975-03-12', '8123456786', '2023-01-01'],
            [5, 'a', 'Szabó István', 'Pécs', 'delta', '1990-01-01', '', '2024-01-01'],
            [1001, 'b', 'Kovács János', 'Győr', 'omega', '1975-03-12', '8123456786', '2024-01-01'],
            [1002, 'b', 'Kovács János', 'Győr', 'psi', '1975-03-12', '8123456786', '2024-02-01'],
        ];
        foreach ($rows as $r) {
            self::$connection->execute('INSERT INTO fz_lkgo_person VALUES (:a, :b, :c, :d, :e, CAST(:f AS date), :g, CAST(:h AS timestamptz))', ['a' => $r[0], 'b' => $r[1], 'c' => $r[2], 'd' => $r[3], 'e' => $r[4], 'f' => $r[5], 'g' => $r[6], 'h' => $r[7]]);
        }
        $fz = self::fuzzphony();
        $fz->schema()->apply(self::$connection);
        $fz->reindex('lkgo_people');
        $profiles = self::profiles($fz);
        DedupeSchema::plan(self::$names, $profiles, $fz)->apply(self::$connection);
        $definition = $profiles->get('gld');
        $model = Model::fromPriors(ComparatorFactory::build($definition, PackLoader::load($definition->locales)), 0.1);
        foreach (['string:a', 'string:b'] as $tenant) {
            self::$connection->execute(
                sprintf("INSERT INTO %s (profile, tenant, version, active, index_name, rows_at_train, seed, params, stats) VALUES ('gld', :t, 3, true, 'lkgo_people', 6, 1, CAST(:j AS jsonb), '{}')", self::$names->linkageWeights()),
                ['t' => $tenant, 'j' => json_encode(WeightsStore::encode($model, []), \JSON_THROW_ON_ERROR)],
            );
        }
        foreach (['a', 'b'] as $tenant) {
            self::assertSame('done', (new DedupeRun($fz, self::$connection, $profiles, new PostgresWeights(self::$connection, self::$names)))->run('gld', $tenant)->status);
        }
        self::$access = null;
        self::$records = [];
    }

    private static function dropAll(): void
    {
        $tables = ['fz_lkgo_person', self::$names->linkageWeights(), self::$names->linkageMeta()];
        foreach ([...DedupeSchema::objects(), ...DedupeSchema::goldenObjects()] as $object) {
            $tables[] = self::t($object);
        }
        self::$connection->execute(sprintf('DROP SEQUENCE IF EXISTS %s', self::t('cluster_seq')));
        self::$connection->execute('DROP TABLE IF EXISTS ' . implode(', ', array_unique($tables)) . ' CASCADE');
        self::$connection->execute('DROP TABLE IF EXISTS fuzzphony_lkgo_people, fuzzphony_lkgo_people__vocab, fuzzphony_lkgo_people__next, fuzzphony_lkgo_people__changes CASCADE');
    }

    private static function index(): IndexDefinition
    {
        return IndexDefinition::builder('lkgo_people')->fromTable('fz_lkgo_person')
            ->field('name', 'A', fuzzy: true)->field('city', 'C')->field('secret', 'D', granted: 'ROLE_HR')
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('tenant', 'string')->tenant('tenant')->recencyBy('seen')
            ->language('hungarian')->sync('manual')->build();
    }

    private static function db(): Connection
    {
        return self::$connection;
    }

    /** @param array<string, mixed> $profile */
    private static function profiles(\Fuzzphony\Core\Fuzzphony $fz, array $profile = self::PROFILE): ProfileRegistry
    {
        $profiles = new ProfileRegistry($fz->registry());
        $profiles->register(ProfileLoader::fromArray('gld', $profile), 'test');

        return $profiles;
    }

    /** @param array<string, mixed> $profile */
    private static function linker(?LinkAuthorizer $authorizer = null, array $profile = self::PROFILE): Linker
    {
        $fz = self::fuzzphony();

        return new Linker($fz, self::profiles($fz, $profile), new PostgresWeights(self::$connection, self::$names), new NullMetricsCollector(), $authorizer, self::$connection, null);
    }

    private static function t(string $object): string
    {
        return self::$names->linkageDedupe('gld', $object);
    }

    /** @param array<string, scalar|null> $params */
    private static function scalar(string $sql, array $params = []): int
    {
        return Coerce::int(self::$connection->fetchValue($sql, $params));
    }

    public function testTheRulesDecideEachFieldAndSayWhich(): void
    {
        $golden = self::linker()->profile('gld')->asSystem()->forTenant('a')->golden(3);
        self::assertNotNull($golden);
        self::assertSame(3, $golden->size);
        self::assertSame(0, $golden->hiddenFields);
        // name: [manual, most_complete]: the most tokens
        self::assertSame(['Kovács János Károly', 2, 'most_complete', 3], [$golden->fields['name']->value, $golden->fields['name']->sourceKey, $golden->fields['name']->rule, $golden->fields['name']->candidates]);
        // city: [manual, most_recent]: the newest `seen`
        self::assertSame(['Debrecen', 2, 'most_recent'], [$golden->fields['city']->value, $golden->fields['city']->sourceKey, $golden->fields['city']->rule]);
        self::assertSame('2025-06-01T00:00:00Z', $golden->fields['city']->at);
        // a field without a chain gets the default one: three different one-word values, alpha and gamma are the longest, the newer row (1) wins
        self::assertSame(['alpha', 1, 'most_recent'], [$golden->fields['secret']->value, $golden->fields['secret']->sourceKey, $golden->fields['secret']->rule]);
        // the golden record of a member and of another member of the cluster is the same record
        self::assertEquals($golden, self::linker()->profile('gld')->asSystem()->forTenant('a')->golden(1));
        // a row in no cluster, a field subset
        self::assertNull(self::linker()->profile('gld')->asSystem()->forTenant('a')->golden(5));
        self::assertSame(['city'], array_keys(self::linker()->profile('gld')->asSystem()->forTenant('a')->golden(1, ['city'])->fields ?? []));
        $this->expectException(InvalidQuery::class);
        self::linker()->profile('gld')->asSystem()->forTenant('a')->golden(1, ['nope']);
    }

    public function testAnOverrideWinsIsIdempotentIsReplacedAndIsAudited(): void
    {
        $q = self::linker()->profile('gld')->asActor(new Actor('a', 'editor'))->forTenant('a');
        self::assertTrue($q->overrideGolden(1, 'name'));
        self::assertFalse($q->overrideGolden(1, 'name'), 'idempotent');
        $subject = $q->subjectReport(1);
        self::assertSame(['name'], array_column($subject->overrides, 'field'), 'the subject access lists the override naming the key');
        self::assertSame([], $q->subjectReport(2)->overrides);
        $field = $q->golden(2)?->fields['name'];
        self::assertSame(['Kovács J.', 1, 'manual'], [$field?->value, $field?->sourceKey, $field?->rule]);
        // another member replaces it (one override per field and cluster)
        self::assertTrue($q->overrideGolden(3, 'name'));
        self::assertSame(1, self::scalar(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND field = 'name'", self::t('golden_override'))));
        self::assertSame(3, $q->golden(1)?->fields['name']->sourceKey);
        // the audit log names the actor and the member, never a value
        $rows = self::$connection->fetchAll(sprintf("SELECT action, actor, CAST(a AS text) AS a, b FROM %s WHERE action = 'golden' ORDER BY seq", self::t('decision_log')));
        self::assertSame([['golden', 'user:editor', '1', null], ['golden', 'user:editor', '3', null]], array_map(static fn(array $r): array => [$r['action'], $r['actor'], $r['a'], $r['b']], $rows));
        // a row in no cluster, an unknown field
        foreach ([[5, 'name'], [1, 'nope']] as [$key, $field]) {
            try {
                $q->overrideGolden($key, $field);
                self::fail('refused');
            } catch (InvalidQuery) {
                self::addToAssertionCount(1);
            }
        }
        // an override follows its member: the stored row names the member, nothing else
        self::assertSame(3, self::scalar(sprintf("SELECT member FROM %s WHERE field = 'name'", self::t('golden_override'))));
    }

    public function testAnOverrideNeedsAnIdentifiedActorAndTheDecideAttribute(): void
    {
        $authorizer = new class implements LinkAuthorizer {
            /** @var list<string> */
            public array $granted = [LinkAuthorizer::LINK];

            public function check(ProfileDefinition $profile, Actor $actor, string $attribute = self::LINK): void
            {
                if (!in_array($attribute, $this->granted, true)) {
                    throw new AccessDenied('not granted: ' . $attribute);
                }
            }
        };
        $q = self::linker($authorizer)->profile('gld')->asActor(new Actor('a', 'clerk'));
        self::assertNotNull($q->golden(1));
        try {
            $q->overrideGolden(1, 'name');
            self::fail('LINK is not DECIDE');
        } catch (AccessDenied $e) {
            self::assertSame('not granted: FUZZPHONY_LINK_DECIDE', $e->getMessage());
        }
        $authorizer->granted = [];
        try {
            $q->golden(1);
            self::fail('LINK is needed');
        } catch (AccessDenied $e) {
            self::assertSame('not granted: FUZZPHONY_LINK', $e->getMessage());
        }
        $authorizer->granted = [LinkAuthorizer::LINK, LinkAuthorizer::DECIDE];
        try {
            self::linker($authorizer)->profile('gld')->asActor(new Actor('a'))->overrideGolden(1, 'name');
            self::fail('an anonymous actor decides nothing');
        } catch (AccessDenied) {
            self::addToAssertionCount(1);
        }
        self::assertSame(0, self::scalar(sprintf('SELECT count(*) FROM %s', self::t('golden_override'))));
        // the gate logs golden:<profile>, no value, no key
        self::assertContains('golden:gld', array_map(static fn(SearchRecord $r): string => $r->query, self::$records));
    }

    public function testARestrictedViewersGoldenRecordDoesNotDependOnAGrantedField(): void
    {
        self::$access = ['name', 'city', 'birth_date', 'tax_id', 'tenant'];
        $viewer = static fn(): array => (self::linker()->profile('gld')->asActor(new Actor('a', 'viewer'))->golden(1) ?? throw new \LogicException('no cluster'))->toArray();
        $first = $viewer();
        self::assertSame(1, $first['hidden_fields']);
        self::assertArrayNotHasKey('secret', $first['fields']);
        // a corpus that differs in the granted field only (and in a way that would change its winner): the restricted viewer sees the same record
        self::$connection->execute("UPDATE fz_lkgo_person SET secret = CASE id WHEN 1 THEN 'a much longer secret of the first member' WHEN 2 THEN 'x y' ELSE 'z' END WHERE tenant = 'a'");
        self::assertSame($first, $viewer());
        self::assertStringNotContainsString('secret', (string) json_encode($first));
        // the privileged viewer sees the field, decided by its own values only
        self::$access = null;
        $full = self::linker()->profile('gld')->asActor(new Actor('a', 'hr'))->golden(1);
        self::assertSame(['a much longer secret of the first member', 1], [$full?->fields['secret']->value, $full?->fields['secret']->sourceKey]);
        self::assertSame(0, $full?->hiddenFields);
        // asking for a hidden field by name counts it, never returns it; an override of it is refused like an unknown field
        self::$access = ['name', 'city', 'birth_date', 'tax_id', 'tenant'];
        $q = self::linker()->profile('gld')->asActor(new Actor('a', 'viewer'));
        $asked = $q->golden(1, ['name', 'secret']);
        self::assertNotNull($asked);
        self::assertSame([['name'], 1], [array_keys($asked->fields), $asked->hiddenFields]);
        $this->expectException(InvalidQuery::class);
        $q->overrideGolden(1, 'secret');
    }

    public function testAHiddenFieldNameCannotBeToldFromAnUnknownOneAndTheFirstOverrideWinsAfterAMerge(): void
    {
        self::$access = ['name', 'city', 'birth_date', 'tax_id', 'tenant'];
        $q = self::linker()->profile('gld')->asActor(new Actor('a', 'viewer'));
        $hidden = $q->golden(1, ['name', 'secret']);
        $unknown = $q->golden(1, ['name', 'nosuch']);
        self::assertNotNull($hidden);
        self::assertNotNull($unknown);
        self::assertSame([array_keys($hidden->fields), $hidden->hiddenFields], [array_keys($unknown->fields), $unknown->hiddenFields]);
        self::$access = null;
        try {
            self::linker()->profile('gld')->asSystem()->forTenant('a')->golden(1, ['nosuch']);
            self::fail('a viewer who sees every field is told about a typo');
        } catch (InvalidQuery) {
        }

        // two overridden clusters merge in a rerun: the older override wins, and an override by the other member is a real change
        self::$connection->execute("INSERT INTO fz_lkgo_person VALUES (6, 'a', 'Nagy Béla', 'Eger', 's6', '1960-05-05', '8000000008', '2024-01-01'), (7, 'a', 'Nagy Béla', 'Eger', 's7', '1960-05-05', '8000000008', '2024-01-01')");
        self::fuzzphony()->reindex('lkgo_people');
        $run = static fn(): string => (new DedupeRun(self::fuzzphony(), self::$connection, self::profiles(self::fuzzphony()), new PostgresWeights(self::$connection, self::$names)))->run('gld', 'a')->status;
        self::assertSame('done', $run());
        $a = self::linker()->profile('gld')->asSystem()->forTenant('a');
        self::assertTrue($a->overrideGolden(1, 'name'));
        usleep(20000);
        self::assertTrue($a->overrideGolden(6, 'name'));
        self::$connection->execute("UPDATE fz_lkgo_person SET name = 'Kovács János', birth_date = '1975-03-12', tax_id = '8123456786' WHERE id IN (6, 7)");
        self::fuzzphony()->reindex('lkgo_people');
        self::assertSame('done', $run());
        self::assertSame(5, $a->golden(1)?->size);
        self::assertSame(1, $a->golden(1)->fields['name']->sourceKey, 'the older override wins');
        self::assertFalse($a->overrideGolden(1, 'name'));
        self::assertTrue($a->overrideGolden(6, 'name'));
        self::assertSame(6, $a->golden(1)->fields['name']->sourceKey);
        self::assertFalse($a->overrideGolden(6, 'name'));
        self::assertSame(1, self::scalar(sprintf("SELECT count(*) FROM %s WHERE field = 'name'", self::t('golden_override'))));
    }

    public function testForgetAndOffboardingRemoveTheOverridesAlsoAfterGoldenIsSwitchedOff(): void
    {
        $a = self::linker()->profile('gld')->asSystem()->forTenant('a');
        $a->overrideGolden(2, 'name');
        $a->overrideGolden(3, 'city');
        $plain = ['dedupe' => true] + self::PROFILE;
        $fz = self::fuzzphony();
        $privacy = new LinkagePrivacy($fz, self::$connection, self::profiles($fz, $plain), new Retention());
        self::linker(null, $plain)->profile('gld')->asSystem()->forTenant('a')->forget(2);
        self::assertSame(0, self::scalar(sprintf('SELECT count(*) FROM %s WHERE member = 2', self::t('golden_override'))));
        $privacy->erasure(self::profiles($fz, $plain)->get('gld'), 'string:a')->offboard('system:test', 'command');
        self::assertSame(0, self::scalar(sprintf('SELECT count(*) FROM %s', self::t('golden_override'))));
    }

    public function testAnErasedKeyOnlyAnOverrideNamesIsFoundByTheImportScan(): void
    {
        $a = self::linker()->profile('gld')->asSystem()->forTenant('a');
        $a->overrideGolden(3, 'city');
        self::$connection->execute(sprintf("DELETE FROM %s WHERE tenant = 'string:a' AND id = 3", self::t('clusters')));
        $fz = self::fuzzphony();
        $privacy = new LinkagePrivacy($fz, self::$connection, self::profiles($fz), new Retention());
        $salt = sprintf("(SELECT value FROM %s WHERE name = 'salt')", self::$names->linkageMeta());
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, digest, actor, reason) VALUES ('string:a', %s, 'system:test', 'erasure')", self::t('erased'), \Fuzzphony\RecordLinkage\Dedupe\Fingerprint::digestSql($salt, "'string:a'", "'3'")));
        self::assertContains(['3', 'erasure'], $privacy->listedKeys(self::profiles($fz)->get('gld'), 'string:a'), 'a restored override is a remnant the import erases again');
    }

    public function testTenantsStayApartAndAProfileWithoutGoldenRefuses(): void
    {
        $a = self::linker()->profile('gld')->asSystem()->forTenant('a');
        $b = self::linker()->profile('gld')->asSystem()->forTenant('b');
        self::assertNull($a->golden(1001), 'a member of tenant b is in no cluster of tenant a');
        self::assertSame(2, $b->golden(1001)?->size);
        self::assertTrue($a->overrideGolden(1, 'name'));
        self::assertSame('manual', $a->golden(2)?->fields['name']->rule);
        $other = $b->golden(1001);
        self::assertNotSame('manual', $other->fields['name']->rule);
        try {
            $b->overrideGolden(1, 'name');
            self::fail('row 1 is in no cluster of tenant b');
        } catch (InvalidQuery) {
            self::addToAssertionCount(1);
        }
        try {
            self::linker()->profile('gld')->asSystem()->golden(1);
            self::fail('a tenant-scoped index needs the tenant');
        } catch (InvalidQuery|AccessDenied) {
            self::addToAssertionCount(1);
        }
        $plain = ['dedupe' => true] + self::PROFILE;
        foreach ([static fn() => self::linker(null, $plain)->profile('gld')->asSystem()->forTenant('a')->golden(1), static fn() => self::linker(null, $plain)->profile('gld')->asSystem()->forTenant('a')->overrideGolden(1, 'name')] as $call) {
            try {
                $call();
                self::fail('no golden record on this profile');
            } catch (InvalidQuery $e) {
                self::assertStringContainsString('has no golden record', $e->getMessage());
            }
        }
    }

    public function testForgetAndOffboardingRemoveTheOverrides(): void
    {
        $a = self::linker()->profile('gld')->asSystem()->forTenant('a');
        $b = self::linker()->profile('gld')->asSystem()->forTenant('b');
        $a->overrideGolden(2, 'name');
        $a->overrideGolden(3, 'city');
        $b->overrideGolden(1001, 'name');
        self::assertSame(3, self::scalar(sprintf('SELECT count(*) FROM %s', self::t('golden_override'))));
        $a->forget(2);
        self::assertSame(['city', 3], [self::$connection->fetchValue(sprintf("SELECT field FROM %s WHERE tenant = 'string:a'", self::t('golden_override'))), self::scalar(sprintf("SELECT member FROM %s WHERE tenant = 'string:a'", self::t('golden_override')))], 'the forgotten member\'s override is gone, another member\'s stays');
        self::assertSame(0, self::scalar(sprintf("SELECT count(*) FROM %s WHERE member = 2", self::t('golden_override'))));
        $fz = self::fuzzphony();
        $profile = self::profiles($fz)->get('gld');
        $privacy = new LinkagePrivacy($fz, self::$connection, self::profiles($fz), new Retention());
        $counts = $privacy->erasure($profile, 'string:b')->offboard('system:test', 'command');
        self::assertSame(1, $counts['golden_override']);
        self::assertSame(1, self::scalar(sprintf('SELECT count(*) FROM %s', self::t('golden_override'))), 'tenant a keeps its own');
    }

    public function testTheDoctorAndTheGrants(): void
    {
        self::assertSame(CheckStatus::Ok, (new GoldenDoctor(self::$connection, self::$names))->checks(self::profiles(self::fuzzphony())->get('gld'))[0]->status);
        self::linker()->profile('gld')->asSystem()->forTenant('a')->overrideGolden(1, 'name');
        // an override whose member left every cluster is ignored and listed
        self::$connection->execute(sprintf("DELETE FROM %s WHERE tenant = 'string:a' AND id = 1", self::t('clusters')));
        $check = (new GoldenDoctor(self::$connection, self::$names))->checks(self::profiles(self::fuzzphony())->get('gld'))[0];
        self::assertSame(CheckStatus::Warning, $check->status);
        self::assertStringContainsString('1 of 1 manual overrides name a row that is in no cluster', $check->message);
        self::assertNotSame([], (new GoldenDoctor(self::$connection, self::$names))->checks(self::profiles(self::fuzzphony())->get('gld')));
        self::assertSame([], (new GoldenDoctor(self::$connection, self::$names))->checks(self::profiles(self::fuzzphony(), ['dedupe' => true] + self::PROFILE)->get('gld')));
        // search reads the table, the worker writes it, the admin owns it
        $grants = new Grants(self::$names, false, true, ['gld'], [], ['gld']);
        $on = static fn(GrantRole $role): array => array_values(array_filter(array_map(static fn($g) => $g->privileges, array_filter($grants->for($role, [self::index()]), static fn($g): bool => str_contains($g->object, 'golden_override')))));
        self::assertSame([['SELECT']], $on(GrantRole::Search));
        self::assertSame([['SELECT', 'INSERT', 'DELETE']], $on(GrantRole::Worker));
        self::assertContains(self::$names->linkageDedupe('gld', 'golden_override'), $grants->owned([self::index()]));
        // golden() reads the values from the source with the search connection: it needs the source too (profile => index)
        $withIndex = new Grants(self::$names, false, true, ['gld'], [], ['gld' => 'lkgo_people']);
        $source = static fn(GrantRole $role): array => array_values(array_filter(array_map(static fn($g) => $g->privileges, array_filter($withIndex->for($role, [self::index()]), static fn($g): bool => str_contains($g->object, 'fz_lkgo_person')))));
        self::assertSame([['SELECT']], $source(GrantRole::Search));
    }

    public function testTheCommandPrintsTheRecordAndOverridesAsSystem(): void
    {
        $tester = new CommandTester(new LinkageGoldenCommand(self::linker()));
        self::assertSame(0, $tester->execute(['profile' => 'gld', 'key' => '1', '--tenant' => 'a', '--override' => 'name', '--json' => true]));
        $out = $tester->getDisplay();
        self::assertStringContainsString('"rule": "manual"', $out);
        self::assertSame('system:' . LinkageGoldenCommand::NAME, self::$connection->fetchValue(sprintf("SELECT actor FROM %s", self::t('golden_override'))));
        self::assertSame(0, $tester->execute(['profile' => 'gld', 'key' => '1', '--tenant' => 'a', '--field' => ['city']]));
        self::assertStringContainsString('Debrecen', $tester->getDisplay());
        self::assertSame(0, $tester->execute(['profile' => 'gld', 'key' => '5', '--tenant' => 'a']));
        self::assertStringContainsString('in no cluster', $tester->getDisplay());
        self::assertSame(1, $tester->execute(['profile' => 'gld', 'key' => '1', '--tenant' => 'a', '--override' => 'nope']));
    }

    public function testAMultiSourceIndexKeepsTheSourcePriorityAndTheKinds(): void
    {
        $c = self::$connection;
        self::dropMulti();
        $c->execute('CREATE TABLE fz_lkgm_crm (id bigint PRIMARY KEY, name text, city text, birth_date date)');
        $c->execute('CREATE TABLE fz_lkgm_erp (id text PRIMARY KEY, name text, city text, birth_date date)');
        $c->execute("INSERT INTO fz_lkgm_crm VALUES (1, 'Kovács János', 'Budapest', '1975-03-12'), (2, 'Szabó Éva', 'Pécs', '1980-01-01')");
        $c->execute("INSERT INTO fz_lkgm_erp VALUES ('e9', 'Kovács János', 'Debrecen', '1975-03-12')");
        $index = IndexDefinition::builder('lkgm_people')
            ->sourceFromTable('crm', 'fz_lkgm_crm')->sourceFromTable('erp', 'fz_lkgm_erp', idType: 'string')
            ->field('name', 'A', fuzzy: true)->field('city', 'C')->filter('birth_date', 'date')
            ->language('hungarian')->sync('manual')->build();
        $fz = new \Fuzzphony\Core\Fuzzphony(new \Fuzzphony\Engine\Postgres\PostgresEngine($c), new \Fuzzphony\Core\Registry\IndexRegistry([$index]), new \Fuzzphony\Core\Search\SearchGate(new NullMetricsCollector()));
        $fz->schema()->apply($c);
        $fz->reindex('lkgm_people');
        $profiles = new ProfileRegistry($fz->registry());
        $profiles->register(ProfileLoader::fromArray('glm', [
            'index' => 'lkgm_people', 'locales' => ['hu'], 'compare' => ['name' => 'person_name', 'birth_date' => 'date'], 'block' => ['name'],
            'thresholds' => ['match' => 0.9, 'review' => 0.3], 'dedupe' => ['golden' => ['fields' => ['city' => ['source_priority'], 'name' => ['most_frequent']]]],
        ]), 'test');
        DedupeSchema::plan(self::$names, $profiles, $fz)->apply($c);
        $definition = $profiles->get('glm');
        $c->execute(
            sprintf("INSERT INTO %s (profile, tenant, version, active, index_name, rows_at_train, seed, params, stats) VALUES ('glm', '', 3, true, 'lkgm_people', 3, 1, CAST(:j AS jsonb), '{}')", self::$names->linkageWeights()),
            ['j' => json_encode(WeightsStore::encode(Model::fromPriors(ComparatorFactory::build($definition, PackLoader::load($definition->locales)), 0.1), []), \JSON_THROW_ON_ERROR)],
        );
        self::assertSame('done', (new DedupeRun($fz, $c, $profiles, new PostgresWeights($c, self::$names)))->run('glm', null)->status);
        $linker = new Linker($fz, $profiles, new PostgresWeights($c, self::$names), new NullMetricsCollector(), null, $c, null);
        $golden = $linker->profile('glm')->asSystem()->golden('erp:e9');
        self::assertSame(2, $golden?->size);
        self::assertSame(['Budapest', 'crm:1', 'source_priority'], [$golden->fields['city']->value, $golden->fields['city']->sourceKey, $golden->fields['city']->rule], 'the first listed source wins');
        self::dropMulti();
    }

    private static function dropMulti(): void
    {
        $tables = ['fz_lkgm_crm', 'fz_lkgm_erp', 'fuzzphony_lkgm_people', 'fuzzphony_lkgm_people__vocab', 'fuzzphony_lkgm_people__next', 'fuzzphony_lkgm_people__changes'];
        foreach (DedupeSchema::objects() as $object) {
            $tables[] = self::$names->linkageDedupe('glm', $object);
        }
        self::$connection->execute(sprintf('DROP SEQUENCE IF EXISTS %s', self::$names->linkageDedupe('glm', 'cluster_seq')));
        self::$connection->execute('DROP TABLE IF EXISTS ' . implode(', ', $tables) . ' CASCADE');
    }
}
