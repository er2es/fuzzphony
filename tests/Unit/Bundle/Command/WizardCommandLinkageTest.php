<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\Command;

use Fuzzphony\Bundle\Command\WizardCommand;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Wizard\ColumnKind;
use Fuzzphony\Core\Wizard\ColumnProfile;
use Fuzzphony\Core\Wizard\SourceIntrospector;
use Fuzzphony\Core\Wizard\TableProfile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** The opt-in record linkage step of fuzzphony:wizard: off unless asked, never in the way of the plain output. */
final class WizardCommandLinkageTest extends TestCase
{
    public function testWithoutTheFlagAndNonInteractiveTheOutputHasNoLinkage(): void
    {
        $tester = $this->tester($this->people());
        $tester->execute(['table' => 'people'], ['interactive' => false]);
        $plain = $tester->getDisplay(true);

        self::assertStringNotContainsString('linkage', strtolower($plain));
        self::assertStringNotContainsString('Linkage profile', $plain);
    }

    public function testAnsweringNoLeavesTheOutputUntouched(): void
    {
        $plain = $this->tester($this->people());
        $plain->execute(['table' => 'people'], ['interactive' => false]);
        $asked = $this->tester($this->people());
        $asked->setInputs(['', '']); // all fields, no linkage

        $status = $asked->execute(['table' => 'people'], ['interactive' => true]);

        self::assertSame(Command::SUCCESS, $status);
        $display = $asked->getDisplay(true);
        self::assertStringContainsString('Set up record linkage for this index?', $display);
        self::assertStringContainsString('[no]', $display);
        // the exported definition and the Next line are the same as in the plain run
        $tail = static fn(string $d): string => substr($d, (int) strpos($d, 'config/packages/fuzzphony.yaml'));
        self::assertSame($tail($plain->getDisplay(true)), $tail($display));
        self::assertStringNotContainsString('Linkage profile', $display);
    }

    public function testTheFlagPrintsAValidatedProfileWithoutAsking(): void
    {
        $tester = $this->tester($this->people());

        $status = $tester->execute(['table' => 'people', '--linkage' => true], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay(true));
        $display = $tester->getDisplay(true);
        self::assertStringContainsString('Linkage profile', $display);
        self::assertStringContainsString("  linkage:\n    pepper: '%env(FUZZPHONY_LINKAGE_PEPPER)%'\n    profiles:\n      peoples:\n        index: peoples\n", $display);
        self::assertStringContainsString('name: person_name', $display);
        self::assertStringContainsString('birth_date: date', $display);
        self::assertStringContainsString('block: [name]', $display);
        self::assertStringContainsString('# Personal data: set fuzzphony.linkage.pepper', $display);
    }

    public function testInteractiveYesAsksOneLinePerComparatorAndSkipsTheDeclinedOnes(): void
    {
        $tester = $this->tester($this->people());
        $tester->setInputs(['', 'yes', 'yes', 'no']); // all fields, linkage, keep the name, drop the birth date

        $status = $tester->execute(['table' => 'people'], ['interactive' => true]);

        $display = $tester->getDisplay(true);
        self::assertSame(Command::SUCCESS, $status, $display);
        self::assertStringContainsString('Compare "name" as person_name?', $display);
        self::assertStringContainsString('Compare "birth_date" as date?', $display);
        self::assertStringContainsString("        compare:
          name: person_name
        block: [name]
", $display);
        self::assertStringNotContainsString('rules:', $display);
    }

    public function testDecliningEveryComparatorSkipsLinkageWithoutAnError(): void
    {
        $tester = $this->tester($this->people());
        $tester->setInputs(['', 'yes', 'no', 'no', 'no', 'no', 'no']);

        $status = $tester->execute(['table' => 'people'], ['interactive' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('record linkage is skipped', (string) preg_replace('/\s+/', ' ', $tester->getDisplay(true)));
        self::assertStringNotContainsString('Linkage profile', $tester->getDisplay(true));
    }

    public function testAnIndexWithoutLinkageFieldsSaysSoAndSucceeds(): void
    {
        $profile = new TableProfile('docs', [
            new ColumnProfile('id', ColumnKind::Int, 'bigint'),
            new ColumnProfile('title', ColumnKind::Text, 'text', averageLength: 20.0),
            new ColumnProfile('description', ColumnKind::Text, 'text', averageLength: 500.0),
        ], 'id', estimatedRows: 100);
        $tester = $this->tester($profile);

        $status = $tester->execute(['table' => 'docs', '--linkage' => true], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('record linkage is skipped', (string) preg_replace('/\s+/', ' ', $tester->getDisplay(true)));
    }

    public function testAnIndexWithOnlyABirthDateCannotBlockAndFails(): void
    {
        $profile = new TableProfile('births', [
            new ColumnProfile('id', ColumnKind::Int, 'bigint'),
            new ColumnProfile('title', ColumnKind::Text, 'text', averageLength: 20.0),
            new ColumnProfile('birth_date', ColumnKind::Date, 'date'),
        ], 'id', estimatedRows: 100);
        $tester = $this->tester($profile);

        $status = $tester->execute(['table' => 'births', '--linkage' => true], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('The linkage profile could not be built:', $tester->getDisplay(true));
        self::assertStringContainsString('no field to find candidates with', (string) preg_replace('/\s+/', ' ', $tester->getDisplay(true)));
    }

    public function testHungarianAddsTheHungarianLocale(): void
    {
        $tester = $this->tester($this->people());

        $tester->execute(['table' => 'people', '--linkage' => true, '--language' => 'hungarian'], ['interactive' => false]);

        self::assertStringContainsString('locales: [hu, en]', $tester->getDisplay(true));
    }

    private function people(): TableProfile
    {
        return new TableProfile('people', [
            new ColumnProfile('id', ColumnKind::Int, 'bigint'),
            new ColumnProfile('name', ColumnKind::Text, 'text', averageLength: 20.0),
            new ColumnProfile('birth_date', ColumnKind::Date, 'date'),
            new ColumnProfile('city', ColumnKind::Text, 'text', averageLength: 12.0),
        ], 'id', estimatedRows: 100);
    }

    private function tester(TableProfile $profile): CommandTester
    {
        $introspector = self::createStub(SourceIntrospector::class);
        $introspector->method('tables')->willReturn([]);
        $introspector->method('describe')->willReturn($profile);

        return new CommandTester(new WizardCommand($introspector, self::createStub(Engine::class), self::createStub(Connection::class)));
    }
}
