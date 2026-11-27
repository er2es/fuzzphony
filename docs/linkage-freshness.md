# Keeping record linkage fresh

(experimental) A section of the record-linkage guide; the full guide will include it.

A lookup reads the index, so it always sees the rows the index sync mode (`sync`: queue, trigger, refresh, manual) has applied: a new or
changed row is visible to a lookup as soon as the index has it. Nothing else to do for that.

The trained **weights** are statistical parameters, learned from the data at one moment. They age slowly; they are retrained when the
doctor's condition holds (the same check, one shared implementation):

- a tenant has rows but no weights,
- the profile changed since the training (a comparator or its settings): lookups are refused until a new training is active,
- the row count is more than 25 % off the one at training time.

## The worker retrains by itself

`fuzzphony:worker` runs the retraining as a maintenance job next to the queue (also with `--once`, and with no queue-mode index at all).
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
  One training per worker cycle, so the queue keeps draining between two trainings.
- A run that did not converge is stored but **not activated** (the active version stays); the doctor shows it. A version is activated
  in one transaction, so a lookup sees the old or the new one, never none. Five old versions are kept.
- A failing training never stops the worker: it is logged (monolog channel `fuzzphony`, class and SQLSTATE only, never row values),
  printed by the worker, and retried at the next check.
- `fuzzphony:doctor` shows the last automatic training (time, version, activated or not).
- Without `linkage:` the worker knows nothing about linkage.

## Deploy step and cron

A changed profile means lookups are refused until the new training is active. Put this in the deploy step (or in a nightly cron when the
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
transaction per tenant), and an interrupted run continues with `--resume`. Cluster ids survive reruns (each new cluster takes the id of
the old one it shares most rows with). A scheduled run (`linkage.dedupe.schedule`, default off because it is heavy) and incremental
dedupe with a golden record are roadmap.
