<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Definition\Incremental;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Incremental\CycleResult;
use Fuzzphony\RecordLinkage\Incremental\IdMapping;
use Fuzzphony\RecordLinkage\Review\MembershipStep;
use Fuzzphony\RecordLinkage\Review\MembershipTrail;
use PHPUnit\Framework\TestCase;

/** The pure parts of incremental linkage: the stable cluster id mapping, the profile option and the cycle counters. */
final class IncrementalTest extends TestCase
{
    public function testAJoinKeepsTheIdAndANewPairGetsANewOne(): void
    {
        [$assigned, $retired] = IdMapping::map([['a', 'b', 'c'], ['x', 'y']], ['a' => 7, 'b' => 7]);

        self::assertSame([7, null], $assigned);
        self::assertSame([], $retired);
    }

    public function testAMergeKeepsTheLargerClustersIdAndRetiresTheOtherIntoIt(): void
    {
        [$assigned, $retired] = IdMapping::map([['a', 'b', 'c', 'd', 'k']], ['a' => 7, 'b' => 7, 'c' => 7, 'd' => 3]);

        self::assertSame([7], $assigned);
        self::assertSame([3 => 0], $retired, 'id 3 is merged into part 0');
    }

    public function testASplitKeepsTheIdWithTheLargerPartAndTheTieWithTheEarlierPart(): void
    {
        [$assigned] = IdMapping::map([['a', 'b', 'c'], ['d', 'e']], ['a' => 4, 'b' => 4, 'c' => 4, 'd' => 4, 'e' => 4]);
        self::assertSame([4, null], $assigned);

        [$assigned] = IdMapping::map([['a', 'b'], ['c', 'd']], ['a' => 4, 'b' => 4, 'c' => 4, 'd' => 4]);
        self::assertSame([4, null], $assigned, 'a tie: the first part (largest first, then key order)');
    }

    public function testTheOlderIdWinsATieBetweenTwoOldClusters(): void
    {
        [$assigned, $retired] = IdMapping::map([['a', 'b', 'c', 'd']], ['a' => 9, 'b' => 9, 'c' => 2, 'd' => 2]);

        self::assertSame([2], $assigned);
        self::assertSame([9 => 0], $retired);
    }

    public function testAClusterThatDissolvedIsGone(): void
    {
        [$assigned, $retired] = IdMapping::map([], ['a' => 5, 'b' => 5]);

        self::assertSame([], $assigned);
        self::assertSame([5 => null], $retired);
    }

    public function testEachOldIdIsUsedAtMostOnce(): void
    {
        [$assigned, $retired] = IdMapping::map([['a', 'b'], ['c', 'd']], ['a' => 1, 'b' => 1, 'c' => 1]);

        self::assertSame([1, null], $assigned);
        self::assertSame([], $retired);
    }

    public function testTheOptionHasDefaultsAndAnAutomaticBacklogLimit(): void
    {
        $inc = Incremental::parse(true);

        self::assertNotNull($inc);
        self::assertSame(5, $inc->interval);
        self::assertSame(2.0, $inc->slice);
        self::assertSame(300, $inc->overlap);
        self::assertSame(1000, $inc->backlogLimit(10_000), 'at least 1 000');
        self::assertSame(4000, $inc->backlogLimit(200_000), '2 % of the rows');
        self::assertSame(100_000, $inc->backlogLimit(50_000_000), 'at most 100 000');
        self::assertSame(0, (new Incremental(maxBacklog: 0))->backlogLimit(5), '0 = no limit');
        self::assertNull(Incremental::parse(false));
    }

    public function testTheOptionIsValidated(): void
    {
        foreach ([['interval' => 0], ['slice' => 0], ['batch' => 0], ['overlap' => -1], ['delete_every' => 0], ['max_backlog' => -5]] as $bad) {
            try {
                Incremental::parse($bad);
                self::fail('accepted ' . json_encode($bad));
            } catch (InvalidDefinition $e) {
                self::assertStringContainsString('dedupe.incremental', implode(' ', $e->violations));
            }
        }
        $this->expectException(InvalidDefinition::class);
        Incremental::parse(['nope' => 1]);
    }

    public function testAProfileReadsTheOption(): void
    {
        $base = ['index' => 'i', 'locales' => ['en'], 'compare' => ['name' => 'person_name'], 'block' => ['name']];
        self::assertNull(ProfileLoader::fromArray('p', $base + ['dedupe' => true])->dedupe?->incremental);
        self::assertNotNull(ProfileLoader::fromArray('p', $base + ['dedupe' => ['incremental' => true]])->dedupe?->incremental);
        self::assertSame(9, ProfileLoader::fromArray('p', $base + ['dedupe' => ['incremental' => ['interval' => 9]]])->dedupe?->incremental?->interval);
        self::assertSame('keep', ProfileLoader::fromArray('p', $base + ['dedupe' => true])->dedupe?->onChange);
        self::assertSame('suspend', ProfileLoader::fromArray('p', $base + ['dedupe' => ['incremental' => true]])->dedupe->onChange, 'a stale decision is suspended by default');
        self::assertSame('keep', ProfileLoader::fromArray('p', $base + ['dedupe' => ['incremental' => true, 'on_change' => 'keep']])->dedupe?->onChange);
        $this->expectException(InvalidDefinition::class);
        ProfileLoader::fromArray('p', $base + ['dedupe' => ['incremental' => 'yes']]);
    }

    public function testACycleResultCountsOutcomesAndFailures(): void
    {
        $r = new CycleResult();
        $r->add(['new' => 2, 'unchanged' => 5]);
        $r->add(['new' => 1, 'delete' => 1]);
        $r->failed(new \RuntimeException('x'));

        self::assertSame(4, $r->changed());
        self::assertSame(['new' => 3, 'unchanged' => 5, 'delete' => 1], $r->counts);
        self::assertSame(1, $r->failures);
        self::assertSame(['RuntimeException' => 1], $r->failureClasses);
        self::assertSame('backlog', $r->parked('backlog', 9)->parked);
        self::assertTrue($r->busy()->busy);
    }

    public function testAFailedEventIsCountedWithItsSqlState(): void
    {
        $e = new \PDOException('SQLSTATE[22P02]: invalid input syntax for type integer: "row value"');
        $e->errorInfo = ['22P02', 7, 'invalid input syntax for type integer: "row value"'];
        $r = new CycleResult();
        $r->failed($e);

        self::assertSame(['PDOException (SQLSTATE 22P02)' => 1], $r->failureClasses);
    }

    public function testATrailSerialisesKeysAndNumbersOnly(): void
    {
        $trail = new MembershipTrail([new MembershipStep(1, '2026-12-02T10:00:00Z', 'join', 7, 'new', 12, 0.98, 1, 'i')]);

        self::assertSame(['seq' => 1, 'at' => '2026-12-02T10:00:00Z', 'action' => 'join', 'cluster_id' => 7, 'event' => 'new', 'other' => 12, 'probability' => 0.98, 'weights_version' => 1, 'origin' => 'i'], $trail->steps[0]->jsonSerialize());
        self::assertSame($trail->steps, $trail->jsonSerialize());
    }
}
