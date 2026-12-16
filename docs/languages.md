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
`field:` scopes, synonyms, highlighting, typo tolerance, completion). It is **experimental**: it works by construction and is measured on small
corpora (below), but no native speaker has reviewed the results yet.

```yaml
fields:
  title: { weight: A, fuzzy: true, analyzer: cjk }      # Japanese, Korean
  body:  { weight: B, analyzer: cjk_zh }                # Chinese: also folds traditional Han to simplified
language: simple          # required with a cjk field (bigram tokens must not be stemmed)
```

(`#[SearchField('A', analyzer: 'cjk')]` for an attribute, `->field('title', 'A', analyzer: 'cjk')` in the builder.) An index without a cjk field is
untouched: it generates exactly the SQL of 1.1.6. `cjk` and `cjk_zh` fields cannot be mixed in one index (the validator refuses it). Plain fields next to a cjk field are fine: an unscoped word is looked up both as bigrams (cjk fields) and whole (plain fields), a scoped word with its own field's analyzer.

**What it does, for every language.** The text is *folded* (Unicode NFKC: full-width letters and digits, half-width katakana, `㌔` become plain; then
hiragana becomes katakana, so `りんご` and `リンゴ` are one word), and every run of Han, kana and Hangul characters becomes overlapping two-character
tokens (bigrams) plus its last character on its own, so a one-character query (`猫`) also finds a character that only ends a word. Everything else
(Latin words, digits) is left to the normal text parser: `Tokyo 東京タワー` keeps `tokyo`. A space between two Han or kana characters is dropped
(`山田 太郎` is `山田太郎`); Hangul keeps its spaces. The query is split the same way: `東京都` is the phrase `東京` `京都`, a single character is a prefix,
a quoted phrase `"東京 タワー"` matches `東京タワー`.

**No word segmentation.** A query that is a piece of two words matches both (`京都` is also inside `東京都`, `京大` inside `北京大学`, Korean `울시` inside
`서울시청`). On the test corpora, queries that are words found every relevant document (recall 1.00) and 0.82 to 0.84 of what they returned was relevant
once these "piece of two words" queries are counted (precision, details below). An optional, pluggable segmenter (MeCab, Sudachi) is planned for 1.3.0 (see the roadmap).

### Japanese

- Hiragana, katakana, half-width and full-width forms are one word (`りんご` = `リンゴ` = `ﾘﾝｺﾞ`, `ＵＳＢ` = `usb`, `コーヒー` with the prolonged sound mark).
  Kanji and kana spellings of one word (`林檎`, `りんご`) are not folded: use a [synonym group](configuration.md#synonyms) (`['林檎', 'りんご', 'リンゴ']`;
  synonyms match whole words, not parts of a run, and compare the letters as written).
- `cjk` keeps Han characters as written (a Japanese `国` is not changed). A reading (`ヤマダ` for `山田`) needs a dictionary: not part of the fold.
- Measured (36 designed queries, 24 documents): every expected document found; 14 judged queries: recall 1.00, precision 0.82.
- Highlighting marks the original characters (`ＵＳＢ` stays full-width); a Latin word is marked as a word or word prefix only (`pan` marks `Panasonic`, not the end of `Japan`), and never inside HTML tags or entities; a decomposed voiced mark that cannot be mapped back gives a snippet without marks.

### Chinese (`analyzer: cjk_zh`)

- Traditional Han characters are folded to the simplified ones with a table of 2 848 characters generated from ICU 75.1 "Traditional-Simplified"
  (CLDR data, Unicode License v3, notice in [NOTICE](../NOTICE); `tools/gen-cjk-table.php` regenerates it). The table is canonical (folding twice equals folding once: the cycle `苎`/`苧` is left out) and leaves out three over-merges ICU makes, `俱`, `著` and `藉`, which are valid simplified characters of their own. It is one to one and ignores context: `髮` and `發` both become `发`
  (`头发` finds `頭髮`, and `发` alone finds both). So `學習漢語` finds `学习汉语` and the other way round, `臺北` finds `台北`.
- Vocabulary that differs between regions (`软件` and `軟體`, `计算机` and `電腦`) is not folded: use synonyms.
- Completion offers the words as they were stored, so a traditional spelling completes to the traditional word.
- Typo tolerance (trigram based) is weak for Han text: one wrong character in a five-character word was found, in a four-character word and in another
  five-character word it was not, and words of two characters are never typo-searched (`min_length` 3). Do not rely on it.
