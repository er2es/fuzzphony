# Production runtime checklist

Fuzzphony itself is a small part of a request: on a measured 200,000-row table the PHP side is 0.25-0.7 ms of a plain search and 2-3 ms of
a typo search (1-4 % of the time), and its memory stays flat in the worker and in reindexing. The rest is PostgreSQL and the runtime around
it. These are the settings that matter. The [demo](../demo/README.md) does all of them; its files are the reference.

| Setting | Why | Demo reference |
|---|---|---|
| OPcache with `validate_timestamps=0`, enough `max_accelerated_files` and `interned_strings_buffer`, preload of the Symfony container (FPM only) | no file is stat'ed or compiled per request; deploy with a new image or reset OPcache | [`php.ini`](../demo/docker/php/php.ini), [`fpm.ini`](../demo/docker/php/fpm.ini) |
| `composer dump-autoload --classmap-authoritative` | no filesystem lookups by the autoloader | [`Dockerfile`](../demo/Dockerfile) |
| `bin/console cache:warmup` at build time | the registry cache of discovered `#[Searchable]` entities is built once; after editing a definition or a `query_file` run `cache:clear` (see [limitations](limitations.md)) | [`Dockerfile`](../demo/Dockerfile) |
| Persistent connections or a pooler | a new connection with SCRAM authentication costs about 10 ms against 1 ms for a reused one (measured, loopback client) | [`doctrine.yaml`](../demo/config/packages/doctrine.yaml) |
| PostgreSQL `jit = off` | see below | [`docker-compose.yml`](../demo/docker-compose.yml) |
| Worker `--memory-limit`, `--time-limit` and `batch_size` | see below | [`docker-compose.yml`](../demo/docker-compose.yml) |
| `pm.max_requests` and a bounded `pm.max_children` | recycles a leaking extension, and `max_children` times your connection use must fit `max_connections` | [`php-fpm.conf`](../demo/docker/php/php-fpm.conf) |

## Turn PostgreSQL JIT off for the search role

JIT compiles an expression tree once a plan's estimated cost passes `jit_above_cost` (100,000). A search plan on a table of a few hundred
thousand rows stays below it, but on 0.5-1 million rows the typo queries cross it and every one pays the compile time. Measured with
`jit_above_cost` lowered to stand in for a large table: typo searches were 25-35 ms slower each (the sum of eight queries rose by 29 %).
The queries are short, so the compilation never pays off. It changes the executor only, never a result.

```sql
ALTER ROLE app_search SET jit = off;     -- the role PHP-FPM and the worker connect as
-- or for everyone in the database: ALTER DATABASE app SET jit = off;
```

## Persistent connections and PgBouncer

The search path keeps no session state: tenant and hidden-field predicates are SQL parameters, the settings it changes are
transaction-local (`set_config(..., true)`), prepared statements are emulated client-side (no server-side prepares) and temporary views
live inside one transaction. So both are safe:

- **Persistent PDO connections** (`doctrine.dbal.persistent: true`, which DBAL's `pdo_pgsql` driver maps to `PDO::ATTR_PERSISTENT`): one
  idle connection per FPM child, so keep `pm.max_children` below `max_connections`. PDO rolls an open transaction back when the handle
  is reused. Do not use it for the worker or for `fuzzphony:reindex`, which hold session advisory locks (CLI processes do not benefit anyway).
- **PgBouncer in transaction mode** for the search. Keep the worker and the rebuild commands on a direct connection (or session pooling):
  an advisory lock must stay on one server connection, see [Keeping the index in sync](sync.md).

## Worker batch size

One batch is one transaction and one refresh. Draining 100,000 queued ids after a `VACUUM` took (one machine, noisy):

| `batch_size` | 500 (default) | 1000 | 2000 | 5000 |
|---|---|---|---|---|
| seconds | 8.6-9.5 | 8.7 | 6.9 | 7.0 |

About 20-25 % more throughput at 2000, nothing more beyond it; PHP memory stays at about 1.1 MB at every size. A bigger batch holds its
row locks on the index table longer, but the latency of a single change is the same. The default is unchanged: raise it for bulk imports
(`worker: { batch_size: 2000 }`, or `--batch=2000`) and measure on your hardware.

## Long-running servers (FrankenPHP, RoadRunner, Swoole)

The caches the library keeps in memory (text-config stems, empty answers) are bounded and the search log buffer flushes at 1000 records
and on `kernel.reset`, so a worker process does not grow without bound. Doctrine's identity map is cleared by the same reset.
