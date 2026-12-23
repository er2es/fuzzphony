# EasyAdmin

The search box of your EasyAdmin lists, answered by Fuzzphony: it finds `Walter Hughes` when somebody types `huges`, puts the best row
first, and does not read the whole table for it. You switch it on with one line. Your CRUD controllers stay as they are, and there is no
index to define.

[Setup](#setup) · [What changes for the person searching](#what-changes-for-the-person-searching) · [What is searched](#what-is-searched) · [Permissions](#permissions) · [New controllers](#new-controllers) · [An admin with large tables](#an-admin-with-large-tables) · [Deployment](#deployment) · [When a list has no index](#when-a-list-has-no-index) · [Options](#options) · [What it does not do](#what-it-does-not-do) · [When something looks wrong](#when-something-looks-wrong)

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
index is ready. As a guide, the command takes about 20 seconds for a table of 200,000 customers. The admin can be used while it runs: a list
without an index is searched by EasyAdmin itself.

To switch it off again, set `easyadmin: false`: the lists use EasyAdmin's own search at once. Then run `bin/console fuzzphony:easyadmin --apply`
once more: with the option off it removes the indexes and their triggers.

## What changes for the person searching

- **What EasyAdmin finds is still found.** A row that contains the typed text, in the middle of a word too, is in the list. Accents,
  upper and lower case and signs make no difference: `lucia` finds `Lucía`, `foo bar` finds `foo-bar`.
- **A typing mistake is forgiven when no row of the list contains the text.** `huges` lists Walter Hughes. When a row does contain the
  text, only such rows are listed, so the results are not noisier than before.
- **The best row comes first.** An id typed as it is comes before everything else, a match in the name before one in a long text. Rows that
  are equally good keep the default order of the list, and a click on a column header sorts it as always.
- **Filters, sorting, paging, the number of results, batch actions and the autocomplete of association fields work as before**: Fuzzphony
  changes one condition of EasyAdmin's query and nothing else.
- **A row that was just saved is found at once**, also when it was changed with plain SQL.

The search box takes plain text. Fuzzphony's [query syntax](searching.md) (`-word`, `field:word`, `OR`) has no meaning in it, and
EasyAdmin's own `"exact phrase"` works.

## What is searched

Your controllers decide, as in EasyAdmin: every CRUD controller of an entity counts, with its `setSearchFields()`. That can name a property
(`name`), one of an association (`customer.name`, `tags.label`), or one of an embedded object (`address.city`). Without `setSearchFields()`
every text property of the entity is searched. How a property is searched follows from its type and its name; there is nothing to set:

| Property | Found by |
|---|---|
| Short text, up to 255 characters: a name, a city, an e-mail address | any part of it, and with a typing mistake |
| A code or a number by its name: `sku`, `phone`, `reference`, `zip`, `iban`, ... | any part of it. No mistake is forgiven: one digit off is another number |
| Long text (`text` columns) | any part of it, without typing mistakes |
| Integers, decimals, uuids and ulids | the whole value, by EasyAdmin's own condition |
| What looks like a secret (see [permissions](#permissions)) | never copied into an index |

An index holds up to 32 properties; EasyAdmin's own condition searches the others. The filters of a list are EasyAdmin's, on every column,
and work together with the search. With a [`language`](#options), short texts are found by other forms of a word too, when no row contains the
word as it was typed.

## Permissions

Fuzzphony searches exactly the properties EasyAdmin would search for the person who is logged in, and no others: it reads them from the
condition EasyAdmin has just written. A field with `setPermission()` that the person may not see is not searched for them, exactly or with
a typing mistake.

EasyAdmin itself leaves such fields out of its search since 4.29.18 and 5.10.4
([advisory](https://github.com/EasyCorp/EasyAdminBundle/security/advisories/GHSA-x7m7-8grf-r6m2)). With an older version
`fuzzphony:doctor` shows a warning.

Conditions of your own keep their effect: a condition or a join you add in `createIndexQueryBuilder()`, and Doctrine filters (deleted rows,
tenants). The rows they hide have no say in the correction of typing mistakes either: whether a text exists is asked of the list as this
person sees it. (Only in lists of more than 10,000 rows can hidden rows influence something: which 1,000 rows count as the best.)

`setEntityPermission()` works as in EasyAdmin: it is checked row by row after the query, so a denied row is not shown, but it counts as a
row of the list. To keep rows out of the search altogether, use a condition in the query.

When a Doctrine filter is active on an associated entity, the text of that association is left to EasyAdmin's
own search, because the index knows it without the filter.

Properties that look like a secret (`password`, `token`, `apiKey`, `pin`, `credentials` and the like, also as a part of a path such as
`apiToken.value`) are never copied into an index, even when a controller names them. If you search such a property, EasyAdmin's own search
goes on doing it. A secret under another name is yours to leave out of `setSearchFields()`.

The guards of Fuzzphony (`authorization`, `rate_limit`) do not apply here, because EasyAdmin has already decided who may open the list.
These searches are not written to the search log either.

## New controllers

A new CRUD controller needs no extra step. Until its index exists, EasyAdmin's own search answers, so nobody waits for an index and nothing
fails. `setup` decides when the index is made:

| `setup` | while developing (`APP_ENV=dev`) | on a server |
|---|---|---|
| `auto` (default) | after the first search in the list, once the page has been sent (tables up to 10,000 rows), and after a migration | after `doctrine:migrations:migrate`, up to 100,000 rows; larger tables with the command |
| `migrations` | after a migration | after `doctrine:migrations:migrate`, however large the table |
| `manual` | only with `fuzzphony:easyadmin --apply` | only with `fuzzphony:easyadmin --apply` |

`doctrine:schema:create` and `doctrine:schema:update` count as migrations. The same happens when you change the search fields of a
controller: the index is brought up to date, and EasyAdmin's own search answers meanwhile. The index of a controller you delete is removed
by the next `--apply`. A migration only says that no list uses it any more.

## An admin with large tables

You can switch the search on in an application that has been in use for years, without a pause and without a slow deployment:

1. Set `easyadmin: true` and deploy. Every list goes on working with EasyAdmin's own search.
2. Run the command in the background, when it suits you:

```
nohup bin/console fuzzphony:easyadmin --apply > easyadmin-search.log &
```

It makes one index after the other, and each list changes to the new search as soon as its own index is ready. The log gets a line for
every index, and one every ten seconds while a large one is filled. Rows can be saved while it runs. If it is stopped, start it again: what
is ready is left alone.

## Deployment

With the default setting a deployment that runs your migrations needs nothing else for small tables:

```
bin/console doctrine:migrations:migrate --no-interaction
```

The migration command prints a line for each index it has made. It indexes 100,000 rows at most, which takes about ten seconds. For a list
that needs more it prints the command to run, and EasyAdmin's own search answers until then. With `setup: migrations` the migration waits for
all of them: count on about a minute for a million short rows.

- **When a deployment has no migration**, run `bin/console fuzzphony:easyadmin --apply` once after it if a controller is new or its search
  fields have changed. It leaves alone what is ready, so it may be part of every deployment.
- **Run it from time to time anyway** (nightly is plenty). It also teaches the index the words of the rows added since, which the correction
  of typing mistakes uses. A word it has not learned yet is found as it is written, and usually with
  a mistake too, when no word it knows is close.
- **No worker is needed.** A change is written to a small queue in the same transaction as the save; the next search works it off first.
  After an import of many thousand rows EasyAdmin's own search answers until the queue is empty. `bin/console fuzzphony:easyadmin --apply` empties
  it, and so does `bin/console fuzzphony:worker` in the background; `fuzzphony:easyadmin` shows how many changes are waiting.
- **Two applications with an admin on one database** need a schema each: set [`fuzzphony.schema`](configuration.md#fuzzphonys-schema) in one of them.
  In a shared schema, `--apply` of one would remove the indexes of the other, because no list of its own uses them.
- **Migrations run as another database user than the application** ([roles](roles.md)): saving goes on without a break, because the setup lets
  everyone who may write the table write the change log too. Reading the index is not granted by itself: until it is, EasyAdmin's own search
  answers, and `bin/console fuzzphony:doctor`, run as the application, names the missing rights and the commands that print them:
  `fuzzphony:schema --dump-grants`, once with `--role=search` and once with `--role=worker`, because the application also works off the waiting
  changes. `ALTER DEFAULT PRIVILEGES` for the tables of the migration user does it once for all later lists. With `fuzzphony.connections` configured, the setup
  uses the `admin` connection and the queue the `worker` connection.

## When a list has no index

The person searching never sees an error: EasyAdmin's own search answers, as it did before Fuzzphony. You can see it in four places:

| Where | What |
|---|---|
| Log, channel `fuzzphony` | a **warning** for every such search, with the entity and the reason. Symfony's default production logging (`action_level: error`) drops warnings: give the channel a handler of its own to keep them |
| `bin/console fuzzphony:easyadmin` | the state of every list |
| `bin/console fuzzphony:doctor` | a **warning** for the index, with the command that repairs it |
| [Metrics](observability.md) | the counter `fuzzphony.easyadmin.fallback`, with the labels `index` and `reason`, for an alert |

The doctor's exit code stays 0, because the admin works. If a deployment should stop when an index is missing, let it run
`bin/console fuzzphony:doctor --strict`: the exit code is then 1. Neither setting changes what the person searching sees.

The reasons: `not_applied` (the index is missing, or the search fields have changed), `not_filled`, `behind` (many changes are still waiting,
for example after an import), `denied` (the application's database user may not read the index: see [deployment](#deployment)), `locale` (see [below](#when-something-looks-wrong)), `unsupported` (the database is not PostgreSQL 15 or later),
and `error` (the exception is in the log line).

## Options

```yaml
fuzzphony:
    easyadmin:
        language: simple     # word forms: english, hungarian, ... (simple: none)
        exclude:             # these entities keep EasyAdmin's own search
            - App\Entity\AuditLog
        setup: auto          # auto, migrations or manual
```

## What it does not do

- **PostgreSQL 15 or later only**, and only for entities on the database connection Fuzzphony uses. On another database nothing breaks:
  EasyAdmin's own search answers, a migration goes through, and `fuzzphony:doctor` and `fuzzphony:easyadmin --apply` say what is missing.
- **Some lists keep EasyAdmin's own search**, and `fuzzphony:easyadmin` says why: an entity with a composite id, with JOINED inheritance,
  or without a text property, and a controller with `setSearchFields(null)`.
- **One and two letter words are not looked up in the index.** They are searched as before, and ranking the rows makes them somewhat slower.
- **Words of up to three letters and words with a digit are not corrected**: too many others are one letter or digit away.
- **A text of more than 32 words or 255 characters** is left to EasyAdmin's own search.
- **A word that is only similar lists 1,000 rows at most.** Rows with the typed text or its closest spelling have no limit. In a longer
  list the 1,000 best rows come first and the others follow in the order of the list.
- **EasyAdmin 5: a menu item with `setDefaultSort()` orders the list by that column**, not by the best match. EasyAdmin puts the sorting in
  the link, so it looks like a click on the column header.
- **Only words are highlighted.** EasyAdmin marks what was typed, and Fuzzphony the word it was corrected to (`sake` marks "Snake"), with a small script
  from `public/bundles/fuzzphony/`. Symfony puts it there with `assets:install`, which Composer runs in a Symfony application; without the file the
  list works as before, only without that mark.
- **An index takes disk space**, several times that of the table it searches: 205 MB for the name, e-mail address, phone number and notes of
  200,000 customers, whose table has 31 MB.

## When something looks wrong

| You see | Why, and what to do |
|---|---|
| Typing mistakes are not forgiven, everything else works | EasyAdmin's own search is answering. `bin/console fuzzphony:easyadmin` shows the state of each list; `--apply` repairs it. See [when a list has no index](#when-a-list-has-no-index). |
| The state says that this database user may not read the index | Migrations run as another database user: see [deployment](#deployment). |
| The state says that the database knows only ASCII letters | The database was created with the `C` locale: see [production](production.md). EasyAdmin's own search goes on answering. |
| `doctrine:migrations:diff` wants to drop the index tables | Your connection has its own `schema_filter`: `fuzzphony:doctor` prints the one to use. |
| A list is ordered by a column instead of the best match | A click on a column or, in EasyAdmin 5, the menu item's `setDefaultSort()`. |
| An export of your own fails that runs the query of `createIndexQueryBuilder()` with `->select(...)` | Fuzzphony orders by a hidden select column. In the list it puts the column back; in your own code use `addSelect()`, or `resetDQLPart('orderBy')` and an order of your own with `addSelect()`. |

To search the same entities on your public pages, define an index of your own: see [index definitions](configuration.md). The indexes of the
admin are separate from it, their names begin with `easyadmin_`.
