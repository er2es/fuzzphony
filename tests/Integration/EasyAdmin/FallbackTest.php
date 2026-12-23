<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use Fuzzphony\Core\Support\Coerce;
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
        self::database()->execute("UPDATE ea_item SET details = concat(details, ' changed') WHERE sku = 'TV-8011'");
        self::assertEasyAdminAnswers();

        $other->execute('COMMIT');
        self::assertTheIndexAnswers();
    }

    /** Every search works off some of the waiting changes; the worker all of them, in the background. */
    public function testAfterAnImport(): void
    {
        self::database()->execute("INSERT INTO ea_contact (id, name) SELECT n, 'Imported ' || n FROM generate_series(2001, 5000) AS n");
        self::on()->console('fuzzphony:worker', ['--once' => true]);
        self::assertSame(0, self::database()->fetchValue('SELECT count(*) FROM (SELECT 1 FROM fuzzphony_queue UNION ALL SELECT 1 FROM fuzzphony_watch_log) AS waiting'));

        self::on()->log()->lines = [];
        self::assertSame(3000, self::on()->search('/admin/contact', 'imported')->total);
        self::assertSame([], self::warnings());
        self::database()->execute('DELETE FROM ea_contact WHERE id > 2000');
    }

    public function testWithADamagedIndex(): void
    {
        $table = self::table();
        self::database()->execute(sprintf('ALTER TABLE %s RENAME COLUMN z_product_name TO damaged', $table));
        self::assertEasyAdminAnswers();
        self::assertEasyAdminAnswers(['app' => 'transaction']); // the failed statement does not take the transaction with it

        self::database()->execute(sprintf('ALTER TABLE %s RENAME COLUMN damaged TO z_product_name', $table));
        self::assertTheIndexAnswers();
        self::assertTheIndexAnswers(['app' => 'transaction']);
    }

    public function testWithoutTheTableOfTheIndex(): void
    {
        self::rowsChanged();
        self::database()->execute(sprintf('DROP TABLE %s CASCADE', self::table()));
        self::assertEasyAdminAnswers();
        self::assertSame(1, self::database()->execute("UPDATE ea_item SET details = concat(details, ' changed') WHERE sku = 'TV-8011'"), 'Rows are saved as before.');

        self::on()->console('fuzzphony:easyadmin', ['--apply' => true]);
        self::assertTheIndexAnswers();
    }

    /** Somebody has emptied it, or restored a backup without it. The next row that is saved must not make it look complete. */
    public function testWithAnIndexThatLostItsRows(): void
    {
        self::database()->execute('TRUNCATE ' . self::table());
        self::assertEasyAdminAnswers();
        self::database()->execute("UPDATE ea_item SET details = concat(details, ' changed') WHERE sku = 'TV-8011'");
        self::assertEasyAdminAnswers();

        self::on()->console('fuzzphony:easyadmin', ['--apply' => true]);
        self::assertTheIndexAnswers();
    }

    /** For a database with the C locale a letter is an ASCII letter. Here the function that prepares the texts sees it that way. */
    public function testInADatabaseThatKnowsAsciiLettersOnly(): void
    {
        $function = Coerce::str(self::database()->fetchValue("SELECT pg_get_functiondef(CAST('fuzzphony_norm(text)' AS regprocedure))"));
        self::database()->execute(str_replace('[:alnum:]', 'a-z0-9', $function));
        self::assertEasyAdminAnswers();
        self::assertStringContainsString('ASCII letters only', self::on()->state(Item::class)['state']);

        self::database()->execute($function);
        self::assertTheIndexAnswers();
    }

    /** A very long text is not worth the work: nothing is asked of the index, so nobody notices that it is damaged. */
    public function testAVeryLongTextIsLeftToEasyAdmin(): void
    {
        $words = static fn(int $count, string $separator): string => implode($separator, array_map(static fn(int $n): string => 'e' . $n, range(10, 9 + $count)));
        $asked = [
            $words(32, ' ') => true,
            $words(33, ' ') => false,
            $words(32, ',') => true,
            $words(33, ',') => false,
            '"' . $words(33, ' ') . '"' => false,
            substr(AdminData::longWord(), 0, 255) => true,
            substr(AdminData::longWord(), 0, 256) => false,
        ];
        $table = self::table();
        self::database()->execute(sprintf('ALTER TABLE %s RENAME COLUMN z_product_name TO damaged', $table));
        $noticed = [];
        foreach (array_keys($asked) as $typed) {
            $own = self::off()->search(self::ITEMS, $typed);
            self::on()->log()->lines = [];
            $found = self::on()->search(self::ITEMS, $typed);
            self::assertSame([200, $own->rows, $own->total], [$found->status, $found->rows, $found->total], $typed);
            $noticed[$typed] = self::warnings() !== [];
        }
        self::database()->execute(sprintf('ALTER TABLE %s RENAME COLUMN damaged TO z_product_name', $table));

        self::assertSame($asked, $noticed);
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

    /** @param array<string, mixed> $parameters */
    private static function assertEasyAdminAnswers(array $parameters = []): void
    {
        foreach (['mouse', 'mosue'] as $typed) {
            $own = self::off()->search(self::ITEMS, $typed);
            self::on()->log()->lines = [];
            $found = self::on()->search(self::ITEMS, $typed, $parameters);

            self::assertSame([200, $own->rows, $own->total], [$found->status, $found->rows, $found->total], $typed);
            $warnings = self::warnings();
            self::assertCount(1, $warnings, $typed);
            self::assertStringContainsString("EasyAdmin's own search answers", $warnings[0]);
            self::assertStringContainsString(json_encode(Item::class, \JSON_THROW_ON_ERROR), $warnings[0]);
            $counted = array_values(array_filter(self::on()->log()->lines, static fn(string $line): bool => str_contains($line, 'fuzzphony.easyadmin.fallback')));
            self::assertCount(1, $counted, $typed);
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
        return array_values(array_filter(self::on()->log()->lines, static fn(string $line): bool => preg_match('/^(debug|info|notice):/', $line) !== 1));
    }

    private static function table(): string
    {
        return 'fuzzphony_' . self::on()->state(Item::class)['index'];
    }
}
