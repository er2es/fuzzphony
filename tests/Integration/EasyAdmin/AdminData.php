<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use Doctrine\ORM\Tools\SchemaTool;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Address;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\ApiToken;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Archive\Item as ArchivedItem;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\AuditLog;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Customer;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Depot;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Family;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Invoice;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Item;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Login;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Memo;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Review;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Sale;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\StockLevel;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Supplier;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Tag;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Ticket;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Truck;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Voucher;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Ids\Badge;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Ids\BadgeNumber;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Ids\Crate;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Ids\Parcel;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Remote\Shipment;
use Fuzzphony\Tests\Integration\Bridge\EntitySourceTest;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/** The tables and rows behind the lists. The rows of a list are named in the tests by their first column. */
final class AdminData
{
    public const string BESTSELLER = '1b9d6bcd-bbfd-4b2d-9b5d-ab8dfbbd4bed';
    public const string PARCEL = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
    public const string PARCEL_REFERENCE = '018f2c3e-7b6a-7c1d-8e2f-3a4b5c6d7e8f';
    public const string CRATE = '018f2c3e-7b6a-7c1d-8e2f-3a4b5c6d7e90';

    /** The rows of the big table that share a word: more than Fuzzphony ranks. */
    public const int CONTACTS = 1100;

    public static function create(AdminApp $app): void
    {
        foreach (['default', 'remote'] as $name) {
            $em = $app->entityManager($name);
            $em->clear(); // the ids start again
            new SchemaTool($em)->createSchema($em->getMetadataFactory()->getAllMetadata());
        }
        $em = $app->entityManager();
        foreach (self::rows() as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $em->getConnection()->executeStatement(sprintf("INSERT INTO ea_contact (id, name) SELECT n, 'Common contact ' || lpad(CAST(n AS text), 4, '0') FROM generate_series(1, %d) AS n", self::CONTACTS));
        $remote = $app->entityManager('remote');
        $remote->persist(new Shipment('Rotterdam harbour'));
        $remote->persist(new Shipment('Genoa'));
        $remote->flush();
    }

    public static function drop(Connection $connection): void
    {
        EntitySourceTest::dropTables($connection);
        $connection->execute('DROP SCHEMA IF EXISTS ' . AdminTestCase::OWN_SCHEMA . ' CASCADE');
        foreach ($connection->fetchAll("SELECT format('DROP TABLE %s CASCADE', c.oid::regclass) AS sql FROM pg_class AS c WHERE c.relnamespace = 'public'::regnamespace AND c.relkind = 'r' AND starts_with(c.relname, 'fuzzphony_') UNION ALL SELECT format('DROP FUNCTION %s CASCADE', p.oid::regprocedure) FROM pg_proc AS p WHERE p.pronamespace = 'public'::regnamespace AND p.proname LIKE 'fuzzphony%easyadmin%'") as ['sql' => $sql]) {
            $connection->execute(Coerce::str($sql));
        }
    }

    /** One word of 400 letters. */
    public static function longWord(): string
    {
        return str_repeat('longword', 50);
    }

    /** @return iterable<object> */
    private static function rows(): iterable
    {
        yield $computers = new Family('Computers');
        yield $input = new Family('Input devices', $computers);
        yield $household = new Family('Household', apiToken: 'tok-hummingbird');
        yield $lighting = new Family('Lighting', $household);
        yield $garden = new Family('Garden furniture', $household);
        yield $fossils = new Family('Fossils', deleted: true);
        yield $bestseller = new Tag(self::BESTSELLER, 'Bestseller');
        yield $handmade = new Tag('6ec0bd7f-11c0-43da-975e-2a8ad9ebae0b', 'Handmade');
        yield $discontinued = new Tag('9b2c3d4e-5f60-4a7b-8c9d-0e1f2a3b4c5d', 'Discontinued', deleted: true);

        $items = [
            $mouse = new Item('Wireless mouse', 'MS-1001', '', 25, $input, 'Silent clicks, two years of battery.', 'Logi'),
            new Item('Wired mouse', 'MS-1002', '', 15, $input, status: 'draft'),
            new Item('Mouse pad', 'MP-2001', '', 9, $input, 'Goes with every mouse.', 'Logi', active: false),
            new Item('Mechanical keyboard', 'KB-3001', '', 120, $input, 'Clicks loudly.', 'Keyrox', addedAt: new \DateTimeImmutable('2026-03-01 08:30:00')),
            new Item('Compact keyboard', 'KB-3002', '', 80, $input, addedAt: new \DateTimeImmutable('2026-05-17 16:45:00')),
            new Item('Adapter cable', 'AC-3100', '', 12, $computers, 'Connects any keyboard.'),
            $desk = new Item('Desk lamp', 'LA-4001', '', 40, $lighting),
            new Item('Floor lamp', 'LA-4002', 'Quicksilver supplier', 90, $lighting, purchaseNote: 'Bought from Marmaduke'),
            new Item('Café table', 'TB-5001', '', 150, $garden),
            new Item('Garden bench', 'TB-5002', '', 230, $garden, purchaseNote: 'A mouse plague in the warehouse'),
            new Item('Crème brûlée torch', 'KT-6001', '', 30, $household),
            new Item('Straßenschild', 'SG-7001', '', 18),
            new Item('Æther speaker', 'SP-7002', '', 60),
            new Item("\u{FB01}ne liner", 'PN-7003', '', 3),
            new Item('100% cotton towel', 'TW-8001', '', 14, $household),
            new Item('snake_case mug', 'MG-8002', '', 8),
            new Item('snakeXcase mug', 'MG-8003', '', 8),
            new Item('Wow! sticker', 'ST-8004', '', 2),
            new Item('Back\\slash poster', 'PO-8005', '', 11),
            new Item("O'Brien chair", 'CH-8006', '', 75),
            new Item('C++ primer', 'BK-8007', '', 35),
            new Item('Size 7 boots', 'BT-8008', '', 65),
            new Item('42 inch screen', 'SC-8009', '', 300),
            new Item('Tray table 1.5 m', 'TB-8010', '', 42),
            new Item('TV stand', 'TV-8011', '', 55),
            new Item('Sofa (left) bed', 'SF-8012', '', 700),
            new Item('Настольная лампа', 'RU-9001', '', 44),
            new Item('Επιτραπέζιο φωτιστικό', 'GR-9002', '', 44),
            new Item('東京タワー模型', 'JP-9003', '', 44),
            new Item("Smile mug \u{1F642}", 'MG-9004', '', 7),
            new Item('PlayStation5 dock', 'DK-9005', '', 70),
            $ammonite = new Item('Ammonite lamp', 'FO-9006', '', 20, $fossils),
            new Item('Ghost lamp', 'GH-9007', '', 21, deleted: true),
            new Item('Pinned notice', 'PIN-1', '', 500),
            new Item('Encyclopedia', 'BK-9008', '', 99, details: implode(' ', array_map(static fn(int $n): string => 'volume' . $n, range(1, 20000))) . ' ' . self::longWord() . ' lastword'),
            new Item('<b>Bold</b> label', 'HT-9009', '', 5),
            new Item('Keyboard', 'KB-3003', '', 50),
        ];
        $mouse->tags->add($bestseller);
        $mouse->tags->add($handmade);
        $desk->tags->add($handmade);
        $ammonite->tags->add($discontinued);
        $mouse->reviews->add(new Review($mouse, 'Fits small hands'));
        $mouse->reviews->add(new Review($mouse, 'Fits big hands too'));
        $desk->reviews->add(new Review($desk, 'Bright enough'));
        yield from $items;

        yield new ArchivedItem('Brass bell');
        yield new ArchivedItem('Copper kettle');
        yield new ArchivedItem('Brass bell');
        yield new ArchivedItem('Brass bell');
        yield new AuditLog('Login by root');
        yield new AuditLog('Settings changed');
        yield new Customer('Walter Hughes', 'Gold');
        yield new Customer('Hugo Walters');
        yield new Customer('Katalin Wagner');
        yield new Supplier('Wagner Timber');
        yield new Supplier('Hughes Metal Works');
        yield new Depot('North depot', new Address('Győr', '9021'));
        yield new Depot('South depot', new Address('Pécs', '7621'));
        yield new Invoice('Walter Hughes', 'boss');
        yield new Invoice('Katalin Wagner', 'boss');
        yield new Invoice('Huges Brothers', 'clerk');
        yield new Login('Alice Walker', 'alice.walker@example.com', new ApiToken('hummingbird'));
        yield new Login('Bob Murphy', 'bob.murphy@example.com');
        yield new Login('Carol Stewart', 'carol.stewart@example.com');
        yield new Memo('Shopping list', ['milk', 'bread'], 'Quentin');
        yield new Memo('Meeting notes', ['budget', 'salary'], 'Beatrix');
        yield new Sale(42);
        yield new Sale(4200);
        yield new Sale(7);
        yield new StockLevel(1, 1, 'Shelf B');
        yield new Ticket('Printer is offline', 'The customer threatens with a lawsuit.');
        yield new Ticket('Screen flickers', 'Refund approved.');
        yield new Truck('ABC-123', 'Gravel');
        yield new Truck('XYZ-987', 'Timber');
        yield new Voucher('SUMMER-250', 'Two for one');
        yield new Voucher('SUMMER-25', 'Summer sale');
        yield new Voucher('WINTER-10', 'Winter sale');
        yield new Parcel(Ulid::fromString(self::PARCEL), Uuid::fromString(self::PARCEL_REFERENCE), 'Fragile glass');
        yield new Parcel(new Ulid(), Uuid::v7(), 'Heavy tools');
        yield new Crate(Uuid::fromString(self::CRATE), 'Oranges from Valencia');
        yield new Crate(Uuid::v4(), 'Lemons from Sicily');
        yield new Badge(new BadgeNumber(7001), 'Night watchman');
        yield new Badge(new BadgeNumber(7002), 'Delivery driver');
    }
}
