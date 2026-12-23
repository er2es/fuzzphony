# Keeping record linkage fresh

(experimental) A section of the record-linkage guide.

A lookup reads the index, so it sees every row the index sync mode (`sync`: queue, trigger, refresh, manual) has applied; nothing else to do.

The trained **weights** are statistical parameters learned at one moment. They age slowly and are retrained when the
doctor's condition holds (one shared implementation):

- a tenant has rows but no weights,
- the profile changed since the training (a comparator or its settings): lookups are refused until a new training is active,
- the row count is more than 25 % off the one at training time.

## The worker retrains by itself

`fuzzphony:worker` runs the retraining as a maintenance job next to the queue (also with `--once`, and with no queue-mode index).
It is on by default as soon as `fuzzphony.linkage` is configured:

```yaml
fuzzphony:
    linkage:
        retrain:
            interval: 3600        # seconds between two checks (default 1 h)
            max_per_day: 1        # automatic trainings per profile and tenant in 24 h (1..5)
            window: '02:00-05:00' # optional, server time, may wrap midnight ("22:00-04:00"); default: any time
        # retrain: false          # off: run fuzzphony:linkage:train <profile> --if-stale yourself
```

- One training at a time per profile and tenant (an advisory lock); a running manual training makes the worker skip, not wait.
  One training per worker cycle, so the queue keeps draining.
- A run that did not converge is stored but **not activated** (the active version stays); the doctor shows it. A version is activated
  in one transaction, so a lookup sees the old or the new one, never none. Five old versions are kept.
- A failing training never stops the worker: it is logged (monolog channel `fuzzphony`, class and SQLSTATE only, never row values),
  printed by the worker, and retried at the next check; the other profiles and tenants get their turn in the meantime.
- `fuzzphony:doctor` shows the last automatic training (time, version, activated or not).
- Without `linkage:` the worker knows nothing about linkage.

## Deploy step and cron

A changed profile means lookups are refused until the new training is active. Put this in the deploy step (or a nightly cron when the
worker does not run):

```bash
bin/console fuzzphony:linkage:train person --if-stale            # trains only when due, else a message and exit 0
bin/console fuzzphony:linkage:train person --if-stale --tenant=acme
bin/console fuzzphony:linkage:train person --if-stale --all-tenants
```

## What is a snapshot

Duplicate clusters (`fuzzphony:linkage:dedupe <profile>`) are a batch snapshot of the moment they ran: run them again after big
changes and after a retraining (the doctor says when the clusters use an older weights version). A run reads the index with plain
SELECTs (searches, the sync and a reindex keep running), readers keep the last completed run until the new one is swapped in (one
transaction per tenant), and an interrupted run continues with `--resume`. Cluster ids survive reruns (a new cluster takes the id of
the old one it shares most rows with). A scheduled run (`linkage.dedupe.schedule`, default off because it is heavy) is roadmap.

## Incremental clustering between batch runs (experimental, opt-in)

A row that changes after a batch dedupe waits for the next run. A profile that sets `dedupe.incremental: true` keeps its
clusters, pairs and review queue current between batch runs, with the same scorer, weights, guard and decisions. It is off by
default; a profile without it (and an install without linkage) is untouched.

```yaml
# a profile with dedupe
dedupe:
    max_cluster_size: 50
    incremental:              # true for the defaults
        interval: 5           # seconds between two cycles of a worker
        slice: 2              # seconds one cycle may take (the queue sync and the other jobs are never starved)
        batch: 50             # events per transaction (rows per scan page: 10 x)
        overlap: 300          # seconds the pull reaches behind its watermark (transactions that commit late)
        delete_every: 60      # seconds between two scans for deleted or erased rows
        max_backlog: ~        # events a tenant may have waiting; default 2 % of its rows, 1 000 to 100 000; 0 = no limit
```

