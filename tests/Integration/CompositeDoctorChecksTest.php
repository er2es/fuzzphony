<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Inspection\InspectOptions;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\Inspection\PostgresInspector;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use PHPUnit\Framework\TestCase;

/** The doctor's checks of the key parts of a composite index: padded and case-insensitive types, NULL parts, the longest key, the watch hint. */
final class CompositeDoctorChecksTest extends TestCase
{
    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->drop();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->drop();
    }

    private function drop(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_cdc_item, fz_cdc_brand CASCADE');
        $this->connection->execute('DROP TABLE IF EXISTS fuzzphony_cdc_items, fuzzphony_cdc_items__next, fuzzphony_cdc_items__changes, fuzzphony_cdc_items__vocab CASCADE');
    }

    /** @return list<Check> */
    private function inspect(IndexDefinition $index, bool $deep = false): array
    {
        $fz = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$index]));
        $fz->schema()->apply($this->connection);

        return array_values($fz->inspect($index->name, new InspectOptions(deep: $deep))->checks);
    }

    /** @param list<Check> $checks */
    private static function find(array $checks, string $name, string $contains = ''): Check
    {
        foreach ($checks as $check) {
            if ($check->name === $name && str_contains($check->message, $contains)) {
                return $check;
            }
        }
        self::fail(sprintf('no check "%s" (%s) in %s', $name, $contains, implode(', ', array_map(static fn(Check $c): string => $c->name, $checks))));
    }

    public function testAPaddedCharPartIsAWarningAndTheRowsAreCounted(): void
    {
        $this->connection->execute('CREATE TABLE fz_cdc_item (tenant char(4), no integer NOT NULL, label text NOT NULL, UNIQUE (tenant, no))');
        $this->connection->execute("INSERT INTO fz_cdc_item VALUES ('ab', 1, 'secret value one'), (NULL, 2, 'secret value two'), (NULL, 3, 'secret value three')");
        $checks = $this->inspect(IndexDefinition::builder('cdc_items')->fromTable('fz_cdc_item', ['tenant', 'no'])->idType(['tenant' => 'string', 'no' => 'int'])->field('label', 'A')->sync('manual')->build());

        $padded = self::find($checks, 'Id column', '"tenant" is character');
        self::assertSame(CheckStatus::Warning, $padded->status);
        self::assertStringContainsString('character(n)', $padded->message);
        $nulls = self::find($checks, 'Key parts');
        self::assertSame(CheckStatus::Warning, $nulls->status);
        self::assertStringContainsString('2 source row(s) have a NULL key part', $nulls->message);
        self::assertStringNotContainsString('secret', $nulls->message . $padded->message, 'counts and column names only');
        self::assertSame(CheckStatus::Ok, self::find($checks, 'Key length')->status);
        self::assertStringContainsString('is 4 bytes', self::find($checks, 'Key length')->message, '"ab|1": char(n) loses its padding as text');
    }

    public function testACaseInsensitivePartIsAWarningNotATypeError(): void
    {
        try {
            $this->connection->execute('CREATE EXTENSION IF NOT EXISTS citext');
        } catch (\Throwable) {
            self::markTestSkipped('citext is not available');
        }
        $this->connection->execute('CREATE TABLE fz_cdc_item (code citext NOT NULL, no integer NOT NULL, label text NOT NULL, PRIMARY KEY (code, no))');
        $checks = $this->inspect(IndexDefinition::builder('cdc_items')->fromTable('fz_cdc_item', ['code', 'no'])->idType(['code' => 'string', 'no' => 'int'])->field('label', 'A')->sync('manual')->build());

        $citext = self::find($checks, 'Id column', '"code" is citext');
        self::assertSame(CheckStatus::Warning, $citext->status);
        self::assertStringContainsString('lower("code") AS "code"', (string) $citext->fix);
    }

    public function testAKeyTooLongForAnIndexEntryIsAnError(): void
    {
        $this->connection->execute('CREATE TABLE fz_cdc_item (tenant text NOT NULL, no integer NOT NULL, label text NOT NULL)');
        $this->connection->execute("INSERT INTO fz_cdc_item VALUES (repeat('x', 2100), 1, 'long'), ('short', 2, 'short')");
        $index = IndexDefinition::builder('cdc_items')->fromTable('fz_cdc_item', ['tenant', 'no'])->idType(['tenant' => 'string', 'no' => 'int'])->field('label', 'A')->sync('manual')->build();
        $checks = $this->inspect($index, true);

        $length = self::find($checks, 'Key length');
        self::assertSame(CheckStatus::Error, $length->status);
        self::assertStringContainsString('2102 bytes', $length->message);
        self::assertStringNotContainsString('sample', $length->message, '--deep reads every row');
        self::assertSame(CheckStatus::Ok, self::find($checks, 'Key parts')->status);
    }

    public function testTheBigSourceIsSampled(): void
    {
        $this->connection->execute('CREATE TABLE fz_cdc_item (tenant text NOT NULL, no integer NOT NULL, label text NOT NULL)');
        $this->connection->execute(sprintf("INSERT INTO fz_cdc_item SELECT 't', n, 'x' FROM generate_series(1, %d) AS n", PostgresInspector::KEY_SAMPLE + 5));
        $checks = $this->inspect(IndexDefinition::builder('cdc_items')->fromTable('fz_cdc_item', ['tenant', 'no'])->idType(['tenant' => 'string', 'no' => 'int'])->field('label', 'A')->sync('manual')->build());

        self::assertStringContainsString(sprintf('in a sample of %d rows', PostgresInspector::KEY_SAMPLE), self::find($checks, 'Key parts')->message);
    }

    public function testTheWatchHintOfAnUnwatchedJoinSelectsEveryKeyPart(): void
    {
        $this->connection->execute('CREATE TABLE fz_cdc_brand (id integer PRIMARY KEY, name text NOT NULL)');
        $this->connection->execute('CREATE TABLE fz_cdc_item (tenant text NOT NULL, no integer NOT NULL, label text NOT NULL, brand_id integer, PRIMARY KEY (tenant, no))');
        $index = IndexDefinition::builder('cdc_items')
            ->fromQuery('SELECT i.tenant, i.no, i.label, b.name FROM fz_cdc_item AS i LEFT JOIN fz_cdc_brand AS b ON b.id = i.brand_id', ['tenant', 'no'])
            ->idType(['tenant' => 'string', 'no' => 'int'])->field('label', 'A')->field('name', 'B')
            ->watch('fz_cdc_item', 'SELECT :tenant, :no', ['tenant', 'no'])
            ->sync('trigger')->build();
        $watches = array_values(array_filter($this->inspect($index), static fn(Check $c): bool => $c->name === 'Watches' && str_contains($c->message, 'fz_cdc_brand')));

        self::assertCount(1, $watches);
        self::assertStringContainsString("'SELECT tenant, no FROM", (string) $watches[0]->fix);
    }
}
