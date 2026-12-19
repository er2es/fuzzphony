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

## 1.1.1 to 1.1.8 (done)

- **1.1.1:** a bug-fix release (scoring rules in dedupe and evaluate, the queue trigger grant note, `refresh()` id validation, `Linker::activeWeights()`, demo fixes).
- **1.1.2:** a code-health release (record linkage, demo, wizard, tests): the linkage recipe ([ERP duplicates](recipes/record-linkage.md)) with tested code, the wizard's opt-in linkage question, a refactored lookup, dedupe and scoring pipeline, demo pages for the
  linkage views and a tenant sample, order-independent tests. No change to search.
- **1.1.3:** the experimental record linkage grows: a 1-million-row scale benchmark with numbers in the docs, the `dedupe.block_cap` study, parallel scoring (`--workers`),
  incremental clustering and the golden record (both opt-in), Deptrac layer rules in CI, and a demo with opt-in linkage (`DEMO_LINKAGE`), 200,000 linkage rows and a Processing page.
- **1.1.4:** fixes for the block-field index and the stale-index drop, `dedupe.worker_timeout`, a friendly `proc_open` error, and a public-data accuracy benchmark runner (`tools/linkage/real`) with a threshold study and a 1-million-row NC Voters row ([accuracy](linkage-accuracy.md)).
- **1.1.5:** an enterprise hardening release: parallel-safe tests, a BC check of the public API (required in CI), erasure and retention gaps closed, locks and error handling, a live demo start page ([CHANGELOG](../CHANGELOG.md)).
- **1.1.6:** active learning and a tuning advisor, the golden record export, demo bulk decisions ([CHANGELOG](../CHANGELOG.md)).
- **1.1.7:** the CJK analyzer (Japanese, Chinese, Korean; experimental, opt-in), a place gazetteer, active-learning and golden-record screens in the demo, a start-page timer fix ([CHANGELOG](../CHANGELOG.md)).
- **1.1.8:** the backward-compatibility preparation of record linkage (renamed types, options objects, a required pepper, one console option vocabulary, frozen linkage defaults in the BC baseline), a fix for restricted viewers on big tables, linkage demo changes ([CHANGELOG](../CHANGELOG.md), [UPGRADE](../UPGRADE.md#118)).
  Next: **1.1.9**.

## Release plan (planned, subject to change)

| Release | Content |
|---|---|
| **1.1.6** | Active learning and a tuning advisor for record linkage, a study of the candidate cap for slow incremental events, the rest of the golden record (export, lookup by cluster id, clearing an override, `most_recent` by a filter). |
| **1.1.7** | A place gazetteer; the CJK analyzer (opt-in, experimental, Japanese, Chinese and Korean) is in. |
| **1.1.8** | Done: preparing the backward-compatibility promise of record linkage (the public API list, the baseline covering it, frozen defaults), a bug review. |
| **1.1.9** | The OpenSSF Scorecard items and bug fixes. |
| **1.2.0** | The demo without page reloads (Turbo Drive on every page), clearer Places and Live changes pages, and bug fixes found in a review of 1.1.9. No new library feature. |
| **1.2.2** | Done: the demo's content-security policy without `'unsafe-inline'` (a per-request nonce for the importmap and the theme script; bar widths set by a Stimulus controller), a hardened demo (configurable rate limits, a Trivy scan, an SBOM on the release). |
| **1.3.0** | Japanese search quality: a measurement of the CJK analyzer on a real Japanese corpus (bigram against a segmenter) and an optional, pluggable word segmenter (Sudachi or MeCab style), off by default; the findings of the native-speaker reviews (the review kits are ready, no reviewer has been found yet); from the 1.2.1 review: an index for browse with boost and recency, dedupe memory and SQL clustering, one scan for facets, `@deprecated` markers, `logSearch` options precedence, smaller `SearchSqlBuilder` and bundle-extension functions. Record linkage **stays experimental and opt-in**: it is not under the backward-compatibility promise yet, and the real-data measurement it waits for is not scheduled. |
| **2.0** | A candidate only: splitting the package into several (a monorepo). Not part of the 1.x line. |

### 1.1.8: the backward-compatibility work that was deliberately deferred (done)

Found in the public-API review; each item changed a name or an option and was done in 1.1.8. Record linkage did not enter the promise in 1.2.0 as first planned: it stays experimental (see the 1.3.0 row):

- **Console options, one vocabulary (done in 1.1.8, see [commands](commands.md#one-option-vocabulary)).** `--format` against `--json` (one of them everywhere a command prints structured output), `--force` against `--yes` (what confirms a destructive change), `--all` (its meaning differs between commands), `--p` of `linkage:decide-where` (a descriptive name); the old spelling keeps working for a release.
- **An explicit pepper (done in 1.1.8).** The bundle's default pepper is the kernel secret, so rotating `APP_SECRET` changes it (see [the pepper](linkage-privacy.md#the-pepper)): make `fuzzphony.linkage.pepper` required (or default to an error) when linkage is configured, and document the migration.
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
5. **A place gazetteer** (aliases, historical names, districts): done in 1.1.7 as an opt-in (CSV files you bring); canonical-id blocking and importers (GeoNames) are later.
6. **A simulator and a review screen.** The public-data runner is done (1.1.4); more metrics, a review screen (Symfony UX),
   and a what-if threshold simulator (parallel scoring is done).
7. **The CJK analyzer: done in 1.1.7** (`analyzer: cjk` / `cjk_zh` per field, bigram tokens, NFKC, kana and traditional-to-simplified fold, jamo typo path for Korean, opt-in, experimental; a fold option for
   linkage comparators). Left: a review by native speakers of all three languages; a real word segmenter is on the "After 1.0" list.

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

Planned as separate packages, each with its own repository (not part of this one):

- A Laravel Scout driver over the same PostgreSQL engine.

And next to the demo: a Prometheus and Grafana stack, so the Prometheus collector and the dashboard are shown working end to end.

## Mutation testing

Infection runs in CI on the changed lines of pull requests; the full run over `src/` is done locally once per release ([CONTRIBUTING](../CONTRIBUTING.md#mutation-testing)). The last full run (1.1.2, 2026-12-01, 23,649 mutants: 20,493 killed, 1,767 escaped) scored 92%
covered-code MSI, which is the README badge (edited by hand); earlier runs were higher on a much smaller set (97% on 0.12.0, 2026-11-12, about 12,600 mutants), before the linkage code was added. The mutants that still escape in the files worked on are
equivalent (a cast that changes nothing, a key never read). About 2,000 mutants are skipped because their covering tests exceed the
30 s `timeout` (the reindex, rebuild and candidate-selection paths); they are not in the score.
