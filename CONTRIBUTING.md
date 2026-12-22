# Contributing

Rules that keep Fuzzphony predictable:

1. **User input never throws, developer mistakes always do.** Search text degrades with warnings; bad definitions and filters fail fast with a message that says how to fix them.
2. **No SQL built from user input.** Values are bound; identifiers come from validated definitions.
3. **Every engine passes `tests/Conformance`.** New behaviour starts as a conformance test.
4. **Every doctor check has a fix.**
5. Record non-obvious design decisions as an ADR in `docs/adr`.
6. **One Composer package.** `src/Core`, `src/Engine/Postgres`, `src/Bridge/Doctrine` and `src/Bundle` are layers of `fuzzphony/fuzzphony` ([architecture](docs/architecture.md)), not packages: add dependencies and `suggest` entries to the root `composer.json` only.

## Running the checks

The integration tests need PostgreSQL 15+ with `pg_trgm` and `unaccent`; the root `docker-compose.yml` starts one on port 5432 with a database `fuzzphony_test`.

```bash
docker compose up -d          # FUZZPHONY_TEST_PORT=55432 docker compose up -d if a local PostgreSQL holds 5432
composer install
composer test:db              # the whole suite against that database (FUZZPHONY_TEST_PORT=... for another port)
composer test:db -- --exclude-group slow   # the quick run: skips the slow sweep tests (the CI runs them on one leg)
composer test:parallel        # the quick run on 4 processes (paratest, each with its own database {dbname}_t1 ..., so the role needs CREATEDB)
```

A parallel run shares nothing between workers except what you give them. Roles in the tests are named per worker (`PostgresTestCase::role()`), a child PHP process gets the worker's DSN (`PostgresTestCase::childEnv()`). Two ways to isolate the databases:

- one database per worker on one server (the default of `composer test:parallel`): fast to set up, but a snapshot's `xmin` is cluster-wide, so a transaction open in one worker delays the change-log drain in another and queue-sync tests fail at random. Use it for the unit-heavy parts or a quick look, not as a verdict;
- one server per worker: set `FUZZPHONY_TEST_PORT_BASE=5440` and start servers on 5441, 5442, ... (each with the test database); worker N connects to port base + N. This is what every test job of CI does (`tools/ci-pg-servers.sh <version>` starts the four in-memory servers, then `paratest --processes=4`; the coverage leg too, with the clover files merged) and the way to get a reliable parallel run: all 5166 tests green on 4 servers, about half the serial time.

A test must not depend on what another test left behind. The CI job `random-order` (not required for a merge) runs the suite without the slow group in a random order and prints its seed in the log; reproduce a failure with `composer test:db -- --order-by=random --random-order-seed=<seed>` (add `--filter` or a single class to narrow it down, or `vendor/bin/paratest --processes=4 --order-by=random --random-order-seed=<seed>` on the four servers). Fix the test (own tenant, fresh run, count deltas), not the order.

Optionally `FUZZPHONY_TEST_TEMPLATE=<db>` makes the per-worker databases clones of a prepared database.

```bash
composer qa                   # php-cs-fixer (PER-CS 2.0), PHPStan (level max + strict rules), unit tests
deptrac analyse --config-file=deptrac.yaml   # the layer rules (docs/architecture.md); install once: composer global require deptrac/deptrac
```

`composer test` and `composer qa` run the unit tests only. Without `FUZZPHONY_TEST_DSN` (which `composer test:db` builds from `FUZZPHONY_TEST_PORT`, default 5432) the integration tests are skipped, and a skipped test looks green: read the summary
for "skipped". The whole suite takes a few minutes, mostly the `#[Group('slow')]` tests (independence sweeps over thousands of
rows); one CI leg runs them with coverage. CI also runs PHP 8.4 / 8.5 / 8.6, PostgreSQL 15 to 18, Symfony 7.4 LTS / 8.1 / 8.2 (8.3 in development, as an early warning) and the lowest allowed dependencies.

The integration tests drop and recreate tables, so `PostgresTestCase::dsn()` refuses a database whose name doesn't contain "test" (case-insensitive substring; a DSN without `dbname=` is refused too). This is a hard failure, not a skip, and it stops `FUZZPHONY_TEST_DSN` from being pointed at a real database.

### Mutation testing

