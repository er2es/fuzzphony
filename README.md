<p align="center"><img src="docs/assets/hero.svg" alt="Fuzzphony: fuzzy search, in perfect harmony with your database." width="900"></p>

# Fuzzphony

[![CI](https://github.com/er2es/fuzzphony/actions/workflows/ci.yml/badge.svg)](https://github.com/er2es/fuzzphony/actions/workflows/ci.yml)
[![architecture](https://github.com/er2es/fuzzphony/actions/workflows/architecture.yml/badge.svg)](https://github.com/er2es/fuzzphony/actions/workflows/architecture.yml)
[![codecov](https://codecov.io/gh/er2es/fuzzphony/graph/badge.svg)](https://codecov.io/gh/er2es/fuzzphony)
[![PHPStan level max](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/er2es/fuzzphony/blob/main/phpstan.neon.dist)
[![Mutation score](https://img.shields.io/endpoint?style=flat&url=https%3A%2F%2Fraw.githubusercontent.com%2Fer2es%2Ffuzzphony%2Fbadges%2Fmutation.json)](https://github.com/er2es/fuzzphony/actions/workflows/mutation.yml)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/er2es/fuzzphony/badge)](https://scorecard.dev/viewer/?uri=github.com/er2es/fuzzphony)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/14933/badge)](https://www.bestpractices.dev/projects/14933)

[![Packagist Version](https://img.shields.io/packagist/v/fuzzphony/fuzzphony)](https://packagist.org/packages/fuzzphony/fuzzphony)
[![PHP](https://img.shields.io/packagist/dependency-v/fuzzphony/fuzzphony/php)](https://packagist.org/packages/fuzzphony/fuzzphony)
[![PostgreSQL 15 | 16 | 17 | 18](https://img.shields.io/badge/PostgreSQL-15%20%7C%2016%20%7C%2017%20%7C%2018-336791?logo=postgresql&logoColor=white)](https://github.com/er2es/fuzzphony/blob/main/.github/workflows/ci.yml)
[![Symfony 7.4 LTS | 8.1 | 8.2](https://img.shields.io/badge/Symfony-7.4%20LTS%20%7C%208.1%20%7C%208.2-000000?logo=symfony)](https://github.com/er2es/fuzzphony/blob/main/.github/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://github.com/er2es/fuzzphony/blob/main/LICENSE)
![Anthropic CVP](https://img.shields.io/badge/Anthropic_CVP-Defense_Access_Verified-D97757?style=flat-square&logo=anthropic&logoColor=white)

**Fuzzy search, in perfect harmony with your database.**

Fuzzphony is a small, relevant alternative to Elasticsearch and Meilisearch for PHP and Symfony applications that already run
PostgreSQL: typo-tolerant, accent-insensitive, ranked full-text search with filters, facets and a query language. It never
alters your tables: the index lives in a sidecar table in the database you already run, so there is no search service to add, feed or keep in step.

- **Native in [EasyAdmin](https://github.com/EasyCorp/EasyAdminBundle).** One line of configuration, `fuzzphony: { easyadmin: true }`, and one command: the search box of your admin lists forgives typing mistakes and puts the best row first. No index to define, and your controllers stay as they are ([how](https://github.com/er2es/fuzzphony/blob/main/docs/easyadmin.md)).
- **Consistent.** Same PostgreSQL as your data, no dual write. With `sync: trigger` a row and its index entry change in one transaction; with the queue, within one worker batch. A search runs inside your transaction.
- **Secure.** A tenant-scoped index refuses a search without a tenant, a field can be granted to a role, and a field a viewer may not see is not matched, ranked, highlighted, counted or suggested from. Tests prove a hidden field cannot change a restricted viewer's results.
- **Fast, and cheap to store.** A warm search takes a few milliseconds (a rare word) to about 10 to 90 ms (typos, accents, stemming) on 200 000
  products; the sidecar table of 500 000 products is 342 MB with every option on, about 700 bytes a row
  ([measured](docs/benchmarks.md), [disk cost per option](docs/benchmarks.md#what-each-option-costs-in-disk)).
- **Optional: record linkage (experimental).** "Is this record already in the register?" Lookup, batch deduplication, review queue, audit log and erasure tools, every verdict explained per field in bits. Opt-in: without a linkage profile nothing changes in your search. No backward-compatibility promise yet; shown on synthetic data and [public benchmark data](docs/linkage-accuracy.md), so measure it on yours ([below](#record-linkage-experimental), [recipe](docs/recipes/record-linkage.md)).

```php
$result = $fuzzphony->in(Product::class)
    ->query('wireles mouse -cable')          // typo, exclusion
    ->where('price', '<=', 20_000)
    ->where('in_stock', true)
    ->highlight('name')
    ->get();

foreach ($result as $hit) {
    echo $hit->id, ' ', $hit->score, ' ', $hit->highlights['name'];   // "<mark>Wireless</mark> mouse"
}
```

Status: stable (v1.2; record linkage is experimental). The public API follows [Semantic Versioning](https://semver.org/) ([what is covered](https://github.com/er2es/fuzzphony/blob/main/CONTRIBUTING.md#backward-compatibility));
changes are listed in the [CHANGELOG](https://github.com/er2es/fuzzphony/blob/main/CHANGELOG.md).

## Try the demo

A Symfony app on a seeded catalogue of 500 000 products (about a minute to index) with an ERP-like data set and a header search box over all indexes:*

```bash
git clone https://github.com/er2es/fuzzphony
cd fuzzphony/demo && docker compose up --build    # http://localhost:8000
```

If Docker stops with `additional privileges requested`, first set `BUILDX_BAKE_ENTITLEMENTS_FS=0` (`export` in bash, `$env:` in PowerShell; [why](https://github.com/er2es/fuzzphony/blob/main/demo/README.md#docker-build-privileges)).

\* The demo, the [documentation](https://github.com/er2es/fuzzphony/blob/main/docs/README.md), tests and benchmarks live in the Git repository only: `composer require fuzzphony/fuzzphony` installs just `src/`. See the [demo README](https://github.com/er2es/fuzzphony/blob/main/demo/README.md) (a local showcase, not a production template) and the [screenshots](https://github.com/er2es/fuzzphony/blob/main/docs/screenshots.md).

## Why

Behind most search boxes is a `LIKE '%…%'` that misses `hedphones`, `creme` and `drills`, reads the whole table and ranks nothing. The usual fix is a
search cluster: one more service to run, sync, back up and secure, and one more copy of your data. Fuzzphony searches inside PostgreSQL instead.

A good fit when:

- The database is not yours to change (legacy system, ERP, tables another team owns): no column is added; with `schema: fuzzphony` not even a table lands in your schema.
- You are replacing `LIKE` in admin panels, back offices, CRMs and support tools, or one more service is one too many.
- Data must stay under the same backups and roles, and search must be as fresh as the data (`trigger` mode).
- You run a shared-schema multi-tenant SaaS (the tenant filter is enforced on every search), or need a rate limit, index authorization, fields only some viewers may search, and a view of what people search for and do not find.
- A record has several values (addresses, phone numbers) to find by any value or rank by the best one.
- Your content is multilingual: stemming for 28 languages, accent folding (`kavefozo` finds `Kávéfőző`).

Measured up to 1,000,000 documents per index (typically milliseconds to about a hundred; the commonest words, many-word queries, typo searches on wide
indexes and viewers with granted fields take longer, see [benchmarks](docs/benchmarks.md) and [limitations](docs/limitations.md)); beyond a few million, measure first.
Throughput is that of your PostgreSQL and its connection pool. Not for analytics-style aggregations, semantic or vector search, or any database other than PostgreSQL.

| | `LIKE '%…%'` | Fuzzphony | External engine |
|---|---|---|---|
| Typos (`hedphones`) | ✘ | ✔ trigram fallback | ✔ |
| Accents (`creme` → `crème`) | ✘ | ✔ `unaccent` | ✔ |
| Stemming (`drills` → `drill`) | ✘ | ✔ PostgreSQL's 28 Snowball languages | ✔ |
| Relevance ranking + field weights | ✘ | ✔ explainable | ✔ |
| Extra service to run, sync and secure | – | none | yes |
| Transactional consistency with your data | ✔ | ✔ (trigger mode) | eventual |

## Requirements

- PHP 8.4+
- PostgreSQL 15+ with `pg_trgm` and `unaccent` (shipped with PostgreSQL; a superuser or the database owner enables them per database):
  ```sql
  CREATE EXTENSION IF NOT EXISTS pg_trgm;
  CREATE EXTENSION IF NOT EXISTS unaccent;
  ```
- Optional: Symfony 7.4+ and Doctrine (DBAL 4.2+, ORM 3.3+) for the bundle. CI tests every release the `^7.4 || ^8.1` constraint allows (7.4 LTS, 8.1 and 8.2) on PHP 8.4, 8.5 and 8.6, and the next minor as an early warning.

`bin/console fuzzphony:doctor` checks all of this and prints the fix for anything missing.

## Install

```bash
composer require fuzzphony/fuzzphony
```

For Symfony, add `Fuzzphony\Bundle\FuzzphonyBundle::class => ['all' => true]` to `config/bundles.php`. The bundle uses your Doctrine DBAL connection (`fuzzphony.connection`, default `default`).

Upgrading: `composer update`, then `bin/console fuzzphony:schema --apply`, `fuzzphony:reindex <index>` when the doctor asks, and `fuzzphony:doctor`
([UPGRADE.md](https://github.com/er2es/fuzzphony/blob/main/UPGRADE.md)).

## Quickstart (Symfony)

1. Mark an entity as searchable:

   ```php
   use Fuzzphony\Core\Attribute\{Searchable, SearchField, SearchFilter};

   #[ORM\Entity]
   #[Searchable(language: 'english')]
   class Product
   {
       #[ORM\Id, ORM\Column] public int $id;

       #[ORM\Column, SearchField('A', fuzzy: true)]  public string $name;
       #[ORM\Column, SearchField('C')]               public string $description;
       #[ORM\Column, SearchFilter]                   public int $price;       // type inferred
       #[ORM\Column, SearchFilter]                   public bool $inStock;    // filter "in_stock"
   }
   ```

   Or let the wizard write the definition for an existing table, joins included:
   `bin/console fuzzphony:wizard product --try`.

2. Create the index and fill it:

   ```bash
   bin/console fuzzphony:schema            # review the SQL first (nothing is executed)
   bin/console fuzzphony:schema --apply    # or: --dump-migration=migrations
   bin/console fuzzphony:reindex           # built next to the live index, swapped in; resumable
   bin/console fuzzphony:doctor            # verify everything, with fixes
   bin/console fuzzphony:search products 'wireles mouse' -w "price<=20000"
   ```

3. Inject `Fuzzphony\Core\Fuzzphony` and search as in the example at the top. `Fuzzphony\Bridge\Doctrine\EntityLoader` turns results into entities with one query, keeping the ranking order.

By default, triggers queue changed rows and `bin/console fuzzphony:worker` keeps the index current ([sync modes](https://github.com/er2es/fuzzphony/blob/main/docs/sync.md)). Without Symfony, use `IndexDefinition::builder()` and a `PdoConnection` ([plain PHP setup](https://github.com/er2es/fuzzphony/blob/main/docs/configuration.md#builder-plain-php)).

## Composite keys

A table identified by several columns needs no surrogate id: list the columns and a type for each. A hit's `id` is the text key (`"10|2"`), `idParts` the typed parts.

```yaml
fuzzphony:
    indexes:
        order_lines:
            source: { table: order_line, id: [order_id, line_no] }
            id_type: { order_id: int, line_no: int }
            fields: { description: A }
            watch:
                order_line:
                    ids: "SELECT :order_id, :line_no"
                    key: [order_id, line_no]
```

See [Tables with a composite key](https://github.com/er2es/fuzzphony/blob/main/docs/configuration.md#tables-with-a-composite-key) and
[the write cost](https://github.com/er2es/fuzzphony/blob/main/docs/sync.md#the-write-cost-of-a-composite-key).

## Record linkage (experimental)

"Is this record already in the register?" An opt-in part that scores whether two rows describe the same person or company from the fields you choose
(names with nicknames and married names, birth dates, places, tax numbers, company registers). It uses the same sidecar index, and every result explains itself field by field in bits.
You get a lookup, batch deduplication into clusters, a review queue with decisions and an audit log, weights trained on your data (and refitted from your decisions, with threshold advice),
erasure and retention tools, and `fuzzphony:linkage:evaluate` for precision and recall on your own labelled pairs. Hungarian and English name rules and identifier checksums are included. An opt-in place gazetteer (aliases, historical names, districts, a hierarchy; CSV you bring, small Hungarian and English samples included) improves place comparison ([how](docs/linkage.md#places-a-gazetteer-experimental-opt-in)).

**Experimental:** the linkage types, the `fuzzphony.linkage.*` configuration and the `fuzzphony:linkage:*` commands are public and documented,
but carry no backward-compatibility promise until a later release declares them stable. The numbers in the
[linkage tools README](https://github.com/er2es/fuzzphony/blob/main/tools/linkage/README.md) come from synthetic data with known ground truth; check quality on your own data.
Nothing is built unless you configure `linkage:`. Example: [find the duplicates in an ERP customer table](https://github.com/er2es/fuzzphony/blob/main/docs/recipes/record-linkage.md).

## Query syntax

End-user search text never throws: malformed input is repaired and reported in `$result->warnings`. Developer mistakes, such as an unknown filter, throw with a suggestion.

| Syntax | Meaning |
|---|---|
| `wireless mouse` | both words (AND is implicit; `AND` also works) |
| `"wireless mouse"` | exact phrase |
| `mouse OR trackpad`, `mouse \| trackpad` | either |
| `-cable`, `NOT cable`, `!cable` | exclude |
| `keyb*` | prefix |
| `brand:logitech`, `name:"mx master"` | only in that field, typos included (an unknown field searches every field, with a warning) |
| `(mouse OR trackpad) -cable` | grouping |

Typos are tolerated per word (one from 4 letters, two from 8). A multi-word query that finds nothing drops the words that match nothing and says so. Details: [Searching](https://github.com/er2es/fuzzphony/blob/main/docs/searching.md).

## Documentation

The [documentation index](https://github.com/er2es/fuzzphony/blob/main/docs/README.md) lists every page with a reading order:

- [Index definitions](https://github.com/er2es/fuzzphony/blob/main/docs/configuration.md) and [Searching](https://github.com/er2es/fuzzphony/blob/main/docs/searching.md) (builder, query syntax, typo tolerance, "did you mean", facets, federated search).
- [Migrating from `LIKE`](https://github.com/er2es/fuzzphony/blob/main/docs/migrating-from-like.md), the [EasyAdmin integration](https://github.com/er2es/fuzzphony/blob/main/docs/easyadmin.md), and recipes backed by tests: [admin panel](https://github.com/er2es/fuzzphony/blob/main/docs/recipes/admin-panel.md), [shop](https://github.com/er2es/fuzzphony/blob/main/docs/recipes/shop.md), [multi-tenant SaaS](https://github.com/er2es/fuzzphony/blob/main/docs/recipes/multi-tenant-saas.md), [record linkage](https://github.com/er2es/fuzzphony/blob/main/docs/recipes/record-linkage.md).
- [Ranking](https://github.com/er2es/fuzzphony/blob/main/docs/ranking.md), [languages](https://github.com/er2es/fuzzphony/blob/main/docs/languages.md), [sync](https://github.com/er2es/fuzzphony/blob/main/docs/sync.md), [multi-tenancy](https://github.com/er2es/fuzzphony/blob/main/docs/multi-tenancy.md).
- [Analytics](https://github.com/er2es/fuzzphony/blob/main/docs/analytics.md), [security](https://github.com/er2es/fuzzphony/blob/main/docs/security.md), [database roles](https://github.com/er2es/fuzzphony/blob/main/docs/roles.md).
- [Commands](https://github.com/er2es/fuzzphony/blob/main/docs/commands.md), [observability](https://github.com/er2es/fuzzphony/blob/main/docs/observability.md), [integrations](https://github.com/er2es/fuzzphony/blob/main/docs/integrations.md).
- [Benchmarks](https://github.com/er2es/fuzzphony/blob/main/docs/benchmarks.md), [limitations](https://github.com/er2es/fuzzphony/blob/main/docs/limitations.md), [architecture](https://github.com/er2es/fuzzphony/blob/main/docs/architecture.md), [ADRs](https://github.com/er2es/fuzzphony/tree/main/docs/adr), [roadmap](https://github.com/er2es/fuzzphony/blob/main/docs/roadmap.md).

## Security

- Search text is parsed by Fuzzphony and bound as a parameter; identifiers come only from validated definitions. Index definitions (`fromQuery()`, `watch()` SQL, names) are trusted developer input: never build them from user input.
- Highlights are HTML-escaped (only `<mark>` remains); `$result->warnings` and `$result->interpretedAs` are plain text that may quote the user: escape them.
- Query length, term count, nesting depth and candidate sets are capped. Also set a PostgreSQL `statement_timeout` for the application's role.
- Opt-in guards: rate limit, index authorization, field-level `granted` ([Security](https://github.com/er2es/fuzzphony/blob/main/docs/security.md); row-level authorization is out of scope).

Report vulnerabilities privately: see [SECURITY.md](https://github.com/er2es/fuzzphony/blob/main/SECURITY.md). Every release has a source tarball, `SHA256SUMS` and a signed build provenance attestation ([how to verify](https://github.com/er2es/fuzzphony/blob/main/SECURITY.md#verifying-a-release)).

## Known limitations and roadmap

Typo tolerance is trigram-based (it cannot tell a typo from a similar word), and a word with more matches than `limits.candidates` is ranked over its best matches with a lower-bound `total`. Record linkage is experimental, and text without spaces (Japanese, Chinese, Korean) has an opt-in, experimental analyzer (`analyzer: cjk`, bigram tokens, no word segmentation, measured on small corpora, not yet reviewed by native speakers: we are still working on it, see [Japanese: what to expect](https://github.com/er2es/fuzzphony/blob/main/docs/languages.md#japanese-what-to-expect-work-in-progress)). PostgreSQL only. See [limitations](https://github.com/er2es/fuzzphony/blob/main/docs/limitations.md) and the [roadmap](https://github.com/er2es/fuzzphony/blob/main/docs/roadmap.md).

## Contributing and license

Tests need PostgreSQL; `docker compose up -d` in the repository root starts one. `composer qa` runs php-cs-fixer, PHPStan (level max) and the unit tests. The suites cover 100% of the lines in `src/`; CI fails below 90%. See [CONTRIBUTING.md](https://github.com/er2es/fuzzphony/blob/main/CONTRIBUTING.md).

Licensed under the [MIT license](https://github.com/er2es/fuzzphony/blob/main/LICENSE).
