<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\EasyAdmin;

use Doctrine\Persistence\ManagerRegistry;
use Fuzzphony\Bundle\Command\EasyAdminCommand;
use Fuzzphony\Bundle\EasyAdmin\AdminIndex;
use Fuzzphony\Bundle\EasyAdmin\AdminIndexes;
use Fuzzphony\Bundle\EasyAdmin\AdminIndexSetup;
use Fuzzphony\Bundle\EasyAdmin\SetupAfterMigration;
use Fuzzphony\Bundle\EasyAdmin\SetupAfterSearch;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\IndexFreshness;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Fingerprint;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\PostgresSchemaGenerator;
use Fuzzphony\Tests\Support\RecordingLogger;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Contracts\Service\ServiceProviderInterface;

/** What is said when an index cannot be made, or takes long; how indexes are made is tested with the real EasyAdmin. */
final class AdminIndexSetupTest extends TestCase
{
    public function testAServerThatIsTooOldIsOneLineOfAFailedCommand(): void
    {
        $connection = self::connection(['server_version_num' => '140012']);
        $command = new CommandTester(new EasyAdminCommand(self::indexes(), self::maker($connection), self::freshness($connection), '4.29.17.0'));

        self::assertSame(Command::FAILURE, $command->execute(['--apply' => true]));
        $printed = (string) preg_replace('/\s+/', ' ', $command->getDisplay());
        self::assertStringContainsString('failed: Fuzzphony needs PostgreSQL 15 or later, and this is PostgreSQL 14. EasyAdmin\'s own search goes on answering', $printed);
        self::assertStringContainsString('[WARNING] EasyAdmin 4.29.17.0 also searches the fields it hides', $printed);
        self::assertStringContainsString('No EasyAdmin CRUD controller was found.', $printed);
    }

    public function testNothingIsRemovedFromADatabaseThatNeverHadAnIndex(): void
    {
        self::assertSame([], self::maker(self::connection([]))->run());
    }

    public function testAnIndexThatTakesLongShowsHowFarItIs(): void
    {
        $index = self::index();
        $connection = self::connection(['AND to_regclass(:sidecar)' => 1]);
        $connection->method('fetchAll')->willReturn([['layout_version' => PostgresSchemaGenerator::LAYOUT_VERSION, 'definition_hash' => Fingerprint::definition($index), 'documents_hash' => '', 'letters' => true, 'empty' => true]]);
        $engine = self::createStub(Engine::class);
        $engine->method('sourceIds')->willReturn([1, 2]);
        $engine->method('refresh')->willReturn(2);
        $lines = [];
        self::maker($connection, $engine, $index, silence: -1)->run(report: static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertSame(['easyadmin_customer: 2 rows so far', 'easyadmin_customer: 2 rows indexed'], $lines);
    }

    public function testAMigrationSucceedsWhateverFailsHere(): void
    {
        $event = new ConsoleTerminateEvent(new Command('doctrine:migrations:migrate'), new ArrayInput([]), $output = new BufferedOutput(), Command::SUCCESS);
        new SetupAfterMigration(self::maker(self::lost()))($event);

        self::assertSame(Command::SUCCESS, $event->getExitCode());
        self::assertSame('Fuzzphony, EasyAdmin search: failed: the connection was lost', trim($output->fetch()));
    }

    public function testAFailureAfterTheResponseIsAWarning(): void
    {
        $setup = new SetupAfterSearch(self::maker(self::lost()), $logger = new RecordingLogger());
        $setup->later(self::index());
        $setup();
        $setup();

        self::assertCount(1, $logger->lines, 'The next request does not try it again.');
        self::assertStringStartsWith('warning: The index "{index}" could not be made: EasyAdmin\'s own search goes on answering. {"index":"easyadmin_customer"', $logger->lines[0]);
    }

    private static function index(): IndexDefinition
    {
        return IndexDefinition::builder('easyadmin_customer')->fromTable('customer')->language('simple')->field('name')->build();
    }

    private static function maker(Connection $connection, ?Engine $engine = null, ?IndexDefinition $index = null, int $silence = 10): AdminIndexSetup
    {
        return new AdminIndexSetup(self::indexes($index), new Fuzzphony($engine ?? new PostgresEngine($connection), new IndexRegistry($index === null ? [] : [$index])), $connection, new Names(), self::freshness($connection), $silence);
    }

    private static function freshness(Connection $connection): IndexFreshness
    {
        return new IndexFreshness($connection, new Names(), new PostgresEngine($connection));
    }

    /** An application with this index, or without any controller. */
    private static function indexes(?IndexDefinition $index = null): AdminIndexes
    {
        $cache = new ArrayAdapter();
        $cache->save($cache->getItem('fuzzphony_easyadmin_indexes')->set($index === null ? [] : [\stdClass::class => new AdminIndex(\stdClass::class, [], $index)]));
        $services = self::createStub(ServiceProviderInterface::class);

        return new AdminIndexes(self::createStub(ManagerRegistry::class), $services, $services, 'default', cache: $cache, cacheInCli: true);
    }

    /** @param array<string, mixed> $answers the value of a statement by a part of it; the others have none */
    private static function connection(array $answers): Connection&Stub
    {
        $answers += ['server_version_num' => '180000', 'pg_try_advisory_lock' => true];
        $connection = self::createStub(Connection::class);
        $connection->method('fetchValue')->willReturnCallback(static fn(string $sql): mixed => array_find($answers, static fn(mixed $answer, string $part): bool => str_contains($sql, $part)));

        return $connection;
    }

    private static function lost(): Connection
    {
        $connection = self::createStub(Connection::class);
        $connection->method('fetchValue')->willThrowException(new \RuntimeException('the connection was lost'));

        return $connection;
    }
}
