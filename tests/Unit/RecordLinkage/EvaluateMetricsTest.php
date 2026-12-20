<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\RecordLinkage\Evaluate\Confusion;
use Fuzzphony\RecordLinkage\Evaluate\Evaluator;
use Fuzzphony\RecordLinkage\Evaluate\PairsFile;
use Fuzzphony\RecordLinkage\Evaluate\Sweep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EvaluateMetricsTest extends TestCase
{
    public function testPrecisionRecallAndF1(): void
    {
        $c = new Confusion(0.9, 6, 2, 4, 88);

        self::assertEqualsWithDelta(0.75, $c->precision(), 1e-12);
        self::assertEqualsWithDelta(0.6, $c->recall(), 1e-12);
        self::assertEqualsWithDelta(2 * 0.75 * 0.6 / 1.35, $c->f1(), 1e-12);
        self::assertSame(['threshold' => 0.9, 'tp' => 6, 'fp' => 2, 'fn' => 4, 'tn' => 88, 'precision' => 0.75, 'recall' => 0.6, 'f1' => 0.666667], $c->toArray());
    }

    public function testUndefinedMeasuresAreNullNeverNanOrZero(): void
    {
        $noPositivePredicted = new Confusion(0.9, 0, 0, 3, 5);
        self::assertNull($noPositivePredicted->precision());
        self::assertSame(0.0, $noPositivePredicted->recall());
        self::assertNull($noPositivePredicted->f1());

        $noTruePositives = new Confusion(0.9, 0, 4, 0, 5);
        self::assertSame(0.0, $noTruePositives->precision());
        self::assertNull($noTruePositives->recall());
        self::assertNull($noTruePositives->f1());

        self::assertSame(0.0, new Confusion(0.9, 0, 2, 3, 5)->f1());
        self::assertSame(['threshold' => 0.9, 'tp' => 0, 'fp' => 0, 'fn' => 0, 'tn' => 0, 'precision' => null, 'recall' => null, 'f1' => null], new Confusion(0.9, 0, 0, 0, 0)->toArray());
    }

    public function testAThresholdTheSweepWasNotBuiltWithIsAFuzzphonyInvalidArgument(): void
    {
        $this->expectException(\Fuzzphony\Core\Exception\InvalidArgument::class);
        $this->expectExceptionMessage('The sweep has no such threshold.');
        new Sweep([0.5])->at(0.7);
    }

    public function testASweepCountsAtEveryThresholdAndATieIsPositive(): void
    {
        $sweep = new Sweep([0.9, 0.5, 0.5]);
        foreach ([[0.95, true], [0.9, true], [0.7, true], [0.5, false], [0.2, true], [0.97, false], [0.1, false]] as [$p, $same]) {
            $sweep->add($p, $same);
        }

        self::assertSame([0.5, 0.9], $sweep->thresholds());
        self::assertSame(4, $sweep->totalSame());
        self::assertSame(3, $sweep->totalDifferent());
        // at 0.9: positives are 0.95 (same), 0.9 (same, the tie counts), 0.97 (different)
        self::assertEquals(new Confusion(0.9, 2, 1, 2, 2), $sweep->at(0.9));
        // at 0.5: also 0.7 (same) and 0.5 (different, the tie counts)
        self::assertEquals(new Confusion(0.5, 3, 2, 1, 1), $sweep->at(0.5));
        self::assertSame(['size' => 2, 'same' => 1, 'different' => 1], $sweep->band(0.5, 0.9));
    }

    public function testNothingGrowsWithTheThreshold(): void
    {
        mt_srand(7);
        $sweep = new Sweep([0.1, 0.3, 0.5, 0.8, 0.9, 0.99]);
        for ($i = 0; $i < 500; ++$i) {
            $sweep->add(mt_rand(0, 1000) / 1000, mt_rand(0, 1) === 1);
        }
        $rows = $sweep->rows();
        foreach (array_keys($rows) as $i) {
            self::assertSame(500, $rows[$i]->tp + $rows[$i]->fp + $rows[$i]->fn + $rows[$i]->tn);
            if ($i > 0) {
                self::assertLessThanOrEqual($rows[$i - 1]->tp, $rows[$i]->tp);
                self::assertLessThanOrEqual($rows[$i - 1]->fp, $rows[$i]->fp);
                self::assertGreaterThanOrEqual($rows[$i - 1]->fn, $rows[$i]->fn);
            }
        }
    }

    public function testTheBestF1(): void
    {
        $empty = new Sweep([0.5, 0.9]);
        self::assertNull($empty->best());
        self::assertSame(['size' => 0, 'same' => 0, 'different' => 0], $empty->band(0.5, 0.9));

        $none = new Sweep([0.5]); // no same pair at all: the recall is undefined
        $none->add(0.7, false);
        self::assertNull($none->best());

        $tie = new Sweep([0.3, 0.6, 0.9]);
        $tie->add(0.95, true);
        $tie->add(0.2, false);
        self::assertSame(0.9, $tie->best()?->threshold, 'F1 is 1 at 0.3, 0.6 and 0.9: the most cautious wins');

        $better = new Sweep([0.3, 0.6, 0.9]);
        foreach ([[0.95, true], [0.7, true], [0.4, false], [0.65, false]] as [$p, $same]) {
            $better->add($p, $same);
        }
        self::assertSame(0.6, $better->best()?->threshold, 'F1: 0.667 at 0.3, 0.8 at 0.6, 0.667 at 0.9');
    }

    public function testASweepRefusesAThresholdItWasNotBuiltWith(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Sweep([0.5])->at(0.6);
    }

    public function testThresholdsAreParsedAndRefused(): void
    {
        self::assertSame([0.5, 0.99], Evaluator::parseThresholds('0.5, 0.99'));
        $this->expectException(InvalidQuery::class);
        Evaluator::parseThresholds('0.5,high');
    }

    /** @return array<string, array{string, int, list<int>, list<array{string, string, bool, string|null}>}> */
    public static function files(): array
    {
        return [
            'plain' => ["key_a,key_b,label\n1,2,same\n3,4,different\n", 0, [], [['1', '2', true, null], ['3', '4', false, null]]],
            'BOM, CRLF, case, quotes, order' => ["\xEF\xBB\xBFLabel,KEY_B,Key_A,Tenant\r\ntrue,\"b,1\",\"a\"\"1\",t1\r\nFALSE,y,x,\r\n", 0, [], [['a"1', 'b,1', true, 't1'], ['x', 'y', false, null]]],
            'bad lines by number' => ["key_a,key_b,label\n1,2,maybe\n\n3,,same\n4,5,1\n,6,0\n7\n8,9,TRUE", 4, [2, 4, 6, 7], [['4', '5', true, null], ['8', '9', true, null]]],
            'every label' => ["key_a,key_b,label\n1,2,same\n1,2,1\n1,2,true\n1,2,different\n1,2,0\n1,2,false\n", 0, [], [['1', '2', true, null], ['1', '2', true, null], ['1', '2', true, null], ['1', '2', false, null], ['1', '2', false, null], ['1', '2', false, null]]],
        ];
    }

    /**
     * @param list<int>                                      $lines
     * @param list<array{string, string, bool, string|null}> $expected
     */
    #[DataProvider('files')]
    public function testTheReaderStreamsAndCountsMalformedLinesByNumber(string $content, int $malformed, array $lines, array $expected): void
    {
        $path = self::write($content);
        $file = new PairsFile();
        $got = [];
        foreach ($file->read($path) as $pair) {
            $got[] = [$pair['a'], $pair['b'], $pair['same'], $pair['tenant']];
        }
        unlink($path);

        self::assertSame($expected, $got);
        self::assertSame($malformed, $file->malformed());
        self::assertSame($lines, $file->malformedLines());
    }

    public function testTheReaderKeepsOnlyTheFirstMalformedLineNumbers(): void
    {
        $path = self::write("key_a,key_b,label\n" . str_repeat("x,y,nope\n", 30) . str_repeat('z', 70000) . "\nk,l,same\n");
        $file = new PairsFile();
        $pairs = iterator_to_array($file->read($path), false);
        unlink($path);

        self::assertCount(1, $pairs, 'the overlong line is swallowed whole, the next line is read');
        self::assertSame('k', $pairs[0]['a']);
        self::assertSame(31, $file->malformed());
        self::assertCount(PairsFile::KEEP_LINES, $file->malformedLines());
        self::assertSame(2, $file->malformedLines()[0]);
    }

    /** @return array<string, array{string}> */
    public static function badFiles(): array
    {
        return ['empty' => [''], 'no label column' => ["key_a,key_b\n1,2\n"], 'other header' => ["a,b,c\n1,2,same\n"]];
    }

    #[DataProvider('badFiles')]
    public function testAMissingHeaderIsRefusedWithoutEchoingTheFile(string $content): void
    {
        $path = self::write($content);
        try {
            iterator_to_array(new PairsFile()->read($path));
            self::fail('refused');
        } catch (InvalidQuery $e) {
            self::assertStringContainsString('header', $e->getMessage());
            self::assertStringNotContainsString('1,2', $e->getMessage());
        } finally {
            unlink($path);
        }
    }

    public function testAMissingFileIsRefused(): void
    {
        $this->expectException(InvalidQuery::class);
        iterator_to_array(new PairsFile()->read(sys_get_temp_dir() . '/fz-no-such-pairs.csv'));
    }

    public function testTooManyRowsAreRefused(): void
    {
        $path = self::write("key_a,key_b,label\n");
        $handle = fopen($path, 'ab');
        self::assertNotFalse($handle);
        for ($i = 0; $i <= PairsFile::MAX_ROWS / 1000; ++$i) {
            fwrite($handle, str_repeat("1,2,same\n", 1000));
        }
        fclose($handle);
        try {
            $this->expectException(InvalidQuery::class);
            $this->expectExceptionMessage('more than');
            $read = 0;
            foreach (new PairsFile()->read($path) as $pair) {
                $read += $pair['line'] > 0 ? 1 : 0;
            }
            self::fail('refused after ' . $read);
        } finally {
            unlink($path);
        }
    }

    public function testAFileAboveTheSizeLimitIsRefusedBeforeItIsOpened(): void
    {
        $path = self::write("key_a,key_b,label\n");
        $handle = fopen($path, "r+b");
        self::assertNotFalse($handle);
        ftruncate($handle, PairsFile::MAX_BYTES + 1); // a sparse file on the usual file systems
        fclose($handle);
        try {
            $this->expectException(InvalidQuery::class);
            $this->expectExceptionMessage("The pairs file is larger than 256 MiB: split it.");
            iterator_to_array(new PairsFile()->read($path));
        } finally {
            unlink($path);
        }
    }


    private static function write(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fzpairs');
        self::assertIsString($path);
        file_put_contents($path, $content);

        return $path;
    }
}
