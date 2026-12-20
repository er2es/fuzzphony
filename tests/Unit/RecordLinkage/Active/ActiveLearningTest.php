<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage\Active;

use Fuzzphony\RecordLinkage\Active\Advisor;
use Fuzzphony\RecordLinkage\Active\Label;
use Fuzzphony\RecordLinkage\Active\NextLabel;
use Fuzzphony\RecordLinkage\Active\NextLabels;
use Fuzzphony\RecordLinkage\Active\Posterior;
use Fuzzphony\RecordLinkage\Active\Refit;
use Fuzzphony\RecordLinkage\Active\Wilson;
use Fuzzphony\RecordLinkage\Scoring\MatchThresholds;
use Fuzzphony\RecordLinkage\Scoring\Model;
use PHPUnit\Framework\TestCase;

final class ActiveLearningTest extends TestCase
{
    /** @var array<string, list<string>> */
    private const array NAMES = ['name' => ['exact', 'close', 'other', 'missing'], 'place' => ['exact', 'other', 'missing']];

    private static function model(): Model
    {
        return new Model(0.05, [
            'name' => ['exact' => [0.8, 0.001], 'close' => [0.15, 0.01], 'other' => [0.05, 0.989]],
            'place' => ['exact' => [0.9, 0.1], 'other' => [0.1, 0.9]],
        ]);
    }

    /** @return list<Label> */
    private static function labels(int $same, int $different): array
    {
        $labels = [];
        for ($i = 1; $i <= $same; ++$i) {
            $labels[] = new Label($i, [$i % 5 === 0 ? 1 : 0, $i % 7 === 0 ? 1 : 0], true, 1);
        }
        for ($i = 1; $i <= $different; ++$i) {
            $labels[] = new Label(1000 + $i, [$i % 3 === 0 ? 0 : 2, $i % 2], false, 1);
        }

        return $labels;
    }

    public function testWilsonIsHonestWithSmallSamples(): void
    {
        self::assertSame([0.0, 1.0], Wilson::interval(0, 0));
        [$low] = Wilson::interval(10, 10);
        self::assertGreaterThan(0.69, $low);
        self::assertLessThan(0.75, $low); // 10 of 10 is no proof of 99 %
        [$low100] = Wilson::interval(100, 100);
        self::assertGreaterThan(0.96, $low100);
    }

    public function testPosteriorFromStoredLevels(): void
    {
        $model = self::model();
        $best = Posterior::probability($model, self::NAMES, [0, 0]);
        $worst = Posterior::probability($model, self::NAMES, [2, 1]);
        self::assertNotNull($best);
        self::assertNotNull($worst);
        self::assertGreaterThan(0.99, $best);
        self::assertLessThan(0.01, $worst);
        self::assertEqualsWithDelta(0.05, Posterior::probability($model, self::NAMES, [3, 2]) ?? 0.0, 1e-9, 'all missing = the prior');
        self::assertNull(Posterior::probability($model, self::NAMES, [0]), 'wrong length');
        self::assertNull(Posterior::probability($model, self::NAMES, [9, 0]), 'unknown code');
    }

    public function testRefitMovesTowardsTheLabelsAndKeepsLambdaAndFreq(): void
    {
        $base = new Model(0.05, self::model()->params, ['name' => ['smith' => 3.0]]);
        $fit = Refit::fit($base, self::NAMES, self::labels(60, 60), 50);
        self::assertSame(0.05, $fit->lambda);
        self::assertSame(['name' => ['smith' => 3.0]], $fit->freq);
        // the same labels show "close" in ~20 % of the same pairs against a prior m of 0.15: m(close) moves up, towards 12/60
        self::assertGreaterThan(0.15, $fit->params['name']['close'][0]);
        self::assertLessThan(0.2, $fit->params['name']['close'][0]);
        // a strong prior keeps it near the start, a weak one follows the labels
        $weak = Refit::fit($base, self::NAMES, self::labels(60, 60), 1);
        self::assertGreaterThan($fit->params['name']['close'][0], $weak->params['name']['close'][0]);
        foreach ($fit->params as $levels) {
            self::assertEqualsWithDelta(1.0, array_sum(array_column($levels, 0)), 1e-9);
            self::assertEqualsWithDelta(1.0, array_sum(array_column($levels, 1)), 1e-9);
        }
        // no labels at all: the prior comes back unchanged
        $same = Refit::fit($base, self::NAMES, [], 50);
        foreach ($base->params as $field => $levels) {
            foreach ($levels as $level => [$m, $u]) {
                self::assertEqualsWithDelta($m, $same->params[$field][$level][0], 1e-9);
                self::assertEqualsWithDelta($u, $same->params[$field][$level][1], 1e-9);
            }
        }
    }

