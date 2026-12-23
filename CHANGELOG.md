# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project adheres to
[Semantic Versioning](https://semver.org/) from 1.0 on. Before 1.0 any release, a 0.9.x patch release too, may contain a breaking
change or a behaviour change; they are listed under **Breaking** or **Behaviour change** and explained in [UPGRADE.md](UPGRADE.md).

**Style of an entry:** one bullet per user-visible change, at most three lines: what changed in bold, who is affected, what to do,
and a link. Measurements, proofs and test names belong to the pull request, [docs/benchmarks.md](docs/benchmarks.md) or
[docs/limitations.md](docs/limitations.md), not here.

## [1.2.8] - 2026-12-23

Fixes for the EasyAdmin integration, for two applications on one database, and for metrics.

### Added

- **EasyAdmin: the word a mistyped search was corrected to is highlighted in the list** (`sake` marks "Snake"), like the words EasyAdmin marks itself. Only words
  of the listed rows and of fields this user may search get to the page. Composer's `assets:install` puts the script in place. See [EasyAdmin](docs/easyadmin.md#what-it-does-not-do).
- **`fuzzphony:easyadmin` shows how many changes are waiting** to be indexed (`waiting` in the JSON output).

### Fixed

- **Two applications on one database, each with its own `fuzzphony.schema`, that watch the same table: the second one took over the triggers of the first**, whose index
  then silently stopped following changes. If you have this setup, see [UPGRADE](UPGRADE.md).
- **EasyAdmin: a database user added after the setup could not save to a table of more than 100,000 rows** (`permission denied for table fuzzphony_watch_log`): a migration now gives
  the right for large tables too.
- **EasyAdmin: `--apply` works off everything that is waiting.** After a large import it said `ready` while EasyAdmin's own search went on answering.
- **EasyAdmin: a migration no longer removes an index its application does not use**: it may be another application's. It says so, and `--apply` removes it.
- **EasyAdmin: long texts with unknown words are found, or not found, much faster.** Every unknown word read the whole index table.
- **Prometheus: histograms of milliseconds have buckets of milliseconds.** The default ones end at 10, so nearly every value was above them. See [UPGRADE](UPGRADE.md).
- **Record linkage (experimental): an incremental cycle no longer counts all rows of the index** when only a few have changed.

## [1.2.7] - 2026-12-23

The search box of EasyAdmin lists can be answered by Fuzzphony, with one line of configuration. Nothing changes for an application that does not switch it on.

### Added

- **EasyAdmin: `fuzzphony: { easyadmin: true }` gives your admin lists a typo-tolerant, ranked search** (EasyAdmin 4.29.18+ and 5.10.4+). No index to define, no change
  in the controllers; permissions, filters, sorting and paging work as before. See [EasyAdmin](docs/easyadmin.md).
- **EasyAdmin: nobody waits for an index.** Without a ready index EasyAdmin's own search answers, and a warning in the log, a warning of `fuzzphony:doctor` and the counter
  `fuzzphony.easyadmin.fallback` say so. The same holds for a database that is not PostgreSQL 15 or later. The option `setup` decides when indexes are made; a migration makes those of small tables, a command in the background the others.
- **Command `fuzzphony:easyadmin`** lists the admin lists with their searched properties and their state; `--apply` creates, fills, updates and removes their indexes. The doctor
  warns about EasyAdmin versions whose search includes fields hidden from the user.
- **Field option `contains`: a field can be found by any part of a word through an index** (`gner` finds "Wagner"), for the EasyAdmin integration; a normal
  search does not use it yet. Off by default; to turn it on, run `fuzzphony:schema --apply` and `fuzzphony:reindex`. See [`contains` on a field](docs/configuration.md#contains-on-a-field).

### Changed

- **API Platform filter: ordering a long result list is faster.** The ranking is looked up by key instead of a `CASE` with a branch for every id. Same order.

### Fixed

- **`fuzzphony:doctor` says in one sentence that the database is not PostgreSQL 15 or later, or that its database user may not read an index** (with the command that
  prints the missing rights), instead of failing with an SQL error.
- **`sync: trigger`: a table named by several watches of one index followed only the last of them**, so some changes of related rows never reached the index. Run
  `bin/console fuzzphony:schema --apply` and reindex if a watched table appears more than once in a definition (see [UPGRADE](UPGRADE.md)).
- **Doctrine: a column name with upper-case letters that is not quoted in the mapping is found.** PostgreSQL stores it in lower case, and the attribute definitions looked for it as it was written.

## [1.2.6] - 2026-12-23

Fixes for changes that the index could miss when several things happened at the same moment, and for record linkage (experimental). Run `bin/console fuzzphony:schema --apply` (see [UPGRADE](UPGRADE.md)): the sync fixes are in the installed functions.

### Fixed

- **`sync: trigger` and in-place reindexing: a concurrent change of the same document is no longer overwritten.** Two transactions that inserted rows of one document (two lines of one order) could leave the first one's text out of the index. The refresh now locks the documents before it reads the source.
- **A change of an already queued document is no longer lost** with `trigger_level: row` and with a composite id, when a worker took the document before the writer committed.
- **Queue sync goes on after a `pg_dump` restore into another cluster.** It stopped silently, with the doctor showing an empty queue, until the new cluster's transaction ids caught up. See [backup and restore](docs/production.md#backup-and-restore).
- **Several workers: a change drained while another worker splits a failing batch is no longer dropped** from the queue.
- **Linkage, golden records: a member whose row moved to another tenant no longer shows that tenant's value.** Until the next dedupe run the cluster still names the row; its values are now read only while the row belongs to the tenant.
- **Linkage, retraining: one failing training no longer blocks the others.** It was repeated in every worker cycle; now it waits for the next check (as documented) and the other profiles and tenants get their turn.
- **Linkage, incremental: rows that keep failing no longer hold up the rest.** They run last and after a pause that grows to about an hour, and a failing delete is tried once per cycle. See [incremental clustering](docs/linkage-freshness.md#incremental-clustering-between-batch-runs-experimental-opt-in).
- **Demo: the rows of the Benchmark page count against the measurement limit** (20 a minute for each address, shared with the Speed view); a refusal is a `429` with `Retry-After`.

### Changed

- **Linkage: the golden export reads a page of clusters with three statements** instead of two or three for every cluster. Same records, same order; `goldenExport()` holds one page (200 clusters) in memory.

## [1.2.5] - 2026-12-22

The demo moves to PHP 8.6 and Symfony 8.2, the continuous-integration matrix covers both, and two spots of the library need one database statement fewer. No schema change, no change in any result.

### Changed

- **Demo on PHP 8.6.1 and Symfony 8.2.2.** The official `php:8.6-fpm-alpine` image has no `mbstring` (the Dockerfile now installs it) and is a thread-safe (ZTS) build; the image is pinned by digest. AssetMapper adds subresource-integrity hashes, the page numbers use `clamp()`, and the config's JSON Schema is documented in the [demo README](demo/README.md).
- **Demo: a redesigned toast** (an inverted pill with a status icon, a text Undo action and a hairline that counts down the auto-dismiss), with its variants on the `/styleguide` page.
- **CI tests PHP 8.4, 8.5 and 8.6 with Symfony 7.4 LTS, 8.1 and 8.2** (the released 8.2.x, not the development branch); the early-warning job moves to Symfony 8.3. The README badge names the three Symfony versions.
- **Fewer database statements, same results:** `Fuzzphony::complete()` reads the vocabulary with one statement fewer, and a typo search runs its candidate probes from the highest similarity to the lowest, so the similarity setting is changed less often. Inside a caller's transaction the previous statements still run. The demo's suggest dropdown loads only the hit rows, and its compose files no longer send `SET NAMES` on every connection (the database is UTF-8).

## [1.2.4] - 2026-12-22

A test-only release: no library behaviour change and no schema change. A full local mutation run on 1.2.3 (29,395 mutants) scored 93.75 %. New tests lower the number of escaped mutants by a net 335 on the 129 files that were re-measured, which puts the score near 95 %.

### Tests

- **Escaped mutants down by a net 335** (more were killed; see the notes below for the ones that newly show as escaped) with new behaviour tests for the console commands (exact output, exit codes, option defaults), the bundle wiring and config tree, the definition validator and loader, the gazetteer and its loader, the inspector, the evaluator, the CJK marker and others. No `infection-ignore` annotation was added; mutants that cannot change behaviour were left alone.
- **The membership log's merge, split and block-list paths are covered by a real test**; their `@codeCoverageIgnore` marks are gone.
- **Fixed a race in `SchemaFilterTest`:** introspecting the whole schema failed with `Unknown database type "_text"` when another test had just created a table with an array column. PostgreSQL array types are now mapped.

### Notes

- The mutation score of 1.2.3 is 93.75 % (killed ÷ killed + escaped). The score after this release, 94.96 %, is computed from that full run plus targeted re-runs on the 129 files that had three or more escaped mutants, not from a second full run. About 500 escaped mutants appeared in the database-backed linkage classes (privacy, erasure, decision store) that the first run had counted as skipped; they are open work, so the badge shows the lower, rounded-down 94 %.
- Demo dependencies refreshed (twig/html-extra 3.32.1).

## [1.2.3] - 2026-12-20

No library behaviour change and no schema change. The demo image moves to the newest PHP 8.5, and the test suite closes its coverage gaps: line coverage of `src/` goes from 97.3 % to 99.96 % in a full run (the last eight lines were closed afterwards).

### Changed

- **Demo runs on PHP 8.5.14** (was 8.5.11), pinned by digest; demo dependencies refreshed (twig/html-extra 3.32.0). Affects only the demo image.

### Tests

- **Over 100 new behaviour tests** for the linkage commands, the incremental run, erasure and GDPR paths, definition edge cases, inspection probes and the worker. No existing test was weakened; a few unreachable defensive lines carry `@codeCoverageIgnore` with the reason beside them.

## [1.2.2] - 2026-12-19

The library changes only in the doctor output and an internal worker argument. Most of this release is the demo: a stricter Content-Security-Policy, a design system, request tracing and health endpoints, saved views and a Hungarian interface, quality tools; plus test-suite fixes. No schema change.

### Security

- **Demo: no `'unsafe-inline'` in the Content-Security-Policy.** A per-request nonce covers the importmap and every script and style; inline styles and handlers moved to classes and Stimulus controllers. See the [demo README](demo/README.md).
- Demo: the rate limits read `DEMO_RATE_<NAME>_LIMIT` / `_INTERVAL` from the environment (defaults unchanged); the release now carries a CycloneDX SBOM (`fuzzphony-<version>.sbom.cdx.json`, in `SHA256SUMS` and the attestation); a non-blocking Trivy scan runs weekly.

### Added

- **Demo: design system.** Design tokens, a `/styleguide` page (Under the hood menu), one component for empty states and error pages (403/404/429/500), skeletons with lazy Turbo Frames on the slow pages, `prefers-reduced-motion`, `forced-colors` and print styles.
- **Demo: English and Hungarian interface** (English by default, Hungarian by the footer switch, no cookie), saved views and "Copy link", a `?` shortcuts dialog, optimistic Places and Synonyms edits with Undo, a Retry banner when a request fails.
- **Demo: observability.** `X-Request-Id` and `Server-Timing` on every answer (the split is shown next to "took N ms"), one JSON log line per request without query text, `/readyz`, `/healthz`, a Prometheus `/metrics` (off on a public bind), opt-in OpenTelemetry tracing (`--profile observability` adds Jaeger) and opt-in Live changes over Server-Sent Events (`DEMO_LIVE_PUSH=1`).
- Demo quality tools: `contract.mjs`, `axe.mjs` (35 pages, both languages and schemes), `visual.mjs` with baselines, a k6 smoke profile and the manual/weekly workflow `demo-quality.yml` (not part of ci-ok).
- `fuzzphony:doctor --format=prometheus` prints `# HELP` and `# TYPE` lines and groups each metric's samples. See [observability](docs/observability.md).
- Demo: `DEMO_ALLOW_ANALYTICS` switches the latest-searches list (auto: loopback only); `DEMO_ALLOW_EXPORT` covers the golden-record download only.

### Fixed

- Demo: the Live changes "Add this person" form answered 400 on an empty id.
- Test suite: the killed-rebuild test waits for the dead session, the parallel dedupe tests cannot hang, the schema-filter test no longer depends on other tests' leftover tables; the demo flows run the capped-total, bulk dry-run and Flat 0.3 checks on small stacks too instead of skipping.

### Documentation

- The place gazetteer samples say where they come from: written in this repository with an AI assistant, nothing imported, not yet proofread by native speakers ([linkage](docs/linkage.md), NOTICE).
- The mutation score claim is the last measured run: 92% on 1.1.2 (2026-12-01).

## [1.2.1] - 2026-12-16

Fixes from an analytical security, performance, standards and operations review. No new feature, no schema change; run `fuzzphony:schema --apply` once to install the new drain function.

### Security

- **Demo: the database no longer logs bound parameters of slow statements** (`log_parameter_max_length=0`), so visitors' search text stays out of the log. Affects demo stacks published beyond localhost. See [analytics](docs/analytics.md).
- **Demo: the synonym editor needs a CSRF token, follows `DEMO_ALLOW_PLACES` and is rate limited;** `/`, `/suggest`, `/relevance` and `/speed/ilike` have per-address limiters; the latest-searches list follows `DEMO_ALLOW_EXPORT`. The root test database binds 127.0.0.1 only.

### Fixed

- **`fuzzphony:schema --dump-migration` writes the safety statements at session level** (`lock_timeout`, pinned `search_path`, advisory lock): the migration is not transactional, so the `LOCAL` forms did nothing. `--apply` is unchanged.
- **`fuzzphony:doctor --format=prometheus` escapes label values;** check names containing a double quote made the file invalid. See [production](docs/production.md).
- **The worker exits with code 1 after five connection failures in a row,** so a supervisor restarts it; before, it kept running and processed nothing after a PostgreSQL restart.
- **A source written as GROUP BY / DISTINCT ON no longer aggregates the whole source** for every refresh or prune batch (single-column ids, single-source indexes).
- Refused and rate-limited searches are logged at `notice`; `Sweep::at()`, `EntityLoader::loadHits()` and `linkage:golden-export` throw Fuzzphony exception types (the old SPL base classes still match).
- Demo accessibility: focus ring contrast, scroll padding under the sticky header, table captions and header scopes.

### Changed

- **An idle queue worker no longer takes a row lock or spends a transaction id** when the shared change log has nothing new; a drain moves at most 20 000 entries (whole transactions) and repeats until the log is empty. Queue gauges are read at most every 15 s.
- **An ordered search for a word matching more documents than the candidate window reads the index once;** same ids, order and total. The search-log purge deletes in batches of 10 000.
- Record linkage reads the search gate through an `@internal` accessor instead of reflection.

### Added

- `fuzzphony:doctor` check **Database locale:** a warning when LC_CTYPE is C/POSIX, where the normaliser only knows ASCII letters. See [production](docs/production.md).
- CODE_OF_CONDUCT.md; `symfony/yaml` in `suggest`.

### Documentation

- PgBouncer and prepared statements, timeouts and database locale ([production](docs/production.md)); what the tenant costs ([multi-tenancy](docs/multi-tenancy.md)); the scan budget bounds the ranking, not the index lookup, and about 3 µs per match; the policy line that breaking changes come only in a minor (1.1.8 broke it); `granted` follows the Security token.

## [1.2.0] - 2026-12-11

### Changed

- **Demo: Turbo Drive on every page.** Links and forms (GET and POST) swap the page in place instead of reloading it; a filter, a page of results, a tab, an example chip or a save keeps the scroll position and the focus. It still works without JavaScript; downloads, external links and the "starting" page stay full loads. See the [demo README](demo/README.md).
- **Demo: Places and Live changes are easier to read.** The Places table says which names are the same place and what a row is part of, with a how-to-read note; Edit and Delete sit side by side; a deleted row on Live changes is handled within seconds (`delete_every: 10` in the demo; the library default is unchanged).

### Fixed

- **Demo: a stale Places form changes nothing.** Rows were addressed by their position in the file, so a form drawn before a delete changed or deleted the wrong row; the form now carries the row it was drawn for and is refused when it no longer matches.
- **A gazetteer file edited twice within one second, to the same size, was read from the cache** (the key was path, size and whole-second mtime): a long-running worker kept the old gazetteer. A file touched in the last three seconds is now keyed by its content too.
- **Demo: the Live changes "no event" case and the IME and scroll fixes of 1.1.9 carry over to the Turbo navigation** (the history controller, the sync polling after a morph and the progress pill follow Turbo's events).

## [1.1.9] - 2026-12-09

### Added

- **Record linkage (experimental): an English place gazetteer sample** (`en.sample.csv`, about 150 rows: Vienna / Wien, Cologne / Koeln, Prague / Praha, British and American places with county or state) next to the Hungarian one.
  Every locale a profile lists reads its own `<locale>.places.csv`; the mechanism was never Hungarian only. See [Places](docs/linkage.md).
- **Commands: `fuzzphony:linkage:places:compare` (experimental)** shows how two place names compare with and without the gazetteer; `places:check` also answers in JSON (`--format=json`).
- **`fuzzphony:doctor`: a `Server build` check** warns when the server is a musl (Alpine) build, where ranking a common word is 20-40 times slower; use a glibc image ([benchmarks](docs/benchmarks.md)). Additive: a warning, no existing check changes.
- **Every release carries a source tarball, `SHA256SUMS` and a signed build provenance attestation** (Sigstore, keyless, built by `.github/workflows/release.yml`); [SECURITY.md](SECURITY.md) shows how to verify it.
- **Docs: review kits for native speakers** ([CJK](docs/review-kits/cjk-review-kit.md), [Hungarian place gazetteer](docs/review-kits/hu-gazetteer-review-kit.md)): sample pairs with the ideal and the engine's answer, a response form, a CC0 contribution statement. The tables are generated from the shipped data and a test keeps them fresh.
- **Docs: Japanese, what to expect (work in progress).** The bigram analyzer has no word segmentation; the page says what that means, and the real-text measurement and an optional segmenter are planned for 1.2.0 ([languages](docs/languages.md#japanese-what-to-expect-work-in-progress)).
- **Demo:** a Places page (`/linkage/places`: browse, edit, compare, the effect on duplicate pairs; `DEMO_ALLOW_PLACES`), a "Try on this person" row on Live changes, Tune resets and config-key links, CJK "not matched" examples with a "what the cjk analyzer does not do" block.

### Changed

- **Linkage: the text pass of the candidate statement is faster** (the trigram index's ids are fetched first, each `<%` runs once per row): same candidates, incremental new-row p95 at 150 000 persons about 105 ms to 82 ms. The 60 ms target is not reached; numbers in [benchmarks](docs/benchmarks.md).
- **Demo performance:** the catalogue row estimate, the facet category names and the Speed bars are cached for 30-60 seconds (`/speed/ilike` 277 ms to 6 ms on a repeat).
- **Demo:** the active menu item is clearly visible in light mode; the Linkage pages share one header; the search rate limit is 8 in 10 seconds; all screenshots in `docs/image` are new, in light mode.

### Fixed

- **Demo:** the page keeps its scroll position after a save, a chip click or an ERP move (no jump to the top); an update that changes no compared value is reported as "no event" instead of waiting forever; search boxes no longer search in the middle of an IME composition; the Languages search box carries the language code; the Linkage security page no longer runs into its own rate limit on a reload.

## [1.1.8] - 2026-12-09

### Breaking

- **Record linkage (experimental): two types renamed, no aliases.** `RecordLinkage\Scoring\Thresholds` is `MatchThresholds` and `RecordLinkage\Review\Decision` is `ReviewDecision`;
  stored data is unchanged. `LinkQuery::decideWhere()` takes a `BulkOptions` and `LinkQuery::forget()` an `ErasureOptions` instead of loose booleans. See [UPGRADE.md](UPGRADE.md#118).
- **`fuzzphony.linkage.pepper` is required** when linkage is configured (it used to default to `%kernel.secret%`). Install on the old default: set it to the current kernel secret, unchanged,
  so the erasure block list stays valid. See [UPGRADE.md](UPGRADE.md#118).

### Added

- **Demo, Linkage > Live changes** (experimental, opt-in): the person profile sets `dedupe.incremental`, and `/linkage/live` lets a visitor add, edit or delete a demo person row
  (`DEMO_ALLOW_LIVE`) and watch the `worker` pick it up. See the [demo README](demo/README.md).
- `Fuzzphony::logSearch()` takes a `LogOptions` and `SearchAnalytics::forget()` a `ForgetOptions`; additive, the loose parameters keep working and the object wins when both are given.

### Changed

- **Console options, one vocabulary**: `--format=json` (was `--json`), `--apply` (was `--yes` on `decide-where`), `--offboard`, `--include-review`, `--probability`;
  every old spelling still works, `--json` warns on the two core commands. See [UPGRADE.md](UPGRADE.md#118) and [commands](docs/commands.md#one-option-vocabulary).
- **The watch trigger logs one row per updated document** when its key did not change (was two). Run `fuzzphony:schema --apply`.
- **Batch dedupe builds the candidate table's primary key after the pairs are inserted**: the candidate phase is about 20% faster at 10M pairs.
- Demo: every Linkage view says that all data is generated; the Quality, Clusters, Review, Analytics, Benchmark, Privacy and Security pages explain their numbers and shared state.
- Demo: Linkage is marked experimental in the menu; the wizard picker leaves out technical tables and marks the Japanese sample experimental; the footer documentation link follows the page.

### Fixed

- **A viewer who holds some, not all, of an index's `granted` fields no longer scans the table** for a word that is common in a field it may not see (was 21 to 31 s at 500 000 rows):
  each word is looked up in the allowed fields' own indexes, built by `fuzzphony:schema --apply`. See [UPGRADE.md](UPGRADE.md#118).
- Active learning: a refit candidate keeps the active weights' gazetteer fingerprint and frequent-value counts (the doctor warned "trained without this gazetteer" after activation).
- Golden export: every CSV cell is defused against spreadsheet formulas, with one public `CsvCell` helper; the demo download needs `DEMO_ALLOW_EXPORT`.
- Gazetteer: the display label is canonical-first and part of the fingerprint; merging files reports cross-file ambiguities and cycles; `.php` gazetteer files are no longer read.
- Demo flows: the Tune info-button count is no longer hard-coded; the en-typo chip and bulk dry run checks skip with a reason on small data.
- Demo: every control hidden by a `DEMO_ALLOW_*` switch shows one identical line (what is off, which switch, default on for loopback and off for a public bind); the golden-export links are hidden when export is off.
- Demo: init revokes the `lk_person` write grants when `DEMO_ALLOW_LIVE` is off (a restart with the switch off used to keep them) and a refused live POST answers 403.
- Demo: the Privacy tab dry run no longer fails with a 500 (a missing `ErasureOptions` import).

### Documentation

- **Run PostgreSQL from a glibc image, not `-alpine`.** `ts_rank_cd` is 20-40 times slower in the musl builds (892 ms against 95 ms on 500 000 rows). No change in the library.
  See [benchmarks](docs/benchmarks.md#use-a-glibc-postgresql-image-not--alpine) and [production](docs/production.md).

## [1.1.7] - 2026-12-09

### Fixed

- CJK review fixes: the SQL tokens function of `analyzer: cjk` is linear in the length of a run (it rescanned the run with `substr()`: 32 000 characters took 3.8 s and 100 000 took 37 s, now 0.04 s and 0.15 s); an unscoped word in an index that has a cjk field and plain fields is also looked up in its plain form (a plain field holding `東京タワー` matched nothing); the highlighter marks Latin words as whole words or prefixes only and never inside HTML tags or entities, and its match scan is linear; the validator refuses `cjk` with `cjk_zh` in one index; the `cjk_zh` table is canonical (no `苎`/`苧` cycle, no chain) and drops the over-merges `俱`, `著`, `藉`; a `NOTICE` file carries the Unicode License v3 text for it.
- Demo start page: the running step no longer shows 0s/1s while it has run for minutes. `status.json` is only rewritten on a log line or step change, so a quiet step was as old as the file; init now writes its own clock (`now`) and the page ages the step from it (server `Date` header, no browser clock comparison), never runs backwards, and the total elapsed uses the same age.
### Added

- **`LinkQuery::advise()` and `LinkQuery::refitDryRun()` (experimental)**: the read-only threshold advice (`Advice`, now public experimental) and the refit dry run, behind the same gate as `nextLabels()`/`labels()`. The demo's Active learning panel uses them instead of the internal `ActiveTuning`, `ProfileRegistry` and `WeightsStore`.
- **Demo, Clusters tab, golden record**: the open cluster shows its golden record (`LinkQuery::goldenOfCluster()`): the best value per field with the source row, the rule and the candidate count, and a CSV / JSONL export of the cluster or of all clusters (`/linkage/golden/export`, streamed by `goldenExport()`); with `DEMO_ALLOW_DECIDE=1` a manual override has a Clear override button (`clearGoldenOverride()`). The person and company demo profiles turn `dedupe.golden` on. See [docs/linkage.md](docs/linkage.md#golden-record-experimental-opt-in).
### Added

- **Demo, Review tab, Active learning panel** (experimental): the open pairs most worth a label (`LinkQuery::nextLabels()`, same / different buttons only with `DEMO_ALLOW_DECIDE=1`), the decisions counted as labels (`labels()`), the read-only threshold advice of `fuzzphony:linkage:advise` (recommended match and review thresholds, precision with its Wilson 95 % interval, the notes) and a refit **dry run** (held-out log loss). Nothing is stored or activated from the page; that stays with the console.

### Changed

- **Demo, Review tab:** the Bulk decisions panel is now at the top of the tab, above the review queue.
### Added

- **Record linkage: an opt-in place gazetteer (experimental):** `fuzzphony.linkage.gazetteer_paths` (plain PHP: `Linker::postgres(gazetteerPaths:)`) loads `<locale>.places.csv` files (id, name, kind, parent, valid_to): aliases, historical names and districts map to one id, a place inside another is `close`, places sharing a parent `same_region`. Default empty: behaviour is exactly that of 1.1.6. Re-train after enabling it (the doctor warns); `fuzzphony:linkage:places:check` validates a file; only a small Hungarian sample is shipped. See [docs/linkage.md](docs/linkage.md#places-a-gazetteer-experimental-opt-in).
### Added

- **CJK analyzer (experimental, opt-in): `analyzer: cjk` (Japanese, Korean) and `analyzer: cjk_zh` (Chinese, simplified and traditional) on a field** make text
  without spaces searchable in the whole core search (words, phrases, prefixes, exclusions, field scopes, synonyms, highlighting, typo tolerance, completion):
  NFKC and kana fold, bigram tokens, a traditional-to-simplified table for `cjk_zh`, a jamo-level typo path for Korean, no word segmentation. An index
  without it is byte-identical to 1.1.6. Needs `language: simple`; `ext-intl` is optional (`fuzzphony:doctor` reports it). Measured on small corpora, no native-speaker
  review yet. [Languages](docs/languages.md#japanese-chinese-and-korean-experimental-analyzer-cjk).
- **Linkage: `fold: cjk` / `fold: cjk_zh` on a text comparator** folds both values and compares them with and without the spaces between characters (names in
  the three scripts). No `ja` locale pack, no reading lookup. [Linkage](docs/linkage.md).
- **CJK analyzer (experimental, opt-in): `analyzer: cjk` on a field** makes Japanese text without spaces searchable in the whole core search (words, phrases,
  prefixes, exclusions, field scopes, synonyms, highlighting, typo tolerance, completion): NFKC and kana fold, bigram tokens, no word segmentation. An index
  without it is byte-identical to 1.1.6. Needs `language: simple`; `ext-intl` is optional (`fuzzphony:doctor` reports it). Korean and Chinese run through the same
  mechanics but are not claimed. [Languages](docs/languages.md#japanese-chinese-and-korean-experimental-analyzer-cjk).
- **Linkage: `fold: cjk` on a text comparator** folds both values (width forms, hiragana to katakana, no space between Han or kana characters) before the comparison.
  No `ja` locale pack yet. [Linkage](docs/linkage.md).
- **Demo: Japanese, Chinese and Korean.** The Languages page has three more indexes (`lang_ja`, `lang_zh`, `lang_ko`, 195 hand-written products, `analyzer: cjk`) with
  examples per language (unspaced words, kana and width variants, Latin mixed with CJK, synonyms, typos), two-character tokens in the analysis panel, suggest, highlight
  and synonym lists; the Config wizard has a Japanese (cjk) sample; Doctor and Observability can look at a CJK index (the Doctor shows the `ext-intl` check); the
  demo image installs `ext-intl`. Linkage has no CJK data in the demo. [Demo README](demo/README.md).

## [1.1.6] - 2026-12-09

### Added

- **Demo, Review tab, bulk decisions** (only with `DEMO_ALLOW_DECIDE=1`): answer, field relations, probability bounds, max pairs and a note; a dry run first (count, ten pairs), then apply, then undo of the last run, through `LinkQuery::decideWhere()`. See [docs/linkage.md](docs/linkage.md#bulk-decisions).

### Changed

- **Demo, the five `DEMO_ALLOW_*` switches default to on for a loopback stack:** `DEMO_ALLOW_ANALYZE`, `_DEEP_DOCTOR`, `_EXACT`, `_DECIDE` and `_FORGET` are now on when unset, empty or `auto` and `DEMO_BIND` is a loopback address (127.x, `localhost`, `::1`), and off on any other bind (`0.0.0.0` included); an explicit `0` or `1` always wins. One resolver (`App\Service\DemoFlags`, the `demoflag` env processor) serves every reader. A public stack must set `DEMO_BIND` and keeps the writes (Review decisions, erasure) off by default. README, `.env.example` and the compose files updated.
- **Demo, Linkage Review and Quality tabs:** the same / different buttons get room under the probability, and the Quality tab explains why the profile threshold (0.99) can sit above the best-F1 row of its balanced sample.
- **Test suite**: a CI job `random-order` (not required) runs the tests in a random order and prints the seed; ReviewDecisionTest no longer depends on decisions left by other tests. No effect on users; see [CONTRIBUTING.md](CONTRIBUTING.md).
- **Golden record: export, lookup by cluster, clear override, `recent_filters` (experimental, opt-in):** `goldenOfCluster()`, `goldenExport()` (streaming), `clearGoldenOverride()`, `fuzzphony:linkage:golden --cluster/--clear-override`, `fuzzphony:linkage:golden:export`, and `dedupe.golden.recent_filters` to narrow `most_recent`. Additive; no config change needed. See [docs/linkage.md](docs/linkage.md#golden-record-experimental-opt-in).
- **Active learning for record linkage (experimental, opt-in):** `fuzzphony:linkage:next-labels` lists the pairs most worth labelling (uncertain, diverse), `fuzzphony:linkage:refit` stores a candidate model fitted from the decisions (inactive, held-out check, `--dry-run`), `fuzzphony:linkage:advise` recommends match and review thresholds with a Wilson interval; `LinkQuery::nextLabels()`. Nothing is activated automatically. See [linkage](docs/linkage.md#active-learning-experimental-opt-in).
### Changed

- **Incremental candidate-cap study (dev tool, no library change):** `tools/linkage/incremental-bench.php` can prepare a batch state once and measure latency or drift per setting; the measured result (cap is not the lever for the new-row p95) is in [docs/benchmarks.md](docs/benchmarks.md#incremental-linkage-the-candidate-cap-and-the-per-event-p95).

## [1.1.5] - 2026-12-09

A hardening release: erasure and retention gaps closed, a hidden-field filter leak, locks, error handling, parallel-safe tests and a BC check of the public API. See [UPGRADE.md](UPGRADE.md#115) for the two behaviour notes.

### Security

- **A filter over the column of a `granted` field is hidden with it:** a viewer without the grant is refused (`AccessDenied`) when `where()`, `whereIn()` or `facets()` uses such a filter; before, its values and counts leaked the field ([security](docs/security.md#granted-a-field-only-some-viewers-may-search)).
- **`per: ip` limits an explicit `asActor()` actor too:** the gate fills the request's address into an actor without one; a non-address is counted as `fuzzphony.search.rate_limit_unkeyed`.
- The synonym-expander cache of a long-running process is capped at 64 entries; `explain()` of a tenant-scoped search says why it shows no plan.
- Internal SQL hygiene: identifiers go through `Sql\Ident` (validated, 63-byte parts, no empty part or NUL) and the bulk-decision probability operator through the closed enum `Sql\Op`; a source test (`tests/Unit/SqlHygieneTest.php`, baseline in `tests/Fixtures/sql-hygiene-baseline.json`, only shrinks) refuses a new string-typed value in SQL text. No behaviour change.
- NaN and infinity are refused as `typo.similarity`, `relevance.min_score`, `recency_half_life_days` and label weights (a definition error, not an SQL error); a string filter value, a decision note or a lookup probe with invalid UTF-8 or a NUL byte is an `InvalidQuery`; `page()` past the integer range is an `InvalidQuery`, not offset 0.

### Data protection

- **Erasure for plain indexes:** `fuzzphony:vocabulary:prune` (and `Fuzzphony::pruneVocabulary()`) removes the words of deleted documents from the vocabulary, which "did you mean" and `complete()` still offered; `fuzzphony:doctor --deep` counts them. `fuzzphony:search-log:forget` (and `SearchAnalytics::forget()`) erases one person's search log records. New section [Erasure for plain indexes](docs/limitations.md#erasure-for-plain-indexes); the doctor's "Sync" line now says a `manual`/`orm` index keeps a deleted row searchable until it is refreshed.
- **`forget` leaves nothing in the run-time tables of a failed run (GDPR):** it aborts every running (crashed) or failed run of the tenant (drops `keys_N`, `cand_N`, `veto_N`, `parts_N`, clears the run's build rows and its cursor; the next run starts clean), the doctor and `erased --import` scan those tables too, and offboarding drops `parts_N`. See [UPGRADE.md](UPGRADE.md#115).
- **Subject access (Art. 15) and the erasure-log import cover the whole inventory:** `subjectReport()` also lists the golden overrides naming the key, its membership trail and its ledger row; the doctor and the import re-erase a restored key in `rows`, `membership_log`, `golden_override` and the build tables. [docs/linkage-privacy.md](docs/linkage-privacy.md#what-linkage-stores-per-person) lists every table.
- **The search log's redaction cannot leave part of a match:** a text longer than the 1020-character input bound is redacted, then its last 320 characters are dropped, then it is cut to 255; before, an email split by the bound could be stored in part. The doctor's run-time table check matches run ids exactly.
- **`fuzzphony.linkage.retention.membership_days` (default 365):** the incremental membership log (it names keys) had no retention; the purge deletes older steps (`null` keeps them).

### Reliability

- **A per-source rebuild (`fuzzphony:reindex --source`) holds the rebuild lock for its whole run:** a second worker or run of the same index is refused (`RebuildAlreadyRunning`, the worker skips it) and `schema --apply` refuses meanwhile; before, the lock was released as the in-place run began.
- **Advisory locks are 64-bit** (`hashtextextended`; the 32-bit `hashtext` let two tenants or indexes share a lock) and the linkage lock keys carry the schema. See [UPGRADE.md](UPGRADE.md#115).
- The doctor names the oldest open transaction and the prepared transactions when the sync queue is old; docs: the drain horizon is cluster-wide, a swap can stall reads up to 3 s, linkage dedupe and train need a direct connection (not a transaction pooler).
- **`fuzzphony:reindex --from` refuses a resume that would swap in a partial index:** the leftover rebuild must not be empty and must reach the given id (it said nothing, and 3000 documents became 1000). The message names the id to use.
- **A bad source row in a full reindex says so:** the error names the batch of ids and says it is a data problem (fix the row or the cast), not "run schema --apply"; the worker retries a TRUNCATE rebuild that failed on the data hourly, not every minute.
- **`fuzzphony:worker` exits non-zero when a maintenance job throws** (`--once` and long-running mode).
- **Linkage database failures are wrapped** (dedupe, incremental, audit, erased, purge commands and the `Linker` services): an `EngineFailure` with the exception class and SQLSTATE only (the driver's message can carry row values), and the commands print it; a failing cleanup (run ledger, rollback) no longer replaces the original exception.
- **The incremental cycle no longer swallows PHP Errors or a lost connection** per key (it stops, with the SQLSTATE); a counted failure shows the class and SQLSTATE.
- Filter dates before year 1 or after 9999 (`0000-01-01`, BC) are an `InvalidQuery`.
- `retention.orphan_decisions_days`, `review_days`, `decisions_days` and `clusters_days` accept `null` (keep), as their description says.

### Tests and CI

- **Tests: safe to run in parallel.** Test roles are named per worker, child processes get the worker's database, and the release-review timing test counts transaction ids instead of seconds. Every CI test job (PostgreSQL 15-18, both PHP versions, prefer-lowest, symfony-next, coverage) runs ParaTest on four in-memory PostgreSQL servers (`tools/ci-pg-servers.sh`) instead of the serial run, about half the time. Contributors only; see [CONTRIBUTING.md](CONTRIBUTING.md).
- **BC check for the public API**: `php tools/bc-check.php` compares the public classes, the configuration tree and the console commands with `tests/bc-baseline.json` (required CI job `bc`). Contributors only; see [CONTRIBUTING.md](CONTRIBUTING.md#backward-compatibility).

### Demo

- **Demo: a live progress page.** The "starting" page shows the init phases, per-step times (no estimates), the log tail and a failure hint (terminal look, plain JS/CSS), fed by `init` through the read-only `initstatus` volume; `demo/up.sh` serves it already during the image build and prints the URL first. Demo only; plain `docker compose up --build` still works.

### Documentation

- `fuzzphony:search-log:purge --dry-run`; the constructors of result and output classes (`Hit`, `FederatedResult`, `Check`, `LinkResult`, `ReviewPage` and the like) are `@internal`, as `SearchResult`'s is; `Linker::postgres()` hides its pepper from stack traces. Docs: the missing linkage command options, named arguments, the pepper and `APP_SECRET` rotation, the deferred BC work under 1.1.8 in the [roadmap](docs/roadmap.md).
* **Linkage accuracy tables re-measured at the 0.99 match default** (NC Voters 1M, MusicBrainz, Affiliations in [docs/linkage-accuracy.md](docs/linkage-accuracy.md); the generator 100k person and company rows in [tools/linkage/README.md](tools/linkage/README.md)). No code change; benchmark data only, no real-world accuracy claim.

## [1.1.4] - 2026-12-07

A bug-fix and tooling release of the experimental record linkage, with one default change (the match threshold). No change to search.

### Changed

- **Record linkage: the default match threshold is 0.99 (was 0.95).** Fewer pairs merge automatically, more land in the review queue (experimental, no BC promise). It scored best F1 on NC Voters 100k and on the synthetic persons and companies; the gain is precision ([threshold study](docs/linkage-accuracy.md#does-the-099-match-threshold-fit-threshold-study)). An explicit `thresholds.match` is untouched; set `match: 0.95` to keep the old behaviour. See [UPGRADE.md](UPGRADE.md#114).
- **Mutation workflow:** the dead `full` job is gone. CI mutates the changed lines of pull requests; the full run is local and the badge refresh is manual ([CONTRIBUTING](CONTRIBUTING.md#mutation-testing)).
- **Docs shortened:** README, docs, recipes, ADRs, CONTRIBUTING, demo and tools READMEs lose repetition and history narration; no fact, command, option or default was dropped.

### Fixed

- Record linkage: a blocking pass on a field without `also_against` (a bare `z_` column in its trigram GIN, for example a `place` or `artist` field) no longer fails the reindex and the schema apply on PostgreSQL 17 with `ALTER INDEX .. SET STATISTICS` (SQLSTATE 0A000, only an expression index column takes it); such an index is built without the statistics target.
- Record linkage: the stale-index drop no longer removes the trigram index of such a bare-column field.

### Added

- **Bulk decisions for review pairs (experimental linkage, opt-in):** `fuzzphony:linkage:decide-where profile --decision=same|different --p=">=0.97" [--field=tax_id:equal] [--max=N] [--yes] [--undo]` and `LinkQuery::decideWhere()` decide every open review pair that a probability bound (required) and optional field relations select; a dry run unless `--yes`, all or nothing, the same gate and audit chain as `decide` ([docs](docs/linkage.md#bulk-decisions)).
- **Timeout for parallel scoring children (experimental linkage):** `dedupe.worker_timeout` (seconds, default 21600, 0 = no limit) stops all score children and fails the run when they run past it, so a hung child cannot block the dedupe; `--resume` continues, nothing is swapped. Where `proc_open` is disabled, `--workers` above 1 is refused with a clear message (serial scoring is unaffected). See [docs/linkage.md](docs/linkage.md#operating-it).
- **Record linkage accuracy on public benchmark data (experimental, dev tooling):** `tools/linkage/real/bench.php` measures the opt-in linkage on NC Voters (real names, synthetic duplicates), MusicBrainz and Affiliations (CC BY 4.0, downloaded locally, never in CI). [docs/linkage-accuracy.md](docs/linkage-accuracy.md) has the first numbers (a 1-million-row NC Voters run), the match threshold study (0.99 scores best, 0.95 is too eager) and the weak spots. No change to search or to the package.

## [1.1.3] - 2026-12-07

A release of the experimental record linkage (scale, parallel scoring, incremental clustering, golden record) and the demo; there is no change to search. Record linkage stays opt-in and experimental.

### Added

- **Golden record (experimental, opt-in):** `dedupe.golden: true` (or `{fields: {name: [manual, most_frequent, most_recent]}}`) gives a cluster a best value per index field, computed when you ask from the members' own values by a chain of survivorship rules (`manual`, `source_priority`, `most_recent`, `most_complete`, `most_frequent`, `longest`; lowest key breaks ties), each field with its provenance (the member it comes from, the deciding rule). `$linker->profile('person')->golden($key)` and `fuzzphony:linkage:golden`; `overrideGolden($key, 'name')` makes a member win a field (audit-logged, names a member, never a typed value). Off by default; nothing but the overrides is stored; a viewer sees only the fields they may see, and a field's winner never depends on another field. Run `fuzzphony:schema --apply` to add the overrides table. See [docs/linkage.md](docs/linkage.md#golden-record-experimental-opt-in).

- **Incremental record linkage (experimental, opt-in):** `dedupe.incremental: true` lets the worker keep clusters, pairs and the review queue current between batch runs from the sidecar's `indexed_at` (same scorer, weights, guard, decisions and erasure rules as the batch; stable cluster ids; a membership log for `fuzzphony:linkage:why`; `fuzzphony:linkage:incremental` replays). Off by default; run `fuzzphony:schema --apply` to add its tables. See [docs/linkage-freshness.md](docs/linkage-freshness.md#incremental-clustering-between-batch-runs-experimental-opt-in).

- **Layer rules checked by Deptrac (dev tooling):** `deptrac.yaml`, an `architecture` workflow (README badge) and a `deptrac` job in the required `ci-ok` enforce which source layer may depend on which (Core on nothing, Engine on Core, linkage never inside the core); one intentional exception (the public entry point `Fuzzphony::postgres()`) is written into the config. Nothing changes for users; see [docs/architecture.md](docs/architecture.md#layer-rules-checked-by-deptrac).

- **Parallel dedupe scoring (opt-in):** `fuzzphony:linkage:dedupe --workers=N` (or `dedupe.workers` in the profile) scores the candidate pairs in N child processes with the same clusters, ids and review queue; `--resume` redoes only the unfinished partitions. Default 1 (unchanged); the PHP API stays serial. See [docs/linkage.md](docs/linkage.md#operating-it).

- **Docs: scale numbers at 1 million rows:** lookup latency, training, dedupe time and disk at 1M persons and companies are in [docs/benchmarks.md](docs/benchmarks.md) and [docs/limitations.md](docs/limitations.md), next to an honest sizing note (1M persons: about 2 hours of serial dedupe).

- **Docs: `dedupe.block_cap` for large registers:** a note with the measured trade-off (100: 35 % fewer candidate pairs, 0.12 point of recall ceiling); the default stays 500. See [docs/linkage.md](docs/linkage.md#operating-it).

- **Doctor warning for a large profile without a trigram index:** `fuzzphony:doctor` warns when a linkage profile with `trigram_index: false` sits on an index of more than 250,000 rows (lookups get about three times slower at 1 million); nothing changes for an install without a linkage profile. See [docs/linkage.md](docs/linkage.md#operating-it).

- **Scale benchmark (dev tool):** `tools/linkage/scale-bench.php` measures the record-linkage lookup, training, dedupe, trigger write cost and doctor at 1 million rows, with decision gates; the generator gets an opt-in scale mode. Nothing changes for an install without a linkage profile; see [tools/linkage/README.md](tools/linkage/README.md).

- **Demo: Processing page (opt-in):** a new entry of the Linkage dropdown shows how the linkage data was processed: rows per profile, training time and weights version, the dedupe run per phase, the workers used, candidate pairs, pairs stored, vetoes, review pairs, clusters with their size histogram, a small sample, and the 1M-row numbers of the benchmarks. See [demo/README.md](demo/README.md).

### Fixed

- **Demo: the doctor passes for the application role:** init grants `UPDATE` as well as `USAGE` on the sequences of the `fuzzphony` schema, which the doctor's privilege check of the linkage `audit_seq` and `cluster_seq` asks for.

- **Review fixes of the incremental linkage and the golden record:** a same-decision on a review pair now applies, failed events are retried, a swap keeps the dirty marks, an empty tenant list is quiet, and a manual golden override is idempotent per member (the oldest wins after a merge) and is erased with its key even when `dedupe.golden` is off.

### Changed

- **Demo: the linkage data is 200,000 rows, deduplicated with 4 workers:** `DEMO_LINKAGE_ROWS` defaults to 200000 (about 150,000 persons + 50,000 companies; the dev stack stays at 20,000) and init scores the dedupe with `DEMO_LINKAGE_WORKERS` (default 4, `1` = serial); `DEMO_ROWS` still only sizes the search catalogue. See [demo/README.md](demo/README.md).

- **Demo: `DEMO_LINKAGE=0` leaves linkage out completely:** no Linkage dropdown, the `/linkage*` pages say "Linkage is off in this demo", the Analytics, Doctor and Observability linkage parts are hidden, the doctor says nothing about it, and init creates no linkage tables, indexes or profiles (before: empty tables and a menu that led to empty pages). See [demo/README.md](demo/README.md).

## [1.1.2] - 2026-12-01

A code-health release of the experimental record linkage, the demo, the wizard and the tests; there is no change to search.

### Added

- **Record linkage recipe:** [find the duplicates in an ERP customer table](docs/recipes/record-linkage.md), from the index and the wizard to training, lookup, dedupe, review, evaluation and privacy; linked from the README, the guide and the docs index.
- **Config wizard, opt-in record linkage:** `fuzzphony:wizard` asks "Set up record linkage for this index?" (default no; `--linkage` answers yes without asking, `--no-interaction` skips it otherwise). With yes it proposes comparators from the index fields (name, birth date, place, identifier; one line to confirm each), one blocking pass, and prints a profile checked by the real profile loader and validator, with the rules, pepper and retention only as commented hints. Without it nothing changes. [docs/linkage.md](docs/linkage.md)

### Changed

- **Wizard question:** an interactive `fuzzphony:wizard` run now asks one extra question, "Set up record linkage for this index?" (default no). Scripts that pipe answers into the wizard must add an answer or use `--no-interaction`; the `--no-interaction` output is unchanged.
- **Demo linkage security page:** the lookup of the other company's person is labelled "a person of the other company", with no name and no key.
- **Demo menu:** the plain search pages first, then a separator and **Linkage** last as a dropdown (Lookup, Clusters, Review, Quality, Privacy; `/linkage?view=...`). The register-wide views no longer sit under the lookup form.
- **Demo Analytics** has a Linkage index filter and marker, and the lookups of the Linkage page are now logged (`link:<profile> <fields>`, no values). **Doctor** and **Observability** get a Linkage section (checks, audit chain, `fuzzphony.linkage.*` metrics).
- **Demo Linkage page:** the Hungarian / English switch and the examples show only on the Lookup view; the register-wide views keep the Person / Company switch. The demo's Linkage component and services are split into single-purpose classes (no change in the pages).
- **Demo review and lookup cards** show the real probability P as the main number, banded; the old big percentage is now the small "evidence share" (positive evidence over the evidence of the compared fields), so it can no longer be mistaken for P.
- **Demo tenant sample** (Linkage dropdown, `/linkage/security`): a tenant-scoped linkage index (two companies, one model and one dedupe run each) with live proof that a lookup, the review queue, the clusters and the subject report of one company never show the other's rows, the same key under another tenant is absent, a granted field takes no part in a score, and `explain()` is refused on a tenant-scoped index. Viewers are the Security page's.
- **Demo Privacy tab** reads "OK (no rows yet)" for an empty audit chain; **init** seeds the linkage tables into `public`, so an old volume without them no longer fails with 42P01.
- **Internal refactor of the experimental record linkage, no behaviour change:** lookup, evaluate and dedupe now score through one pipeline (`ScoringPolicy`, `ScoredPair`), the dedupe run is split into a ledger and phases (`DedupeTask` is only the orchestrator), and the level, verdict, array-literal, row-reader, table-name and gate checks shared by the linker live in one place each. Output is byte-identical; nothing to do.
- **Tests:** the test suites no longer depend on their order or on each other's leftovers, and a PHPUnit run prints no notices; the record linkage recipe has tested code like the other recipes.

## [1.1.1] - 2026-12-01

A bug-fix release for the experimental record linkage (the core is unchanged) and the linkage demo: parts that were reviewed and fixed before 1.1.0 but did not make it into the tag.

### Fixed

- **Scoring rules in dedupe and evaluate (experimental):** `fuzzphony:linkage:dedupe` and `fuzzphony:linkage:evaluate` scored pairs without the profile's rules, so a `cap` veto or a `floor` that holds in `match()` was ignored (a vetoed pair was merged or queued, the evaluation measured another scorer than the lookup). Both now apply the same rules as the lookup; a dedupe run records a hash of the rules and thresholds and `--resume` is refused after they changed (`--restart`). The weights' own guard (comparator hashes) is unchanged: rules need no retraining.
- **Row-level queue triggers need `SELECT (index_name, doc_id)` on `fuzzphony_queue`** for the writer's role (the trigger's `ON CONFLICT`): run
  `--dump-grants --role=search` again and apply it (see [UPGRADE.md](UPGRADE.md)).
- **`refresh()` of a multi-source index with a malformed `<source>:<id>`** now throws `InvalidArgument` instead of `EngineFailure`, and refuses ids such
  as `1_000` or `0x1F` for an int source.
- **`Linker::activeWeights()`** (experimental) returns null only when the weights table is missing; other database errors are thrown. It stays ungated
  (operator/demo use only).

## [1.1.0] - 2026-11-30

Composite ids and watch keys, a performance and production-runtime round for the demo and the docs, and **record linkage as an experimental, opt-in
part of the package** (see [docs/linkage.md](docs/linkage.md)): a lookup, training on your own data (retrained by the worker), batch deduplication,
a review queue with decisions and a hash-chained audit log, erasure, subject access and retention tools, scoring rules for hard cases and
`fuzzphony:linkage:evaluate`. The linkage types, configuration and commands carry no backward-compatibility promise yet.

### Added

- **Demo: the Linkage page completed** with Clusters (dedupe run, truth metrics, histograms), Review, Quality (`evaluate()` sweep) and Privacy (subject report, dry run, erasure, audit chain) tabs, hard-case chips and `rule:` lines; `DEMO_LINKAGE_DEDUPE`, `DEMO_ALLOW_DECIDE`, `DEMO_ALLOW_FORGET` (off by default).

- **Record linkage evaluation (experimental):** `fuzzphony:linkage:evaluate <profile> <pairs.csv>` measures precision, recall and F1 of a profile on your own labelled pairs (`key_a,key_b,label[,tenant]`), with a threshold sweep, the review band (size, how many are truly the same), `--what-if=match:0.97,review:0.7`, `--errors=N` (the worst false positives and negatives: keys, bits, levels, never a value) and `--json`. Pairs are scored like lookup candidates, as the actor of `--tenant`/`--user` (rows that are missing, hidden or of another tenant are only counted); see [tools/linkage/README.md](tools/linkage/README.md#evaluating-on-your-own-data).
- **Record linkage, public experimental API:** `Linker`, `LinkQuery`, `LinkResult`, `Candidate`, `FieldComparison`, `Verdict`, `Thresholds`, `AsLinkProfile`, `LinkProfile`, `Definition\Comparator`, `ProfileDefinition`, `LinkageNotTrained`, `LinkAuthorizer` and `WeightsProvider` are public, tagged `@experimental` (no BC promise until declared stable, see CONTRIBUTING); the rest stays `@internal`. New `Linker::explain()` (the blocking statement of a probe with its time and plan, `LinkExplanation`) and `Linker::activeWeights()` (`LinkWeights`) replace the demo's reach into internal classes.
- **Linkage similarity (experimental):** each lookup candidate has a `similarity` (0..1: the evidence of the fields present on both sides as a share of the probe scored against itself, so an identical record is 100 %) and `comparedFields` / `probedFields` (the coverage); JSON and the `fuzzphony:linkage:match` output carry them. Candidates are now ordered by bits, then probability, kind, id: the probability saturates at 1 for strong matches and hid the order. Probability, bits and verdict are unchanged. The demo shows the percentage as a banded badge with "4/5 fields" and a best-match chip.
- **Demo, Linkage page (experimental):** `/linkage` with a Person / Company switch, example chips from the seeded corrupted rows, per-field evidence bars, timing, a Ground truth badge and "true duplicates found k of n", an SQL / EXPLAIN tab and the trained weights; `docker/init.sh` generates `tools/linkage/generate.sql` (`DEMO_LINKAGE`, `DEMO_LINKAGE_ROWS`, default 100 000, dev 20 000), indexes it and trains both profiles.
- **Record linkage (experimental, in progress):** profiles, comparators and the opt-in `fuzzphony.linkage` key (absent = nothing is built); not part of the BC promise yet, see [CONTRIBUTING](CONTRIBUTING.md#backward-compatibility).
  Lookup: `Linker::profile('person')->asActor($actor)->match([...])` (blocking passes in one statement, scored candidates with verdicts and per-field explanations, gated like a search: tenant, guards, one rate-limit token, `FUZZPHONY_LINK`, a search-log row with the keys only) and `fuzzphony:linkage:match`; an untrained profile is refused (`LinkageNotTrained`).
  Training: `fuzzphony:linkage:train <profile> [--tenant=|--all-tenants]` learns Fellegi-Sunter weights from the index itself, no labels: u from seeded random pairs, m and lambda by EM per blocking pass (the comparators' priors as start values, Dirichlet pseudo-counts, identifiers as anchors against households, every trained m floored at 1e-3, a sanity fallback, monotonic Bayes factors: a weaker level's m is lowered, levels with negligible evidence never cap the others), lambda over the candidates without the comparators the blocking selected on (a warning above 0.3), frequent names term-frequency adjusted with a 50-row floor; bounded seeded samples, so the same data and seed give the same weights. Versions per profile and tenant live in `fuzzphony_linkage_weights` (activated in one transaction, last 5 kept; a run that did not converge is stored but activated only with `--force`). `fuzzphony:linkage:weights` shows them and rolls back, refusing without `--force` a version trained for other comparators or not converged. Lookups read the active version (`PostgresWeights`, the bundle default) and refuse weights trained for another comparator. `fuzzphony:doctor` checks the profiles and their weights (missing, untrained tenants, changed comparators, row drift, unclean training incl. a high lambda, an unreadable stored row); `fuzzphony:schema` and `--dump-grants` include the weights table only when `linkage` is configured.
  Candidate retrieval: a profile with a text pass gets a trigram GIN of its own per text pass field, over the field joined with its alsoAgainst field (`trigram_index`, on by default for such a profile, `false` turns it off; `LinkProfile::trigramIndex()`); the name pass looks its tokens up there instead of in `fz` (which also holds mother's names and places): the same candidates, at 1M rows SQL p95 100 -> 27 ms. Built only for an index a linkage profile links against and only with `linkage` configured (every other schema is unchanged), by `fuzzphony:schema --apply` (idempotent; a no longer needed one is dropped), kept by the shadow rebuild, checked by the doctor (missing, INVALID, STALE), with statistics target 10 on its expression (the planner's estimate of a `<%` condition costs ~1 ms per condition at the default 100). Scoring: bounded memos (comparisons, parsed names, token similarities, explanations), Jaro-Winkler on ASCII by byte offsets, the name parser reads once for both orders: comparators + scoring ~4x faster, results byte-identical (a 4 400-probe diff). Trained weights are unchanged; person training at 20k rows is about 40 % faster with the trigram index (`tools/linkage/README.md`).
- **Record linkage batch dedupe (experimental):** `fuzzphony:linkage:dedupe <profile> [--tenant=] [--resume|--restart] [--dry-run]` groups a profile's rows (with `dedupe:`) into clusters: set-based block keys, the lookup's scorer and weights, a chaining guard (`max_cluster_size`, `veto`), stored decisions (`on_change: keep|suspend`), one atomic swap per tenant, resumable. Tables per profile come from `fuzzphony:schema --apply` (stable cluster ids, salted fingerprints, an erasure block list the run honours); the doctor checks them. Numbers: [tools/linkage/README.md](tools/linkage/README.md#dedupe-bench-dedupe-benchphp).
- **Record linkage scoring rules (experimental):** a profile's `rules:` (bonus / penalty in bits, `floor` = hard evidence, `cap` = veto) on comparator outcomes,
  applied after the Fellegi-Sunter sum, each one an explained `rule:<name>` line; a probe may carry the `also_against` field (a birth name), counted once; a field
  used twice (`also_against` and a comparator of its own) is now a profile error. Twins / namesakes no longer match: [numbers](tools/linkage/README.md#hard-cases-after-the-scoring-rules---variantrules).
- **Record linkage review queue and decisions (experimental):** `Linker::profile()->reviewQueue($limit, $after)` (the open pairs of the last dedupe run, the most uncertain first, paged by cursor, each with its explanation rebuilt from the stored levels), `->clusterOf($key)` (`ClusterInfo`: stable cluster id, member keys), `->decide($a, $b, Decision::Same|Different, $note)` and `->undo($a, $b)`; the commands `fuzzphony:linkage:review` and `fuzzphony:linkage:decide` (`--undo`, `--note`). Gated like a lookup (tenant, guards, search log with the action only) with `FUZZPHONY_LINK` (clusterOf), `FUZZPHONY_LINK_REVIEW` (queue) and `FUZZPHONY_LINK_DECIDE` (decisions); a viewer from whom a compared field is hidden is refused (the stored output embodies every compared field). Who decided comes from the gate (`user:<id>`, `system:<label>`), never from a parameter; a decision stores what the reviewer saw and salted fingerprints of both rows, and appends a row to a hash-chained decision audit log (who, when, via, previous state; the note is never copied; `dedupe: {notes: false, audit_chain: false}`). Decisions apply at the next dedupe run; `on_change: keep` (default) or `suspend` (a decision on a changed row returns to review with its previous decision); conflicts are explained at decide time ("different" wins). `--dump-grants`: the search role reads `__clusters` and `__review`, the worker role writes the decisions. Doctor: decisions pending, changed, orphan, and the audit chain.
- **Record linkage data protection (experimental, GDPR):** `LinkQuery::forget($key, 'erasure'|'objection', dryRun)` and `fuzzphony:linkage:forget` erase a key from linkage in one transaction: a block list of salted digests that every dedupe run, a run that was running and decisions honour; pairs, review, decisions and membership deleted; audit rows redacted with the chain kept valid; the rest of the cluster re-clustered. `--all --tenant --yes` offboards a tenant (a dry run without `--yes`); the dedupe swap always filters and re-clusters against the current block list. `subjectReport()` / `fuzzphony:linkage:subject` (keys and level names only); new attribute `FUZZPHONY_LINK_ERASE` (no default voter grants it). Retention: `fuzzphony.linkage.retention` (audit 730 days, orphan decisions 30, review 180; guarded against an emptied index and never the last run's queue) with a daily worker job and `fuzzphony:linkage:purge`; `fuzzphony:linkage:erased --export|--import` (MAC-protected, for backup restores; the doctor detects a restore); `fuzzphony:linkage:audit` (verify, anchor); `training.frequent_values` (`enabled`, `floor` >= 20). `fuzzphony.linkage.pepper` (default the kernel secret, never change it once keys are erased) keeps the digests unguessable from a database copy: it is checked on every path that reads the block list and stored as a check value by `fuzzphony:schema --apply`; a forget without a stored check that the role cannot store is refused; the key is a bound parameter and never in statement text; no rotation tool, no row-level security between tenants (documented). See [Record linkage and data protection](docs/linkage-privacy.md).
- **Record linkage audit rows are inserted complete:** the number comes from `__audit_seq` and the hash is computed before the insert; the worker role lost its UPDATE grant on the hash columns (it may only redact the key columns on an erasure); every suspend, forget, unforget and purge is logged too. Run `fuzzphony:schema --apply` and `--dump-grants` again (unreleased branch: no migration).
- **Record linkage retrains itself (experimental):** the worker retrains a profile (per tenant) when the doctor would ask for it (no weights, changed profile, rows 25 % off); `fuzzphony.linkage.retrain` (`interval`, `max_per_day`, `window`, `false` = off), and `fuzzphony:linkage:train <profile> --if-stale` for deploy steps and cron; see [docs/linkage-freshness.md](docs/linkage-freshness.md).
- **Composite ids and watch keys (one block, additive):** an index can be identified by up to 8 columns (`id: [order_id, line_no]`, `idType([...])`, `#[Searchable(id: [...])]`, also a Doctrine composite identifier) and a watch can key on several columns (`SELECT :order_id, :line_no`); every sync mode follows them. A hit's `id` is the canonical text key (`"10|2"`) and the new `Hit::$idParts` the typed parts (`null` for a single-column id; a single-id `Hit` and every single-id index are unchanged); `refresh()` and `reindex --from='10|2'` take the key, and `with()` reads the source row by it (tenant condition and `granted` fields as for a single id). A source of a multi-source index may be composite too (stored as `line:10|2`; the hit's `kind` is `line`, its `id` `10|2`, `idParts` the typed parts). A `many` field or filter of a composite index links its child rows by one column per id part (`many: { key: [tenant_id, order_no], id: [tenant_id, order_no, line_no] }`; `ManyValues::$key` and `$id` are `string|list<string>` now). See [Configuration](docs/configuration.md#tables-with-a-composite-key) and [the write cost](docs/sync.md#the-write-cost-of-a-composite-key).
- **Doctor and wizard know composite keys:** the doctor counts the columns of a composite index's watch queries (one short is an error), checks
  every id part and the unique key of the source table (and its column order), and warns when a key part is a `granted` field or several composite
  indexes watch one table; it warns about `char(n)` and `citext` key parts, counts the source rows with a NULL key part and measures the longest
  encoded key (an error over 2000 bytes; a sample of 100 000 rows without `--deep`); a composite `many` key wants a child index led by all its key columns (any order). `fuzzphony:wizard` finds a composite primary key, takes `--id=a,b`, and its exports keep the composite `id`, `id_type` and watch `key`.
- **`fuzzphony:schema`, `reindex` and `doctor` with no index configured** print "No search index is configured: nothing to do." and exit with code 0.

### Fixed

- **Record linkage review (experimental):** a pair decided while a dedupe run ran no longer stays in the review queue; keys with a
  trailing newline and review cursors with an out-of-range number are refused as `InvalidQuery`; the refusal of a viewer from whom a
  compared field is hidden comes before the rate-limit token and is in the search log; fingerprint values are length-prefixed.

- **`refresh()` of a multi-source index refuses an id its single-column source cannot take** (`order:abc` for an int id) with an
  `InvalidArgument` that does not echo it, instead of failing the whole batch in PostgreSQL with a misleading "run fuzzphony:schema" hint.
- **Refreshing and reindexing a composite-id index is linear in the batch** (a 5000-key batch compared every key with every document):
  a 200 000-row reindex takes about 1.7x the single-id time instead of 25x; single-id indexes are unchanged.
- **A writer with the search role's grants could not write a table watched by a `trigger_level: row` queue index** ("permission denied for table
  fuzzphony_queue": the trigger's `ON CONFLICT` needs `SELECT` on the queue's key columns). `--dump-grants --role=search` now prints
  `SELECT (index_name, doc_id)` on the queue as well; run it again and apply the new line. See [Database roles](docs/roles.md).

### Changed

- **Demo, header:** between 768 and 960 px the brand sits on its own line above the centred links (the search button next to the brand had pushed the links 27 px
  off centre at 900 px); the Ctrl K hint now hides below 1056 px.
- **Demo, runtime:** PostgreSQL `jit=off`, a persistent PDO connection for PHP-FPM, `opcache.jit=disable`, and pages that never search (doctor, observability,
  analytics, benchmark, ERP sync) no longer query the synonym version. Measured on the 20k-row demo stack: typo search with a large-table JIT threshold
  662 / 742 / 487 ms with JIT, 115 / 52 / 44 ms without; observability page 81.6 to 68.6 ms, `/?q=mouse` 31.2 to 20.8 ms; a new connection costs 9.7 ms, a
  persistent one 1.0 ms.

### Documentation

- **New [Production runtime checklist](docs/production.md):** OPcache/preload, classmap, cache warmup, persistent connections or PgBouncer (transaction
  mode for the search), PostgreSQL `jit=off`, worker limits and the measured `batch_size` table (default unchanged).

## [1.0.2] - 2026-11-23

A performance patch for the library (identical results) and fixes to the demo.

### Fixed

- **Demo, Search:** a search that finds nothing still shows how long it took (and "0 products").
- **Demo:** the header shows the logo next to the name, like the browser tab.
- **Demo, ERP Combined tab:** the two panels start their title, tools and list at the same height side by side (a matching tools line on the federated panel), and the note names the kind that is chosen (`kinds('order')`) or says that none is.
- **Demo, Tune:** an example chip clears every filter (a stock or price filter used to stay and hide what the example names), and a note explains when the chosen filters leave no match for the words and the list shows look-alike words, with a button per filter to remove it, one for "only exact words" and one that sets Min relevance just above these look-alike hits.

### Changed

- **Faster facets of a typo-tolerant search whose words need different similarities** (a synonym group such as `tv, television, telly`, words of
  different lengths): the facet that leaves its own filter out looks up such a word's typo matches at its own similarity first, instead of reading
  every row that clears the lowest word's. The counts are the same; a search whose words all need the same runs the statements it always did.

## [1.0.1] - 2026-11-23

A demo patch: the library is unchanged.

### Fixed

- **Demo, Tune:** the filters in force (a category, stock, a price) are shown as removable tokens and are part of the address, so a search no longer finds nothing of what its words name without showing why ([#111](https://github.com/er2es/fuzzphony/issues/111)).

### Changed

- **Demo:** every page keeps its state in the address (only values that differ from the default; one name for one concept: `q`, `category`, `stock`), a reload or a shared link reproduces the page, the filters in force are removable tokens with a "Clear all" on Search, Tune and ERP, the Tune settings and the SQL view are part of the address (old `?query=` and `cat` links still work), the Back button steps through chosen filters, and the Security page has a clear button.

## [1.0.0] - 2026-11-19

The code of 0.12.9: the public API (the 83 types of [the list](docs/architecture.md#public-api), the bundle configuration keys, the console commands and their options) is now stable under [Semantic Versioning](https://semver.org/).

### Changed

- **`fuzzphony:wizard` has long option names only** (`--language`, `--format`, `--write`): its short `-l`, `-f` and `-w` clashed with the same letters in `fuzzphony:search` and `fuzzphony:analytics`; every short option now means the same in every command that has it.

## [0.12.9] - 2026-11-19

### Removed

- **The code that migrated installs of earlier releases** (backfills, legacy names, layout steps); reinstall with `schema --apply` and `reindex`.

### Added

- **`->kinds('person', 'order')` limits a multi-source search to some kinds** (hits, total, facets; also `fuzzphony:search -k person`). It changes
  nothing for a search without it. See [Searching](docs/searching.md#limiting-a-multi-source-search-to-some-kinds).
- **`#[Searchable]` is repeatable:** several indexes over one class, each with its own `name`. See [Configuration](docs/configuration.md#several-indexes).

### Fixed

- **A `schema --apply` that changes nothing takes no lock on the watched tables** (its indexes and triggers are created or dropped only when the catalog
  says so), so it no longer queues behind a long writer and every later write behind itself; an apply that has to wait gives up after 3 s (`lock_timeout`),
  rolls back whole and can simply be run again.
  It also no longer waits for a running worker drain: the watch registration is written only when it differs.
- **The generated functions pin the search path the apply resolved, with `pg_temp` last** (was `SET search_path FROM CURRENT`, which kept `"$user"`):
  a caller's own schema or temporary table can no longer stand in for a source table ([Security](docs/security.md#database-roles)).
- `fuzzphony_watch_install()` pins its search path.
- **An INVALID index left by an interrupted concurrent build is rebuilt by the next `schema --apply`** (`IF NOT EXISTS` kept it forever), and the
  doctor reports a missing or INVALID vocabulary index (it reported OK while every typo lookup read the whole vocabulary).
- **Two `schema --apply` runs at once take turns** instead of failing on a duplicate catalog entry or a deadlock between their concurrent index builds
  (a build that still loses a deadlock waits, drops what it left and tries again), and one that waited for a build that was then cancelled
  rebuilds the index instead of leaving it INVALID.
- **Behind a transaction-pooling PgBouncer** the doctor, its watch coverage check and the apply of a multi-source or `returnable` index no longer
  report false errors or fail: their temporary probe view is created, read and dropped in one transaction.
- A generated SQL literal with a backslash is written as `E'...'`, so it reads the same with `standard_conforming_strings = off`.

### Changed

- The refresh stems each field and normalises each typo-tolerant field once per document instead of twice (same stored values, less write-path work).
- **Demo:** the Combined tab's `site` panel has a kind filter (`kinds()`), a cut-off order number example, a "Two indexes over one entity" wizard sample, and the worker runs with `--memory-limit=128M`.

### Documentation

- The common-word cost in the limitations matches the benchmarks (290 ms at 1 000 000 rows); the 29 text search configurations are the 28 stemmed
  languages and `simple`; two unmeasured timings (trigger-mode `TRUNCATE` resync, vocabulary rebuild) no longer state a number.
- Claim pass: the README's speed and size line now states the measured figures (warm search times, 342 MB sidecar for 500 000 products) instead of "a part of the table", the tenant filter claim says "every search made through the library", and `docs/searching.md`, `docs/sync.md` and the three recipes were checked against the code (no other change needed).

## [0.12.8] - 2026-11-15

### Added

- **`fuzzphony:worker --memory-limit=128M`** stops the worker after the cycle in which its memory use passed the limit (let the supervisor restart it), and SIGQUIT now stops it gracefully like SIGTERM and SIGINT.
- A `code: true` field finds a code whose last part is cut off (`ORD-2025-00003` finds `ORD-2025-000030`): a search that finds nothing runs once more with its last word as a prefix on the code fields the viewer may search, flagged like the zero-result rescue (`correctedFrom`, `correctedTo`, a warning, the `rescued` log flag). Searches with results are unchanged; `rescue.correct_when_empty: false` skips it, and search-as-you-type uses it only when it left the last word as typed (after a hyphen). Federated searches get it per index.

### Changed

- **Typo hits of the word a typo most likely meant rank first:** the did-you-mean lookup now runs before the typo-tolerant statement, and the hits that have the likeliest word (fewest edits, a swap counting as one, then clearly the most documents) score 0.95 for it, above look-alikes (`szaob`: `Szabó` before `Szalai`, `peetr`: `Péter` before `Petra`). No extra statement; the same hits, totals and facets: only the order (and `fuzzySimilarity`) of typo hits changes ([did you mean](docs/searching.md#did-you-mean)).
- A federated search ranks the hits of a rescued index (`correctedFrom`, a typo correction or a cut-off code) after every hit of the indexes that found the typed text itself, whatever their weight; floors still bring them onto the page.
- **Demo:** the page-specific scripts (sequence, tooltip, sync, ILIKE speed bars, countdown) and the live-component script load only on the pages that use them; the ERP sync poll pauses in background tabs.
- **Documentation:** a hero banner, shorter pages (the roadmap and the upgrade guide no longer repeat release history; UPGRADE.md drops the steps before 0.3), the `BUILDX_BAKE_ENTITLEMENTS_FS=0` note wherever the demo is built.

## [0.12.7] - 2026-11-15

### Fixed

- **Changing the order of an index's watches (or removing or inserting one) no longer loses changes** that were logged but not yet drained: the log position is kept per table.
- **Index names that collide with Fuzzphony's shared tables** (`queue`, `meta`, `watches`, `watch_log`, `search_log` and their indexes) are rejected by the definition validator.
- **Two `#[Searchable]` entities with the same index name** are an `InvalidDefinition` naming both (they used to replace each other silently).
- **Sync trigger functions carry a hash of the table**, so `public.t` and `public_t` no longer share one function; a source name with `__` is rejected. Run `fuzzphony:schema --apply`: the old functions and triggers are replaced.
- **`schema --apply` migrates the old sync functions and triggers of 0.12.6 and earlier**, also the TRUNCATE triggers on partitions; dropping such an index removes them too (the insert into the source no longer fails afterwards).
- **Reserved index names** now include `search_log_at` and `watch_log_tbl_xid_w`.
- **Names are checked with an end anchor:** a trailing newline (a YAML block scalar) is no longer accepted in an index, source, field, table or column name.
- **Engine failure and search-log messages carry the exception class and SQLSTATE only**, never the driver text that can hold a row value; the chained `previous` exception keeps class and SQLSTATE only, too; `$dsn` and `$password` of `PdoConnection::fromDsn` are `#[\SensitiveParameter]`.
- **The Live Component evaluates the (rate-limit charged) search before the completions.**
- **`explain()` shows no plan to a tenant actor** of a tenant-scoped index (its row counts span every tenant).
- **A restricted viewer gets the same "Unknown field" warning for a hidden field as for one that does not exist.**

### Changed

- **Cheaper `rank: best` on multi-word searches:** a value that cannot give a cover on its own (no other field holds a query word and the
  value lacks one of the words) is no longer ranked (`fo utca szeged` 20 % and `kossuth lajos utca` 8 % less time); results unchanged,
  other statements byte-identical. See [benchmarks](docs/benchmarks.md#ranking-by-the-best-value-rank-best).

## [0.12.6] - 2026-11-15

### Changed

- **Documentation is shorter** (README, UPGRADE and the long pages under `docs/` lose repetition and release history; headings, options, limits and security rules stay). UPGRADE.md starts with the one-line upgrade: `composer update`, `fuzzphony:schema --apply`, `fuzzphony:reindex <index>` when the doctor asks, `fuzzphony:doctor`.

### Added

- **A test for the code samples of the docs** (`DocSnippetsSyntaxTest`): every PHP block parses, every `use Fuzzphony\...` names a real type, every YAML block parses and a complete index definition validates like the bundle's loader does; `<!-- fragment -->` before a block skips it.
- **`DefinitionProvider`:** index definitions from your own source at runtime (a table, a config service); autoconfigured in Symfony,
  asked once per registry build, never cached by Fuzzphony; a name defined twice is an `InvalidDefinition`. Plain PHP passes
  `[...$provider->definitions()]`. See [configuration](docs/configuration.md#definition-providers).

## [0.12.5] - 2026-11-15

The strict mode can couple a city filter to the address that holds the words (`same_row_as`), `rank: best` ranks each match once, the redundant open-class trigram index is dropped and the table is vacuumed after a backfill, and the demo shows the coupling. Three independent reviews (the coupling, the trigram drop with probes against the real 0.12.4, and their fixes) found no leak. Run `fuzzphony:schema --apply` (UPGRADE has the order); a reindex is needed only to fill the new per-address filter column of an existing index.

### Added

- **A city filter on the same address in the strict mode:** a many filter declared `same_row_as: address` holds, under `manyMatch('single')`, for the address that holds the words (`fő utca` + Eger finds the customer whose Eger address is on Fő utca), and its facet counts what choosing a value shows. Opt-in per filter; run `schema --apply`, then a reindex. See [searching](docs/searching.md#several-values-one-address-manymatch) and [UPGRADE](UPGRADE.md).

### Changed

- **Faster `rank: best`:** each full-text match of an index with a `rank: best` field is ranked once instead of twice for its first 2 000
  matches (5 to 15 % less time on searches with more matches than the window); results unchanged, `rank: whole` indexes untouched.
  See [benchmarks](docs/benchmarks.md#ranking-by-the-best-value-rank-best).
- **Demo, ERP People tab:** the `city` filter of `people` is `same_row_as: address`, so with "One address must match all words" a chosen city is the city of the address that holds the words (`fő utca szeged`: the facet shows Szeged 294, not the 196 people whose Fő utca is elsewhere); the "city filter" line stays in the default mode only. An existing demo volume needs `DEMO_REINDEX=always` once.
- **No duplicate trigram index for restricted viewers:** an index whose `granted` fields are all non-fuzzy no longer builds the open-class
  trigram index (a copy of `fz`, 12 MB at 200 000 rows); `schema --apply` drops it, no reindex. Such viewers now also get the open-class
  full-text index, which the copy kept switched off; results unchanged. See [UPGRADE](UPGRADE.md).
- **Compaction hint after the column backfill:** `schema --apply` runs `VACUUM (ANALYZE)` on a table whose rows it backfilled, reports
  its growth and points to `fuzzphony:reindex` (compacts online); the doctor notes a table still wider than its column map needs. See
  [commands](docs/commands.md#commands).

## [0.12.4] - 2026-11-15

Smaller index tables, proved safe for restricted viewers: a per-field column that holds the same text as another column of the same row is stored empty, and every definition change keeps the hidden-field independence (four independent reviews, a transition matrix of 15 definition changes, a race test against a concurrent refresh). Run `fuzzphony:schema --apply` (UPGRADE has the order and the confirmation); no reindex is needed.

### Changed

- **Smaller index tables:** a per-field column whose value another column holds (`z_` of the primary or the only fuzzy field, `t_` of a one-field index) is stored empty; results and speed unchanged. Run `schema --apply` before deploying (no reindex needed; the space returns at the next reindex); going back to 0.12.3 needs a reindex. See [UPGRADE](UPGRADE.md).
- **Definition changes:** `schema --apply` copies the columns of rows written under another column map back in batches (it asks first; `--force` in non-interactive runs), and the doctor warns while such rows wait; after a downgrade and upgrade the maps are no longer trusted until a reindex. See [UPGRADE](UPGRADE.md).

## [0.12.3] - 2026-11-12

A verified demo: the "Why" and city-filter lines of the ERP People tab work as 0.12.1 described (they never appeared), the demo passed the flows (340/340) and the shots on the default data set, two screenshots are refreshed, and the full mutation run is started once per release instead of monthly. The library is unchanged.

### Fixed

- **CI:** the full mutation run no longer starts monthly; it runs once per release, started on demand. No library change.
- **Demo, ERP People tab:** the "Why" line now shows what 0.12.1 described: in the strict mode ("One address must match all words") it names the one address that holds all the words, and an active city filter adds the line "city filter <city>: <address>". Both were silently dropped (a Twig macro does not see the page variables). When two addresses of a person share a word (two "Fő utca"), the strict Why line still names the address that holds all the words.

## [0.12.2] - 2026-11-12

A patch: the library is unchanged. The full mutation run of 0.12.0 scored 97% covered MSI (12,253 killed, 336 escaped).

### Fixed

- **Demo, ERP People tab:** the city facet links and the "remove the filter" link keep the two switches (*Rank by the best address*, *One address must match all words*); before, clicking another city unchecked them.
- **Mutation badge:** the Stryker Dashboard refuses the report of a full run (HTTP 413: too large), so the badge stayed on an old value. The full run now writes the covered score to `mutation.json` on an unprotected `badges` branch and the README badge reads it (shields.io endpoint).

## [0.12.1] - 2026-11-12

A demo patch: the library is unchanged. Not verified on the final code (the flows and shots, two refreshed screenshots): that follows in 0.12.2.

### Fixed

- **Demo, ERP People tab:** the "Why" line is exact. In *One address must match all words* it names the one address that holds every word ("one address holds all the words: ...") and no longer lists
  addresses that hold only one of the words; an active city filter gets its own line ("city filter Budapest: 1138 Budapest, ...") because the filter holds for any address of the person,
  which may be another one than the address the words matched.

## [0.12.0] - 2026-11-11

Additive on 0.11: a field with several values (`many`) can rank by its best single value and a search can require one value to hold every word, `with()` returns
aliases and many values in one statement, and the demo's People tab shows the difference. Nothing is required of an index that does not opt in; the checklist is in [UPGRADE.md](UPGRADE.md).

### Added

- **`with()` aliases and many values:** `returnable: { url: slug }` returns a column under another name, a `many` field's name returns its values as a `list<string>`, and the whole page is read in one statement. Granted fields stay gated by name and by column ([searching](docs/searching.md#returning-source-fields-with), [UPGRADE](UPGRADE.md)).
- **`many: { rank: best }` and `manyMatch('single')`:** a many field can rank through its best single value and a search can require one value to hold
  every word (typos and as-you-type within the value, exclusions on the whole document). Opt-in per field; `fuzzphony:schema --apply` adds a partial index and a count column, then a reindex writes the counts ([configuration](docs/configuration.md#several-values-per-document-many), [searching](docs/searching.md#several-values-one-address-manymatch)).
- **`ScoreBreakdown::$bestValues`:** with `explainMatches()`, the position of the value each `rank: best` field ranked the hit by ([searching](docs/searching.md#what-matched)).
- **Demo: two switches on the ERP People tab** (*Rank by the best address*, *One address must match all words*) use `rank: best` and `manyMatch('single')` on the demo's `people` index (the address is now one value `zip city, street`); a second index `people_whole` holds the default ranking for the comparison ([demo README](demo/README.md#the-erp-page)).

### Changed

- **The highlight of a `rank: best` field shows the value the hit was ranked by** (its best single value, words of other fields included); other many fields are unchanged ([searching](docs/searching.md#what-matched)).

### Fixed

- **`ScoreBreakdown::$bestValues` and the highlight name a value only when it gave the rank:** a one-value document, a stale count or a field whose best-value rank did not win (several `rank: best` fields: the highest, by field order on a tie) names none, and a hidden field never decides it ([searching](docs/searching.md#what-matched)).
- **`with()` of a many field follows the search's visibility:** a viewer restricted to other fields (`restrictedToFields()`, a guard) no longer gets its values ([security](docs/security.md#returned-fields)).
- **`rank: best` value counts could go stale and rank wrongly:** `schema --apply` now drops the count column of a field that leaves `rank: best` (the doctor warns about a left-over or a count that differs from the values), so switching back never trusts an old count ([configuration](docs/configuration.md#several-values-per-document-many)).
- **A reindex or drain with `rank: best` no longer scans the child table for the counts:** the key column is compared uncast, so its index is used.
- **`schema --apply` no longer drops an index of yours on the values table** (only the `<values>_best_...` indexes of a field that is not `rank: best`).
- **`manyMatch('single')` no longer depends on how many values a document has:** a typo word over a field boundary (`kisanna` for "Kiss" + "Anna utca 1") was kept for a document with one value and dropped for one with two; it is now never held by one value ([searching](docs/searching.md#several-values-one-address-manymatch)).
- **`manyMatch('single')` with several fields no longer reads every combination of their values:** only the values that hold a word of the query take part (same results), and at most 3 fields are checked together (more: `InvalidQuery`, name the fields) ([searching](docs/searching.md#several-values-one-address-manymatch)).
- **Docs:** the search role's `SELECT` on a child or values table covers the whole table ([roles](docs/roles.md#the-matrix)).

## [0.11.1] - 2026-11-04

A demo patch: the library is unchanged.

### Added

- **Demo: a search box in the header of every page** that searches every index of the demo at once (people, companies, orders, the catalogue, the intranet notes and the products of the page's language) with `Fuzzphony::federated()`, weights and `atLeast` floors; results grouped per index with hit counts and an "all N in ..." link; opened with Ctrl/Cmd+K, or `/` on a page without a search field ([demo README](demo/README.md#the-search-box-in-the-header), [screenshot](docs/screenshots.md#the-search-box-in-the-header)).

## [0.11.0] - 2026-11-04

Several sources, additive: nothing breaks and existing indexes need nothing (an index that gains a source or a `many` field needs `fuzzphony:schema --apply` and a reindex). One index can now read several tables, a field can hold several values, a search can return source fields, and the demo shows it on an ERP data set. The review of the new code found and fixed the entries under **Fixed**.

### Added

- **Index definition classes:** `#[AsIndexDefinition('products_admin', entity: Product::class)]` on a class with `build(IndexBuilder): void` gives an entity (or a legacy table)
  several indexes; found as Symfony services or given by class name to `Fuzzphony::postgres()`, cached like attribute indexes ([Configuration](docs/configuration.md#definition-classes)).
- **Multi-source indexes:** `sources:` (YAML), `->source()` / `->sourceFromTable()` (builder, definition classes) put several `SELECT`s into one index with shared fields, one ranking,
  per-source watches, entity and id type; hits carry `kind` and a typed `id`; `fuzzphony:reindex --source=` rebuilds one source ([Configuration](docs/configuration.md#several-sources-in-one-index)).
- **`Hit::$index`** names the index of a hit (`kind` is the source inside it); **`EntityLoader::loadHits()`** loads mixed hits, one query per entity class, in rank order ([Integrations](docs/integrations.md#loading-mixed-results)).
- **Doctor `Watches` check:** a table the source reads that no watch covers is a warning with a watch to adapt (found through the database's dependency catalog); `fuzzphony:doctor --fail-on=warning` fails CI on it ([Sync](docs/sync.md#the-doctor-finds-the-tables-you-forgot-to-watch)).
- **Operational metrics:** gauges for the change log (size, age, quarantined rows) and the queue (failing items, oldest age), and `source`-labelled counters for multi-source rebuilds ([Observability](docs/observability.md)).
- **Federated floors:** `->index('articles', atLeast: 3)` guarantees an index its best hits on the first page, so a heavily weighted index cannot crowd it out; `weight` must be finite ([Federated search](docs/searching.md#federated-search)).
- **Returned source fields:** `returnable: [title, slug]` on an index (or on each source) and `->with('title', 'slug')` on a search fill `Hit::$data` from the source row, one extra statement per source, only when asked; a `granted` field only for actors who hold it ([Searching](docs/searching.md#returning-source-fields-with)).
- **Several values per document:** `many: { from: address, key: customer_id, column: city }` on a field or a string filter reads the values from a child table (one row each, at most `limit`); search finds a customer by any value, filters and facets count documents, `explainMatches()` says which value matched, the doctor names documents over the limit, and the child table's sync is derived. Run `schema --apply` and a reindex for such an index ([Configuration](docs/configuration.md#several-values-per-document-many)).
- **`FuzzphonySearchFilter`** takes `index:` to search a named index; `fuzzphony:doctor` shows where each definition came from.

### Changed

- **Demo:** the ERP page (`/erp`): a search box each for people, companies and orders, a combined box (multi-source index against a federated search), a sync demonstration (move an address, see which indexes refreshed; the app role gets `UPDATE (city)` on `erp_address` only) and a second Config wizard sample (`?sample=erp`) ([demo README](demo/README.md#the-erp-page)).
- **Demo:** an ERP data set of about 520 000 rows (`DEMO_ERP=0` leaves the tables empty) with the indexes `people` (a definition class), `companies`, `orders` and the multi-source `site` ([demo README](demo/README.md#the-erp-data-set)).
- **Federated results:** `Hit::$index` is the index; `Hit::$kind` is the source inside it (the same as the index name for single-source indexes) ([UPGRADE](UPGRADE.md)).

### Fixed

- **Demo ERP:** the results of a tab without a facet column (Companies) took a narrow column and wrapped letter by letter; the `Created` select now has the spacing of the other form rows.
- **Doctor:** the `Shared change log` check is an error when a watched table does not exist or is not on the search path (the drain then fails on every run and only the database log said so); a schema-qualified watch (`schema.table`) is drained whatever the session's search path ([Sync](docs/sync.md)).
- **Bundle:** a discovery cache that cannot be written (read-only `cache.system` directory) no longer fails or logs "Failed to save key" on every request; `cache:warmup` now fills it in prod, so an immutable image needs no change.
- **Doctor:** the `Field columns` and filter checks no longer report a `many` field or filter as missing from the source query (its values come from the child table).
- **Returned fields:** a `returnable` column that a `granted` field reads under another name (`field('pay', column: 'salary', granted: 'ROLE_HR')`) was returned by `with()` to viewers without the grant; it is now gated by that field ([Security](docs/security.md#returned-fields)).
- **Sync `orm`:** a flush refreshed only the first index of an entity class; every index that reads the class (a second index of the entity, a multi-source index with the class as a source entity) is now refreshed ([Sync](docs/sync.md)).
- **Docs:** [Security](docs/security.md#returned-fields) says that `with()` returns the current row of a hit, so between a change and the next sync only the tenant is re-checked.
- **Several values (`many`):** `!=` and `NOT IN` on a `many` filter are refused with an `InvalidQuery` (only the first `limit` values are stored, so a document whose value lies past it passed the negation); `=`, `IN` and the null checks are unchanged ([Configuration](docs/configuration.md#several-values-per-document-many)).
- **Multi-source indexes:** `EntityLoader::load()` and `FuzzphonySearchFilter` looked up the ids of hits of every kind as ids of the one entity (a `post:2` hit loaded the entity with id 2, possibly another tenant's row); they now use only the hits of the sources that read the entity class.

## [0.10.1] - 2026-11-03

A patch release: the benchmark workflow works again and `explainMatches()` explains short words, plus test hardening.

### Fixed

- **The Benchmark workflow** passes a field-restricting guard and searches as the system, as the 0.10 rule for `granted` fields requires (`benchmarks/run.php`).
- **`explainMatches()`** names the typo match of a synonym alternative, so a hit found through a word shorter than `typo.min_length` (`tv` matched through `telly`) is explained ([Searching](docs/searching.md)).
- **Test hardening:** exact-output tests for the role grants and the doctor's privilege messages, the search gate's tenant rule and log counts, the worker's stop and deadline handling, `QueryFile` paths and the client IP buckets.

## [0.10.0] - 2026-11-03

The breaking release, gathered in one round so that 0.11 and 1.0 do not have to change the API again. The engine is sturdier (a mandatory schema apply, one
trigger set and one change log per watched table, a worker that isolates unreadable rows), the API is smaller and safer (77 public types, a search always runs
as someone, grouped thresholds, renamed methods) and a custom frontend gets what it needs (`toArray()`/JSON, `explainMatches()`, `logSearch()`, database roles).
Start with the checklist in [UPGRADE](UPGRADE.md). The demo follows the new API and runs on Symfony UX 3.6.

### Breaking

- **A search that names no actor runs as the application's current user.** Anonymous (CLI, worker, no token) hides `granted` fields; full access is the visible `->asSystem()`
  (logged as `(system)`). A `granted` field without `authorization.enabled` fails the build and the doctor ([UPGRADE](UPGRADE.md)).
- **`restrictedToFields()` only narrows;** `Hit::$kind` and a typed `Hit::$id` replace `FederatedHit` (`mergedScore` on the hit).
- **Thresholds are four named groups** (`relevance`, `typo`, `rescue`, `limits`); the flat names fail with the new key in the message ([UPGRADE](UPGRADE.md)).
- **`Fuzzphony::suggest()` is `complete()`, `useSuggestion` is `useDidYouMean`, `--suggest` is `--complete`** (no aliases).
- **The public API is 77 types:** the engine contract, the wizard's parts, the registry and the container types are `@internal`; `Fuzzphony::postgres()`, `wizard()`,
  `resetCaches()` and the optional `Engine` interfaces folded into `Engine` and `Connection` ([Public API](docs/architecture.md#public-api)).
- **`fuzzphony:schema --apply` is mandatory after the upgrade:** a missing `tsv_capped`, `actor_ip` or `rescued` column throws `SchemaNotApplied`; the no-column fallbacks are gone.
- **Index objects are named `fuzzphony_<index>__<kind>`** (no collision between `products_open` and the open-class objects of `products`); the apply renames them online.
- **One trigger set and one change log per watched table** (`queue` sync): queue rows appear when the worker drains the log; roles need `INSERT` on `fuzzphony_watch_log`
  ([Sync](docs/sync.md#one-trigger-per-table-one-change-log)).
- **A search inside your own transaction runs under one savepoint** (`fuzzphony_search`); the worker prints only the exception class and SQLSTATE of a failure.
- **The wizard's YAML writes lists as sequences** and multi-line texts exactly.

- **An actor with a tenant never searches another tenant.** A `forTenant()` naming a different tenant (also for the current user) throws `AccessDenied`, whatever the order of
  `asActor()` and `forTenant()`; `asSystem()` is the way across ([UPGRADE](UPGRADE.md), [multi-tenancy](docs/multi-tenancy.md)).
- **A `granted` field needs a guard that can restrict fields** (`FieldRestrictingGuard`, which the authorization guard is); a rate limit alone no longer satisfies `Fuzzphony::postgres()`.
  The public API grows to 77 types.

### Added

- **Database roles:** `fuzzphony:schema --dump-grants`, `fuzzphony.connections` (`worker`, `admin`) and a doctor **Privileges** check ([Database roles](docs/roles.md)).
- **`Fuzzphony::indexes()` and `definition()`:** the registered index names and one `IndexDefinition`, so no code needs the `@internal` registry.
- **`SearchResult::$correctedTo`, `rescued` in the search log, `Fuzzphony::logSearch()`** (record a search without running it), **`toArray()`/JSON** for results, hits and facets, and the opt-in
  **`->explainMatches()`** (`Hit::$matches`) ([searching](docs/searching.md#what-matched), [analytics](docs/analytics.md)).
- **`code: true` on a field:** `INV-001`, `INV001`, `inv-001` and `001` find their row; run `fuzzphony:schema --apply` and `fuzzphony:reindex` ([Codes and numbers](docs/searching.md#codes-and-numbers)).
- **`source: { query_file: sql/catalog.sql }`** and `->fromQueryFile()`: the source query from a file inside the project ([Configuration](docs/configuration.md#the-source-query-from-a-file)).
- **A worker batch that fails on the data is split:** only the ids that fail on their own stay queued (attempts, error class, SQLSTATE, back-off); the doctor names them
  ([limitations](docs/limitations.md#one-unreadable-document-does-not-stop-its-indexs-queue)).

### Changed

- **Demo:** the catalogue pages search `->asSystem()`, the Security page compares `asActor()`, anonymous and `asSystem()` calls, Analytics marks rescued searches, the Relevance "why" lines come
  from `explainMatches()`, and the app uses only the public API. Symfony UX Live and Twig Components 3.6.
- **A bulk `UPDATE` of 20 000 rows on a table watched by 4 indexes takes 120 ms instead of 734 ms** (numbers in [benchmarks](docs/benchmarks.md)).

### Fixed

- **The worker role can no longer make the admin drop an application's trigger or function:** it holds `UPDATE (cur_xid)` only on `fuzzphony_watches`, the install function derives
  the trigger function from the table (a hash keeps `public.x` and `public_x` apart, they used to collide) and removes only its own triggers.
- **A failed rebuild stores the class and SQLSTATE, not the driver message** (it carried source row values); the `fuzzphony:reindex` command prints summaries of wrapped database failures.
- **A forged or buggy change-log row with an unusable key no longer stops the sync of every index:** it is skipped and counted, and the doctor reports it
  ([sync](docs/sync.md#one-trigger-per-table-one-change-log)).
- **`Fuzzphony::logSearch()` takes `forTenant:`** (`system: true` on a tenant-scoped index used to throw); `fuzzphony:search --complete` applies `--user`/`--tenant`; a missing query file and
  one outside the project give the same message.
- **`fuzzphony:schema --apply` no longer locks tables it does not change:** a column is added only when the catalog says it is missing (it took an `ACCESS EXCLUSIVE` lock on the sidecar,
  the meta table and the log on every apply).
- **A typo-tolerant search that fails inside your transaction leaves it usable on PDO too** (as on DBAL).
- **Bulk `UPDATE`s on a watched table no longer degrade after a single-row write on the same connection**, and one forged log key no longer slows the whole drain down (unusable keys are found once, set-based).
- **The doctor finds the triggers and primary key of a mixed-case table, the operator summary hides the message of any non-Fuzzphony exception, and the privilege check tolerates a not yet applied column.**

## [0.9.13] - 2026-11-02

Demo-only release: no change to the library behaviour (documentation of the bundle defaults only).

### Changed

- **Demo: the benchmark shows hit counts in green, zero in red**, in both the ILIKE and the Fuzzphony column.
- **Demo: Tune's "Start from" row stays on one line** from 320 px wide; if it ever does not fit, the whole chip group wraps under the label.
- **Docs: the bundle defaults say why they are what they are** ([Bundle configuration](docs/configuration.md#bundle-configuration)): worker batch and idle sleep,
  ORM sync, search log, rate limit, authorization.

## [0.9.12] - 2026-10-30

Demo-only release: no change to the library.

### Changed

- **Demo: Tune starts with `projector`**, twelve products that differ in title match, popularity, age, price and stock, so every ranking slider visibly reorders
  or shrinks the list; example chips add `hedphones` (typos) and `mouse` (the candidate limit in the total), and the tooltips use the same examples.
- **Demo: the Config wizard has a sample configuration** ("Load the sample configuration"): a complete definition of the catalogue as YAML, builder and
  attributes, with a note per part; Tune starts from its profile and thresholds ("Start from: sample").

## [0.9.11] - 2026-10-29

Patch release: a ranking fix for searches made as you type.

### Fixed

- **The exact-title and prefix bonuses now apply to searches made with `asYouType()`** (the home search, completions-as-you-type): their text was built from the
  as-you-type expansion and never matched a title; rankings of such searches change: a title equal to what was typed now ranks first, as documented.

### Behaviour change

- Rankings of `asYouType()` searches change, see **Fixed** above and [UPGRADE.md](UPGRADE.md).

## [0.9.10] - 2026-10-29

Demo-only release: no change to the library.

### Added

- **Demo: an info icon next to every control of the Tune page** opens a tooltip with what the setting does and an example from the catalogue (hover, focus or tap;
  Escape closes it; usable by keyboard and screen reader, readable in both colour schemes, inside the window on a phone).
- **Demo: a System / Light / Dark switch, a footer with the version, and a "Why" line on the Relevance page.** The switch is in the toolbar (the choice is kept per visitor and applied before the first paint); the footer shows the Fuzzphony version read at run time (`\Composer\InstalledVersions`, or the newest CHANGELOG release where Composer only knows `dev-main`) with links to the docs, GitHub and this changelog; every Relevance row says which field matched and how, with the word pair and similarity of typo-found rows, and the highlight now also marks the brand and category. See [demo/README.md](demo/README.md).

### Changed

- **Demo: the top menu is centred on the page at every width, and the footer sits at the bottom of the window on short pages** (an empty home page, an error page) and below the content on long ones.

### Fixed

- **Demo: a language switch on the Languages page drops the old query** (the chips link to `?lang=xx` only; the box is empty and shows that language's examples).
- **Demo: emptying a search box removes `q` from the address on every page with one**, so a reload or a shared link no longer brings the old search back.

## [0.9.9] - 2026-10-29

The review-fix round before the API round: a restricted viewer's search on words common in hidden fields is fast again (open-class indexes), the typo-tolerant branch is cheap again for everyone (`hedphones` 354 -> 51 ms at 200k), the engine is split into services, and the demo and the CI were reworked. Run `fuzzphony:schema --apply` on indexes with a `granted` field (see [UPGRADE.md](UPGRADE.md)); nothing else is required. Strict YAML/array validation, the stricter `granted` check and some result changes for restricted and capped searches are listed under Behaviour change.

### Added

- **A restricted viewer's search is fast when the fields it cannot see are full of the words searched.** An index with a `granted` field gets two indexes over its open
  fields (`fuzzphony:schema --apply`, concurrent; the doctor reports them); a viewer who holds none of the granted fields looks its words up there. Results unchanged;
  run the schema command and restart workers; after you change which fields are `granted`, run it again (it replaces the indexes, dropping the old `CONCURRENTLY`; the doctor reports the old ones as stale, also with long index names) ([UPGRADE](UPGRADE.md), [limitations](docs/limitations.md#a-restricted-viewers-very-common-word-in-a-hidden-typo-tolerant-field)).
- **Demo: a "Showing results for ..." bar for the zero-result rescue.** The search page shows a calm notice above the results of a text that found nothing and was answered by the rescue (`mpuse` finds `mouse`): *Showing results for `(mouse OR mice)`* with a link *Search for "mpuse" instead* (`?q=mpuse&exact=1`, searched with `thresholds(['rescue_empty' => false])`). `correctedFrom` and `interpretedAs` are escaped by Twig, the bar is part of the results fragment the live search replaces, and the rescue's warning is not repeated. The page searches as you type, which the library never rescues, so for a search the visitor means (a page load, Enter, a chip, a link, or typing that has settled: the 1.5 s of the search log's silent repeat) it runs a second, finished-text search when the first finds nothing; while the visitor is still typing there is no bar (the first search is a probe, never logged; the log keeps the typed text with the rescued hits, so the Analytics page no longer lists `mpuse` under "Found nothing"). The Relevance and Synonyms pages switch the rescue off (they show what each rule finds), Observability shows the `fuzzphony.search.rescued` counter. `demo/tools/flows.mjs` has more checks (see demo/README.md), `demo/tools/shots.mjs` two more pages (`home-rescue`, `home-exact`), new screenshot in [docs/screenshots.md](docs/screenshots.md). See [demo/README.md](demo/README.md).

### Behaviour change

- **`granted` in YAML or an array must be a non-empty string.** `granted: ~`, a key without a value, a list of roles, `false` or an empty string used to load as an open field or an always-hidden one; they now fail with an `InvalidDefinition` naming the field. Remove the key to leave a field open ([UPGRADE](UPGRADE.md)).
- **A restricted viewer's typo candidates no longer depend on the fields it cannot see.** Prefix typos (`mouse*`), words that grow in normalisation (`ßßßab`) and the work budget of the typo selection (it counts the uncompressed size of the visible text) are looked up and counted from the fields the viewer may see; a viewer who may see every typo-tolerant field gets the unrestricted lookup.

### Fixed

- **`fuzzphony:schema --apply` as a role that cannot create triggers on a watched table says so** (the table, that it needs ownership or the `TRIGGER` privilege, and that `sync: manual` works without) instead of a raw `permission denied`; still exit code 1, nothing applied ([docs](docs/sync.md#a-database-where-you-cannot-create-triggers)).
- **`EntityLoader` and `FuzzphonySearchFilter` skip hits whose id cannot be an id of the entity** (a string such as `article-1` for an integer key) instead of failing with `invalid input syntax for type integer`; still one query, same order ([docs](docs/integrations.md#doctrine)).
- **A restricted viewer's prefix typo search (`mouse*`) no longer depends on the text of the fields it cannot see.** Its candidates were looked up at a stricter similarity than the recheck used for a prefix, so a document of an allowed field was found only when a hidden field also matched. Other searches are unchanged.
- **The doctor's `Sync queue` check says "1 item" / "N items"** (it wrote "item(s)").
- **A failed flush no longer leaks its ids into the next one (`sync: orm`).** `OrmSyncListener` kept what a failed flush had collected (Doctrine closes that manager and never calls `postFlush`) and refreshed it with the next successful flush; ids collected by a closed manager are now dropped.
- **A refused `suggest()` is recorded in the search log like a refused search, and `suggest()` cuts the text at `max_query_length`** (256 by default; it cut at a fixed 100 characters). A completion of a text between 101 and 256 characters now uses all of it.
- **The search log and the rate limit read a client address the same way.** `1.2.3.4:80`, `[2001:db8::1]:443`, ` 1.2.3.4` and `fe80::1%eth0` were limited as the address they carry but stored as nothing; the log now stores that address too (masked or full as configured). Nothing else that is stored changes.
- **Long synonym lists cost less, results unchanged.** Phrase members of plain words skip the query parser, a `Synonyms` object is checked once, and the list prepared by `stemSynonyms()` carries its lookup table (20 000 entries: table 600 -> 190 ms, registry 210 -> 130 ms, cached prepared list 330 -> about 10 ms).
- **`fuzzphony:search` no longer writes to the search log by default; `--log` opts in.** With `--user alice --tenant 7` an operator's test search was logged as if Alice had searched, which polluted the zero-result report and the audit trail.
- **The search text is no longer passed to the metrics collector.** The engine put the visitor's raw text as a `query` label on `fuzzphony.search.took_ms`, `.fallback` and `.rescued`, past `search_log.redact`; only the bundled collectors dropped it. Metrics now carry `index` only, and `LoggingMetricsCollector`'s `logQueryText` option is gone.
- **Errors name the right thing.** A typo in a per-query `->thresholds()` / `->ranking()` (and so in `fuzzphony:search --threshold min_scor=1`, `--rank-profile`, `--facet`) is an `InvalidQuery` naming the index, and the command prints it instead of a stack trace; thresholds and ranking-profile errors in YAML name the real index (not `thresholds` / `ranking`). The 403 response no longer repeats the index name.
- **`SearchRefused` is the common interface of `AccessDenied`, `ActorRequired` and `RateLimited`** (each keeps its parent, so `catch (InvalidQuery)` still catches `ActorRequired`); `RebuildAlreadyRunning` is now a `\RuntimeException` (was `\InvalidArgumentException`).
- **A per-query `->ranking(['label_weights' => ['C' => 0.5]])` keeps the profile's other label weights** (it replaced the map and refilled the rest with the library defaults, so a profile with its own `A`/`B` lost them). Searches that name label weights per query may rank differently; no other search changes.
- **The wizard's builder export keeps the thresholds and the `label_weights` of a profile; `--format=attributes` falls back to YAML for an index with profiles or thresholds.** Attributes have no place for them, so the attribute exporter now says so (`supports()` is false) instead of dropping them silently.
- **YAML (and array) index definitions are validated strictly.** Unknown keys at every level (field, filter, source, watch, with a "did you mean"), `fuzzy: "false"` (a string where a boolean belongs), `fields: [a, b]`, an unknown `class` and, in an override of an attribute index, `fields`/`filters`/`source`/`id_type`/`class` now fail with an `InvalidDefinition` that lists every problem; thresholds and profile errors name the real index.
- **`fuzzphony:worker` honours SIGTERM and `--time-limit` while a queue never runs dry, and neither a busy nor a failing index starves the others.** The drain loop checks both after every batch, each index takes turns of at most 10 batches, and a queue that cannot be processed is reported, retried after a back-off and does not stop the other indexes.
- **A page past `candidate_limit` is served by the typo-tolerant branch and by filter-only listings** as it was by the full-text branch (`hedphones`, offset 2000, found nothing).
- **`the who -rock` searches `the who` and excludes `rock`, instead of returning "everything but rock".** A query of stop words only (at most three, each at least `fuzzy_min_length` letters, on an index with typo tolerance and not `fuzzy_mode: never`) is searched on the typo-tolerant branch since 0.9.7, but a top-level AND of stop words with exclusions (`the who -rock`, `the who -(rock OR roll)`) was not: PostgreSQL dropped the stop words from the full-text query and what was left was a pure exclusion, so every document without `rock` came back. Now the exclusions apply as for any query (an excluded stop word still excludes nothing; restricted viewers and tenants are bound as before). Every other query is unchanged, byte for byte: one with a real word, one with an OR at the top level or an OR or an exclusion inside a positive group (`the OR -rock`, `(the -rock) OR who`), `fuzzy_mode: never`, an index without a typo-tolerant field.

### Changed

- **Docs: a new section "Joins, several tables and several indexes"** in [docs/configuration.md](docs/configuration.md#joins-several-tables-and-several-indexes): where a join and its `watch` go, several (overlapping) indexes with federated search, a `UNION ALL` index, composite keys and a database without trigger rights.
- **A filtered search with a facet on the same filter is faster.** The page and that facet now come from one scan instead of two; results are identical.
- **Internal restructuring, no behaviour change.** `PostgresEngine` is split into services, a facet is counted by one statement form, and the bundle's `loadExtension()` into steps; nothing public changes.
- **Demo: the rescue and the search page.** A text that finds nothing is rescued at once (no "Nothing found" flash, no waiting for the typing to settle); the
  bar names the corrected word; a found search is logged after the response, not by a second run before it; the Speed view opens at once.
- **Demo: accessibility and the Security page.** One short status line instead of a live results region, the full combobox pattern in the dropdown, a
  readable phone menu, focusable scrolling tables, 24 px targets; the Security page opens on Ada, with a select on phones. `shots.mjs` has a tablet width and runs axe everywhere.
- **Demo: Analytics and errors.** Relevance and Synonyms no longer log searches, capped totals read `2,000+`, the log-table hint appears only for a missing table or column,
  and a stopped database shows the demo's own error page after at most a few seconds.
- **`fuzzphony:schema --apply` reminds you to restart long-running processes when it added a `tsv_capped` or `actor_ip` column to an existing table** (the engine looks those columns up once per process), and the doctor's warnings about the missing columns say the same.
- **An exact word is never ranked below its look-alikes in a capped typo search.** A full-text match outside the first typo candidates keeps its typo score (`mousse` lists the three `mousse cake` documents first); a restricted viewer's typo candidates are the best by the page's sort key, within a work budget, so a hidden field never decides them.
- **The facet counts of a capped search are taken over the very candidates the hits come from** (the best `candidate_limit` documents), so they no longer vary with a hidden field's size; they are still lower bounds (`120+`). A filter-only listing counts the first `candidate_limit` documents by id.
- **A short text is highlighted whole**, found strictly or by typo tolerance alike (`Ergonomic mouse 1001` keeps its model number); a long text is still cut into up to two fragments.
- **"Did you mean", the zero-result rescue and the typo highlight know swapped letters**: `mosue` suggests and marks `mouse` (a swap is one edit), and the rescue's second search no longer runs the relaxation and the suggestion it throws away.

## [0.9.8] - 2026-10-22

The round before the API review: the best match of a very common word is no longer lost above `candidate_limit`, a rate limit for anonymous visitors by IP, typo tolerance for swapped letters, a zero-result rescue, and phrases after a very long field. Run `fuzzphony:schema --apply` and `fuzzphony:reindex` ([UPGRADE.md](UPGRADE.md)).

### Breaking

- **`SearchResult::hasMore()` and `FederatedResult::hasMore()` are false at the last page of the candidates** (they were true whenever the total was a lower bound), and never true from 10 000 hits on. A pager that followed it stops at `candidate_limit` hits; a page asked for directly is still served.

### Behaviour change

- **The zero-result rescue is on by default** (`rescue_empty: false` switches it off): a search that finds nothing and has a word with exactly one vocabulary word one edit away is answered with the corrected search, so an empty result may now be a non-empty one. See `correctedFrom` below.
- **Capped searches rank the best matches, not the first ones found.** When a word matches more documents than `candidate_limit`, the candidates are the best by the page's own sort key; the hits, order and scores of such a search change (for the better), equal scores come in id order. Searches under the limit are unchanged. [Ranking](docs/ranking.md#which-candidates-are-ranked).

### Added

- **A rate limit for anonymous visitors by client IP: `fuzzphony.rate_limit.per: ip`.** The bundle keys the limiter on `Request::getClientIp()` (so `trusted_proxies` applies; an IPv6 address is its /64), prepends a default limiter of 600 searches a minute, and refuses with `RateLimited` (429). [Security](docs/security.md#limiting-anonymous-visitors-by-ip).
- **`SearchResult::$correctedFrom` and `Thresholds::$rescueEmpty`.** The first holds the visitor's text when the rescue answered; `interpretedAs` shows the corrected query and a warning says so. [Zero-result rescue](docs/searching.md#zero-result-rescue).

### Fixed

- **An unrestricted search no longer loses a document after a very long field.** A phrase or a field-scoped word of a field that follows a field of more than about 16 000 words was not found (tsvector positions are capped at 16 383). New optional sidecar column `tsv_capped`: `fuzzphony:schema --apply`, then `fuzzphony:reindex`; the doctor warns while documents lack it. [Limitations](docs/limitations.md#very-long-texts-limit-where-a-phrase-is-found).
- **Typo tolerance for two swapped letters (`mosue` finds `mouse`)** for words of 4 to 15 letters, ranked below exact hits. [Typo tolerance](docs/searching.md#typo-tolerance).
- **"Did you mean" (and the rescue) finds the candidates of a short word:** the similarity a vocabulary word needs went from 0.3 to 0.25 (`laxp` now suggests `lamp`).

### Changed

- **Pages past `candidate_limit` are exact** (the window is `max(candidate_limit, offset + limit)`, at most 10 000) and `candidate_limit` is the minimum of the window.
- **Restricted viewers:** the best candidates are chosen from the allowed fields only, so a hidden field never decides them.
- **Costs:** a search under the limit costs what it did; a capped one-word search costs about 1 microsecond per scanned match, bounded by a scan budget of 100 000 matches. Numbers: [Benchmarks](docs/benchmarks.md#common-words).

## [0.9.7] - 2026-10-21

Small fixes, one of them a security fix for restricted viewers. Results of every query that worked before are unchanged. Nothing to do on upgrade ([UPGRADE.md](UPGRADE.md)).

### Fixed

- **Security: a restricted viewer's phrase or field-scoped word match no longer depends on the length of a hidden field.** A hidden field of more than about 16 000 words in front of an allowed one changed whether a phrase matched, which told the viewer the hidden field was that long. The lookup is now the AND of the words and the allowed fields' own columns decide.
- **A hit found only by typo tolerance has its mistyped words highlighted** (`hedphones` shows `Wireless <mark>Headphones</mark>`); still HTML-escaped with only `<mark>` added, and bounded per page. [Highlighting](docs/searching.md#highlighting).
- **A restricted viewer's exact phrase may span two allowed fields,** as it does for an unrestricted search; a hidden field never takes part.
- **A query made only of stop words finds something** (`the who` on `english`), on the typo-tolerant branch, at most three stop words. [Limitations](docs/limitations.md#stop-words-are-ignored-and-only-a-query-of-nothing-else-finds-them).

### Changed

- **A typo-tolerant search runs in one transaction instead of one per statement:** 6 to 8 round trips fewer, same results.
- **The did-you-mean lookup no longer checks on every search that the vocabulary table exists** (a positive answer is kept per process; `resetCaches()` forgets it).

## [0.9.6] - 2026-10-21

Who searched what, the documentation round and a reviewed list of known limitations. Nothing breaks; one optional step, `fuzzphony:schema --apply`, to store the client IP ([UPGRADE.md](UPGRADE.md)).

### Added

- **Guide [Migrating from `LIKE`](docs/migrating-from-like.md)** and **three recipes** ([docs/recipes](docs/recipes): admin panel, shop, multi-tenant SaaS), with code that runs in the test suite, and a documentation index ([docs/README.md](docs/README.md)).
- **A link check for the documentation** (`php tools/check-docs-links.php`, the `docs-links` workflow).
- **`SearchAnalytics::recentSearches()` and `fuzzphony:analytics --recent`:** the latest logged searches, newest first, with user, tenant, status and (optionally) client IP; follows the tenant rule of the other reports. Personal data: [Analytics](docs/analytics.md#privacy-the-log-is-personal-data).
- **`fuzzphony.search_log.ip: off|masked|full`** (default `off`) stores the client address (nullable column `actor_ip`, added by `schema --apply`); anything that is not an IP address is never stored. [The client IP](docs/analytics.md#the-client-ip).
- **Demo: "Who searched what"** on the Analytics page, and the Security page's searches are now logged.

### Changed

- **The registry cache serves web requests only:** console commands and workers always discover entities fresh, so `schema --apply` before `cache:clear` no longer uses stale definitions.
- **`PostgresEngine::resetCaches()`** (`@internal`) forgets the process caches of stop words and synonyms.
- [Known limitations](docs/limitations.md) reviewed against the code and grouped by topic; a synonym member of one long word is cut at 256 characters like any other.

## [0.9.5] - 2026-10-20

The performance round, a fix for the Doctrine ORM wiring, and Symfony 8.0 leaves the supported versions ([UPGRADE.md](UPGRADE.md)).

### Breaking

- **Symfony 8.0 is no longer supported** (`^7.4 || ^8.1`): every 8.0.x is affected by `symfony/yaml` advisories and no longer receives fixes. Use 8.1 or stay on the 7.4 LTS.

### Changed

- **Fewer database round trips per search:** a plain search 5 to 1, a typo-tolerant one 35 to 14, two facets 15 to 3, same results. `PdoConnection` skips PDO's server-side prepare on `pdo_pgsql` (your own statements are untouched). [Benchmarks](docs/benchmarks.md#round-trips).
- **Facets share one statement** when they count the search's own candidates (`explain()` labels it `facet: color, size`); a facet with a condition on its own filter keeps its statement.
- **A faster registry in production:** discovered definitions are kept in `cache.system` (`cache:clear` drops them; run it after editing `#[Searchable]`).
- **Docs:** the Symfony rate limiter's filesystem pool is slow; use an APCu or Redis `cache_pool` ([Security](docs/security.md#the-rate-limit)). Development dependency PHPUnit `^13.0`.

### Fixed

- **Doctrine ORM wiring in a real Symfony kernel:** `#[Searchable]` discovery, `EntityLoader` and the ORM sync listener were never registered in an application because the bundle asked for the extension too early. They now are; remove hand-registered duplicates ([UPGRADE.md](UPGRADE.md)).

## [0.9.4] - 2026-10-14

No upgrade steps. The repository is now one Composer package (`fuzzphony/fuzzphony`), and some dead code is gone.

### Changed

- Dead and redundant code removed (no behaviour change, no API change): the `relaxed: ` prefix on the `browse` statement (a relaxed search never browses) and a no-op `array_diff_key()` in the did-you-mean lookup (`PostgresEngine`); an unreachable default and an unreachable `null` check in the fuzzy query compiler; the `null` arm of the YAML exporter (the exported array holds no `null`); the redundant `array_values()` in `SearchQuery::highlight()` and `facets()` (`copy()` already normalises the lists); a guard in `fuzzphony:wizard` that could not be false. `AuthorizationGuard::check()` now says why it ignores `$charge`.
- **One Composer package.** The repository is published as `fuzzphony/fuzzphony` only: the `replace` block (`fuzzphony/core`, `postgres-engine`, `doctrine-bridge`, `symfony-bundle`), the dev dependency `symplify/monorepo-builder`, the four `src/*/composer.json` files and the `split.yml` workflow (it targeted split repositories that never existed) are removed. `docs/architecture.md` now describes `Core`, `Engine/Postgres`, `Bridge/Doctrine` and `Bundle` as layers of one package. The demo requires `fuzzphony/fuzzphony` through one path repository to the repository root (its image build copies the root `composer.json` and `src/`); with the live-edit compose file, an existing `vendor` volume is refreshed by the `composer install` of the first start. Nothing changes for applications that `composer require fuzzphony/fuzzphony`.
- `SECURITY.md`: security fixes are released for 0.9.x (it still said 0.8.x), and the trust model now covers the 0.9 features: authorization (what it guarantees and what it does not) and the search log.

## [0.9.3] - 2026-10-14

Documentation only. No upgrade steps.

### Added

- [Screenshots](docs/screenshots.md) of the demo (search, synonyms and the "Under the hood" menu, relevance, languages, tune), linked from the README and the demo README.

## [0.9.2] - 2026-10-14

Tests and documentation only: the library's code and API do not change. No upgrade steps.

### Changed

- README, "Try the demo": the Windows commands (`cmd` and PowerShell) for the `BUILDX_BAKE_ENTITLEMENTS_FS` variable (`setx` keeps it), `DEMO_ROWS` and the large profile.
- **Mutation testing:** 134 new tests (49 files named `<Subject>MutationsTest.php`) kill 117 of the mutants that escaped the full run on 0.9.1 (246 of 4 891 covered mutants, 94% covered-code MSI). The mutants that still escape are equivalent ones (a cast on a value that is already that type, array keys that are never read, a branch only a real clock would show); the dead or redundant code they point at is left as it is and listed in the repository's notes for a later cleanup.

## [0.9.1] - 2026-10-14

No upgrade steps. Two small follow-ups to the 0.9 search log.

### Added

- **`FederatedSearch::unlogged()`**: keeps every per-index search of a federated search out of the search log (a refusal is
  still recorded as a `denied` row), like `SearchBuilder::unlogged()` does for one index.

### Fixed

- The wizard exporters (`ArrayExporter`/YAML, `AttributeExporter`, `BuilderExporter`) keep `log: false`: an index kept out of
  the search log no longer comes back logged after an export.

## [0.9.0] - 2026-10-14

Parts 1 (identity), 2 (search log and analytics) and 3 (guards) of 0.9. Upgrade: nothing, unless you enable the log: run `fuzzphony:schema --apply`. See [UPGRADE.md](UPGRADE.md).

### Added

- **The actor.** `Fuzzphony\Core\Search\Actor` (a tenant and a user, both optional), `ActorResolver`, and
  `SearchBuilder::asActor()`, which sets the tenant of a tenant-scoped index and keeps the user on the query
  (`forTenant()` stays; the last of the two wins). A search with an actor but no tenant on a tenant-scoped
  index throws `ActorRequired` (an `InvalidQuery`); without an actor the original message stays. See
  [Multi-tenancy](docs/multi-tenancy.md#the-actor-who-is-searching).
- **`fuzzphony.actor`** (bundle): `resolver: <service id>` for your own `ActorResolver`, or `tenant:` and `user:` property paths
  read on the Symfony Security user (`symfony/security-bundle` and `symfony/property-access` are `suggest`ed; a missing
  package fails at container build with the `composer require` line). Nothing configured: an anonymous actor.
- **Tenant-scoped indexes through the integrations.** The API Platform `FuzzphonySearchFilter` and the Live
  Component resolve the actor on the server on every request (the Live Component never takes the tenant
  from the client), and `fuzzphony:search` gets `--tenant` and `--user`. A refusal is a 403
  (`AccessDeniedHttpException`) in the HTTP integrations, and a message with exit code 1 in the command.
- **`SearchGate`** (public API): every search, `explain()` and federated search passes through it when
  `Fuzzphony` is built with one (the bundle does); it checks the actor and is where parts 2 and 3 hook in.
- **`fuzzphony.search.denied`**: a counter (labels `index`, `reason=actor_required`) and a log line per refusal.
- **The search log** (opt-in, `fuzzphony.search_log`: `enabled` (default `false`), `retention_days` (90), `redact`). Every search and every
  refusal is one row of `fuzzphony_search_log` (time, index, tenant, user, the text the visitor typed, normalised text, hits,
  time taken, whether the typo-tolerant search ran, status `ok` / `denied` / `rate_limited`), created by `fuzzphony:schema --apply`
  when enabled. Per index `log: false` (attribute, builder `->log(false)`, YAML). The bundle collects the rows of a request
  and writes them in one batched `INSERT` (1000 rows a statement) after the response (`kernel.terminate`, `console.terminate`), and
  also at 1000 buffered rows and on `kernel.reset` (a worker or a long-running server never grows the buffer; a `SIGKILL` still loses
  what it holds); the `id` is an identity column, so a role that only searches needs just `INSERT` on the table (no sequence privilege);
  a failed write never touches the search: it is counted as `fuzzphony.search_log.failed`, logged and dropped. `SearchLog`,
  `SearchRecord`, `RecordStatus` and the `SearchLogStore` engine capability are public; `SearchGate` takes a
  log and a redactor. A "Search log" check in `fuzzphony:doctor` (an error when the table is missing, a warning for rows older
  than the retention or when the role cannot read the table; it never counts the rows, so it is cheap on a big log). See [Search log and analytics](docs/analytics.md).
- **`QueryRedactor` and `PatternQueryRedactor`**: search texts are redacted before anything is stored; the preset `email` and your
  own regular expressions replace matches with `[redacted]` (an invalid pattern fails the container build).
- **`SearchAnalytics`** (`Fuzzphony::analytics()`): `topQueries()` and `zeroResultQueries()` over a time window, grouped by the
  normalised text, returning `QueryStat` (query, searches, average hits, last seen), and `purge()`. A tenant-scoped index needs a
  `tenant` or `allTenants: true`; a `tenant` filters on any index (the log records the actor's tenant on a shared index too), and a
  `tenant` together with `allTenants: true` throws `InvalidArgument`.
- **`fuzzphony:analytics <index> [--top|--zero] [--since=7d] [--limit=20] [--tenant=ID|--all-tenants] [--format=table|json]`** and
  **`fuzzphony:search-log:purge`** (deletes rows older than `retention_days`; for cron). Both exist only while the log is enabled.
- **`SearchBuilder::unlogged()`** keeps one search out of the search log, for the requests of a live search box that fire on every
  pause in typing (`SearchQuery::$log`, `SearchQuery::unlogged()`); a refusal (`denied`) is recorded all the same. The Live Component
  has a `log` attribute (default `false`: its searches are unlogged; `log="true"` records them; never writable from the browser).
  In the demo, the live search and the suggestion dropdown are unlogged and the search that settles (an example click, a full page load with Enter, or the live search's silent repeat after 1.5 s without typing) is logged.
- **Guards** (opt-in): `SearchGuard` (`check(IndexDefinition, Actor, bool $charge): Access`) and `Access` (`all()`, `only()`, intersected
  across guards), `AccessDenied` and `RateLimited` (`$retryAfter`) exceptions, all public; `SearchGate` takes `guards`. They run for a
  search made `asActor()`, in `get()`, `explain()` and `suggest()` (a federated search charges the rate limit once). The tenant check
  comes before them. `Fuzzphony::suggest()` takes a trailing `bool $charge = true` (and `SearchGate::accessCounted()` too): pass `false`
  only when the same request already charged a search; the Live Component does, so a render costs one rate-limit token, not two.
  See [Security](docs/security.md).
- **`fuzzphony.rate_limit`** (`limiter`, `per: tenant|user`): one token of a Symfony rate limiter per search, keyed by the tenant or the
  user (no key: not limited); over the limit a 429 with `Retry-After`. `explain()` charges too. Any `framework.rate_limiter` works, a
  `compound` one included. Needs `symfony/rate-limiter` (suggested).
- **`fuzzphony.authorization`** (`enabled`, `index_attribute`, default `FUZZPHONY_SEARCH`): asks Symfony's authorization checker
  `isGranted(attribute, indexName)` for the index (403 when denied; with the default attribute and no voter every search is denied, and no
  token is denied too: the guard checks the token storage itself, because Symfony's checker would let the voters decide for an empty token,
  so a request outside any firewall never searches a protected index) and `isGranted(field.granted, indexName)` per field. Needs
  `symfony/security-bundle` (suggested).
- **`granted`** on a field (`#[SearchField(granted:)]`, `IndexBuilder::field(granted:)`, YAML `granted:`, the wizard's exporters): the
  attribute a viewer needs to search and see it. Not part of the fingerprint: no schema change, no reindex.
- **The restricted path** (PostgreSQL): a viewer who is not granted a field does not match, rank (scores, bonuses, breakdown), highlight,
  count (total, facets, exact counts) or get suggestions from it (no "did you mean", `suggest()` returns `[]`, the Live Component offers no
  completions); an excluded word never excludes a document by a hidden field. `explain()` returns the statements and a note instead of the
  plan. Filters and facets are not restricted. A viewer who may see every field takes the unchanged 0.8 path (a test compares the statements).
- **`SearchBuilder::restrictedToFields()`** (`SearchQuery::$allowedFields`): the same restriction for application code.
- **Metrics and logs for refusals:** `fuzzphony.search.rate_limited` (label `index`), and `fuzzphony.search.denied` now also with
  `reason=authorization`; a warning log line and a `denied` / `rate_limited` search-log row for each, also for an unlogged search.
- **403 and 429 mapping:** `AccessDenied` is a 403 and `RateLimited` a 429 with `Retry-After` in the HTTP integrations.
- **Demo: the Analytics page** (under "Under the hood", `/under-the-hood/analytics`): the most searched texts of the last seven days and the searches that found nothing, from the search log (`search_log` is enabled in the demo with 30 days of retention and `redact: [email]`). A demo database from before 0.9 shows a hint to run `fuzzphony:schema --apply` instead of failing; `flows.mjs` has checks for it (36 checks: it searches a word unique to the run and looks for exactly that word). The demo's own measuring searches (the Benchmark rows, the extra searches of Relevance) are unlogged, so they do not skew the page.
- **Demo: the Security page** (under "Under the hood", `/under-the-hood/security`): the worked example of [Security](docs/security.md). A small `intranet` index (24 notes of two companies, `demo/sql/demo_note.sql`, seeded and indexed by the init like the other demo tables) is searched by one of five fixed viewers chosen on the page and kept in the session (no passwords): Anonymous, Ada, Hana and Eve, a guest without `ROLE_USER` (Acme), Bob (Globex). It shows the tenant (the company: Ada and Bob find different notes for `budget`), the permission (Eve gets the `AccessDenied` card; an anonymous visitor is refused earlier with `ActorRequired`, because the tenant check comes before the authorization; the `confidential` field has `granted: ROLE_HR`, so for Ada `salary` finds nothing and her SQL has no column of that field, while Hana finds notes and sees the highlight) and the rate limit (five searches in 10 seconds per viewer: the sixth shows the seconds to wait as a countdown that runs in the page and, at zero, offers to search again). It uses the real configuration (`fuzzphony.actor`, `fuzzphony.authorization`, `fuzzphony.rate_limit`, a `SearchVoter`, a Security firewall that covers that page only); only the searches of this page are made `asActor()`, so the demo's other pages are unchanged. The demo now requires `symfony/security-bundle`, `symfony/rate-limiter` and `symfony/property-access`. `?reset=1` forgets the current viewer's searches of the 10-second window and redirects, so a reload does not reset again (demo only). The countdown is a small Stimulus controller (`countdown_controller.js`); the design system gained a `.button.small` variant. `flows.mjs` has 16 checks for it (55 checks); `shots.mjs` takes the page for the default viewer, Hana, Ada and Eve. The Analytics check of the nonsense word no longer claims it is absent from the most-searched table.

### Changed

- CI tests Symfony 8.0 again (on the newest PostgreSQL, PHP 8.4 and 8.5), so the list of tested releases is the list the `^7.4 || ^8.0` constraint allows: 7.4 LTS, 8.0 and 8.1, and the README badge says so. 0.8.2 had dropped 8.0 from CI while the constraint still allowed it, which promised more than was tested. From now on a Symfony release leaves the constraint and CI together, in a minor release of Fuzzphony.

- `InvalidQuery` is no longer `final` (`ActorRequired` extends it).
- `Fuzzphony::suggest()` takes an optional trailing `?Actor`: a restricted viewer gets `[]`, a refused one an exception.
- **Highlight names are validated upfront**, for every viewer: `highlight('nosuch')` or a field with `highlight: false` throws
  `InvalidQuery` even when the search finds nothing (before, only when there were hits).
- The typo-tolerant candidate probes apply the search's tenant and filters, so `explain()` no longer shows other tenants' ids (a
  disjunctive facet whose conditions differ from the search's uses the trigram condition instead of the ids).

### Fixed

- Demo, Analytics: the page stayed empty for a visitor who only typed on the home page (the live requests are unlogged and only Enter logged). A search now counts when you click an example (that request is logged), press Enter, or stop typing for about a second (the live search repeats its request silently with `X-Settled: 1` and that one is logged; it is sent at once when the page is left sooner); the half-typed words are still not.
- Demo, Languages: the list of every product of a language (the disclosure) had bullets and no padding; it is plain rows in columns now, inside the card.
- Demo, Tune: the "out of stock" facet chip was plain text; it is a button now, like "in stock" (each narrows the search; "in stock only" wins when both are set).

## [0.8.4] - 2026-10-12

Demo only; no upgrade steps.

### Fixed

- Demo, Tune: the speed figure, the facet chips, the hits and the legend were run together (the results area had lost its spacing in the 0.8.2 rebuild); they have their gaps back and the chips wrap. Code blocks (the SQL and the plan, the wizard output) wrap long lines instead of scrolling sideways.

## [0.8.3] - 2026-10-12

No upgrade steps. One performance fix in the library, the rest is the demo.

### Fixed

- **Typo tolerance no longer reads 100 000 rows to find three.** The trigram index returns, for a word that needs a higher similarity
  than the lowest word of the statement (pg_trgm has one threshold per session), every row that merely starts alike; PostgreSQL read
  and rechecked all of them, over a second per statement and three statements per search (the page and each facet). In the demo's
  1 000 003-row profile, `tv` (whose synonyms `television` and `telly` turn the fallback on) took 4.9 s. Each typo-tolerant word is now
  asked for its matches alone first, at the similarity of its own length, and the search uses the ids (`s.id = ANY(...)`): the same
  documents in the same order (checked on that catalogue: identical results, 0.23 s), also for the alternatives a synonym adds. A word
  with more matches than the candidate limit keeps the trigram condition as before. The probes are not listed in `explain()`; a search with
  typo tolerance makes one extra round trip per word.

### Changed

- **Demo: one loading language.** Waiting on the server looks the same on every page: after a short delay a hairline bar runs along the top,
  the page dims (the field too, though it stays usable), the field shows a spinner (a page without a field gets one of its own) and the status pill at the bottom says what is going on, driven by `aria-busy` (the live search, Tune, the Speed bars and page navigations). Tune had lost
  its loading indication when the Live Component (UX 3) moved from a `busy` attribute to `aria-busy`; that is fixed, and `busy_controller.js`
  and the separate "Updating…" pill are gone.
- **Demo: the "Under the hood" menu** lists the Config wizard, **Benchmark**, Doctor, Observability and **Synonyms**. The benchmark is a
  page of its own again (`/under-the-hood/benchmark`; the Speed view of the search links to it) and the synonym editor moved there from
  `/relevance/synonyms` to `/under-the-hood/synonyms` (no redirects). The "/ to search" hint in the toolbar is removed (the shortcut still works).
- `demo/tools/flows.mjs` checks the loading behaviour and the menu (32 checks); `shots.mjs` lists the current routes.

## [0.8.2] - 2026-10-12

No upgrade steps for the library. The demo's routes changed (below).

### Fixed

- `SearchBuilder::explain()` of an `asYouType()` search returned the "did you mean" text with the prefix alternative the engine saw
  (`wireless (mouse | mouse*)`); like `get()`, it now returns `wireless mouse`. Found by looking at the demo's Tune page.

### Changed

- **Demo interface, rebuilt**. A search home
  where the results appear in place while you type, with the facets at the side and the category illustrations; a Speed view that measures the
  same search against `ILIKE` and runs the benchmark on demand; Relevance with the synonym editor; Languages with the federated view; Tune; and
  an "Under the hood" menu (wizard, doctor, observability). Nine navigation items became four plus the menu. A native-CSS design system
  (tokens with `light-dark()`, `@layer`, cross-document view transitions), the system font stack and one inline SVG sprite; a tab bar on a
  phone; light and dark; reduced motion. **The routes changed** (no redirects): `/` is the search, `/relevance`, `/relevance/synonyms`,
  `/languages`, `/tune`, `/under-the-hood/wizard|doctor|observability`; `/compare`, `/playground` and `/benchmark` are gone (the benchmark is the
  search page's `?view=speed&run=1`). `demo/tools/shots.mjs` takes screenshots of every page and runs axe-core.
- CI tests the supported Symfony versions the way a Symfony library should: the LTS (7.4) with every PHP and PostgreSQL version,
  the current stable (8.1) on the newest PostgreSQL, and the next minor (8.2, in development) in a job of its own that may fail
  without failing the build (an early warning before it is released). Symfony 8.0, end of life since July 2026, is no longer tested;
  the composer constraint still allows it. The test matrix has 11 jobs instead of 16.

## [0.8.1] - 2026-10-12

No upgrade steps. The library gains search-as-you-type matching; the rest is the demo, the dependencies and the tests.

### Added

- **Search-as-you-type matching:** `SearchBuilder::asYouType()` (and `SearchQuery::asYouType()`): the last word of the
  text, when it ends the text, matches as the word itself (typo tolerance, synonyms, "did you mean") or as the
  beginning of a longer word (`cr` finds `Crème`, `wireless hea` finds `Wireless headphones`); a field-scoped or
  excluded word is only a prefix; nothing changes after a space, inside a quoted phrase or after an operator.
  `didYouMean` comes back without the prefix alternative (`SearchResult::withDidYouMean()`). The Live Component
  does it by default (`asYouType="false"`), `fuzzphony:search` has `--as-you-type`. See
  [Search-as-you-type](docs/searching.md#search-as-you-type), which also says who does what: the library gives the
  completions, the matching and the facets, the dropdown is the application's template.
- **Dependency audit in CI** (`.github/workflows/audit.yml`): `composer audit` for the library's dependencies and for the demo's
  lock file. On pull requests and pushes it only warns (an annotation and a summary on the run; it is not part of `ci-ok`, so
  a new advisory never turns an unrelated pull request red); every Monday, and on demand, it fails when an advisory is
  open, which GitHub emails to the maintainers.
- Demo: `docker-compose.large.yml`, an opt-in profile for `DEMO_ROWS=1000000` on a machine that gives Docker 8 GB or more.
- Demo: one search-as-you-type dropdown on every search box (Compare, Relevance, Languages, Synonyms, Playground),
  replacing the browser's `<datalist>`: the completions of the word being typed, the categories it is found in (Compare)
  and the first hits, built from `suggest()`, `asYouType()` and a facet. The Compare and Playground searches match the
  word being typed (`cr` finds `Crème`).

### Tests

- 459 new tests (1 177 to 1 636), written against the survivors of a full mutation run (5 987 mutants, 734 escaped, covered-code
  MSI 83%); the next full run in CI (5 989 mutants) scores **96%** covered-code MSI, which is what the README badge shows: defaults and boundaries of the configuration, the commands' output, the wizard's heuristics and exporters, the doctor's checks,
  the PostgreSQL introspection, the Doctrine bridge, the query parser and the new 0.8 code. The ~110 mutants that still escape in the files
  worked on are equivalent (a cast that changes nothing, an `array_values` whose keys are never read, a constant only a real sleep would show).
  The whole suite now also passes on Windows (command output is compared with normalised line endings).

### Changed

- Demo stack brought up to date: Symfony 8.1, Symfony UX 3.5, DoctrineBundle 3, PHP 8.5 (OPcache is built in, with the tracing
  JIT enabled), nginx 1.31, in the immutable image. Verified by building the images and running the whole stack
  (`init`, schema, reindex, doctor, every page). The library's own development dependencies were updated too
  (`composer update -W`: Symfony 8.1, PHPUnit 12.5, PHPStan 2.3, Doctrine DBAL 4.5 / ORM 3.7, API Platform 5.0).
- The Live Component's search-as-you-type matches the last word as a prefix too by default (`asYouType`, was
  whole words only). `asYouType="false"` restores the old behaviour.

## [0.8.0] - 2026-10-10

**Additive, no breaking changes.** After upgrading run `fuzzphony:schema --apply` once: it adds a prefix
index to the vocabulary of every typo-tolerant index (`suggest()` works without it, with a scan of the
small vocabulary table). See [UPGRADE.md](UPGRADE.md).

### Added

- **Search-as-you-type:** `Fuzzphony::suggest($index, $text, $limit = 8)` completes the last word of the
  text from the index's vocabulary (`"wireless hea"` gives `"wireless headphones"`), most frequent first.
  Plain text in the index's normalised form. A tenant-scoped index, an index without a typo-tolerant field
  and an engine without the optional `Engine\Suggestions` capability give an empty list. See
  [Search-as-you-type](docs/searching.md#search-as-you-type).
- **Facets:** `SearchBuilder::facets('category_id', 'in_stock')` counts the values of string, int, bool
  and date filters among the matches: `SearchResult::$facets` (`FacetValue`: value, count). A facet does not
  count the conditions on its own filter (what choosing another value would find); the tenant's condition always
  counts, and the tenant filter cannot be a facet. `facetValues()` limits the values per facet (default 20).
  `exactCounts()` counts every match instead of the candidates: an exact total and exact facets, at the cost
  of reading everything the query matches (a method of its own, not a threshold, so request input cannot switch
  the cost limits off). See [Facets](docs/searching.md#facets).
- **Federated search:** `Fuzzphony::federated()->index('a', weight: 2.0, configure: fn ...)->index('b')->query('x')->get()`
  searches several indexes and merges the lists by reciprocal rank fusion (`FederatedResult`, `FederatedHit`).
  Works with every engine. See [Federated search](docs/searching.md#federated-search).
- The Live Component takes `facets="category_id,in_stock"` and `suggestions="5"`; `fuzzphony:search` takes
  `-f/--facet`, `--exact` and `--suggest`; `Capability::Facets` and `Capability::Suggest`.
- Demo: every search box completes the word you type (Compare has the rich, grouped dropdown: searches, categories, products), the Compare and Playground pages have facets (the
  Playground also an opt-in exact-counts switch, `DEMO_ALLOW_EXACT=1`), and the Languages page shows one
  search over all five languages at once.

## [0.7.3] - 2026-10-10

No upgrade steps. A demo database from 0.7.1/0.7.2 converts its synonym lists on the next start.

### Added

- `Fuzzphony::stemSynonyms($index, $synonyms)` (optional engine capability `Engine\SynonymStems`,
  implemented by `PostgresEngine`): the synonyms with their members stemmed by PostgreSQL, one round trip.
  The prepared list serializes: keep it in your own cache and hand it to `useSynonyms()` on every
  request, so a request no longer reads, validates and stems a long list. See
  [Configuration](docs/configuration.md#a-long-list-store-per-entry-cache-the-prepared-list).

### Changed

- Building the synonym lookup of a list is about three times faster (one plain word needs no query parser,
  each member is keyed once): 5 000 entries cost about 110 ms per fresh engine instead of about 280 ms, and about 80 ms
  with a prepared list (1 000 entries: 27 ms instead of 66 ms). Nothing changes in what matches.
- Demo: the synonyms are stored like a long list should be: one row per entry (`demo_synonym_entry`) and a
  version per index (`demo_synonym_version`), with the prepared lists in a cache keyed by the version. An
  existing demo database converts its `demo_synonym` lists on the next start (the old table is left alone).

## [0.7.2] - 2026-10-09

A demo-only patch: the library is unchanged. No upgrade steps.

### Fixed

- Demo: the same words work on every search page. The catalogue (Compare, Playground, Relevance) had no
  television, so `tv` found nothing there while it did on the Languages page. A few televisions
  (`sql/demo_additions.sql`, added idempotently on every start, so an existing volume gets them without
  `down -v`) and a `tv, television, telly` group in the catalogue's synonyms fix that; the Relevance page
  has a `tv` example. An existing volume adds the group itself on the Synonyms page.

## [0.7.1] - 2026-10-09

No upgrade steps: nothing changes unless you use the new synonym sources.

### Added

- Synonyms from a file or from your own storage. A file in the Solr/Elasticsearch format
  (`tv, television, telly` is a group, `laptop => notebook, portable` a one-way rule, `#` a comment)
  is read with YAML `synonyms: { file: path, entries: [...] }`, `IndexBuilder::synonymsFile()`,
  `#[Searchable(synonymsFile: ...)]` (it may be combined with inline entries) or
  `Synonyms::fromFile()` / `Synonyms::fromText()` / `toText()`. `Fuzzphony::useSynonyms($index, $synonyms)`
  replaces an index's synonyms at run time (for example from a database table the application
  keeps, loaded once per request): the next search uses them, no schema change and no reindex.
- Demo: a Synonyms page edits the synonym list of each index (one per language) in the demo's
  database, validates it on save and tries a word against it; the lists are seeded for the catalogue
  and the five languages, with a television in every language (`tv`, `télé`, `tévé`). **An existing demo
  database** gets the new table and lists on the next start, but not the new television rows
  (`docker compose down -v` re-seeds everything).

## [0.7.0] - 2026-10-09

**After upgrading, run `fuzzphony:schema --apply`, then `fuzzphony:reindex --vocabulary`** (a full
`fuzzphony:reindex` does it too), and give the roles the grants for the new vocabulary table. Typo-tolerant
results change: see Breaking. See [UPGRADE.md](UPGRADE.md).

### Breaking

- Typo tolerance is proportional to the word's length by default: one typo is tolerated from 4
  letters and two from 8, and the trigram similarity a word needs is that of the worst such typo
  plus 0.03, `(n + 1 − 3t) / (n + 1 + 3t)` (0.28 for 4 letters, 0.36 for 5, 0.48 for 7, 0.23 for 8,
  0.40 for 12; 0.6 below 4 letters), computed in PostgreSQL from the normalised word. `mouse` no
  longer matches `monitor` or `mower`, while `mose`, `mouze`, `wireles` and `hedphones` still match.
  Typo-tolerant result sets change: about five times fewer look-alikes for 5 to 7 letter words, but
  a letter replaced in the middle of such a word, or two letters swapped, may no longer be
  tolerated (`mpuse`, `mosue`; about 70 to 80% of single-letter typos are found, a flat 0.3 found
  92 to 100%),
  and 3-letter words need 0.6. 4-letter words behave as before (`mose` finds `mouse`, and as
  close to it `monitor` and `mower`). `fuzzy_similarity: 0.3` (a number) keeps the old flat
  behaviour for every word. `Thresholds::$fuzzySimilarity` is now `?float` (`null`, the default,
  means by length): code that reads it must handle `null`. A custom `Engine` must apply the same
  rule (the conformance test expects `"wireles headphones"` to find only the headphones). See
  [UPGRADE.md](UPGRADE.md).

### Added

- Synonyms per index: groups (`[tv, television]`) and one-way rules (`laptop => notebook | portable`),
  in YAML `synonyms:`, `IndexBuilder::synonyms()` and `#[Searchable(synonyms: …)]`, validated with the
  rest of the definition (plain words only, at most 32 members) and carried by every exporter. A
  search expands them on the query: a word that is a member (compared by its stem, accents folded;
  a word with a symbol or hyphen as it is) becomes an OR with its alternatives, `-tv` excludes them
  too, a field-scoped word expands inside its field, a multi-word member matches a quoted phrase,
  and `interpretedAs` shows the expansion. No schema change and no reindex; the exact-title bonus
  ignores the alternatives, and the empty-result relaxation treats a word and its alternatives as
  one word. A query gets at most four times `max_terms` alternatives (a warning says when a word
  was left as typed). PostgreSQL stems the words: the synonyms' stems once per engine, and one
  small statement for each query word it has not seen yet. New public class
  `Fuzzphony\Core\Definition\Synonyms`; see [Synonyms](docs/searching.md#synonyms).

- "Did you mean": a search that finds fewer hits than `fallback_below` (or had to use typo tolerance) and has a whole word the index
  does not know (not in the vocabulary, not a stop word, and no document matches it: so not a word of a
  field that is not typo-tolerant, an inflection or a word added since the last reindex) sets
  `SearchResult::$didYouMean` to the query with that word replaced by the nearest word of the index
  (trigram candidates, then edit distance, then document count; prefixes, excluded words, words a
  synonym expands and codes with a digit are never corrected). Threshold `did_you_mean` (default `true`).
  A tenant-scoped index never suggests (its vocabulary would mix tenants), and a role that cannot read the
  vocabulary gets no suggestion rather than an error. It reads the new vocabulary table of a fuzzy index
  (`fuzzphony_<index>__vocab`, additive: the sidecar layout stays 2), which `fuzzphony:schema --apply`
  creates empty and every full reindex fills in one transaction (`ReindexResult::$vocabulary`,
  `$vocabularyError`; `ReindexOptions::$vocabulary`); `Fuzzphony::rebuildVocabulary()` and
  `fuzzphony:reindex --vocabulary` rebuild only it. The doctor has a "Vocabulary" check, `fuzzphony:search`
  and the Live Component show the suggestion, and `explain()` lists the lookup statement (label `did you mean`). New optional `Fuzzphony\Core\Engine\Vocabulary` interface:
  an engine that does not implement it gives no suggestions and needs no change. See
  [Did you mean](docs/searching.md#did-you-mean).

### Changed

- The doctor's configuration check shows `similarity=by word length` for the default and warns
  "very tolerant" only for an explicit `fuzzy_similarity` below 0.2.
- `fuzzphony:search --threshold fuzzy_similarity=null` goes back to the by-length default.
- Demo: the Playground has a "Fuzzy similarity by word length" switch (on by default); the slider
  applies only when it is off. A new Relevance page shows typo tolerance by word length next to a flat
  0.3, the catalogue's synonyms (`mice`, `display`, `headset`, `drill => screwdriver`) and the "did you
  mean" suggestion, which the ILIKE vs Fuzzphony and Playground pages show too; `init` fills the
  vocabulary of an index that already existed.
- The typo-tolerant statement rechecks each word against the similarity of its own length
  (`word_similarity(…) >= q.th<n>` next to `<%`, in the search, the field-scoped words and the
  empty-result relaxation probe, with the threshold computed in SQL, once, from the normalised
  word's length); a word below it does not score. The session's
  `pg_trgm.word_similarity_threshold` is set per statement to the lowest similarity any of its words
  needs, so the GIN indexes return no more candidates than necessary.

## [0.6.1] - 2026-10-01

### Fixed

- A search text with no word in it (`**********`, `!!!`) listed the whole index as if it were an empty
  (browsing) search. It now returns no hits and the warning "The search has no word to look for; use
  letters or digits." An empty text still browses.

### Changed

- Demo: the Observability page logs what Fuzzphony reports (`docker compose logs -f php`, values included)
  and shows those lines; the worker container only logs errors, so an idle worker stays quiet.

## [0.6.0] - 2026-10-01

### Added

- `Fuzzphony\Core\Observability\MetricsCollector`: an optional interface for counters
  (`increment()`), durations (`observe()`) and point-in-time values (`gauge()`).
  `NullMetricsCollector` (the default: zero cost) and `LoggingMetricsCollector` (one structured
  PSR-3 log line per call, at `debug` level) ship in Core. See [Observability](docs/observability.md).
- `PostgresEngine` instruments every operation (`guard()`'s existing try/catch) and each search's
  total latency and fuzzy-fallback rate through an optional `MetricsCollector` (new 4th
  constructor parameter, defaulting to `NullMetricsCollector`).
- `Worker` gauges each index's queue depth once per cycle, counts items processed and counts
  rebuild failures, through the same optional `MetricsCollector` (new 3rd constructor parameter).
- `RefreshDocumentsHandler` (the ORM-sync Messenger handler) observes its own handling duration and
  counts errors, through the same optional `MetricsCollector`.
- `Fuzzphony\Core\Database\TransactionAware`: an optional `Connection` capability
  (`inTransaction(): bool`). When a `Connection` implements it and no outer transaction is open,
  fuzzy searches skip a now-redundant round trip that restored the previous similarity threshold —
  `PostgresEngine`'s own transaction commit already reverts it. `PdoConnection` and `DbalConnection`
  both implement it; a `Connection` that doesn't keeps today's behavior exactly.
- `Fuzzphony\Bundle\Observability\PrometheusMetricsCollector` (internal, bundle service
  `fuzzphony.metrics`): used automatically when `promphp/prometheus_client_php` is installed and
  the `apcu` extension is loaded and enabled; `LoggingMetricsCollector` wired to the app's `logger`
  otherwise, tagged with its own Monolog channel (`fuzzphony`) so it can be routed or excluded.
  `PostgresEngine`, `Worker` and `RefreshDocumentsHandler` all receive it.
- `fuzzphony:doctor --format=prometheus` prints one `fuzzphony_doctor_check` line per check plus a
  `fuzzphony_queue_depth` line for queue-mode indexes, in Prometheus text-exposition format, for a
  cron/systemd-timer feeding node_exporter's textfile collector.
- A sample Grafana dashboard for the metrics `PrometheusMetricsCollector` produces ships in
  [`docs/grafana/`](docs/grafana/).

## [0.5.0] - 2026-10-01

**After upgrading, run `fuzzphony:schema --apply`, then one full `fuzzphony:reindex`.** See
[UPGRADE.md](UPGRADE.md).

### Breaking

- The sidecar layout is 2. `fuzzphony:schema --apply` upgrades a layout-1 index (a guarded step in
  the index's plan, also in `--dump-migration`) and clears its documents record, so the doctor's
  "Documents" check asks for one full `fuzzphony:reindex`. The documents hash now includes the
  layout.
- Field-scoped queries are exact: `brand:x` searches the `brand` field only, on the full-text and
  on the typo-tolerant side. 0.4 searched every field of the same weight, and any fuzzy field once
  typo tolerance ran, so results of field-scoped queries change (`name:sony` no longer returns
  Sony-brand products). An excluded one (`-brand:x`, also inside a group such as
  `-(brand:x | cable)`) excludes by that field only. A scoped word of a field that is not fuzzy is
  matched exactly only. The index table stores one `tsvector` per field and one normalised text
  per fuzzy field (roughly one more copy of the indexed text).
- `fuzzphony:schema --drop --apply` and `fuzzphony:reindex --prune-empty` now explain what they
  are about to remove and ask for confirmation (default no); a script that ran either
  non-interactively needs the new `--force` option.
- `Engine` has five new methods for the zero-downtime reindex: `beginRebuild(IndexDefinition $index,
  bool $resume = false): bool`, `refreshShadow(IndexDefinition $index, array $ids): int`,
  `finishRebuild(IndexDefinition $index): void`, `abortRebuild(IndexDefinition $index, bool
  $keepShadow = false): void` and `discardLeftoverRebuild(IndexDefinition $index): bool`. Custom
  engines must implement them; an engine that cannot build next to the live index returns `false`
  from `beginRebuild()` (the reindex then runs in place) and from `discardLeftoverRebuild()`, and
  leaves the others empty.
- A full `fuzzphony:reindex` / `Fuzzphony::reindex()` builds the index next to the live one and
  swaps it in (zero-downtime reindex). It needs disk for a second copy of the index while it runs,
  and a role with `CREATE` on Fuzzphony's schema that owns the index table (otherwise it runs in
  place, as before, and the command says so). After a swap `ReindexResult::$pruned` is `null` (the
  orphans went with the old index) and the new `ReindexResult::$swapped` is `true`. A second full
  reindex of the same index while one runs fails with the new `RebuildAlreadyRunning` (an
  `\InvalidArgumentException`). Starting or discarding a rebuild waits at most 3 s for the index
  table's lock, like the swap (long transactions or autovacuum hold it): starting then fails and
  changes nothing, discarding fails and leaves the rebuild behind for the next full run. The run holds a
  session-level advisory lock: behind a transaction-pooling proxy (PgBouncer in transaction mode)
  it can be released on another server connection than the one that took it, which PostgreSQL only
  warns about, and the lock stays held there (later reindexes fail with "already running" and
  `fuzzphony:schema --apply` refuses) until the pooler closes that connection. Reindex with
  `--in-place` there, or over a session connection.
- `fuzzphony:schema --apply` and `--drop --apply` fail while a full rebuild of an index in their
  plan runs, a `fuzzphony:reindex` or the worker's rebuild of a job a `TRUNCATE` queued: run them
  again when it has finished (a deploy pipeline that applies the schema should retry). A
  `--dump-migration` migration is not transactional, so it only refuses while a rebuild is running
  at its guard statement.
- Index names must not contain `__` (two underscores): it is reserved for the objects of an
  index's rebuild (`fuzzphony_<index>__next`, `fuzzphony_<index>__changes`,
  `fuzzphony_refresh_<index>__next`), which an index named `products__next` would share with
  `products`. Such a definition now fails validation (`InvalidDefinition`). Rename the index
  before upgrading: drop the old one with 0.4 (`fuzzphony:schema --drop --apply`), then apply and
  reindex the new name.
- A failed `fuzzphony:reindex` prints the error and the command to resume with (`--from`, plus
  `--in-place` / `--no-prune` when the run wrote in place), and exits with code 1 (instead of an
  uncaught exception); it stops at the first index that fails. A full `--in-place` run discards a
  rebuild a failed run left behind.
- `Engine` has two new methods for the rebuild job a `TRUNCATE` queues:
  `rebuildRequested(IndexDefinition $index): bool` (the worker asks whether a job is queued) and
  `recordRebuildFailure(IndexDefinition $index, string $message): void` (the worker records that
  the rebuild it ran failed, for the doctor). Custom engines must implement them; an engine whose
  queue has no such job returns `false` from the first and leaves the second empty, and its worker
  only drains the queue. The PostgreSQL engine completes the job when a full run succeeds: in the
  swap, or in `pruneOrphans()` at the end of a full in-place run.
- In `queue` mode a `TRUNCATE` that needs a full resync queues one job, the queue row
  `(index_name, '*')`, instead of every document id, and the worker runs it as a full rebuild.
  Code that reads `fuzzphony_queue` directly must skip that row, and a string document id `*` is
  reserved (changes to such a document queue a full rebuild). The job stays queued until a full
  run that started after it succeeds (the worker's, or any full `fuzzphony:reindex`, `--in-place`
  included); a run that fails or is killed keeps it, and a `TRUNCATE` during a run keeps a newer
  one. The `TRUNCATE` trigger now updates that row (`ON CONFLICT … DO UPDATE`), so a role that
  truncates watched tables needs `UPDATE` on `fuzzphony_queue` as well as `INSERT`. The worker role
  builds next to the live index when it may (see the reindex entry above), else in place.
- A full rebuild that fails never stops `fuzzphony:worker`: it writes the error to stderr, keeps
  the job, syncs the index's queued ids and the other indexes as usual, and tries the job again
  after a back-off (1 minute, doubling, at most 1 hour). `fuzzphony:worker --once` then exits with
  code 1. The shared meta table has three new columns (`rebuild_failed_at`, `rebuild_failures`,
  `rebuild_error`, added by `fuzzphony:schema --apply`) and the doctor's "Sync queue" check warns
  "a full rebuild keeps failing" until a full run succeeds.

### Added

- Partition-aware sync: `fuzzphony:schema --apply` puts the `TRUNCATE` trigger on every partition
  of a partitioned watched table, at every level, so truncating one partition is followed. The
  doctor lists partitions without it (one attached after the last apply) or with it disabled, and
  warns at `trigger_level: statement`, where writes that target a partition directly are not
  synced. A detached partition keeps its trigger: the doctor warns, and `fuzzphony:schema --apply`
  and `--drop --apply` remove it. `ATTACH PARTITION` / `DETACH PARTITION` fire no triggers: run
  `fuzzphony:reindex` afterwards.
- The layout step runner: `fuzzphony:schema --apply` upgrades an index built with an older sidecar
  layout.
- Doctor: a "Shared objects" check of the shared objects' version row (`*` in `fuzzphony_meta`): a
  warning when it is missing, an error when its layout is older or newer than the library's, or
  when the schema or extension schema changed since the last apply.
- `fuzzphony:schema --drop --apply` and `fuzzphony:reindex --prune-empty` ask for confirmation
  before running (`--force` skips it, and is required in non-interactive runs).
- The integration tests (`PostgresTestCase::dsn()`) and `benchmarks/run.php` refuse to run against
  a database whose name doesn't contain "test" (integration tests) or "bench"/"test" (benchmark),
  case-insensitive, so `FUZZPHONY_TEST_DSN` / `FUZZPHONY_BENCH_DSN` can no longer be pointed at a
  real database by mistake; see [CONTRIBUTING.md](CONTRIBUTING.md).
- `ReindexOptions::$inPlace` and `fuzzphony:reindex --in-place` write the live index directly (the
  0.4 behaviour: no second copy on disk).
- Doctor: a "Rebuild" check reports a full reindex that did not finish (with how to resume it, or
  what is left over when it cannot be resumed), and one that is running.

## [0.4.0] - 2026-09-27

**After upgrading, run `fuzzphony:schema --apply`, then one full `fuzzphony:reindex`**, and grant the new
`fuzzphony_meta` table to the roles that run the doctor (`SELECT`) and the reindex (`SELECT`,
`UPDATE`). See [UPGRADE.md](UPGRADE.md).

### Breaking

- Every exception Fuzzphony throws implements `FuzzphonyException`, except `\LogicException` for
  internal invariants. New `InvalidArgument` (a wrong runtime argument: batch size below 1, an
  unknown table in the wizard, `AttributeExporter::export()` on a definition it cannot express, a
  non-finite number) and `InvalidConfiguration` (an invalid extension schema, `orm_sync.async`
  without Messenger, no index configured); both extend `\InvalidArgumentException`, so existing
  `catch (\InvalidArgumentException)` blocks still work. An enum typo in the builder or YAML
  (`sync: realtime`, `->field('name', 'E')`) is an `InvalidDefinition` naming the allowed values
  instead of a `\ValueError`; a composite Doctrine identifier is an `InvalidDefinition` instead of
  a `\LogicException`; `AttributeExporter::export()` on a joined source throws `InvalidArgument`
  instead of `\LogicException`. Driver errors from `sourceIds()`, `queueSize()`, `explain()`,
  highlighting, the doctor and `SchemaPlan::apply()` arrive as `EngineFailure` (the driver
  exception is its previous exception). `fuzzphony:schema --dump-migration` into a directory that
  cannot be created prints the error and exits 1 instead of throwing.
- `IndexDefinition::with(...)` is removed. It accepted any named argument, ignored unknown keys
  and silently kept the old value on a wrong type. Use the typed withers instead: `withName()`,
  `withSource()`, `withFields()`, `withFilters()`, `withWatches()`, `withIdType()`, `withSync()`,
  `withText()`, `withBoostColumn()`, `withRecencyColumn()`, `withProfiles()`,
  `withThresholds()`, `withEntityClass()`, `withTriggerLevel()`, `withTenant()`. A wrong type is
  now a PHP `TypeError` at the call site.
- `Fuzzphony::reindex(string $index, ReindexOptions $options = new ReindexOptions()): ReindexResult`
  replaces the positional `$batchSize, $onBatch, $onPruned, $prune, $pruneEmpty, $onPruneSkipped`
  and the `int` return value; `Reindexer::run(IndexDefinition, ReindexOptions): ReindexResult`
  likewise. `ReindexResult` has `written`, `pruned` (null when pruning did not run) and
  `pruneSkippedEmptySource`, which replace the `onPruned` / `onPruneSkipped` callbacks. A batch size
  below 1 throws `InvalidArgument` when the options are created.
- PostgreSQL naming and types left Core: `IndexDefinition::sidecarTable()`, `TextConfig::configName()`,
  `IdType::sqlType()`, `FilterType::sqlType()`, `FilterType::compatibleSqlTypes()`,
  `RankingProfile::tsRankWeights()` and `Identifier::limit()` are removed. They now live in the
  engine (`Fuzzphony\Engine\Postgres\Schema\Names` and `Types`, both internal).
- Fuzzphony no longer uses the `search_path` to place or find its objects: they are created in and
  read from one configured schema (`public` unless `schema` is set), and the generated functions are
  re-created with a pinned `search_path`. After upgrading, run `fuzzphony:schema --apply`; an
  install whose objects live outside `public` must set `schema` to that schema. See
  [UPGRADE.md](UPGRADE.md), step 5.
- `Engine` has a new method `recordReindex(IndexDefinition $index): void`, called after a full
  reindex. Custom engines must implement it (an empty body is fine).
- The new `fuzzphony_meta` table needs grants: `SELECT` and `UPDATE` for the role that runs
  `fuzzphony:reindex`, `SELECT` for the role that runs `fuzzphony:doctor`. Without `SELECT` the
  doctor's "Schema version" check is a warning with the `GRANT` to run (so `--strict` fails)
  instead of an inspection failure. A schema-wide `GRANT … ON ALL TABLES` must be re-run after the
  first 0.4 `schema --apply`.
- The public API is now explicit ([docs/architecture.md](docs/architecture.md#public-api)): 51
  classes are marked `@internal` (loaders, validators, the query parser and AST, the reindexer and
  worker, the console command classes, the SQL compilers, the schema generator, the doctor, the
  introspector, …) and may change in any release. The unused `Core\Engine\Analyzer` interface is
  removed, and `YamlExporter`'s constructor no longer takes an (internal) `ArrayExporter`.

### Added

- Mutation testing with [Infection](https://infection.github.io) (`composer mutation`): the
  `@default` mutator set against `src/`, running both the unit and integration test suites,
  multi-threaded (each worker gets its own throwaway database). A monthly CI job records the
  baseline MSI; pull requests only mutate their changed lines. No `minMsi` gate yet — see
  [docs/roadmap.md](docs/roadmap.md#mutation-testing). The first full run scored 85% (3,944
  mutants, 17 minutes); the README shows the current score as a badge.
- `PostgresEngine` takes a `schema` argument (default `public`): the schema of every object
  Fuzzphony creates. `fuzzphony:schema --apply` creates it when it is not `public`.
- `fuzzphony.schema` bundle setting (default `public`) for Fuzzphony's own schema; an invalid name
  fails the container build with `InvalidConfiguration`. The doctor looks its objects up in that
  schema and warns when an index is still in `public` from before the setting; the wizard hides
  the dedicated schema.
- `fuzzphony_meta`: `fuzzphony:schema --apply` records per index the sidecar layout version (1),
  a hash of the definition parts that shape the DDL, and the library version; a full reindex
  records a hash of the parts that shape the documents. The doctor's new "Schema version",
  "Definition" and "Documents" checks report a missing record, a layout older or newer than the
  library's, a definition changed since the last apply, and documents built from another
  definition. `--drop` deletes the index's record; `--dump-migration` includes the upsert.
- Doctrine Migrations: with DoctrineBundle, the bundle sets the DBAL `schema_filter` of
  Fuzzphony's connection so `doctrine:migrations:diff` never proposes dropping Fuzzphony's tables.
  An application that sets its own filter keeps it; `fuzzphony:doctor` warns, with the regex to
  merge, only while that filter still lets Fuzzphony's tables through, so a merged filter passes
  `--strict`. With `connection` or `schema` set from a parameter or `%env()%`, the bundle sets no
  filter and the doctor does not check it. `doctrine/migrations` is suggested.

### Changed

- Every generated and runtime statement schema-qualifies Fuzzphony's own objects. The normaliser
  function runs with `search_path = pg_catalog, pg_temp`; the refresh and sync functions keep the
  `search_path` of the session that applied the schema (`SET search_path FROM CURRENT`).
- Roadmap: reordered into milestones 0.4-1.0, so what other features build on ships first (API
  cleanup and the dedicated schema before reindex, events before analytics, the vocabulary table
  before `suggest()`).
- Roadmap: a dedicated schema for Fuzzphony's tables (`schema: fuzzphony`), default `public`.
- Roadmap: record linkage (matching people and companies, with explainable match scores) is
  planned after 1.0.
- Roadmap: the v0.4 Foundations items (API cleanup, dedicated schema, sidecar schema version,
  Doctrine Migrations integration) are listed as done; the sidecar layout's upgrade step runner
  moves to 0.5, with the first layout change.
- README: shortened to what the library does, the demo, install and quickstart; the details moved
  to `docs/`, the install command is `composer require fuzzphony/fuzzphony` (the bundle is not a
  separate package), and new badges show PHPStan, OpenSSF Best Practices, PHP, PostgreSQL and
  Symfony support.
- Demo: the database is PostgreSQL 18.6 (was 17.11). An existing demo needs
  `docker compose down -v` once and seeds again on the next `up --build`.
- Demo: the compare page shows Fuzzphony's results at once and loads the ILIKE column
  separately (`GET /compare/ilike`), so the page feels as fast as Fuzzphony is instead of waiting
  on ILIKE's ~400 ms full scan too.
- Demo: runs on `schema: fuzzphony`; the application role is granted the `fuzzphony` schema's
  tables instead of the `fuzzphony_*` tables in `public`. An existing demo needs
  `docker compose down -v` once.

### Fixed

- An `extension_schema` whose name needs quoting (upper-case letters, e.g. `Ext`) broke the
  normaliser function: its `unaccent` dictionary was looked up as `ext.unaccent`.
- `fuzzphony:doctor`'s Doctrine schema filter check probed only the sync queue table, so an
  application filter that hid it but not `fuzzphony_meta` (or another shared table) passed
  silently; it now probes every shared table name and warns if any of them gets through.

## [0.3.2] - 2026-09-25

No action needed after upgrading: only the generated search statements change.

### Added

- `.bestpractices.json` with the answers for the OpenSSF Best Practices badge.

### Changed

- README: every known limitation now points to its planned fix; the roadmap adds exact field
  scoping, length-aware typo tolerance, an exact `total`, partition-aware sync and a one-job
  resync after `TRUNCATE`.
- CI: every workflow runs with a read-only token and pins its actions to a commit SHA; an OpenSSF
  Scorecard workflow publishes the score shown in the README badge. The demo's base images are
  pinned by digest, and Dependabot keeps them current. The package now contains `.github/`
  (a few KB of workflow files): Scorecard reads the same archive Composer downloads.
- `main` is protected: changes land through pull requests once CI passes.

### Fixed

- PostgreSQL: the trigram operator (`<%`) and `word_similarity()` in the typo-tolerant / relaxed
  search SQL are now schema-qualified with the configured `extension_schema`, like every other
  `pg_trgm` / `unaccent` reference already was. `pg_trgm` and `unaccent` no longer need to be on
  the `search_path`.

## [0.3.1] - 2026-09-25

**After upgrading, run `fuzzphony:schema --apply`, then a full `fuzzphony:reindex`** so accented
stop words are dropped from the index too. See [UPGRADE.md](UPGRADE.md).

### Added

- Demo: a Languages page (`/languages`) that searches a small hand-written catalogue in English,
  German, French, Spanish and Hungarian, one index per language, with one-click examples and the
  lexeme PostgreSQL produced for every query word.
- Demo: the Benchmark and ILIKE vs Fuzzphony pages state why a run takes a while, derived from the
  actual query/run counts, e.g. "Searching 500,000 products (bench_product): 8 queries × (1 cold +
  5 warm runs) × 2 engines = 96 statements."

### Changed

- The test suite covers 100% of the lines in `src/` (539 tests, up from 400 and 91.5%). CI fails
  below 90% line coverage, and Codecov reports the coverage of every pull request's changes.
- Demo: the default catalogue size (`DEMO_ROWS`) is 500 000 products (was 200 000); `shared_buffers`,
  `effective_cache_size`, `maintenance_work_mem` and the `db` container's memory limit were raised to
  match (see `demo/README.md` "Tuning"). Verified at that size in an isolated compose project: cold
  start (empty volume to first response) 54-57 s, `fuzzphony:doctor --deep` reports 500000 of 500000
  documents indexed (100.0%, exact) — see `demo/README.md` "Proven on 500 000 rows".
- README: the demo moved up front; "Why" says who Fuzzphony is for and when it is not the right
  tool; the Messenger section says `symfony/messenger` is optional; the roadmap lists
  search-as-you-type, synonyms, facets, "did you mean", zero-downtime reindex, search analytics
  and a Laravel driver.

### Fixed

- With accent folding (the default), accented stop words were not ignored: `unaccent` ran before
  the stemmer, which then looked up `fur` instead of `für` in its stop-word list. German `für`,
  Hungarian `és`, French `à` (and the like in every language with a stop-word list) were indexed
  and had to match like ordinary words, so `Tasche für Laptop` did not find `Laptop Tasche`, and
  `à` alone matched 13 products of the demo's French catalogue. The configuration
  `fuzzphony_<language>` now drops stop words first, with a new dictionary
  `fuzzphony_<language>_stop` built from the language's own stop-word list; the typo-tolerant
  branch and the empty-result relaxation ignore them too. `fuzzphony:schema --apply` now also
  repairs an existing configuration, and `fuzzphony:doctor` reports one that still keeps accented
  stop words. **Run `fuzzphony:schema --apply`, then a full `fuzzphony:reindex`**, see
  [UPGRADE.md](UPGRADE.md).

## [0.3.0] - 2026-09-25

**After upgrading, run `fuzzphony:schema --apply`** (idempotent) so existing indexes get the new
trigger and sync functions, then a full `fuzzphony:reindex` to clear what earlier `TRUNCATE`s left
behind. See [UPGRADE.md](UPGRADE.md).

### Breaking

- The minimum Symfony version is 7.4 (was 7.3). 7.3 is end-of-life and every `symfony/yaml`
  7.3.x release carries security advisories, so Composer refuses to install a 7.3-pinned set.
- `fuzzphony:search`: the long option `--profile` is now `--rank-profile` (`-p` is unchanged). The
  old name collided with Symfony FrameworkBundle's global `--profile` flag and made the command
  fail with "An option named 'profile' already exists".
- `Engine` gained `pruneOrphans()`; a third-party engine must implement it.
- A full `fuzzphony:reindex` (and `Fuzzphony::reindex()`) now removes orphaned documents at the
  end. Opt out with `--no-prune` / `prune: false`.
- `NodeInspector::topLevelExclusions()` was removed (no engine uses it any more).
  `SearchSqlBuilder::ranked()` (`@internal`) changed signature.
- `Thresholds` rejects `candidate_limit` above 10 000, `max_query_length` above 1 024 and
  `max_terms` above 64, and an unknown `fuzzy_mode` throws `InvalidDefinition` (it used to throw a
  bare `ValueError`).
- A source query or watch SQL that contains `$fuzzphony$` is rejected by the definition validator.
- The `ext-pdo_pgsql` extension is now a hard requirement of `fuzzphony/fuzzphony` (the
  PostgreSQL engine is always part of the package); install it before upgrading.

### Added

- **Empty-result relaxation.** When a query of two or more words finds nothing, each word is
  checked on its own against the searched set (filters and tenant included, with the same exact or
  typo-tolerant condition the search uses) in one probe statement. The words that match nothing
  are dropped and the search runs again; `SearchResult::$warnings` says
  `No results for all words; ignored words that match nothing: "aluminum".` and `interpretedAs`
  shows the reduced query. On the demo catalogue `wireless mouse aluminum` (the word is only in
  descriptions) returns the 1 666 wireless mice instead of nothing.
  - Never relaxed: words that all match something but never together (`mouse kettle`), single
    words, queries with hits, and a reduction that would leave a group of only negations
    (`zzqq -mouse | wireless yyqq`). If the relaxed search finds nothing too, the original empty
    result stands, without a warning.
  - The warning is **plain text** that quotes the user's words (invisible format characters
    removed, cut at 40 characters, each word once): escape it when you render it as HTML.
  - New threshold `relax_when_empty` (default `true`, independent of `fuzzy_mode`). `explain()`
    lists the `relaxation probe` and `relaxed: …` statements and shows the plan of the last search
    statement.
  - The probe reads the text indexes through one materialized CTE per word (10–35 ms at 200 000
    rows) and changes no session or transaction setting.
- **`TRUNCATE` sync.** `trigger` and `queue` sync add an `AFTER TRUNCATE … FOR EACH STATEMENT`
  trigger to every watched table, at both trigger levels. Truncating a table-sourced index's own
  table empties the index when the source really is empty (and drops its queued ids, skipping
  rows a running worker holds); otherwise, and for any other watched table, every indexed document
  and every document the source now returns is resynced (queued in `queue` mode, refreshed inside
  the transaction in `trigger` mode: expensive on a big index, see "Known limitations").
  Truncating a single partition directly still fires nothing.
- **Orphan pruning.** `Engine::pruneOrphans()` removes, in batches, documents whose row the source
  no longer returns. A full reindex calls it and reports the count; a run resumed with `--from`
  never prunes. A full run whose source returns no row at all does not prune unless
  `--prune-empty` / `pruneEmpty: true` is given (`$onPruneSkipped` reports it).
  `Fuzzphony::reindex()` accepts `$onPruned`, `$prune`, `$pruneEmpty` and `$onPruneSkipped`.
- `fuzzphony:doctor` reports a missing `TRUNCATE` trigger and, with `--deep`, counts orphaned
  documents.
- Test coverage for the Symfony bundle and the Doctrine bridge, previously untested: DI wiring,
  the `fuzzphony:*` commands, `OrmSyncListener`, `EntityLoader` (one query, ranking order),
  `FuzzphonySearchFilter`, the Live Component, and console option collisions with FrameworkBundle.
- CI: a `composer validate --strict` gate, a Symfony 7.4 / 8.0 × PHP 8.4 / 8.5 × PostgreSQL 15–18
  matrix, a `--prefer-lowest` job, a demo smoke job, and Dependabot for Composer and GitHub
  Actions.
- `authors`, `homepage` and `support` metadata in `composer.json`; `UPGRADE.md`.

### Changed

- **Typo-tolerant (fuzzy) matching is per word.** It used to compare the whole query as one string
  with all fuzzy fields, so one long common word could satisfy it on its own: on the demo
  catalogue `wireles mice` returned 20 000 products (chairs, drills, kettles, …) of which 1 666
  were mice. Every word must now match on its own, exactly or by trigram similarity, through the
  query's real AND / OR / NOT structure, and `wireles mice` returns exactly the 1 666 wireless mice.
  - Fuzzy result sets get narrower. A typo in a word found only in a non-fuzzy field can no longer
    be matched approximately; such a query finding nothing is relaxed instead (see Added).
  - Negations are honoured at any depth by the fuzzy branch (previously only top-level ones).
  - `ScoreBreakdown::$fuzzySimilarity` is per word (1.0 for an exact word, AND = mean, OR = max),
    so scores of strict matches shift slightly in `fuzzy_mode: always`.
  - `fuzzy_min_length` applies per word, and stop words of the index language are ignored like in
    the full-text query.
  - Measured at 1 000 000 rows: at most 1.3× the old fuzzy statement's time, still on the GIN
    indexes.
- `fuzzphony:doctor` warns about a `candidate_limit` above 5 000 (was 20 000, which is now above
  the cap).
- The similarity threshold a fuzzy statement sets is restored afterwards, so a search inside a
  caller's own transaction leaves no setting behind.
- The dev-only parts of the repository (`demo/`, `benchmarks/`, `docs/`, `tests/`, CI and tool
  configuration) are no longer part of the Composer package.
- Demo: `demo/docker-compose.yml` is a production-like stack (nginx + php-fpm, a worker, a
  one-shot idempotent `init`, a tuned PostgreSQL 17 with a named volume) built from an immutable
  multi-stage image; `docker-compose.dev.yml` keeps live editing. The old demo volume is not
  reused: the first start seeds again.

### Security

- A source query or watch `affectedIds` containing `$fuzzphony$`, the dollar-quote tag of the
  generated functions, could break out of the generated function body; it is now rejected. The
  wizard skips table, column and foreign-key names that are not plain identifiers instead of
  building SQL from them.
- Threshold overrides can no longer lift the cost limits (see Breaking).
- Chained exclusions (`NOT NOT …`, `- - …`) are parsed in a loop instead of recursively; long
  chains are collapsed with the warning `Repeated exclusions ("-" / NOT) were collapsed.`
- Demo: published on 127.0.0.1 only by default, refuses to start exposed with the default secret
  or password, connects as a non-superuser role with a 5 s `statement_timeout`, clamps every
  playground input, makes EXPLAIN ANALYZE and the deep doctor opt-in (`DEMO_ALLOW_ANALYZE`,
  `DEMO_ALLOW_DEEP_DOCTOR`), accepts only listed tables in the web wizard, and escapes the hit
  title when there is no highlight.

### Fixed

- `<twig:Fuzzphony:Search />` failed with "There are no registered paths for namespace Fuzzphony"
  in every real installation: `FuzzphonyBundle::getPath()` pointed one directory too high.
- `TRUNCATE` on a source or watched table left stale documents in the index forever, and not even
  `fuzzphony:reindex` removed them (see Added).
- `TRUNCATE ONLY` on a table-inheritance parent no longer empties the index while the children's
  rows are still in the source.
- Demo: the CSP blocked AssetMapper's importmap entry for `app.js`'s stylesheet import, which
  aborted `app.js` so no JavaScript ran; the demo's `benchmarks/seed.sql` assigned categories
  independently of product names.
- Docs: README examples use snake_case filter names, and the tenant-scoped example uses a
  tenant-scoped index.

## [0.2.0] - 2026-09-24

### Breaking

- `OrmSyncListener` takes a `RefreshDispatcher` instead of an `Engine`.

### Added

- **Multi-tenancy**: `IndexDefinition::tenant` / `IndexBuilder::tenant()` /
  `#[Searchable(tenant:)]` / YAML `tenant:` mark a filter as the tenant scope; every search on a
  tenant-scoped index must call `->forTenant()` (`InvalidQuery::missingTenant()`) and every
  non-scoped index rejects one (`InvalidQuery::unexpectedTenant()`), enforced in the engine.
  Doctor gained a "Tenant scoping" check; exporters round-trip `tenant`.
- **Column-aware trigger filtering**: a watched table's UPDATE only queues a refresh when a
  relevant column changed. Automatic for a table-sourced index's own watch; opt-in for joined
  watches via `.watch(..., columns: [...])` / YAML `columns:`. Doctor gained a "Column-aware
  filtering" check that also validates explicit `columns`.
- **Configuration wizard**: `fuzzphony:wizard` suggests a definition from table structure and
  planner statistics, explains every decision, exports YAML / builder / attributes, `--try` it.
- **Statement-level sync triggers** (default) using transition tables. `trigger_level: row` keeps
  the previous behaviour; the doctor detects leftovers.
- Per-query ranking overrides: `->ranking(['boost' => 0.1])`, `RankingProfile::with()/toArray()`.
- Messenger: `orm_sync.async` dispatches `RefreshDocuments` messages.
- API Platform `FuzzphonySearchFilter`, Live Component `<twig:Fuzzphony:Search>`.
- Demo app (`demo/`): ILIKE comparison, playground, web wizard, benchmark, doctor.
- Benchmarks: cold + warm timings, `--markdown` / `--json`, CI workflow with job summary.

### Initial feature set

0.2.0 is the first tagged release. It also contains the initial feature set that was never tagged
on its own:

- PostgreSQL engine: weighted full-text search, accent folding, stemming, trigram typo tolerance.
- Index definitions via attributes, YAML or a fluent builder, validated with all violations at once.
- Query language: AND/OR/NOT, phrases, prefixes, field scoping, grouping; never throws on user input.
- Ranking profiles (text, fuzzy, exact/prefix bonus, boost, recency) with score breakdowns.
- Thresholds: min score, fuzzy modes, similarity, candidate limit, input limits.
- Sync modes: queue (default), trigger, ORM, manual; watches for joined tables.
- Doctor with fixes; CLI commands for schema, reindex, worker, search and explain.

[Unreleased]: https://github.com/er2es/fuzzphony/compare/v1.2.8...HEAD
[1.2.8]: https://github.com/er2es/fuzzphony/compare/v1.2.7...v1.2.8
[1.2.7]: https://github.com/er2es/fuzzphony/compare/v1.2.6...v1.2.7
[1.2.6]: https://github.com/er2es/fuzzphony/compare/v1.2.5...v1.2.6
[1.2.5]: https://github.com/er2es/fuzzphony/compare/v1.2.4...v1.2.5
[1.2.4]: https://github.com/er2es/fuzzphony/compare/v1.2.3...v1.2.4
[1.2.3]: https://github.com/er2es/fuzzphony/compare/v1.2.2...v1.2.3
[1.2.2]: https://github.com/er2es/fuzzphony/compare/v1.2.1...v1.2.2
[1.2.1]: https://github.com/er2es/fuzzphony/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/er2es/fuzzphony/compare/v1.1.9...v1.2.0
[1.1.9]: https://github.com/er2es/fuzzphony/compare/v1.1.8...v1.1.9
[1.1.8]: https://github.com/er2es/fuzzphony/compare/v1.1.7...v1.1.8
[1.1.7]: https://github.com/er2es/fuzzphony/compare/v1.1.6...v1.1.7
[1.1.6]: https://github.com/er2es/fuzzphony/compare/v1.1.5...v1.1.6
[1.1.5]: https://github.com/er2es/fuzzphony/compare/v1.1.4...v1.1.5
[1.1.4]: https://github.com/er2es/fuzzphony/compare/v1.1.3...v1.1.4
[1.1.3]: https://github.com/er2es/fuzzphony/compare/v1.1.2...v1.1.3
[1.1.2]: https://github.com/er2es/fuzzphony/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/er2es/fuzzphony/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/er2es/fuzzphony/compare/v1.0.2...v1.1.0
[1.0.2]: https://github.com/er2es/fuzzphony/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/er2es/fuzzphony/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/er2es/fuzzphony/compare/v0.12.9...v1.0.0
[0.12.9]: https://github.com/er2es/fuzzphony/compare/v0.12.8...v0.12.9
[0.12.8]: https://github.com/er2es/fuzzphony/compare/v0.12.7...v0.12.8
[0.12.7]: https://github.com/er2es/fuzzphony/compare/v0.12.6...v0.12.7
[0.12.6]: https://github.com/er2es/fuzzphony/compare/v0.12.5...v0.12.6
[0.12.5]: https://github.com/er2es/fuzzphony/compare/v0.12.4...v0.12.5
[0.12.4]: https://github.com/er2es/fuzzphony/compare/v0.12.3...v0.12.4
[0.12.3]: https://github.com/er2es/fuzzphony/compare/v0.12.2...v0.12.3
[0.12.2]: https://github.com/er2es/fuzzphony/compare/v0.12.1...v0.12.2
[0.12.1]: https://github.com/er2es/fuzzphony/compare/v0.12.0...v0.12.1
[0.12.0]: https://github.com/er2es/fuzzphony/compare/v0.11.1...v0.12.0
[0.11.1]: https://github.com/er2es/fuzzphony/compare/v0.11.0...v0.11.1
[0.11.0]: https://github.com/er2es/fuzzphony/compare/v0.10.1...v0.11.0
[0.10.1]: https://github.com/er2es/fuzzphony/compare/v0.10.0...v0.10.1
[0.10.0]: https://github.com/er2es/fuzzphony/compare/v0.9.13...v0.10.0
[0.9.13]: https://github.com/er2es/fuzzphony/compare/v0.9.12...v0.9.13
[0.9.12]: https://github.com/er2es/fuzzphony/compare/v0.9.11...v0.9.12
[0.9.11]: https://github.com/er2es/fuzzphony/compare/v0.9.10...v0.9.11
[0.9.10]: https://github.com/er2es/fuzzphony/compare/v0.9.9...v0.9.10
[0.9.9]: https://github.com/er2es/fuzzphony/compare/v0.9.8...v0.9.9
[0.9.8]: https://github.com/er2es/fuzzphony/compare/v0.9.7...v0.9.8
[0.9.7]: https://github.com/er2es/fuzzphony/compare/v0.9.6...v0.9.7
[0.9.6]: https://github.com/er2es/fuzzphony/compare/v0.9.5...v0.9.6
[0.9.5]: https://github.com/er2es/fuzzphony/compare/v0.9.4...v0.9.5
[0.9.4]: https://github.com/er2es/fuzzphony/compare/v0.9.3...v0.9.4
[0.9.3]: https://github.com/er2es/fuzzphony/compare/v0.9.2...v0.9.3
[0.9.2]: https://github.com/er2es/fuzzphony/compare/v0.9.1...v0.9.2
[0.9.1]: https://github.com/er2es/fuzzphony/compare/v0.9.0...v0.9.1
[0.9.0]: https://github.com/er2es/fuzzphony/compare/v0.8.4...v0.9.0
[0.8.4]: https://github.com/er2es/fuzzphony/compare/v0.8.3...v0.8.4
[0.8.3]: https://github.com/er2es/fuzzphony/compare/v0.8.2...v0.8.3
[0.8.2]: https://github.com/er2es/fuzzphony/compare/v0.8.1...v0.8.2
[0.8.1]: https://github.com/er2es/fuzzphony/compare/v0.8.0...v0.8.1
[0.8.0]: https://github.com/er2es/fuzzphony/compare/v0.7.3...v0.8.0
[0.7.3]: https://github.com/er2es/fuzzphony/compare/v0.7.2...v0.7.3
[0.7.2]: https://github.com/er2es/fuzzphony/compare/v0.7.1...v0.7.2
[0.7.1]: https://github.com/er2es/fuzzphony/compare/v0.7.0...v0.7.1
[0.7.0]: https://github.com/er2es/fuzzphony/compare/v0.6.1...v0.7.0
[0.6.1]: https://github.com/er2es/fuzzphony/compare/v0.6.0...v0.6.1
[0.6.0]: https://github.com/er2es/fuzzphony/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/er2es/fuzzphony/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/er2es/fuzzphony/compare/v0.3.2...v0.4.0
[0.3.2]: https://github.com/er2es/fuzzphony/compare/v0.3.1...v0.3.2
[0.3.1]: https://github.com/er2es/fuzzphony/compare/v0.3.0...v0.3.1
[0.3.0]: https://github.com/er2es/fuzzphony/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/er2es/fuzzphony/releases/tag/v0.2.0
