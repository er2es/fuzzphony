<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageWeightsCommand;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Training\TrainingResult;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the listing, the version table and the activation guards of fuzzphony:linkage:weights (mutation round 1.2.4). */
final class LinkageWeightsCommandMutationTest extends TestCase
{
    use MutationWeightsWorld;

    private static function command(): LinkageWeightsCommand
    {
        return new LinkageWeightsCommand(self::$store, self::trainer(), self::$profiles);
    }

    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/(?<=\s)-{3,}(?=\s)/', '', $tester->getDisplay())));
    }

    /** @param array<string, mixed> $options */
    private static function weights(array $options): CommandTester
    {
        $tester = new CommandTester(self::command());
        $tester->execute($options + ['profile' => 'person']);

        return $tester;
    }

    public function testTheListShowsEveryVersionWithItsTrainingFacts(): void
    {
        self::$store->save(self::trained());
        self::$store->save(self::trained(lambda: 0.2, converged: false, fallbacks: ['tax_id' => 'why', 'birth_date' => 'why']));
        $tester = self::weights([]);
        $out = self::flat($tester);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Tenant Version Active Trained at Rows Seed Lambda Converged Kept at priors', $out);
        self::assertMatchesRegularExpression('/ - 2 yes \d{4}-\d\d-\d\dT[\d:]+Z 1200 42 0\.2000 no tax_id, birth_date /', $out);
        self::assertMatchesRegularExpression('/ - 1 \d{4}-\d\d-\d\dT[\d:]+Z 1200 42 0\.1000 yes$/', $out);
        self::assertStringNotContainsString('Field Level', $out);
    }

    public function testTheListOfATenantNamesTheTenantKey(): void
    {
        self::$store->save(self::trained('tenants', 'string:a'));
        $tester = self::weights(['profile' => 'tenants', '--tenant' => 'a']);

        self::assertMatchesRegularExpression('/ string:a 1 yes \d{4}-/', self::flat($tester));
        self::assertStringNotContainsString('string:a', self::flat(self::weights(['profile' => 'tenants', '--tenant' => 'b'])));
    }

    public function testAnEmptyStoreIsAWarningNotAFailureUnlessAVersionWasAsked(): void
    {
        $tester = self::weights([]);
        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('No stored weights: run bin/console fuzzphony:linkage:train person', self::flat($tester));

        $tester = self::weights(['--version' => '3']);
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('No stored weights of that version: run bin/console fuzzphony:linkage:train person', self::flat($tester));
    }

    public function testAVersionPrintsItsHeaderTheModelTableAndTheStats(): void
    {
        self::$store->save(self::trained());
        self::$store->save(self::trained(lambda: 0.2, converged: false, fallbacks: ['tax_id' => 'why']));
        $tester = self::weights(['--version' => '2']);
        $out = self::flat($tester);

        self::assertSame(0, $tester->getStatusCode());
        self::assertMatchesRegularExpression('/^Version 2 \(active\), trained \d{4}-\d\d-\d\dT[\d:]+Z on 1200 rows \(seed 42\), lambda 0\.2000 Field Level m u Weight \(bits\) name exact 0\.6200 0\.000400 \+10\.60 same_tokens 0\.0500 0\.000050 \+9\.97 /', $out);
        self::assertStringContainsString('disagree 0.0550 0.923050 -4.07 birth_date exact 0.7200 0.000100 +12.81', $out);
        self::assertMatchesRegularExpression('/ \{"rows":1200,.*"converged":false,"fallbacks":\{"tax_id":"why"\}.*\}$/', $out);
        self::assertStringContainsString("\n {\"rows\":1200", $tester->getDisplay(), 'the stats line is indented by one blank');
        self::assertStringNotContainsString('Kept at priors', $out);

        $first = self::flat(self::weights(['--version' => '1']));
        self::assertStringStartsWith('Version 1, trained', $first);
        self::assertStringNotContainsString('(active)', $first);
    }

    public function testAVersionWithoutAConvergenceFlagCountsAsNotConverged(): void
    {
        $base = self::trained();
        $stats = $base->stats;
        unset($stats['converged'], $stats['fallbacks']);
        self::$store->save(self::trained());
        self::$store->save(new TrainingResult('person', $base->index, '', $base->model, $base->hashes, 1200, 42, $stats), false);

        self::assertMatchesRegularExpression('/ - 2 \d{4}-[\d:TZ-]+ 1200 42 0\.1000 no - 1 yes /', self::flat(self::weights([])));
        $tester = self::weights(['--activate' => '2']);
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('EM did not converge in that training', self::flat($tester));
    }

    public function testTheTenantOfAVersionIsNamedInItsHeader(): void
    {
        self::$store->save(self::trained('tenants', 'string:a'));

        self::assertMatchesRegularExpression('/^Version 1 of tenant string:a \(active\), trained/', self::flat(self::weights(['profile' => 'tenants', '--tenant' => 'a', '--version' => '1'])));
    }

    public function testFrequentValuesAreListedOnlyForFieldsThatHaveThem(): void
    {
        $base = self::trained();
        $model = new Model($base->model->lambda, $base->model->params, ['name' => ['nagy' => 2.0, 'kiss' => 3.0], 'birth_date' => []]);
        self::$store->save(new TrainingResult('person', $base->index, '', $model, $base->hashes, 1200, 42, $base->stats));
        $out = self::flat(self::weights(['--version' => '1']));

        self::assertStringContainsString('Frequent values (term-frequency adjusted): name 2', $out);
        self::assertStringNotContainsString('birth_date 0', $out);
        self::assertStringNotContainsString('name 2, birth_date', $out);
    }

    public function testTheVersionAndActivateOptionsTakeWholeNumbers(): void
    {
        foreach (['version', 'activate'] as $option) {
            foreach (['x', '1x', 'x1', '-1', '1.5', ' 1', ''] as $bad) {
                $tester = self::weights(['--' . $option => $bad]);
                self::assertSame(2, $tester->getStatusCode(), $option . ' ' . $bad);
                self::assertStringContainsString(sprintf('--%s takes a version number.', $option), self::flat($tester));
            }
        }
        self::assertSame(2, self::weights(['--version' => 1])->getStatusCode(), 'only the text form of a number');
    }

    public function testActivatingAConvergedVersionSaysSoAndMovesTheActiveFlag(): void
    {
        self::$store->save(self::trained());
        self::$store->save(self::trained());
        $tester = self::weights(['--activate' => '1']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('[OK] Version 1 of profile "person" is active.', self::flat($tester));
        self::assertSame([[1, true], [2, false]], self::rows());
    }

    public function testAVersionThatDidNotConvergeNeedsForce(): void
    {
        self::$store->save(self::trained());
        self::$store->save(self::trained(converged: false), false);
        $tester = self::weights(['--activate' => '2']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Version 2 of profile "person" was not activated: EM did not converge in that training. Retrain, or give --force.', self::flat($tester));
        self::assertSame([[1, true], [2, false]], self::rows(), 'nothing changed');

        self::assertSame(0, self::weights(['--activate' => '2', '--force' => true])->getStatusCode());
        self::assertSame([[1, false], [2, true]], self::rows());
    }

    public function testAVersionTrainedForOtherComparatorsIsRefusedWithTheFirstProblem(): void
    {
        $base = self::trained();
        $params = $base->model->params;
        $params['other'] = $params['name'];
        self::$store->save(self::trained());
        self::$store->save(new TrainingResult('person', $base->index, '', new Model($base->model->lambda, $params), $base->hashes, 1200, 42, $base->stats), false);
        $tester = self::weights(['--activate' => '2']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('was not activated: it was trained for other comparators, its lookups would be refused (the model has field "other", the profile does not', self::flat($tester));
        self::assertSame([[1, true], [2, false]], self::rows());

        self::$store->save(new TrainingResult('person', $base->index, '', $base->model, ['name' => 'stale'] + $base->hashes, 1200, 42, $base->stats), false);
        $tester = self::weights(['--activate' => '3']);
        self::assertStringContainsString('(field "name": the comparator changed since the training)', self::flat($tester));
        self::assertSame(0, self::weights(['--activate' => '3', '--force' => true])->getStatusCode());
        self::assertSame([[1, false], [2, false], [3, true]], self::rows());
    }

    public function testActivatingAMissingVersionReportsItAndATenantIndexNeedsATenant(): void
    {
        $tester = self::weights(['--activate' => '9']);
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Linkage profile "person" has no stored weights version 9.', self::flat($tester));

        self::$store->save(self::trained('tenants', 'string:a'));
        $tester = self::weights(['profile' => 'tenants', '--activate' => '1']);
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('requires forTenant()', self::flat($tester));
        self::assertSame(0, self::weights(['profile' => 'tenants', '--activate' => '1', '--tenant' => 'a'])->getStatusCode());
    }

    public function testAnUnknownProfileIsAFailureWithItsMessage(): void
    {
        $tester = self::weights(['profile' => 'nope']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('unknown profile "nope"', self::flat($tester));
    }

    public function testTheCompletionOffersEveryProfile(): void
    {
        self::assertSame(['person', 'tenants', 'tenants2', 'ids', 'unique'], new CommandCompletionTester(self::command())->complete(['']));
    }
}
