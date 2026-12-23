# Upgrading

1.0 is the baseline: install with `bin/console fuzzphony:schema --apply`, then `bin/console fuzzphony:reindex`, and check with
`bin/console fuzzphony:doctor`. The [CHANGELOG](CHANGELOG.md) lists the changes per release. Restart long-running processes (workers,
RoadRunner, FrankenPHP) after an apply: the engine looks some catalog facts up once per process.

## 1.2.8

Nothing to do for most applications. Clear the Symfony cache when you deploy, as always. Three cases need a step:

- **Two applications on one database, each with its own `fuzzphony.schema`, watch the same table:** run `bin/console fuzzphony:schema --apply` and then
  `bin/console fuzzphony:reindex` in both. The index of the one that was set up first has missed changes.
- **`PrometheusMetricsCollector`:** the buckets of the histograms that end in `_ms` are new. A storage that outlives the process (Redis, APCu) keeps the old
  ones: wipe it once (`$registry->wipeStorage()`), and adapt alerts or panels that name a bucket (`le`).
- **EasyAdmin:** if your deployment does not run Composer's scripts, run `bin/console assets:install` once, for the script that highlights corrected words.

## 1.2.7

Nothing to do, except when an index with `sync: trigger` watches the same table more than once (two entries of `watch` with one table): run
`bin/console fuzzphony:schema --apply` and `bin/console fuzzphony:reindex`, because only the last of those watches was followed until now.

Clear the Symfony cache when you deploy, as always (`cache:clear`): Doctrine keeps the SQL of the API Platform filter's ordering in it.

The [EasyAdmin integration](docs/easyadmin.md) and the field option `contains` are off until you switch them on.

## 1.2.6

Run `bin/console fuzzphony:schema --apply` and restart long-running workers: the refresh, trigger and drain functions are replaced. No reindex, no new privilege, no
change of tables or indexes. The doctor does not report the old functions, so do not skip this step. An index whose documents went stale through one of the fixed cases
(see the [CHANGELOG](CHANGELOG.md)) is repaired by the next change of the document or by `bin/console fuzzphony:reindex`.

## 1.1.8

Run `bin/console fuzzphony:schema --apply` (and restart long-running workers): an index with a `granted` field gets a plain GIN over each field's `t_` column and a trigram
GIN over each typo-tolerant field's `z_` column (built with `CREATE INDEX CONCURRENTLY`, extra disk: see [benchmarks](docs/benchmarks.md#a-restricted-viewer-whose-hidden-fields-are-full-of-the-words-searched)),
and the watch trigger function is replaced. Until the indexes are built and valid the viewers who hold some granted fields keep their old statements (same results, slower). An
index without a `granted` field is unchanged. Results, scores and totals do not change.

Record linkage is experimental, so these are clean breaks (no aliases); nothing in the core search API breaks.

