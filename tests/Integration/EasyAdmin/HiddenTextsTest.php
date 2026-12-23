<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Login;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What a user may not see changes nothing in what they find: the rows, their order and their number stay the same when the hidden
 * texts change, whatever is typed. Otherwise a user could test what is in them, one guess at a time.
 */
final class HiddenTextsTest extends AdminTestCase
{
    #[\Override]
    protected static function prepare(): void
    {
        self::on()->console('fuzzphony:easyadmin', ['--apply' => true]);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string, list<string>, string, list<string>}> list, parameters, user, typed texts, the hidden text, SQL that writes it */
    public static function users(): iterable
    {
        yield 'fields with a permission' => [
            '/admin/guarded-item', [], 'clerk',
            ['mouse', 'mosue', 'lanp', 'keybaord', 'lighting', 'ligthing', 'purchaseNote:mouse', 'purchase_note:mouse', 'MS-1001 mosue'],
            'mouse ' . self::closeTo('mosue', 'lanp', 'ligthing'),
            ['UPDATE ea_item SET purchase_note = :text', 'UPDATE ea_item SET secret_note = :text', 'UPDATE ea_family SET name = :text WHERE deleted'],
        ];
        yield 'search fields of another role' => [
            '/admin/ticket', [], 'clerk',
            ['printer', 'pritner', 'lawsuit', 'lawsiut', 'internalNote:lawsuit'],
            'printer lawsuit ' . self::closeTo('pritner', 'lawsiut'),
            ['UPDATE ea_ticket SET internal_note = :text'],
        ];
        yield 'rows a Doctrine filter hides, listed and associated' => [
            '/admin/item', ['app' => 'not_deleted'], 'boss',
            ['mouse', 'mosue', 'lamp', 'lanp', 'keybaord', 'lighting', 'ligthing', 'ghots', 'fosisls', 'ms-10', 'c++', '1 mosue'],
            'mouse c++ ms-10 ' . self::closeTo('mosue', 'lanp', 'ghots'),
            ['UPDATE ea_item SET product_name = :text WHERE deleted', 'UPDATE ea_item SET details = :text WHERE deleted', 'UPDATE ea_family SET name = :text WHERE deleted', 'UPDATE "order" SET "labelText" = :text WHERE deleted'],
        ];
        yield 'rows of another tenant' => [
            '/admin/invoice', [], 'boss',
            ['hughes', 'huges', 'wagner', 'wagnre', 'katalin wagnre', 'mouse'],
            'mouse hughes wagner ' . self::closeTo('huges', 'wagnre'),
            ["UPDATE ea_invoice SET recipient = :text WHERE owner <> 'boss'"],
        ];
        yield 'rows that a join leaves out' => [
            '/admin/joined-item', [], 'boss',
            ['mouse', 'mosue', 'lanp', 'keybaord'],
            'mouse ' . self::closeTo('mosue', 'lanp', 'keybaord'),
            ['UPDATE ea_item SET product_name = :text WHERE family_id IS NULL OR family_id IN (SELECT id FROM ea_family WHERE deleted)'],
        ];
        yield 'the other kind of the same table' => [
            '/admin/customer', [], 'boss',
            ['hughes', 'huges', 'wagner', 'wagnre', 'timber', 'timbre'],
            'timber ' . self::closeTo('huges', 'wagnre', 'timbre'),
            ["UPDATE ea_party SET name = :text WHERE kind = 'supplier'"],
        ];
    }

    /** The worst text to hide: the mistyped words themselves, and more words that are close to them than Fuzzphony tries. */
    private static function closeTo(string ...$words): string
    {
        return implode(' ', array_map(static fn(string $word): string => $word . ' ' . implode(' ', array_map(static fn(string $letter): string => substr($word, 0, -1) . $letter, range('a', 'k'))), $words));
    }

