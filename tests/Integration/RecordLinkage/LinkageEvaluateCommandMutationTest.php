<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageEvaluateCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the printed report, the option validation and the actor handling of fuzzphony:linkage:evaluate (mutation round 1.2.4). */
final class LinkageEvaluateCommandMutationTest extends TestCase
{
    use MutationWorld;

    /** @var list<string> */
    private array $files = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    /** @param list<string> $lines */
    private function csv(array $lines): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'fzmev');
        file_put_contents($path, "key_a,key_b,label,tenant\n" . implode("\n", $lines) . "\n");
        $this->files[] = $path;

        return $path;
    }

    private function good(): string
    {
        return $this->csv(['1,2,same,a', '4,5,same,a', '6,7,different,a']);
    }

    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/(?<=\s)-{3,}(?=\s)/', '', $tester->getDisplay())));
    }

    /** @param array<string, mixed> $options */
    private function evaluate(array $options, ?string $pairs = null): CommandTester
    {
        $tester = new CommandTester(new LinkageEvaluateCommand(self::linker()));
        $tester->execute($options + ['profile' => 'mup', 'pairs' => $pairs ?? $this->good(), '--tenant' => 'a']);

        return $tester;
    }

    public function testTheTextReportPrintsEverySectionWithItsNumbers(): void
    {
        $tester = $this->evaluate(['--errors' => '2']);
        $out = self::flat($tester);

        self::assertSame(0, $tester->getStatusCode());
        self::assertMatchesRegularExpression('/^Profile mup, weights v3, \d+\.\d ms /', $out);
        self::assertStringContainsString('3 line(s): 2 labelled same, 1 labelled different; 3 scored (2 same, 1 different)', $out);
        self::assertStringContainsString('Skipped: 0 malformed, 0 same key twice, 0 with a row that is missing or not visible, 0 of another tenant', $out);
        self::assertStringNotContainsString('Malformed line(s)', $out);
        self::assertStringContainsString('At the profile thresholds (match 0.9, review 0.3)', $out);
        self::assertStringContainsString('threshold TP FP FN TN precision recall F1 match 1 1 1 0 0.5000 0.5000 0.5000 review 1 1 1 0 0.5000 0.5000 0.5000 Review band: 0 pair(s), 0 of them truly the same', $out);
        self::assertStringNotContainsString('What if', $out);
        self::assertStringContainsString('Threshold sweep threshold TP FP FN TN precision recall F1 0.5 1 1 1 0 0.5000 0.5000 0.5000 0.8 1 1 1 0', $out);
        self::assertStringContainsString('0.999 1 1 1 0 0.5000 0.5000 0.5000 Best F1 at the threshold 0.999', $out);
        self::assertStringContainsString('False positives (labelled different, scored high)', $out);
        self::assertStringContainsString('6 7 P=1.0000 14.70 bits similarity 0.60 name nickname +7.64; birth_place exact +6.32; birth_date one_off +3.91; tax_id missing +0.00', $out);
        self::assertStringContainsString('False negatives (labelled same, scored low)', $out);
        self::assertStringContainsString('4 5 P=0.0001 -13.66 bits similarity 0.00 name disagree -4.07; birth_place disagree -3.50; birth_date disagree -2.92; tax_id missing +0.00', $out);
        self::assertStringContainsString("\n    name nickname +7.64;", $tester->getDisplay(), 'the field levels are indented under their pair');
    }

    public function testWithoutErrorsRequestedNoErrorSectionIsPrinted(): void
    {
        $out = self::flat($this->evaluate([]));

        self::assertStringNotContainsString('False positives', $out);
        self::assertStringNotContainsString('False negatives', $out);
    }

    public function testASectionOfErrorsIsSkippedWhenThereIsNoneOfThatKind(): void
    {
        $out = self::flat($this->evaluate(['--errors' => '2'], $this->csv(['1,2,same,a', '4,5,different,a'])));

        self::assertStringNotContainsString('False positives', $out);
        self::assertStringNotContainsString('False negatives', $out);
        self::assertStringContainsString('Best F1', $out);

        $onlyNegatives = self::flat($this->evaluate(['--errors' => '2'], $this->csv(['1,2,same,a', '4,5,same,a'])));
        self::assertStringNotContainsString('False positives', $onlyNegatives);
        self::assertStringContainsString('False negatives (labelled same, scored low) 4 5', $onlyNegatives);
    }

    public function testTheUndefinedBestF1IsSaidInWords(): void
    {
        $out = self::flat($this->evaluate([], $this->csv(['4,5,different,a'])));

        self::assertStringContainsString('Best F1: undefined (no threshold has both a precision and a recall)', $out);
        self::assertStringContainsString('n/a', $out);
    }

    public function testWhatIfPrintsItsOwnTables(): void
    {
        $tester = $this->evaluate(['--what-if' => 'match:0.97, review:0.7']);
        $out = self::flat($tester);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('What if (match 0.97, review 0.7) threshold TP FP FN TN precision recall F1 match 1 1 1 0 0.5000 0.5000 0.5000 review 1 1 1 0 0.5000 0.5000 0.5000 Review band: 0 pair(s), 0 of them truly the same Threshold sweep', $out);
        self::assertSame(2, substr_count($out, 'Review band:'));
    }

    public function testSkippedLinesAreCountedAndTheMalformedOnesListed(): void
    {
        $out = self::flat($this->evaluate([], $this->csv(['1,2,same,a', 'bad', '4,5,maybe,a', '1,1,same,a', '1,999,same,a', '1001,1002,same,b'])));

        self::assertStringContainsString('6 line(s): 4 labelled same, 0 labelled different; 1 scored (1 same, 0 different)', $out);
        self::assertStringContainsString('Skipped: 2 malformed, 1 same key twice, 1 with a row that is missing or not visible, 1 of another tenant', $out);
        self::assertStringContainsString('Malformed line(s): 3, 4 At the profile', $out);
    }

    public function testMoreMalformedLinesThanKeptEndWithAnEllipsis(): void
    {
        $lines = ['1,2,same,a'];
        for ($i = 0; $i < 25; ++$i) {
            $lines[] = 'bad' . $i;
        }
        $out = self::flat($this->evaluate([], $this->csv($lines)));

        self::assertStringContainsString('Skipped: 25 malformed', $out);
        self::assertMatchesRegularExpression('/Malformed line\(s\): 3(, \d+){19}, \.\.\. At the profile/', $out);

        $exact = [];
        for ($i = 0; $i < 20; ++$i) {
            $exact[] = 'bad' . $i;
        }
        self::assertStringNotContainsString('...', self::flat($this->evaluate([], $this->csv($exact))));
    }

    public function testTheJsonReportIsPrettyPrintedAndSuppressesTheText(): void
    {
        $tester = $this->evaluate(['--json' => true]);

        self::assertStringStartsWith("{\n    \"profile\": \"mup\",", $tester->getDisplay());
        self::assertStringNotContainsString('Threshold sweep', $tester->getDisplay());
        $tester = $this->evaluate(['--format' => 'json']);
        self::assertStringStartsWith("{\n    \"profile\": \"mup\",", $tester->getDisplay());
    }

    public function testEmptyTenantAndUserAreRefused(): void
    {
        foreach (['tenant', 'user'] as $option) {
            $tester = $this->evaluate(['--' . $option => '']);
            self::assertSame(1, $tester->getStatusCode(), $option);
            self::assertStringContainsString(sprintf('--%s needs a value.', $option), self::flat($tester));
        }
    }

    public function testTheActorOfTheEvaluationIsTheGivenTenantAndUser(): void
    {
        self::$actors = [];
        self::assertSame(0, $this->evaluate(['--user' => 'u'])->getStatusCode());
        self::assertSame('a', self::$actors[0]->tenant);
        self::assertSame('u', self::$actors[0]->user);

        self::$actors = [];
        self::assertSame(0, $this->evaluate([])->getStatusCode());
        self::assertSame('a', self::$actors[0]->tenant);
        self::assertNull(self::$actors[0]->user);
    }

    public function testTheErrorsOptionIsAWholeNumberUpToTheMaximum(): void
    {
        foreach (['x', '-1', '5x', 'x5', '1000', '101', ' 5', ''] as $bad) {
            $tester = $this->evaluate(['--errors' => $bad]);
            self::assertSame(1, $tester->getStatusCode(), $bad);
            self::assertStringContainsString('--errors takes a number from 0 to 100.', self::flat($tester));
        }
        self::assertSame(0, $this->evaluate(['--errors' => '100'])->getStatusCode());
        self::assertSame(0, $this->evaluate(['--errors' => '007'])->getStatusCode());
    }

    public function testTheWhatIfThresholdsAreParsedStrictly(): void
    {
        foreach (['match', 'bogus:0.5', 'match:0.9,match:0.8', 'match:abc', 'match:0.9:0.8', 'review', ':0.5', 'match:0.9,'] as $bad) {
            $tester = $this->evaluate(['--what-if' => $bad]);
            self::assertSame(1, $tester->getStatusCode(), $bad);
            self::assertStringContainsString('--what-if takes match:<0..1> and/or review:<0..1>, e.g. --what-if=match:0.97,review:0.7.', self::flat($tester));
        }
        $only = $this->evaluate(['--what-if' => 'review:0.4']);
        self::assertSame(0, $only->getStatusCode());
        self::assertStringContainsString('What if (match 0.9, review 0.4)', self::flat($only));
        self::assertStringContainsString('What if (match 0.8, review 0.3)', self::flat($this->evaluate(['--what-if' => ' match:0.8 '])));
    }

    public function testTheThresholdsOptionSetsTheSweep(): void
    {
        $out = self::flat($this->evaluate(['--thresholds' => '0.6,0.7']));

        self::assertStringContainsString('Threshold sweep threshold TP FP FN TN precision recall F1 0.6 1 1 1 0 0.5000 0.5000 0.5000 0.7 1 1 1 0 0.5000 0.5000 0.5000 Best F1', $out);
    }

    public function testRefusalsAreFailuresWithTheirMessage(): void
    {
        $tester = new CommandTester(new LinkageEvaluateCommand(self::linker()));

        self::assertSame(1, $tester->execute(['profile' => 'mup', 'pairs' => $this->good()]));
        self::assertStringContainsString('tenant-scoped', self::flat($tester));
        self::assertSame(1, $tester->execute(['profile' => 'mup_plain', 'pairs' => $this->good(), '--tenant' => 'a']));
        self::assertStringContainsString('has no trained weights for this tenant', self::flat($tester));
        self::assertSame(1, $tester->execute(['profile' => 'nope', 'pairs' => $this->good(), '--tenant' => 'a']));
        self::assertStringContainsString('unknown profile "nope"', self::flat($tester));
        self::$access = ['name'];
        self::assertSame(1, $tester->execute(['profile' => 'mup', 'pairs' => $this->good(), '--tenant' => 'a']));
        self::assertStringContainsString('reads every compared field', self::flat($tester));
        self::$access = null;
        self::assertSame(1, $tester->execute(['profile' => 'mup', 'pairs' => '/nonexistent/pairs.csv', '--tenant' => 'a']));
    }

    public function testTheCompletionOffersTheProfiles(): void
    {
        self::assertSame(['mup', 'mus', 'mup_plain'], new CommandCompletionTester(new LinkageEvaluateCommand(self::linker()))->complete(['']));
    }
}
