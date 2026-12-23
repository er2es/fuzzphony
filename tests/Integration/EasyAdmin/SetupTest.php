<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use Fuzzphony\Core\Database\PdoConnection;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Contact;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Family;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Item;
use Fuzzphony\Tests\Integration\Bridge\DoctrineTestCase;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** When the index of a list is made, and when it is not. */
final class SetupTest extends AdminTestCase
{
    private const string MISTYPED = 'mosue';
    private const array FOUND = ['Mouse pad', 'Wired mouse', 'Wireless mouse'];
    private const string MISSING = 'not set up: run bin/console fuzzphony:easyadmin --apply';

    #[\Override]
    protected static function prepare(): void
    {
        self::rowsChanged(); // every test begins without an index
    }

    public function testWhileDevelopingTheFirstSearchHasItsIndexMade(): void
    {
        $app = self::app(['easyadmin' => true], 'dev');
        $app->list('/admin/item');
        self::assertSame(self::MISSING, $app->state(Item::class)['state'], 'Nobody has searched yet.');

        self::assertSame([], $app->search('/admin/item', self::MISTYPED)->rows, 'EasyAdmin has answered, nobody has waited.');
        self::assertSame('ready', $app->state(Item::class)['state']);
        self::assertSame(self::MISSING, $app->state(Family::class)['state'], 'Only the list that was searched.');
        self::assertEqualsCanonicalizing(self::FOUND, $app->search('/admin/item', self::MISTYPED)->rows);
    }

    public function testWhileDevelopingALargeTableWaitsForTheCommand(): void
    {
        self::database()->execute("INSERT INTO ea_contact (id, name) SELECT n, 'Another' FROM generate_series(2001, 12000) AS n");
        $app = self::app(['easyadmin' => true], 'dev');
        $app->log()->lines = [];

        self::assertSame(AdminData::CONTACTS, $app->search('/admin/contact', 'common')->total);
        self::assertSame(self::MISSING, $app->state(Contact::class)['state']);
        self::assertCount(1, (array) preg_grep('/^notice: .*fuzzphony:easyadmin --apply/', $app->log()->lines));
    }

    /** 100,000 rows in total: this table alone would fit, but not after the four rows of the list before it. */
    public function testAMigrationLeavesALargeTableToTheCommand(): void
    {
        self::database()->execute(sprintf("INSERT INTO ea_contact (id, name) SELECT n, 'Another' FROM generate_series(2001, 2000 + %d) AS n", 99_997 - AdminData::CONTACTS));
        $output = self::on()->console('doctrine:migrations:migrate');

        self::assertMatchesRegularExpression('/^Fuzzphony, EasyAdmin search: easyadmin_contact: .*too large.*\. Run bin\/console fuzzphony:easyadmin --apply/m', $output);
        self::assertSame(1, substr_count($output, 'fuzzphony:easyadmin --apply'));
        self::assertSame(self::MISSING, self::on()->state(Contact::class)['state']);
        self::assertSame(AdminData::CONTACTS, self::on()->search('/admin/contact', 'common')->total);
        self::assertSame('ready', self::on()->state(Item::class)['state'], 'The small tables after it have their index.');
    }

    /** The table has its index, but is too large for a migration to look at: a database user added since saves rows all the same. */
    public function testAMigrationLetsANewUserSaveToALargeTable(): void
    {
        self::on()->console('fuzzphony:easyadmin', ['--apply' => true]);
        self::database()->execute("INSERT INTO ea_contact (id, name) SELECT n, 'Another' FROM generate_series(10001, 110001) AS n");
        self::dropUser();
        self::database()->execute(sprintf("CREATE ROLE %s LOGIN PASSWORD '%s'", AdminKernel::role('added'), Coerce::str(DoctrineTestCase::dbalParams(PostgresTestCase::dsn())['password'] ?? '')));
        self::database()->execute('GRANT SELECT, UPDATE ON ea_contact TO ' . AdminKernel::role('added'));
        try {
            self::on()->console('doctrine:migrations:migrate');
            $user = PdoConnection::fromDsn((string) preg_replace('/user=[^;]*/', 'user=' . AdminKernel::role('added'), PostgresTestCase::dsn()));
            self::assertSame(1, $user->execute("UPDATE ea_contact SET name = 'Saved' WHERE id = 1"));
        } finally {
            unset($user);
            self::dropUser();
        }
    }

    /** An application that has another list, or none: the index may be that of another application on this database. */
    public function testAMigrationRemovesNoIndex(): void
    {
        self::on()->console('fuzzphony:easyadmin', ['--apply' => true]);
        foreach (['auto', 'migrations'] as $setup) {
            $other = self::app(['easyadmin' => ['exclude' => [Item::class], 'setup' => $setup]]);
            $output = $other->console('doctrine:migrations:migrate');

            self::assertMatchesRegularExpression('/^Fuzzphony, EasyAdmin search: easyadmin_item_\w+: no list of this application uses it any more. bin\/console fuzzphony:easyadmin --apply removes it/m', $output);
            self::assertSame('ready', self::on()->state(Item::class)['state']);
        }
    }

