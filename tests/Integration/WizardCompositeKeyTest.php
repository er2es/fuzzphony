<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Definition\ArrayDefinitionLoader;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Wizard\DefinitionSuggester;
use Fuzzphony\Core\Wizard\Export\ArrayExporter;
use Fuzzphony\Core\Wizard\Export\BuilderExporter;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Wizard\PostgresIntrospector;
use PHPUnit\Framework\TestCase;

/** The wizard on a table with a composite primary key, and its exporters round-tripping the composite id. */
final class WizardCompositeKeyTest extends TestCase
{
    public function testACompositePrimaryKeyIsFoundSuggestedExportedAndUsable(): void
    {
        $connection = PostgresTestCase::connect();
        $connection->execute('DROP TABLE IF EXISTS fz_wiz_line CASCADE');
        $connection->execute('CREATE TABLE fz_wiz_line (order_id int NOT NULL, line_no int NOT NULL, description text NOT NULL, PRIMARY KEY (order_id, line_no))');
        $connection->execute("INSERT INTO fz_wiz_line VALUES (10, 1, 'red wireless keyboard'), (10, 2, 'usb cable'), (11, 1, 'wireless mouse')");
        $profile = (new PostgresIntrospector($connection))->describe('fz_wiz_line');
        self::assertSame(['order_id', 'line_no'], $profile->idColumns);
        self::assertNull($profile->primaryKey);

        $index = (new DefinitionSuggester())->suggest($profile, 'wiz_lines')->definition;
        self::assertNotNull($index);
        self::assertSame(['order_id', 'line_no'], $index->source->idColumns());

        $array = (new ArrayExporter())->export($index);
        self::assertIsArray($array['source']);
        self::assertSame(['order_id', 'line_no'], $array['source']['id']);
        self::assertSame(['order_id' => 'int', 'line_no' => 'int'], $array['id_type']);
        $back = (new ArrayDefinitionLoader())->load('wiz_lines', $array);
        self::assertSame(['order_id', 'line_no'], $back->source->idColumns());
        self::assertStringContainsString("->fromTable('fz_wiz_line', ['order_id', 'line_no'])", (new BuilderExporter())->export($index));
        self::assertStringContainsString("->idType(['order_id' => 'int', 'line_no' => 'int'])", (new BuilderExporter())->export($index));

        $fuzzphony = new Fuzzphony(new PostgresEngine($connection), new IndexRegistry([$index]));
        $fuzzphony->schema()->apply($connection);
        self::assertSame(3, $fuzzphony->reindex('wiz_lines')->written);
        self::assertEqualsCanonicalizing(['10|1', '11|1'], $fuzzphony->in('wiz_lines')->query('wireless')->get()->ids());
        $report = $fuzzphony->inspect('wiz_lines');
        self::assertTrue($report->isHealthy());
        self::assertSame([], array_values(array_filter(array_map(static fn($c): string => $c->name, $report->problems()), static fn(string $n): bool => in_array($n, ['Id column', 'Source key'], true))), 'the id parts and the composite primary key are recognised');

        $connection->execute('DROP TABLE fz_wiz_line CASCADE');
    }

    public function testTheDoctorWarnsWhenTheCompositeKeyIsNotUniqueOrInAnotherOrder(): void
    {
        $connection = PostgresTestCase::connect();
        $connection->execute('DROP TABLE IF EXISTS fz_wiz_line3 CASCADE');
        $connection->execute('CREATE TABLE fz_wiz_line3 (a int NOT NULL, b int NOT NULL, name text NOT NULL, PRIMARY KEY (b, a))');
        $connection->execute('INSERT INTO fz_wiz_line3 VALUES (1, 2, \'x\')');
        $swapped = \Fuzzphony\Core\Definition\IndexDefinition::builder('swapped')->fromTable('fz_wiz_line3', ['a', 'b'])->field('name', 'A')->build();
        $fuzzphony = new Fuzzphony(new PostgresEngine($connection), new IndexRegistry([$swapped]));
        $fuzzphony->schema()->apply($connection);

        $messages = array_map(static fn($c): string => $c->message, $fuzzphony->inspect('swapped')->problems());

        self::assertNotSame([], array_filter($messages, static fn(string $m): bool => str_contains($m, 'not in the id\'s column order')));

        (new PostgresEngine($connection))->dropSchema($swapped)->apply($connection);
        $connection->execute('DROP TABLE fz_wiz_line3 CASCADE');
    }

    public function testTheIdOptionNamesTheColumnsAndABadColumnIsRefusedWithANote(): void
    {
        $connection = PostgresTestCase::connect();
        $connection->execute('DROP TABLE IF EXISTS fz_wiz_line2 CASCADE');
        $connection->execute('CREATE TABLE fz_wiz_line2 (tenant text NOT NULL, sku text NOT NULL, name text NOT NULL, added date, UNIQUE (tenant, sku))');
        $profile = (new PostgresIntrospector($connection))->describe('fz_wiz_line2');
        $suggester = new DefinitionSuggester();

        $ok = $suggester->suggest($profile, 'skus', 'english', ['tenant', 'sku'])->definition;
        self::assertSame(['tenant', 'sku'], $ok?->source->idColumns());
        self::assertNull($suggester->suggest($profile)->definition, 'without --id a table without a primary key gets no suggestion');
        foreach ([['tenant', 'nope'], ['tenant', 'added'], ['tenant', 'tenant']] as $bad) {
            $suggestion = $suggester->suggest($profile, 'skus', 'english', $bad);
            self::assertNull($suggestion->definition);
            self::assertNotSame([], $suggestion->notes);
        }

        $connection->execute('DROP TABLE fz_wiz_line2 CASCADE');
    }
}
