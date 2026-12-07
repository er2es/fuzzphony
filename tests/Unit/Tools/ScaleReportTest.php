<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Tools;

use Fuzzphony\Tools\Linkage\Sampler;
use Fuzzphony\Tools\Linkage\ScaleReport;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../tools/linkage/ScaleReport.php';
require_once __DIR__ . '/../../../tools/linkage/Sampler.php';

#[Group('tools')]
final class ScaleReportTest extends TestCase
{
    public function testPercentile(): void
    {
        self::assertSame(0.0, ScaleReport::percentile([], 0.5));
        self::assertSame(5.0, ScaleReport::percentile([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], 0.5));
        self::assertSame(10.0, ScaleReport::percentile([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], 0.99));
    }

    public function testDurationAndBytes(): void
    {
        self::assertSame(1800, ScaleReport::duration('30m'));
        self::assertSame(7200, ScaleReport::duration('2h'));
        self::assertSame(90, ScaleReport::duration('90'));
        self::assertSame(2 * 1024 ** 3, ScaleReport::bytes('2GB'));
        self::assertSame(1536 * 1024, ScaleReport::bytes('1.5MiB'));
        self::assertSame(512, ScaleReport::bytes('512'));
        self::assertEqualsWithDelta(1536.0, ScaleReport::dockerMemMb('1.5GiB / 7.75GiB'), 0.01);
    }

    public function testBadDuration(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ScaleReport::duration('soon');
    }

    public function testBadSize(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ScaleReport::bytes('lots');
    }

    public function testDsnGuard(): void
    {
        ScaleReport::guardDsn('pgsql:host=127.0.0.1;port=55440;dbname=fz_scale;user=postgres');
        ScaleReport::guardDsn('pgsql:host=x;dbname=lk_test');
        $this->expectException(\InvalidArgumentException::class);
        ScaleReport::guardDsn('pgsql:host=127.0.0.1;dbname=fuzzphony_demo');
    }

    public function testDsnWithoutDatabaseIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ScaleReport::guardDsn('pgsql:host=127.0.0.1');
    }

    public function testDiffAndHistogram(): void
    {
        self::assertSame(['a' => 5, 'b' => 2], ScaleReport::diff(['a' => 1], ['a' => 6, 'b' => 2]));
        $h = ScaleReport::histogram([1 => 10, 2 => 5, 4 => 1, 7 => 2, 30 => 3, 60 => 1], 50);
        self::assertSame(['1' => 10, '2' => 5, '3' => 0, '4' => 1, '5-10' => 2, '11-50' => 3, '> 50' => 1], $h);
    }

    public function testResultFileRoundTripAndResume(): void
    {
        $path = sys_get_temp_dir() . '/fz-scale-test-' . bin2hex(random_bytes(4)) . '/r.json';
        $data = ScaleReport::load($path);
        self::assertFalse(ScaleReport::hasStep($data, 'gen'));
        $data = ScaleReport::withStep($data, 'gen', ['seconds' => 1.5]);
        ScaleReport::save($path, $data);
        $again = ScaleReport::load($path);
        self::assertTrue(ScaleReport::hasStep($again, 'gen'));
        self::assertFalse(ScaleReport::hasStep($again, 'index'));
        file_put_contents($path, '{"schema": 99}');
        try {
            $this->expectException(\RuntimeException::class);
            ScaleReport::load($path);
        } finally {
            unlink($path);
            rmdir(dirname($path));
        }
    }

    public function testParseLookup(): void
    {
        $text = "person   rows 750000, probes 2000: candidate recall (pairs) 97.12%, probes with >= 1 true match 99.00%, avg scored 123.4, capped 2.0%\n"
            . "         latency ms p50 1.23  p95 4.56  p99 7.89  max 20.10 | SQL p50 0.50 p95 1.00 | PHP p50 0.70 p95 3.00 (1.00 ms per 600 candidates)\n"
            . "         frequent names (200): latency p50 9.00 p95 30.00 p99 50.00 max 80.00 | SQL p95 20.00\nSeq Scan on the sidecar: none\n";
        $r = ScaleReport::parseLookup($text);
        self::assertSame(750000, $r['rows']);
        self::assertSame(97.12, $r['recall']);
        self::assertSame(4.56, $r['p95']);
        self::assertIsArray($r['frequent']);
        self::assertSame(30.0, $r['frequent']['p95']);
        self::assertFalse($r['seq_scan']);
        self::assertTrue(ScaleReport::parseLookup('Seq Scan on the sidecar: YES')['seq_scan']);
        self::assertSame([], ScaleReport::parseLookup('nothing'));
    }

    public function testGatesNotMeasuredAndFired(): void
    {
        $empty = ScaleReport::gates(['steps' => []]);
        self::assertCount(12, $empty);
        foreach ($empty as $g) {
            self::assertNull($g['fired']);
        }
        $data = ['steps' => [
            'lookup.person' => ['data' => ['seq_scan' => false, 'p95' => 3.0, 'p99' => 9.0, 'frequent' => ['p95' => 200.0, 'p99' => 300.0]]],
            'dedupe.person' => ['data' => ['blocks' => ['max_pairs' => 100, 'top10_share' => 0.5], 'seconds' => ['pairs' => 10, 'score' => 50000], 'temp_mb' => 1, 'cand_mb' => 1, 'php_peak_mb' => 100, 'wal_mb' => 10, 'source_mb' => 100]],
            'writes' => ['data' => ['bulk' => ['sidecar_upd' => 0, 'wal_per_row' => 10, 'control_wal_per_row' => 10, 'seconds' => 2.0, 'control_seconds' => 1.0], 'nonindexed' => ['sidecar_upd' => 0]]],
            'doctor' => ['data' => ['plain_s' => 1.0, 'deep_s' => 90.0]],
            'index' => ['data' => ['reindex_s' => 100]],
        ]];
        $by = array_column(ScaleReport::gates($data), 'fired', 'gate');
        self::assertFalse($by['G1']);
        self::assertTrue($by['G2']);
        self::assertTrue($by['G3']);
        self::assertFalse($by['G4']);
        self::assertTrue($by['G5']);
        self::assertFalse($by['G6']);
        self::assertFalse($by['G7']);
        self::assertTrue($by['G7b']);
        self::assertTrue($by['G8']);
        self::assertFalse($by['G9']);
        self::assertFalse($by['G10']);
        self::assertFalse($by['G11']);
        $md = ScaleReport::markdown($data);
        self::assertStringContainsString('Gates fired: G2, G3, G5, G7b, G8', $md);
        self::assertStringContainsString('| G8 |', $md);
    }

    public function testSidecarWriteFiresG7(): void
    {
        $by = array_column(ScaleReport::gates(['steps' => ['writes' => ['data' => ['bulk' => ['sidecar_upd' => 5, 'wal_per_row' => 500, 'control_wal_per_row' => 10, 'seconds' => 1.0, 'control_seconds' => 1.0], 'nonindexed' => ['sidecar_upd' => 0]]]]]), 'fired', 'gate');
        self::assertTrue($by['G7']);
        self::assertFalse($by['G7b']);
    }

    public function testMarkdownRow(): void
    {
        $md = ScaleReport::markdown(['steps' => [
            'lookup.company' => ['data' => ['p50' => 1.0, 'p95' => 2.0, 'p99' => 3.0, 'recall' => 98.5]],
            'train.company' => ['seconds' => 12.34],
            'dedupe.company' => ['seconds' => 99.0, 'pg_rss_max_mb' => 1500.4, 'data' => ['seconds' => ['keys' => 1, 'pairs' => 2, 'score' => 3, 'cluster' => 4, 'swap' => 5], 'candidates' => 77, 'clusters' => 9, 'pairwise' => ['f1' => 95.5], 'php_peak_mb' => 256]],
        ]]);
        self::assertStringContainsString('| company | 1 / 2 / 3 | 98.5 | 12.3 | 99 (1/2/3/4/5) | 77 | 9 | 95.5 | 256 | 1500 |', $md);
    }

    public function testSamplerKeepsTheMaximumAtItsCadence(): void
    {
        $now = 0.0;
        $values = [10, 50, 20, 70];
        $i = 0;
        $sampler = new Sampler(
            [
                'mem' => static function () use (&$i, $values): int {
                    return $values[$i++];
                },
                'broken' => static fn(): int => throw new \RuntimeException('x'),
                'none' => static fn(): ?int => null,
            ],
            5.0,
            static function () use (&$now): float {
                return $now;
            },
        );
        self::assertTrue($sampler->tick());
        $now = 3.0;
        self::assertFalse($sampler->tick());
        foreach ([5.0, 10.0, 15.0] as $t) {
            $now = $t;
            self::assertTrue($sampler->tick());
        }
        self::assertSame(['mem' => 70.0], $sampler->max());
        self::assertSame(4, $sampler->ticks());
    }
}
