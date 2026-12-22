<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageAuditCommand;
use Fuzzphony\Bundle\Command\LinkageForgetCommand;
use Fuzzphony\Core\Support\Coerce;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the anchor, the anchor check, the broken-chain and the success messages of fuzzphony:linkage:audit (mutation round 1.2.4). */
final class LinkageAuditCommandMutationTest extends TestCase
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

    private static function log(): string
    {
        return self::$names->linkageDedupe('mus', 'decision_log');
    }

    private static function tenant(): string
    {
        $privacy = self::privacy();

        return $privacy->tenantKey($privacy->dedupeProfiles('mus')[0], 'a');
    }

    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    /** @param array<string, mixed> $options */
    private static function audit(array $options): CommandTester
    {
        $tester = new CommandTester(new LinkageAuditCommand(self::privacy()));
        $tester->execute($options + ['profile' => 'mus', '--tenant' => 'a']);

        return $tester;
    }

    private static function anchor(): string
    {
        return trim(self::audit(['--anchor' => true])->getDisplay());
    }

    /** Writes chained audit rows (forgets and undos). */
    private static function chain(): void
    {
        $forget = new CommandTester(new LinkageForgetCommand(self::linker(), self::privacy()));
        foreach (['3', '4'] as $key) {
            $forget->execute(['profile' => 'mus', '--tenant' => 'a', 'keys' => [$key]]);
            $forget->execute(['profile' => 'mus', '--tenant' => 'a', 'keys' => [$key], '--undo' => true]);
        }
    }

    public function testTheAnchorIsTheNewestSeqAndItsHash(): void
    {
        self::chain();
        $tester = self::audit(['--anchor' => true]);
        $newest = self::$connection->fetchAll(sprintf("SELECT seq, encode(row_hash, 'hex') AS h FROM %s WHERE tenant = :t ORDER BY seq DESC LIMIT 1", self::log()), ['t' => self::tenant()])[0];

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(Coerce::str($newest['seq']) . ':' . Coerce::str($newest['h']) . "\n", $tester->getDisplay());
    }

    public function testNoChainedRowYetIsAWarningNotAnAnchor(): void
    {
        self::$connection->execute(sprintf("DELETE FROM %s WHERE tenant = :t", self::log()), ['t' => self::tenant()]);
        $tester = self::audit(['--anchor' => true]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('[WARNING] No chained audit row yet.', self::flat($tester));
    }

    public function testAnUnchainedNewestRowIsNoAnchorEither(): void
    {
        self::chain();
        self::$connection->execute(sprintf("UPDATE %s SET row_hash = NULL, prev_hash = NULL WHERE tenant = :t AND seq = (SELECT max(seq) FROM %s WHERE tenant = :t2)", self::log(), self::log()), ['t' => self::tenant(), 't2' => self::tenant()]);

        self::assertStringContainsString('No chained audit row yet.', self::audit(['--anchor' => true])->getDisplay());
    }

    public function testAnAnchorTakenNowHoldsAndTheSuccessSaysSo(): void
    {
        self::chain();
        $tester = self::audit(['--check-anchor' => self::anchor()]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertMatchesRegularExpression('/\[OK\] \d+ audit row\(s\) verified; the anchor holds\./', self::flat($tester));
    }

    public function testAPlainVerifyDoesNotClaimAnAnchor(): void
    {
        self::chain();
        $tester = self::audit([]);
        $count = self::$connection->fetchValue(sprintf("SELECT count(*) FROM %s WHERE tenant = :t AND row_hash IS NOT NULL", self::log()), ['t' => self::tenant()]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('[OK] ' . Coerce::int($count) . ' audit row(s) verified.', trim(self::flat($tester)));
    }

    public function testRowsWithoutAHashAreCounted(): void
    {
        self::chain();
        self::$connection->execute(sprintf("UPDATE %s SET row_hash = NULL, prev_hash = NULL WHERE tenant = :t AND seq = (SELECT max(seq) FROM %s WHERE tenant = :t2)", self::log(), self::log()), ['t' => self::tenant(), 't2' => self::tenant()]);
        $tester = self::audit([]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertMatchesRegularExpression('/\[OK\] \d+ audit row\(s\) verified, 1 without a hash\./', self::flat($tester));
    }

    public function testAMalformedAnchorIsInvalid(): void
    {
        foreach (['nonsense', '5:abc', 'x' . '7:' . str_repeat('a', 64), '7:' . str_repeat('a', 64) . 'z'] as $bad) {
            $tester = self::audit(['--check-anchor' => $bad]);

            self::assertSame(2, $tester->getStatusCode(), $bad);
            self::assertStringContainsString('An anchor is "<seq>:<hash>" as --anchor printed it.', self::flat($tester));
        }
    }

    public function testAnUppercaseHashIsAccepted(): void
    {
        self::chain();
        [$seq, $hash] = explode(':', self::anchor());
        $tester = self::audit(['--check-anchor' => $seq . ':' . strtoupper($hash)]);

        self::assertSame(0, $tester->getStatusCode());
    }

    public function testAnAnchorOfARewrittenRowDoesNotHold(): void
    {
        self::chain();
        [$seq, $hash] = explode(':', self::anchor());
        $tester = self::audit(['--check-anchor' => $seq . ':' . str_repeat('0', 64)]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('The anchor does not hold: audit row ' . $seq . ' is gone or has another hash (rows were deleted or rewritten).', self::flat($tester));
        self::assertNotSame(str_repeat('0', 64), $hash);
    }

    public function testAnAnchorOfAGoneRowDoesNotHold(): void
    {
        self::chain();
        [$seq, $hash] = explode(':', self::anchor());
        $tester = self::audit(['--check-anchor' => (Coerce::int($seq) + 1000) . ':' . $hash]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('audit row ' . (Coerce::int($seq) + 1000) . ' is gone', self::flat($tester));
    }

    public function testTheAnchorSeqIsTakenFromTheFirstGroup(): void
    {
        self::chain();
        [$seq, $hash] = explode(':', self::anchor());
        $rows = self::$connection->fetchAll(sprintf("SELECT seq, encode(row_hash, 'hex') AS h FROM %s WHERE tenant = :t AND row_hash IS NOT NULL ORDER BY seq", self::log()), ['t' => self::tenant()]);
        $other = $rows[0];

        self::assertNotSame((int) $seq, Coerce::int($other['seq']));
        self::assertSame(1, self::audit(['--check-anchor' => Coerce::str($other['seq']) . ':' . $hash])->getStatusCode());
        self::assertSame(0, self::audit(['--check-anchor' => Coerce::str($other['seq']) . ':' . Coerce::str($other['h'])])->getStatusCode());
    }

    public function testATamperedRowBreaksTheChainAtItsSeqAndCountsTheRowsBeforeIt(): void
    {
        self::chain();
        $rows = self::$connection->fetchAll(sprintf("SELECT seq FROM %s WHERE tenant = :t AND row_hash IS NOT NULL ORDER BY seq", self::log()), ['t' => self::tenant()]);
        self::assertGreaterThanOrEqual(3, count($rows));
        $broken = Coerce::int($rows[2]['seq']);
        self::$connection->execute(sprintf("UPDATE %s SET actor = 'mallory' WHERE tenant = :t AND seq = %d", self::log(), $broken), ['t' => self::tenant()]);
        $tester = self::audit([]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString(sprintf('The audit chain is BROKEN at seq %d (2 row(s) verified before it): compare with your backups and anchors.', $broken), self::flat($tester));
    }

    public function testAnUnknownProfileIsAFailureWithItsMessage(): void
    {
        $tester = self::audit(['profile' => 'nope']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('nope', self::flat($tester));
    }
}
