# Production runtime checklist

Measured on a 200,000-row table, the PHP side is 0.25-0.7 ms of a plain search and 2-3 ms of a typo search (1-4 % of the time); memory stays flat in the worker and in reindexing. The rest is PostgreSQL and the runtime. The [demo](../demo/README.md) applies all settings below; its files are the reference.

| Setting | Why | Demo reference |
|---|---|---|
| OPcache with `validate_timestamps=0`, enough `max_accelerated_files` and `interned_strings_buffer`, preload of the Symfony container (FPM only) | no file is stat'ed or compiled per request; deploy with a new image or reset OPcache | [`php.ini`](../demo/docker/php/php.ini), [`fpm.ini`](../demo/docker/php/fpm.ini) |
| `composer dump-autoload --classmap-authoritative` | no filesystem lookups by the autoloader | [`Dockerfile`](../demo/Dockerfile) |
| `bin/console cache:warmup` at build time | the registry cache of discovered `#[Searchable]` entities is built once; after editing a definition or a `query_file` run `cache:clear` (see [limitations](limitations.md)) | [`Dockerfile`](../demo/Dockerfile) |
| Persistent connections or a pooler | a new connection with SCRAM authentication costs about 10 ms against 1 ms for a reused one (measured, loopback client) | [`doctrine.yaml`](../demo/config/packages/doctrine.yaml) |
| PostgreSQL from a glibc build (`postgres:17`, `-bookworm`), not `-alpine` | `ts_rank_cd` runs 20-40 times slower under musl: a common word on 500,000 rows takes 892 ms instead of 95 ms ([benchmarks](benchmarks.md#use-a-glibc-postgresql-image-not--alpine)) | [`docker-compose.yml`](../demo/docker-compose.yml); `fuzzphony:doctor` warns ("Server build") on a musl build |
| PostgreSQL `jit = off` | see below | [`docker-compose.yml`](../demo/docker-compose.yml) |
| Worker `--memory-limit`, `--time-limit` and `batch_size` | see below | [`docker-compose.yml`](../demo/docker-compose.yml) |
| `pm.max_requests` and a bounded `pm.max_children` | recycles a leaking extension, and `max_children` times your connection use must fit `max_connections` | [`php-fpm.conf`](../demo/docker/php/php-fpm.conf) |

## Turn PostgreSQL JIT off for the search role

JIT compiles once a plan's estimated cost passes `jit_above_cost` (100,000). A few hundred thousand rows stay below it; on 0.5-1 million rows typo queries cross it and each pays the compile time. Measured with `jit_above_cost` lowered to stand in for a large table: typo searches were 25-35 ms slower each (sum of eight queries +29 %). The queries are too short for compilation to pay off. JIT changes the executor only, never a result.

```sql
ALTER ROLE app_search SET jit = off;     -- the role PHP-FPM and the worker connect as
-- or for everyone in the database: ALTER DATABASE app SET jit = off;
```

## Persistent connections and PgBouncer

The search path keeps no session state: tenant and hidden-field predicates are SQL parameters, changed settings are transaction-local (`set_config(..., true)`) and temporary views live inside one transaction. Prepared statements depend on the connection class: the plain-PHP `PdoConnection` emulates them client-side (`ATTR_DISABLE_PREPARES`), while the bundle's `DbalConnection` uses whatever DBAL's `pdo_pgsql` does, which is **named server-side prepared statements**. So both are safe, with one setting for the pooler case below:

- **Persistent PDO connections** (`doctrine.dbal.persistent: true`, which DBAL's `pdo_pgsql` driver maps to `PDO::ATTR_PERSISTENT`): one
  idle connection per FPM child, so keep `pm.max_children` below `max_connections`. PDO rolls an open transaction back when the handle
  is reused. Do not use it for the worker or for `fuzzphony:reindex`, which hold session advisory locks (CLI processes do not benefit anyway).
- **PgBouncer in transaction mode** for the search. With the bundle (DBAL) the server-side prepared statements need either PgBouncer 1.21 or newer with
  `max_prepared_statements` set above 0, or the driver told not to use them; otherwise you get intermittent `prepared statement "pdo_stmt_..." does not exist`
  errors. The doctrine option (PHP 8.4, `Pdo\Pgsql`; on older PHP use `PDO::PGSQL_ATTR_DISABLE_PREPARES`):

  ```yaml
  doctrine:
      dbal:
          connections:
              default:
                  options:
                      !php/const Pdo\Pgsql::ATTR_DISABLE_PREPARES: true
  ```

  The plain-PHP `PdoConnection` already sets it. Supported: transaction pooling for searches in both cases once this is set; not supported: the worker, `fuzzphony:reindex`
  and the linkage commands (session advisory locks), see below. Keep the worker and the rebuild commands on a direct connection (or session pooling):
  an advisory lock must stay on one server connection, see [Keeping the index in sync](sync.md). The same holds for the record-linkage commands
  `fuzzphony:linkage:dedupe` and `fuzzphony:linkage:train` (and the worker's retrain job): they take a session-level advisory lock per profile and tenant
  (`pg_try_advisory_lock`) and release it with `pg_advisory_unlock`. Behind a transaction pooler the lock and the unlock can run on different server
  connections, so a second run is not excluded and a lock can stay held on a pooled connection; give these commands a direct (or session-pooled) connection.
  `fuzzphony:doctor` probes the same lock to tell a running dedupe from a dead one, so run it on a direct connection too.

## Timeouts and the database locale

Set these on the application roles; Fuzzphony does not set them for you, except the 3 s `lock_timeout` of `fuzzphony:schema --apply`:

```sql
ALTER ROLE app_search SET statement_timeout = '5s';                 -- a runaway search ends instead of piling up
ALTER ROLE app_search SET idle_in_transaction_session_timeout = '30s';
ALTER ROLE app_worker SET lock_timeout = '10s';                     -- the worker and the rebuild wait for a lock this long at most
```

The normaliser (`lower(unaccent(...))` and the `[[:alnum:]]` class) follows the database's `LC_CTYPE`. In a database created with `C`/`POSIX` (for example
`initdb --no-locale`, or some managed and CI defaults) only ASCII letters count: Cyrillic, Greek or CJK text turns into blanks in the trigram and exact
columns, silently. Create the database with a UTF-8 locale (`en_US.UTF-8`, `C.UTF-8`, or on PostgreSQL 17 and newer the builtin `C.UTF-8` provider), and keep
the same locale on replicas and restore targets. `fuzzphony:doctor` warns about it ("Database locale").

## The drain horizon is cluster-wide

The worker (and the shared change log) only takes changes whose transaction is older than every open transaction of the **whole cluster**
(`pg_snapshot_xmin`), not only those of your database or of Fuzzphony's tables. One forgotten `idle in transaction` session in another database,
a stuck logical-replication slot consumer or a prepared transaction (`pg_prepared_xacts`) holds the drain back, and the queue backlog grows although
the worker runs. When the backlog is old the doctor names the oldest open transaction (`pid`, xid, state, age) and the prepared transactions;
end the session (`pg_terminate_backend`) or `ROLLBACK PREPARED` it. Set `idle_in_transaction_session_timeout` for the application roles.

## Backup and restore

`pg_dump` carries the whole of Fuzzphony: index tables, queue, change log, positions and triggers, all from one snapshot, so a restored database needs no
reindex. The change log is ordered by transaction ids, and a new cluster starts those from the beginning: the next worker cycle notices that the restored
positions are ahead of the cluster and reads the log from its start (up to 1.2.5 the queue sync stopped silently until the ids caught up). So after a restore:

1. Start the worker (or run `bin/console fuzzphony:worker --once`) soon, before the new cluster has handed out as many transaction ids as the old one had.
2. Check with `bin/console fuzzphony:doctor` that nothing keeps waiting in "Sync queue".

A physical copy (`pg_basebackup`, a promoted replica, `pg_upgrade`) keeps the transaction ids; nothing to do. Record linkage has its own step, the erasure
block list: see [backups and restore](linkage-privacy.md#backups-and-restore).

## Worker batch size

One batch is one transaction and one refresh. Draining 100,000 queued ids after a `VACUUM` took (one machine, noisy):

| `batch_size` | 500 (default) | 1000 | 2000 | 5000 |
|---|---|---|---|---|
| seconds | 8.6-9.5 | 8.7 | 6.9 | 7.0 |

About 20-25 % more throughput at 2000, nothing beyond; PHP memory stays about 1.1 MB at every size. A bigger batch holds row locks on the index table longer; single-change latency is the same. The default is unchanged: raise it for bulk imports (`worker: { batch_size: 2000 }` or `--batch=2000`) and measure.

## Long-running servers (FrankenPHP, RoadRunner, Swoole)

The in-memory caches (text-config stems, empty answers) are bounded and the search log buffer flushes at 1000 records and on `kernel.reset`, so a worker process does not grow without bound. Doctrine's identity map is cleared by the same reset.
