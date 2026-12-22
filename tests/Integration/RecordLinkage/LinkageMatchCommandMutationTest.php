<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageMatchCommand;
use Fuzzphony\Core\Search\Actor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the printed lookup, the probe parsing, the thresholds and the actor handling of fuzzphony:linkage:match (mutation round 1.2.4). */
final class LinkageMatchCommandMutationTest extends TestCase
{
    use MutationWorld;

    private const array SZABO = ['-s' => ['name=Szabó István', 'birth_date=1990-01-01', 'birth_place=Szeged']];

    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/(?<=\s)-{3,}(?=\s)/', '', $tester->getDisplay())));
    }

    /** @param array<string, mixed> $options */
    private static function match(array $options): CommandTester
    {
        $tester = new CommandTester(new LinkageMatchCommand(self::linker()));
        $tester->execute($options + ['profile' => 'mup', '--tenant' => 'a']);

        return $tester;
    }

    public function testTheTextOutputHasTheSummaryTheCandidateTitlesAndTheFieldTables(): void
    {
        $tester = self::match(self::SZABO);
        $display = $tester->getDisplay();
        $out = self::flat($tester);

        self::assertSame(0, $tester->getStatusCode());
        self::assertMatchesRegularExpression('/^3 candidate\(s\) of 3 scored, 3 at match or review, weights v3, \d+\.\d ms$/m', $display);
        self::assertStringContainsString("#1 lkmu_people 5  100 % (3/3 fields)  P=1.0000  match  W=26.56 bits  (passes: birth_date+name, name)\n", $display);
        self::assertStringContainsString("#2 lkmu_people 6  90 % (3/3 fields)  P=1.0000  match  W=23.61 bits  (passes: birth_date+name)\n", $display);
        self::assertStringContainsString("#3 lkmu_people 7  70 % (3/3 fields)  P=1.0000  match  W=17.66 bits  (passes: name)\n", $display);
        self::assertStringContainsString('field level bits m u similarity note name exact +10.60 0.62 0.0004 1.00 birth_place exact +6.32 0.8 0.01 1.00 birth_date exact +12.81 0.72 0.0001 tax_id missing +0.00 1 1 #2', $out);
        self::assertStringNotContainsString('Not used', $out);
        self::assertStringNotContainsString('Capped', $out);
    }

    public function testAnEmptyProbeValueIsReportedAsNotUsed(): void
    {
        $out = self::flat(self::match(['-s' => ['name=Kovács János', 'birth_date=1975-03-12', 'birth_place=']]));

        self::assertStringContainsString('Not used: birth_place (empty)', $out);
        self::assertStringContainsString('birth_place missing +0.00 1 1 birth_date', $out);
    }

    public function testTheThresholdsOfTheRunChangeTheVerdicts(): void
    {
        $both = self::match(self::SZABO + ['--match' => '0.99999999', '--review' => '0.9999999']);
        self::assertStringContainsString('2 candidate(s) of 3 scored, 2 at match or review', self::flat($both));
        self::assertStringContainsString('P=1.0000 review W=26.56', self::flat($both));
        self::assertStringNotContainsString('#3', self::flat($both));

        $matchOnly = self::match(self::SZABO + ['--match' => '0.99999999']);
        self::assertSame(0, $matchOnly->getStatusCode());
        self::assertSame(3, substr_count(self::flat($matchOnly), 'P=1.0000 review W='));

        $reviewOnly = self::match(self::SZABO + ['--review' => '0.99999']);
        self::assertSame(1, $reviewOnly->getStatusCode());
        self::assertStringContainsString('thresholds need 0 < review <= match < 1.', self::flat($reviewOnly));
    }

    public function testTheCandidatesBelowTheReviewThresholdAreShownOnlyOnRequest(): void
    {
        $thresholds = self::SZABO + ['--match' => '0.99999999', '--review' => '0.9999999'];

        self::assertStringNotContainsString('non_match', self::match($thresholds)->getDisplay());
        foreach (['--all', '--include-review'] as $flag) {
            $tester = self::match($thresholds + [$flag => true]);
            self::assertStringContainsString('3 candidate(s) of 3 scored, 2 at match or review', self::flat($tester), $flag);
            self::assertStringContainsString('P=1.0000  non_match  W=17.66', $tester->getDisplay(), $flag);
        }
    }

    public function testTheThresholdsMustBeNumbers(): void
    {
        foreach (['match', 'review'] as $option) {
            $tester = self::match(self::SZABO + ['--' . $option => 'abc']);
            self::assertSame(2, $tester->getStatusCode(), $option);
            self::assertStringContainsString(sprintf('--%s must be a number between 0 and 1.', $option), self::flat($tester));
        }
    }

    public function testTheLimitCutsTheListButNotTheScoredCount(): void
    {
        $out = self::flat(self::match(self::SZABO + ['--limit' => '1']));

        self::assertStringContainsString('1 candidate(s) of 3 scored, 3 at match or review', $out);
        self::assertStringNotContainsString('#2', $out);
    }

    public function testTheJsonResultIsPrettyPrintedWithoutTheText(): void
    {
        $tester = self::match(self::SZABO + ['--json' => true, '--limit' => '1']);

        self::assertStringStartsWith("{\n    \"profile\": \"mup\",\n    \"candidates\": [\n        {\n            \"kind\": \"lkmu_people\",\n            \"id\": 5,", $tester->getDisplay());
        self::assertStringNotContainsString('candidate(s) of', $tester->getDisplay());
        self::assertStringStartsWith("{\n    \"profile\"", self::match(self::SZABO + ['--format' => 'json'])->getDisplay());
    }

    private static function actor(): Actor
    {
        return self::$actors[0];
    }

    public function testTheActorIsTheGivenTenantAndUserAndTheLogIsOffUnlessAsked(): void
    {
        self::$actors = [];
        self::$records = [];
        self::match(self::SZABO + ['--user' => 'u']);
        self::assertSame('a', self::actor()->tenant);
        self::assertSame('u', self::actor()->user);
        self::assertSame([], self::$records, 'a command lookup is not logged by default');

        self::$actors = [];
        self::match(self::SZABO);
        self::assertSame('a', self::actor()->tenant);
        self::assertNull(self::actor()->user);

        self::match(self::SZABO + ['--log' => true]);
        self::assertCount(1, self::$records);
    }

    public function testEmptyTenantAndUserAreRefused(): void
    {
        foreach (['tenant', 'user'] as $option) {
            $tester = self::match(self::SZABO + ['--' . $option => '']);
            self::assertSame(2, $tester->getStatusCode(), $option);
            self::assertStringContainsString(sprintf('--%s needs a value.', $option), self::flat($tester));
        }
    }

    public function testTheProbeComesFromTheJsonOptionAndTheSetOptionsWin(): void
    {
        $tester = self::match(['--probe' => '{"name":"Kovács János","birth_date":null}', '-s' => ['birth_date=1975-03-12'], '--json' => true]);
        /** @var array{candidates: list<array{id: int}>} $json */
        $json = json_decode($tester->getDisplay(), true);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(1, $json['candidates'][0]['id']);

        $ignored = self::match(['--probe' => '{"name":"Kovács János","birth_date":null}']);
        self::assertStringContainsString('Not used: birth_date (empty)', self::flat($ignored));
    }

    public function testBadProbesAreRefusedWithAMessageThatNamesTheOptionNotTheValue(): void
    {
        foreach ([
            [['--probe' => 'not json'], '--probe must be a JSON object of key: value.'],
            [['--probe' => '["a"]'], '--probe must be a JSON object of key: value.'],
            [['--probe' => '"text"'], '--probe must be a JSON object of key: value.'],
            [['--probe' => '{"name":["x"]}'], '--probe: the value of "name" must be a string.'],
            [['--probe' => '{"name":5}'], '--probe: the value of "name" must be a string.'],
            [['-s' => ['noequals']], '-s takes key=value, e.g. -s name="Kovács János".'],
            [['-s' => ['=value']], '-s takes key=value, e.g. -s name="Kovács János".'],
            [[], 'Give the probe with -s key=value (or --probe=\'{...}\').'],
            [['--probe' => '[]'], 'Give the probe with -s key=value (or --probe=\'{...}\').'],
        ] as [$options, $expected]) {
            $tester = self::match($options);
            self::assertSame(2, $tester->getStatusCode(), $expected);
            self::assertStringContainsString($expected, self::flat($tester));
        }
    }

    public function testTheJsonProbeIsReadUpToADepthOfFour(): void
    {
        $four = self::match(['--probe' => '{"a":{"b":{"c":1}}}']);
        self::assertStringContainsString('the value of "a" must be a string', self::flat($four), 'a depth of four still decodes');

        $five = self::match(['--probe' => '{"a":{"b":{"c":{"d":1}}}}']);
        self::assertStringContainsString('--probe must be a JSON object of key: value.', self::flat($five), 'a deeper one does not');
    }

    public function testRefusalsOfTheLookupAreFailures(): void
    {
        $unknown = self::match(['profile' => 'nope'] + self::SZABO);
        self::assertSame(1, $unknown->getStatusCode());
        self::assertStringContainsString('unknown profile "nope"', self::flat($unknown));

        $key = self::match(['-s' => ['foo=bar']]);
        self::assertSame(1, $key->getStatusCode());
        self::assertStringContainsString('has no probe key "foo"', self::flat($key));

        $untrained = self::match(['profile' => 'mup_plain'] + self::SZABO);
        self::assertSame(1, $untrained->getStatusCode());
        self::assertStringContainsString('has no trained weights', self::flat($untrained));

        $noTenant = new CommandTester(new LinkageMatchCommand(self::linker()));
        self::assertSame(1, $noTenant->execute(['profile' => 'mup'] + self::SZABO));
        self::assertStringContainsString('tenant-scoped', self::flat($noTenant));
    }

    public function testTheCompletionOffersEveryProfile(): void
    {
        self::assertSame(['mup', 'mus', 'mup_plain'], new CommandCompletionTester(new LinkageMatchCommand(self::linker()))->complete(['']));
    }
}
