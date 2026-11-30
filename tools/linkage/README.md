# Synthetic record-linkage data (generator)

`generate.sql` builds two tables with known ground truth, for the linkage benchmark and the demo (spec section 8 and 12):

| table | columns |
|---|---|
| `lk_person` | `id`, `locale` (hu/en), `name`, `birth_name`, `mother_name`, `birth_place`, `birth_date`, `tax_id`, **`entity_id`**, **`flags`** |
| `lk_company` | `id`, `locale`, `name`, `tax_number`, `reg_number`, `city`, **`entity_id`**, **`flags`** |
| `lk_corruption_rates` | the header: one row per corruption kind and structural share, with its rate and a note |

`/tools` is `export-ignore` (like the other dev material), so none of this ships with `composer require`.

## Usage

```bash
psql -v rows=100000 -v seed=42 -f tools/linkage/generate.sql    # run from the repo root (the script \ir-includes pools.sql)
php tools/linkage/verify-ids.php [pgsql-dsn]                    # PHP checksum check (env FUZZPHONY_LINKAGE_DSN)
psql -v rows=100000 -v seed=42 -f tools/linkage/verify.sql      # determinism, counts, histogram, observed vs configured rates
```

* `rows` = persons + companies together (default 100000, the demo default; dev 20000; benchmarks 1M / 10M). Persons : companies = 3 : 1.
* `seed` = integer; the same seed gives byte-identical tables (`setseed`, no parallel plan: `random()` is parallel restricted).
* One `INSERT .. SELECT` per table, no PL loop. Measured on a throwaway `postgres:17` container: 100k rows 6.6 s, 500k 17.6 s, 1M 31.7 s.

## How the truth is encoded

* Entities are drawn first (a real person / company), then 1 to 4 variants (rows) per entity: 40 % of entities have 1 row, 45 % 2, 12 % 3,
  3 % 4 (geometric-like tail; the last entity is cut by the row limit). Rows are shuffled, so duplicates are not adjacent.
* **`entity_id`**: rows with the same value are the same real person/company. It is a plain column the index never reads or indexes: the
  benchmark and the demo's Ground-truth badge join on it.
* **`flags`**: `text[]` with the corruptions applied to that row (empty = the row is the clean entity record). The demo's example chips and
  the verification use it. Names: person `typo accents nickname married_form order_swapped day_month_swap year_off missing_birth_name
  missing_mother mother_typo mother_other missing_place missing_date abbrev_place id_typo id_missing`; company `typo accents missing_city abbrev_place
  legal_form_changed legal_form_dropped tax_typo tax_missing reg_typo reg_missing`.
* Every variant (also the first of an entity) is corrupted independently, so no row is guaranteed clean.

## Data shapes

* hu people (2/3 of entities): family order `Kovács János`; family/given names from frequency arrays with Zipf weights (family s = 0.7,
  given s = 0.9, places s = 1.2); mother's name; birth place; birth date 1935-2008; 10-digit adóazonosító jel (`8` + days since 1867-01-01 +
  3 serial digits + check digit mod 11, valid); 40 % of women married: the variant may carry `Kovácsné` or `Kovács Jánosné` while
  `birth_name` keeps the maiden name; 4 % `Dr.`.
* en people: `John Smith`, Census-like names, 3 % `Dr`, 3 % of men `Jr`/`Sr`, nicknames (Bill, Bob, Liz); no tax id (blank).
* hu companies: `Pannon Tanácsadó Kft.`, `Kovács és Társa Bt.`; forms Kft. / Zrt. / Bt. / Nyrt.; adószám `NNNNNNNN-V-CC` with a valid check
  digit; cégjegyzékszám `CC-FF-NNNNNN` (court 01-20, form code 09 Kft., 06 Bt., 01 Zrt./Nyrt.).
* en companies: `Acme Consulting Ltd`, `Smith & Sons LLC`; Ltd / LLC / Inc; EIN `NN-NNNNNNN` with a valid prefix as tax number, an
  8-digit UK company number as registration number.

