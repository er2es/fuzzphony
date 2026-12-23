<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Golden;

use Composer\InstalledVersions;
use Fuzzphony\Core\Definition\ArrayDefinitionLoader;
use Fuzzphony\Core\Definition\AttributeDefinitionLoader;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\IndexDefinitionClass;
use Fuzzphony\Core\Definition\SyncMode;
use Fuzzphony\Core\Definition\TriggerLevel;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Observability\NullMetricsCollector;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Search\Hit;
use Fuzzphony\Core\Search\MatchedWord;
use Fuzzphony\Core\Search\ScoreBreakdown;
use Fuzzphony\Engine\Postgres\EngineGuard;
use Fuzzphony\Engine\Postgres\Highlighter;
use Fuzzphony\Engine\Postgres\IndexMaintenance;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Fingerprint;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\PostgresSchemaGenerator;
use Fuzzphony\Engine\Postgres\ShadowRebuild;
use Fuzzphony\Tests\Fixtures\CustomersManyIndex;
use Fuzzphony\Tests\Fixtures\Indexes;
use Fuzzphony\Tests\Fixtures\LegacyOrdersIndex;
use Fuzzphony\Tests\Fixtures\Product;
use Fuzzphony\Tests\Fixtures\SiteMultiSourceIndex;
use Fuzzphony\Tests\Fixtures\TenantScopedProduct;
use Fuzzphony\Tests\Unit\Postgres\ScriptedConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The golden snapshot of every statement Fuzzphony generates for a single-id index (taken on v1.0.2, before composite ids):
 * the schema plans, the rebuild statements, the maintenance and search statements (through a recording connection), the
 * fingerprints and the JSON of a hit. Composite ids must leave every byte of it as it is.
 *
 * A difference fails with the file to look at; FUZZPHONY_GOLDEN_UPDATE=1 rewrites the snapshots (only for an intended change,
 * reviewed in the diff of tests/Unit/Golden/snapshots).
 */
final class GoldenSqlTest extends TestCase
{
    private const string DIR = __DIR__ . '/snapshots/';

