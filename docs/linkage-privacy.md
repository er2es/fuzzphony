# Record linkage and data protection (experimental)

Record linkage connects records of the same person or company: useful for duplicates, and also how dossiers get built. This page lists what linkage stores, what the library guarantees, what stays your job as the
controller, and the commands and API for erasure, subject access, retention and backups. It is not legal advice: the library gives you
mechanisms; the legal basis, the DPIA and the answer to the data subject are yours.

Nothing on this page exists unless `fuzzphony.linkage` is configured; the dedupe tables exist only for a profile with `dedupe:`.

## What linkage stores, per person

| Store | Content | Personal data | How it goes |
|---|---|---|---|
| sidecar (the search index, not linkage) | normalised field values | yes (a copy of the source) | the application deletes the source row, the sync deletes the sidecar row |
| `fuzzphony_linkage_weights` | m/u per level, lambda, **frequent values** (normalised names shared by at least `floor` rows of the tenant, default 50, never below 20) | aggregates; a value that many rows share is about no one person | retrain; `training.frequent_values: false` stores none; tenant offboarding deletes the tenant's rows |
| `__runs` | one row per dedupe run: counts, the cursor (the last key and the last scored pair while a run runs) | a key, only while running or failed | cleared at the end of the run; **a `forget` aborts a running (crashed) or failed run and clears its cursor**; the last 10 runs are kept |
| `__keys_N`, `__cand_N`, `__veto_N`, `__parts_N` (run time) | keys and block keys of a running or failed run; the score partitions' cursors | yes, transient | dropped at the end of the run (or by the next run after a crash); **a `forget` drops those of every unfinished run of the tenant** (the next run starts clean; a run that is alive loses just the key's rows), and so does tenant offboarding |
| `__clusters_next`, `__review_next`, `__rows_next` | the members, review queue and ledger a running run builds | pseudonymous, transient | swapped in at the end of the run, deleted with it; `forget` deletes the key's rows of an unfinished run, offboarding all of them |
| `__pairs` | tenant, key a, key b, probability, verdict, agreement level per field, weights version | pseudonymous ("A probably equals B") | `forget` |
| `__clusters`, `__cluster_ids` | tenant, key, cluster id, fingerprint; the id history | pseudonymous | `forget` (the rest of the cluster is re-clustered) |
| `__review` | open pairs: keys, probability, levels | pseudonymous | `forget`; retention `review_days` |
| `__decisions` | keys, same/different, who (an actor id), when, the note, what the reviewer saw, fingerprints | yes (the note is free text) | `forget`; retention for orphan decisions |
| `__golden_override` (`dedupe.golden` only) | tenant, the member's key, the field name, who (an actor id), when; never a value | pseudonymous ("this row wins this field") | `forget` (and the offboarding of a tenant) |
| `__rows`, `__state` (`dedupe.incremental` only) | the ledger: tenant, key, fingerprint, when seen; the watermark and counters per tenant | `__rows`: a key and a salted fingerprint; `__state`: none | `forget` (`__rows`), offboarding (both) |
| `__membership_log` (`dedupe.incremental` only) | why a row joined, left, split or merged: tenant, key, cluster id, the deciding key, probability, levels, the event | pseudonymous | `forget` (as key and as deciding key); retention `membership_days` (365); offboarding |
| `__decision_log` (audit) | who, when, via what, the action and the decision; an unlinkable digest of the subject | an employee id; the subject only until erased | `forget` redacts the keys; retention `audit_days` |
| `__erased` (block list) | tenant, digest of the key (salt in the database, pepper outside it), when, who, why | a digest that cannot be reversed without the salt, the pepper and the key | never purged: it is the erasure itself |
| explanations | rebuilt from the stored levels and the weights when read | no values stored | - |
| search log | `link:<profile> <field names>`, `forget:<profile>`, counts, the operator's user id and IP | no subject values | `fuzzphony:search-log:purge` |
| logs, metrics | class, SQLSTATE, profile, outcome, counts | no | - |

No column stores a field value except the frequent values of the weights and the decision note. Fingerprints are salted SHA-256 over the
key and the compared values (each value length-prefixed): equal values give different fingerprints, and none is reversible without the
salt. **Do not put personal data in notes**: they are bounded to 500 characters, `dedupe: {notes: false}` refuses them, they are erased
with the decision and never copied to the audit log.

## What we process (for your record of processing)

