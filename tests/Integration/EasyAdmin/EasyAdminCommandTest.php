<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Controller\ArchivedItemCrudController;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Controller\ItemCrudController;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Archive\Item as ArchivedItem;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\AuditLog;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Contact;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Depot;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Item;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Memo;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Sale;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\StockLevel;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Truck;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Voucher;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Ids\Parcel;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Remote\Shipment;
use PHPUnit\Framework\Attributes\DataProvider;

/** What `fuzzphony:easyadmin` says about the lists, and what it does with --apply. */
final class EasyAdminCommandTest extends AdminTestCase
{
    private const string COMMAND = 'fuzzphony:easyadmin';
    private const string MISSING = 'not set up: run bin/console fuzzphony:easyadmin --apply';

    /** What the first --apply has printed. */
    private static string $first = '';

    #[\Override]
    protected static function prepare(): void
    {
        self::assertSame(self::MISSING, self::on()->state(Item::class)['state']);
        self::$first = self::on()->console(self::COMMAND, ['--apply' => true]);
    }

    public function testEveryIndexIsMadeAndFilled(): void
    {
        self::assertMatchesRegularExpression('/^easyadmin_family: 6 rows indexed$/m', self::$first);
        self::assertMatchesRegularExpression('/^easyadmin_contact: 1100 rows indexed$/m', self::$first);
        self::assertStringNotContainsString('not set up', self::$first);
    }

    /** Which properties are searched, and whether the index is ready. */
    public function testTheStateOfAList(): void
    {
        $archived = self::on()->state(ArchivedItem::class);
        $item = self::on()->state(Item::class);

        self::assertSame([[ArchivedItemCrudController::class], ['title'], 'ready'], [$archived['controllers'], $archived['fields'], $archived['state']]);
        self::assertContains(ItemCrudController::class, $item['controllers']);
        self::assertSame([], array_diff(['productName', 'sku', 'details', 'family.name', 'family.parent.name', 'tags.label', 'reviews.comment'], $item['fields']));
        self::assertSame(['name', 'address.city', 'address.zip'], self::on()->state(Depot::class)['fields']);
        self::assertStringStartsWith('easyadmin_item_', (string) $item['index']);
        self::assertNotSame($archived['index'], $item['index'], 'Two entities with one short name.');
        self::assertSame('easyadmin_parcel', self::on()->state(Parcel::class)['index']);
    }

