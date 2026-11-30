<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Core\Wizard;

use Fuzzphony\Core\Definition\ArrayDefinitionLoader;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Wizard\Export\ArrayExporter;
use Fuzzphony\Core\Wizard\Export\AttributeExporter;
use Fuzzphony\Core\Wizard\Export\BuilderExporter;
use PHPUnit\Framework\TestCase;

/** A composite id and a composite watch key survive every exporter (the array shape reads back as the same definition). */
final class CompositeExportersTest extends TestCase
{
    private static function index(): IndexDefinition
    {
        return IndexDefinition::builder('lines')->fromTable('order_line', ['order_id', 'line_no'])->idType(['order_id' => 'int', 'line_no' => 'int'])
            ->watch('order_line_tag', 'SELECT :order_id, :line_no', ['order_id', 'line_no'])
            ->watch('orders', 'SELECT order_id, line_no FROM order_line WHERE order_id = :id', 'id', ['status'])
            ->field('description', 'A')->build();
    }

    public function testTheArrayShapeReadsBackAsTheSameKeyAndWatches(): void
    {
        $array = (new ArrayExporter())->export(self::index());
        $back = (new ArrayDefinitionLoader())->load('lines', $array);

        self::assertIsArray($array['watch']);
        self::assertIsArray($array['watch']['order_line_tag']);
        self::assertSame(['order_id', 'line_no'], $array['watch']['order_line_tag']['key']);
        self::assertSame(['order_id', 'line_no'], $back->source->idColumns());
        self::assertSame(['order_id', 'line_no'], $back->watches[0]->keyColumns);
    }

    public function testTheBuilderCodeNamesTheKeyAndTheWatchKey(): void
    {
        $code = (new BuilderExporter())->export(self::index());

        self::assertStringContainsString("->fromTable('order_line', ['order_id', 'line_no'])", $code);
        self::assertStringContainsString("->watch('order_line_tag', 'SELECT :order_id, :line_no', ['order_id', 'line_no'])", $code);
        self::assertStringContainsString("->watch('orders', 'SELECT order_id, line_no FROM order_line WHERE order_id = :id', columns: ['status'])", $code);
    }

    public function testAttributesCannotExpressACompositeIdSoYamlIsShown(): void
    {
        self::assertFalse((new AttributeExporter())->supports(IndexDefinition::builder('l')->fromTable('order_line', ['order_id', 'line_no'])->field('description', 'A')->build()));
    }
}
