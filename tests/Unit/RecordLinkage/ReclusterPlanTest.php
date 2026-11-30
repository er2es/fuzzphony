<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\RecordLinkage\Dedupe\ComponentFinder;
use Fuzzphony\RecordLinkage\Dedupe\DecisionFilter;
use Fuzzphony\RecordLinkage\Dedupe\MergeResult;
use Fuzzphony\RecordLinkage\Dedupe\ReclusterPlan;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use PHPUnit\Framework\TestCase;

/** The pure parts of the dedupe run: the re-clustering plan, the decision filter and the union-find. */
final class ReclusterPlanTest extends TestCase
{
    public function testPlanOrdersPartsLargestFirstAndFindsTheRowsLeftAlone(): void
    {
        $plan = ReclusterPlan::of(['1', '2', '3', '4', '5', '6'], new MergeResult([['1', '2'], ['3', '4', '5']], [['2', '9', 0.5], ['3', '2', 0.4]], []));

        self::assertSame([['3', '4', '5'], ['1', '2']], $plan->parts);
        self::assertSame(['6'], $plan->alone);
        self::assertSame(['9', '2', '3'], $plan->cut);
    }

    public function testPlanWithoutPartsLeavesEveryoneAlone(): void
    {
        $plan = ReclusterPlan::of(['1', '2'], new MergeResult([], [], []));

        self::assertSame([], $plan->parts);
        self::assertSame(['1', '2'], $plan->alone);
    }

    public function testDecisionFilter(): void
    {
        self::assertSame(DecisionFilter::Skip, DecisionFilter::of(true, true, Dedupe::SUSPEND));
        self::assertSame(DecisionFilter::Suspend, DecisionFilter::of(false, false, Dedupe::SUSPEND));
        self::assertSame(DecisionFilter::Apply, DecisionFilter::of(false, false, Dedupe::KEEP));
        self::assertSame(DecisionFilter::Apply, DecisionFilter::of(false, true, Dedupe::SUSPEND));
    }

    public function testComponentFinderKeepsTheSmallerRootWhateverTheOrder(): void
    {
        $f = new ComponentFinder(5);
        $f->union(3, 4);
        $f->union(4, 1);

        self::assertSame(1, $f->find(3));
        self::assertSame(1, $f->find(4));
        self::assertSame(0, $f->find(0));
        self::assertSame(2, $f->find(2));
    }
}
