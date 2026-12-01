# Upgrading

1.0 is the baseline: install with `bin/console fuzzphony:schema --apply`, then `bin/console fuzzphony:reindex`, and check with
`bin/console fuzzphony:doctor`. The [CHANGELOG](CHANGELOG.md) lists the changes per release. Restart long-running processes (workers,
RoadRunner, FrankenPHP) after an apply: the engine looks some catalog facts up once per process.

## 1.1.2

Interactive `fuzzphony:wizard` runs now ask one extra question ("Set up record linkage for this index?", default no). A script that pipes
answers into the wizard must add an answer or use `--no-interaction`; the `--no-interaction` output is unchanged.

## 1.1.0

Record linkage is new, experimental and opt-in: nothing happens unless you configure `linkage:` (a container without it is byte-identical).
If you use it, run `bin/console fuzzphony:schema --apply`, train with `fuzzphony:linkage:train`, and set `fuzzphony.linkage.pepper` (a secret kept
outside the database) before you erase keys; see [docs/linkage.md](docs/linkage.md).

Composite ids and watch keys are additive: nothing to do for an existing index (single-id indexes generate the same SQL as before). `fuzzphony:schema`,
`reindex` and `doctor` with no index configured now exit with code 0 (they threw before).

- An application role that writes tables watched by a `trigger_level: row` queue index (or a composite-keyed queue index) needs
  `SELECT (index_name, doc_id)` on `fuzzphony_queue`: run `bin/console fuzzphony:schema --dump-grants --role=search --to=<role>` again and apply it.
- `ManyValues::$key` and `$id` are typed `string|list<string>` now (a list for an index with a composite id). Code that reads them as `string`
  (a custom exporter, a static-analysis-typed reader) should use `keyColumns()` / `idColumns()`, which always return a list.
