<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Demo;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../demo/src/Service/DemoFlags.php';

final class DemoFlagsTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string, bool}> */
    public static function cases(): iterable
    {
        foreach (['127.0.0.1', '127.1.2.3', 'localhost', 'LOCALHOST', '::1', '[::1]', '', null] as $bind) {
            yield 'loopback ' . var_export($bind, true) . ' auto' => [null, $bind, true];
            yield 'loopback ' . var_export($bind, true) . ' empty' => ['', $bind, true];
            yield 'loopback ' . var_export($bind, true) . ' auto word' => ['auto', $bind, true];
            yield 'loopback ' . var_export($bind, true) . ' explicit 0' => ['0', $bind, false];
        }
        foreach (['0.0.0.0', '192.168.1.5', '10.0.0.1', '::', '[::]', 'example.com', '1127.0.0.1', '127.0.0.1.evil'] as $bind) {
            yield 'public ' . $bind . ' auto' => [null, $bind, false];
            yield 'public ' . $bind . ' empty' => ['', $bind, false];
            yield 'public ' . $bind . ' explicit 1' => ['1', $bind, true];
            yield 'public ' . $bind . ' explicit 0' => ['0', $bind, false];
        }
        yield 'true word' => ['true', '0.0.0.0', true];
        yield 'off word' => [' Off ', '127.0.0.1', false];
    }

    #[DataProvider('cases')]
    public function testResolve(?string $value, ?string $bind, bool $expected): void
    {
        self::assertSame($expected, \App\Service\DemoFlags::resolve($value, $bind));
    }
}
