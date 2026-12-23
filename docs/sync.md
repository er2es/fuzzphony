# Keeping the index in sync

Sync modes, triggers, `TRUNCATE`, reindexing and Messenger. Back to the [README](../README.md).

## Sync modes

| Mode | How | Change visible in search |
|---|---|---|
| `queue` (default) | triggers enqueue ids, `fuzzphony:worker` refreshes in batches | once the worker has processed the queue; until then a deleted row can still appear as a hit (`EntityLoader` skips hits whose row is gone; the doctor reports the queue's size and age) |
| `trigger` | triggers refresh inside the writing transaction | immediately, inside the writing transaction (read-your-writes) |
| `orm` | Doctrine listener refreshes after `flush()` | after `flush()`, only for changes made through the entity manager (raw SQL writes, joined data are not seen) |
| `manual` | nothing automatic | when you call `refresh()` or `reindex()` (batch imports, read-only data) |

Set the mode with `#[Searchable(sync: …)]`, the YAML `sync:` key or the builder's `->sync()`. [ADR 0002](adr/0002-queue-sync-by-default.md) explains why `queue`
is the default. Every `INSERT`, `UPDATE` and `DELETE` on the source table and on watched tables is followed: an insert adds the document, an update rebuilds
it, a delete removes it (the refresh drops every indexed id the source no longer returns).

## Watched tables

Triggers also watch joined tables, so renaming a brand reindexes its products:

<!-- fragment -->
```php
->watch('brand', 'SELECT id FROM product WHERE brand_id = :id')
```

### The doctor finds the tables you forgot to watch

A joined table nobody watches is the quiet way to go stale: the index stays healthy, only its documents are old. `fuzzphony:doctor` lists the tables the
source query reads (from PostgreSQL's dependency catalog, not by parsing your SQL; a view is followed down to its tables) and warns about each one that has
no watch:

```
! Watches   the source query reads "address" but no watch covers it: a change there does not update the index.
Fix for "Watches": add a watch (adapt the ids query: ...): watch: { address: 'SELECT id FROM customer WHERE <fk> = :id' }   or set sync: manual
```

The ids query is a template: Fuzzphony does not guess the join condition. A watched partitioned parent covers its partitions, `sync: manual` is not checked,
and when the check cannot run it says `not checked: <reason>`. `bin/console fuzzphony:doctor --fail-on=warning` fails a pipeline on it.

## Statement-level triggers

Triggers are statement-level by default. They read PostgreSQL transition tables, so `UPDATE brand SET …` touching 100 000 rows queues all affected documents
with one set-based `INSERT … SELECT` instead of 100 000 trigger calls. `trigger_level: row` switches back; switching is idempotent and the doctor flags
leftovers. See [ADR 0006](adr/0006-statement-level-triggers.md). Statement-level triggers cannot be attached to individual partitions (a PostgreSQL rule):
see [Partitioned tables](#partitioned-tables).

## One trigger per table, one change log

With the defaults (`sync: queue`, statement-level triggers) a watched table has ONE set of triggers (`fuzzphony_watch__<table>_<hash>__ins|upd|del|trn`; the hash keeps `public.x` and `public_x` apart), however many indexes watch it. A statement appends the key of every changed row to one shared log (`fuzzphony_watch_log`; for an `UPDATE` also which watched columns changed), so the write costs one `INSERT` whatever the number of indexes. An `UPDATE` that leaves the key unchanged logs it once (a changed key logs the old and the new one); 50 000 single-column updates: 347 ms instead of 426 ms. Each index keeps its own position in the log (`fuzzphony_watches`) and turns the entries after it into queue rows with its own watch query when the worker takes a batch (`fuzzphony_drain_<index>()`): changes are neither lost nor processed twice, an index whose worker is stopped reads on from where it was, and a new index starts at the end of the log (it needs the first `fuzzphony:reindex` as before).

- An entry is read once its transaction has ended and no earlier-started writing transaction is still open, so a transaction that commits late is never skipped. Any open writing transaction of the **cluster** (an import in one transaction, a forgotten `BEGIN` after a write, a prepared transaction nobody committed: see `pg_prepared_xacts`) holds the drain back, and with it the sync of every index, until it ends.
- `INSERT` on `fuzzphony_watch_log` is a trust boundary: the role that writes the watched tables must be trusted with it (any role that can insert there can write keys and TRUNCATE entries). A key that does not fit the source key cannot stop the sync: the drain retries the batch key by key, skips unusable keys and counts them per watch in `fuzzphony_watches.bad_rows`; the doctor says "N log row(s) for <table> could not be applied" (never the value). Forged TRUNCATE entries queue at most one full rebuild per index (the queue holds a single `*` row per index).
- After a logical restore (`pg_dump`) into another cluster the stored positions are ahead of that cluster's transaction ids. The next worker cycle notices it and starts the log over: the changes the dump carried and the new ones are both applied, no reindex is needed ([restore](production.md#backup-and-restore)).
- Dropping an index (`fuzzphony:schema <index> --drop --apply`) removes its part only; the triggers and log entries of a table go with the last index that watches it.
- The role that writes a watched table needs `INSERT` on `fuzzphony_watch_log` (the trigger runs as that role); the worker's role needs `SELECT`, `UPDATE`, `DELETE` on it (`DELETE ... FOR UPDATE SKIP LOCKED` needs `UPDATE` too), `SELECT` and `UPDATE (cur_xid)` on `fuzzphony_watches`, and the usual rights on the queue. `fuzzphony:schema --dump-grants` prints all ([Database roles](roles.md)); every function, the drain function included, is `SECURITY INVOKER`.
- `sync: trigger` and `trigger_level: row` keep a trigger set of their own per index and table: their refresh must run inside the writing statement. So does an index with a [composite id](configuration.md#tables-with-a-composite-key), or a multi-source index with a composite source (next section).
- A `TRUNCATE` is logged like a change and acted on when the worker drains the log ([TRUNCATE](#truncate)).

### The write cost of a composite key

An index identified by several columns does not use the shared log: at statement level in queue sync its own triggers run its watch query over the changed rows and `INSERT` the document keys into `fuzzphony_queue` inside the writing statement (a document that is queued already keeps its row, which stays locked until the writer commits, so a worker cannot take it before the change is visible), like `trigger_level: row` for a single id, but once per statement. The write pays for that query and one queue row per affected document (one per index that watches the table; the shared log pays one row per changed row).

- **Two writers that touch different rows of the same document wait for each other.** The queue's primary key `(index_name, doc_id)` is the lock: the second insert of the same key waits until the first transaction ends (two tag rows of one order line, two lines of one order an `orders` watch maps to the same documents). Writers that queue the same documents in opposite order can deadlock; PostgreSQL aborts one with `deadlock detected` and the application retries it. Row-level queue triggers (`trigger_level: row`) behave the same.
- Keep such transactions short, or write rows that share a document in a fixed order (by key). `sync: trigger` takes the sidecar row's lock instead, which waits the same way.

## A database where you cannot create triggers

`queue` and `trigger` sync need triggers on every watched table, and PostgreSQL lets only the table's owner (or a role holding its `TRIGGER` privilege)
create them. As a role without that right `fuzzphony:schema --apply` stops with a message naming the table and exits non-zero; nothing is applied (the
apply is one transaction), so the doctor reports every object as missing. Either run the apply once as the table owner (or
`GRANT TRIGGER ON the_table TO the_role`), or use `sync: manual`: it needs no triggers, you call `refresh()` after a change or run `fuzzphony:reindex`
(see [Reindexing](#reindexing-and-orphan-pruning)).

## The worker

The worker moves the shared change log into the index queue, takes a batch and refreshes it in one statement, so a failure never loses queued ids. `SKIP
LOCKED` lets several workers run side by side. Without long-running processes, run `fuzzphony:worker --once` from cron. Under a supervisor (systemd, Supervisor, a container restart policy) add `--time-limit` (for example 3600) so the process is replaced regularly, and expect it to exit with code 1 when the database connection kept failing (five failures in a row of SQLSTATE class 08 or 57P01-03: a restart or failover of PostgreSQL): the supervisor must restart it. The plain-PHP `PdoConnection` holds one connection and does not reconnect by itself.

**A document that cannot be built.** When a batch fails on the data (a cast that fails on one row, a value too big for the index: SQLSTATE class 22, 23, 54
or a raised error), the worker retries it in halves down to single ids, refreshes everything that can be refreshed and keeps only the failing ids queued,
each with its attempt count and the error class and SQLSTATE. A failing id is tried again after a back-off (60 s, doubling to an hour); fixing the source
row clears it at the next try. The doctor's "Sync queue" check names the failing ids (never the row values), and the worker prints only the exception class
and SQLSTATE: the driver's message can contain the source row. Other failures (a lost connection, a missing function) still stop the index's queue for the
back-off and are reported by `fuzzphony:worker`.

## Column-aware filtering

A table-sourced index's own watch only refreshes on UPDATEs that change a mapped field, filter, boost or recency column; no configuration is needed.
Joined-table watches opt in by listing the columns that matter:

<!-- fragment -->
```php
->watch('brand', 'SELECT id FROM product WHERE brand_id = :id', columns: ['name'])
// updating any OTHER column of "brand" no longer refreshes dependent products
```

Without `columns`, a joined watch refreshes on every UPDATE (Fuzzphony cannot know which columns matter unless you say so).

## TRUNCATE

In `trigger` and `queue` mode a `TRUNCATE` is followed by a separate statement-level `AFTER TRUNCATE` trigger:

- Truncating a table-sourced index's own table empties the index when the source is then really empty (in `queue` mode at the worker's next drain, in
  `trigger` mode inside the `TRUNCATE`), and drops its queued ids. A `TRUNCATE` never waits for the queue rows a running worker holds.
- Truncating any other watched table (a joined table, a query source's tables), or a source that still returns rows afterwards (`TRUNCATE ONLY` on a
  table-inheritance parent), needs a full resync: the removed rows can no longer tell which documents they belonged to.
  - In `queue` mode one full-rebuild job is queued (so the `TRUNCATE` itself stays cheap). The worker runs it before the queued ids, as a zero-downtime
    rebuild (see [Reindexing](#reindexing-and-orphan-pruning)); a worker role that cannot build next to the live index runs it in place. Like
    `fuzzphony:reindex`, the rebuild reads the source in the worker's session, so that session must see the source tables on its `search_path`. The
    doctor's queue check names a pending job.

    The job is the queue row `(index_name, '*')`; a string document id `*` is therefore reserved. The job stays queued until a full run that started
    after it succeeds: the worker's rebuild, or any full `fuzzphony:reindex` (`--in-place` included, not a resumed or `--no-prune` one). A run that fails or
    is killed keeps it, and a `TRUNCATE` while a run is going moves the job's time on.

    A rebuild runs inside the worker's cycle, so it delays the sync of the other indexes that worker serves; for big indexes run one worker per index
    (`fuzzphony:worker --index=<name>`). A rebuild that fails never stops the worker: it writes the error to stderr, keeps the job, syncs the index's queued
    ids and the other indexes as usual, and tries the job again after 1 minute, doubling up to 1 hour. `fuzzphony:worker --once` processes everything else
    and exits with code 1. The doctor's queue check warns "a full rebuild keeps failing" with the last error until a full run succeeds.
  - In `trigger` mode there is no worker to hand the job to: every indexed document, plus every document the source now returns, is resynced inside the
    truncating transaction. That takes about as long as a full reindex written in place, holding an `ACCESS EXCLUSIVE` lock on the truncated table and row locks on the index
    the whole time. Prefer `queue` mode for large indexes that watch joined tables, or truncate in a maintenance window.

`orm` and `manual` mode never see a `TRUNCATE`: run `fuzzphony:reindex`.

## Child tables of `many` fields

A field or filter declared [`many`](configuration.md#several-values-per-document-many) reads its values from a child table (`address` of a customer). That
table's watch is **derived** from the declaration: you write no `watch` for it. The trigger logs the `key` column of the changed child row (`customer_id`:
the old row on a delete, both the old and the new key when an address moves to another customer) through the shared change log, so the owning customer is
the only document refreshed; an `UPDATE` that changes neither the value column nor the key is skipped. Every sync mode works, and the refresh of a document
rewrites that document's rows of the values table in the same transaction as its sidecar row. A `TRUNCATE` of the child table is a rebuild like any other
joined table's. A watch you declare on the child table yourself replaces the derived one. The child table needs the same grants as any watched table
([roles](roles.md)).

## Several sources in one index

An index with [sources](configuration.md#several-sources-in-one-index) syncs per source. Every watch belongs to a source (the registry `fuzzphony_watches`
records it in its `source` column), and a changed key goes through that source's own `ids` query into queue rows carrying the source's key (`product:42`).
Two sources, or two indexes, that watch the same table each map the key their own way, and a change of the table refreshes both. With `orm`, an entity is
mapped to the source whose `entity:` it is; a flush refreshes every index that reads the entity class.

- A refresh rewrites only the rows it names: a changed product leaves the article rows alone.
- A `TRUNCATE` of a table one source reads queues a rebuild of **that source only** (queue row `*:<source>`); the worker runs it in place, keeping the rows
  of the other sources. Truncating the source's own table empties that source's rows (`kind`), not the index.
- `fuzzphony:reindex <index>` rebuilds all sources into the `__next` table and swaps, as for any index. `fuzzphony:reindex <index> --source=<name>` deletes the
  rows that source no longer returns and rewrites its rows in place (no swap, the other sources untouched) and reports the documents per source. It takes the
  index's rebuild lock, so it does not run while a full reindex does.

## Partitioned tables

Watch the partitioned parent. Writes through the parent are synced at both trigger levels. PostgreSQL clones row-level triggers to every partition, so with
`trigger_level: row` a write that targets a partition directly (`INSERT INTO product_2024 …`) is synced too. Statement-level triggers cannot go on
partitions, so with the default `trigger_level: statement` such a write is not synced (the doctor warns): write through the parent, or use
`trigger_level: row`.

`fuzzphony:schema --apply` puts the `TRUNCATE` trigger on every partition, at every level, so truncating a single partition is followed like any `TRUNCATE`
of a watched table (see [TRUNCATE](#truncate)). A partition attached after the last apply has no such trigger yet: the doctor lists it, and
`fuzzphony:schema --apply` adds it. Truncating the parent fires the trigger of the parent and of every partition: for a table-sourced index's own table
that empties the index as usual; for any other watched table it is one rebuild job in `queue` mode, but one resync per partition in `trigger` mode.

`ALTER TABLE … ATTACH PARTITION` and `DETACH PARTITION` fire no triggers (a PostgreSQL rule): the rows of an attached table are not indexed, and the rows of
a detached one stay in the index. Run `fuzzphony:reindex <index>` afterwards; it also removes the orphaned documents. A detached partition keeps its
`TRUNCATE` trigger, so truncating it would still resync the index: the doctor warns, and `fuzzphony:schema --apply` (or `--drop --apply`) removes it.

## Reindexing and orphan pruning

`fuzzphony:reindex` rebuilds every document, in batches, with progress, resumable.

A full run builds the new index next to the live one (`fuzzphony_<index>__next`) and swaps it in at the end: searches read the complete old index until then, never a half-built one. Changes made meanwhile reach the live index as usual and are logged; the reindex catches up, then swaps inside one short transaction holding an `ACCESS EXCLUSIVE` lock on the live table (writers and searches wait for the last logged changes and the renames). Documents the source no longer returns (orphans) go with the old table. The index keeps its grants and owner.

A full run needs room for a second copy of the index, a role that can create tables in Fuzzphony's schema and owns the index table (or is a member of its owner), and a session connection: it holds an advisory lock, so not a transaction-pooling PgBouncer, where the lock can be released on another server connection (PostgreSQL only warns, the lock stays held there, later reindexes fail with "already running" and `fuzzphony:schema --apply` refuses until the pooler closes that connection; reindex with `--in-place` there). One rebuild per index runs at a time; a second fails right away. A role without those rights, or an install where `fuzzphony:schema --apply` has not run since the upgrade, reindexes in place, and `fuzzphony:reindex` says so.

After a full run, a fuzzy index's vocabulary (its words with document counts, read by ["did you mean"](searching.md#did-you-mean)) is rebuilt from the new index in one transaction (a reader keeps the old words until it commits; rebuilds of one index take turns through an advisory lock). A vocabulary that cannot be rebuilt (missing privilege or table) does not undo the reindex: the command says so, and `fuzzphony:reindex --vocabulary` (or `Fuzzphony::rebuildVocabulary()`) repeats just that step. A resumed in-place run, an empty source and `ReindexOptions(vocabulary: false)` leave it alone. Nothing else keeps it current (single document changes never touch it; after an erasure `fuzzphony:vocabulary:prune` takes the words of deleted documents out at once, see [Erasure](limitations.md#erasure-for-plain-indexes)): schedule `fuzzphony:reindex --vocabulary` (nightly is plenty) for an index whose words change, see [Did you mean](searching.md#did-you-mean).

`--in-place` (`new ReindexOptions(inPlace: true)`) writes the live index directly: no second copy, but searches see a mix of old and new documents while it runs. It ends by removing orphans in batches and reports how many. A full `--in-place` run first discards a rebuild a failed run left behind (in one transaction, without a session lock, so it works behind PgBouncer; a running rebuild is left alone), and a failed in-place run is resumed in place: the printed hints read `--in-place --from=…` (or `--no-prune --from=…`).

A run that fails or is killed leaves its rebuild behind, and every change to the live index is logged for it: `fuzzphony:doctor` warns ("a rebuild of … did not finish"). Resume with `--from` (the last id printed), or run a full reindex, which starts over. `--from` without a leftover rebuild writes in place, covers only part of the source and never removes anything.

What a full run drops is relative to what the reindexing session can see. When that session sees fewer rows than your application (row-level security on the source, a query source using `current_setting(...)`, a different `search_path` for the CLI user), the difference disappears from the index. Pass `--no-prune` (or `new ReindexOptions(prune: false)`) there; it always writes in place.

A full run whose source returns no row at all keeps the index and says so (`ReindexResult::$pruneSkippedEmptySource`): that is far more likely a visibility problem than intent (a real `TRUNCATE` is handled by its trigger). `--prune-empty` (`new ReindexOptions(pruneEmpty: true)`) empties the index anyway: the command explains and asks for confirmation (default no); `--force` skips the question and is required non-interactively. The PHP API never asks.

Call `Fuzzphony::reindex()` outside a transaction: the run commits batch by batch and swaps in a short transaction of its own. Inside your transaction the batches and the swap's lock would join it (searches blocked until you commit), so it writes in place (`ReindexResult::$swapped` is false).

`fuzzphony:schema --apply` (and `--drop --apply`) refuses to run while a full rebuild of an index in its plan is building (a `fuzzphony:reindex` or the worker's rebuild of a job a `TRUNCATE` queued; it would replace the functions the rebuild uses): run it again afterwards (a deploy pipeline should retry). A reindex started while an apply runs fails right away with "already running". A `--dump-migration` migration contains the same guard but is not transactional, so it only refuses while a rebuild is running at the guard statement.

When the swap cannot lock the live table (long transactions or autovacuum hold it) it retries 5 times, 3 s each; then the run fails, keeps its rebuild, and `fuzzphony:reindex` exits with code 1 and prints the `--from` to resume with. Starting and discarding a rebuild wait at most 3 s too (`lock_timeout`): a start that times out fails and changes nothing (run it again); a discard that times out fails and leaves the rebuild behind (the doctor reports it, the next full run replaces it). The wait is bounded, not zero: while the swap waits for the live table's lock, the searches and writes that arrive behind it queue for up to those 3 s (PostgreSQL grants locks in order), then the attempt gives up and they run again. A long transaction on the table can therefore stall reads for a few seconds per attempt (5 attempts); run `fuzzphony:reindex` outside your busiest minutes, and see `fuzzphony:doctor` for long-running transactions.

## Messenger (orm mode)

In `orm` mode, refreshing can move out of the request through Symfony Messenger (`composer require symfony/messenger`). Messenger is optional; the
container fails with that hint when `async` is on without it.

```yaml
fuzzphony:
  orm_sync: { async: true }
framework:
  messenger:
    routing: { Fuzzphony\Bundle\Messenger\RefreshDocuments: async }
```