    public function testTheStateAsText(): void
    {
        $text = self::on()->console(self::COMMAND);

        self::assertMatchesRegularExpression('/ArchivedItemCrudController\s+index\s+easyadmin_item_\w+\s+fields\s+title\s+state\s+ready\b/', $text);
        self::assertMatchesRegularExpression('/SaleCrudController\s+index\s+-\s+fields\s+state\s+EasyAdmin\'s own search: it has no text property to search\b/', $text);
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function listsWithoutAnIndex(): iterable
    {
        yield 'numbers only' => [Sale::class, 'it has no text property to search'];
        yield 'two id columns' => [StockLevel::class, 'its id is not one plain column'];
        yield 'inheritance over two tables' => [Truck::class, 'Its columns are spread over several tables (JOINED inheritance).'];
        yield 'the search is switched off' => [AuditLog::class, 'the search of its controller is switched off'];
        yield 'another database connection' => [Shipment::class, 'it is not on the database connection "default"'];
    }

    /** @param class-string $entity */
    #[DataProvider('listsWithoutAnIndex')]
    public function testAListWithoutAnIndexSaysWhy(string $entity, string $reason): void
    {
        $list = self::on()->state($entity);

        self::assertSame([null, [], "EasyAdmin's own search: " . $reason], [$list['index'], $list['fields'], $list['state']]);
    }

    public function testWhatIsReadyIsLeftAlone(): void
    {
        $filled = 'SELECT json_agg(ARRAY[index_name, CAST(reindexed_at AS text), CAST(applied_at AS text)] ORDER BY index_name) FROM fuzzphony_meta';
        $before = self::database()->fetchValue($filled);

        self::assertStringNotContainsString('indexed', self::on()->console(self::COMMAND, ['--apply' => true]));
        self::assertStringContainsString('"done":[]', self::on()->console(self::COMMAND, ['--apply' => true, '--format' => 'json']));
        self::assertSame($before, self::database()->fetchValue($filled));
    }

    /** A new word is found when it is typed nearly right. The next run teaches it to the correction of typing mistakes, which finds it better. */
    public function testItLearnsTheWordsOfNewRows(): void
    {
        self::database()->execute("INSERT INTO ea_contact (id, name) VALUES (5001, 'Abernathy'), (5002, 'Quince')");
        $search = static fn(): array => array_map(static fn(string $typed): array => self::on()->search('/admin/contact', $typed)->rows, ['abernahty', 'qunice']);

        self::assertSame([['Abernathy'], []], $search());
        self::on()->console(self::COMMAND, ['--apply' => true]);
        self::assertSame([['Abernathy'], ['Quince']], $search());
    }

    /** An import has written more rows than a search works off: the command does, and says how many wait until it has. */
    public function testItWorksOffAnImport(): void
    {
        self::rowsChanged();
        self::database()->execute("INSERT INTO ea_contact (id, name) SELECT n, 'Imported' FROM generate_series(10001, 40000) AS n");
        $before = self::on()->state(Contact::class);
        self::assertSame(['ready', 30_000], [$before['state'], $before['waiting']]);
        self::assertMatchesRegularExpression('/state\s+ready, 30000 changes are waiting\b/', self::on()->console(self::COMMAND));

        self::assertSame(30_000, self::database()->fetchValue('SELECT count(*) FROM fuzzphony_watch_log'));
        self::on()->console(self::COMMAND, ['--apply' => true]);
        self::assertSame(['ready', 0], [self::on()->state(Contact::class)['state'], self::on()->state(Contact::class)['waiting']]);
        self::assertSame(self::database()->fetchValue('SELECT count(*) FROM ea_contact'), self::database()->fetchValue('SELECT count(*) FROM fuzzphony_easyadmin_contact'));
    }

    /** Two applications on one database, each in its own schema: neither touches the index of the other, and both see every change. */
    public function testTwoApplicationsWithTheirOwnSchemas(): void
    {
        self::rowsChanged();
        self::database()->execute('DROP SCHEMA IF EXISTS ea_second CASCADE');
        $second = self::app(['schema' => 'ea_second', 'easyadmin' => ['exclude' => [Voucher::class]]]);
        try {
            self::assertStringNotContainsString('removed', $second->console(self::COMMAND, ['--apply' => true]));
            self::database()->execute("UPDATE ea_item SET product_name = 'Telescope' WHERE id = 1");
            foreach (['the first' => self::on(), 'the second' => $second] as $name => $app) {
                self::assertSame('ready', $app->state(Item::class)['state']);
                self::assertSame(['Telescope'], $app->search('/admin/item', 'telecsope')->rows, $name);
            }
            self::assertSame('ready', self::on()->state(Voucher::class)['state']);
        } finally {
            self::database()->execute('DROP SCHEMA IF EXISTS ea_second CASCADE');
        }
    }

    /** Fields that have changed and a controller that is gone: here the options change them. */
    public function testChangedDefinitionsAreBroughtUpToDate(): void
    {
        self::rowsChanged();
        $changed = self::app(['easyadmin' => ['language' => 'english', 'exclude' => [Voucher::class]]]);
        self::assertSame(self::MISSING, $changed->state(Item::class)['state']);
        self::assertSame(['Mouse pad', 'Wired mouse', 'Wireless mouse'], $changed->search('/admin/item', 'mouse')->rows, "EasyAdmin's own search answers meanwhile.");

        $output = $changed->console(self::COMMAND, ['--apply' => true]);
        self::assertMatchesRegularExpression('/^easyadmin_family: 6 rows indexed$/m', $output);
        self::assertMatchesRegularExpression('/^easyadmin_voucher: removed, no list uses it any more$/m', $output);
        self::assertSame('ready', $changed->state(Item::class)['state']);
        self::assertSame("EasyAdmin's own search: excluded by the configuration", $changed->state(Voucher::class)['state']);
        self::assertSame(0, Coerce::int(self::database()->fetchValue("SELECT count(*) FROM pg_class WHERE relname LIKE 'fuzzphony\\_easyadmin\\_voucher%'")));
        self::assertStringContainsString('"done":[]', $changed->console(self::COMMAND, ['--apply' => true, '--format' => 'json']));
    }

    /** Fuzzphony itself has changed: the rows need not be read again. */
    public function testAnIndexOfAnOlderVersionIsUpdated(): void
    {
        self::database()->execute("UPDATE fuzzphony_meta SET definition_hash = 'older' WHERE index_name = 'easyadmin_family'");

        self::assertMatchesRegularExpression('/^easyadmin_family: updated$/m', self::on()->console(self::COMMAND, ['--apply' => true]));
    }

    /** One broken table does not keep the other lists from their indexes. */
    public function testAFailureIsPrintedAndCounts(): void
    {
        self::rowsChanged();
        self::database()->execute('DROP TABLE ea_memo CASCADE');
        self::database()->execute("DELETE FROM fuzzphony_meta WHERE index_name IN ('easyadmin_memo', 'easyadmin_voucher')");
        $output = self::on()->console(self::COMMAND, ['--apply' => true], 1);

        self::assertMatchesRegularExpression('/^easyadmin_memo: failed: .*ea_memo/m', $output);
        self::assertSame('ready', self::on()->state(Voucher::class)['state']);
        self::assertSame(self::MISSING, self::on()->state(Memo::class)['state']);
    }

    /** The option is off again. The command is still there: it leaves nothing in the database that saves would go on writing to. */
    public function testSwitchedOffItRemovesWhatItMade(): void
    {
        self::rowsChanged();
        self::assertStringNotContainsString('removed', self::off()->console(self::COMMAND));
        self::assertSame('ready', self::on()->state(Item::class)['state'], 'Nothing happens without --apply.');
        $made = static fn(): array => self::database()->fetchAll("SELECT relname FROM pg_class WHERE relname LIKE 'fuzzphony\\_easyadmin\\_%' UNION ALL SELECT tgname FROM pg_trigger WHERE tgname LIKE 'fuzzphony%' AND tgrelid::regclass::text LIKE 'ea\\_%'");
        self::assertNotSame([], $made());

        self::assertMatchesRegularExpression('/^easyadmin_family: removed, no list uses it any more$/m', self::off()->console(self::COMMAND, ['--apply' => true]));
        self::assertSame([], $made());
        self::assertSame(37, self::database()->execute('UPDATE ea_item SET price = price + 1'));
        self::assertSame(0, self::database()->fetchValue('SELECT count(*) FROM fuzzphony_watch_log'));
        self::assertStringNotContainsString('removed', self::off()->console(self::COMMAND, ['--apply' => true]));
    }

    /** An index of the application for its own pages, over the same table and under a name like ours. */
    public function testAnIndexOfTheApplicationIsLeftAlone(): void
    {
        $app = self::app(['easyadmin' => true, 'indexes' => ['easyadmin_shop' => ['source' => ['table' => 'ea_item'], 'fields' => ['product_name' => ['fuzzy' => true]]]]]);
        $app->console('fuzzphony:schema', ['index' => 'easyadmin_shop', '--apply' => true]);
        $app->console('fuzzphony:reindex', ['index' => 'easyadmin_shop']);

        self::assertStringNotContainsString('easyadmin_shop', $app->console(self::COMMAND, ['--apply' => true]));
        self::assertSame(37, self::database()->fetchValue('SELECT count(*) FROM fuzzphony_easyadmin_shop'));
        self::assertEqualsCanonicalizing(['Mouse pad', 'Wired mouse', 'Wireless mouse'], $app->search('/admin/item', 'mosue')->rows);
        self::assertStringContainsString('easyadmin_shop: removed', self::on()->console(self::COMMAND, ['--apply' => true]), 'Not in the configuration any more.');
    }

    /** Two servers that are deployed at the same moment. */
    public function testOneProcessDoesTheWork(): void
    {
        self::database()->execute("DELETE FROM fuzzphony_meta WHERE index_name = 'easyadmin_voucher'");
        $other = self::database();
        $other->execute("SELECT pg_advisory_lock(hashtextextended('fuzzphony:public:easyadmin', 0))");
        self::assertStringContainsString('another process is making the indexes at this moment', self::on()->console(self::COMMAND, ['--apply' => true]));
        self::assertSame(self::MISSING, self::on()->state(Voucher::class)['state']);

        $other->execute("SELECT pg_advisory_unlock(hashtextextended('fuzzphony:public:easyadmin', 0))");
        self::assertStringContainsString('easyadmin_voucher: ', self::on()->console(self::COMMAND, ['--apply' => true]));
    }
}