`composer mutation` runs [Infection](https://infection.github.io) with pcov coverage against `src/`; it needs the same `FUZZPHONY_TEST_DSN` as the tests. The Mutation Score Indicator (MSI) is
the share of mutants the suite kills, not just covers: a low MSI next to 100% line coverage means the tests run the code but don't assert on it. It runs multi-threaded
(`--threads=max`); each worker (`TEST_TOKEN=1, 2, ...`) gets its own `{dbname}_t{TEST_TOKEN}` database, created on first use
(`PostgresTestCase::dsn()`); without `TEST_TOKEN` nothing changes. Without pcov in your local PHP (the Windows builds have none), run it in a `php:8.4-cli` container
with `pdo_pgsql` and `pcov` next to the test database. There is no CI gate on the MSI yet; see [docs/roadmap.md](docs/roadmap.md#mutation-testing).

CI mutates only the changed lines of a pull request (`.github/workflows/mutation.yml`). The full run over `src/` (about 23,600 mutants,
about 2.7 hours locally) is done by the maintainer once per release. The README badge reads `mutation.json` on the `badges`
branch, a [shields.io endpoint file](https://shields.io/badges/endpoint-badge) `{"schemaVersion":1,"label":"mutation score","message":"92%","color":"brightgreen"}`
(MSI = killed / (killed + escaped) of the run's `summary-log.txt`; green from 90%); to refresh it, commit the new value to that branch.

## Pull requests

- `main` is protected: every change, the maintainer's too, lands through a pull request once the `ci-ok` check (all CI jobs) is green.
- One topic per pull request, with tests. Fix php-cs-fixer findings with `composer cs:fix`.
- Cover the code you add: the goal is 100% line coverage of `src/`; Codecov reports each pull request's changes; CI fails below 90% in total.
- Make the tests catch bugs: assert results, boundaries and callback arguments. The `mutation / diff` check mutates the changed lines; fix the escaped mutants it reports in the same pull request.
- Add a line to `## [Unreleased]` in [CHANGELOG.md](CHANGELOG.md) under Added, Changed, Fixed or Breaking.
- The `docs-links` CI job checks relative links, `#anchors` and absolute links to this repository in every `*.md` file (other sites are not checked). Run `php tools/check-docs-links.php` before you push when you rename or move a file, a page or a heading.
- Every ```php block in the README and `docs/` must parse (`DocSnippetsSyntaxTest`); a block that is a piece on purpose (an
  attribute, a method chain) has `<!-- fragment -->` on the line before it. Code that must also run is marked `<!-- tested: ... -->` (see `tests/Recipes`).
- Commit messages are short imperative sentences that say why ("Fix the fuzzy branch ignoring nested negations"), with detail in the body when it helps.

## Backward compatibility

Fuzzphony follows [Semantic Versioning](https://semver.org/) from 1.0 (earlier breaking changes are in the CHANGELOG):

- **Covered** (the public API): the classes listed in [docs/architecture.md](docs/architecture.md#public-api) (and `tests/Unit/PublicApiTest.php`) with their public methods, properties and constants not tagged `@internal`; the bundle's configuration keys; console command names and options.
- **Not covered**: everything tagged `@internal` (every other class), protected/private members, exception message texts, generated SQL and database object names (`fuzzphony:schema` keeps them current), and command output meant for humans.
- **Patch** releases fix bugs only; a breaking change is made only in a minor release and is listed under **Breaking** in the CHANGELOG and UPGRADE.md. This was not always so: 1.1.8, a patch release, renamed public experimental record-linkage types and made the linkage pepper required (see UPGRADE.md, 1.1.8). Record linkage was experimental, and the pepper change was a data-protection fix, but it should have been a minor; it will not happen again, and a data-protection or security fix that cannot be made without a break is announced the same way and shipped in the next minor. **Minor** releases add features, deprecate, and may raise the minimum PHP, PostgreSQL or
  Symfony version. **Major** releases remove what was deprecated.
- **Deprecation**: the old way keeps working for at least one minor release and gets `#[\Deprecated]` (a config key: `setDeprecated()`; a command option: a warning in its output) naming the replacement, a **Deprecated** CHANGELOG entry and an UPGRADE.md step. It is removed only in the next major.
- **BC check**: `php tools/bc-check.php` (required CI job `bc`) diffs the public list, the configuration tree and the console commands with `tests/bc-baseline.json`; a removal or narrowing (method, parameter type, return type, constant, enum case, config key, command option) fails, an addition passes, experimental record linkage only warns. A deliberate break is waived in `bc-allowed.json` (`{"id": "<line the check prints>", "reason": "..."}`) together with a CHANGELOG entry. The baseline is regenerated with `php tools/bc-check.php --write` when a release is prepared.
- A new class is `@internal` unless it is added to that list (and to `tests/Unit/PublicApiTest.php`).
- **Experimental**: record linkage (the `fuzzphony.linkage.*` configuration keys, the `fuzzphony:linkage:*` commands and the types below) is
  outside this promise until a minor release declares it stable; it may change in any minor. Exactly these types are public and tagged
  `@experimental` (listed under "Record linkage" in [docs/architecture.md](docs/architecture.md#public-api)): `AsLinkProfile`, `LinkProfile`,
  `Definition\Comparator`, `ProfileDefinition`, `Definition\Rule`, `Linker` (with `explain()` and `activeWeights()`), `LinkQuery`, `LinkResult`, `Candidate`,
  `FieldComparison`, `Verdict`, `MatchThresholds`, `LinkExplanation`, `LinkWeights`, `LinkageNotTrained`, `LinkAuthorizer`, `WeightsProvider` and the review types `ClusterInfo`, `ReviewDecision`, `DecisionOutcome`, `MembershipStep`, `MembershipTrail`, `ReviewPage`, `ReviewPair` and the data-protection results `ErasureReport`, `SubjectReport`.
  Everything else in `Fuzzphony\RecordLinkage` (training, weights storage, dedupe, parsing, comparators) stays `@internal`.

## Releasing

For the maintainer; a release is a pull request first.

1. Move `## [Unreleased]` in [CHANGELOG.md](CHANGELOG.md) to `## [x.y.z] - date`, add a fresh empty `[Unreleased]`, and update the
   compare links at the bottom (`tests/Unit/ChangelogFooterTest.php` fails when a heading has no link or `[Unreleased]` compares from an older tag); check that [UPGRADE.md](UPGRADE.md) has the step from the previous version.
2. Open the pull request, wait for `ci-ok`, merge it.
3. Tag the merge commit (`git tag -s vX.Y.Z`, `git push origin vX.Y.Z`) and run `gh release create vX.Y.Z` with the CHANGELOG
   section as the notes.
4. Packagist picks the tag up through its GitHub hook; check that the new version appears there.

## Security

Please report vulnerabilities privately, see [SECURITY.md](SECURITY.md).

SQL text is built from typed pieces only (`Sql\Ident` for identifiers, `Sql\Op` for operators, bound parameters for values); `tests/Unit/SqlHygieneTest.php` counts string-typed values in SQL per file against `tests/Fixtures/sql-hygiene-baseline.json`. When you remove an offender, run `php tools/sql-hygiene-baseline.php --write`.
