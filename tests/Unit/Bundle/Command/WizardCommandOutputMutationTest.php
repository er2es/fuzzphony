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

/** fuzzphony:wizard: the texts, the field prompt and the --id option as the operator sees them. */
final class WizardCommandOutputMutationTest extends TestCase
{
    private function people(): TableProfile
    {
        return new TableProfile('people', [
            new ColumnProfile('id', ColumnKind::Int, 'bigint'),
            new ColumnProfile('tenant_id', ColumnKind::Int, 'bigint'),
            new ColumnProfile('name', ColumnKind::Text, 'text', averageLength: 20.0),
            new ColumnProfile('birth_name', ColumnKind::Text, 'text', averageLength: 20.0),
            new ColumnProfile('tax_id', ColumnKind::Text, 'text', averageLength: 2.0),
            new ColumnProfile('birth_date', ColumnKind::Date, 'date'),
        ], 'id', estimatedRows: 100);
    }

    private function tester(TableProfile $profile): CommandTester
    {
        $introspector = self::createStub(SourceIntrospector::class);
        $introspector->method('tables')->willReturn([]);
        $introspector->method('describe')->willReturn($profile);

        return new CommandTester(new WizardCommand($introspector, self::createStub(Engine::class), self::createStub(Connection::class)));
    }

    public function testThePromptOffersEveryFieldAsTheDefault(): void
    {
        $tester = $this->tester($this->people());
        $tester->setInputs(['', 'no']);

        $tester->execute(['table' => 'people'], ['interactive' => true]);

        self::assertStringContainsString('Searchable fields to keep (comma-separated, Enter = all) [name, birth_name, tax_id]:', $tester->getDisplay(true));
    }

    public function testTheLinkageStepHasATitleAndExplainsWhatItLeftOut(): void
    {
        $tester = $this->tester($this->people());

        $tester->execute(['table' => 'people', '--linkage' => true], ['interactive' => false]);

        $display = $tester->getDisplay(true);
        self::assertStringContainsString("Record linkage (experimental)\n-----------------------------\n", $display);
        self::assertStringContainsString('[NOTE] "tax_id" looks like a linkage field but is not fuzzy: set fuzzy: true to compare it', (string) preg_replace('/\s+/', ' ', $display));
        self::assertStringContainsString("Then: fuzzphony:schema --apply, fuzzphony:linkage:train peoples (docs/linkage.md).\n", $display);
    }

    public function testTheIdOptionIsSplitAndTrimmed(): void
    {
        $tester = $this->tester($this->people());

        $tester->execute(['table' => 'people', '--id' => ' tenant_id , id '], ['interactive' => false]);

        self::assertStringContainsString("        table: people\n        id: [tenant_id, id]\n", $tester->getDisplay(true));
        self::assertStringContainsString("id_type:\n        tenant_id: int\n        id: int\n", $tester->getDisplay(true));
    }

    public function testAnEmptyIdOptionKeepsThePrimaryKey(): void
    {
        $tester = $this->tester($this->people());

        $tester->execute(['table' => 'people', '--id' => ''], ['interactive' => false]);

        self::assertStringNotContainsString('id: [', $tester->getDisplay(true));
        self::assertStringContainsString('tenant_id: int', $tester->getDisplay(true));
    }

    public function testNoLinkageCandidatesStopTheStepAtTheWarning(): void
    {
        $profile = new TableProfile('docs', [
            new ColumnProfile('id', ColumnKind::Int, 'bigint'),
            new ColumnProfile('title', ColumnKind::Text, 'text', averageLength: 20.0),
        ], 'id', estimatedRows: 100);
        $tester = $this->tester($profile);

        $status = $tester->execute(['table' => 'docs', '--linkage' => true], ['interactive' => false]);

        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay(true));
        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('No name, birth date, place or identifier field found in this index; record linkage is skipped', $display);
        self::assertStringNotContainsString('No comparator chosen', $display);
    }

    public function testAProfileThatCannotBeBuiltListsEachProblemAsABullet(): void
    {
        $profile = new TableProfile('births', [
            new ColumnProfile('id', ColumnKind::Int, 'bigint'),
            new ColumnProfile('title', ColumnKind::Text, 'text', averageLength: 20.0),
            new ColumnProfile('birth_date', ColumnKind::Date, 'date'),
        ], 'id', estimatedRows: 100);
        $tester = $this->tester($profile);

        $status = $tester->execute(['table' => 'births', '--linkage' => true], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertMatchesRegularExpression('/The linkage profile could not be built:\s*\n\s*- [^\n]*no field to find candidates with/', $tester->getDisplay(true));
    }
}
