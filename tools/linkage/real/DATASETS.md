# Datasets of the real-data benchmark (verified 2026-12-07)

Nothing here is stored in git or shipped in the package: `bench.php` downloads into a cache dir (`FUZZPHONY_BENCH_CACHE`, default
`var/bench-cache`, git-ignored), checks the sha256 below and prints the attribution. The benchmark is experimental, local only and never runs in CI.

Source page for all three: https://dbs.uni-leipzig.de/research/projects/benchmark-datasets-for-entity-resolution (Database Group of
Prof. Erhard Rahm, Leipzig University). Licence statement on the page: "made available ... under the Creative Commons license" (link: CC BY 4.0);
the page asks to credit the website and, for the multi-source sets, the ADBIS 2017 paper (Saeedi, Peukert, Rahm: Comparative Evaluation of
Distributed Clustering Schemes for Multi-source Entity Resolution).

| dataset | file | bytes | sha256 | rows | truth |
|---|---|---|---|---|---|
| NC Voters 5M | `saeedi/5Party-ocp20.tar.gz` (5 CSV, 1M each) | 74,246,384 | `4cecc0dd...e1fd6c` (full value in `mappings/ncvoters.php`) | 5,000,000 (header `recid,givenname,surname,suburb,postcode`) | `recid` |
| MusicBrainz 200K | `saeedi/musicbrainz-200-A01.csv.dapo` (CSV) | 22,207,503 | `5b6811e7...2e76e2` | 193,750 (header `TID,CID,CTID,SourceID,id,number,title,length,artist,album,year,language`) | `CID` |
| Affiliations | `affiliationstrings.zip` (ids + match pairs) | 137,960 | `cc611eb3...f4754bd7`-style, full in `mappings/affiliations.php` | 2,260 strings, 32,816 match pairs, 330 clusters | components of the pairs |

What the data is: the NC set is real NC voter-registry names and places with duplicates generated synthetically (real names, synthetic
duplicates); MusicBrainz is real track records with real duplicate noise (not person or company data); Affiliations are real organisation
strings (tiny).

## Dropped in phase 0 (unconfirmed, so not used)

* FEBRL3/FEBRL4: the python `recordlinkage` repo is BSD-3-Clause but says nothing about the data's licence or origin; no dataset licence found. Dropped.
* `historical_50k` (Splink): licence not confirmed. Dropped.
* OpenSanctions (CC BY-NC 4.0, no ground-truth pairs), Companies House (contradictory licence notes, no duplicates), raw NCSBE voter files
  (personal data, no gain over the derivative), Hungarian data (no open source): not used.

## Tools around the benchmark

`real/show-errors.php` prints the worst false merges, missed duplicates and a sample of the review band of the last run (keys only; `--show-values` adds personal values, local only).
`real/baseline.json` holds the committed aggregate numbers; `bench.php ... --check` compares a new run to it (tolerance 0.5 points), `--update-baseline` records one.
