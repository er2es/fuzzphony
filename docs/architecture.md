# Architecture

The layers, the public API and how the data is stored. Back to the [README](../README.md).

## Layers

```
src/Core             definitions, attributes, query language (AST), ranking, thresholds,
                           Engine contract, schema plans, inspection, reindexer, worker, wizard
src/Engine/Postgres  tsvector + unaccent + pg_trgm; SQL compilers, schema generator, doctor,
                     introspector
src/Bridge/Doctrine  DBAL connection, ORM naming, ORM sync listener, entity loader
src/Bundle           configuration, autowiring, console commands, Messenger, API Platform
                     filter, Live Component
```

These are layers (namespaces and directories) of ONE Composer package, `fuzzphony/fuzzphony`, not separate packages. The layering is a rule of the code, not of Composer:
`Core` knows nothing of the others, the engine and the bridge depend on `Core`, the bundle on all three.

## Layer rules (checked by Deptrac)

`deptrac.yaml` states which layer may depend on which, and the `architecture` workflow fails a pull request that breaks it:

| Layer | May depend on |
| --- | --- |
| `Core` | nothing of ours |
| `Engine` | `Core` |
| `Bridge` | `Core`, `Engine` |
| `RecordLinkage` | `Core`, `Engine` |
| `Bundle` | all of them |

`Core`, `Engine` and `Bridge` never depend on `RecordLinkage`; only the bundle's linkage commands and wiring reference it. One intentional exception is in `deptrac.yaml` (`skip_violations`): the entry point `Core\Fuzzphony` builds the
PostgreSQL engine in `Fuzzphony::postgres()` (a composition root; separating it is a BC break for 2.0). Every other violation fails. Run locally: `composer global require deptrac/deptrac`, then
`deptrac analyse --config-file=deptrac.yaml`.

## Engine

Everything dialect-specific lives behind `Fuzzphony\Core\Engine\Engine`, validated by `tests/Conformance`. PostgreSQL is the only engine. A full
reindex goes through the engine too (`beginRebuild()`, `refreshShadow()`, `finishRebuild()`,
`abortRebuild()`, `discardLeftoverRebuild()`), so `Reindexer` stays engine-agnostic; PostgreSQL builds next to the
live table and swaps it in ([ADR 0008](adr/0008-shadow-rebuild-with-a-change-log.md)).

`PostgresEngine` is a thin facade (all of these are `@internal`): `Search\SearchRunner` runs a search (validation, the strict
and typo-tolerant statements, relaxation, exact total, did-you-mean, rescue, hits), `Search\FacetRunner` counts the facets by one
path (one statement per group of facets that count under the same conditions), `SearchSession` owns the connection's
`pg_trgm` settings and the search transaction, `TextConfigCache` the process caches (stop words, synonym stems, the
open-class gate), `VocabularyService` the vocabulary and did-you-mean, `IndexMaintenance` refresh, queue and rebuild records.
A `Statement` carries its `StatementKind` (explain() and the metrics read the kind, never the label) and declares whether it
reads `pg_trgm.word_similarity_threshold`; the SQL builders (`Sql\SearchSqlBuilder`) say so from the operator they emit.

## Public API

The backward-compatibility promise covers exactly these 83 classes, interfaces and enums, plus the 23 record-linkage types listed under "Record linkage", which are
**experimental** (public and tagged `@experimental`, no BC promise until a minor release declares them stable).
Everything else in `src/` is `@internal` and may change in any release, including the engine contract (`Core\Engine\Engine`), the wizard's
building blocks, the index registry, the search gate and the other container types: build the service
with `Fuzzphony::postgres()` (or the bundle), read the wizard through `Fuzzphony::wizard()`, and list or read indexes with `Fuzzphony::indexes()` and `Fuzzphony::definition()`. The constructor of an
output type (`SearchResult`, `ScoreBreakdown`, `SearchAnalytics`, `ReindexResult`, ...) is `@internal` too: a field
added to a result is not a breaking change.

