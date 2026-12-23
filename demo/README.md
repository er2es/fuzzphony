# Fuzzphony demo

The demo lives in the Git repository only: `composer require fuzzphony/fuzzphony` installs just the library (`src/`); clone the repository to run it.

> **A local showcase, not a production template.** It shows the SQL and query plans of every
> search on purpose, and it ships throwaway secrets. Run it on your own machine; do not expose it
> to the internet as is.

[Screenshots](../docs/screenshots.md) of the search, relevance, languages and tuning pages show what the demo looks like.

Clone the whole repository: the image is built from the repository root, because the demo uses the
library's source in `../src` directly (not a Packagist release).

```bash
cd demo
./up.sh                                        # recommended: the progress page is live even during the image build, http://localhost:8000
docker compose up --build                      # the same stack without the early page (seeds 500 000 products by default)
DEMO_ROWS=1000000 docker compose up --build    # the full 1M-product catalogue (a few minutes to seed and index)
```

**Follow the progress.** `up.sh` prints `Follow the progress at http://localhost:8000` first (your `DEMO_PORT` / `DEMO_BIND`), starts a throwaway
stand-in web server (the pinned nginx image of the Dockerfile, read-only, no volumes, named `<project>-standin`) with the progress page, builds
the images and downloads the base images (`docker compose pull`), removes the stand-in and runs `docker compose up -d`; a failed build shows as a failed step with the command to rerun, and the stand-in
is removed on any exit or Ctrl-C. Between the two web servers there is a switch-over of a couple of seconds, the page keeps polling. The page, its script and style carry a strict CSP (own files only, no inline code), from the stand-in and from `web` alike; `docker/test-sanitise.sh` checks that no secret reaches the status file. Plain
`docker compose up --build` still works, but the page then exists only once the `web` container is up (right after the build; the URL is not
reachable during the build itself), and `init` prints the same `Follow the progress at ...` box as its first log line.

The page (sober light/dark design, plain JS and CSS, nothing external; a link shows the raw JSON, click a step for details) polls
`/init-status.json`: `init` writes `status.json` (phase list with state and seconds, the last 15 log lines with URL credentials, passwords and
control characters removed) atomically into the named volume `initstatus`, which `web` mounts read-only and serves as that one file (`no-store`).
There is no time estimate (they are unreliable): the page shows the step number, the time of each step and the total elapsed time. On a failure the page turns red and shows
`docker compose logs init`; when `/healthz` answers it opens the demo.

