# Record linkage accuracy on public benchmark data (experimental)

> **Experimental.** These numbers are measured on public benchmark data, locally, with the opt-in [record linkage](linkage.md). They are a
> reading aid, not a guarantee: measure on your own data with `fuzzphony:linkage:evaluate`. Nothing here runs in CI.

What the data is, in plain words: the person set has **real names, synthetic duplicates** (the benchmark authors generated the corruptions);
MusicBrainz has real records with real noise but is not person or company data; the organisation set is real but tiny. None of this is a
claim about "real-world accuracy" on your register. **Hungarian:** there is no open labelled Hungarian person or company data, so the `hu`
locale pack is measured on synthetic data only ([tools/linkage/README.md](../tools/linkage/README.md)); no Hungarian accuracy claim is made.

## Method

* One command per dataset: `php tools/linkage/real/bench.php <ncvoters|musicbrainz|affiliations>` (needs a throwaway Postgres database
  whose name starts with `fz_bench`, `FUZZPHONY_BENCH_DSN`). It downloads into a cache dir outside the repo, checks the sha256, takes a seeded
  sample of whole true clusters, loads it, **trains unsupervised (EM, no label is read)**, runs the batch dedupe through the public pipeline
  with the default thresholds (match 0.95, review 0.50, `max_cluster_size` 50, `block_cap` 500) and scores the clusters against the truth.
  It refuses to run when `CI` is set. Sources, sizes, checksums and the dropped candidates: [tools/linkage/real/DATASETS.md](../tools/linkage/real/DATASETS.md).
* The profile of each dataset (comparators and blocking) is a mapping file in `tools/linkage/real/mappings/`, published as run. Only the
  mapping was adjusted (never the engine), after a first look: NC blocks on the name only (a postcode block gave 11 million candidates for
  100 000 rows). The multi-source sets are stacked into one index and deduplicated as one.
* Pairwise precision/recall/F1 count same-cluster pairs; **pairs completeness** is the share of true pairs that share a blocking key,
  **reduction ratio** the share of all pairs the blocking avoids; B-cubed and purity are per-record cluster measures. The **review queue**
  (probability between 0.50 and 0.95) is not merged: F1 is shown with all review pairs left apart and, as the best case of a manual review,
  with all of them merged. The threshold sweep is an oracle view (it picks the best threshold with the labels), never the headline.
* Ground truth is not guaranteed error free. Accuracy values are deterministic (seed 42; identical with 1 and 4 workers); times are not.

## Results

Windows 11, PHP 8.4, PostgreSQL 17.12 in Docker (`shared_buffers` 2 GB), 4 score workers where noted. Git commit of the runner `c894cbae`+.

| dataset (nature) | rows | pairwise P / R / **F1** | B-cubed F1 | pairs completeness | review pairs (truly same) | time: train + dedupe |
|---|---|---|---|---|---|---|
| NC Voters, subsample (real names, synthetic duplicates) | 100 000 | 81.5 / 85.3 / **83.3** | 95.2 | 85.2 % | 12 334 (269) | 35 s + 9 s (4 workers), 2 100 rows/s end to end |
| NC Voters, subsample (real names, synthetic duplicates) | 1 000 000 | 88.2 / 83.3 / **85.7** | 95.8 | not measured at this size | 70 585 (12 978) | 149 s + 270 s (4 workers), PHP peak 1.1 GB |
| MusicBrainz 200K (real records and noise, not people) | 193 750 | 16.7 / 22.0 / **19.0** | 68.3 | 22.1 % | 332 775 (114) | 162 s + 43 s (4 workers) |
| Affiliations (real organisation strings, tiny) | 2 260 | 90.5 / 5.1 / **9.6** | 33.6 | 32.1 % | 480 (392) | 20 s + 5 s |

## Does the 0.95 match threshold fit? (threshold study)

The same trained model, the full batch dedupe re-run at each match threshold (review threshold stays 0.50), pairwise precision / recall / F1 in
percent. Nothing in `src/` was changed; this is a measurement, the default is not touched.

