<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Bundle\Command\SchemaCommand;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Sync\ReindexOptions;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Sql\ContainsSql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `contains` on an index that is in use: turned on, asked for other fields, turned off again. The apply builds the index the definition
 * needs and drops the other one; the documents follow with the reindex, and until then a document may be missed, but is never wrong.
 */
final class ContainsUpgradeTest extends TestCase
{
    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->drop();
        $this->connection->execute('CREATE TABLE fz_cu_doc (id integer PRIMARY KEY, name text NOT NULL, secret text NOT NULL, note text)');
        $this->connection->execute("INSERT INTO fz_cu_doc VALUES (1, 'Wagner', 'zanzibar walrus', 'green kettle'), (2, 'Garner', 'plain words', NULL), (3, 'Ágnes', 'plain words', 'a kettle, a signet')");
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->drop();
    }

    private function drop(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_cu_doc, fuzzphony_cu, fuzzphony_cu__next, fuzzphony_cu__changes, fuzzphony_cu__vocab CASCADE');
    }

    /** @param list<string> $contains */
    private function fuzzphony(array $contains, string $nameWeight = 'A', bool $secretFuzzy = true, ?string $granted = null): Fuzzphony
    {
        $definition = IndexDefinition::builder('cu')->fromTable('fz_cu_doc')
            ->field('name', $nameWeight, fuzzy: true, contains: in_array('name', $contains, true))
            ->field('secret', 'B', fuzzy: $secretFuzzy, granted: $granted, contains: in_array('secret', $contains, true))
            ->field('note', 'D', contains: in_array('note', $contains, true))
            ->sync('manual')
            ->build();

        return new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$definition]));
    }

    /** What `fuzzphony:schema --apply` prints. */
    private function apply(Fuzzphony $fuzzphony): string
    {
        $tester = new CommandTester(new SchemaCommand($fuzzphony, $this->connection));
        self::assertSame(0, $tester->execute(['--apply' => true], ['interactive' => false]));

        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay(true));
    }

    /** @return list<string> the indexes of the table that find a part of a word */
    private function indexes(): array
    {
        return array_map(static fn(array $row): string => Coerce::str($row['indexname']), $this->connection->fetchAll("SELECT indexname FROM pg_indexes WHERE tablename = 'fuzzphony_cu' AND indexname LIKE '%contains%' ORDER BY indexname"));
    }

    /**
     * @param list<string> $fields
     *
     * @return list<int>
     */
    private function found(Fuzzphony $fuzzphony, array $fields, string $word): array
    {
        $sql = ContainsSql::ids($fuzzphony->definition('cu'), new Names(), [['term' => ':w', 'fields' => $fields]], 'integer');

        return array_map(static fn(array $row): int => Coerce::int($row['id']), $this->connection->fetchAll($sql . ' ORDER BY id', ['w' => $word]));
    }

    /** @return array<string, Check> the errors and warnings of the doctor, by name */
    private static function problems(Fuzzphony $fuzzphony): array
    {
        return array_column($fuzzphony->inspect('cu')->problems(), null, 'name');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTurnedOnThenOtherFieldsThenOff(bool $inPlace): void
    {
        $options = new ReindexOptions(inPlace: $inPlace);
        $off = $this->fuzzphony([]);
        $this->apply($off);
        $off->reindex('cu', $options);
        self::assertSame([], $this->indexes());

        // on: a document written before the reindex is missed until then, one written since is found; the other searches go on
        $on = $this->fuzzphony(['name', 'note']);
        self::assertStringNotContainsString('restart long-running processes', $this->apply($on), 'no process keeps anything about this index');
        self::assertCount(1, $first = $this->indexes());
        self::assertSame([], $this->found($on, ['name', 'note'], 'gne'));
        self::assertSame([1], $on->in('cu')->query('wagnr')->get()->ids());
        $on->refresh('cu', [3]);
        self::assertSame([3], $this->found($on, ['name', 'note'], 'gne'));
        self::assertStringContainsString('reindex', implode(' ', array_map(static fn(Check $c): string => $c->message . ' ' . $c->fix, self::problems($on))), 'the doctor asks for the reindex');
        $on->reindex('cu', $options);
        self::assertSame([1, 3], $this->found($on, ['name', 'note'], 'gne'));
        self::assertSame([1, 3], $this->found($on, ['note'], 'ettl'));
        self::assertSame($first, $this->indexes());
        self::assertSame([], self::problems($on));

        // another set of fields: another index, built before the old one goes
        $less = $this->fuzzphony(['note']);
        $stale = self::problems($less)['Index ' . $first[0]] ?? null;
        self::assertSame(CheckStatus::Error, $stale?->status);
        self::assertSame('STALE (built for other contains fields; no search uses it)', $stale->message);
        self::assertStringContainsString(sprintf('DROP INDEX CONCURRENTLY "public"."%s"', $first[0]), (string) $stale->fix);
        self::assertStringNotContainsString('restart long-running processes', $this->apply($less));
        self::assertCount(1, $second = $this->indexes());
        self::assertNotSame($first, $second);
        self::assertSame([1, 3], $this->found($less, ['note'], 'ettl'), 'the text is there already');
        $less->reindex('cu', $options);
        self::assertSame([1, 3], $this->found($less, ['note'], 'ettl'));
        self::assertSame([], self::problems($less));

        // off: the index goes with the apply, the column with the rebuild
        self::assertStringNotContainsString('restart long-running processes', $this->apply($off));
        self::assertSame([], $this->indexes());
        $off->reindex('cu', $options);
        $left = array_map(static fn(Check $c): string => $c->message, array_values(self::problems($off)));
        self::assertSame($inPlace ? ['Columns no longer in the definition: z_note (harmless, but they waste space).'] : [], $left);
        self::assertSame([1], $off->in('cu')->query('wagnr')->get()->ids());
    }

    /** @return iterable<string, array{non-empty-list<array{list<string>, string, bool}>}> the contains fields, the weight of name, secret typo-tolerant */
    public static function transitions(): iterable
    {
        yield 'the open field' => [[[[], 'A', true], [['name'], 'A', true]]];
        yield 'the open field, the only typo-tolerant one' => [[[[], 'C', false], [['name'], 'C', false]]];
        yield 'the granted field is the primary one' => [[[['name'], 'C', true], [['secret'], 'C', true], [['name', 'secret'], 'C', true]]];
        yield 'both, then the open one' => [[[['name', 'secret'], 'A', true], [['name'], 'A', true]]];
        yield 'both, then none, then the open one' => [[[['name', 'secret'], 'A', true], [[], 'A', false], [['name'], 'A', true]]];
        yield 'the primary field moves' => [[[['name', 'secret'], 'A', true], [['name', 'secret'], 'C', true], [['name'], 'A', false]]];
    }

    /**
     * Whatever the definition was before, and before its reindex too: who may search only the open fields finds nothing by the text of the
     * granted one, with a normal search or with a part of a word.
     *
     * @param non-empty-list<array{list<string>, string, bool}> $steps
     */
    #[DataProvider('transitions')]
    public function testAGrantedFieldIsNeverFoundThroughAnother(array $steps): void
    {
        foreach ($steps as $n => $step) {
            $fuzzphony = $this->fuzzphony($step[0], $step[1], $step[2], 'ROLE_X');
            $this->apply($fuzzphony);
            $this->assertHidden($fuzzphony, $step[0], sprintf('step %d, before the reindex', $n));
            $this->connection->execute("UPDATE fz_cu_doc SET secret = 'zanzibar walrus again' WHERE id = 1");
            $fuzzphony->refresh('cu', [1]);
            $this->assertHidden($fuzzphony, $step[0], sprintf('step %d, after a refresh', $n));
            self::assertSame([1], $fuzzphony->in('cu')->query('wagner')->restrictedToFields('name', 'note')->get()->ids());
        }
        [$contains, $weight, $secretFuzzy] = $steps[count($steps) - 1];
        $fuzzphony = $this->fuzzphony($contains, $weight, $secretFuzzy, 'ROLE_X');
        $fuzzphony->reindex('cu');
        $this->assertHidden($fuzzphony, $contains, 'after the reindex');
        self::assertSame([1], $fuzzphony->in('cu')->query('name:wagnr')->restrictedToFields('name', 'note')->get()->ids());
        if (in_array('name', $contains, true)) {
            self::assertSame([1], $this->found($fuzzphony, ['name'], 'wagn'));
            self::assertSame([1, 3], $this->found($fuzzphony, ['name'], 'GNE'));
        }
        if (in_array('secret', $contains, true)) {
            self::assertSame([1], $this->found($fuzzphony, ['secret'], 'alru'));
        }
    }

    /** @param list<string> $contains */
    private function assertHidden(Fuzzphony $fuzzphony, array $contains, string $when): void
    {
        foreach (['walrus', 'zanzibr', 'name:walrus', 'name:zanzibr'] as $query) {
            self::assertSame([], $fuzzphony->in('cu')->query($query)->restrictedToFields('name', 'note')->get()->ids(), $when . ': ' . $query);
        }
        $open = array_values(array_intersect($contains, ['name', 'note']));
        foreach (['walrus', 'alr', 'zib'] as $word) {
            self::assertSame([], $open === [] ? [] : $this->found($fuzzphony, $open, $word), $when . ': ' . $word);
        }
    }

    public function testAnIndexWithOnlyAContainsFieldNeedsTheTrigramExtension(): void
    {
        $definition = IndexDefinition::builder('cu')->fromTable('fz_cu_doc')->field('name', 'A', contains: true)->sync('manual')->build();
        $fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$definition]));
        $this->connection->execute('DROP EXTENSION IF EXISTS pg_trgm CASCADE');
        try {
            self::assertSame('CREATE EXTENSION IF NOT EXISTS pg_trgm;', (self::problems($fuzzphony)['Extension pg_trgm'] ?? null)?->fix);
        } finally {
            $this->connection->execute('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        }
    }
}
