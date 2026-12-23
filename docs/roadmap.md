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

## 1.1.9 to 1.2.8 (done)

- **1.1.9 and 1.2.0:** place gazetteer screens and a demo without page reloads, the OpenSSF Scorecard items.
- **1.2.1 to 1.2.2:** fixes from a security, performance and operations review; a hardened demo (a strict content-security policy, rate limits, a Trivy scan, an SBOM on the release).
- **1.2.3 to 1.2.4:** tests only (line coverage 99.96 %, fewer escaped mutants).
- **1.2.5:** PHP 8.6 and Symfony 8.2 in CI and in the demo.
- **1.2.6:** changes that concurrent transactions or a `pg_dump` restore could hide from the index; record-linkage fixes ([CHANGELOG](../CHANGELOG.md)).
- **1.2.7:** [EasyAdmin](easyadmin.md): the search box of the admin lists, answered by an index, with one line of configuration.
- **1.2.8:** fixes for it, and corrected words are highlighted in the list; two applications on one database can watch the same tables.

## Next (planned, subject to change)

| Release | Content |
|---|---|
| **1.3.0** | **Japanese search quality:** a measurement of the CJK analyzer on a real Japanese corpus (bigram against a segmenter) and an optional, pluggable word segmenter (Sudachi or MeCab style), off by default; reviews by native speakers (the [review kits](review-kits) are ready, no reviewer has been found yet). |
| later | From the 1.2.1 review: an index for browse with boost and recency, one scan for facets, `@deprecated` markers, `logSearch` options precedence, smaller `SearchSqlBuilder` and bundle-extension functions. |
| **2.0** | A candidate only: splitting the package into several (a monorepo). Not part of the 1.x line. |

## Record linkage: what may come

[Record linkage](linkage.md) stays **opt-in and experimental**: nothing is built unless `linkage:` is configured, and it is not in the backward-compatibility
promise yet. These are plans in no fixed order and without a release; what people ask for comes first.

**Better matches**

- An address comparator (street, house number, postal code) and a numeric-closeness comparator (amounts, years).
- More locale packs: German, Polish, Romanian, Slovak, and a Japanese one (family name first, readings, honorifics); a phonetic key if measurements ask for one.
- Name changes (marriage, a renamed company) followed in the clustering, and companies that moved or were renamed without an identifier.
- Places: blocking by the canonical place id, and importers (GeoNames) for the [gazetteer](linkage.md).

**Easier to use**

- A review screen for the queue of uncertain pairs: Symfony UX, or pages in EasyAdmin.
- A what-if simulator: how many pairs a threshold would link, send to review or drop, before it is changed.
- Search by golden value: find the cluster by the value its golden record shows.
- A shared weights fallback (opt-in) for tenants too small to train their own.

**Operations and privacy**

- Row-level security for the worker role, and a re-keying tool for the erasure pepper.
- Dedupe with less memory, with the clustering done in SQL.

**Before it can be declared stable:** a measurement on real, consented data, and feedback from installations that use it.

## After 1.0

Ideas for the library, none decided:

- Source `watch` keys that are an expression (several columns and composite ids are in).
- The shared append-only change log for composite watch keys too: the write would append the changed rows' keys instead of queueing documents,
  so writers of the same document no longer wait on the queue's key (see [the write cost](sync.md#the-write-cost-of-a-composite-key)).
- A text search configuration per field (stemming in more than one language in one index).
- A value boundary in a `many` field's vector, so a phrase cannot match across two values (it changes ranking and the index: needs a differential proof; `manyMatch('single')` covers it today).
- Hybrid (lexical and semantic) search with pgvector.

And next to the demo: a Prometheus and Grafana stack, so the Prometheus collector and the dashboard are shown working end to end.

## Mutation testing

Infection runs in CI on the changed lines of pull requests; the full run over `src/` is done locally once per release ([CONTRIBUTING](../CONTRIBUTING.md#mutation-testing)). The last full run (1.1.2, 2026-12-01, 23,649 mutants: 20,493 killed, 1,767 escaped) scored 92%
covered-code MSI, which is the README badge (edited by hand); earlier runs were higher on a much smaller set (97% on 0.12.0, 2026-11-12, about 12,600 mutants), before the linkage code was added. The mutants that still escape in the files worked on are
equivalent (a cast that changes nothing, a key never read). About 2,000 mutants are skipped because their covering tests exceed the
30 s `timeout` (the reindex, rebuild and candidate-selection paths); they are not in the score.