## Corruption rates (independent per variant; defaults, edit `lk_corruption_rates` in `generate.sql`)

| kind | rate | applies to |
|---|---|---|
| typo (one delete / transposition / substitution in the name) | 0.15 | person, company |
| accents removed | 0.10 | hu rows (flag only when something changed) |
| nickname | 0.10 | person |
| married form | 0.50 | married women |
| order swapped | 0.06 | person |
| day/month swap | 0.04 | person (day <= 12, day != month) |
| year +-1 | 0.04 | person |
| missing birth name / mother / place / date | 0.25 / 0.15 / 0.10 / 0.04 | person |
| mother name typo (one edit) / another mother name (a registration error) | 0.06 / 0.00 (off, see below) | person (mother name not empty) |
| missing city | 0.06 | company |
| abbreviated place (Bp., Debr.) | 0.06 | person, company |
| legal form changed / dropped | 0.06 / 0.08 | company |
| id typo (one digit; the checksum then fails) | 0.05 | each id |
| id missing | 0.12 | each id |

`verify.sql` prints observed rate, denominator and configured rate per kind (all within tolerance at 100k rows). `verify-ids.php` shows
that 100 % of uncorrupted tax ids and adószámok validate with `IdSchemes` and 100 % of the typo'd ones fail; registration and EIN numbers have
no checksum (format only), so their typos usually still validate.

## Reviewing the data

The name, nickname and settlement lists in `pools.sql` are real, common names written by hand, not the official KSH tables. Sizes: hu 200 family
names, 150 + 150 given names (female / male, almost all with a nickname: Katalin-Kati, Erzsébet-Erzsi, János-Jani, István-Pista), 300 settlements;
en 194 family names, 100 + 99 given names (William-Bill ...), 77 places; company words 59/58 (hu) and 50/40 (en). Name ranks follow Zipf weights
(entries may carry an explicit weight as `value:nickname:weight`). The hu settlement weights are **approximate** population-like numbers
(Budapest about 17.5 % of the pool, then the county seats, then a flatter tail; towns below the first ~70 have tiered guesses, not real
populations). The pool header lists which parts are approximate. A Hungarian speaker should review them before they are shown in public.

## Training bench (`train-bench.php`)

```bash
php tools/linkage/train-bench.php [--setup] [--probes=2000] [--sample=20000] [--random-pairs=200000] [--seed=42] [--profile=person]
```

Trains both profiles with the `Trainer` (no labels; `entity_id` is read only to measure) and prints the m/u table, the m of the true
pairs next to the trained m, and precision/recall of the lookup at the thresholds with the comparators' priors only vs the trained weights.
Probes are 2 000 rows in md5 order among all rows (singletons too); a predicted pair = a candidate with P >= threshold. The person profile
has no own `birth_name` comparator: for the unmarried it is a copy of the name and would count an exact name twice (FS assumes
independence); `name` reaches it through `alsoAgainst`.

Measured at 20k rows, seed 42, default samples (throwaway postgres:17, Windows PHP 8.4 without opcache): training person 129.8 s,
company 27.1 s before phase 5; now 38.5 s / 11.8 s with the per-field trigram index (the default), 77.0 s / 19.0 s with
`trigram_index: false`. The trained weights are byte-identical (`--dump=<prefix>` writes the whole model; old and new diff empty).
Where the time went: the planner, not the round trips. Each `<%` condition on `fz` costs about 1 ms of planning (pg_trgm's selectivity
runs word_similarity() over the column's 100 most common values and histogram), so a name pass planned in 2.2 ms and ran in 0.7 ms.
The trigram index's expression gets statistics target 10 (planning 0.14 ms per condition) and the training sends its blocking
statements in batches of 50 (one transaction, one pg_trgm setting). u from 200 000 random pairs takes ~11-20 s of the rest
(a person name is parsed once per memo, see Comparator::MEMO); the sample defaults stay (20 000 rows, 200 000 pairs).

| profile | weights | P>=0.50 | P>=0.80 | P>=0.90 | P>=0.95 | P>=0.99 |
|---|---|---|---|---|---|---|
| person | priors | 87.3 / 99.2 | 92.2 / 99.2 | 93.7 / 99.1 | 96.1 / 98.9 | 98.7 / 98.5 |
| person | trained | 90.2 / 99.2 | 95.3 / 99.2 | 96.5 / 99.2 | 96.8 / 99.2 | 98.3 / 99.1 |
| company | priors | 58.8 / 98.8 | 83.1 / 98.7 | 86.4 / 98.4 | 87.2 / 98.4 | 95.5 / 97.5 |
| company | trained | 71.6 / 98.9 | 81.3 / 98.9 | 87.2 / 98.9 | 90.9 / 98.7 | 96.9 / 98.6 |

(precision % / recall %). The trained m is within 0.05 of the truth's m on every level that carries matches (name
family_given_close 0.10 vs 0.15 is capped by the monotonic order). Trained person precision is below the priors at P>=0.99, trained
company precision below them at P>=0.80; recall is never lower.