    /** @return array<string, array{\Closure(): IndexDefinition}> */
    public static function definitions(): array
    {
        $products = static fn(SyncMode $sync, TriggerLevel $level): \Closure => static fn(): IndexDefinition => Indexes::products($sync->value)->withTriggerLevel($level);
        $cases = [];
        foreach (SyncMode::cases() as $sync) {
            foreach (TriggerLevel::cases() as $level) {
                $cases['products-' . $sync->value . '-' . $level->value] = [$products($sync, $level)];
            }
        }
        $cases['products-tenant'] = [static fn(): IndexDefinition => Indexes::products(tenant: true)];
        $cases['legacy-orders'] = [static fn(): IndexDefinition => IndexDefinitionClass::fromClass(LegacyOrdersIndex::class)];
        $cases['legacy-orders-row'] = [static fn(): IndexDefinition => IndexDefinitionClass::fromClass(LegacyOrdersIndex::class)->withTriggerLevel(TriggerLevel::Row)];
        $cases['legacy-orders-uuid'] = [static fn(): IndexDefinition => IndexDefinitionClass::fromClass(LegacyOrdersIndex::class)->withIdType(IdType::Uuid)];
        $cases['legacy-orders-string-trigger'] = [static fn(): IndexDefinition => IndexDefinitionClass::fromClass(LegacyOrdersIndex::class)->withIdType(IdType::String)->withSync(SyncMode::Trigger)];
        foreach (SyncMode::cases() as $sync) {
            $cases['site-multi-source-' . $sync->value] = [static fn(): IndexDefinition => IndexDefinitionClass::fromClass(SiteMultiSourceIndex::class)->withSync($sync)];
        }
        $cases['site-multi-source-row'] = [static fn(): IndexDefinition => IndexDefinitionClass::fromClass(SiteMultiSourceIndex::class)->withTriggerLevel(TriggerLevel::Row)];
        $cases['customers-many'] = [static fn(): IndexDefinition => IndexDefinitionClass::fromClass(CustomersManyIndex::class)];
        $cases['customers-many-row-trigger'] = [static fn(): IndexDefinition => IndexDefinitionClass::fromClass(CustomersManyIndex::class)->withSync(SyncMode::Trigger)->withTriggerLevel(TriggerLevel::Row)];
        $cases['customers-many-best'] = [static fn(): IndexDefinition => IndexDefinition::builder('customers_best')
            ->fromTable('customer')
            ->field('name', 'A', fuzzy: true)
            ->field('city', 'C', fuzzy: true, many: ['from' => 'address', 'key' => 'customer_id', 'column' => 'city', 'limit' => 20, 'rank' => 'best'])
            ->field('street', 'D', many: ['from' => 'address', 'key' => 'customer_id', 'column' => 'street', 'id' => 'address_id'])
            ->filter('city', 'string', many: ['from' => 'address', 'key' => 'customer_id', 'column' => 'city'])
            ->filter('street', 'string', many: ['from' => 'address', 'key' => 'customer_id', 'column' => 'street', 'same_row_as' => 'city'])
            ->returnable('name', 'city')
            ->build()];
        $cases['tenant-scoped-product'] = [static fn(): IndexDefinition => new AttributeDefinitionLoader()->load(TenantScopedProduct::class)];
        $cases['product-attribute'] = [static fn(): IndexDefinition => new AttributeDefinitionLoader()->load(Product::class)];
        $cases['demo-catalog'] = [static fn(): IndexDefinition => new ArrayDefinitionLoader()->load('catalog', self::demoCatalog())];
        $cases['demo-intranet'] = [static fn(): IndexDefinition => new ArrayDefinitionLoader()->load('intranet', self::demoIntranet())];
        $cases['demo-erp-customers'] = [static fn(): IndexDefinition => self::demoErp()];
        $cases['contains'] = [static fn(): IndexDefinition => IndexDefinition::builder('contains')
            ->fromTable('customer')
            ->field('name', 'A', fuzzy: true, contains: true)
            ->field('number', 'B', code: true, contains: true)
            ->field('city', 'C', fuzzy: true)
            ->field('iban', 'C', granted: 'ROLE_BANK', contains: true)
            ->field('note', 'D')
            ->build()];

        return $cases;
    }

    /** @param \Closure(): IndexDefinition $definition */
    #[DataProvider('definitions')]
    public function testEveryGeneratedStatementOfASingleIdIndexStaysByteIdentical(\Closure $definition): void
    {
        $name = (string) $this->dataName();
        // the schema-qualified variant (own schema, extension schema, search log) once per kind of source, not for every mode
        $this->assertSnapshot($name, $this->render($definition(), in_array($name, ['products-queue-statement', 'site-multi-source-queue', 'customers-many-best'], true)));
    }

    public function testTheGlobalSchemaTheSharedFingerprintAndTheHitJsonStayByteIdentical(): void
    {
        $names = new Names('ext', 'fz');
        $all = array_map(static fn(array $case): IndexDefinition => $case[0](), self::definitions());
        $out = self::section('global (public)', new PostgresSchemaGenerator()->global(...array_values($all))->toSql());
        $out .= self::section('global (ext, fz, search log)', new PostgresSchemaGenerator($names, true)->global(...array_values($all))->toSql());
        $out .= self::section('Fingerprint::shared (public)', Fingerprint::shared(new Names()));
        $out .= self::section('Fingerprint::shared (ext, fz)', Fingerprint::shared($names));
        $hits = [
            new Hit('products', 7, 0.5, new ScoreBreakdown(0.25, 0.5, 0.75, 0.1, 0.2, 0.3, 0.4)),
            new Hit('site', 'article:00000000-0000-0000-0000-000000000001', 1.0, new ScoreBreakdown(), ['title' => '<mark>x</mark>'], 0.9, [new MatchedWord('title', 'x', 'exact')], 'site', ['title' => 'x', 'tags' => ['a', 'b'], 'none' => null]),
            new Hit('legacy_orders', 'abc', 0.0, new ScoreBreakdown()),
        ];
        foreach ($hits as $i => $hit) {
            $out .= self::section('Hit::toArray #' . $i, self::json($hit->toArray()));
            $out .= self::section('Hit json_encode #' . $i, (string) json_encode($hit));
        }
        $this->assertSnapshot('global', $out);
    }

