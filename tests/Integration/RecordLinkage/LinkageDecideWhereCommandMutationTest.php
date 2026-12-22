<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageDecideWhereCommand;
use Fuzzphony\Core\Support\Coerce;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

final class LinkageDecideWhereCommandMutationTest extends TestCase
{
    use MutationWorld;

    #[\Override]
    protected function setUp(): void
    {
        self::$access = null;
        self::$records = [];
        self::$actors = [];
        self::resetWorld();
        self::queue();
    }

    /** Three open review pairs in tenant a: 1~2 at 0.8 (tax id equal), 3~4 at 0.5 (no tax id), 5~6 at 0.35. */
    private static function queue(): void
    {
        $privacy = self::privacy();
        $tenant = $privacy->tenantKey($privacy->dedupeProfiles('mus')[0], 'a');
        $run = Coerce::int(self::$connection->fetchValue(sprintf('SELECT max(run_id) FROM %s WHERE tenant = :t', self::$names->linkageDedupe('mus', 'runs')), ['t' => $tenant]));
        foreach ([[1, 2, 0.8], [3, 4, 0.5], [5, 6, 0.35]] as [$a, $b, $p]) {
            self::$connection->execute(sprintf('INSERT INTO %s (tenant, a, b, run_id, probability) VALUES (:t, :a, :b, :r, :p)', self::$names->linkageDedupe('mus', 'review')), ['t' => $tenant, 'a' => $a, 'b' => $b, 'r' => $run, 'p' => $p]);
        }
    }

    /** @param array<string, mixed> $options */
    private static function decide(array $options): CommandTester
    {
        $tester = new CommandTester(new LinkageDecideWhereCommand(self::linker()));
        $tester->execute(array_filter($options + ['profile' => 'mus', '--tenant' => 'a', '--decision' => 'same', '--probability' => ['>=0']], static fn(mixed $v): bool => $v !== null));

        return $tester;
    }

    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    private static function decisions(): int
    {
        return self::n(sprintf('SELECT count(*) FROM %s', self::$names->linkageDedupe('mus', 'decisions')));
    }

    public function testADecisionIsRequired(): void
    {
        foreach ([[], ['--decision' => 'maybe']] as $options) {
            $tester = self::decide($options + ['--decision' => null]);

            self::assertSame(2, $tester->getStatusCode());
            self::assertStringContainsString('Give --decision=same or --decision=different.', self::flat($tester));
        }
    }

    public function testMaxMustBeAWholeNumber(): void
    {
        foreach (['x5', '5x', '-1', '', '1234567890'] as $max) {
            $tester = self::decide(['--max' => $max]);

            self::assertSame(2, $tester->getStatusCode(), $max);
            self::assertStringContainsString('--max is a whole number.', self::flat($tester));
        }
        self::assertSame(0, self::decide(['--max' => '100'])->getStatusCode());
    }

