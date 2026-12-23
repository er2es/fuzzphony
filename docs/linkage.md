# Record linkage (experimental)

> **Experimental.** Record linkage is public and documented, but it carries no backward-compatibility promise until a later release declares it
> stable: its types, the `fuzzphony.linkage.*` configuration and the `fuzzphony:linkage:*` commands may change in a minor release. Nothing of it
> is built or registered unless you configure `linkage:`. Back to the [documentation index](README.md).

Record linkage answers "is this row the same person or company as that one?" for data that is messy: nicknames and married names, typos, swapped
day and month, missing fields, a company renamed or re-formed. It scores a pair of rows with a Fellegi-Sunter model, field by field, in bits, so
every result explains itself. It finds candidates in the sidecar index of your search index, so a lookup costs about as much as a search. Measured accuracy on public benchmark data, and where it is weak: [linkage-accuracy.md](linkage-accuracy.md).

## A profile

A profile names an index, the fields to compare (with a comparator for each), and how to find candidates (`block`):

```yaml
fuzzphony:
  linkage:
    pepper: '%env(FUZZPHONY_LINKAGE_PEPPER)%'   # required since 1.1.8: a secret kept outside the database ([the pepper](linkage-privacy.md#the-pepper))
    profiles:
      person:
        index: people            # an index with these fields
        locales: [hu, en]        # name rules and identifier checksums (Hungarian and English are included)
        compare:
          name: { comparator: person_name, also_against: birth_name }
          mother_name: person_name
          birth_date: date
          birth_place: place
          tax_id: { comparator: identifier, scheme: hu.tax_id }
        block: [tax_id, { key: birth_date, swapped: true, with: name }, { key: birth_date, swapped: true, with: mother_name }, name]
        dedupe: true
        rules:                   # bounded, explained adjustments after the sum (bonus, penalty, floor, cap)
          id_and_date: { all: { tax_id: exact_valid, birth_date: exact }, floor: match }
```

The rules apply wherever a pair is scored (a lookup, a dedupe run, `fuzzphony:linkage:evaluate`), so a `cap` veto or a `floor` that holds in `match()` holds in all three; a resumed dedupe run is refused (`--restart`) when the rules or thresholds changed since it started.

For Japanese, Chinese or Korean text a text comparator (`person_name`, `company_name`, `place`, `string`, `exact`) takes `fold: cjk` (`name: { comparator: person_name, fold: cjk }`; `fold: cjk_zh` also folds traditional Han characters to simplified ones): both values are folded (width forms, hiragana to katakana) and compared with and without the spaces between the characters, so `山田 太郎` and `山田太郎`, `김 철수` and `김철수`, `やまだ たろう` and `ヤマダタロウ` agree, and `太郎 山田` has the same tokens in another order. It is experimental; the field's index should use `analyzer: cjk` too (so the blocking reads the same fold). A kanji name and its reading are different strings (no dictionary), and there is no `ja` locale pack (honorifics, readings) yet; see [languages](languages.md#japanese-chinese-and-korean-experimental-analyzer-cjk).

