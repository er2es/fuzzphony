# Tuning `limits.candidates`

What to set when the indexed texts are long. Back to the [README](../README.md); the rule is in [Ranking](ranking.md#which-candidates-are-ranked).

## What it costs

A search ranks at most `limits.candidates` documents per branch (default 2000, max 10 000). Ranking one candidate costs the size of the text it reads, so the limit is a time budget:

- **Short texts** (names, titles, a few hundred characters): about 1 to 3 microseconds per scanned match for the strict branch (the larger figure with the index lookup of a very common word included) and about
  10 microseconds per typo candidate. The default is right; a common word on 200 000 products costs 35 to 45 ms
  ([Benchmarks](benchmarks.md#common-words)).
- **Long texts in a typo-tolerant field** (a description, an article body, a manual: thousands of words): every candidate that holds
  one is rechecked against the whole text, so the cost grows with the text, not with the number of documents. Measured on 3 000
  documents, 60 of them with a 17 000-word typo-tolerant field (one search for a word that every title has, `typo.mode: always`,
  median of 3, warm, local PostgreSQL):

| `limits.candidates` | `common` (exact word) | `comon` (typo) |
|---:|---:|---:|
| 2000 (default) | 3 800 ms | 4 400 ms |
| 500 | 950 ms | 1 100 ms |
| 100 | 200 ms | 230 ms |
| 20 | 17 ms | 9 ms |

  Time is nearly proportional to the limit: with the default, a very common word costs 2.7 to 4 s on such an index. A restricted viewer pays for the text it may see only; a hidden text does not move the limit ([Security](security.md#the-limits-stated-honestly)).

## What to set

1. **Measure first.** `explain()` (or `fuzzphony:search --explain --analyze`) shows the statement time; try the limits above with `->thresholds(['limits' => ['candidates' => 200]])` on your most common words.
2. **Do not make a long field typo-tolerant.** `fuzzy: true` keeps a trigram copy and rechecks it. Typo tolerance on title and name, full-text only on the description, usually suffices and costs nothing extra.
3. **Lower the limit for long typo-tolerant texts** (100 to 500 for texts of thousands of words), per index (`thresholds: { limits: { candidates: 200 } }`) or per query. Ranking stays exact for what is ranked (best candidates by the page's own sort key); only pages past the limit differ (`total` is `200+`; a page past it is still served, up to 10 000 hits, with `offset + limit` candidates).
4. **Keep the default** for names, titles and short descriptions, or when your common words are not common.
5. **Raise it** (up to 10 000) only when users page deep into a very common word and the texts are short; cost grows linearly.

A low limit does not hide the best match of a common word (exact title and repeated word come first), and a pager that follows `hasMore()` stops at the limit. If users need every match, offer a filter or a more specific query; `exactCounts()` counts every match for the total and facets without ranking more candidates, at the price of reading them.

A size-aware limit is planned for a later release; until then it is a setting.