    private function render(IndexDefinition $index, bool $qualified): string
    {
        $schema = new PostgresSchemaGenerator();
        $out = self::section('Fingerprint::definition', Fingerprint::definition($index));
        $out .= self::section('Fingerprint::documents', Fingerprint::documents($index));
        $out .= self::section('index()', $schema->index($index)->toSql());
        if ($qualified) {
            $out .= self::section('index() (ext, fz, search log)', new PostgresSchemaGenerator(new Names('ext', 'fz'), true)->index($index)->toSql());
        }
        $out .= self::section('drop()', $schema->drop($index)->toSql());
        $out .= self::section('reindexed()', $schema->reindexed($index));
        $out .= self::section('beginRebuild()', $schema->beginRebuild($index));
        $out .= self::section('shadowIndexes()', implode("\n", $schema->shadowIndexes($index)));
        $out .= self::section('swap()', $schema->swap($index));
        $out .= self::section('discardRebuild()', $schema->discardRebuild($index));
        $out .= self::section('completeRebuildRequest()', $schema->completeRebuildRequest($index, '2026-01-01 00:00:00+00'));
        foreach ($index->effectiveWatches() as $i => $watch) {
            $out .= self::section('relevantColumns(watch #' . $i . ')', self::json($schema->relevantColumns($index, $watch)));
            $out .= self::section('allTriggerNames(watch #' . $i . ')', self::json($schema->allTriggerNames($index, $watch)));
        }

        $ids = self::ids($index);
        $out .= $this->recorded('refresh', static fn(IndexMaintenance $m) => $m->refresh($index, $ids));
        $out .= $this->recorded('sourceIds (first page)', static fn(IndexMaintenance $m) => $m->sourceIds($index, null, 100));
        $out .= $this->recorded('sourceIds (after)', static fn(IndexMaintenance $m) => $m->sourceIds($index, $ids[0], 100));
        $out .= $this->recorded('pruneOrphans', static fn(IndexMaintenance $m) => $m->pruneOrphans($index, 500));
        $out .= $this->recorded('recordReindex', static fn(IndexMaintenance $m) => $m->recordReindex($index));
        $out .= $this->recorded('drainChanges', static fn(IndexMaintenance $m) => $m->drainChanges($index));
        $out .= $this->recorded('processQueue', static fn(IndexMaintenance $m) => $m->processQueue($index, 10));
        $out .= $this->recorded('queueSize', static fn(IndexMaintenance $m) => $m->queueSize($index));
        $out .= $this->recorded('operationalStats', static fn(IndexMaintenance $m) => $m->operationalStats($index));
        $out .= $this->recorded('pendingChanges', static fn(IndexMaintenance $m) => $m->pendingChanges($index));
        $out .= $this->recorded('rebuildRequestedSources', static fn(IndexMaintenance $m) => $m->rebuildRequestedSources($index));
        $out .= $this->recorded('beginRebuild + refreshShadow + finishRebuild', static function (IndexMaintenance $m) use ($index, $ids): void {
            $m->beginRebuild($index, false);
            $m->refreshShadow($index, $ids);
            $m->finishRebuild($index);
        });
        $out .= $this->recorded('abortRebuild', static fn(IndexMaintenance $m) => $m->abortRebuild($index, false));
        $fields = array_values(array_filter($index->fieldNames(), static fn(string $f): bool => $index->field($f)?->highlight === true && $index->field($f)->granted === null));
        $out .= $this->recordedWith('highlight', static fn(ScriptedConnection $c) => new Highlighter($c)->highlight($index, $fields, "'mous':*", $ids));
        $out .= $this->recordedWith('search (plain)', static fn(ScriptedConnection $c) => self::search($c, $index, 'mouse'));
        $out .= $this->recordedWith('search (typo, facets, highlight)', static fn(ScriptedConnection $c) => self::search($c, $index, 'mouze', true));

        return $out;
    }

