# Record linkage accuracy on public benchmark data (experimental)

> **Experimental.** These numbers are measured on public benchmark data, locally, with the opt-in [record linkage](linkage.md). They are a
> reading aid, not a guarantee: measure on your own data with `fuzzphony:linkage:evaluate`. Nothing here runs in CI.

The person set has **real names, synthetic duplicates** (the benchmark authors generated the corruptions);
MusicBrainz has real records with real noise but is not person or company data; the organisation set is real but tiny. None of this is a
claim about "real-world accuracy" on your register. **Hungarian:** there is no open labelled Hungarian person or company data, so the `hu`
locale pack is measured on synthetic data only ([tools/linkage/README.md](../tools/linkage/README.md)); no Hungarian accuracy claim is made.

## Method

* One command per dataset: `php tools/linkage/real/bench.php <ncvoters|musicbrainz|affiliations>` (needs a throwaway Postgres database
  whose name starts with `fz_bench`, `FUZZPHONY_BENCH_DSN`). It downloads into a cache dir outside the repo, checks the sha256, takes a seeded
  sample of whole true clusters, loads it, **trains unsupervised (EM, no label is read)**, runs the batch dedupe through the public pipeline
  with the default thresholds (match 0.99 since 1.1.4, review 0.50, `max_cluster_size` 50, `block_cap` 500) and scores the clusters against the truth.
  It refuses to run when `CI` is set. Sources, sizes, checksums and dropped candidates: [tools/linkage/real/DATASETS.md](../tools/linkage/real/DATASETS.md).
* Each dataset's profile (comparators and blocking) is a mapping file in `tools/linkage/real/mappings/`, published as run. Only the
  mapping was adjusted, never the engine: NC blocks on the name only (a postcode block gave 11 million candidates for
  100 000 rows). Multi-source sets are stacked into one index and deduplicated as one.
* Pairwise precision/recall/F1 count same-cluster pairs; **pairs completeness** is the share of true pairs that share a blocking key,
  **reduction ratio** the share of all pairs the blocking avoids; B-cubed and purity are per-record cluster measures. The **review queue**
  (probability between 0.50 and the match threshold) is not merged: F1 is shown with all review pairs left apart and, as the best case of a manual review,
  with all merged. The threshold sweep is an oracle view (it picks the best threshold with the labels), never the headline.
* Ground truth is not guaranteed error free. Accuracy values are deterministic (seed 42; identical with 1 and 4 workers); times are not.

## Results

Windows 11, PHP 8.4, PostgreSQL 17.12 in Docker (`shared_buffers` 2 GB), 4 score workers where noted. Runner commit `c894cbae`+. All rows are measured at the 0.99 default (1.1.4; the 1M NC, MusicBrainz and Affiliations rows re-measured for 1.1.5, runner commit `1edbbf65`, 4 workers except Affiliations).

| dataset (nature) | rows | pairwise P / R / **F1** | B-cubed F1 | pairs completeness | review pairs (truly same) | time: train + dedupe |
|---|---|---|---|---|---|---|
| NC Voters, subsample (real names, synthetic duplicates) | 100 000 | 98.8 / 83.5 / **90.5** | 97.3 | 85.2 % | 25 251 (1 576) | 34 s + 9 s (4 workers), 2 100 rows/s end to end |
| NC Voters, subsample (real names, synthetic duplicates) | 1 000 000 | 88.2 / 83.2 / **85.7** | 95.8 | not measured at this size | 70 786 (13 059) | 167 s + 326 s (4 workers; the 0.95 run of 1.1.3 took 149 s + 270 s, a different load of the machine) |
| MusicBrainz 200K (real records and noise, not people) | 193 750 | 17.0 / 22.0 / **19.2** | 68.7 | 22.1 % | 358 201 (188) | 178 s + 55 s (4 workers) |
| Affiliations (real organisation strings, tiny) | 2 260 | 94.2 / 3.6 / **6.9** | 31.8 | 32.1 % | 784 (643) | 18 s + 4 s |

