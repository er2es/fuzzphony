<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\RecordLinkage\Compare\CompanyNameComparator;
use Fuzzphony\RecordLinkage\Compare\Comparator;
use Fuzzphony\RecordLinkage\Compare\Comparison;
use Fuzzphony\RecordLinkage\Compare\PersonNameComparator;
use Fuzzphony\RecordLinkage\Compare\PlaceComparator;
use Fuzzphony\RecordLinkage\Compare\StringComparator;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Parse\PersonNameParser;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Scoring\Scorer;
use Fuzzphony\RecordLinkage\Text\Normalizer;
use Fuzzphony\RecordLinkage\Text\Similarity;
use PHPUnit\Framework\TestCase;

/** The speed paths (ASCII byte reads, the normaliser's shortcut, the bounded memos) give exactly what the plain computation gives. */
final class FastPathsTest extends TestCase
{
    /** The Jaro of phase 1, over mb_str_split() characters: the reference the byte path must match bit for bit. */
    private static function referenceJaro(string $a, string $b): float
    {
        if ($a === $b) {
            return 1.0;
        }
        $x = mb_str_split($a);
        $y = mb_str_split($b);
        $lx = count($x);
        $ly = count($y);
        if ($lx === 0 || $ly === 0) {
            return 0.0;
        }
        $window = max(0, intdiv(max($lx, $ly), 2) - 1);
        $usedY = array_fill(0, $ly, false);
        $matchedX = [];
        for ($i = 0; $i < $lx; ++$i) {
            for ($j = max(0, $i - $window), $to = min($ly - 1, $i + $window); $j <= $to; ++$j) {
                if (!$usedY[$j] && $x[$i] === $y[$j]) {
                    $usedY[$j] = true;
                    $matchedX[] = $x[$i];
                    break;
                }
            }
        }
        $matches = count($matchedX);
        if ($matches === 0) {
            return 0.0;
        }
        $half = 0;
        $k = 0;
        for ($j = 0; $j < $ly; ++$j) {
            if ($usedY[$j] && $matchedX[$k++] !== $y[$j]) {
                ++$half;
            }
        }

        return ($matches / $lx + $matches / $ly + ($matches - intdiv($half, 2)) / $matches) / 3.0;
    }

    private static function referenceJaroWinkler(string $a, string $b): float
    {
        $jaro = self::referenceJaro($a, $b);
        if ($jaro <= 0.7) {
            return $jaro;
        }
        $x = mb_str_split($a);
        $y = mb_str_split($b);
        $prefix = 0;
        for ($max = min(4, count($x), count($y)); $prefix < $max && $x[$prefix] === $y[$prefix]; ++$prefix) {
        }

        return $jaro + $prefix * 0.1 * (1.0 - $jaro);
    }

    public function testTheBytePathOfJaroWinklerIsBitIdenticalToTheCharacterPath(): void
    {
        mt_srand(42);
        $alphabet = ['a', 'b', 'e', 'i', 'k', 'n', 'o', 's', 'z', ' ', 'á', 'ő'];
        for ($n = 0; $n < 3000; ++$n) {
            $a = $b = '';
            for ($i = mt_rand(0, 14); $i > 0; --$i) {
                $a .= $alphabet[mt_rand(0, $n % 2 === 0 ? 9 : 11)];
            }
            for ($i = mt_rand(0, 14); $i > 0; --$i) {
                $b .= $alphabet[mt_rand(0, $n % 3 === 0 ? 11 : 9)];
            }
            self::assertSame(self::referenceJaroWinkler($a, $b), Similarity::jaroWinkler($a, $b), sprintf('"%s" / "%s"', $a, $b));
            self::assertSame(self::referenceJaro($a, $b), Similarity::jaro($a, $b), sprintf('"%s" / "%s"', $a, $b));
        }
        // a window that starts past the end of the shorter string
        self::assertSame(self::referenceJaroWinkler('mary williams', 'nagyne'), Similarity::jaroWinkler('mary williams', 'nagyne'));
    }

    public function testTheNormaliserShortcutOnlyTakesTextThatIsAlreadyNormal(): void
    {
        foreach (['kovacs janos', 'a1 b2', 'x'] as $normal) {
            self::assertSame($normal, Normalizer::normalize($normal));
        }
        foreach ([' kovacs' => 'kovacs', 'kovacs ' => 'kovacs', 'kovacs  janos' => 'kovacs janos', 'Kovacs' => 'kovacs', 'kovács' => 'kovacs', '' => ''] as $raw => $expected) {
            self::assertSame($expected, Normalizer::normalize($raw));
        }
    }

    public function testInvalidUtf8StillReadsAsNoName(): void
    {
        $parser = new PersonNameParser(PackLoader::load(['hu']));

        self::assertTrue($parser->parse("Kov\xE1cs, J\xE1nos")->isEmpty(), 'the nickname regex fails on it as before: no name, not a scrubbed one');
        self::assertSame(['kovacs'], $parser->parse('Kovács "Jani" János')->family);
        self::assertSame(['jani'], $parser->parse('Kovács "Jani" János')->nicknames);
    }

    public function testTheMemosStartOverWhenFullAndKeepGivingTheSameResults(): void
    {
        $pack = PackLoader::load(['hu', 'en']);
        $cases = [
            [new PersonNameComparator($pack), static fn(int $i): string => 'Kovács János' . $i, 'Kovacs Janos5'],
            [new CompanyNameComparator($pack), static fn(int $i): string => 'Pannon ' . $i . ' Kft.', 'Pannon 5 Bt.'],
            [new PlaceComparator($pack), static fn(int $i): string => 'Szeged' . $i, 'Szeged5'],
            [new StringComparator(), static fn(int $i): string => 'abc' . $i, 'abc5'],
        ];
        foreach ($cases as [$comparator, $value, $probe]) {
            self::assertInstanceOf(Comparator::class, $comparator);
            $fresh = clone $comparator;
            $first = $comparator->compare($probe, $value(5));
            for ($i = 0; $i <= Comparator::SCALAR_MEMO; ++$i) {
                $comparator->compare($probe, $value($i));
            }
            self::assertEquals($first, $comparator->compare($probe, $value(5)), $comparator::class);
            self::assertEquals($fresh->compare($probe, $value(7)), $comparator->compare($probe, $value(7)), $comparator::class);
        }
    }

    public function testTheScorersMemoKeysTheExactSimilarityAndStartsOver(): void
    {
        $model = new Model(0.1, ['f' => ['close' => [0.9, 0.1], 'disagree' => [0.1, 0.9]]]);
        $scorer = new Scorer($model);
        // two similarities that print alike at 14 digits are two explanations
        self::assertNotSame($scorer->score(['f' => new Comparison('close', 0.1 + 0.2)])->fields[0]->similarity, $scorer->score(['f' => new Comparison('close', 0.3)])->fields[0]->similarity);
        for ($i = 0; $i <= 20000; ++$i) {
            $scorer->score(['f' => new Comparison('close', $i / 20001)]);
        }
        self::assertEquals($model->explain('f', new Comparison('disagree', 0.5, 'x', 't')), $scorer->score(['f' => new Comparison('disagree', 0.5, 'x', 't')])->fields[0]);
    }
}
