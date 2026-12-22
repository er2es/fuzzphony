<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageForgetCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the printed counts, the JSON, the confirmations and the argument rules of fuzzphony:linkage:forget (mutation round 1.2.4). */
final class LinkageForgetCommandMutationTest extends TestCase
{
    use MutationWorld;

    #[\Override]
    protected function setUp(): void
    {
        self::$access = null;
        self::$records = [];
        self::$actors = [];
        self::resetWorld();
    }

    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    /** @param array<string, mixed> $options */
    private static function forget(array $options): CommandTester
    {
        $tester = new CommandTester(new LinkageForgetCommand(self::linker(), self::privacy()));
        $tester->execute($options + ['profile' => 'mus', '--tenant' => 'a']);

        return $tester;
    }

    private static function erased(string $profile = 'mus'): int
    {
        return self::n(sprintf('SELECT count(*) FROM %s', self::$names->linkageDedupe($profile, 'erased')));
    }

    public function testADryRunPrintsTheCountsOfEveryKeyAndChangesNothing(): void
    {
        $tester = self::forget(['keys' => ['1', '2'], '--dry-run' => true]);
        $display = $tester->getDisplay();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString("key #1: reason: erasure, listed: yes, changed: yes, pairs: 1, review: 0, decisions: 0, members: 2, audit redacted: 0, clusters split: 0, cluster dissolved: yes, dry run: yes\n", $display);
        self::assertStringContainsString("key #2: reason: erasure, listed: yes, changed: yes, pairs: 1, review: 0, decisions: 0, members: 2, audit redacted: 0, clusters split: 0, cluster dissolved: yes, dry run: yes\n", $display);
        self::assertStringContainsString('[OK] Dry run: nothing was changed.', self::flat($tester));
        self::assertStringNotContainsString('Done', $display);
        self::assertSame(0, self::erased());
    }