Company lambda was an identifiability artefact, not "the data": EM on the candidate union with the blocking key in the likelihood
took look-alikes (same name and city, other or missing ids) for matches: lambda 0.44 against a true share <= 0.24, trained precision
59.7 / 72.4 / 81.3 / 82.7 / 94.6 (below the priors from P>=0.80). The final lambda now leaves out what the passes that found a pair
blocked on (lambda 0.19); holding the identifiers at their prior m instead made it worse (0.57). The generator's company names still
come from small word pools, so many different companies share name and city and differ only in often missing ids: company
precision stays the lowest. A training with lambda above `TrainOptions::$lambdaWarning` (0.3) warns in the train output and the doctor.

The mother names carry typos (`mother_typo`); `mother_other` = 0.02 (a wrong mother name 2 % of the time) lowered person precision
below the priors at P>=0.5 (86.0 vs 87.3), so it is off by default. Before, a mother name never differed within an entity and the
trained m of every non-exact level was < 0.0005 (-11 bits: one real typo vetoed a match); trained m is now floored at 1e-3.

## Lookup bench (`lookup-bench.php`)

```bash
php tools/linkage/lookup-bench.php [--setup|--apply] [--trigram] [--probes=2000] [--frequent=200] [--explain] [--profile=person] [--dump=<file>]
```