- Measured (26 designed queries, 22 documents): every expected document found; 15 judged queries: recall 1.00, precision 0.84.

### Korean

- Particles and endings attached to a word are normal: `서울` finds `서울에`, `서울의`, `서울시청`; a query with a particle (`문법을`) finds only text that has it by an exact match (typo tolerance can still reach a close form, as the demo's Languages page shows),
  so search the stem (`문법`). A one-syllable query is a prefix (`서`).
- Typo tolerance compares jamo, not syllables: in the typo path every syllable is split into its jamo (`서` is `ㅅㅓ`), so one wrong jamo is a small
  difference, not a wrong syllable. Measured trigram similarity (`word_similarity`, 1.0 is equal) typed against the intended text: `서욷` for `서울` 0.33
  by syllables, 0.67 by jamo; `한구어` for `한국어` 0.25 and 0.63; `대한민곡` for `대한민국` 0.60 and 0.75; unrelated text stays at 0.00 to 0.10. In the test corpus all
  six misspelt words of three or more syllables were found and nothing else. Words of two syllables are not typo-searched (`min_length` 3; lower it to search them).
- Completion works at jamo level too: `서울시ㅊ` (a syllable still being typed) completes to `서울시청`. Words are shown as syllables again.
- A space separates words, so Hangul keeps its spaces (unlike Han and kana).
- Measured (22 designed queries, 16 documents): every expected document found; 14 judged queries: recall 1.00, precision 0.82.

### Japanese: what to expect (work in progress)

Japanese search here is a first, honest version, and we are still working on it. `cjk` cuts an unspaced run into overlapping two-character tokens; it has **no word
segmentation** (分かち書き), no dictionary and no morphology. What that means in practice:

- Common words are found well, also inside longer runs; synonyms work and are the way to join kanji and kana spellings or different words for one thing.
- Short words (one or two characters) and words that happen to share two characters with another word give weaker precision than a segmenter would.
- Inflection and compounds are not dictionary based; a different form of a word can be missed, a glued neighbour can be matched.
- Measured so far: 36 designed queries recall 1.00, precision 0.82 on a small corpus, and 4 of the 74 Japanese pairs of the [review kit](review-kits/cjk-review-kit.md) differ
  from the ideal answer. No real-text corpus has been measured yet.

Planned for 1.3.0: a measurement on a real Japanese corpus (bigram against a segmenter) and an optional, pluggable segmenter (a Sudachi or MeCab style dictionary),
off by default. Native-speaker review of the kit is under way; feedback is welcome.

### What is not verified

No native speaker has reviewed the results (a [review kit](review-kits/cjk-review-kit.md) is ready for one). Open questions: whether bigram hits feel acceptable for product and person search, how Korean endings
(`-에서`, `-이다`) and compounds behave on real text, Chinese vocabulary differences between regions, and how highlights look. The numbers above are
from small corpora written for the tests, not from real text. Supplementary-plane ideographs (rare kanji above U+FFFF), Hangul compatibility and
extended jamo are not tokenised as CJK.

### Other things to know

- The index is bigger (about two tokens per character) and building it is slower (the tokens come from a SQL function); the tsvector of 100 000 rows of
  80 random characters took 11 seconds to build and 106 MB in a measurement on PostgreSQL 17.
- Completion (`complete()`) and "did you mean" work on the words between spaces and punctuation, which for unspaced text are whole runs: they complete
  a title prefix, not a word inside a sentence.
- Needs PostgreSQL 13 or later (`normalize()`) and a UTF-8 database. `ext-intl` is optional on the PHP side: with it the search words are folded exactly
  as the stored text is (`composer suggest`; `fuzzphony:doctor` says whether it is loaded); without it a width-form approximation is used.
- Record linkage: `fold: cjk` (or `fold: cjk_zh`) on a text comparator (`person_name`, `company_name`, `place`, `string`, `exact`) folds both values and
  compares them with and without the spaces, so `山田 太郎` = `山田太郎`, `김 철수` = `김철수`, `やまだ たろう` = `ヤマダタロウ`, `太郎 山田` is the same
  tokens in another order. A kanji name and its reading (`山田` and `ヤマダ`) are different strings; there is no `ja` locale pack (honorifics, readings) yet.
