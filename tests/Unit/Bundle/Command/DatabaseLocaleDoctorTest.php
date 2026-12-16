<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\Command;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Engine\Postgres\Inspection\DatabaseLocaleCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The doctor's locale hint: a warning (never an error) when the normaliser can only see ASCII letters. */
final class DatabaseLocaleDoctorTest extends TestCase
{
    /** @return iterable<string, array{string, CheckStatus}> */
    public static function rows(): iterable
    {
        yield 'libc C' => ['c|C|', CheckStatus::Warning];
        yield 'libc POSIX' => ['c|POSIX|', CheckStatus::Warning];
        yield 'libc UTF-8' => ['c|en_US.UTF-8|', CheckStatus::Ok];
        yield 'libc C.UTF-8' => ['c|C.UTF-8|', CheckStatus::Ok];
        yield 'ICU with a C ctype' => ['i|C|und', CheckStatus::Ok];
        yield 'builtin C' => ['b|C|C', CheckStatus::Warning];
        yield 'builtin C.UTF-8' => ['b|C.UTF-8|C.UTF-8', CheckStatus::Ok];
    }

    #[DataProvider('rows')]
    public function testOnlyAnAsciiOnlyLocaleWarns(string $row, CheckStatus $status): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('fetchValue')->willReturn($row);

        $check = new DatabaseLocaleCheck($connection)->check();

        self::assertSame($status, $check->status);
        self::assertSame('Database locale', $check->name);
        if ($status === CheckStatus::Warning) {
            self::assertStringContainsString('docs/production.md', (string) $check->fix);
        }
    }
}