2 000 probes (md5 order among rows with a duplicate, 200 warm-up probes first) with the comparators' priors; candidate recall = true pairs
(the probe row and another row of its entity) among the returned candidates (limit 100). Latency is split into SQL (the whole
transaction: BEGIN, the pg_trgm setting, the statement, COMMIT) and PHP (probe, statement, comparing, scoring). `--frequent` adds one
probe per most frequent name (the name pass's worst case). `--dump` writes every result without timing: a change to the comparators
or the scoring must diff empty (phase 5 did: 4 400 results byte-identical before/after).

Seed 42, warm, throwaway postgres:17 (shared_buffers 1-2 GB, fsync off) on Docker Desktop, Windows PHP 8.4 without opcache:

| rows | profile | trigram index | recall | p50 | p95 | p99 | SQL p95 | PHP p95 | frequent names p95 (SQL p95) | capped |
|---|---|---|---|---|---|---|---|---|---|---|
| 100k | person | before phase 5 | 99.76 % | 7.4 | 35.8 | 67.4 | 16.4 | 18.9 | 43.0 (15.7) | 1.9 % |
| 100k | person | off | 99.76 % | 7.1 | 23.8 | 41.8 | 17.2 | 8.6 | 33.3 (17.8) | 1.9 % |
| 100k | person | on | 99.76 % | 5.0 | 15.5 | 27.1 | 7.2 | 8.8 | 23.6 (8.7) | 1.9 % |
| 100k | company | before phase 5 | 99.26 % | 4.4 | 9.1 | 18.5 | 3.4 | 4.7 | 17.0 (5.2) | 1.1 % |
| 100k | company | on | 99.26 % | 3.4 | 7.2 | 12.3 | 4.7 | 2.3 | 7.6 (4.5) | 1.1 % |
| 1M | person | off | 99.68 % | 23.0 | 113.2 | 262.2 | 97.5 | 17.9 | 164.8 (151.5) | 19.8 % |
| 1M | person | on | 99.68 % | 13.7 | 42.4 | 62.4 | 25.1 | 18.4 | 48.9 (33.5) | 19.8 % |
| 1M | company | off | 98.89 % | 9.6 | 23.7 | 39.1 | 15.4 | 9.5 | 32.6 (23.9) | 12.7 % |
| 1M | company | on | 98.89 % | 7.0 | 15.8 | 25.3 | 10.0 | 6.0 | 21.5 (17.1) | 12.7 % |

(ms; "off" = the phase-5 code with `trigram_index: false`, i.e. the name pass on `fz`; in the "before" rows BEGIN/COMMIT still counted as PHP.) The candidates are the same with and without
the index (the recheck reads the same text the index holds), so recall never moves. EXPLAIN: no Seq Scan on a sidecar in any run.

Findings and tuning:

* The slow tail was the `fz` superset: `fz` holds every fuzzy field, so a frequent name is also found where it is a mother's name or a
  place, and a short token (`marti`) reaches `mary`. "Marti Molly" at 100k: 17 906 rows rechecked on `fz` (596 ms), 7 521 on the
  index (158 ms). At 1M the frequent-name SQL p95 drops 152 -> 34 ms.
* PHP scoring, comparators + scoring per 600 candidates (300 probes, a fresh comparator set per probe, no opcache): 135-148 ms before,
  23.5 ms now; with opcache + tracing JIT 74 -> 15.5 ms. The spec's 5 ms is out of reach for interpreted PHP on this machine (one
  Jaro-Winkler of two names is ~3.4 us). Memos of objects are bounded at 1 000 entries: with 20 000 the cycle collector walked them
  and PHP p95 at 1M was 58 ms (17 ms at 1 000; 16 ms with the collector off).
* Thresholds and limits stay: text similarity 0.5 (0.6 would drop one-letter typos in 5-letter names, `szabo`/`szbo` is exactly 0.5),
  date pass 0.3, 200 candidates per pass. Person recall >= 99.68 % at 1M; company 98.89 % at 1M: the lost pairs sit in capped name
  passes of the generator's small company word pools (`Tóth és Társa Bt.` hundreds of times); a larger cap costs PHP linearly, so the
  dedupe phase (which reads the same passes) decides with its own numbers.
* Disk at 1M: the person index 32 MB next to `fz` 61 MB (sidecar 254 MB), the company index 13 MB next to 19 MB.

Decision: the per-field trigram index is the default for a linkage profile with a text pass (`trigram_index: true` unless set to
`false`). It is still scoped: built only when `linkage` is configured and only on an index such a profile links against.
## Similarity and the order of candidates

`Candidate::$similarity` (0..1, shown as a percentage) is one number for "how much does this record match the probe": the evidence in bits of
the fields that are present on **both** sides, divided by the evidence of the perfect candidate for this probe over the same fields, that is the
probe scored against itself (the exact level of every field, with the same frequent-value adjustments, so an identical record is exactly 100 %
whether its name is common or rare). A field missing on the probe or on the candidate counts on neither side: missing data is no disagreement.
Negative evidence is 0, nothing comparable is 0.

Because that can flatter a candidate compared on one field only, the candidate carries the coverage: `comparedFields` of `probedFields` fields
were compared (the demo shows "4/5 fields"; the CLI and `--json` carry both). Candidates are ordered by the total evidence in bits, then probability, kind
and id (visible, already scored values only: the order does not depend on hidden fields or other tenants). Bits, not similarity: the probability is
monotone in the bits but saturates at 1, and a 100 % similarity over one field must not outrank 98 % over four. Probability, bits and verdict are unchanged and still decide the verdict.
## Dedupe bench (`dedupe-bench.php`)

```bash
php tools/linkage/dedupe-bench.php [--setup] [--profile=person] [--cap=50] [--veto=0.1] [--block-cap=500] [--match=0.95] [--review=0.5]
     [--batch=20000] [--weights=<file prefix>] [--priors] [--lookup=1000] [--json]
```

