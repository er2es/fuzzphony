<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageAdviseCommand;
use Fuzzphony\Bundle\Command\LinkageNextLabelsCommand;
use Fuzzphony\Bundle\Command\LinkageRefitCommand;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Active\ActiveTuning;
use Fuzzphony\RecordLinkage\Active\Label;
use Fuzzphony\RecordLinkage\Active\NextLabel;
use Fuzzphony\RecordLinkage\Exception\LinkageNotTrained;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Review\ReviewDecision;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Weights\PostgresWeights;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Active learning and the tuning advisor end to end on a small tenant-scoped corpus with a real dedupe run: next-labels never offers a decided
 * pair and stays inside the tenant, refit refuses on few labels and otherwise stores an INACTIVE candidate, advise reads and changes nothing.
 */
final class ActiveLearningTest extends TestCase
{
    use LinkageFixture;
    private const array PROFILE = [
        'index' => 'lkal_people', 'locales' => ['hu', 'en'],
        'compare' => [
            'name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'],
            'birth_place' => 'place', 'birth_date' => 'date', 'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id'],
        ],
        'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
        'thresholds' => ['match' => 0.9, 'review' => 0.3],
        'dedupe' => true,
    ];

    private static Connection $connection;
    private static Names $names;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$connection = PostgresTestCase::connect();
        self::$names = new Names();
        self::dropAll();
        self::$connection->execute('CREATE TABLE fz_lkal_person (id bigint PRIMARY KEY, tenant text NOT NULL, name text, birth_name text, birth_place text, birth_date date, tax_id text)');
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
            self::$connection->execute('INSERT INTO fz_lkal_person VALUES (:a, :b, :c, :d, :e, CAST(:f AS date), :g)', ['a' => $row[0], 'b' => $row[1], 'c' => $row[2], 'd' => $row[3], 'e' => $row[4], 'f' => $row[5], 'g' => $row[6]]);
        }
        $fz = self::fuzzphony();
        $fz->schema()->apply(self::$connection);
        $fz->reindex('lkal_people');
        $profiles = self::profiles($fz);
        DedupeSchema::plan(self::$names, $profiles, $fz)->apply(self::$connection);
        $definition = $profiles->get('alp');
        $model = Model::fromPriors(ComparatorFactory::build($definition, PackLoader::load($definition->locales)), 0.1);
        foreach (['string:a', 'string:b'] as $tenant) {
            self::$connection->execute(
                sprintf("INSERT INTO %s (profile, tenant, version, active, index_name, rows_at_train, seed, params, stats) VALUES ('alp', :t, 3, true, 'lkal_people', 150, 1, CAST(:j AS jsonb), '{}')", self::$names->linkageWeights()),
                ['t' => $tenant, 'j' => json_encode(WeightsStore::encode($model, []), \JSON_THROW_ON_ERROR)],
            );
        }
        foreach (['a', 'b'] as $tenant) {
            $result = new DedupeRun($fz, self::$connection, $profiles, new PostgresWeights(self::$connection, self::$names))->run('alp', $tenant);
            self::assertSame('done', $result->status);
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
        $tables = ['fz_lkal_person', self::$names->linkageWeights(), self::$names->linkageMeta()];
        foreach (DedupeSchema::objects() as $object) {
            $tables[] = self::$names->linkageDedupe('alp', $object);
        }
        self::$connection->execute(sprintf('DROP SEQUENCE IF EXISTS %s', self::$names->linkageDedupe('alp', 'cluster_seq')));
        self::$connection->execute('DROP TABLE IF EXISTS ' . implode(', ', $tables) . ' CASCADE');
        self::$connection->execute('DROP TABLE IF EXISTS fuzzphony_lkal_people, fuzzphony_lkal_people__vocab, fuzzphony_lkal_people__next, fuzzphony_lkal_people__changes CASCADE');
    }

    #[\Override]
    private static function index(): IndexDefinition
    {
        return IndexDefinition::builder('lkal_people')->fromTable('fz_lkal_person')
            ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('birth_place', 'C', fuzzy: true)
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('tenant', 'string')->tenant('tenant')
            ->language('hungarian')->sync('manual')->build();
    }

    #[\Override]
    private static function db(): Connection
    {
        return self::$connection;
    }

    private static function profiles(\Fuzzphony\Core\Fuzzphony $fz): ProfileRegistry
    {
        $profiles = new ProfileRegistry($fz->registry());
        $profiles->register(ProfileLoader::fromArray('alp', self::PROFILE), 'test');

        return $profiles;
    }

    private static function linker(): \Fuzzphony\RecordLinkage\Linker
    {
        $fz = self::fuzzphony();

        return new \Fuzzphony\RecordLinkage\Linker($fz, self::profiles($fz), new PostgresWeights(self::$connection, self::$names), new \Fuzzphony\Core\Observability\NullMetricsCollector(), null, self::$connection, self::$connection);
    }

    /** @return array{WeightsStore, Trainer, ProfileRegistry} */
    private static function tuning(): array
    {
        $fz = self::fuzzphony();
        $profiles = self::profiles($fz);

        return [new WeightsStore(self::$connection, self::$names), new Trainer($fz, self::$connection, $profiles), $profiles];
    }

    /** @return array<array-key, mixed> */
    private static function a(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    private static function n(string $sql): int
    {
        return Coerce::int(self::$connection->fetchValue($sql));
    }

    /** Synthetic decisions of tenant a on keys that are no rows (the labels only carry the levels the reviewer saw). */
    private static function seedLabels(int $same, int $different, int $version = 3, int $offset = 0): void
    {
        $definition = self::profiles(self::fuzzphony())->get('alp');
        $levels = array_map(static fn($c): array => $c->levels(), array_values(ComparatorFactory::build($definition, PackLoader::load($definition->locales))));
        $best = array_map(static fn(array $l): int => 0, $levels);
        $worst = array_map(static fn(array $l): int => count($l) - 2, $levels);
        $table = self::$names->linkageDedupe('alp', 'decisions');
        for ($i = 0; $i < $same + $different; ++$i) {
            $isSame = $i < $same;
            $pattern = $isSame ? $best : $worst;
            if ($i % 4 === 0) {
                $pattern[0] = $isSame ? 1 : count($levels[0]) - 3;
            }
            self::$connection->execute(
                sprintf("INSERT INTO %s (tenant, a, b, decision, actor, levels, probability, weights_version) VALUES ('string:a', :a, :b, :d, 'system:test', CAST(:l AS smallint[]), :p, :w)", $table),
                ['a' => 5000 + $offset + 2 * $i, 'b' => 5001 + $offset + 2 * $i, 'd' => $isSame ? 's' : 'd', 'l' => '{' . implode(',', $pattern) . '}', 'p' => $isSame ? 0.95 : 0.05, 'w' => $version],
            );
        }
    }

    private static function clearLabels(): void
    {
        self::$connection->execute(sprintf('DELETE FROM %s WHERE a >= 5000', self::$names->linkageDedupe('alp', 'decisions')));
    }

    public function testNextLabelsAreUndecidedPerTenantAndNeverAskedAgain(): void
    {
        $a = self::linker()->profile('alp')->asSystem()->forTenant('a');
        $first = $a->nextLabels(10);
        self::assertNotSame([], $first, 'the corpus has scored pairs');
        $keys = static fn(array $labels): array => array_values(array_map(static fn(mixed $l): string => $l instanceof NextLabel ? $l->a . '-' . $l->b : '', $labels));
        foreach ($first as $label) {
            self::assertLessThan(1000, $label->b, 'no pair of tenant b');
            self::assertContains($label->reason, [NextLabel::NEAR_MATCH, NextLabel::NEAR_REVIEW, NextLabel::INSIDE_BAND]);
            self::assertNotSame([], $label->fields, 'explained from the stored levels');
        }
        $b = self::linker()->profile('alp')->asSystem()->forTenant('b')->nextLabels(10);
        foreach ($b as $label) {
            self::assertGreaterThan(1000, $label->a);
        }
        $pick = $first[0];
        $a->decide($pick->a, $pick->b, ReviewDecision::Different);
        try {
            self::assertNotContains($pick->a . '-' . $pick->b, $keys($a->nextLabels(10)), 'a decided pair is never asked again');
        } finally {
            $a->undo($pick->a, $pick->b);
        }
        self::assertContains($pick->a . '-' . $pick->b, $keys($a->nextLabels(10)), 'undone: it is undecided again');
        $this->expectException(InvalidQuery::class);
        $a->nextLabels(0);
    }

    public function testTheNextLabelsCommand(): void
    {
        $tester = new CommandTester(new LinkageNextLabelsCommand(self::linker()));
        self::assertSame(0, $tester->execute(['profile' => 'alp', '--tenant' => 'a', '--limit' => '3']));
        self::assertStringContainsString('fuzzphony:linkage:decide alp', $tester->getDisplay());
        self::assertSame(0, $tester->execute(['profile' => 'alp', '--tenant' => 'a', '--format' => 'json']));
        $json = self::a(json_decode($tester->getDisplay(), true));
        self::assertArrayHasKey('probability', self::a($json[0]));
        self::assertSame(2, $tester->execute(['profile' => 'alp', '--limit' => 'x']));
        self::assertSame(1, $tester->execute(['profile' => 'alp']), 'a tenant-scoped index needs --tenant');
        self::assertSame(1, $tester->execute(['profile' => 'alp', '--tenant' => 'a', '--limit' => '99']), 'over the limit is refused by the query');
    }

    public function testAdviseAndRefitRefuseOnFewLabelsAndChangeNothing(): void
    {
        [$store, $trainer, $profiles] = self::tuning();
        $weights = self::$names->linkageWeights();
        $before = self::n(sprintf('SELECT count(*) FROM %s', $weights));
        self::seedLabels(5, 5);
        try {
            $advise = new CommandTester(new LinkageAdviseCommand(self::linker(), $store, $trainer, $profiles));
            self::assertSame(0, $advise->execute(['profile' => 'alp', '--tenant' => 'a']));
            self::assertStringContainsString('Not enough labels', $advise->getDisplay());
            self::assertStringContainsString('Nothing was changed', $advise->getDisplay());
            $refit = new CommandTester(new LinkageRefitCommand(self::linker(), $store, $trainer, $profiles));
            self::assertSame(1, $refit->execute(['profile' => 'alp', '--tenant' => 'a']));
            self::assertStringContainsString('too few labels', $refit->getDisplay());
            self::assertSame($before, self::n(sprintf('SELECT count(*) FROM %s', $weights)));
        } finally {
            self::clearLabels();
        }
    }

    public function testAdviseRecommendsFromManyLabels(): void
    {
        [$store, $trainer, $profiles] = self::tuning();
        self::seedLabels(60, 60);
        try {
            $advise = new CommandTester(new LinkageAdviseCommand(self::linker(), $store, $trainer, $profiles));
            self::assertSame(0, $advise->execute(['profile' => 'alp', '--tenant' => 'a', '--json' => true]));
            $json = self::a(json_decode($advise->getDisplay(), true));
            self::assertTrue($json['enough_labels']);
            self::assertSame(60, self::a($json['labels'])['same']);
            self::assertSame(60, self::a($json['labels'])['different']);
            self::assertNotNull(self::a($json['recommended'])['review']);
            self::assertSame(['match' => 0.9, 'review' => 0.3], $json['current']);
            self::assertSame(0, $advise->execute(['profile' => 'alp', '--tenant' => 'a']));
            self::assertStringContainsString('Advice (target precision 0.99', $advise->getDisplay());
            self::assertSame(1, $advise->execute(['profile' => 'alp', '--tenant' => 'a', '--target-precision' => '2']), 'a bad target fails');
            $query = self::linker()->profile('alp')->asSystem()->forTenant('a');
            self::assertSame(60, $query->advise()->labels['same'], 'the API advice sees the same labels as the command');
            self::assertSame(60, self::a(self::a($query->refitDryRun())['labels'])['same'], 'the dry run reports the same labels');
        } finally {
            self::clearLabels();
        }
    }

    public function testRefitStoresAnInactiveCandidateOnlyWithEnoughLabelsAndSkipsStaleOnes(): void
    {
        [$store, $trainer, $profiles] = self::tuning();
        $weights = self::$names->linkageWeights();
        // version 2 of tenant a was trained for other comparators: its labels are stale and left out
        $definition = $profiles->get('alp');
        $model = Model::fromPriors(ComparatorFactory::build($definition, PackLoader::load($definition->locales)), 0.1);
        self::$connection->execute(sprintf("INSERT INTO %s (profile, tenant, version, active, index_name, rows_at_train, seed, params, stats) VALUES ('alp', 'string:a', 2, false, 'lkal_people', 150, 1, CAST(:j AS jsonb), '{}')", $weights), ['j' => json_encode(WeightsStore::encode($model, ['name' => 'other']), \JSON_THROW_ON_ERROR)]);
        self::seedLabels(60, 60);
        self::seedLabels(3, 0, 2, 1000);
        try {
            $refit = new CommandTester(new LinkageRefitCommand(self::linker(), $store, $trainer, $profiles));
            self::assertSame(0, $refit->execute(['profile' => 'alp', '--tenant' => 'a', '--dry-run' => true]));
            self::assertSame(0, self::n(sprintf("SELECT count(*) FROM %s WHERE version = 4", $weights)), 'a dry run stores nothing');
            self::assertSame(0, $refit->execute(['profile' => 'alp', '--tenant' => 'a', '--format' => 'json']));
            $report = self::a(json_decode($refit->getDisplay(), true));
            self::assertSame(4, $report['stored']);
            self::assertSame(3, $report['base_version']);
            self::assertSame(60, self::a($report['labels'])['same']);
            self::assertSame(3, self::a($report['labels'])['stale']);
            self::assertNotNull(self::a(self::a($report['holdout'])['candidate'])['log_loss']);
            self::assertLessThanOrEqual(self::a(self::a($report['holdout'])['active'])['log_loss'], self::a(self::a($report['holdout'])['candidate'])['log_loss']);
            $row = self::$connection->fetchAll(sprintf("SELECT active, CAST(stats AS text) AS stats FROM %s WHERE profile = 'alp' AND tenant = 'string:a' AND version = 4", $weights))[0];
            self::assertFalse($row['active'] === true || $row['active'] === 't', 'the candidate is never activated');
            self::assertSame(3, self::n(sprintf("SELECT version FROM %s WHERE profile = 'alp' AND tenant = 'string:a' AND active", $weights)), 'the active version is unchanged');
            self::assertStringContainsString('"origin":"decisions"', str_replace(' ', '', Coerce::str($row['stats'])));
            self::assertSame(0, $refit->execute(['profile' => 'alp', '--tenant' => 'a']));
            self::assertStringContainsString('Stored candidate version 5 (NOT active)', $refit->getDisplay());
            self::assertStringContainsString('weights alp --activate=5', $refit->getDisplay());
            self::assertSame(2, $refit->execute(['profile' => 'alp', '--tenant' => 'a', '--holdout' => '0.9']));
        } finally {
            self::clearLabels();
            self::$connection->execute(sprintf("DELETE FROM %s WHERE version IN (2, 4, 5) AND profile = 'alp'", $weights));
        }
    }

    public function testTheRefitCandidateKeepsTheGazetteerFingerprintAndFrequentValueCounts(): void
    {
        [$store, $trainer, $profiles] = self::tuning();
        $weights = self::$names->linkageWeights();
        self::$connection->execute(sprintf("UPDATE %s SET stats = CAST(:s AS jsonb) WHERE profile = 'alp' AND tenant = 'string:a' AND version = 3", $weights), ['s' => '{"gazetteer":"abc123"}']);
        self::seedLabels(60, 60);
        try {
            $refit = new CommandTester(new LinkageRefitCommand(self::linker(), $store, $trainer, $profiles));
            self::assertSame(0, $refit->execute(['profile' => 'alp', '--tenant' => 'a', '--json' => true]));
            $stored = self::n(sprintf("SELECT max(version) FROM %s WHERE profile = 'alp' AND tenant = 'string:a'", $weights));
            $stats = self::a(json_decode(Coerce::str(self::$connection->fetchAll(sprintf("SELECT CAST(stats AS text) AS s FROM %s WHERE profile = 'alp' AND tenant = 'string:a' AND version = %d", $weights, $stored))[0]['s']), true));
            self::assertSame('abc123', $stats['gazetteer'], 'the candidate carries the active weights gazetteer fingerprint (the doctor reads it)');
            self::assertIsArray($stats['frequent_values']);
        } finally {
            self::clearLabels();
            self::$connection->execute(sprintf("DELETE FROM %s WHERE version > 3 AND profile = 'alp'", $weights));
            self::$connection->execute(sprintf("UPDATE %s SET stats = '{}' WHERE profile = 'alp' AND tenant = 'string:a' AND version = 3", $weights));
        }
    }
    public function testRefitRefusesACandidateThatCannotBeCheckedOrDoesWorseOnTheHeldOutLabels(): void
    {
        [$store, , $profiles] = self::tuning();
        $tuning = new ActiveTuning($store, $profiles);
        $definition = $profiles->get('alp');
        $levels = array_map(static fn($c): array => $c->levels(), array_values(ComparatorFactory::build($definition, PackLoader::load($definition->locales))));
        $best = array_map(static fn(array $l): int => 0, $levels);
        $worst = array_map(static fn(array $l): int => count($l) - 2, $levels);
        // the labels that the split holds back follow the model, the ones it trains on contradict it: the candidate must do worse
        $labels = [];
        for ($id = 1; $id <= 400; ++$id) {
            $held = (crc32('al' . $id) % 1000) / 1000 < 0.3;
            $same = $id % 2 === 0;
            $labels[] = new Label($id, $same ? $best : $worst, $held ? $same : !$same, null);
        }

        $none = $tuning->refit('alp', 'string:a', $labels, holdout: 0.0, dryRun: true);
        self::assertNull($none['stored']);
        self::assertStringContainsString('no held-out labels', Coerce::str($none['reason']));

        $worse = $tuning->refit('alp', 'string:a', $labels, holdout: 0.3, dryRun: true);
        self::assertNull($worse['stored']);
        self::assertStringContainsString('the candidate is worse than the active weights', Coerce::str($worse['reason']));

        $this->expectException(LinkageNotTrained::class);
        $tuning->refit('alp', 'string:nobody', $labels);
    }

    public function testTheActiveLearningCommandsCompleteProfilesAndSayWhyTheyRefuse(): void
    {
        [$store, $trainer, $profiles] = self::tuning();
        $labels = new CommandTester(new LinkageNextLabelsCommand(self::linker()));
        self::assertSame(0, $labels->execute(["profile" => "alp", "--tenant" => "nobody"]));
        self::assertStringContainsString("No undecided pair to label", $labels->getDisplay());
        self::assertContains("alp", new CommandCompletionTester(new LinkageNextLabelsCommand(self::linker()))->complete([""]));

        $advise = new CommandTester(new LinkageAdviseCommand(self::linker(), $store, $trainer, $profiles));
        self::assertSame(1, $advise->execute(["profile" => "alp", "--tenant" => "a", "--min-per-class" => "0"]));
        self::assertStringContainsString("--min-per-class takes a number of at least 1.", $advise->getDisplay());
        self::assertSame(1, $advise->execute(["profile" => "nope"]));
        self::assertStringContainsString("unknown profile \"nope\"", $advise->getDisplay());
        self::assertContains("alp", new CommandCompletionTester(new LinkageAdviseCommand(self::linker(), $store, $trainer, $profiles))->complete([""]));

        $refit = new CommandTester(new LinkageRefitCommand(self::linker(), $store, $trainer, $profiles));
        self::assertSame(2, $refit->execute(["profile" => "alp", "--tenant" => "a", "--prior-weight" => "0"]));
        self::assertSame(2, $refit->execute(["profile" => "alp", "--tenant" => "a", "--min-per-class" => "x"]));
        self::assertStringContainsString("--prior-weight and --min-per-class take a number of at least 1.", $refit->getDisplay());
        self::assertSame(1, $refit->execute(["profile" => "nope"]));
        self::assertStringContainsString("unknown profile \"nope\"", $refit->getDisplay());
        self::assertContains("alp", new CommandCompletionTester(new LinkageRefitCommand(self::linker(), $store, $trainer, $profiles))->complete([""]));
    }
}
