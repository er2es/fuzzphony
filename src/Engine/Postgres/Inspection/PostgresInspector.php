<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Inspection;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\Analyzer;
use Fuzzphony\Core\Definition\CompositeKey;
use Fuzzphony\Core\Definition\FilterType;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\TriggerLevel;
use Fuzzphony\Core\Definition\Watch;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Inspection\InspectionReport;
use Fuzzphony\Core\Inspection\InspectOptions;
use Fuzzphony\Core\Ranking\FuzzyMode;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\ColumnMap;
use Fuzzphony\Engine\Postgres\Schema\Fingerprint;
use Fuzzphony\Engine\Postgres\Schema\IndexRequirements;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\OpenClass;
use Fuzzphony\Engine\Postgres\Schema\PostgresSchemaGenerator;
use Fuzzphony\Engine\Postgres\Schema\SharedWatch;
use Fuzzphony\Engine\Postgres\Schema\Types;
use Fuzzphony\Engine\Postgres\Schema\WatchSql;
use Fuzzphony\Engine\Postgres\Sql\DocumentSql;
use Fuzzphony\Engine\Postgres\Sql\KeySql;
use Fuzzphony\Engine\Postgres\Sql\Sql;
use Fuzzphony\Engine\Postgres\VocabularyService;

/**
 * @internal "fuzzphony:doctor": verifies that the database matches the definition and says how to fix
 * what does not. Read-only (the probe view is temporary and dropped immediately).
 */
