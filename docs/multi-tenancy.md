# Multi-tenancy

Enforcing a tenant filter on every search of a shared-schema index. Back to the [README](../README.md).

## When you need it

Use it when your data is partitioned by tenant or account in the same tables (shared-schema multi-tenant SaaS) and one customer's data must never appear in another's results. Mark the tenant column and Fuzzphony enforces it on every search, not only on the ones a developer remembered to filter.

Not needed for a single-tenant application or fully isolated tenants: a separate database or schema per tenant already works with one `Connection` / engine instance per tenant.

## Usage

```php
IndexDefinition::builder('products')
    ->fromTable('product')
    ->filter('account_id', 'int')
    ->tenant('account_id')   // marks that filter as the tenant scope
    ->field('name', 'A', fuzzy: true)
    ->build();

$fuzzphony->in('products')->forTenant($accountId)->query('wireless mouse')->get();

// Omitting forTenant() on a tenant-scoped index throws immediately, before any SQL runs:
$fuzzphony->in('products')->query('wireless mouse')->get();
// InvalidQuery: Index "products" requires forTenant(); none was given.
```

`tenant()` also works as `#[Searchable(tenant: 'account_id')]` and as the YAML key `tenant: account_id`. A full controller example is in [Searching](searching.md#a-fuller-endpoint).

## Adding it to an existing index

Declaring `tenant()` does not touch indexed rows. Run `fuzzphony:schema --apply`, then `fuzzphony:reindex` to backfill the tenant column. Until then the column is NULL for old rows, so tenant-scoped searches return nothing for them. That fails closed, but is easy to mistake for a bug.

## The actor: who is searching

`forTenant()` takes a tenant value you already have. When the tenant comes from the logged-in user, describe the searcher once as an `Actor` (tenant and user, both optional) and pass it with `asActor()`:

```php
use Fuzzphony\Core\Search\Actor;

$fuzzphony->in('products')
    ->asActor(new Actor(tenant: $account->id, user: $user->getUserIdentifier()))
    ->query('wireless mouse')
    ->get();
```

An optional third argument, `ip`, carries the client address: the Core is HTTP-agnostic, so the caller (the Symfony bundle, from `Request::getClientIp()`) supplies it. It only reaches the [search log](analytics.md#the-client-ip), masked or not at all as `search_log.ip` says.

`asActor()` sets the tenant when the actor has one (an actor without a tenant never clears a tenant set before) and keeps the user on the query. The user changes no SQL: it is the identity the [search log](analytics.md) and the [guards](security.md) (rate limit, authorization) read. One rule holds for every entry point (`get()`, `explain()`, `count`, federated searches, `logSearch()`) and every call order: **an actor with a tenant never searches another tenant**. A `forTenant()` naming another tenant than the actor's (the typical mistake is `->forTenant($request->get('t'))`) is refused with `AccessDenied`, which names no tenant and is recorded under the actor's own tenant. The actor's own tenant, or an actor without a tenant, works as documented. `asSystem()` is the explicit way across tenants.

The search log's per-user report, [`recentSearches()`](analytics.md#who-searched-what), follows the same tenant rule as the other reports: on a tenant-scoped index it needs a tenant or an explicit `allTenants: true`, and a user's history in one tenant is never returned for another, even when two tenants have a user of the same name. On an index that is not tenant-scoped, a call without a tenant covers everyone; name the tenant.

On a tenant-scoped index, a search with an actor but no tenant throws `ActorRequired` (a subclass of `InvalidQuery`), and so does one made as `asSystem()` or as the anonymous ambient actor: a tenant must be known. A service built without guards, resolver or log (no gate) keeps the original `InvalidQuery` ("requires forTenant(); none was given"); code catching `InvalidQuery` works with both.

## Integrations

`FuzzphonySearchFilter` (API Platform), `SearchComponent` (Live Component) and `bin/console fuzzphony:search` serve a tenant-scoped index. The first two resolve the actor on the server, on every request, with the resolver configured under `fuzzphony.actor` ([configuration](configuration.md#the-actor)): a service of yours implementing `Fuzzphony\Core\Search\ActorResolver`, or property paths read on the Symfony Security user.

```yaml
fuzzphony:
  actor:
    resolver: App\Search\CurrentAccountResolver   # your ActorResolver service
```

```yaml
fuzzphony:
  actor:
    tenant: account.id          # property paths on the Security user
    user: userIdentifier        # (need symfony/security-bundle and symfony/property-access)
```

With nothing configured the actor is anonymous: an index without a tenant works as before, a tenant-scoped index is refused. No token (nobody logged in) is anonymous too, not an error.

- **API Platform filter:** the resolved actor is applied to every search the filter runs.
- **Live Component:** the actor is resolved on the server on every render and re-render. The tenant is never a `LiveProp`: a client cannot send, change or replay a tenant value.
- **`fuzzphony:search`:** a command has no logged-in user, so it takes `--tenant` and `--user`: `bin/console fuzzphony:search products 'mouse' --tenant=42 --user=ada` (the value is matched against the tenant filter's type: `42` works for an integer and a string filter). On a tenant-scoped index without `--tenant` it prints why and exits with code 1; an empty `--tenant=` or `--user=` is refused.
- **The current user is the default actor:** a search that does not call `->asActor()` is made as the actor the `ActorResolver` returns for the current request (the bundle: the configured resolver), so a forgotten call cannot search unguarded. An explicit `->asActor()` replaces it; an explicit `->forTenant()` must be the actor's own tenant. A search with no tenant at all still throws; a tenant is never taken from the request or the client ([Security](security.md#the-actor)).

### A refusal is a 403

When an actor without a tenant searches a tenant-scoped index, the HTTP integrations answer **403 Forbidden** (`AccessDeniedHttpException`, the original `ActorRequired` as previous exception), not a 500 and not an empty result. Each refusal increments the counter `fuzzphony.search.denied` (labels `index`, `reason=actor_required`, see [Observability](observability.md)) and writes a log line. The tenant check comes before the [guards](security.md#the-guards-and-their-order): an actor without a tenant is `ActorRequired` even if it would also lack the permission. A search denied by authorization (403) or over the rate limit (429 with `Retry-After`) is explained in [Security](security.md).

## Who may search, and how often

The tenant scope decides *whose rows* a search sees. Who may search, how often, and which text fields a viewer may search and see are the guards of [Security](security.md): a rate limit per tenant, user or client IP, and index- and field-level authorization on Symfony's voters.

## Did you mean

A tenant-scoped index never suggests a spelling: its vocabulary is the words of every tenant, so a suggestion (or the lack of one) would tell one customer which words another's documents have. `SearchResult::$didYouMean` and `SearchResult::$correctedFrom` stay `null`: the [zero-result rescue](searching.md#zero-result-rescue) uses the same vocabulary and never runs on a tenant-scoped index. (The transposition tolerance of `mosue` needs no vocabulary and works there, inside the tenant's own rows.)

## What the tenant costs

The tenant condition is a filter next to the full-text and trigram lookups, not part of their index: the lookup of a word in the shared index reads the matches of **every** tenant and the tenant filter is applied to them. A small tenant that searches a word that is common across the whole table pays for all tenants' matches of that word (the ranking work is still bounded by the scan budget, the index lookup is not). It is invisible at a few hundred thousand rows; on a table of millions of rows shared by many tenants, measure a common word of a small tenant before you rely on a per-tenant latency. A separate index (or a table partitioned by the tenant) per large tenant keeps its lookups to its own rows.

## What it guarantees

This is an application-layer guarantee, enforced by Fuzzphony's API, not by the database. For defense in depth against raw SQL that bypasses the library, add your own PostgreSQL row-level security policy on the sidecar table; Fuzzphony's filter stays correct alongside it.
