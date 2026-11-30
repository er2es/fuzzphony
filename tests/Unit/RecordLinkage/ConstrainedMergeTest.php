<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\RecordLinkage\Dedupe\ConstrainedMerge;
use Fuzzphony\RecordLinkage\Dedupe\Fingerprint;
use PHPUnit\Framework\TestCase;

/** The cluster building of dedupe: chains, hub rows, the cap, decisions and their conflicts, determinism. */
final class ConstrainedMergeTest extends TestCase
{
    public function testAChainWhoseEndsDisagreeIsCutByTheVeto(): void
    {
        $members = ['a', 'b', 'c', 'd', 'e'];
        // a~b~c~d~e, each link a strong match, but a and e (and a and d) strongly disagree
        $edges = [['a', 'b', 0.99], ['b', 'c', 0.98], ['c', 'd', 0.97], ['d', 'e', 0.96]];
        $result = ConstrainedMerge::run($members, $edges, [['a', 'e', 0.001], ['a', 'd', 0.002]], [], 50);

        self::assertSame([['a', 'b', 'c'], ['d', 'e']], $result->clusters);
        self::assertSame([['c', 'd', 0.97]], $result->rejected);
        self::assertSame([], $result->conflicts);
    }

    public function testAHubRowDoesNotMergeTheEntitiesItTouches(): void
    {
        // h (empty fields, generic name) matches everyone; the two real entities {x1,x2} and {y1,y2} veto each other
        $members = ['h', 'x1', 'x2', 'y1', 'y2'];
        $edges = [['x1', 'x2', 0.999], ['y1', 'y2', 0.999], ['h', 'x1', 0.97], ['h', 'y1', 0.97], ['h', 'x2', 0.96], ['h', 'y2', 0.96]];
        $vetoes = [['x1', 'y1', 0.0001], ['x1', 'y2', 0.0001], ['x2', 'y1', 0.0001], ['x2', 'y2', 0.0001]];
        $result = ConstrainedMerge::run($members, $edges, $vetoes, [], 50);

        self::assertSame([['h', 'x1', 'x2'], ['y1', 'y2']], $result->clusters);
        self::assertCount(2, $result->rejected, 'h-y1 and h-y2 cut');
    }

    public function testTheCapStopsAGiantCluster(): void
    {
        $members = array_map(static fn(int $i): string => 'r' . $i, range(1, 10));
        $edges = [];
        for ($i = 1; $i < 10; ++$i) {
            $edges[] = ['r' . $i, 'r' . ($i + 1), 0.99];
        }
        $result = ConstrainedMerge::run($members, $edges, [], [], 4);

        foreach ($result->clusters as $cluster) {
            self::assertLessThanOrEqual(4, count($cluster));
        }
        self::assertSame([['r1', 'r2', 'r3', 'r4'], ['r5', 'r6', 'r7', 'r8'], ['r9', 'r10']], $result->clusters);
    }

    public function testDecisionsSplitAndJoinAndDifferentWins(): void
    {
        $members = ['a', 'b', 'c', 'd'];
        // a "different" decision splits a matching pair, a "same" one joins a pair without an edge
        $split = ConstrainedMerge::run($members, [['a', 'b', 0.99]], [], [['b', 'a', 'd']], 50);
        self::assertSame([], $split->clusters);
        $join = ConstrainedMerge::run($members, [], [['c', 'd', 0.0001]], [['d', 'c', 's']], 50);
        self::assertSame([['c', 'd']], $join->clusters, 'the human decision overrides the veto of its own pair');

        // same A-B, same B-C, different A-C: "different" wins, C stays out, the conflict is reported
        $conflict = ConstrainedMerge::run($members, [], [], [['a', 'b', 's'], ['b', 'c', 's'], ['a', 'c', 'd']], 50);
        self::assertSame([['a', 'b']], $conflict->clusters);
        self::assertSame([['b', 'c']], $conflict->conflicts);
        // the decisions do not depend on their order
        $again = ConstrainedMerge::run($members, [], [], [['a', 'c', 'd'], ['b', 'c', 's'], ['a', 'b', 's']], 50);
        self::assertEquals($conflict, $again);
    }

