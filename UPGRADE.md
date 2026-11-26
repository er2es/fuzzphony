# Upgrading

1.0 is the baseline: install with `bin/console fuzzphony:schema --apply`, then `bin/console fuzzphony:reindex`, and check with
`bin/console fuzzphony:doctor`. The [CHANGELOG](CHANGELOG.md) lists the changes per release. Restart long-running processes (workers,
RoadRunner, FrankenPHP) after an apply: the engine looks some catalog facts up once per process.

## Unreleased

Composite ids and watch keys are additive: nothing to do for an existing index (single-id indexes generate the same SQL as before). `fuzzphony:schema`,
`reindex` and `doctor` with no index configured now exit with code 0 (they threw before).

- An application role that writes tables watched by a `trigger_level: row` queue index (or a composite-keyed queue index) needs
  `SELECT (index_name, doc_id)` on `fuzzphony_queue`: run `bin/console fuzzphony:schema --dump-grants --role=search --to=<role>` again and apply it.
- `ManyValues::$key` and `$id` are typed `string|list<string>` now (a list for an index with a composite id). Code that reads them as `string`
  (a custom exporter, a static-analysis-typed reader) should use `keyColumns()` / `idColumns()`, which always return a list.