    public function testSplitIsStableAndRoughlyTheShareAsked(): void
    {
        $labels = self::labels(200, 200);
        [$train, $held] = Refit::split($labels, 0.3);
        self::assertSame(400, count($train) + count($held));
        self::assertGreaterThan(90, count($held));
        self::assertLessThan(150, count($held));
        self::assertEquals(Refit::split($labels, 0.3), [$train, $held]);
    }

    public function testEvaluateCountsAndSkipsUnusablePatterns(): void
    {
        $labels = [...self::labels(5, 5), new Label(99, [0], true, 1)];
        $report = Refit::evaluate(self::model(), self::NAMES, $labels, new MatchThresholds(0.9, 0.5));
        self::assertSame(10, $report['n']);
        self::assertIsFloat($report['log_loss']);
        self::assertSame(0.9, $report['match']['threshold']);
        self::assertNull(Refit::evaluate(self::model(), self::NAMES, [], new MatchThresholds(0.9, 0.5))['log_loss']);
    }

    public function testAdvisorRefusesToAdviseOnFewLabels(): void
    {
        $advice = Advisor::advise(self::model(), self::NAMES, self::labels(10, 10), 0, new MatchThresholds(0.99, 0.5));
        self::assertFalse($advice->enough);
        self::assertSame(['match' => null, 'review' => null], $advice->recommended);
        self::assertStringContainsString('Not enough labels', implode(' ', $advice->notes));
        self::assertSame(10, $advice->labels['same']);
        self::assertNotSame([], $advice->sweep, 'the numbers are still shown');
    }

    public function testAdvisorRecommendsThresholdsWithEvidence(): void
    {
        // many clear same pairs (exact+exact) and clear different pairs; a handful in between
        $labels = [];
        for ($i = 1; $i <= 80; ++$i) {
            $labels[] = new Label($i, [0, 0], true, 1);
            $labels[] = new Label(1000 + $i, [2, 1], false, 1);
        }
        $advice = Advisor::advise(self::model(), self::NAMES, $labels, 2, new MatchThresholds(0.99, 0.5));
        self::assertTrue($advice->enough);
        self::assertSame(2, $advice->labels['unusable']);
        self::assertNotNull($advice->recommended['match']);
        self::assertNotNull($advice->recommended['review']);
        self::assertStringContainsString('the evidence is thin', implode(' ', $advice->notes), '80 clean pairs do not prove 99 %');
        self::assertLessThanOrEqual($advice->recommended['match'], $advice->recommended['review']);
        self::assertSame(80, $advice->atCurrent['match']['tp']);
        self::assertSame(0, $advice->atCurrent['match']['fp']);
        self::assertSame(['match' => 0.99, 'review' => 0.5], $advice->current);
        self::assertArrayHasKey('sweep', $advice->toArray());
        self::assertSame($advice->toArray(), $advice->jsonSerialize());
    }

    public function testAdvisorSaysNoMatchThresholdWhenPrecisionCannotBeShown(): void
    {
        // the "same" and "different" labels share the same pattern: no threshold separates them
        $labels = [];
        for ($i = 1; $i <= 40; ++$i) {
            $labels[] = new Label($i, [0, 0], $i % 2 === 0, 1);
            $labels[] = new Label(1000 + $i, [0, 0], $i % 2 === 1, 1);
        }
        $advice = Advisor::advise(self::model(), self::NAMES, $labels, 0, new MatchThresholds(0.99, 0.5));
        self::assertTrue($advice->enough);
        self::assertNull($advice->recommended['match']);
        self::assertStringContainsString('no match threshold is recommended', implode(' ', $advice->notes));
    }

