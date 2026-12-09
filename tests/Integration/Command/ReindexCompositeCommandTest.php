<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Command;

use Fuzzphony\Bundle\Command\ReindexCommand;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** fuzzphony:reindex of a composite-id index: the progress line prints a quoted, resumable key and --from takes the escaped key. */
final class ReindexCompositeCommandTest extends TestCase
{
    private \Fuzzphony\Core\Database\Connection $connection;
    private Fuzzphony $fuzzphony;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->connection->execute('DROP TABLE IF EXISTS fz_cli_line, fuzzphony_cli_lines, fuzzphony_cli_lines__next, fuzzphony_cli_lines__changes, fuzzphony_cli_lines__vocab CASCADE');
        $this->connection->execute('CREATE TABLE fz_cli_line (tenant text NOT NULL, no integer NOT NULL, label text NOT NULL, PRIMARY KEY (tenant, no))');
        $this->connection->execute("INSERT INTO fz_cli_line VALUES ('a|b', 1, 'one'), ('a|b', 2, 'two'), ('c', 1, 'three'), ('c', 2, 'four')");
        $index = IndexDefinition::builder('cli_lines')->fromTable('fz_cli_line', ['tenant', 'no'])->idType(['tenant' => 'string', 'no' => 'int'])->field('label', 'A')->sync('manual')->build();
        $this->fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$index]));
        $this->fuzzphony->schema()->apply($this->connection);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_cli_line, fuzzphony_cli_lines, fuzzphony_cli_lines__next, fuzzphony_cli_lines__changes, fuzzphony_cli_lines__vocab CASCADE');
    }

    public function testTheResumeHintIsAQuotedEscapedKeyThatFromAccepts(): void
    {
        $tester = new CommandTester(new ReindexCommand($this->fuzzphony));
        self::assertSame(Command::SUCCESS, $tester->execute(['index' => 'cli_lines', '--batch' => 2], ['interactive' => false]), $tester->getDisplay(true));
        self::assertStringContainsString("last id a%7Cb|2 (resume: --from='a%7Cb|2')", $tester->getDisplay(true));

        $resume = new CommandTester(new ReindexCommand($this->fuzzphony));
        self::assertSame(Command::SUCCESS, $resume->execute(['index' => 'cli_lines', '--batch' => 2, '--from' => 'a%7Cb|2'], ['interactive' => false]), $resume->getDisplay(true));
        self::assertStringContainsString('2 documents', $resume->getDisplay(true), 'only the two rows after the key were written');
    }

    public function testAMalformedFromKeyIsRefusedWithAMessage(): void
    {
        $tester = new CommandTester(new ReindexCommand($this->fuzzphony));

        self::assertSame(Command::FAILURE, $tester->execute(['index' => 'cli_lines', '--from' => 'a|b|2'], ['interactive' => false]));
        self::assertStringContainsString('Composite key refused: wrong number of parts (expected 2).', (string) preg_replace('/\s+/', ' ', $tester->getDisplay(true)));
    }
}
