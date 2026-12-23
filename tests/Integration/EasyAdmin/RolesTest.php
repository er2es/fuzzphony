<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use Fuzzphony\Core\Database\PdoConnection;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Item;
use Fuzzphony\Tests\Integration\Bridge\DoctrineTestCase;
use Fuzzphony\Tests\Integration\PostgresTestCase;

/** The application, the worker and the setup are different database users, and each has the rights that docs/roles.md gives it. */
final class RolesTest extends AdminTestCase
{
    private const string ITEMS = '/admin/item';
    private const array USERS = ['search', 'worker', 'prices'];
    private const array MICE = ['Mouse pad', 'Wired mouse', 'Wireless mouse'];

    private static function roles(): AdminApp
    {
        return self::app(['easyadmin' => true, 'connections' => ['worker' => 'worker', 'admin' => 'admin']], AdminKernel::ROLES);
    }

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::dropUsers();
        foreach (self::USERS as $user) {
            self::database()->execute(sprintf("CREATE ROLE %s LOGIN PASSWORD '%s'", AdminKernel::role($user), Coerce::str(DoctrineTestCase::dbalParams(PostgresTestCase::dsn())['password'] ?? '')));
        }
    }

    /** The application reads and writes its own tables, and somebody else may change the prices. */
    #[\Override]
    protected static function prepare(): void
    {
        self::database()->execute('GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO ' . AdminKernel::role('search'));
        self::database()->execute('GRANT USAGE ON ALL SEQUENCES IN SCHEMA public TO ' . AdminKernel::role('search'));
        self::database()->execute('GRANT SELECT (sku), UPDATE (price) ON ea_item TO ' . AdminKernel::role('prices'));
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();
        self::dropUsers();
    }

    /** The setup is somebody else's work: until the rights of the new tables are given, the admin works as it did before. */
    public function testNothingBreaksBeforeTheRightsAreGiven(): void
    {
        self::rowsChanged();
        self::assertSame(self::MICE, self::roles()->search(self::ITEMS, 'mouse')->rows);
        self::roles()->console('fuzzphony:easyadmin', ['--apply' => true]);

        self::assertSame(['Mouse pad'], self::roles()->search(self::ITEMS, 'mouse pad')->rows);
        self::assertSame(302, self::save('Telescope tripod'));
        self::assertSame(['Telescope tripod'], self::roles()->search(self::ITEMS, 'telescope')->rows);

        $prices = PdoConnection::fromDsn((string) preg_replace('/user=[^;]*/', 'user=' . AdminKernel::role('prices'), PostgresTestCase::dsn()));
        self::assertSame(1, $prices->execute("UPDATE ea_item SET price = 26 WHERE sku = 'MS-1001'"));
    }

    /**
     * The usual case: the application has one connection, and a deployment runs the commands as the owner of the tables. The doctor,
     * run as the application, says what to run.
     */
    public function testOneConnectionWithFewerRightsThanTheSetup(): void
    {
        self::rowsChanged();
        self::on()->console('fuzzphony:easyadmin', ['--apply' => true]);
        $application = self::app(['easyadmin' => true], AdminKernel::ROLES);
        self::assertSame([], $application->search(self::ITEMS, 'mosue')->rows);

        $index = (string) self::on()->state(Item::class)['index'];
        $report = $application->console('fuzzphony:doctor', ['index' => $index], 1);
        self::assertStringContainsString('SELECT on table "public"."fuzzphony_' . $index . '"', $report);
        self::assertNotSame(0, preg_match_all('/fuzzphony:schema (\w+) --dump-grants --role=(\w+) --to=(\w+)/', $report, $commands, PREG_SET_ORDER));
        foreach ($commands as [, $name, $role, $user]) {
            self::grant($application, ['index' => $name, '--role' => $role, '--to' => $user]);
        }

        self::assertEqualsCanonicalizing(self::MICE, $application->search(self::ITEMS, 'mosue')->rows);
        $application->console('fuzzphony:doctor', ['index' => $index]);
    }

    public function testEveryUserDoesItsTaskWithItsRights(): void
    {
        self::rowsChanged();
        self::roles()->console('fuzzphony:easyadmin', ['--apply' => true]);
        foreach (['search', 'worker'] as $user) {
            self::grant(self::roles(), ['--role' => $user, '--to' => AdminKernel::role($user)]);
        }

        self::roles()->log()->lines = [];
        self::assertEqualsCanonicalizing(self::MICE, self::roles()->search(self::ITEMS, 'mosue')->rows);
        self::assertSame(302, self::save('Telescope tripod'));
        self::assertSame(['Telescope tripod'], self::roles()->search(self::ITEMS, 'telecsope')->rows);
        self::assertSame([], preg_grep('/^(debug|info)/', self::roles()->log()->lines, PREG_GREP_INVERT));
    }

    /**
     * The statements the command prints, run by the owner of the tables.
     *
     * @param array<string, string> $for
     */
    private static function grant(AdminApp $application, array $for): void
    {
        preg_match_all('/^GRANT .+;$/m', $application->console('fuzzphony:schema', ['--dump-grants' => true] + $for), $grants);
        foreach ($grants[0] as $grant) {
            self::database()->execute($grant);
        }
    }

    /** @return int the status of the answer: a redirect to the list */
    private static function save(string $name): int
    {
        $browser = self::roles()->browser();
        $form = $browser->request('GET', self::ITEMS . '/new')->filter('form[name="Item"]')->form();
        $browser->submit($form, ['Item[productName]' => $name, 'Item[sku]' => 'TE-1', 'Item[price]' => '77']);

        return $browser->getResponse()->getStatusCode();
    }

    private static function dropUsers(): void
    {
        $database = self::database();
        foreach (array_map(AdminKernel::role(...), self::USERS) as $user) {
            if ($database->fetchValue('SELECT 1 FROM pg_roles WHERE rolname = :name', ['name' => $user]) !== null) {
                $database->execute('DROP OWNED BY ' . $user);
                $database->execute('DROP ROLE ' . $user);
            }
        }
    }
}
