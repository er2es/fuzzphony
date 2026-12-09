<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Core\Analytics\SearchLog;
use Fuzzphony\Core\Analytics\SearchRecord;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Observability\NullMetricsCollector;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Search\Access;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Search\SearchGate;
use Fuzzphony\Core\Search\SearchGuard;
use Fuzzphony\Engine\Postgres\PostgresEngine;

/**
 * The Fuzzphony of a record-linkage integration test: one index, a guard that shows the viewer the fields in `$access` (null = every one) and
 * a search log that keeps its records in `$records`. The using class holds `$connection` and gives the index.
 */
trait LinkageFixture
{
    /** @var list<string>|null the index fields the guard lets the viewer see (null = every one) */
    public static ?array $access = null;
    /** @var list<SearchRecord> */
    public static array $records = [];

    abstract private static function index(): IndexDefinition;

    abstract private static function db(): Connection;

    private static function fuzzphony(): Fuzzphony
    {
        $guard = new class (static fn(): ?array => self::$access) implements SearchGuard {
            /** @param \Closure(): (list<string>|null) $access */
            public function __construct(private readonly \Closure $access) {}

            #[\Override]
            public function check(IndexDefinition $index, Actor $actor, bool $charge = true): Access
            {
                $fields = ($this->access)();

                return $fields === null ? Access::all() : Access::only($fields);
            }
        };
        $log = new class (static function (SearchRecord $r): void {
            self::$records[] = $r;
        }) implements SearchLog {
            /** @param \Closure(SearchRecord): void $sink */
            public function __construct(private readonly \Closure $sink) {}

            #[\Override]
            public function record(SearchRecord $record): void
            {
                ($this->sink)($record);
            }
        };

        return new Fuzzphony(new PostgresEngine(self::db()), new IndexRegistry([self::index()]), new SearchGate(new NullMetricsCollector(), null, $log, guards: [$guard]));
    }
}
