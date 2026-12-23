# EasyAdmin

The search box of your EasyAdmin lists, answered by Fuzzphony: it finds `Walter Hughes` when somebody types `huges`, puts the best row
first, and does not read the whole table for it. You switch it on with one line. Your CRUD controllers stay as they are, and there is no
index to define.

[Setup](#setup) · [What changes for the person searching](#what-changes-for-the-person-searching) · [Permissions](#permissions) · [New controllers](#new-controllers) · [Deployment](#deployment) · [Options](#options) · [What it does not do](#what-it-does-not-do) · [When something looks wrong](#when-something-looks-wrong)

## Setup

You need PostgreSQL 15 or later with `pg_trgm` and `unaccent`, Doctrine ORM, and EasyAdmin **4.29.18 or later, or 5.10.4 or later**
([why these versions](#permissions)).

```
composer require fuzzphony/fuzzphony
```

Symfony Flex registers the bundle. Without Flex, add it to `config/bundles.php`:

```php
return [
    // ...
    Fuzzphony\Bundle\FuzzphonyBundle::class => ['all' => true],
];
```

Switch it on:

```yaml
# config/packages/fuzzphony.yaml
fuzzphony:
    easyadmin: true
```

Create and fill the indexes:

```
bin/console fuzzphony:easyadmin --apply
```

That is all. `bin/console fuzzphony:easyadmin` without an option lists your controllers: which properties are searched, and whether the
index is ready. As a guide, the command takes about 20 seconds for a table of 200,000 customers.

To switch it off again, set `easyadmin: false`: the lists use EasyAdmin's own search at once.

## What changes for the person searching

- **What EasyAdmin finds is still found.** A row that contains the typed text, in the middle of a word too, is in the list. Accents,
  upper and lower case and signs make no difference: `lucia` finds `Lucía`, `foo bar` finds `foo-bar`.
- **A typing mistake is forgiven when nothing contains the text.** `huges` lists Walter Hughes. When a row does contain the text, only
  such rows are listed, so the results are not noisier than before.
- **The best row comes first.** An id typed as it is comes before everything else, a match in the name before one in a long text. A click
  on a column header sorts the list as always.
- **Filters, sorting, paging, the number of results, batch actions and the autocomplete of association fields work as before**: Fuzzphony
  changes one condition of EasyAdmin's query and nothing else.
- **A row that was just saved is found at once**, also when it was changed with plain SQL.

The search box takes plain text. Fuzzphony's [query syntax](searching.md) (`-word`, `field:word`, `OR`) has no meaning in it, and
EasyAdmin's own `"exact phrase"` works.

## Permissions

Fuzzphony searches exactly the properties EasyAdmin would search for the person who is logged in, and no others: it reads them from the
condition EasyAdmin has just written. A field with `setPermission()` that the person may not see is not searched for them, exactly or with
a typing mistake.

EasyAdmin itself leaves such fields out of its search since 4.29.18 and 5.10.4
([advisory](https://github.com/EasyCorp/EasyAdminBundle/security/advisories/GHSA-x7m7-8grf-r6m2)). With an older version
`fuzzphony:doctor` shows a warning.

Conditions of your own keep their effect: `setEntityPermission()`, a condition you add in `createIndexQueryBuilder()`, and Doctrine filters
(deleted rows, tenants). When a Doctrine filter is active on an associated entity, the text of that association is left to EasyAdmin's own
search, because the index knows it without the filter.

Properties that look like a secret (`password`, `token`, `apiKey`, `salt` and the like) are never copied into an index, even when a
controller names them.

The guards of Fuzzphony (`authorization`, `rate_limit`) do not apply here, because EasyAdmin has already decided who may open the list.
These searches are not written to the search log either.

## New controllers

A new CRUD controller needs no extra step. Until its index exists, EasyAdmin's own search answers, so nobody waits for an index and nothing
fails. `setup` decides when the index is made:

| `setup` | while developing (`APP_ENV=dev`) | on a server |
|---|---|---|
| `auto` (default) | after the first search in the list, once the page has been sent (tables up to 10,000 rows) | after `doctrine:migrations:migrate` |
| `migrations` | after `doctrine:migrations:migrate` | after `doctrine:migrations:migrate` |
| `manual` | only with `fuzzphony:easyadmin --apply` | only with `fuzzphony:easyadmin --apply` |

`doctrine:schema:create` and `doctrine:schema:update` count as migrations. The same happens when you change the search fields of a
controller: the index is brought up to date, and EasyAdmin's own search answers meanwhile. The index of a controller you delete is removed
by the next run.

## Deployment

With the default setting a deployment that runs your migrations needs nothing else:

```
bin/console doctrine:migrations:migrate --no-interaction
```

The migration command prints a line for each index it has made. It waits for them: count on about a minute for a million short rows. If
that is too long for your deployment, set `setup: manual` and run `fuzzphony:easyadmin --apply` when it suits you.

- **When a deployment has no migration**, run `bin/console fuzzphony:easyadmin --apply` once after it if a controller is new or its search
  fields have changed. It leaves alone what is ready, so it may be part of every deployment.
- **Run it from time to time anyway** (nightly is plenty). It also teaches the index the words of the rows added since, which the correction
  of typing mistakes uses. A word it has not learned yet is still found by its similarity, only less precisely.
- **No worker is needed.** A change is written to a small queue in the same transaction as the save; the next search works it off first.
  After an import of many thousand rows EasyAdmin's own search answers until the queue is empty. `bin/console fuzzphony:worker` empties it
  in the background.
- **Several database users** ([roles](roles.md)): the setup uses the `admin` connection and the queue the `worker` connection, when you have
  configured them.

## Options

```yaml
fuzzphony:
    easyadmin:
        language: simple     # word forms: english, hungarian, ... (simple: none)
        exclude:             # these entities keep EasyAdmin's own search
            - App\Entity\AuditLog
        setup: auto          # auto, migrations or manual
```

What is searched comes from your controllers. Every CRUD controller of an entity counts, with its `setSearchFields()`: `name`, a property of
an association (`customer.name`, `tags.label`), or one of an embedded object (`address.city`). Without `setSearchFields()` every text
property of the entity is searched, as in EasyAdmin.

- **Names** (short text columns) forgive typing mistakes.
- **Codes and numbers** (`sku`, `phone`, `reference`, `zip`, `iban`, ...) are found by any part of them but forgive no mistake: one digit
  off is another number.
- **Long texts** (`text` columns) are found by any part too, without typing mistakes.

## What it does not do

- **PostgreSQL only**, and only for entities on the database connection Fuzzphony uses.
- **Some lists keep EasyAdmin's own search**, and `fuzzphony:easyadmin` says why: an entity with a composite id, with JOINED inheritance,
  or without a text property, and a controller with `setSearchFields(null)`.
- **One and two letter words are not looked up in the index.** They are searched as before, at the speed of before.
- **A misspelt search lists 1,000 rows at most.** Rows that contain the typed text have no limit.
- **EasyAdmin 5: a menu item with `setDefaultSort()` orders the list by that column**, not by the best match. EasyAdmin puts the sorting in
  the link, so it looks like a click on the column header.
- **The highlighting in the list is EasyAdmin's**: it marks the typed words, so a row found through a typing mistake has none.
- Each index is a second copy of the searched texts, with the disk space that takes.

## When something looks wrong

| You see | Why, and what to do |
|---|---|
| Typing mistakes are not forgiven, everything else works | EasyAdmin's own search is answering. `bin/console fuzzphony:easyadmin` shows the state of each list; `--apply` repairs it. The log (channel `fuzzphony`) has a line with the reason for every such search. |
| The state says that the database knows only ASCII letters | The database was created with the `C` locale: see [production](production.md). EasyAdmin's own search goes on answering. |
| `doctrine:migrations:diff` wants to drop the index tables | Your connection has its own `schema_filter`: `fuzzphony:doctor` prints the one to use. |
| A list is ordered by a column instead of the best match | A click on a column or, in EasyAdmin 5, the menu item's `setDefaultSort()`. |
| A query you add in `createIndexQueryBuilder()` with `->select(...)` fails | Fuzzphony orders by a hidden select column: use `addSelect()`, or reset the order as well. |

To search the same entities on your public pages, define an index of your own: see [index definitions](configuration.md). The indexes of the
admin are separate from it, their names begin with `easyadmin_`.
