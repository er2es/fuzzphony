<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\Command;

use Fuzzphony\Bundle\Command\CompositeKeyChecks;
use Fuzzphony\Core\Definition\IndexDefinition;
use PHPUnit\Framework\TestCase;

/** CompositeKeyChecks: which granted fields count as part of the key, which sync modes get the trigger line, which tables are shared. */
final class CompositeKeyChecksMutationTest extends TestCase
{
    /**
     * @param list<IndexDefinition> $all
     *
     * @return list<string>
     */
    private static function messages(IndexDefinition $index, array $all = []): array
    {
        return array_map(static fn($c): string => $c->name . ': ' . $c->message, CompositeKeyChecks::of($index, $all !== [] ? $all : [$index]));
    }

    public function testAGrantedFieldOutsideTheKeyIsNoWarning(): void
    {
        $index = IndexDefinition::builder('a')->fromTable('order_line', ['order_id', 'line_no'])->sync('manual')->field('note', 'A', granted: 'ROLE_X')->field('title', 'B')->build();

        self::assertSame(['Composite key: id (order_id, line_no)'], self::messages($index));
    }

    public function testAKeyPartThatIsNotGrantedIsNoWarning(): void
    {
        $index = IndexDefinition::builder('a')->fromTable('order_line', ['order_id', 'line_no'])->sync('manual')->field('line_no', 'A')->field('secret', 'B', granted: 'ROLE_X')->build();

        self::assertSame(['Composite key: id (order_id, line_no)'], self::messages($index));
    }

    public function testAGrantedFieldIsAKeyPartByItsColumnOrByItsName(): void
    {
        $byColumn = IndexDefinition::builder('a')->fromTable('order_line', ['order_id', 'line_no'])->sync('manual')->field('position', 'A', column: 'line_no', granted: 'ROLE_X')->build();
        $byName = IndexDefinition::builder('b')->fromTable('order_line', ['order_id', 'line_no'])->sync('manual')->field('line_no', 'A', column: 'sort_key', granted: 'ROLE_X')->build();

        self::assertSame(
            ['Composite key: id (order_id, line_no)', 'Composite key: field position is guarded by "granted" but is part of the id: the key stays visible in every hit'],
            self::messages($byColumn),
        );
        self::assertSame(
            ['Composite key: id (order_id, line_no)', 'Composite key: field line_no is guarded by "granted" but is part of the id: the key stays visible in every hit'],
            self::messages($byName),
        );
    }

    public function testOnlyTheQueueAndTriggerModesHaveTheirOwnTriggers(): void
    {
        $line = 'Composite triggers: its own statement-level triggers queue the keys (the shared log is not used); see docs/sync.md#the-write-cost-of-a-composite-key';
        foreach (['queue' => true, 'trigger' => true, 'manual' => false] as $sync => $has) {
            $index = IndexDefinition::builder('a')->fromTable('order_line', ['order_id', 'line_no'])->sync($sync)->field('note', 'A')->build();

            self::assertSame($has ? ['Composite key: id (order_id, line_no)', $line] : ['Composite key: id (order_id, line_no)'], self::messages($index), $sync);
        }
    }

    public function testAnIndexOnAnotherTableIsNotASharedWatch(): void
    {
        $a = IndexDefinition::builder('a')->fromTable('order_line', ['order_id', 'line_no'])->sync('queue')->field('note', 'A')->build();
        $b = IndexDefinition::builder('b')->fromTable('invoice_line', ['invoice_id', 'line_no'])->sync('queue')->field('note', 'A')->build();

        self::assertCount(2, self::messages($a, [$a, $b]));
    }

    public function testATableWatchedTwiceByOneIndexIsReportedOnce(): void
    {
        $a = IndexDefinition::builder('a')->fromTable('order_line', ['order_id', 'line_no'])->sync('queue')->field('note', 'A')->watch('order_line', 'SELECT :order_id, :line_no', ['order_id', 'line_no'])->watch('order_line', 'SELECT :order_id, :line_no WHERE true', ['order_id', 'line_no'])->build();
        $b = IndexDefinition::builder('b')->fromTable('order_line', ['order_id', 'line_no'])->sync('queue')->field('note', 'A')->build();

        $warnings = array_values(array_filter(self::messages($a, [$a, $b]), static fn(string $m): bool => str_contains($m, 'also watched')));

        self::assertSame(['Composite triggers: table order_line is also watched by the composite index(es) b: every write queues keys for each of them (write cost, lock waits)'], $warnings);
    }
}
