# Roadmap

What is done and what may come next; no dates are promised. Back to the [README](../README.md). Per-release detail: [CHANGELOG](../CHANGELOG.md); upgrade steps: [UPGRADE.md](../UPGRADE.md).

## Done

- **0.1 to 0.3:** the PostgreSQL engine, attributes / YAML / builder, the query language, ranking profiles, queue / trigger / ORM sync, the doctor, the
  console commands, the wizard, per-word typo tolerance, empty-result relaxation, multi-tenancy.
- **0.4 to 0.6:** one exception hierarchy and a public API, a dedicated schema, Doctrine Migrations integration, zero-downtime reindex
  ([ADR 0008](adr/0008-shadow-rebuild-with-a-change-log.md)), exact field scoping, partition-aware sync, metrics (logging and Prometheus adapters,
  a sample [Grafana dashboard](grafana/)).
- **0.7 to 0.8:** typo tolerance proportional to the word's length, synonyms, "did you mean", `complete()`, facets, federated search.
- **0.9:** identity (`Actor`), the opt-in search log and analytics, the guards (rate limit, index and field authorization), then performance,
  strict definition validation and the docs: the "Migrating from `LIKE`" guide, recipes, [screenshots](screenshots.md), [known limitations](limitations.md).
- **0.10, the breaking release:** security by default (a search without an actor is made as the current user; `->asSystem()` is explicit), `Hit::$kind` and
  typed ids, a smaller public API ([list](architecture.md#public-api)), cleaned-up names, grouped thresholds, a mandatory `schema --apply`.
- **0.11 to 0.12:** several indexes per entity (`#[AsIndexDefinition]`), multi-source indexes, `many: { rank: best }`, `same_row_as`, a smaller sidecar,
  `DefinitionProvider`, tested doc samples, review fixes, typo hits ranked by the likeliest word, a code prefix rescue, a shorter and tidier code base, a `kinds()` filter and a repeatable `#[Searchable]`, a schema apply that is safe under load and in parallel, and no code for installs of earlier releases (0.12.9).
- **1.0:** the stable API and the backward-compatibility promise ([policy](../CONTRIBUTING.md#backward-compatibility)); PostgreSQL only; the documentation stays on GitHub
- **1.0.1 to 1.0.2:** a demo patch (filters as removable tokens, every page's state in the address) and a performance patch for the facets of a typo-tolerant
  search whose words need different similarities (identical results), with demo fixes. The documentation: the [index](README.md), the "[Migrating from `LIKE`](migrating-from-like.md)" guide and recipes ([admin panel](recipes/admin-panel.md), [shop](recipes/shop.md), [multi-tenant SaaS](recipes/multi-tenant-saas.md)) with tested code, and a link check in CI.

## 1.1.0 (done)

- **Composite ids and watch keys:** a table identified by several columns needs no surrogate id.
- **Record linkage (experimental):** an opt-in part that finds out whether two rows describe the same person or company: a lookup, batch deduplication into clusters, a review queue with decisions and an audit log, weights
  trained on your data (retrained automatically), per-field explanations in bits, locale packs for Hungarian and English,
  erasure and retention tools, and `fuzzphony:linkage:evaluate` for precision and recall on your labelled pairs.
  Public and documented, but without the backward-compatibility promise until a later release declares it stable
  ([what is covered](../CONTRIBUTING.md#backward-compatibility)); expect changes in minor releases.

## 1.1.1 to 1.1.4 (done)

- **1.1.1:** a bug-fix release (scoring rules in dedupe and evaluate, the queue trigger grant note, `refresh()` id validation, `Linker::activeWeights()`, demo fixes).
- **1.1.2:** a code-health release (record linkage, demo, wizard, tests): the linkage recipe ([ERP duplicates](recipes/record-linkage.md)) with tested code, the wizard's opt-in linkage question, a refactored lookup, dedupe and scoring pipeline, demo pages for the
  linkage views and a tenant sample, order-independent tests. No change to search.
- **1.1.3:** the experimental record linkage grows: a 1-million-row scale benchmark with numbers in the docs, the `dedupe.block_cap` study, parallel scoring (`--workers`),
  incremental clustering and the golden record (both opt-in), Deptrac layer rules in CI, and a demo with opt-in linkage (`DEMO_LINKAGE`), 200,000 linkage rows and a Processing page.
- **1.1.4:** fixes for the block-field index and the stale-index drop, `dedupe.worker_timeout`, a friendly `proc_open` error, and a public-data accuracy benchmark runner (`tools/linkage/real`) with a threshold study and a 1-million-row NC Voters row ([accuracy](linkage-accuracy.md)).
  Next: **1.1.5**, an enterprise refactor.

## Release plan (planned, subject to change)

| Release | Content |
|---|---|
| **1.1.5** | An enterprise refactor: test isolation (a schema or database per test) and parallel runs (ParaTest), an automatic backward-compatibility check of the public API in every pull request, maybe an intermediate SQL representation, a broad review of the whole code base. |
| **1.1.6** | Active learning and a tuning advisor for record linkage, a study of the candidate cap for slow incremental events, the rest of the golden record (export, lookup by cluster id, clearing an override, `most_recent` by a filter). |
| **1.1.7** | A place gazetteer and the CJK analyzer (spec first, opt-in). |
| **1.1.8** | A bug review, preparing the backward-compatibility promise of record linkage (the public API list, the baseline covering it, frozen defaults), other enterprise items. |
| **1.1.9** | Bug fixes and performance. |
| **1.2.0** | An enterprise release in which **record linkage is under the backward-compatibility promise** and no longer experimental. |
| **2.0** | A candidate only: splitting the package into several (a monorepo). Not part of the 1.x line. |

### 1.1.8: the backward-compatibility work that was deliberately deferred

Found in the public-API review; each item changes a name or an option, so it waits for the 1.1.8 round (before record linkage enters the promise in 1.2.0), not for a patch:

- **Type and name collisions.** `Fuzzphony\Core\Ranking\Thresholds` and `Fuzzphony\RecordLinkage\Scoring\Thresholds`, and `Fuzzphony\Core\Wizard\Decision` and `Fuzzphony\RecordLinkage\Review\Decision`, share a short name: rename one of each pair (or move it) with a deprecated alias.
- **Console options, one vocabulary.** `--format` against `--json` (one of them everywhere a command prints structured output), `--force` against `--yes` (what confirms a destructive change), `--all` (its meaning differs between commands), `--p` of `linkage:decide-where` (a descriptive name); the old spelling keeps working for a release.
- **An explicit pepper before 1.2.0.** The bundle's default pepper is the kernel secret, so rotating `APP_SECRET` changes it (see [the pepper](linkage-privacy.md#the-pepper)): make `fuzzphony.linkage.pepper` required (or default to an error) when linkage is configured, and document the migration.
- **Named arguments.** Which optional parameters of `logSearch()`, `complete()`, `decideWhere()` and `forget()` are by-name only (enforced, not only documented).

## Planned for 1.1.x and later (the details)

New record-linkage features, in this order. Linkage stays **opt-in and experimental**: nothing is built unless `linkage:` is configured, and none of it is in the backward-compatibility promise yet.

1. **Scale hardening first.** A 1-million-row scale benchmark (`tools/linkage/scale-bench.php`, a dev tool), then act on what it shows: block-size caps and rarest-token blocking, a check that the trigger's
   `AFTER UPDATE OF` column list is as narrow as it can be, an `EXPLAIN` check of the dedupe candidate query, and the cost of the doctor's drift detection.
2. **Ergonomics and hardening.** `fuzzphony:linkage:explain` (why two given rows do or do not match), an opt-in shared weights fallback for tenants too
   small to train, row-level security for the worker role, a re-keying tool for the erasure pepper, an address comparator, a numeric-closeness comparator,
   more locale packs (German, Polish, Romanian, Slovak) and a phonetic key if measurements ask for one.
3. **A golden record, further.** Incremental clustering (`dedupe.incremental`, [how it works](linkage-freshness.md#incremental-clustering-between-batch-runs-experimental-opt-in)) and the
   golden record per cluster (`dedupe.golden`, computed on read, respects field visibility, [how it works](linkage.md#golden-record-experimental-opt-in)) are available as experimental opt-ins;
   a bulk export and golden-value search are next. A name-change graph in the clustering and company rename and relocation handling without identifiers.
4. **Active learning and a tuning advisor.** The review queue learns from the decisions made in it; a blocking advisor (`fuzzphony:linkage:tune`).
5. **A place gazetteer** (aliases, historical names, districts).
6. **A simulator and a review screen.** The public-data runner is done (1.1.4); more metrics, a review screen (Symfony UX),
   and a what-if threshold simulator (parallel scoring is done).
7. **A CJK analyzer (Japanese, Chinese, Korean), opt-in, for the whole search and for linkage.** Plan only, the spec comes first: an `analyzer: cjk`
   per field (NFKC normalization, kana folding, unigram and bigram tokens built in SQL, the same split on the query side), and the same text handling in
   the comparators. What works today is in [languages](languages.md); a bigram match is noisy (`京都` also matches `東京都`), a real word segmenter is on
   the "After 1.0" list.

## After 1.0

Ideas for the library, none decided:

- Source `watch` keys that are an expression (several columns and composite ids are in).
- The shared append-only change log for composite watch keys too: the write would append the changed rows' keys instead of queueing documents,
  so writers of the same document no longer wait on the queue's key (see [the write cost](sync.md#the-write-cost-of-a-composite-key)).
- A text search configuration per field (stemming in more than one language in one index).
- A value boundary in a `many` field's vector, so a phrase cannot match across two values (it changes ranking and the index: needs a differential proof; `manyMatch('single')` covers it today).
- Hybrid (lexical and semantic) search with pgvector.
- A word segmenter for Japanese (TinySegmenter, MeCab or Sudachi) through a precomputed column, and a `ja` locale pack for record linkage (family name first,
  readings, honorifics).

Known, not fixed: a per-source rebuild (`fuzzphony:reindex --source`) that writes in place reads rows and writes them back without a swap, so a change made to those rows meanwhile can be overwritten by the older read until the worker refreshes the row again; run per-source rebuilds when the source is quiet.

Planned as separate packages, each with its own repository (not part of this one):

- A Laravel Scout driver over the same PostgreSQL engine.

And next to the demo: a Prometheus and Grafana stack, so the Prometheus collector and the dashboard are shown working end to end.

## Mutation testing

Infection runs in CI on the changed lines of pull requests; the full run over `src/` is done locally once per release ([CONTRIBUTING](../CONTRIBUTING.md#mutation-testing)). It scores 96 to 97%
covered-code MSI (the README badge, edited by hand). The mutants that still escape in the files worked on are
equivalent (a cast that changes nothing, a key never read). About 2,000 mutants are skipped because their covering tests exceed the
30 s `timeout` (the reindex, rebuild and candidate-selection paths); they are not in the score.
