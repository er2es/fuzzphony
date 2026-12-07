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

* `rows` = persons + companies together (default 100000, the demo default; dev 20000; benchmarks 1M). Persons : companies = 3 : 1.
* `seed` = integer; the same seed gives byte-identical tables (`setseed`, no parallel plan: `random()` is parallel restricted).
* One `INSERT .. SELECT` per table, no PL loop. Measured on a throwaway `postgres:17` container: 100k rows 6.6 s, 500k 17.6 s, 1M 31.7 s
  before the hard cases; with them (window functions for the look-alike pairs, more columns per variant) 100k rows take about 10 s on the same kind of container.

## How the truth is encoded

* Entities are drawn first (a real person / company), then 1 to 4 variants (rows) per entity: 40 % of entities have 1 row, 45 % 2, 12 % 3,
  3 % 4 (geometric-like tail; the last entity is cut by the row limit). Rows are shuffled, so duplicates are not adjacent.
* **`entity_id`**: rows with the same value are the same real person/company. It is a plain column the index never reads or indexes: the
  benchmark and the demo's Ground-truth badge join on it.
* **`flags`**: `text[]` with the corruptions applied to that row (empty = the row is the clean entity record). The demo's example chips and
  the verification use it. Names: person `typo accents nickname married_form order_swapped day_month_swap year_off missing_birth_name
  missing_mother mother_typo mother_other missing_place missing_date abbrev_place id_typo id_missing`, and the hard cases `second_marriage
  mother_married_form hyphenated_family second_given_dropped second_given_initial given_initial title_noise generation_marker place_typo place_alias`
  plus the hard-negative relation of the entity `twin sibling parent_child namesake` (on every row of both entities of a pair); company `typo accents
  missing_city abbrev_place legal_form_changed legal_form_dropped tax_typo tax_missing reg_typo reg_missing renamed_company relocated namesake_company`.
  A consumer (the demo's chips, a bench) selects rows with `'second_marriage' = ANY(flags)`.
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
| **second marriage** (the variant carries the second husband's family name; given name kept; birth name kept or empty, 50/50) | 0.50 | women with the trait (8 % of women, hu and en) |
| **mother in married form** (`Szabóné Kiss Mária`) | 0.20 | hu rows with a mother name |
| **hyphenated family name** (`Kovács-Nagy Éva`) | 0.05 | women (not with married form / second marriage) |
| **second given name dropped** / as an initial (`Kovács János P.`) | 0.30 / 0.15 | people with a second given name (25 % of entities) |
| **given name as an initial** (`Kovács J.`) | 0.03 | person (not with married form / nickname) |
| **title noise** (hu `Dr.` / `özv.`, en `Mr` / `Ms` appears, or the entity's Dr. is dropped) | 0.06 | person |
| **birth place typo** | 0.04 | person (not with alias / abbreviation) |
| **birth place alias / historical name** (`Kolozsvár` -> `Cluj-Napoca`, `Budapest` -> `Óbuda` / `Budapest III.`, `New York` -> `NYC`; pool `lk_place_alias`) | 0.35 | persons whose place has an alias |
| **generation marker shown** (`ifj.` / `id.`, `Jr` / `Sr`) | 0.60 | rows of Jr/Sr persons (3 % of en men and every parent_child pair) |
| **company renamed after a merger** (a completely new name; tax and registration number stay) | 0.04 | company |
| **company relocated** (the city changes; ids stay) | 0.06 | company (the legal form change is the existing `legal_form_changed`) |

Hard negatives (distinct entities that look alike; `entity_id` of their own, the flag on all rows of both entities of the pair): each person
entity is derived from the previous one with probability `hard_negative_share` (0.06, never two in a row), so about 12 % of the person
entities sit in a pair: **twin** 20 % of the pairs (same birth date, mother, place and family name, other given name), **sibling** 30 % (same
mother, place, family name, other given name, birth date +-300..2900 days), **parent_child** 20 % (same name and sex, 22..34 years apart: the younger gets
`Jr` / `ifj.`, the elder `Sr` / `id.` on 60 % of the rows), **namesake** 30 % (same name and birth date, other mother, place and tax id; the equal
birth date is forced, by chance it would be rarer). Companies: `hard_negative_share_company` 0.05, same name, legal form and city, other tax /
registration number (`namesake_company`, 9 % of the company entities). The shares are rows of the header table `lk_corruption_rates`.

`verify.sql` prints observed rate, denominator and configured rate per kind (all within tolerance at 100k rows; the denominators of the hard-case
kinds that depend on entity traits are estimated from the header shares) and the hard-negative counts, runs the generator twice and compares the md5 of both tables. `verify-ids.php` shows
that 100 % of uncorrupted tax ids and adószámok validate with `IdSchemes` and 100 % of the typo'd ones fail; registration and EIN numbers have
no checksum (format only), so their typos usually still validate.

## Reviewing the data

The name, nickname and settlement lists in `pools.sql` are real, common names written by hand, not the official KSH tables. Sizes: hu 200 family
names, 150 + 150 given names (female / male, almost all with a nickname: Katalin-Kati, Erzsébet-Erzsi, János-Jani, István-Pista), 300 settlements;
en 194 family names, 100 + 99 given names (William-Bill ...), 77 places; 9 cross-border towns (Kolozsvár, Pozsony, ...) are appended to the hu places
and `lk_place_alias` lists 25 places with their aliases (16 Budapest district forms); company words 59/58 (hu) and 50/40 (en). Name ranks follow Zipf weights
(entries may carry an explicit weight as `value:nickname:weight`). The hu settlement weights are **approximate** population-like numbers
(Budapest about 17.5 % of the pool, then the county seats, then a flatter tail; towns below the first ~70 have tiered guesses, not real
populations). The pool header lists which parts are approximate. A Hungarian speaker should review them before they are shown in public.

## Hard-case baseline (`hardcases-bench.php`)

```bash
php tools/linkage/hardcases-bench.php [--setup] [--profile=person|company] [--per-flag=400] [--sample=20000] [--random-pairs=200000] [--seed=42]
```

The measurement for the improvements that follow (name-less blocking passes, bonus / penalty and veto rules): per flag it probes up to 400 rows that
carry the flag (md5 order; the corruption flags only rows whose entity has another row, the hard negatives any row), with the comparators' priors and
with the weights the `Trainer` learns (as `train-bench.php`; the profiles and the probe columns are the same, `birth_name` is not probed), lookup limit 100,
non-matches included, the probe row itself excluded. Columns: **recall** = the true match is among the candidates, **top1 / top5** = it is the
candidate with the highest P / among the five highest, **review hit** = a true match with P >= 0.5 exists, **prec@t** = precision of all pairs (candidate
with P >= t) of the group's probes, **fm@t** = false-match rate: share of the probes with a candidate of ANOTHER entity at P >= t (for a hard-negative flag that
is the look-alike; the `(any row)` row carries the look-alikes in the share they occur in the data: about 12 % of the person entities). `with true` =
probes whose entity has another row (recall / top columns count those only; singletons are in the false-match columns). Rows "`<flag>, tax_id hidden`" probe
the same rows without the identifier (en persons have none at all, 12 % of the hu ones miss it, and the identifier passes are the only ones that do not
depend on the name); "tax_number + reg_number hidden" is the same for companies. Seed 42, 100k rows (75k persons, 25k companies), throwaway postgres:17 with the
per-field trigram index, Windows PHP 8.4 without opcache; training person 105 s, company 47 s, the probes 55 s / 15 s per weights.

#### person (75000 rows): trained in 104.5 s, lambda 0.0416

**priors weights** (8373 probes)

| flag | probes | with true | recall | top1 | top5 | review hit | prec@0.5 | prec@0.95 | fm@0.5 | fm@0.95 |
|---|---|---|---|---|---|---|---|---|---|---|
| (any row) | 400 | 400 | 99.0 | 98.2 | 99.0 | 98.8 | 66.1 | 85.2 | 26.2 | 12.2 |
| nickname | 400 | 400 | 99.5 | 99.0 | 99.5 | 99.5 | 68.4 | 88.9 | 23.8 | 10.0 |
| typo | 400 | 400 | 98.5 | 98.2 | 98.5 | 97.8 | 87.5 | 97.0 | 10.8 | 3.2 |
| married_form | 400 | 400 | 97.8 | 97.8 | 97.8 | 97.8 | 92.8 | 97.7 | 8.0 | 1.5 |
| second_marriage | 400 | 400 | 96.8 | 96.2 | 96.8 | 96.8 | 72.8 | 93.1 | 19.0 | 7.8 |
| mother_married_form | 400 | 400 | 99.5 | 99.2 | 99.5 | 99.5 | 70.8 | 90.4 | 20.0 | 7.2 |
| hyphenated_family | 400 | 400 | 99.2 | 99.2 | 99.2 | 99.2 | 65.3 | 86.2 | 28.5 | 10.5 |
| second_given_dropped | 400 | 400 | 99.2 | 97.8 | 99.2 | 99.2 | 68.0 | 87.4 | 26.8 | 11.0 |
| second_given_initial | 400 | 400 | 98.8 | 98.5 | 98.8 | 98.8 | 79.9 | 90.9 | 15.8 | 8.8 |
| given_initial | 400 | 400 | 97.2 | 96.2 | 97.2 | 96.8 | 91.5 | 94.4 | 7.5 | 4.2 |
| title_noise | 400 | 400 | 99.5 | 99.0 | 99.5 | 99.5 | 64.0 | 87.6 | 27.0 | 11.0 |
| place_typo | 400 | 400 | 99.8 | 99.2 | 99.8 | 99.8 | 73.4 | 91.4 | 19.8 | 8.0 |
| place_alias | 400 | 400 | 99.5 | 98.8 | 99.5 | 99.2 | 73.7 | 92.3 | 26.5 | 8.5 |
| twin | 400 | 309 | 99.0 | 87.4 | 99.0 | 99.0 | 33.9 | 40.8 | 92.0 | 88.0 |
| sibling | 400 | 314 | 100.0 | 100.0 | 100.0 | 100.0 | 63.0 | 87.5 | 20.5 | 7.5 |
| parent_child | 400 | 311 | 99.4 | 99.4 | 99.4 | 99.4 | 64.5 | 90.9 | 23.8 | 6.2 |
| namesake | 400 | 304 | 100.0 | 97.7 | 100.0 | 99.7 | 38.7 | 53.3 | 85.5 | 61.0 |
| (any row), tax_id hidden | 400 | 400 | 97.8 | 96.0 | 97.5 | 97.5 | 53.2 | 77.7 | 33.0 | 17.8 |
| married_form, tax_id hidden | 400 | 400 | 91.2 | 90.5 | 91.2 | 91.0 | 85.4 | 94.2 | 14.8 | 5.5 |
| second_marriage, tax_id hidden | 400 | 400 | 93.8 | 92.5 | 93.5 | 93.8 | 59.7 | 87.4 | 28.0 | 11.2 |
| hyphenated_family, tax_id hidden | 400 | 400 | 98.8 | 97.8 | 98.8 | 98.5 | 58.4 | 81.8 | 33.0 | 14.5 |
| twin, tax_id hidden | 400 | 309 | 97.4 | 75.1 | 97.4 | 97.4 | 28.6 | 38.8 | 94.0 | 91.0 |
| sibling, tax_id hidden | 400 | 314 | 98.7 | 98.4 | 98.4 | 98.4 | 48.4 | 80.6 | 28.0 | 11.2 |
| parent_child, tax_id hidden | 400 | 311 | 99.0 | 98.7 | 99.0 | 99.0 | 47.7 | 80.9 | 36.8 | 12.0 |
| namesake, tax_id hidden | 400 | 304 | 100.0 | 95.7 | 100.0 | 99.7 | 31.2 | 44.2 | 92.0 | 78.2 |

**trained weights** (8373 probes)

| flag | probes | with true | recall | top1 | top5 | review hit | prec@0.5 | prec@0.95 | fm@0.5 | fm@0.95 |
|---|---|---|---|---|---|---|---|---|---|---|
| (any row) | 400 | 400 | 99.0 | 98.2 | 99.0 | 99.0 | 68.4 | 83.6 | 25.8 | 13.8 |
| nickname | 400 | 400 | 99.5 | 99.0 | 99.5 | 99.5 | 68.6 | 84.2 | 26.8 | 12.5 |
| typo | 400 | 400 | 98.5 | 98.2 | 98.5 | 98.5 | 76.0 | 92.6 | 14.2 | 5.5 |
| married_form | 400 | 400 | 97.8 | 97.8 | 97.8 | 97.8 | 91.0 | 95.1 | 9.5 | 4.8 |
| second_marriage | 400 | 400 | 96.8 | 96.2 | 96.8 | 96.8 | 72.1 | 86.8 | 18.8 | 9.8 |
| mother_married_form | 400 | 400 | 99.5 | 99.2 | 99.5 | 99.5 | 78.5 | 90.0 | 18.2 | 10.2 |
| hyphenated_family | 400 | 400 | 99.2 | 99.2 | 99.2 | 99.2 | 56.2 | 79.1 | 33.8 | 18.8 |
| second_given_dropped | 400 | 400 | 99.2 | 97.8 | 99.2 | 99.2 | 75.5 | 85.9 | 22.5 | 13.2 |
| second_given_initial | 400 | 400 | 98.8 | 98.5 | 98.8 | 98.8 | 77.3 | 88.9 | 20.2 | 10.8 |
| given_initial | 400 | 400 | 97.2 | 96.5 | 97.2 | 97.2 | 89.8 | 92.1 | 9.0 | 6.8 |
| title_noise | 400 | 400 | 99.5 | 99.0 | 99.5 | 99.5 | 67.8 | 85.4 | 26.8 | 13.2 |
| place_typo | 400 | 400 | 99.8 | 99.2 | 99.8 | 99.8 | 72.5 | 85.3 | 20.8 | 11.2 |
| place_alias | 400 | 400 | 99.5 | 98.5 | 99.5 | 99.5 | 75.3 | 88.8 | 26.5 | 10.2 |
| twin | 400 | 309 | 99.0 | 88.0 | 99.0 | 99.0 | 34.7 | 39.9 | 92.5 | 91.2 |
| sibling | 400 | 314 | 100.0 | 100.0 | 100.0 | 100.0 | 65.7 | 90.2 | 20.0 | 7.0 |
| parent_child | 400 | 311 | 99.4 | 99.4 | 99.4 | 99.4 | 73.6 | 90.0 | 22.5 | 9.2 |
| namesake | 400 | 304 | 100.0 | 97.0 | 100.0 | 99.7 | 37.5 | 45.0 | 92.0 | 82.8 |
| (any row), tax_id hidden | 400 | 400 | 97.8 | 96.2 | 97.8 | 97.8 | 58.7 | 74.9 | 32.8 | 20.2 |
| married_form, tax_id hidden | 400 | 400 | 91.2 | 90.5 | 91.2 | 91.2 | 85.0 | 91.6 | 14.8 | 7.8 |
| second_marriage, tax_id hidden | 400 | 400 | 93.8 | 92.8 | 93.5 | 93.8 | 57.0 | 80.2 | 26.2 | 13.8 |
| hyphenated_family, tax_id hidden | 400 | 400 | 98.8 | 97.8 | 98.8 | 98.8 | 46.0 | 73.7 | 44.2 | 22.2 |
| twin, tax_id hidden | 400 | 309 | 97.4 | 76.1 | 97.4 | 97.4 | 31.7 | 38.0 | 94.0 | 92.2 |
| sibling, tax_id hidden | 400 | 314 | 98.7 | 98.1 | 98.4 | 98.7 | 52.1 | 78.4 | 27.2 | 13.0 |
| parent_child, tax_id hidden | 400 | 311 | 99.0 | 98.7 | 99.0 | 99.0 | 58.3 | 81.1 | 33.0 | 16.5 |
| namesake, tax_id hidden | 400 | 304 | 100.0 | 95.7 | 100.0 | 99.7 | 32.5 | 39.7 | 96.5 | 90.5 |

#### company (25000 rows): trained in 46.7 s, lambda 0.0396

**priors weights** (3900 probes)

| flag | probes | with true | recall | top1 | top5 | review hit | prec@0.5 | prec@0.95 | fm@0.5 | fm@0.95 |
|---|---|---|---|---|---|---|---|---|---|---|
| (any row) | 400 | 400 | 99.0 | 98.8 | 98.8 | 98.8 | 31.5 | 68.9 | 47.2 | 17.5 |
| typo | 400 | 400 | 95.8 | 95.2 | 95.2 | 94.5 | 78.7 | 93.5 | 10.5 | 3.0 |
| legal_form_changed | 400 | 400 | 98.0 | 97.5 | 97.5 | 97.5 | 45.5 | 82.4 | 49.5 | 15.5 |
| legal_form_dropped | 400 | 400 | 99.2 | 98.5 | 99.2 | 99.2 | 46.4 | 81.5 | 44.0 | 14.8 |
| renamed_company | 400 | 400 | 96.0 | 95.5 | 96.0 | 96.0 | 45.9 | 79.7 | 57.8 | 19.2 |
| relocated | 400 | 400 | 99.2 | 96.5 | 98.0 | 98.0 | 38.6 | 72.4 | 46.5 | 21.5 |
| namesake_company | 400 | 300 | 99.0 | 97.7 | 99.0 | 99.0 | 20.2 | 40.9 | 84.2 | 69.2 |
| (any row), tax_number + reg_number hidden | 400 | 400 | 85.8 | 70.8 | 80.8 | 81.8 | 13.1 | 17.3 | 71.5 | 60.2 |
| renamed_company, tax_number + reg_number hidden | 400 | 400 | 4.8 | 3.8 | 4.0 | 4.8 | 0.8 | 1.5 | 85.5 | 72.8 |
| relocated, tax_number + reg_number hidden | 400 | 400 | 88.0 | 38.5 | 68.5 | 73.8 | 12.2 | 15.2 | 73.0 | 59.5 |
| namesake_company, tax_number + reg_number hidden | 400 | 300 | 85.7 | 37.0 | 78.3 | 83.3 | 8.2 | 10.9 | 92.2 | 90.2 |

**trained weights** (3900 probes)

| flag | probes | with true | recall | top1 | top5 | review hit | prec@0.5 | prec@0.95 | fm@0.5 | fm@0.95 |
|---|---|---|---|---|---|---|---|---|---|---|
| (any row) | 400 | 400 | 99.0 | 98.8 | 99.0 | 98.8 | 50.1 | 92.1 | 40.2 | 6.2 |
| typo | 400 | 400 | 95.8 | 95.2 | 95.5 | 95.5 | 63.6 | 93.5 | 26.2 | 5.0 |
| legal_form_changed | 400 | 400 | 98.0 | 97.5 | 98.0 | 97.8 | 53.8 | 89.3 | 48.0 | 9.5 |
| legal_form_dropped | 400 | 400 | 99.2 | 98.8 | 99.2 | 99.2 | 54.8 | 88.0 | 43.0 | 10.2 |
| renamed_company | 400 | 400 | 96.0 | 94.5 | 96.0 | 96.0 | 52.9 | 92.2 | 50.8 | 6.2 |
| relocated | 400 | 400 | 99.2 | 96.8 | 98.5 | 99.0 | 49.6 | 91.9 | 42.0 | 7.2 |
| namesake_company | 400 | 300 | 99.0 | 98.0 | 99.0 | 99.0 | 28.6 | 63.4 | 87.0 | 38.8 |
| (any row), tax_number + reg_number hidden | 400 | 400 | 85.8 | 70.2 | 81.2 | 85.8 | 11.4 | 52.9 | 79.5 | 34.8 |
| renamed_company, tax_number + reg_number hidden | 400 | 400 | 4.8 | 3.8 | 4.0 | 4.8 | 0.6 | 4.0 | 94.8 | 42.8 |
| relocated, tax_number + reg_number hidden | 400 | 400 | 88.0 | 38.2 | 68.0 | 87.2 | 11.3 | 20.3 | 82.0 | 28.8 |
| namesake_company, tax_number + reg_number hidden | 400 | 300 | 85.7 | 36.0 | 78.3 | 85.0 | 7.3 | 26.1 | 95.5 | 84.0 |

What the baseline says (percent; trained | priors where they differ):

* **Twins** are not told apart: a twin probe finds its twin at P >= 0.95 in 91 % (priors 88 %) of the cases, top1 88 % (76 % without the id), precision at 0.95 only 40 %.
  **Namesakes** (same name and birth date, other mother / place / id) likewise: fm@0.95 83 % (priors 61 %; 91 % without the id), prec@0.95 45 %.
  Same-name companies in the same city: fm@0.95 39 % (priors 69 %), 84 % without the ids, prec@0.95 63 % (41 %). Siblings and parent / child pairs are mostly
  separated by the birth date (fm@0.95 7 / 9 %, 13 / 17 % without the id), about the level of the `(any row)` row (13.8 %).
* **Renamed companies** are found through the tax / registration number (96 % recall), without the ids only 4.8 %: a completely new name is not retrievable by name
  passes at all. A relocated company without ids is found (88 %) but ranked first in only 38 %.
* **Second marriage** was expected to be lost by the name-based blocking, and it is not: the given name is kept (a shared given-name token reaches
  the name pass) and the birth date pass blocks on the date plus a name token, so recall is 96.8 % (93.8 % without the tax id). It is the **precision** that
  suffers: prec@0.5 72 % / 57 % (hidden id) and fm@0.95 10 % / 14 %; with the birth name kept the true match would carry a second signal, but a probe cannot
  carry `birth_name` in this profile (it is only the `alsoAgainst` field of `name`), so a probe row of a second marriage compares its new name with the old record.
  The retrieval holds because the generator keeps the given name, the birth date and the mother's name through the second marriage; a record that also lost its date or given name would be lost.
* Hyphenated names (prec@0.5 56 %, fm@0.95 19 %; 46 % / 22 % without the id), the dropped second given name (fm@0.95 13 %) and title noise are
  the weaker spots among the cheap corruptions (they are retrieved, but get a low probability).
* Training helps the company precision (prec@0.95 92 % vs 69 %, fm@0.95 6 % vs 18 % on `(any row)`) and costs a little person precision at
  P >= 0.95 (83.6 vs 85.2), the same picture as the training bench.
* Candidate recall is >= 95.8 % in every row with the ids; without them >= 91 % for persons and >= 85.7 % for companies (the renamed ones excepted). The loss is in the **ranking and the verdicts**, not in the blocking, except for the renamed companies.

## Hard cases after the scoring rules (`--variant=rules`)

```bash
php tools/linkage/hardcases-bench.php --variant=rules|rules+birth [--weights-cache=<dir>] [--explain=<flag>]
php tools/linkage/lookup-bench.php --variant=rules
```

What changed against the baseline, all of it profile configuration (nothing is on by default):

* **One name-less pass** for persons: `{ key: birth_date, swapped: true, with: mother_name }` (a married woman keeps her birth date and mother).
  Tax-id-only and registration-number-only passes were already there; a company renamed completely and without ids keeps only its
  city, which no pass can turn into a candidate list worth scoring (the generator has no address), so that row does not move.
* **Scoring rules** (`rules:` of the profile, `Definition\Rule`): explicit, bounded adjustments applied **after** the Fellegi-Sunter sum, each one a line of
  the explanation named `rule:<name>` with its change in bits (level `bonus` / `penalty` / `floor` / `cap`). A rule fires when every `all:` clause holds,
  at least `any_min` (default 1) of the `any:` clauses hold and no `none:` clause holds; a clause names a compared field and the outcomes it accepts: a level, a
  note (`given_initial`, `both_valid`, `married_name`, `birth_name`, ...), `agree` (the strong agreements of the comparator), `disagree` (any other level that is not
  missing), `missing`, `present`, or for a date `years_apart>N`. Effects: `bits` (|bits| <= 30), `floor: review|match` (hard evidence: the weight is lifted just over
  that cut-off) or `cap: review|non_match` (a veto: just under it; a cap wins over a floor). A hidden field is never compared, so it is `missing` to a rule as well:
  a rule reads only what the viewer may see. The training does not read the rules: the weights stay the conditional-independence estimates, the rules correct
  the total where the fields are not independent (a birth date, a mother and a place agreeing are one family, not three coincidences). The bench's rule sets are
  [`rules-person.php`](rules-person.php) and [`rules-company.php`](rules-company.php) (the YAML shape), tuned on this data:

```yaml
rules:
  id_and_date:     { all: { tax_id: exact_valid, birth_date: exact }, floor: match }                      # second marriage with a tax id
  id_veto:         { all: { tax_id: both_valid }, bits: -10, cap: review }                                # two valid ids: two people
  date_veto:       { all: { birth_date: 'years_apart>15' }, none: { tax_id: agree }, cap: non_match }     # parent and child
  twin_guard:      { all: { birth_date: [exact, swapped], name: family_only }, none: { name: given_initial, tax_id: agree }, bits: -12, cap: review }
  name_conflict:   { all: { birth_date: agree, name: [disagree, similar] }, none: { tax_id: agree }, cap: review }
  name_only:       { all: { name: agree }, none: { birth_date: agree, mother_name: agree, tax_id: agree }, cap: review }
  sibling_guard:   { all: { mother_name: agree, name: family_only, birth_date: disagree }, none: { name: given_initial, tax_id: agree }, bits: -6 }
  mother_conflict: { all: { name: agree, birth_date: agree, mother_name: disagree }, none: { tax_id: agree }, cap: review }
  namesake:        { all: { name: agree, birth_date: agree }, any: { mother_name: disagree, birth_place: disagree, tax_id: disagree },
                     none: { mother_name: agree, birth_place: agree, tax_id: agree }, bits: -8, cap: review }
# company
  ids_agree:   { all: { tax_number: exact_valid, reg_number: exact_valid }, floor: match }
  id_conflict: { any: { tax_number: disagree, reg_number: disagree }, none: { tax_number: agree, reg_number: agree }, cap: review }
  id_veto:     { any: { tax_number: both_valid, reg_number: both_valid }, none: { tax_number: agree, reg_number: agree }, bits: -6 }
```

* **A field is evidence once** (`ProfileDefinition`): a field that is the `also_against` field of a comparator and a comparator of its own, a field read by
  two `also_against`, or an `also_against` naming its own field is a profile error (the demo's `birth_name: person_name` next to `name: { also_against: birth_name }`
  counted an unmarried person's name twice, +12 bits, and made namesakes matches).
* **The probe's birth name, once:** a probe may carry the `also_against` field (`birth_name`) when the viewer may see it and its name comparator; it is looked up by
  the name passes and compared by the name comparator only (`compareWithBirthName`): the better of the name's and the birth name's level, the birth name counting as
  `via_birth_name` at most (note `birth_name`), never added to the name. A candidate whose birth name equals the probe's name is now `via_birth_name` too (before,
  only a married form like "Kovácsné Nagy Éva" was). `rules+birth` probes the generator's `birth_name` column as well.

Same data, code and probes as the baseline (100k rows, seed 42); BEFORE = the baseline tables above, AFTER = `--variant=rules`; the last person column is
`--variant=rules+birth`. The person training ran with the extra pass (lambda 0.022 instead of 0.042: the date+mother pass brings more non-matches).

**person, trained weights** (before -> after)

| flag | recall | top1 | prec@0.5 | prec@0.95 | fm@0.5 | fm@0.95 | with the birth name probed: recall / top1 / prec@0.95 / fm@0.95 |
|---|---|---|---|---|---|---|---|
| (any row) | 99.0 | 98.2 -> 98.5 | 68.4 -> 81.3 | 83.6 -> 99.6 | 25.8 -> 16.0 | 13.8 -> 0.5 | 99.5 / 99.2 / 99.4 / 0.8 |
| nickname | 99.5 | 99.0 -> 98.5 | 68.6 -> 80.9 | 84.2 -> 99.1 | 26.8 -> 15.5 | 12.5 -> 0.8 | 99.8 / 99.2 / 98.9 / 1.2 |
| typo | 98.5 | 98.2 | 76.0 -> 83.6 | 92.6 -> 100.0 | 14.2 -> 8.2 | 5.5 -> 0.0 | 99.2 / 99.0 / 99.8 / 0.2 |
| married_form | 97.8 -> 98.5 | 97.8 -> 98.5 | 91.0 -> 98.1 | 95.1 -> 100.0 | 9.5 -> 2.2 | 4.8 -> 0.0 | 99.2 / 99.2 / 99.8 / 0.2 |
| second_marriage | 96.8 -> 97.8 | 96.2 -> 96.8 | 72.1 -> 80.4 | 86.8 -> 99.1 | 18.8 -> 10.2 | 9.8 -> 0.8 | 98.8 / 97.8 / 99.2 / 0.8 |
| mother_married_form | 99.5 | 99.2 -> 99.5 | 78.5 -> 88.6 | 90.0 -> 99.4 | 18.2 -> 10.5 | 10.2 -> 0.8 | 99.5 / 99.5 / 99.3 / 1.0 |
| hyphenated_family | 99.2 | 99.2 -> 98.5 | 56.2 -> 71.0 | 79.1 -> 98.8 | 33.8 -> 22.8 | 18.8 -> 1.2 | 99.5 / 99.2 / 98.7 / 1.5 |
| second_given_dropped | 99.2 | 97.8 -> 98.2 | 75.5 -> 83.0 | 85.9 -> 99.6 | 22.5 -> 15.2 | 13.2 -> 0.5 | 99.8 / 99.5 / 99.6 / 0.5 |
| second_given_initial | 98.8 | 98.5 -> 98.2 | 77.3 -> 87.1 | 88.9 -> 99.8 | 20.2 -> 12.2 | 10.8 -> 0.2 | 99.5 / 99.0 / 99.6 / 0.5 |
| given_initial | 97.2 -> 97.5 | 96.5 -> 96.0 | 89.8 -> 93.2 | 92.1 -> 100.0 | 9.0 -> 6.0 | 6.8 -> 0.0 | 99.0 / 98.5 / 99.8 / 0.2 |
| title_noise | 99.5 | 99.0 | 67.8 -> 81.4 | 85.4 -> 100.0 | 26.8 -> 16.0 | 13.2 -> 0.0 | 99.5 / 99.2 / 100.0 / 0.0 |
| place_typo | 99.8 | 99.2 | 72.5 -> 81.9 | 85.3 -> 98.9 | 20.8 -> 13.5 | 11.2 -> 0.8 | 99.8 / 99.2 / 98.7 / 1.0 |
| place_alias | 99.5 | 98.5 | 75.3 -> 86.2 | 88.8 -> 99.2 | 26.5 -> 14.5 | 10.2 -> 0.8 | 99.5 / 99.2 / 99.3 / 0.8 |
| twin | 99.0 -> 99.4 | 88.0 -> 95.8 | 34.7 -> 42.1 | 39.9 -> 98.8 | 92.5 -> 76.8 | 91.2 -> 0.8 | 99.7 / 97.4 / 98.6 / 1.0 |
| sibling | 100.0 | 100.0 -> 99.7 | 65.7 -> 84.0 | 90.2 -> 99.0 | 20.0 -> 10.2 | 7.0 -> 0.8 | 100.0 / 100.0 / 98.8 / 1.0 |
| parent_child | 99.4 | 99.4 -> 99.0 | 73.6 -> 84.1 | 90.0 -> 100.0 | 22.5 -> 13.0 | 9.2 -> 0.0 | 100.0 / 99.7 / 100.0 / 0.0 |
| namesake | 100.0 | 97.0 -> 96.4 | 37.5 -> 55.9 | 45.0 -> 94.9 | 92.0 -> 50.5 | 82.8 -> 4.5 | 100.0 / 97.4 / 95.1 / 4.5 |
| (any row), tax_id hidden | 97.8 -> 98.0 | 96.2 -> 97.0 | 58.7 -> 65.9 | 74.9 -> 99.5 | 32.8 -> 28.5 | 20.2 -> 0.2 | 99.2 / 98.5 / 99.4 / 0.5 |
| married_form, tax_id hidden | 91.2 -> 93.8 | 90.5 -> 91.5 | 85.0 -> 89.7 | 91.6 -> 99.0 | 14.8 -> 9.5 | 7.8 -> 0.2 | 97.0 / 94.8 / 98.3 / 1.2 |
| second_marriage, tax_id hidden | 93.8 -> 95.2 | 92.8 -> 92.5 | 57.0 -> 61.6 | 80.2 -> 98.5 | 26.2 -> 23.2 | 13.8 -> 0.8 | 96.8 / 94.8 / 98.6 / 1.0 |
| hyphenated_family, tax_id hidden | 98.8 | 97.8 -> 96.8 | 46.0 -> 58.5 | 73.7 -> 97.8 | 44.2 -> 34.0 | 22.2 -> 2.0 | 99.2 / 98.2 / 98.2 / 2.0 |
| twin, tax_id hidden | 97.4 -> 98.1 | 76.1 -> 88.0 | 31.7 -> 34.1 | 38.0 -> 95.8 | 94.0 -> 94.8 | 92.2 -> 2.2 | 99.0 / 92.2 / 96.0 / 2.5 |
| sibling, tax_id hidden | 98.7 | 98.1 -> 97.8 | 52.1 -> 61.5 | 78.4 -> 97.7 | 27.2 -> 21.2 | 13.0 -> 1.5 | 99.0 / 98.4 / 97.3 / 2.2 |
| parent_child, tax_id hidden | 99.0 | 98.7 -> 98.1 | 58.3 -> 68.3 | 81.1 -> 99.4 | 33.0 -> 28.2 | 16.5 -> 0.2 | 100.0 / 98.7 / 99.5 / 0.2 |
| namesake, tax_id hidden | 100.0 | 95.7 -> 92.4 | 32.5 -> 39.2 | 39.7 -> 87.4 | 96.5 -> 82.8 | 90.5 -> 9.0 | 100.0 / 94.4 / 88.0 / 10.0 |

**person, priors weights** (before -> after)

| flag | recall | top1 | prec@0.5 | prec@0.95 | fm@0.5 | fm@0.95 | with the birth name probed: recall / top1 / prec@0.95 / fm@0.95 |
|---|---|---|---|---|---|---|---|
| (any row) | 99.0 | 98.2 | 66.1 -> 78.3 | 85.2 -> 99.8 | 26.2 -> 17.2 | 12.2 -> 0.2 | 99.5 / 99.0 / 99.8 / 0.2 |
| nickname | 99.5 | 99.0 -> 98.5 | 68.4 -> 82.2 | 88.9 -> 99.6 | 23.8 -> 16.0 | 10.0 -> 0.2 | 99.8 / 99.2 / 99.6 / 0.2 |
| typo | 98.5 | 98.2 -> 98.0 | 87.5 -> 91.3 | 97.0 -> 100.0 | 10.8 -> 7.2 | 3.2 -> 0.0 | 99.2 / 99.2 / 100.0 / 0.0 |
| married_form | 97.8 -> 98.5 | 97.8 -> 98.0 | 92.8 -> 97.7 | 97.7 -> 100.0 | 8.0 -> 2.8 | 1.5 -> 0.0 | 99.2 / 99.2 / 99.8 / 0.2 |
| second_marriage | 96.8 -> 97.8 | 96.2 -> 96.8 | 72.8 -> 81.9 | 93.1 -> 99.3 | 19.0 -> 13.2 | 7.8 -> 0.5 | 98.8 / 97.5 / 99.4 / 0.5 |
| mother_married_form | 99.5 | 99.2 -> 99.5 | 70.8 -> 86.3 | 90.4 -> 99.8 | 20.0 -> 12.0 | 7.2 -> 0.2 | 99.5 / 99.5 / 99.8 / 0.2 |
| hyphenated_family | 99.2 | 99.2 -> 98.8 | 65.3 -> 77.8 | 86.2 -> 99.0 | 28.5 -> 19.0 | 10.5 -> 1.0 | 99.5 / 99.2 / 98.9 / 1.2 |
| second_given_dropped | 99.2 | 97.8 -> 98.2 | 68.0 -> 78.7 | 87.4 -> 99.8 | 26.8 -> 18.0 | 11.0 -> 0.2 | 99.8 / 99.0 / 99.8 / 0.2 |
| second_given_initial | 98.8 | 98.5 -> 98.0 | 79.9 -> 87.3 | 90.9 -> 99.8 | 15.8 -> 11.5 | 8.8 -> 0.2 | 99.5 / 99.0 / 99.8 / 0.2 |
| given_initial | 97.2 -> 97.5 | 96.2 | 91.5 -> 93.0 | 94.4 -> 100.0 | 7.5 -> 6.8 | 4.2 -> 0.0 | 99.0 / 98.5 / 99.8 / 0.2 |
| title_noise | 99.5 | 99.0 -> 99.2 | 64.0 -> 77.9 | 87.6 -> 99.8 | 27.0 -> 18.5 | 11.0 -> 0.2 | 99.5 / 99.5 / 99.8 / 0.2 |
| place_typo | 99.8 | 99.2 | 73.4 -> 82.6 | 91.4 -> 98.9 | 19.8 -> 15.0 | 8.0 -> 0.8 | 99.8 / 99.5 / 98.7 / 1.0 |
| place_alias | 99.5 | 98.8 -> 97.5 | 73.7 -> 82.2 | 92.3 -> 99.4 | 26.5 -> 18.8 | 8.5 -> 0.5 | 99.5 / 98.5 / 99.4 / 0.5 |
| twin | 99.0 -> 99.4 | 87.4 -> 95.8 | 33.9 -> 44.2 | 40.8 -> 98.6 | 92.0 -> 69.0 | 88.0 -> 1.0 | 99.7 / 97.4 / 98.6 / 1.0 |
| sibling | 100.0 | 100.0 | 63.0 -> 78.2 | 87.5 -> 99.3 | 20.5 -> 14.0 | 7.5 -> 0.5 | 100.0 / 100.0 / 99.1 / 0.8 |
| parent_child | 99.4 | 99.4 | 64.5 -> 80.6 | 90.9 -> 100.0 | 23.8 -> 15.5 | 6.2 -> 0.0 | 100.0 / 100.0 / 100.0 / 0.0 |
| namesake | 100.0 | 97.7 -> 98.0 | 38.7 -> 58.3 | 53.3 -> 95.1 | 85.5 -> 46.2 | 61.0 -> 4.2 | 100.0 / 98.0 / 95.3 / 4.2 |
| (any row), tax_id hidden | 97.8 -> 98.0 | 96.0 -> 97.0 | 53.2 -> 61.6 | 77.7 -> 99.8 | 33.0 -> 28.8 | 17.8 -> 0.2 | 99.2 / 98.8 / 99.8 / 0.2 |
| married_form, tax_id hidden | 91.2 -> 93.8 | 90.5 -> 91.0 | 85.4 -> 87.4 | 94.2 -> 99.0 | 14.8 -> 12.0 | 5.5 -> 0.2 | 97.0 / 95.5 / 98.3 / 1.0 |
| second_marriage, tax_id hidden | 93.8 -> 95.2 | 92.5 -> 91.5 | 59.7 -> 64.4 | 87.4 -> 98.8 | 28.0 -> 26.0 | 11.2 -> 0.5 | 97.0 / 94.0 / 98.9 / 0.8 |
| hyphenated_family, tax_id hidden | 98.8 -> 98.5 | 97.8 -> 97.2 | 58.4 -> 69.7 | 81.8 -> 98.5 | 33.0 -> 25.5 | 14.5 -> 1.2 | 99.0 / 98.2 / 98.4 / 1.8 |
| twin, tax_id hidden | 97.4 -> 98.1 | 75.1 -> 88.7 | 28.6 -> 32.6 | 38.8 -> 95.8 | 94.0 -> 91.8 | 91.0 -> 2.2 | 99.0 / 93.2 / 96.0 / 2.5 |
| sibling, tax_id hidden | 98.7 | 98.4 -> 98.1 | 48.4 -> 59.7 | 80.6 -> 97.7 | 28.0 -> 23.0 | 11.2 -> 1.0 | 99.0 / 98.4 / 96.5 / 2.0 |
| parent_child, tax_id hidden | 99.0 | 98.7 -> 97.4 | 47.7 -> 61.4 | 80.9 -> 99.7 | 36.8 -> 30.2 | 12.0 -> 0.2 | 100.0 / 98.7 / 99.8 / 0.2 |
| namesake, tax_id hidden | 100.0 | 95.7 -> 94.1 | 31.2 -> 41.1 | 44.2 -> 87.6 | 92.0 -> 70.2 | 78.2 -> 8.8 | 100.0 / 95.4 / 88.2 / 9.8 |

**company, trained weights** (before -> after)

| flag | recall | top1 | prec@0.5 | prec@0.95 | fm@0.5 | fm@0.95 |
|---|---|---|---|---|---|---|
| (any row) | 99.0 | 98.8 -> 98.2 | 50.1 -> 65.8 | 92.1 -> 97.6 | 40.2 -> 25.5 | 6.2 -> 2.8 |
| typo | 95.8 | 95.2 | 63.6 -> 71.5 | 93.5 -> 98.5 | 26.2 -> 20.8 | 5.0 -> 2.0 |
| legal_form_changed | 98.0 | 97.5 | 53.8 -> 62.0 | 89.3 -> 97.0 | 48.0 -> 34.5 | 9.5 -> 3.8 |
| legal_form_dropped | 99.2 | 98.8 -> 98.5 | 54.8 -> 66.7 | 88.0 -> 95.3 | 43.0 -> 31.2 | 10.2 -> 4.2 |
| renamed_company | 96.0 | 94.5 -> 95.0 | 52.9 -> 65.9 | 92.2 -> 96.8 | 50.8 -> 34.2 | 6.2 -> 2.8 |
| relocated | 99.2 | 96.8 | 49.6 -> 63.8 | 91.9 -> 97.0 | 42.0 -> 31.2 | 7.2 -> 2.0 |
| namesake_company | 99.0 | 98.0 -> 97.7 | 28.6 -> 42.1 | 63.4 -> 89.2 | 87.0 -> 61.2 | 38.8 -> 10.8 |
| (any row), tax_number + reg_number hidden | 85.8 | 70.2 | 11.4 | 52.9 | 79.5 | 34.8 |
| renamed_company, tax_number + reg_number hidden | 4.8 | 3.8 | 0.6 | 4.0 | 94.8 | 42.8 |
| relocated, tax_number + reg_number hidden | 88.0 | 38.2 | 11.3 | 20.3 | 82.0 | 28.8 |
| namesake_company, tax_number + reg_number hidden | 85.7 | 36.0 | 7.3 | 26.1 | 95.5 | 84.0 |

**company, priors weights** (before -> after)

| flag | recall | top1 | prec@0.5 | prec@0.95 | fm@0.5 | fm@0.95 |
|---|---|---|---|---|---|---|
| (any row) | 99.0 | 98.8 -> 98.2 | 31.5 -> 54.6 | 68.9 -> 85.3 | 47.2 -> 27.8 | 17.5 -> 9.5 |
| typo | 95.8 | 95.2 | 78.7 -> 86.0 | 93.5 -> 98.0 | 10.5 -> 5.2 | 3.0 -> 2.2 |
| legal_form_changed | 98.0 | 97.5 | 45.5 -> 58.7 | 82.4 -> 93.0 | 49.5 -> 34.0 | 15.5 -> 8.5 |
| legal_form_dropped | 99.2 | 98.5 | 46.4 -> 62.0 | 81.5 -> 93.4 | 44.0 -> 31.5 | 14.8 -> 6.0 |
| renamed_company | 96.0 | 95.5 | 45.9 -> 62.9 | 79.7 -> 90.2 | 57.8 -> 35.5 | 19.2 -> 9.0 |
| relocated | 99.2 | 96.5 | 38.6 -> 61.4 | 72.4 -> 82.6 | 46.5 -> 30.0 | 21.5 -> 12.0 |
| namesake_company | 99.0 | 97.7 -> 98.0 | 20.2 -> 34.5 | 40.9 -> 75.6 | 84.2 -> 73.2 | 69.2 -> 19.5 |
| (any row), tax_number + reg_number hidden | 85.8 | 70.8 | 13.1 | 17.3 | 71.5 | 60.2 |
| renamed_company, tax_number + reg_number hidden | 4.8 | 3.8 | 0.8 | 1.5 | 85.5 | 72.8 |
| relocated, tax_number + reg_number hidden | 88.0 | 38.5 | 12.2 | 15.2 | 73.0 | 59.5 |
| namesake_company, tax_number + reg_number hidden | 85.7 | 37.0 | 8.2 | 10.9 | 92.2 | 90.2 |

What the rules do (percent, trained weights unless said otherwise):

* **The look-alikes are no longer matches:** fm@0.95 twin 91.2 -> 0.8, namesake 82.8 -> 4.5, sibling 7.0 -> 0.8, parent / child 9.2 -> 0.0, same-name
  company 38.8 -> 10.8; without the ids twin 92.2 -> 2.2, namesake 90.5 -> 9.0. They become review cases (fm@0.5 stays high for twins, 77 %: a twin with
  a different given name IS worth a look) instead of matches. The `(any row)` precision at 0.95 goes 83.6 -> 99.6 (company 92.1 -> 97.6).
* **No regression on the normal cases:** recall is unchanged or up in every row (persons `(any row)` 99.0, married_form without the id 91.2 -> 93.8 through
  the birth_date + mother_name pass), top1 within -1 point except the namesakes without the id (95.7 -> 92.4: the true match and the namesake are both capped
  at review). The lookup bench (2 000 probes, priors, trigram index): person candidate recall 99.65 -> 99.69 %, match+review precision 50.8 -> 70.8 %, its recall
  99.62 -> 99.37 % (the -8 / -12 bit penalties push a few true pairs under 0.5), p95 17.9 -> 20.5 ms (one more pass, the rules); company recall 98.45 % both,
  p95 4.9 -> 5.2 ms.
  The dedupe bench (person, 100k, this branch's data) does not apply the rules; with the comparator change (birth name = probe name is `via_birth_name`)
  pairwise P / R / F1 86.05 / 99.22 / 92.17 -> 86.08 / 99.31 / 92.22, B-cubed F1 97.63 -> 97.64.
* **The birth name in the probe** (`rules+birth`): recall `(any row)` 99.0 -> 99.5, married_form without the id 93.8 -> 97.0 (top1 91.5 -> 94.8), second marriage
  97.8 -> 98.8; the price is more review candidates (prec@0.5 81 -> 76 on `(any row)`), fm@0.95 about the same.
* **Left:** a company renamed completely without its ids (4.8 % recall) and a same-name company in the same city without ids (fm@0.95 84 %): the data has nothing
  else to tell them apart (an address, a founding date would). The rules are hand-set on this generator; learned interaction terms are a later step. The batch
  dedupe does not apply the rules yet (its `Scorer` call has no `RuleSet`; wiring it is a one-line change in `DedupeTask` for the dedupe owner).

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
     [--batch=20000] [--weights=<file prefix>] [--priors] [--lookup=1000] [--json] [--workers=N]
```

`--workers=N` scores in N child processes of this script (the `dedupe.workers` of the console command). Measured on the 150,000-person set (200,000 rows, seed 42,
block_cap 500, PostgreSQL 17, 16 CPUs, single runs, a shared machine; the serial run overlapped a lint run and was slower than the 431 s of the block_cap study):

| workers | score phase | whole run | speed-up of the score phase | PHP peak per process |
|---|---|---|---|---|
| 1 | 563 s | 616 s | 1.0 | 462 MB |
| 2 | 296 s | 344 s | 1.9 | 434 MB |
| 4 | 177 s | 226 s | 3.2 | 434 MB |
| 8 | 99 s | 148 s | 5.7 | 434 MB |

The output is identical in all four (101,423 edges, 5,333,462 vetoes, 51,480 review pairs, largest cluster 17, the same P/R/F1); `refactor-diff.php --workers=N` proves it on
20,000 rows (every file of the harness equal to the serial run, but the snapshot of a deliberately failed run). A child killed during the scoring fails the run; `--resume` scores only the
unfinished partitions and gave the same counts.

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
`veto` 0.5, `block_cap` 500, thresholds match 0.95 / review 0.5 (the match default is 0.99 since 1.1.4; these tables were measured at 0.95). All rows count (a row outside every cluster is a cluster of one):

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
- Roles: the search role reads `__clusters` and `__review` only; the worker role writes `__decisions` and inserts complete
  `__decision_log` rows (number from `__audit_seq`, hash computed before the insert; it never updates a hash) and deletes the decided pair
  from `__review` (`fuzzphony:schema --dump-grants`).
- Notes: **no personal data in notes** (free text, at most 500 characters, erased with the decision, never copied to the audit log).
- Accountability of the commands: `fuzzphony:linkage:decide` and `:forget` run as the system (`system:fuzzphony:linkage:decide`, via
  `command`): who ran them is in your shell history and access logs, not in the audit log. Decide through the API with `asActor()` when
  the reviewer must be named.

## Data protection (GDPR)

`bin/console fuzzphony:linkage:forget person 42 --tenant=hu` erases a key (block list, rows deleted, audit redacted, cluster re-clustered;
`--reason=objection`, `--dry-run`, `--undo`, `--all` offboards the tenant); `fuzzphony:linkage:subject person 42 --tenant=hu --json` reports
what linkage holds about it; `fuzzphony:linkage:purge` applies `fuzzphony.linkage.retention` now (the worker does it daily);
`fuzzphony:linkage:erased person --export=file` / `--import=file` keep the block list across backup restores;
`fuzzphony:linkage:audit person --tenant=hu [--anchor|--check-anchor=<seq>:<hash>]` verifies the chain. Everything is in
[docs/linkage-privacy.md](../../docs/linkage-privacy.md); `tests/Integration/RecordLinkage/GdprTest.php` is the proof (forget leaves
nothing in any linkage table, a forget during a run, restore + import, purge, roles, concurrency).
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

## Refactor harness

`php tools/linkage/refactor-diff.php --phase=setup|all|lookup|dedupe|evaluate --dsn=... --out=<dir> [--weights=<dir>]` records the lookup, explain, dedupe (clean run, mutated second run, crash and resume), review, cluster, subject and evaluate output on this generator's tables; run it before and after an internal change on copies of one prepared database and `diff -r` the two output directories (the weights come from files, so training never hides a scoring change).

## Scale benchmark (1 million rows)

`scale-bench.php` measures the lookup, the training, the batch dedupe, the write cost of the trigger and the doctor on the generator's data at **1M rows** (persons + companies,
3 : 1). A dev tool: nothing here runs or changes anything for an install without a `linkage:` profile, and the tool refuses a database whose name does not start with
`fz_scale` or `lk_`. The method is in `.superpowers/v099/spec-scale-1.1.3.md`, the numbers in `docs/benchmarks.md`.

### Where the dedupe candidates come from (1M persons, key table of 5.54M keys, 89,017,904 candidate pairs, P phase 1225 s, cand table 8.9 GB)

The 267 name blocks above `block_cap` 500 are NOT the cost: after the year sub-split they add about 1.7M of the roughly 144M pair upper bound (1.2 %), so a better sub-key for them
cannot cut the candidates by more than that. 98.8 % come from blocks of at most 500 keys (blocks of 100..500 keys: 95M of the 144M); the lever is the `block_cap` option (it changes results),
not the sub-key. The 99 % of pairs that end as vetoes are decided by the trained score (the PHP comparators' levels plus the weights), stored with their levels and probability
(the chaining guard reads them), so no SQL pre-filter can reproduce them exactly; none was built.

```bash
# a throwaway PostgreSQL: own NAMED volume (a bind mount hangs on Windows), 2 GB shared_buffers (a 7.75 GiB Docker host)
docker volume create fz-scale-pgdata
docker run -d --name fz-scale-pg -v fz-scale-pgdata:/var/lib/postgresql/data -e POSTGRES_PASSWORD=pw -e POSTGRES_DB=fz_scale -p 127.0.0.1:55440:5432 --shm-size=1g postgres:17   -c shared_buffers=2GB -c effective_cache_size=5GB -c work_mem=64MB -c maintenance_work_mem=1GB -c max_wal_size=16GB -c min_wal_size=2GB -c checkpoint_timeout=30min   -c wal_compression=on -c log_temp_files=0 -c track_io_timing=on -c max_parallel_workers_per_gather=4 -c jit=off
php tools/linkage/scale-bench.php --rows=1000000 --out=build/scale/1000000.json            # all steps, in the background with a log file
php tools/linkage/scale-bench.php --rows=1000000 --resume --steps=dedupe,writes,doctor      # an interrupted run continues: finished steps are skipped
docker rm -fv fz-scale-pg && docker volume rm fz-scale-pgdata                                # when done
```

* Steps (`--steps`, in this order): `gen` (the generator in scale mode), `verify`, `index` (schema apply + reindex, sizes), `lookup` (`lookup-bench.php`: p50/p95/p99, recall, the plan of the most
  frequent name with the Seq Scan check), `train` (twice: time and weights hash), `dedupe` (the real `DedupeRun`: time per phase, block statistics, clusters against the truth, run-table sizes),
  `writes` (a trigger-synced copy against an index-free control: latency and WAL of indexed and non-indexed updates, a bulk 1 % update, 1000 inserts, the sidecar's `n_tup_upd`),
  `doctor` (plain and `--deep`, the orphan query's plan), `lookup_trigram` (trigram GINs, then the lookup again).
* Every step writes its result into the JSON when it ends (`--resume` skips finished steps); a markdown summary with the decision gates (G1-G11 of the spec, fired or not) is written next to it.
  The long steps run as child processes, polled every 5 s for the container (`docker stats`) and the process memory and the run-table sizes.
* Generator scale mode: `psql -v rows=1000000 -v seed=42 -v scale=1 [-v unlogged=1] -f tools/linkage/generate.sql` turns autovacuum off for the load and writes `lk_scale_stats` (top 20 family
  names, full names and company base names with counts and shares, the share of the top 10 families, the share of one-word company names). Without `scale` the output is byte-identical to before.
* Limits: synthetic data (the real-data benchmark comes later), one run on a shared machine, warm cache only, the trigger sync measured (not the queue), no chunked generation (not needed at 1M).

## Real-data benchmark (experimental, local only)

`real/bench.php <ncvoters|musicbrainz|affiliations>` measures the linkage on public CC BY 4.0 benchmark data (downloaded to a cache dir outside
the repo, never in CI; refuses to run when `CI` is set). Setup, method, numbers and weak spots: [docs/linkage-accuracy.md](../../docs/linkage-accuracy.md);
sources, checksums, dropped candidates: [real/DATASETS.md](real/DATASETS.md).

`real/show-errors.php` prints the worst false merges, missed duplicates and a sample of the review band of the last run (keys only; `--show-values` adds personal values, local only).
`real/baseline.json` holds the committed aggregate numbers; `bench.php ... --check` compares a new run to it (tolerance 0.5 points), `--update-baseline` records one.
