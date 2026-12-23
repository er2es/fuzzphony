<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * What an EasyAdmin application does with a list, once without the bridge and once with it: the same rows in both. With the
 * bridge the mistyped text finds them too, under the same filters, permissions and code of the application.
 */
abstract class ListScenarios extends AdminTestCase
{
    protected const string ITEMS = '/admin/item';

    abstract protected static function admin(): AdminApp;

    /** @return list<string> the typed texts that find the rows of the first one */
    abstract protected static function spellings(string $typed, string $typo): array;

    /**
     * @param list<string>         $expected
     * @param array<string, mixed> $parameters
     */
    protected static function assertFinds(array $expected, string $list, string $typed, string $typo, array $parameters = [], string $user = 'boss'): void
    {
        foreach (static::spellings($typed, $typo) as $text) {
            $found = static::admin()->search($list, $text, $parameters, $user);
            self::assertSame(200, $found->status, $text);
            self::assertEqualsCanonicalizing($expected, $found->rows, $text);
            self::assertSame(count($expected), $found->total, $text);
        }
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: list<string>, 2?: string}> filters, rows, list */
    public static function filters(): iterable
    {
        yield 'text' => [['sku' => ['comparison' => 'like', 'value' => 'KB-300']], ['Compact keyboard', 'Keyboard', 'Mechanical keyboard']];
        yield 'boolean' => [['active' => '0'], []];
        yield 'number' => [['price' => ['comparison' => '<', 'value' => '100']], ['Adapter cable', 'Compact keyboard', 'Keyboard']];
        yield 'numbers between' => [['price' => ['comparison' => 'between', 'value' => '50', 'value2' => '80']], ['Compact keyboard', 'Keyboard']];
        yield 'entity' => [['family' => ['comparison' => '=', 'value' => '2']], ['Compact keyboard', 'Mechanical keyboard']];
        yield 'choice' => [['status' => ['comparison' => '=', 'value' => 'live']], ['Adapter cable', 'Compact keyboard', 'Keyboard', 'Mechanical keyboard']];
        yield 'null' => [['brand' => 'null'], ['Adapter cable', 'Compact keyboard', 'Keyboard']];
        yield 'not null' => [['brand' => 'not_null'], ['Mechanical keyboard']];
        yield 'a date' => [['addedAt' => ['comparison' => '>', 'value' => '2026-04-01T00:00']], ['Compact keyboard']];
        yield 'between two dates' => [['addedAt' => ['comparison' => 'between', 'value' => '2026-02-01T00:00', 'value2' => '2026-06-01T00:00']], ['Compact keyboard', 'Mechanical keyboard']];
        yield 'one of several choices' => [['brand' => ['comparison' => '=', 'value' => ['Logi', 'Keyrox']]], ['Mechanical keyboard'], '/admin/any-terms-item'];
        yield 'none of several choices' => [['brand' => ['comparison' => '!=', 'value' => ['Logi', 'Keyrox']]], ['Adapter cable', 'Compact keyboard', 'Keyboard'], '/admin/any-terms-item'];
        yield 'two filters' => [['brand' => 'null', 'price' => ['comparison' => '>', 'value' => '20']], ['Compact keyboard', 'Keyboard']];
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<string>         $expected
     */
    #[DataProvider('filters')]
    public function testFiltersNarrowTheFoundRows(array $filters, array $expected, string $list = self::ITEMS): void
    {
        self::assertFinds($expected, $list, 'keyboard', 'keybaord', ['filters' => $filters]);
    }

    public function testAFilteredListWithoutATypedTextIsLeftAlone(): void
    {
        self::assertSame(['Mechanical keyboard', 'Mouse pad', 'Wireless mouse'], static::admin()->list(self::ITEMS, ['filters' => ['brand' => 'not_null']])->rows);
    }

    /**
     * @param array<string, string> $sort
     * @param list<string>          $expected
     */
    #[TestWith([['price' => 'DESC'], ['Mechanical keyboard', 'Compact keyboard', 'Keyboard', 'Adapter cable']])]
    #[TestWith([['price' => 'ASC'], ['Adapter cable', 'Keyboard', 'Compact keyboard', 'Mechanical keyboard']])]
    #[TestWith([['productName' => 'DESC'], ['Mechanical keyboard', 'Keyboard', 'Compact keyboard', 'Adapter cable']])]
    public function testTheClickedColumnDecidesTheOrder(array $sort, array $expected): void
    {
        foreach (static::spellings('keyboard', 'keybaord') as $text) {
            self::assertSame($expected, static::admin()->search(self::ITEMS, $text, ['sort' => $sort])->rows, $text);
        }
    }

    public function testAnUnsearchedListKeepsItsOrder(): void
    {
        self::assertSame(['Brass bell', 'Brass bell', 'Copper kettle', 'Brass bell'], static::admin()->list('/admin/archived-item')->rows);
        self::assertSame(['4', '3', '2', '1'], static::admin()->list('/admin/archived-item')->ids);
    }

    public function testEveryRowIsOnExactlyOnePage(): void
    {
        foreach (static::spellings('common', 'comon') as $text) {
            $seen = [];
            for ($page = 1; $page <= 11; ++$page) {
                $found = static::admin()->search('/admin/contact', $text, ['page' => $page]);
                self::assertSame(AdminData::CONTACTS, $found->total, $text);
                self::assertCount(100, $found->ids, $text);
                $seen = [...$seen, ...$found->ids];
            }
            self::assertCount(AdminData::CONTACTS, array_unique($seen), $text);
        }
    }

    public function testTheLastPageOfASortedList(): void
    {
        foreach (static::spellings('common', 'comon') as $text) {
            $found = static::admin()->search('/admin/contact', $text, ['sort' => ['name' => 'DESC'], 'page' => 11]);
            self::assertSame(AdminData::CONTACTS, $found->total, $text);
            self::assertSame('Common contact 0100', $found->rows[0], $text);
            self::assertSame('Common contact 0001', $found->rows[99], $text);
        }
    }

    public function testTheAutocompleteOfAnAssociation(): void
    {
        $browser = static::admin()->browser();
        $url = $browser->request('GET', self::ITEMS . '/new')->filter('select[data-ea-autocomplete-endpoint-url]')->attr('data-ea-autocomplete-endpoint-url');
        foreach (static::spellings('lighting', 'ligthing') as $text) {
            $browser->request('GET', $url . '&' . http_build_query(['query' => $text]));
            self::assertSame(200, $browser->getResponse()->getStatusCode());
            $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($answer);
            self::assertIsArray($answer['results']);
            self::assertSame(['Lighting'], array_column($answer['results'], 'entityAsString'), $text);
        }
    }

    /** @return iterable<string, array{string, array<string, mixed>, list<string>}> */
    public static function applicationCode(): iterable
    {
        $cheap = ['Ammonite lamp', 'Desk lamp', 'Ghost lamp'];
        $pinned = ['Ammonite lamp', 'Desk lamp', 'Floor lamp', 'Ghost lamp', 'Pinned notice'];
        yield 'createIndexQueryBuilder() with andWhere()' => ['/admin/cheap-item', [], $cheap];
        yield 'createIndexQueryBuilder() with orWhere()' => ['/admin/pinned-item', [], $pinned];
        yield 'a listener before the bridge narrows' => [self::ITEMS, ['app' => 'early_narrow'], $cheap];
        yield 'a listener after the bridge narrows' => [self::ITEMS, ['app' => 'late_narrow'], $cheap];
        yield 'a listener before the bridge widens' => [self::ITEMS, ['app' => 'early_widen'], $pinned];
        yield 'a listener after the bridge widens' => [self::ITEMS, ['app' => 'late_widen'], $pinned];
        yield 'a Doctrine filter on the listed entity' => [self::ITEMS, ['app' => 'not_deleted'], ['Ammonite lamp', 'Desk lamp', 'Floor lamp']];
        yield 'one transaction around the request' => [self::ITEMS, ['app' => 'transaction'], ['Ammonite lamp', 'Desk lamp', 'Floor lamp', 'Ghost lamp']];
    }

    /**
     * @param array<string, mixed> $parameters
     * @param list<string>         $expected
     */
    #[DataProvider('applicationCode')]
    public function testTheCodeOfTheApplicationTakesPart(string $list, array $parameters, array $expected): void
    {
        self::assertFinds($expected, $list, 'lamp', 'lanp', $parameters);
    }

    /** @return iterable<string, array{string, string, string, list<string>}> */
    public static function kindsOfLists(): iterable
    {
        yield 'every property of an entity' => ['/admin/family', 'household', 'housheold', ['Household']];
        yield 'a table named like a word of SQL' => ['/admin/tag', 'bestseller', 'bestselelr', ['Bestseller']];
        yield 'an embedded object' => ['/admin/depot', 'győr', 'gyorr', ['North depot']];
        yield 'an id the user types' => ['/admin/voucher', 'summer sale', 'sumemr sale', ['Summer sale']];
        yield 'one kind of a table' => ['/admin/customer', 'wagner', 'wagnre', ['Katalin Wagner']];
        yield 'a text only one kind has' => ['/admin/customer', 'gold', 'gild', ['Walter Hughes']];
        yield 'the other kind of the same table' => ['/admin/supplier', 'wagner', 'wagnre', ['Wagner Timber']];
        yield 'a list narrowed by a join' => ['/admin/joined-item', 'lamp', 'lanp', ['Desk lamp', 'Floor lamp']];
        yield 'both kinds together' => ['/admin/party', 'wagner', 'wagnre', ['Katalin Wagner', 'Wagner Timber']];
        yield 'another entity with the same short name' => ['/admin/archived-item', 'copper', 'coppre', ['Copper kettle']];
        yield 'the id is a ULID' => ['/admin/parcel', 'fragile', 'frgaile', ['Fragile glass']];
        yield 'the id is a UUID' => ['/admin/crate', 'oranges', 'ornages', ['Oranges from Valencia']];
        yield 'the id has a type of the application' => ['/admin/badge', 'watchman', 'watchamn', ['Night watchman']];
        yield 'fields set by the dashboard' => ['/office/review', 'wireless', 'wirelses', ['Fits small hands', 'Fits big hands too']];
        yield 'a controller that needs a request' => ['/admin/memo', 'shopping', 'shoping', ['Shopping list']];
        yield 'a controller that asks for the user' => ['/admin/ticket', 'printer', 'pritner', ['Printer is offline']];
        yield 'a query with an own select()' => ['/admin/own-select-item', 'mouse', 'mosue', ['Mouse pad', 'Wired mouse', 'Wireless mouse']];
        yield 'an association' => [self::ITEMS, 'lighting', 'ligthing', ['Desk lamp', 'Floor lamp']];
        yield 'an association of an association' => [self::ITEMS, 'household', 'housheold', ['100% cotton towel', 'Café table', 'Crème brûlée torch', 'Desk lamp', 'Floor lamp', 'Garden bench']];
        yield 'many tags' => [self::ITEMS, 'handmade', 'hanmdade', ['Desk lamp', 'Wireless mouse']];
    }

    /** @param list<string> $expected */
    #[DataProvider('kindsOfLists')]
    public function testEveryKindOfList(string $list, string $typed, string $typo, array $expected): void
    {
        self::assertFinds($expected, $list, $typed, $typo);
    }

    public function testARowWithSeveralMatchingChildrenIsListedOnce(): void
    {
        self::assertFinds(['Wireless mouse'], self::ITEMS, 'fits hands', 'fits hands');
        self::assertFinds(['Wireless mouse'], self::ITEMS, 'mouse fits bestseller', 'mouse fits bestselelr');
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function listsWithoutAnIndex(): iterable
    {
        yield 'numbers only' => ['/admin/sale', '42', ['1']];
        yield 'inheritance over two tables' => ['/admin/truck', 'gravel', ['Gravel']];
        yield 'another database connection' => ['/admin/shipment', 'rotterdam', ['Rotterdam harbour']];
        // without a search box a text can still be in the URL: EasyAdmin 5 ignores it, 4 searches
        yield 'the search is switched off' => ['/admin/audit-log', 'login', self::easyAdmin4() ? ['Login by root'] : ['Login by root', 'Settings changed']];
    }

    /** @param list<string> $expected */
    #[DataProvider('listsWithoutAnIndex')]
    public function testAListWithoutAnIndexIsSearchedByEasyAdmin(string $list, string $typed, array $expected): void
    {
        self::assertFinds($expected, $list, $typed, $typed);
    }

    /** EasyAdmin has no list for two id columns. It must not take the rest of the admin with it. */
    public function testAnEntityWithTwoIdColumns(): void
    {
        self::assertSame(500, static::admin()->search('/admin/stock-level', 'shelf')->status);
        self::assertFinds(['Copper kettle'], '/admin/archived-item', 'copper', 'copper');
    }

    /** @return iterable<string, array{string, string, string, list<string>, list<string>}> */
    public static function guardedTexts(): iterable
    {
        yield 'a field' => ['/admin/guarded-item', 'marmaduke', 'marmaudke', ['Floor lamp'], []];
        yield 'a part of its text' => ['/admin/guarded-item', 'armadu', 'armadu', ['Floor lamp'], []];
        yield 'a field whose name says it is secret' => ['/admin/guarded-item', 'quicksilver', 'quicksilver', ['Floor lamp'], []];
        yield 'an association' => ['/admin/guarded-item', 'lighting', 'ligthing', ['Desk lamp', 'Floor lamp'], []];
        yield 'a word that is also in a visible field' => ['/admin/guarded-item', 'mouse', 'mosue', ['Garden bench', 'Mouse pad', 'Wired mouse', 'Wireless mouse'], ['Mouse pad', 'Wired mouse', 'Wireless mouse']];
        yield 'search fields that depend on the user' => ['/admin/ticket', 'lawsuit', 'lawsuit', ['Printer is offline'], []];
    }

    /**
     * @param list<string> $boss
     * @param list<string> $clerk
     */
    #[DataProvider('guardedTexts')]
    public function testAUserFindsNothingByATextTheyMayNotSee(string $list, string $typed, string $typo, array $boss, array $clerk): void
    {
        self::assertFinds($boss, $list, $typed, $typo);
        self::assertFinds($clerk, $list, $typed, $typo, user: 'clerk');
    }

    /** EasyAdmin asks setEntityPermission() after the query. In place of the rows it denies it says that some are not displayed. */
    public function testARowThatIsDeniedIsNotShown(): void
    {
        foreach (static::spellings('lamp', 'lanp') as $text) {
            $found = static::admin()->search('/admin/voted-item', $text);
            self::assertSame(200, $found->status, $text);
            self::assertEqualsCanonicalizing(['Ammonite lamp', 'Desk lamp', 'Floor lamp'], $found->rows, $text);
        }
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function filteredAssociations(): iterable
    {
        yield 'an association' => ['fossils', 'fosisls', ['Ammonite lamp']];
        yield 'a part of its text' => ['ossil', 'ossil', ['Ammonite lamp']];
        yield 'many tags' => ['discontinued', 'discontineud', ['Ammonite lamp']];
    }

    /** @param list<string> $expected without the filter */
    #[DataProvider('filteredAssociations')]
    public function testTheTextOfARowADoctrineFilterHidesFindsNothing(string $typed, string $typo, array $expected): void
    {
        self::assertFinds($expected, self::ITEMS, $typed, $typo);
        self::assertFinds([], self::ITEMS, $typed, $typo, ['app' => 'not_deleted']);
    }

    /** The clerk has an invoice for the "Huges Brothers". The boss does not see it, and finds Walter Hughes with the same mistake. */
    public function testTheRowsOfAnotherTenantAreNotFoundAndDoNotCount(): void
    {
        self::assertFinds(['Walter Hughes'], '/admin/invoice', 'hughes', 'huges');
        self::assertFinds(['Huges Brothers'], '/admin/invoice', 'huges', 'hugse', user: 'clerk');
        self::assertFinds([], '/admin/invoice', 'brothers', 'borthers');
    }

    /** The first controller names every property, the second one the code alone. */
    public function testTwoControllersOfOneEntitySearchTheirOwnFields(): void
    {
        self::assertFinds(['Compact keyboard', 'Keyboard', 'Mechanical keyboard'], '/admin/sku-item', 'KB-300', 'KB-300');
        self::assertFinds([], '/admin/sku-item', 'keyboard', 'keybaord');
        self::assertFinds([], '/admin/review', 'wireless', 'wirelses');
    }

    public function testAMenuItemThatSortsItsList(): void
    {
        $browser = static::admin()->browser();
        $link = $browser->request('GET', self::ITEMS)->filter('a:contains("Most expensive first")')->attr('href');
        foreach (static::spellings('keyboard', 'keybaord') as $text) {
            $page = $browser->request('GET', $link . (str_contains((string) $link, '?') ? '&' : '?') . http_build_query(['query' => $text]));
            $found = Listing::read($browser->getResponse()->getStatusCode(), $page);
            self::assertSame(200, $found->status);
            self::assertEqualsCanonicalizing(['Adapter cable', 'Compact keyboard', 'Keyboard', 'Mechanical keyboard'], $found->rows);
        }
    }

    /** The list is searched, every row is ticked, and the button above the list is clicked. */
    public function testTheFoundRowsAreDeletedTogether(): void
    {
        self::rowsChanged();
        $texts = static::spellings('keyboard', 'keybaord');
        $browser = static::admin()->browser();
        $page = $browser->request('GET', self::ITEMS, ['query' => end($texts)]);
        $button = $page->filter('a.action-batchDelete');
        $browser->request('POST', (string) $button->attr('data-action-url'), [
            'batchActionName' => $button->attr('data-action-name'),
            'entityFqcn' => $button->attr('data-entity-fqcn'),
            'batchActionUrl' => $button->attr('data-action-url'),
            'batchActionCsrfToken' => $button->attr('data-action-csrf-token'),
            'batchActionEntityIds' => $page->filter('input.form-batch-checkbox')->extract(['value']),
        ]);

        self::assertSame(302, $browser->getResponse()->getStatusCode());
        self::assertSame(33, static::admin()->list(self::ITEMS)->total);
        self::assertFinds([], self::ITEMS, 'keyboard', 'keybaord');
    }

    public function testARowIsFoundAsTheAdminSavedIt(): void
    {
        self::rowsChanged();
        $browser = static::admin()->browser();
        $form = $browser->request('GET', self::ITEMS . '/new')->filter('form[name="Item"]')->form();
        $browser->submit($form, ['Item[productName]' => 'Telescope tripod', 'Item[sku]' => 'TE-1', 'Item[price]' => '77']);
        self::assertFinds(['Telescope tripod'], self::ITEMS, 'telescope', 'telecsope');

        $id = static::admin()->search(self::ITEMS, 'telescope')->ids[0];
        $form = $browser->request('GET', self::ITEMS . '/' . $id . '/edit')->filter('form[name="Item"]')->form();
        $browser->submit($form, ['Item[productName]' => 'Binoculars']);
        self::assertFinds(['Binoculars'], self::ITEMS, 'binoculars', 'binoclars');
        self::assertFinds([], self::ITEMS, 'telescope', 'telecsope');

        $token = $browser->request('GET', self::ITEMS)->filter('input[name="token"]')->first()->attr('value');
        $browser->request('POST', self::ITEMS . '/' . $id . '/delete', ['token' => $token]);
        self::assertFinds([], self::ITEMS, 'binoculars', 'binoclars');
    }

    public function testARowIsFoundAsSqlLeftIt(): void
    {
        self::rowsChanged();
        $database = self::database();
        $database->execute("UPDATE ea_family SET name = 'Illumination' WHERE name = 'Lighting'");
        self::assertFinds(['Desk lamp', 'Floor lamp'], self::ITEMS, 'illumination', 'ilumination');
        self::assertFinds([], self::ITEMS, 'lighting', 'ligthing');

        $database->execute('DELETE FROM ea_item_tag');
        self::assertFinds([], self::ITEMS, 'handmade', 'hanmdade');
    }
}
