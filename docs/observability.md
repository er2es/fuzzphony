# Observability

Metrics for search, sync and reindex: query latency, queue depth, error and fallback rates. Back to the [README](../README.md).

## The three collectors

Every metrics call site (the engine, `Worker`, `RefreshDocumentsHandler`) takes an optional `Fuzzphony\Core\Observability\MetricsCollector` with `increment()`, `observe()`, `gauge()`, matching Prometheus's data model. Nothing is required; pick one:

- `NullMetricsCollector`: the library default when no collector is wired; zero cost.
- `LoggingMetricsCollector` (Core, PSR-3): one structured `debug` log line per call (`event`, `by`/`value`, labels). The Symfony bundle's default when nothing more specific is available.
- `Fuzzphony\Bundle\Observability\PrometheusMetricsCollector`: translates calls into a `Prometheus\CollectorRegistry` (`promphp/prometheus_client_php`, not required: `composer require promphp/prometheus_client_php`).

### Plain PHP

```php
use Fuzzphony\Core\Observability\MetricsCollector;

// MetricsCollector is the extension point: implement increment(), gauge() and timing() for your metrics library

$fuzzphony = Fuzzphony::postgres($connection, $indexes, metrics: new MyMetricsCollector());
```

### Symfony bundle

The bundle wires a `fuzzphony.metrics` service: `PrometheusMetricsCollector` when `promphp/prometheus_client_php` is installed and the `apcu` extension is loaded *and* enabled, otherwise `LoggingMetricsCollector` (on the app's own `logger`). The decision happens when the service is first built, not at container compile time: a CLI worker and php-fpm share one compiled container but commonly disagree about `apc.enable_cli` (off by default), so a compile-time choice would let whichever process starts first decide for both.

`LoggingMetricsCollector` lines carry their own Monolog channel, `fuzzphony`, so they can be routed or excluded:

```yaml
# config/packages/monolog.yaml
monolog:
    handlers:
        fuzzphony:
            type: stream
            path: '%kernel.logs_dir%/fuzzphony.log'
            level: debug
            channels: ['fuzzphony']
```

Without that handler the lines go to the default channel at `debug` level: quiet in production, visible with `-vv` in `bin/console` or a dev log viewer.

Override `fuzzphony.metrics` to supply your own collector or force one of the two:

```yaml
# config/services.yaml
services:
    fuzzphony.metrics:
        class: Fuzzphony\Bundle\Observability\PrometheusMetricsCollector
        arguments: ['@my_app.prometheus_registry']
```

## Instrumentation points

- Prometheus: every histogram whose name ends in `_ms` has buckets from 1 ms to 60 s.
- `EngineGuard` wraps every engine operation (the zero-downtime rebuild lifecycle, queue processing, orphan pruning and more, by operation name, e.g. `fuzzphony.rebuild.duration_ms`): `fuzzphony.<operation>.duration_ms` (histogram) always, `fuzzphony.<operation>.errors` (counter) on failure.
- Each search: `fuzzphony.search.took_ms` (histogram) and `fuzzphony.search.fallback` (counter, incremented when the full-text/fuzzy fallback ran), both labeled `index` only (the search text is never a label, see "Cardinality"). `took_ms` is observed once per search, rescue included.
- A search that found nothing and was answered with its corrected spelling (`mpuse` -> `mouse`, [Zero-result rescue](searching.md#zero-result-rescue)): `fuzzphony.search.rescued` (counter), labeled like `fuzzphony.search.fallback`.
- A refused search: `fuzzphony.search.denied` (counter), labels `index` and `reason` (`actor_required` for an actor without a tenant on a tenant-scoped index, see [Multi-tenancy](multi-tenancy.md#a-refusal-is-a-403); `authorization` for the authorization guard, a refused `complete()` included).
- `fuzzphony.search.rate_limited` (counter, label `index`): a search over the rate limit. Both denial kinds write a warning log line and a `denied` / `rate_limited` row in the search log ([Security](security.md#refusals-in-metrics-logs-and-the-search-log)). `fuzzphony.search.rate_limit_unkeyed` (counter, no labels, once per process): a `per: ip` actor carried an address that is no IP address and was not limited ([Limiting anonymous visitors by IP](security.md#limiting-anonymous-visitors-by-ip)).
- EasyAdmin lists (opt-in): `fuzzphony.easyadmin.fallback` (counter, labels `index` and `reason`: `not_applied`, `not_filled`, `behind`, `denied`, `locale`, `unsupported`, `error`): EasyAdmin's own search answered instead of the index. See [When a list has no index](easyadmin.md#when-a-list-has-no-index).
- Search log (opt-in): `fuzzphony.search_log.failed` (counter) counts records that could not be recorded or written (label `index` when one search failed to record; by batch size, unlabeled, when a write failed); the search itself is never affected. See [Search log and analytics](analytics.md#how-it-is-written-and-what-happens-when-it-fails).
- `Worker`: `fuzzphony.queue.depth` (gauge, via `queueSize()`; sampled at most every 15 seconds per index, because it counts rows, so the series has a point per 15 s rather than per cycle), `fuzzphony.queue.processed` (counter), `fuzzphony.worker.rebuild_failures` (counter).
- Per index (label `index` only) the worker also reports the health of the sync objects, each from one cheap statement on the small log and queue tables: `fuzzphony.watch_log.entries` (changes the shared trigger logged and the index has not drained), `fuzzphony.watch_log.oldest_age_seconds` (age of the oldest), `fuzzphony.watch.bad_rows` (log rows with an unusable key, skipped and counted), `fuzzphony.queue.failing_items` (queue rows that failed at least once and await back-off) and `fuzzphony.queue.oldest_age_seconds`. Only for `sync: queue` indexes; the watch log gauges only where the shared log applies.
- A multi-source index also reports per source: `fuzzphony.reindex.documents` (counter, labels `index`, `source`; a `fuzzphony:reindex` run and the worker's rebuild after a `TRUNCATE`) and `fuzzphony.worker.source_rebuild_failures` (labels `index`, `source`; `fuzzphony.worker.rebuild_failures` still counts it with `index` alone). Single-source indexes emit neither, and no existing metric changes its labels (a Prometheus metric has one label set).
- `RefreshDocumentsHandler` (the ORM-sync Messenger handler): `fuzzphony.messenger.refresh.duration_ms` and `fuzzphony.messenger.refresh.errors`.

### Alerting on a stuck change log

The worker drains the change log; if it is not running or cannot apply the log, the oldest entry keeps ageing. A Prometheus alert rule:

```yaml
- alert: FuzzphonyWatchLogStuck
  expr: fuzzphony_watch_log_oldest_age_seconds > 300
  for: 5m
  annotations:
    summary: 'Index {{ $labels.index }}: changes wait in the change log for more than 5 minutes (the worker is not running, or an old transaction holds the drain back: see fuzzphony:doctor)'
- alert: FuzzphonyQuarantinedRows
  expr: increase(fuzzphony_watch_bad_rows[1h]) > 0
```

The Grafana sample dashboard has a panel for each of the gauges (`docs/grafana`).

## Cardinality

A search query's raw text is unbounded label cardinality (one time series per distinct query) and is the visitor's data, which `search_log.redact` and `search_log.ip` handle for the search log. No metric carries it: the engine never passes the text to a `MetricsCollector`, so a collector of your own receives only `index` and other bounded labels. What was searched is the job of the [search log](analytics.md).

## `/metrics` endpoint

`promphp/prometheus_client_php` publishes no endpoint itself. Add a small controller that renders the registry `fuzzphony.metrics` uses:

```php
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;
use Prometheus\Storage\APCng;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class MetricsController
{
    #[Route('/metrics')]
    public function __invoke(): Response
    {
        $registry = new CollectorRegistry(new APCng());
        $renderer = new RenderTextFormat();

        return new Response($renderer->render($registry->getMetricFamilySamples()), 200, [
            'Content-Type' => RenderTextFormat::MIME_TYPE,
        ]);
    }
}
```

`APCng` reads what the request's own php-fpm worker has in its APCu segment, like the `fuzzphony.metrics` default. Protect the route (not sensitive, but internal) and point your Prometheus scrape job at it. A sample Grafana dashboard ships in [`docs/grafana/`](grafana/).

## CLI workers and APCu

APCu's cache is private to each process (with `mod_php`/FPM, shared only within one worker pool): a `fuzzphony:worker` in its own CLI process does not share counters with php-fpm's `/metrics`, and `apc.enable_cli` is commonly off, which silently routes the worker to `LoggingMetricsCollector`. For a long-lived worker whose metrics you want in Prometheus, either enable `apc.enable_cli` for that process and scrape it on its own port, or feed its `LoggingMetricsCollector` output to the textfile collector (below).

## `fuzzphony:doctor --format=prometheus`

`bin/console fuzzphony:doctor --format=prometheus` prints `fuzzphony_doctor_check{index=…, check=…}` (1 = ok, 0 = not ok) and `fuzzphony_queue_depth{index=…}` for queue-mode indexes instead of the usual table, each metric with one `# HELP` and `# TYPE` (gauge) line and its samples grouped ([Console commands](commands.md)). The checks are the doctor's own, `Server build` included (0 on a musl-built PostgreSQL, the `-alpine` images: [why it is slow](benchmarks.md#use-a-glibc-postgresql-image-not--alpine)). A cron or systemd timer can write it to node_exporter's textfile collector directory:

```
*/5 * * * * bin/console fuzzphony:doctor --format=prometheus --strict > /var/lib/node_exporter/textfile/fuzzphony.prom.$$ ; mv /var/lib/node_exporter/textfile/fuzzphony.prom.$$ /var/lib/node_exporter/textfile/fuzzphony.prom
```

Write to a temporary file in the same directory and `mv` it over the target (an atomic rename): a plain `>` lets the collector read a half-written file. The collector only reads `*.prom`, so the `.prom.$$` name is ignored while it is written. Label values (index and check names, which can contain quotes) are escaped as the Prometheus text format requires.

The exit code still reflects `--fail-on` (or `--strict`); the Prometheus output goes to stdout either way, so a monitoring system can alert on both.
