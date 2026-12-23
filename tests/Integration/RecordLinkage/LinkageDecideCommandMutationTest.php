<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageDecideCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the argument rules, the confirmations, the conflict warning and the JSON of fuzzphony:linkage:decide (mutation round 1.2.4). */
final class LinkageDecideCommandMutationTest extends TestCase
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

    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    /** @param array<string, mixed> $options */
    private static function decide(array $options): CommandTester
    {
        $tester = new CommandTester(new LinkageDecideCommand(self::linker()));
        $tester->execute(array_filter($options + ['profile' => 'mus', '--tenant' => 'a', 'a' => '1', 'b' => '2'], static fn(mixed $v): bool => $v !== null));

        return $tester;
    }

    private static function decisions(): int
    {
        return self::n(sprintf('SELECT count(*) FROM %s', self::$names->linkageDedupe('mus', 'decisions')));
    }

    public function testExactlyOneOfADecisionAndUndoIsNeeded(): void
    {
        foreach ([[], ['decision' => 'same', '--undo' => true], ['decision' => 'maybe'], ['--undo' => true, 'decision' => 'maybe']] as $options) {
            $tester = self::decide($options);

            self::assertSame(2, $tester->getStatusCode());
            self::assertStringContainsString('Give same or different, or --undo (not both).', self::flat($tester));
        }
        self::assertSame(0, self::decisions());
    }

    public function testADecisionIsConfirmedAndASecondOneSaysNothingChanged(): void
    {
        $first = self::decide(['decision' => 'same', '--note' => 'by hand']);
        $again = self::decide(['decision' => 'same', '--note' => 'by hand']);

        self::assertSame('[OK] 1 ~ 2: decided same; the next dedupe run applies it.', self::flat($first));
        self::assertSame('[OK] 1 ~ 2: nothing to change (same).', self::flat($again));
        self::assertSame(1, self::decisions());
        self::assertSame('by hand', self::$connection->fetchValue(sprintf('SELECT note FROM %s', self::$names->linkageDedupe('mus', 'decisions'))));
    }

    public function testWithoutANoteNoneIsStored(): void
    {
        self::decide(['decision' => 'same']);

        self::assertNull(self::$connection->fetchValue(sprintf('SELECT note FROM %s', self::$names->linkageDedupe('mus', 'decisions'))));
    }

    public function testChangingTheDecisionNamesTheOldOne(): void
    {
        self::decide(['decision' => 'same']);
        $tester = self::decide(['decision' => 'different']);

        self::assertSame('[OK] 1 ~ 2: decided different (was same); the next dedupe run applies it.', self::flat($tester));
    }

    public function testUndoRemovesTheDecisionAndSaysWhichOne(): void
    {
        self::decide(['decision' => 'different']);
        $tester = self::decide(['--undo' => true]);

        self::assertSame('[OK] 1 ~ 2: the "different" decision is removed; the next dedupe run applies it.', self::flat($tester));
        self::assertSame(0, self::decisions());
    }

    public function testUndoWithoutADecisionChangesNothing(): void
    {
        $tester = self::decide(['--undo' => true]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('[OK] 1 ~ 2: nothing to change (no decision).', self::flat($tester));
    }

    public function testAConflictIsWarnedWithItsPairs(): void
    {
        self::$connection->execute(sprintf("INSERT INTO %s (tenant, a, b, decision, actor) SELECT tenant, 1, 3, 'd', 'someone' FROM %s WHERE tenant = 'string:a' LIMIT 1", self::$names->linkageDedupe('mus', 'decisions'), self::$names->linkageDedupe('mus', 'runs')));
        self::decide(['a' => '2', 'b' => '3', 'decision' => 'same']);
        $tester = self::decide(['decision' => 'same']);

        self::assertStringContainsString('[OK] 1 ~ 2: decided same', self::flat($tester));
        self::assertStringContainsString('[WARNING] Conflict: "different" wins:', self::flat($tester));
        self::assertMatchesRegularExpression('/1 ~ 3/', self::flat($tester));
    }

    public function testJsonIsThePrettyOutcomeAndNothingElse(): void
    {
        $tester = self::decide(['decision' => 'same', '--json' => true]);
        $display = $tester->getDisplay();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringStartsWith("{\n    \"a\": 1,\n    \"b\": 2,\n    \"decision\": \"same\",\n", $display);
        self::assertStringNotContainsString('[OK]', $display);
        self::assertSame(1, self::decisions());
        $again = self::decide(['decision' => 'same', '--json' => true]);
        self::assertStringContainsString('"changed": false', $again->getDisplay());
        self::assertStringNotContainsString('nothing to change', $again->getDisplay());
    }

    public function testAnUnknownKeyIsRefusedWithItsMessage(): void
    {
        $tester = self::decide(['a' => '1', 'b' => '999', 'decision' => 'same']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('[ERROR]', self::flat($tester));
        self::assertGreaterThan(20, strlen(self::flat($tester)));
        self::assertSame(0, self::decisions());
    }

    public function testTheProfileAndTheDecisionAreCompleted(): void
    {
        $tester = new CommandCompletionTester(new LinkageDecideCommand(self::linker()));

        self::assertEqualsCanonicalizing(['mup', 'mus'], $tester->complete(['']));
        self::assertEqualsCanonicalizing(['same', 'different'], $tester->complete(['mus', '1', '2', '']));
    }
}
