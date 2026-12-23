<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Tests\Integration\Bridge\DoctrineTestCase;
use Fuzzphony\Tests\Integration\PostgresTestCase;

/** The application, the worker and the setup are different database users, and each has the rights that docs/roles.md gives it. */
final class RolesTest extends AdminTestCase
{
    private const string ITEMS = '/admin/item';
    private const array USERS = ['search', 'worker'];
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

    /** The application reads and writes its own tables. */
    #[\Override]
    protected static function prepare(): void
    {
        self::database()->execute('GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO ' . AdminKernel::role('search'));
        self::database()->execute('GRANT USAGE ON ALL SEQUENCES IN SCHEMA public TO ' . AdminKernel::role('search'));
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
    }

    public function testEveryUserDoesItsTaskWithItsRights(): void
    {
        self::rowsChanged();
        self::roles()->console('fuzzphony:easyadmin', ['--apply' => true]);
        foreach (self::USERS as $user) {
            preg_match_all('/^GRANT .+;$/m', self::roles()->console('fuzzphony:schema', ['--dump-grants' => true, '--role' => $user, '--to' => AdminKernel::role($user)]), $grants);
            foreach ($grants[0] as $grant) {
                self::database()->execute($grant);
            }
        }

        self::roles()->log()->lines = [];
        self::assertEqualsCanonicalizing(self::MICE, self::roles()->search(self::ITEMS, 'mosue')->rows);
        self::assertSame(302, self::save('Telescope tripod'));
        self::assertSame(['Telescope tripod'], self::roles()->search(self::ITEMS, 'telecsope')->rows);
        self::assertSame([], preg_grep('/^(debug|info)/', self::roles()->log()->lines, PREG_GREP_INVERT));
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