- Entry point: `Fuzzphony\Core\Fuzzphony` (`postgres()` builds it without a framework, `wizard()` returns the wizard)
- Attributes: `Fuzzphony\Core\Attribute\Searchable`, `Fuzzphony\Core\Attribute\SearchField`,
  `Fuzzphony\Core\Attribute\SearchFilter`, `Fuzzphony\Core\Attribute\AsIndexDefinition`
- Definitions: `Fuzzphony\Core\Definition\IndexDefinition`, `Fuzzphony\Core\Definition\IndexBuilder`,
  `Fuzzphony\Core\Definition\Source`, `Fuzzphony\Core\Definition\IndexSource`, `Fuzzphony\Core\Definition\FieldDefinition`,
  `Fuzzphony\Core\Definition\FilterDefinition`, `Fuzzphony\Core\Definition\ManyValues`, `Fuzzphony\Core\Definition\ManyRank`, `Fuzzphony\Core\Definition\Watch`,
  `Fuzzphony\Core\Definition\Synonyms`,
  `Fuzzphony\Core\Definition\TextConfig`, `Fuzzphony\Core\Definition\Weight`, `Fuzzphony\Core\Definition\Analyzer`,
  `Fuzzphony\Core\Definition\FilterType`, `Fuzzphony\Core\Definition\IdType`,
  `Fuzzphony\Core\Definition\SyncMode`, `Fuzzphony\Core\Definition\TriggerLevel`, `Fuzzphony\Core\Definition\DefinitionProvider`
- Searching: `Fuzzphony\Core\Search\SearchBuilder`, `Fuzzphony\Core\Search\SearchResult`,
  `Fuzzphony\Core\Search\Hit`, `Fuzzphony\Core\Search\MatchedWord`, `Fuzzphony\Core\Search\ScoreBreakdown`,
  `Fuzzphony\Core\Search\Explanation`, `Fuzzphony\Core\Search\FacetValue`,
  `Fuzzphony\Core\Search\Actor`, `Fuzzphony\Core\Search\ActorResolver`,
  `Fuzzphony\Core\Search\SearchGuard`, `Fuzzphony\Core\Search\FieldRestrictingGuard`, `Fuzzphony\Core\Search\Access`,
  `Fuzzphony\Core\Search\FederatedSearch`, `Fuzzphony\Core\Search\FederatedResult`, `Fuzzphony\Core\Query\ManyMatch`
- Search log: `Fuzzphony\Core\Analytics\SearchLog`, `Fuzzphony\Core\Analytics\SearchRecord`,
  `Fuzzphony\Core\Analytics\RecordStatus`, `Fuzzphony\Core\Analytics\QueryRedactor`,
  `Fuzzphony\Core\Analytics\SearchAnalytics`, `Fuzzphony\Core\Analytics\IpMode`, `Fuzzphony\Core\Analytics\LogOptions`, `Fuzzphony\Core\Analytics\ForgetOptions`,
  `Fuzzphony\Core\Analytics\QueryStat`, `Fuzzphony\Core\Analytics\LoggedSearch`
- Ranking and thresholds: `Fuzzphony\Core\Ranking\RankingProfile`, `Fuzzphony\Core\Ranking\Thresholds`,
  `Fuzzphony\Core\Ranking\RelevanceThresholds`, `Fuzzphony\Core\Ranking\TypoThresholds`,
  `Fuzzphony\Core\Ranking\RescueThresholds`, `Fuzzphony\Core\Ranking\LimitThresholds`,
  `Fuzzphony\Core\Ranking\FuzzyMode`
