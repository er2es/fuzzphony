<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Core\Search;

use Fuzzphony\Core\Analytics\NullSearchLog;
use Fuzzphony\Core\Analytics\PatternQueryRedactor;
use Fuzzphony\Core\Analytics\QueryRedactor;
use Fuzzphony\Core\Analytics\RecordStatus;
use Fuzzphony\Core\Analytics\SearchLog;
use Fuzzphony\Core\Analytics\SearchRecord;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Exception\ActorRequired;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Search\Explanation;
use Fuzzphony\Core\Search\SearchBuilder;
use Fuzzphony\Core\Search\SearchGate;
use Fuzzphony\Core\Search\SearchResult;
use Fuzzphony\Tests\Fixtures\Indexes;
use Fuzzphony\Tests\Unit\Core\Observability\RecordingMetricsCollector;
use PHPUnit\Framework\TestCase;

final class SearchGateLogTest extends TestCase
{
    public function testASuccessfulSearchIsRecordedWithItsActor(): void
    {
        $log = new RecordingSearchLog();
        $gate = new SearchGate(log: $log);
        $builder = new SearchBuilder($this->engineReturning(total: 3, tookMs: 4.2, usedFuzzy: true), Indexes::products(tenant: true), gate: $gate);

        $builder->query('Wireless Mouse')->asActor(new Actor(tenant: 3, user: 'ada'))->get();

        self::assertCount(1, $log->records);
        $r = $log->records[0];
        self::assertSame(['products', 3, 'ada', 'Wireless Mouse', 3, 4.2, true, RecordStatus::Ok], [$r->index, $r->tenant, $r->user, $r->query, $r->hits, $r->tookMs, $r->usedFuzzy, $r->status]);
    }

    public function testASearchAsYouTypeIsRecordedWithTheTextTheVisitorTypedNotTheEnginesRewrite(): void
    {
        $log = new RecordingSearchLog();
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products(), gate: new SearchGate(log: $log));

        $builder->query('wireless mou')->asYouType()->get();

