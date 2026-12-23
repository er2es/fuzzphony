<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Core\Definition;

use Fuzzphony\Core\Attribute\Searchable;
use Fuzzphony\Core\Attribute\SearchField;
use Fuzzphony\Core\Definition\ArrayDefinitionLoader;
use Fuzzphony\Core\Definition\AttributeDefinitionLoader;
use Fuzzphony\Core\Definition\IndexBuilder;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Wizard\Export\ArrayExporter;
use Fuzzphony\Core\Wizard\Export\AttributeExporter;
use Fuzzphony\Core\Wizard\Export\BuilderExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContainsFieldFlagTest extends TestCase
{
    private function index(): IndexDefinition
    {
        return IndexDefinition::builder('customers')->fromTable('customers')->field('name', 'A', contains: true)->field('note', 'B')->build();
    }

    public function testBuilderYamlAndAttributeAgree(): void
    {
        self::assertTrue($this->index()->field('name')?->contains);
        self::assertFalse($this->index()->field('note')?->contains, 'opt-in');
        $yaml = new ArrayDefinitionLoader()->load('customers', ['fields' => ['name' => ['weight' => 'A', 'contains' => true], 'note' => 'B']]);
        self::assertTrue($yaml->field('name')?->contains);
        self::assertFalse($yaml->field('note')?->contains);
        $entity = new #[Searchable(name: 'customers', table: 'customers')] class {
            #[SearchField('A', column: 'name', contains: true)]
            public string $name = '';

            #[SearchField]
            public string $note = '';
        };
        $loaded = new AttributeDefinitionLoader()->load($entity::class);
        self::assertTrue($loaded->field('name')?->contains);
        self::assertFalse($loaded->field('note')?->contains);
    }

    public function testTheYamlFlagMustBeABoolean(): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessage('"contains" must be true or false');
        new ArrayDefinitionLoader()->load('customers', ['fields' => ['name' => ['weight' => 'A', 'contains' => 'yes']]]);
    }

    public function testTheExportersWriteTheFlagAndOmitItWhenOff(): void
    {
        $index = $this->index();
        /** @var array{fields: array<string, mixed>} $array */
        $array = new ArrayExporter()->export($index);
        self::assertSame(['weight' => 'A', 'contains' => true], $array['fields']['name']);
        self::assertSame('B', $array['fields']['note']);
        self::assertStringContainsString("->field('name', 'A', contains: true)", new BuilderExporter()->export($index));
        self::assertStringContainsString("->field('note', 'B')", new BuilderExporter()->export($index));
        self::assertStringContainsString("#[SearchField('A', column: 'name', contains: true)]", new AttributeExporter()->export($index));
        self::assertSame(1, substr_count(new AttributeExporter()->export($index), 'contains: true'));
    }

    /** @param \Closure(IndexBuilder): IndexBuilder $field */
    #[DataProvider('refused')]
    public function testItIsRefusedWhereItCannotWork(\Closure $field, string $message): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessage($message);
        $field(IndexDefinition::builder('customers')->fromTable('customers')->language('simple')->field('name', 'A', contains: true))->build();
    }

    /** @return iterable<string, array{\Closure(IndexBuilder): IndexBuilder, string}> */
    public static function refused(): iterable
    {
        yield 'several values' => [
            static fn(IndexBuilder $b): IndexBuilder => $b->field('tags', 'B', many: ['from' => 'tag', 'key' => 'customer_id', 'column' => 'label'], contains: true),
            'Field "tags": "contains" cannot be combined with "many"',
        ];
        yield 'bigram tokens' => [
            static fn(IndexBuilder $b): IndexBuilder => $b->field('name_ja', 'B', analyzer: 'cjk', contains: true),
            'Field "name_ja": "analyzer: cjk" cannot be combined with "contains"',
        ];
    }

    public function testItWorksNextToAFieldOfAnotherKind(): void
    {
        $index = IndexDefinition::builder('customers')->fromTable('customers')->language('simple')
            ->field('name', 'A', fuzzy: true, contains: true)
            ->field('number', 'B', granted: 'ROLE_NUMBER', code: true, contains: true)
            ->field('name_ja', 'C', analyzer: 'cjk')
            ->field('tags', 'D', many: ['from' => 'tag', 'key' => 'customer_id', 'column' => 'label'])
            ->build();

        self::assertSame(['name', 'number'], array_column($index->containsFields(), 'name'));
    }
}
