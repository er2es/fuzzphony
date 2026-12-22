<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\Command;

use Fuzzphony\Bundle\Command\DoctorCommand;
use Fuzzphony\Bundle\Registry\RegistryFactory;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Inspection\InspectionReport;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\Inspection\DatabaseLocaleCheck;
use Fuzzphony\Engine\Postgres\Inspection\ServerBuildCheck;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Doctor\LinkageDoctor;
use Fuzzphony\Tests\Fixtures\Indexes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** fuzzphony:doctor: which checks are added to the engine's, in which order, and the option handling. */
final class DoctorCommandChecksMutationTest extends TestCase
{
    private function engine(): Engine
    {
        $engine = self::createStub(Engine::class);
        $engine->method('inspect')->willReturnCallback(static fn(IndexDefinition $index): InspectionReport => new InspectionReport($index->name, [Check::ok('Engine check', 'fine'), Check::ok('Second check', 'fine')]));

        return $engine;
    }

    private function connection(string $value): Connection
    {
        $connection = self::createStub(Connection::class);
        $connection->method('fetchValue')->willReturn($value);

        return $connection;
    }

    /** @return list<string> the check names of the (prometheus) report, in order */
    private function checkNames(CommandTester $tester): array
    {
        $tester->execute(['--format' => 'prometheus'], ['interactive' => false]);
        preg_match_all('/check="((?:[^"\\\\]|\\\\.)*)"\} \d/', $tester->getDisplay(true), $matches);

        return array_map(static fn(string $name): string => stripslashes($name), $matches[1]);
    }

    public function testEveryOptionalCheckIsAppendedInOrderAfterTheEnginesOwn(): void
    {
        $index = IndexDefinition::builder('people')->fromTable('people_t', ['a', 'b'])->field('name', 'A', fuzzy: true)->field('secret', 'B', granted: 'ROLE_X')->sync('queue')->build();
        $registry = new IndexRegistry([$index]);
        $profiles = new ProfileRegistry($registry);
        $profiles->register(ProfileLoader::fromArray('p', ['index' => 'people', 'locales' => ['en'], 'compare' => ['name' => ['comparator' => 'person_name']], 'block' => ['name']]), 'test');
        $fuzzphony = new Fuzzphony($this->engine(), $registry);
        $linkage = new LinkageDoctor($fuzzphony, $profiles, $this->connection(''), new Names('public', 'public'));
        $tester = new CommandTester(new DoctorCommand(
            $fuzzphony,
            authorizationEnabled: false,
            linkage: $linkage,
            serverBuild: new ServerBuildCheck($this->connection('PostgreSQL 15 on x86_64-pc-linux-gnu')),
            databaseLocale: new DatabaseLocaleCheck($this->connection('c|C|')),
        ));

        $names = $this->checkNames($tester);

        self::assertSame(['Engine check', 'Second check', 'Authorization', 'Composite key', 'Composite triggers', 'Linkage "p" profile', 'Linkage "p" weights', 'Database locale', 'Server build'], $names);
    }

    public function testNothingIsAddedWithoutTheOptionalChecks(): void
    {
        $tester = new CommandTester(new DoctorCommand(new Fuzzphony($this->engine(), new IndexRegistry([Indexes::products('manual')]))));

        self::assertSame(['Engine check', 'Second check'], $this->checkNames($tester));
    }

    public function testAnApplicationThatDoesNotSayAnythingHasAuthorizationOn(): void
    {
        $guarded = IndexDefinition::builder('guarded')->fromTable('t')->field('name', 'A')->field('secret', 'B', granted: 'ROLE_X')->sync('manual')->build();
        $tester = new CommandTester(new DoctorCommand(new Fuzzphony($this->engine(), new IndexRegistry([$guarded]))));

        self::assertSame(['Engine check', 'Second check'], $this->checkNames($tester));
    }

    public function testTheAuthorizationErrorCarriesItsExactTextAndFix(): void
    {
        $guarded = IndexDefinition::builder('guarded')->fromTable('t')->field('name', 'A')->field('secret', 'B', granted: 'ROLE_X')->sync('manual')->build();
        $tester = new CommandTester(new DoctorCommand(new Fuzzphony($this->engine(), new IndexRegistry([$guarded])), authorizationEnabled: false));

        $tester->execute([], ['interactive' => false]);

        $display = (string) preg_replace('/[\s│]+/', ' ', $tester->getDisplay(true));
        self::assertStringContainsString('Engine check fine', $display);
        self::assertStringContainsString('Authorization ' . RegistryFactory::GRANTED_WITHOUT_AUTHORIZATION, $display);
        self::assertStringContainsString('Fix for "Authorization": set fuzzphony.authorization.enabled: true', $display);
    }

    public function testAnUnknownFailOnValueIsNamedInTheMessage(): void
    {
        $tester = new CommandTester(new DoctorCommand(new Fuzzphony($this->engine(), new IndexRegistry([Indexes::products('manual')]))));

        $status = $tester->execute(['--fail-on' => 'bogus'], ['interactive' => false]);

        self::assertSame(Command::INVALID, $status);
        self::assertStringContainsString('--fail-on must be "error" or "warning", got "bogus".', preg_replace('/\s+/', ' ', $tester->getDisplay(true)) ?? '');
    }
}