        self::assertSame(['wireless mou'], array_map(static fn(SearchRecord $r): string => $r->query, $log->records));
    }

    public function testASearchWithoutAnActorIsRecordedWithoutAUserAndWithTheQueryTenant(): void
    {
        $log = new RecordingSearchLog();
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products(tenant: true), gate: new SearchGate(log: $log));

        $builder->query('mouse')->forTenant('acme')->get();

        self::assertCount(1, $log->records);
        self::assertSame(['acme', null], [$log->records[0]->tenant, $log->records[0]->user]);
    }

    public function testATenantThatIsNotAnIntOrAStringIsRecordedAsText(): void
    {
        $log = new RecordingSearchLog();
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products(tenant: true), gate: new SearchGate(log: $log));
        $uuid = new class implements \Stringable {
            #[\Override]
            public function __toString(): string
            {
                return 'a-b-c';
            }
        };

        $builder->query('mouse')->forTenant($uuid)->get();
        $builder->query('mouse')->forTenant(1.5)->get();
        $builder->query('mouse')->forTenant(new \stdClass())->get();

        self::assertSame(['a-b-c', '1.5', null], array_map(static fn(SearchRecord $r): int|string|null => $r->tenant, $log->records));
    }

    public function testAnActorRefusalIsRecordedAsDenied(): void
    {
        $log = new RecordingSearchLog();
        $builder = new SearchBuilder(self::createStub(Engine::class), Indexes::products(tenant: true), gate: new SearchGate(log: $log));

        try {
            $builder->query('x')->asActor(new Actor(user: 'ada'))->get();
            self::fail('ActorRequired expected');
        } catch (ActorRequired) {
        }

        self::assertSame([RecordStatus::Denied], array_map(static fn(SearchRecord $r): RecordStatus => $r->status, $log->records));
        self::assertSame(['x', 'ada', 0, 0.0, false], [$log->records[0]->query, $log->records[0]->user, $log->records[0]->hits, $log->records[0]->tookMs, $log->records[0]->usedFuzzy]);
    }

    public function testAnUnloggedSearchRecordsNoOkRow(): void
    {
        $log = new RecordingSearchLog();
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products(), gate: new SearchGate(log: $log));

        $result = $builder->query('mou')->asYouType()->unlogged()->get();

        self::assertSame(1, $result->total);
        self::assertSame([], $log->records);
        $builder->query('mouse')->get();
        self::assertCount(1, $log->records, 'the default still records');
    }

    public function testAnUnloggedSearchRefusedByActorRequiredIsStillRecordedAsDenied(): void
    {
        $log = new RecordingSearchLog();
        $builder = new SearchBuilder(self::createStub(Engine::class), Indexes::products(tenant: true), gate: new SearchGate(log: $log));

        try {
            $builder->query('x')->asActor(new Actor(user: 'ada'))->unlogged()->get();
            self::fail('ActorRequired expected');
        } catch (ActorRequired) {
        }

        self::assertSame([RecordStatus::Denied], array_map(static fn(SearchRecord $r): RecordStatus => $r->status, $log->records));
    }

    public function testExplainIsNotRecorded(): void
    {
        $log = new RecordingSearchLog();
        $engine = self::createStub(Engine::class);
        $engine->method('explain')->willReturn(new Explanation('mouse', [], [], SearchResult::empty(20, 0)));
        $builder = new SearchBuilder($engine, Indexes::products(), gate: new SearchGate(log: $log));

        $builder->query('mouse')->explain();

        self::assertSame([], $log->records);
    }

    public function testTheQueryIsRedactedBeforeItIsRecorded(): void
    {
        $log = new RecordingSearchLog();
        $gate = new SearchGate(log: $log, redactor: PatternQueryRedactor::fromSettings(['email']));
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products(), gate: $gate);

        $builder->query('orders of ada@example.com')->get();

        self::assertSame('orders of [redacted]', $log->records[0]->query);
    }

    public function testTheRedactionHappensBeforeTheTextIsCutTo255Characters(): void
    {
        $log = new RecordingSearchLog();
        // the cut at 255 falls inside the address ("... ada@exampl"): cut first, the pattern would no longer match and the start of the address would leak; redacted first, the 255 characters just hold the whole text
        $text = str_repeat('a', 244) . ' ada@example.com';
        $gate = new SearchGate(log: $log, redactor: PatternQueryRedactor::fromSettings(['email']));
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products(), gate: $gate);

        $builder->query($text)->get();

        self::assertSame(str_repeat('a', 244) . ' [redacted]', $log->records[0]->query);
    }

    public function testAnEmailSplitByTheInputBoundNeverReachesTheLogInPart(): void
    {
        $log = new RecordingSearchLog();
        $email = str_repeat('x', 60) . '@example.com';
        $text = str_repeat($email . ' ', 13) . 'a' . $email . str_repeat('z', 500); // the bound of 1020 cuts the 14th email after "@example.c"
        $gate = new SearchGate(log: $log, redactor: PatternQueryRedactor::fromSettings(['email']));
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products(), gate: $gate);
        $builder->query($text)->get();
        self::assertStringNotContainsString('@', $log->records[0]->query);
        self::assertStringNotContainsString('xxxxxxxxxx', $log->records[0]->query);
    }

    public function testALongQueryIsCutTo255Characters(): void
    {
        $log = new RecordingSearchLog();
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products(), gate: new SearchGate(log: $log));

        $builder->query(str_repeat('é', 400))->get();

        self::assertSame(str_repeat('é', 255), $log->records[0]->query);
    }

    public function testARefusedExplainIsRecordedWithTheTextTheVisitorTypedNotTheRewrite(): void
    {
        $log = new RecordingSearchLog();
        $builder = new SearchBuilder(self::createStub(Engine::class), Indexes::products(tenant: true), gate: new SearchGate(log: $log));

        try {
            $builder->query('mouse')->asYouType()->asActor(new Actor(user: 'ada'))->explain();
            self::fail('ActorRequired expected');
        } catch (ActorRequired) {
        }

        self::assertSame(['mouse'], array_map(static fn(SearchRecord $r): string => $r->query, $log->records), 'not (mouse | mouse*)');
        self::assertSame([RecordStatus::Denied], array_map(static fn(SearchRecord $r): RecordStatus => $r->status, $log->records));
    }

    /** A refusal is recorded before any engine validation, so the text can be of any size: the patterns must not run over all of it. */
    public function testTheRedactorOnlySeesTheFirst1020CharactersOfAHugeText(): void
    {
        $redactor = new RecordingQueryRedactor();
        $log = new RecordingSearchLog();
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products(), gate: new SearchGate(log: $log, redactor: $redactor));

        $builder->query(str_repeat('é', 100000))->get();

        self::assertSame([str_repeat('é', 1020)], $redactor->seen);
        self::assertSame(str_repeat('é', 255), $log->records[0]->query);
    }

    public function testTheBoundIsAppliedToARefusalToo(): void
    {
        $redactor = new RecordingQueryRedactor();
        $log = new RecordingSearchLog();
        $builder = new SearchBuilder(self::createStub(Engine::class), Indexes::products(tenant: true), gate: new SearchGate(log: $log, redactor: $redactor));

        try {
            $builder->query(str_repeat('x', 5000))->asActor(new Actor(user: 'ada'))->get();
            self::fail('ActorRequired expected');
        } catch (ActorRequired) {
        }

        self::assertSame([str_repeat('x', 1020)], $redactor->seen);
    }

    public function testAnIndexWithLogFalseIsNotRecorded(): void
    {
        $log = new RecordingSearchLog();
        $redactor = $this->createMock(QueryRedactor::class);
        $redactor->expects(self::never())->method('redact');
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products()->withLog(false), gate: new SearchGate(log: $log, redactor: $redactor));

        $builder->query('mouse')->get();

        self::assertSame([], $log->records);
    }

    public function testTheTenantOfTheSearchIsTheActorsAndAnotherOneIsRefused(): void
    {
        $log = new RecordingSearchLog();
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products(tenant: true), gate: new SearchGate(log: $log));

        $builder->query('mouse')->asActor(new Actor(tenant: 3, user: 'ada'))->forTenant(3)->get();
        self::assertSame([3, 'ada'], [$log->records[0]->tenant, $log->records[0]->user]);

        try {
            $builder->query('mouse')->asActor(new Actor(tenant: 3, user: 'ada'))->forTenant(9)->get();
            self::fail('crossed');
        } catch (\Fuzzphony\Core\Exception\AccessDenied) {
            self::assertSame([3, 'ada'], [$log->records[1]->tenant ?? null, $log->records[1]->user ?? null], 'the refusal is recorded under the actor\'s own tenant, never the other one');
        }
    }

    public function testOnAnIndexWithoutTenantScopingTheActorsTenantIsRecordedAsWhoAsked(): void
    {
        $log = new RecordingSearchLog();
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products(), gate: new SearchGate(log: $log));

        $builder->query('mouse')->asActor(new Actor(tenant: 3))->get();

        self::assertSame(3, $log->records[0]->tenant);
    }

    public function testALogThatThrowsNeverFailsTheSearch(): void
    {
        $metrics = new RecordingMetricsCollector();
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('could not record'), self::callback(static fn(array $c): bool => $c['index'] === 'products' && $c['message'] === 'RuntimeException'));
        $log = new class implements SearchLog {
            #[\Override]
            public function record(SearchRecord $record): void
            {
                throw new \RuntimeException('disk full');
            }
        };
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products(), gate: new SearchGate($metrics, $logger, $log));

        $result = $builder->query('mouse')->get();

        self::assertSame(1, $result->total);
        self::assertSame([['increment', 'fuzzphony.search_log.failed', 1.0, ['index' => 'products']]], $metrics->calls);
    }

    public function testARedactorThatThrowsNeverFailsTheSearchEither(): void
    {
        $metrics = new RecordingMetricsCollector();
        $redactor = new class implements QueryRedactor {
            #[\Override]
            public function redact(string $query): string
            {
                throw new \RuntimeException('bad pattern');
            }
        };
        $log = new RecordingSearchLog();
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products(), gate: new SearchGate($metrics, log: $log, redactor: $redactor));

        self::assertSame(1, $builder->query('mouse')->get()->total);
        self::assertSame([], $log->records);
        self::assertSame([['increment', 'fuzzphony.search_log.failed', 1.0, ['index' => 'products']]], $metrics->calls);
    }

    public function testWithTheDefaultNullLogTheRedactorIsNeverCalled(): void
    {
        $redactor = $this->createMock(QueryRedactor::class);
        $redactor->expects(self::never())->method('redact');
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products(), gate: new SearchGate(redactor: $redactor));
        self::assertSame(1, $builder->query('mouse')->get()->total);

        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products(), gate: new SearchGate(log: new NullSearchLog(), redactor: $redactor));
        self::assertSame(1, $builder->query('mouse')->get()->total);
    }

    public function testAnEngineErrorIsNotRecorded(): void
    {
        $log = new RecordingSearchLog();
        $engine = self::createStub(Engine::class);
        $engine->method('search')->willThrowException(InvalidQuery::missingTenant('products'));
        $builder = new SearchBuilder($engine, Indexes::products(tenant: true), gate: new SearchGate(log: $log));

        try {
            $builder->query('mouse')->get();
            self::fail('InvalidQuery expected');
        } catch (InvalidQuery) {
        }

        self::assertSame([], $log->records);
    }

    public function testASearchWithoutAGateLogsNothingAndNothingChanges(): void
    {
        // the same call through a builder without a gate: only the engine is involved
        $builder = new SearchBuilder($this->engineReturning(1, 1.0, false), Indexes::products());

        self::assertSame(1, $builder->query('mouse')->get()->total);
    }

    private function engineReturning(int $total, float $tookMs, bool $usedFuzzy): Engine
    {
        $engine = self::createStub(Engine::class);
        $engine->method('search')->willReturn(new SearchResult([], $total, false, $tookMs, $usedFuzzy, [], 20, 0));

        return $engine;
    }
}

/** @internal Remembers every text it was asked to redact, and changes nothing. */
final class RecordingQueryRedactor implements QueryRedactor
{
    /** @var list<string> */
    public array $seen = [];

    #[\Override]
    public function redact(string $query): string
    {
        $this->seen[] = $query;

        return $query;
    }
}
