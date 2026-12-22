<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageAdviseCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the printed advice, the option validation and the defaults of fuzzphony:linkage:advise (mutation round 1.2.4). */
final class LinkageAdviseCommandMutationTest extends TestCase
{
    use MutationWorld;

    private static function command(): LinkageAdviseCommand
    {
        [$store, $trainer, $profiles] = self::tuning();

        return new LinkageAdviseCommand(self::linker(), $store, $trainer, $profiles);
    }

    /** the display with every run of blanks folded into one, so table padding and terminal width do not matter */
    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/(?<=\s)-{3,}(?=\s)/', '', $tester->getDisplay())));
    }

    /** @param array<string, mixed> $options */
    private static function advise(int $same, int $different, bool $invert, array $options = []): CommandTester
    {
        self::seedLabels($same, $different, 3, 0, $invert);
        try {
            $tester = new CommandTester(self::command());
            self::assertSame(0, $tester->execute(['profile' => 'mup', '--tenant' => 'a'] + $options));
        } finally {
            self::clearLabels();
        }

        return $tester;
    }

    public function testAnAdviceThatReachesTheTargetPrintsTheTablesAndTheRecommendedThresholds(): void
    {
        $out = self::flat(self::advise(40, 40, false, ['--target-precision' => '0.5']));

        self::assertStringContainsString('Profile mup: 40 same, 40 different labels used (0 stale or unusable)', $out);
        self::assertStringContainsString('At the profile thresholds (match 0.9, review 0.3)', $out);
        self::assertStringContainsString('threshold TP FP FN TN precision recall precision 95% CI match 40 0 0 40 1.0000 1.0000 0.912-1.000 review 40 0 0 40 1.0000 1.0000 0.912-1.000', $out);
        self::assertStringContainsString('Sweep threshold TP FP FN TN precision recall precision 95% CI 0.3 40 0 0 40 1.0000 1.0000 0.912-1.000 0.5 40 0 0 40', $out);
        self::assertStringContainsString('0.999 40 0 0 40 1.0000 1.0000 0.912-1.000', $out);
        self::assertStringContainsString('Advice (target precision 0.50, recall 0.95): match 0.3, review 0.3', $out);
        self::assertStringContainsString('Nothing was changed. Thresholds are set in the profile (thresholds: match, review).', $out);
    }

    public function testAdviceThatNoThresholdCanMeetSaysNoneAndPrintsEveryNote(): void
    {
        $out = self::flat(self::advise(60, 60, true));

        self::assertStringContainsString('match 0 60 60 0 0.0000 0.0000 0.000-0.060', $out);
        self::assertStringContainsString('Advice (target precision 0.99, recall 0.95): match none, review none', $out);
        self::assertStringContainsString('No threshold reaches a precision of 0.99 with at least 20 labelled pairs above it: no match threshold is recommended', $out);
        self::assertStringContainsString('No threshold keeps 95% of the labelled same pairs: no review threshold is recommended.', $out);
        self::assertStringContainsString('The decisions are a biased sample (pairs near the thresholds)', $out);
    }

    public function testAMissingPrecisionAndMissingIntervalArePrintedAsNotAvailable(): void
    {
        $out = self::flat(self::advise(60, 0, true));

        self::assertStringContainsString('match 0 0 60 0 n/a 0.0000 n/a review 0 0 60 0 n/a 0.0000 n/a', $out);
        self::assertStringContainsString('Not enough labels for advice: 60 same and 0 different, at least 30 of each are needed.', $out);
        self::assertStringNotContainsString('Advice (target precision', $out);
    }

    public function testTheNotesAreWrittenInTheCommentStyle(): void
    {
        self::seedLabels(40, 40);
        try {
            $tester = new CommandTester(self::command());
            self::assertSame(0, $tester->execute(['profile' => 'mup', '--tenant' => 'a'], ['decorated' => true]));
        } finally {
            self::clearLabels();
        }

        self::assertStringContainsString("\033[33mThe decisions are a biased sample (pairs near the thresholds): recall is relative to the labelled pairs, not to all pairs.\033[39m", $tester->getDisplay());
    }

    public function testTheJsonIsPrettyPrintedAndDoesNotPrintTheTables(): void
    {
        $tester = self::advise(40, 40, false, ['--json' => true]);

        self::assertStringStartsWith("{\n    \"labels\": {\n        \"same\": 40,\n", $tester->getDisplay());
        self::assertStringNotContainsString('Nothing was changed', $tester->getDisplay());
    }

    public function testTheMinimumPerClassDecidesWhetherThereIsEnoughEvidence(): void
    {
        self::assertStringContainsString('Advice (target precision', self::flat(self::advise(30, 30, false)));
        self::assertStringContainsString('Advice (target precision', self::flat(self::advise(40, 40, false, ['--min-per-class' => '40'])));
        self::assertStringContainsString('Not enough labels for advice: 40 same and 40 different, at least 41 of each are needed.', self::flat(self::advise(40, 40, false, ['--min-per-class' => '41'])));
        self::assertStringContainsString('at least 1 of each are needed', self::flat(self::advise(0, 0, false, ['--min-per-class' => '1'])));
    }

    public function testTheTargetsAreFractionsStrictlyBetweenZeroAndOne(): void
    {
        $tester = new CommandTester(self::command());

        foreach (['0', '1', '0.0', '1.0', '1.5', '-0.5', 'abc', '0.5x', ''] as $bad) {
            self::assertSame(1, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--target-precision' => $bad]), $bad);
            self::assertStringContainsString('--target-precision takes a number above 0 and below 1.', self::flat($tester));
            self::assertSame(1, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--target-recall' => $bad]), $bad);
            self::assertStringContainsString('--target-recall takes a number above 0 and below 1.', self::flat($tester));
        }
        self::assertSame(1, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--target-precision' => 0.5]), 'only the text form of a number is accepted');
        self::assertSame(0, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--target-precision' => '0.001', '--target-recall' => '0.999']));
        self::assertStringContainsString('(target precision 0.00', self::flat(self::advise(40, 40, false, ['--target-precision' => '0.001', '--target-recall' => '0.999'])));
    }

    public function testTheMinimumPerClassIsAPositiveWholeNumberOfAtMostSixDigits(): void
    {
        $tester = new CommandTester(self::command());

        foreach (['0', '-1', 'x', '1x', 'x1', '1.5', '1234567', ' 1', ''] as $bad) {
            self::assertSame(1, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--min-per-class' => $bad]), $bad);
            self::assertStringContainsString('--min-per-class takes a number of at least 1.', self::flat($tester));
        }
        self::assertSame(1, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--min-per-class' => 5]));
        self::assertSame(0, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--min-per-class' => '999999']));
        self::assertSame(0, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--min-per-class' => '1']));
    }

    public function testRefusalsOfTheQueryAreFailuresWithTheirMessage(): void
    {
        $tester = new CommandTester(self::command());

        self::assertSame(1, $tester->execute(['profile' => 'mup']));
        self::assertStringContainsString('tenant-scoped', self::flat($tester));
        self::assertSame(1, $tester->execute(['profile' => 'mup_plain', '--tenant' => 'a']));
        self::assertStringContainsString('has no dedupe', self::flat($tester));
    }

    public function testTheDefaultsAndTheCompletionOfTheProfileArgument(): void
    {
        $command = self::command();
        $definition = $command->getDefinition();

        self::assertSame('0.99', $definition->getOption('target-precision')->getDefault());
        self::assertSame('0.95', $definition->getOption('target-recall')->getDefault());
        self::assertSame('30', $definition->getOption('min-per-class')->getDefault());
        self::assertSame('text', $definition->getOption('format')->getDefault());
        self::assertSame(['mup', 'mus'], new CommandCompletionTester($command)->complete(['']));
    }
}
