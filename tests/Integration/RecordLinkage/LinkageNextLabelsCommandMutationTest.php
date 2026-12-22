<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageNextLabelsCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the output, the option text and the refusals of fuzzphony:linkage:next-labels (mutation round 1.2.4). */
final class LinkageNextLabelsCommandMutationTest extends TestCase
{
    use MutationWorld;

    private static function tester(): CommandTester
    {
        return new CommandTester(new LinkageNextLabelsCommand(self::linker()));
    }

    private static function flat(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    public function testTheTextOutputNamesTheKeysTheProbabilityTheReasonAndEveryFieldLevel(): void
    {
        $tester = self::tester();

        self::assertSame(0, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--limit' => '2']));
        $out = $tester->getDisplay();
        self::assertStringContainsString("6 ~ 7  P=1.0000  (near_match)\n", $out);
        self::assertStringContainsString("\n    name nickname +7.64; birth_place exact +6.32; birth_date one_off +3.91; tax_id missing +0.00\n", $out);
        self::assertStringContainsString("1 ~ 2  P=1.0000  (near_match)\n", $out);
        self::assertStringContainsString("\n    name exact +10.60; birth_place exact +6.32; birth_date exact +12.81; tax_id exact_valid +19.70\n", $out);
        self::assertStringContainsString('Decide them with: bin/console fuzzphony:linkage:decide mup <key_a> <key_b> same|different', $out);
    }

    public function testTheJsonIsPrettyPrinted(): void
    {
        $tester = self::tester();

        self::assertSame(0, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--limit' => '1', '--json' => true]));
        self::assertStringStartsWith("[\n    {\n        \"a\": 6,\n        \"b\": 7,\n", $tester->getDisplay());
        self::assertStringNotContainsString('Decide them with', $tester->getDisplay());
        self::assertSame(0, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--limit' => '1', '--format' => 'json']));
        self::assertStringStartsWith("[\n    {\n        \"a\": 6,", $tester->getDisplay());
    }

    public function testNothingToLabelIsSaidInWords(): void
    {
        $tester = self::tester();

        self::assertSame(0, $tester->execute(['profile' => 'mup', '--tenant' => 'nobody']));
        self::assertStringContainsString('No undecided pair to label (run fuzzphony:linkage:dedupe first, or everything is decided).', self::flat($tester));
        self::assertStringNotContainsString('Decide them with', $tester->getDisplay());
    }

    public function testTheLimitIsValidatedAsOneToThreeDigits(): void
    {
        $tester = self::tester();

        foreach (['x', '1000', '-1', '5x', 'x5', ' 5'] as $bad) {
            self::assertSame(2, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--limit' => $bad]), $bad);
            self::assertStringContainsString('--limit must be a number between 1 and 50.', self::flat($tester));
        }
        self::assertSame(0, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--limit' => '050']));
        self::assertStringContainsString('1 ~ 2', $tester->getDisplay());
    }

    public function testTheRefusalsOfTheQueryAreReportedAsFailures(): void
    {
        $tester = self::tester();

        self::assertSame(1, $tester->execute(['profile' => 'mup', '--tenant' => 'a', '--limit' => '0']));
        self::assertStringContainsString('The next-labels limit must be between 1 and 50, got 0.', self::flat($tester));
        self::assertSame(1, $tester->execute(['profile' => 'mup_plain', '--tenant' => 'a']));
        self::assertStringContainsString('has no dedupe', self::flat($tester));
        self::assertSame(1, $tester->execute(['profile' => 'mup']));
        self::assertStringContainsString('tenant-scoped', $tester->getDisplay());
    }

    public function testTheOptionDescriptionsNameTheLimitAndTheCompletionOffersDedupeProfilesOnly(): void
    {
        $command = new LinkageNextLabelsCommand(self::linker());

        self::assertSame('Pairs to show (1 to 50)', $command->getDefinition()->getOption('limit')->getDescription());
        self::assertSame('10', $command->getDefinition()->getOption('limit')->getDefault());
        self::assertSame(['mup', 'mus'], new CommandCompletionTester($command)->complete(['']));
    }
}
