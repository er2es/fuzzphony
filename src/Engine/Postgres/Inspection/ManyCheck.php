<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Inspection;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\FieldDefinition;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\ManyRank;
use Fuzzphony\Core\Definition\ManyValues;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\SameRow;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\Types;
use Fuzzphony\Engine\Postgres\Sql\KeySql;
use Fuzzphony\Engine\Postgres\Sql\Sql;

/**
 * @internal The doctor's "Values" checks of an index with several values per document (many): the values table exists, each child table
 * can be read, no document has more values than the limit (they are not indexed: no silent truncation) and the values table holds the
 * rows the child table says it should. Messages count documents and rows; they never name an id or print a value.
 */
final readonly class ManyCheck
{
    /** Above this many child rows (estimated) the full count waits for --deep. */
    private const int CHEAP_ROWS = 1_000_000;

    public function __construct(private Connection $connection, private Names $names) {}

    /** @return list<Check> */
    public function check(IndexDefinition $index, bool $sidecarExists, bool $deep): array
    {
        $checks = [];
        $valuesExists = $this->connection->fetchValue('SELECT to_regclass(:t) IS NOT NULL', ['t' => $this->names->values($index)]) === true;
        if ($index->manyFields() !== [] && !$valuesExists) {
            $checks[] = Check::error('Values table', sprintf('Table %s does not exist: documents cannot be rewritten with their several values.', $this->names->values($index)), 'bin/console fuzzphony:schema --apply');
        }
        if ($valuesExists) {
            array_push($checks, ...$this->rankingChecks($index));
            array_push($checks, ...$this->sameRowChecks($index));
        }
        foreach ([...$index->manyFields(), ...$index->manyFilters()] as $one) {
            $many = $one->many;
            if (!$many instanceof ManyValues) {
                // manyFields() and manyFilters() only hold fields with many
                continue; // @codeCoverageIgnore
            }
            $isField = $one instanceof FieldDefinition;
            $label = sprintf('Values %s "%s"', $isField ? 'field' : 'filter', $one->name);
            $keyColumns = implode(', ', array_map(Sql::ident(...), $many->keyColumns()));
            try {
                $this->connection->execute(sprintf('SELECT %s, %s, %s FROM %s LIMIT 0', $keyColumns, Sql::ident($many->column), implode(', ', array_map(Sql::ident(...), $many->idColumns())), Sql::ident($many->from)));
            } catch (\Throwable) {
                $checks[] = Check::error($label, sprintf('The child table "%s" or one of its columns (%s, %s, %s) cannot be read.', $many->from, ManyValues::label($many->key), $many->column, ManyValues::label($many->id)));

                continue;
            }
            if (!$this->hasKeyIndex($many)) {
                $checks[] = Check::warning($label, sprintf('The child table "%1$s" has no index that starts with "%2$s": every refresh of a document (and every reindex batch) scans the whole table.', $many->from, ManyValues::label($many->key)), sprintf('CREATE INDEX ON %s (%s);', Sql::ident($many->from), $keyColumns));
            }
            if (!$sidecarExists) {
                continue;
            }
            $estimate = Coerce::int($this->connection->fetchValue('SELECT greatest(reltuples, 0)::bigint FROM pg_class WHERE oid = to_regclass(:t)', ['t' => $many->from]));
            if (!$deep && $estimate > self::CHEAP_ROWS) {
                $checks[] = Check::skipped($label, 'The child table is big; run with --deep to count the documents over the limit and the rows of the values table.');

                continue;
            }
            $key = $index->compositeKey();
            $row = $this->connection->fetchAll($key === null ? sprintf(
                'SELECT count(*) FILTER (WHERE g.n > %1$d) AS over, coalesce(sum(least(g.n, %1$d)), 0)::bigint AS expected FROM (SELECT c.%2$s AS k, count(*) AS n FROM %3$s AS c WHERE c.%4$s IS NOT NULL GROUP BY c.%2$s) AS g WHERE EXISTS (SELECT 1 FROM %5$s AS s WHERE s.id = g.k::%6$s)',
                $many->limit,
                Sql::ident($many->keyColumns()[0]),
                Sql::ident($many->from),
                Sql::ident($many->column),
                $this->names->sidecar($index),
                Types::id($index->idType),
            ) : sprintf(
                // a composite id: grouped by the child's key columns, the document found by their text key
                'SELECT count(*) FILTER (WHERE g.n > %1$d) AS over, coalesce(sum(least(g.n, %1$d)), 0)::bigint AS expected FROM (SELECT %2$s, count(*) AS n FROM %3$s AS c WHERE c.%4$s IS NOT NULL GROUP BY %5$s) AS g WHERE EXISTS (SELECT 1 FROM %6$s AS s WHERE s.id = %7$s)',
                $many->limit,
                implode(', ', array_map(static fn(string $c, int $i): string => sprintf('c.%s AS k%d', Sql::ident($c), $i), $many->keyColumns(), array_keys($many->keyColumns()))),
                Sql::ident($many->from),
                Sql::ident($many->column),
                $keyColumns,
                $this->names->sidecar($index),
                KeySql::encode($key, array_map(static fn(int $i): string => 'g.k' . $i, array_keys($many->keyColumns()))),
            ))[0] ?? ['over' => 0, 'expected' => 0];
            $over = Coerce::int($row['over']);
            if ($over > 0) {
                $checks[] = Check::warning($label, sprintf('%d document(s) have more than %d values in "%s": only the first %d (by value, then "%s") are indexed.', $over, $many->limit, $many->from, $many->limit, ManyValues::label($many->id)), 'Raise the limit (many: { limit: N }) and reindex, or accept the cut.');
            }
            if ($isField && $valuesExists) {
                $actual = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE field = :field', $this->names->values($index)), ['field' => $one->name]));
                $expected = Coerce::int($row['expected']);
                if ($actual !== $expected) {
                    $checks[] = Check::warning($label, sprintf('The values table holds %d row(s) for it, the child table says %d: the values are out of date.', $actual, $expected), sprintf('bin/console fuzzphony:reindex %s', $index->name));
                } elseif ($over === 0) {
                    $checks[] = Check::ok($label, sprintf('%d value(s), none over the limit of %d', $actual, $many->limit));
                }
            } elseif ($over === 0) {
                $checks[] = Check::ok($label, sprintf('none over the limit of %d', $many->limit));
            }
        }

        return $checks;
    }

    /**
     * "Values ranking" of each field declared `rank: best`: its partial GIN index on the values table must exist and be valid (an error with the fix
     * otherwise); one that no declared field expects is a warning; the size is reported.
     *
     * @return list<Check>
     */
    private function rankingChecks(IndexDefinition $index): array
    {
        $checks = [];
        $expected = [];
        foreach ($index->manyBestFields() as $field) {
            $label = sprintf('Values ranking "%s"', $field->name);
            $name = $this->names->valuesBestIndexName($index, $field->name);
            $expected[] = $name;
            $row = $this->connection->fetchAll(
                'SELECT i.indisvalid AS valid, pg_relation_size(i.indexrelid) AS bytes FROM pg_index AS i WHERE i.indexrelid = to_regclass(:i) AND i.indrelid = to_regclass(:t)',
                ['i' => Sql::ident($this->names->schema . '.' . $name), 't' => $this->names->values($index)],
            )[0] ?? null;
            if ($row === null || $row['valid'] !== true) {
                $checks[] = Check::error($label, sprintf('The index %s of the values table is %s: a "rank: best" field cannot rank by its best value without it.', $name, $row === null ? 'missing' : 'not valid (an interrupted build)'), 'bin/console fuzzphony:schema --apply');

                continue;
            }
            $checks[] = Check::ok($label, sprintf('index %s present, %s', $name, self::size(Coerce::int($row['bytes']))));
            array_push($checks, ...$this->unknownCounts($index, $field->name, $label));
            array_push($checks, ...$this->wrongCounts($index, $field, $label));
        }
        $stale = array_map(Coerce::str(...), array_column($this->connection->fetchAll(
            'SELECT c.relname FROM pg_index AS i JOIN pg_class AS c ON c.oid = i.indexrelid WHERE i.indrelid = to_regclass(:t) AND NOT i.indisprimary AND starts_with(c.relname, :p) ORDER BY c.relname',
            ['t' => $this->names->values($index), 'p' => substr($this->names->valuesName($index) . '_best_', 0, Names::MAX_IDENTIFIER_BYTES - 9)],
        ), 'relname'));
        foreach ($index->manyFields() as $field) {
            if ($field->many?->rank !== ManyRank::Best) {
                array_push($checks, ...$this->staleCount($index, $field->name));
            }
        }
        foreach (array_diff($stale, $expected) as $name) {
            $checks[] = Check::warning('Values ranking', sprintf('The index %s of the values table is not expected by any field with "rank: best": it costs writes for nothing.', $name), 'bin/console fuzzphony:schema --apply');
        }

        return $checks;
    }

    /**
     * Documents whose value count (Names::valueCountName()) is not known: written before the field was declared `rank: best`. They rank
     * correctly (their values are read) but miss the shortcut of a document with one value until a reindex writes the count.
     *
     * @return list<Check>
     */
    private function unknownCounts(IndexDefinition $index, string $field, string $label): array
    {
        $column = $this->names->valueCountName($field);
        $exists = $this->connection->fetchAll(
            'SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass(:t) AND attname = :c AND NOT attisdropped',
            ['t' => $this->names->sidecar($index), 'c' => $column],
        ) !== [];
        if (!$exists) {
            return []; // the sidecar columns check reports a missing column
        }
        $unknown = $this->connection->fetchAll(sprintf('SELECT 1 FROM %s WHERE %s IS NULL LIMIT 1', $this->names->sidecar($index), Sql::ident($column))) !== [];

        return $unknown ? [Check::warning($label, 'Some documents have no value count yet (written before "rank: best"): they rank correctly but read their values even when they have one; a reindex writes the count.', sprintf('bin/console fuzzphony:reindex %s', $index->name))] : [];
    }

    /**
     * The value count of a field that is not `rank: best` (any more): nothing maintains it, so it is stale and would be trusted if the field switched back.
     *
     * @return list<Check>
     */
    private function staleCount(IndexDefinition $index, string $field): array
    {
        $column = $this->names->valueCountName($field);
        $exists = $this->connection->fetchAll(
            'SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass(:t) AND attname = :c AND NOT attisdropped',
            ['t' => $this->names->sidecar($index), 'c' => $column],
        ) !== [];

        return $exists ? [Check::warning(sprintf('Values ranking "%s"', $field), sprintf('The column %s (the value count of a "rank: best" field) is still there although the field is not declared with it: nothing keeps it current, and switching back would trust stale counts (a wrong ranking).', $column), 'bin/console fuzzphony:schema --apply')] : [];
    }

    /**
     * A sample of the stored value counts against the values table: a count that differs is stale (it would pick the one-value shortcut or skip the per-value rank wrongly).
     *
     * @return list<Check>
     */
    private function wrongCounts(IndexDefinition $index, FieldDefinition $field, string $label): array
    {
        $many = $field->many;
        $column = $this->names->valueCountName($field->name);
        $exists = $many !== null && $this->connection->fetchAll(
            'SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass(:t) AND attname = :c AND NOT attisdropped',
            ['t' => $this->names->sidecar($index), 'c' => $column],
        ) !== [];
        if (!$exists) {
            return [];
        }
        $wrong = $this->connection->fetchAll(sprintf(
            'SELECT 1 FROM (SELECT id, %1$s AS n FROM %2$s WHERE %1$s IS NOT NULL LIMIT 500) AS s WHERE s.n <> (SELECT count(*) FROM %3$s AS v WHERE v.doc = s.id AND v.field = :f) LIMIT 1',
            Sql::ident($column),
            $this->names->sidecar($index),
            $this->names->values($index),
        ), ['f' => $field->name]) !== [];

        return $wrong ? [Check::warning($label, sprintf('The stored value counts (%s) of some documents differ from their values (stale, e.g. from a time the field was not "rank: best"): they would rank by the wrong shortcut.', $column), sprintf('bin/console fuzzphony:reindex %s', $index->name))] : [];
    }

    /**
     * "Same row" of each filter declared `same_row_as`: its column on the values table must exist (an error with the fix otherwise), and the
     * value rows of its field that do not know their filter value yet (NULL: written before the option) are counted: until a reindex they
     * match the filter value of any row of the document (today's document-level filter). A `fr_` column no filter expects is a warning.
     *
     * @return list<Check>
     */
    private function sameRowChecks(IndexDefinition $index): array
    {
        $checks = [];
        $present = array_map(Coerce::str(...), array_column($this->connection->fetchAll(
            "SELECT attname FROM pg_attribute WHERE attrelid = to_regclass(:t) AND attname ~ '^fr_' AND NOT attisdropped ORDER BY attname",
            ['t' => $this->names->values($index)],
        ), 'attname'));
        $expected = [];
        foreach (SameRow::filters($index) as $filter) {
            $field = (string) $filter->many?->sameRowAs;
            $label = sprintf('Same row "%s"', $filter->name);
            $expected[] = $column = $this->names->sameRowColumnName($filter);
            if (!in_array($column, $present, true)) {
                $checks[] = Check::error($label, sprintf('The values table has no column %s: a search in manyMatch(\'single\') keeps the document-level filter "%s" instead of holding it to the value of "%s" that holds the words.', $column, $filter->name, $field), 'bin/console fuzzphony:schema --apply');

                continue;
            }
            $unknown = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE field = :f AND %s IS NULL', $this->names->values($index), Sql::ident($column)), ['f' => $field]));
            $checks[] = $unknown > 0
                ? Check::warning($label, sprintf('%d value rows of "%s" do not know their "%s" yet (indexed before same_row_as): they match the %s of any %s until fuzzphony:reindex %s.', $unknown, $field, $filter->name, $filter->name, $field, $index->name), sprintf('bin/console fuzzphony:reindex %s', $index->name))
                : Check::ok($label, sprintf('every value row of "%s" knows its "%s"', $field, $filter->name));
        }
        foreach (array_diff($present, $expected) as $column) {
            $checks[] = Check::warning('Same row', sprintf('The column %s of the values table is not expected by any filter with "same_row_as": nothing keeps it current.', $column), 'bin/console fuzzphony:schema --apply');
        }

        return $checks;
    }

    private static function size(int $bytes): string
    {
        return $bytes >= 1_048_576 ? sprintf('%.1f MB', $bytes / 1_048_576) : sprintf('%d kB', (int) round($bytes / 1024));
    }

    /**
     * Whether a valid index of the child table serves the lookup of one document's values: its first N key columns (N = the number
     * of key columns) are exactly the key columns, in any order. The lookup is an equality on every key column, so the planner uses
     * such an index whatever the order of its leading columns; an index that starts with only some of them (or has another column
     * among its first N) does not count, nor do INCLUDE columns.
     */
    private function hasKeyIndex(ManyValues $many): bool
    {
        $keys = $many->keyColumns();

        return $this->connection->fetchValue(
            sprintf(
                'SELECT EXISTS (SELECT 1 FROM pg_index AS i WHERE i.indrelid = to_regclass(:t) AND i.indisvalid AND i.indnkeyatts >= %1$d AND (SELECT count(DISTINCT a.attname) FROM generate_series(0, %2$d) AS g(n) JOIN pg_attribute AS a ON a.attrelid = i.indrelid AND a.attnum = i.indkey[g.n] WHERE a.attname = ANY (CAST(:k AS text[]))) = %1$d)',
                count($keys),
                count($keys) - 1,
            ),
            ['t' => Sql::ident($many->from), 'k' => Sql::arrayLiteral($keys)],
        ) === true;
    }
}