    private static function dropUser(): void
    {
        if (self::database()->fetchValue('SELECT 1 FROM pg_roles WHERE rolname = :name', ['name' => AdminKernel::role('added')]) !== null) {
            self::database()->execute('DROP OWNED BY ' . AdminKernel::role('added'));
            self::database()->execute('DROP ROLE ' . AdminKernel::role('added'));
        }
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function searchesThatMakeNothing(): iterable
    {
        yield 'on a server' => ['prod', ['easyadmin' => true]];
        yield 'setup: migrations' => ['dev', ['easyadmin' => ['setup' => 'migrations']]];
        yield 'setup: manual' => ['dev', ['easyadmin' => ['setup' => 'manual']]];
    }

    /** @param array<string, mixed> $fuzzphony */
    #[DataProvider('searchesThatMakeNothing')]
    public function testASearchMakesNoIndex(string $environment, array $fuzzphony): void
    {
        $app = self::app($fuzzphony, $environment);
        $app->search('/admin/item', self::MISTYPED);

        self::assertSame(self::MISSING, $app->state(Item::class)['state']);
    }

    /** @return iterable<string, array{array<string, mixed>, string, array<string, mixed>}> */
    public static function commandsThatChangeTheDatabase(): iterable
    {
        yield 'a migration' => [['easyadmin' => true], 'doctrine:migrations:migrate', []];
        yield 'an update of the schema' => [['easyadmin' => true], 'doctrine:schema:update', ['--force' => true]];
        yield 'setup: migrations' => [['easyadmin' => ['setup' => 'migrations']], 'doctrine:migrations:migrate', []];
    }

    /**
     * @param array<string, mixed> $fuzzphony
     * @param array<string, mixed> $input
     */
    #[DataProvider('commandsThatChangeTheDatabase')]
    public function testAMigrationMakesTheMissingIndexes(array $fuzzphony, string $command, array $input): void
    {
        $app = self::app($fuzzphony, 'dev');
        $output = $app->console($command, $input);

        self::assertMatchesRegularExpression('/^Fuzzphony, EasyAdmin search: easyadmin_family: 6 rows indexed$/m', $output);
        self::assertSame('ready', $app->state(Item::class)['state']);
        self::assertEqualsCanonicalizing(self::FOUND, $app->search('/admin/item', self::MISTYPED)->rows);
        self::assertStringNotContainsString('EasyAdmin', $app->console($command, $input), 'The second time there is nothing to do.');
    }

    public function testANewDatabaseGetsItsIndexesWithItsTables(): void
    {
        AdminData::drop(self::database());
        self::assertStringContainsString('easyadmin_family: 0 rows indexed', self::on()->console('doctrine:schema:create'));

        self::assertSame('ready', self::on()->state(Item::class)['state']);
        self::database()->execute("INSERT INTO ea_contact (id, name) VALUES (1, 'Abernathy')");
        self::on()->log()->lines = [];
        self::assertSame(['Abernathy'], self::on()->search('/admin/contact', 'abernahty')->rows, 'The first row of all is found by the index.');
        self::assertSame([], preg_grep('/^warning/', self::on()->log()->lines));
    }

    /** @return iterable<string, array{array<string, mixed>, string, array<string, mixed>, 3?: int}> */
    public static function commandsThatChangeNothing(): iterable
    {
        yield 'a dry run' => [['easyadmin' => true], 'doctrine:migrations:migrate', ['--dry-run' => true]];
        yield 'a migration written to a file' => [['easyadmin' => true], 'doctrine:migrations:migrate', ['--write-sql' => 'migration.sql']];
        yield 'a failed migration' => [['easyadmin' => true], 'doctrine:migrations:migrate', ['--fail' => true], 1];
        yield 'the SQL of an update' => [['easyadmin' => true], 'doctrine:schema:update', ['--dump-sql' => true]];
        yield 'another command' => [['easyadmin' => true], 'about', []];
        yield 'setup: manual' => [['easyadmin' => ['setup' => 'manual']], 'doctrine:migrations:migrate', []];
    }

    /**
     * @param array<string, mixed> $fuzzphony
     * @param array<string, mixed> $input
     */
    #[DataProvider('commandsThatChangeNothing')]
    public function testNoIndexAfterACommandThatHasChangedNothing(array $fuzzphony, string $command, array $input, int $exitCode = 0): void
    {
        $app = self::app($fuzzphony, 'dev');

        self::assertStringNotContainsString('Fuzzphony, EasyAdmin search', $app->console($command, $input, $exitCode));
        self::assertSame(self::MISSING, $app->state(Item::class)['state']);
    }

    /** One broken table takes neither the migration nor the other lists with it. */
    public function testAFailureIsPrintedAndTheMigrationHasSucceeded(): void
    {
        self::database()->execute('DROP TABLE ea_memo CASCADE');
        $output = self::on()->console('doctrine:migrations:migrate');

        self::assertMatchesRegularExpression('/^Fuzzphony, EasyAdmin search: easyadmin_memo: failed: .*ea_memo/m', $output);
        self::assertSame('ready', self::on()->state(Item::class)['state']);
    }

    /** Fuzzphony's tables are not in the mapping, and Doctrine leaves them alone. */
    public function testAnUpdateOfTheSchemaDoesNotDropTheIndexes(): void
    {
        self::on()->console('fuzzphony:easyadmin', ['--apply' => true]);

        self::assertStringNotContainsStringIgnoringCase('fuzzphony', self::on()->console('doctrine:schema:update', ['--dump-sql' => true]));
        self::assertSame(0, Coerce::int(self::database()->fetchValue('SELECT count(*) FROM fuzzphony_queue')));
    }
}