| Processing | Purpose | Retention | Recipients |
|---|---|---|---|
| lookup | find existing records of the same entity (probe values stay in memory; the search-log row holds no values) | `search_log.retention_days` | none |
| training | the model's weights (aggregates and frequent values, k >= 50) | until the next training (5 versions kept) | none |
| dedupe | duplicate detection (keys, probabilities, agreement levels, clusters) | until the next run | reviewers (`FUZZPHONY_LINK_REVIEW`) |
| review and decisions | human verification (keys, decision, reviewer's id, note) | while both rows exist; orphans 30 days | reviewers |
| audit | accountability (reviewer's id, action, time, an unlinkable digest) | 730 days | administrators |

Data and erasure per processing: see the table above (`forget`, tenant offboarding, `frequent_values: false`, redaction of the audit rows).

## Library guarantees and your duties

**The library guarantees:** the inventory above is complete for linkage; `forget` removes or redacts every linkage row naming the key in
one transaction, keeps the other clusters consistent, and the key never enters linkage again (the block list is honoured by every batch
run, by a run that was running during the forget, and by decisions); the audit trail names the actor the gate resolved (never a
parameter) and is hash-chained; a daily retention purge; a subject report; logs, metrics and the search log carry no subject values;
every table and every erasure is tenant-scoped (in the queries the library makes: the database itself does not enforce it, see [no row-level
security](#no-row-level-security-between-tenants)); the "nothing left" check covers the dedupe tables of the profile, its run-time tables
(`keys_`, `cand_`, `veto_`, `parts_`) and the shared weights and meta tables (no key is stored in the last two).

**Your duties:** the legal basis, the DPIA and the purpose; deleting the source row (and so the sidecar row) on an erasure request; your
backups: their retention, the erasure-log export and its import after every restore; access control (voters for the four attributes
below); no personal data in notes; database security and encryption at rest; your application's own logs; answering the data subject
(the subject report gives you what linkage holds).

## Erasure and objection: `forget`

```php
$report = $linker->profile('person')->asActor($dpo)->forget(42);                  // erasure (GDPR Art. 17)
$linker->profile('person')->asActor($dpo)->forget(42, reason: 'objection');      // the person objects to linkage (Art. 21); the source row stays
$linker->profile('person')->asActor($dpo)->forget(42, options: new ErasureOptions(dryRun: true));   // counts only, nothing changes
// pass reason: and options: by name; the order of the optional parameters is not part of the API
```

```bash
bin/console fuzzphony:linkage:forget person 42 977 --tenant=hu [--reason=objection] [--dry-run] [--json]
bin/console fuzzphony:linkage:forget person 42 --tenant=hu --undo
bin/console fuzzphony:linkage:forget person --offboard --tenant=hu [--yes]           # tenant offboarding: a dry run without --yes (--all still works as --offboard)
```

One forget, under the same per-(profile, tenant) lock as the dedupe swap:

1. lists `sha256(salt || pepper || tenant || 0x1f || key)` on the block list (idempotent; see [the pepper](#the-pepper));
2. deletes the key's pairs, review entries, decisions (as a or b) and cluster membership, one indexed delete per table;
3. redacts its audit rows: the keys, the nonce and the decision id become NULL; who, when and what stay, and the hash chain still verifies
   (the chain hashes the subject digest, not the keys; without the nonce the digest links to nobody);
4. re-clusters the other members of the key's cluster from their stored edges (the largest part keeps the cluster id, other parts get new
   ids, a part of one row is dissolved); decisions between other people stay;
5. appends a `forget` audit row that names nobody.

The report (`ErasureReport`) has counts only, never the key. The key does not need a row in the index (the source is usually deleted
already). The source row is not touched: if it still exists, the doctor counts "listed keys still in the index". A decision naming an
erased key is refused like a key that is no row. `--offboard` deletes every linkage row of the tenant (pairs, clusters, review, decisions,
runs, the tenant's weights), redacts its audit rows and keeps its block list; it is refused while a dedupe run of the tenant runs.

## The pepper

The digests' salt is in the database, so a copy of the database alone would let anyone hash every small integer
key and find who was erased (200 000 ids take a fraction of a second). The digests therefore also take a secret **outside** the
database: `fuzzphony.linkage.pepper` (**required** since 1.1.8: the bundle refuses to boot with linkage configured and no pepper; plain PHP: `Linker::postgres(..., pepper: $secret)`, the same for
`LinkagePrivacy` and `DedupeRun`). **Never change it once keys are erased**: the block list would no longer match and erased people would
come back, so linkage refuses a pepper other than the one it was first used with (a check value in the meta table) and the doctor reports
it as an error; without a pepper the doctor warns. The doctor prints the line to add when linkage is on and the check value is missing or differs.

**Before 1.1.8 the default was the kernel secret** (`%kernel.secret%`), so rotating `APP_SECRET` changed the pepper and linkage then refused every
erasure-aware command. That silent default is gone: name the pepper, and keep it as long as the block list lives:

```yaml
fuzzphony:
    linkage:
        pepper: '%env(FUZZPHONY_LINKAGE_PEPPER)%'   # a secret of its own, set to the current kernel secret's value the first time
```

**Upgrading an install that ran on the old default:** set the new variable to the current `APP_SECRET` value (or write `pepper: '%kernel.secret%'`, knowingly), unchanged, so the existing digests stay valid; only then rotate `APP_SECRET` if you must. The pepper
argument of `Linker::postgres()` is a `#[\SensitiveParameter]`: it stays out of stack traces.

**The check value fails closed.** It is stored by `fuzzphony:schema --apply` (the admin role), by the first dedupe run or import, or by the
first `forget` run as the admin. A `forget` while no check value exists and its role cannot store one (the worker role cannot write the
meta table) is **refused**, because otherwise two secrets could each list keys and the earlier entries would stop
matching without a sign. Every path that reads the block list or compares erased digests (`decide`, the dedupe run, `forget`, `forget
--undo`, the subject report, the export, the import, the doctors) checks the pepper first and refuses another one, so an erased key is never
accepted again under a changed secret. Plain PHP without a pepper stores the salt-only check (and the doctor warns); pass a secret.

**The derived key is never in statement text.** It is a bound parameter of every statement that uses it, so it is not in `log_statement`
text, the slow-query log, `pg_stat_activity.query` or `pg_stat_statements`. Two risks remain that no library can close, and the same holds
for the subject keys the statements bind: with `log_statement = 'all'` (or `log_min_duration_statement`) PostgreSQL logs the *values* of
bound parameters in a `DETAIL: parameters:` line (`log_parameter_max_length`, and `log_parameter_max_length_on_error` for failed
statements), and `auto_explain` may print a custom plan with the constants it folded in (its own `log_parameter_max_length` too). Set the
parameter-length settings to `0` for the linkage roles (`ALTER ROLE ... SET log_parameter_max_length = 0`), keep `log_statement` off and
`auto_explain` away from them, and treat database logs as personal data.

**Rotation has no tool.** The block list holds one-way digests, so a new secret cannot be applied to the
existing entries. Procedure, from your own erasure register of keys: pause the dedupe runs and the worker's purge, delete the
`pepper_check` meta row and the block list's entries (export them first), set the new secret, and `forget` every key of the register
again as the admin (the first one stores the new check value); then run the doctor. Until the last key is listed again a run could take an
erased key in, so do it in a maintenance window. Exports and backups made under the old secret keep the old digests and cannot be imported
under the new one. A leaked pepper is as harmful as a missing one: rotate by the same procedure.

## No row-level security between tenants

The tenant column leads every key and every library statement filters by it, but PostgreSQL does not enforce it: the **worker role**
(which runs `forget`, `decide`, the purge) holds table privileges, not per-tenant ones. A compromised or misused worker can therefore put
another tenant's keys on the block list (a denial: that person is never linked again) and delete that tenant's clusters, pairs and
decisions. The audit chain would show the deletion only as a missing or redacted row. If tenants are mutually untrusted, give each its own
database (or schema and roles), or write row-level security policies of your own for the worker role; the library neither adds nor
needs them. See [roles](roles.md#linkage-tenants-and-the-worker-role).

## Subject access: `subjectReport`

```php
$report = $linker->profile('person')->asActor($dpo)->subjectReport(42);   // SubjectReport, JSON-serialisable
```

```bash
bin/console fuzzphony:linkage:subject person 42 --tenant=hu [--json]
```

It lists the block list entry, the cluster (member keys), the pairs of the last completed run and the review entries (the other row's
key, the probability and the agreement level per field, never a value), the decisions (who, when, whether there is a note: a note may be
about the other person, so it is not copied; read it before you disclose it) the audit rows, the golden field overrides that name the key, its incremental membership trail (why it joined, left, split or merged) and its ledger row. **Review
the member and pair keys before you hand it out**: a wrong merge lists another person's key. The values of the subject's own row come
from your application, not from linkage.

## Who may: the attributes

`forget()` and `subjectReport()` need `FUZZPHONY_LINK_ERASE`, a fourth attribute next to `FUZZPHONY_LINK` (lookup,
clusterOf), `FUZZPHONY_LINK_REVIEW` (the queue) and `FUZZPHONY_LINK_DECIDE` (decisions); no voter of the bundle grants it (a voter that
does not know it abstains, and abstaining denies). They also need an identified actor (a user) or `asSystem()`; a viewer from whom a
compared field is hidden is refused, before a rate-limit token is spent, and the refusal is in the search log. The commands run as the
system: their audit rows name `system:fuzzphony:linkage:forget` (or `:decide`) with `via = command` and no person: who ran the command
is in your shell history and access logs, not in Fuzzphony's audit log.

Taking a key off the block list (`forget --undo`, a mistaken objection only, logged as `unforget`) is an operator action on the admin
connection: the worker role may add block list entries but never delete one. The worker role (the API's writer connection) may delete the
key's rows (table grants are not per tenant: a role with them can delete any tenant's rows, so keep the worker's credentials as safe as the
admin's), add block list entries, update only the cluster id and guard flag of a member, take cluster ids from the sequence and
update the key columns of an audit row (redaction): it cannot change a hash, and a subject that does not match the row's digest and nonce
(other keys, or keys without a nonce) breaks the chain at that row; blanking a subject is indistinguishable from a redaction. The search role reads `__clusters` and `__review` only.
See `fuzzphony:schema --dump-grants`.

## Retention: the purge job

```yaml
fuzzphony:
  linkage:
    retention:                 # false = no job (run fuzzphony:linkage:purge yourself)
      audit_days: 730          # audit rows older than this go, oldest first
      orphan_decisions_days: 30  # a decision whose row is gone this long
      review_days: 180         # review entries of a run that finished this long ago
      decisions_days: ~        # decisions older than this (default: keep while both rows exist)
      clusters_days: ~         # cluster members of an old run (default: keep)
      membership_days: 365     # incremental membership log steps older than this (null = keep)
      max_rows: 10000          # per table, profile and tenant in one purge
      interval: 3600           # seconds between looks until the daily purge ran
      window: ~                # "02:00-05:00", server time
```

The worker (`fuzzphony:worker`) purges at most once a day per process, inside the window; `bin/console fuzzphony:linkage:purge [profile]
[--dry-run]` does it now. A decision is an orphan from the purge that first sees its row gone (`orphan_since`) and is deleted
`orphan_decisions_days` later, with a `purge` audit row each. Audit rows go as a prefix of the chain (every row up to the newest one past
the cutoff), so the rest still verifies from its first row; a `purge` audit row records that it happened. The block list is never purged.
Two guards keep the purge from deleting what is still wanted: decisions are marked orphan only while the index holds at least half the
rows the last completed dedupe run saw (an empty or rebuilding index must not orphan every human decision), and the open review queue
of the last completed run is never purged (when that run is older than `review_days` the doctor asks you to run dedupe again). The
doctor warns when rows are past a retention and when a guard held the purge back.

## The audit chain

Every decide, undo, suspend (a decision a run sent back to review), forget, unforget and purge appends one row, inserted complete with
`row_hash = sha256(prev_hash || tenant || seq || at || action || decision || previous || actor || via || has_note || subject_digest)`.
`bin/console fuzzphony:linkage:audit person --tenant=hu` verifies the whole chain; the doctor checks the last 1 000 rows and warns about a
row without a hash while the chain is on. Someone with write access to the table can still rewrite the whole chain or delete its newest
rows: keep an anchor outside the database (`--anchor` prints `<seq>:<hash>` of the newest row; `--check-anchor=<seq>:<hash>` checks it
later), for example daily into your log archive. The retention purge deletes the oldest rows, so an anchor older than `audit_days`
stops verifying (the row is gone): check anchors within the retention, and keep the purge's own `purge` rows in mind: someone deleting
the oldest rows by hand looks like a purge, except that no `purge` row follows.

## Backups and restore

A restore brings back an older block list: people erased since the backup would come back. So:

1. Export the block list regularly and keep it with your erasure register, outside the database:
   `bin/console fuzzphony:linkage:erased person --export=erased-person.jsonl`. The file holds a versioned header, one line per entry
   (tenant, digest, when, reason; no key, no actor) and a MAC made with the database's salt: an edited, added or removed line, or a file
   of another database, is refused at import.
2. After a restore: `bin/console fuzzphony:linkage:erased person --import=erased-person.jsonl` lists every entry again (a dedupe run that
   is running filters them at its swap) and forgets every restored row of a listed key; then re-run your application's own erasure replay
   on the source tables, and `fuzzphony:linkage:dedupe`.

The doctor detects a restore: it compares the block list's identity (the cluster's system identifier, its timeline and the table)
with the one stored at creation or last import, and warns until you import. A failover or a recreated table (schema `--drop`, then
`--apply`) warns too; importing again is harmless (idempotent). A **data-only** restore into the existing tables keeps the identity and
is not detected: import after every restore all the same. The doctor also reports as an error every erased key that still has
linkage rows (a restore, or rows written around the block list) and warns about run-time tables of finished or crashed runs.

## Frequent values

```yaml
fuzzphony:
  linkage:
    training:
      frequent_values: { enabled: true, floor: 50 }   # floor >= 20
```

Common names get their own u (a match on "Nagy" is weaker evidence than one on "Bodrogközy"). These values, shared by at least `floor`
rows of the tenant (a floor below 20 is refused), are the one place linkage stores names. Erasing one person does not change whether a value 50 rows share stays.
`enabled: false` stores none (precision on common names drops); the doctor prints how many are stored, never which.