    public function testADryRunSaysWhatWouldHappenWithTheRangeAndTheSampleAndChangesNothing(): void
    {
        $tester = self::decide([]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Dry run: 3 pair(s) would be decided "same", probability 0.3500 to 0.8000. Sample (seeded): ', self::flat($tester));
        self::assertMatchesRegularExpression('/Sample \(seeded\): (?:\d ~ \d(?:, )?){3}\. Nothing was changed; add --apply to apply\./', self::flat($tester));
        self::assertStringContainsString('1 ~ 2', self::flat($tester));
        self::assertStringContainsString('5 ~ 6', self::flat($tester));
        self::assertStringNotContainsString('selected (to', $tester->getDisplay());
        self::assertSame(0, self::decisions());
    }

    public function testADryRunWithoutPairsHasNoRangeAndADashSample(): void
    {
        $tester = self::decide(['--probability' => ['>=0.99']]);

        self::assertSame('[OK] Dry run: 0 pair(s) would be decided "same". Sample (seeded): -. Nothing was changed; add --apply to apply.', self::flat($tester));
    }

    public function testApplyDecidesTheSelectedPairsAndSaysSo(): void
    {
        $tester = self::decide(['--apply' => true, '--probability' => ['>=0.4'], '--decision' => 'different']);

        self::assertSame('[OK] 2 pair(s) selected (to be decided "different"), 2 changed, 0 skipped; the next dedupe run applies it.', self::flat($tester));
        self::assertSame(2, self::decisions());
        self::assertStringNotContainsString('Dry run', $tester->getDisplay());
    }

    public function testYesIsAnAliasOfApplyAndTheNoteIsStored(): void
    {
        $tester = self::decide(['--yes' => true, '--note' => 'checked by hand']);

        self::assertStringContainsString('3 pair(s) selected (to be decided "same"), 3 changed', self::flat($tester));
        self::assertSame(3, self::decisions());
        self::assertContains(self::$connection->fetchValue(sprintf('SELECT note FROM %s LIMIT 1', self::$names->linkageDedupe('mus', 'decisions'))), ['bulk: checked by hand', null]);
        self::assertSame(['system:' . LinkageDecideWhereCommand::NAME], array_unique(array_map(static fn(array $r): string => Coerce::str($r['actor']), self::$connection->fetchAll(sprintf('SELECT actor FROM %s', self::$names->linkageDedupe('mus', 'decisions'))))));
    }

    public function testWithoutANoteTheBulkMarkerIsStoredAlone(): void
    {
        self::decide(['--apply' => true]);
        $notes = self::$connection->fetchAll(sprintf('SELECT DISTINCT note FROM %s', self::$names->linkageDedupe('mus', 'decisions')));

        self::assertCount(1, $notes);
        self::assertContains($notes[0]['note'], ['bulk', null]);
    }

    public function testUndoRevertsTheDecisionsAndSaysSo(): void
    {
        self::decide(['--apply' => true]);
        $dry = self::decide(['--undo' => true]);

        self::assertStringContainsString('would have the "same" decision reverted (including decisions made by hand), probability', self::flat($dry));
        $tester = self::decide(['--undo' => true, '--apply' => true]);

        self::assertSame('[OK] 3 pair(s) selected (to have the "same" decision reverted (including decisions made by hand)), 3 changed, 0 skipped; the next dedupe run applies it.', self::flat($tester));
        self::assertSame(0, self::decisions());
    }

    public function testTheAliasAndStringOptionsAreCombined(): void
    {
        $tester = self::decide(['--probability' => '>=0.4', '--p' => '<0.6']);

        self::assertStringContainsString('1 pair(s) would be decided "same", probability 0.5000 to 0.5000.', self::flat($tester));
        self::assertStringContainsString('Sample (seeded): 3 ~ 4.', self::flat($tester));
    }

    public function testAFieldRelationNarrowsTheSelection(): void
    {
        $equal = self::decide(['--field' => 'tax_id:equal']);
        $present = self::decide(['--field' => ['tax_id:both-present', 'birth_date:equal']]);

        self::assertStringContainsString('1 pair(s) would be decided "same", probability 0.8000 to 0.8000. Sample (seeded): 1 ~ 2.', self::flat($equal));
        self::assertStringContainsString('1 pair(s) would be decided "same"', self::flat($present));
    }

    public function testNonStringOptionValuesAreCoercedToText(): void
    {
        $probability = self::decide(['--probability' => [1]]);
        $field = self::decide(['--field' => [5]]);

        self::assertSame(1, $probability->getStatusCode());
        self::assertStringContainsString('Probability condition "1" is not understood', self::flat($probability));
        self::assertSame(1, $field->getStatusCode());
        self::assertStringContainsString('Field condition "5" is not understood', self::flat($field));
    }

    public function testARefusalIsPrintedWithItsMarkupEscaped(): void
    {
        $tester = self::decide(['--probability' => ['<info>']]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Probability condition "\\<info>" is not understood', self::flat($tester));
    }

    public function testTheMaxRefusesMorePairs(): void
    {
        $tester = self::decide(['--max' => '2', '--apply' => true]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame(0, self::decisions());
    }

    public function testJsonIsThePrettyOutcome(): void
    {
        $tester = self::decide(['--json' => true, '--apply' => true]);
        $display = $tester->getDisplay();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString("{\n    \"applied\": true,\n    \"undo\": false,\n    \"decision\": \"same\",\n    \"selected\": 3,\n", $display);
        self::assertSame(['applied' => true, 'undo' => false, 'decision' => 'same', 'selected' => 3], array_intersect_key((array) json_decode($display, true), array_flip(['applied', 'undo', 'decision', 'selected'])));
        self::assertStringNotContainsString('[OK]', $display);
    }

    public function testAnOpposingDecisionIsReportedAsAConflict(): void
    {
        $privacy = self::privacy();
        $tenant = $privacy->tenantKey($privacy->dedupeProfiles('mus')[0], 'a');
        $run = Coerce::int(self::$connection->fetchValue(sprintf('SELECT max(run_id) FROM %s WHERE tenant = :t', self::$names->linkageDedupe('mus', 'runs')), ['t' => $tenant]));
        self::$connection->execute(sprintf('INSERT INTO %s (tenant, a, b, run_id, probability) VALUES (:t, 2, 3, :r, 0.4)', self::$names->linkageDedupe('mus', 'review')), ['t' => $tenant, 'r' => $run]);
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, decision, actor) VALUES (:t, 1, 3, 'd', 'someone')", self::$names->linkageDedupe('mus', 'decisions')), ['t' => $tenant]);
        $tester = self::decide(['--apply' => true, '--probability' => ['>=0.4']]);

        self::assertStringContainsString(', 2 in conflict with other decisions ("different" wins); the next dedupe run applies it.', self::flat($tester));
    }

    public function testTheProfileAndTheDecisionAreCompleted(): void
    {
        $tester = new CommandCompletionTester(new LinkageDecideWhereCommand(self::linker()));

        self::assertEqualsCanonicalizing(['mup', 'mus'], $tester->complete(['']));
        self::assertEqualsCanonicalizing(['same', 'different'], $tester->complete(['mus', '--decision=']));
    }
}