    /** @param \Closure(IndexMaintenance): mixed $call */
    private function recorded(string $title, \Closure $call): string
    {
        return $this->recordedWith($title, static function (ScriptedConnection $c) use ($call): mixed {
            $schema = new PostgresSchemaGenerator();

            return $call(new IndexMaintenance($c, $schema->names(), $schema, new ShadowRebuild($c, $schema, pause: static function (int $us): void {}), new EngineGuard(new NullMetricsCollector())));
        });
    }

    /** @param \Closure(ScriptedConnection): mixed $call */
    private function recordedWith(string $title, \Closure $call): string
    {
        $batches = 0;
        // an orphan pruning batch reports a full batch once (so the keyset condition of the next batch is recorded too), then the end
        $connection = new ScriptedConnection(
            rows: static function (string $sql, array $params) use (&$batches): ?array {
                return str_contains($sql, 'scanned') ? [['removed' => 0, 'last' => $batches++ === 0 ? '1' : null, 'scanned' => $params['limit'] ?? 0]] : null;
            },
            value: static fn(string $sql): mixed => str_contains($sql, 'pg_try_advisory') ? true : null,
        );
        try {
            $result = 'result: ' . self::json($call($connection));
        } catch (\Throwable $e) {
            $result = 'throws: ' . $e::class . ': ' . $e->getMessage();
        }
        $lines = [];
        foreach ($connection->log as $i => $sql) {
            $params = $connection->params[$i];
            $lines[] = $sql . ($params === [] ? '' : "\n-- params: " . self::json($params));
        }
        $lines[] = '-- ' . $result;

        return self::section($title, implode("\n\n", $lines));
    }

    private static function search(ScriptedConnection $connection, IndexDefinition $index, string $text, bool $more = false): mixed
    {
        $search = new Fuzzphony(new PostgresEngine($connection), new IndexRegistry([$index]))->in($index->name)->query($text);
        $search = $index->tenant === null ? $search->asSystem() : $search->asActor(new Actor(1, 'golden'));
        if ($more) {
            $facets = array_values(array_filter(array_map(static fn($f): string => $f->name, $index->filters), static function (string $f) use ($index): bool {
                try {
                    $index->assertFacetable($f);

                    return true;
                } catch (\Throwable) {
                    return false;
                }
            }));
            if ($facets !== []) {
                $search = $search->facets($facets[0]);
            }
            $search = $search->highlight()->explainMatches();
        }

        return $search->get()->ids();
    }

    /** @return non-empty-list<int|string> */
    private static function ids(IndexDefinition $index): array
    {
        if ($index->isMultiSource()) {
            $keys = array_map(static fn($s): string => $s->key($s->idType === IdType::Uuid ? '00000000-0000-0000-0000-000000000001' : ($s->idType === IdType::Int ? 1 : 'a')), array_values($index->sources));

            return [...$keys, 'product:2'];
        }

        return match ($index->idType) {
            IdType::Int => [1, 2],
            IdType::Uuid => ['00000000-0000-0000-0000-000000000001'],
            IdType::String => ['a', 'b|c'],
        };
    }

    private function assertSnapshot(string $name, string $actual): void
    {
        $file = self::DIR . $name . '.txt';
        $actual = str_replace((string) InstalledVersions::getPrettyVersion('fuzzphony/fuzzphony'), '{version}', $actual);
        if (getenv('FUZZPHONY_GOLDEN_UPDATE') === '1' || !is_file($file)) {
            @mkdir(self::DIR, 0o777, true);
            file_put_contents($file, $actual);
            if (getenv('FUZZPHONY_GOLDEN_UPDATE') !== '1') {
                self::fail('Snapshot ' . $file . ' was missing and has been written: review and commit it.');
            }
        }
        self::assertSame((string) file_get_contents($file), $actual, 'Generated SQL differs from the golden snapshot ' . $file);
    }

