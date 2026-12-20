<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Command;

use Fuzzphony\Bundle\Command\SearchLogForgetCommand;
use Fuzzphony\Core\Analytics\SearchRecord;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Tests\Fixtures\Indexes;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SearchLogForgetCommandTest extends TestCase
{
    private Connection $connection;
    private PostgresEngine $engine;
    private Fuzzphony $fz;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->connection->execute('DROP TABLE IF EXISTS fuzzphony_search_log CASCADE');
        $this->engine = new PostgresEngine($this->connection, searchLog: true);
        $this->engine->globalSchema()->apply($this->connection);
        $this->fz = new Fuzzphony($this->engine, new IndexRegistry([Indexes::products('manual')]));
        $this->engine->writeSearchLog([
            new SearchRecord(new \DateTimeImmutable(), 'products', null, 'u-1', 'Zsigmond  Aladar', 1, 1.0, false, ip: '10.0.0.1'),
            new SearchRecord(new \DateTimeImmutable(), 'products', null, 'u-1', 'laptop', 1, 1.0, false, ip: '10.0.0.1'),
            new SearchRecord(new \DateTimeImmutable(), 'products', null, 'u-2', 'zsigmond aladar', 1, 1.0, false, ip: '10.0.0.2'),
            new SearchRecord(new \DateTimeImmutable(), 'products', null, null, 'laptop', 1, 1.0, false),
        ]);
    }

    /** @return list<string> */
    private function queries(): array
    {
        return array_map(\Fuzzphony\Core\Support\Coerce::str(...), array_column($this->connection->fetchAll('SELECT query FROM fuzzphony_search_log ORDER BY id'), 'query'));
    }

    /** @param array<string, mixed> $input */
    private function exec(array $input): CommandTester
    {
        $tester = new CommandTester(new SearchLogForgetCommand($this->fz));
        $tester->execute($input);

        return $tester;
    }

    public function testDryRunCountsAndChangesNothing(): void
    {
        $t = $this->exec(['--user' => 'u-1', '--dry-run' => true]);

        self::assertSame(Command::SUCCESS, $t->getStatusCode());
        self::assertStringContainsString('Dry run: 2 search log records would be deleted', $t->getDisplay());
        self::assertCount(4, $this->queries());
    }

    public function testByUserDeletesOnlyThatPersonAndNeverPrintsTheId(): void
    {
        $t = $this->exec(['--actor' => 'u-1']);

        self::assertStringContainsString('Deleted 2 search log records.', $t->getDisplay());
        self::assertStringNotContainsString('u-1', $t->getDisplay());
        self::assertSame(['zsigmond aladar', 'laptop'], $this->queries());
    }

    public function testQueryMatchesTheNormalisedFormForEveryone(): void
    {
        $t = $this->exec(['--query' => 'zsigmond aladar', '--format' => 'json']);

        self::assertSame('{"dry_run":false,"records":2}', trim($t->getDisplay()));
        self::assertSame(['laptop', 'laptop'], $this->queries());
    }

    public function testTheOldJsonOptionStillWorksButWarns(): void
    {
        $t = $this->exec(['--query' => 'laptop', '--dry-run' => true, '--json' => true]);

        self::assertStringContainsString('{"dry_run":true,"records":2}', $t->getDisplay());
        self::assertStringContainsString('--json option is deprecated, use --format=json', $t->getDisplay());
        $this->expectException(\Symfony\Component\Console\Exception\InvalidOptionException::class);
        $this->exec(['--query' => 'laptop', '--format' => 'xml']);
    }

    public function testFiltersCombineWithAnd(): void
    {
        $this->exec(['--user' => 'u-1', '--query' => 'laptop']);

        self::assertCount(3, $this->queries());
    }

    public function testByIp(): void
    {
        $this->exec(['--ip' => '10.0.0.2']);

        self::assertCount(3, $this->queries());
    }

    public function testNoFilterIsRefused(): void
    {
        $t = $this->exec([]);

        self::assertSame(Command::INVALID, $t->getStatusCode());
        self::assertCount(4, $this->queries());
    }

    public function testEmptyFilterIsRefused(): void
    {
        self::assertSame(Command::INVALID, $this->exec(['--query' => '  '])->getStatusCode());
        self::assertCount(4, $this->queries());
    }

    public function testADatabaseFailureIsReportedWithoutTheDriverText(): void
    {
        $this->connection->execute('DROP TABLE fuzzphony_search_log CASCADE');

        $t = $this->exec(['--user' => 'u-1']);

        self::assertSame(Command::FAILURE, $t->getStatusCode());
        self::assertStringNotContainsString('u-1', $t->getDisplay());
    }
}
