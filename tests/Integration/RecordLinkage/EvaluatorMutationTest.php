<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Evaluate\EvaluationReport;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;

/** The evaluator's counters and error lists on a handful of people whose pairs are obviously the same, obviously different or in between. */
final class EvaluatorMutationTest extends TestCase
{
    private static Connection $connection;
    private static Fuzzphony $fuzzphony;
    private static Linker $linker;
    /** @var list<string> */
    private static array $files = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$connection = PostgresTestCase::connect();
        self::$connection->execute('DROP TABLE IF EXISTS fz_evm_person CASCADE');
        self::$connection->execute('CREATE TABLE fz_evm_person (id integer PRIMARY KEY, name text NOT NULL, birth_date date NOT NULL)');
        foreach ([
            [1, 'Kovács János', '1975-03-12'], [2, 'Kovacs Janos', '1975-03-12'], [3, 'Nagy Éva', '1980-05-06'], [4, 'Nagy Eva', '1980-05-06'],
            [5, 'Szabó Péter', '1990-01-01'], [6, 'Kovács János', '1990-07-07'], [7, 'Kovács János', '1975-03-12'],
        ] as $row) {
            self::$connection->execute('INSERT INTO fz_evm_person VALUES (:a, :b, CAST(:c AS date))', ['a' => $row[0], 'b' => $row[1], 'c' => $row[2]]);
        }
        $index = IndexDefinition::builder('evm_people')->fromTable('fz_evm_person')
            ->field('name', 'A', fuzzy: true)->filter('birth_date', 'date')->language('simple')->sync('manual')->build();
        self::$fuzzphony = new Fuzzphony(new PostgresEngine(self::$connection), new IndexRegistry([$index]));
        self::$fuzzphony->schema()->apply(self::$connection);
        self::$fuzzphony->reindex('evm_people');
        $profiles = new ProfileRegistry(self::$fuzzphony->registry());
        $profile = ProfileLoader::fromArray('evm', [
            'index' => 'evm_people', 'locales' => ['hu'], 'compare' => ['name' => 'person_name', 'birth_date' => 'date'],
            'block' => ['name'], 'thresholds' => ['match' => 0.95, 'review' => 0.5],
        ]);
        $profiles->register($profile, 'test');
        $weights = new InMemoryWeights();
        $weights->set('evm', null, new Weights(3, Model::fromPriors(ComparatorFactory::build($profile, PackLoader::load($profile->locales)), 0.2)));
        self::$linker = new Linker(self::$fuzzphony, $profiles, $weights);
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::$connection->execute('DROP TABLE IF EXISTS fz_evm_person CASCADE');
        foreach (self::$fuzzphony->engine()->dropSchema(self::$fuzzphony->definition('evm_people'))->statements as $statement) {
            self::$connection->execute($statement->sql);
        }
        foreach (self::$files as $file) {
            @unlink($file);
        }
    }

    /** @param list<string> $lines */
    private static function evaluate(array $lines, string $header = 'key_a,key_b,label', int $errors = 5): EvaluationReport
    {
        $path = tempnam(sys_get_temp_dir(), 'fzevm');
        self::assertIsString($path);
        file_put_contents($path, $header . "\n" . implode("\n", $lines) . "\n");
        self::$files[] = $path;

        return self::$linker->profile('evm')->asSystem()->evaluate($path, errors: $errors);
    }

    public function testEveryLabelledPairIsCountedByItsLabelAndWhatBecameOfIt(): void
    {
        $report = self::evaluate([
            '1,2,same', '3,4,same', '1,5,same',
            '1,6,different', '1,7,different', '5,6,different',
            '1,1,same', '2,2,different', '1,999,same', '1,998,different',
            'nonsense', '1,2,maybe', '1,x y,same',
        ]);

        self::assertSame([
            'lines' => 13, 'labelled_same' => 5, 'labelled_different' => 5, 'scored' => 6, 'scored_same' => 3, 'scored_different' => 3,
            'skipped' => ['malformed' => 3, 'same_key' => 2, 'unavailable' => 2, 'tenant_mismatch' => 0],
        ], $report->counts);
        self::assertSame([12, 13, 14], $report->malformedLines);
        self::assertGreaterThanOrEqual(0.0, $report->tookMs);
        self::assertLessThan(60_000.0, $report->tookMs, 'milliseconds, not nanoseconds');
    }

    public function testAFalsePositiveIsADifferentPairTheThresholdsCallAMatchAndAFalseNegativeASameOneTheyCallNoMatch(): void
    {
        $report = self::evaluate(['1,2,same', '3,4,same', '1,7,different', '1,5,same', '1,6,different', '5,6,different']);

        $positives = array_map(static fn(array $e): array => [$e['a'], $e['b']], $report->falsePositives);
        sort($positives);
        self::assertSame([['1', '6'], ['1', '7']], $positives);
        self::assertSame([['1', '5']], array_map(static fn(array $e): array => [$e['a'], $e['b']], $report->falseNegatives));
    }

    public function testThePairsOfAnotherTenantAreSkippedAndCountedWithTheirLabel(): void
    {
        $report = self::evaluate(['1,2,same,other', '1,6,different,other', '3,4,same,'], 'key_a,key_b,label,tenant');

        self::assertSame(
            ['lines' => 3, 'labelled_same' => 2, 'labelled_different' => 1, 'scored' => 1, 'scored_same' => 1, 'scored_different' => 0, 'skipped' => ['malformed' => 0, 'same_key' => 0, 'unavailable' => 0, 'tenant_mismatch' => 2]],
            $report->counts,
        );
    }

    public function testNoErrorsAreKeptByDefault(): void
    {
        $report = self::$linker->profile('evm')->asSystem()->evaluate(self::pairsFile(['1,7,different', '1,5,same']));

        self::assertSame([], $report->falsePositives);
        self::assertSame([], $report->falseNegatives);
        self::assertSame(2, $report->scored());
    }

    /** @param list<string> $lines */
    private static function pairsFile(array $lines): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fzevm');
        self::assertIsString($path);
        file_put_contents($path, "key_a,key_b,label\n" . implode("\n", $lines) . "\n");
        self::$files[] = $path;

        return $path;
    }
}