- Database: `Fuzzphony\Core\Database\Connection`, `Fuzzphony\Core\Database\PdoConnection`
- Schema: `Fuzzphony\Core\Schema\SchemaPlan`, `Fuzzphony\Core\Schema\Statement`
- Sync: `Fuzzphony\Core\Sync\ReindexOptions`, `Fuzzphony\Core\Sync\ReindexResult`
- Record linkage (experimental): `Fuzzphony\RecordLinkage\Attribute\AsLinkProfile`, `Fuzzphony\RecordLinkage\Definition\LinkProfile`,
  `Fuzzphony\RecordLinkage\Definition\Comparator`, `Fuzzphony\RecordLinkage\Definition\ProfileDefinition`, `Fuzzphony\RecordLinkage\Definition\Rule`, `Fuzzphony\RecordLinkage\Linker`,
  `Fuzzphony\RecordLinkage\LinkQuery`, `Fuzzphony\RecordLinkage\LinkResult`, `Fuzzphony\RecordLinkage\Candidate`, `Fuzzphony\RecordLinkage\Active\Advice`, `Fuzzphony\RecordLinkage\Active\NextLabel`,
  `Fuzzphony\RecordLinkage\Scoring\FieldComparison`, `Fuzzphony\RecordLinkage\Scoring\Verdict`, `Fuzzphony\RecordLinkage\Scoring\MatchThresholds`,
  `Fuzzphony\RecordLinkage\LinkExplanation`, `Fuzzphony\RecordLinkage\LinkWeights`, `Fuzzphony\RecordLinkage\Exception\LinkageNotTrained`,
  `Fuzzphony\RecordLinkage\Security\LinkAuthorizer`, `Fuzzphony\RecordLinkage\Weights\WeightsProvider`,
  `Fuzzphony\RecordLinkage\Review\BulkCriteria`, `Fuzzphony\RecordLinkage\Review\BulkOutcome`, `Fuzzphony\RecordLinkage\Review\BulkOptions`, `Fuzzphony\RecordLinkage\Review\ClusterInfo`, `Fuzzphony\RecordLinkage\Review\ReviewDecision`, `Fuzzphony\RecordLinkage\Review\DecisionOutcome`,
  `Fuzzphony\RecordLinkage\Review\MembershipStep`, `Fuzzphony\RecordLinkage\Review\MembershipTrail`, `Fuzzphony\RecordLinkage\Review\ReviewPage`, `Fuzzphony\RecordLinkage\Review\ReviewPair`,
  `Fuzzphony\RecordLinkage\Golden\CsvCell`, `Fuzzphony\RecordLinkage\Golden\GoldenField`, `Fuzzphony\RecordLinkage\Golden\GoldenRecord`,
  `Fuzzphony\RecordLinkage\Privacy\ErasureReport`, `Fuzzphony\RecordLinkage\Privacy\ErasureOptions`, `Fuzzphony\RecordLinkage\Privacy\SubjectReport`
- Doctor: `Fuzzphony\Core\Inspection\InspectOptions`, `Fuzzphony\Core\Inspection\InspectionReport`,
  `Fuzzphony\Core\Inspection\Check`, `Fuzzphony\Core\Inspection\CheckStatus`
- Observability: `Fuzzphony\Core\Observability\MetricsCollector`
- Exceptions: `Fuzzphony\Core\Exception\FuzzphonyException`, `Fuzzphony\Core\Exception\EngineFailure`,
  `Fuzzphony\Core\Exception\InvalidArgument`, `Fuzzphony\Core\Exception\InvalidConfiguration`,
  `Fuzzphony\Core\Exception\InvalidDefinition`, `Fuzzphony\Core\Exception\InvalidQuery`,
  `Fuzzphony\Core\Exception\ActorRequired`, `Fuzzphony\Core\Exception\AccessDenied`,
  `Fuzzphony\Core\Exception\RateLimited`, `Fuzzphony\Core\Exception\SearchRefused` (implemented by the three refusals),
  `Fuzzphony\Core\Exception\RebuildAlreadyRunning`, `Fuzzphony\Core\Exception\SchemaNotApplied`,
  `Fuzzphony\Core\Exception\UnknownIndex`
