<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle;

use Fuzzphony\Bundle\Command\LinkagePlacesCheckCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the JSON shape, the text lines and the exit codes of places:check (mutation round 1.2.4). */
final class LinkagePlacesCheckCommandMutationTest extends TestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fz-pchk-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ((array) glob($this->dir . '/*') as $f) {
            unlink((string) $f);
        }
        rmdir($this->dir);
    }

    private function check(string $content, bool $json): CommandTester
    {
        $file = $this->dir . '/x.places.csv';
        file_put_contents($file, $content);
        $tester = new CommandTester(new LinkagePlacesCheckCommand());
        $tester->execute(['file' => $file] + ($json ? ['--format' => 'json'] : []));

        return $tester;
    }

    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    public function testAMissingFileIsAJsonErrorWithNoViolationsAndNothingElse(): void
    {
        $tester = new CommandTester(new LinkagePlacesCheckCommand());
        $status = $tester->execute(['file' => $this->dir . '/none.csv', '--format' => 'json']);

        self::assertSame(1, $status);
        self::assertSame(['error' => '"' . $this->dir . '/none.csv" is not a file.', 'violations' => []], json_decode($tester->getDisplay(), true));
    }

    public function testAMissingFileIsATextErrorWhenNotJson(): void
    {
        $tester = new CommandTester(new LinkagePlacesCheckCommand());
        $status = $tester->execute(['file' => $this->dir . '/none.csv']);

        self::assertSame(1, $status);
        self::assertStringStartsNotWith('{', $tester->getDisplay());
        self::assertStringContainsString('[ERROR] "', self::flat($tester));
        self::assertStringContainsString('none.csv" is not a file.', self::flat($tester));
    }

    public function testAMalformedFileGivesTheMessageAndAListOfViolations(): void
    {
        $tester = $this->check("id,name,kind\na,A,bogus\n", true);
        /** @var array{error: string, violations: list<string>} $out */
        $out = json_decode($tester->getDisplay(), true);

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame(['error', 'violations'], array_keys($out));
        self::assertNotSame('', $out['error']);
        self::assertTrue(array_is_list($out['violations']));
        self::assertNotSame([], $out['violations']);
    }

    public function testAMalformedFileIsATextErrorWhenNotJson(): void
    {
        $tester = $this->check("id,name,kind\na,A,bogus\n", false);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringStartsNotWith('{', $tester->getDisplay());
        self::assertStringContainsString('[ERROR]', $tester->getDisplay());
    }

    public function testAGoodFileIsReportedWithItsFourFacts(): void
    {
        $tester = $this->check("id,name,kind,parent\nx:a,Alpha,canonical,\nx:a,Alfa,alias,\n", true);
        /** @var array{rows: int, names: int, fingerprint: string, warnings: list<string>} $out */
        $out = json_decode($tester->getDisplay(), true);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(['rows', 'names', 'fingerprint', 'warnings'], array_keys($out));
        self::assertSame(2, $out['rows']);
        self::assertSame([], $out['warnings']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $out['fingerprint']);
    }

    public function testTheTextHasTheSummaryLineAndTheVerdict(): void
    {
        $tester = $this->check("id,name,kind,parent\nx:a,Alpha,canonical,\nx:a,Alfa,alias,\n", false);

        self::assertMatchesRegularExpression('/^2 row\(s\), \d+ usable name\(s\), fingerprint [0-9a-f]{16}\.\r?$/m', $tester->getDisplay());
        self::assertStringContainsString('[OK] The gazetteer is sound.', self::flat($tester));
    }

    public function testWarningsAreListedAndCountedInTheVerdict(): void
    {
        $tester = $this->check("id,name,kind,parent\nx:a,Xx,canonical,zz\n", false);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('[WARNING] ', self::flat($tester));
        self::assertStringContainsString('orphan parent "zz" of "x:a"', self::flat($tester));
        self::assertStringContainsString('[OK] The gazetteer loads, with 1 warning(s).', self::flat($tester));
    }
}