## Does the 0.99 match threshold fit? (threshold study)

The same trained model, the full batch dedupe re-run at each match threshold (review threshold stays 0.50), pairwise precision / recall / F1 in
percent. On this evidence the match threshold default moved from 0.95 to **0.99** in 1.1.4: it is the better default on the measured sets
(not a claim of an optimum; the right value depends on your data and on what a false merge costs you).

| match threshold | NC Voters 100k (real names, synthetic duplicates) | generator, persons (75k rows) | generator, companies (25k rows) |
|---|---|---|---|
| 0.60 | 73.2 / 85.4 / 78.9 | 81.3 / 99.4 / 89.4 | 71.4 / 98.2 / 82.7 |
| 0.70 | 76.8 / 85.4 / 80.9 | 82.3 / 99.4 / 90.0 | 74.5 / 98.1 / 84.7 |
| 0.80 | 77.0 / 85.4 / 81.0 | 82.9 / 99.4 / 90.4 | 74.9 / 98.1 / 84.9 |
| 0.90 | 77.0 / 85.3 / 81.0 | 85.1 / 99.3 / 91.7 | 79.0 / 97.9 / 87.4 |
| 0.95 (the default before 1.1.4) | 81.5 / 85.3 / 83.3 | 86.1 / 99.3 / 92.2 | 83.7 / 97.5 / 90.1 |
| **0.99 (default)** | 98.8 / 83.5 / **90.5** | 89.7 / 99.2 / **94.2** | 89.5 / 97.2 / **93.2** |

On all three sets precision keeps rising up to 0.99 while recall loses only 0.1 to 2 points, so the best F1 is at the top of the
range. At 0.95 the run merges pairs whose evidence is mostly a common name in the same place (NC) or a look-alike (the generator's twins,
siblings and namesakes); pairs between the two thresholds are better in the review queue. The generator rows come from
`tools/linkage/dedupe-bench.php` (seed 42, 100 000 rows 3:1 persons:companies, its own trained weights).

**What the review queue gains (0.95 against 0.99, same model and data, throwaway postgres:17):** the pairs that stop merging automatically
move into the review queue; almost none are true, so the merge loses little and the queue grows mostly with look-alikes.

| set | | pairs merged automatically (truly same) | review queue (truly same) | share of the true pairs in the review band | pairwise P / R / F1 |
|---|---|---|---|---|---|
| NC Voters 100k (67 000 true pairs) | 0.95 | 70 953 (56 820) | 12 334 (269) | 0.40 % | 81.5 / 85.3 / 83.3 |
| | 0.99 | 56 109 (55 492) | 25 251 (1 576) | 2.35 % | 98.8 / 83.5 / 90.5 |
| generator, persons (41 741 true pairs) | 0.95 | 49 894 (41 384) | 18 563 (70) | 0.17 % | 86.1 / 99.3 / 92.2 |
| | 0.99 | 45 685 (41 303) | 19 977 (149) | 0.36 % | 89.7 / 99.2 / 94.2 |
| generator, companies (14 017 true pairs) | 0.95 | 15 331 (13 518) | 16 048 (178) | 1.27 % | 83.7 / 97.5 / 90.1 |
| | 0.99 | 14 257 (13 461) | 16 684 (233) | 1.66 % | 89.5 / 97.2 / 93.2 |

(Merged pairs are the stored pairs at or above the threshold, before the cluster guards; the review queue is the table the run writes. At 0.99
the NC queue doubles, so plan the review capacity; the generator sets grow by 4 to 8 %.) **To restore the old behaviour set
`thresholds: { match: 0.95 }` in the profile** (or `--match=0.95` for one run); an explicit value is never changed by the default.

