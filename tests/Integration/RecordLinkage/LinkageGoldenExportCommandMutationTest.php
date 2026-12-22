<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageGoldenExportCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the formats, the filters and the refusals of fuzzphony:linkage:golden:export (mutation round 1.2.4). */
final class LinkageGoldenExportCommandMutationTest extends TestCase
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

    /** @param array<string, mixed> $options */
    private static function export(array $options): CommandTester
    {
        $tester = new CommandTester(new LinkageGoldenExportCommand(self::linker()));
        $tester->execute($options + ['profile' => 'mus', '--tenant' => 'a']);

        return $tester;
    }

    /** @return list<array{cluster_id: int, size: int, fields: array<string, array{value: string}>}> */
    private static function lines(CommandTester $tester): array
    {
        $lines = [];
        foreach (explode("\n", $tester->getDisplay()) as $line) {
            if ($line !== '') {
                /** @var array{cluster_id: int, size: int, fields: array<string, array{value: string}>} $record */
                $record = json_decode($line, true);
                $lines[] = $record;
            }
        }

        return $lines;
    }

    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    public function testCsvIsAHeaderAndOneRowPerClusterAndField(): void
    {
        $tester = self::export([]);
        $rows = explode("\n", rtrim($tester->getDisplay(), "\n"));

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('cluster_id,size,field,value,source_key,rule,candidates,at', $rows[0]);
        self::assertCount(10, $rows);
        self::assertMatchesRegularExpression('/^\d+,2,name,"Kovács János",1,key,2,$/', $rows[1]);
        self::assertMatchesRegularExpression('/^\d+,2,birth_name,,1,agreed,2,$/', $rows[2]);
        self::assertMatchesRegularExpression('/^\d+,3,birth_place,Szeged,5,agreed,3,$/', $rows[9]);
    }

    public function testJsonlIsOneUnescapedObjectPerClusterWithoutAHeader(): void
    {
        $tester = self::export(['--format' => 'jsonl']);
        $lines = self::lines($tester);

        self::assertSame(0, $tester->getStatusCode());
        self::assertCount(3, $lines);
        self::assertSame([2, 2, 3], array_column($lines, 'size'));
        self::assertSame('Kovács János', $lines[0]['fields']['name']['value']);
        self::assertStringContainsString('"value":"Kovács János"', $tester->getDisplay());
        self::assertStringEndsWith("}\n", $tester->getDisplay());
        self::assertStringNotContainsString("\n\n", $tester->getDisplay());
        self::assertStringStartsWith('{"cluster_id":', $tester->getDisplay());
        self::assertStringNotContainsString('cluster_id,size', $tester->getDisplay());
    }

    public function testTheFieldOptionNarrowsBothFormats(): void
    {
        $csv = self::export(['--field' => ['name', 'birth_place']]);
        $jsonl = self::export(['--format' => 'jsonl', '-f' => ['birth_name']]);

        self::assertCount(7, explode("\n", rtrim($csv->getDisplay(), "\n")));
        self::assertStringNotContainsString(',birth_name,', $csv->getDisplay());
        self::assertSame(['birth_name'], array_keys(self::lines($jsonl)[0]['fields']));
        self::assertCount(3, self::lines($jsonl));
    }

    public function testOneClusterCanBeExported(): void
    {
        $id = self::lines(self::export(['--format' => 'jsonl']))[1]['cluster_id'];
        $jsonl = self::export(['--format' => 'jsonl', '--cluster' => (string) $id]);
        $csv = self::export(['--cluster' => (string) $id]);

        self::assertCount(1, self::lines($jsonl));
        self::assertSame($id, self::lines($jsonl)[0]['cluster_id']);
        self::assertCount(4, explode("\n", rtrim($csv->getDisplay(), "\n")));
    }

    public function testAClusterThatDoesNotExistGivesOnlyTheHeader(): void
    {
        self::assertSame("cluster_id,size,field,value,source_key,rule,candidates,at\n", self::export(['--cluster' => '999999'])->getDisplay());
        self::assertSame('', self::export(['--cluster' => '999999', '--format' => 'jsonl'])->getDisplay());
    }

    public function testAFormatOtherThanCsvOrJsonlIsRefusedBeforeAnythingIsWritten(): void
    {
        $tester = self::export(['--format' => 'xml']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame('[ERROR] --format must be csv or jsonl.', self::flat($tester));
        self::assertStringNotContainsString('cluster_id', $tester->getDisplay());
    }

    public function testTheClusterIdMustBeDigits(): void
    {
        foreach (['abc', '5x', '-5', ''] as $cluster) {
            $tester = self::export(['--cluster' => $cluster]);

            self::assertSame(1, $tester->getStatusCode(), $cluster);
            self::assertSame('[ERROR] --cluster takes a cluster id (digits).', self::flat($tester));
        }
    }

    public function testARefusalIsPrintedAsAnErrorAndNoHeaderIsWritten(): void
    {
        $tester = new CommandTester(new LinkageGoldenExportCommand(self::linker()));
        $tester->execute(['profile' => 'mus']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('[ERROR]', $tester->getDisplay());
        self::assertGreaterThan(20, strlen(self::flat($tester)));
        self::assertStringNotContainsString('cluster_id,size', $tester->getDisplay());
    }
}
