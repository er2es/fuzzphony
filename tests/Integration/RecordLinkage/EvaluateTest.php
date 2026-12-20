<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageEvaluateCommand;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Observability\NullMetricsCollector;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Search\Access;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Search\SearchGate;
use Fuzzphony\Core\Search\SearchGuard;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * fuzzphony:linkage:evaluate on the generator's people (tools/linkage/generate.sql, 6 000 rows, seed 42), with the comparators' priors as
 * weights. `entity_id` (the truth) is read only here, to build the labelled pairs.
 */
final class EvaluateTest extends TestCase
{
    private const array PERSON = [
        'index' => 'lkev_people', 'locales' => ['hu', 'en'],
        'compare' => [
            'name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'], 'mother_name' => 'person_name',
            'birth_date' => 'date', 'birth_place' => 'place', 'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id'],
        ],
        'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
        'thresholds' => ['match' => 0.95, 'review' => 0.5],
    ];
    private const string SOURCE = "SELECT id, locale, name, birth_name, mother_name, birth_place, birth_date, regexp_replace(coalesce(tax_id, ''), '[^0-9]', '', 'g') AS tax_id, entity_id::text AS secret FROM lk_person";

    /** @var list<string>|null the index fields the guard lets the viewer see (null = every one) */
    public static ?array $access = null;
    private static Connection $connection;
    private static InMemoryWeights $weights;
    private static ProfileRegistry $profiles;
    private static Fuzzphony $fuzzphony;
    /** @var list<string> */
    private static array $files = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$connection = PostgresTestCase::connect();
        LinkageGenerator::run(self::$connection, 6000, 42);
        self::$connection->execute('DROP TABLE IF EXISTS fz_lkev_comp CASCADE');
        self::$connection->execute('CREATE TABLE fz_lkev_comp (org text NOT NULL, num integer NOT NULL, name text, birth_date date, PRIMARY KEY (org, num))');
        foreach ([['ACME', 1, 'Kovács János', '1975-03-12'], ['ACME', 2, 'Kovacs Janos', '1975-03-12'], ['A|B', 1, 'Nagy Éva', '1980-05-06'], ['A|B', 2, 'Nagy Eva', '1980-05-06'], ['ACME', 3, 'Szabó István', '1990-01-01']] as $row) {
            self::$connection->execute('INSERT INTO fz_lkev_comp VALUES (:a, :b, :c, CAST(:d AS date))', ['a' => $row[0], 'b' => $row[1], 'c' => $row[2], 'd' => $row[3]]);
        }
        $people = static function (string $name, bool $tenant = false): IndexDefinition {
            $b = IndexDefinition::builder($name)->fromQuery(self::SOURCE)
                ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('mother_name', 'C', fuzzy: true)->field('birth_place', 'C', fuzzy: true)
                ->field('secret', 'D', fuzzy: true)
                ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('locale', 'string');

            return ($tenant ? $b->tenant('locale') : $b)->language('simple')->sync('manual')->build();
        };
        $composite = IndexDefinition::builder('lkev_comp')->fromTable('fz_lkev_comp', ['org', 'num'])->idType(['org' => 'string', 'num' => 'int'])
            ->field('name', 'A', fuzzy: true)->filter('birth_date', 'date')->language('simple')->sync('manual')->build();
        $indexes = [$people('lkev_people'), $people('lkev_tenants', true), $composite];
        $guard = new class implements SearchGuard {
            #[\Override]
            public function check(IndexDefinition $index, Actor $actor, bool $charge = true): Access
            {
                return EvaluateTest::$access === null ? Access::all() : Access::only(EvaluateTest::$access);
            }
        };
        self::$fuzzphony = new Fuzzphony(new PostgresEngine(self::$connection), new IndexRegistry($indexes), new SearchGate(new NullMetricsCollector(), null, guards: [$guard]));
        self::$fuzzphony->schema()->apply(self::$connection);
        foreach ($indexes as $index) {
            self::$fuzzphony->reindex($index->name);
        }
        self::$profiles = new ProfileRegistry(self::$fuzzphony->registry());
        self::$profiles->register(ProfileLoader::fromArray('evp', self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('evp_cap', ['rules' => ['everything' => ['all' => ['name' => 'present'], 'cap' => 'non_match']]] + self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('evp_floor', ['rules' => ['everything' => ['all' => ['name' => 'present'], 'floor' => 'match']]] + self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('evp_tenant', ['index' => 'lkev_tenants'] + self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('evp_untrained', self::PERSON), 'test');
        self::$profiles->register(ProfileLoader::fromArray('evp_comp', [
            'index' => 'lkev_comp', 'locales' => ['hu'], 'compare' => ['name' => 'person_name', 'birth_date' => 'date'],
            'block' => [['key' => 'birth_date', 'with' => 'name'], 'name'], 'thresholds' => ['match' => 0.9, 'review' => 0.4],
        ]), 'test');
        self::$weights = new InMemoryWeights();
        foreach (['evp', 'evp_comp', 'evp_cap', 'evp_floor'] as $profile) {
            $definition = self::$profiles->get($profile);
            self::$weights->set($profile, null, new Weights(3, Model::fromPriors(ComparatorFactory::build($definition, PackLoader::load($definition->locales)), 0.2)));
        }
        $definition = self::$profiles->get('evp_tenant');
        $model = new Weights(1, Model::fromPriors(ComparatorFactory::build($definition, PackLoader::load($definition->locales)), 0.2));
        self::$weights->set('evp_tenant', 'hu', $model)->set('evp_tenant', 'en', $model);
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::$connection->execute('DROP TABLE IF EXISTS lk_person, lk_company, lk_corruption_rates, lk_h, fz_lkev_comp CASCADE');
        foreach (['lkev_people', 'lkev_tenants', 'lkev_comp'] as $index) {
            foreach (self::$fuzzphony->engine()->dropSchema(self::$fuzzphony->definition($index))->statements as $statement) {
                self::$connection->execute($statement->sql);
            }
        }
        self::$connection->execute('DISCARD TEMP');
        foreach (self::$files as $file) {
            @unlink($file);
        }
    }

    #[\Override]
    protected function setUp(): void
    {
        self::$access = null;
    }

    private static function command(): LinkageEvaluateCommand
    {
        return new LinkageEvaluateCommand(new Linker(self::$fuzzphony, self::$profiles, self::$weights));
    }

    /** @param list<string> $lines */
    private static function csv(array $lines, string $header = 'key_a,key_b,label'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fzev');
        self::assertIsString($path);
        file_put_contents($path, $header . "\n" . implode("\n", $lines) . "\n");
        self::$files[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{int, ReportDoc, string}
     */
    private static function evaluate(string $profile, string $pairs, array $options = []): array
    {
        $tester = new CommandTester(self::command());
        $status = $tester->execute(['profile' => $profile, 'pairs' => $pairs, '--json' => true] + $options);
        $display = $tester->getDisplay();

        return [$status, ReportDoc::decode($display), $display];
    }

    /** the report without its timing: what a rerun must reproduce */
    private static function stable(ReportDoc $report): string
    {
        $raw = $report->raw();
        self::assertIsArray($raw);
        unset($raw['took_ms']);

        return json_encode($raw, \JSON_THROW_ON_ERROR);
    }

    /** @return list<string> labelled pairs from the truth: same entity, and different ones (hard: the same birth date; easy: neighbours) */
    private static function labelled(int $same = 250, int $different = 250): array
    {
        $lines = [];
        $sameRows = self::$connection->fetchAll(sprintf('SELECT a.id AS a, b.id AS b FROM lk_person a JOIN lk_person b ON b.entity_id = a.entity_id AND b.id > a.id ORDER BY md5(a.id::text || b.id::text) LIMIT %d', $same));
        foreach ($sameRows as $row) {
            $lines[] = Coerce::str($row['a']) . ',' . Coerce::str($row['b']) . ',same';
        }
        $hard = self::$connection->fetchAll(sprintf('SELECT a.id AS a, b.id AS b FROM lk_person a JOIN lk_person b ON b.birth_date = a.birth_date AND b.entity_id <> a.entity_id AND b.id > a.id ORDER BY md5(a.id::text || b.id::text) LIMIT %d', intdiv($different, 2)));
        $easy = self::$connection->fetchAll(sprintf('SELECT a.id AS a, b.id AS b FROM lk_person a JOIN lk_person b ON b.id = a.id + 7 AND b.entity_id <> a.entity_id ORDER BY md5(a.id::text) LIMIT %d', $different - intdiv($different, 2)));
        foreach (array_merge($hard, $easy) as $row) {
            $lines[] = Coerce::str($row['a']) . ',' . Coerce::str($row['b']) . ',different';
        }

        return $lines;
    }

    public function testTheReportHasConsistentCountsAndAMonotoneSweep(): void
    {
        $lines = self::labelled();
        $total = count($lines);
        self::assertGreaterThan(400, $total);
        [$status, $report] = self::evaluate('evp', self::csv($lines), ['--errors' => '3']);

        self::assertSame(0, $status);
        self::assertSame($total, $report->int('counts', 'lines'));
        self::assertSame(250, $report->int('counts', 'labelled_same'));
        self::assertSame($total, $report->int('counts', 'scored'));
        self::assertSame(250, $report->int('counts', 'scored_same'));
        self::assertSame(['malformed' => 0, 'same_key' => 0, 'unavailable' => 0, 'tenant_mismatch' => 0], $report->raw('counts', 'skipped'));
        self::assertSame(3, $report->int('weights_version'));

        self::assertSame([0.5, 0.8, 0.9, 0.95, 0.99, 0.999], $report->column('threshold', 'sweep'));
        $previous = null;
        foreach ($report->rows('sweep') as $row) {
            self::assertSame($total, $row->int('tp') + $row->int('fp') + $row->int('fn') + $row->int('tn'));
            self::assertSame(250, $row->int('tp') + $row->int('fn'));
            if ($previous !== null) {
                self::assertLessThanOrEqual($previous->int('tp'), $row->int('tp'));
                self::assertLessThanOrEqual($previous->int('fp'), $row->int('fp'));
            }
            $previous = $row;
        }
        self::assertGreaterThan(0.7, $report->float('sweep', 0, 'precision'), 'the priors separate the truth well, even with hard negatives');
        self::assertGreaterThan(0.5, $report->float('sweep', 0, 'recall'));

        $at = $report->at('at_thresholds');
        self::assertSame($report->int('sweep', 3, 'tp'), $at->int('match', 'tp'), 'the profile match threshold is 0.95');
        self::assertSame($report->int('sweep', 0, 'tp'), $at->int('review', 'tp'), 'the review threshold is 0.5');
        $sameInBand = $at->int('review', 'tp') - $at->int('match', 'tp');
        self::assertSame($sameInBand + $at->int('review', 'fp') - $at->int('match', 'fp'), $at->int('band', 'size'));
        self::assertSame($sameInBand, $at->int('band', 'same'));
        self::assertContains($report->raw('best_f1_threshold'), [0.5, 0.8, 0.9, 0.95, 0.99, 0.999]);
        $f1 = array_map(static fn(mixed $v): float => Coerce::float($v), $report->column('f1', 'sweep'));
        $thresholds = $report->column('threshold', 'sweep');
        self::assertNotSame([], $f1);
        self::assertSame($thresholds[array_search(max([0.0, ...$f1]), $f1, true)], $report->raw('best_f1_threshold'));

        foreach (['false_positives', 'false_negatives'] as $kind) {
            self::assertLessThanOrEqual(3, count($report->rows($kind)));
            foreach ($report->rows($kind) as $error) {
                self::assertSame(['a', 'b', 'probability', 'bits', 'similarity', 'fields'], $error->keys());
                foreach ($error->rows('fields') as $field) {
                    self::assertSame(['name', 'level', 'bits'], $field->keys(), 'a level and its bits, never a value');
                }
            }
        }
        self::assertSame($at->int('match', 'fp') > 0, $report->rows('false_positives') !== []);
    }

    public function testTheReportIsDeterministicAndTheTableIsPrinted(): void
    {
        $pairs = self::csv(self::labelled(80, 80));

        self::assertSame(self::stable(self::evaluate('evp', $pairs, ['--errors' => '5'])[1]), self::stable(self::evaluate('evp', $pairs, ['--errors' => '5'])[1]));

        $tester = new CommandTester(self::command());
        self::assertSame(0, $tester->execute(['profile' => 'evp', 'pairs' => $pairs, '--errors' => '2', '--what-if' => 'match:0.99,review:0.8']));
        $out = $tester->getDisplay();
        foreach (['Threshold sweep', 'At the profile thresholds', 'What if (match 0.99, review 0.8)', 'Review band:', 'precision', 'Best F1 at the threshold'] as $text) {
            self::assertStringContainsString($text, $out);
        }
    }

    public function testACapRuleAndAFloorRuleHoldInTheEvaluationLikeInALookup(): void
    {
        $file = self::csv(self::labelled());
        [, $plain] = self::evaluate('evp', $file);
        [, $capped] = self::evaluate('evp_cap', $file);
        [, $floored] = self::evaluate('evp_floor', $file);

        self::assertGreaterThan(0, $plain->at('at_thresholds')->int('match', 'tp'));
        self::assertSame(0, $capped->at('at_thresholds')->int('review', 'tp'), 'a vetoed pair is a non-match, whatever its evidence');
        self::assertSame(0, $capped->at('at_thresholds')->int('review', 'fp'));
        self::assertSame(250, $floored->at('at_thresholds')->int('match', 'tp'), 'a floored pair is a match');
        self::assertGreaterThan($plain->at('at_thresholds')->int('match', 'fp'), $floored->at('at_thresholds')->int('match', 'fp'));
    }

    public function testEveryPairScoresLikeALookupOfRowAAgainstRowB(): void
    {
        $linker = new Linker(self::$fuzzphony, self::$profiles, self::$weights);
        $expected = [];
        $lines = [];
        $rows = self::$connection->fetchAll('SELECT id, name, mother_name, to_char(birth_date, \'YYYY-MM-DD\') AS birth_date, birth_place, regexp_replace(coalesce(tax_id, \'\'), \'[^0-9]\', \'\', \'g\') AS tax_id FROM lk_person ORDER BY md5(CAST(id AS text)) LIMIT 250');
        foreach ($rows as $row) {
            $probe = array_filter(['name' => $row['name'], 'mother_name' => $row['mother_name'], 'birth_date' => $row['birth_date'], 'birth_place' => $row['birth_place'], 'tax_id' => $row['tax_id']], static fn(mixed $v): bool => is_string($v) && trim($v) !== '');
            foreach ($linker->profile('evp')->asSystem()->unlogged()->includeNonMatches()->limit(6)->match($probe)->candidates as $candidate) {
                $a = Coerce::str($row['id']);
                $b = (string) $candidate->id;
                if ($a !== $b && $candidate->probability >= 1e-5) {
                    $expected[$a . '>' . $b] = $candidate;
                    $lines[] = "{$a},{$b},different";
                }
            }
        }
        self::assertGreaterThan(40, count($expected), 'pairs the lookup finds');

        // every pair is a false positive of a match threshold of 2e-6: it is listed with its score
        [, $report] = self::evaluate('evp', self::csv($lines), ['--errors' => '100', '--what-if' => 'match:0.000002,review:0.000001']);
        self::assertGreaterThan(40, count($report->rows('false_positives')));
        foreach ($report->rows('false_positives') as $error) {
            $candidate = $expected[Coerce::str($error->raw('a')) . '>' . Coerce::str($error->raw('b'))] ?? self::fail('a pair that was not asked for');
            self::assertEqualsWithDelta($candidate->probability, $error->float('probability'), 2e-6);
            self::assertEqualsWithDelta($candidate->weight, $error->float('bits'), 1e-3);
            self::assertEqualsWithDelta($candidate->similarity, $error->float('similarity'), 1e-3);
            self::assertSame(array_map(static fn($f): string => $f->name . '/' . $f->level, $candidate->fields), array_map(static fn(ReportDoc $f): string => Coerce::str($f->raw('name')) . '/' . Coerce::str($f->raw('level')), $error->rows('fields')));
        }
    }

    public function testWhatIfMovesTheBandAndAnInvalidOneIsRefused(): void
    {
        $pairs = self::csv(self::labelled(200, 200));
        [, $base] = self::evaluate('evp', $pairs);
        [$status, $hypothetical] = self::evaluate('evp', $pairs, ['--what-if' => 'match:0.9999,review:0.2']);

        self::assertSame(0, $status);
        self::assertTrue($base->isNull('what_if'));
        self::assertSame(['match' => 0.9999, 'review' => 0.2], $hypothetical->raw('what_if', 'thresholds'));
        self::assertGreaterThanOrEqual($base->int('at_thresholds', 'band', 'size'), $hypothetical->int('what_if', 'band', 'size'));
        self::assertSame($base->raw('sweep'), array_values(array_map(static fn(ReportDoc $r): mixed => $r->raw(), array_filter($hypothetical->rows('sweep'), static fn(ReportDoc $r): bool => in_array($r->raw('threshold'), [0.5, 0.8, 0.9, 0.95, 0.99, 0.999], true)))));

        foreach (['review:0.9,match:0.5', 'match:1', 'match:0.9,match:0.95', 'speed:0.5', 'review:0', 'match:abc'] as $bad) {
            self::assertSame(1, self::evaluate('evp', $pairs, ['--what-if' => $bad])[0], $bad);
        }
        [$status, $custom] = self::evaluate('evp', $pairs, ['--thresholds' => '0.3, 0.97']);
        self::assertSame(0, $status);
        self::assertSame([0.3, 0.97], $custom->column('threshold', 'sweep'));
    }

    public function testInvalidInputExitsWithOne(): void
    {
        $pairs = self::csv(['1,2,same']);
        foreach ([['--thresholds' => '0.5,1'], ['--thresholds' => '0'], ['--thresholds' => 'x'], ['--errors' => '101'], ['--errors' => '-1'], ['--errors' => 'many'], ['--tenant' => ''], ['--user' => '']] as $options) {
            self::assertSame(1, self::evaluate('evp', $pairs, $options)[0], json_encode($options, \JSON_THROW_ON_ERROR));
        }
        self::assertSame(1, self::evaluate('nope', $pairs)[0], 'an unknown profile');
        self::assertSame(1, self::evaluate('evp', sys_get_temp_dir() . '/fz-no-such-file.csv')[0], 'a missing file');
        self::assertSame(1, self::evaluate('evp', self::csv(['1,2,same'], 'a,b,c'))[0], 'a missing header');
        self::assertSame(1, self::evaluate('evp_untrained', $pairs)[0], 'no trained weights');
        self::assertSame(1, self::evaluate('evp_tenant', $pairs)[0], 'a tenant-scoped index needs --tenant');
    }

    public function testMalformedLinesForgedKeysAndMissingRowsAreCountedNeverEchoed(): void
    {
        $secret = 'Zsolt-Titok-9';
        $pairs = self::csv(['1,2,same', '3,4,maybe', "x{$secret},5,same", '7,8', "9,10,different\r", '1,1,same', '999999999,2,same', '1,999999998,different', '1,2,same', '', '99999999999999999999,3,same']);
        [$status, $report, $display] = self::evaluate('evp', $pairs);

        self::assertSame(0, $status);
        self::assertSame(['malformed' => 4, 'same_key' => 1, 'unavailable' => 2, 'tenant_mismatch' => 0], $report->raw('counts', 'skipped'));
        self::assertSame([3, 4, 5, 12], $report->raw('malformed_lines'));
        self::assertSame(3, $report->int('counts', 'scored'), 'the pairs 1-2 (twice) and 9-10');
        self::assertStringNotContainsString($secret, $display);
        self::assertStringNotContainsString('999999999', $display);

        $tester = new CommandTester(self::command());
        $tester->execute(['profile' => 'evp', 'pairs' => $pairs]);
        self::assertStringContainsString('Malformed line(s): 3, 4, 5, 12', $tester->getDisplay());
        self::assertStringNotContainsString($secret, $tester->getDisplay());
    }

    public function testALargeFileIsStreamedInBatches(): void
    {
        $lines = [];
        $base = self::labelled(100, 100);
        for ($i = 0; $i < 60; ++$i) {
            array_push($lines, ...$base);
        }
        [$status, $report] = self::evaluate('evp', self::csv($lines));

        self::assertSame(0, $status);
        self::assertSame(12000, $report->int('counts', 'scored'));
        self::assertSame(6000, $report->int('counts', 'scored_same'));
        self::assertSame(0, $report->int('sweep', 0, 'tp') % 60, 'the same 200 pairs 60 times: every count is a multiple of 60');
    }

    public function testATenantReadsOnlyItsOwnRowsAndSkipsTheRestWithoutSayingWhich(): void
    {
        $hu = self::someIds('hu', 6);
        $en = self::someIds('en', 6);
        self::assertCount(6, $hu);
        self::assertCount(6, $en);
        $pairs = self::csv([
            "{$hu[0]},{$hu[1]},different", "{$hu[2]},{$hu[3]},different", // both in hu
            "{$hu[4]},{$en[0]},different", "{$en[1]},{$hu[5]},same", "{$en[2]},{$en[3]},different", // one or both in en: unavailable to hu
            "{$hu[0]},{$hu[1]},different,en", "{$hu[0]},{$hu[2]},different,hu", "{$hu[0]},{$hu[3]},different,", // a tenant column: en is another tenant
        ], 'key_a,key_b,label,tenant');
        [$status, $report] = self::evaluate('evp_tenant', $pairs, ['--tenant' => 'hu', '--user' => 'u1']);

        self::assertSame(0, $status);
        self::assertSame(['malformed' => 0, 'same_key' => 0, 'unavailable' => 3, 'tenant_mismatch' => 1], $report->raw('counts', 'skipped'));
        self::assertSame(4, $report->int('counts', 'scored'));

        [$status, $other] = self::evaluate('evp_tenant', $pairs, ['--tenant' => 'en']);
        self::assertSame(0, $status);
        self::assertSame(['malformed' => 0, 'same_key' => 0, 'unavailable' => 6, 'tenant_mismatch' => 1], $other->raw('counts', 'skipped'));
        self::assertSame(1, $other->int('counts', 'scored'), 'only the pair of two en rows');
    }

    /** @return list<int> */
    private static function someIds(string $locale, int $n): array
    {
        return array_map(static fn(array $r): int => Coerce::int($r['id']), self::$connection->fetchAll(sprintf('SELECT id FROM lk_person WHERE locale = :l ORDER BY md5(id::text) LIMIT %d', $n), ['l' => $locale]));
    }

    public function testARestrictedViewerGetsTheSameAsLongAsEveryComparedFieldIsVisible(): void
    {
        $pairs = self::csv(self::labelled(60, 60));
        [, $open] = self::evaluate('evp', $pairs, ['--user' => 'u1', '--errors' => '4']);

        self::$access = ['name', 'birth_name', 'mother_name', 'birth_place']; // the truth field `secret` is hidden, it is not compared
        [$status, $restricted] = self::evaluate('evp', $pairs, ['--user' => 'u1', '--errors' => '4']);
        self::assertSame(0, $status);
        self::assertSame(self::stable($open), self::stable($restricted), 'a hidden field that is not compared changes nothing');

        self::$access = ['name', 'birth_name', 'mother_name']; // a compared field (birth_place) is hidden
        [$status, $none, $display] = self::evaluate('evp', $pairs, ['--user' => 'u1']);
        self::assertSame(1, $status);
        self::assertSame([], $none->keys());
        self::assertStringContainsString('may not see', $display);
        self::assertStringNotContainsString('birth_place', $display);
    }

    public function testACompositeKeyIsGivenInItsCanonicalEncodedForm(): void
    {
        $pairs = self::csv(['ACME|1,ACME|2,same', 'A%7CB|1,A%7CB|2,same', 'ACME|1,ACME|3,different', 'ACME|1,A%7CB|2,different', 'ACME|1,ACME|99,same', 'ACME,1,same', 'ACME|1|2,ACME|2,same', 'ACME|x,ACME|2,same']);
        [$status, $report] = self::evaluate('evp_comp', $pairs, ['--thresholds' => '0.5,0.9', '--errors' => '5']);

        self::assertSame(0, $status);
        self::assertSame(['malformed' => 3, 'same_key' => 0, 'unavailable' => 1, 'tenant_mismatch' => 0], $report->raw('counts', 'skipped'));
        self::assertSame([7, 8, 9], $report->raw('malformed_lines'));
        self::assertSame(4, $report->int('counts', 'scored'));
        self::assertSame(2, $report->int('sweep', 0, 'tp'), 'the two same pairs are found');
    }

    public function testCompletionSuggestsTheProfiles(): void
    {
        $completion = new CommandCompletionTester(self::command());

        self::assertContains('evp', $completion->complete(['']));
    }
    public function testMoreThanSixtyThresholdsAreRefusedBeforeAnythingIsRead(): void
    {
        $tester = new CommandTester(self::command());

        self::assertSame(1, $tester->execute(["profile" => "evp", "pairs" => "/no/such/pairs.csv", "--thresholds" => implode(",", array_fill(0, 61, "0.5"))]));
        self::assertStringContainsString("Give between 1 and 60 thresholds.", $tester->getDisplay());
    }
}
