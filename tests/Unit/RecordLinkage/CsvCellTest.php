<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\RecordLinkage\Golden\CsvCell;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvCellTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function cells(): iterable
    {
        yield 'hyperlink' => ['=HYPERLINK("x")', '\'=HYPERLINK("x")'];
        yield 'plus' => ['+1', "'+1"];
        yield 'minus' => ['-1', "'-1"];
        yield 'at' => ['@SUM(A1)', "'@SUM(A1)"];
        yield 'tab' => ["\t=1+1", "'\t=1+1"];
        yield 'carriage return' => ["\r=1", "'\r=1"];
        yield 'plain' => ['Kovács', 'Kovács'];
        yield 'empty' => ['', ''];
        yield 'inner' => ['a=b', 'a=b'];
    }

    #[DataProvider('cells')]
    public function testDefuse(string $in, string $out): void
    {
        self::assertSame($out, CsvCell::defuse($in));
    }

    public function testRowDefusesEveryStringButKeepsNumbers(): void
    {
        self::assertSame([7, -3, "'=x", "'@y", '', 1.5], CsvCell::row([7, -3, '=x', '@y', null, 1.5]));
    }
}