- Wizard: `Fuzzphony\Core\Wizard\Wizard`, `Fuzzphony\Core\Wizard\Suggestion`, `Fuzzphony\Core\Wizard\Decision`
- Doctrine: `Fuzzphony\Bridge\Doctrine\DbalConnection`, `Fuzzphony\Bridge\Doctrine\EntityLoader` (`load()`, `loadHits()`)
- Symfony: `Fuzzphony\Bundle\FuzzphonyBundle`, `Fuzzphony\Bundle\ApiPlatform\FuzzphonySearchFilter`

Added to these classes in 0.11 (no new class): `SearchBuilder::with(string ...$fields)` and `Hit::$data` (returned source columns, [Searching](searching.md#returning-source-fields-with)),
`IndexBuilder::returnable()` and the `returnable:` argument of `IndexBuilder::source()` / `sourceFromTable()`, `IndexDefinition::$returnable` and `IndexSource::$returnable`.

## Sidecar table

Fuzzphony never alters your tables. Each index lives in its own table, `fuzzphony_<index>`, in
[Fuzzphony's schema](configuration.md#fuzzphonys-schema) (`public` unless configured; [ADR 0001](adr/0001-sidecar-table.md)); see [Index definitions](configuration.md#concepts) for its contents.

Its columns: `tsv` (all fields' weighted vectors joined), `fz` (the fuzzy fields' normalised text), `exact` (the primary field's normalised
text), one `t_<field>` per field (its own vector: field scoping, restricted viewers), one `z_<field>` per fuzzy or
[`contains`](configuration.md#contains-on-a-field) field (its own normalised text), the filters' `f_<filter>` and the bookkeeping columns.
A per-field column whose value another column of the row holds is written empty (`Names::sharedColumns()`): `t_<field>` of an index of one
field (= `tsv`), `z_<field>` of the primary field (= `exact`) and of the only fuzzy field (= `fz`); a `contains` field always keeps its own,
because the index of these fields is over it. The row's `field_map` (text, `Names::fieldMap()`) lists those pairs as the row was written
(`t_name=tsv,z_name=exact`); each pair is a fact about that row whatever definition comes later. A reader takes the other column only
for a row written with the current map (`CASE WHEN s.field_map = 'z_name=exact' THEN s.exact ELSE s."z_name" END`, built by
`Names::fieldFuzzy()` / `fieldVector()`; an equality costs a row about as much as reading the column), and the row's own column for any
other row (NULL: every column filled). So a granted field's text that another definition put into `fz`, `exact` or `tsv` is never read
in place of an open field's column. A change that keeps the map (a weight, `code`, `granted`) touches no row; one that changes it also rebuilds an open-class index over a shared column
(its expression names the map), and the rows of another map are read from their own columns until `fuzzphony:reindex` rewrites them. Before the refresh functions are replaced, the apply
checks the one in the database: if it writes no `field_map` (an earlier release after a downgrade), every map is marked stale
(`!z_name=exact`): read from the row's own columns until a reindex. `field_map` is never dropped: a later definition still has to know which columns of a row are empty.

A fuzzy index also has `fuzzphony_<index>__vocab` (same schema): its words and their document counts, created by `fuzzphony:schema --apply` and rebuilt after every full reindex, for "did you
mean" ([ADR 0009](adr/0009-vocabulary-rebuilt-after-a-full-reindex.md)). It is additive.

An index with a `granted` field has two more indexes over the open (not granted) fields, `...__open_fz_<hash>` (trigram over their `z_`
columns) and `...__open_tsv_<hash>` (full text over their `t_` columns). A restricted viewer who holds none of the granted fields looks its words
up there instead of in `fz` / `tsv` (`OpenClass`, `TextConfigCache::openClass()`): the lookup only has to find a superset of the allowed
fields' own matches, the recheck against their columns decides, so the result is unchanged. The engine uses them only when both exist, are
valid and ready and each is smaller than the one it replaces (`fz`, `tsv`) (asked once per process, `resetCaches()`); a viewer who holds a granted field keeps
`fz` / `tsv`. The trigram one exists only when a granted field is fuzzy: otherwise the open fuzzy fields are every fuzzy field, the same
trigrams as `fz` for every row the current definition wrote, so the index would copy `fz` (and, never smaller, keep the gate off); such a
viewer looks its typos up in `fz` (a superset; a row an earlier definition wrote may hold a now-granted field's text there until the
reindex, which the recheck removes) and its words in `open_tsv`. Statements never name an index, only the expression it is over, so a
process that still trusts a dropped one runs the same statement without it.

An index with a `contains` field has one more, `...__contains_fld_fz_<hash>`: a trigram index over the `z_` columns of all `contains` fields
(`OpenClass::containsIndex()`). `ContainsSql` asks it for `LIKE '%part%'` on the normalised text; no search statement uses it. Its name ends
like those of the per-field indexes, so it is replaced like them: other `contains` fields give another hash, and the apply builds that index
before it drops the old one.

`fuzzphony_meta` (same schema) records, per index, the sidecar layout version, a hash of the
definition it was applied with and a hash of the definition its documents were built from; `fuzzphony:doctor` compares them with the current definition.
The `*` row records the shared objects (queue, normaliser, text configurations), compared by the doctor's "Shared objects" check.

## Multi-source indexes: how it is stored

An index with `sources:` (several SELECTs sharing one set of fields) keeps the layout above; only its key changes. A single-source index is untouched: same columns, same statements, no migration.

- The sidecar key `id` is **text** and holds a composite `<kind>:<id>` (`product:42`, `article:0b1d...`). A source name is a lowercase
  identifier, so the first colon always ends the kind. Two plain columns, `kind` and `src_id` (the raw id as text), come with it, and a
  secondary index on `kind`. Every statement of the engine keeps working on `s.id` (filters, facets, windows, ordering, highlight, the
  restricted-viewer machinery); a hit gets `kind` from the column and `id` from `src_id`, converted by that source's `id_type`.
- The document SELECT is a `UNION ALL` of one branch per source (`DocumentSql`), each aliasing the source's columns to the common fields
  and building the composite id. A refresh by ids pushes the ids of each kind into its own branch (`WHERE id = ANY(...)` on the source's
  own key), so a refresh of one document never scans another source.
- Watches belong to a source (`Watch::$source`; the shared registry `fuzzphony_watches` has a `source` column). A change queues
  composite keys; a TRUNCATE queues a rebuild of that source only (queue row `*:<kind>`); `fuzzphony:reindex <index> --source=<kind>`
  rebuilds the rows of one kind in place; a full reindex builds all sources into the `__next` table and swaps as usual.
- Queue and change-log tables carry the composite key as they carry any id. Ids are not unique across sources by construction, and a
  source's own ids must be unique inside it (the refresh keeps one row per key, like for a single source).

## One-to-many values: how they are stored and searched

A field or filter can take its values from a child table (`many: { from, key, column, limit }`: a customer with several addresses). Only an index that declares one pays for it; every other index is byte for byte unchanged.

- The document SELECT (`DocumentSql`) reads the values of a many field as one text, the first `limit` values by `ORDER BY column, id` joined
  with a space (no value is silently dropped past the limit: the doctor names the documents over it). The sidecar columns (`t_<field>`, `tsv`,
  `fz`, `z_<field>`) are built from that text exactly as for a plain field, so the candidate lookup, the fuzzy lookups, the highlight and the
  restricted-viewer machinery (a `granted` many field) work unchanged. Ranking therefore treats the field as a whole by default. For a field
  declared `rank: best` that the viewer may see, the text rank of a full-text candidate is
  `coalesce(nullif(greatest(R_F, ...), 0), <whole-field rank>)`, where `R_F` is the highest `ts_rank_cd` of the viewer's visible vector with the
  field's `t_<field>` replaced by one value's `t` (`s.t_a || v.t || s.t_c`), over the values that hold a positive query word (`v.t @@ q.tsany`, a
  correlated read of the values table by its primary key): same function, weights and normalisation, so the score scale is unchanged
  (`Engine\Postgres\Sql\BestValueRank`). A field the viewer may not see never enters the statement.
- A child table `fuzzphony_<index>__values (doc, field, ord, v, t, z)` holds one row per value (primary key `(doc, field, ord)`; `t` is the
  field's weighted vector of the value, `z` its normalised text). The refresh function rewrites the rows of the refreshed documents (DELETE + INSERT
  by `doc`) after the sidecar write, in its own transaction. They answer "which value matched" (`explainMatches()`) and the highlight of the best
  value; a search joins them only for a field declared `rank: best`, which adds one partial GIN per such field
  (`<values>_best_<field>` ON `t` WHERE `field = '<field>'`, created and dropped by `schema --apply`, checked by the doctor as "Values ranking").
  The option also adds a sidecar column `n_<field>` with the document's number of values (written by the refresh function of such an index only):
  a document with one value is ranked on the whole field, which is then exactly its best value, without reading the values table. Its stored
  vectors do not change, so the documents fingerprint leaves the option out; a NULL count (a document written before the option) only means its
  values are read, and the doctor suggests a reindex. The column is dropped by `schema --apply` when a field leaves `rank: best` (a full reindex builds the
  shadow table without it too), and the doctor compares a sample of the counts with the values table. The count reads the child table by the plain key
  column (no cast on it), so an index on the key serves it.
- A filter declared `same_row_as: <field>` adds a nullable `text[]` column `fr_<filter>_<hash>` to the values table (the hash covers the filter's
  name, `from`, `key`, `id`, the filter's column and the field, so a changed declaration gets a new, empty column; `schema --apply` drops the ones no filter
  expects; in the apply's transaction, with the new refresh function). A search couples only the filters whose column the catalog has
  (TextConfigCache::sameRow(): a found column is kept for the process, a missing one looked up again; "undefined column" for a kept one
  forgets it and retries the search once, outside a caller's transaction). The refresh function writes it on the field's rows from the same child row (`{}` when the row has no value, `ARRAY[value]`
  otherwise) and NULL on the other fields' rows; an older refresh function lists its columns, so it writes NULL ("not known": the
  document-level filter). Under `manyMatch('single')` a positive condition on the filter adds `coalesce(v.fr && ARRAY[...], true)` to the
  value-row subquery of the single-value check, of the best-value rank and of its `bestOrd`, and drops the one-value and one-word shortcuts;
  the filter's facet is counted per value row (`SearchSqlBuilder::coupledValues()`). The doctor checks it as "Same row".
- A many filter is a `text[]` column `f_<name>` of the sidecar with a GIN index: `city = 'Budapest'` is `f_city @> ARRAY[...]` (any match),
  a facet unnests the array, so it counts documents, never values (the array holds distinct values).
- The watch of the child table is derived from `from` and `key` (columns: the value column and the key): a change logs the owning document
  (old and new key through the shared watch log), so only that document is refreshed. A TRUNCATE queues a rebuild like any joined table.
- Not supported (refused by the definition): a multi-source index, a `code` field, the primary field (exact/prefix bonuses read one value).

## Why the combined vector is stored

The sidecar row keeps the combined vector `tsv` of all fields next to the per-field vectors (`t_<field>`). On the demo catalogue
(499 978 rows) `tsv` is 151 bytes of a 530-byte heap row (about 28%). A variant computing it from the per-field columns with a SQL function (no stored `tsv`, a function-based GIN index) was measured: common searches
became 25 to 49% slower. The stored vector stays: speed and exactness come first and storage is cheap. Per-column and per-index costs: [Benchmarks](benchmarks.md#what-each-option-costs-in-disk); the open-class indexes exist only for indexes with a `granted` field.

## Design decisions

Recorded as ADRs in [`docs/adr`](adr/).
