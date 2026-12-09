<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Tools;

use Fuzzphony\Tools\Linkage\ReviewKit;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../tools/linkage/ReviewKit.php';

/** The review kits (docs/review-kits) equal what the shipped data and code produce: regenerate with tools/linkage/review-kit-export.php. */
#[Group('tools')]
final class ReviewKitTest extends TestCase
{
    public function testTheKitsAreUpToDate(): void
    {
        $root = dirname(__DIR__, 3);
        foreach ((new ReviewKit($root))->files() as $file => $content) {
            self::assertSame($content, str_replace("\r\n", "\n", (string) file_get_contents($root . '/' . $file)), $file . ' is out of date: run php tools/linkage/review-kit-export.php');
        }
    }

    public function testTheSearchVerdictFollowsTheTokenizer(): void
    {
        self::assertTrue(ReviewKit::searchMatches('りんご', 'リンゴ', false));
        self::assertTrue(ReviewKit::searchMatches('京都', '東京都', false), 'no segmentation: a piece of a word matches');
        self::assertFalse(ReviewKit::searchMatches('東京', '京東', false));
        self::assertTrue(ReviewKit::searchMatches('学习', '學習', true));
        self::assertFalse(ReviewKit::searchMatches('학교', '한국', false));
    }
}