If Docker stops with `additional privileges requested`, set `BUILDX_BAKE_ENTITLEMENTS_FS=0` first, see [Docker build privileges](#docker-build-privileges).

### The large profile: 1 000 000 products

For a big machine (Docker needs **8 GB of memory or more**; the default stack is sized for about 2 GB) there is an opt-in
profile, [`docker-compose.large.yml`](docker-compose.large.yml): 1 000 000 products, PostgreSQL with a 2 GB cache, more
php-fpm workers. Every `docker compose` command of that session needs both files; the one-time steps first:

1. **Give Docker 8 GB** (Docker Desktop on Windows defaults to half the machine's RAM, often just 2 GB). Create
   `%USERPROFILE%\.wslconfig` with
   ```
   [wsl2]
   memory=8GB
   ```
   then `wsl --shutdown` and restart Docker Desktop. Check: `docker info --format "{{.MemTotal}}"` shows about 8 000 000 000.
   (Docker Desktop's Settings > Resources does the same on macOS and where WSL is not used.)
2. **Start it from the `demo` folder** (the first line removes the old data: the seed only runs on an empty volume):

   ```
   # Windows cmd
   docker compose down -v
   set DEMO_ROWS=1000000
   set BUILDX_BAKE_ENTITLEMENTS_FS=0
   docker compose -f docker-compose.yml -f docker-compose.large.yml up --build
   ```
   ```
   # PowerShell
   docker compose down -v
   $env:DEMO_ROWS = "1000000"; $env:BUILDX_BAKE_ENTITLEMENTS_FS = "0"
   docker compose -f docker-compose.yml -f docker-compose.large.yml up --build
   ```
   ```
   # Linux / macOS / Git Bash
   docker compose down -v
   export BUILDX_BAKE_ENTITLEMENTS_FS=0   # only if Docker asks for a build privilege
   DEMO_ROWS=1000000 docker compose -f docker-compose.yml -f docker-compose.large.yml up --build
   ```
   (`BUILDX_BAKE_ENTITLEMENTS_FS=0`: see [Docker build privileges](#docker-build-privileges).)
3. **Wait for the index**: seeding and indexing 1 000 000 rows takes several minutes (about one minute at the default
   500 000). Follow it with `docker compose -f docker-compose.yml -f docker-compose.large.yml logs -f init`;
   http://localhost:8000 answers once `[init] done` appears.

At this size a search for `tv` is a good test of typo tolerance: it finds 3 products, which is below the fallback limit, so the typo-tolerant
branch runs for `tv` and for its synonyms `television` and `telly`.

To go back to the default stack: `docker compose -f docker-compose.yml -f docker-compose.large.yml down -v`, then the plain
`docker compose up --build` above. To avoid typing both files every time, set `COMPOSE_FILE` once per terminal
(`set COMPOSE_FILE=docker-compose.yml;docker-compose.large.yml` on Windows, `export COMPOSE_FILE=docker-compose.yml:docker-compose.large.yml` elsewhere).

### Docker build privileges

A recent Docker Compose may stop with `additional privileges requested: pass "--allow=fs.read=..." to grant requested
privileges`: it is Docker's build sandbox (bake), because the compose file is in `demo/` but the build context is the
repository root. `docker compose` has no `--allow` flag; switch the check off for the terminal session, then run the same command:

```
set BUILDX_BAKE_ENTITLEMENTS_FS=0                # Windows cmd
$env:BUILDX_BAKE_ENTITLEMENTS_FS = "0"           # PowerShell
export BUILDX_BAKE_ENTITLEMENTS_FS=0             # bash
docker compose up --build
```

`COMPOSE_BAKE=false` (set the same way) builds without bake and works too.

The first start builds the image, seeds the catalogue (`../benchmarks/seed.sql`: products x brands x
categories), creates the index and reindexes it; later starts skip all of that. Everything is plain
Symfony: Twig + Stimulus via AssetMapper (no Node build), Live Components, DBAL.

Navigation is Hotwire Turbo Drive (`symfony/ux-turbo`, no Node build): every link and form is a fetch whose answer is swapped into the
page, so a filter, a page of results, a tab, an example chip or a form that comes back to the page does not reload the document. A
visit to the same page is a *refresh*: Turbo morphs the new page into the old one and keeps the scroll position and the focus
(`turbo-refresh-method=morph`, `turbo-refresh-scroll=preserve` in `base.html.twig`; `assets/app.js` makes a same-path link or GET form a
`replace` visit after pushing a copy of the history entry, so Back still steps through the filters; a POST that redirects back to its
page says `data-turbo-action="replace"`). Without JavaScript the links and forms are plain requests. A form answers with a redirect
(post / redirect / get, 303), which is all Turbo renders. Full loads on purpose: the file downloads (`data-turbo="false"`), external
links, and the "demo is starting" stand-in (`turbo-visit-control=reload`). `demo/tools/turbo-scroll.mjs` measures scrollY and the page
title's position before and after each kind of same-page visit.

| Page | What it shows |
|---|---|
| **Search** (`/`) | One search field over the catalogue: results while you type, a typo or a half-typed word found, a calm bar when a typo is rescued (*Showing results for mouse* for `mpuse`), and a **Speed** view next to a plain `ILIKE`. |
| **Relevance** (`/relevance`) | Why a search finds what was meant: typo tolerance by word length, synonyms, "did you mean". |
| **Languages** (`/languages`) | One small catalogue in eight languages, with the stem PostgreSQL made of every word and ILIKE's count next to Fuzzphony's; Japanese, Chinese and Korean use the experimental `analyzer: cjk` and show the two-character tokens instead of stems, with examples that are **not matched** on purpose and a "what the cjk analyzer does not do" block: no word segmentation, no meaning match, a Korean particle is not stripped (`src/Service/Examples.php` `CJK_LIMITS`; every one is measured to find nothing by `tests/Integration/Cjk/CjkDemoLimitsTest.php`). |
| **ERP** (`/erp`) | The ERP data set: a search box each for people, companies and orders, a combined box (multi-source index against federated search) and a live sync demonstration ([below](#the-erp-page)). |
| **Tune** (`/tune`) | Every ranking weight and threshold as a control, with a score breakdown per hit and the SQL. An info icon next to each label opens a tooltip: what the setting does, an example and the configuration key with a link to its documentation; a "reset" link appears next to a control that is off its starting value and puts it back. It starts with `projector`, twelve products (added by `sql/demo_additions.sql`) that differ in title match, popularity, age, price and stock, so every ranking slider visibly reorders or shrinks the list; the chips under the field add `hedphones` (the typo settings) and `mouse` (the candidate limit shows in the total). |
| **Linkage** (menu: the last dropdown, `/linkage?view=lookup\|clusters\|review\|quality\|privacy`, `/linkage/processing`, `/linkage/live`, `/linkage/places`, experimental, opt-in) | Record linkage: is this person or company already in the register? A probe form per profile (Person: name, birth date, birth place, mother's name, tax id; the name is also checked against the candidates' birth names, so there is no birth name field; Company: name, tax number, registration number, city) and example chips in Hungarian and English, each filled from a real corrupted row of the seeded data (typo, married name, nickname, day/month swapped, missing accents, other legal form, tax number typo, a probe that matches nobody, and the hard cases: second marriage, mother married form, place alias, twins, namesakes, company renamed). The result lists the candidates with the probability, a similarity badge in six colour bands (the evidence of the fields present on both sides as a share of the probe's own, with "k/n fields"; the list is ordered by bits), a match / review / non-match badge and one bar per field (comparator, level, weight in bits: green for, red against, grey when missing), the timing split into blocking SQL and scoring, and a **Demo only, the generator's truth** badge on a candidate of the same real entity (the demo reads the generator's `entity_id`, which no index holds, for the badge only) with "true duplicates found k of n". Tabs: **SQL / EXPLAIN** (the blocking statement and its plan; ANALYZE when `DEMO_ALLOW_ANALYZE` is on: the default on a loopback stack), **Trained weights** (m, u and weight per comparator level, lambda, version, training time), **Clusters** (the last batch dedupe run: seconds per phase, pairs scored, guard cuts; pairwise and B-cubed precision / recall against `entity_id`; the cluster-size histogram next to the truth; a paged cluster list with the chips largest, guard cut, wrong merge and split entity, each expandable into its members and the cluster's **golden record**: the best value per field with the source row, the rule and the number of candidates, and a CSV / JSONL export of one cluster or of all of them, streamed by `LinkQuery::goldenExport()`; with `DEMO_ALLOW_DECIDE` on, a manual override has a Clear override button), **Review** (20 open pairs of `reviewQueue()` with the per-field bars, `rule:<name>` lines and the similarity badge; a **Bulk decisions** panel at the top (dry run, apply, undo of the last run; `LinkQuery::decideWhere()`) and same / different buttons only when `DEMO_ALLOW_DECIDE` is on: the default on a loopback stack; an **Active learning** panel: the pairs most worth a label (`LinkQuery::nextLabels()`, with the same buttons), the label counts, the read-only threshold advice of `fuzzphony:linkage:advise` with the Wilson 95 % interval and a refit dry run, nothing stored or activated), **Quality** (`LinkQuery::evaluate()` on 2000 same and 2000 different pairs built from the truth: the threshold sweep and the best-F1 row) and **Privacy** (subject report, dry run, the real erasure only when `DEMO_ALLOW_FORGET` is on: the default on a loopback stack, the audit log with its hash-chain check, the status strip and what is processed). The profiles use the scoring rules and the three blocking passes of the hard-case bench. Every Linkage view states that all records are generated; the Quality tab says first that its sample is balanced. The lookups run as system (the data is synthetic and public), through the restricted `fuzzphony_app` role. The state is in the address: `/linkage?p=company&c=en-typo&name=...`; only values that differ from the default are written. |
| **Under the hood** (`/under-the-hood/...`) | The **Config wizard**, **Benchmark**, **Doctor**, **Observability**, the **Synonyms** editor, **Analytics** (what was searched, and who searched what) and **Security** (below). The **Security** entry (`/linkage/security`) is the Security page's story for linkage: two companies share a tenant-scoped linkage index (`lk_tenant_people`, profile `tenant_person`, seeded from a fifth of the people by `sql/lk_tenant.sql`); with the five viewers it shows that lookups, review queue, clusters and subject reports stay inside the viewer's company, that a granted field takes no part in a score, and that `explain()` is refused on a tenant-scoped index. The **Processing** entry (`/linkage/processing`) shows how the data was processed: rows per profile, training time and weights version, the dedupe run per phase (keys, pairs, score, cluster, swap seconds from the run ledger), the workers used, candidate pairs, pairs stored, vetoes, review pairs, clusters with their size histogram, one sample cluster and review pair, and the numbers measured at 1 million rows (linked to the benchmarks); init records the wall times and workers in `public.demo_lk_processing`. With `DEMO_LINKAGE=0` the dropdown and these pages are gone. |

The mechanics sit next to the code: the search page's two steps and its logging in
[`SearchController`](src/Controller/SearchController.php), the live results in
[`live_search_controller.js`](assets/controllers/live_search_controller.js), the dropdown in
[`suggest_controller.js`](assets/controllers/suggest_controller.js), the Analytics page in
[`AnalyticsController`](src/Controller/AnalyticsController.php) (privacy: [`docs/analytics.md`](../docs/analytics.md)).
Searches are logged when you mean them: a page load, Enter, an example chip, a link, or typing that has stood for 1.5 seconds; the live search
while you type is not. A rescued typo is logged as typed, with the hits of the rescued search
([`docs/limitations.md`](../docs/limitations.md#a-rescued-search-is-not-a-zero-result-search-in-the-log)).

**The Security page** is the worked example of [`docs/security.md`](../docs/security.md) on a small intranet index of 24 notes of two
companies ([`sql/demo_note.sql`](sql/demo_note.sql)). Choose who is searching (Ada, Hana (HR), Bob, Eve (a guest), or nobody; no passwords, kept in the
session; a first visit is Ada) and search the same words: the company is the tenant, `ROLE_USER` may search at all, the `confidential` field
needs `ROLE_HR`, and a viewer may search eight times in 10 seconds (the ninth shows a countdown). The refusals are answers of the page, not
error pages. The guards come from `fuzzphony.actor`, `fuzzphony.authorization` and `fuzzphony.rate_limit` in
[`config/packages/fuzzphony.yaml`](config/packages/fuzzphony.yaml); this page's search names no actor, so it is made as the signed-in viewer; every other page of the demo
says `->asSystem()` (the catalogue is public data). "Compare the calls" runs the same words as `asActor(Ada)`, `asActor(anonymous)` and `asSystem()` next to it. The viewers are shared by everyone who
uses the demo, so the eight searches are too (`?reset=1` forgets them: demo only).

The search boxes of the catalogue, the Languages, Relevance, Synonyms and Observability pages have the dropdown while you type
(completions of the word, `/suggest`); the Security page's box has none, because `/suggest` refuses the actor-guarded intranet index.

### The interface

The design follows Apple's Human Interface Guidelines as habits, not a look: one action per screen, one accent colour that only means
"you can act on this", content before chrome, 44 px touch targets, text contrast of at least 4.5:1, light and dark (the system setting, or the toolbar switch, kept per visitor in `localStorage`), motion that stops under `prefers-reduced-motion`. It is native CSS, the system font stack and one inline SVG
sprite ([`templates/_sprite.html.twig`](templates/_sprite.html.twig)); nothing is downloaded for it.

- **Design tokens and the style guide.** Colour, spacing (`--space-*`), type sizes (`--text-*`), borders, radii and the focus ring are custom properties in the `tokens` layer of [`assets/styles/app.css`](assets/styles/app.css), light and dark; every component takes its values from them. `/styleguide` (in the Under the hood menu, not in the main navigation) draws the tokens, headers, buttons, tables, forms, callouts, badges, empty states and skeleton in both schemes side by side.
- **Preferences.** `prefers-reduced-motion` switches every transition, animation and the page cross-fade off; `forced-colors: active` (Windows High Contrast) keeps borders, the focus ring and the current page visible without colour; printing hides the navigation, menus and forms and keeps the results readable (links print their address).
- **States.** One component ([`templates/_state.html.twig`](templates/_state.html.twig)) is the empty result, the missing row, the error page (403, 404, 429, 500: one template) and the 429 fragment: what happened, what it means, the next step. Analytics, Relevance and the register-wide Linkage views draw a skeleton first and load the slow part through a lazy Turbo Frame; without JavaScript a link with `?inline=1` renders it in one go.
- [`tools/contrast.mjs`](tools/contrast.mjs) opens every page in the light and the dark scheme and fails on any WCAG AA colour-contrast violation (`BASE=http://127.0.0.1:8000 PW_CHANNEL=msedge node contrast.mjs`).

- **Footer.** It shows the Fuzzphony version and links to the documentation, GitHub, the changelog and the licence. The version is read at run time
  ([`src/Service/Version.php`](src/Service/Version.php)): Composer's pretty version when it is a release, otherwise (the demo installs the library from a
  path repository, which Composer reports as `dev-main`) the newest `## [x.y.z]` heading of `CHANGELOG.md`.
- **Emptying a search box** removes `q` from the address on every page that has one, so a reload or a shared link shows the empty page. On the Languages
  page switching the language empties the box and shows that language's examples.
- **One address, one vocabulary.** The page state is in the address and only what differs from the default is written: the text is `q` on every page (Tune's old
  `query` is redirected), a category is `category` (`cat` still read) and the stock filter `stock=in` or `stock=out` on Search and Tune, and Tune puts every slider, the
  fuzzy mode, the exact counts and the Results / SQL view in the address (`/tune?q=mouse&boost=0.03&stock=in`), so a reload or a shared link reproduces the page. The
  filters in force are removable tokens with a "Clear all" (from two) on Search, Tune and ERP; the facet, token and example links of ERP are built from the whole state of
  the page, so a click never drops a filter, with or without JavaScript. A facet, chip, token, example or "Clear all" is a history entry (Back and Forward restore the
  page, [`history_controller.js`](assets/controllers/history_controller.js)); typing only rewrites the address. The Security page keeps `as` in its links: the viewer is
  remembered in the session, so the address says who is searching.
- **Why a row was found.** On the Relevance page every row has a "Why" line: which field matched and how (the word or its stem, a synonym, or typo
  tolerance with the word pair and its trigram similarity, from `Catalog::closestWords()`).
- **Config wizard picker.** It offers the sample sources only: `demo_*`, `fuzzphony_*` and the linkage lookup tables (`lk_corruption_rates`, `lk_place_alias`) are left out (a `?table=` link to one still works). The Linkage menu is tagged experimental; every control behind a `DEMO_ALLOW_*` switch is replaced, when the switch is off, by one line of the same wording (one shared partial, `templates/_switch_off.html.twig`): what is off, the switch to set to `1`, and that the switch defaults to on for a loopback bind and off for a public bind. The golden-record export links, the review buttons, the bulk panel, the erase button, the live form, EXPLAIN ANALYZE, exact counts and the deep doctor all use it.
- **Config wizard sample.** `/under-the-hood/wizard?sample=1` shows one complete definition of the catalogue as YAML, builder and attributes; Tune starts
  from it with `/tune?start=sample`. The data lives in `src/Service/SampleConfig.php`.
- **Info tooltips on Tune** come from [`SettingHelp`](src/Service/SettingHelp.php) (the configuration key and its documentation link too); the starting value each "reset" writes back is [`TuneDefaults`](src/Service/TuneDefaults.php), which the Playground's props start from; **loading** looks the same everywhere (a top bar, a dimmed page, a
  spinner, a status pill; `aria-busy` is the one signal).

[`tools/shots.mjs`](tools/shots.mjs) takes a screenshot of every page at phone, tablet and laptop size, light and dark, and runs axe-core (WCAG 2.2 AA)
and a horizontal-overflow check on each (Playwright from its official Docker image; nothing is added to the project). [`tools/flows.mjs`](tools/flows.mjs)
checks what a screenshot cannot show, in a real browser: the live results, the rescue, the suggestion panel, the colour scheme switch, the search log, the
Security page and the phone layout. See the comment at the top of each file. Both need Playwright 1.55.0 (pinned in the Docker command at the top of `shots.mjs`; for a local browser use `npm i --no-save playwright@1.55.0 @axe-core/playwright` in `demo/tools` and `PW_CHANNEL=msedge`).

The index itself is in [`config/packages/fuzzphony.yaml`](config/packages/fuzzphony.yaml): it was
generated by the wizard and then tuned by hand; its `popular` ranking profile is a starting point in Tune.
The Languages page searches a separate, hand-written catalogue ([`sql/lang_product.sql`](sql/lang_product.sql),
31 products per language, seeded by `init` when the table is missing) through five indexes `lang_en` … `lang_hu`
in the same file, each with its own `language:` (stemming, stop words) and accent folding.

**Japanese, Chinese and Korean** (the experimental `analyzer: cjk`, [docs](../docs/languages.md#japanese-chinese-and-korean-experimental-analyzer-cjk)):
[`sql/lang_cjk.sql`](sql/lang_cjk.sql) adds about 65 products per language (hand-written product names and one-sentence descriptions, 195 rows in all; written
by an assistant, not a native speaker, so corrections are welcome) and a synonym list each. `init` seeds them by their own rows (an older volume gets them on the next
`up`, no `down -v`) and reindexes only `lang_ja`, `lang_zh`, `lang_ko`. Their indexes use `language: simple` and `analyzer: cjk` on `name`, `category` and
`description` (typo tolerance on `name`). On the Languages page: examples per language (an unspaced word, a word inside a run, hiragana for katakana, half-width
and full-width forms, Latin mixed with CJK, a synonym, a typo), the analysis panel shows the folded word and its two-character tokens, the header's search box and
the dropdown (completions and products) search them, and the Synonyms page edits their lists. Korean keeps its spaces, so `무선마우스` is found only by typo
tolerance and `마우스를` (with a particle) the same way. Simplified and traditional Chinese are not folded (`滑鼠` is a synonym of `鼠标`). The Config wizard
has a third sample (*Load the Japanese (cjk) sample*), and the **Doctor** and **Observability** pages have an index switch (the catalogue and the three CJK
indexes): the Doctor of a CJK index adds the checks *CJK fold function* and *CJK fold (PHP)*, which reports whether `ext-intl` is loaded (the demo image installs it,
so the search words are folded exactly as the stored text). Linkage has no CJK data in the demo, so `fold: cjk` is not shown there; linkage stays opt-in.

Try the sync: change a brand name in psql (`docker compose exec db psql -U fuzzphony -c "UPDATE bench_brand SET name = 'Zebra' WHERE id = 1"`)
and search for `zebra` a second later: the statement-level trigger logged the brand, the `worker` service
queued every product of that brand and refreshed them (`docker compose logs worker`).

Try a zero-downtime rebuild: `DEMO_REINDEX=always docker compose run --rm init` rebuilds every
index next to the live one while the site keeps answering from the old index, and swaps each one in
when it is complete (`init` connects as the owner role, which may build next to the live index).
The `worker` connects as `fuzzphony_app`, which has no DDL rights: a rebuild job that a `TRUNCATE`
queues runs in place there.

### The search box in the header

Every page has a search button in the header (Ctrl/Cmd+K anywhere, `/` on a page that has no search field of its own; where there is one, `/` still focuses it). It opens a modal dialog that searches **every index of the demo at once**: people, companies, orders, the catalogue, the intranet notes and the products of the page's language (the Languages page's `lang`; English elsewhere, not all five), but not `site`, which repeats people, companies and orders. The search is `Fuzzphony::federated()` with a weight and an `atLeast` floor of three for every index ([`MagicController`](src/Controller/MagicController.php)); the hits are grouped by index with the index's hit count and an "All N in ..." link to that index's own page with the text. A row is built from `Hit::$data` (`returnable` fields: no lookup in the database), shows a badge only where the `kind` differs from the index, and links to the ERP detail page, or to the index's page with its title. As you type it asks after 150 ms of quiet and cancels the request it replaces; the endpoint (`GET /magic`) is limited to 60 searches in 10 seconds for each client address.

The intranet group follows the viewer of the Security page (`/under-the-hood/security`): it is searched in the viewer's company and the fields the guards allow (`confidential` for HR only) and left out for a viewer without `ROLE_USER` or nobody; the box says whose notes it searched. The ERP page's Combined tab stays the comparison of one multi-source index with a federated search. Keyboard: arrows, Home, End and Enter move through the rows and the "All" links, Escape closes; on a phone it is a full-screen sheet. [`tools/flows.mjs`](tools/flows.mjs) and [`tools/shots.mjs`](tools/shots.mjs) check it (the dialog is in the screenshot sweep at every width and scheme).

### Page tools, languages and fault tolerance (1.2.2)

- **The address is the view.** Every filter, facet and tab of Search (`q`, `category`, `stock`, `view`), the Linkage tabs (`view`, `p`, `c`, the bulk-decision filters `ba`, `bmin`, `bmax`, `bn`, `br`), Places (`locale`, `q`, `page`, `edit`) and Analytics (`index`, `who`, `status`) is in the URL, so Back, reload and a pasted link give the same page. The footer has **Copy link** (the Clipboard API, a selected hidden field as the fallback) and **Views**: named addresses saved in this browser only (`localStorage` key `fuzzphony-views`; list, rename, delete; path and query of this origin; no server state, no cookie).
- **Keyboard help.** `?` (or the footer button) opens a native `<dialog>` (focus trap, Escape and focus return are the browser's) listing every shortcut: `/`, Ctrl/Cmd+K, `?`, the arrows, Home/End, Enter, Esc, Tab. The list is [`templates/_shortcuts.html.twig`](templates/_shortcuts.html.twig); keep it in step with the scripts.
- **Optimistic edits with undo.** On Places (add, edit, delete a row) and Synonyms (save the list) the page changes at once and a toast says "Saved, Undo" for 8 seconds; Undo is one more POST to the same endpoint (a delete is undone by adding the row back, at the end of the file; an add by deleting it; an edit by saving the old values with the new `expect`). The CSRF token and the stale-form `expect` travel exactly as in the plain form, which still works without JavaScript (POST, 303, flash). With `Accept: application/json` the same endpoints answer `{ok, message, line}` or `{ok: false, error}` (403, 422, 429) instead of a redirect; on a failure the change is taken back and the reason is shown. "Put the shipped sample back" stays a plain form.
- **Fault tolerance** ([`assets/resilience.js`](assets/resilience.js)). A GET that fails on the network or answers 502/503/504 is repeated **once** after 400 ms (nothing else is repeated by itself: no loop). A Turbo visit or lazy frame that still fails shows a banner with a **Retry** button instead of Turbo's fallback to the browser's error page; a form the server answers with 429 or 5xx, or that cannot be sent, shows the banner and keeps what was typed (Retry submits it again). The live search, the suggestions and the header search keep their own messages.
- **Languages: English and Hungarian.** Symfony translator, catalogues in [`translations/`](translations) (`messages.en.yaml`, `messages.hu.yaml`; a test keeps the two key sets and the placeholders equal). Menus, the search page and its filters and states, the footer, the header search box, the error pages, the shortcuts dialog, the toasts and the banner are translated; the long explanations of the pages under *Under the hood*, Linkage and the other pages stay English, and a Hungarian page says so once at the top. Chosen without a cookie or a session, which suits Turbo and caches: `?hl=hu` wins (not `lang`, which the Languages page uses for the language of the products) (the footer links work without JavaScript), else the saved choice (below), else **English: the browser's Accept-Language is deliberately ignored**, Hungarian only when the visitor picks it; the footer switch stores the choice in `localStorage` (`fuzzphony-lang`), `assets/resilience.js` sends it as an `X-Fuzzphony-Lang` header with every request of the page (Turbo, live fragments), a small head script applies it to a first full load, and every answer says `Vary: X-Fuzzphony-Lang`. `<html lang>` follows the language; the search field keeps its own `lang` for the Japanese, Chinese and Korean index (the IME). The search itself does not change with the interface language.

## The ERP data set

Next to the product catalogue the demo database holds an ERP-like data set of plain tables ([`sql/erp.sql`](sql/erp.sql): deterministic, generated
in SQL, Hungarian names, companies with legal forms, cities and streets, order numbers like `ORD-2026-000123`; seeded once by `init`, like the catalogue,
and left alone while `erp_customer` exists). `DEMO_ERP=0` creates the tables empty for a fast stack. It adds about 35 seconds to the first start
on the default 500 000 products (about 4 s to seed, the rest to build its five indexes).

| Table | Rows | What |
|---|---|---|
| `erp_customer` | 100 000 | 80 000 persons (`name`, `birth_name`, `email`) and 20 000 companies (`name` with `Kft.`/`Zrt.`/`Bt.`, `tax_no` such as `12345678-2-41`) |
| `erp_contact` | 60 000 | three contact persons (name, role, phone, email) for every company |
| `erp_address` | 150 000 | one or two per customer (billing, shipping): zip, city, street, and `line`, the three as one text (a generated column; `init` adds it to an older volume) |
| `erp_order` | 60 000 | `number`, `status`, `total`, `ordered_at` |
| `erp_order_line` | 130 000 | one to three lines per order, `product_id` points at `bench_product` |

Five indexes read them (`sync: queue` except `people_whole`, drained by the worker; every table a query reads is watched, so `fuzzphony:doctor --fail-on=warning` is clean):

| Index | Shows |
|---|---|
| `people` | a [definition class](../docs/configuration.md#definition-classes) ([`src/Search/PeopleAdminIndex.php`](src/Search/PeopleAdminIndex.php)): persons by `name`, `birth_name` and e-mail, with the `address` of every `erp_address` row (the generated `line`, one value each) as a [many field](../docs/configuration.md#several-values-per-document-many) declared **`rank: best`** (`kovacs budapest`, `fő utca szeged`); `city` as a many filter and facet; a `created_at` filter; `returnable` name, e-mail, tax number |
| `people_whole` | the same definition with the default ranking of the address (`rank: whole`, [`src/Search/PeopleWholeIndex.php`](src/Search/PeopleWholeIndex.php)), `sync: manual`: a snapshot filled by the first start, there only so the People tab can compare the two rankings (it is not kept in sync, and the sync demonstration does not touch it) |
| `companies` | companies with the legal form inside the name, `tax_no` and `phone` as [codes](../docs/searching.md#codes-and-numbers) (`12345678-2-41`), the contact persons as a many field; one hand-written watch on `erp_contact` |
| `orders` | orders with a join to the customer: `number` as a code (`ORD-2025-000123`), the customer name fuzzy, `status`, `total` and `ordered_at` filters, recency by the order date |
| `site` | ONE [multi-source index](../docs/configuration.md#several-sources-in-one-index) over the same tables with three sources (`person`, `company`, `order`), shared fields `title` and `text`, no entity: a hit says its `kind`, and `returnable` is per source (`Kovács János` returns all three kinds) |

The tables overlap on purpose: `erp_customer` is read by `people`, `companies`, `orders` and `site`, `erp_address` by `people` and `site`; a changed address refreshes only
its customer in `people` and in `site`. The application role gets `SELECT` on the tables (needed for `->with()`); search them with
`bin/console fuzzphony:search people "kovacs budapest"`.

### The ERP page

`/erp` (the menu entry **ERP**) shows the indexes at work. It has five sections, one request each:

- **People, Companies, Orders:** three separate admin-style search boxes, each against its own index with its own filters and facets (people: the city facet of the
  `many` field, a created-in filter and two switches, see below; companies: the contact persons as a field, `contact:simon`; orders: the status facet and a total range). The rows are drawn from
  `with()` (`Hit::$data`: the page loads nothing from the database), the line under a row from `explainMatches()` (*found in the address: Budapest*, *found in the tax number:
  12345678-2-41 (exact code)*), the link from `Hit::kind` and `Hit::id` to `/erp/{kind}/{id}`, a small read-only detail page (plain SQL).
- **The two switches of People** (both use the real engine, nothing is simulated): **Rank by the best address** (on by default) searches `people`, whose address field is
  `rank: best`; off, it searches `people_whole`, the same data with the default ranking. **One address must match all words** adds `->manyMatch('single')` (it needs the best-address
  ranking and takes it along). The chip `fő utca szeged` shows the difference: about 490 people have the three words, 294 of them in one address and 196 with `Fő utca` in one address
  and `Szeged` in the other (two addresses); the switch keeps the 294, the ranking puts a single address with every word before words spread over two. The line under a row names the
  address (the one the ranking chose is *the best address* when the person has several that match), from `explainMatches()` and `ScoreBreakdown::$bestValues`.
  **The city facet is coupled to the address** (`same_row_as: address` on the `city` filter of `people`, [`PeopleAdminIndex`](src/Search/PeopleAdminIndex.php); the `people_whole` twin keeps the plain filter): in the strict mode a chosen city is the city of the address that holds the words, and the facet counts are exact. `fő utca szeged` in the default mode lists Szeged 490 and the 196 people whose `Fő utca` is in another city (for example Gábor Orosz: Fő utca 85 in Győr, a Szeged address on another street); with the switch the facet is Szeged 294 and the row's *Why* line names the one address. In the default mode the filter holds for any address, so the row keeps the line *city filter Szeged: ...*. A stack created before this change needs `DEMO_REINDEX=always docker compose run --rm init` once (`schema --apply` adds the column, the reindex fills it).
- **Combined:** one box (a chip row "All · people · companies · orders" limits the `site` panel with `->kinds(...)`) and the same query in the multi-source index `site` and in a federated search over `people`, `companies` and `orders` (weights 1.0 / 1.2 / 0.8,
  floors 2 / 2 / 1), side by side or one at a time; every hit shows its `index` and its `kind`. The difference is the table of
  [Federated search or a multi-source index?](../docs/searching.md#federated-search).
- **Sync:** the demonstration of a table's triggers. Move the address of one customer (`erp_address` #1) to Sopron, Győr or Zalaegerszeg, or undo it. The panel then reads, with
  polling and a clear *still syncing* state when the worker is slow, which indexes refreshed the customer and after how many milliseconds (`people` and `site` do, `orders` and
  `companies` do not: they do not read addresses), the search before and after, and the triggers of the table (*one trigger set for 2 indexes*, from `pg_trigger` and
  `fuzzphony_watches`).

The sync demonstration is the only write of the demo's ERP data. `docker/init.sh` grants the application role `UPDATE (city) ON erp_address` and nothing more on the ERP tables; the
endpoint (`POST /erp/sync`) needs a CSRF token, is rate limited (five moves a minute for each client address, `framework.rate_limiter.fuzzphony_erp_sync`), and accepts only a key
of a fixed list of cities (no free text) for that one row. The Config wizard has a second sample for these tables, `/under-the-hood/wizard?sample=erp` (*Load the ERP sample*): a
joined source, `many` and `code` fields, `returnable` and column-aware watches, exported as YAML, builder and a definition class (`src/Service/ErpSampleConfig.php`).

## The stack

### PHP 8.6 and Symfony 8.2 (1.2.5)

The demo runs on PHP 8.6 and Symfony 8.2 (the library itself still supports PHP 8.4 to 8.6 and Symfony 7.4, 8.1, 8.2: nothing under `src/` is 8.2-only). What the demo uses of the new releases:

- **Relative listener ordering** (`#[AsEventListener(before: ..., after: ...)]`) instead of numeric priorities: the request id and timer listener runs before the locale listener, the public rate limit after the router (it needs the matched route). `bin/console debug:event-dispatcher kernel.request` shows the resulting order.
- **AssetMapper subresource integrity** (`framework.asset_mapper.importmap_integrity_algorithms: [sha384]`): every module of the importmap carries a hash, the browser refuses a changed file.
- **JSON Schema for the configuration**: in the dev environment Symfony 8.2 writes `config/schema.json` next to `config/reference.php` on every container build (`APP_ENV=dev bin/console cache:clear`); point the editor's YAML schema setting at it for autocompletion of `framework:`, `fuzzphony:` and the other trees. The file is generated, so it is not committed.
- **PHP 8.6 `clamp()`** for the page numbers of the Places and Linkage pages.
- Not used, on purpose: `#[RateLimit]` (the 429 answers are custom fragments and one limiter is counted only on a cache miss), targeted `Cache-Control` / `Cache-Status` (every page carries a per-request CSP nonce and a language, so nothing is publicly cacheable), HTTP Recorder (no outgoing HTTP).
- The official PHP 8.6 `fpm` image is a **ZTS** build without `mbstring` (the `nts` images have no php-fpm); the Dockerfile adds `mbstring` (`docker-php-ext-install`).

### Services

| Service | Image | Role |
|---|---|---|
| `web` | nginx (unprivileged) | serves the compiled, fingerprinted assets (gzip, 1-year `immutable` cache), proxies everything else to `php` (a 502/503/504 shows a self-refreshing "demo is starting" page, `docker/nginx/starting.html`, so `web` need not wait for `php`); security headers, timeouts, `/healthz` |
| `php` | php-fpm 8.6 (Alpine, the official ZTS build; `mbstring` is added by the Dockerfile, the 8.6 image no longer has it), with `ext-intl` | the Symfony app, `APP_ENV=prod`; dynamic pool of up to 16 children, opcache without timestamp checks + preload |
| `worker` | same image | `fuzzphony:worker`, drains the sync queue; recycled hourly, stops on SIGTERM after the current batch |
| `init` | same image | one-shot bootstrap: wait for the database, seed only if `bench_product` / `lang_product` / `demo_synonym_entry` / `demo_note` are missing, `fuzzphony:schema --apply` (creates the `fuzzphony` schema: every index table, the sync queue and the version table live there, the catalogue stays in `public`), reindex each index only if it is empty, build the vocabulary of an index that has none yet, `fuzzphony:doctor`. `php` and `worker` start only after it succeeded |
| `db` | postgres 18 | named volume `pgdata`, tuned for the demo (see `command:`, incl. `jit=off`), healthcheck; PHP-FPM keeps persistent connections. See [production runtime checklist](../docs/production.md) |

The image is built once from the repository root (`demo/Dockerfile`, multi-stage): dependencies
(`composer install --no-dev --classmap-authoritative`), compiled AssetMapper assets and the warmed Symfony cache are
baked in, nothing is installed at start, and there is no composer or dev tooling in the runtime image. All
containers run as non-root with a read-only root filesystem (tmpfs for `/tmp`), `no-new-privileges`, all capabilities
dropped (PostgreSQL keeps the five it needs to start), memory limits, rotated logs (3 x 10 MB) and
`restart: unless-stopped`. Two networks: `frontend` (web, php) and `backend` (php, worker, init, db). The database
port is published on `127.0.0.1` only.

## How the indexes run

Everything below comes from [`config/packages/fuzzphony.yaml`](config/packages/fuzzphony.yaml); settings not
listed there use the library's defaults, shown here with "default".

| Setting | Demo value | |
|---|---|---|
| Indexes | `catalog` (500 000 products), `lang_en`, `lang_de`, `lang_fr`, `lang_es`, `lang_hu` (31 products each), `lang_ja`, `lang_zh`, `lang_ko` (65 products each, `analyzer: cjk`), `intranet` (24 notes, tenant `company_id`, the Security page), and the ERP indexes `people`, `companies`, `orders`, `site` (below) | |
| Schema | `fuzzphony` | every index table, the sync queue, the version table, the functions and the text search configurations; the demo data stays in `public`; sidecar layout 2, applied (and upgraded from an older layout) by `fuzzphony:schema --apply` |
| Extension schema | `public` (default) | where `pg_trgm` and `unaccent` live |
| Sync mode | `queue` (default) | one shared trigger per watched table logs the changed keys, the `worker` service turns them into the changed ids and refreshes them; a `TRUNCATE` of `bench_brand` or `bench_category` becomes one `'*'` full-rebuild job instead of every product id, which the worker runs before the queued ids |
| Trigger level | `statement` (default) | one trigger call per statement, with transition tables; `TRUNCATE` is followed too |
| Watched tables | `catalog`: `bench_product`, `bench_brand`, `bench_category`; `lang_*`: `lang_product` | a brand or category change queues every product that uses it |
| Worker | `fuzzphony:worker --time-limit=3600`, batch of 500 ids, 1 s sleep when idle (defaults) | recycled hourly by Docker's restart policy; stops after the current batch on SIGTERM |
| Security (the Security page) | `actor: { tenant: company, user: userIdentifier }`, `authorization: { enabled: true }`, `rate_limit: { limiter: fuzzphony_search, per: user }`; `framework.rate_limiter.fuzzphony_search`: fixed window, 5 in 10 seconds | applies to searches made with `asActor()`, which only the Security page makes; the limiter and the session live in `/tmp` (the container's file system is read-only) |
| Search log | `search_log: { enabled: true, retention_days: 30, redact: [email], ip: masked }` | every search the visitor means is recorded after the response (1.5 seconds without typing, Enter, a chip, a link; the live search and the dropdown are `unlogged()`); the masked client address needs the `actor_ip` column (`fuzzphony:schema --apply`, which the init runs); anyone can plant text that other visitors see on the Analytics page, since only e-mail addresses are redacted; `fuzzphony:search-log:purge` deletes rows older than 30 days (nothing runs it in this stack: add it to a cron if the demo stays up for long) |
| Synonyms (`demo_synonym_entry`, `demo_synonym_version`) | one list per index (`catalog` and the eight languages, [`sql/demo_synonym.sql`](sql/demo_synonym.sql) and [`sql/lang_cjk.sql`](sql/demo_synonym.sql)): `mouse, mice`, `drill => screwdriver`, `tv, television, telly` and their counterparts in each language | expanded on the query, so no reindex; edited on the Synonyms page, shown on the Relevance page |
| Vocabulary | every index (all have a typo-tolerant field) | the table "did you mean" reads (`fuzzphony.fuzzphony_<index>__vocab`): filled by every full reindex, and by `init` for an index that already existed; the application role may rebuild it (`SELECT, INSERT, DELETE`) |
| Fields (`catalog`) | `name` A fuzzy, `brand` B fuzzy, `category` C, `description` D | A–D are the full-text weights; fuzzy fields get typo tolerance; each field also has its own `t_<field>` tsvector column (and `z_<field>` normalised text for the fuzzy ones), so a scoped query like `brand:sony` matches that field only |
| Filters (`catalog`) | `price`, `in_stock`, `brand_id`, `category_id`, `published_at` | |
| Ranking (`catalog`) | boost by `popularity`, recency by `published_at`; profile `popular` (boost 0.03, recency 0.3, 60-day half-life) | |
| Thresholds (`catalog`) | `relevance.min_score` 0.01; otherwise defaults: `typo.mode` fallback, `typo.fallback_below` 5, `typo.similarity` by word length (see [Typo tolerance](../docs/searching.md#typo-tolerance); the Playground applies its slider only when "by word length" is unchecked), `typo.min_length` 3, `limits.candidates` 2000, `limits.max_query_length` 256, `limits.max_terms` 16, `rescue.drop_unmatched` on | typo tolerance kicks in when fewer than 5 documents match exactly |
| Thresholds (`lang_*`) | `typo.fallback_below` 1 | typo tolerance only when nothing matches exactly, so the stemming examples stay clean |
| Language | `catalog`: English; `lang_*`: its own language, accent folding on (default); `lang_ja`, `lang_zh`, `lang_ko`: `simple` with `analyzer: cjk` | text search configuration `fuzzphony.fuzzphony_<language>`; the CJK indexes use the `fuzzphony_cjk_*` SQL functions |
| Reindex at start | `init` reindexes an index only when it is empty (`DEMO_REINDEX=auto`), 20 000 ids per batch | `always` / `never` change that, see Settings; a full reindex builds next to the live index and swaps it in, so the site keeps answering from the old one meanwhile (`init` owns the schema, so it can always do this; the `worker`'s rebuild of a `TRUNCATE` job falls back to rebuilding in place, since `fuzzphony_app` has no DDL rights) |
| Database roles | `init` runs as the owner `fuzzphony`; `php` and `worker` run as `fuzzphony_app` | `fuzzphony_app`: no DDL, read-only on the demo data, read/write on the `fuzzphony` schema's tables, `statement_timeout` 5 s |

The **Doctor** and **Observability** pages take `?index=` (`catalog`, `lang_ja`, `lang_zh`, `lang_ko`): the chips at the top switch it.

The **Observability** page runs any query you type (or one of the same examples as the Search page) and shows
what Fuzzphony reported for it: `took_ms`, whether the typo-tolerance fallback ran, the sync queue depth and the
log line the logging metrics collector writes (this demo has neither `promphp/prometheus_client_php` nor `apcu`, so it
runs the logging collector; the bundle falls back to it on its own). It also lists every metric Fuzzphony can
report. See [docs/observability.md](../docs/observability.md) for the collectors, the Symfony wiring and a
`/metrics` endpoint recipe, and [docs/grafana/](../docs/grafana/) for a sample Grafana dashboard.

## Security defaults

The stack is published on `127.0.0.1` only. `DEMO_BIND=0.0.0.0` (web) and `DEMO_DB_BIND=0.0.0.0`
(database) expose it; `init` then refuses to start while `DEMO_APP_SECRET` / `DEMO_DB_PASSWORD`
are the documented defaults (generate values with `openssl rand -hex 32`). php-fpm and the worker
connect as `fuzzphony_app` (not a superuser, no DDL, read-only on the catalogue, read/write on the
`fuzzphony` schema's tables, `statement_timeout = 5s`); `init` uses the
owner role without a timeout, so seeding and reindexing are unaffected. The seven switches (and `DEMO_ALLOW_LIVE` and `DEMO_ALLOW_PLACES`, below)
`DEMO_ALLOW_ANALYZE`, `DEMO_ALLOW_DEEP_DOCTOR`, `DEMO_ALLOW_EXACT`, `DEMO_ALLOW_DECIDE`,
`DEMO_ALLOW_FORGET`, `DEMO_ALLOW_EXPORT` and `DEMO_ALLOW_ANALYTICS` follow one rule: unset, empty or `auto` means **on when the web port is published on
loopback only** (`DEMO_BIND` 127.x, `localhost`, `::1`: the demo shows everything) and **off on any other
`DEMO_BIND`** (`0.0.0.0` counts as public); an explicit `1` or `0` always wins. A public stack must therefore
set `DEMO_BIND` (and a real `DEMO_APP_SECRET`) and keeps the writes off unless you force them. **Warning:
`DEMO_ALLOW_DECIDE` (the Review buttons) writes decisions and `DEMO_ALLOW_FORGET` ("Erase for real") erases
data; never turn them on for a stack strangers can reach** (`docker compose down -v` resets the data).


### Rate limits, secrets and the Content-Security-Policy

**Rate limits.** The eight limiters of `config/packages/framework.yaml` read their limit and window from `DEMO_RATE_<NAME>_LIMIT` and `DEMO_RATE_<NAME>_INTERVAL` (names and defaults in the table above; `docker.env` or the environment; compose passes them to `php`, `worker` and `init`). The defaults are the values of 1.2.1; set a limit high to relax it, never to `0`.

**Secrets.** No secret is in the code or the image: `APP_SECRET` (`DEMO_APP_SECRET`), the database password and the linkage pepper (`DEMO_LINKAGE_PEPPER`, empty = the app secret) come from the environment at run time (compose passes them from `docker.env`; for a real deployment use Docker or Compose secrets, an env file outside the repository, or your orchestrator's secret store). The image build uses a throwaway `build-only` value that is not persisted. Containers: `php`, `worker` and `init` run as the unprivileged user `app` (uid 10001), `web` as nginx-unprivileged (uid 101); every service has `read_only: true`, `tmpfs` for `/tmp` (sessions, limiter and synonym cache), `cap_drop: [ALL]` and `no-new-privileges`.

**Content-Security-Policy (1.2.2).** `default-src 'self'; script-src 'self' 'nonce-<random>' data:; style-src 'self' 'nonce-<random>'; img-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'`: **no `'unsafe-inline'`**. The header is set by PHP ([`ContentSecurityPolicy`](src/EventListener/ContentSecurityPolicy.php)) because the nonce is new for every request; the nonce is on the importmap and the theme script, and in the `csp-nonce` meta tag Turbo reads for the scripts and styles it adds. Bar widths and tile hues are data attributes applied by the `bar` Stimulus controller (no `style=""` attribute). `data:` stays in `script-src` only for AssetMapper's importmap (each imported stylesheet is a generated `data:` no-op module) and in `img-src` for the inline favicon.

## Observability (1.2.2)

Everything here is off or harmless by default; nothing needs a library change.

- **Request id and Server-Timing.** Every answer carries `X-Request-Id` and `Server-Timing: db;dur=..., php;dur=..., total;dur=...` (database time is measured by a DBAL middleware, `src/Observability/Db/TimingMiddleware.php`, which never keeps a statement's text). An incoming `X-Request-Id` is kept only if it is 8 to 64 characters of `A-Za-z0-9._-`; anything else is replaced by a random id. The "took N ms" figure of the search and the playground shows the server's own split (database, PHP, request id) as its hover text, so nothing changes in the layout.
- **Log.** One JSON line per request on stderr (`docker compose logs php`): `ts`, `request_id`, `method`, `route` (the route name, not the path), `status`, `duration_ms`, `db_ms`, `db_queries` (plus `trace_id` while tracing). No query text, address, cookie or parameter is in it; nginx's access line carries the same id as `rid=`. `DEMO_REQUEST_LOG=0` silences it. (A plain JSON line, not Monolog: the demo has no Monolog and this is one `json_encode`.)
- **`/healthz` and `/readyz`.** `/healthz` is answered by nginx and PHP-FPM's ping without PHP code or a database (the compose healthchecks use it). `/readyz` returns `{"status":"ready","checks":{"database":"ok","index":"ok","schema":"ok"}}` (HTTP 200) or `"not ready"` with a short reason (HTTP 503): the database answers, the `catalog` index has a version record, and the schema layout equals the library's. Neither is rate limited, logged or counted.
- **`/metrics`** (Prometheus text format): `fuzzphony_demo_http_requests_total{route,code}`, `fuzzphony_demo_http_request_duration_seconds` (histogram, same labels), `fuzzphony_demo_searches_total`, `fuzzphony_demo_db_up`. `DEMO_METRICS` follows the `DEMO_ALLOW_*` rule: on with a loopback `DEMO_BIND`, **off (404) on a public bind** unless `DEMO_METRICS=1`. Access: with `DEMO_METRICS_TOKEN` set, only `Authorization: Bearer <token>` (from anywhere); without a token, only a loopback, private-network or other reserved client address (a public address gets 403). The counters live in one small file in the container's `/tmp`, so they restart with the container (a counter reset to Prometheus). Labels are the route name and the status class only. Scrape config: `static_configs: [{targets: ["127.0.0.1:8000"]}]` plus `authorization: {credentials: <token>}` when a token is set.
- **Tracing (OpenTelemetry), opt-in.** Set `OTEL_EXPORTER_OTLP_ENDPOINT` (for example `http://jaeger:4318`; `OTEL_SERVICE_NAME`, `OTEL_SDK_DISABLED=true` are honoured). The demo then continues an incoming W3C `traceparent` (or starts a trace), sends a server span per request with one child span per database call (`db.system` only, no statement) and answers with `traceparent`. The export is one OTLP/HTTP JSON POST with a 1 s timeout after the response is sent; a failure is ignored. `open-telemetry/sdk` is not used: its exporter pulls a PSR-18 client and several packages into the image for one POST per request, so `src/Observability/Tracer.php` (`@internal`, about 100 lines) does the propagation and the export itself. With the variable unset it costs one `getenv()` and loads nothing. `docker compose --profile observability up -d` adds a Jaeger all-in-one (UI on `127.0.0.1:16686`, `DEMO_JAEGER_PORT`); start the stack with `OTEL_EXPORTER_OTLP_ENDPOINT=http://jaeger:4318`.
- **Live changes in push mode.** `DEMO_LIVE_PUSH=1` makes `/linkage/live` receive the worker's progress over Server-Sent Events (Turbo Streams) instead of polling every 0.7 s; the page says which mode is on. A stream lives at most 55 s (below FPM's 60 s terminate timeout) and ends as soon as the change is handled; the browser reopens an unfinished stream by itself, and the final event's `id: done` makes the next reconnect answer 204 so it stops. At most `DEMO_LIVE_PUSH_MAX` (8) streams run at once (a file-lock gate that a crashed process cannot leak); the others get `retry: 5000` without holding a PHP-FPM child. nginx serves `/linkage/live/stream` unbuffered and uncompressed. Mercure is not needed for this.

## Quality tools (1.2.2)

All of them run against a RUNNING stack and live in `demo/tools` (nothing is part of the demo image). Use a throwaway stack of your own (`COMPOSE_PROJECT_NAME=fzq DEMO_PORT=8015 DEMO_DB_PORT=5447 DEMO_ROWS=20000 DEMO_LINKAGE_ROWS=10000 DEMO_METRICS=1 docker compose up -d --build`, remove it with `down -v`). The Playwright tools run in the official image, so fonts and the browser are the same everywhere; replace `host.docker.internal:8015` with your address (on Linux add `--add-host=host.docker.internal:host-gateway`).

| Tool | What it checks | Run |
|---|---|---|
| `contract.mjs` | status, content type and shape of `/healthz`, `/readyz`, `/metrics` (Prometheus text), `/suggest`, the Places/Synonyms JSON refusals, the 429 fragments, and the security headers (CSP without `unsafe-inline`, `X-Request-Id`, `Server-Timing`) | `BASE=http://localhost:8015 node demo/tools/contract.mjs` (Node 20+, no dependencies; it sends a burst to reach the 429s) |
| `axe.mjs` | one axe sweep, WCAG 2.1 A and AA, over every page in `pages.mjs` (menu pages, Under the hood, Linkage, styleguide, the 404 states, the open shortcuts dialog and the open menu), `en` and `hu`, light and dark; exit 1 on any violation | `docker run --rm -v "$PWD/demo/tools:/work" -v "$PWD/build/quality:/out" -e BASE=http://host.docker.internal:8015 mcr.microsoft.com/playwright:v1.55.0-noble sh -c "cd /work && npm i --no-save --no-audit --no-fund playwright@1.55.0 @axe-core/playwright >/dev/null 2>&1 && node axe.mjs"` (`WIDTHS=1280,375` adds a phone, `ONLY=home,tune` limits the pages) |
| `visual.mjs` | screenshots of eight main pages (the first 1000 px of each) (light and dark, 1280 and 375 px, `en` plus `hu` on three pages) against `demo/tools/baseline/*.png`, dynamic parts masked; 0.2 % of the pixels may differ | the `docker run` of axe with `npm i ... playwright@1.55.0 pixelmatch@5.3.0 pngjs@7.0.0` and `node visual.mjs`; add `--update` to rewrite the baselines (only in this image, then commit them); baselines are of the 20 000-row stack (`DEMO_ROWS=20000 DEMO_LINKAGE_ROWS=10000`); a failing page leaves `*.actual.png` and `*.diff.png` in the output folder |
| `k6/smoke.js` | five requests a second for 30 s over search, suggest, a facet and relevance; p95 under 500 ms (the 20 000-row stack), errors under 1 %, 429 counted apart (`rate_limited`) | `docker run --rm -i -v "$PWD/demo/tools/k6:/k6" -e BASE=http://host.docker.internal:8015 grafana/k6:1.4.2 run /k6/smoke.js` |

The workflow `.github/workflows/demo-quality.yml` (manual and weekly, NOT part of `ci-ok`, not run on pull requests) starts a 20 000-row stack, runs the contract test, the axe sweep and the k6 smoke, and uploads the results as an artifact.

## Settings

Every setting has a default; override with environment variables or a file:
`cp .env.example docker.env`, edit, then `docker compose --env-file docker.env up --build`
(`docker.env` is git-ignored; `demo/.env` belongs to Symfony and is not used by the containers).

Several stacks side by side (a second checkout, a test run): `docker compose -p other up -d --build` with its own `DEMO_PORT` / `DEMO_DB_PORT`. The project name is also the image name (`<project>/php:local`, `<project>/web:local`) and the volume prefix, so stacks never share an image or a database; without `-p` the project is `fuzzphony-demo`. `docker compose -p other down -v` removes that stack and its volume.

**Public-bind protection (1.2.1).** The routes that search as the system have a per-address rate limiter (`framework.rate_limiter`): `/`, `/suggest` and `/relevance` take 100 requests in 10 seconds (`fuzzphony_public`), `/speed/ilike` and every row of the Benchmark page (a cold plus five warm runs of two searches) together 20 measurements a minute (`fuzzphony_heavy`; a repeat of `/speed/ilike` inside its 30-second cache is free), the synonym editor 12 saves a minute (`fuzzphony_synonyms`). A refusal is a `429` with `Retry-After`; on the Speed view it is a short sentence instead of the bars. The database container and the `fuzzphony_app` role log slow statements (`log_min_duration_statement=1000`) **without bound values** (`log_parameter_max_length=0`, `log_parameter_max_length_on_error=0`), so the pepper key and what visitors typed never reach the log.

| Variable | Default | |
|---|---|---|
| `DEMO_PORT` / `DEMO_DB_PORT` | `8000` / `5432` | host ports |
| `DEMO_BIND` / `DEMO_DB_BIND` | `127.0.0.1` / `127.0.0.1` | address the ports are published on (see Security defaults) |
| `DEMO_ALLOW_ANALYZE` | auto (on with a loopback `DEMO_BIND`, off otherwise; `1` / `0` force) | EXPLAIN ANALYZE in the playground and on the Linkage SQL tab (re-runs every query) |
| `DEMO_ALLOW_DEEP_DOCTOR` | auto | `/doctor?deep=1`: exact row counts (scans the whole catalogue) |
| `DEMO_ALLOW_EXPORT` | auto | the golden-record download (`/linkage/golden/export`), which streams the whole register; off on a public bind |
| `DEMO_ALLOW_ANALYTICS` | auto | the list of the latest searches on the Analytics page (every visitor's text and masked address); off on a public bind |
| `DEMO_ALLOW_EXACT` | auto | exact totals and facets over every match in the playground, instead of the candidate-limited ones |
| `DEMO_ALLOW_DECIDE` | auto | the same / different buttons (also in the Active learning panel) and the Bulk decisions panel of the Linkage Review tab, and the Clear override button of the golden record in the Clusters tab: they **write** as the system actor |
| `DEMO_ALLOW_LIVE` | auto | the form of the Linkage Live changes page (`/linkage/live`): it **writes** person rows of the linkage data (insert, edit, delete of rows added there); `init` grants the database role those writes only when the switch is on at start and **revokes** them when it is off (also on a restart of a stack that had it on), so a public stack has no write path; a POST while it is off answers 403 |
| `DEMO_ALLOW_PLACES` | auto | also the **synonym editor** (`/under-the-hood/synonyms`: a save changes the search of every visitor; CSRF token, 12 saves a minute for each address, read-only with a switch-off line when off); the editor of the Linkage Places page (`/linkage/places`): it **writes** the demo's place gazetteer files (the `places` volume, `DEMO_PLACES_DIR=/places`; `init` seeds them from the shipped `hu` and `en` samples and the worker reads them); an edit changes the gazetteer fingerprint, so the person, tenant person and company weights are stale until re-trained (the worker does it by itself, or `fuzzphony:linkage:train <profile>`); the page lists, filters, adds, edits and deletes rows, and compares two places with and without the gazetteer. `docker compose down -v` resets the files |
| `DEMO_ALLOW_FORGET` | auto | "Erase for real" on the Privacy tab (`LinkQuery::forget`): it **erases data**; `docker compose down -v` resets it |
| `DEMO_RATE_<NAME>_LIMIT` / `DEMO_RATE_<NAME>_INTERVAL` | see [Rate limits](#rate-limits-secrets-and-the-content-security-policy) | the per-address limiter windows: `SEARCH` 8 per `10 seconds`, `ERP_SYNC` 5 per `1 minute`, `LIVE` 12 per `1 minute`, `PLACES` 12 per `1 minute`, `SYNONYMS` 12 per `1 minute`, `HEAVY` 20 per `1 minute`, `PUBLIC` 100 per `10 seconds`, `MAGIC` 60 per `10 seconds` (the interval is a PHP relative-time string) |
| `DEMO_METRICS` / `DEMO_METRICS_TOKEN` | auto / empty | `/metrics` (Prometheus): on with a loopback `DEMO_BIND`, off on a public bind; a token makes it bearer-only (see [Observability](#observability-122)) |
| `DEMO_REQUEST_LOG` | `1` | one JSON log line per request (route name, status, timings, request id; no query text or address) |
| `OTEL_EXPORTER_OTLP_ENDPOINT` / `OTEL_SERVICE_NAME` | empty / `fuzzphony-demo` | opt-in tracing (traceparent + OTLP/HTTP JSON export); `docker compose --profile observability up -d` adds Jaeger |
| `DEMO_LIVE_PUSH` / `DEMO_LIVE_PUSH_MAX` | `0` / `8` | Live changes over Server-Sent Events instead of polling; the most streams at the same time |
| `DEMO_ROWS` | `500000` | catalogue size, used when the database is empty |
| `DEMO_REINDEX` | `auto` | `always` reindexes on every start, `never` skips it |
| `DEMO_ERP` | `1` | `0` creates the ERP tables empty instead of seeding about 520 000 rows (a faster first start; the ERP indexes stay valid and are empty) |
| `DEMO_LINKAGE` | `1` | record linkage is opt-in: `0` leaves it out completely: no Linkage dropdown, no Security-sample entry, the `/linkage*` pages say "Linkage is off in this demo", the Analytics linkage filter and the Doctor / Observability linkage sections are hidden, the doctor says nothing about it, and init creates no linkage tables, indexes or profiles (a fast stack). Needs a fresh volume to change (`docker compose down -v`) |
| `DEMO_LINKAGE_DEDUPE` | `1` | `0` skips the batch dedupe (`fuzzphony:linkage:dedupe`) after training: the Clusters, Review, Quality and Privacy tabs then say so |
| `DEMO_LINKAGE_ROWS` | `200000` (dev compose: `20000`) | **the linkage data** (about 150 000 persons + 50 000 companies; `DEMO_ROWS` only sizes the search catalogue and does not touch it): persons + companies together (3 : 1, Hungarian 2/3, English 1/3), fixed seed 42, generated by `tools/linkage/generate.sql`; init then indexes them (`lk_people`, `lk_companies`) and trains the profiles `person` and `company` (`fuzzphony:linkage:train --if-stale`: a restart trains nothing; the worker retrains by itself when the data drifts) |
| `DEMO_LINKAGE_WORKERS` | `4` | processes that score the candidate pairs of the batch dedupe (`fuzzphony:linkage:dedupe --workers=N`, the same clusters and review queue as one process); `1` runs it serially. The first start with 200 000 linkage rows trains and dedupes for a while (the [Processing page](#the-interface) shows how long each step took) |
| `DEMO_APP_SECRET`, `DEMO_DB_PASSWORD` | throwaway demo values | change both before exposing the stack |
| `PHP_FPM_*` | see `.env.example` | pool size, see Tuning |

## Reset and reseed

```bash
docker compose down -v      # removes the containers AND the database volume
docker compose up --build   # seeds again (about 60 s for the 500 000-row default; ~30 s at 200 000 rows)
```

`docker compose down` (without `-v`) keeps the data. A demo started before the PostgreSQL 18 default
needs `down -v` once, because PostgreSQL 18 can't open a 17 data directory. To rebuild only the index: `DEMO_REINDEX=always docker compose run --rm init` (zero downtime: the site keeps answering from the old index until the swap).

A demo started before 0.4 has its indexes in `public`; `docker compose down -v` once (the doctor
warns about the old tables otherwise).

## Live-edit development

The production stack is immutable. To edit the demo (or `../src`) and see the change on reload, add the dev override:
the source is bind-mounted, Symfony runs in `dev` mode (AssetMapper served on the fly), PHP re-reads edited files and
`vendor/` lives in a named volume that composer fills on the first start.

```bash
docker compose -f docker-compose.yml -f docker-compose.dev.yml up --build   # BUILDX_BAKE_ENTITLEMENTS_FS=0 if asked, see above
docker compose -f docker-compose.yml -f docker-compose.dev.yml run --rm init composer update   # after changing composer.json
```

On Linux set `DEMO_UID` / `DEMO_GID` to your own ids so files written into the mount are yours. Use the same
`-f` pair for every command of a dev session (or export `COMPOSE_FILE=docker-compose.yml:docker-compose.dev.yml`).

## Tuning

* **php-fpm**: `PHP_FPM_MAX_CHILDREN` (default 16; the requests mostly wait for PostgreSQL, so more children than cores pay off,
  ~30-40 MB each), `PHP_FPM_MAX_REQUESTS` (children are recycled after that many requests), `PHP_FPM_SLOWLOG_TIMEOUT`
  (requests slower than this are logged with a backtrace to `docker compose logs php`). The full pool is in
  [`docker/php/php-fpm.conf`](docker/php/php-fpm.conf), PHP and opcache settings in [`docker/php/php.ini`](docker/php/php.ini).
  With `validate_timestamps=0` PHP never re-reads a file: rebuild the image to change code.
* **PostgreSQL**: the flags under `db.command` in `docker-compose.yml` (`shared_buffers`, `effective_cache_size`, `work_mem`,
  `random_page_cost`, parallel workers, statements slower than 1 s are logged). They assume a small VM (Docker Desktop
  defaults to about 2 GB) and are sized for the `DEMO_ROWS=500000` default: `shared_buffers=384MB` (up from 256 MB),
  `effective_cache_size=1200MB` (a planner hint, not an allocation) and `maintenance_work_mem=256MB` (larger
  GIN indexes build faster with more of it; PostgreSQL does not parallelize a single GIN build, so this is one
  process's budget). The `db` memory limit is 1536 MB (was 1 GB). Raise `shared_buffers`, `maintenance_work_mem` and the `db` memory limit
  further for `DEMO_ROWS=1000000`. `pg_trgm` and `unaccent` are created by `fuzzphony:schema --apply`.
* **A big catalogue on a big machine**: the defaults above are sized for a small VM (Docker Desktop often gives Docker only
  about 2 GB), where PostgreSQL cannot use more than ~1.5 GB however it is tuned. With 8 GB or more for Docker, the
  [`docker-compose.large.yml`](docker-compose.large.yml) override is the profile for `DEMO_ROWS=1000000`
  (`DEMO_ROWS=1000000 docker compose -f docker-compose.yml -f docker-compose.large.yml up --build`, after one `down -v`):
  `shared_buffers=2GB`, `effective_cache_size=5GB`, `work_mem=32MB`, `maintenance_work_mem=1GB`, `jit=off`, four parallel
  workers per query, a 6 GB limit for the `db` service and 32 php-fpm children (reasoning in the file). It was not
  measured at 1 000 000 rows (the development machine gives Docker 2 GB): the profile is checked to compose (`docker compose config`), not run.
* **CPU** is deliberately not limited: a `cpus:` cap fails on hosts with fewer cores than the cap, and the database is the
  CPU-bound part of a search demo.

## Measured

### Measuring a page

Measure against `127.0.0.1`, not `localhost` (Docker on Windows adds about 210 ms of IPv6 fallback to every request). Warm server time on 100 000 rows: `/` 6 ms, `/tune` 13 ms, `/linkage` 11 ms, a live search fragment 20-85 ms depending on the text, of which the library's search statement is 15-50 ms. The row estimate and the category names are kept for 60 seconds and the Speed view's bars for 30 seconds in the demo's `app.catalog_cache` pool (restart the php container to see changed values at once).

### Proven on 500 000 rows

The reindex timings were measured with 0.4, which reindexed in place; since 0.5 a full
reindex builds next to the live index and swaps it in, and has not been measured again.

Measured on PostgreSQL 17.11. On PostgreSQL 18.6, the current default, the
same stack came up in 46 s from an empty volume and every page returned 200.
On the 0.4 layout (`schema: fuzzphony`, PostgreSQL 18.6, same machine) the catalogue reindexed in
23.9 s and the Fuzzphony warm timings on `/benchmark` stayed within noise (9.7-33.1 ms).

Verified end to end in an isolated `docker compose -p` project (own image names, host
ports and volume; torn down afterwards): 16 cores, Docker Desktop assigned
~1.9 GB, empty `pgdata` volume, `DEMO_ROWS` at its default (500000).

- **Cold start** (`docker compose up -d` on the empty volume to the first `200` from `/`): 54 s and 57 s
  measured on two separate runs. Breakdown from the `init` container's own log on the 54 s run: seeding
  4.3 s, applying the schema 0.2 s, reindexing the catalogue (500 000 documents) 25.4 s, reindexing the
  five language indexes (30 rows each) well under 1 s combined; the remaining ~24 s is the database
  container starting and passing its healthcheck before `init` can even begin.
- **`fuzzphony:doctor --deep`**: `Coverage: 500000 of 500000 documents indexed (100.0%, exact)`,
  `Orphaned documents: none` — every seeded row made it into the index.
- **`db` memory** right after seeding and indexing (`docker stats`, one-off, no load yet): 406 MiB of its
  1536 MiB limit (26%) — the tuning below leaves comfortable headroom on a ~1.9 GB VM.
- **ILIKE vs Fuzzphony**: run the page's own **Benchmark** (`/under-the-hood/benchmark`) for the nine queries on your machine,
  `php benchmarks/run.php --markdown` outside the browser, and see [`docs/benchmarks.md`](../docs/benchmarks.md) for the current
  figures. `ILIKE '%…%'` finds 0 for `creme`, `hedphones` and `drills` (they need accent folding, typo tolerance or stemming), and `category:kitchen kettle`
  and `ergono*` are Fuzzphony's own syntax, which ILIKE treats as a literal substring.

### Load test (200 000 rows)

Same machine (16 cores, Docker Desktop, 2 GB assigned), 200 000-row catalogue, containerized `ab` (`httpd:2.4-alpine`) against the published port, 3 concurrency levels (1 / 8 / 32), 12-15 s per point. Current stack, requests per second (p50 ms at 1 / 8 / 32): `/` (no query) 685 / 2748 / 2510 (1 / 2 / 5); `/?q=wireles+mice` (ILIKE + Fuzzphony, both run) 0.78 / 2.1 / 1.1 (1293 / 3293 / 8100); `/playground` 12.4 / 52.4 / 41.6 (65 / 141 / 778); Live Component (`/_components/Playground`) 19.4 / 71.0 / 54.5 (49 / 106 / 585); `/doctor` 68.0 / 322.2 / 330.5 (14 / 21 / 96). The previous `php -S` stack managed 8.6-23.5 rps on `/` and 5.2-18.9 on `/doctor`.

No errors / non-2xx responses in either run. `/` (no query) and `/doctor`
gained the most (php-fpm pool + opcache preload vs a single-threaded `php -S`): 100-300x the
throughput, single-digit-ms p50 for `/`. `/?q=...` and `/playground` run real Fuzzphony/ILIKE queries
against Postgres on the same small container and are dominated by that query cost, so they improved less
(`/?q=...` regressed slightly at concurrency 32, most likely Postgres CPU contention on this 16-core-but-2GB-RAM box
under `ab`, not the web tier). This table and the cold
start and idle-memory figures below were measured on the 200 000-row catalogue, the demo's default at
the time; the web tier's throughput does not depend on catalogue size, so it was not re-run for the 500 000 default (see "Proven on 500 000 rows"). Cold start (`docker compose up --build` on an empty volume,
`DEMO_ROWS=200000`) to first 200 on `/`: ~30 s (was ~91 s, dominated by `composer install` + cache
warmup happening on every start). Image size: `fuzzphony-demo/php`
115 MB, `fuzzphony-demo/web` 54 MB (total 169 MB) vs. the old single `demo-app` image at 604 MB.
Idle memory (`docker stats`, no load): `web` ~5-7 MB / 128 MB limit, `php` ~40-60 MB / 768 MB, `worker`
~20 MB / 256 MB, `db` ~135-195 MB / 1 GB — versus the old single `app` container at ~38-60 MB (it did
less: dev-mode `php -S`, no opcache preload, one process).

**Database roles.** The demo is the worked example of [docs/roles.md](../docs/roles.md): `fuzzphony_app` (php-fpm and the worker) is the search + worker role without DDL, and the init container, which applies the schema and reindexes, is the owner/admin.
