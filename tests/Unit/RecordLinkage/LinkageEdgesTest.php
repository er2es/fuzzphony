<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\RecordLinkage\Compare\PersonNameComparator;
use Fuzzphony\RecordLinkage\Dedupe\DedupeOptions;
use Fuzzphony\RecordLinkage\Dedupe\DedupeProfiles;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Definition\Comparator;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\Incremental;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Definition\Rule;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Privacy\LinkagePrivacy;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\Tests\Unit\UnusedEngine;
use PHPUnit\Framework\TestCase;

/** The refusals and the empty answers of the record-linkage layer that need no database. */
final class LinkageEdgesTest extends TestCase
{
    public function testTheDedupeOptionsRefuseABatchOfZeroAndANegativeWorkerTimeout(): void
    {
        foreach ([
            ['batch' => 0, 'dedupe: the batch size must be at least 1.'],
            ['workerTimeout' => -1, 'dedupe: the worker timeout must be 0 (no limit) or a number of seconds.'],
        ] as $case) {
            $message = array_pop($case);
            try {
                new DedupeOptions(...$case);
                self::fail('expected a refusal: ' . $message);
            } catch (InvalidQuery $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
        self::assertSame(1, new DedupeOptions(batch: 1)->batch);
        self::assertSame(0, new DedupeOptions(workerTimeout: 0)->workerTimeout);
    }

    public function testTheProfilesWithDedupeListThemselvesByNameOrWithTheirIndex(): void
    {
        $indexes = new IndexRegistry([IndexDefinition::builder('people')->fromTable('person')->field('name', 'A', fuzzy: true)->build()]);
        $profiles = new ProfileRegistry($indexes);
        $base = ['index' => 'people', 'locales' => ['en'], 'compare' => ['name' => 'person_name'], 'block' => ['name'], 'thresholds' => ['match' => 0.95, 'review' => 0.5]];
        $profiles->register(ProfileLoader::fromArray('plain', $base), 'test');
        $profiles->register(ProfileLoader::fromArray('batch', ['dedupe' => true] + $base), 'test');
        $profiles->register(ProfileLoader::fromArray('inc', ['dedupe' => ['incremental' => true]] + $base), 'test');
        $profiles->register(ProfileLoader::fromArray('gold', ['dedupe' => ['golden' => true]] + $base), 'test');

        self::assertSame(['batch', 'inc', 'gold'], iterator_to_array(new DedupeProfiles($profiles), false));
        self::assertSame(['inc'], iterator_to_array(new DedupeProfiles($profiles, incremental: true), false));
        self::assertSame(['gold' => 'people'], iterator_to_array(new DedupeProfiles($profiles, golden: true)));
    }

    public function testAPersonNameWithNothingInItHasNoTerms(): void
    {
        self::assertSame([], new PersonNameComparator(PackLoader::load(['en']))->terms('   '));
    }

    public function testLinkageNeedsThePostgresEngine(): void
    {
        $fuzzphony = new Fuzzphony(new class extends UnusedEngine {}, new IndexRegistry([IndexDefinition::builder('people')->fromTable('person')->field('name', 'A')->build()]));
        $connection = self::createStub(Connection::class);
        $profiles = new ProfileRegistry($fuzzphony->registry());

        foreach ([
            static fn() => new DedupeRun($fuzzphony, $connection, $profiles, new InMemoryWeights()),
            static fn() => new LinkagePrivacy($fuzzphony, $connection, $profiles),
            static fn() => new \Fuzzphony\RecordLinkage\Incremental\IncrementalRun($fuzzphony, $connection, $profiles, new InMemoryWeights()),
            static fn() => new \Fuzzphony\RecordLinkage\Training\Trainer($fuzzphony, $connection, $profiles),
        ] as $build) {
            try {
                $build();
                self::fail('expected a refusal');
            } catch (InvalidConfiguration $e) {
                self::assertStringStartsWith('Record linkage needs the PostgreSQL engine, got ', $e->getMessage());
            }
        }
    }
    public function testAFoldIsRefusedOnAComparatorThatIsNoTextAndNamedWhenItIsUnknown(): void
    {
        $problems = [];
        $date = Comparator::fromConfig("date", "compare.born", $problems);
        self::assertNotNull($date);
        try {
            $date->foldCjk();
            self::fail("a date has no text to fold");
        } catch (\Fuzzphony\Core\Exception\InvalidDefinition $e) {
            self::assertSame(["foldCjk() is for text comparators, not date."], $e->violations);
        }
        self::assertSame([], $problems);
        $folded = Comparator::string()->foldCjk(true);
        self::assertTrue($folded->cjkFold);
        self::assertTrue($folded->cjkZh);
        self::assertFalse(Comparator::string()->cjkFold);

        self::assertNull(Comparator::fromConfig(["comparator" => "string", "fold" => "kana"], "compare.name", $problems));
        self::assertSame(["compare.name: \"fold\" must be \"cjk\" or \"cjk_zh\" (cjk_zh also folds traditional Han characters to simplified ones)"], $problems);
    }

    public function testAFoldedComparatorIsBuiltFolded(): void
    {
        $base = ["index" => "i", "locales" => ["en"], "block" => ["name"], "compare" => ["name" => ["comparator" => "string", "fold" => "cjk"]]];
        $built = ComparatorFactory::build(ProfileLoader::fromArray("p", $base), PackLoader::load(["en"]));

        self::assertSame("exact", $built["name"]->compare("東京 タワー", "東京タワー")->level);
    }

    public function testTheIncrementalOptionRefusesASliceThatIsNoNumberAndABacklogThatIsNoInteger(): void
    {
        foreach ([["slice" => "fast"], ["max_backlog" => "many"]] as $map) {
            try {
                Incremental::parse($map);
                self::fail("expected a refusal");
            } catch (\Fuzzphony\Core\Exception\InvalidDefinition $e) {
                self::assertSame(["dedupe.incremental: slice must be a number and max_backlog an integer"], $e->violations);
            }
        }
        self::assertSame(2.5, Incremental::parse(["slice" => 2.5])?->slice);
    }

    public function testEveryComparatorKindNamesItsLevelsForTheRules(): void
    {
        self::assertSame(\Fuzzphony\RecordLinkage\Compare\StringComparator::LEVELS, array_values(array_intersect(Rule::outcomes("string"), \Fuzzphony\RecordLinkage\Compare\StringComparator::LEVELS)));
        self::assertSame(\Fuzzphony\RecordLinkage\Compare\ExactComparator::LEVELS, array_values(array_intersect(Rule::outcomes("exact"), \Fuzzphony\RecordLinkage\Compare\ExactComparator::LEVELS)));
        self::assertSame(\Fuzzphony\RecordLinkage\Compare\CompanyNameComparator::LEVELS, array_values(array_intersect(Rule::outcomes("company_name"), \Fuzzphony\RecordLinkage\Compare\CompanyNameComparator::LEVELS)));
        foreach (["company_name", "string", "exact", "person_name", "date", "place", "identifier"] as $type) {
            $outcomes = Rule::outcomes($type);
            self::assertContains("disagree", $outcomes, $type);
            self::assertContains("agree", $outcomes, $type);
        }
    }
    public function testAFrequencyRatioMustBePositive(): void
    {
        foreach ([0.0, -1.0, NAN, INF] as $ratio) {
            try {
                new \Fuzzphony\RecordLinkage\Scoring\Model(0.05, ["name" => ["exact" => [0.9, 0.1]]], ["name" => ["smith" => $ratio]]);
                self::fail("a ratio of " . $ratio . " must be refused");
            } catch (\Fuzzphony\Core\Exception\InvalidDefinition $e) {
                self::assertSame(["field \"name\" term \"smith\": the frequency ratio must be a positive number"], $e->violations);
            }
        }
    }

    public function testTheEvaluationReportKnowsHowManyPairsItScored(): void
    {
        $at = ["match" => [], "review" => [], "band" => ["size" => 0, "same" => 0, "different" => 0]];
        $report = new \Fuzzphony\RecordLinkage\Evaluate\EvaluationReport(
            "p",
            1,
            ["lines" => 5, "labelled_same" => 2, "labelled_different" => 2, "scored" => 4, "scored_same" => 2, "scored_different" => 2, "skipped" => ["malformed" => 1, "same_key" => 0, "unavailable" => 0, "tenant_mismatch" => 0]],
            [],
            ["match" => 0.9, "review" => 0.5],
            $at,
            null,
            null,
            [],
            null,
            [],
            [],
            1.5,
        );

        self::assertSame(4, $report->scored());
    }
    public function testAChangedProfileIsTheFirstReasonToTrainAgain(): void
    {
        $assessment = new \Fuzzphony\RecordLinkage\Weights\Assessment([], ["t"], ["t" => "a comparator was added"], [], []);

        self::assertSame("the profile changed since the training: a comparator was added", $assessment->reason("t"), "before it says the weights are missing");
    }

    public function testARetentionAndAnErasureReportKeepTheirContract(): void
    {
        foreach (['audit_days' => ['auditDays', 0], 'review_days' => ['reviewDays', 36_501]] as $key => [$arg, $value]) {
            try {
                new \Fuzzphony\RecordLinkage\Privacy\Retention(...[$arg => $value]);
                self::fail('a retention of ' . $value . ' days');
            } catch (InvalidConfiguration $e) {
                self::assertSame(sprintf('fuzzphony.linkage.retention.%s must be between 1 and 36500 days, got %d.', $key, $value), $e->getMessage());
            }
        }
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('max_rows must be between 1 and');
        new \Fuzzphony\RecordLinkage\Privacy\Retention(maxRows: 0);
    }

    public function testAnErasureReportSerialisesAsItsArray(): void
    {
        $report = new \Fuzzphony\RecordLinkage\Privacy\ErasureReport('erasure', true, true, 1, 2, 3, 4, 5, 0, false);

        self::assertSame($report->toArray(), $report->jsonSerialize());
        self::assertSame('{"reason":"erasure","listed":true,"changed":true,"pairs":1,"review":2,"decisions":3,"members":4,"audit_redacted":5,"clusters_split":0,"cluster_dissolved":false,"dry_run":false}', json_encode($report));
    }
}
