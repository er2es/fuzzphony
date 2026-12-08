<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Engine\Postgres\Sql;

use Fuzzphony\Core\Exception\InvalidArgument;
use Fuzzphony\Engine\Postgres\Sql\Op;
use PHPUnit\Framework\TestCase;

final class OpTest extends TestCase
{
    public function testTheClosedSetOfComparisonOperators(): void
    {
        self::assertSame(['=', '<>', '<', '<=', '>', '>='], array_map(static fn(Op $o): string => $o->sql(), Op::cases()));
        foreach (Op::cases() as $op) {
            self::assertSame($op, Op::fromSql($op->sql()));
        }
    }

    public function testRefusesAnythingElse(): void
    {
        $this->expectException(InvalidArgument::class);
        Op::fromSql('= 1 OR 1=1 --');
    }
}
