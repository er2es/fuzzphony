<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Core\Definition;

use Fuzzphony\Core\Definition\Analyzer;
use Fuzzphony\Core\Definition\ArrayDefinitionLoader;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidDefinition;
use PHPUnit\Framework\TestCase;

/** ArrayDefinitionLoader: defaults, watch keys, and the shape messages that name the exact option. */
final class ArrayDefinitionLoaderShapeMutationTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     *
     * @return list<string>
     */
    private static function violations(array $config): array
    {
        try {
            new ArrayDefinitionLoader()->load('things', $config + ['fields' => ['name' => 'A']]);
        } catch (InvalidDefinition $e) {
            return $e->violations;
        }
        self::fail('Expected an InvalidDefinition');
    }

    public function testWithoutASourceTheTableIsTheIndexName(): void
    {
        $definition = new ArrayDefinitionLoader()->load('products', ['fields' => ['name' => 'A']]);

        self::assertSame('products', $definition->source->table);
    }

    /** @return iterable<string, array{mixed, string, list<string>}> */
    public static function watchKeys(): iterable
    {
        yield 'one column as text' => ['order_id', 'order_id', []];
        yield 'a list of one column is one column' => [['order_id'], 'order_id', []];
        yield 'a list of two columns is a composite key' => [['order_id', 'line_no'], 'order_id', ['order_id', 'line_no']];
        yield 'a list of three columns' => [['a', 'b', 'c'], 'a', ['a', 'b', 'c']];
        yield 'nothing is the id column' => [null, 'id', []];
    }

    /**
     * @param list<string> $keyColumns
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('watchKeys')]
    public function testAWatchKeyOfAnOverrideIsOneColumnOrACompositeKey(mixed $key, string $keyColumn, array $keyColumns): void
    {
        $base = new ArrayDefinitionLoader()->load('things', ['fields' => ['name' => 'A'], 'sync' => 'manual', 'source' => ['table' => 'things', 'id' => count($keyColumns) > 1 ? $keyColumns : 'id']]);

        $merged = new ArrayDefinitionLoader()->override($base, ['watch' => ['child' => ['ids' => $keyColumns === [] ? 'SELECT :id' : 'SELECT :' . implode(', :', $keyColumns), 'key' => $key]]]);

        self::assertInstanceOf(IndexDefinition::class, $merged);
        $watch = array_slice($merged->watches, -1)[0];
        self::assertSame($keyColumn, $watch->keyColumn);
        self::assertSame($keyColumns, $watch->keyColumns);
    }

    public function testAnIdTypeMapWithANonTextTypeIsNamed(): void
    {
        self::assertSame(
            ['"id_type" must be a type (int, uuid, string) or a map of id part => type (e.g. { order_id: int, line_no: int }), got a map.'],
            self::violations(['id_type' => ['order_id' => 5]]),
        );
    }

    public function testAnAnalyzerMustBeAKnownName(): void
    {
        self::assertSame([], self::okViolations(['language' => 'simple', 'fields' => ['name' => ['weight' => 'A', 'analyzer' => 'cjk']]]));
        self::assertSame(
            ['Field "name" "analyzer" must be one of: ' . implode(', ', array_column(Analyzer::cases(), 'value')) . ', got \'nope\'.'],
            self::violations(['fields' => ['name' => ['weight' => 'A', 'analyzer' => 'nope']]]),
        );
        self::assertSame(
            ['Field "name" "analyzer" must be one of: ' . implode(', ', array_column(Analyzer::cases(), 'value')) . ', got 5.'],
            self::violations(['fields' => ['name' => ['weight' => 'A', 'analyzer' => 5]]]),
        );
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return list<string>
     */
    private static function okViolations(array $config): array
    {
        try {
            new ArrayDefinitionLoader()->load('things', $config);
        } catch (InvalidDefinition $e) {
            return $e->violations;
        }

        return [];
    }

    public function testTheManyKeyIsNamedInItsOwnMessage(): void
    {
        $many = ['from' => 'address', 'key' => 5, 'column' => 'city'];

        self::assertSame(
            ['Field "city" "many" "key" must be a column name or a list of column names (a composite key, e.g. [order_id, line_no]), got 5.'],
            self::violations(['fields' => ['city' => ['weight' => 'A', 'many' => $many]]]),
        );
    }

    public function testTheManyIdMustBeANonEmptyStringOrAListOfThem(): void
    {
        $base = ['from' => 'address', 'key' => 'customer_id', 'column' => 'city'];
        foreach (['', [], [''], ['a', 5]] as $bad) {
            self::assertCount(1, self::violations(['fields' => ['city' => ['weight' => 'A', 'many' => $base + ['id' => $bad]]]]), var_export($bad, true));
        }
        self::assertSame([], self::okViolations(['fields' => ['name' => 'A', 'city' => ['weight' => 'B', 'many' => $base + ['id' => ['a', 'b']]]]]));
    }

    public function testASameRowAsThatIsNotAStringIsRefusedButAStringPassesTheShapeCheck(): void
    {
        $many = ['from' => 'address', 'key' => 'customer_id', 'column' => 'city'];

        $problems = self::violations(['filters' => ['city' => ['many' => $many + ['same_row_as' => 5]]]]);

        self::assertStringContainsString('same_row_as', implode(' ', $problems));
        $named = self::violations(['filters' => ['city' => ['many' => $many + ['same_row_as' => 'nothing']]]]);
        self::assertStringNotContainsString('must be a non-empty string', implode(' ', $named));
    }

    public function testASourcesValueThatIsNoMapIsOneProblemAndNothingElse(): void
    {
        self::assertSame(
            ['"sources" must be a map of source name => { query | query_file | table, watch, entity, id_type } (e.g. sources: { product: { table: product } }), got \'person\'.'],
            self::violations(['sources' => 'person']),
        );
    }

    public function testAnAnalyzerNameIsCaseInsensitive(): void
    {
        self::assertSame([], self::okViolations(['language' => 'simple', 'fields' => ['name' => ['weight' => 'A', 'analyzer' => 'CJK']]]));
    }

    public function testAManyIdListWithABadElementIsRefused(): void
    {
        $base = ['from' => 'address', 'key' => 'customer_id', 'column' => 'city'];

        foreach ([['a', ''], ['a', 5], [1 => 'a']] as $bad) {
            self::assertCount(1, self::violations(['fields' => ['city' => ['weight' => 'A', 'many' => $base + ['id' => $bad]]]]), var_export($bad, true));
        }
    }
}
