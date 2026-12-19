# Search log and analytics

Which texts people search for the most, which searches find nothing, and who searched what. Fuzzphony keeps an opt-in log of every search and reports on
it. Back to the [README](../README.md).

Off by default: nothing is stored, no table exists and no search does any extra work until you turn it on.

## What is logged

One row per search in `fuzzphony_search_log` (in [Fuzzphony's schema](configuration.md#fuzzphonys-schema)):

| Column | Holds |
|---|---|
| `at` | when the search ran (`timestamptz`) |
| `index_name` | the index searched |
| `tenant` | the tenant the search ran for, as text: the tenant of the query on a tenant-scoped index, else the tenant of the actor, else null |
| `actor_user` | the user of the [actor](multi-tenancy.md#the-actor-who-is-searching), `(system)` for a search made with [`asSystem()`](security.md#searching-as-the-system), or null (anonymous) |
| `actor_ip` | the client IP of the actor, masked or whole, only when [`search_log.ip`](#the-client-ip) is not `off`; null otherwise. Nullable, created by `fuzzphony:schema --apply` |
| `query` | the text the visitor typed, after [redaction](#redaction), cut at 255 characters |
| `query_norm` | `query` lower-cased, whitespace collapsed and trimmed: the key the reports group by |
| `hits` | the total of the search (a lower bound when the search hit `limits.candidates`) |
| `took_ms` | the time the engine took |
| `used_fuzzy` | whether the typo-tolerant search ran |
| `status` | `ok`; `denied` (a refusal, for example an actor without a tenant on a tenant-scoped index); `rate_limited` |
| `rescued` | `true` when the [zero-result rescue](searching.md#zero-result-rescue) answered the search; `false` otherwise. Added by `fuzzphony:schema --apply` |

A search the rescue answered is one row like any other: `query` is what the visitor **typed** (`mpuse`), and `hits`, `used_fuzzy` and `took_ms` are those of the **rescued** search, with status `ok` and `rescued = true`. So the typo leaves the zero-result report (`zeroResultQueries()`, `--zero`, the demo's "found nothing" list) and appears among the top queries with hits; typos the rescue could not answer still show as zero-result searches. To keep all unanswered typos visible there, set `rescue.correct_when_empty: false`. To list rescued searches, read `recentSearches()` and keep those with `rescued`.

Indexes on `(index_name, at)` and `(index_name, query_norm)` keep the reports fast; "who searched what" needs none (the window bounds its rows).

A row is **personal data** as soon as it has a user, and the IP is too: read [Privacy](#privacy-the-log-is-personal-data) before you turn on the user, the IP or a report per user.

What is recorded:

- every `get()` of a search, through the [`SearchGate`](architecture.md) the bundle wires in (plain PHP builds one, see [Without Symfony](#without-symfony)): the console command, the API Platform filter, the Live Component and your own code alike. A [federated search](searching.md#federated-search) records one row per index searched.
- the text **the visitor typed**: a search-as-you-type search is rewritten for the engine, the log keeps the original.
- a search with no text (a filter-only listing) with an empty query; keep such a page out with [`unlogged()`](#keeping-a-search-out-of-the-log).
- every refusal, as a `denied` row (also for an [unlogged](#keeping-a-search-out-of-the-log) search).
- not recorded: a successful `explain()`, `complete()` and `facets()` on their own, and a search that failed in the engine. An `explain()` or `complete()` the guards refuse is recorded as `denied`, with the typed text.

The reports count only the searches that ran (`status = ok`); the other rows are there for you to query.

## Turning it on

```yaml
# config/packages/fuzzphony.yaml
fuzzphony:
  search_log:
    enabled: true
    retention_days: 90          # fuzzphony:search-log:purge deletes older rows (default 90)
    redact: [email]             # see below (default: nothing)
    ip: off                     # off (default) | masked | full: keep the client IP, see "The client IP"
```

Then create the table, once (part of `fuzzphony:schema` only when the log is enabled; idempotent):

```
bin/console fuzzphony:schema --apply
```

`fuzzphony:doctor` has a "Search log" check: an **error** when the table or the `actor_ip` column is missing (fixed by the command above), a warning when it
holds rows older than the retention (fixed by the purge), otherwise it reports that the table exists (it never counts the rows). A role that only searches
needs `INSERT` on the table and nothing else (the `id` is an identity column); the reports need `SELECT`, the purge `DELETE`. See
[Fuzzphony's schema](configuration.md#fuzzphonys-schema) for the `GRANT`.

## Redaction

People paste e-mail addresses and other secrets into search boxes, and the log would keep them. `redact` lists what to remove: the preset `email`, and
regular expressions (with delimiters) of your own. Every match is replaced by `[redacted]`:

```yaml
fuzzphony:
  search_log:
    enabled: true
    redact:
      - email                      # ada@example.com becomes [redacted]
      - '/\b\d{3}-\d{2}-\d{4}\b/'  # a social security number
      - '/\b\d{13,19}\b/'          # a card number
```

Redaction happens **before anything is stored**: the redactor runs on the typed text first and the 255-character cut comes after, so a pattern is never
cut in half; the original text is not kept anywhere. A pattern that is not a valid regular expression fails the container build
(`InvalidConfiguration`), not the first search. This is pattern matching, not a guarantee: names and free text are not found by it.

The redactor also exists as a class, for a plain PHP setup:

```php
use Fuzzphony\Core\Analytics\PatternQueryRedactor;

$redactor = PatternQueryRedactor::fromSettings(['email', '/\b\d{13,19}\b/']);
$redactor->redact('invoice for ada@example.com');   // "invoice for [redacted]"
```

A different redactor is any class implementing `Fuzzphony\Core\Analytics\QueryRedactor` (`redact(string): string`).

## The client IP

`search_log.ip` decides whether the log keeps the IP address of the client and how much of it:

| Mode | What is stored | Example |
|---|---|---|
| `off` (default) | nothing, even when the actor carries an address | |
| `masked` | IPv4 with the last octet zeroed; IPv6 cut to its first 48 bits; an IPv4-mapped IPv6 address, and the IPv4 address a 6to4 address (`2002::/16`) embeds, are masked as that IPv4 address | `203.0.113.45` becomes `203.0.113.0`; `2001:db8:abcd:12::1` becomes `2001:db8:abcd::` |
| `full` | the valid address in its canonical form | `203.0.113.45` |

`masked` is the recommended mode: it keeps what is useful for "the same office keeps searching for this" and for spotting abuse, and drops the host part. It is **not anonymous**, and IPv6 is the weaker case: an IPv4 `/24` is shared by up to 254 other addresses, but an IPv6 `/48` is what a provider usually hands to **one customer site** (the `/48` rule is fixed; use `off` if that matters). An address is first cleaned the way the [rate limit](security.md#limiting-anonymous-visitors-by-ip) cleans it (whitespace, port, brackets, zone id). In **both** modes anything still not a valid IP address (a host name, `unknown`, an address list) is **not stored** (null): the column never holds free text. Masking is a pure function (`Fuzzphony\Core\Analytics\IpMode::apply()`) applied by the `SearchGate` **before** anything is stored: in `masked` mode the full address is not kept in the buffer, the table or a report.

```yaml
fuzzphony:
  search_log:
    enabled: true
    ip: masked
```

Then add the column once with `bin/console fuzzphony:schema --apply` (nullable; runs `ALTER TABLE ... ADD COLUMN` only when the column is missing, so it is safe to repeat and works on an existing table). The column is part of the log table whether `ip` is on or not, and the schema must be applied after an upgrade: a write or report that finds no `actor_ip` column fails with one `SchemaNotApplied` exception; the log write is caught like any other log failure (counted in `fuzzphony.search_log.failed`, the search is never affected), and the doctor reports an **error**. The role that applies the schema must own the table. The [retention purge](#retention) deletes whole rows, so it covers the IP.

**Where the address comes from.** The Core knows nothing of HTTP: the address belongs to the [`Actor`](multi-tenancy.md#the-actor-who-is-searching), whose optional third argument is `ip` (`new Actor(tenant: 7, user: 'ada', ip: '203.0.113.45')`). The Symfony bundle fills it, when `ip` is not `off` (or [`rate_limit.per`](security.md#limiting-anonymous-visitors-by-ip) is `ip`; the log still stores nothing while `ip` is `off`), with `Request::getClientIp()` of the main request for every actor the configured resolver returns (an actor your resolver built with an `ip` keeps it). `getClientIp()` follows `framework.trusted_proxies`: behind a reverse proxy or load balancer **set `trusted_proxies` and `trusted_headers`**, or every search is logged with the proxy's address; the bundle never reads `X-Forwarded-For` itself. `fuzzphony:search` builds its own actor, stores no address and writes no row unless you pass `--log`. A visitor without a user is anonymous (`user` null); the log makes **no attempt** to tell anonymous visitors apart except through this address.

## Retention

Search texts are personal data in many setups: keep them only as long as you use them. `retention_days` (default 90) is what
`fuzzphony:search-log:purge` deletes beyond. Nothing runs it for you; add it to cron:

```
15 3 * * *  cd /var/www/app && bin/console fuzzphony:search-log:purge --env=prod
```

```
 [OK] Deleted 1204 search log rows older than 90 days.
```

The same from code: `$fuzzphony->analytics()->purge(new \DateTimeImmutable('-30 days'))` returns the number of rows deleted.

### Erasing one person from the log

Retention is by age; a request to erase one person needs a delete by who or what. `fuzzphony:search-log:forget` deletes the records that match **every** filter given
(at least one is required): `--user` (`--actor`) is the actor id the gate recorded, `--ip` the stored client address, `--query` a query text (it matches the typed text
or its normalised form: lower case, spaces collapsed, so `Zsigmond  Aladar` and `zsigmond aladar` are one).

```
bin/console fuzzphony:search-log:forget --user=u-42 --dry-run
 [OK] Dry run: 17 search log records would be deleted; nothing was changed.
bin/console fuzzphony:search-log:forget --user=u-42
 [OK] Deleted 17 search log records.
```

The output has counts only (`--json` prints `{"dry_run":false,"records":17}`), never the id or the text, so it can go into an erasure ticket. It deletes across all indexes
and tenants. From code: `$fuzzphony->analytics()->forget(user: 'u-42', options: new ForgetOptions(dryRun: false))` (the `dryRun:` parameter still works) returns the number of records. Remember that the rows are dead tuples
until `VACUUM`, see [Erasure for plain indexes](limitations.md#erasure-for-plain-indexes).

## Keeping a search or an index out of the log

**An index**, with `log: false` (everything searched there is skipped):

<!-- fragment -->
```php
#[Searchable(log: false)]           // attribute
```

<!-- fragment -->
```php
IndexDefinition::builder('internal_notes')->log(false)   // builder
```

```yaml
fuzzphony:
  indexes:
    internal_notes: { log: false }  # YAML, also as an override of an attribute index
```

`log` must be a real boolean (`log: "false"` is refused with an `InvalidDefinition`). It is not part of the definition's fingerprint: changing it needs no
reindex and no `schema --apply`.

### Keeping a search out of the log

A live search box searches on every pause in typing, so one visitor looking for "wireless headphones" produces a search for `wi`, `wire`, `wireles`, ...
and the log would fill with fragments. Mark such requests `unlogged()`:

```php
$result = $fuzzphony->in('products')->query($text)->asYouType()->unlogged()->get();
```

Only the `ok` row is skipped: a refusal is recorded all the same. A [federated search](searching.md#federated-search) has its own `unlogged()`
(`$fuzzphony->federated()->index('products')->index('articles')->query($text)->unlogged()->get()`).

The [Live Component](integrations.md#live-component) does this for you: its `log` attribute defaults to `false`; `<twig:Fuzzphony:Search index="products"
log="true" />` records its requests (the attribute is set on the server; the browser cannot change it). A good pattern, which the demo follows: live
requests are `unlogged()`, and the request the visitor settles on (pressing Enter, a full page load, an example click) is logged.

## Reading it: three surfaces

### `SearchAnalytics`

```php
$analytics = $fuzzphony->analytics();    // throws InvalidArgument for an engine that keeps no log

$since = new \DateTimeImmutable('-7 days');

foreach ($analytics->topQueries('products', $since, limit: 10) as $stat) {
    // $stat->query (normalised), $stat->searches, $stat->averageHits (float), $stat->lastSeen
    printf("%-30s %5d searches, %.1f hits on average\n", $stat->query, $stat->searches, $stat->averageHits);
}

// the texts that found nothing: what the catalogue lacks, or the synonyms to add
// (a search the zero-result rescue answered is logged with the hits of the rescue, so it is not listed: see "What is logged")
$analytics->zeroResultQueries('products', $since, limit: 10);
```

Both take `($index, \DateTimeInterface $from, ?\DateTimeInterface $to = null, int $limit = 20, int|string|null $tenant = null, bool $allTenants = false)`:
the window is `from` (inclusive) to `to` (exclusive, default now), the limit is 1 to 1000, most searched first (ties by text). Texts are grouped by their
normalised form (`Mouse`, `mouse` and ` mouse ` are one row). `$analytics->purge($before)` is the purge.

### Who searched what

```php
use Fuzzphony\Core\Analytics\RecordStatus;

// the 50 most recent searches of the last 24 hours, newest first
foreach ($analytics->recentSearches('products', new \DateTimeImmutable('-1 day')) as $s) {
    // $s->at, ->index, ->tenant (?string), ->user (null = anonymous), ->ip (?string), ->query (as stored, redacted),
    // ->hits, ->tookMs, ->usedFuzzy, ->status (RecordStatus), ->rescued (bool)
    printf("%s %-12s %-15s %s\n", $s->at->format('H:i:s'), $s->user ?? '(anonymous)', $s->ip ?? '-', $s->query);
}

$analytics->recentSearches('products', $since, user: 'ada', limit: 100);             // one user, exactly this name
$analytics->recentSearches('products', $since, anonymousOnly: true);                 // the searches without a user
$analytics->recentSearches('products', $since, status: RecordStatus::RateLimited);   // only the refusals by the rate limit
$analytics->recentSearches('tickets', $since, tenant: 42, user: 'ada');              // a tenant-scoped index needs a tenant ...
$analytics->recentSearches('tickets', $since, allTenants: true, user: 'ada');        // ... or an explicit allTenants
```

`recentSearches(string $index, \DateTimeInterface $from, ?\DateTimeInterface $to = null, int $limit = 50, int|string|null $tenant = null, bool $allTenants = false,
?string $user = null, bool $anonymousOnly = false, ?RecordStatus $status = null)` returns a `list<LoggedSearch>` (`Fuzzphony\Core\Analytics\LoggedSearch`, final, readonly):

- window and limit work as in the other reports; newest first;
- the text is the **stored** one (redacted, cut at 255), never the normalised one;
- `denied` and `rate_limited` rows are included (a refusal is information, with the user who was refused); filter with `status:`;
- `user:` keeps the searches of exactly that user (case-sensitive; an empty string is refused), `anonymousOnly: true` those without a user; both together throw `InvalidArgument`;
- the [tenant rules](#tenant-rules-for-reports) are those of the other reports, to the letter: a tenant-scoped index needs `tenant:` or `allTenants: true`, naming both is refused, and a call naming a tenant never returns a row of another, whatever the user name. On an index that is **not** tenant-scoped a call without a tenant covers everyone (the log records the actor's tenant there too: name it to get one customer's rows). User, tenant, status and limit are bound parameters.

### The command

```
bin/console fuzzphony:analytics products                       # the most searched, last 7 days
bin/console fuzzphony:analytics products --zero --since=30d    # searches that found nothing
bin/console fuzzphony:analytics products --limit=50 --since=12h
bin/console fuzzphony:analytics products --recent --user=ada   # who searched what: the searches of one user
bin/console fuzzphony:analytics products --recent --anonymous --since=24h
bin/console fuzzphony:analytics tickets  --recent --tenant=42 --status=denied
```

The table lists `query`, `searches`, `avg hits` and `last seen`; with `--recent` one search per line, newest first (`time`, `user`, `ip`, `status`, `hits`, `query`, and a `tenant` column when no tenant was named).

Options: `--top` (default), `--zero` or `--recent`, one of them; `--since=<n><h|d|w>` (`12h`, `7d`, `4w`; default `7d`); `--limit=N` (1 to 1000, default 20); `--tenant=ID` or `--all-tenants`; `--format=table|json`; and, with `--recent` only, `--user=NAME` (not empty), `--anonymous` (not with `--user`) and `--status=ok|denied|rate_limited`. The table shows "last seen" in PHP's default time zone, with its offset. In the table, control characters in the text, user, tenant and IP (a newline, an ANSI escape) print as `U+FFFD`, so what a visitor typed cannot fake a row or write to your terminal. `--format=json` is for scripts (ISO 8601; text exactly as stored, never read as console markup; keys `query`, `searches`, `average_hits`, `last_seen`).

With `--recent` the JSON lists `at`, `index`, `tenant`, `user` (null for anonymous), `ip`, `query`, `hits`, `took_ms`, `used_fuzzy` and `status`. An empty report
prints `No searches in the last 7d.` (table) or `[]` (json). A bad option, or an engine that keeps no log, prints why and exits with a non-zero code.

### The demo page

The [demo](../demo/README.md) enables the log (30 days, `redact: [email]`) and has an **Analytics** page under "Under the hood"
(`/under-the-hood/analytics`): the most searched and the zero-result texts of the last seven days. On a publicly hosted demo anyone can plant text that other
visitors then see on that page: only e-mail addresses are redacted, so treat what it lists as public input, or keep a page like this behind a login. The demo's list of the latest searches (every visitor's text and masked address) has its own switch, `DEMO_ALLOW_ANALYTICS` (on for a loopback bind, off on a public one).

## Tenant rules for reports

On a [tenant-scoped index](multi-tenancy.md) a report across every customer is a decision, not a default, so the report needs one of two things, or it throws
`InvalidArgument` (the command prints the same message and fails). This holds for `recentSearches()` and `--recent` too:

```php
$analytics->topQueries('tickets', $since, tenant: 42);            // one tenant: its own searches only
$analytics->topQueries('tickets', $since, allTenants: true);      // an operator's view across tenants
```

```
bin/console fuzzphony:analytics tickets --tenant=42
bin/console fuzzphony:analytics tickets --all-tenants
```

The tenant is compared as text, so `42` matches whether your tenant ids are integers or strings. A tenant filters on **any** index: the log records the
actor's tenant on an index that is not tenant-scoped too, so a per-customer report on a shared index shows that customer's searches only (without a tenant,
such an index is reported across everyone). Naming a tenant **and** `allTenants: true` is contradictory and throws `InvalidArgument` (the command refuses
`--tenant` with `--all-tenants`). Never show an `allTenants` report to a tenant: what one customer searched for is that customer's information.

## Privacy: the log is personal data

The log holds what people typed, who they are (`actor_user`) and, if you turn it on, where from (`actor_ip`). With a user, it is a history of that person's
interests. Treat it like any other personal data:

- **Collect little.** Leave `ip` off unless you use it; prefer `masked` to `full`; add `redact` patterns for what your users paste into a search box
  (the [redaction](#redaction) removes what you can describe, not names or free text).
- **Keep it short.** Set `retention_days` to what you really use and run the [purge](#retention) from cron: it deletes whole rows, the user and the IP with
  them. If a person asks to be erased, delete their rows (`DELETE FROM fuzzphony_search_log WHERE actor_user = :user`); the table has no other copy in the library. A database that logs slow statements with their bound values (PostgreSQL's `log_parameter_max_length`, default unlimited) does keep one: set `log_parameter_max_length = 0` and `log_parameter_max_length_on_error = 0` (the demo does).
- **Limit who may read.** `recentSearches()` and `--recent` show who searched what; the table needs `SELECT` for the reader and nothing for the role that
  only searches (it needs `INSERT`). Put the report behind an operator role, never behind a tenant's own page without a tenant filter that you control, and
  do not pass a tenant or a user from request input without checking that the requester may see it.
- **Say so.** A search history that names a user is something your privacy notice should mention.

See also [SECURITY.md](../SECURITY.md).

## How it is written, and what happens when it fails

- **After the response.** The bundle collects the records of a request in memory (`BufferedSearchLog`) and writes them in **one batched `INSERT`** on
  `kernel.terminate`, after the response has been sent, and at the end of a console command (`console.terminate`). A search never waits for its own log
  line. A batch is written in chunks of 1000 rows (PostgreSQL's bind-parameter limit). A long-running process (`messenger:consume`, FrankenPHP,
  RoadRunner) never ends between its jobs, so the buffer is also written when it reaches 1000 records and on every `kernel.reset`; it never grows without limit.
- **Best effort.** The log never fails, delays or changes a search. A record that cannot be written (the table is missing, the database is down, a full
  disk) is counted in the metric **`fuzzphony.search_log.failed`** (a counter; a failure inside the search counts one with the `index` label, a lost batch
  counts the rows in it), logged at `error` level on the `fuzzphony` channel, and dropped: no retry, no spool. Alert on the metric if the log matters to you;
  `fuzzphony:doctor` finds a missing table.
- A process killed (`SIGKILL`, out of memory) before it terminates or resets loses the records it still holds, at most 1000. It is a log for trends, not an
  audit trail: see [Limitations](limitations.md#the-search-log-is-best-effort).

## Without Symfony

With `searchLog: true` the factory keeps the log in Fuzzphony's own table, writing each record at once, with the redaction and the IP mode you name:

```php
use Fuzzphony\Core\Analytics\IpMode;
use Fuzzphony\Core\Fuzzphony;

$fuzzphony = Fuzzphony::postgres(
    $connection,
    [$products],
    searchLog: true,
    searchLogRetentionDays: 90,
    redact: ['email'],          // "email" or a regular expression with delimiters, as search_log.redact
    ipMode: IpMode::Masked,
);
$fuzzphony->schema()->apply($connection);   // creates the table: the service was built with searchLog: true
```

`ipMode:` is optional (`IpMode::Off`, the default, keeps no address); the address comes from the actor you give to `asActor()`, which you fill from your own
request: `new Actor(tenant: $t, user: $u, ip: $_SERVER['REMOTE_ADDR'])`. Behind a proxy, take the client address from a source you trust, never from a header
the visitor can set. To add the column to an existing table, apply the schema again. The code above writes inside the search; the bundle's buffer writes
after the response, which is why it is the better default.

## Recording a search that ran elsewhere

`Fuzzphony::logSearch()` writes the row of a search without running it: a page served from a cache, a front end that searched through its own channel, a
merged result you built yourself. Nothing is searched and no guard runs; the row follows the rules of a search of that index (the actor, [redaction](#redaction),
the [IP mode](#the-client-ip), the tenant of a tenant-scoped index, the 255 characters).

```php
$logged = $fuzzphony->logSearch(
    'products', 'wireless mouse', hits: 12, tookMs: 3.5,
    actor: new Actor(user: 'ada'),   // omitted: the current user; system: true for a job
    options: new LogOptions(usedFuzzy: false, rescued: false),   // system, forTenant too
);   // returns the LoggedSearch that was stored (the redacted text)
```

Pass everything after the text by name, as above (`hits:`, `tookMs:`, `actor:`, `options:`): the order of the optional parameters is not part of the API. The flags travel in a `LogOptions` object; the loose `usedFuzzy:`, `rescued:`, `system:` and `forTenant:` parameters still work, and `options:` wins when both are given.

It throws `InvalidArgument` where a search would not be recorded (the index has `log: false`, or the search log is off). A tenant-scoped index needs the
actor's tenant (`ActorRequired`).

## A custom `SearchLog`

`SearchLog` is one method, `record(SearchRecord $record): void`. The `SearchRecord` is final and readonly: `at`, `index`, `tenant`, `user`, `query` (already
redacted and cut), `hits`, `tookMs`, `usedFuzzy`, `status` (`RecordStatus::Ok`, `Denied`, `RateLimited`), `ip` (what the log is to store, or null) and
`rescued`. To send the records somewhere else (Monolog, a queue, an analytics service), implement it and pass it as `Fuzzphony::postgres(..., log: $yourLog)`
(plain PHP). The bundle has no setting for it: leave `search_log` off and define the `fuzzphony.search_gate` service yourself, as a `SearchGate` built with
your log (the gate is `@internal`, its constructor may change). The gate takes care of redaction, the 255-character cut, the per-index `log: false`,
`unlogged()` and of a log that throws (counted and logged, the search goes on).

With a log of your own **the built-in reports do not apply**: `Fuzzphony::analytics()`, `fuzzphony:analytics` and the doctor check read Fuzzphony's table,
which your log does not fill. Build the reports where you keep the data.
