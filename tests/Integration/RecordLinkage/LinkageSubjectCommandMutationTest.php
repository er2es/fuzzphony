<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageSubjectCommand;
use Fuzzphony\RecordLinkage\Privacy\ErasureOptions;
use Fuzzphony\RecordLinkage\Review\ReviewDecision;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the printed subject report (every section and column) of fuzzphony:linkage:subject (mutation round 1.2.4). */
final class LinkageSubjectCommandMutationTest extends TestCase
{
    use MutationWorld;

    #[\Override]
    protected function setUp(): void
    {
        self::$access = null;
        self::$records = [];
        self::$actors = [];
        foreach (['review', 'decisions', 'decision_log', 'golden_override', 'membership_log'] as $table) {
            self::$connection->execute(sprintf('DELETE FROM %s', self::$names->linkageDedupe('mus', $table)));
        }
    }

    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/(?<=\s)-{3,}(?=\s)/', '', $tester->getDisplay())));
    }

    /** @param array<string, mixed> $options */
    private static function subject(string $key, array $options = []): CommandTester
    {
        $tester = new CommandTester(new LinkageSubjectCommand(self::linker()));
        $tester->execute($options + ['profile' => 'mus', 'key' => $key, '--tenant' => 'a']);

        return $tester;
    }

    private static function seedSubject(): void
    {
        $query = self::linker()->profile('mus')->asSystem()->forTenant('a');
        $query->decide(1, 2, ReviewDecision::Same, 'a note');
        $query->decide(1, 2, ReviewDecision::Different, 'second');
        $query->decide(1, 3, ReviewDecision::Different);
        $names = self::$names;
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, run_id, probability, levels, weights_version, previous) VALUES ('string:a', 1, 4, 1, 0.55, '{0,0,0,0}', 3, 's'), ('string:a', 1, 5, 1, NULL, '{0,0,0,0}', 3, NULL)", $names->linkageDedupe('mus', 'review')));
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, member, field, actor) VALUES ('string:a', 1, 'name', 'system:x')", $names->linkageDedupe('mus', 'golden_override')));
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, id, cluster_id, action, other, probability, event) VALUES ('string:a', 1, 7, 'join', 2, 0.97, 'joined'), ('string:a', 1, NULL, 'leave', NULL, NULL, 'left')", $names->linkageDedupe('mus', 'membership_log')));
    }

    public function testTheTitleTheBlockListAndTheClusterAreStated(): void
    {
        $out = self::flat(self::subject('1'));

        self::assertStringStartsWith('Linkage "mus", key 1 ===', $out);
        self::assertStringContainsString('Block list: not listed. Cluster 1: 1, 2 Pairs (last completed run)', $out);
        self::assertStringContainsString('Cluster: none. Pairs', self::flat(self::subject('999')));
    }

    public function testThePairsReviewDecisionsAndAuditAreListedWithEveryColumn(): void
    {
        self::seedSubject();
        $out = self::flat(self::subject('1'));

        self::assertStringContainsString('Pairs (last completed run) other P verdict fields 2 1.0000 match name=exact, birth_place=exact, birth_date=exact, tax_id=exact_valid Review', $out);
        self::assertStringContainsString('Review other P previous fields 4 0.5500 same name=exact, birth_place=exact, birth_date=exact, tax_id=exact_valid 5 - - name=exact, birth_place=exact, birth_date=exact, tax_id=exact_valid Decisions', $out);
        self::assertMatchesRegularExpression('/Decisions other decision at actor note 2 different \d{4}-[\d:TZ.-]+ system:api yes \(not shown\) 3 different \d{4}-[\d:TZ.-]+ system:api - Audit/', $out);
        self::assertMatchesRegularExpression('/Audit seq at action other decision previous actor via (\d+) \d{4}-[\d:TZ.-]+ decide 2 same - system:api api (?!\1 )\d+ \d{4}-[\d:TZ.-]+ decide 2 different same system:api api \d+ \d{4}-[\d:TZ.-]+ decide 3 different - system:api api/', $out);
    }

    public function testTheGoldenOverridesTheMembershipTrailAndTheLedgerAreListed(): void
    {
        self::seedSubject();
        $out = self::flat(self::subject('1'));

        self::assertMatchesRegularExpression('/Golden record overrides field actor at name system:x \d{4}-[\d:TZ.-]+ Membership trail seq at action cluster other P event \d+ \d{4}-[\d:TZ.-]+ join 7 2 0\.9700 joined \d+ \d{4}-[\d:TZ.-]+ leave - - left Incremental ledger: seen \d{4}-[\d:TZ.-]+, waiting to be processed\.$/', $out);
    }

    public function testTheOptionalSectionsAreLeftOutWhenThereIsNothingToShow(): void
    {
        $out = self::flat(self::subject('1'));

        self::assertStringNotContainsString('Golden record overrides', $out);
        self::assertStringNotContainsString('Membership trail', $out);
        self::assertStringContainsString('Incremental ledger: seen', $out);

        $plain = self::flat(self::subject('1', ['profile' => 'mup']));
        self::assertStringNotContainsString('Incremental ledger', $plain);
    }

    public function testAnErasedKeyNamesTheReasonAndTheTime(): void
    {
        self::linker()->profile('mus')->asSystem()->forTenant('b')->forget(1001, 'objection', new ErasureOptions(false));
        $out = self::flat(self::subject('1001', ['--tenant' => 'b']));

        self::assertMatchesRegularExpression('/Block list: objection since \d{4}-[\d:TZ.-]+\. Cluster: none\./', $out);
    }

    public function testTheJsonReportIsPrettyPrintedWithoutTheTables(): void
    {
        self::seedSubject();
        $tester = self::subject('1', ['--json' => true]);

        self::assertStringStartsWith("{\n    \"key\": 1,\n    \"profile\": \"mus\",\n    \"erased\": null,", $tester->getDisplay());
        self::assertStringNotContainsString('Pairs (last completed run)', $tester->getDisplay());
        self::assertStringStartsWith("{\n    \"key\": 1,", self::subject('1', ['--format' => 'json'])->getDisplay());
    }

    public function testARefusalIsAFailureWithItsMessage(): void
    {
        $tester = self::subject('not-a-number');
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('key', strtolower(self::flat($tester)));

        $noTenant = new CommandTester(new LinkageSubjectCommand(self::linker()));
        self::assertSame(1, $noTenant->execute(['profile' => 'mus', 'key' => '1']));
        self::assertStringContainsString('tenant-scoped', self::flat($noTenant));
    }
}
