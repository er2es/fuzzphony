# Languages

Stemming, stop words and accents per language. Back to the [README](../README.md).

## Setting the language

Each index analyses its text in one language:

<!-- fragment -->
```php
#[Searchable(language: 'hungarian')]                            // attribute
IndexDefinition::builder('termekek')->language('hungarian')     // builder
```

```yaml
language: hungarian     # YAML; add "unaccent: false" to keep accents significant
```

The value is a PostgreSQL text search configuration. PostgreSQL 15+ ships 29: the 28 Snowball languages `arabic`, `armenian`, `basque`, `catalan`, `danish`, `dutch`, `english` (default), `finnish`, `french`, `german`, `greek`, `hindi`, `hungarian`, `indonesian`, `irish`, `italian`, `lithuanian`, `nepali`, `norwegian`, `portuguese`, `romanian`, `russian`, `serbian`, `spanish`, `swedish`, `tamil`, `turkish`, `yiddish`, and `simple` (no stemming, no stop words: for codes, names or mixed-language text).

## What the language decides

- Stemming: word forms reduce to a common stem, so one form finds the others.
- Stop words: filler words ("the", "for", "und", "für", "és", "à") are ignored. A query of nothing else (`the who`) is still searched by typo tolerance in the typo-tolerant fields ([how and when](limitations.md#stop-words-are-ignored-and-only-a-query-of-nothing-else-finds-them)).
- Accent folding (on by default): `fuzzphony:schema --apply` creates a configuration `fuzzphony_<language>` in Fuzzphony's schema that copies the built-in one and removes accents before stemming, so `cafe` finds `café`. Stop words are dropped before accents are removed, with a dictionary `fuzzphony_<language>_stop` (same schema) built on the built-in stop-word list, so folding never turns a stop word into an ordinary word. Languages whose stemmer has no stop-word list get no such dictionary.

Measured with Fuzzphony's configuration (accents removed, then stemmed):

| Language | These find each other |
|---|---|
| english | `running`, `run` · `drills`, `drill` |
| german | `Häuser`, `Haus` · `Mäuse`, `Maus` · `Bücher`, `Buch` |
| french | `chevaux`, `cheval` · `crèmes`, `crème` |
| spanish | `canciones`, `canción` |
| hungarian | `házak`, `ház` · `könyvek`, `könyv` · `egerek`, `egér` (only with accent folding) |

Typo tolerance (trigram similarity) works the same in every language.

## Limits

- Stemmers reduce regular endings only; irregular forms (`mice` / `mouse`, `went` / `go`) stay different words.
- One language per index. For a multilingual catalogue build one index per language (`->fromQuery("SELECT ... FROM product WHERE lang = 'de'")->language('german')`) and search the one matching the user's locale. The demo's Languages page does this.
- A custom configuration you installed (a Hunspell dictionary, say) works with `unaccent: false`. With accent folding, Fuzzphony pairs the name with the built-in `<language>_stem` dictionary, so it must be one of the configurations above.

## Japanese, Chinese and Korean (experimental: `analyzer: cjk`)

Text without spaces between words is not split by PostgreSQL: the `simple` configuration keeps an unspaced run as one token, so a word inside it
is not a lexeme. The opt-in `cjk` analyzer, set per field, makes such text searchable in the whole core search (words, phrases, prefixes, `-exclusions`,
`field:` scopes, synonyms, highlighting, typo tolerance, completion). It is **experimental, and only Japanese is claimed**: Korean and Chinese go through
the same mechanics and should work, but nobody who reads them has checked the results (see below).

```yaml
fields:
  title: { weight: A, fuzzy: true, analyzer: cjk }
  body:  { weight: B, analyzer: cjk }
language: simple          # required with a cjk field (bigram tokens must not be stemmed)
```

(`#[SearchField('A', analyzer: 'cjk')]` for an attribute, `->field('title', 'A', analyzer: 'cjk')` in the builder.) An index without a cjk field is
untouched: it generates exactly the SQL of 1.1.6.

**What it does.** The text is *folded* (Unicode NFKC: full-width letters and digits, half-width katakana, `㌔` become plain; then hiragana becomes
katakana, so `りんご` and `リンゴ` are one word), and every run of Han, kana and Hangul characters becomes overlapping two-character tokens (bigrams)
plus its last character on its own, so a one-character query (`猫`) also finds a character that only ends a word. Everything else (Latin words, digits)
is left to the normal text parser: `Tokyo 東京タワー` keeps `tokyo`. A space between two Han or kana characters is dropped (`山田 太郎` is `山田太郎`);
Hangul keeps its spaces. The query is split the same way: `東京都` is the phrase `東京` `京都`, a single character is a prefix.

**What to expect.**

- No word segmentation: `京都` also matches `東京都` (the bigram `京都` is in it). The result is noisy by construction, more for short queries.
- Hiragana, katakana, half-width and full-width forms are one word. A kanji variant of the same word (`林檎` and `りんご`) is not folded: use a
  [synonym group](configuration.md#synonyms) (`['林檎', 'りんご']`; synonyms match whole words, not parts of a run).
- Highlighting marks the matching characters of the original text (`ＵＳＢ` stays full-width). When the fold changes the text in a way that cannot be mapped
  back to its characters (a decomposed voiced mark), the snippet is returned without marks, never with a wrong one.
- Completion (`complete()`) and "did you mean" work on the words between spaces and punctuation, which for unspaced text are whole runs: they complete
  a title prefix, not a word inside a sentence.
- The index is bigger (about two tokens per character) and building it is slower (the tokens come from a SQL function); the tsvector of 100 000 rows of
  80 random characters took 11 seconds to build and 106 MB in a measurement on PostgreSQL 17.
- Needs PostgreSQL 13 or later (`normalize()`) and a UTF-8 database. `ext-intl` is optional on the PHP side: with it the search words are folded exactly
  as the stored text is (`composer suggest`, and `fuzzphony:doctor` says whether it is loaded); without it a width-form approximation is used.
- In record linkage the fold is an option of a comparator: `compare: { name: { comparator: person_name, fold: cjk } }` (also `string`, `place`,
  `company_name`, `exact`): both values are folded and a space between Han or kana characters is dropped before they are compared. There is no `ja`
  locale pack (family name first, honorifics, readings) yet.

**What nobody has checked.** Whether the bigram hits feel acceptable for Japanese product and person search, how Korean particles behave (`서울에` against
`서울`), Chinese (simplified and traditional are not folded) and the way highlights look need a native speaker. Supplementary-plane ideographs (a rare
kanji above U+FFFF), Hangul compatibility and extended jamo are not part of a run. A real word segmenter (MeCab, Sudachi) through a precomputed column
is on the roadmap's "After 1.0" list.
