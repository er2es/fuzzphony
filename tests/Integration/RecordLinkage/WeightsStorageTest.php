<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\DoctorCommand;
use Fuzzphony\Bundle\Command\LinkageTrainCommand;
use Fuzzphony\Bundle\Command\LinkageWeightsCommand;
use Fuzzphony\Bundle\Command\SchemaCommand;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Grants;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Doctor\LinkageDoctor;
use Fuzzphony\RecordLinkage\Exception\LinkageNotTrained;
use Fuzzphony\RecordLinkage\Exception\TrainingRefused;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\GazetteerLoader;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Training\TrainingResult;
use Fuzzphony\RecordLinkage\Training\TrainOptions;
use Fuzzphony\RecordLinkage\Weights\PostgresWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Fuzzphony\Tests\Integration\InterceptingConnection;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The weights versions (store, activation, rollback, pruning, the transaction and the one-active rule), the Postgres provider, the
 * train/weights commands, the doctor checks and the schema objects, on a small fixture: 1 200 people, two tenants, a frequent family name
 * (60 rows) and one just under the floor (49 rows), 190 duplicated persons.
 */
final class WeightsStorageTest extends TestCase
{
    private const array PERSON = [
        'index' => 'lkw_people', 'locales' => ['hu'],
        'compare' => ['name' => 'person_name', 'birth_date' => 'date', 'tax_id' => 'identifier'],
        'block' => ['tax_id', 'name'],
    ];

