<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageReviewCommand;
use Fuzzphony\Core\Support\Coerce;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the limit rule, the page text, the cursor and the JSON of fuzzphony:linkage:review (mutation round 1.2.4). */
final class LinkageReviewCommandMutationTest extends TestCase
{
    use MutationWorld;

    #[\Override]
    protected function setUp(): void
    {
        self::$access = null;
        self::$records = [];
        self::$actors = [];
        self::resetWorld();
        $privacy = self::privacy();
        $tenant = $privacy->tenantKey($privacy->dedupeProfiles('mus')[0], 'a');
        $run = Coerce::int(self::$connection->fetchValue(sprintf('SELECT max(run_id) FROM %s WHERE tenant = :t', self::$names->linkageDedupe('mus', 'runs')), ['t' => $tenant]));
        // 1~2 scored 0.8 with a previous decision, 3~4 not scored and guard cut, 5~6 scored 0.35
        foreach ([[1, 2, '0.8', 'false', "'d'"], [3, 4, 'NULL', 'true', 'NULL'], [5, 6, '0.35', 'false', 'NULL']] as [$a, $b, $p, $cut, $prev]) {
            self::$connection->execute(sprintf('INSERT INTO %s (tenant, a, b, run_id, probability, guard_cut, previous, levels, weights_version) VALUES (:t, %d, %d, :r, %s, %s, %s, ARRAY[1,1,1,1,1,1]::smallint[], 3)', self::$names->linkageDedupe('mus', 'review'), $a, $b, $p, $cut, $prev), ['t' => $tenant, 'r' => $run]);
        }
    }

    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    /** @param array<string, mixed> $options */
    private static function review(array $options): CommandTester
    {
        $tester = new CommandTester(new LinkageReviewCommand(self::linker()));
        $tester->execute($options + ['profile' => 'mus', '--tenant' => 'a']);

        return $tester;
    }

    public function testTheLimitIsAWholeNumberOfAtMostThreeDigits(): void
    {
        foreach (['x5', '5x', '1000', '', '-1', '1.5'] as $limit) {
            $tester = self::review(['--limit' => $limit]);

            self::assertSame(2, $tester->getStatusCode(), $limit);
            self::assertStringContainsString('--limit must be a number between 1 and 100.', self::flat($tester));
        }
        self::assertSame(0, self::review(['--limit' => '100'])->getStatusCode());
    }

    public function testEveryPairIsASectionWithItsScoreAndFlagsAndAFieldTable(): void
    {
        $tester = self::review([]);
        $display = $tester->getDisplay();

        self::assertSame(0, $tester->getStatusCode());
        self::assertMatchesRegularExpression('/^1 ~ 2  P=0\.8000  previous decision: different \(a row changed since\)\n-+\n/m', $display);
        self::assertMatchesRegularExpression('/^3 ~ 4  not scored  guard cut\n-+\n/m', $display);
        self::assertMatchesRegularExpression('/^5 ~ 6  P=0\.3500\n-+\n/m', $display);
        self::assertStringNotContainsString('P=0.3500  guard', $display);
        self::assertStringNotContainsString('Next page', $display);
        self::assertSame(3, substr_count($display, ' field '));
        self::assertMatchesRegularExpression('/ field +level +bits +m +u /', $display);
        self::assertMatchesRegularExpression('/ birth_place +close +\+4\.00 +0\.08 +0\.005 /', $display);
        self::assertMatchesRegularExpression('/ tax_id +exact_invalid +\+14\.87 +0\.03 +1\.0e-6 /', $display);
    }

    public function testAFullPageNamesTheNextCursorAndTheNextPageFollows(): void
    {
        $first = self::review(['--limit' => '1']);
        self::assertSame(1, substr_count($first->getDisplay(), ' field '));
        self::assertSame(1, preg_match('/^Next page: --after=(\S+)$/m', $first->getDisplay(), $m));
        $second = self::review(['--limit' => '1', '--after' => $m[1] ?? '']);

        self::assertSame(0, $second->getStatusCode());
        self::assertStringNotContainsString('3 ~ 4', $second->getDisplay());
        self::assertMatchesRegularExpression('/^(1 ~ 2|5 ~ 6|3 ~ 4)/m', $second->getDisplay());
        self::assertNotSame($first->getDisplay(), $second->getDisplay());
    }

    public function testATenantScopedIndexNeedsTheTenant(): void
    {
        $tester = new CommandTester(new LinkageReviewCommand(self::linker()));
        $tester->execute(['profile' => 'mus']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('[ERROR]', $tester->getDisplay());
        self::assertGreaterThan(20, strlen(self::flat($tester)));
        self::assertStringNotContainsString('1 ~ 2', $tester->getDisplay());
    }

    public function testAnEmptyQueueSaysSoWithoutASection(): void
    {
        self::$connection->execute(sprintf('DELETE FROM %s', self::$names->linkageDedupe('mus', 'review')));
        $tester = self::review([]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('[OK] No open review pair.', self::flat($tester));
    }

    public function testJsonIsThePrettyPage(): void
    {
        $tester = self::review(['--json' => true, '--limit' => '2']);
        $display = $tester->getDisplay();
        /** @var array{pairs: list<array<string, mixed>>, next: ?string} $page */
        $page = json_decode($display, true);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringStartsWith("{\n    \"pairs\": [\n        {\n            \"a\": ", $display);
        self::assertCount(2, $page['pairs']);
        self::assertIsString($page['next']);
        self::assertStringNotContainsString(' field ', $display);
    }

    public function testTheProfileIsCompletedFromTheDedupeProfilesOnly(): void
    {
        $tester = new CommandCompletionTester(new LinkageReviewCommand(self::linker()));

        self::assertEqualsCanonicalizing(['mup', 'mus'], $tester->complete(['']));
    }
}
