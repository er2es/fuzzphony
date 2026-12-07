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
| MusicBrainz 200K (real records and noise, not people) | 193 750 | 16.7 / 22.0 / **19.0** | 68.3 | 22.1 % | 332 775 (114) | 162 s + 43 s (4 workers) |
| Affiliations (real organisation strings, tiny) | 2 260 | 90.5 / 5.1 / **9.6** | 33.6 | 32.1 % | 480 (392) | 20 s + 5 s |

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
