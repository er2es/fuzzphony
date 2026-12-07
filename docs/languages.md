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

## Japanese and other text without spaces (what works today)

Chinese, Japanese and Korean text has no spaces between words. Measured on PostgreSQL 17 with a UTF-8 database and the `C.UTF-8` character
classification (check yours: the characters must count as letters):

- **Typo tolerance works in part.** `pg_trgm` takes the characters as letters, so `word_similarity('東京', '東京都に住んでいます')` is 0.67: a two-character
  word is found inside a sentence by its trigrams.
- **Full-text search does not segment.** The `simple` configuration keeps an unspaced run of text as one token, so a word inside it is not a lexeme.
- **No folding is built in.** `normalize(text, NFKC)` (PostgreSQL 13 and later) makes full-width letters and half-width katakana plain, and
  `translate()` can fold hiragana to katakana, but the library does not apply them.
- **Variants of one word** (`林檎`, `りんご`, `リンゴ`) can be a [synonym group](searching.md).

A recipe, not covered by the test suite: in the source query build the field text with `normalize(title, NFKC)`, fold kana with `translate()` and append overlapping two-character tokens (`generate_series` and `substr`); split the query words the same way in the application (a phrase of two-character tokens). The split is noisy: `京都` also matches `東京都`. An opt-in CJK analyzer and a real word segmenter are on the [roadmap](roadmap.md).
