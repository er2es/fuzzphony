<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageTrainCommand;
use Fuzzphony\Bundle\Command\WorkerCommand;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Sync\MaintenanceJob;
use Fuzzphony\Core\Sync\Worker;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Doctor\LinkageDoctor;
use Fuzzphony\RecordLinkage\Maintenance\RetrainJob;
use Fuzzphony\RecordLinkage\Maintenance\RetrainSchedule;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Training\TrainOptions;
use Fuzzphony\RecordLinkage\Weights\Freshness;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use Fuzzphony\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** The worker's retraining job, `linkage:train --if-stale` and the doctor's last auto-train line, on 1 200 people (190 of them duplicated) and two tenants. */
final class RetrainJobTest extends TestCase
{
    private const array PERSON = [
        'index' => 'rtj_people', 'locales' => ['hu'],
        'compare' => ['name' => 'person_name', 'birth_date' => 'date', 'tax_id' => 'identifier'],
        'block' => ['tax_id', 'name'],
    ];
    private const string STAMP = '2026-11-27 12:00:00';

    private Connection $connection;
    private Fuzzphony $fuzzphony;
    private ProfileRegistry $profiles;
    private Names $names;
    private WeightsStore $store;
    private float $now;

    private RecordingLogger $logger;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->names = new Names();
        $this->dropTables();
        $this->connection->execute(<<<'SQL'
            CREATE TABLE fz_rtj_person AS
            SELECT i AS id, CASE WHEN i <= 1100 THEN 'a' ELSE 'b' END AS tenant,
                   (ARRAY['Kovács','Szabó','Tóth','Varga','Kiss','Molnár','Farkas','Balogh','Papp','Takács','Juhász','Lakatos','Mészáros','Oláh','Simon','Rácz','Fekete','Szilágyi','Török','Fehér'])[1 + k % 20] || ' '
                     || (ARRAY['János','István','Éva','Mária','Péter','Anna','László','Katalin','Zoltán','Ilona','Gábor','Erzsébet','Tamás','Judit','Attila','Zsuzsanna','Ferenc','Ágnes','Sándor','Andrea'])[1 + (k / 20) % 20] AS name,
                   date '1940-01-01' + k * 13 AS birth_date,
                   'T' || lpad(k::text, 7, '0') AS tax_id
            FROM (SELECT i, CASE WHEN i > 700 AND i <= 890 THEN i - 600 ELSE i END AS k FROM generate_series(1, 1200) i) s
            SQL);
        $source = 'SELECT id, tenant, name, birth_date, tax_id FROM fz_rtj_person';
        $people = IndexDefinition::builder('rtj_people')->fromQuery($source)->field('name', 'A', fuzzy: true)
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->language('simple')->sync('manual')->build();
        $tenants = IndexDefinition::builder('rtj_tenants')->fromQuery($source)->field('name', 'A', fuzzy: true)
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('tenant', 'string')->tenant('tenant')->language('simple')->sync('manual')->build();
        $this->fuzzphony = Fuzzphony::postgres($this->connection, [$people, $tenants]);
        $this->fuzzphony->schema()->apply($this->connection);
        $this->fuzzphony->reindex('rtj_people');
        $this->fuzzphony->reindex('rtj_tenants');
        WeightsStore::schema($this->names)->apply($this->connection);
        $this->profiles = new ProfileRegistry($this->fuzzphony->registry());
        $this->profiles->register(ProfileLoader::fromArray('person', self::PERSON), 'test');
        $this->store = new WeightsStore($this->connection, $this->names);
        $this->now = (float) strtotime(self::STAMP);
        $this->logger = new RecordingLogger();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->dropTables();
    }

    private function dropTables(): void
    {
        $this->connection->execute(sprintf('DROP TABLE IF EXISTS fz_rtj_person, %s CASCADE', $this->names->linkageWeights()));
        $this->connection->execute('DROP TABLE IF EXISTS fuzzphony_rtj_people, fuzzphony_rtj_tenants CASCADE');
    }

    private function shrinkTo800(): void
    {
        $this->connection->execute('DELETE FROM fuzzphony_rtj_people WHERE ctid IN (SELECT ctid FROM fuzzphony_rtj_people LIMIT 400)');
    }

    private function job(?RetrainSchedule $schedule = null, int $iterations = 50, ?float $clockAt = null): RetrainJob
    {
        $logger = $this->logger;

        return new RetrainJob(
            $this->fuzzphony,
            new Trainer($this->fuzzphony, $this->connection, $this->profiles),
            $this->store,
            new Freshness($this->fuzzphony, $this->profiles, $this->connection, $this->names),
            $this->profiles,
            $schedule ?? new RetrainSchedule(),
            new TrainOptions(sample: 600, randomPairs: 3000, maxIterations: $iterations, minRows: 500),
            $logger,
            fn(): float => $clockAt ?? $this->now,
        );
    }

    /** @return list<array{int, bool, bool}> version, active, trained by the worker */
    private function versions(string $profile = 'person'): array
    {
        $versions = array_map(static fn(array $v): array => [$v['version'], $v['active'], ($v['stats']['trigger'] ?? null) === 'auto'], $this->store->versions($profile));
        sort($versions);

        return $versions;
    }

    public function testItTrainsWhatWasNeverTrainedAndLeavesFreshWeightsAlone(): void
    {
        $job = $this->job();

        $report = $job->run();

        self::assertNotNull($report);
        self::assertStringContainsString('Retrained "person": version 1 activated', $report);
        self::assertSame([[1, true, true]], $this->versions());
        self::assertNull($job->run(), 'the next look is an interval away');
        self::assertNull($this->job()->run(), 'fresh weights: nothing to do, even at the next look');
        self::assertSame([[1, true, true]], $this->versions());
    }

    public function testItRetrainsWhenTheRowCountDriftsAndRespectsMaxPerDay(): void
    {
        self::assertNotNull($this->job()->run());
        $this->shrinkTo800();

        self::assertNull($this->job()->run(), 'drifted, but one automatic training a day is the default');
        self::assertSame([[1, true, true]], $this->versions());

        $report = $this->job(new RetrainSchedule(maxPerDay: 2))->run();

        self::assertStringContainsString('version 2 activated', Coerce::str($report));
        self::assertSame([[1, false, true], [2, true, true]], $this->versions());
        self::assertSame([], array_filter($this->logger->lines, static fn(string $l): bool => str_starts_with($l, 'error')));
    }

    public function testItRetrainsWhenTheProfileChanged(): void
    {
        self::assertNotNull($this->job()->run());
        $this->profiles = new ProfileRegistry($this->fuzzphony->registry());
        $this->profiles->register(ProfileLoader::fromArray('person', ['compare' => ['name' => 'person_name', 'birth_date' => 'date'], 'block' => ['name']] + self::PERSON), 'test');

        $report = $this->job(new RetrainSchedule(maxPerDay: 2))->run();

        self::assertStringContainsString('version 2 activated', Coerce::str($report));
    }

    public function testItStaysInsideTheWindow(): void
    {
        $schedule = new RetrainSchedule(window: '02:00-05:00');

        self::assertNull($this->job($schedule, clockAt: (float) strtotime('2026-11-27 12:00:00'))->run());
        self::assertNull($this->job($schedule, clockAt: (float) strtotime('2026-11-27 05:00:00'))->run(), 'the end is open');
        self::assertSame([], $this->versions());
        self::assertNotNull($this->job($schedule, clockAt: (float) strtotime('2026-11-27 03:30:00'))->run());
        self::assertSame([[1, true, true]], $this->versions());
    }

    public function testARunThatDidNotConvergeIsStoredButNotActivatedAndReported(): void
    {
        $job = $this->job(iterations: 1);

        $report = Coerce::str($job->run());

        self::assertStringContainsString('version 1 stored, NOT activated', $report);
        self::assertSame([[1, false, true]], $this->versions());
        self::assertStringContainsString('warning: Linkage retraining stored version {version}', implode("\n", $this->logger->lines));
    }

    public function testItSkipsWhileAnotherTrainingOfTheProfileRuns(): void
    {
        $other = PostgresTestCase::connect();
        $key = 'fuzzphony:public:linkage-train:person' . "\x1f";
        self::assertTrue($other->fetchValue('SELECT pg_try_advisory_lock(hashtextextended(:k, 0))', ['k' => $key]));
        try {
            self::assertNull($this->job()->run());
            self::assertSame([], $this->versions());
            self::assertStringContainsString('info: Linkage retraining skipped', implode("\n", $this->logger->lines));
        } finally {
            $other->fetchValue('SELECT pg_advisory_unlock(hashtextextended(:k, 0))', ['k' => $key]);
        }
        self::assertNotNull($this->job()->run(), 'and trains once the lock is free');
    }

    public function testAFailureIsReportedWithoutRowValuesAndTheNextLookTriesAgain(): void
    {
        $job = $this->job();
        $this->connection->execute('ALTER TABLE fuzzphony_rtj_people RENAME TO rtj_gone');
        try {
            $report = Coerce::str($job->run());
        } finally {
            $this->connection->execute('ALTER TABLE rtj_gone RENAME TO fuzzphony_rtj_people');
        }

        self::assertStringStartsWith('Linkage retraining failed in the check: ', $report);
        self::assertStringContainsString('error: Linkage retraining failed', implode("\n", $this->logger->lines));
        self::assertStringNotContainsString('Kovács', $report . implode("\n", $this->logger->lines));
        self::assertSame([], $this->versions());
        self::assertNotNull($this->job()->run());
    }

    public function testATenantScopedIndexTrainsItsTenantsOneAtATime(): void
    {
        $this->profiles = new ProfileRegistry($this->fuzzphony->registry());
        $this->profiles->register(ProfileLoader::fromArray('tenants', ['index' => 'rtj_tenants'] + self::PERSON), 'test');
        $job = $this->job(new RetrainSchedule(maxPerDay: 2));

        self::assertStringContainsString('Retrained "tenants" (string:a): version 1 activated', Coerce::str($job->run()));
        // tenant b has no duplicates: the training finds nothing to learn from, which is logged and not a failure
        self::assertNull($this->job(new RetrainSchedule(maxPerDay: 2), clockAt: $this->now + 3_700)->run());
        self::assertSame([[1, true, true]], $this->versions('tenants'));
        self::assertStringContainsString('Linkage retraining skipped', implode("\n", $this->logger->lines));
    }

    public function testAFailingTenantWaitsForTheNextCheckAndTheOtherTenantsGetTheirTurn(): void
    {
        $this->connection->execute("UPDATE fuzzphony_rtj_tenants SET f_tenant = CASE WHEN CAST(right(f_tax_id, 1) AS int) % 2 = 0 THEN 'a' ELSE 'b' END");
        $this->profiles = new ProfileRegistry($this->fuzzphony->registry());
        $this->profiles->register(ProfileLoader::fromArray('tenants', ['index' => 'rtj_tenants'] + self::PERSON), 'test');
        $job = $this->job();
        [$bad, $good] = new Freshness($this->fuzzphony, $this->profiles, $this->connection, $this->names)->assess($this->profiles->get('tenants'), $this->fuzzphony->definition('rtj_tenants'), [])->due();

        $this->whileTrainingFails(sprintf("NEW.tenant = '%s'", $bad), static function () use ($job, $good): void {
            self::assertStringStartsWith('Linkage retraining failed in the retraining of "tenants": ', Coerce::str($job->run()));
            self::assertStringStartsWith('Retrained "tenants" (' . $good . '): version 1 activated', Coerce::str($job->run()), 'the next cycle takes the next tenant');
            self::assertNull($job->run(), 'the failed one is not tried again in every worker cycle');
        });

        $this->now += 3_700;
        self::assertStringStartsWith('Retrained "tenants" (' . $bad . '): version 1 activated', Coerce::str($job->run()), 'the next check tries it again');
    }

    public function testAProfileThatCannotBeCheckedDoesNotStopTheOtherProfiles(): void
    {
        $this->profiles->register(ProfileLoader::fromArray('tenants', ['index' => 'rtj_tenants'] + self::PERSON), 'test');
        $job = $this->job();
        $this->connection->execute('ALTER TABLE fuzzphony_rtj_people RENAME TO rtj_gone');
        try {
            self::assertStringStartsWith('Linkage retraining failed in the check: ', Coerce::str($job->run()));
            self::assertStringStartsWith('Retrained "tenants" (string:a): version 1 activated', Coerce::str($job->run()));
            self::assertNull($job->run());
        } finally {
            $this->connection->execute('ALTER TABLE rtj_gone RENAME TO fuzzphony_rtj_people');
        }

        $this->now += 3_700;
        self::assertStringStartsWith('Retrained "person": version 1 activated', Coerce::str($job->run()));
    }

    /** @param \Closure(): void $work runs while storing a training that matches $when raises an error */
    private function whileTrainingFails(string $when, \Closure $work): void
    {
        $weights = $this->names->linkageWeights();
        $this->connection->execute("CREATE OR REPLACE FUNCTION rtj_fail() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'boom'; END $$");
        $this->connection->execute(sprintf('CREATE TRIGGER rtj_fail BEFORE INSERT ON %s FOR EACH ROW WHEN (%s) EXECUTE FUNCTION rtj_fail()', $weights, $when));
        try {
            $work();
        } finally {
            $this->connection->execute(sprintf('DROP TRIGGER rtj_fail ON %s', $weights));
            $this->connection->execute('DROP FUNCTION rtj_fail()');
        }
    }

    public function testTheWorkerRunsTheJobAndSurvivesAJobThatThrows(): void
    {
        $throwing = new class implements MaintenanceJob {
            #[\Override]
            public function run(): never
            {
                throw new \RuntimeException('row value Kovács');
            }
        };
        $worker = new Worker($this->fuzzphony->engine(), jobs: [$throwing, $this->job()]);

        self::assertSame(0, $worker->runOnce([]));

        self::assertSame([[1, true, true]], $this->versions());
        $reports = $worker->jobReports();
        self::assertCount(2, $reports);
        self::assertStringContainsString('failed: RuntimeException', $reports[0]);
        self::assertStringNotContainsString('Kovács', $reports[0]);
        self::assertStringContainsString('Retrained "person"', $reports[1]);
    }

    public function testTheWorkerCommandRunsTheJobsEvenWithoutAQueueModeIndex(): void
    {
        $tester = new CommandTester(new WorkerCommand($this->fuzzphony, jobs: [$this->job()]));

        self::assertSame(0, $tester->execute(['--once' => true], ['interactive' => false]));

        self::assertStringContainsString('Retrained "person": version 1 activated', $tester->getDisplay());
        self::assertSame([[1, true, true]], $this->versions());

        $timed = new CommandTester(new WorkerCommand($this->fuzzphony, idleSleep: 0.0, jobs: [new class implements MaintenanceJob {
            #[\Override]
            public function run(): ?string
            {
                return null;
            }
        }]));
        self::assertSame(0, $timed->execute(['--time-limit' => '0'], ['interactive' => false]));
        self::assertStringContainsString('Worker started for: maintenance jobs only', $timed->getDisplay());
    }

    public function testIfStaleTrainsOnlyWhenTrainingIsDue(): void
    {
        $this->profiles->register(ProfileLoader::fromArray('tenants', ['index' => 'rtj_tenants'] + self::PERSON), 'test');
        $command = new LinkageTrainCommand(
            new Trainer($this->fuzzphony, $this->connection, $this->profiles),
            $this->store,
            $this->profiles,
            new Freshness($this->fuzzphony, $this->profiles, $this->connection, $this->names),
        );
        $tester = new CommandTester($command);
        $options = ['--sample' => '600', '--random-pairs' => '3000', '--min-rows' => '500', '--if-stale' => true];

        self::assertSame(0, $tester->execute(['profile' => 'person'] + $options), $tester->getDisplay());
        self::assertStringContainsString('Training is due: no trained weights yet.', $tester->getDisplay());
        self::assertSame([[1, true, false]], $this->versions());

        self::assertSame(0, $tester->execute(['profile' => 'person'] + $options));
        self::assertStringContainsString('is fresh', $tester->getDisplay());
        self::assertSame([[1, true, false]], $this->versions(), 'fresh: no new version');

        self::assertSame(0, $tester->execute(['profile' => 'tenants', '--tenant' => 'a'] + $options), $tester->getDisplay());
        $tester->execute(['profile' => 'tenants', '--tenant' => 'a'] + $options);
        self::assertStringContainsString('for this tenant is fresh', $tester->getDisplay());
        self::assertCount(1, $this->store->versions('tenants'));

        $this->shrinkTo800();
        self::assertSame(0, $tester->execute(['profile' => 'person'] + $options));
        self::assertStringContainsString('Training is due: the row count drifted: 1200 rows at training, 800 now.', $tester->getDisplay());
        self::assertSame([[1, false, false], [2, true, false]], $this->versions());
    }

    public function testTheDoctorShowsTheLastAutomaticTraining(): void
    {
        $doctor = new LinkageDoctor($this->fuzzphony, $this->profiles, $this->connection, $this->names);
        $index = $this->fuzzphony->definition('rtj_people');

        self::assertNotContains('Linkage "person" auto-retrain', array_map(static fn(Check $c): string => $c->name, $doctor->checks($index)));
        $this->job(iterations: 1)->run();
        $checks = $doctor->checks($index);
        $auto = array_values(array_filter($checks, static fn(Check $c): bool => $c->name === 'Linkage "person" auto-retrain'))[0];
        self::assertSame(CheckStatus::Warning, $auto->status);
        self::assertStringContainsString('version 1 was stored but not activated', $auto->message);

        $this->job(new RetrainSchedule(maxPerDay: 2))->run();
        $auto = array_values(array_filter($doctor->checks($index), static fn(Check $c): bool => $c->name === 'Linkage "person" auto-retrain'))[0];
        self::assertSame(CheckStatus::Ok, $auto->status);
        self::assertStringContainsString('version 2 activated', $auto->message);
    }
    public function testAMissingWeightsTableUnreadableWeightsAndAFailingTrainingNeverStopTheWorker(): void
    {
        $weights = $this->names->linkageWeights();
        $this->connection->execute(sprintf("INSERT INTO %s (profile, version, index_name, rows_at_train, seed, params, stats) VALUES (\x27person\x27, 1, \x27rtj_people\x27, 1, 1, \x27{}\x27, \x27{}\x27)", $weights));
        $report = $this->job()->run();
        self::assertNotNull($report);
        self::assertStringStartsWith("Linkage retraining failed in reading the weights of \"person\": ", $report);
        $this->connection->execute(sprintf("DELETE FROM %s", $weights));

        $this->connection->execute("CREATE OR REPLACE FUNCTION rtj_boom() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION \x27boom\x27; END $$");
        $this->connection->execute(sprintf("CREATE TRIGGER rtj_boom BEFORE INSERT ON %s FOR EACH ROW EXECUTE FUNCTION rtj_boom()", $weights));
        try {
            $report = $this->job()->run();
        } finally {
            $this->connection->execute(sprintf("DROP TRIGGER rtj_boom ON %s", $weights));
            $this->connection->execute("DROP FUNCTION rtj_boom()");
        }
        self::assertNotNull($report);
        self::assertStringStartsWith("Linkage retraining failed in the retraining of \"person\": ", $report);

        $this->connection->execute(sprintf("DROP TABLE %s", $weights));
        self::assertNull($this->job()->run(), "no weights table: nothing to retrain, no error");
    }
}