Trains the profile (or reads the model cached by `--weights`), runs `DedupeRun` (`fuzzphony:linkage:dedupe`) with `--restart`, and
measures the live clusters against `entity_id` (read only here): pairwise precision / recall / F1 (pairs inside a predicted cluster vs
pairs of the same entity, over all rows), B-cubed precision / recall (per row: the share of its cluster that is its entity, and of its
entity that is its cluster), the cluster size histogram next to the truth's, clusters above the cap, the seconds per phase, and the
pair completeness of the set-based block keys (the true pairs that share a key under the cap, of all true pairs and of the true pairs the
lookup's blocking returns for `--lookup` probes; spec target >= 98 %).

How a run works (spec 13; `src/RecordLinkage/Dedupe`): **keys** (the sidecar streamed by id, block keys in PHP: the identifier and its
core; month/day (sorted when swapped) + the first 3 letters of a name token, any year; family + 3 letters of the nickname-canonical given
name and 3 letters of the family + the given name, per reading order and birth name; the same for company cores) into an UNLOGGED table;
**pairs** (one self-join, blocks of 2..`block_cap`, a larger block split by the birth year); **score** (both rows' compared columns, the
lookup's own Probe/comparators/Scorer and weights: a stored pair has exactly the probability `match()` gives; edges P >= review with at
least two compared fields present, vetoes P < `veto` kept only inside a component); **cluster** (`ConstrainedMerge` per component:
"same" decisions, then match edges by P; cap, veto, "different" wins); **swap** (one transaction under the per-tenant lock: cluster ids
carried over by the largest overlap, live members and review queue replaced). Each batch commits with the cursor; `--resume` continues.

Seed 42, trained weights (default samples), throwaway postgres:17, Windows PHP 8.4 without opcache; defaults `max_cluster_size` 50,
`veto` 0.5, `block_cap` 500, thresholds match 0.95 / review 0.5. All rows count (a row outside every cluster is a cluster of one):

| rows | profile | pairwise P / R / F1 | B-cubed P / R / F1 | clusters > cap | largest (truth max 4) | candidate pairs | run s (keys / pairs / score / cluster / swap) | key completeness (all / of lookup's) |
|---|---|---|---|---|---|---|---|---|
| 100k | person (75k) | 95.80 / 99.45 / 97.59 | 98.78 / 99.74 / 99.26 | 0 | 10 | 1 094 259 | 117.7 (5.0 / 7.0 / 104 / 4.2 / 0.9) | 99.62 / 100.00 % |
| 100k | company (25k) | 86.45 / 98.38 / 92.03 | 96.87 / 99.24 / 98.04 | 0 | 12 | 192 912 | 14.5 | 98.66 / 99.52 % |
| 500k | person (375k), `block_cap` 50 | 90.16 / 98.55 / 94.17 | 97.21 / 99.33 / 98.26 | 0 | 13 | 6 914 430 | 1 088 (30 / 39 / 829 / 185 / 5) | 98.68 / 98.85 % |

500k with the default `block_cap` 500 did not fit: the pair phase's self-join spilled more than the 2.5 GB left on the container's tmpfs
(the candidate pairs grow about quadratically with the rows while the name keys keep their width: 1.1M at 75k persons, ~7M at 375k with
cap 50). The first 500k attempt also showed the cluster phase loading all 6.6M vetoes into PHP (out of memory at 2 GB): fixed, they are
streamed now, and the run was finished with `--resume` from its cluster phase (the cursor kept keys, pairs and scoring). Phase 8 (10M)
has to narrow the name keys (the birth year in the key, not only as the split) or score in parallel parts; until then a large index
sets a smaller `block_cap`. Company at 500k was not run.

Cluster sizes at 100k (person, predicted vs truth): 1: 16 318 / 16 767, 2: 18 170 / 18 984, 3: 5 180 / 5 119, 4: 1 393 / 1 227, 5-12: 210 / 0.
The run time is the scoring of the candidate pairs in PHP (~10-15k pairs/s per process on this machine, about 14.6 candidates per person
row, mostly from the name keys); keys, pairs, clustering and the swap are seconds. PHP peak of the whole bench process 854 MB (its
truth and key maps included; the run alone was not measured separately).

Tuning (100k, both profiles; pairwise P / R, person | company):

| variant | person | company | note |
|---|---|---|---|
| veto 0.001 | 84.94 / 99.53 | 74.85 / 98.47 | chains of look-alikes pass the guard |
| veto 0.01 (the spec's start value) | 88.88 / 99.53 | 76.49 / 98.46 | largest company cluster 44 |
| veto 0.05 | 90.92 / 99.52 | 78.13 / 98.43 | |
| veto 0.1 | 91.69 / 99.49 | 79.12 / 98.42 | |
| veto 0.2 | 93.08 / 99.48 | 83.64 / 98.42 | |
| **veto 0.5 (default)** | **95.80 / 99.45** | **86.45 / 98.38** | a scored cross pair below review stops a merge |
| veto 0.01, cap 20 / 100 | 88.91 / 88.88 | 79.88 / 76.49 | the cap only bites on company look-alikes |
| veto 0.01, match 0.9 / 0.99 | 84.61 / 94.79 | 74.48 / 82.67 | recall 99.54 / 99.42 (person) |
| veto 0.1, block_cap 100 / 50 | 91.90 / 92.44 | 84.53 / 87.39 | recall 99.43 / 99.30, key completeness 99.54 / 99.37 |

Decisions: `veto` default 0.5 (equal to the default review threshold; a veto above a profile's review threshold acts as that threshold,
only pairs below review are vetoes), `max_cluster_size` 50 (no cluster reaches it with the veto; it stays the hard stop), `block_cap` 500
(a smaller cap buys company precision with recall: speed and storage are not the constraint here). No giant cluster in any variant.
Company precision stays the lowest for the reason of the training section (small word pools: many companies share name and city).
The doctor's guard-cut warning sits at 10 % of the match edges (the spec's 1 % would always fire with this veto: ~5 % here by design).

## Review queue and decisions (phase 7)

After a dedupe run, `bin/console fuzzphony:linkage:review person --tenant=hu` lists the open pairs (review band, guard-cut edges, suspended
decisions), the most uncertain first (closest to the match threshold), with the per-field explanation rebuilt from the stored levels and the
pair's own weights version; `--after=<cursor>` pages. `bin/console fuzzphony:linkage:decide person 42 977 same --note="same tax id"` stores
a decision (`--undo` removes it); the next dedupe run applies it. From PHP: `$linker->profile('person')->asActor($actor)->reviewQueue()`,
`->decide(42, 977, Decision::Same)`, `->clusterOf(42)`.

- Who: the gate's actor (`user:<id>`), `system:api` for `asSystem()`, `system:fuzzphony:linkage:decide` for the command; a decision needs
  an identified actor and `FUZZPHONY_LINK_DECIDE` (the queue `FUZZPHONY_LINK_REVIEW`, clusterOf `FUZZPHONY_LINK`).
- Stored: the decision, the note (at most 500 characters, `notes: false` forbids it), what the reviewer saw (probability, levels, weights
  version) and fp_v1 of both rows at decide time; the open pair leaves the queue at once. The same decision on unchanged rows is a no-op.
- Audit: one `__decision_log` row per decide/undo (action, decision, previous, actor, via, has_note, subject digest), hash-chained per tenant
  under the mutation lock (`audit_chain: false` turns the chain off); the doctor verifies the last 1 000 rows.
- After a row changed: `on_change: keep` (default) applies the decision and the doctor warns; `suspend` sends the pair back to review with its
  previous decision until someone decides again (with the current fingerprints).
- Conflicts: "different" wins over a chain of "same"; decide() lists the opposing decisions and says so, the run counts the "same" it leaves out.
- Roles: the search role reads `__clusters` and `__review` only; the worker role writes `__decisions` and `__decision_log` (only the hash
  columns updatable) and deletes the decided pair from `__review` (`fuzzphony:schema --dump-grants`).

## Evaluating on your own data

The generator measures the model on synthetic people; `fuzzphony:linkage:evaluate` measures it on **yours**, and answers "what happens to
precision, recall and the size of the review queue if I move the thresholds". Give it a CSV of pairs you have labelled by hand (or from a
trusted source), with a header:

```
key_a,key_b,label[,tenant]
42,977,same
42,13,different
ACME|7,ACME|9,1
```

`label` is `same`, `different`, `1`, `0`, `true` or `false` (any case); keys are the index's keys (a composite key in its canonical encoded
form, see [docs/configuration.md](../../docs/configuration.md#tables-with-a-composite-key)); the optional `tenant` column skips the pairs of
another tenant than `--tenant`. A UTF-8 BOM and CRLF are fine; the file is streamed and refused above 256 MiB or 2 000 000 pairs.

```
bin/console fuzzphony:linkage:evaluate person pairs.csv --tenant=hu --errors=5
bin/console fuzzphony:linkage:evaluate person pairs.csv --thresholds=0.9,0.99,0.999 --what-if=match:0.99,review:0.8 --json
```

Each pair is scored exactly like a lookup candidate: row `key_a` is the probe (its visible values), row `key_b` the candidate, the active
weights of the profile (of `--tenant`), the same comparators. The command reads as the actor of `--tenant` / `--user` (like
`fuzzphony:linkage:match`): `FUZZPHONY_LINK`, the guards and the tenant apply, and a viewer who may not see every compared field is
refused. The report has

- the counts: lines, labelled same / different, scored, and the skipped ones by reason (`malformed`, a pair of one key twice,
  `unavailable` = a row that is missing, hidden by a guard or in another tenant, deliberately not told apart, and the `tenant` column of
  another tenant);
- TP / FP / FN / TN, precision, recall and F1 at the profile's **match** threshold (a pair is predicted "same" at P >= threshold) and at its
  **review** threshold, the **review band** (pairs between the two, and how many of them are truly the same);
- the **sweep** over the probability thresholds (default 0.5, 0.8, 0.9, 0.95, 0.99, 0.999) and the threshold with the best F1 (the highest
  one on a tie); a measure that is undefined (no predicted or no true pairs) is `n/a` / `null`, never 0;
- `--what-if=match:0.97,review:0.7` (either part; `0 < review <= match < 1`): the same table and band for hypothetical thresholds;
- `--errors=N` (up to 100): the N false positives (labelled different, P >= match) with the highest score and the N false negatives (labelled
  same, P < review) with the lowest, each with the two keys, bits, similarity and the level and bits of every visible field, no values.

A malformed line is counted and named by its line number only (the first 20 are listed); the exit code is 0, or 1 for invalid input (an
unreadable file, no header, a bad option, a profile that is not trained). The output is deterministic and the memory does not grow with the
file (counters per threshold; rows are loaded 500 pairs at a time). A sample on 20 000 generated rows, 5 000 same and 5 000 different pairs
(half of them sharing a birth date), with the comparators' priors as weights, 1.2 s:

| threshold | TP | FP | FN | TN | precision | recall | F1 |
|---|---|---|---|---|---|---|---|
| 0.5 (review) | 4995 | 797 | 5 | 4203 | 0.8624 | 0.9990 | 0.9257 |
| 0.9 | 4993 | 546 | 7 | 4454 | 0.9014 | 0.9986 | 0.9475 |
| 0.95 (match) | 4989 | 188 | 11 | 4812 | 0.9637 | 0.9978 | 0.9804 |
| 0.99 | 4978 | 138 | 22 | 4862 | 0.9730 | 0.9956 | 0.9842 |
| 0.999 | 4945 | 13 | 55 | 4987 | 0.9974 | 0.9890 | 0.9932 |

(615 pairs in the review band at 0.5..0.95, 6 of them truly the same.) Your own pairs are what counts: a labelled sample drawn from the
review queue and from the matches is a better yardstick than random pairs, which are almost all easy.