    private Connection $connection;
    private Fuzzphony $fuzzphony;
    private ProfileRegistry $profiles;
    private Names $names;
    private WeightsStore $store;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->names = new Names();
        $this->connection->execute('DROP TABLE IF EXISTS fz_lkw_person CASCADE');
        $this->connection->execute(sprintf('DROP TABLE IF EXISTS %s', $this->names->linkageWeights()));
        $this->connection->execute(<<<'SQL'
            CREATE TABLE fz_lkw_person AS
            SELECT i AS id, CASE WHEN i <= 1100 THEN 'a' ELSE 'b' END AS tenant,
                   CASE WHEN i <= 60 THEN 'Nagy ' WHEN i <= 109 THEN 'Bodrogközy ' ELSE (ARRAY['Kovács','Szabó','Tóth','Varga','Kiss','Molnár','Farkas','Balogh','Papp','Takács','Juhász','Lakatos','Mészáros','Oláh','Simon','Rácz','Fekete','Szilágyi','Török','Fehér'])[1 + k % 20] || ' ' END
                     || (ARRAY['János','István','Éva','Mária','Péter','Anna','László','Katalin','Zoltán','Ilona','Gábor','Erzsébet','Tamás','Judit','Attila','Zsuzsanna','Ferenc','Ágnes','Sándor','Andrea'])[1 + (k / 20) % 20] AS name,
                   date '1940-01-01' + k * 13 AS birth_date,
                   'T' || lpad(k::text, 7, '0') AS tax_id,
                   'U' || i AS uid
            FROM (SELECT i, CASE WHEN i > 700 AND i <= 890 THEN i - 600 ELSE i END AS k FROM generate_series(1, 1200) i) s
            SQL);
        // a stored value longer than a probe may be: the training skips it as a probe
        $this->connection->execute("UPDATE fz_lkw_person SET name = repeat('Hosszú ', 50) || 'Név' WHERE id = 1200");
        $source = 'SELECT id, tenant, name, birth_date, tax_id, uid FROM fz_lkw_person';
        $people = IndexDefinition::builder('lkw_people')->fromQuery($source)->field('name', 'A', fuzzy: true)
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('uid', 'string')->language('simple')->sync('manual')->build();
        $tenants = IndexDefinition::builder('lkw_tenants')->fromQuery($source)->field('name', 'A', fuzzy: true)
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('tenant', 'string')->tenant('tenant')->language('simple')->sync('manual')->build();
        $this->fuzzphony = Fuzzphony::postgres($this->connection, [$people, $tenants]);
        $this->fuzzphony->schema()->apply($this->connection);
        $this->fuzzphony->reindex('lkw_people');
        $this->fuzzphony->reindex('lkw_tenants');
        WeightsStore::schema($this->names)->apply($this->connection);
        $this->profiles = new ProfileRegistry($this->fuzzphony->registry());
        $this->profiles->register(ProfileLoader::fromArray('person', self::PERSON), 'test');
        $this->profiles->register(ProfileLoader::fromArray('tenants', ['index' => 'lkw_tenants'] + self::PERSON), 'test');
        $this->profiles->register(ProfileLoader::fromArray('ids', ['index' => 'lkw_people', 'compare' => ['birth_date' => 'date', 'tax_id' => 'identifier'], 'block' => ['tax_id']] + self::PERSON), 'test');
        $this->profiles->register(ProfileLoader::fromArray('unique', ['index' => 'lkw_people', 'compare' => ['name' => 'person_name', 'uid' => 'exact'], 'block' => ['uid']] + self::PERSON), 'test');
        $this->store = new WeightsStore($this->connection, $this->names);
    }

    private function trainer(): Trainer
    {
        return new Trainer($this->fuzzphony, $this->connection, $this->profiles);
    }

    /** @param array<string, string> $fallbacks */
    private function trained(string $profile = 'person', string $tenant = '', float $lambda = 0.1, array $fallbacks = []): TrainingResult
    {
        $definition = $this->profiles->get($profile);
        $comparators = ComparatorFactory::build($definition, PackLoader::load($definition->locales));

        return new TrainingResult($profile, $definition->index, $tenant, Model::fromPriors($comparators, $lambda), Weights::hashes($definition, $comparators), 1200, 42, self::stats(fallbacks: $fallbacks));
    }

    /**
     * @param array<string, string> $fallbacks
     * @param list<string>          $warnings
     *
     * @return array{rows: int, sample: int, random_pairs: int, union_pairs: int, passes: array<string, array{pairs: int, lambda: float, iterations: int, converged: bool, free: list<string>}>, lambda_iterations: int, converged: bool, fallbacks: array<string, string>, capped: array<string, list<string>>, frequent_values: array<string, int>, warnings: list<string>}
     */
    private static function stats(bool $converged = true, array $fallbacks = [], float $lambda = 0.1, array $warnings = []): array
    {
        return ['rows' => 1200, 'sample' => 100, 'random_pairs' => 100, 'union_pairs' => 10, 'passes' => ['name' => ['pairs' => 10, 'lambda' => $lambda, 'iterations' => 3, 'converged' => $converged, 'free' => []]], 'lambda_iterations' => 2, 'converged' => $converged, 'fallbacks' => $fallbacks, 'capped' => [], 'frequent_values' => [], 'warnings' => $warnings];
    }

    /** The command output without SymfonyStyle's line wrapping. */
    private static function flat(string $display): string
    {
        return (string) preg_replace('/\s+/', ' ', $display);
    }

    /** @return list<array{int, bool}> version, active */
    private function rows(string $profile = 'person'): array
    {
        return array_map(static fn(array $r): array => [Coerce::int($r['version']), $r['active'] === true], $this->connection->fetchAll(sprintf('SELECT version, active FROM %s WHERE profile = :p ORDER BY version', $this->names->linkageWeights()), ['p' => $profile]));
    }

    public function testVersionsAreActivatedRolledBackAndPruned(): void
    {
        self::assertSame(1, $this->store->save($this->trained()));
        self::assertSame(2, $this->store->save($this->trained(lambda: 0.2)));
        self::assertSame([[1, false], [2, true]], $this->rows());

        $this->store->activate('person', '', 1);
        self::assertSame([[1, true], [2, false]], $this->rows(), 'rollback');
        self::assertSame(0.1, $this->store->versions('person', '', 1)[0]['weights']->model->lambda);
        try {
            $this->store->activate('person', '', 9);
            self::fail('no version 9');
        } catch (InvalidQuery $e) {
            self::assertSame('Linkage profile "person" has no stored weights version 9.', $e->getMessage());
        }
        self::assertSame([[1, true], [2, false]], $this->rows(), 'a failed activation changes nothing');

        for ($i = 0; $i < 6; ++$i) {
            $this->store->save($this->trained());
        }
        self::assertSame([[4, false], [5, false], [6, false], [7, false], [8, true]], $this->rows(), 'the last five are kept');
        $this->store->activate('person', '', 4);
        $this->store->save($this->trained());
        self::assertSame([[5, false], [6, false], [7, false], [8, false], [9, true]], $this->rows());
        self::assertSame(10, $this->store->save($this->trained(), false));
        self::assertSame([[6, false], [7, false], [8, false], [9, true], [10, false]], $this->rows(), 'stored, not activated: the active version stays');
        self::assertSame(1, $this->store->save($this->trained('tenants', 'string:a')), 'versions count per profile');
        self::assertSame(1, $this->store->save($this->trained('tenants', 'string:b')), 'and per tenant');
        self::assertCount(2, $this->store->versions('tenants'));
        self::assertSame('string:b', $this->store->versions('tenants', 'string:b')[0]['tenant']);
    }

    public function testAFailedSaveLeavesTheActiveVersionAndTwoActiveVersionsCannotExist(): void
    {
        $this->store->save($this->trained());
        $broken = new TrainingResult('person', 'lkw_people', '', $this->trained()->model, [], 1200, 42, self::stats(lambda: \NAN));
        try {
            $this->store->save($broken);
            self::fail('NAN does not encode');
        } catch (\JsonException) {
        }
        self::assertSame([[1, true]], $this->rows(), 'the transaction rolled back: still one version, active');

        $this->connection->execute(sprintf("INSERT INTO %s (profile, version, index_name, rows_at_train, seed, params, stats) VALUES ('person', 7, 'lkw_people', 1, 1, '{}', '{}')", $this->names->linkageWeights()));
        $this->expectException(\PDOException::class);
        $this->connection->execute(sprintf("UPDATE %s SET active = true WHERE profile = 'person' AND version = 7", $this->names->linkageWeights()));
    }

    /** @phpstan-impure the database answers, not the arguments */
    private function weightsOf(\Fuzzphony\RecordLinkage\Linker $linker): ?\Fuzzphony\RecordLinkage\LinkWeights
    {
        return $linker->activeWeights('person');
    }

    public function testAnErrorOtherThanAMissingTableSurfacesFromActiveWeights(): void
    {
        $linker = new \Fuzzphony\RecordLinkage\Linker($this->fuzzphony, $this->profiles);
        $this->store->save($this->trained());
        $this->connection->execute(sprintf('ALTER TABLE %s RENAME COLUMN profile TO profile_x', $this->names->linkageWeights()));
        $this->expectException(\Throwable::class);
        $linker->activeWeights('person');
    }

    public function testTheLinkerShowsTheActiveWeightsAndExplainsAProbe(): void
    {
        $linker = new \Fuzzphony\RecordLinkage\Linker($this->fuzzphony, $this->profiles);
        self::assertNull($linker->activeWeights('person'));
        $this->store->save($this->trained());
        $weights = $this->weightsOf($linker);
        self::assertNotNull($weights);
        self::assertSame(1, $weights->version);
        self::assertSame(0.1, $weights->lambda);
        self::assertTrue($weights->converged);
        self::assertArrayHasKey('name', $weights->levels);
        $level = array_values($weights->levels['name'])[0];
        self::assertEqualsWithDelta(log($level['m'] / $level['u'], 2), $level['weight'], 1e-9);
        self::assertNull($linker->activeWeights('person', 'a'), 'another tenant key has none');

        $explanation = $linker->explain('person', ['name' => 'Kovács János', 'birth_date' => '1975-03-12']);
        self::assertNotNull($explanation);
        self::assertStringContainsString('SELECT', $explanation->sql);
        self::assertNotSame([], $explanation->passes);
        self::assertGreaterThan(0.0, $explanation->statementMs);
        self::assertStringContainsString('Scan', implode("\n", $explanation->plan));
        self::assertNotSame($explanation->plan, $linker->explain('person', ['name' => 'Kovács János'], analyze: true)?->plan);
        self::assertNull($linker->explain('person', ['name' => '']), 'no pass can run for an empty probe');
        $this->expectException(\Fuzzphony\Core\Exception\InvalidConfiguration::class);
        $linker->explain('tenants', ['name' => 'Kovács János']);
    }
    public function testAPlanThatCannotBeReadIsSaidSoAndTheStatementStillRan(): void
    {
        $failing = new InterceptingConnection($this->connection, fetchAll: static function (string $sql): ?array {
            return str_starts_with($sql, 'EXPLAIN') ? throw new \RuntimeException('no plan today') : null;
        });
        $linker = new Linker(new Fuzzphony(new PostgresEngine($failing), $this->fuzzphony->registry()), $this->profiles);

        $explanation = $linker->explain('person', ['name' => 'Kovács János', 'birth_date' => '1975-03-12']);

        self::assertNotNull($explanation);
        self::assertSame(['The plan could not be read (RuntimeException).'], $explanation->plan);
        self::assertStringContainsString('SELECT', $explanation->sql);
    }

    public function testThePostgresProviderSeesActivationsAndParsesAVersionOnce(): void
    {
        $provider = new PostgresWeights($this->connection, $this->names);
        $active = fn(string $profile, int|string|null $tenant): ?Weights => $this->read($provider, $profile, $tenant);
        self::assertNull($active('person', null));

        $this->store->save($this->trained());
        $first = $active('person', null);
        self::assertNotNull($first);
        self::assertSame(1, $first->version);
        self::assertSame($first, $active('person', null), 'the same version is not parsed again');
        self::assertEquals($this->trained()->model, $first->model, 'stored and read back exactly');
        self::assertSame($this->trained()->hashes, $first->hashes);

        $this->store->save($this->trained(lambda: 0.3));
        self::assertSame(0.3, $active('person', null)?->model->lambda, 'a new activation is seen by the next lookup');
        $this->store->activate('person', '', 1);
        self::assertSame(1, $active('person', null)?->version);
        $provider->resetCaches();
        self::assertSame(1, $active('person', null)?->version);
        self::assertNull($active('person', 'a'));

        $this->store->save($this->trained('tenants', 'string:a'));
        self::assertSame(1, $active('tenants', 'a')?->version);
        self::assertNull($active('tenants', 'b'));
        $this->connection->execute(sprintf("DELETE FROM %s WHERE profile = 'tenants'", $this->names->linkageWeights()));
        self::assertNull($active('tenants', 'a'), 'a deleted version is gone, not served from the cache');
    }

    /** @phpstan-impure the database answers, not the arguments */
    private function read(PostgresWeights $provider, string $profile, int|string|null $tenant): ?Weights
    {
        return $provider->active($profile, $tenant);
    }

    public function testALookupRefusesWeightsTrainedForAnotherComparator(): void
    {
        $result = $this->trained();
        $this->store->save(new TrainingResult('person', 'lkw_people', '', $result->model, ['tax_id' => 'something else'] + $result->hashes, 1200, 42, $result->stats));
        $linker = Linker::postgres($this->fuzzphony, ['person' => self::PERSON], new PostgresWeights($this->connection, $this->names));

        $this->expectException(LinkageNotTrained::class);
        $this->expectExceptionMessage('field "tax_id": the comparator changed since the training');
        $linker->profile('person')->unlogged()->match(['name' => 'Nagy János']);
    }

    public function testTrainingRefusesWhatItCannotLearnFromAndKeepsTheFrequencyFloor(): void
    {
        try {
            $this->trainer()->train('unique', null, new TrainOptions(sample: 300, randomPairs: 1000));
            self::fail('no pairs');
        } catch (TrainingRefused $e) {
            self::assertSame('Linkage profile "unique": the blocking found no candidate pairs among 300 sample rows; nothing to learn from.', $e->getMessage());
        }
        $result = $this->trainer()->train('person', null, new TrainOptions(sample: 1200, randomPairs: 5000));
        $freq = $result->model->freq['name'];
        self::assertArrayHasKey('f:nagy', $freq, '60 rows');
        self::assertArrayNotHasKey('f:bodrogkozy', $freq, '49 rows: under the floor, an individual could be read from it');
        foreach (array_keys($freq) as $term) {
            self::assertMatchesRegularExpression('/^[nf]:/', $term);
        }
        self::assertSame([], $result->stats['warnings']);
        $warned = $this->trainer()->train('person', null, new TrainOptions(sample: 1200, randomPairs: 5000, lambdaWarning: 1e-6));
        self::assertCount(1, $warned->stats['warnings']);
        self::assertStringStartsWith(sprintf('lambda %.3f is above 0.00: ', $warned->model->lambda), $warned->stats['warnings'][0]);
        self::assertSame([], $this->trainer()->train('person', null, new TrainOptions(sample: 1200, randomPairs: 5000, frequencyTop: 1, frequencyFloor: 1000))->model->freq);
        $ids = $this->trainer()->train('ids', null, new TrainOptions(sample: 1200, randomPairs: 5000));
        self::assertSame([], $ids->model->freq, 'no name comparator: no frequent values');
        self::assertArrayHasKey('tax_id', $ids->stats['fallbacks'], 'the only pass blocks on tax_id: never free, it keeps its prior m');
        self::assertCount(1, $this->trainer()->train('person', null, new TrainOptions(sample: 1200, randomPairs: 5000, frequencyTop: 1))->model->freq['name']);
    }

    public function testTrainingOptionsAreBounded(): void
    {
        $this->expectException(InvalidConfiguration::class);
        new TrainOptions(frequencyFloor: 19);
    }

    public function testTheMFloorAndTheLambdaWarningAreBounded(): void
    {
        $cases = ['m 0' => static fn(): TrainOptions => new TrainOptions(minM: 0.0), 'm 0.1' => static fn(): TrainOptions => new TrainOptions(minM: 0.1), 'lambda 0' => static fn(): TrainOptions => new TrainOptions(lambdaWarning: 0.0), 'lambda 1.5' => static fn(): TrainOptions => new TrainOptions(lambdaWarning: 1.5)];
        foreach ($cases as $label => $bad) {
            try {
                $bad();
                self::fail($label);
            } catch (InvalidConfiguration $e) {
                self::assertStringStartsWith('Linkage training: the ', $e->getMessage());
            }
        }
        $ok = new TrainOptions(minM: 0.0999, lambdaWarning: 1.0);
        self::assertSame([0.0999, 1.0], [$ok->minM, $ok->lambdaWarning]);
    }

    public function testTrainingOptionsMustBePositive(): void
    {
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('Linkage training: sample must be at least 1, got 0.');
        new TrainOptions(sample: 0);
    }

    public function testATrainingRunsOnceAtATimePerProfileAndTenant(): void
    {
        $other = PostgresTestCase::connect();
        $other->fetchValue('SELECT pg_advisory_lock(hashtextextended(:k, 0))', ['k' => "fuzzphony:public:linkage-train:person\x1f"]);
        try {
            $this->store->exclusively('person', '', static fn(): int => 1);
            self::fail('locked');
        } catch (TrainingRefused $e) {
            self::assertSame('A training of linkage profile "person" is already running.', $e->getMessage());
        } finally {
            $other->fetchValue('SELECT pg_advisory_unlock(hashtextextended(:k, 0))', ['k' => "fuzzphony:public:linkage-train:person\x1f"]);
        }
        self::assertSame(2, $this->store->exclusively('person', '', static fn(): int => 2));
        self::assertSame(3, $this->store->exclusively('tenants', 'string:a', static fn(): int => 3), 'released after a run');
    }

    public function testTheTrainCommandTrainsStoresAndReports(): void
    {
        $tester = new CommandTester(new LinkageTrainCommand($this->trainer(), $this->store, $this->profiles));

        self::assertSame(0, $tester->execute(['profile' => 'person', '--sample' => '600', '--random-pairs' => '3000', '--dry-run' => true]), $tester->getDisplay());
        self::assertStringContainsString('Dry run: nothing was stored.', $tester->getDisplay());
        self::assertStringContainsString('1200 rows, sample 600, 3000 random pairs', $tester->getDisplay());
        self::assertStringContainsString('Frequent values (term-frequency adjusted): name', $tester->getDisplay());
        self::assertSame([], $this->rows());

        self::assertSame(1, $tester->execute(['profile' => 'person', '--sample' => '600', '--random-pairs' => '3000', '--max-iterations' => '1']));
        self::assertStringContainsString('EM did not converge within --max-iterations.', $tester->getDisplay());
        self::assertStringContainsString('Stored version 1 of profile "person" but did NOT activate it', self::flat($tester->getDisplay()));
        self::assertStringContainsString('fuzzphony:linkage:weights person --activate=1 --force.', self::flat($tester->getDisplay()));
        self::assertSame([[1, false]], $this->rows(), 'a run that did not converge is stored, not activated');
        self::assertSame(0, $tester->execute(['profile' => 'person', '--sample' => '600', '--random-pairs' => '3000', '--max-iterations' => '1', '--force' => true]));
        self::assertStringContainsString('Stored and activated version 2 of profile "person" (--force: EM did not converge).', self::flat($tester->getDisplay()));
        self::assertSame([[1, false], [2, true]], $this->rows());
        self::assertSame(0, $tester->execute(['profile' => 'person', '--sample' => '600', '--random-pairs' => '3000']));
        self::assertStringContainsString('Stored and activated version 3 of profile "person".', $tester->getDisplay());
        self::assertSame(1, $tester->execute(['profile' => 'tenants', '--tenant' => 'a', '--sample' => '300', '--random-pairs' => '1000', '--min-rows' => '500', '--max-iterations' => '1']));
        self::assertStringContainsString('--activate=1 --force --tenant=a.', self::flat($tester->getDisplay()));
        $this->connection->execute(sprintf("DELETE FROM %s WHERE profile = 'tenants'", $this->names->linkageWeights()));

        self::assertSame(1, $tester->execute(['profile' => 'tenants', '--all-tenants' => true, '--sample' => '300', '--random-pairs' => '1000', '--min-rows' => '500']));
        self::assertStringContainsString('Tenant a', $tester->getDisplay());
        self::assertStringContainsString('has 100 rows for this tenant, fewer than the 500', self::flat($tester->getDisplay()), 'tenant b is reported, a is stored');
        self::assertCount(1, $this->store->versions('tenants'));

        self::assertSame(1, $tester->execute(['profile' => 'tenants', '--tenant' => 'b', '--sample' => '100', '--random-pairs' => '1000', '--min-rows' => '50']));
        self::assertStringContainsString('found no candidate pairs among 100 sample rows', $tester->getDisplay(), 'b has no duplicates');
        self::assertSame(1, $tester->execute(['profile' => 'tenants']), 'a tenant-scoped index needs a tenant');
        self::assertSame(2, $tester->execute(['profile' => 'tenants', '--tenant' => 'a', '--all-tenants' => true]));
        self::assertSame(1, $tester->execute(['profile' => 'person', '--sample' => 'many']));
        self::assertStringContainsString('--sample takes a whole number.', $tester->getDisplay());
        self::assertSame(1, $tester->execute(['profile' => 'unique', '--sample' => '50', '--random-pairs' => '100']));
        self::assertSame(1, $tester->execute(['profile' => 'nope']));

        $this->connection->execute(sprintf('DELETE FROM %s', $this->names->sidecar($this->fuzzphony->definition('lkw_tenants'))));
        self::assertSame(0, $tester->execute(['profile' => 'tenants', '--all-tenants' => true]), $tester->getDisplay());
        self::assertStringContainsString('has no rows with a tenant: nothing to train', $tester->getDisplay());

        $completion = new CommandCompletionTester(new LinkageTrainCommand($this->trainer(), $this->store, $this->profiles));
        self::assertSame(['person', 'tenants', 'ids', 'unique'], $completion->complete(['']));
    }

    public function testTheWeightsCommandListsShowsAndActivates(): void
    {
        $tester = new CommandTester(new LinkageWeightsCommand($this->store, $this->trainer(), $this->profiles));
        self::assertSame(0, $tester->execute(['profile' => 'person']));
        self::assertStringContainsString('No stored weights: run bin/console fuzzphony:linkage:train person', $tester->getDisplay());

        $this->store->save($this->trained());
        $this->store->save(new TrainingResult('person', 'lkw_people', '', $this->trained()->model, $this->trained()->hashes, 1200, 42, self::stats(false, ['tax_id' => 'why'])));
        self::assertSame(0, $tester->execute(['profile' => 'person']));
        self::assertMatchesRegularExpression('/ -\s+2\s+yes .* 1200 .* 42 .* 0\.1000 .* no\s+tax_id/', $tester->getDisplay());
        self::assertSame(0, $tester->execute(['profile' => 'person', '--version' => '1']));
        self::assertStringContainsString('Version 1, trained', $tester->getDisplay());
        self::assertMatchesRegularExpression('/name\s+exact\s+0\.\d+\s+0\.\d+\s+\+\d/', $tester->getDisplay());
        self::assertSame(1, $tester->execute(['profile' => 'person', '--version' => '5']));
        self::assertStringContainsString('No stored weights of that version', $tester->getDisplay());

        self::assertSame(0, $tester->execute(['profile' => 'person', '--activate' => '1']));
        self::assertSame([[1, true], [2, false]], $this->rows());
        self::assertSame(1, $tester->execute(['profile' => 'person', '--activate' => '2']));
        self::assertStringContainsString('Version 2 of profile "person" was not activated: EM did not converge in that training. Retrain, or give --force.', self::flat($tester->getDisplay()));
        self::assertSame([[1, true], [2, false]], $this->rows());
        $this->store->save(new TrainingResult('person', 'lkw_people', '', $this->trained()->model, ['tax_id' => 'something else'] + $this->trained()->hashes, 1200, 42, self::stats()), false);
        self::assertSame(1, $tester->execute(['profile' => 'person', '--activate' => '3']));
        self::assertStringContainsString('was not activated: it was trained for other comparators, its lookups would be refused (field "tax_id": the comparator changed since the training)', self::flat($tester->getDisplay()));
        self::assertSame(0, $tester->execute(['profile' => 'person', '--activate' => '3', '--force' => true]), $tester->getDisplay());
        self::assertSame([[1, false], [2, false], [3, true]], $this->rows());
        self::assertSame(0, $tester->execute(['profile' => 'person', '--activate' => '1']));
        self::assertSame(0, $tester->execute(['profile' => 'person', '--activate' => '2', '--force' => true]));
        self::assertSame([[1, false], [2, true], [3, false]], $this->rows());
        self::assertSame(0, $tester->execute(['profile' => 'person', '--activate' => '1']));
        self::assertSame(1, $tester->execute(['profile' => 'person', '--activate' => '7']));
        self::assertSame(2, $tester->execute(['profile' => 'person', '--activate' => 'one']));
        self::assertSame(1, $tester->execute(['profile' => 'nope']));

        $this->store->save($this->trained('tenants', 'string:a'));
        self::assertSame(0, $tester->execute(['profile' => 'tenants', '--tenant' => 'a', '--version' => '1']));
        self::assertStringContainsString('Version 1 of tenant string:a (active)', $tester->getDisplay());
        self::assertSame(1, $tester->execute(['profile' => 'tenants', '--activate' => '1']), 'a tenant-scoped profile needs --tenant');

        $completion = new CommandCompletionTester(new LinkageWeightsCommand($this->store, $this->trainer(), $this->profiles));
        self::assertSame(['person', 'tenants', 'ids', 'unique'], $completion->complete(['']));
    }

    /**
     * @return array<string, array{CheckStatus, string}>
     *
     * @phpstan-impure the database answers, not the arguments
     */
    private function checks(string $index = 'lkw_people', ?IndexDefinition $definition = null): array
    {
        $doctor = new LinkageDoctor($this->fuzzphony, $this->profiles, $this->connection, $this->names);
        $checks = [];
        foreach ($doctor->checks($definition ?? $this->fuzzphony->definition($index)) as $check) {
            $checks[$check->name] = [$check->status, $check->message];
        }

        return $checks;
    }

    public function testThePlaceHashesCoverTheGazetteerContent(): void
    {
        $dir = sys_get_temp_dir() . '/fz-gaz-hash-' . bin2hex(random_bytes(4));
        mkdir($dir);
        copy(__DIR__ . '/../../../src/RecordLinkage/Resources/places/hu.sample.csv', $dir . '/hu.places.csv');
        try {
            $this->profiles = new ProfileRegistry($this->fuzzphony->registry(), [], [$dir]);
            $this->profiles->register(ProfileLoader::fromArray('gaz', ['index' => 'lkw_people', 'compare' => ['name' => 'place'], 'block' => ['name']] + self::PERSON), 'test');
            $definition = $this->profiles->get('gaz');
            $hash = static fn(string ...$paths): string => Weights::hashes($definition, ComparatorFactory::build($definition, PackLoader::load($definition->locales, [], array_values($paths))))['name'];
            $with = $hash($dir);
            self::assertNotSame($hash(), $with, 'weights trained without a gazetteer are not the ones of a place field with it');
            file_put_contents($dir . '/hu.places.csv', "id,name,kind\nx,Aa,canonical\n");
            self::assertNotSame($with, $hash($dir), 'a changed gazetteer changes the hash, so labels made before it are stale');
        } finally {
            foreach ((array) glob($dir . '/*') as $f) {
                unlink((string) $f);
            }
            rmdir($dir);
        }
    }

    public function testTheDoctorWarnsAboutAGazetteerTheWeightsWereNotTrainedWith(): void
    {
        $dir = sys_get_temp_dir() . '/fz-gaz-doc-' . bin2hex(random_bytes(4));
        mkdir($dir);
        copy(__DIR__ . '/../../../src/RecordLinkage/Resources/places/hu.sample.csv', $dir . '/hu.places.csv');
        try {
            $this->profiles = new ProfileRegistry($this->fuzzphony->registry(), [], [$dir]);
            $this->profiles->register(ProfileLoader::fromArray('gaz', ['index' => 'lkw_people', 'compare' => ['name' => 'place'], 'block' => ['name']] + self::PERSON), 'test');
            $check = 'Linkage "gaz" gazetteer';
            self::assertSame(CheckStatus::Ok, $this->checks()[$check][0], 'no weights yet: the weights check speaks, the gazetteer loads');
            $this->store->save($this->trained('gaz'));
            self::assertSame(CheckStatus::Warning, $this->checks()[$check][0]);
            self::assertStringContainsString('trained without this gazetteer', $this->checks()[$check][1]);
            $fingerprint = GazetteerLoader::load([$dir], ['hu'])?->fingerprint();
            $this->connection->execute(sprintf("UPDATE %s SET stats = jsonb_set(stats, '{gazetteer}', to_jsonb(CAST(:f AS text))) WHERE profile = 'gaz'", $this->names->linkageWeights()), ['f' => $fingerprint]);
            self::assertSame(CheckStatus::Ok, $this->checks()[$check][0], $this->checks()[$check][1]);
            file_put_contents($dir . '/hu.places.csv', "id,name,kind,parent\nx,Aa,canonical,nowhere\n");
            $this->connection->execute(sprintf("UPDATE %s SET stats = jsonb_set(stats, '{gazetteer}', to_jsonb(CAST(:f AS text))) WHERE profile = 'gaz'", $this->names->linkageWeights()), ['f' => GazetteerLoader::load([$dir], ['hu'])?->fingerprint()]);
            self::assertSame(CheckStatus::Warning, $this->checks()[$check][0]);
            self::assertStringContainsString('1 warning(s), first: orphan parent "nowhere" of "x"', $this->checks()[$check][1]);
            file_put_contents($dir . '/hu.places.csv', "id,name,kind
x,Aa,canonical
");
            $this->connection->execute(sprintf("UPDATE %s SET stats = stats - 'gazetteer' WHERE profile = 'gaz'", $this->names->linkageWeights()));
            self::assertSame(CheckStatus::Warning, $this->checks()[$check][0]);
            unlink($dir . '/hu.places.csv');
            self::assertStringContainsString('no <locale>.places.csv found', $this->checks()[$check][1]);
            file_put_contents($dir . '/hu.places.csv', "bad header
");
            self::assertSame(CheckStatus::Error, $this->checks()[$check][0]);
        } finally {
            foreach ((array) glob($dir . '/*') as $f) {
                unlink((string) $f);
            }
            rmdir($dir);
        }
    }

    public function testTheDoctorChecksProfilesAndWeights(): void
    {
        self::assertSame([CheckStatus::Warning, 'not trained: lookups are refused (LinkageNotTrained)'], $this->checks()['Linkage "person" weights']);
        self::assertSame([CheckStatus::Ok, 'fits the index'], $this->checks()['Linkage "person" profile']);

        $this->store->save($this->trained());
        self::assertMatchesRegularExpression('/^version 1 active; [0-9]+ frequent value\(s\) stored \(training\.frequent_values\)$/', $this->checks()['Linkage "person" weights'][1]);

        $this->connection->execute(sprintf("UPDATE %s SET rows_at_train = 600 WHERE profile = 'person'", $this->names->linkageWeights()));
        self::assertSame([CheckStatus::Warning, 'the row count drifted more than 25 % since the training: 600 rows at training, 1200 now'], $this->checks()['Linkage "person" weights']);
        $this->connection->execute(sprintf("UPDATE %s SET rows_at_train = 1200, stats = '{\"converged\": false, \"fallbacks\": []}' WHERE profile = 'person'", $this->names->linkageWeights()));
        self::assertSame([CheckStatus::Warning, 'the training was not clean: EM did not converge'], $this->checks()['Linkage "person" weights']);
        $this->connection->execute(sprintf("UPDATE %s SET stats = '{\"converged\": true, \"fallbacks\": {\"tax_id\": \"x\"}}' WHERE profile = 'person'", $this->names->linkageWeights()));
        self::assertSame([CheckStatus::Warning, 'the training was not clean: kept at priors: tax_id'], $this->checks()['Linkage "person" weights']);
        $this->connection->execute(sprintf("UPDATE %s SET stats = '{\"converged\": true, \"fallbacks\": [], \"warnings\": [\"lambda 0.440 is above 0.30\"]}' WHERE profile = 'person'", $this->names->linkageWeights()));
        self::assertSame([CheckStatus::Warning, 'the training was not clean: lambda 0.440 is above 0.30'], $this->checks()['Linkage "person" weights']);
        // a hand-edited row that does not decode: reported, and the other profiles are still checked
        $this->store->save($this->trained('tenants', 'string:a'));
        $this->connection->execute(sprintf("UPDATE %s SET params = jsonb_set(params, '{lambda}', '5') WHERE profile = 'person'", $this->names->linkageWeights()));
        $broken = $this->checks()['Linkage "person" weights'];
        self::assertSame(CheckStatus::Error, $broken[0]);
        self::assertStringStartsWith('a stored weights row cannot be read (hand-edited?): ', $broken[1]);
        self::assertStringContainsString('lambda must be between 0 and 1', $broken[1]);
        self::assertSame(CheckStatus::Warning, $this->checks('lkw_tenants')['Linkage "tenants" weights'][0]);
        $this->connection->execute(sprintf("DELETE FROM %s WHERE profile = 'tenants'", $this->names->linkageWeights()));
        $this->connection->execute(sprintf("UPDATE %s SET params = jsonb_set(params, '{lambda}', '0.1') WHERE profile = 'person'", $this->names->linkageWeights()));
        self::assertSame(CheckStatus::Warning, $this->checks()['Linkage "person" weights'][0], $this->checks()['Linkage "person" weights'][1]);
        $this->connection->execute(sprintf("UPDATE %s SET params = jsonb_set(params, '{comparators,0,hash}', '\"old\"') WHERE profile = 'person'", $this->names->linkageWeights()));
        self::assertSame([CheckStatus::Error, 'the profile changed since the training, lookups are refused: field "name": the comparator changed since the training'], $this->checks()['Linkage "person" weights']);

        $this->store->save($this->trained('tenants', 'string:a'));
        self::assertSame([CheckStatus::Warning, '1 tenant(s) with rows have no trained weights: their lookups are refused'], $this->checks('lkw_tenants')['Linkage "tenants" weights']);
        $this->store->save($this->trained('tenants', 'string:b'));
        $this->connection->execute(sprintf("UPDATE %s SET rows_at_train = 1100 WHERE profile = 'tenants'", $this->names->linkageWeights()));
        self::assertSame([CheckStatus::Warning, 'the row count drifted more than 25 % since the training (1 of 2 tenants): 1100 rows at training, 100 now'], $this->checks('lkw_tenants')['Linkage "tenants" weights']);
        $this->connection->execute(sprintf("UPDATE %s SET rows_at_train = CASE WHEN tenant = 'string:a' THEN 1100 ELSE 100 END WHERE profile = 'tenants'", $this->names->linkageWeights()));
        self::assertSame([CheckStatus::Ok, '2 tenants trained; 0 frequent value(s) stored (training.frequent_values)'], $this->checks('lkw_tenants')['Linkage "tenants" weights']);

        // an index definition the profile no longer fits (its tax_id filter gone)
        $changed = IndexDefinition::builder('lkw_people')->fromQuery('SELECT id, name, birth_date FROM fz_lkw_person')->field('name', 'A', fuzzy: true)->filter('birth_date', 'date')->language('simple')->sync('manual')->build();
        $checks = $this->checks(definition: $changed);
        self::assertSame(CheckStatus::Error, $checks['Linkage "person" profile'][0]);
        self::assertArrayNotHasKey('Linkage "person" weights', $checks);

        $this->connection->execute(sprintf('DROP TABLE %s', $this->names->linkageWeights()));
        self::assertSame([CheckStatus::Error, 'the weights table is missing'], $this->checks()['Linkage "person" weights']);
    }

    public function testTheDoctorWarnsAboutALargeIndexWithoutATrigramIndex(): void
    {
        $registry = new ProfileRegistry($this->fuzzphony->registry());
        $registry->register(ProfileLoader::fromArray('plain', ['trigram_index' => false] + self::PERSON), 'test');
        $registry->register(ProfileLoader::fromArray('trigram', ['trigram_index' => true] + self::PERSON), 'test');
        $index = $this->fuzzphony->definition('lkw_people');
        $names = static function (LinkageDoctor $d) use ($index): array {
            $found = [];
            foreach ($d->checks($index) as $check) {
                if (str_ends_with($check->name, 'trigram index')) {
                    $found[$check->name] = $check;
                }
            }

            return $found;
        };
        // far below the default limit (250 000 rows): silent
        self::assertSame([], $names(new LinkageDoctor($this->fuzzphony, $registry, $this->connection, $this->names)));
        $rows = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s', $this->names->sidecar($index))));
        // exactly at the limit: silent; one row over: only the profile that switched the trigram index off warns
        self::assertSame([], $names(new LinkageDoctor($this->fuzzphony, $registry, $this->connection, $this->names, trigramRows: $rows)));
        $found = $names(new LinkageDoctor($this->fuzzphony, $registry, $this->connection, $this->names, trigramRows: $rows - 1));
        self::assertSame(['Linkage "plain" trigram index'], array_keys($found));
        self::assertSame(CheckStatus::Warning, $found['Linkage "plain" trigram index']->status);
        self::assertStringContainsString('trigram_index: true', (string) $found['Linkage "plain" trigram index']->fix);
    }

    public function testTheDoctorCommandAppendsTheLinkageChecks(): void
    {
        $doctor = new LinkageDoctor($this->fuzzphony, $this->profiles, $this->connection, $this->names);
        $tester = new CommandTester(new DoctorCommand($this->fuzzphony, linkage: $doctor));
        $tester->execute(['index' => 'lkw_people']);
        self::assertStringContainsString('Linkage "person" weights', $tester->getDisplay());
        self::assertStringContainsString('Fix for "Linkage "person" weights": run bin/console fuzzphony:linkage:train person', $tester->getDisplay());

        $plain = new CommandTester(new DoctorCommand($this->fuzzphony));
        $plain->execute(['index' => 'lkw_people']);
        self::assertStringNotContainsString('Linkage', $plain->getDisplay());
        self::assertSame([], new LinkageDoctor($this->fuzzphony, new ProfileRegistry($this->fuzzphony->registry()), $this->connection, $this->names)->checks($this->fuzzphony->definition('lkw_people')));
        self::assertInstanceOf(Check::class, Check::ok('x', 'y'));
    }

    public function testTheSchemaCommandCreatesTheWeightsTableOnlyWithLinkage(): void
    {
        $this->connection->execute(sprintf('DROP TABLE %s', $this->names->linkageWeights()));
        $plain = new CommandTester(new SchemaCommand($this->fuzzphony, $this->connection));
        $plain->execute([]);
        self::assertStringNotContainsString('linkage_weights', $plain->getDisplay());

        $with = new CommandTester(new SchemaCommand($this->fuzzphony, $this->connection, new Grants($this->names, false, true), WeightsStore::schema($this->names)));
        $with->execute([]);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "public"."fuzzphony_linkage_weights"', $with->getDisplay());
        $with->execute(['--apply' => true]);
        self::assertTrue($this->store->exists());
        $with->execute(['--drop' => true]);
        self::assertStringNotContainsString('linkage_weights', $with->getDisplay(), 'a drop of index objects keeps the trained weights');

        $with->execute(['--dump-grants' => true, '--role' => 'search']);
        self::assertStringContainsString('GRANT SELECT ON TABLE "public"."fuzzphony_linkage_weights" TO "fuzzphony_search";', $with->getDisplay());
        $with->execute(['--dump-grants' => true, '--role' => 'admin']);
        self::assertStringContainsString('-- ALTER TABLE "public"."fuzzphony_linkage_weights" OWNER TO "fuzzphony_admin";', $with->getDisplay());
        $plain->execute(['--dump-grants' => true]);
        self::assertStringNotContainsString('linkage_weights', $plain->getDisplay());
    }
    public function testTheActiveWeightsSkipInactiveVersionsShowTheFallbacksAndAreNullWithoutTheTable(): void
    {
        $linker = new \Fuzzphony\RecordLinkage\Linker($this->fuzzphony, $this->profiles);
        $this->store->save($this->trained(fallbacks: ["name" => "the best level does not favour matches"]));
        $this->store->save($this->trained(lambda: 0.2, fallbacks: ["name" => "no level favours matches"]));
        $this->store->save($this->trained(lambda: 0.3), false);
        $weights = $this->weightsOf($linker);

        self::assertNotNull($weights);
        self::assertSame(2, $weights->version, "the active one, not the newest or the oldest");
        self::assertSame(["name" => "no level favours matches"], $weights->fallbacks);

        $this->connection->execute(sprintf("DROP TABLE %s", $this->names->linkageWeights()));
        self::assertNull($linker->activeWeights("person"), "a missing table is no weights, not an error");
    }
}
