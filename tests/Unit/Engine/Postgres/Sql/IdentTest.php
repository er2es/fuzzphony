<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Engine\Postgres\Sql;

use Fuzzphony\Core\Exception\InvalidArgument;
use Fuzzphony\Engine\Postgres\Sql\Ident;
use Fuzzphony\Engine\Postgres\Sql\Sql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IdentTest extends TestCase
{
    public function testQuotesAndQualifies(): void
    {
        self::assertSame('"product"', Ident::of('product')->sql());
        self::assertSame('"public"."product"', (string) Ident::of('public.product'));
        self::assertSame('"we""ird"', Ident::of('we"ird')->sql());
        self::assertSame('we"ird', Ident::of('we"ird')->name);
    }

    public function testSqlIdentDelegates(): void
    {
        self::assertSame('"a"."b"', Sql::ident('a.b'));
    }

    /** @return iterable<string, array{string}> */
    public static function invalid(): iterable
    {
        yield 'empty' => [''];
        yield 'empty part' => ['a..b'];
        yield 'trailing dot' => ['a.'];
        yield 'nul byte' => ["a\0b"];
        yield 'too long' => [str_repeat('x', 64)];
    }

    #[DataProvider('invalid')]
    public function testRefusesWhatIsNotAnIdentifier(string $value): void
    {
        $this->expectException(InvalidArgument::class);
        Ident::of($value);
    }
}
