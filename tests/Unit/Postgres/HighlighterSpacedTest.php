<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Postgres;

use Fuzzphony\Engine\Postgres\Highlighter;
use PHPUnit\Framework\TestCase;

final class HighlighterSpacedTest extends TestCase
{
    public function testASnippetLongerThanItsOriginalIsReturnedAsItIs(): void
    {
        $spaced = new \ReflectionMethod(Highlighter::class, 'spaced');

        self::assertSame('ab cd', $spaced->invoke(null, 'ab cd', 'ab'), 'ts_headline changed the text: no character can be put back');
        self::assertSame('a-b', $spaced->invoke(null, 'a b', 'a-b'));
        self::assertSame(Highlighter::START . 'a-b' . Highlighter::STOP, $spaced->invoke(null, Highlighter::START . 'a b' . Highlighter::STOP, 'a-b'));
    }
}
