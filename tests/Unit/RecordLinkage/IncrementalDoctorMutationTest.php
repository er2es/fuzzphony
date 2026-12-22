<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Doctor\IncrementalDoctor;
use PHPUnit\Framework\TestCase;

/** The words, the fixes and the staleness boundary of the incremental doctor. */
final class IncrementalDoctorMutationTest extends TestCase
{
    private const array BASE = ['index' => 'people', 'locales' => ['en'], 'compare' => ['name' => 'person_name'], 'block' => ['name']];
    private const array ROW = ['tenant' => '', 'parked' => null, 'backlog' => 0, 'age' => 1.0, 'lag' => 2.0, 'stats' => '{}', 'rows' => 10, 'dirty' => 0];

    /** @param list<array<string, mixed>> $state the rows of the state query */
    private static function connection(bool $tablesMissing, array $state = []): Connection
    {
        return new class ($tablesMissing, $state) implements Connection {
            /** @param list<array<string, mixed>> $state */
            public function __construct(private readonly bool $missing, private readonly array $state) {}

            #[\Override]
            public function inTransaction(): bool
            {
                return false;
            }

            #[\Override]
            public function fetchAll(string $sql, array $params = []): array
            {
                return str_contains($sql, 'extract(epoch') ? $this->state : [];
            }

            #[\Override]
            public function fetchValue(string $sql, array $params = []): mixed
            {
                return $this->missing;
            }

            #[\Override]
            public function execute(string $sql, array $params = []): int
            {
                return 0;
            }

            #[\Override]
            public function transactional(callable $callback): mixed
            {
                return $callback($this);
            }
        };
    }

    private static function profile(int $interval = 5): ProfileDefinition
    {
        return ProfileLoader::fromArray('p', ['dedupe' => ['incremental' => ['interval' => $interval]]] + self::BASE);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<Check>
     */
    private static function checks(array $row, int $interval = 5): array
    {
        return new IncrementalDoctor(self::connection(false, [$row + self::ROW]), new Names())->checks(self::profile($interval));
    }

    public function testMissingTablesAreNamedAndListed(): void
    {
        $checks = new IncrementalDoctor(self::connection(true), new Names())->checks(self::profile());

        self::assertEquals(
            [Check::error('Linkage "p" incremental tables', 'missing: rows, rows_next, state, membership_log', 'run bin/console fuzzphony:schema --apply')],
            $checks,
        );
    }

    public function testAProfileNoCycleHasSeenGetsTheCommandToRun(): void
    {
        $checks = new IncrementalDoctor(self::connection(false), new Names())->checks(self::profile());

        self::assertEquals(
            [Check::warning('Linkage "p" incremental', 'no cycle has run yet: the worker has not seen the profile (or no batch run gave it a ledger)', 'run bin/console fuzzphony:worker (the job runs there) or bin/console fuzzphony:linkage:incremental p')],
            $checks,
        );
    }

    public function testAParkedBacklogAndAParkedTenantHaveTheirOwnFix(): void
    {
        self::assertEquals(
            [Check::warning('Linkage "p" incremental', 'parked: 7 changes wait, above max_backlog; 10 rows in the ledger, 0 waiting, watermark 2s behind', 'run bin/console fuzzphony:linkage:dedupe p (a batch run is cheaper above that size and resets the watermark)')],
            self::checks(['parked' => 'backlog', 'backlog' => 7]),
        );
        self::assertEquals(
            [Check::warning('Linkage "p" incremental', 'parked: weights; 10 rows in the ledger, 0 waiting, watermark 2s behind', 'bin/console fuzzphony:linkage:train p (the tenant needs active weights)')],
            self::checks(['parked' => 'weights']),
        );
    }

    public function testEveryTenantGetsItsOwnCheck(): void
    {
        $checks = new IncrementalDoctor(self::connection(false, [['tenant' => 'a'] + self::ROW, ['tenant' => 'b'] + self::ROW]), new Names())->checks(self::profile());

        self::assertSame(['Linkage "p" incremental (a)', 'Linkage "p" incremental (b)'], array_map(static fn(Check $c): string => $c->name, $checks));
    }

    /** @return iterable<string, array{float, int, CheckStatus}> */
    public static function ages(): iterable
    {
        yield 'inside twelve intervals and a minute' => [100.0, 5, CheckStatus::Ok];
        yield 'exactly on the edge' => [120.0, 5, CheckStatus::Ok];
        yield 'just past it' => [120.5, 5, CheckStatus::Warning];
        yield 'a one second interval' => [80.0, 1, CheckStatus::Warning];
        yield 'a one second interval, inside' => [70.0, 1, CheckStatus::Ok];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ages')]
    public function testACycleIsStaleAfterTwelveIntervalsAndAMinute(float $age, int $interval, CheckStatus $status): void
    {
        $checks = self::checks(['age' => $age], $interval);

        self::assertCount(1, $checks);
        self::assertSame($status, $checks[0]->status);
        if ($status === CheckStatus::Warning) {
            self::assertSame('is bin/console fuzzphony:worker running (it runs the incremental job)?', $checks[0]->fix);
        }
    }
}
