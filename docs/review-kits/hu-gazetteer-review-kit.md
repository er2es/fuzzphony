# Review kit: Hungarian place gazetteer

A task for a native speaker of Hungarian who knows the geography of Hungary and the places that were part of the Kingdom of Hungary. About 1 to 1.5
hours. No programming is needed: you read tables and mark each line.

Fuzzphony's record linkage compares places when it decides whether two records are the same person or company (for example the birth place). By itself
it knows spelling variants and abbreviations from the Hungarian locale pack. With the optional **gazetteer** it also knows that `Pozsony` and `Bratislava`
are the same city, that a Budapest district belongs to Budapest, and which places lie in one region. The shipped gazetteer is a small sample
(92 rows: Budapest and its 23 districts, 30 county seats and towns with their counties, 12 historical names of places outside today's Hungary);
it is meant as a starting point, not a complete list. There is no list of street types or title abbreviations in this part of the library: the
gazetteer is places only.

Tables in this kit are generated from the shipped data by `tools/linkage/review-kit-export.php`; they show what the shipped version does today.

## How places are compared

The comparison returns one of these levels:

| level | meaning |
|---|---|
| `exact` | the same place after lower-casing, removing accents and punctuation, expanding abbreviations and mapping historical names to the current one |
| `close` | a very similar spelling (a typo), or one place contains the other (Budapest and a Budapest district) |
| `same_region` | two different places in one region (county, or districts of one city) |
| `disagree` | none of the above |

Different levels carry different weight in the decision, so a pair that comes out one level too high joins people that should stay apart, and one that
comes out too low misses a real duplicate.

## The shipped data

### Gazetteer rows

<!-- generated:hu-gazetteer -->
92 rows (`src/RecordLinkage/Resources/places/hu.sample.csv`). `kind`: canonical (the standard name), alias (another current spelling), historical (the Hungarian name of a place now outside Hungary), district (a Budapest district). `parent` is the containing place.

| id | name | kind | parent |
|---|---|---|---|
| hu:central | Közép-Magyarország | canonical |  |
| hu:county-pest | Pest vármegye | canonical | Közép-Magyarország |
| hu:budapest | Budapest | canonical | Közép-Magyarország |
| hu:budapest | Bp. | alias | Közép-Magyarország |
| hu:budapest | Budapest főváros | alias | Közép-Magyarország |
| hu:budapest-i | Budapest I. ker. | district | Budapest |
| hu:budapest-ii | Budapest II. ker. | district | Budapest |
| hu:budapest-iii | Budapest III. ker. | district | Budapest |
| hu:budapest-iv | Budapest IV. ker. | district | Budapest |
| hu:budapest-v | Budapest V. ker. | district | Budapest |
| hu:budapest-vi | Budapest VI. ker. | district | Budapest |
| hu:budapest-vii | Budapest VII. ker. | district | Budapest |
| hu:budapest-viii | Budapest VIII. ker. | district | Budapest |
| hu:budapest-ix | Budapest IX. ker. | district | Budapest |
| hu:budapest-x | Budapest X. ker. | district | Budapest |
| hu:budapest-xi | Budapest XI. ker. | district | Budapest |
| hu:budapest-xii | Budapest XII. ker. | district | Budapest |
| hu:budapest-xiii | Budapest XIII. ker. | district | Budapest |
| hu:budapest-xiv | Budapest XIV. ker. | district | Budapest |
| hu:budapest-xv | Budapest XV. ker. | district | Budapest |
| hu:budapest-xvi | Budapest XVI. ker. | district | Budapest |
| hu:budapest-xvii | Budapest XVII. ker. | district | Budapest |
| hu:budapest-xviii | Budapest XVIII. ker. | district | Budapest |
| hu:budapest-xix | Budapest XIX. ker. | district | Budapest |
| hu:budapest-xx | Budapest XX. ker. | district | Budapest |
| hu:budapest-xxi | Budapest XXI. ker. | district | Budapest |
| hu:budapest-xxii | Budapest XXII. ker. | district | Budapest |
| hu:budapest-xxiii | Budapest XXIII. ker. | district | Budapest |
| hu:szentendre | Szentendre | canonical | Pest vármegye |
| hu:godollo | Gödöllő | canonical | Pest vármegye |
| hu:vac | Vác | canonical | Pest vármegye |
| hu:cegled | Cegléd | canonical | Pest vármegye |
| hu:county-hajdu-bihar | Hajdú-Bihar vármegye | canonical |  |
| hu:debrecen | Debrecen | canonical | Hajdú-Bihar vármegye |
| hu:county-szabolcs | Szabolcs-Szatmár-Bereg vármegye | canonical |  |
| hu:nyiregyhaza | Nyíregyháza | canonical | Szabolcs-Szatmár-Bereg vármegye |
| hu:county-borsod | Borsod-Abaúj-Zemplén vármegye | canonical |  |
| hu:miskolc | Miskolc | canonical | Borsod-Abaúj-Zemplén vármegye |
| hu:county-csongrad | Csongrád-Csanád vármegye | canonical |  |
| hu:szeged | Szeged | canonical | Csongrád-Csanád vármegye |
| hu:county-bacs-kiskun | Bács-Kiskun vármegye | canonical |  |
| hu:kecskemet | Kecskemét | canonical | Bács-Kiskun vármegye |
| hu:county-fejer | Fejér vármegye | canonical |  |
| hu:szekesfehervar | Székesfehérvár | canonical | Fejér vármegye |
| hu:county-gyor-moson-sopron | Győr-Moson-Sopron vármegye | canonical |  |
| hu:gyor | Győr | canonical | Győr-Moson-Sopron vármegye |
| hu:county-veszprem | Veszprém vármegye | canonical |  |
| hu:veszprem | Veszprém | canonical | Veszprém vármegye |
| hu:county-zala | Zala vármegye | canonical |  |
| hu:zalaegerszeg | Zalaegerszeg | canonical | Zala vármegye |
| hu:county-baranya | Baranya vármegye | canonical |  |
| hu:pecs | Pécs | canonical | Baranya vármegye |
| hu:county-somogy | Somogy vármegye | canonical |  |
| hu:kaposvar | Kaposvár | canonical | Somogy vármegye |
| hu:county-tolna | Tolna vármegye | canonical |  |
| hu:szekszard | Szekszárd | canonical | Tolna vármegye |
| hu:county-heves | Heves vármegye | canonical |  |
| hu:eger | Eger | canonical | Heves vármegye |
| hu:county-jasz-nagykun-szolnok | Jász-Nagykun-Szolnok vármegye | canonical |  |
| hu:szolnok | Szolnok | canonical | Jász-Nagykun-Szolnok vármegye |
| hu:county-bekes | Békés vármegye | canonical |  |
| hu:bekescsaba | Békéscsaba | canonical | Békés vármegye |
| hu:county-komarom-esztergom | Komárom-Esztergom vármegye | canonical |  |
| hu:tatabanya | Tatabánya | canonical | Komárom-Esztergom vármegye |
| hu:county-nograd | Nógrád vármegye | canonical |  |
| hu:salgotarjan | Salgótarján | canonical | Nógrád vármegye |
| hu:county-vas | Vas vármegye | canonical |  |
| hu:szombathely | Szombathely | canonical | Vas vármegye |
| sk:bratislava | Bratislava | canonical |  |
| sk:bratislava | Pozsony | historical |  |
| ro:cluj-napoca | Cluj-Napoca | canonical |  |
| ro:cluj-napoca | Kolozsvár | historical |  |
| ro:oradea | Oradea | canonical |  |
| ro:oradea | Nagyvárad | historical |  |
| rs:subotica | Subotica | canonical |  |
| rs:subotica | Szabadka | historical |  |
| ua:uzhhorod | Uzhhorod | canonical |  |
| ua:uzhhorod | Ungvár | historical |  |
| sk:kosice | Košice | canonical |  |
| sk:kosice | Kassa | historical |  |
| ro:timisoara | Timișoara | canonical |  |
| ro:timisoara | Temesvár | historical |  |
| ro:targu-mures | Târgu Mureș | canonical |  |
| ro:targu-mures | Marosvásárhely | historical |  |
| sk:presov | Prešov | canonical |  |
| sk:presov | Eperjes | historical |  |
| sk:trnava | Trnava | canonical |  |
| sk:trnava | Nagyszombat | historical |  |
| rs:novi-sad | Novi Sad | canonical |  |
| rs:novi-sad | Újvidék | historical |  |
| sk:banska-bystrica | Banská Bystrica | canonical |  |
| sk:banska-bystrica | Besztercebánya | historical |  |
<!-- /generated:hu-gazetteer -->

### Abbreviations and regions of the locale pack

<!-- generated:hu-aliases -->
Written as the engine stores text (lower case, no accents, no punctuation).

**Place abbreviations and spellings** (`places`): the written form becomes the place

| written form | becomes |
|---|---|
| bp | budapest |
| bpest | budapest |
| budapest i ker | budapest |
| budapest ii ker | budapest |
| budapest iii ker | budapest |
| budapest iv ker | budapest |
| budapest v ker | budapest |
| budapest vi ker | budapest |
| budapest vii ker | budapest |
| budapest viii ker | budapest |
| budapest ix ker | budapest |
| budapest x ker | budapest |
| budapest xi ker | budapest |
| budapest xii ker | budapest |
| budapest xiii ker | budapest |
| budapest xiv ker | budapest |
| budapest xv ker | budapest |
| budapest xvi ker | budapest |
| budapest xvii ker | budapest |
| budapest xviii ker | budapest |
| budapest xix ker | budapest |
| budapest xx ker | budapest |
| budapest xxi ker | budapest |
| budapest xxii ker | budapest |
| budapest xxiii ker | budapest |
| ny haza | nyiregyhaza |
| nyhaza | nyiregyhaza |
| nyiregy | nyiregyhaza |
| kmet | kecskemet |
| szfvar | szekesfehervar |
| szekesfehervar | szekesfehervar |
| sfvar | szekesfehervar |
| gyor | gyor |
| miskolc | miskolc |
| m colc | miskolc |
| debr | debrecen |
| szeged | szeged |
| hmvhely | hodmezovasarhely |
| hodmezovasarhely | hodmezovasarhely |
| dunaujv | dunaujvaros |
| sopr | sopron |
| veszp | veszprem |
| zegszeg | zalaegerszeg |
| zalaegerszeg | zalaegerszeg |

**Regions** (`regions`): places of one region are `same_region`

| place | region |
|---|---|
| budapest | pest |
| szentendre | pest |
| godollo | pest |
| erd | pest |
| vac | pest |
| cegled | pest |
| debrecen | hajdu bihar |
| hajduboszormeny | hajdu bihar |
| nyiregyhaza | szabolcs |
| miskolc | borsod |
| szeged | csongrad |
| hodmezovasarhely | csongrad |
| kecskemet | bacs kiskun |
| baja | bacs kiskun |
| szekesfehervar | fejer |
| dunaujvaros | fejer |
| gyor | gyor moson sopron |
| sopron | gyor moson sopron |
| veszprem | veszprem |
| zalaegerszeg | zala |
| pecs | baranya |
| kaposvar | somogy |
| szekszard | tolna |
| eger | heves |
| gyongyos | heves |
| szolnok | jasz nagykun szolnok |
| bekescsaba | bekes |
| tatabanya | komarom esztergom |
| esztergom | komarom esztergom |
| salgotarjan | nograd |
| szombathely | vas |
| nagykanizsa | zala |
<!-- /generated:hu-aliases -->

## The test pairs

Each pair is two place texts as they would appear in two records. **ideal** is the maintainers' expectation, **engine** is what the code answers now.

<!-- generated:hu-summary -->
| level | pairs | engine agrees with the ideal |
|---|---|---|
| exact | 21 | 21 |
| close | 8 | 8 |
| same_region | 9 | 9 |
| disagree | 5 | 5 |
<!-- /generated:hu-summary -->

<!-- generated:hu-pairs -->
| # | place A | place B | ideal | engine | note |
|---|---|---|---|---|---|
| 1 | Pozsony | Bratislava | exact | exact | historical name |
| 2 | Kolozsvár | Cluj-Napoca | exact | exact |  |
| 3 | Nagyvárad | Oradea | exact | exact |  |
| 4 | Szabadka | Subotica | exact | exact |  |
| 5 | Ungvár | Uzhhorod | exact | exact |  |
| 6 | Kassa | Košice | exact | exact |  |
| 7 | Temesvár | Timișoara | exact | exact |  |
| 8 | Marosvásárhely | Târgu Mureș | exact | exact |  |
| 9 | Eperjes | Prešov | exact | exact |  |
| 10 | Nagyszombat | Trnava | exact | exact |  |
| 11 | Újvidék | Novi Sad | exact | exact |  |
| 12 | Besztercebánya | Banská Bystrica | exact | exact |  |
| 13 | Budapest | Bp. | exact | exact | abbreviation |
| 14 | Budapest | Budapest főváros | exact | exact |  |
| 15 | Székesfehérvár | Szfvar | exact | exact | pack abbreviation |
| 16 | Kecskemét | Kmet | exact | exact | pack abbreviation |
| 17 | Nyíregyháza | Ny.haza | exact | exact | pack abbreviation |
| 18 | Győr | GYŐR | exact | exact | case and accents |
| 19 | Pécs | Pecs | exact | exact | accents |
| 20 | Gödöllő | Godollo | exact | exact |  |
| 21 | Budapest VII. ker. | Budapest VII ker | exact | exact | punctuation |
| 22 | Budapest | Budapest XI. ker. | close | close | a district of the city |
| 23 | Budapest XI. ker. | Budapest | close | close |  |
| 24 | Budapest | Budapest XXIII. ker. | close | close |  |
| 25 | Budapest | Budapesst | close | close | typo |
| 26 | Szeged | Szegedd | close | close | typo |
| 27 | Debrecen | Debrcen | close | close | typo |
| 28 | Pozsony | Pozsonyy | close | close | typo of a historical name |
| 29 | Veszprém | Veszprem vármegye | close | close | the county has the same name |
| 30 | Budapest | Szentendre | same_region | same_region | both in Pest |
| 31 | Szeged | Hódmezővásárhely | same_region | same_region | both in Csongrád |
| 32 | Győr | Sopron | same_region | same_region |  |
| 33 | Debrecen | Hajdúböszörmény | same_region | same_region |  |
| 34 | Eger | Gyöngyös | same_region | same_region |  |
| 35 | Kecskemét | Baja | same_region | same_region |  |
| 36 | Gödöllő | Vác | same_region | same_region |  |
| 37 | Esztergom | Tatabánya | same_region | same_region |  |
| 38 | Budapest XI. ker. | Budapest XII. ker. | same_region | same_region | two districts of one city |
| 39 | Budapest | Debrecen | disagree | disagree |  |
| 40 | Szeged | Miskolc | disagree | disagree |  |
| 41 | Pozsony | Kassa | disagree | disagree | two Slovak cities |
| 42 | Győr | Pécs | disagree | disagree |  |
| 43 | Kolozsvár | Nagyvárad | disagree | disagree | two Romanian cities |
<!-- /generated:hu-pairs -->

## How to answer

Use [hu-places-pairs.csv](hu-places-pairs.csv) (UTF-8, one row per pair, numbered `hu-1`, `hu-2`, ...) and fill in three columns:

| column | values |
|---|---|
| `verdict` | `ok` (the engine level is right), `wrong` (another level is right), `unsure` |
| `why` | one line; for `wrong` the level you expect and why |
| `severity` | only for `wrong`: `1` cosmetic, `2` annoying, `3` serious (two different places or people are joined) |

For the gazetteer rows themselves, add rows to the same file (or a second CSV in the gazetteer format `id,name,kind,parent,valid_to`) for:

1. places missing from the list that you would expect in records of Hungarian people (more county seats, the biggest towns, historical names of places in
   Slovakia, Romania, Serbia, Ukraine, Croatia, Austria, Slovenia);
2. names that are wrong, misspelt, or the wrong `kind`;
3. historical names that mean two different places (name clashes) and abbreviations in common use in records (`Bp.`, `Szfvár`, `Kmét`, ...) that are missing or wrong in the abbreviation table;
4. regions that are wrong (a town listed under the wrong county);
5. for each historical name, the period it was used, if you know it (`valid_to` is a year or a date; it may stay empty).

## What happens with your answers

- Corrected and new rows go to `src/RecordLinkage/Resources/places/hu.sample.csv` (and the abbreviation or region corrections to
  `src/RecordLinkage/Resources/locale/hu.php`); `GazetteerTest` and the comparator tests get the new pairs, so a regression shows up.
- A `wrong` pair with severity 2 or 3 becomes a test pair in `tests/Unit/RecordLinkage/ComparatorsTest.php` and, if the data cannot express it, a documented
  limit in `docs/linkage.md`.
- The pairs go into `tools/linkage/review-kit-pairs.php` with your verdict as the new "ideal", so the next version of this kit starts from your answers.
- The documentation states what was reviewed (by a native speaker, date) and what was not (the sample is not the full list of Hungarian places).

## Contribution terms and credit

- Your answers (the CSV, extra rows and notes) are dedicated to the public domain under [CC0 1.0](https://creativecommons.org/publicdomain/zero/1.0/): you give
  up copyright claims so the data can be shipped with this MIT-licensed project and used anywhere else. Place names are facts, but send nothing you are not free
  to share, and no personal data (no real people's records).
- Credit is optional. If you want it, add a row in the CSV with `credit` in `id` and the line in `why`, for example `Credit: Jane Doe`. Without such a line you
  are not named anywhere.