| match threshold | NC Voters 100k (real names, synthetic duplicates) | generator, persons (75k rows) | generator, companies (25k rows) |
|---|---|---|---|
| 0.60 | 73.2 / 85.4 / 78.9 | 81.3 / 99.4 / 89.4 | 71.4 / 98.2 / 82.7 |
| 0.70 | 76.8 / 85.4 / 80.9 | 82.3 / 99.4 / 90.0 | 74.5 / 98.1 / 84.7 |
| 0.80 | 77.0 / 85.4 / 81.0 | 82.9 / 99.4 / 90.4 | 74.9 / 98.1 / 84.9 |
| 0.90 | 77.0 / 85.3 / 81.0 | 85.1 / 99.3 / 91.7 | 79.0 / 97.9 / 87.4 |
| **0.95 (default)** | 81.5 / 85.3 / **83.3** | 86.1 / 99.3 / **92.2** | 83.7 / 97.5 / **90.1** |
| 0.99 | 98.8 / 83.5 / **90.5** | 89.7 / 99.2 / **94.2** | 89.5 / 97.2 / **93.2** |

Reading: on all three sets precision keeps rising up to 0.99 while recall loses only 0.1 to 2 points, so the best F1 is at the top of the
range, not at 0.95. **The 0.95 default is too eager for these data**: it merges pairs whose evidence is mostly a common name in the same place
(NC) or a look-alike (the generator's twins, siblings and namesakes). A stricter threshold costs little recall here, and the pairs between the
two thresholds belong in the review queue. This is a report, not a change: the right threshold depends on your data and on what a false merge
costs you; check it with `fuzzphony:linkage:evaluate` on your own labelled pairs. The generator rows come from `tools/linkage/dedupe-bench.php`
(seed 42, 100 000 rows 3:1 persons:companies, its own trained weights).

**1M rows (NC Voters):** the whole run (load of the 5M-row archive into a staging table, sample, index, train, dedupe, scoring) took 8.5 minutes
on the machine above: load 59 s, key/sidecar build 29 s, train 149 s (a 20 000-pair sample, so training time hardly grows with size),
dedupe 270 s (keys 35 s, pairs 47 s, score 156 s with 4 workers, cluster 24 s, swap 8 s), PHP peak 1.1 GB, database about 2 GB. Precision rises
with size (88.2 against 81.5 at 100k: more people per name block is offset by a better trained model), recall falls a little (83.3 against 85.3); the
sweep and the key completeness hold every pair in PHP memory and are skipped above 300 000 rows.

## Where it is weak (read this)

* **MusicBrainz is a poor fit.** The profile uses the generic `string` comparator on titles, artists and albums; titles carry the artist and
  the year in many forms and many fields are empty, so only 22 % of the true pairs share a blocking key and many false merges follow
  (19 000 clusters hold more than one true entity). It shows the engine does not claim to be a general entity resolver; no tuning was done to lift it.
* **Affiliations: very low recall** (5 %). The strings of one organisation differ in word order, abbreviations and language ("Univ. of X, Dept. of CS"
  against "Computer Science Department, University of X"); the company-name comparator and a name-only block find a third of the pairs. 330
  clusters, so wide error bars. 392 of the 480 review pairs are true: a human review would help much (F1 17.7 with all of them merged).
* **NC Voters: precision at the default threshold is 81 %.** Common names in the same place look alike; the oracle sweep shows the best
  threshold would be 0.99 (precision 98.9, recall 83.6, F1 90.6), so the default 0.95 is too eager on this data: treat the probabilities as
  ranking evidence, check the threshold on your own labels. 15 % of the true pairs share no blocking key (typo in both name tokens, swapped
  fields), and 3 187 of 68 501 clusters mix people.
* The review queue is small for NC (0.4 % of true pairs) and holds few real duplicates (269 of 12 334): in this data the model is either
  confident or the pair is mostly different.
* These sets contain no date of birth or identifier; with a tax id or a birth date the person profile has stronger evidence than here.

## Credits

* North Carolina Voters 5M, MusicBrainz 200K and Affiliations: Database Group Prof. Rahm, Leipzig University,
  <https://dbs.uni-leipzig.de/research/projects/benchmark-datasets-for-entity-resolution>, CC BY 4.0. The multi-source sets: Saeedi, Peukert, Rahm,
  *Comparative Evaluation of Distributed Clustering Schemes for Multi-source Entity Resolution*, ADBIS 2017. The data is downloaded by the
  runner for local measurement and is not part of this repository or the package.
* The benchmark tool lives in `tools/linkage/real/` (dev material, not shipped). The Fuzzphony engine is not tuned to these sets.
