<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageErasedCommand;
use Fuzzphony\Bundle\Command\LinkageForgetCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the argument rules, the messages and the audit actor of fuzzphony:linkage:erased (mutation round 1.2.4). */
final class LinkageErasedCommandMutationTest extends TestCase
{
    use MutationWorld;

    private string $file = '';

    #[\Override]
    protected function setUp(): void
    {
        self::$access = null;
        self::$records = [];
        self::$actors = [];
        self::resetWorld();
        $this->file = sys_get_temp_dir() . '/fz-erased-' . bin2hex(random_bytes(6)) . '.jsonl';
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    /** @param array<string, mixed> $options */
    private static function erased(array $options): CommandTester
    {
        $tester = new CommandTester(new LinkageErasedCommand(self::privacy()));
        $tester->execute($options + ['profile' => 'mus']);

        return $tester;
    }

    /** @param list<string> $keys */
    private static function forget(array $keys): void
    {
        (new CommandTester(new LinkageForgetCommand(self::linker(), self::privacy())))->execute(['profile' => 'mus', '--tenant' => 'a', 'keys' => $keys]);
    }

    public function testNeitherOrBothOptionsAreInvalid(): void
    {
        foreach ([[], ['--export' => $this->file, '--import' => $this->file]] as $options) {
            $tester = self::erased($options);

            self::assertSame(2, $tester->getStatusCode());
            self::assertStringContainsString('Give --export=<file> or --import=<file>.', self::flat($tester));
        }
        self::assertFileDoesNotExist($this->file);
    }

    public function testOneEntryIsWrittenAndSaidInTheSingular(): void
    {
        self::forget(['3']);
        $tester = self::erased(['--export' => $this->file]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('1 entry written to ' . $this->file . '. Keep it with your erasure register, outside the database; import it after every restore.', self::flat($tester));
        self::assertStringContainsString('[OK]', self::flat($tester));
        self::assertCount(1, array_filter(explode("\n", (string) file_get_contents($this->file)), static fn(string $l): bool => str_contains($l, '"digest"')));
    }

    public function testSeveralEntriesAndNoEntriesAreSaidInThePlural(): void
    {
        self::assertStringContainsString('0 entries written to', self::flat(self::erased(['--export' => $this->file])));
        unlink($this->file);
        self::forget(['3', '4']);
        $tester = self::erased(['--export' => $this->file, '--tenant' => 'a']);

        self::assertStringContainsString('2 entries written to ' . $this->file, self::flat($tester));
    }

    public function testAnExistingFileIsNeverOverwritten(): void
    {
        file_put_contents($this->file, 'mine');
        $tester = self::erased(['--export' => $this->file]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Cannot create ' . $this->file . ' (it must not exist yet).', self::flat($tester));
        self::assertSame('mine', file_get_contents($this->file));
    }

    public function testAnImportOfAMissingFileFails(): void
    {
        $tester = self::erased(['--import' => $this->file]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Cannot read ' . $this->file . '.', self::flat($tester));
    }

    public function testAnImportRelistsTheEntriesUnderTheCommandsOwnActor(): void
    {
        self::forget(['3']);
        self::erased(['--export' => $this->file]);
        $table = self::$names->linkageDedupe('mus', 'erased');
        self::resetWorld();
        $tester = self::erased(['--import' => $this->file]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('1 entries read, 1 listed again, 1 restored key(s) erased again. Then re-run the application\'s erasure replay and fuzzphony:linkage:dedupe.', self::flat($tester));
        self::assertSame(1, self::n(sprintf('SELECT count(*) FROM %s', $table)));
        self::assertSame('system:' . LinkageErasedCommand::NAME, self::$connection->fetchValue(sprintf('SELECT actor FROM %s', $table)));
    }

    public function testATamperedFileIsRefusedWithItsMessage(): void
    {
        self::forget(['3']);
        self::erased(['--export' => $this->file]);
        file_put_contents($this->file, str_replace('"erasure"', '"other"', (string) file_get_contents($this->file)));
        $tester = self::erased(['--import' => $this->file]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('[ERROR]', self::flat($tester));
        self::assertGreaterThan(strlen('[ERROR] '), strlen(self::flat($tester)));
    }
}
