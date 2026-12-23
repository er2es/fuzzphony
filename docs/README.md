# Documentation

This folder is in the Git repository, not in the Composer package (`composer require fuzzphony/fuzzphony` installs just `src/`).

Fuzzphony is a small, relevant alternative to Elasticsearch and Meilisearch for applications that already run PostgreSQL: the
index lives in the same database (consistent, no dual write), authorization is built in, and it is fast and small.

The [README](../README.md) says what Fuzzphony is, how to install it and shows a first search; the pages below go deeper. A CI check keeps these links working.
Reading order: the README, then [Index definitions](configuration.md), then [Searching](searching.md), then what your project needs.

## Getting started

- [README](../README.md#install): requirements, install, the Symfony quick start, the query syntax in brief.
- [Index definitions](configuration.md): describe what to search (attributes, YAML or the builder; joins, several tables, several indexes), set up the bundle, build the index.
- [Searching](searching.md): run a search; typo tolerance, synonyms, "did you mean", facets, empty-result relaxation.
- [Migrating from `LIKE`](migrating-from-like.md): move a `WHERE name ILIKE '%mouse%'` search over, and what you give up.

## Concepts

- [Ranking and thresholds](ranking.md): how a hit is scored, ranking per use case, what decides a match.
- [Languages](languages.md): stemming, stop words, accents, covered languages.
- [Review kits](review-kits/cjk-review-kit.md): tasks for native speakers, the [CJK search](review-kits/cjk-review-kit.md) and the [Hungarian place gazetteer](review-kits/hu-gazetteer-review-kit.md).
- [Keeping the index in sync](sync.md): sync modes, triggers, `TRUNCATE`, reindexing, Messenger.
- [Multi-tenancy](multi-tenancy.md): a search never returns another tenant's rows.

## Guides and recipes

- [EasyAdmin](easyadmin.md): the search box of your admin lists, with one line of configuration.
- [Admin panel](recipes/admin-panel.md): a typo-tolerant search filter on an API Platform collection.
- [Shop](recipes/shop.md): search-as-you-type, facets with counts, synonyms, boosts, products and categories in one list.
- [Multi-tenant SaaS](recipes/multi-tenant-saas.md): tenant isolation, field authorization, a rate limit, a search log with per-customer reports.
- [Record linkage](recipes/record-linkage.md): find the duplicates in an ERP customer table (optional, experimental).
- [Integrations](integrations.md): Doctrine, API Platform, Symfony UX Live Component, Messenger.
- [Screenshots](screenshots.md): the demo.

## Reference

- [Console commands](commands.md): every `fuzzphony:*` command and option, the doctor, the wizard.
- [Search log and analytics](analytics.md): logging, redaction, most-searched and zero-result reports, purging.
- [Security](security.md): who may search, how often, which fields a viewer may search and see.
- [Database roles and grants](roles.md): search, worker and admin roles, the privilege matrix, `fuzzphony:schema --dump-grants`, the doctor's privilege check.
- [Observability](observability.md): metrics and how to wire them (Prometheus, the bundle, a `/metrics` endpoint).
- [Architecture](architecture.md): the layers and the public API.
- [Known limitations](limitations.md): what Fuzzphony does not do, or does less well than expected.
- [Tuning `limits.candidates`](tuning-candidate-limit.md): what to set for long indexed texts, with numbers.
- [Benchmarks](benchmarks.md): comparison with a naive `ILIKE`, and how to measure it yourself.
- [Design decisions (ADRs)](adr/): why it is built this way.
- [Grafana dashboard](grafana/README.md): a sample dashboard for the Prometheus metrics.
- [Roadmap](roadmap.md): what each version shipped and what may come.

## Operations

- Sync and reindexing: [sync](sync.md), [console commands](commands.md).
- Monitoring: [Observability](observability.md), [Grafana dashboard](grafana/README.md).
- Access and privacy: [Security](security.md), [the search log](analytics.md), [security policy](../SECURITY.md) for reporting a vulnerability.
- Runtime: [Production runtime checklist](production.md) (OPcache, connections, PostgreSQL `jit`, worker batch size).
- Record linkage (experimental): [Record linkage](linkage.md), [keeping it fresh](linkage-freshness.md), [personal data](linkage-privacy.md).
- Capacity: [Benchmarks](benchmarks.md), [Known limitations](limitations.md).
- Upgrading: [UPGRADE.md](../UPGRADE.md) for the steps, the [CHANGELOG](../CHANGELOG.md) for each release's contents.
- Contributing: [CONTRIBUTING.md](../CONTRIBUTING.md).
