<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Engine\Postgres\Sql;

use Fuzzphony\Engine\Postgres\Sql\Delete;
use PHPUnit\Framework\TestCase;

final class DeleteTest extends TestCase
{
    public function testItBuildsTheStatementWithAndWithoutAnAlias(): void
    {
        self::assertSame('DELETE FROM "s"."t" WHERE a = :a', Delete::where('"s"."t"', 'a = :a'));
        self::assertSame('DELETE FROM "s"."t" AS v WHERE v.w = :w', Delete::where('"s"."t"', 'v.w = :w', 'v'));
    }
}
