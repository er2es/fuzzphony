<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\Command;

use Fuzzphony\Bundle\Command\DoctorCommand;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Inspection\InspectionReport;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\Inspection\ServerBuildCheck;
use Fuzzphony\Tests\Fixtures\Indexes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** The doctor's musl hint: a warning (never an error) on an -alpine PostgreSQL, an ok line otherwise; additive in text and prometheus output. */
final class ServerBuildDoctorTest extends TestCase
{
    public function testAMuslBuildIsAWarningThatPointsAtTheGlibcRow(): void
    {
        $check = self::check('PostgreSQL 15.8 on x86_64-pc-linux-musl, compiled by gcc (Alpine 13.2.1_git20240309) 13.2.1 20240309, 64-bit');

        self::assertSame(CheckStatus::Warning, $check->status);
        self::assertSame('Server build', $check->name);
        self::assertStringContainsString('docs/benchmarks.md#use-a-glibc-postgresql-image-not--alpine', (string) $check->fix);
    }

    public function testAGlibcBuildIsOk(): void
    {
        self::assertSame(CheckStatus::Ok, self::check('PostgreSQL 15.8 (Debian 15.8-1.pgdg120+1) on x86_64-pc-linux-gnu, compiled by gcc (Debian 12.2.0-14) 12.2.0, 64-bit')->status);
    }

    public function testTheDoctorPrintsTheCheckAndTheStrictModeFailsOnIt(): void
    {
        $tester = self::tester('PostgreSQL 15 on x86_64-pc-linux-musl');

        self::assertSame(Command::SUCCESS, $tester->execute([], ['interactive' => false]));
        self::assertMatchesRegularExpression('/!\s+Server build\s+this PostgreSQL is built against musl/', $tester->getDisplay(true));
        self::assertSame(Command::FAILURE, $tester->execute(['--strict' => true], ['interactive' => false]));
    }

    public function testPrometheusGetsTheSameCheckNameAsAnAdditiveLine(): void
    {
        $tester = self::tester('PostgreSQL 15 on x86_64-pc-linux-musl');
        $tester->execute(['--format' => 'prometheus']);

        self::assertStringContainsString('fuzzphony_doctor_check{index="products",check="Server build"} 0', $tester->getDisplay(true));
    }

    private static function check(string $version): Check
    {
        return (new ServerBuildCheck(self::connection($version)))->check();
    }

    private static function connection(string $version): Connection
    {
        $connection = self::createStub(Connection::class);
        $connection->method('fetchValue')->willReturn($version);

        return $connection;
    }

    private static function tester(string $version): CommandTester
    {
        $engine = self::createStub(Engine::class);
        $engine->method('inspect')->willReturnCallback(static fn(IndexDefinition $index): InspectionReport => new InspectionReport($index->name, [Check::ok('Table', 'fine')]));

        return new CommandTester(new DoctorCommand(new Fuzzphony($engine, new IndexRegistry([Indexes::products('manual')])), serverBuild: new ServerBuildCheck(self::connection($version))));
    }
}