    private static function section(string $title, string $body): string
    {
        return '### ' . $title . "\n" . $body . "\n\n";
    }

    private static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return array<string, mixed> config/packages/fuzzphony.yaml of the demo, index "catalog" (copied: the demo may change, the snapshot must not) */
    private static function demoCatalog(): array
    {
        return [
            'source' => ['query' => "SELECT p.id, p.name, p.description, b.name AS brand, c.name AS category,\n       p.brand_id, p.category_id, p.price, p.in_stock, p.popularity, p.published_at\nFROM bench_product p\nJOIN bench_brand b ON b.id = p.brand_id\nJOIN bench_category c ON c.id = p.category_id\n"],
            'fields' => ['name' => ['weight' => 'A', 'fuzzy' => true], 'brand' => ['weight' => 'B', 'fuzzy' => true], 'category' => 'C', 'description' => 'D'],
            'filters' => ['price' => 'int', 'in_stock' => 'bool', 'brand_id' => 'int', 'category_id' => 'int', 'published_at' => 'datetime'],
            'watch' => [
                'bench_product' => 'SELECT :id',
                'bench_brand' => 'SELECT id FROM bench_product WHERE brand_id = :id',
                'bench_category' => 'SELECT id FROM bench_product WHERE category_id = :id',
            ],
            'language' => 'english',
            'boost' => 'popularity',
            'recency' => 'published_at',
            'returnable' => ['name', 'brand', 'category'],
            'profiles' => ['popular' => ['boost' => 0.03, 'recency' => 0.3, 'recency_half_life_days' => 60]],
            'thresholds' => ['relevance' => ['min_score' => 0.01]],
        ];
    }

    /** @return array<string, mixed> the demo's index "intranet" */
    private static function demoIntranet(): array
    {
        return [
            'source' => ['query' => 'SELECT id, company_id, title, body, confidential FROM public.demo_note'],
            'fields' => ['title' => ['weight' => 'A', 'fuzzy' => true], 'body' => 'B', 'confidential' => ['weight' => 'C', 'fuzzy' => true, 'granted' => 'ROLE_HR']],
            'filters' => ['company_id' => 'int'],
            'returnable' => ['title', 'body'],
            'tenant' => 'company_id',
            'watch' => ['public.demo_note' => 'SELECT :id'],
            'language' => 'english',
            'thresholds' => ['typo' => ['fallback_below' => 1]],
        ];
    }

    /** The demo's ErpSampleConfig::definition() (copied). */
    private static function demoErp(): IndexDefinition
    {
        $contact = ['from' => 'erp_contact', 'key' => 'customer_id', 'column' => 'name', 'limit' => 20];
        $street = ['from' => 'erp_address', 'key' => 'customer_id', 'column' => 'street', 'limit' => 20];

        return IndexDefinition::builder('customers')
            ->fromQuery("SELECT cu.id, cu.name, cu.tax_no, cu.email, cu.created_at, ad.city AS billing_city\nFROM erp_customer cu\nLEFT JOIN erp_address ad ON ad.customer_id = cu.id AND ad.kind = 'billing'")
            ->field('name', 'A', fuzzy: true)
            ->field('tax_no', 'A', code: true)
            ->field('email', 'C')
            ->field('billing_city', 'C', fuzzy: true)
            ->field('contact', 'B', fuzzy: true, many: $contact)
            ->field('street', 'D', many: $street)
            ->filter('created_at', 'datetime')
            ->filter('billing_city', 'string')
            ->watch('erp_customer')
            ->watch('erp_address', 'SELECT :id', 'customer_id', ['city', 'street'])
            ->returnable('name', 'email', 'tax_no', 'billing_city')
            ->build();
    }
}