    public function testTheResultIsIndependentOfTheInputOrderOfEdges(): void
    {
        $members = array_map(static fn(int $i): string => sprintf('k%02d', $i), range(1, 30));
        $edges = [];
        $vetoes = [];
        mt_srand(3);
        for ($i = 0; $i < 80; ++$i) {
            $a = $members[mt_rand(0, 29)];
            $b = $members[mt_rand(0, 29)];
            $edges[] = [$a, $b, round(0.95 + mt_rand(0, 4) / 100, 2)];
            $vetoes[] = [$members[mt_rand(0, 29)], $members[mt_rand(0, 29)], 0.001];
        }
        $first = ConstrainedMerge::run($members, $edges, $vetoes, [], 6);
        shuffle($edges);
        shuffle($vetoes);
        $edges[] = $edges[0]; // a repeated edge changes nothing
        $second = ConstrainedMerge::run($members, array_map(static fn(array $e): array => mt_rand(0, 1) === 1 ? [$e[1], $e[0], $e[2]] : $e, $edges), $vetoes, [], 6);

        self::assertEquals($first->clusters, $second->clusters);
        self::assertEqualsCanonicalizing($first->rejected === [] ? [] : array_map(static fn(array $r): string => min($r[0], $r[1]) . max($r[0], $r[1]), $first->rejected), array_map(static fn(array $r): string => min($r[0], $r[1]) . max($r[0], $r[1]), $second->rejected));
    }

    public function testPairsOutsideTheSubsetAndEmptyInputAreIgnored(): void
    {
        $result = ConstrainedMerge::run(['a', 'b'], [['a', 'z', 0.99], ['a', 'a', 0.99], ['a', 'b', 0.99]], [['b', 'z', 0.0]], [['a', 'z', 's']], 50);
        self::assertSame([['a', 'b']], $result->clusters);
        self::assertSame([], ConstrainedMerge::run([], [], [], [], 50)->clusters);
    }

    public function testTheFingerprintTakesEveryPartAndNullDiffersFromEmpty(): void
    {
        $salt = str_repeat("\x01", 32);
        $base = Fingerprint::of($salt, '', '1', ['kovacs janos', null]);
        self::assertSame(32, strlen($base));
        self::assertNotSame($base, Fingerprint::of($salt, '', '1', ['kovacs janos', '']));
        self::assertNotSame($base, Fingerprint::of($salt, '', '2', ['kovacs janos', null]), 'the key is hashed: equal values, other fingerprint');
        self::assertNotSame($base, Fingerprint::of($salt, 'string:hu', '1', ['kovacs janos', null]));
        self::assertNotSame($base, Fingerprint::of(str_repeat("\x02", 32), '', '1', ['kovacs janos', null]));
        self::assertSame(hash('sha256', $salt . "\x1f" . '7', true), Fingerprint::digest($salt, '', '7'));
        self::assertNotSame(Fingerprint::of($salt, '', '1', ["a\x1fb", 'c']), Fingerprint::of($salt, '', '1', ['a', "b\x1fc"]), 'a separator inside a value cannot shift it into the next');
    }

    /** The phase-6 review's probes: a hub row against the cap, the veto, edge order, duplicate edges, cannot-link over a chain. */
    public function testAHubHoldsTheCapAndTheResultIgnoresEdgeOrder(): void
    {
        $members = array_map(static fn(int $i): string => sprintf('%03d', $i), range(0, 120));
        $edges = [];
        for ($i = 1; $i <= 120; ++$i) {
            $edges[] = ['000', $members[$i], 0.96 + ($i % 3) / 100];
        }
        $vetoes = [['001', '002', 0.1]];
        $result = ConstrainedMerge::run($members, $edges, $vetoes, [], 50);
        foreach ($result->clusters as $cluster) {
            self::assertLessThanOrEqual(50, count($cluster));
            self::assertFalse(in_array('001', $cluster, true) && in_array('002', $cluster, true));
        }
        mt_srand(7);
        for ($k = 0; $k < 10; ++$k) {
            $shuffled = $edges;
            shuffle($shuffled);
            $again = ConstrainedMerge::run($members, $shuffled, $vetoes, [], 50);
            self::assertSame($result->clusters, $again->clusters);
            self::assertSame($result->rejected, $again->rejected);
        }
        // a duplicated edge in both orientations counts once, with its highest probability; the veto a-c keeps c out
        $dup = ConstrainedMerge::run(['a', 'b', 'c'], [['b', 'a', 0.97], ['a', 'b', 0.99], ['b', 'c', 0.98]], [['c', 'a', 0.2]], [], 50);
        self::assertSame([['a', 'b']], $dup->clusters);
        // "different" a-b beats the chain through c; "same" a~b, b~c against "different" a-c is one conflict
        $chain = ConstrainedMerge::run(['a', 'b', 'c'], [['a', 'c', 0.99], ['b', 'c', 0.99]], [], [['a', 'b', 'd']], 50);
        foreach ($chain->clusters as $cluster) {
            self::assertFalse(in_array('a', $cluster, true) && in_array('b', $cluster, true));
        }
        self::assertCount(1, ConstrainedMerge::run(['a', 'b', 'c'], [], [], [['a', 'b', 's'], ['b', 'c', 's'], ['a', 'c', 'd']], 50)->conflicts);
    }
}
