# Screenshots

What the [demo](../demo/README.md) looks like: a Symfony app on a seeded catalogue of 500 000 products, run with
`docker compose up --build` in the `demo` folder (if Docker asks for a build privilege: [build privileges](../demo/README.md#docker-build-privileges)). The top menu links are centred, the three buttons at the right of the bar
choose the colour scheme (System, Light, Dark; the pictures use the light scheme), and a footer with the Fuzzphony version and links ends every page.
Back to the [README](../README.md).

## Search

One search field over the whole catalogue. Results appear in place while you type, with category and availability facets at the side. The typo `hedphones` still finds headphones (typo tolerant; the last word is also read as a beginning), the highlight shows what matched, "Including results for headphones" says what the typo was
taken for, and the number at the top is the time PostgreSQL took. "How this was searched" shows how the text was understood.

![Search: the typo "hedphones" finds headphones, with "Including results for headphones", highlights, facets and the time taken](image/search-typo.png)

## Search: the zero-result rescue

`mpuse` (a letter replaced in the middle of `mouse`) is not found by typo tolerance, but the vocabulary has exactly one word one edit
away, so the search runs once more with it (also while typing: the page says "Searching for a correction..." until it has the answer). A bar above the
results says "Showing results for mouse", with a link that searches the typed text as it is (`exact=1`). See
[Zero-result rescue](searching.md#zero-result-rescue).

![Search: "mpuse" is answered with the results for mouse, under a bar with a link to search for mpuse instead](image/search-rescue.png)

## Synonyms, and the "Under the hood" menu

`tv` finds "Smart Television" and "TV Wall Bracket": the catalogue's synonyms are part
of the search (the expanded query, `((tv OR television OR telly) OR tv*)`, is under "How this was searched"). The open menu lists the pages that show
what goes on inside: the configuration wizard, the benchmark, the doctor report, observability, the synonym editor, the
[analytics](analytics.md) of what people searched for and the [security](security.md) example.

![Search: "tv" finds the television through synonyms; the Under the hood menu is open](image/search-synonyms-menu.png)

## Relevance

Why a search finds what was meant. Ready-made examples sit in three columns: how far a typo may stray by word length
(`mouse` is not `monitor`), which words mean the same, and what "did you mean" suggests. Below, the results of the
default rule (the similarity a word needs depends on its length) stand next to the flat 0.3 of earlier versions. A "Why" line under every row says which field matched and
how: the rows only the flat rule finds are `Tefal` products, found through the brand because `tefal` and `tv` share one trigram (similarity 0.33).

![Relevance: typo tolerance by word length, synonyms and "did you mean", with two rules side by side and a Why line under every row](image/relevance.png)

## Languages

One small catalogue in eight languages (the pictures show French). Each language has its own index, so each stems, folds accents and drops stop words by
its own rules: `chevaux` finds `cheval` (the French stemmer knows the -aux plural), `ecouteurs` without the accent finds
`Écouteurs`, and `à` is a stop word.

![Languages: the French catalogue with ready-made examples of plurals, accents and stop words](image/languages.png)

## Tune

Every weight and threshold of the ranking as a control. Move a slider and the results, the score of each hit (the bar shows
where the score comes from: full text, fuzzy, bonuses) and the SQL update at once. The info icon next to each label opens a
tooltip with what the setting does and an example from the catalogue.

The page starts with `projector`: twelve products that differ in title match, popularity, age, price and stock, so every slider visibly reorders or shrinks the list. The chips under the field add a typo and a common word.

![Tune: the ranking weights and thresholds as sliders next to the results with their score breakdown](image/tune.png)

## Config wizard

"Load the sample configuration" shows one complete definition of the catalogue (a joined source, weighted fields, filters, watches, profiles, thresholds) as YAML, builder and attributes, with a note on every part; Tune starts from its values.

![Config wizard: the sample configuration with a note per part and the YAML definition](image/wizard-sample.png)

## ERP

The ERP page searches an ERP-like data set with one box for people, companies and orders (rows from `with()`, the matched value from `explainMatches()`), a combined box (a multi-source index against a federated search) and a sync demonstration.

![ERP: people found by name and city, with the matched address named under each row](image/erp.png)

![ERP, people: "fő utca szeged" with the switches Rank by the best address and One address must match all words; each row names the address that matched](image/erp-best-address.png)

The People tab's two switches: rank by the best single address (`rank: best`) or by all addresses together, and with `manyMatch('single')` only the people whose one address holds every word.

![ERP, combined: the same query in the multi-source index and in a federated search, each hit with its index and kind](image/erp-combined.png)

Moving one address to another city: which indexes refreshed, after how many milliseconds, the search before and after, and the table's shared triggers.

![ERP sync: an address moved, the indexes that refreshed and the trigger count](image/erp-sync.png)

The wizard's second sample, for the ERP tables: a joined source, `many` and `code` fields, `returnable`, column-aware watches and a definition class.

![Config wizard: the ERP sample with a note per part](image/wizard-erp.png)

## The search box in the header

The button at the left of the bar (Ctrl+K, or `/` on a page without a search field) opens one box over the whole demo. `kovacs` is searched in every index at once (a [federated search](searching.md#federated-search) with weights and a floor of three hits per index): the people, companies and orders with a Kovács in them, each group with its hit count and an "All N in ..." link to that index's page. Arrow keys move through the rows, Enter opens one, Escape closes; the footer says whose intranet notes were searched and how long the search took.

![The search box in the header: "kovacs" found in people, companies and orders, grouped by index with hit counts](image/magic-search.png)

## Linkage (experimental)

The Linkage menu opens [record linkage](recipes/record-linkage.md) on synthetic people and companies with known duplicates. The
"nickname" example looks up a person taken from the register: every candidate has its probability, the verdict (match, review),
and one row per compared field with the level it reached (`exact`, `nickname`, `missing`) and its evidence in bits.
The line "True duplicates found: 2 of 2" compares the result with the generator's ground truth.

![Linkage lookup: the nickname example, candidates with a probability, verdict and the evidence in bits per field](image/linkage-lookup.png)

The review queue lists the pairs the trained weights are least sure about, most uncertain first, with the two
records side by side and the evidence per field (the public demo is read-only, so the decision buttons are off).

![Linkage review queue: pairs with their per-field evidence, most uncertain first](image/linkage-review.png)

The linkage security page shows two companies sharing one tenant-scoped linkage index: a lookup never returns the other
company's rows, and a field the viewer may not see does not change the answer.

![Linkage security: Ada's lookup in a tenant-scoped index, with the setup table of the two companies](image/linkage-security.png)

The Processing page shows how the linkage data was processed: rows per profile, training time and
weights version, the dedupe run per phase with the workers used, candidate pairs, vetoes, review pairs and clusters, and the
numbers measured at one million rows.

![Linkage processing: training, the dedupe run per phase, pairs, clusters and the sample of a 200,000-row register](image/linkage-processing.png)
