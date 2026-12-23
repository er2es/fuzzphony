<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Item;

/**
 * Whatever is wrong with an index, the page is right: EasyAdmin's own search answers with its own rows in its own order. A line in the
 * log and a counter say so, once for every search.
 */
final class FallbackTest extends AdminTestCase
{
    private const string ITEMS = '/admin/item';

    #[\Override]
    protected static function prepare(): void
    {
        self::on()->console('fuzzphony:easyadmin', ['--apply' => true]);
    }

    public function testBeforeTheIndexIsMadeAndFilled(): void
    {
        self::rowsChanged();
        AdminData::drop(self::database());
        AdminData::create(self::off());
        self::assertEasyAdminAnswers();
        self::assertEasyAdminAnswers(['app' => 'transaction']);

        self::on()->console('fuzzphony:schema', ['--apply' => true]);
        self::assertEasyAdminAnswers();

        self::on()->console('fuzzphony:easyadmin', ['--apply' => true]);
        self::assertTheIndexAnswers();
    }

    public function testWhileATransactionHoldsBackAChange(): void
    {
        $other = self::database();
        $other->execute('BEGIN');
        $other->execute("UPDATE ea_item SET price = price WHERE sku = 'PIN-1'");
        self::database()->execute("UPDATE ea_item SET details = 'changed' WHERE sku = 'TV-8011'");
        self::assertEasyAdminAnswers();

        $other->execute('COMMIT');
        self::assertTheIndexAnswers();
    }

    public function testWithADamagedIndex(): void
    {
        $table = self::table();
        self::database()->execute(sprintf('ALTER TABLE %s RENAME COLUMN z_product_name TO damaged', $table));
        self::assertEasyAdminAnswers(typed: ['mouse', 'mosue']); // "c++" is EasyAdmin's condition with a ready index too
        self::assertEasyAdminAnswers(['app' => 'transaction'], ['mouse', 'mosue']); // the failed statement does not take the transaction with it

        self::database()->execute(sprintf('ALTER TABLE %s RENAME COLUMN damaged TO z_product_name', $table));
        self::assertTheIndexAnswers();
        self::assertTheIndexAnswers(['app' => 'transaction']);
    }

    public function testWithoutTheTableOfTheIndex(): void
    {
        self::rowsChanged();
        self::database()->execute(sprintf('DROP TABLE %s CASCADE', self::table()));
        self::assertEasyAdminAnswers();

        self::on()->console('fuzzphony:easyadmin', ['--apply' => true]);
        self::assertTheIndexAnswers();
    }

    /** A list that never gets an index is no reason to warn: the command says why. */
    public function testAListWithoutAnIndexIsNoWarning(): void
    {
        self::on()->log()->lines = [];
        foreach (['/admin/sale', '/admin/truck', '/admin/shipment', '/admin/audit-log'] as $list) {
            self::assertSame(200, self::on()->search($list, 'mouse')->status);
        }
        self::assertSame([], self::warnings());
    }

    /**
     * @param array<string, mixed> $parameters
     * @param list<string>         $typed
     */
    private static function assertEasyAdminAnswers(array $parameters = [], array $typed = ['mouse', 'mosue', 'c++']): void
    {
        foreach ($typed as $text) {
            $own = self::off()->search(self::ITEMS, $text);
            self::on()->log()->lines = [];
            $found = self::on()->search(self::ITEMS, $text, $parameters);

            self::assertSame([200, $own->rows, $own->total], [$found->status, $found->rows, $found->total], $text);
            $warnings = self::warnings();
            self::assertCount(1, $warnings, $text);
            self::assertStringContainsString("EasyAdmin's own search answers", $warnings[0]);
            self::assertStringContainsString(json_encode(Item::class, \JSON_THROW_ON_ERROR), $warnings[0]);
            $counted = array_values((array) preg_grep('/fuzzphony\.easyadmin\.fallback/', self::on()->log()->lines));
            self::assertCount(1, $counted, $text);
            self::assertMatchesRegularExpression('/"index":"easyadmin_item_\w+".*"reason":"[^"]+"/', $counted[0]);
        }
    }

    /** @param array<string, mixed> $parameters */
    private static function assertTheIndexAnswers(array $parameters = []): void
    {
        self::on()->log()->lines = [];
        self::assertEqualsCanonicalizing(['Mouse pad', 'Wired mouse', 'Wireless mouse'], self::on()->search(self::ITEMS, 'mosue', $parameters)->rows);
        self::assertSame([], self::warnings());
    }

    /** @return list<string> */
    private static function warnings(): array
    {
        return array_values((array) preg_grep('/^(debug|info|notice)/', self::on()->log()->lines, PREG_GREP_INVERT));
    }

    private static function table(): string
    {
        $lists = json_decode(self::on()->console('fuzzphony:easyadmin', ['--format' => 'json']), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($lists);
        self::assertIsArray($lists['lists']);
        $index = array_column($lists['lists'], 'index', 'entity')[Item::class];
        self::assertIsString($index);

        return 'fuzzphony_' . $index;
    }
}