**1M rows (NC Voters):** the whole run (load of the 5M-row archive into a staging table, sample, index, train, dedupe, scoring) took about 9 minutes at 0.95 (dedupe 270 s; re-run at 0.99: train 167 s, dedupe 326 s)
on the machine above: load 59 s, key/sidecar build 29 s, train 149 s (a 20 000-pair sample, so training time hardly grows with size),
dedupe 270 s (keys 35 s, pairs 47 s, score 156 s with 4 workers, cluster 24 s, swap 8 s), PHP peak 1.1 GB, database about 2 GB. Precision at 1M (88.2) is lower than at 100k (98.8) at the same 0.99 default: more people share a name block; recall is 83.2 against 83.5. The figures at 0.99 and 0.95 are nearly the same at 1M (the 0.95 run gave 88.2 / 83.3); the
sweep and the key completeness hold every pair in PHP memory and are skipped above 300 000 rows.

## Where it is weak (read this)

* **MusicBrainz is a poor fit.** The profile uses the generic `string` comparator on titles, artists and albums; titles carry the artist and
  the year in many forms and many fields are empty, so only 22 % of the true pairs share a blocking key and many false merges follow
  (the largest predicted cluster holds 18 131 records). The engine does not claim to be a general entity resolver; no tuning was done to lift it.
* **Affiliations: very low recall** (3.6 %). One organisation's strings differ in word order, abbreviations and language ("Univ. of X, Dept. of CS"
  against "Computer Science Department, University of X"); the company-name comparator and a name-only block find a third of the pairs. 330
  clusters, so wide error bars. 643 of the 784 review pairs are true: a human review would help much (F1 17.7 with all of them merged).
* **NC Voters: common names in the same place look alike.** At the old 0.95 default precision was 81 %; the 1.1.4 default 0.99 gives 98.8 with
  recall 83.5, at the price of a review queue twice as large. Treat the probabilities as ranking evidence and check the threshold on your own labels. 15 % of the true pairs share no blocking key (typo in both name tokens, swapped
  fields), and 3 187 of 68 501 clusters mix people.
* The NC review queue at 0.99 holds 25 251 pairs, 1 576 of them true (2.35 % of the true pairs): mostly look-alikes, so a review pays off
  for the few true pairs, not for the volume.
* These sets contain no date of birth or identifier; with a tax id or a birth date the person profile has stronger evidence than here.

## Place gazetteer

Measured with `php tools/linkage/gazetteer-bench.php <dir with hu.places.csv = the shipped sample>` on the generator's 100 000 rows (seed 42, locale hu): the place comparator over all pairs of one entity with two different non-empty birth places (7 962 pairs), without and with the sample gazetteer.

| true pairs | without | with |
|---|---|---|
| exact | 2 384 | 2 559 (+175) |
| close | 2 976 | 2 976 |
| disagree | 2 602 | 2 427 (-175) |

175 pairs (2.2 % of these true pairs, 6.7 % of the `disagree` ones, e.g. Pozsony / Bratislava, Kassa / Kosice) move from `disagree` to `exact`; nothing moves the other way. On 44 208 pairs of different entities two (also Bratislava / Pozsony: the same place by chance) move to `exact`. The gain is small because the shipped sample covers a dozen towns and the pack already handled the Budapest districts; the generator's other aliases (Brasso, Obuda, ...) are not in it. **Retrieval recall is unchanged (about 0):** blocking still uses the raw spelling, so a gazetteer only scores candidates that were found anyway. On the NC voters set (no historical names) expect no gain. The effect on a real register depends entirely on the data you load.

## Credits

* North Carolina Voters 5M, MusicBrainz 200K and Affiliations: Database Group Prof. Rahm, Leipzig University,
  <https://dbs.uni-leipzig.de/research/projects/benchmark-datasets-for-entity-resolution>, CC BY 4.0. The multi-source sets: Saeedi, Peukert, Rahm,
  *Comparative Evaluation of Distributed Clustering Schemes for Multi-source Entity Resolution*, ADBIS 2017. The runner downloads the data for local measurement; it is not part of this repository or the package.
* The benchmark tool lives in `tools/linkage/real/` (dev material, not shipped). The Fuzzphony engine is not tuned to these sets.