Run `bin/console fuzzphony:schema --apply` (it creates the ledger tables and one btree on the sidecar's `indexed_at`, which a reindex keeps), then
one batch run, which gives the profile its ledger. From then on `fuzzphony:worker` runs the cycles (also with `--once`, and with no queue-mode
index). `bin/console fuzzphony:linkage:incremental person` does the same by hand and stops when nothing is left to do.

**How a change reaches it.** Every sync mode (trigger, queue, ORM, `refresh()`) sets the sidecar's `indexed_at`; a cycle reads the sidecar rows
indexed after the watermark (minus the overlap) and compares a salted fingerprint of the compared values with the ledger (`__rows`). A change the
profile does not compare is no event. Deleted rows are found by an anti-join of the ledger against the sidecar; keys on the erasure block list count as
deleted. An event means "make linkage consistent with the current row of this key", never "apply this diff": the same key twice, out of
order or after a crash gives the same state, and a replay is moving the watermark back.

**What an event does.** It finds the candidates with the lookup's blocking, scores each pair with the batch scorer (the lower key is the
probe), replaces the key's stored pairs (origin `i`, the active weights version) and puts the key, its cluster and its match
partners' clusters through the same constrained merge as the batch (decisions first, then the match edges by probability, with the size cap, the veto and
"different wins"). The outcome is a join, a new cluster, a merge or a split. Cluster ids are stable: a merge keeps the larger cluster's id, a
split the larger part's, a retired id is `merged` into another or `gone` in `__cluster_ids`. Every membership change is a row of the membership
log with the deciding edge and the weights version: `fuzzphony:linkage:why person KEY`, or `$linker->profile('person')->whyClustered($key)`
(keys, ids and numbers only, never a value).

**Decisions.** A decision (or its undo) marks both rows to be processed again, so a "different" decision splits a cluster at the next cycle and a
"same" decision joins it, and both survive the next batch. A decision whose row changed is not applied (`on_change: suspend`, the default of an incremental profile; `keep` applies it anyway) and the pair
returns to the review queue with its previous decision, as in a batch run. A key on the erasure block list never enters: a forget removes its ledger
row and log rows, candidates on the list are skipped, and the forget re-clusters its cluster as before.

**A row whose event fails** (an error in one row's data, for example) is counted, logged and tried again: by the next cycle, then after a pause that
doubles with every failure in a row, up to a little over an hour. Failed rows run last in a cycle, so they do not hold up the others; a change of the row, a decision
about it or `--force` makes it due at once. It counts as "waiting" in `fuzzphony:doctor` until it succeeds.

**Batch and incremental together.** The batch run records the watermark (its start minus the overlap) and its key phase fingerprints every row as
it reads it. At the swap, under the lock every cluster mutation takes, the ledger is replaced and the watermark reset: every change since the run
read the sidecar is replayed on top of the new snapshot. Edges an incremental event stored live under the current run and go with the next swap (the
batch finds them again or not: it is the reconcile). A reindex rewrites every `indexed_at`; the next cycle compares every row with the ledger in one
set-based statement and only rows that really changed are processed. A new weights version is used for new edges; the doctor already says the
clusters use old weights, and a batch run rescores everything.

**When to run a batch instead.** If more than `max_backlog` events wait (a bulk import, a first start without a batch run, a reindex that changed
many rows) the tenant is parked, nothing is processed, and `fuzzphony:doctor` says "run `fuzzphony:linkage:dedupe`": above that size a batch is
cheaper and better. A tenant without active weights is parked too. A busy lock (a swap, a forget) skips the cycle; it never waits.

**Documented limits.** Constrained merging depends on the order near the size cap and the veto, so incremental (arrival order) and batch
(probability order) can differ for clusters that hit the guard; an event's neighbourhood sees only its own edges, and the lookup's blocking
finds pairs the batch's blocking does not (and the other way round). The next batch run reconciles both.

**Measured** (150 000 synthetic persons, one PostgreSQL 17 container reached over host TCP, about 1 ms per statement; the batch reference needs 806 s).
Building the clusters from empty with 150 000 events (22 events/s) ends 0.46 points of F1 below the batch run, with 97.1 % of the clusters identical.
Applying 5 000 new rows on top of a batch snapshot ends 0.54 points below, 99.4 % identical. Per event (p50 / p95): new row 26 / 82 ms (1.1.9; 32 / 106 before),
update 34 / 186 ms, delete 10 / 12 ms, unchanged 3 / 3 ms; a worker drains about 25 events/s per tenant. A typical event is about 25 round trips and 8 ms inside the database; the slow tail (p99 330-830 ms) is an event whose name token is common
(about 200 candidates, the cap): the candidate lookup then reads a few thousand rows and scoring them costs about 0.1 ms each. The round-trip part
is lower on a database next to the application. Plan a batch run
for bulk changes; incremental is for the steady trickle between them.
