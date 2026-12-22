<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageRefitCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the printed report, the option validation and the exit codes of fuzzphony:linkage:refit (mutation round 1.2.4). */
final class LinkageRefitCommandMutationTest extends TestCase
{
    use MutationWorld;

    private static function command(): LinkageRefitCommand
    {
        [$store, $trainer, $profiles] = self::tuning();

        return new LinkageRefitCommand(self::linker(), $store, $trainer, $profiles);
    }

    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    /** @param array<string, mixed> $options */
    private static function refit(int $same, int $different, array $options = []): CommandTester
    {
        self::seedLabels($same, $different);
        $tester = new CommandTester(self::command());
        try {
            $tester->execute($options + ['profile' => 'mup', '--tenant' => 'a']);
        } finally {
            self::clearLabels();
            self::$connection->execute(sprintf("DELETE FROM %s WHERE version > 3 AND profile = 'mup'", self::$names->linkageWeights()));
        }

        return $tester;
    }

    public function testAStoredCandidateIsReportedWithBothHeldOutChecks(): void
    {
        $tester = self::refit(60, 60);
        $out = self::flat($tester);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Profile mup, active weights v3: 60 same, 60 different labels used (0 stale)', $out);
        self::assertMatchesRegularExpression('/Active weights on \d+ held-out labels: log-loss 0\.0000; match: precision 1\.0000 recall 1\.0000; review: precision 1\.0000 recall 1\.0000 Candidate on \d+ held-out labels: log-loss 0\.0000; match: precision 1\.0000 recall 1\.0000; review: precision 1\.0000 recall 1\.0000/', $out);
        self::assertStringContainsString('Stored candidate version 4 (NOT active). Compare it, then: fuzzphony:linkage:weights mup --activate=4', $out);
        self::assertStringNotContainsString('Nothing stored', $out);
    }

    public function testTheHeldOutLinesAreAlignedInColumns(): void
    {
        $display = self::refit(60, 60)->getDisplay();

        self::assertMatchesRegularExpression('/^  Active weights {2}on \d+ held-out labels: /m', $display);
        self::assertMatchesRegularExpression('/^  Candidate {7}on \d+ held-out labels: /m', $display);
    }

    public function testADryRunSucceedsAndSaysNothingWasStored(): void
    {
        $tester = self::refit(60, 60, ['--dry-run' => true]);
        $out = self::flat($tester);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Nothing stored: dry run: the candidate passes the held-out check, nothing stored', $out);
        self::assertStringNotContainsString('Stored candidate', $out);
    }

    public function testTooFewLabelsFailAndNameTheReason(): void
    {
        $tester = self::refit(5, 5);
        $out = self::flat($tester);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Profile mup, active weights v3: 5 same, 5 different labels used (0 stale)', $out);
        self::assertStringContainsString('Nothing stored: too few labels: 5 same and 5 different usable, at least 30 of each are needed', $out);
        self::assertStringNotContainsString('held-out', $out);
    }

    public function testTheMinimumPerClassOptionChangesWhatIsEnough(): void
    {
        self::assertSame(0, self::refit(5, 5, ['--min-per-class' => '5', '--dry-run' => true])->getStatusCode());
        self::assertSame(1, self::refit(60, 60, ['--min-per-class' => '61'])->getStatusCode());
    }

    public function testTheJsonReportIsPrettyPrintedWithoutTheText(): void
    {
        $tester = self::refit(60, 60, ['--json' => true]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringStartsWith("{\n    \"", $tester->getDisplay());
        self::assertStringNotContainsString('Stored candidate', $tester->getDisplay());
        self::assertStringNotContainsString('held-out', $tester->getDisplay());
    }

    public function testThePriorWeightAndTheMinimumPerClassAreWholeNumbersOfAtLeastOne(): void
    {
        $tester = new CommandTester(self::command());

        foreach (['0', '-1', 'x', '1x', 'x1', '1.5', '100000', ' 1', ''] as $bad) {
            self::assertSame(2, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--prior-weight' => $bad]), $bad);
            self::assertStringContainsString('--prior-weight and --min-per-class take a number of at least 1.', self::flat($tester));
        }
        foreach (['0', '-1', 'x', '1x', 'x1', '1.5', '1000000', ' 1', ''] as $bad) {
            self::assertSame(2, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--min-per-class' => $bad]), $bad);
            self::assertStringContainsString('--prior-weight and --min-per-class take a number of at least 1.', self::flat($tester));
        }
        self::assertSame(2, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--prior-weight' => 5]));
        self::assertSame(2, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--min-per-class' => 5]));
        foreach ([['--prior-weight' => '1'], ['--prior-weight' => '99999'], ['--min-per-class' => '1'], ['--min-per-class' => '999999']] as $good) {
            self::assertSame(1, $tester->execute(['profile' => 'mup', '--tenant' => 'a'] + $good), 'valid options reach the refusal for too few labels');
        }
    }

    public function testTheHoldoutIsANumberFromFiveToFiftyPercent(): void
    {
        $tester = new CommandTester(self::command());

        foreach (['0.049', '0.51', '0', '1', 'abc', '0.3x', ''] as $bad) {
            self::assertSame(2, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--holdout' => $bad]), $bad);
            self::assertStringContainsString('--holdout takes a number from 0.05 to 0.5.', self::flat($tester));
        }
        self::assertSame(2, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--holdout' => 0.3]));
        foreach (['0.05', '0.5', '0.3'] as $good) {
            self::assertSame(1, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--holdout' => $good]), $good);
        }
    }

    public function testRefusalsOfTheQueryAreFailuresWithTheirMessage(): void
    {
        $tester = new CommandTester(self::command());

        self::assertSame(1, $tester->execute(['profile' => 'mup']));
        self::assertStringContainsString('tenant-scoped', self::flat($tester));
        self::assertSame(1, $tester->execute(['profile' => 'mup_plain', '--tenant' => 'a']));
        self::assertStringContainsString('has no dedupe', self::flat($tester));
    }

    public function testTheDefaultsAndTheCompletion(): void
    {
        $command = self::command();
        $definition = $command->getDefinition();

        self::assertSame('30', $definition->getOption('min-per-class')->getDefault());
        self::assertSame('text', $definition->getOption('format')->getDefault());
        self::assertSame('Share of the labels held back for the check (0.05 to 0.5)', $definition->getOption('holdout')->getDescription());
        self::assertSame(['mup', 'mus'], new CommandCompletionTester($command)->complete(['']));
    }
}