    public function testNextLabelsPicksTheMostUncertainAndSpreadsPatterns(): void
    {
        $c = static fn(string $a, string $b, float $p, string $levels): array => ['a' => $a, 'b' => $b, 'p' => $p, 'levels' => $levels, 'version' => 1];
        $candidates = [
            $c('1', '2', 0.9901, '{0,0}'), $c('3', '4', 0.9902, '{0,0}'), $c('5', '6', 0.9903, '{0,0}'),
            $c('7', '8', 0.70, '{1,0}'), $c('9', '10', 0.3, '{2,1}'), $c('11', '12', 0.0001, '{2,1}'),
        ];
        $picked = NextLabels::select($candidates, 3, 0.99, 0.5);
        self::assertCount(3, $picked);
        self::assertSame('1', $picked[0]['a'], 'the closest to a threshold first');
        self::assertSame(NextLabel::NEAR_MATCH, $picked[0]['reason']);
        $patterns = array_column($picked, 'levels');
        self::assertCount(3, array_unique($patterns), 'three different level patterns, not three look-alikes');
        self::assertSame(NextLabel::INSIDE_BAND, $picked[array_search('{1,0}', $patterns, true)]['reason']);
        self::assertSame(NextLabel::NEAR_REVIEW, $picked[array_search('{2,1}', $patterns, true)]['reason']);
    }

    public function testNextLabelsUsesARowAtMostTwiceAndNeverMoreThanAsked(): void
    {
        $c = static fn(string $a, string $b, float $p): array => ['a' => $a, 'b' => $b, 'p' => $p, 'levels' => '{0,0}', 'version' => null];
        $candidates = [$c('1', '2', 0.99), $c('1', '3', 0.99), $c('1', '4', 0.99), $c('5', '6', 0.9)];
        $picked = NextLabels::select($candidates, 10, 0.99, 0.5);
        self::assertCount(3, $picked, 'row 1 is used twice, the third pair with it is skipped');
        self::assertSame([], NextLabels::select([], 5, 0.99, 0.5));
        self::assertEqualsWithDelta(0.0, NextLabels::distance(0.99, 0.99, 0.5), 1e-9);
        self::assertSame(12.0, NextLabels::logit(1.0));
    }
    public function testNextLabelsStopsWhenOnlyPairsOfUsedUpRowsAreLeft(): void
    {
        $c = static fn(string $a, string $b): array => ['a' => $a, 'b' => $b, 'p' => 0.99, 'levels' => '{0,0}', 'version' => null];

        $picked = NextLabels::select([$c('1', '2'), $c('1', '3'), $c('1', '4')], 10, 0.99, 0.5);

        self::assertSame([['1', '2'], ['1', '3']], array_map(static fn(array $p): array => [$p['a'], $p['b']], $picked));
    }

    public function testALevelTheModelHasNoParametersForIsNoPatternAndIsLeftOutOfTheCounts(): void
    {
        $names = ["name" => ["exact", "weird"], "place" => ["exact", "other", "missing"]];
        self::assertNull(Posterior::probability(self::model(), $names, [1, 0]), "the level \"weird\" is not in the model");

        $base = self::model();
        $fit = Refit::fit($base, $names, [new Label(1, [1, 0], true, 1), new Label(2, [9, 0], false, 1)], 50);
        self::assertEqualsWithDelta($base->params["name"]["exact"][0], $fit->params["name"]["exact"][0], 1e-9, "no label counted for the name field: the prior stays");
        self::assertNotSame($base->params["place"]["exact"], $fit->params["place"]["exact"], "the place level of the labels moved");
    }

    public function testAdviceCountsUnusableLabelsAndSaysWhenNoThresholdKeepsTheSamePairs(): void
    {
        $labels = [];
        for ($i = 1; $i <= 30; ++$i) {
            $labels[] = new Label($i, $i <= 6 ? [2, 1] : [0, 0], true, 1);
            $labels[] = new Label(100 + $i, [2, 1], false, 1);
        }
        $labels[] = new Label(999, [9, 9], false, 1);
        $advice = Advisor::advise(self::model(), self::NAMES, $labels, 0, new MatchThresholds(0.99, 0.5), 0.99, 0.95, 5);

        self::assertSame(1, $advice->labels["unusable"], "the undecodable label");
        self::assertSame(60, $advice->labels["used"]);
        self::assertNull($advice->recommended["review"]);
        self::assertContains("No threshold keeps 95% of the labelled same pairs: no review threshold is recommended.", $advice->notes);
    }
}