    public function testAnErasureListsTheKeyAndSaysWhatToDoNext(): void
    {
        $tester = self::forget(['keys' => ['2'], '--reason' => 'objection']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('key #1: reason: objection, listed: yes, changed: yes, pairs: 1, review: 0, decisions: 0, members: 2, audit redacted: 0, clusters split: 0, cluster dissolved: yes, dry run: no', $tester->getDisplay());
        self::assertStringContainsString('[OK] Done. Delete the source rows in the application (its own erasure process): the doctor counts listed keys still indexed.', self::flat($tester));
        self::assertSame(1, self::erased());
        self::assertSame('objection', self::$connection->fetchValue(sprintf('SELECT reason FROM %s', self::$names->linkageDedupe('mus', 'erased'))));
        self::assertSame('system:' . LinkageForgetCommand::NAME, self::$connection->fetchValue(sprintf('SELECT actor FROM %s', self::$names->linkageDedupe('mus', 'erased'))));
    }

    public function testTheReasonDefaultsToErasure(): void
    {
        self::forget(['keys' => ['3']]);

        self::assertSame('erasure', self::$connection->fetchValue(sprintf('SELECT reason FROM %s', self::$names->linkageDedupe('mus', 'erased'))));
    }

    public function testUndoTakesTheKeyOffTheBlockListAndSaysSo(): void
    {
        self::forget(['keys' => ['2']]);
        $tester = self::forget(['keys' => ['2'], '--undo' => true]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString("key #1: unlisted: yes\n", $tester->getDisplay());
        self::assertStringContainsString('[OK] Done: the keys are off the block list (nothing that was deleted comes back).', self::flat($tester));
        self::assertSame(0, self::erased());
        $audit = self::$connection->fetchAll(sprintf('SELECT action, actor, via FROM %s ORDER BY seq DESC LIMIT 1', self::$names->linkageDedupe('mus', 'decision_log')))[0];
        self::assertSame(['action' => 'unforget', 'actor' => 'system:' . LinkageForgetCommand::NAME, 'via' => 'command'], $audit);
        self::assertStringContainsString('unlisted: no', self::forget(['keys' => ['2'], '--undo' => true])->getDisplay());
    }

    public function testTheJsonIsOneObjectPerKeyAndPrettyPrinted(): void
    {
        $tester = self::forget(['keys' => ['3', '4'], '--json' => true]);

        self::assertStringStartsWith("[\n    {\n        \"reason\": \"erasure\",\n        \"listed\": true,\n        \"changed\": true,\n", $tester->getDisplay());
        $json = json_decode($tester->getDisplay(), true);
        self::assertIsArray($json);
        self::assertCount(2, $json);
        self::assertStringNotContainsString('Done', $tester->getDisplay());
    }

    public function testOffboardingIsADryRunUntilConfirmed(): void
    {
        $tester = self::forget(['--offboard' => true, '--tenant' => 'b']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('tenant #1: offboarded: yes, dry run: yes, pairs: 1, clusters: 2,', $tester->getDisplay());
        self::assertStringContainsString('weights: 1, audit redacted: 0', $tester->getDisplay());
        self::assertStringContainsString('membership log: 0, golden override: 0', $tester->getDisplay());
        self::assertStringContainsString('[OK] Dry run: nothing was changed. This deletes every linkage row of the tenant, every human decision included: run again with --yes to do it.', self::flat($tester));
        self::assertSame(1, self::n(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:b'", self::$names->linkageDedupe('mus', 'runs'))));
    }

    public function testOffboardingWithYesDeletesTheTenantAndAliasAllWorks(): void
    {
        $tester = self::forget(['--all' => true, '--tenant' => 'b', '--yes' => true, '--json' => true]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringStartsWith("[\n    {\n        \"offboarded\": true,\n        \"dry_run\": false,\n", $tester->getDisplay());
        self::assertSame(0, self::n(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:b'", self::$names->linkageDedupe('mus', 'runs'))));
        self::assertSame(1, self::n(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:a' AND status = 'done'", self::$names->linkageDedupe('mus', 'runs'))), 'the other tenant stays');

        $text = self::forget(['--offboard' => true, '--tenant' => 'a', '--yes' => true]);
        self::assertStringContainsString('tenant #1: offboarded: yes, dry run: no,', $text->getDisplay());
        self::assertStringContainsString('[OK] Done. Delete the source rows', self::flat($text));
        self::assertSame('system:' . LinkageForgetCommand::NAME, self::$connection->fetchValue(sprintf("SELECT actor FROM %s WHERE action = 'forget' ORDER BY seq DESC LIMIT 1", self::$names->linkageDedupe('mus', 'decision_log'))));
    }

    public function testAnOffboardDryRunWithTheDryRunFlagAlsoSaysDryRun(): void
    {
        $tester = self::forget(['--offboard' => true, '--tenant' => 'b', '--yes' => true, '--dry-run' => true]);

        self::assertStringContainsString('dry run: yes', $tester->getDisplay());
        self::assertStringContainsString('[OK] Dry run: nothing was changed.', self::flat($tester));
        self::assertStringNotContainsString('--yes', self::flat($tester));
        self::assertSame(1, self::n(sprintf("SELECT count(*) FROM %s WHERE tenant = 'string:b'", self::$names->linkageDedupe('mus', 'runs'))));
    }

    public function testTheArgumentRulesAreEnforcedBeforeAnythingChanges(): void
    {
        $message = 'Give the keys to erase, or --offboard (not both; --undo takes keys); --reason is erasure or objection.';
        foreach ([['keys' => ['3'], '--offboard' => true], ['keys' => ['3'], '--all' => true], ['keys' => ['3'], '--reason' => 'x'], ['keys' => []], ['keys' => ['3'], '--reason' => 'Erasure'], ['--offboard' => true, '--undo' => true]] as $options) {
            $tester = self::forget($options);
            self::assertSame(2, $tester->getStatusCode(), json_encode($options, JSON_THROW_ON_ERROR));
            self::assertStringContainsString($message, self::flat($tester));
        }
        self::assertSame(0, self::erased());
    }

    public function testRefusalsAreFailuresWithTheirMessage(): void
    {
        $noTenant = new CommandTester(new LinkageForgetCommand(self::linker(), self::privacy()));
        self::assertSame(1, $noTenant->execute(['profile' => 'mus', 'keys' => ['1']]));
        self::assertStringContainsString('tenant-scoped', self::flat($noTenant));

        $plain = self::forget(['profile' => 'mup_plain', 'keys' => ['1']]);
        self::assertSame(1, $plain->getStatusCode());
        self::assertStringContainsString('has no dedupe', self::flat($plain));

        $undo = self::forget(['profile' => 'mup_plain', 'keys' => ['1'], '--undo' => true]);
        self::assertSame(1, $undo->getStatusCode());
        self::assertStringContainsString('has no dedupe', self::flat($undo));

        $offboard = self::forget(['profile' => 'mup_plain', '--offboard' => true, '--yes' => true]);
        self::assertSame(1, $offboard->getStatusCode());
        self::assertStringContainsString('has no dedupe', self::flat($offboard));
    }
}