final readonly class PostgresInspector
{
    private const string APPLY = 'bin/console fuzzphony:schema --apply';

    private Names $names;

    public function __construct(
        private Connection $connection,
        private PostgresSchemaGenerator $schema,
        /** Whether the engine keeps a search log: only then is its table checked. */
        private bool $searchLog = false,
        private int $searchLogRetentionDays = 90,
    ) {
        $this->names = $schema->names();
    }

    /** @return list<Check> the functions of the cjk analyzer, and the PHP side of its fold */
    private function cjk(bool $zh): array
    {
        return [
            $this->function($this->names->cjkFoldFunction() . '(text)', 'CJK fold function'),
            $this->function($this->names->cjkTokensFunction() . '(text)', 'CJK tokens function'),
            $this->function($this->names->cjkJamoFunction() . '(text)', 'CJK jamo function'),
            ...($zh ? [$this->function($this->names->cjkFoldFunction(true) . '(text)', 'CJK fold function (cjk_zh)'), $this->function($this->names->cjkTokensFunction(true) . '(text)', 'CJK tokens function (cjk_zh)')] : []),
            $this->function($this->names->normFunction(true) . '(text)', 'CJK normaliser function'),
            extension_loaded('intl')
                ? Check::ok('CJK fold (PHP)', 'ext-intl is loaded: the search words are folded exactly as the stored text is (NFKC)')
                : Check::warning('CJK fold (PHP)', 'ext-intl is not loaded: the search words are folded by an approximation of NFKC (width forms only), which can differ from the stored text on rare characters. Install ext-intl.'),
        ];
    }

    public function inspect(IndexDefinition $index, InspectOptions $options): InspectionReport
    {
        $checks = [];
        $checks[] = $this->version();
        array_push($checks, ...$this->extensions($index));
        $checks[] = $this->textConfig($index);
        $checks[] = $this->function($this->names->normFunction() . '(text)', 'Normaliser function');
        if ($index->hasCjk()) {
            array_push($checks, ...$this->cjk($index->analyzer() === Analyzer::CjkZh));
        }

        $queryable = true;
        foreach ($index->isMultiSource() ? $index->sources : [null] as $one) {
            // a multi-source index: each source checked as a single-source one, its checks named after it
            $part = $one === null ? $index : $index->forSource($one);
            $partChecks = [];
            $partColumns = $this->sourceColumns($part, $partChecks);
            $queryable = $queryable && $partColumns !== null;
            if ($partColumns !== null) {
                array_push($partChecks, ...$this->sourceMapping($part, $partColumns));
            }
            if ($part->source->table !== null) {
                $partChecks[] = $this->sourceKey($part);
            }
            if ($partColumns !== null && $part->source->key !== null) {
                array_push($partChecks, ...$this->compositeKeyRows($part, $part->source->key, $options->deep));
            }
            if ($partColumns !== null) {
                array_push($partChecks, ...new WatchCoverage($this->connection, $this->names->schema)->check($part, $one?->name));
            }
            array_push($checks, ...($one === null ? $partChecks : array_map(static fn(Check $c): Check => new Check(sprintf('Source "%s": %s', $one->name, $c->name), $c->status, $c->message, $c->fix), $partChecks)));
        }

        $sidecarExists = $this->regclass($this->names->sidecar($index));
        if (!$sidecarExists) {
            $checks[] = Check::error('Sidecar table', sprintf('Table %s does not exist.', $this->names->sidecar($index)), self::APPLY);
        } else {
            array_push($checks, ...$this->sidecarColumns($index));
            array_push($checks, ...$this->sidecarIndexes($index));
            array_push($checks, ...$this->rebuild($index));
        }
        $checks[] = $this->function(
            sprintf('%s(%s[])', $this->names->refreshFunction($index), Types::id($index->idType)),
            'Refresh function',
        );
        $checks[] = $this->function(
            sprintf('%s(%s[])', $this->names->shadowRefreshFunction($index), Types::id($index->idType)),
            'Rebuild refresh function',
        );
        $checks[] = $this->function($this->names->trackFunction($index) . '()', 'Rebuild change log function');
        array_push($checks, ...$this->triggers($index));
        array_push($checks, ...$this->compositeWatchColumns($index));
        $checks[] = $this->queue($index, $options);
        if ($sidecarExists && $queryable) {
            $checks[] = $this->coverage($index, $options);
            $checks[] = $this->orphans($index, $options);
        }
        if ($sidecarExists && $index->hasFuzzy()) {
            $checks[] = $this->vocabulary($index, $options);
        }
        if ($index->hasMany()) {
            array_push($checks, ...new ManyCheck($this->connection, $this->names)->check($index, $sidecarExists, $options->deep));
        }
        array_push($checks, ...$this->configuration($index));
        array_push($checks, ...$this->tenantScoping($index));
        array_push($checks, ...$this->columnAwareFiltering($index));
        array_push($checks, ...$this->schemaVersion($index)); // earlier checks keep their order
        if ($this->searchLog) {
            $checks[] = $this->searchLog();
        }

        return new InspectionReport($index->name, $checks);
    }

    /**
     * The opt-in search log: its table exists, this role can read it, and nothing older than the retention is left in it.
     * Never a full count: the log can be big, so the age check is one indexed EXISTS (the index on "at").
     */
    private function searchLog(): Check
    {
        $table = $this->names->searchLog();
        if (!$this->regclass($table)) {
            return Check::error('Search log', sprintf('Table %s does not exist, so searches cannot be logged.', $table), self::APPLY);
        }
        // the role, only when it may not read the table (reading it would fail the whole report)
        $denied = $this->connection->fetchValue("SELECT current_user WHERE NOT has_table_privilege(:log, 'SELECT')", ['log' => $table]);
        if ($denied !== null) {
            $role = Coerce::str($denied);

            return Check::warning(
                'Search log',
                sprintf('Role %s cannot read %s (no SELECT privilege), so its age is unknown.', $role, $table),
                sprintf('GRANT SELECT ON %s TO %s;', $table, Sql::ident($role)),
            );
        }
        $missing = array_values(array_filter(['actor_ip', 'rescued'], fn(string $column): bool => !$this->hasColumn($table, $column)));
        if ($missing !== []) {
            return Check::error('Search log', sprintf('Table %s has no %s column: the schema is not up to date (missing: %s), and writing or reading the log fails.', $table, implode(' / ', $missing), implode(', ', $missing)), self::APPLY);
        }
        $stale = $this->connection->fetchValue(
            sprintf('SELECT EXISTS (SELECT 1 FROM %s WHERE at < now() - make_interval(days => :days))', $table),
            ['days' => $this->searchLogRetentionDays],
        );

        return $stale === true
            ? Check::warning('Search log', sprintf('Rows older than the %d days of retention are still in the table.', $this->searchLogRetentionDays), 'bin/console fuzzphony:search-log:purge')
            : Check::ok('Search log', 'Table exists, nothing older than the retention.');
    }

    /** The words "did you mean" suggests from: created by the schema, filled by a full reindex. */
    private function vocabulary(IndexDefinition $index, InspectOptions $options): Check
    {
        $table = $this->names->vocabulary($index);
        if (!$this->regclass($table)) {
            return Check::error('Vocabulary', sprintf('Table %s does not exist, so "did you mean" cannot suggest anything.', $table), self::APPLY);
        }
        // its two indexes: without them (or with an INVALID one an interrupted concurrent build left) every typo lookup reads the whole table
        $valid = [];
        foreach ($this->connection->fetchAll('SELECT c.relname, i.indisvalid FROM pg_index AS i JOIN pg_class AS c ON c.oid = i.indexrelid WHERE i.indrelid = to_regclass(:t)', ['t' => $table]) as $row) {
            $valid[Coerce::str($row['relname'])] = (bool) $row['indisvalid'];
        }
        foreach ([$this->names->vocabularyIndexName($index), $this->names->vocabularyPrefixIndexName($index)] as $name) {
            if (($valid[$name] ?? false) === false) {
                return Check::error('Vocabulary', sprintf('Index %s is %s, so typo lookups and suggestions read the whole vocabulary.', $name, array_key_exists($name, $valid) ? 'INVALID (an interrupted concurrent build)' : 'missing'), self::APPLY);
            }
        }
        $words = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s', $table)));

        if ($words === 0) {
            return Check::warning('Vocabulary', 'The vocabulary is empty, so "did you mean" has nothing to suggest from.', 'bin/console fuzzphony:reindex ' . $index->name . ' --vocabulary');
        }
        // words of deleted or changed documents stay in it until a rebuild; "did you mean" and completion offer them (erasure!). Reads every document: --deep only.
        $stale = $options->deep ? Coerce::int($this->connection->fetchValue(VocabularyService::staleCountSql($this->names, $index))) : 0;

        return $stale > 0
            ? Check::warning('Vocabulary', sprintf('%s words, %s of them in no indexed document any more (a deleted or changed document leaves its words; "did you mean" and completion still offer them).', number_format($words), number_format($stale)), 'bin/console fuzzphony:vocabulary:prune ' . $index->name)
            : Check::ok('Vocabulary', sprintf('%s words%s', number_format($words), $options->deep ? ', all in an indexed document' : ''));
    }

    /** @return list<Check> */
    private function schemaVersion(IndexDefinition $index): array
    {
        $exists = $this->regclass($this->names->meta());
        // the role, only when it may not read the table (reading it would fail the whole report)
        $denied = $exists
            ? $this->connection->fetchValue("SELECT current_user WHERE NOT has_table_privilege(:meta, 'SELECT')", ['meta' => $this->names->meta()])
            : null;
        if ($denied !== null) {
            $role = Coerce::str($denied);

            return [Check::warning(
                'Schema version',
                sprintf('Role %s cannot read %s (no SELECT privilege), so the version is unknown.', $role, $this->names->meta()),
                sprintf('GRANT SELECT ON %s TO %s;', $this->names->meta(), Sql::ident($role)),
            )];
        }
        $rows = [];
        if ($exists) {
            $found = $this->connection->fetchAll(
                sprintf("SELECT index_name, layout_version, definition_hash, documents_hash, library_version FROM %s WHERE index_name IN (:index, '*')", $this->names->meta()),
                ['index' => $index->name],
            );
            foreach ($found as $row) {
                $rows[Coerce::str($row['index_name'])] = $row;
            }
        }
        $checks = [$this->sharedObjects($rows['*'] ?? null)];
        $row = $rows[$index->name] ?? null;
        if ($row === null) {
            $checks[] = Check::warning('Schema version', 'No version record: never applied.', self::APPLY);

            return $checks;
        }
        $checks[] = $this->layout('Schema version', $row);
        $checks[] = Coerce::str($row['definition_hash']) === Fingerprint::definition($index)
            ? Check::ok('Definition', 'unchanged since the last apply')
            : Check::error('Definition', 'The definition changed since the last apply.', self::APPLY);
        $checks[] = Coerce::str($row['documents_hash']) === Fingerprint::documents($index)
            ? Check::ok('Documents', 'built from the current definition')
            : Check::warning('Documents', 'The documents were built from another definition.', sprintf('bin/console fuzzphony:reindex %s', $index->name));

        return $checks;
    }

    /**
     * The "*" row: the layout of the shared objects (queue, normaliser, text configurations) and
     * where they live (Fingerprint::shared()).
     *
     * @param array<string, mixed>|null $row
     */
    private function sharedObjects(?array $row): Check
    {
        if ($row === null) {
            return Check::warning('Shared objects', 'No version record for the shared objects: never applied.', self::APPLY);
        }
        $layout = $this->layout('Shared objects', $row);
        if ($layout->status !== CheckStatus::Ok) {
            return $layout;
        }

        return Coerce::str($row['definition_hash']) === Fingerprint::shared($this->names)
            ? $layout
            : Check::error('Shared objects', "Fuzzphony's schema or the extension schema changed since the last apply.", self::APPLY);
    }

    /** @param array<string, mixed> $row */
    private function layout(string $name, array $row): Check
    {
        $layout = Coerce::int($row['layout_version']);
        $current = PostgresSchemaGenerator::LAYOUT_VERSION;
        $by = Coerce::str($row['library_version']);

        return match (true) {
            $layout < $current => Check::error($name, sprintf('Layout %d is older than this library\'s layout %d.', $layout, $current), self::APPLY),
            $layout > $current => Check::error($name, sprintf('Layout %d was applied by a newer Fuzzphony (%s); this library knows layout %d.', $layout, $by, $current), sprintf('Upgrade fuzzphony/fuzzphony to %s or later.', $by)),
            default => Check::ok($name, sprintf('layout %d, applied by %s', $layout, $by)),
        };
    }

    private function version(): Check
    {
        $version = Coerce::int($this->connection->fetchValue("SELECT current_setting('server_version_num')::int"));

        return $version >= 150000
            ? Check::ok('PostgreSQL version', sprintf('%d.%d', intdiv($version, 10000), $version % 10000))
            : Check::error('PostgreSQL version', sprintf('PostgreSQL 15 or newer is required, found %d.', intdiv($version, 10000)));
    }

    /** @return list<Check> */
    private function extensions(IndexDefinition $index): array
    {
        $installed = array_column($this->connection->fetchAll("SELECT extname FROM pg_extension WHERE extname IN ('pg_trgm', 'unaccent')"), 'extname');
        $checks = [];
        foreach (['unaccent' => true, 'pg_trgm' => $index->hasFuzzy() || $index->containsFields() !== []] as $extension => $required) {
            if (in_array($extension, $installed, true)) {
                $checks[] = Check::ok('Extension ' . $extension, 'installed');
            } elseif ($required) {
                $checks[] = Check::error(
                    'Extension ' . $extension,
                    'not installed (a superuser or the database owner must create it once)',
                    sprintf('CREATE EXTENSION IF NOT EXISTS %s;', $extension),
                );
            } else {
                $checks[] = Check::skipped('Extension ' . $extension, 'not needed by this index');
            }
        }

        return $checks;
    }

    private function textConfig(IndexDefinition $index): Check
    {
        $label = $this->names->textConfig($index->text);
        $sql = 'SELECT count(*) > 0 FROM pg_ts_config c JOIN pg_namespace n ON n.oid = c.cfgnamespace WHERE c.cfgname = :name';
        $params = ['name' => $this->names->textConfigName($index->text)];
        if ($index->text->unaccent) {
            // Fuzzphony's own copy must be in Fuzzphony's schema; a built-in one may be anywhere
            $sql .= ' AND n.nspname = :schema';
            $params['schema'] = $this->names->schema;
        }

        if (!(bool) $this->connection->fetchValue($sql, $params)) {
            return Check::error('Text search configuration', sprintf('%s is missing.', $label), self::APPLY);
        }
        if ($index->text->unaccent && $this->keepsAccentedStopWords($index)) {
            return Check::error(
                'Text search configuration',
                sprintf('%s keeps accented stop words (such as "für", "és", "à"): the stop-word dictionary %s does not run before unaccent.', $label, $this->names->stopDictionary($index->text)),
                self::APPLY . sprintf(', then bin/console fuzzphony:reindex %s', $index->name),
            );
        }

        return Check::ok('Text search configuration', $label);
    }

    /** A 0.3.0 configuration: the stem dictionary has a stop-word list, but "word" tokens do not start with the stop-word dictionary. */
    private function keepsAccentedStopWords(IndexDefinition $index): bool
    {
        return (bool) $this->connection->fetchValue(
            <<<'SQL'
                SELECT EXISTS (SELECT 1 FROM pg_ts_dict WHERE dictname = :stem AND dictinitoption ~ 'stopwords')
                   AND NOT EXISTS (
                       SELECT 1
                       FROM pg_ts_config c
                       JOIN pg_namespace n ON n.oid = c.cfgnamespace
                       JOIN pg_ts_config_map m ON m.mapcfg = c.oid AND m.mapseqno = 1
                       JOIN pg_ts_dict d ON d.oid = m.mapdict
                       WHERE c.cfgname = :name AND n.nspname = :schema AND d.dictname = :stop
                         AND m.maptokentype = (SELECT t.tokid FROM ts_token_type(c.cfgparser) AS t WHERE t.alias = 'word')
                   )
                SQL,
            ['stem' => $this->schema->stemDictionaryName($index->text), 'name' => $this->names->textConfigName($index->text), 'stop' => $this->names->stopDictionaryName($index->text), 'schema' => $this->names->schema],
        );
    }

    private function function(string $signature, string $label): Check
    {
        $exists = (bool) $this->connection->fetchValue('SELECT to_regprocedure(:sig) IS NOT NULL', ['sig' => $signature]);

        return $exists ? Check::ok($label, $signature) : Check::error($label, sprintf('%s is missing.', $signature), self::APPLY);
    }

    /**
     * Columns (name => type) of the raw source, probed through a temporary view.
     *
     * @param list<Check> $checks
     *
     * @return array<string, string>|null
     */
    private function sourceColumns(IndexDefinition $index, array &$checks): ?array
    {
        $view = 'fuzzphony_probe_' . bin2hex(random_bytes(4));
        try {
            // one transaction: behind a transaction pooler each statement outside one may run on another server connection,
            // which does not see the temporary view
            $rows = $this->connection->transactional(static function (Connection $c) use ($view, $index): array {
                $c->execute(sprintf('CREATE TEMPORARY VIEW %s AS %s', Sql::ident($view), DocumentSql::raw($index)));
                $rows = $c->fetchAll(
                    'SELECT attname, format_type(atttypid, atttypmod) AS type FROM pg_attribute WHERE attrelid = to_regclass(:view) AND attnum > 0 AND NOT attisdropped',
                    ['view' => 'pg_temp.' . $view],
                );
                $c->execute(sprintf('DROP VIEW %s', Sql::ident($view)));

                return $rows;
            });
        } catch (\Throwable $e) {
            $firstLine = strtok($e->getMessage(), "\n");
            $checks[] = Check::error(
                'Source',
                sprintf('The source cannot be queried: %s', trim($firstLine !== false ? $firstLine : $e->getMessage())),
                $index->source->table !== null ? sprintf('Check that table "%s" exists and is readable.', $index->source->table) : 'Run the source query manually and fix it.',
            );

            return null;
        } finally {
            try {
                $this->connection->execute(sprintf('DROP VIEW IF EXISTS %s', Sql::ident($view)));
            } catch (\Throwable) {
            }
        }

        $checks[] = Check::ok('Source', $index->source->table !== null ? sprintf('table "%s"', $index->source->table) : 'custom query');
        $columns = [];
        foreach ($rows as $row) {
            $columns[Coerce::str($row['attname'])] = (string) preg_replace('/\(.*\)/', '', Coerce::str($row['type']));
        }

        return $columns;
    }

    /**
     * @param array<string, string> $columns
     *
     * @return list<Check>
     */
    private function sourceMapping(IndexDefinition $index, array $columns): array
    {
        $checks = [];
        $known = implode(', ', array_keys($columns));

        $composite = $index->source->key;
        foreach ($index->source->idColumns() as $id) {
            $type = $composite !== null ? $composite->parts[$id] : $index->idType;
            $idTypes = match ($type) {
                IdType::Int => ['smallint', 'integer', 'bigint'],
                IdType::Uuid => ['uuid'],
                IdType::String => ['text', 'character varying', 'character'],
            };
            // a composite key part of a case-insensitive text type (citext) is a string part, warned about below
            $citext = $composite !== null && $type === IdType::String && preg_match('/(^|\.)citext$/', $columns[$id] ?? '') === 1;
            if (!isset($columns[$id])) {
                $checks[] = Check::error('Id column', sprintf('Column "%s" not found in the source. Available: %s.', $id, $known));
            } elseif ($citext) {
                $checks[] = Check::warning('Id column', sprintf('"%s" is citext: the source treats "ABC" and "abc" as one value, but they are two keys (a refresh by the other spelling finds no document).', $id), sprintf('normalise it in a query source: lower(%s) AS %s', Sql::ident($id), Sql::ident($id)));
            } elseif ($composite !== null && $columns[$id] === 'character') {
                $checks[] = Check::warning('Id column', sprintf('"%s" is character(n): the key drops its padding (trailing spaces) and the source compares it ignoring them, so a key typed with trailing spaces is a second spelling of the same row.', $id), sprintf('use varchar or text for the key column, or cast it in a query source: rtrim(%s)::text AS %s', Sql::ident($id), Sql::ident($id)));
            } elseif (!in_array($columns[$id], $idTypes, true)) {
                $checks[] = Check::error('Id column', sprintf('"%s" is %s, but the index expects id type "%s".', $id, $columns[$id], $type->value));
            } else {
                $checks[] = Check::ok('Id column', sprintf('%s (%s)', $id, $columns[$id]));
            }
        }

        $missing = [];
        foreach ($index->fields as $field) {
            if ($field->many === null && !isset($columns[$field->column()])) {
                $missing[] = sprintf('%s -> "%s"', $field->name, $field->column());
            }
        }
        $checks[] = $missing === []
            ? Check::ok('Field columns', sprintf('%d field(s) mapped', count($index->fields)))
            : Check::error('Field columns', sprintf('Missing in source: %s. Available: %s.', implode(', ', $missing), $known));

        foreach ($index->filters as $filter) {
            if ($filter->many !== null) {
                continue; // the values come from the child table, not from a column of the source
            }
            $type = $columns[$filter->column()] ?? null;
            $checks[] = match (true) {
                $type === null => Check::error('Filter ' . $filter->name, sprintf('Column "%s" not found in source.', $filter->column())),
                !in_array($type, Types::compatible($filter->type), true) => Check::warning(
                    'Filter ' . $filter->name,
                    sprintf('Column "%s" is %s; declared as "%s" (values are cast on indexing).', $filter->column(), $type, $filter->type->value),
                ),
                default => Check::ok('Filter ' . $filter->name, sprintf('%s (%s)', $filter->column(), $type)),
            };
        }

        if ($index->hasReturnable()) {
            $absent = array_values(array_filter($index->returnableSourceColumns(), static fn(string $c): bool => !isset($columns[$c])));
            $checks[] = $absent === []
                ? Check::ok('Returnable columns', sprintf('%d column(s) returned by with()', count($index->returnableNames())))
                : Check::error('Returnable columns', sprintf('Missing in source: %s. Available: %s.', implode(', ', $absent), $known));
        }

        foreach (['Boost column' => [$index->boostColumn, FilterType::Float], 'Recency column' => [$index->recencyColumn, FilterType::DateTime]] as $label => [$column, $type]) {
            if ($column === null) {
                continue;
            }
            $actual = $columns[$column] ?? null;
            $checks[] = match (true) {
                $actual === null => Check::error($label, sprintf('Column "%s" not found in source.', $column)),
                !in_array($actual, Types::compatible($type), true) => Check::error($label, sprintf('Column "%s" is %s; expected a %s type.', $column, $actual, $type === FilterType::Float ? 'numeric' : 'date/timestamp')),
                default => Check::ok($label, sprintf('%s (%s)', $column, $actual)),
            };
        }

        return $checks;
    }

    /** Rows read for the key-part checks without --deep: a bound on the cost of the doctor on a big source. */
    public const int KEY_SAMPLE = 100_000;

    /** A btree entry holds about 2.7 KB; a key longer than this is too close to the limit to be stored reliably. */
    public const int KEY_BYTES_LIMIT = 2000;

    /**
     * The rows of a composite source: how many have a NULL key part (they are not documents) and how long the longest encoded key is
     * (the sidecar's primary key must hold it). Without --deep a sample of KEY_SAMPLE rows is read; counts only, never a value.
     *
     * @return list<Check>
     */
    private function compositeKeyRows(IndexDefinition $index, CompositeKey $key, bool $deep): array
    {
        $nulls = implode(' OR ', array_map(static fn(string $c): string => $c . ' IS NULL', KeySql::columns($key)));
        try {
            $row = $this->connection->fetchAll(sprintf(
                'SELECT count(*) AS n, count(*) FILTER (WHERE %s) AS nulls, coalesce(max(octet_length(%s)), 0) AS longest FROM (SELECT * FROM (%s) AS s%s) AS d',
                $nulls,
                KeySql::documentId($key),
                DocumentSql::raw($index),
                $deep ? '' : ' LIMIT ' . self::KEY_SAMPLE,
            ))[0] ?? [];
        } catch (\Throwable) {
            return []; // the source check reports a source that cannot be read
        }
        $read = Coerce::int($row['n'] ?? 0);
        $sampled = !$deep && $read >= self::KEY_SAMPLE ? sprintf(' (in a sample of %d rows; --deep reads them all)', self::KEY_SAMPLE) : '';
        $checks = [];
        $null = Coerce::int($row['nulls'] ?? 0);
        $checks[] = $null === 0
            ? Check::ok('Key parts', sprintf('no source row has a NULL key part%s', $sampled))
            : Check::warning('Key parts', sprintf('%d source row(s) have a NULL key part%s: they are not documents and no search finds them.', $null, $sampled), 'give every key column a value (NOT NULL), or filter such rows out in the source query on purpose');
        $longest = Coerce::int($row['longest'] ?? 0);
        $checks[] = $longest > self::KEY_BYTES_LIMIT
            ? Check::error('Key length', sprintf('the longest encoded key is %d bytes%s: an index entry holds about 2.7 KB, so writing such a document can fail.', $longest, $sampled), 'shorten the string parts (a hash or a surrogate key in a query source)')
            : Check::ok('Key length', sprintf('the longest encoded key is %d bytes%s', $longest, $sampled));

        return $checks;
    }

    private function sourceKey(IndexDefinition $index): Check
    {
        if ($index->source->key !== null) {
            return $this->compositeSourceKey($index, $index->source->key->names());
        }
        $indexed = (bool) $this->connection->fetchValue(
            <<<'SQL'
                SELECT count(*) > 0
                FROM pg_index i
                JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = i.indkey[0]
                WHERE i.indrelid = to_regclass(:table) AND (i.indisprimary OR i.indisunique) AND i.indnkeyatts = 1 AND a.attname = :column
                SQL,
            ['table' => Sql::ident((string) $index->source->table), 'column' => $index->source->idColumn],
        );

        return $indexed
            ? Check::ok('Source key', sprintf('"%s" is a primary/unique key', $index->source->idColumn))
            : Check::warning(
                'Source key',
                sprintf('"%s" is not a primary or unique key: refreshes will scan the table and duplicate ids are ambiguous.', $index->source->idColumn),
                sprintf('CREATE UNIQUE INDEX CONCURRENTLY ON %s (%s);', Sql::ident((string) $index->source->table), Sql::ident($index->source->idColumn)),
            );
    }

    /** @param list<string> $parts the id columns in key order */
    private function compositeSourceKey(IndexDefinition $index, array $parts): Check
    {
        $rows = $this->connection->fetchAll(
            <<<'SQL'
                SELECT array_to_string(array_agg(a.attname ORDER BY k.ord), ',') AS cols
                FROM pg_index i
                CROSS JOIN LATERAL unnest(i.indkey::int2[]) WITH ORDINALITY AS k(attnum, ord)
                JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.attnum
                WHERE i.indrelid = to_regclass(:table) AND (i.indisprimary OR i.indisunique) AND i.indnkeyatts = :arity AND i.indpred IS NULL AND k.ord <= i.indnkeyatts
                GROUP BY i.indexrelid
                SQL,
            ['table' => Sql::ident((string) $index->source->table), 'arity' => count($parts)],
        );
        $wanted = implode(',', $parts);
        $sorted = $parts;
        sort($sorted);
        $sameSet = false;
        foreach ($rows as $row) {
            $cols = Coerce::str($row['cols']);
            if ($cols === $wanted) {
                return Check::ok('Source key', sprintf('(%s) is a primary/unique key', $wanted));
            }
            $have = explode(',', $cols);
            sort($have);
            $sameSet = $sameSet || $have === $sorted;
        }

        $fix = sprintf('CREATE UNIQUE INDEX CONCURRENTLY ON %s (%s);', Sql::ident((string) $index->source->table), implode(', ', array_map(Sql::ident(...), $parts)));

        return $sameSet
            ? Check::warning('Source key', sprintf('a unique key on (%s) exists, but not in the id\'s column order: keyset paging of a reindex scans the table; declare the id in the key\'s order or add the index.', $wanted), $fix)
            : Check::warning('Source key', sprintf('(%s) is not a primary or unique key: refreshes will scan the table and duplicate ids are ambiguous.', $wanted), $fix);
    }

    /** @return list<Check> */
    private function sidecarColumns(IndexDefinition $index): array
    {
        $actual = array_map(Coerce::str(...), array_column($this->connection->fetchAll(
            'SELECT attname FROM pg_attribute WHERE attrelid = to_regclass(:table) AND attnum > 0 AND NOT attisdropped',
            ['table' => $this->names->sidecar($index)],
        ), 'attname'));
        $expected = array_keys($this->schema->columns($index));
        $missing = array_diff($expected, $actual);
        $extra = array_diff($actual, $expected);

        $checks = [];
        $checks[] = $missing === []
            ? Check::ok('Sidecar columns', sprintf('%d column(s) match the definition', count($expected)))
            : Check::error('Sidecar columns', sprintf('The sidecar of "%s" is not up to date (missing: %s): searches and refreshes fail until the schema is applied.', $index->name, implode(', ', $missing)), self::APPLY);
        if (!in_array(PostgresSchemaGenerator::CAPPED_COLUMN, $missing, true) && count($index->fields) > 1) {
            array_push($checks, ...$this->unfilledCappedFlags($index));
        }
        if (!in_array(PostgresSchemaGenerator::FIELD_MAP_COLUMN, $missing, true)) {
            array_push($checks, ...$this->otherColumnMaps($index));
        }
        if ($extra !== []) {
            $sidecar = $this->names->sidecar($index);
            $checks[] = Check::warning(
                'Sidecar columns',
                sprintf('Columns no longer in the definition: %s (harmless, but they waste space).', implode(', ', $extra)),
                implode(' ', array_map(static fn(string $c): string => sprintf('ALTER TABLE %s DROP COLUMN %s;', $sidecar, Sql::ident($c)), $extra)),
            );
        }

        return $checks;
    }

    /**
     * Documents written before the capped flag existed (or by an older refresh function) have NULL in it: "not known", treated as
     * capped, so a phrase or scoped word is looked up the slow way for them. The existence check stops at the first such row; the
     * count is only for the message.
     *
     * @return list<Check>
     */
    private function unfilledCappedFlags(IndexDefinition $index): array
    {
        $table = $this->names->sidecar($index);
        $column = Sql::ident(PostgresSchemaGenerator::CAPPED_COLUMN);
        if ($this->connection->fetchValue(sprintf('SELECT EXISTS (SELECT 1 FROM %s WHERE %s IS NULL)', $table, $column)) !== true) {
            return [];
        }
        $count = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE %s IS NULL', $table, $column)));

        return [Check::warning(
            'Sidecar columns',
            sprintf('%s is not filled for %d document(s): phrases and field-scoped words are looked up the slower way for them (right, but many times slower on a wide index). Reindex to fill it.', PostgresSchemaGenerator::CAPPED_COLUMN, $count),
            'bin/console fuzzphony:reindex',
        )];
    }

    /**
     * Documents whose column map the downgrade guard no longer trusts (ColumnMap::guard()).
     *
     * @return list<Check>
     */
    private function otherColumnMaps(IndexDefinition $index): array
    {
        $checks = [];
        $stale = ColumnMap::stale($this->connection, $this->names, $index);
        if ($stale > 0) {
            $checks[] = Check::warning(
                'Sidecar columns',
                sprintf('%d document(s) were rewritten by an earlier release after this one stored some of their per-field columns empty (a downgrade): their column maps are not trusted, so they are read from their own columns and may miss field-scoped and restricted searches. Reindex to write them again.', $stale),
                'bin/console fuzzphony:reindex ' . $index->name,
            );
        }

        return $checks;
    }

    /** @return list<Check> */
    private function sidecarIndexes(IndexDefinition $index): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT c.relname, i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE i.indrelid = to_regclass(:table)',
            ['table' => $this->names->sidecar($index)],
        );
        $valid = [];
        foreach ($rows as $row) {
            $valid[Coerce::str($row['relname'])] = (bool) $row['indisvalid'];
        }

        $checks = [];
        foreach ($this->schema->indexes($index) as $name => $definition) {
            $create = sprintf('CREATE INDEX CONCURRENTLY IF NOT EXISTS %s ON %s %s;', Sql::ident($name), $this->names->sidecar($index), $definition);
            $checks[] = match (true) {
                !array_key_exists($name, $valid) => Check::error('Index ' . $name, 'missing', $create),
                !$valid[$name] => Check::error('Index ' . $name, 'INVALID (an interrupted concurrent build); it is ignored by the planner', sprintf('DROP INDEX CONCURRENTLY %s; %s', $this->names->index($name), $create)),
                default => Check::ok('Index ' . $name, 'valid'),
            };
        }
        // an open-class index built for other granted fields, or the index of other contains fields (the expected one has another name):
        // never used, and costs every write
        $expected = array_keys($this->schema->indexes($index));
        foreach (array_keys($valid) as $name) {
            if (!in_array($name, $expected, true) && OpenClass::isOpenClassName($name)) {
                $checks[] = Check::error(
                    'Index ' . $name,
                    sprintf('STALE (built for other %s fields; no search uses it)', str_contains($name, '__' . OpenClass::CONTAINS) ? 'contains' : 'granted'),
                    sprintf('DROP INDEX CONCURRENTLY %s; or run "bin/console fuzzphony:schema --apply"', $this->names->index($name)),
                );
            } elseif (!in_array($name, $expected, true) && preg_match('/_' . IndexRequirements::NAME_TAIL . '$/', $name) === 1) {
                $checks[] = Check::warning('Index ' . $name, 'STALE (a linkage trigram index no profile asks for; it costs every write)', sprintf('DROP INDEX CONCURRENTLY %s; or run "bin/console fuzzphony:schema --apply" (with linkage configured)', $this->names->index($name)));
            }
        }

        return $checks;
    }

    /**
     * A partitioned watched table: every partition, at every level, needs the TRUNCATE trigger (a
     * partition attached after the last apply lacks it), enabled. Statement-level triggers cannot
     * go on partitions, so at that level a write that targets a partition directly is not synced.
     * In every sync mode: a TRUNCATE trigger left on a table that should not have it (a detached
     * partition keeps its own; any partition in a mode without triggers), which the apply removes.
     * The watched table is quoted like the generator quotes it.
     *
     * @return list<Check>
     */
    private function partitions(IndexDefinition $index, Watch $watch): array
    {
        $shared = SharedWatch::applies($index);
        $trigger = $shared ? $this->sharedTriggers($watch)['trn'] : $this->names->triggerName($index, $watch, '_trn');
        $function = $shared ? $this->names->watchFunction($watch->table) : $this->names->syncFunction($index, $watch);
        $table = Sql::ident($watch->table);
        $label = 'Partitions of ' . $watch->table;
        $checks = [];
        if ($index->sync->usesTriggers()) {
            $rows = $this->connection->fetchAll(
                'SELECT t.relid::regclass::text AS part, (SELECT g.tgenabled FROM pg_trigger AS g WHERE g.tgrelid = t.relid AND g.tgname = :trigger) AS state
                   FROM pg_partition_tree(to_regclass(:table)) AS t WHERE t.level > 0 ORDER BY t.relid::regclass::text COLLATE "C"',
                ['trigger' => $trigger, 'table' => $table],
            );
            $missing = [];
            $disabled = [];
            foreach ($rows as $row) {
                $part = Coerce::str($row['part']);
                if ($row['state'] === null) {
                    $missing[] = $part;
                } elseif ($row['state'] === 'D') {
                    $disabled[] = $part;
                }
            }
            if ($missing !== []) {
                $checks[] = Check::error($label, sprintf('%s missing on %s: a TRUNCATE of such a partition leaves stale documents in the index.', $trigger, implode(', ', $missing)), self::APPLY);
            }
            if ($disabled !== []) {
                $checks[] = Check::error($label, sprintf('%s exists but is DISABLED on %s', $trigger, implode(', ', $disabled)), implode(' ', array_map(
                    static fn(string $part): string => sprintf('ALTER TABLE %s ENABLE TRIGGER %s;', $part, Sql::ident($trigger)),
                    $disabled,
                )));
            }
            if ($rows !== [] && $checks === []) {
                $checks[] = Check::ok($label, sprintf('%d partition(s), each with the TRUNCATE trigger', count($rows)));
            }
            if ($rows !== [] && $index->triggerLevel === TriggerLevel::Statement) {
                $checks[] = Check::warning($label, 'Writes that target a partition directly are not synced (statement-level triggers cannot go on partitions); use trigger_level: row, or write through the parent.');
            }
        }
        $left = $this->connection->fetchValue(
            sprintf(
                'SELECT string_agg(g.tgrelid::regclass::text, \', \' ORDER BY g.tgrelid::regclass::text COLLATE "C") FROM pg_trigger AS g WHERE g.tgname = :trigger AND g.tgfoid = to_regprocedure(:function) AND g.tgrelid IS DISTINCT FROM to_regclass(:table)%s',
                $index->sync->usesTriggers() ? ' AND g.tgrelid NOT IN (SELECT t.relid FROM pg_partition_tree(to_regclass(:table)) AS t)' : '',
            ),
            ['trigger' => $trigger, 'function' => $function . '()', 'table' => $table],
        );
        if ($left !== null) {
            $checks[] = Check::warning($label, sprintf('%s is left on %s: a TRUNCATE there still triggers a full resync of the index.', $trigger, Coerce::str($left)), self::APPLY);
        }

        return $checks;
    }

    /**
     * The names of the shared triggers of a table, by kind. Where the Fuzzphony of another schema watches the table too, one of them has
     * names of its own (fuzzphony_watch_install()): then the trigger is known by the function it calls.
     *
     * @return array{ins: string, upd: string, del: string, trn: string}
     */
    private function sharedTriggers(Watch $watch): array
    {
        $names = array_column($this->connection->fetchAll(
            'SELECT right(tgname, 3) AS kind, tgname FROM pg_trigger WHERE tgrelid = to_regclass(:table) AND tgfoid = to_regprocedure(:function)',
            ['table' => Sql::ident($watch->table), 'function' => $this->names->watchFunction($watch->table) . '()'],
        ), 'tgname', 'kind');
        $name = fn(string $kind): string => Coerce::str($names[$kind] ?? $this->names->watchTriggerName($watch->table, $kind));

        return ['ins' => $name('ins'), 'upd' => $name('upd'), 'del' => $name('del'), 'trn' => $name('trn')];
    }

    /** @return list<Check> */
    private function triggers(IndexDefinition $index): array
    {
        $checks = [];
        foreach ($index->effectiveWatches() as $watch) {
            $rows = $this->connection->fetchAll(
                'SELECT tgname, tgenabled, tgfoid IS NOT DISTINCT FROM to_regprocedure(:function) AS shared FROM pg_trigger WHERE tgrelid = to_regclass(:table) AND NOT tgisinternal',
                ['table' => Sql::ident($watch->table), 'function' => $this->names->watchFunction($watch->table) . '()'],
            );
            $state = array_column($rows, 'tgenabled', 'tgname');
            $label = 'Sync trigger on ' . $watch->table . ($watch->source !== null ? sprintf(' (%s)', $watch->source) : '');
            $shared = SharedWatch::applies($index);
            $names = $shared ? $this->sharedTriggers($watch) : [];
            $expected = $shared ? array_values($names) : array_keys($this->schema->triggerDefinitions($index, $watch));
            // a trigger of that name may be the one of another Fuzzphony schema: it writes to the change log there
            $ours = $shared ? array_column(array_filter($rows, static fn(array $row): bool => $row['shared'] === true), 'tgenabled', 'tgname') : $state;

            $missing = array_values(array_filter($expected, static fn(string $t): bool => !isset($ours[$t])));
            $disabled = array_values(array_filter($expected, static fn(string $t): bool => ($state[$t] ?? null) === 'D'));
            $leftover = array_values(array_filter($shared ? $this->schema->allTriggerNames($index, $watch) : $this->schema->obsoleteTriggerNames($index, $watch), static fn(string $t): bool => isset($state[$t])));

            if ($missing !== []) {
                // An index set up before the TRUNCATE trigger existed only lacks that one.
                // (compared by name: Names::limit() hashes a long name, which then no longer ends in "_trn")
                $truncateTrigger = $names['trn'] ?? $this->names->triggerName($index, $watch, '_trn');
                $truncateOnly = array_all($missing, static fn(string $t): bool => $t === $truncateTrigger);
                $checks[] = Check::error($label, sprintf(
                    $truncateOnly ? 'missing %s: a TRUNCATE of this table leaves stale documents in the index' : 'missing %s: changes to this table are not indexed',
                    implode(', ', $missing),
                ), self::APPLY);
            } elseif ($disabled !== []) {
                $checks[] = Check::error($label, sprintf('%s exists but is DISABLED', implode(', ', $disabled)), implode(' ', array_map(
                    static fn(string $t): string => sprintf('ALTER TABLE %s ENABLE TRIGGER %s;', Sql::ident($watch->table), Sql::ident($t)),
                    $disabled,
                )));
            } elseif ($expected !== []) {
                $checks[] = Check::ok($label, sprintf('%d trigger(s), %s mode, %s level%s', count($expected), $index->sync->value, $index->triggerLevel->value, $shared ? ', shared by the indexes that watch the table' : ''));
            }
            if ($leftover !== []) {
                $checks[] = Check::warning($label, sprintf('Leftover trigger(s) %s do not match "%s" sync / %s level and cause double work.', implode(', ', $leftover), $index->sync->value, $index->triggerLevel->value), self::APPLY);
            }
            array_push($checks, ...$this->partitions($index, $watch));
        }
        if (SharedWatch::applies($index)) {
            array_push($checks, ...$this->sharedWatches($index));
        }
        if (!$index->sync->usesTriggers()) {
            $checks[] = Check::ok('Sync', sprintf('"%s" mode: no database triggers expected. The application refreshes the index, so a deleted or blanked source row stays searchable until it does ("Orphaned documents" with --deep counts the deleted ones)', $index->sync->value));
        }

        return $checks;
    }

    /**
     * The watch queries of a composite-keyed index return one column per id part: the triggers read them as `a(fz_p1, ..., fz_pN)`, so a
     * query with fewer columns fails every write of the watched table, and one with more names a document by its first columns only.
     * Counted without reading a row and without parsing SQL: the query (the changed row's key in place of its placeholders) is made a temporary view
     * and PostgreSQL says how many columns it returns (a temporary view's attributes). A query that does not prepare (a table
     * that is not there yet) is left to the other checks.
     *
     * @return list<Check>
     */
    private function compositeWatchColumns(IndexDefinition $index): array
    {
        if ($index->isMultiSource()) {
            // each composite source on its own (its watches return the parts of ITS id), the checks named after it
            $checks = [];
            foreach ($index->sources as $one) {
                foreach ($this->compositeWatchColumns($index->forSource($one)) as $c) {
                    $checks[] = new Check(sprintf('Source "%s": %s', $one->name, $c->name), $c->status, $c->message, $c->fix);
                }
            }

            return $checks;
        }
        $key = $index->compositeKey();
        if ($key === null || !$index->sync->usesTriggers()) {
            return [];
        }
        $checks = [];
        foreach ($index->effectiveWatches() as $watch) {
            if (!$this->regclass(Sql::ident($watch->table))) {
                continue; // the trigger check reports it
            }
            $statement = 'fuzzphony_probe_' . bin2hex(random_bytes(4));
            try {
                $columns = Coerce::int($this->connection->transactional(static function (Connection $c) use ($statement, $watch): mixed {
                    // a temporary view and its columns in the catalogue: pg_prepared_statements.result_types exists only from PostgreSQL 16
                    $c->execute(sprintf('CREATE TEMPORARY VIEW %s AS SELECT q.* FROM %s AS k CROSS JOIN LATERAL (%s) AS q', Sql::ident($statement), Sql::ident($watch->table), WatchSql::affected($watch, 'k')));
                    $count = $c->fetchValue('SELECT count(*) FROM pg_attribute WHERE attrelid = to_regclass(:n) AND attnum > 0 AND NOT attisdropped', ['n' => 'pg_temp.' . Sql::ident($statement)]);
                    $c->execute(sprintf('DROP VIEW %s', Sql::ident($statement)));

                    return $count;
                }));
            } catch (\Throwable) {
                continue;
            } finally {
                try {
                    $this->connection->execute(sprintf('DROP VIEW IF EXISTS %s', Sql::ident($statement)));
                } catch (\Throwable) {
                }
            }
            if ($columns !== $key->arity()) {
                $checks[] = ($columns < $key->arity() ? Check::error(...) : Check::warning(...))(
                    'Watch on ' . $watch->table,
                    sprintf(
                        'the watch query returns %d column(s) but a document id has %d (%s)%s',
                        $columns,
                        $key->arity(),
                        implode(', ', $index->source->idColumns()),
                        $columns < $key->arity() ? ': every write of this table fails' : ': the extra columns are ignored',
                    ),
                    'select one column per id part, in the order of the id, then bin/console fuzzphony:schema --apply',
                );
            }
        }

        return $checks;
    }

    /**
     * The shared change log: every watch of the index is recorded (with the position the index has read up to) and its drain function exists;
     * without them the shared trigger logs the changes but nothing turns them into queue rows.
     *
     * @return list<Check>
     */
    private function sharedWatches(IndexDefinition $index): array
    {
        $missing = [];
        if (!$this->regclass($this->names->watches()) || !$this->regclass($this->names->watchLog())) {
            return [Check::error('Shared change log', 'The change log or the watches table is missing: nothing turns the changes of a watched table into queue rows.', self::APPLY)];
        }
        $known = array_column($this->connection->fetchAll(
            sprintf('SELECT watch_no, tbl FROM %s WHERE index_name = :index', $this->names->watches()),
            ['index' => $index->name],
        ), 'tbl', 'watch_no');
        foreach ($index->effectiveWatches() as $no => $watch) {
            if (($known[$no] ?? null) !== Sql::ident($watch->table)) {
                $missing[] = $watch->table;
            }
        }
        $absent = [];
        foreach ($index->effectiveWatches() as $watch) {
            if ($this->connection->fetchValue('SELECT to_regclass(:tbl) IS NULL', ['tbl' => Sql::ident($watch->table)]) === true) {
                $absent[] = $watch->table;
            }
        }
        if ($absent !== []) {
            // the drain function names the table (its row type): it fails on every run, which a worker only shows as a repeating database error
            return [Check::error(
                'Shared change log',
                sprintf('The watched table %s does not exist or is not on the search path: the drain of "%s" fails on every run and its changes never reach the queue.', implode(', ', array_unique($absent)), $index->name),
                'create the table, or give the watch its schema-qualified name (schema.table); then run the apply again',
            )];
        }
        $function = $this->connection->fetchValue('SELECT to_regprocedure(:function) IS NOT NULL', ['function' => $this->names->drainFunction($index) . '()']) === true;
        if ($missing !== [] || !$function) {
            return [Check::error(
                'Shared change log',
                $missing !== [] ? sprintf('"%s" is not registered as a watcher of %s: its changes are logged by no one for it.', $index->name, implode(', ', $missing)) : 'The function that moves the change log into the queue is missing.',
                self::APPLY,
            )];
        }

        $skipped = $this->skippedLogRows($index);
        if ($skipped !== null) {
            return [Check::warning(
                'Shared change log',
                $skipped,
                'someone with INSERT on the change log wrote keys that do not fit the source key (a forged or buggy writer): the rows were skipped, the sync goes on; find the writer (docs/sync.md)',
            )];
        }

        return [Check::ok('Shared change log', sprintf('%d watch(es) registered', count($index->effectiveWatches())))];
    }

    /** "N log rows could not be applied ..." (counts and the table, never a key value); null when none, or on a schema without the counter. */
    private function skippedLogRows(IndexDefinition $index): ?string
    {
        if ($this->connection->fetchValue("SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass(:watches) AND attname = 'bad_rows' AND NOT attisdropped)", ['watches' => $this->names->watches()]) !== true) {
            return null;
        }
        $rows = $this->connection->fetchAll(
            sprintf('SELECT tbl, bad_rows, bad_at FROM %s WHERE index_name = :index AND bad_rows > 0 ORDER BY watch_no', $this->names->watches()),
            ['index' => $index->name],
        );
        if ($rows === []) {
            return null;
        }

        return implode('; ', array_map(
            static fn(array $row): string => sprintf('%d log row(s) for %s could not be applied (last at %s) and were skipped', Coerce::int($row['bad_rows']), Coerce::str($row['tbl']), Coerce::str($row['bad_at'])),
            $rows,
        ));
    }

    private function queue(IndexDefinition $index, InspectOptions $options): Check
    {
        if (!$this->regclass($this->names->queue())) {
            return Check::error('Sync queue', 'Queue table is missing.', self::APPLY);
        }
        $row = $this->connection->fetchAll(
            sprintf("SELECT count(*) AS n, coalesce(bool_or(doc_id = '*'), false) AS rebuild, coalesce(extract(epoch FROM now() - min(queued_at)), 0)::bigint AS age FROM %s WHERE index_name = :index", $this->names->queue()),
            ['index' => $index->name],
        )[0];
        $size = Coerce::int($row['n']);
        $age = Coerce::int($row['age']);
        $rebuild = $row['rebuild'] === true;
        if (SharedWatch::applies($index) && $this->regclass($this->names->watches()) && $this->regclass($this->names->watchLog())) {
            // what the shared trigger logged and the index has not drained yet is waiting too
            $pending = $this->connection->fetchAll(
                sprintf('SELECT count(*) AS n, coalesce(extract(epoch FROM now() - min(l.at)), 0)::bigint AS oldest FROM %s AS w JOIN %s AS l ON l.tbl = w.tbl AND l.xid >= CASE WHEN %s THEN 0 ELSE w.cur_xid END WHERE w.index_name = :index', $this->names->watches(), $this->names->watchLog(), SharedWatch::RESTORED),
                ['index' => $index->name],
            )[0];
            $size += Coerce::int($pending['n']);
            $age = max($age, Coerce::int($pending['oldest']));
        }
        $waiting = sprintf('%d %s waiting%s', $size, $size === 1 ? 'item' : 'items', $rebuild ? ', one of them a full rebuild (queued by a TRUNCATE)' : '');
        $failure = $rebuild ? $this->rebuildFailure($index) : null;
        $failing = $this->failingItems($index);

        return match (true) {
            $failing !== null => Check::warning(
                'Sync queue',
                sprintf('%s; %s', $waiting, $failing),
                'fix the source rows (or the query) of these ids: the worker tries them again with a back-off, the other documents are not held back',
            ),
            $failure !== null => Check::warning(
                'Sync queue',
                sprintf('%s; a full rebuild keeps failing: %s (%d times, last at %s)', $waiting, Coerce::str($failure['rebuild_error']), Coerce::int($failure['rebuild_failures']), Coerce::str($failure['failed_at'])),
                sprintf('fix the cause; the worker retries with a back-off, or run: bin/console fuzzphony:reindex %s', $index->name),
            ),
            $size > $options->maxQueueBacklog || ($size > 0 && $age > $options->maxQueueAgeSeconds) => Check::warning(
                'Sync queue',
                sprintf('%s, oldest %ds: the worker is not running or cannot drain%s', $waiting, $age, $this->drainHolders()),
                'bin/console fuzzphony:worker   (or from cron: bin/console fuzzphony:worker --once); a drain only takes changes older than every open transaction of the cluster, so end or kill the old one named here, or roll back the prepared one (ROLLBACK PREPARED)',
            ),
            default => Check::ok('Sync queue', $waiting),
        };
    }

    /**
     * What can hold the drain back (the horizon is the oldest open transaction of the whole cluster, pg_snapshot_xmin): the oldest
     * transaction with an xid in pg_stat_activity and the prepared transactions, as ": oldest open transaction ...; ..." (empty when
     * there is none, or the role may not see them). Never the query text.
     */
    private function drainHolders(): string
    {
        $parts = [];
        $old = $this->connection->fetchAll("SELECT pid, backend_xid::text AS xid, state, coalesce(extract(epoch FROM now() - xact_start), 0)::bigint AS open_for FROM pg_stat_activity WHERE backend_xid IS NOT NULL AND pid <> pg_backend_pid() ORDER BY age(backend_xid) DESC LIMIT 1");
        if ($old !== []) {
            $parts[] = sprintf('oldest open transaction: pid %d, xid %s, %s, open %ds', Coerce::int($old[0]['pid']), Coerce::str($old[0]['xid']), Coerce::str($old[0]['state']), Coerce::int($old[0]['open_for']));
        }
        $prepared = $this->connection->fetchAll('SELECT count(*) AS n, coalesce(extract(epoch FROM now() - min(prepared)), 0)::bigint AS open_for FROM pg_prepared_xacts')[0];
        if (Coerce::int($prepared['n']) > 0) {
            $parts[] = sprintf('%d prepared %s (oldest %ds, see pg_prepared_xacts)', Coerce::int($prepared['n']), Coerce::int($prepared['n']) === 1 ? 'transaction' : 'transactions', Coerce::int($prepared['open_for']));
        }

        return $parts === [] ? '' : ' (' . implode('; ', $parts) . ')';
    }

    /**
     * The ids the worker could not refresh on their own (never the row values, never the driver's message): at most five, with the error class
     * and SQLSTATE of the last failure. Null without any, or when the queue table has no failure columns yet (an older schema).
     */
    private function failingItems(IndexDefinition $index): ?string
    {
        if ($this->connection->fetchValue("SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass(:queue) AND attname = 'attempts' AND NOT attisdropped)", ['queue' => $this->names->queue()]) !== true) {
            return null;
        }
        $rows = $this->connection->fetchAll(
            sprintf("SELECT doc_id, attempts, last_error, count(*) OVER () AS total FROM %s WHERE index_name = :index AND attempts > 0 AND doc_id <> '*' ORDER BY failed_at DESC, doc_id LIMIT 5", $this->names->queue()),
            ['index' => $index->name],
        );
        if ($rows === []) {
            return null;
        }
        $total = Coerce::int($rows[0]['total']);

        return sprintf(
            '%d %s fail on their own and stay queued: %s',
            $total,
            $total === 1 ? 'document' : 'documents',
            implode('; ', array_map(
                static fn(array $row): string => sprintf('id %s (%s, %d %s)', Coerce::str($row['doc_id']), Coerce::str($row['last_error']), Coerce::int($row['attempts']), Coerce::int($row['attempts']) === 1 ? 'attempt' : 'attempts'),
                $rows,
            )) . ($total > count($rows) ? sprintf('; and %d more', $total - count($rows)) : ''),
        );
    }

    /**
     * The last failure the worker recorded for the index's rebuild job; null without one, or when
     * the meta table (an older schema: no failure columns) cannot tell.
     *
     * @return array<string, mixed>|null
     */
    private function rebuildFailure(IndexDefinition $index): ?array
    {
        $readable = $this->connection->fetchValue(
            "SELECT CASE WHEN EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass(:meta) AND attname = 'rebuild_failures' AND NOT attisdropped) THEN has_table_privilege(:table, 'SELECT') ELSE false END",
            ['meta' => $this->names->meta(), 'table' => $this->names->meta()],
        );

        return $readable === true ? ($this->connection->fetchAll(
            sprintf("SELECT rebuild_failures, rebuild_error, to_char(rebuild_failed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') || ' UTC' AS failed_at FROM %s WHERE index_name = :index AND rebuild_failures IS NOT NULL", $this->names->meta()),
            ['index' => $index->name],
        )[0] ?? null) : null;
    }

    private function coverage(IndexDefinition $index, InspectOptions $options): Check
    {
        if ($index->isMultiSource()) {
            return $this->multiCoverage($index, $options);
        }
        if ($options->deep) {
            $source = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM (%s) AS d', DocumentSql::raw($index))));
            $indexed = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s', $this->names->sidecar($index))));
            $how = 'exact';
        } else {
            if ($index->source->table === null) {
                return Check::skipped('Coverage', 'Estimates are not available for query sources; run with --deep for exact counts.');
            }
            $estimate = 'SELECT greatest(reltuples, 0)::bigint FROM pg_class WHERE oid = to_regclass(:t)';
            $source = Coerce::int($this->connection->fetchValue($estimate, ['t' => $index->source->table]));
            $indexed = Coerce::int($this->connection->fetchValue($estimate, ['t' => $this->names->sidecar($index)]));
            $how = 'estimated';
        }

        if ($source === 0) {
            return Check::ok('Coverage', sprintf('source is empty (%s)', $how));
        }
        $ratio = $indexed / $source;

        return $ratio < 0.95 || $ratio > 1.05
            ? Check::warning('Coverage', sprintf('%d of %d documents indexed (%.1f%%, %s).', $indexed, $source, $ratio * 100, $how), sprintf('bin/console fuzzphony:reindex %s', $index->name))
            : Check::ok('Coverage', sprintf('%d of %d documents indexed (%.1f%%, %s)', $indexed, $source, $ratio * 100, $how));
    }

    /** Each source's row count against the sidecar rows of its kind (exact with --deep, else the estimates of table sources). */
    private function multiCoverage(IndexDefinition $index, InspectOptions $options): Check
    {
        $parts = [];
        $off = false;
        foreach ($index->sources as $one) {
            $part = $index->forSource($one);
            if ($options->deep) {
                $source = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM (%s) AS d', DocumentSql::raw($part))));
                $indexed = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE kind = :kind', $this->names->sidecar($index)), ['kind' => $one->name]));
                $how = 'exact';
            } elseif ($one->source->table === null) {
                $parts[] = sprintf('%s: no estimate for a query source', $one->name);

                continue;
            } else {
                $source = Coerce::int($this->connection->fetchValue('SELECT greatest(reltuples, 0)::bigint FROM pg_class WHERE oid = to_regclass(:t)', ['t' => $one->source->table]));
                // the sidecar's own estimate is for all kinds: the rows of this kind are counted (an index on kind)
                $indexed = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE kind = :kind', $this->names->sidecar($index)), ['kind' => $one->name]));
                $how = 'estimated';
            }
            $ratio = $source === 0 ? 1.0 : $indexed / $source;
            $off = $off || $ratio < 0.95 || $ratio > 1.05;
            $parts[] = sprintf('%s: %d of %d (%s)', $one->name, $indexed, $source, $how);
        }
        $message = implode('; ', $parts);

        return $off
            ? Check::warning('Coverage', $message . '.', sprintf('bin/console fuzzphony:reindex %s --source=<source>', $index->name))
            : Check::ok('Coverage', $message);
    }

    /** Indexed documents whose id the source no longer returns: exact only, so --deep only. */
    private function orphans(IndexDefinition $index, InspectOptions $options): Check
    {
        if (!$options->deep) {
            return Check::skipped('Orphaned documents', 'Run with --deep to count indexed documents that are no longer in the source.');
        }
        $orphans = Coerce::int($this->connection->fetchValue(sprintf(
            'SELECT count(*) FROM %s AS s WHERE NOT EXISTS (SELECT 1 FROM (%s) AS doc WHERE doc.fz_id = s.id)',
            $this->names->sidecar($index),
            DocumentSql::select($index),
        )));

        return $orphans > 0
            ? Check::warning('Orphaned documents', sprintf('%d indexed document(s) are no longer in the source and can still be found.', $orphans), sprintf('bin/console fuzzphony:reindex %s', $index->name))
            : Check::ok('Orphaned documents', 'none');
    }

    /** @return list<Check> */
    private function configuration(IndexDefinition $index): array
    {
        $checks = [];
        $t = $index->thresholds;
        if ($t->typo->mode !== FuzzyMode::Never && !$index->hasFuzzy()) {
            $checks[] = Check::warning('Typo tolerance', 'typo.mode is enabled but no field is marked fuzzy, so it has no effect.', 'Mark the most important field fuzzy: #[SearchField("A", fuzzy: true)]');
        }
        if ($t->typo->similarity !== null && $t->typo->similarity < 0.2) {
            $checks[] = Check::warning('Typo tolerance', sprintf('typo.similarity %.2f is very tolerant; expect noisy matches.', $t->typo->similarity));
        }
        if ($t->limits->candidates > 5_000) {
            $checks[] = Check::warning('Candidate limit', sprintf('limits.candidates %d may make frequent words slow to rank.', $t->limits->candidates));
        }
        if ($checks === []) {
            $checks[] = Check::ok('Configuration', sprintf('fuzzy=%s, similarity=%s, min_score=%.2f, candidates=%d', $t->typo->mode->value, $t->typo->similarity === null ? 'by word length' : sprintf('%.2f', $t->typo->similarity), $t->relevance->minScore, $t->limits->candidates));
        }

        return $checks;
    }

    /** @return list<Check> */
    private function tenantScoping(IndexDefinition $index): array
    {
        return $index->tenant !== null
            ? [Check::ok('Tenant scoping', sprintf('enforced via filter "%s"', $index->tenant))]
            : [];
    }

    /** @return list<Check> */
    private function columnAwareFiltering(IndexDefinition $index): array
    {
        $checks = [];
        if (!$index->sync->usesTriggers()) {
            // orm/manual sync never installs triggers, so relevantColumns() has no effect;
            // an "active"/error line here would just be noise.
            return $checks;
        }
        foreach ($index->effectiveWatches() as $watch) {
            if ($watch->columns !== null) {
                $missing = array_values(array_diff($watch->columns, $this->tableColumns(Sql::ident($watch->table))));
                if ($missing !== []) {
                    $checks[] = Check::error(
                        'Column-aware filtering',
                        sprintf('Watch on "%s" names unknown column(s): %s.', $watch->table, implode(', ', $missing)),
                    );

                    continue;
                }
            }
            $columns = $this->schema->relevantColumns($index, $watch);
            if ($columns !== null) {
                $checks[] = Check::ok('Column-aware filtering', sprintf('active for %s (%s)', $watch->table, implode(', ', $columns)));
            }
        }

        return $checks;
    }

    /** @return list<string> */
    private function tableColumns(string $table): array
    {
        return array_map(Coerce::str(...), array_column($this->connection->fetchAll(
            'SELECT attname FROM pg_attribute WHERE attrelid = to_regclass(:table) AND attnum > 0 AND NOT attisdropped',
            ['table' => $table],
        ), 'attname'));
    }

    /**
     * What a full reindex leaves while it builds next to the live index (it holds the rebuild
     * lock), or after it failed: the rebuild table, its change log and the trigger on the live
     * table that fills the log (so the log grows with every change). With both tables a run with
     * --from continues it; with less, only a full run (which drops the rest) helps, and the trigger
     * without its log fails every write to the index.
     *
     * @return list<Check>
     */
    private function rebuild(IndexDefinition $index): array
    {
        $shadow = $this->names->shadow($index);
        $changes = $this->names->changes($index);
        $trigger = sprintf('trigger %s on %s', Sql::ident($this->names->trackFunctionName($index)), $this->names->sidecar($index));
        $row = $this->connection->fetchAll(
            'SELECT to_regclass(:shadow) IS NOT NULL AS shadow, to_regclass(:changes) IS NOT NULL AS changes,
                    EXISTS (SELECT 1 FROM pg_trigger WHERE tgrelid = to_regclass(:sidecar) AND tgname = :trigger) AS trigger',
            ['shadow' => $shadow, 'changes' => $changes, 'sidecar' => $this->names->sidecar($index), 'trigger' => $this->names->trackFunctionName($index)],
        )[0];
        $found = [$shadow => $row['shadow'] === true, $changes => $row['changes'] === true, $trigger => $row['trigger'] === true];
        $left = array_keys(array_filter($found, static fn(bool $exists): bool => $exists));
        if ($left === []) {
            return [];
        }
        // a transaction-level probe, released when this transaction ends; inside a caller's transaction
        // it is held until that commits, and in the session holding the rebuild lock it re-enters (free)
        $free = $this->connection->transactional(fn(Connection $c): mixed => $c->fetchValue(
            'SELECT pg_try_advisory_xact_lock(hashtextextended(:key, 0))',
            ['key' => $this->names->rebuildLockKey($index)],
        )) === true;
        if (!$free) {
            return [Check::ok('Rebuild', 'a full reindex is building the index next to the live one')];
        }
        $fix = sprintf('bin/console fuzzphony:reindex %s', $index->name);
        if ($found[$shadow] && $found[$changes]) {
            return [Check::warning(
                'Rebuild',
                sprintf('A rebuild of "%s" did not finish: %s is left over, and every change to the index is logged for it. Resume it with --from (the last id it printed), or run a full reindex, which starts over.', $index->name, $shadow),
                $fix,
            )];
        }
        $broken = $found[$trigger] && !$found[$changes];
        $message = sprintf(
            'A rebuild of "%s" did not finish and cannot be resumed: %s %s left over%s. Run a full reindex, which starts over.',
            $index->name,
            implode(', ', $left),
            count($left) === 1 ? 'is' : 'are',
            match (true) {
                $broken => ', and every write to the index fails on its missing change log',
                $found[$trigger] => ', and every change to the index is logged for it',
                default => '',
            },
        );

        return [$broken ? Check::error('Rebuild', $message, $fix) : Check::warning('Rebuild', $message, $fix)];
    }

    private function hasColumn(string $table, string $column): bool
    {
        return $this->connection->fetchValue(
            'SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass(:table) AND attname = :column AND NOT attisdropped)',
            ['table' => $table, 'column' => $column],
        ) === true;
    }

    private function regclass(string $name): bool
    {
        return (bool) $this->connection->fetchValue('SELECT to_regclass(:name) IS NOT NULL', ['name' => $name]);
    }
}
