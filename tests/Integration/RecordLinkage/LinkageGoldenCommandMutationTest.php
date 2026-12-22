<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageGoldenCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class LinkageGoldenCommandMutationTest extends TestCase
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
    private static function golden(array $options): CommandTester
    {
        $tester = new CommandTester(new LinkageGoldenCommand(self::linker()));
        $tester->execute(array_filter($options + ['profile' => 'mus', '--tenant' => 'a', 'key' => '1'], static fn(mixed $v): bool => $v !== null));

        return $tester;
    }

    private static function flat(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    private static function clusterOfKeyOne(): string
    {
        self::assertSame(1, preg_match('/^Cluster (\d+), 2 members$/m', self::golden([])->getDisplay(), $m));

        return $m[1] ?? '';
    }

    public function testTheTableNamesTheClusterAndEveryFieldWithItsSource(): void
    {
        $tester = self::golden([]);
        $display = $tester->getDisplay();

        self::assertSame(0, $tester->getStatusCode());
        self::assertMatchesRegularExpression('/^Cluster \d+, 2 members\n/m', $display);
        self::assertMatchesRegularExpression('/ field +value +from +rule +candidates +at /', $display);
        self::assertMatchesRegularExpression('/ name +Kovács János +1 +key +2 +- /', $display);
        self::assertMatchesRegularExpression('/ birth_place +Budapest +1 +agreed +2 +- /', $display);
        self::assertStringNotContainsString('[OK]', $display);
    }

    public function testTheFieldOptionNarrowsTheTable(): void
    {
        $tester = self::golden(['--field' => ['name', 'birth_place']]);

        self::assertStringContainsString(' name ', $tester->getDisplay());
        self::assertStringContainsString(' birth_place ', $tester->getDisplay());
        self::assertStringNotContainsString('birth_name', $tester->getDisplay());
        self::assertSame(['name'], array_values(array_filter(['name', 'birth_name'], static fn(string $f): bool => str_contains(self::golden(['-f' => ['name']])->getDisplay(), ' ' . $f . ' '))));
    }

    public function testANonTextFieldIsCoercedAndRefusedByName(): void
    {
        $tester = self::golden(['--field' => [5]]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('[ERROR]', $tester->getDisplay());
        self::assertStringContainsString('5', self::flat($tester));
    }

    public function testAClusterIdReplacesTheKey(): void
    {
        $byKey = self::golden([]);
        $byCluster = self::golden(['--cluster' => self::clusterOfKeyOne(), 'key' => null]);

        self::assertSame(0, $byCluster->getStatusCode());
        self::assertSame($byKey->getDisplay(), $byCluster->getDisplay());
        self::assertStringContainsString(' name ', self::golden(['--cluster' => self::clusterOfKeyOne(), 'key' => null, '--field' => ['name']])->getDisplay());
        self::assertStringNotContainsString('birth_name', self::golden(['--cluster' => self::clusterOfKeyOne(), 'key' => null, '--field' => ['name']])->getDisplay());
    }

    public function testAClusterThatDoesNotExistIsSaidSo(): void
    {
        $tester = self::golden(['--cluster' => '999999', 'key' => null]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('The row is in no cluster of the last completed run.', trim($tester->getDisplay()));
    }

    public function testTheClusterOptionRefusesEveryOtherWayOfNamingTheRow(): void
    {
        $cluster = self::clusterOfKeyOne();
        foreach ([
            ['--cluster' => 'abc', 'key' => null],
            ['--cluster' => $cluster . 'x', 'key' => null],
            ['--cluster' => $cluster],
            ['--cluster' => $cluster, 'key' => null, '--override' => 'name'],
            ['--cluster' => $cluster, 'key' => null, '--clear-override' => 'name'],
        ] as $options) {
            $tester = self::golden($options);

            self::assertSame(1, $tester->getStatusCode(), (string) json_encode($options));
            self::assertStringContainsString('--cluster takes a cluster id (digits) and replaces the key; it cannot be combined with a key, --override or --clear-override.', self::flat($tester));
        }
    }

    public function testAKeyOrAClusterIsNeeded(): void
    {
        $tester = self::golden(['key' => null]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame('[ERROR] Give the key of a member row, or --cluster=ID.', self::flat($tester));
        self::assertStringNotContainsString('Cluster ', $tester->getDisplay());
    }

    public function testAnOverrideIsConfirmedAndThenShownAsManual(): void
    {
        $first = self::golden(['key' => '2', '--override' => 'name']);
        $again = self::golden(['key' => '2', '--override' => 'name']);

        self::assertStringContainsString('[OK] The value of row 2 now wins "name".', self::flat($first));
        self::assertMatchesRegularExpression('/ name +Kovacs Janos +2 +manual +2 /', $first->getDisplay());
        self::assertStringContainsString('[OK] Nothing changed: it already wins.', self::flat($again));
        self::assertStringNotContainsString('now wins', $again->getDisplay());
    }

    public function testClearingAnOverrideIsConfirmedAndThenNothingChanges(): void
    {
        self::golden(['key' => '2', '--override' => 'name']);
        $first = self::golden(['--clear-override' => 'name']);
        $again = self::golden(['--clear-override' => 'name']);

        self::assertStringContainsString('[OK] The override of "name" is cleared; the survivorship rules decide it again.', self::flat($first));
        self::assertMatchesRegularExpression('/ name +Kovács János +1 +key /', $first->getDisplay());
        self::assertStringContainsString('[OK] Nothing changed: the field had no override.', self::flat($again));
    }

    public function testARefusalIsPrintedAsAnError(): void
    {
        $tester = self::golden(['--override' => 'nope']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('[ERROR] Index "lkmu_people" has no field "nope" for a golden override.', self::flat($tester));
        self::assertStringNotContainsString('Cluster ', $tester->getDisplay());
    }

    public function testJsonIsThePrettyGoldenRecord(): void
    {
        $tester = self::golden(['--json' => true]);
        $display = $tester->getDisplay();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringStartsWith("{\n    \"cluster_id\": ", $display);
        /** @var array{fields: array{name: array{value: string}}} $golden */
        $golden = json_decode($display, true);
        self::assertSame('Kovács János', $golden['fields']['name']['value']);
        self::assertStringNotContainsString('Cluster ', $display);
        self::assertStringNotContainsString('\u', $display);
    }
}
