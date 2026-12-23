# Index definitions

How to describe an index, set up the Symfony bundle, and build the index. Back to the [README](../README.md).

## Concepts

An index definition has:

- a source: a table, or any `SELECT` with joins;
- searchable fields, each with a weight A–D, an optional `fuzzy` flag (typo tolerance), an optional `code` flag (invoice numbers and SKUs, see [Codes and numbers](searching.md#codes-and-numbers)) and an optional [`contains`](#contains-on-a-field) flag (any part of a word);
- typed filters;
- optional boost and recency columns;
- ranking profiles and thresholds (see [Ranking and thresholds](ranking.md));
- optional [synonyms](#synonyms), expanded on the query (not part of the index table).

You can write a definition three ways: attributes on an entity (the main way), YAML (overrides, or indexes defined only in YAML), or the fluent builder.

Each index lives in a sidecar table, `fuzzphony_<index>`, in Fuzzphony's schema ([schema](#fuzzphonys-schema)): a weighted `tsvector`, a normalised text for trigram matching, the same two per field (for field-scoped words), a `tsv_capped` flag ([limitations](limitations.md#very-long-texts-limit-where-a-phrase-is-found)), typed filter columns and ranking inputs, each with the right index (GIN, GIN trigram, btree). Your schema is untouched; dropping the index is one command.

## Joins, several tables and several indexes

### Entity attributes or YAML?

| Your situation | Use |
|---|---|
| Doctrine entities, one index per entity, over (mostly) that entity's table | attributes (`#[Searchable]` on the class) |
| A legacy database without entities | YAML (Symfony) or the builder (plain PHP) |
| A source with joins, or over several tables | YAML or the builder (`source.query`, `watch`) |
| Several indexes over the same table or entity | the first by attributes, the others as [definition classes](#definition-classes) or in YAML under another name |
| Fields, weights or filters that depend on code, not on a table | a [definition class](#definition-classes) (`#[AsIndexDefinition]`) |
| An attribute index whose `sync`, `language`, `boost`, `watch`, ... differ per environment | a YAML entry with the same name overrides those keys (see [YAML](#yaml)) |

**A join goes in the source query.** Attributes only name a table, so use YAML (`source.query`) or the builder (`fromQuery()`). The query returns one row per document, with the id in a column (`id` by default; `source.id`, or the second argument of `fromQuery()`, names another). Declare a one-to-many join (a customer's addresses) as [several values per document](#several-values-per-document-many); folding it with `string_agg(...)` and `GROUP BY` also works when you need no matched value, per-value filter or limit.

**List every joined table in `watch`**, or a change in it is not followed. A watch answers "when a row of this table changes, which document ids
are affected": `SELECT :id` for the table the documents are keyed on, a query for a joined table (`:id` is the changed row's key, see
[Watched tables](sync.md#watched-tables)). When the joined table has a column that points at the document, name it with `key` and keep
`SELECT :id`; this follows a deleted row too:

```yaml
fuzzphony:
  indexes:
    people:
      source:
        query: |
          SELECT cu.id, cu.first_name || ' ' || cu.last_name AS name, co.name AS company,
                 string_agg(DISTINCT ad.city, ' ') AS cities, string_agg(DISTINCT ct.email, ' ') AS emails
          FROM customer cu
          JOIN company co ON co.id = cu.company_id
          LEFT JOIN address ad ON ad.customer_id = cu.id
          LEFT JOIN contact ct ON ct.customer_id = cu.id
          GROUP BY cu.id, cu.first_name, cu.last_name, co.name
      fields:
        name: { weight: A, fuzzy: true }
        company: B
        cities: C
        emails: C
      watch:
        customer: 'SELECT :id'
        company: 'SELECT id FROM customer WHERE company_id = :id'
        address: { ids: 'SELECT :id', key: customer_id }
        contact: { ids: 'SELECT :id', key: customer_id }
      sync: trigger
```

One change in each table queues exactly these documents (a customer change its own, a company change its customers', an address or contact change its customer, also on delete). A watch without `columns` refreshes on every `UPDATE` of its table ([Column-aware filtering](sync.md#column-aware-filtering)).

### Definition classes

A class with `#[AsIndexDefinition]` and a `build(IndexBuilder $builder): void` method defines one index with the builder, so one entity (or a legacy
table without an entity) can have several. The builder arrives with the index name and the `entity` already set; the result is an ordinary index
(same validation, fingerprint, doctor, schema, sync):

```php
use Fuzzphony\Core\Attribute\AsIndexDefinition;
use Fuzzphony\Core\Definition\IndexBuilder;

#[AsIndexDefinition('products_admin', entity: Product::class)]
final class ProductAdminIndex
{
    public function build(IndexBuilder $b): void
    {
        $b->fromTable('product')->field('name', 'A', fuzzy: true)->field('sku', 'A', code: true)->filter('price', 'int');
    }
}
```

A legacy table has no entity: `#[AsIndexDefinition('orders')]` with `$b->fromTable('legacy_order', 'order_id')`.

- **Symfony:** register the class as a service (`autoconfigure` in the default `App\` resource is enough); the attribute adds the tag
  `fuzzphony.index_definition`.
- **Plain PHP:** `Fuzzphony::postgres($connection, [$definition, ProductAdminIndex::class])` (a class name is instantiated without arguments).
- **Entity link:** `$fuzzphony->in('products_admin')` searches that index; `EntityLoader::load($result, Product::class)` loads its hits.
  `$fuzzphony->in(Product::class)` answers with the entity's first (attribute) index. For API Platform name the index:
  `#[ApiFilter(FuzzphonySearchFilter::class, arguments: ['index' => 'products_admin'])]`; the Live Component takes `index="products_admin"`.
- **Conflicts:** the same index name from an attribute and a definition class, or from two definition classes, is an `InvalidDefinition` naming both. A YAML entry
  with the same name overrides the limited keys as for an attribute index (see [YAML](#yaml)).
- **Where it came from:** `fuzzphony:doctor` shows the source in each index heading (`attribute ...`, `definition class ...`, plus ` + YAML` for an override).
- **Cache rule:** in production the definitions are kept in `cache.system` like the attribute ones (dropped by `cache:clear`, never used by the CLI,
  see [Attributes](#attributes)), so `build()` must be **pure and deterministic**: no state, clock, random values, request data or stored closure.

### Definition providers

A `DefinitionProvider` returns index definitions at runtime, for example from a table that an admin edits:

<!-- tested: tests/Fixtures/RowsDefinitionProvider.php#provider -->
```php
final class RowsDefinitionProvider implements DefinitionProvider
{
    /** @param iterable<array{name: string, query: string, fields: string}> $rows e.g. SELECT name, query, fields FROM search_index_config */
    public function __construct(private readonly iterable $rows) {}

    #[\Override]
    public function definitions(): iterable
    {
        foreach ($this->rows as $row) {
            $builder = IndexDefinition::builder($row['name'])->fromQuery($row['query'])->sync('manual');
            /** @var array<string, string> $fields {"title": "A", "body": "C"} */
            $fields = json_decode($row['fields'], true, flags: \JSON_THROW_ON_ERROR);
            foreach ($fields as $field => $weight) {
                $builder->field($field, $weight);
            }
            yield $builder->build();
        }
    }
}
```

- **Symfony:** register it as a service; autoconfigure adds the tag `fuzzphony.definition_provider`. It is asked once each time the
  registry is built (once per request under FPM, once per worker or command), never cached by Fuzzphony and never by `cache:warmup`:
  cache a slow source yourself.
- **Plain PHP:** pass the definitions as a list (`Fuzzphony::postgres()` checks them like any other):

<!-- tested: tests/Integration/DefinitionProviderGrantedTest.php#plain -->
```php
$provider = new RowsDefinitionProvider([
    ['name' => 'rows_docs', 'query' => 'SELECT id, title FROM fz_prov_doc', 'fields' => '{"title": "A"}'],
]);
$fuzzphony = Fuzzphony::postgres($connection, indexes: [...$provider->definitions()]);
```

- **Rules:** the order is attributes, definition classes, providers, YAML. A name a provider defines may not come from any other source
  (attribute, definition class, YAML, another provider): `InvalidDefinition` names both. Its definitions are validated like any other,
  `granted` included; `fuzzphony:doctor` shows `provider App\…`. A changed definition is a deploy: `schema --apply`, restart workers.
  A definition is code: see [Definitions are trusted input](#definitions-are-trusted-input).

### Several indexes

Give `indexes:` several entries (with the builder: build several definitions and give them all to `Fuzzphony::postgres()`). Each index has its own
sidecar table, triggers and queue rows, so indexes can share tables:

Add `companies` and `invoices` indexes the same way, each with its own `source.query` and a `watch` for `customer` (`{ ids: 'SELECT :id', key: company_id }`, or `'SELECT id FROM invoice WHERE customer_id = :id'`):

- `customer` is now watched by `people`, `companies` and `invoices`. With `queue` sync (the default) `fuzzphony:schema --apply` puts ONE set of four
  triggers on the table (`fuzzphony_watch__customer_<hash>__ins|upd|del|trn`) and the indexes read the one change log through their own positions
  ([Sync](sync.md#one-trigger-per-table-one-change-log)); applying twice changes nothing. With `sync: trigger` (or `trigger_level: row`) each index keeps
  four triggers of its own (`fuzzphony_sync_<index>__<table>_<hash>_ins|upd|del|trn`).
- Dropping one index (`fuzzphony:schema people --drop --apply`) removes its part only; the triggers and the log go with the last index that watches the table.
- **Several indexes over one class:** `#[Searchable]` is repeatable; each one after the first needs its own `name` (a repeated name or a missing one is
  an `InvalidDefinition`). To index the same table twice (a public and an admin index) repeat the attribute, or define the second one
  under another name in YAML or the builder, with `source.table`:

<!-- fragment -->
```yaml
    people_admin:
      source: { table: customer }
      fields: { first_name: { weight: A, fuzzy: true }, last_name: A, note: D }
      watch: { customer: 'SELECT :id' }
      language: simple
```

### Searching several indexes together

One search box over several kinds of things is a [federated search](searching.md#federated-search):

```php
$result = $fuzzphony->federated()
    ->index('people')->index('companies', weight: 1.5)->index('invoices')
    ->query('acme')
    ->limit(20)
    ->get();

foreach ($result as $hit) {
    echo $hit->index, ' ', $hit->id, ' ', $hit->mergedScore; // the index, its own id, the merged score
}
```

A hit is the index's own `Hit` (its own `->id`, `->score`, highlights) with `->index`, `->kind` (the source inside that index; the index name for a
single-source index) and `->mergedScore`. Scores of different indexes are not comparable ([limitations](limitations.md#scores-are-not-stable)), so the
lists are merged by rank. Ids belong to each index (`people` 1 and `companies` 1 are different rows): use `$hit->index` to tell them apart, or let the
[`EntityLoader`](integrations.md#loading-mixed-results) do it.

### Several sources in one index

One list with one ranking over unrelated tables is **one index with several sources**: the index declares its fields, filters and settings once, and
every source is a named `SELECT` that aliases its own columns to those fields. A hit says which source it comes from (`$hit->kind`) and carries that
source's own id (an `int`, a uuid string, a composite text).

```yaml
fuzzphony:
  indexes:
    site:
      sources:
        product:                                   # the name is the kind of the hits (a lowercase identifier)
          query: "SELECT id, name AS title, description AS body, account_id AS account FROM product"
          watch: { product: "SELECT :id" }
          entity: App\Entity\Product               # optional: the class this source's rows are
        article:
          query: "SELECT id, headline AS title, text AS body, owner_id AS account FROM article"
          id_type: uuid                            # default: int
          watch: { article: "SELECT :id" }
        legacy:
          query: "SELECT region || '-' || num AS id, label AS title, notes AS body, account FROM legacy_item"
          id_type: string                          # a composite id built in SQL
          watch:
            legacy_item: { ids: "SELECT region || '-' || num FROM legacy_item WHERE pk = :id", key: pk }
      fields: { title: { weight: A, fuzzy: true }, body: C }
      filters: { account: int }
      tenant: account
```

The builder: `IndexDefinition::builder('site')->source('product', $sql, entity: Product::class, watch: [new Watch('product')])->source('article', $sql, watch: [new Watch('article')], idType: 'uuid')->sourceFromTable('note', 'note')` (a table whose columns already carry the field names; it watches itself), then `->field(...)`, `->filter(...)`, `->tenant('account')`, `->build()`; also usable in a [definition class](#definition-classes).

What a source is:
What a source is:

- `query` / `query_file` / `table`: one of them. The `SELECT` must return `id` (or the column named by `id:`) and **every** field, filter, boost and
  recency column of the index under the index's names (`name AS title`). A missing column is an `InvalidDefinition` naming the source and the column
  (found by a zero-row probe when the schema is planned).
- `watch`: the tables that change this source's documents, as for a single source (`table => ids query`, `key`, `columns`). A query source needs its
  own watches with `sync: queue` or `trigger`; a `table` source watches itself. Two sources may watch the same table: a change refreshes both.
- `entity`: the class of this source's rows. `sync: orm` maps an entity to its source (the key `product:5` is refreshed, not `5`).
- `id_type`: `int` (default), `uuid` or `string`; `Hit::$id` has that type. Ids need only be unique inside their source.

`sources` replaces `source`, `id_type`, `watch` and `class` of the index (use either form, not both). The other settings (`fields`, `filters`,
`language`, `boost`, `recency`, `profiles`, `thresholds`, `tenant`, `sync`, ...) are declared once and apply to every source; a tenant filter column
must come from every source. Results, filters, facets, highlights, did-you-mean, restricted viewers and tenants behave as for a single source.

Load the entities of mixed hits with `$entityLoader->loadHits($result)` (one query per class, rank order kept).

Storage: [architecture](architecture.md#multi-source-indexes-how-it-is-stored). Refresh one document by its key: `$fuzzphony->refresh('site', ['product:5'])`.
Rebuild one source: `fuzzphony:reindex site --source=article` ([commands](commands.md#commands)). Limits: [limitations](limitations.md#several-sources-in-one-index).

### Several values per document: many

A customer has several addresses, a product several tags, a person several phone numbers. Declare the field (or a filter) with `many` and Fuzzphony
reads the values from the child table, one row per value, instead of from a folded `string_agg(...)` column:

```yaml
fuzzphony:
  indexes:
    customers:
      source: { table: customer }
      fields:
        name: { weight: A, fuzzy: true }
        city:
          weight: C
          fuzzy: true
          many: { from: address, key: customer_id, column: city, limit: 50 }
      filters:
        city: { type: string, many: { from: address, key: customer_id, column: city } }
```

The builder: `->field('city', 'C', fuzzy: true, many: ['from' => 'address', 'key' => 'customer_id', 'column' => 'city'])` (or a `ManyValues` object) and `->filter('city', 'string', many: [...])`. `from` is the child table, `key` its column holding the customer's id, `column` the value, `limit` how many values per document are indexed (default 50), `id` the child's primary key column (default `id`, the order's tie-breaker). A bad option is refused with a hint; `fuzzphony:schema` checks the child table and columns without reading a row. **Index the child table's `key` column** (`CREATE INDEX ON address (customer_id)`; PostgreSQL creates none for a foreign key): every refresh and reindex batch looks values up by it, and the doctor warns when there is none.

- **A search finds a customer by any value** (`budapest`, `szged` by typo, `city:vienna` field-scoped). The field ranks as one field with its weight.
- **`rank: best` ranks by the best single value** (`many: { ..., rank: best }`; builder `'rank' => 'best'` or `new ManyValues(..., rank: ManyRank::Best)`; default `rank: whole`: all values ranked as one text). The field contributes through its best value, never the sum, and a search can ask [`manyMatch('single')`](searching.md#several-values-one-address-manymatch) (one value must hold every word the document needs from the field). Fields only. It adds a partial GIN index on the values table and a count column `n_<field>` to the index table; `fuzzphony:schema --apply` creates them (and drops both when the option goes; the doctor warns about leftovers). Results are right at once; **run a reindex** to write the counts (until then values are read per document and the doctor warns). With several `rank: best` fields, each ranks through its own best value and the best of them counts.
- **A many filter matches when any value does.** `->where('city', 'Budapest')` finds customers with at least one Budapest address (counted once). `=`, `IN` and null checks work; ranges, `!=` and `NOT IN` do not (only the first `limit` values are stored, so a value past it would pass the negation): refused with `InvalidQuery`; exclude with a single-valued filter. Only `string` filters can be many. A facet over it counts **documents** per value.
- **`same_row_as` ties a filter to the address that holds the words.** `city: { type: string, many: { from: address, key: customer_id, column: city, same_row_as: address } }` (builder `'same_row_as' => 'address'`) declares that the filter's values sit on the same child rows as the many field `address` (same `from`, `key`, `id`; the field must be `rank: best`). With `manyMatch('single')` over `address`, `where('city', 'Eger')` (and `whereIn`) holds for the **same** address whose value holds the words; otherwise, and for a viewer who may not see `address`, the filter is document-level. Filters only. `fuzzphony:schema --apply` adds one nullable `text[]` column to the values table (`fr_<filter>_<hash>`, no rewrite) and **a reindex fills it**: until then rows written before the option match the city of any address (the doctor counts them). Removing the option, or changing its column, field or child table, drops the column at the next apply. In a rolling deploy a coupled search whose column is missing keeps the document-level filter instead of failing. Refused with a fix: a name that is not a field, a single-valued or `rank: whole` field, a field that reads other child rows, the option on a field.
- **The hit says which value matched:** with `explainMatches()` every `MatchedWord` of a many field carries `valueOrd` (from 0) and `value`; `highlight('city')` shows the best-matching value, not the list.
- **The limit is never silent.** Values are taken in order of column value, then child primary key; only the first `limit` per document are indexed. `fuzzphony:doctor` reports how many documents have more (a count, never an id or value).
- **Sync is derived.** The child table is watched for you (its `key` column, and the value column for updates). All sync modes work; a `TRUNCATE` of the child table queues an index rebuild. A watch you declare on the child table replaces the derived one.
- **A [composite id](#tables-with-a-composite-key)** links child rows by one column per id part, paired by position: `many: { from: order_line, key: [tenant_id, order_no], column: description, id: [tenant_id, order_no, line_no] }` (`key` names as many columns as the id has parts; `id` may be a list too). The child table is then watched by those columns (`SELECT :tenant_id, :order_no`); index them together (`CREATE INDEX ON order_line (tenant_id, order_no)`).
- **Roles:** the worker (and the role writing the child table under `sync: trigger`) needs the child and values tables in its grants (`fuzzphony:schema --dump-grants` prints them; the doctor checks).

Storage: [architecture](architecture.md#one-to-many-values-how-they-are-stored-and-searched). Refused with a fix: a [multi-source](#several-sources-in-one-index) index, a `code` field, the primary field (first A-weighted), a many tenant filter, a many field that also names a `column` (the values column is `many.column`). Changing an existing field or filter to many needs `fuzzphony:schema --apply` and `fuzzphony:reindex`; a formerly single-valued filter has a different column type, so give the many filter a new name. Not done: [ranking by the best value instead of the whole field](limitations.md#several-values-per-document) (unless `rank: best`).

### Tables with a composite key

An index can be identified by several columns: list them as the `id` and give each its type. A hit's `id` is the canonical text key
`<part>|<part>` (`|` and `%` inside a part are escaped as `%7C` and `%25`: `('ACME', 'a|b')` is `ACME|a%7Cb`), and `Hit::$idParts` holds the typed
parts by column name (`['order_id' => 10, 'line_no' => 2]`; `null` for a single-column id, and left out of `toArray()` then).

<!-- fragment -->
```yaml
    order_lines:
      source: { table: order_line, id: [order_id, line_no] }
      id_type: { order_id: int, line_no: int }
      fields: { description: A }
      watch:
        order_line_tag:
          ids: "SELECT :order_id, :line_no"
          key: [order_id, line_no]
        orders:
          ids: "SELECT order_id, line_no FROM order_line WHERE order_id = :id"
          key: id
```

The builder takes the same as `fromTable('order_line', ['order_id', 'line_no'])->idType([...])` and
`watch('order_line_tag', 'SELECT :order_id, :line_no', ['order_id', 'line_no'])`, an entity `#[Searchable(id: [...])]`.

- **A watch query returns one column per id part**, in id order. A query that only selects placeholders is checked at load; a longer one by the doctor (too few columns fail every write of the watched table).
- **A composite watch `key` binds each key column by name** (`:order_id`), case-sensitively; a `:name` inside a string literal is text. A watch keyed on one column binds `:id` as before.
- **Passing a key in:** `refresh('order_lines', ['10|2', ['order_id' => 10, 'line_no' => 2]])` takes the key text or an array of every part (any order); both resolve to the canonical key (`'10|2'` and `['line_no' => '2', 'order_id' => 10]` are one document). A wrong key (wrong part count, a missing, unknown or NULL part, a value not of its part's type, `acme|01`, an unescaped `%`, an escaped key over 8192 bytes) is an `InvalidArgument` naming the part, never the value; nothing is refreshed. `fuzzphony:reindex --from='10|2'` takes the escaped key (quote it: `|` is a shell pipe); the progress line prints it quoted.
- Every sync mode works; an update of a key part removes the old document and adds the new one. At statement level in queue sync such an index keeps its own triggers that queue the changed rows (the [shared change log](sync.md#one-trigger-per-table-one-change-log) stays for single-column keys); see [the write cost](sync.md#the-write-cost-of-a-composite-key).
- **Several values per document** ([`many`](#several-values-per-document-many)) work: `many.key` lists one child column per id part, in id order (`key: [tenant_id, order_no]`), and `many.id` may be a list.
- **In a multi-source index** a source can have a composite id too: `sources: { line: { table: order_line, id: [order_id, line_no], id_type: int } }` stores `line:10|2`; the hit's `kind` is `line`, its `id` the canonical key `10|2`, `idParts` its typed parts (`null` for a single-id source). Pass `refresh('site', ['line:10|2'])` (key text after the kind; an array of parts is refused, it has no kind). The index keeps its own triggers per watched table, as a single-source composite index does; `kinds()`, `with()`, federated searches and the [`EntityLoader`](integrations.md#loading-mixed-results) work as for any source.

### A database where Fuzzphony may not create triggers

With a role that has `SELECT` on the source tables, `CREATE` on the database and a schema of its own (`Fuzzphony::postgres($connection, $indexes, schema: 'fz')`),
`sync: manual` works completely (`schema --apply`, `reindex`, search, `refresh()`, the doctor) and nothing is installed on the source tables. With
`sync: queue` the apply stops with `permission denied for table ...` and creates nothing: triggers need ownership of (or `TRIGGER` on) the source tables.
Without that right, run `fuzzphony:reindex` from cron or after an import, and call `refresh()` for single documents.

### Which should I use

| You want | Use |
|---|---|
| Labels of a related table searchable with the row | one index, `source.query` with a join, a `watch` for each joined table |
| Several kinds of things in one search box, each shown as its own kind | one index per kind, searched with `federated()` |
| One list of mixed rows with one ranking, each row its own kind and id type | one index with [several sources](#several-sources-in-one-index) |
| The same table with two configurations | two indexes with different names, in YAML or the builder |
| A table with a composite key | `id: [a, b]` with a type per part, watches keyed on the same columns ([composite key](#tables-with-a-composite-key)) |

| | One index, several sources | Several indexes, `federated()` |
|---|---|---|
| Ranking | one text ranking over all rows (scores comparable) | merged by rank |
| Fields and settings | declared once, shared | each index its own (weights, language, thresholds, profiles) |
| Filters, facets, tenant | one set, every source returns it | per index |
| Best when | the kinds are the same kind of text (products, articles, pages) | the kinds differ (people, companies, orders), or an index also stands alone |

## Attributes

```php
use Fuzzphony\Core\Attribute\{Searchable, SearchField, SearchFilter};

#[ORM\Entity]
#[Searchable(language: 'english', boost: 'popularity', recency: 'published_at')]
class Product
{
    #[ORM\Id, ORM\Column] public int $id;

    #[ORM\Column, SearchField('A', fuzzy: true)]  public string $name;
    #[ORM\Column, SearchField('C')]               public string $description;
    #[ORM\Column, SearchFilter]                   public int $price;       // type inferred
    #[ORM\Column, SearchFilter]                   public bool $inStock;
    #[ORM\Column]                                 public float $popularity;
    #[ORM\Column]                                 public \DateTimeImmutable $publishedAt;
}
```

`#[Searchable]` also takes `name` (default: the snake_cased plural of the class, `Product` → `products`), `table`, `unaccent`, `sync`, `triggerLevel`,
`tenant` and `log` (`false` keeps the index out of the [search log](analytics.md#keeping-a-search-or-an-index-out-of-the-log)).

An index name matches `[a-z_][a-z0-9_]*`, at most 48 characters, and must not contain `__` (two underscores): that is reserved for the objects of an
index (`fuzzphony_<index>__tsv`, `__fz`, `__f_<filter>`, `__pkey`, `__open_...`, `__contains_...`, and its rebuild objects `__next`, `__changes`).

Filter and field names are always snake_case, even on a camelCase property: `bool $inStock` becomes the filter `in_stock`.

The Symfony bundle registers every Doctrine entity with `#[Searchable]` (`discover_entities: false` turns this off). Discovery loads the metadata of every mapped entity, so with `kernel.debug` off the definitions are kept in the `cache.system` pool: a change to an attribute (or to a `synonyms_file` it names) shows after `cache:clear`. Only web requests use the cache; console commands, the worker and Messenger consumers always discover fresh, so `fuzzphony:schema --apply` and `fuzzphony:reindex` see current attributes. In debug mode nothing is cached; YAML indexes never are.

## YAML

YAML defines an index on its own, or overrides an attribute-defined one (YAML wins). An index over a query with joins, as the demo defines it:

```yaml
fuzzphony:
  indexes:
    catalog:
      source:
        query: |
          SELECT p.id, p.name, p.description, b.name AS brand, p.price, p.in_stock,
                 p.popularity, p.published_at
          FROM bench_product p
          JOIN bench_brand b ON b.id = p.brand_id
      fields:
        name: { weight: A, fuzzy: true }
        brand: { weight: B, fuzzy: true }
        description: D
      filters:
        price: int
        in_stock: bool
      watch:
        bench_product: 'SELECT :id'
        bench_brand: 'SELECT id FROM bench_product WHERE brand_id = :id'
      language: english
      boost: popularity
      recency: published_at
      profiles:
        popular: { boost: 0.03, recency: 0.3, recency_half_life_days: 60 }
      thresholds:
        relevance: { min_score: 0.01 }
```

Other keys: `sync`, `trigger_level`, `unaccent`, `tenant`, `synonyms`, `id_type`, and `source: { table: … }` for a table source.

The configuration is checked as a whole and every problem is listed at once: an unknown key at any level (with a "did you mean": `wieght` for `weight`), a list where a map belongs (`fields: [name, body]`), a string where a boolean belongs (`fuzzy: "false"` is refused), a `class` that does not exist. An override of an attribute-defined index may set `sync`, `trigger_level`, `language`, `unaccent`, `boost`, `recency`, `tenant`, `synonyms`, `log`, `profiles`, `thresholds`, `watch` and `returnable`; `fields`, `filters`, `source`, `id_type` and `class` describe the index itself and are refused with a message naming the index (change the attributes).

`thresholds` takes the four groups of [Ranking and thresholds](ranking.md#thresholds) (`relevance`, `typo`, `rescue`, `limits`; an unknown group or option is refused with a "did you mean"). Two `rescue` options are switches, on by default: `rescue.did_you_mean` ([Did you mean](searching.md#did-you-mean)) and `rescue.correct_when_empty` ([Zero-result rescue](searching.md#zero-result-rescue)). `correct_when_empty: false` keeps the suggestion and drops the second search; `did_you_mean: false` turns both off (so `correct_when_empty` must be `false` too):

<!-- fragment -->
```yaml
      thresholds:
        rescue:
          correct_when_empty: false     # suggest a correction, but never search it for the visitor
```

### The source query from a file

A long query can live in an SQL file: `source: { query_file: sql/catalog.sql }` (YAML) or `->fromQueryFile('sql/catalog.sql', $baseDir)` (builder). The path is relative to the project root (`kernel.project_dir`) or `$baseDir` (default the working directory) and must stay inside it (symlinks are resolved); a `..` that leaves it, an absolute path elsewhere, a missing, unreadable or empty file is refused, as is `query` plus `query_file` (or `table`). The file is read when the definition loads and is part of the definition fingerprint: after an edit the doctor reports "definition changed"; run `fuzzphony:schema --apply` and `fuzzphony:reindex`. Same rules as `query` (trusted file, no `$fuzzphony$`).

## Synonyms

Words that mean the same thing, expanded on the query ([how searches use them](searching.md#synonyms)). Two entry forms: a group (a list of words) and a
one-way rule (`source => target | other target`). A member may be a phrase. The same list works in YAML, the builder and the attribute:

```yaml
fuzzphony:
  indexes:
    products:
      synonyms:
        - [tv, television]
        - [ssd, solid state drive]
        - 'laptop => notebook | portable'
```

<!-- fragment -->
```php
IndexDefinition::builder('products')->synonyms([['tv', 'television'], 'laptop => notebook'])   // builder
#[Searchable(synonyms: [['tv', 'television'], 'laptop => notebook'])]                         // attribute
```

### Many synonyms: a file, or your own storage

For a long list use a file in the Solr/Elasticsearch format, one entry per line (a comma list is a group, `=>` a one-way rule, `#` a comment, blank
lines are skipped; several words before the arrow make one rule each):

```
# config/synonyms/products.txt
tv, television, telly
laptop => notebook, portable
```

```yaml
products:
  synonyms:
    file: '%kernel.project_dir%/config/synonyms/products.txt'
    entries: [[ssd, solid state drive]]      # optional, added to the file's
```

<!-- fragment -->
```php
IndexDefinition::builder('products')->synonymsFile($path);       // builder
#[Searchable(synonymsFile: __DIR__ . '/products.txt')]             // attribute (synonyms: [...] is added to it)
```

The file is read when the definition is loaded (in Symfony the container is rebuilt when it changes). One file per index, and so per language.

When the list is edited by people (an admin page, a table), keep it in your own storage and hand it to Fuzzphony at run time:

```php
$fuzzphony->useSynonyms('products', Synonyms::fromText($text));   // or Synonyms::fromEntries([...])
```

The next search uses it: no `fuzzphony:schema --apply`, no reindex. `Synonyms::toText()` writes a list back in the file format, and a list the
application loads is validated by the same rules (`->violations()`), so a page can refuse a bad one before saving it.

### A long list: store per entry, cache the prepared list

Reading, validating and stemming a list costs about 20 microseconds per entry on **every request** under PHP-FPM (1 000 entries about 25 ms, 20 000 about 600 ms, development machine). Irrelevant for a few dozen entries; for thousands:

1. **Store one row per entry** and a **version** per index that every save bumps.
2. **Prepare the list once per version** and keep the result in your cache (PSR-6, APCu, Redis...); a prepared list is plain data and serializes:

   ```php
   $prepared = $fuzzphony->stemSynonyms('products', Synonyms::fromText($text));   // one round trip: PostgreSQL stems the members
   $cache->set("synonyms.products.$version", serialize($prepared));
   ```
3. **On every request** read the version (one tiny query), take the prepared list from the cache and hand it over:

   ```php
   $fuzzphony->useSynonyms('products', unserialize($cache->get("synonyms.products.$version")));
   ```

A search then stems only the query's words; the prepared list also carries the lookup table (20 000 entries: about 45 ms to unserialise, 8 MB serialized, against about 780 ms unprepared). A long-lived worker (FrankenPHP, RoadRunner) pays once. A list prepared by an older version builds its table as before: prepare it again. A custom engine that cannot prepare synonyms throws `InvalidArgument` from `stemSynonyms()`: skip that step. The demo's Synonyms page does this (`demo/src/Service/SynonymStore.php`, `demo/sql/demo_synonym.sql`).

Validation: a group needs two different members (at most 32), every member is plain words (up to 16 words, no quotes, operators, `*` or `:`: a member is
split like a query), a word may be in one group only, a rule needs a source and a target (at most 32) with one `=>`, and a source may have one rule. A
YAML `synonyms` value that is not a list is an error. Synonyms are not stored in the index: changing them needs neither `schema --apply` nor a reindex,
and a YAML `synonyms: []` clears the ones an attribute declared.

## Builder (plain PHP)

Without Symfony, use the builder and a PDO connection:

```php
use Fuzzphony\Core\{Fuzzphony, Database\PdoConnection, Definition\IndexDefinition};

$connection = PdoConnection::fromDsn('pgsql:host=localhost;dbname=shop', 'user', 'secret');

$products = IndexDefinition::builder('products')
    ->fromQuery('SELECT p.id, p.name, p.description, b.name AS brand, p.price
                 FROM product p JOIN brand b ON b.id = p.brand_id')
    ->watch('product')                                               // sync: which tables to follow
    ->watch('brand', 'SELECT id FROM product WHERE brand_id = :id')  // a renamed brand reindexes its products
    ->field('name', 'A', fuzzy: true)
    ->field('brand', 'B')
    ->field('description', 'D')
    ->filter('price', 'int')
    ->language('english')
    ->build();                                  // validates, reporting ALL problems at once

$fuzzphony = Fuzzphony::postgres($connection, [$products]);
$fuzzphony->schema()->apply($connection);
$fuzzphony->reindex('products');
```

## Fuzzphony's schema

Every object Fuzzphony creates (sidecar tables, the sync queue, the version table, helper functions, text search configurations and stop-word
dictionaries) lives in one schema, `public` by default. `Fuzzphony::postgres($connection, $indexes, schema: 'fuzzphony')` (bundle: `fuzzphony.schema`)
puts them in their own schema; `fuzzphony:schema --apply` creates it. Triggers stay on your tables (PostgreSQL attaches a trigger to its table) and call
the schema-qualified sync function. Two applications on one database take a schema each and may watch the same tables; with `sync: trigger` or
`trigger_level: row` the trigger is named after the index, so give their indexes different names.

Every statement names its objects with their schema, so neither Fuzzphony's schema nor the extensions' schema has to be on the `search_path`. The generated functions are pinned: the normaliser runs with `search_path = pg_catalog, pg_temp`, the refresh and sync functions with the `search_path` of the session that ran `schema --apply` (`SET search_path FROM CURRENT`), so your source query and watch SQL resolve their tables through it. The setting is kept as written: with the default `"$user", public`, `$user` is evaluated each time as the role that wrote the row (the functions are `SECURITY INVOKER`), so a role with a schema of its own name can shadow an unqualified source table. Qualify your source tables, or apply with an explicit `search_path`, if that matters. Only highlighting and `fuzzphony:reindex` run your source query in the calling session, which must see your source tables.

With a dedicated schema, grant the application role what it needs there (the doctor and `schema --apply` need more; run those as the owner):

```sql
GRANT USAGE ON SCHEMA fuzzphony TO app;
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA fuzzphony TO app;
```

The role that runs `fuzzphony:reindex` needs `SELECT` and `UPDATE` on `fuzzphony_meta` too, and the role that runs `fuzzphony:doctor` needs `SELECT` on it
(without it the "Schema version" check warns and prints the `GRANT`). `ON ALL TABLES IN SCHEMA` covers only tables that exist when it runs: re-run it
after an apply that creates new tables. To build next to the live index and swap it in, the reindexing role also needs `CREATE` on the schema and
ownership of the index tables (or membership in their owner); without them it reindexes in place (see [Reindexing](sync.md#reindexing-and-orphan-pruning)).

`DROP SCHEMA fuzzphony CASCADE` removes every index at once (drop the triggers on your tables with `fuzzphony:schema --drop --apply` first).

## Bundle configuration

```yaml
fuzzphony:
  connection: default          # Doctrine DBAL connection name; "default" is Doctrine's own name for the first one
  # connections: optional separate database users, so the application can stay read-only and DDL belongs to the user who deploys (docs/roles.md).
  # Each defaults to `connection`. worker: fuzzphony:worker and the async refresh; admin: schema, reindex, doctor.
  connections: { worker: ~, admin: ~ }
  extension_schema: public     # schema of pg_trgm and unaccent
  schema: public               # Fuzzphony's own schema, e.g. fuzzphony (see above)
  discover_entities: true      # register every Doctrine entity with #[Searchable]; false: only what you list
  # worker: one batch = one transaction and one refresh. Raise batch_size for bulk imports, lower idle_sleep (minimum 0.05) for a faster
  # refresh, raise it to spare a quiet database.
  worker: { batch_size: 500, idle_sleep: 1.0 }
  # orm_sync: async false = the refresh runs inside the request's flush. Set async: true (and route RefreshDocuments to a transport) when
  # writes must not wait; chunk_size: ids per RefreshDocuments message.
  orm_sync: { async: false, chunk_size: 500 }
  actor: { }                   # who searches, see below; nobody configured = anonymous
  search_log: { enabled: false, retention_days: 90, redact: [], ip: off }  # opt-in, see below
  rate_limit: { limiter: ~, per: tenant }                          # opt-in (tenant, user or ip), see below
  authorization: { enabled: false, index_attribute: FUZZPHONY_SEARCH }  # opt-in, see below
  easyadmin: { enabled: false, language: simple, exclude: [], setup: auto }  # opt-in: the search box of EasyAdmin lists (docs/easyadmin.md)
  indexes: { }                 # YAML indexes and overrides, see above
```

### The actor

`actor` tells the integrations (the API Platform filter, the Live Component) who is searching, so a [tenant-scoped index](multi-tenancy.md#integrations)
is served without glue code. Set either a resolver service or property paths, not both (the container then fails to build).

```yaml
fuzzphony:
  actor:
    resolver: App\Search\CurrentAccountResolver   # a service implementing Fuzzphony\Core\Search\ActorResolver
    # or read the Symfony Security user:
    # tenant: account.id        # property path that gives the tenant (an int or a string)
    # user: userIdentifier      # property path that gives the user
```

The property paths need `symfony/security-bundle` and `symfony/property-access` (suggested: without them the container fails to build, with the
`composer require` line). No token is an anonymous actor, and a user without the property gives null for that part. A string, an integer or a
`\Stringable` (such as a `Uuid`) is accepted; an integer tenant on a string tenant filter becomes its string. The resolver is also available to your own
code as `Fuzzphony\Core\Search\ActorResolver`.

### The search log

```yaml
fuzzphony:
  search_log:
    enabled: false         # true: record every search; then run fuzzphony:schema --apply
    retention_days: 90     # what fuzzphony:search-log:purge keeps (a whole number, at least 1)
    redact: []             # "email" and/or regular expressions with delimiters: matches are stored as [redacted]
    ip: off                # off | masked | full: keep the client IP (personal data; masked is recommended)
```

Off by default. Enabled, it adds the table `fuzzphony_search_log` to `fuzzphony:schema`, the commands `fuzzphony:analytics` and
`fuzzphony:search-log:purge` (neither exists while the log is off), a buffered write after each response, and a "Search log" doctor check. `redact` is
validated when the container is built. A single index opts out with `log: false`. The role that only searches needs `INSERT` on the table; the reports
need `SELECT`, the purge `DELETE`. `ip` keeps the client IP (`Request::getClientIp()`, so `framework.trusted_proxies` applies) in the nullable column
`actor_ip`: `masked` zeroes the last IPv4 octet or keeps the first 48 bits of an IPv6 address, `full` keeps the valid address; enabling it needs
`fuzzphony:schema --apply`. See [Search log and analytics](analytics.md) and [The client IP](analytics.md#the-client-ip).

### The rate limit

```yaml
fuzzphony:
  rate_limit:
    limiter: search     # a framework.rate_limiter entry (service limiter.search); empty (default) = no rate limit, except per: ip
    per: user           # tenant (default), user or ip: whose searches share one bucket
```

`per: ip` limits the anonymous visitors of a public search box by client address (`Request::getClientIp()`; an IPv6 address by its /64; an actor without an
address is not limited by it) and needs no `limiter`: without one the bundle prepends `framework.rate_limiter.fuzzphony_ip` (a sliding window of 600
searches a minute per address; name your own entry in `limiter` to change the numbers). Caveats:
[Limiting anonymous visitors by IP](security.md#limiting-anonymous-visitors-by-ip).

Needs `symfony/rate-limiter` (without it the container fails to build, with the `composer require` line). `limiter` must name a
`framework.rate_limiter` entry. One token per search of an actor that has the key; over the limit the search throws `RateLimited` (HTTP 429 with
`Retry-After`). See [Security](security.md#the-rate-limit).

### Authorization

```yaml
fuzzphony:
  authorization:
    enabled: false                      # true: check the index and the fields before every search of an actor
    index_attribute: FUZZPHONY_SEARCH   # isGranted(attribute, indexName); write a voter, or name e.g. ROLE_USER
```

Needs `symfony/security-bundle` (it provides `security.authorization_checker` and `security.token_storage`; without `symfony/security-core` the
container fails to build with the `composer require` line, with security-core but without the bundle with Symfony's "non-existent service" message).
With the default attribute and no voter every search is denied (fail closed), and so is a search without a Security token. A field is hidden from
viewers who are not granted its `granted:` attribute; see [Security](security.md#granted-a-field-only-some-viewers-may-search).

### `returnable`: the columns a search may return

`returnable` is an allow-list of source column names that `SearchBuilder::with()` may return in `Hit::$data` ([Searching](searching.md#returning-source-fields-with)):
YAML `returnable: [title, slug, price]`, the builder's `->returnable('title', 'slug', 'price')`, and for a multi-source index one list per source
(`sources.<name>.returnable`, or `source('product', $sql, returnable: ['slug'])` / `sourceFromTable('article', 'article', returnable: ['url'])`). Every
name must be a column the source query returns: `fuzzphony:schema --apply` probes the query (no row is read) and refuses a missing one with
`InvalidDefinition`, and the doctor checks it (`Returnable columns`). The list is part of the definition hash (changing it needs `schema --apply`, not a
reindex: nothing is stored). Attributes cannot express it: use YAML or the builder. A name that is also a `granted` field is returned only to actors who
hold it. Without `returnable` an index cannot be asked for `with()`.

An entry may be an **alias**: YAML `returnable: { url: slug, title: title }`, builder `->returnable(['url' => 'slug', 'title'])`. The alias and the
column follow the column-name rules, at most 50 entries per index or source, and a name cannot mean two columns. The name of a `many` field returns
the field's values as a list (no source column of that name is needed).

### `granted` on a field

`granted: ROLE_HR` marks a field that only some viewers may search and see: `#[SearchField('B', granted: 'ROLE_HR')]`, the builder's
`->field('salary', 'B', granted: 'ROLE_HR')`, YAML `salary: { weight: B, granted: ROLE_HR }` (and the same key in a plain PHP array). It needs no schema
change and no reindex, and does nothing until `authorization` is enabled.

### `contains` on a field

`contains: true` makes a field findable by any part of its text through an index: `gner` finds "Wagner", `0042` finds `INV-2024-0042`. It answers what
`LIKE '%gner%'` asks, ignoring case and accents, without reading the whole table. Write `#[SearchField('A', contains: true)]`, the builder's
`->field('name', 'A', contains: true)`, or YAML `name: { weight: A, contains: true }`. It is off by default and does not depend on `fuzzy`.

**A normal search does not use it.** `->query('gner')` returns the same hits with the same scores with and without it, and no search option asks for it
yet. It is there for the [EasyAdmin integration](easyadmin.md), which must find every row that EasyAdmin's own `LIKE` search finds; elsewhere it only costs disk and a little time on every write.

- The index works on groups of three letters or digits. A part of one or two is found too, but by reading the whole index table.
- A sign counts as a space, in the text and in the part: `ab-12` asks for `ab 12`, `%` and `_` are not wildcards, and a part made only of signs finds nothing.
- It can be combined with `fuzzy`, `code` and `granted`, with several sources and with a composite key. A `many` field and `analyzer: cjk` are refused
  (CJK text is already searched by pairs of characters).
- It costs a column with the field's normalised text and one trigram index over all `contains` fields ([measured](benchmarks.md#what-each-option-costs-in-disk)).
- Turning it on or off changes the definition: run `fuzzphony:schema --apply`, then `fuzzphony:reindex`. Until the reindex is done, a part of a word does
  not find the older documents, and a typo may miss them in a search limited to that field (`name:wagnr`) or for a viewer who may not see every field.
  Every other search goes on as before.

### `analyzer: cjk` on a field

`analyzer: cjk` (`#[SearchField('A', analyzer: 'cjk')]`, `->field('title', 'A', analyzer: 'cjk')`, YAML `title: { weight: A, analyzer: cjk }`) reads the field's text as Japanese or Korean: folded, and split into two-character tokens (experimental, opt-in, see [languages](languages.md#japanese-chinese-and-korean-experimental-analyzer-cjk)). `analyzer: cjk_zh` is the same for Chinese and also folds traditional Han characters to simplified ones. The index needs `language: simple`; a cjk field cannot be `code` or `many`; do not mix `cjk` and `cjk_zh` in one index. The first `schema --apply` creates the functions `fuzzphony_cjk_fold`, `fuzzphony_cjk_tokens`, `fuzzphony_cjk_jamo` and `fuzzphony_norm_cjk` (and the `_zh` ones); adding the analyzer to a field changes the definition, so reindex. `analyzer: none` is the default and changes nothing.

## Building an index

Building an index is always the same two steps, whether the index is new or you changed its definition:

1. `fuzzphony:schema --apply` (or `$fuzzphony->schema()->apply($connection)`) creates or updates the sidecar table, its indexes, and the sync triggers and
   functions. It is idempotent: safe to rerun after every definition change, and safe in a migration.
2. `fuzzphony:reindex` (or `$fuzzphony->reindex('products')`) backfills every existing row, batched and resumable. Step 1 only creates the structure, so this
   is needed once after it, whatever the sync mode. A full run also removes orphaned documents (see [Reindexing and orphan pruning](sync.md#reindexing-and-orphan-pruning)).

A fuzzy index also has a vocabulary table (`fuzzphony_<index>__vocab`: its words and in how many documents each occurs), which `schema --apply` creates
empty and a full reindex fills, for ["did you mean"](searching.md#did-you-mean). `fuzzphony:reindex --vocabulary` rebuilds only that table. The
reindexing role needs `SELECT`, `INSERT`, `DELETE` on it, and the searching role `SELECT`.

`fuzzphony:doctor` then confirms both steps worked. From there the [sync mode](sync.md) keeps the sidecar table current; reindex again only when the
definition changes.

## Definitions are trusted input

The `fromQuery()` source, the `watch()` SQL, and index, field and filter names end up in generated SQL and trigger functions. Never build them from user
input. Embedded SQL must not contain `$fuzzphony$`, the dollar-quote tag of the generated functions; the definition is rejected if it does. The check is of shape (identifiers, a query that starts with SELECT or WITH), not of intent: `WITH d AS (DELETE FROM audit RETURNING id) SELECT ...` passes and runs on every refresh. The same holds for a [provider](#definition-providers): map a tenant's choices to fixed builder calls. See [SECURITY.md](../SECURITY.md).
