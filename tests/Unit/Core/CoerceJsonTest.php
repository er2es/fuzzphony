<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Core;

use Fuzzphony\Core\Support\Coerce;
use PHPUnit\Framework\TestCase;

final class CoerceJsonTest extends TestCase
{
    public function testDecodesValidJsonToArrays(): void
    {
        self::assertSame(['a' => [1, 2]], Coerce::json('{"a":[1,2]}'));
    }

    public function testInvalidOrEmptyJsonIsNullNotAnException(): void
    {
        self::assertNull(Coerce::json(''));
        self::assertNull(Coerce::json('{not json'));
    }
}
