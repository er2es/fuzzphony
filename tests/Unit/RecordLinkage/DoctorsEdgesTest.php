<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Doctor\DecisionDoctor;
use Fuzzphony\RecordLinkage\Doctor\GoldenDoctor;
use Fuzzphony\RecordLinkage\Doctor\IncrementalDoctor;
use Fuzzphony\RecordLinkage\Doctor\PrivacyDoctor;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use PHPUnit\Framework\TestCase;

/** What the linkage doctors say when their tables are missing, when nothing ran yet and for each way a tenant's incremental state can be unhealthy. */
final class DoctorsEdgesTest extends TestCase
{
    private const array BASE = ['index' => 'people', 'locales' => ['en'], 'compare' => ['name' => 'person_name'], 'block' => ['name']];

    /**
     * @param bool                       $tablesMissing what to_regclass(...) IS NULL answers, and the inverse for IS NOT NULL
     * @param list<array<string, mixed>> $state         the rows of the incremental state query
     */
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
                return str_contains($sql, 'FROM fuzzphony_') || str_contains($sql, 'extract(epoch') ? $this->state : [];
            }

            #[\Override]
            public function fetchValue(string $sql, array $params = []): mixed
            {
                return str_contains($sql, 'IS NULL') ? $this->missing : !$this->missing;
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

    private static function profile(): ProfileDefinition
    {
        return ProfileLoader::fromArray('p', ['dedupe' => ['incremental' => ['interval' => 5], 'golden' => true]] + self::BASE);
    }

    private static function index(): IndexDefinition
    {
        return IndexDefinition::builder('people')->fromTable('person')->field('name', 'A', fuzzy: true)->build();
    }

    public function testMissingTablesAreAnErrorWithTheFix(): void
    {
        $names = new Names();
        foreach ([new GoldenDoctor(self::connection(true), $names), new IncrementalDoctor(self::connection(true), $names)] as $doctor) {
            $checks = $doctor->checks(self::profile());
            self::assertCount(1, $checks);
            self::assertSame(CheckStatus::Error, $checks[0]->status);
            self::assertStringEndsWith(' tables', $checks[0]->name);
            self::assertStringStartsWith('missing: ', $checks[0]->message);
            self::assertSame('run bin/console fuzzphony:schema --apply', $checks[0]->fix);
        }
    }

    public function testTheDecisionAndPrivacyDoctorsStaySilentWithoutTheirTables(): void
    {
        $names = new Names();
        $pack = PackLoader::load(['en']);

        self::assertSame([], new DecisionDoctor(self::connection(true), $names, new Pepper())->checks(self::profile(), self::index(), $pack));
        self::assertSame([], new PrivacyDoctor(self::connection(true), $names, null, new Pepper())->checks(self::profile(), self::index()));
    }

    public function testAProfileThatNoCycleHasSeenIsAWarning(): void
    {
        $checks = new IncrementalDoctor(self::connection(false), new Names())->checks(self::profile());

        self::assertCount(1, $checks);
        self::assertSame(CheckStatus::Warning, $checks[0]->status);
        self::assertStringStartsWith('no cycle has run yet', $checks[0]->message);
    }

    /** @return iterable<string, array{array<string, mixed>, CheckStatus, string}> */
    public static function tenants(): iterable
    {
        $row = ['tenant' => '', 'parked' => null, 'backlog' => 0, 'age' => 1.0, 'lag' => 2.0, 'stats' => '{}', 'rows' => 10, 'dirty' => 0];
        yield 'healthy' => [$row, CheckStatus::Ok, '10 rows in the ledger, 0 waiting, watermark 2s behind'];
        yield 'parked for another reason' => [['parked' => 'weights'] + $row, CheckStatus::Warning, 'parked: weights; 10 rows'];
        yield 'a failed event' => [['stats' => '{"failures":2}'] + $row, CheckStatus::Warning, '2 event(s) failed in the last cycle; '];
        yield 'a stale cycle' => [['age' => 100000.0] + $row, CheckStatus::Warning, 'the last cycle ran 100000s ago; '];
        yield 'a tenant is named' => [['tenant' => 'a'] + $row, CheckStatus::Ok, '10 rows'];
    }

    /** @param array<string, mixed> $row */
    #[\PHPUnit\Framework\Attributes\DataProvider('tenants')]
    public function testEachWayATenantsStateCanBeUnhealthy(array $row, CheckStatus $status, string $message): void
    {
        $checks = new IncrementalDoctor(self::connection(false, [$row]), new Names())->checks(self::profile());

        self::assertCount(1, $checks);
        self::assertSame($status, $checks[0]->status);
        self::assertStringContainsString($message, $checks[0]->message);
        self::assertSame(($row['tenant'] ?? '') === 'a' ? 'Linkage "p" incremental (a)' : 'Linkage "p" incremental', $checks[0]->name);
    }
}
