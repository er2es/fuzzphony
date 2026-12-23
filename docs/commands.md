# Console commands

The `fuzzphony:*` commands, the doctor and the configuration wizard. Back to the
[README](../README.md).

## Commands

| Command | Purpose |
|---|---|
| `fuzzphony:schema [index] [--apply\|--drop\|--dump-migration=dir [--namespace=NS]\|--dump-grants [--role=search\|worker\|admin] [--to=role]] [--force]` | show / apply / export idempotent DDL (alias `fuzzphony:install`); `--dump-grants` prints the `GRANT` statements of the least-privilege database roles, see [Database roles](roles.md); `--dump-migration` writes a Doctrine migration, see [Doctrine Migrations](integrations.md#doctrine-migrations); a role that may not create triggers on a watched table gets a message naming it and exit code 1, see [A database where you cannot create triggers](sync.md#a-database-where-you-cannot-create-triggers) |
| `fuzzphony:reindex [index] [--batch=5000] [--from=id|'a|b'] [--source=name] [--in-place] [--no-prune] [--prune-empty] [--vocabulary] [--force]` | rebuild next to the live index and swap it in (zero downtime; `--in-place` writes the live index directly), resumable, with progress; a failed run exits with code 1 and prints the command to resume with, and the command stops at the first index that fails; see [Reindexing](sync.md#reindexing-and-orphan-pruning); `--from` takes the escaped text key of a [composite id](configuration.md#tables-with-a-composite-key) (quote it: `|` is a shell pipe); `--source=<name>` rebuilds one source of a [multi-source index](configuration.md#several-sources-in-one-index) in place (its rows only; it cannot be combined with `--in-place` or `--vocabulary`), and a run prints the documents per source; a full run also rebuilds the vocabulary of a fuzzy index ("did you mean"), and `--vocabulary` rebuilds only that for every fuzzy index (or the one named), writing no document, and cannot be combined with `--from`, `--in-place`, `--no-prune` or `--prune-empty` |
| `fuzzphony:worker [--once] [--time-limit=s] [--memory-limit=128M] [--index=x] [--batch=n]` | drain the sync queue, including the full rebuilds a `TRUNCATE` queued (a failed one, or a queue that cannot be processed, is retried after a back-off of 60 s doubling to an hour while the other indexes go on; `--once` then exits with code 1; five connection failures in a row stop a long-running worker with code 1 so a supervisor restarts it); graceful on SIGTERM and SIGQUIT (after the batch in progress, also while the queue is busy); `--time-limit` is checked after every batch, `--memory-limit` (K, M or G) after every cycle of at most 10 batches per index: the worker stops once it is past it, let the supervisor restart it; the indexes take turns of at most 10 batches; a batch that fails on the data is split down to the failing ids, which stay queued and are named by the doctor, see [One unreadable document](limitations.md#one-unreadable-document-does-not-stop-its-indexs-queue); the worker prints only the exception class and SQLSTATE |
| `fuzzphony:doctor [index] [--deep] [--fail-on=error\|warning] [--format=text\|prometheus]` | health check with fixes (a PostgreSQL built against musl, the `-alpine` images, is a warning: [Server build](benchmarks.md#use-a-glibc-postgresql-image-not--alpine)); exit code 1 on an error (`--fail-on=warning`, or the older `--strict`, also on a warning); `--format=prometheus` prints Prometheus text-exposition lines instead, see [Observability](observability.md#fuzzphonydoctor---formatprometheus) |
| `fuzzphony:search index 'query' [-w filter] [-k kind] [-f facet] [-l limit] [-p profile] [--exact] [--as-you-type] [--complete] [--threshold group.key=value] [--tenant=ID] [--user=name] [--log] [--explain [--analyze]]` | try queries, see score breakdowns, SQL and plans; `-f in_stock` counts the values of a filter ([facets](searching.md#facets), `--exact` counts every match), `--as-you-type` also matches the last word as a prefix, `--complete` only completes the last word ([search-as-you-type](searching.md#search-as-you-type)); `-k person -k order` limits a [multi-source index](searching.md#limiting-a-multi-source-search-to-some-kinds) to those kinds; `--tenant=42 --user=ada` searches as that actor ([multi-tenancy](multi-tenancy.md#integrations): a tenant-scoped index needs `--tenant`, otherwise the command prints why and exits with code 1; an empty `--tenant=` or `--user=` is refused, and the value is matched against the type of the tenant filter); `--threshold typo.mode=always` overrides a [threshold](ranking.md#thresholds) for the run (`typo.similarity=null` goes back to by word length) |
| `fuzzphony:analytics index [--top\|--zero\|--recent [--user=NAME\|--anonymous] [--status=ok\|denied\|rate_limited]] [--since=7d] [--limit=20] [--tenant=ID\|--all-tenants] [--format=table\|json]` | report on the [search log](analytics.md): the most searched texts (`--top`, the default) or the ones that found nothing (`--zero`), or with `--recent` the latest searches one per line, newest first, with who searched (personal data: see [Who searched what](analytics.md#who-searched-what)); `--user`, `--anonymous` and `--status` filter `--recent` only (`--user` and `--anonymous` exclude each other); `--since` takes hours, days or weeks (`12h`, `7d`, `4w`); a tenant-scoped index needs `--tenant` or `--all-tenants`; `--format=json` is for scripts. Only registered when `fuzzphony.search_log.enabled` is true |
| `fuzzphony:search-log:forget [--user=ID] [--ip=IP] [--query=TEXT] [--dry-run] [--format=json]` | erase the search log records of one person (every given filter must match, at least one is required); counts only in the output; see [Erasing one person](analytics.md#erasing-one-person-from-the-log). Only registered when the log is enabled |
| `fuzzphony:vocabulary:prune [index] [--word=WORD ...] [--format=json]` | remove the words no indexed document contains from the vocabulary of a fuzzy index (after an erasure); `--word` checks only those words (about 1 ms each); see [Erasure for plain indexes](limitations.md#erasure-for-plain-indexes) |
| `fuzzphony:search-log:purge [--dry-run]` | delete the search log rows older than `fuzzphony.search_log.retention_days` (`--dry-run` only counts them); for cron, see [Retention](analytics.md#retention). Only registered when the log is enabled |
| `fuzzphony:linkage:match / train / weights / dedupe profile ...` | (experimental) record linkage: look a record up, train the weights, list the versions, group duplicates; see [Record linkage](linkage.md). `train` takes `--sample`, `--random-pairs`, `--max-iterations`, `--seed` (the same data and seed give the same weights), `--min-rows` (refuse a profile or tenant with fewer rows), `--dry-run`, `--if-stale`, `--force`, `--tenant` and `--all-tenants`; `weights` lists the versions, `--version=N` shows that version's m/u table and `--activate=N` makes it the active one; `match` takes the probe as `--set=key=value` (`-s`, repeatable) or `--probe='{"name": "..."}'` (JSON), `--review=0.7` (the review threshold of this run), `--limit`, `--all`, `--match`, `--json`, `--log`, `--tenant`, `--user`; `dedupe` takes `--workers=N` (or `dedupe.workers` in the profile): the scoring phase in N child processes, the same output, stopped and failed after `dedupe.worker_timeout` seconds (default 6 hours, 0 = none), refused where `proc_open` is disabled ([large registers](linkage.md#operating-it)); `--resume`, `--restart`, `--dry-run`, `--batch`; `--score-part=i/N` is the internal option of the `--workers` child processes (do not set it yourself) |
| `fuzzphony:linkage:incremental profile [--tenant=ID] [--since=TIME [--force]] [--slice=SECONDS]` | (experimental, `dedupe.incremental: true`) bring the clusters up to date with the changed rows until nothing is left; `--since` replays from a point in time, `--force` also re-processes rows whose compared values did not change; see [keeping linkage fresh](linkage-freshness.md#incremental-clustering-between-batch-runs-experimental-opt-in) |
| `fuzzphony:linkage:why profile key [--tenant=ID] [--format=json]` | (experimental, incremental profiles) why a row is in its cluster: the membership steps with the deciding edge |
| `fuzzphony:linkage:golden profile key [--tenant=ID] [-f field]... [--override=FIELD] [--clear-override=FIELD] [--cluster=ID] [--format=json]` | (experimental, `dedupe.golden: true`) the golden record of a row's cluster with the provenance of each field; `--override=FIELD` makes this row's value win the field, `--clear-override=FIELD` removes that override (both audit-logged); `--cluster` looks up by cluster id; runs as system |
| `fuzzphony:linkage:places:check file [--format=json]` | (experimental) validates a place gazetteer file offline (rows, usable names, ambiguous names, orphan parents; a cycle or a malformed row fails); nothing touches the database, see [linkage](linkage.md#places-a-gazetteer-experimental-opt-in) |
| `fuzzphony:linkage:places:compare [a b] [--pair="A\|B"]... [--locale=hu]... [--path=DIR]... [--format=json]` | (experimental) how two place names compare (`exact`, `close`, `same_region`, `disagree`) without and with the place gazetteer, and the gazetteer id of each; offline, the defaults are the configured profiles' locales and `fuzzphony.linkage.gazetteer_paths` |
| `fuzzphony:linkage:golden:export profile [--format=csv\|jsonl] [--tenant=ID] [--cluster=ID] [-f field]...` | (experimental) streams the golden records of every cluster (keyset-paged) as CSV (one row per cluster and field) or JSON lines; runs as system |
| `fuzzphony:linkage:review profile [--tenant=ID] [--limit=20] [--after=cursor] [--format=json]` | (experimental) the open pairs of the last dedupe run, the most uncertain first |
| `fuzzphony:linkage:decide profile a b same\|different [--note=...] [--undo] [--tenant=ID]` | (experimental) a human decision, applied by the next dedupe run; logged as `system:fuzzphony:linkage:decide` |
| `fuzzphony:linkage:decide-where profile --decision=same\|different --probability=">=0.97" [--field=tax_id:equal] [--note=...] [--max=1000] [--tenant=ID] [--undo] [--apply] [--format=json]` | (experimental) decide all review pairs a probability bound selects in one go; a dry run unless `--apply`; `--undo` reverts every decision of that kind in the selection, also those made by hand ([bulk decisions](linkage.md#bulk-decisions)); logged as `system:fuzzphony:linkage:decide-where` |
| `fuzzphony:linkage:next-labels profile [--limit=10] [--tenant=ID] [--format=json]` | (experimental) the open pairs most worth a human label: uncertain, at most two per level pattern; see [active learning](linkage.md#active-learning-experimental-opt-in) |
| `fuzzphony:linkage:refit profile [--prior-weight=50] [--min-per-class=30] [--holdout=0.3] [--dry-run] [--tenant=ID] [--format=json]` | (experimental) fit a candidate model from the decisions, check it on held-out labels, store it inactive |
| `fuzzphony:linkage:advise profile [--target-precision=0.99] [--target-recall=0.95] [--min-per-class=30] [--tenant=ID] [--format=json]` | (experimental) recommend match and review thresholds from the decisions (Wilson interval); prints only |
| `fuzzphony:linkage:forget profile key... [--tenant=ID] [--reason=erasure\|objection] [--dry-run] [--undo] [--offboard [--yes]]` | (experimental) GDPR erasure of keys from linkage (`--offboard`: tenant offboarding); counts only, see [data protection](linkage-privacy.md) |
| `fuzzphony:linkage:subject profile key [--tenant=ID] [--format=json]` | (experimental) what linkage holds about a key (subject access) |
| `fuzzphony:linkage:purge [profile] [--dry-run]` | (experimental) delete linkage rows past `fuzzphony.linkage.retention` (the worker does it daily) |
| `fuzzphony:linkage:erased profile --export=file\|--import=file [--tenant=ID]` | (experimental) keep the erasure block list across backup restores |
| `fuzzphony:linkage:audit profile [--tenant=ID] [--verify] [--anchor\|--check-anchor=seq:hash]` | (experimental) verify the decision audit chain (`--verify`, the default), print or check its anchor |
| `fuzzphony:linkage:evaluate profile pairs.csv [--thresholds=0.5,0.9,0.99] [--what-if=match:0.97,review:0.7] [--errors=N] [--format=json] [--tenant=ID] [--user=name]` | (experimental, with the `linkage` key) precision, recall and F1 of a link profile on your own labelled pairs (`key_a,key_b,label[,tenant]`), a threshold sweep, the review band and what-if thresholds; scores each pair as a lookup would, as the actor of `--tenant`/`--user`; see [Evaluating on your own data](../tools/linkage/README.md#evaluating-on-your-own-data) |
| `fuzzphony:easyadmin [--apply] [--format=text\|json]` | (with [`easyadmin: true`](easyadmin.md)) list the EasyAdmin lists, their searched properties and their state; `--apply` creates, updates and fills the indexes that need it, refreshes the known words and removes the index of a deleted controller. With the option off, `--apply` removes all of them |
| `fuzzphony:wizard [table] [--name=x] [--id=a,b] [--language=english] [--format=yaml\|builder\|attributes] [--write=file] [--try] [--linkage]` | suggest, explain and export a definition |

`fuzzphony:search` is an operator tool: it runs no [guard](security.md#fuzzphonysearch-and-the-guards) (rate limit, authorization), with or without `--tenant` and `--user`; those only make it search as that actor (tenant scope, the log's user). Its searches are counted but **not written to the search log** unless you pass `--log` (a test search would otherwise look like that user searching and pollute the zero-result report).

`fuzzphony:schema` without `--apply` only prints the SQL, so you can review it first. An index with a `granted` field gets two more
indexes (`...__open_fz_<hash>`, `...__open_tsv_<hash>`, over its open fields; the trigram one only when a `granted` field is fuzzy, else it would copy `fz`; the hash follows their definition, so when the `granted` fields change the apply builds the new ones `CONCURRENTLY` and drops the old with `DROP INDEX CONCURRENTLY`, found by the end of the name at any length; a failed drop is a warning, run the apply again; `--dump-migration` leaves it out; the doctor reports an old one as stale until then); when the apply built or dropped one
of them on a table that was there, the command asks you to restart long-running workers (they look these up once per process). The index of the
[`contains`](configuration.md#contains-on-a-field) fields (`...__contains_fld_fz_<hash>`) is replaced in the same way and needs no restart. See
[Reindexing and orphan pruning](sync.md#reindexing-and-orphan-pruning) for what `--no-prune` and
`--prune-empty` are for.

`fuzzphony:schema --drop --apply` and `fuzzphony:reindex --prune-empty` are destructive (the former removes the sidecar table, its triggers, functions and queued rows; the latter can wipe every indexed document). Both explain what will happen and ask for confirmation (default **no**); `--force` skips the question and is required non-interactively (`--no-interaction`), otherwise they refuse with exit code 1.

Short options mean the same in every command that has them: `-b` batch, `-f` facet, `-i` index, `-k` kind, `-l` limit, `-p` rank profile,
`-t` time limit, `-w` where. `fuzzphony:wizard` has long names only (`--name`, `--id`, `--language`, `--format`, `--write`, `--try`, `--linkage`).

`fuzzphony:schema`, `fuzzphony:reindex` and `fuzzphony:doctor` with no index configured print "No search index is configured: nothing to do." and exit with code 0.


## One option vocabulary

The same word means the same thing on every command. The old spelling stays defined as an alias, so a script keeps working.

| Meaning | Use | Old spelling (alias) | Commands |
|---|---|---|---|
| Structured output | `--format=json` (default `text`) | `--json` | all `linkage:*` commands that print a result, `search-log:forget`, `vocabulary:prune` (on these two core commands `--json` prints a deprecation warning on stderr; removal in 2.0) |
| Leave the dry run | `--apply` | `--yes` | `linkage:decide-where` |
| Confirm a destructive change | `--yes` | `--force` (kept) | `reindex --prune-empty`, `schema --drop --apply` (both spellings work), `linkage:forget --offboard` |
| Override a safety check | `--force` | none | `linkage:train`, `linkage:weights --activate`, `linkage:incremental --since` |
| Offboard a tenant | `--offboard` | `--all` | `linkage:forget` |
| Also list candidates below review | `--include-review` (`-a`) | `--all` | `linkage:match` |
| Probability condition | `--probability` | `--p` | `linkage:decide-where` |

`--format` keeps its own values on `analytics` (table, json), `doctor` (text, prometheus), `wizard` and `linkage:golden:export`. `-p` of `search` is `--rank-profile`.

## The doctor

`fuzzphony:doctor` compares the database with the definitions and prints a fix for every problem. The exit code is non-zero on errors, so it belongs in CI. `--fail-on=warning` (alias `--strict`) makes a warning fail too, which catches a table the source reads that nothing watches (the `Watches` check below); the default is `--fail-on=error`. In a pipeline:

```
bin/console fuzzphony:doctor --fail-on=warning
```

```
 Index "products"
  ✔ PostgreSQL version       16.4
  ✔ Extension pg_trgm        installed
  ✔ Source                   custom query
  ✔ Filter price             price (integer)
  ✘ Sidecar columns          Schema drift, missing: f_in_stock.
  ✘ Index fuzzphony_products__fz   INVALID (an interrupted concurrent build)
  ! Sync queue               12840 items waiting, oldest 900s: the worker is not running or cannot drain (oldest open transaction: pid 4121, xid 8812, idle in transaction, open 3100s)
  ✔ Coverage                 999 812 of 1 000 000 documents indexed (100.0%, estimated)

 Fix for "Sidecar columns": bin/console fuzzphony:schema --apply
 Fix for "Sync queue": bin/console fuzzphony:worker   (or from cron: bin/console fuzzphony:worker --once)
```

It checks:

- server version, extensions, text configuration and helper functions (looked up in Fuzzphony's
  schema);
- that the source can be queried;
- id, field, filter, boost and recency column mapping and types, and the source key;
- **tables read but not watched** (the `Watches` check, for every `queue` or `trigger` index and every source of a multi-source index): the tables the source query
  reads are taken from PostgreSQL's own dependency catalog (the query is put into a temporary view, no row is read; views are followed down to their tables), and each one
  that no `watch` covers is a warning with a watch to adapt, or `sync: manual`. See [Watched tables](sync.md#watched-tables);
- sidecar column drift, and missing or INVALID indexes (for an index with a `granted` field also its open-class indexes: an error until
  `fuzzphony:schema --apply` has built them, the fix is the `CREATE INDEX CONCURRENTLY` statement);
- with DoctrineBundle, an application `schema_filter` that still lets Fuzzphony's tables through,
  so `migrations:diff` would drop them (a warning with the regex to merge; none once your filter
  hides them);
- missing or disabled triggers, including the `TRUNCATE` trigger, which an index set up with an
  older version lacks until `fuzzphony:schema --apply` runs again;
- partitioned watched tables: every partition carries the `TRUNCATE` trigger, enabled (one
  attached after the last apply does not), a warning at `trigger_level: statement`, where a write
  that targets a partition directly is not synced, and a warning for that trigger left on a table
  that should not have it (a detached partition, or any partition in `orm` / `manual` mode);
- with the search log enabled, its table (an error when it is missing: fixed by `fuzzphony:schema --apply`) and any rows older than `retention_days` (a warning: fixed by `fuzzphony:search-log:purge`; it never counts the table, and a role without `SELECT` on it gets a warning with the `GRANT`);
- `Values` (an index with a [`many`](configuration.md#several-values-per-document-many) field or filter): the values table exists, the child table can be read, how many documents have more values than the `limit` (a count, never an id or a value) and whether the values table holds the rows the child table implies; with a big child table (over a million rows) the counts wait for `--deep`;
- composite ids and watch keys (no database access, no values): the key columns; a warning when a key part is also a `granted` field (the part stays visible in every hit), when the unique key of the source table is not in the id's column order or is missing, and when several composite indexes watch one table (each queues its own keys: [the write cost](sync.md#the-write-cost-of-a-composite-key)); the per-index trigger line says that its own statement-level triggers are used instead of the shared log;
- the key parts of a composite id (counts only, never a value): a warning for a `char(n)` part (its padding is dropped in the key) and a `citext` part
  (`ABC` and `abc` are one row but two keys: normalise it with `lower(...)` in a query source), how many source rows have a NULL key part (they are no
  documents) and the length of the longest encoded key (an error over 2000 bytes: an index entry holds about 2.7 KB); without `--deep` these read a sample
  of 100 000 rows; a watch hint for an unwatched joined table selects every key part;
- the database privileges of the roles in use (search, worker, and the admin when it is a user of its own): an error naming what is missing and the `--dump-grants` command that prints the fix, see [Database roles](roles.md#the-doctor-checks-the-privileges);
- queue backlog and age, a pending full-rebuild job a `TRUNCATE` queued, and whether the worker's
  rebuild of it keeps failing (the last error, how often, when);
- a full reindex that did not finish (its rebuild table, change log or change log trigger is left
  over, so every change keeps being logged; fixed by resuming it with `--from` or by a full
  `fuzzphony:reindex`; an error when the trigger is left without its log, which fails every write
  to the index), or one that is running;
- the vocabulary of a fuzzy index ("did you mean"): an error when its table is missing, a warning while it is empty (fixed by `fuzzphony:reindex --vocabulary`); with `--deep` it counts the words no indexed document contains any more (a warning: fixed by `fuzzphony:vocabulary:prune`); schedule `fuzzphony:reindex --vocabulary` (see [Did you mean](searching.md#did-you-mean));
- coverage (estimated, or exact with `--deep`);
- orphaned documents (with `--deep`; fixed by `fuzzphony:reindex`);
- risky thresholds;
- the shared objects' version row (`*` in `fuzzphony_meta`): a warning when it is missing, an error
  when its layout is older or newer than this library's, or when the schema or extension schema
  changed since the last apply;
- the schema version: which layout and definition the index was last applied with (an error when
  the definition changed since, or the layout is older or newer than this library's) and whether
  the documents were built from the current definition (a warning until a full
  `fuzzphony:reindex` records it). The role running the doctor needs `SELECT` on `fuzzphony_meta`;
  without it this check is a warning with the `GRANT` to run.

## The configuration wizard

`fuzzphony:wizard [table]` (or the demo's web wizard) reads the table's structure and planner
statistics and suggests a complete definition, explaining every decision:

```
 Column         Role                                Why
 name           field A, fuzzy                      looks like the title: most important, typo tolerant
 description    field D                             long text: searchable, but weighted lowest
 status         filter                              only ~4 distinct values: better as a filter
 password_hash  skip                                looks sensitive; never indexed automatically
 brand_id       join brand.name -> field brand      related label is searchable; changes in that table are watched
 popularity     boost                               popularity-like number: used by the "popular" ranking profile
 published_at   recency                             newest first in the "popular" ranking profile
```

Output it as YAML, builder code or attributes (`--format`; attributes cannot hold joined sources, extra watches, ranking profiles or thresholds, so the command shows YAML instead then), write it to a file (`--write`), or
`--try` it on the spot: schema, reindex, doctor and interactive searches.

A composite primary key is found by itself (`order_id`, `line_no` become `id: [order_id, line_no]` with a type per part); for a unique key that is not the primary key, name the columns with `--id=tenant,sku`. Joins are not suggested for a composite id; the exports keep the composite `id`, `id_type` and watch `key` (attributes cannot hold a composite id, so YAML is shown).

Boost weights are scaled from the column's statistics, so the most popular document gets a bonus
comparable to a good text match. Tables that were never analysed are sampled instead.

**Record linkage (optional, experimental).** The wizard asks "Set up record linkage for this index?"; the answer is no unless you say yes (`--linkage` says yes without asking; `--no-interaction` without it skips the question, so scripts print what they always printed). With yes it proposes comparators from the fields it finds (names, birth date, place, identifiers; you confirm each in one line) and one blocking pass on the best key, and prints a `fuzzphony.linkage.profiles` entry already loaded through the real profile loader and validator; a problem is reported in plain words and nothing is printed. Rules, the pepper and the retention are not asked: they are commented hints at the end of the YAML and change nothing until you uncomment them. The profile is printed as YAML only: `--write` never writes it, and with `--format=builder` or `--format=attributes` the YAML follows the PHP output. Add it to your configuration by hand. See [record linkage](linkage.md).

The wizard never edits your configuration files. `--try` creates a throw-away index; the exported definition is code you own ([ADR 0007](adr/0007-wizard-suggests-never-applies.md)).