A field is evidence once: a field read by `also_against` is not also a comparator of its own (the validator and the doctor say so). A field
with `granted` access cannot be compared. The demo's profiles and the rule sets of the benchmarks are in
[demo/config/packages/fuzzphony.yaml](https://github.com/er2es/fuzzphony/blob/main/demo/config/packages/fuzzphony.yaml) and
[tools/linkage](https://github.com/er2es/fuzzphony/tree/main/tools/linkage).

`fuzzphony:wizard` can draft a profile: it asks "Set up record linkage for this index?" (default no; `--linkage` answers yes), proposes comparators from the index fields and one blocking pass, and prints the validated profile with a rule sample and the pepper and retention reminder as comments ([commands](commands.md#the-configuration-wizard)). It is a starting point, not a tuned profile.

## Places: a gazetteer (experimental, opt-in)

By default a `place` comparator knows only the small maps of the locale pack (aliases such as `Bp.`, a place-to-region map, a Roman-numeral `ker.` stripper). A **gazetteer** compares places by what they are: every spelling (alias, historical name, district) of a place maps to one stable id, and the ids form a hierarchy (district, city, county, region).

```yaml
fuzzphony:
  linkage:
    gazetteer_paths: ['%kernel.project_dir%/config/places']   # directories with <locale>.places.csv; default [] = nothing changes
```

Plain PHP: `Linker::postgres(..., gazetteerPaths: [__DIR__ . '/places'])`. With no path the behaviour is exactly that of 1.1.6 (a test pins it).

**Data format.** One UTF-8 CSV per locale (`hu.places.csv`; no PHP files, nothing is executed), header required (each column once), one row per name:

```csv
id,name,kind,parent,valid_to
hu:budapest,Budapest,canonical,hu:central,
hu:budapest,Bp.,alias,hu:central,
hu:budapest-xi,Budapest XI. ker.,district,hu:budapest,
sk:bratislava,Bratislava,canonical,,
sk:bratislava,Pozsony,historical,,1920
```

`kind` is `canonical`, `alias`, `historical` or `district`; `parent` is the id of the containing place; `valid_to` is a year, information only (people are born under the old name, so it never excludes a match). Names are normalised like the `z_` columns (case, accents, punctuation), so `Pozsony` and `pozsony` are one key. A name that two different ids claim is **ambiguous**: it is dropped and reported, never guessed. A cycle in the hierarchy or a malformed row fails the load (limits: 20 MB and 200 000 rows per file; 200 000 names take about 0.9 s and 43 MB resident to load, parsed once per process).

**What changes.** The levels stay `exact`, `close`, `same_region`, `disagree`, `missing`, so trained weights keep their schema and rules keep working. When both places are known: the same id is `exact`; one place inside the other (Budapest and Budapest XI) is `close`; two places that share a containing place are `same_region`; anything else is decided as before (spelling similarity, the pack's region map). Unknown names behave exactly as without a gazetteer, a typo of a historical name stays `close` to it. The order of precedence is gazetteer, your locale pack, the shipped pack.

**Rules of the data.** The label an id is shown and compared by is its `canonical` name (else a `district`, else the smallest name), whatever the row order. When several files are loaded, a name that two files give to different ids is ambiguous and dropped, a second parent for an id is ignored (the first file wins) and a cycle that only the combination makes is cut; the doctor lists all of these as warnings. A shared containing place makes two places `same_region`, a country-level root included: keep the top level of the hierarchy at region size, or every pair inside one country becomes `same_region`.

**Turn it on with care.** The place levels now mean something else, so re-train after enabling it (the comparator hash of a place field covers the gazetteer, so weights and labels made before a change of it are stale); `fuzzphony:doctor` warns while the active weights were trained without this very gazetteer (the training stores a fingerprint of it in the weights' stats). It changes scoring of candidates that blocking already found; **blocking still sees the raw spelling**, so a place used as a block key is not made better by it. A wrong alias merges people: the data decides the quality, validate a file offline with `fuzzphony:linkage:places:check <file>` and see how two names compare, without and with the gazetteer, with `fuzzphony:linkage:places:compare Vienna Wien`.

**What is shipped.** Two small samples, for tests and as templates: [`hu.sample.csv`](../src/RecordLinkage/Resources/places/hu.sample.csv) (Budapest districts, county seats, a dozen historical names of towns outside today's Hungary) and [`en.sample.csv`](../src/RecordLinkage/Resources/places/en.sample.csv) (exonyms and endonyms such as Vienna / Wien, Cologne / Koeln, Prague / Praha, Florence / Firenze, Naples / Napoli, with their regions; British and American cities with county or state; a few historical names such as Danzig). Nothing is loaded unless you copy a sample into a gazetteer directory as `<locale>.places.csv`; the mechanism is the same for every locale a profile lists (`locales: [hu, en, de]` reads `hu.places.csv`, `en.places.csv` and `de.places.csv` from each directory, the files are merged, and a name two files give to different ids is ambiguous and dropped), so another language is a file of the same format, validated by `fuzzphony:linkage:places:check`. **Provenance of the samples:** both files were written for this project, in this repository, by the maintainers with the help of an AI assistant: the git history is their only origin. No third-party database, dump or API was imported and nothing was copied from one. Place names are facts, and the files are released with the rest of the package under the MIT licence. They are samples, not proofread by native speakers yet (the [review kits](review-kits) are ready), so a row may be wrong or missing; if you believe one is copied from a protected source, open an issue. Real data (GeoNames, an official list) is yours to bring and to verify; no other language is shipped yet. What it brings on the generator is measured in [linkage-accuracy.md](linkage-accuracy.md#place-gazetteer). The demo's **Places** page (Linkage menu) lists, edits and tries both samples; its editor writes only the demo's own copy of them.

![The demo's Places page: Vienna and Wien compared without and with the gazetteer (disagree against exact)](image/linkage-places.png)

## From a first lookup to a reviewed register

```bash
bin/console fuzzphony:schema --apply                   # the linkage tables (only when `linkage:` is configured)
bin/console fuzzphony:linkage:train person             # learn the weights from your data (per tenant with --tenant / --all-tenants)
bin/console fuzzphony:linkage:match person -s name='Kovács Jánosné' -s birth_date=1975-03-12
bin/console fuzzphony:linkage:dedupe person            # cluster the whole index (a batch snapshot); --workers=4 scores in 4 processes
bin/console fuzzphony:linkage:review person            # the open pairs, most uncertain first
bin/console fuzzphony:linkage:decide person 12 40 same --note='checked'
bin/console fuzzphony:linkage:evaluate person pairs.csv   # precision, recall and F1 on YOUR labelled pairs, with a threshold sweep
```

Options that are not in the examples: `train --sample=N --random-pairs=N --max-iterations=N --seed=N --min-rows=N` (the sampling and EM settings; the same data and seed give the same weights, `--min-rows` refuses a profile or tenant with fewer rows); `weights --version=N` shows that version's m/u table and `weights --activate=N` makes it the active one; `match --probe='{"name": "Kovács János"}'` takes the probe as JSON (the `-s` values win) and `match --review=0.7` overrides the review threshold for that run; `dedupe --score-part=i/N` is internal to `--workers` (its child processes use it); `audit --verify` verifies the whole chain (the default). All of them are in [Commands](commands.md).

From PHP: `$linker->profile('person')->asActor($actor)->match([...])` returns candidates with a verdict (match, review, non-match), a probability, a
similarity in percent, and the evidence of every field; `reviewQueue()`, `clusterOf()` and `decide()` are on the same object. Every gated call (lookup, review queue, clusters, decide, subject report, ...) goes through
the same gate as a search: authorization (`FUZZPHONY_LINK`, `FUZZPHONY_LINK_REVIEW`, `FUZZPHONY_LINK_DECIDE`, `FUZZPHONY_LINK_ERASE`), tenant
isolation, guards and one rate-limit token each (all gated `LinkQuery` methods can throw `RateLimited`); a viewer from whom a compared field is hidden is refused.

Tenants are optional, as in search: a profile on an index without a tenant column runs without one; on a tenant-scoped index it requires the tenant (weights, runs, decisions and the audit log are then kept per tenant). The demo's security sample shows the tenant-scoped variant.

A worked example from index to review queue: the [ERP duplicates recipe](recipes/record-linkage.md).

## Bulk decisions

When the top of the review band is clearly the same people, decide it in one call instead of one `decide` per pair. A call needs a probability bound and is a dry run until `--apply` (`--yes` still works):

```bash
# how many open pairs would be decided "same"? (prints the count, a seeded sample of keys, the probability range; changes nothing)
bin/console fuzzphony:linkage:decide-where person --decision=same --probability=">=0.97" --field=tax_id:equal
# apply (all or nothing), then revert the same selection if it was a mistake
bin/console fuzzphony:linkage:decide-where person --decision=same --probability=">=0.97" --field=tax_id:equal --note="tax id matches" --apply
bin/console fuzzphony:linkage:decide-where person --decision=same --probability=">=0.97" --field=tax_id:equal --apply --undo
```

- **Conditions** (ANDed): `--probability` (alias `--p`) is `=`, `!=`, `<`, `<=`, `>`, `>=` with a number from 0 to 1, or `between:LOW,HIGH`, and may be repeated; without any
  probability bound the call is refused. `--field=NAME:equal|different|both-present` compares the two rows of a pair on one compared field
  (`equal` and `different` need the field filled on both rows; the values are the compared, normalised ones). A field that is unknown or that the viewer may not
  see is refused with the same message. A viewer from whom any compared field is hidden is refused as for `decide`, so a selection never depends on a field its caller cannot see.
- **What is decided:** the open review pairs of the tenant (for `--undo`: its decisions of the kind given, **including those made by hand**: the dry run counts them, their notes are lost as with a single `undo`, the audit chain keeps the history). `--max` (default 1000, at most 10 000 in the
  library: `LinkQuery::bulkCeiling()`) is a limit, not a cut: more matching pairs than `--max` are refused, so the dry run is what is applied.
- **Same path as `decide`:** every pair goes through the same code under the mutation lock, in one transaction; the audit chain gets one row per pair
  (`via` is `bulk-api` or `bulk-command`), the note is stored as `bulk: <note>` (or `bulk` without one; no note when the profile keeps none). A pair whose row is gone or erased
  since the review run is skipped and counted. Decisions apply at the next dedupe run, as always.
- **Rate limit:** the whole call is one gated call and takes one rate-limit token (a dry run too), however many pairs it covers; `--max` bounds the work instead. A call without a probability bound, with `--max` out of range or with a note that is too long is refused before the gate and costs no token.
- **API:** `$linker->profile('person')->asActor($actor)->decideWhere(BulkCriteria::parse(['>=0.97'], ['tax_id:equal']), ReviewDecision::Same, options: new BulkOptions(apply: true))`; it needs
  `FUZZPHONY_LINK_DECIDE` and an identified actor, and returns a `BulkOutcome`.
- **Demo:** with `DEMO_ALLOW_DECIDE=1` the Review tab has a "Bulk decisions" panel: the answer, a relation (equal, different, both-present) per compared field, probability bounds, max pairs (at most 1000) and a note. A dry run shows the count and ten pairs and unlocks the apply button for exactly those criteria; after an apply, an undo button (with its own dry run) reverts the last run, hand-made decisions of the same pairs included, as `--undo` does.

## Active learning (experimental, opt-in)

Decisions are also training data. Three commands turn them into better weights and better thresholds; none of them changes anything that is live:

```bash
bin/console fuzzphony:linkage:next-labels person --limit=10   # the pairs most worth a human label
bin/console fuzzphony:linkage:refit person --dry-run          # check a candidate model fitted from the decisions
bin/console fuzzphony:linkage:refit person                    # store it as an inactive candidate
bin/console fuzzphony:linkage:advise person                   # a match and review threshold for a target precision
```

- **`next-labels`** lists open pairs near the match or review threshold, at most two per pattern of comparator levels (so ten labels are ten different
  situations, not ten copies of one), with the probability, why it was picked and the explained levels (keys and levels, never a value). Decide them with
  `fuzzphony:linkage:decide`. `--limit` is 1 to 50; `--tenant` for a tenant-scoped index; `--json`.
- **`refit`** re-estimates the weights from the decisions on top of the active model (`--prior-weight`, default 50 pseudo-counts, keeps it stable), holds back a
  share of the labels (`--holdout`, default 0.3) and stores a candidate only with enough `same` and `different` labels (`--min-per-class`, default 30) and when its
  log loss on the held-out labels is not worse than the active model's. The candidate is **never activated** here: compare it and switch with
  `fuzzphony:linkage:weights --activate=N`. Labels made under a model with other comparators (or another gazetteer) are stale and skipped (counted). The stored candidate is fit on all usable labels, while the reported held-out log loss belongs to the model fit on the training split only: it is the check, not a measurement of the stored model. `--dry-run` checks and stores nothing.
- **`advise`** recommends thresholds from the labels: the match threshold is the lowest probability whose point precision reaches `--target-precision`
  (default 0.99) on at least 20 labelled pairs, the review threshold keeps `--target-recall` (default 0.95) of the labelled `same` pairs. The Wilson 95 % interval
  of the precision is reported, with a note when the evidence is thin. It prints, it never applies.
- **API:** `$linker->profile('person')->asActor($actor)->nextLabels(10)` returns `list<NextLabel>` (experimental); the gate is the same as for the review queue. `->advise()` returns the read-only threshold advice (`Advice`, experimental; what `fuzzphony:linkage:advise` prints) and `->refitDryRun()` the held-out check of a refit candidate (an array report, nothing stored), both from the tenant's decisions and behind the same gate.
## Golden record (experimental, opt-in)

A cluster of the same person still holds several spellings. `dedupe.golden: true` computes the best value of every index field of a cluster **when you ask**, from the members' current values, by a chain of survivorship rules per field, each field with where its value is from. Nothing is stored but the manual overrides, so nothing is stale and nothing extra needs erasing.

```yaml
dedupe:
  golden:
    fields:
      name: [manual, most_frequent, most_recent]
      birth_date: [manual, most_frequent]
      # a field that is not listed uses [manual, most_frequent, most_complete, most_recent]
    recent_filters:
      # most_recent of `address` only looks at members whose `type` is one of these (the field needs a most_recent rule)
      address: {field: type, in: [home, billing]}
```

The rules narrow the candidates left to right, the next one breaks the ties: `manual` (an override), `source_priority` (the order of the sources of a
multi-source index), `most_recent` (the index's recency column), `most_complete` (most words, then most characters of this field), `most_frequent`
(the most common value, ignoring case and spaces), `longest`; the lowest key breaks what is left. An empty value never wins unless all are empty.

```php
$golden = $linker->profile('person')->asActor($actor)->forTenant($tenant)->golden($key);   // any member's key; null when the row is in no cluster
$golden->fields['name']->value;      // the surviving value
$golden->fields['name']->sourceKey;  // the member it comes from
$golden->fields['name']->rule;       // the rule that decided (also: single, agreed, key)
$golden->hiddenFields;               // fields left out because this viewer may not see them (counted, never named)
$linker->profile('person')->asActor($actor)->forTenant($tenant)->overrideGolden($key, 'name');  // this member's value wins `name` from now on
```

```php
$q = $linker->profile('person')->asActor($actor)->forTenant($tenant);
$q->goldenOfCluster(7);                  // by cluster id; null when there is no such cluster
foreach ($q->goldenExport(['name']) as $record) { /* every cluster, read page by page, constant memory */ }
$q->clearGoldenOverride($key, 'name');   // back to the rules; needs FUZZPHONY_LINK_DECIDE, audit action golden_clear
```

`recent_filters` narrows the candidates of a `most_recent` rule to the members whose other field has one of the listed values; the filter field follows the same visibility rule (if the viewer may not see it, the target field is hidden too).

`bin/console fuzzphony:linkage:golden person 42 --tenant=hu [--override=name] [--clear-override=name] [--cluster=7] [--json]` is the operator view (it runs as system and shows every field); `fuzzphony:linkage:golden:export person --format=csv|jsonl [--tenant=hu] [--cluster=7] [-f name]...` streams every golden record.

- **Gate and cost.** `golden()` is gated like `clusterOf()` (`FUZZPHONY_LINK`, the tenant, one rate-limit token, `golden:<profile>` in the search log, never a
  value); `overrideGolden()` needs `FUZZPHONY_LINK_DECIDE` and an identified actor. A viewer from whom a compared field is hidden is refused, as for every
  dedupe output. A read selects the members' rows once (at most the cluster size cap).
- **Fields you may not see.** A field the viewer may not see is neither read nor decided. The winner of a field depends only on that field's values, the
  members' source and recency column (visible to everyone, so a granted field cannot be the recency column) and the overrides, never on another
  field, so a restricted viewer's golden record does not change with what a granted field holds.
- **Overrides.** An override stores the member and the field, never a typed value (no new personal data); one per field and cluster, replaced by the next;
  it follows the member through merges and splits and is ignored (the doctor counts it) once the member is in no cluster. Every override is an audit
  row (`golden`, the actor, the member). A forget of a key and the offboarding of a tenant delete their overrides.
- **Not included.** Golden-value search is not there yet. The demo shows the golden record of an opened cluster in the Clusters tab, with a CSV / JSONL export (`DEMO_ALLOW_EXPORT`, off on a public bind; every CSV cell is defused against spreadsheet formulas, as in the console export) and, with `DEMO_ALLOW_DECIDE=1`, a Clear override button.

## Operating it

- **Connection:** `linkage:dedupe`, `linkage:train` (and the worker's retrain) hold a session-level advisory lock per profile and tenant (the key carries the schema): run them on a direct or session-pooled connection, not behind a transaction-mode pooler ([production](production.md#persistent-connections-and-pgbouncer)).
- **Training and freshness:** the weights are learned from your rows and retrained by the worker when they are out of date
  ([keeping it fresh](linkage-freshness.md)). A profile that is not trained, or whose comparators changed, refuses lookups.
- **Incremental clustering (opt-in):** `dedupe.incremental: true` keeps clusters, pairs and the review queue current between batch runs; the worker
  pulls what changed in the sidecar ([how it works, limits, when to run a batch](linkage-freshness.md#incremental-clustering-between-batch-runs-experimental-opt-in)).
  The demo's **Live changes** page shows it: a person changed into someone else leaves the cluster, with the worker's ledger row, the cluster before and after and the membership log.

  ![The demo's Live changes page after a person was changed into someone else: it left its cluster of two and is now a single row](image/linkage-live.png)
- **Golden record (opt-in):** `dedupe.golden` computes the best value per field of a cluster on read ([how](#golden-record-experimental-opt-in)); run `fuzzphony:schema --apply` once.
- **Review and audit:** decisions are stored with salted fingerprints of the rows and a hash-chained audit log.
- **Personal data:** erasure, subject access, retention and backup restores are covered in [linkage-privacy.md](linkage-privacy.md); roles and
  grants in [roles.md](roles.md).
- **Sizing:** a profile above about 250,000 rows needs its trigram index (`trigram_index: true`, the default for a profile with a name pass; run
  `fuzzphony:schema --apply`). On 1 million generated persons the lookup p95 was 211 ms without it and 63 ms with it (p99 529 and 116 ms, same recall);
  `fuzzphony:doctor` warns about a profile that switched it off on a larger index. The check does not look at tenant-scoped indexes.
- **Large registers (`dedupe.block_cap`):** the batch dedupe compares rows that share a blocking key; a key block of more than `block_cap` rows (default 500) is split by the birth year. On a 150,000-person set, `block_cap: 100` gave 35 % fewer candidate pairs and a 30 % shorter run for 0.12 point less recall ceiling (99.45 to 99.33 %), with the F1 slightly up; `50` gave 53 % fewer pairs and 48 % less time for 0.28 point. A 20,000-row set is unaffected. Keep 500 by default and consider 100 for registers of several hundred thousand rows; results change slightly, so it is a profile option, not a default.
- **Parallel scoring (`--workers`, `dedupe.workers`):** scoring the candidate pairs is the longest phase of a large dedupe (about 12,700 pairs per second in one process: 89 million candidate pairs at 750,000 persons take about two hours). `bin/console fuzzphony:linkage:dedupe person --workers=4` (or `dedupe: { workers: 4 }` in the profile as the default of the command) splits the candidate pairs into 4 fixed partitions by a hash of the first row's id and scores each in a child process of the same console command (no `pcntl`, so it runs on Windows too). Clusters, ids, review queue and counts equal the serial run. It costs 4 + 1 database connections and the memory of one run per process; leave it at 1 on a small register. A run interrupted in the scoring continues with `--resume`, which scores only the unfinished partitions (another worker count starts the scoring again); a failed child fails the run with a message naming it. `dedupe.worker_timeout` (seconds, default 21600 = 6 hours, 0 = no limit) bounds the whole scoring phase: a hung child cannot block the run forever, past the limit the parent stops all children, marks the run failed (`--resume` continues, nothing is swapped, the lock is released). Parallel scoring needs `proc_open`; where `disable_functions` turns it off, `--workers` above 1 is refused with a clear message and the serial run still works. The PHP API (`Linker`, `DedupeRun::run`) scores serially: `dedupe.workers` is ignored there, and `DedupeOptions(workers: 2)` without the command's child launcher is refused.
- **Quality:** measure on your own data with `fuzzphony:linkage:evaluate`; the [tools README](https://github.com/er2es/fuzzphony/blob/main/tools/linkage/README.md) numbers come from synthetic data with known ground truth.
- **Limits:** [known limitations](limitations.md#record-linkage-experimental).
