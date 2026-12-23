# Integrations

Doctrine, EasyAdmin, API Platform, Symfony UX Live Component and Messenger. Back to the [README](../README.md).

## Doctrine

- `Fuzzphony\Bridge\Doctrine\EntityLoader` turns search results into entities with one query, in ranking order. It skips hits whose row no longer exists (`queue` mode) and hits whose id cannot be an id of the entity (the string `article-1` of a federated result for an integer key); `FuzzphonySearchFilter` does the same. `EntityLoader::loadHits()` loads hits of several sources or indexes ([below](#loading-mixed-results)).
- `Fuzzphony\Bridge\Doctrine\DbalConnection` runs Fuzzphony on an existing DBAL connection; the bundle uses the connection named in `fuzzphony.connection` (default `default`).
- `orm` sync mode refreshes documents after `flush()` through an ORM listener ([Keeping the index in sync](sync.md)). With the bundle, every Doctrine entity with `#[Searchable]` is registered as an index; a service implementing `DefinitionProvider` adds indexes at runtime (tag `fuzzphony.definition_provider`, see [Definition providers](configuration.md#definition-providers)).

### Loading mixed results

A [multi-source index](configuration.md#several-sources-in-one-index) or a [federated search](searching.md#federated-search) returns hits of different entities. `loadHits()` needs no class: a hit's class is the `entity` of its source or, for a single-source index, of the index definition.

```php
$result = $fuzzphony->in('site')->query('mouse')->get();      // or ->federated()...->get(), or a list of Hit
$entities = $loader->loadHits($result);                       // list<object>: Product, Article, Product, ... in rank order
```

- **One query per entity class**, not per hit; an id that cannot be an id of the class (a string for an integer key) is skipped, as in `load()`. Typed ids work as they are (an `int` for the product, a uuid string for the article).
- **Rank order** is kept across classes. A hit is skipped, without an exception, when its entity was deleted meanwhile or its source or index names **no** entity class.
- **A composite identifier** (`#[Id]` on two fields, or on a field and a `#[ManyToOne]` with one join column: the part is the join column, typed like the target's id) is indexed without `id:`; the loader finds the entity by `Hit::$idParts`, one DQL per 500 keys (`WHERE (e.a = :a0 AND e.b = :b0) OR ...`: Doctrine has no tuple `IN`). `orm` sync refreshes it by the canonical key of its identifier.
- The loader needs the `Fuzzphony` service to find the definitions: the bundle wires it (`new EntityLoader($entityManager, $fuzzphony)` without the bundle). `load($result, Article::class)` for a single class is unchanged.

## Doctrine Migrations

`bin/console fuzzphony:schema --dump-migration=migrations` writes the schema as a Doctrine migration class (needs `doctrine/migrations`). Every statement is idempotent (`IF NOT EXISTS`, `CREATE OR REPLACE`), so it is safe to commit and rerun. Each part records itself in `fuzzphony_meta` once its objects exist, so the migration ends with the last index's record. It is not transactional (indexes are built `CONCURRENTLY`), so the apply's transaction-scoped safety statements are written session-level: `SET lock_timeout`, the pinned `search_path` and `pg_advisory_lock` (all reset or released at the end of `up()`). `down()` is irreversible (use `fuzzphony:schema --drop --apply`).

Doctrine's schema tools must not see Fuzzphony's tables, or `doctrine:migrations:diff` proposes dropping them. With DoctrineBundle, the bundle sets the connection's `schema_filter`: `~^(?!(public\.)?fuzzphony_)~`, or `~^(?!fuzzphony\.)~` with `schema: fuzzphony`. If your connection already has a `schema_filter`, the bundle leaves it alone and `fuzzphony:doctor` warns, with the regex to merge, until your filter hides Fuzzphony's tables; for example:

```yaml
doctrine:
  dbal:
    schema_filter: '~^(?!(public\.)?(fuzzphony_|legacy_))~'   # or '~^(?!(fuzzphony\.|legacy_))~' with schema: fuzzphony
```

If `fuzzphony.connection` or `fuzzphony.schema` comes from a parameter or an environment variable (`%env(...)%`), the bundle sets no filter and the doctor does not check yours: add the regex yourself.

## EasyAdmin

`fuzzphony: { easyadmin: true }`, then `bin/console fuzzphony:easyadmin --apply`: the search box of every list forgives typing mistakes and puts the best row first. It has [a page of its own](easyadmin.md).

## API Platform

Relevance search for any collection whose entity is searchable (requires `api-platform/doctrine-orm`). Other filters, pagination and serialization keep working; results come in score order:

```php
#[ApiResource]
#[ApiFilter(FuzzphonySearchFilter::class)]            // GET /api/products?q=wireles mouse -cable
class Product { /* ... */ }
```

## Live Component

Search-as-you-type without writing JavaScript (requires `symfony/ux-live-component`):

```twig
<twig:Fuzzphony:Search index="products" highlight="name" placeholder="Search products…" />
```

Attributes add search-as-you-type features:

```twig
<twig:Fuzzphony:Search index="products" facets="category_id,in_stock" suggestions="5" />
```

- `suggestions` (default 5, `0` switches off): the word being typed is completed from the index's vocabulary ([search-as-you-type](searching.md#search-as-you-type)) in a list under the input; choosing one searches it.
- `asYouType` (default `true`): the word being typed also matches as the beginning of a longer one, so `cr` finds `Crème` ([matching the word being typed](searching.md#matching-the-word-being-typed)).
- `log` (default `false`): the component searches on every pause in typing, so its searches stay out of the search log (`SearchBuilder::unlogged()`); `log="true"` records them. A refusal is recorded either way. Server-side attribute: the browser cannot change it.
- `facets` (comma-separated filter names): those filters' values with counts ([facets](searching.md#facets)) as toggle buttons; choosing one narrows the search, again lifts it. Only filters named in `facets` can be chosen (any other is ignored, so a forged request cannot add a filter). Counts are over the candidates, with a `+` when the candidate limit was hit.

Override `templates/bundles/FuzzphonyBundle/components/Search.html.twig` to change the markup.

The API Platform filter and the Live Component search as the configured actor (`fuzzphony.actor`), so a tenant-scoped index works with both; the tenant is resolved on the server, never taken from the client ([Multi-tenancy](multi-tenancy.md#integrations)).

## Your own frontend

The Live Component is a convenience: Fuzzphony returns a `SearchResult` that any UI (Twig, JSON endpoint, mobile client, CLI) can render:

| `SearchResult` | What it is | Rendering |
|---|---|---|
| `hits` | `Hit` objects in rank order: `kind` (the index), `id` (typed: `int` or `string`), `score`, `highlights` (field => snippet), `matches` with `explainMatches()`, `data` (field => value of the source row, with `with()`) | Load your own rows by `id` (`ids()` gives the list), or ask for the columns you render with [`with()`](searching.md#returning-source-fields-with) |
| `total`, `totalIsLowerBound` | The number of matches; a lower bound when the search hit `limits.candidates` | Show `2000+` when `totalIsLowerBound` is true |
| `hasMore()`, `limit`, `offset`, `page()` | Paging | A pager follows `hasMore()` |
| `facets` | `filter => list<FacetValue>` (`value`, `count`) for the filters named in `facets()` | Counts are lower bounds when `totalIsLowerBound` |
| `didYouMean` | A spelling suggestion, or `null` | Plain text; search it by passing it to `query()` |
| `correctedFrom`, `correctedTo` | The visitor's text, and the text searched instead, when the search found nothing and the result is the one of the corrected text; else `null` | Plain text; say "results for `correctedTo`, you wrote `correctedFrom`" |
| `warnings` | Corrections applied to the text | Plain text |
| `usedFuzzy`, `interpretedAs`, `tookMs` | Diagnostics | Optional |

**JSON without the glue.** `json_encode($result)` (also `$result->toArray()`) writes the whole result with stable keys (`hits`, `total`, `totalIsLowerBound`, `facets`, `didYouMean`, `correctedFrom`, `correctedTo`, `warnings`, `tookMs`; a hit has `index`, `kind`, `id`, `score`, `breakdown`, `highlights`, `mergedScore`, `matches`, and `data` when `with()` returned something): an endpoint can be `echo json_encode($fuzzphony->in('products')->query($q)->highlight('name')->get());`. The `highlights` are HTML, everything else plain text.

**The escape rule.** `$hit->highlights['name']` is HTML: Fuzzphony escapes the whole text (`&`, `<`, `>`, quotes) and adds only `<mark>` and `</mark>` around the matching words. Render it as HTML (`innerHTML`, Twig `|raw`) or strip the `<mark>` tags for plain text. Never escape it twice, and never render a non-highlight value as HTML. `didYouMean`, `correctedFrom`, `warnings` and everything from your own rows are plain text: escape them. A field you did not ask to highlight, and every search with an empty text, has no highlight: escape the stored value instead.

A framework-free endpoint (index defined as in [Builder (plain PHP)](configuration.md#builder-plain-php); run `$fuzzphony->schema()->apply($connection)` and `reindex()` once):

```php
// search.php
$pdo = new PDO('pgsql:host=localhost;dbname=shop', 'user', 'secret');
$fuzzphony = Fuzzphony::postgres(new PdoConnection($pdo), [
    IndexDefinition::builder('products')
        ->fromQuery('SELECT id, name, category FROM product')
        ->watch('product')
        ->field('name', 'A', fuzzy: true)
        ->filter('category', 'string')
        ->language('english')
        ->build(),
]);

$result = $fuzzphony->in('products')
    ->query(trim((string) ($_GET['q'] ?? '')))
    ->highlight('name')
    ->facets('category')
    ->page(max(1, (int) ($_GET['page'] ?? 1)), perPage: 10)
    ->get();

// A hit carries its id, score and highlights, not your columns: read the rows you show (here: the name) by id.
$names = [];
if ($result->hits !== []) {
    $statement = $pdo->prepare('SELECT id, name FROM product WHERE id IN (' . implode(',', array_fill(0, count($result->hits), '?')) . ')');
    $statement->execute($result->ids());
    $names = $statement->fetchAll(PDO::FETCH_KEY_PAIR);
}

header('Content-Type: application/json');
echo json_encode([
    'total' => $result->total,
    'totalIsLowerBound' => $result->totalIsLowerBound,   // show "2000+" instead of "2000"
    'hasMore' => $result->hasMore(),
    'didYouMean' => $result->didYouMean,                 // plain text: escape it
    'correctedFrom' => $result->correctedFrom,           // plain text: escape it
    'warnings' => $result->warnings,                     // plain text: escape it
    'hits' => array_map(static fn($hit): array => [
        'id' => $hit->id,
        // HTML, escaped by Fuzzphony with <mark> as the only tag; without a highlight, escape the plain value yourself
        'nameHtml' => $hit->highlights['name'] ?? htmlspecialchars($names[$hit->id] ?? ''),
    ], $result->hits),
    'facets' => array_map(static fn(array $values): array => array_map(
        static fn(FacetValue $v): array => ['value' => $v->value, 'count' => $v->count],
        $values,
    ), $result->facets),
], JSON_THROW_ON_ERROR);
```

The page calls it with `fetch('/search.php?q=' + encodeURIComponent(q))`, sets `nameHtml` as HTML (`innerHTML`) and every other field as text (escape `didYouMean`, `correctedFrom`, `warnings`).

For search-as-you-type, call the endpoint after a pause in typing and add `->unlogged()` to keep those searches out of the [search log](analytics.md). A public endpoint needs a rate limit: Symfony `fuzzphony.rate_limit.per: ip` ([Security](security.md#the-rate-limit)), or your framework's. The component's template (`src/Bundle/templates/components/Search.html.twig`) shows one way to render each part.

**A result row and its link without loading entities.** Declare `returnable: [title, slug]` on the index (on each source of a multi-source one) and ask for it; `kind` + `id` + `data` then suffice to build the link:

```php
$result = $fuzzphony->in('site')->query($q)->with('title', 'slug')->limit(10)->get();

$rows = array_map(static fn(Hit $hit): array => [
    'title' => $hit->highlights['title'] ?? htmlspecialchars((string) ($hit->data['title'] ?? '')),   // highlights are HTML, data is plain text
    'url' => match ($hit->kind) {                  // the source of the hit
        'product' => '/p/' . rawurlencode((string) $hit->data['slug']) . '-' . $hit->id,
        'article' => '/blog/' . rawurlencode((string) $hit->data['slug']),
        default => '/',
    },
], $result->hits);
```

`data` values are plain text from your own rows: escape them like any other. A hit whose row vanished since the last sync has `data = []`.

## Messenger

In `orm` sync mode, refreshing can run asynchronously through Symfony Messenger: [Messenger (orm mode)](sync.md#messenger-orm-mode).
