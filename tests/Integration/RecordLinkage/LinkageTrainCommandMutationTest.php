<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageTrainCommand;
use Fuzzphony\RecordLinkage\Weights\Freshness;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the printed training report, the exit codes and the stale/force/all-tenants handling of fuzzphony:linkage:train (mutation round 1.2.4). */
final class LinkageTrainCommandMutationTest extends TestCase
{
    use MutationWeightsWorld;

    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/(?<=\s)-{3,}(?=\s)/', '', $tester->getDisplay())));
    }

    /** @param array<string, mixed> $options */
    private static function train(array $options, bool $withFreshness = false): CommandTester
    {
        $freshness = $withFreshness ? new Freshness(self::$fuzzphony, self::$profiles, self::$connection, self::$names) : null;
        $tester = new CommandTester(new LinkageTrainCommand(self::trainer(), self::$store, self::$profiles, $freshness));
        $tester->execute($options + ['--sample' => '600', '--random-pairs' => '3000']);

        return $tester;
    }

    public function testADryRunPrintsTheTrainingTheTablesAndStoresNothing(): void
    {
        $started = microtime(true);
        $tester = self::train(['profile' => 'person', '--dry-run' => true]);
        $elapsed = microtime(true) - $started;
        $out = self::flat($tester);

        self::assertSame(0, $tester->getStatusCode());
        self::assertMatchesRegularExpression('/^1200 rows, sample 600, 3000 random pairs, \d+ candidate pairs, lambda 0\.\d{4}, (\d+\.\d) s Field Level m u Weight \(bits\) name exact 0\.\d{4} 0\.\d{6} [+-]\d+\.\d\d same_tokens /', $out);
        self::assertSame(1, preg_match('/, lambda 0\.\d{4}, (\d+\.\d) s /', $out, $seconds));
        self::assertLessThanOrEqual($elapsed + 0.5, (float) $seconds[1], 'the training time is the elapsed time in seconds');
        self::assertMatchesRegularExpression('/birth_date exact 0\.\d{4} 0\.\d{6} [+-]\d+\.\d\d swapped /', $out);
        self::assertMatchesRegularExpression('/Frequent values \(term-frequency adjusted\): name \d+ Pass Pairs Iterations Converged Lambda tax_id [1-9]\d* [1-9]\d* yes 1\.0000 name [1-9]\d* [1-9]\d* yes 0\.(?!0000)\d{4} /', $out);
        self::assertStringContainsString('[NOTE] Dry run: nothing was stored.', $out);
        self::assertStringNotContainsString('Stored', $out);
        self::assertStringNotContainsString('Tenant', $out);
        self::assertSame([], self::rows());
    }

    public function testAFieldKeptAtItsPriorIsReportedAsAWarning(): void
    {
        $tester = self::train(['profile' => 'ids', '--dry-run' => true]);

        self::assertMatchesRegularExpression('/\[WARNING\] "tax_id": never free in a pass with pairs: m keeps its prior /', self::flat($tester));
        self::assertStringContainsString('[WARNING] lambda 1.000 is above 0.30: a match share that high', self::flat($tester));
    }

    public function testATrainingThatConvergedIsStoredAndActivated(): void
    {
        $tester = self::train(['profile' => 'person']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('[OK] Stored and activated version 1 of profile "person".', self::flat($tester));
        self::assertSame([[1, true]], self::rows());
    }

    public function testATrainingThatDidNotConvergeIsStoredButNotActivatedUnlessForced(): void
    {
        $tester = self::train(['profile' => 'person', '--max-iterations' => '1']);
        $out = self::flat($tester);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('[WARNING] EM did not converge within --max-iterations.', $out);
        self::assertMatchesRegularExpression('/tax_id [1-9]\d* 1 no 1\.0000 name [1-9]\d* 1 no 0\.(?!0000)\d{4}/', $out);
        self::assertStringContainsString('[ERROR] Stored version 1 of profile "person" but did NOT activate it: EM did not converge (the active version is unchanged). Train again with more --max-iterations, or activate it anyway with fuzzphony:linkage:weights person --activate=1 --force.', $out);
        self::assertSame([[1, false]], self::rows());

        $forced = self::train(['profile' => 'person', '--max-iterations' => '1', '--force' => true]);
        self::assertSame(0, $forced->getStatusCode());
        self::assertStringContainsString('[OK] Stored and activated version 2 of profile "person" (--force: EM did not converge).', self::flat($forced));
        self::assertSame([[1, false], [2, true]], self::rows());
    }

    public function testTheNotActivatedMessageNamesTheTenant(): void
    {
        $tester = self::train(['profile' => 'tenants', '--tenant' => 'a', '--max-iterations' => '1']);
        $out = self::flat($tester);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringStartsWith('Tenant a 1100 rows,', $out);
        self::assertStringContainsString('fuzzphony:linkage:weights tenants --activate=1 --force --tenant=a.', $out);
    }

    public function testAllTenantsTrainsEachOneAndReportsTheOneThatCannotBeTrained(): void
    {
        $tester = self::train(['profile' => 'tenants2', '--all-tenants' => true]);
        $out = self::flat($tester);

        self::assertSame(1, $tester->getStatusCode(), 'one tenant failed');
        self::assertMatchesRegularExpression('/^Tenant a \[ERROR\] Linkage profile "tenants2" has 100 rows for this tenant, fewer than the 1000 a training needs \(--min-rows\): its weights would be noise\. Tenant b 1100 rows, /', $out);
        self::assertStringContainsString('[OK] Stored and activated version 1 of profile "tenants2".', $out);
        self::assertSame([[1, true]], self::rows('tenants2'), 'the failing tenant did not stop the next one');
    }

    public function testASingleFailureOutsideAllTenantsIsReportedOnce(): void
    {
        $tester = self::train(['profile' => 'tenants', '--tenant' => 'b']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame(1, substr_count(self::flat($tester), 'fewer than the 1000 a training needs'));
    }

    public function testTenantAndAllTenantsExcludeEachOther(): void
    {
        $tester = self::train(['profile' => 'tenants', '--tenant' => 'a', '--all-tenants' => true]);

        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('Give --tenant or --all-tenants, not both.', self::flat($tester));
        self::assertSame([], self::rows('tenants'));
    }

    public function testTheNumericOptionsTakeWholeNumbers(): void
    {
        foreach (['sample', 'random-pairs', 'max-iterations', 'seed', 'min-rows'] as $option) {
            foreach (['x', '1x', 'x1', '-1', '1.5', ''] as $bad) {
                $tester = self::train(['profile' => 'person', '--' . $option => $bad]);
                self::assertSame(1, $tester->getStatusCode(), $option . ' ' . $bad);
                self::assertStringContainsString(sprintf('--%s takes a whole number.', $option), self::flat($tester));
            }
        }
        self::assertSame(1, self::train(['profile' => 'person', '--seed' => 7])->getStatusCode(), 'only the text form of a number');
    }

    public function testIfStaleSkipsAFreshProfileAndTrainsADueOne(): void
    {
        $due = self::train(['profile' => 'person', '--if-stale' => true], true);
        self::assertSame(0, $due->getStatusCode());
        self::assertMatchesRegularExpression('/^Training is due: .+\.\s+1200 rows, /', self::flat($due));
        self::assertSame([[1, true]], self::rows());

        $fresh = self::train(['profile' => 'person', '--if-stale' => true], true);
        self::assertSame(0, $fresh->getStatusCode());
        self::assertSame('Linkage profile "person" is fresh (the active weights fit the profile, the row count is within 25 % of the training): no training needed.', self::flat($fresh));
        self::assertSame([[1, true]], self::rows(), 'nothing was trained');

        $plain = self::train(['profile' => 'person'], true);
        self::assertStringContainsString('Stored and activated version 2', self::flat($plain));
        self::assertSame([[1, false], [2, true]], self::rows(), 'without --if-stale a fresh profile is trained anyway');
    }

    public function testIfStaleNamesTheTenantAndWithoutAFreshnessCheckTrainsAnyway(): void
    {
        self::train(['profile' => 'tenants', '--tenant' => 'a'], true);
        $fresh = self::train(['profile' => 'tenants', '--tenant' => 'a', '--if-stale' => true], true);
        self::assertSame('Tenant a Linkage profile "tenants" for this tenant is fresh (the active weights fit the profile, the row count is within 25 % of the training): no training needed.', self::flat($fresh));

        $unchecked = self::train(['profile' => 'person', '--if-stale' => true], false);
        self::assertSame(0, $unchecked->getStatusCode());
        self::assertStringContainsString('Stored and activated version 1 of profile "person".', self::flat($unchecked));
    }

    public function testTheCompletionOffersEveryProfileAndTheDefaultsMatchTheTrainOptions(): void
    {
        $command = new LinkageTrainCommand(self::trainer(), self::$store, self::$profiles);

        self::assertSame(['person', 'tenants', 'tenants2', 'ids', 'unique'], new CommandCompletionTester($command)->complete(['']));
        self::assertSame('20000', $command->getDefinition()->getOption('sample')->getDefault());
        self::assertSame('200000', $command->getDefinition()->getOption('random-pairs')->getDefault());
        self::assertSame('100', $command->getDefinition()->getOption('max-iterations')->getDefault());
        self::assertSame('42', $command->getDefinition()->getOption('seed')->getDefault());
        self::assertSame('1000', $command->getDefinition()->getOption('min-rows')->getDefault());
    }
}
