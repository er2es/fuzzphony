# Benchmarks

How Fuzzphony compares with a naive `ILIKE`, and how to measure it yourself. Back to the [README](../README.md).

## Method

`benchmarks/seed.sql` generates a catalogue (products × brands × categories). `benchmarks/run.php` compares a naive `ILIKE` with Fuzzphony: the first ("cold")
run and the median of the next 5 ("warm"), 20 results each.

```bash
FUZZPHONY_BENCH_DSN="pgsql:host=127.0.0.1;dbname=fuzzphony_bench;user=fuzzphony;password=fuzzphony" php benchmarks/run.php --setup
```

`benchmarks/run.php` drops and reseeds the `bench_*` tables, so it refuses to run unless `FUZZPHONY_BENCH_DSN`'s database name contains "bench" or "test":
point it at a disposable database, never a real one. The [Benchmark workflow](https://github.com/er2es/fuzzphony/actions/workflows/benchmark.yml) runs it on
every push to `main` and publishes the current table in its job summary.

## Example run

200 000 products, PostgreSQL 17 in a local container, one laptop; the output of `run.php --markdown`:

| case | query | ILIKE cold / warm | hits | Fuzzphony cold / warm | hits (total) |
|---|---|---:|---:|---:|---:|
| plain word | `wireless` | 6.5 / 1.3 ms | 20 | 458.4 / 35.3 ms | 20 (2000+) |
| two words | `wireless mouse` | 3.7 / 3.1 ms | 20 | 28.1 / 10.4 ms | 20 (1666) |
| accent | `creme` | 190.0 / 162.6 ms | **0** | 489.3 / 43.1 ms | 20 (2000+) |
| typo | `hedphones` | 178.4 / 171.7 ms | **0** | 71.0 / 41.8 ms | 20 (2000+) ~ |
| stemming | `drills` | 172.9 / 171.1 ms | **0** | 37.9 / 39.8 ms | 20 (2000+) |
| phrase + exclusion | `"noise cancelling" -headphones` | 1.8 / 1.1 ms | 20 | 91.9 / 84.5 ms | 20 (2000+) |
| filter + text | `kettle` | 2.3 / 1.8 ms | 20 | 20.1 / 15.8 ms | 20 (2000+) |

`~` means the typo-tolerant fallback ran. The first ("cold") run reads the table from disk; a word that matches more documents than `limits.candidates`
costs one more pass (see [Common words](#common-words)), which is most of the 35 to 45 ms of the rows with a total of `2000+`. Single-digit milliseconds
on a shared laptop are noise.

The paths that cost more than a plain word (`run.php` prints them below the table; the long text is a second index with five typo-tolerant copies of the
description, about 300 characters of typo-tolerant text a document), warm:

| path | query | ms |
|---|---|---:|
| typo, a filter and a facet | `hedphones` | 76 |
| typo, restricted viewer (name, brand) | `hedphones` | 159 |
| typo, 16 mistyped words OR | `hedphones OR kettel OR ...` | 260 |
| typo, page 101 (offset 2000) | `hedphones` | 48 (20 hits) |
| strict, page 101 | `wireless` | 43 |
| typo, long typo-tolerant text | `batery` | 539 |
| the same, restricted viewer (name, description) | `batery` | 1 100 |
| an exact word beside look-alikes | `mousse` | 42 (exact matches first) |

A restricted viewer pays for the ordered selection that keeps hidden fields out of the candidates (see [Known limitations](limitations.md#ranking-of-very-common-words));
everyone else's typo search costs what it did. On a database where some documents hold thousands of words in a field the viewer cannot see (3 000
documents, 60 of them with 17 000 words, `limits.candidates` 100) the restricted `comon` takes about 1 s: a hidden text is rechecked in full.

## Round trips

A search is mostly waiting on the network when the database is not on the same machine, so the number of statements it sends matters as much as the time
PostgreSQL spends on them. Measured on a 100 000-row catalogue, PostgreSQL 17, through `PdoConnection`:

| case | statements |
|---|---:|
| plain word (`wireless`), two words | 1 |
| plain word with highlight | 2 |
| plain word with 2 facets (also with an active filter) | 3 |
| typo, fallback (`hedphones`) | 8 |
| typo, 2 words (`wireles mose`) | 10 |
| no hit, did-you-mean (`zzqxy`) | 8 |
| `typo.mode: always` (`wireles`) | 7 |
| relaxed empty result (`wireless zzqxyk`) | 11 |

A typo-tolerant search runs everything from its first statement that sets a similarity threshold in one transaction that the engine opens; the threshold is
set per statement, once when two statements want the same value, and the check that the vocabulary table is readable is asked once per process. Inside a
transaction of your own the statements share one savepoint and your values are put back once ([limitations](limitations.md#a-search-inside-your-own-transaction)).
Multiply by your network latency: on a database 1 ms away the round trips alone are 4 ms for a plain word and 12 ms for the word with two facets.

Count them yourself on a disposable database: `ALTER SYSTEM SET log_statement = 'all'; SELECT pg_reload_conf();`, run one search, and count the logged
lines (a `BEGIN`, `COMMIT`, simple statement or `execute ...`). Reset with `ALTER SYSTEM SET log_statement = 'none'`.

## Common words

A word that matches more documents than `limits.candidates` (2000) costs one more pass: the full-text branch scores the matches and keeps the best ones by
the key the page is ordered by (see [Ranking](ranking.md#which-candidates-are-ranked)), over at most 100 000 matches (the scan budget). A word under the
limit costs what it always did (about 0.15 ms more to plan). Median of 9 to 15 runs of the warm statement through `PostgresEngine`, 20 hits, PostgreSQL 17
in a container with the default `shared_buffers`; the catalogue is the benchmark's, with ten planted documents (`Wireless`, `wireless`,
`Wireless wireless wireless`, ...) that are the best matches and sit at the end of the table. "Before" is the earlier cheap selection
(the first matches the index returned), "after" the ranked candidates (current):

| case | 200 000 rows before / after | 1 000 000 rows before / after |
|---|---:|---:|
| rare word (`1234`) | 1.2 / 1.4 ms | 1.4 / 1.8 ms |
| medium (`wireless noise`) | 11 / 20 ms | 17 / 64 ms |
| common (`wireless`: 20 005 / 100 005 matches) | 10 / 38 ms | 23 / 290 ms |
| very common (`ideal`: every document) | 15 / 104 ms | 50 / 170 ms |
| two common words (`ideal gaming`) | 14 / 97 ms | 33 / 178 ms |
| common word and `in_stock` filter | 10 / 37 ms | 23 / 237 ms |
| common word with two facets | 20 / 50 ms | 46 / 275 ms |
| page 5 (offset 80) | 10 / 37 ms | 21 / 239 ms |
| page 101 (offset 2000, exact) | 10 / 38 ms | 21 / 242 ms |
| restricted viewer (name, brand), `wireless` | 12 / 46 ms | 26 / 279 ms |
| typo-tolerant (`wireles`) | 47 / 49 ms | 87 / 91 ms |

**Queries that look up many words.** The cost of ranking a document grows with the words of the query, so the scan budget is divided by their number (see
[Known limitations](limitations.md#ranking-of-very-common-words)) and the excluded words are not looked up for the rank. Median of 3 runs, `typo.mode: never`:

| query | 200 000 rows | 1 000 000 rows |
|---|---:|---:|
| `ideal` | 105 ms | 178 ms |
| `ideal` and 15 exclusions | 172 ms | 502 ms |
| 16 common words OR | 197 ms | 400 ms |
| the same, restricted viewer | 241 ms | 583 ms |
| `ideal` written 16 times | 291 ms | 813 ms |
| `ideal` and 15 prefixes OR | 343 ms | 960 ms |
| 4 common words OR | 48 ms | 110 ms |

What is left is mostly the index scan that finds the matches, which the budget does not shorten, plus the ranking of up to 100 000 matches. The scan
budget is what bounds the 1 000 000-row column (without it `ideal` costs about 950 ms there); the cost is about 3 microseconds per scanned match for one
word (290 ms for the 100 005 matches of `wireless`; the budget bounds the ranking, the index lookup of the word grows with its matches). A restricted viewer's search of a word that is common in a field the viewer cannot see is slow for a different reason
([Known limitations](limitations.md#a-restricted-viewers-very-common-word-in-a-hidden-typo-tolerant-field)). The figures are warm; the first run after a
restart reads the table from disk.

### Use a glibc PostgreSQL image, not `-alpine`

The ranking of a common word calls `ts_rank_cd` once per scanned match, and that function is 20-40 times slower in the musl builds of PostgreSQL
(the official `postgres:*-alpine` images) than in the glibc builds (`postgres:15`, `postgres:17`, `-bookworm`). Other functions, `ts_rank`
included, cost the same on both. Measured on the benchmark catalogue (500 000 rows, the same table copied into two PostgreSQL 15.20 containers,
`jit` off, warm, ranks over all matches):

| | `postgres:15` (glibc) | `postgres:15-alpine` (musl) |
|---|---:|---:|
| `wireless` (50 000 matches): count / `ts_rank` / `ts_rank_cd` | 49 / 51 / 70 ms | 38-79 / 29-73 / 330-780 ms |
| `drill` (83 000 matches): count / `ts_rank` / `ts_rank_cd` | 60-71 / 56-89 / 88-109 ms | 64-78 / 67-90 / 730-1480 ms |
| `ts_rank_cd` per match | about 0.4 microseconds | 8-17 microseconds |
| whole search `wireless` / `drills` (`bench` index) | 95 / 110 ms | 892 / 1339 ms (with `auto_explain`) |

The cause is `ts_rank_cd` itself: dropping the weights or the normalization does not change it. On a glibc server, the full ranking is a small part of
a common word's search, so a cheaper two-stage ranking (shortlist by `ts_rank`, then `ts_rank_cd`) could save at most about 20 ms of 110 ms. It
was measured and not adopted, because it is not provably exact. `fuzzphony:doctor` warns (check `Server build`) when `SELECT version()` names musl. Run PostgreSQL from a glibc image for any index with common words over tens of
thousands of documents ([production checklist](production.md)).

### Typo words and facets of a capped search

A typo word that matches more documents than `limits.candidates` (`mouss` is 20 000 look-alikes on 200 000 products) contributes the first
`limits.candidates` matches of its trigram index, cheap and a lower bound ([Known limitations](limitations.md#ranking-of-very-common-words)); a full-text
match that is not among them keeps its typo score. The facets of a capped search count the ids the statement of the hits returns. Median of 7 runs, warm,
`limits.candidates` 2000, 200 000 products:

| search | ms |
|---|---:|
| `mouss`, fallback / always | 47 / 43 |
| `wireles`, fallback / always | 51 / 52 |
| `hedphones`, fallback | 48 |
| `wireles mose` (two typo words) | 92 |
| `mouss`, restricted viewer (name, brand) | 141 |
| `mouss` with a facet / and an active filter | 46 / 67 |
| `screwdrivr 1234` (two words, under the limit) | 37 |
| `wireless`, `typo.mode: always` | 94 |
| `ideal`, `typo.mode: always` | 131 |
| `wireless` with a facet / and an active filter (strict) | 46 / 79 |
| a filter-only listing with a facet | 2.4 |
| 12 typo-tolerant-field index (`bench12`), `batery` | 208 |
| the same, restricted viewer (name, description) | 487 |
| the same index, the reversed phrase `"office ideal"` | 274 |

`wireless` in `typo.mode: always` pays for the typo score of its 2 000 full-text candidates (rescored when the typo branch is capped, about 10 microseconds
each); the restricted viewer pays for the ordered selection, about 8 microseconds per scored match for a short name and more for a long text. The typo
statement of a word under the limit is the one it always was.

## A restricted viewer whose hidden fields are full of the words searched

An index with four typo-tolerant fields: `name` and `category` open, `brand` and `description` granted (`benchmarks/run.php`, the `bench_granted` index; the
description is full of very common words). A viewer who holds neither granted field looks its words up in the two open-class indexes instead of `fz` / `tsv`
(see [Known limitations](limitations.md#a-restricted-viewers-very-common-word-in-a-hidden-typo-tolerant-field)). Median of five runs after one warm-up in
`typo.mode: always` (one run when it takes longer than 8 s), PostgreSQL in a container on a shared development machine with the default 128 MB of shared
buffers; indicative, not a benchmark of the hardware.

| viewer and search | 200 000 rows | 1 000 000 rows |
|---|---:|---:|
| name + category, `battery` (hidden) | 4.6 ms | 5.5 ms |
| the same, 3 hidden words | 172 ms | 387 ms |
| the same, 5 hidden words | 186 ms | 394 ms |
| the same, phrase `"battery life"` | 4.6 ms | 5.5 ms |
| the same, rare word `lenvo` | 4.4 ms | 5.5 ms |
| the same, typo + hidden word | 7.3 ms | 8.6 ms |
| the same, a common word the viewer sees (`kitchen`) | 193 ms | 477 ms |
| the same, 3 words the viewer sees | 91 ms | 542 ms |
| + brand (some granted fields), 3 words | 10 943 ms | 95 814 ms (same statement, noise) |
| + brand, phrase / `kitchen` | 2 259 / 971 ms | 12 845 / 1 167 ms |
| name + category + description (brand hidden): `keyb*` | 1 072 ms | 463 ms |
| the same, phrase / typo | 1 427 / 757 ms | 1 462 / 1 623 ms |
| unrestricted, typo / 3 common words | 1 174 / 638 ms | 1 453 / 955 ms |

A viewer who holds some, not all, of the granted fields looks each word up in the allowed fields' own indexes (a plain GIN over each `t_` column, a trigram GIN over each
typo-tolerant `z_` column; built only for an index with a `granted` field), so a common word of a hidden field costs it nothing. The rows above `+ brand` were measured before they
existed; at 500 000 rows (PostgreSQL 15, Debian image, `benchmarks/run.php`, `bench_granted`, name + category + brand, `battery ideal office`):

| viewer and search, 500 000 rows | before (cold / warm) | with the per-field indexes (cold / warm) |
|---|---:|---:|
| + brand (description hidden), 3 words | 21 465 / 31 434 ms | 277 / 240 ms |
| the same, 1 word / typo `batery ideal` | not measured | 7.6 / 14.6 ms |

The per-field indexes add about 100 MB at 500 000 rows (the table's other indexes: 100 MB); the open-class ones stay (the viewer who holds none of the granted fields is not slower
with them). A phrase over two fields of this viewer keeps the `tsv` lookup. A viewer who holds a granted field and has no per-field index yet (before the apply) has the statements it always had.
Size and build time
(`fuzzphony:schema --apply`, `CREATE INDEX CONCURRENTLY`, both indexes):

| | 200 000 | 1 000 000 |
|---|---:|---:|
| existing indexes (pkey, filters, `fz`, `tsv`) | 55 MB | 180 MB |
| open-class trigram index / full-text index | 11 MB / 2.7 MB | 52 MB / 10 MB |
| growth | +25 % | +34 % |
| build time | 2 s | 12.5 s |

The indexes are used only when both exist, are valid and each is smaller than the one it replaces; an index with no granted field has none. The trigram one
is built only when a granted field is fuzzy (otherwise it would hold the trigrams of `fz`). On 200 000 ERP customers:

| Index (no granted field fuzzy) | open-class trigram index not built | table + indexes with it | without it | restricted viewer, median ms with / without |
|---|---:|---:|---:|---:|
| `people2` (`name`, `contact` fuzzy; `address`, `email` granted) | 12.2 MB | 171.0 MB | 158.8 MB | 57.0 / 29.8 (`name`), 79.3 / 38.1 (`name`, `contact`) |
| `mails` (`name` fuzzy; `email`, `tax_no` granted) | 7.7 MB | 101.3 MB | 93.6 MB | 28.7 / 24.9 |

Results, scores, totals, facets and highlights are identical for every viewer (299 or 274 searches per viewer); an index with a fuzzy granted field
(`people`) keeps both open-class indexes and every statement.

## Reading the numbers

The two columns do different work. `ILIKE … LIMIT 20` returns the first 20 rows the scan reaches, unranked, and cannot exclude words: its 20 hits for the
exclusion query include headphones. So `ILIKE` is fastest when the word is common, and finds nothing for accents, typos or other word forms, after
scanning the whole table. Fuzzphony ranks every result and handles those cases in about 10 to 90 ms on 200 000 products (a typo word 25 to 75 ms; a wide
index of long typo-tolerant text 0.2 to 0.6 s). Measure on your own data. The demo's Speed view runs this benchmark in the browser, and
[demo/README.md](../demo/README.md#measured) has results on 200 000 and 500 000 rows.

## What each option costs in disk

Measured on the demo database: 499 978 products, the `catalog` index (fields `name`, `brand`, `category`, `description`; `name` and `brand` fuzzy; five
filters). The sidecar table is 342 MB: 265 MB of heap (about 530 bytes a row) and 77 MB of indexes. Sizes in MB are PostgreSQL's (1 MB = 1 048 576 bytes).

| What | Option | Per row | On 499 978 rows |
|---|---|---|---|
| `tsv` column | the combined full-text vector of all fields (always) | 151 B | 72 MB |
| `t_name`, `t_brand`, `t_category`, `t_description` | one full-text vector per field (exact field scoping, restricted viewers) | 48 + 31 + 20 + 98 = 197 B | 94 MB |
| `fz` column | the trigram text of the fuzzy fields (`fuzzy: true`) | 32 B | 15 MB |
| `z_brand` | one trigram text per fuzzy field (`z_name` is stored empty, see below) | 11 B | 5 MB |
| `exact` column | the exact-match text | 21 B | 10 MB |
| index on `fz` | the trigram index behind typo tolerance | | 31 MB |
| index on `tsv` | the full-text index | | 13 MB |
| primary key | | | 11 MB |
| five filter indexes | one btree per filter | | 23 MB |
| open-class indexes | only for an index with a `granted` field: a trigram and a full-text index over the open fields | | +25 to 34% of the two indexes they sit beside |
| per-field indexes | only for an index with a `granted` field: a full-text index per field and a trigram index per typo-tolerant field | | about +100 MB at 500 000 rows (the `bench_granted` index) |
| `contains` index | only with `contains: true` on a field: one trigram index over all such fields | | see below |

Reading it: the stored `tsv` costs about 28% of the heap row, and a SQL-function variant that avoids it made common searches 25 to 49% slower
([why it stays](architecture.md#why-the-combined-vector-is-stored)). The per-field columns are what make field scoping exact and a restricted viewer's search
as fast as an unrestricted one. A field with neither `fuzzy` nor `contains` has no `z_` column, and an index without `fuzzy` fields has neither `fz` nor its index. The
open-class indexes are built only when a field is `granted`.

A per-field column whose value another column of the row holds is stored empty: `z_<field>` of the primary field (= `exact`, so the catalogue above stores
no `z_name` text), of the only fuzzy field (= `fz`), and `t_<field>` of an index of one field (= `tsv`); a short text `field_map` (`z_name=exact`) says which
rows may be read that way ([architecture](architecture.md#sidecar-table)). Results are unchanged and the timings within noise. On 200 000 ERP customers, the
index tables after a full reindex (heap + TOAST + indexes), with and without the saving:

| Index | Stored empty | without | with |
|---|---|---|---|
| `cust` (one field, `name` fuzzy) | `t_name`, `z_name` | 47 MB (33 MB heap) | 43 MB (29 MB heap) |
| `people` (`name` A fuzzy, two fuzzy many fields, `email`) | `z_name` | 210 MB (130 MB heap) | 210 MB (130 MB heap) |
| `orders` (`number` A code, `customer_name` fuzzy) | `z_customer_name` | 59 MB (35 MB heap) | 60 MB (35 MB heap) |
| `mails` (`name` fuzzy, two granted fields) | `z_name` | 105 MB (60 MB heap) | 105 MB (59 MB heap) |

A one-field index saves about 10%; where only a short `z_` copy goes, the map text eats what it saves.

[`contains: true`](configuration.md#contains-on-a-field) keeps the field's own `z_` column filled and adds one index. 200 000 products (`name` of about 20
characters and `brand`, both fuzzy, `description` of about 60), PostgreSQL 18 in Docker, after a full reindex; a refresh ran in batches of 500 documents:

| `contains` on | Heap | `contains` index | Reindex | Refresh, per document |
|---|---|---|---|---|
| no field | 88 MB | | 16.9 s | 0.054 ms |
| `name` | 91 MB | 9 MB | 17.7 s | 0.062 ms |
| `name`, `brand` | 91 MB | 14 MB | 17.7 s | 0.062 ms |
| `name`, `brand`, `description` | 103 MB | 32 MB | 20.5 s | 0.082 ms |

With all three, the ids of the products that contain a part, against `lower(column) LIKE '%part%'` on the tables (median of 7): `9990` (22 products) 0.6 ms
against 176 ms, `driver 99` (220) 1.6 against 77 ms, `adphon` (16 670) 11 against 83 ms, and one letter, which the index cannot help with, 100 against 124 ms.

## Several values per document (`many`)

100 000 customers with 3 addresses each, the same data as a `many` field (child table, values table) and as a `string_agg` single field; median of 25
searches, limit 20, typo-tolerant fields, PostgreSQL 17 in Docker, `sync: trigger`.

| Search | many | string_agg |
|---|---|---|
| strict, common word (`budapest`, 2 000 matches) | 21.7 ms | 20.2 ms |
| strict, two words | 20.0 ms | 21.0 ms |
| rare word | 83.6 ms | 78.7 ms |
| typo (`budapset`) | 132 ms | 135 ms |
| typo, two words | 111 ms | 110 ms |

The searches read the same sidecar columns, so they cost the same. The price is on the write side and in size: refreshing one customer takes 1.38 ms against
1.21 ms (it also rewrites its rows of the values table), a full reindex 7.9 s against 6.6 s, and the values table is 37 MB next to the 50 MB sidecar.
Indexes without a `many` field are unchanged: the generated DDL is byte-identical and 1 854 searches compare identical with the previous release.

### Ranking by the best value (`rank: best`)

In one line: a search whose words are in a `rank: best` field costs **1.3 to 1.9 times** a `rank: whole` search (on 54 000 matches of a common word about
50 ms more), a search whose words are elsewhere 1.0 to 1.15 times, and the match set, total and facets never change. It is the price of ranking each value of
every candidate; the option is per field, so only the fields where it matters pay it.

200 000 customers of the demo's ERP data (`demo/sql/erp.sql`, 1.5 addresses each, each address one value `zip city, street`), one index (name, address as a
granted many field, contacts as a many field, email) searched through `rank: whole` and `rank: best` definitions of the same tables; median of 30 warm
searches, limit 20, PostgreSQL 17 in Docker on a laptop. The partial GIN index of the field is 8.5 MB next to the 58 MB values table (300 000 values).

| Search | whole | best | best / whole |
|---|---|---|---|
| `kiss` (no word in the field) | 27.6 ms | 28.8 ms | 1.05 |
| `nagy anna budapest` | 2.1 ms | 2.3 ms | 1.05 |
| `fo utca szeged` (980 matches) | 9.3 ms | 15.5 ms | 1.67 |
| `fo utca szeged`, restricted to name + address | 10.1 ms | 16.0 ms | 1.58 |
| `kossuth lajos utca` (13 333 matches) | 86.5 ms | 118 ms | 1.36 |
| `address:szeged` (12 745 matches) | 41.8 ms | 80.3 ms | 1.92 |
| `"petofi sandor"` | 51.5 ms | 91.3 ms | 1.77 |
| `budapest` (53 923 matches) | 96.4 ms | 145 ms | 1.51 |
| `kossuth la`, as you type | 130 ms | 174 ms | 1.34 |
| `szgeed fo`, typo | 53.4 ms | 54.7 ms | 1.02 |

A search whose words are not in the field costs the same (the field's own vector says so before the values are read), and so does a document with one value
(its stored count says so). Every other full-text candidate costs a primary-key probe of the values table and one ranking per matching value, about as much
as two more words of the query, which is what the scan budget counts for such a field. A typo-tolerant match is ranked on the whole field and costs nothing
more. Each match is ranked once: the cheap selection of the first matches and the ordered selection read one scan.
Since 0.12.7 a multi-word search (no phrase, not OR only) does not rank a value that lacks one of its words when no other field holds a query word (such a value cannot give a cover): `fo utca szeged` 15.8 to 12.6 ms, `kossuth lajos utca` 7.5 % less, `petofi sandor` (every value holds both words) 1 to 3 % more; results identical. Ranking only the best candidates with the whole-field rank as a bound is not exact and is not used.

`manyMatch('single')` on the same data (default mode = `rank: best` above, measured in the same run; median of 20):

| Search | best | single | single / best | hits best / single |
|---|---|---|---|---|
| `kiss` (no word in the field) | 34.0 ms | 34.3 ms | 1.01 | 2 000 / 2 000 |
| `fo utca szeged` | 16.9 ms | 14.2 ms | 0.84 | 980 / 588 |
| `address:szeged address:kossuth` | 16.0 ms | 14.1 ms | 0.88 | 1 374 / 982 |
| `budapest` (one word: no check needed) | 149 ms | 153 ms | 1.03 | 2 000 / 2 000 |
| `kossuth lajos utca` | 145 ms | 166 ms | 1.14 | 2 000 / 2 000 |
| `"petofi sandor"` | 114 ms | 150 ms | 1.32 | 2 000 / 2 000 |
| `kossuth la`, as you type | 195 ms | 223 ms | 1.15 | 2 000 / 2 000 |
| `szgeed fo`, typo | 56.3 ms | 65.0 ms | 1.15 | 1 372 / 980 |

The full-text check costs nothing for a document with one value or whose words are all in other fields (the empty row is tried first), and nothing for a
query of one word; the typo check always reads the values (a typo word must not match over a field boundary). Only the values that hold a word of the query
take part, so a second named field whose values hold none adds almost nothing (1 000 documents of 50 addresses and 50 tags, `alpha beta` where no address
holds both: address + tag 48 ms, address alone 33 ms). Otherwise it reads the candidate's values of the field once more; a search that keeps fewer documents
can be faster than the default mode, because fewer are ranked.

## Linkage (experimental)

The record-linkage lookup on the synthetic generator (`tools/linkage/generate.sql`, seed 42; method, corruption rates and the full
table in [tools/linkage/README.md](../tools/linkage/README.md)). 2 000 probes per profile, warm, priors as weights, Windows PHP 8.4
without opcache against a throwaway postgres:17:

| rows | profile | recall of the true match | p50 | p95 | p99 | p95 without the trigram index |
|---|---|---|---|---|---|---|
| 100k | person | 99.76 % | 5.0 ms | 15.5 ms | 27.1 ms | 23.8 ms |
| 100k | company | 99.26 % | 3.4 ms | 7.2 ms | 12.3 ms | 9.8 ms |
| 1M | person | 99.68 % | 13.7 ms | 42.4 ms | 62.4 ms | 113.2 ms |
| 1M | company | 98.89 % | 7.0 ms | 15.8 ms | 25.3 ms | 23.7 ms |

The trigram index (`trigram_index`, on by default for a profile with a name pass) is a GIN over the name field joined with its
alsoAgainst field: the name pass looks up only the rows that hold the name there, not every row whose `fz` holds it (a mother's name, a
place), and its statistics target of 10 keeps the planning of a trigram condition at ~0.1 ms instead of ~1 ms. It returns the same
candidates. At 1M it costs 32 MB next to `fz` 61 MB (persons) and 13 MB next to 19 MB (companies). Training at 20k rows: person 130 s ->
39 s, company 27 s -> 12 s, with byte-identical weights.

### Batch dedupe

`fuzzphony:linkage:dedupe` on the same generator data (seed 42, trained weights, defaults `max_cluster_size` 50, `veto` 0.5,
`block_cap` 500), measured against the truth over all rows; method, histograms and the tuning in
[tools/linkage/README.md](../tools/linkage/README.md#dedupe-bench-dedupe-benchphp):

| rows | profile | pairwise P / R / F1 | B-cubed P / R / F1 | clusters > cap | run |
|---|---|---|---|---|---|
| 100k | person | 95.8 / 99.5 / 97.6 % | 98.8 / 99.7 / 99.3 % | 0 | 118 s (scoring 104 s) |
| 100k | company | 86.5 / 98.4 / 92.0 % | 96.9 / 99.2 / 98.0 % | 0 | 15 s |
| 500k | person, `block_cap` 50 | 90.2 / 98.6 / 94.2 % | 97.2 / 99.3 / 98.3 % | 0 | 18 min (scoring 14 min) |

The set-based block keys find 99.6 % (person) and 98.7 % (company) of all true pairs, and 100 % / 99.5 % of the true pairs the lookup's
blocking returns (98.7 / 98.9 % at 500k). The time is the scoring in PHP (one process, ~10-15k pairs/s); readers keep the previous run until the swap (~1 s).

### Where the 1M dedupe candidates come from

Measured on 1M persons, key table of 5.54M keys, 89,017,904 candidate pairs, P phase 1225 s, cand table 8.9 GB.

The 267 name blocks above `block_cap` 500 are NOT the cost: after the year sub-split they add about 1.7M of the roughly 144M pair upper bound (1.2 %), so a better sub-key for them
cannot cut the candidates by more than that. 98.8 % come from blocks of at most 500 keys (blocks of 100..500 keys: 95M of the 144M); the lever is the `block_cap` option (it changes results),
not the sub-key. The 99 % of pairs that end as vetoes are decided by the trained score (the PHP comparators' levels plus the weights), stored with their levels and probability
(the chaining guard reads them), so no SQL pre-filter can reproduce them exactly; none was built.

### Incremental linkage: the candidate cap and the per-event p95

Measured on 200k generated rows (150k persons, `postgres:17` in Docker over host TCP, 400 events of each kind per run, weights trained on the same data, batch state from `tools/linkage/incremental-bench.php --prepare-latency`). The study asked whether lowering the per-pass candidate cap of the incremental lookup (`candidates`, default 200) brings the new-row p95 from about 95 ms to 60 ms without moving the drift against the batch.

| cap | new row p50 / p95 / p99 ms | update p50 / p95 ms | drift k=5000: F1 gap vs batch (pt) | events/s |
|---|---|---|---|---|
| 200 (default) | 30.9 / 93.9 / 131 | 30.5 / 92.4 | 0.54 | 22.8 |
| 120 | 28.5 / 85.9 / 134 | 29.2 / 84.4 | 0.44 | 23.6 |
| 80 | 31.3 / 81.6 / 116 | 33.4 / 85.0 | 0.43 | 24.1 |
| 50 | 28.0 / 77.7 / 120 | 28.3 / 73.8 | 0.41 | 25.5 |

Result: the target (p95 60 ms) is **not reachable through the cap**. A cap of 50 cuts p95 by 17 % at the same drift (the gap even shrinks: fewer weak edges), but the floor stays at 75 ms because the tail is not the number of candidates returned:

* The candidate query's p50 is 12 ms and its p95 57 ms of the 94 ms event p95 (1291 sampled lookups; candidates returned p50 24, p95 207). The slow ones are lookups whose name pass has a typo word, e.g. `jonex` next to `jenny`/`jennifer`: the planner uses only the `fz %> 'jonex'` trigram index condition (estimated 15 rows, actually 3,508), then rechecks every row at the heap (2,761 pages, about 15 microseconds per row for `<%`): 55 ms. The `LIMIT` is applied after the sort by score, so a lower cap cannot make this cheaper.
* Forcing an intersect of the three trigram conditions (`INTERSECT` of the index scans) was slower (72 ms): the scan of the common given name is itself expensive. A different plan would need a planner hint or extended statistics, which the library cannot set for an install; no code change was made.
* The remaining ~35 ms of the tail is the PHP scoring of the returned candidates plus about 15 statements of the event (one Docker round trip each, ~1 ms).

A lower cap is therefore a modest, result-neutral trade (batch results are unchanged: the cap is the lookup's `candidates`, the batch dedupe uses `BlockKeys`), but it is also the cap of `lookup()`, so it was not changed by default. Tooling: `incremental-bench.php` got `--prepare-latency`, `--prepare-drift`, `--latency-only` and `--drift-only --ref-f1=<f1>` so a cap can be measured against a template-database snapshot in minutes instead of re-running the 13-minute batch each time.

**Follow-up (1.1.9): a first pass for the trigram ids.** The text pass of the blocking statement now fetches the ids the trigram GIN finds in a first pass (`s.id = ANY(ARRAY(SELECT h.id ... UNION ...))`, one scan per name alternative) and scores those rows by key. Before, the planner evaluated every `<%` more than once per heap row (recheck condition and the factored filter, about 10 calls per row); now each alternative's two `<%` run once. The candidate sets are unchanged: 3,093 candidate statements of 1,500 events per kind returned byte-identical rows, passes and ranks before and after. Same data and hardware as the table above (150k persons, `postgres:17` in Docker, 300 events per kind, 3 runs each, template-database snapshot): new row p50 / p95 / p99 31 / 105-108 / 162 ms before, 26 / 80-83 / 112 ms after; update p95 94-96 before, 79-81 after. The target of 60 ms is **still not reached**: the slowest lookups (a common name with a typo variant, 2,000-3,000 candidate rows) cost 50 ms in the first pass (heap fetch and `<%` recheck) and 30 ms in the scoring join (four `word_similarity` calls per row), and the planner already chooses the bitmap plan there (estimate 1,614 rows against 3,359 actual, the plan is the same), so extended statistics were not tried. Batching the event's ~12 other statements would save about 10 ms at p50 but not at p95, so it was left out.