    /**
     * @param array<string, mixed> $parameters
     * @param list<string>         $typed
     * @param list<string>         $hide
     */
    #[DataProvider('users')]
    public function testHiddenTextsChangeNothing(string $list, array $parameters, string $user, array $typed, string $hidden, array $hide): void
    {
        $listed = [];
        foreach (['', $hidden] as $text) {
            foreach ($hide as $sql) {
                self::database()->execute($sql, ['text' => $text]);
            }
            self::on()->console('fuzzphony:easyadmin', ['--apply' => true]); // it learns the hidden words too
            $answers = [];
            foreach ($typed as $one) {
                $found = self::on()->search($list, $one, $parameters, $user);
                $answers[$one] = sprintf('%d, %d rows: %s; marked: %s', $found->status, $found->total, implode(', ', $found->rows), implode(' ', $found->corrected));
            }
            $listed[] = $answers;
        }

        self::assertSame($listed[0], $listed[1]);
        self::assertDoesNotMatchRegularExpression('/ 0 rows/', $listed[0][$typed[0]] . $listed[0][$typed[1]], 'What the user may see is found.');
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> list, parameters, SQL that adds rows named by a SELECT */
    public static function hiddenRows(): iterable
    {
        yield 'of another tenant' => ['/admin/invoice', [], "INSERT INTO ea_invoice (recipient, owner) SELECT name, '%s' FROM (%s) AS rows (name)"];
        yield 'behind a Doctrine filter' => ['/admin/item', ['app' => 'not_deleted'], "INSERT INTO ea_item (product_name, sku, secret_note, price, active, status, deleted, purchase_note) SELECT name, '', '', 1, true, 'live', '%s' = 'clerk', '' FROM (%s) AS rows (name)"];
    }

    /**
     * More hidden rows than Fuzzphony ranks, more hidden spellings than it tries, and all of them match better.
     *
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('hiddenRows')]
    public function testHiddenRowsChangeNothing(string $list, array $parameters, string $insert): void
    {
        self::rowsChanged();
        $listed = [];
        foreach ([
            'boss' => "VALUES ('Britannica atlas'), ('Photography for beginners'), ('A long story about an orchid shop'), ('Orchid house'), ('A long text about some mouse'), ('Mouse')",
            'clerk' => "SELECT 'britanikka' FROM generate_series(1, 5) UNION ALL SELECT 'Photografisch ' || n FROM generate_series(1, 1100) AS n UNION ALL SELECT 'Orchid' FROM generate_series(1, 1100) UNION ALL SELECT 'mosu' || chr(n) FROM generate_series(ascii('a'), ascii('p')) AS n WHERE chr(n) <> 'e'",
        ] as $owner => $rows) {
            self::database()->execute(sprintf($insert, $owner, $rows));
            self::on()->console('fuzzphony:worker', ['--once' => true]);
            self::on()->console('fuzzphony:easyadmin', ['--apply' => true]); // it learns the hidden words too
            foreach (['orchid', 'orhcid', 'mosue', 'britanikka', 'photografie'] as $typed) {
                $found = self::on()->search($list, $typed, $parameters);
                $listed[$owner][$typed] = sprintf('%d rows: %s; marked: %s', $found->total, implode(', ', $found->rows), implode(' ', $found->corrected));
            }
        }

        self::assertSame($listed['boss'], $listed['clerk']);
        self::assertSame('2 rows: Orchid house, A long story about an orchid shop; marked: orchid', $listed['boss']['orhcid'] ?? null);
        self::assertSame('1 rows: Photography for beginners; marked: photography', $listed['boss']['photografie'] ?? null, 'Too far for a typing mistake: found by its likeness.');
    }

    public function testNoSecretIsIndexedThoughAControllerSearchesIt(): void
    {
        self::assertSame(['name', 'email', 'shippingNote', 'spinner', 'hotplate'], self::on()->state(Login::class)['fields']);
    }

    public function testASecretIsInNoIndex(): void
    {
        $tables = array_column(self::database()->fetchAll("SELECT relname FROM pg_class WHERE relkind = 'r' AND starts_with(relname, 'fuzzphony_easyadmin_')"), 'relname');
        self::assertGreaterThan(20, count($tables));
        foreach ($tables as $table) {
            // a token (no controller names it) and a secret note (a controller does)
            self::assertSame(0, self::database()->fetchValue(sprintf("SELECT count(*) FROM %s AS t WHERE CAST(t AS text) ~* 'hummingbird|quicksilver'", Coerce::str($table))), Coerce::str($table));
        }
    }
}