- **Renamed types.** `Fuzzphony\RecordLinkage\Scoring\Thresholds` -> `Fuzzphony\RecordLinkage\Scoring\MatchThresholds`, `Fuzzphony\RecordLinkage\Review\Decision` -> `Fuzzphony\RecordLinkage\Review\ReviewDecision` (they shared a short name with the core `Ranking\Thresholds` and `Wizard\Decision`, which are unchanged). Change the `use` lines and the type hints; the enum's string values and everything stored are unchanged.
- **Options objects.** `$query->decideWhere($criteria, $decision, $note, $max, $apply, $undo)` is now `decideWhere($criteria, $decision, $note, new BulkOptions(max: 1000, apply: true, undo: false))`; `$query->forget($key, $reason, $dryRun)` is now `forget($key, $reason, new ErasureOptions(dryRun: true))`.
- **The pepper is required.** `fuzzphony.linkage.pepper` no longer defaults to the kernel secret; the container refuses to build with `linkage:` configured and no pepper. An install that ran on the old default must keep its erasure digests valid: set the pepper to the **current value of `APP_SECRET`** (`pepper: '%kernel.secret%'`, or a new environment variable holding that same value) and leave it unchanged; only then rotate `APP_SECRET` if you must. A new install: any secret outside the database (`pepper: '%env(FUZZPHONY_LINKAGE_PEPPER)%'`), never changed afterwards. See [the pepper](docs/linkage-privacy.md#the-pepper).
- Additive in the core: `Fuzzphony::logSearch(..., options: new LogOptions(rescued: true))` and `SearchAnalytics::forget(..., options: new ForgetOptions(dryRun: true))`; the loose parameters keep working.

Console options now share one vocabulary (table in [docs/commands.md](docs/commands.md#one-option-vocabulary)). Nothing breaks: every
old spelling is still defined.

| Old | New |
|---|---|
| `--json` | `--format=json` (on `search-log:forget` and `vocabulary:prune` the old one prints a deprecation warning, removed in 2.0) |
| `linkage:decide-where --yes` | `--apply` |
| `linkage:forget --all` | `--offboard` (`--yes` still confirms it) |
| `linkage:match --all` | `--include-review` (`-a` unchanged) |
| `linkage:decide-where --p` | `--probability` |
| `reindex --force`, `schema --force` | `--yes` also accepted (same effect); `--force` stays |

## 1.1.5

All advisory locks of Fuzzphony (rebuild, schema apply, vocabulary, linkage) now use `hashtextextended(key, 0)` (64-bit) instead of `hashtext`, and the keys of the
linkage locks include the schema. During a rolling upgrade an old and a new worker (or an old `fuzzphony:reindex` and a new one) do **not** exclude each other:
stop the old workers before starting the new ones, or do not start a rebuild or a dedupe run while both versions are running. Nothing to migrate afterwards.

A failed or crashed dedupe run is no longer resumable after a `forget` of the same tenant: `forget` aborts it (the run-time tables hold the erased key in clear text) and the next `fuzzphony:linkage:dedupe` starts a fresh run. The incremental membership log is now purged after `retention.membership_days` (default **365**; set it to `null` to keep the steps as before). `SubjectReport` has three new properties (`overrides`, `membership`, `ledger`) after `audit`.
The `Engine` interface has three new methods (`pruneVocabulary()`, `staleVocabularyWords()`, `forgetSearchLog()`): a custom engine must implement them (throw `LogicException` if it has no vocabulary or search log). The doctor's "Sync" line for `manual` and `orm` indexes has a longer message.

A search by a viewer without a `granted` field's grant that uses a filter over the same column (`where`, `whereIn`, `facets`) is now refused with `AccessDenied`.

A date filter before year 1 or after 9999 is an `InvalidQuery` now (it was passed to the database). `fuzzphony:reindex --from=ID` is refused when the leftover rebuild is empty or ends before that id: use the id the message names, or start over without `--from`. `Engine::beginRebuild()` and `purgeSearchLog()` take one more optional parameter (a custom `Engine` implementation must accept it). If you rotate `APP_SECRET` while record linkage runs on the default pepper, pin `fuzzphony.linkage.pepper` first ([the pepper](docs/linkage-privacy.md#the-pepper)).

## 1.1.4

Record linkage (experimental): the default `thresholds.match` is now **0.99** (was 0.95); `review` stays 0.50. A profile that sets `match` explicitly is unchanged.
Without it, a dedupe run merges fewer pairs automatically and the review queue holds more pairs (the pairs between 0.95 and 0.99), lookups and
`fuzzphony:linkage:match` report `review` instead of `match` for them, and the clusters of an existing profile change at the next batch dedupe run. To keep the old
behaviour set `thresholds: { match: 0.95 }` (or `--match=0.95` for one run, `LinkProfile::thresholds(0.95)` in PHP). The numbers are in
[docs/linkage-accuracy.md](docs/linkage-accuracy.md#does-the-099-match-threshold-fit-threshold-study).

## 1.1.3

The golden record (`dedupe.golden`) is new, experimental and opt-in; a profile without it is unchanged. If you turn it on, run `bin/console fuzzphony:schema --apply` (one table, the manual
overrides) and, with separate database roles, apply `fuzzphony:schema --dump-grants` again for the search role (reads the overrides) and the worker role (writes them); see
[docs/linkage.md](docs/linkage.md#golden-record-experimental-opt-in). The reserved table name `__golden_override` is now a real table.

Incremental linkage (`dedupe.incremental`) is new, experimental and opt-in; a profile without it is unchanged. If you turn it on, run `bin/console fuzzphony:schema --apply`
(four tables and one btree on the sidecar's `indexed_at`) and one batch dedupe run, which gives the profile its ledger; see
[docs/linkage-freshness.md](docs/linkage-freshness.md#incremental-clustering-between-batch-runs-experimental-opt-in). With separate database roles, apply
`fuzzphony:schema --dump-grants --role=worker` again (the worker's `decide` and `forget` touch the ledger).

## 1.1.2

Interactive `fuzzphony:wizard` runs now ask one extra question ("Set up record linkage for this index?", default no). A script that pipes
answers into the wizard must add an answer or use `--no-interaction`; the `--no-interaction` output is unchanged.

## 1.1.0

Record linkage is new, experimental and opt-in: nothing happens unless you configure `linkage:` (a container without it is byte-identical).
If you use it, run `bin/console fuzzphony:schema --apply`, train with `fuzzphony:linkage:train`, and set `fuzzphony.linkage.pepper` (a secret kept
outside the database) before you erase keys; see [docs/linkage.md](docs/linkage.md).

Composite ids and watch keys are additive: nothing to do for an existing index (single-id indexes generate the same SQL as before). `fuzzphony:schema`,
`reindex` and `doctor` with no index configured now exit with code 0 (they threw before).

- An application role that writes tables watched by a `trigger_level: row` queue index (or a composite-keyed queue index) needs
  `SELECT (index_name, doc_id)` on `fuzzphony_queue`: run `bin/console fuzzphony:schema --dump-grants --role=search --to=<role>` again and apply it.
- `ManyValues::$key` and `$id` are typed `string|list<string>` now (a list for an index with a composite id). Code that reads them as `string`
  (a custom exporter, a static-analysis-typed reader) should use `keyColumns()` / `idColumns()`, which always return a list.
