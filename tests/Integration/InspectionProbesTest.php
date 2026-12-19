<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Engine\Postgres\Inspection\ManyProbe;
use Fuzzphony\Engine\Postgres\Inspection\SourceProbe;
use Fuzzphony\Engine\Postgres\Inspection\WatchCoverage;
use PHPUnit\Framework\TestCase;

/** The zero-row probes of the doctor: what they say when a source or a child table cannot be read, and that a failing clean-up never hides the answer. */
final class InspectionProbesTest extends TestCase
{
    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->tearDown();
        $this->connection->execute('CREATE TABLE ip_owner (id bigint PRIMARY KEY, name text NOT NULL, created timestamptz, weight double precision)');
        $this->connection->execute('CREATE TABLE ip_child (id bigint PRIMARY KEY, owner_id bigint NOT NULL, city text)');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS ip_owner, ip_other, ip_child, fuzzphony_ipm, fuzzphony_ipm__next, fuzzphony_ipm__changes, fuzzphony_ipm__vocab CASCADE');
    }

    private function throwingDropView(): InterceptingConnection
    {
        return new InterceptingConnection($this->connection, execute: static function (string $sql): void {
            if (str_starts_with($sql, 'DROP VIEW IF EXISTS')) {
                throw new \RuntimeException('the connection is gone');
            }
        });
    }

    public function testAWatchCheckOfAnUnreadableSourceSaysItWasNotCheckedAndNeverThrows(): void
    {
        $part = IndexDefinition::builder('ip')->fromQuery('SELECT id, name AS title FROM ip_missing')->field('title', 'A')->watch('ip_owner')->sync('queue')->build();
        $checks = new WatchCoverage($this->throwingDropView(), 'public')->check($part);

        self::assertCount(1, $checks);
        self::assertSame(CheckStatus::Ok, $checks[0]->status);
        self::assertSame('Watches', $checks[0]->name);
        self::assertStringStartsWith('not checked: ', $checks[0]->message);
        self::assertStringContainsString('ip_missing', $checks[0]->message);
    }

    public function testASourceThatCannotBeQueriedIsNamedAndTheCleanUpMayFail(): void
    {
        $index = IndexDefinition::builder('ip')
            ->source('good', 'SELECT id, name AS title FROM ip_owner')
            ->source('bad', 'SELECT id, nope AS title FROM ip_owner')
            ->field('title', 'A')
            ->sync('manual')
            ->build();
        try {
            SourceProbe::assertColumns($this->throwingDropView(), $index);
            self::fail('the broken source must be refused');
        } catch (InvalidDefinition $e) {
            self::assertCount(1, $e->violations);
            self::assertStringStartsWith('Source "bad" cannot be queried: ', $e->violations[0]);
            self::assertStringContainsString('nope', $e->violations[0]);
        }
    }

    public function testASourceMustReturnTheBoostAndRecencyColumnsToo(): void
    {
        $index = IndexDefinition::builder('ip')
            ->source('one', 'SELECT id, name AS title FROM ip_owner')
            ->source('two', 'SELECT id, name AS title, weight, created FROM ip_owner')
            ->field('title', 'A')
            ->boostBy('weight')
            ->recencyBy('created')
            ->sync('manual')
            ->build();
        try {
            SourceProbe::assertColumns($this->connection, $index);
            self::fail('the first source lacks both');
        } catch (InvalidDefinition $e) {
            self::assertCount(2, $e->violations);
            self::assertStringContainsString('Source "one" does not return column "weight" (boost)', $e->violations[0]);
            self::assertStringContainsString('Source "one" does not return column "created" (recency)', $e->violations[1]);
        }
    }

    public function testAChildTableThatIsMissingOrLacksAColumnIsNamed(): void
    {
        $many = static fn(string $from, string $column): IndexDefinition => IndexDefinition::builder('ip')->fromTable('ip_owner')->field('name', 'A')
            ->field('city', 'C', many: ['from' => $from, 'key' => 'owner_id', 'column' => $column])->build();
        try {
            ManyProbe::assertColumns($this->connection, $many('ip_nowhere', 'city'));
            self::fail('a missing child table must be refused');
        } catch (InvalidDefinition $e) {
            self::assertCount(1, $e->violations);
            self::assertStringStartsWith('Field "city": the child table "ip_nowhere" (many.from) cannot be read: ', $e->violations[0]);
            self::assertStringNotContainsString("\n", $e->violations[0], 'the first line of the database message only');
        }
        try {
            ManyProbe::assertColumns($this->connection, $many('ip_child', 'town'));
            self::fail('a missing column must be refused');
        } catch (InvalidDefinition $e) {
            self::assertSame(['Field "city": the child table "ip_child" has no column "town" (many.column).'], $e->violations);
        }
        ManyProbe::assertColumns($this->connection, $many('ip_child', 'city'));
    }
    public function testEverySourceOfAMultiSourceIndexCarriesTheBoostAndTheRecencyColumn(): void
    {
        $this->connection->execute("CREATE TABLE ip_other (id bigint PRIMARY KEY, name text NOT NULL, created timestamptz, weight double precision)");
        $this->connection->execute("INSERT INTO ip_owner VALUES (1, \x27alpha owner\x27, \x272026-01-01\x27, 1.0)");
        $this->connection->execute("INSERT INTO ip_other VALUES (1, \x27alpha other\x27, \x272026-06-01\x27, 5.0)");
        $index = IndexDefinition::builder("ipm")
            ->sourceFromTable("owner", "ip_owner")
            ->sourceFromTable("other", "ip_other")
            ->field("name", "A")
            ->boostBy("weight")
            ->recencyBy("created")
            ->sync("manual")
            ->build();
        $fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$index]));
        $fuzzphony->schema()->apply($this->connection);

        self::assertSame(2, $fuzzphony->reindex("ipm")->written);
        self::assertSame(["other:1", "owner:1"], array_values(array_map(static fn($hit): string => $hit->kind . ":" . $hit->id, $fuzzphony->in("ipm")->query("alpha")->get()->hits)));
    }
}
