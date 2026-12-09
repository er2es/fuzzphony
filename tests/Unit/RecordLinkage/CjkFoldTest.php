<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\RecordLinkage\Compare\PersonNameComparator;
use Fuzzphony\RecordLinkage\Compare\PlaceComparator;
use Fuzzphony\RecordLinkage\Compare\StringComparator;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The `fold: cjk` option of a text comparator, for names in the three scripts (no kanji-to-kana reading lookup). */
final class CjkFoldTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> probe, candidate, the level with fold: cjk */
    public static function names(): iterable
    {
        yield 'Japanese, space or none' => ['山田 太郎', '山田太郎', 'exact'];
        yield 'Japanese, full-width space' => ['山田　太郎', '山田太郎', 'exact'];
        yield 'Japanese, hiragana against katakana' => ['やまだ たろう', 'ヤマダタロウ', 'exact'];
        yield 'Japanese, half-width katakana' => ['ﾔﾏﾀﾞ ﾀﾛｳ', 'ヤマダ タロウ', 'exact'];
        yield 'Japanese, other order' => ['太郎 山田', '山田 太郎', 'same_tokens'];
        yield 'Chinese, space or none' => ['王 小明', '王小明', 'exact'];
        yield 'Chinese, traditional against simplified' => ['張偉', '张伟', 'exact'];
        yield 'Korean, space or none' => ['김 철수', '김철수', 'exact'];
        yield 'Korean, other person' => ['김철수', '이영희', 'disagree'];
        yield 'Latin names are untouched' => ['Anna  Smith', 'anna smith', 'exact'];
    }

    #[DataProvider('names')]
    public function testPersonNames(string $probe, string $candidate, string $level): void
    {
        $comparator = (new PersonNameComparator(PackLoader::load(['en'])))->foldCjk(true);
        self::assertSame($level, $comparator->compare($probe, $candidate)->level);
    }

    public function testWithoutTheOptionASpaceMatters(): void
    {
        $plain = new PersonNameComparator(PackLoader::load(['en']));
        self::assertNotSame('exact', $plain->compare('山田 太郎', '山田太郎')->level);
        self::assertNotSame('exact', $plain->compare('やまだ', 'ヤマダ')->level);
    }

    public function testStringAndPlaceComparators(): void
    {
        self::assertSame('exact', (new StringComparator())->foldCjk()->compare('東京 タワー', '東京タワー')->level);
        self::assertSame('exact', (new StringComparator())->foldCjk()->compare('서울 시', '서울시')->level);
        self::assertSame('exact', (new PlaceComparator(PackLoader::load(['en'])))->foldCjk(true)->compare('台北市', '臺北市')->level);
    }

    public function testTraditionalHanIsOnlyFoldedByCjkZh(): void
    {
        self::assertNotSame('exact', (new StringComparator())->foldCjk()->compare('台北市', '臺北市')->level, 'fold: cjk keeps Japanese kanji as written');
    }

    public function testAKanjiAndItsReadingAreNotTheSamePerson(): void
    {
        self::assertNotSame('exact', (new StringComparator())->foldCjk()->compare('山田太郎', 'ヤマダタロウ')->level, 'readings need a dictionary, which is not part of the fold');
    }
}
