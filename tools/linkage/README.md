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

Measured at 20k rows, seed 42, default samples (throwaway postgres:17, Windows PHP), after the phase-4 review fixes: training person
108 s, company 26 s.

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
