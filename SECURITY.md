# Security policy

## Supported versions

Security fixes are released for the latest minor version only.

| Version | Supported |
|---|---|
| 1.x | yes (the latest minor) |
| < 1.0 | no |

## Reporting a vulnerability

Please **do not open a public issue**. Report it privately through
[GitHub's private vulnerability reporting](https://github.com/er2es/fuzzphony/security/advisories/new)
with a description, the affected version and, if you can, a minimal reproduction.

You can expect an acknowledgement within a week. Once a fix is available it is released as a
patch version and published as a GitHub security advisory, crediting you unless you prefer
otherwise.

## Verifying a release

Every release carries a source tarball, a `SHA256SUMS` file and a signed build provenance attestation (Sigstore, keyless, made by
`.github/workflows/release.yml` with the repository's own `GITHUB_TOKEN`). Check a download with
`sha256sum -c SHA256SUMS` and `gh attestation verify fuzzphony-<version>.tar.gz --repo er2es/fuzzphony`. Composer installs from the
tag itself and does not need the files.

## Scope and trust model

- **Search input is untrusted.** Search text, filter values and tenant values are parsed and
  bound as parameters. Anything that lets search input change the generated SQL is a
  vulnerability.
- **Index definitions are trusted developer input.** The source query given to `fromQuery()`,
  the SQL given to `watch()`, and index, field and filter names come from your code or
  configuration and are embedded in generated SQL and trigger functions. Never build them from
  user input.
- **Output you render.** Highlights (`Hit::$highlights`) are HTML-escaped with `<mark>` tags.
  Warnings (`SearchResult::$warnings`) and `SearchResult::$interpretedAs` are plain text that may
  contain the user's own words: escape them when you render them as HTML.
- **The vocabulary of "did you mean"** is the words of the whole index (see
  [Did you mean](docs/searching.md#did-you-mean)), so a suggestion does not respect a search's filters.
  A tenant-scoped index never suggests anything; for other visibility filters, set `did_you_mean: false`
  where the existence of a word is itself secret.
- **Cost.** Search input is bounded by the `max_query_length`, `max_terms` and `candidate_limit`
  thresholds. Also set a PostgreSQL `statement_timeout` for the application's database role.
- **Authorization is part of the trust model since 0.9.** A field a viewer may not see (`granted`) is not matched, ranked,
  highlighted, counted or suggested from, and a tenant-scoped index needs a tenant: a way around either is a vulnerability. What
  it does not hide is documented (a hidden field's existence, timing, row-level access, filters and facets): see
  [Security](docs/security.md#the-limits-stated-honestly).
- **The search log** (opt-in) stores what visitors typed. Redact it (`search_log.redact`), set a retention and keep the table's
  privileges as narrow as the rest of the schema: see [Search log and analytics](docs/analytics.md).
  - **A per-user search history and the client IP are personal data.** What to redact, how long to keep it, who may read the
    report and how a masked IPv4 or IPv6 address differs: [Privacy: the log is personal data](docs/analytics.md#privacy-the-log-is-personal-data)
    and [The client IP](docs/analytics.md#the-client-ip). `search_log.ip` is `off` by default.
- **The demo** (`demo/`) is a local showcase, not a production template. It exposes the SQL and
  query plans of every search on purpose.
