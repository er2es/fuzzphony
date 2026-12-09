<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Schema;

use Composer\InstalledVersions;
use Fuzzphony\Core\Definition\DefinitionValidator;
use Fuzzphony\Core\Definition\FieldDefinition;
use Fuzzphony\Core\Definition\FilterDefinition;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\IndexSource;
use Fuzzphony\Core\Definition\SyncMode;
use Fuzzphony\Core\Definition\TextConfig;
use Fuzzphony\Core\Definition\TriggerLevel;
use Fuzzphony\Core\Definition\Watch;
use Fuzzphony\Core\Schema\SchemaPlan;
use Fuzzphony\Core\Schema\Statement;
use Fuzzphony\Core\Text\CjkTokenizer;
use Fuzzphony\Engine\Postgres\SameRow;
use Fuzzphony\Engine\Postgres\Sql\DocumentSql;
use Fuzzphony\Engine\Postgres\Sql\FilterCompiler;
use Fuzzphony\Engine\Postgres\Sql\KeySql;
use Fuzzphony\Engine\Postgres\Sql\Sql;

/**
 * @internal Generates idempotent DDL. Nothing here ever alters the source tables, except for
 * (optional) AFTER triggers that feed the sync queue.
 */
final readonly class PostgresSchemaGenerator
{
    /**
     * The sidecar layout this version generates, recorded in fuzzphony_meta (the doctor reports an older one).
     */
    public const int LAYOUT_VERSION = 2;

    /**
     * The sidecar column that says whether the joined vector `tsv` cannot be relied on for a phrase or a weighted word of a later
     * field. `tsv` is the fields' vectors joined with `||`, and the join loses information in two ways: positions are capped at
     * 16 383 (after a field of more than about 16 000 words every later word sits at one position, and only the highest weight of
     * the lexemes there is kept), and a lexeme keeps at most 256 positions (the later vector's positions of a lexeme that has them
     * already are dropped, with no position anywhere near 16 383). schema --apply adds it (a search or
     * refresh without it fails with SchemaNotApplied); a document with NULL in it (written before the column, or by an older
     * refresh function: reindex fills it) takes the slow way.
     */
    public const string CAPPED_COLUMN = 'tsv_capped';
    /**
     * Which column map a row was written with (Names::fieldMap(), `t_name=tsv,z_name=exact`); NULL = every per-field column is
     * filled (no shared column, or a row the downgrade guard distrusts: ColumnMap). Never dropped: a later definition
     * still has to know which columns of a row are empty.
     */
    public const string FIELD_MAP_COLUMN = 'field_map';

    /**
     * SQL: true when a position of the vector is 16 383 or more, or a lexeme has 256 or more positions. A single to_tsvector() holds
     * at most 255 positions of a lexeme, so 256 can only come from a join that dropped the rest, and a vector without either sign
     * lost nothing: false is exact, true may also mean "reached the limit exactly", never a lost position.
     */
    public static function cappedExpression(string $vector): string
    {
        return sprintf('EXISTS (SELECT 1 FROM unnest(%s) AS u(lexeme, positions, weights) WHERE cardinality(u.positions) >= 256 OR EXISTS (SELECT 1 FROM unnest(u.positions) AS p WHERE p >= 16383))', $vector);
    }

    /** Every generated function body / DO block is quoted with this tag; the validator keeps it out of embedded SQL. */
    private const string TAG = DefinitionValidator::DOLLAR_QUOTE_TAG;

    /** How long one apply statement waits for a table lock (the same as the shadow swap). */
    public const string LOCK_TIMEOUT = '3s';

    /** @param bool $searchLog whether the shared schema includes the search log table (the engine was built with searchLog: true) */
    /** @param IndexRequirements|null $requirements extra sidecar indexes another part asks for (record linkage); null = none */
    public function __construct(private Names $names = new Names(), private bool $searchLog = false, private ?IndexRequirements $requirements = null) {}

    public function names(): Names
    {
        return $this->names;
    }

    private function sharedWatch(): SharedWatch
    {
        return new SharedWatch($this->names);
    }

    public function global(IndexDefinition ...$indexes): SchemaPlan
    {
        $schema = $this->names->extensionSchema;
        // a statement that has to wait for a lock (a long writer on a table it changes) gives up instead of queueing every later
        // write behind it; the apply is one transaction, so it rolls back whole and can simply be run again
        $statements = [
            // two applies at once take turns (the second waits for the first's transaction, then finds everything there) instead of
            // failing on a duplicate catalog entry (CREATE EXTENSION / SCHEMA / TABLE IF NOT EXISTS race); a transaction lock, so a
            // transaction pooler cannot leak it. Before the lock_timeout below: the wait is as long as the other transaction
            new Statement("SELECT pg_advisory_xact_lock(hashtextextended('fuzzphony:schema-apply', 0))", 'Take turns with an apply running at the same time'),
            new Statement(sprintf('SET LOCAL lock_timeout = %s', Sql::string(self::LOCK_TIMEOUT)), 'Give up after ' . self::LOCK_TIMEOUT . ' waiting for a lock (a long transaction writing a table the apply changes): the apply rolls back and can be run again'),
            // the functions below store this path (SET search_path FROM CURRENT): the schemas the source tables resolve in now, "$user"
            // expanded once and pg_temp last, so neither a caller's own schema nor a temporary table can stand in for a source table
            new Statement(
                "SELECT set_config('search_path', coalesce((SELECT string_agg(quote_ident(u.s), ', ' ORDER BY u.n) FROM unnest(current_schemas(false)) WITH ORDINALITY AS u(s, n) WHERE u.s NOT LIKE 'pg\\_temp\\_%') || ', ', '') || 'pg_temp', true)",
                'Pin the search path the generated functions store: the schemas it resolves to now, pg_temp last',
            ),
        ];
        if ($this->names->schema !== 'public') {
            // not for public: PostgreSQL checks CREATE on the database before IF NOT EXISTS
            $statements[] = new Statement(sprintf('CREATE SCHEMA IF NOT EXISTS %s', $this->names->quotedSchema()), "Fuzzphony's own schema");
        }
        array_push(
            $statements,
            new Statement(sprintf('CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA %s', Sql::ident($schema)), 'Trigram matching for typo tolerance'),
            new Statement(sprintf('CREATE EXTENSION IF NOT EXISTS unaccent WITH SCHEMA %s', Sql::ident($schema)), 'Accent folding'),
            new Statement(sprintf(
                "CREATE OR REPLACE FUNCTION %s(text) RETURNS text\nLANGUAGE sql IMMUTABLE PARALLEL SAFE STRICT\nSET search_path = pg_catalog, pg_temp\nAS " . self::TAG . " SELECT btrim(regexp_replace(lower(%s.unaccent(%s::regdictionary, \$1)), '[^[:alnum:]]+', ' ', 'g')) " . self::TAG,
                $this->names->normFunction(),
                Sql::ident($schema),
                Sql::string(Sql::ident($schema) . '.unaccent'),
            ), 'Normaliser for trigram / exact matching: lowercase, no accents, alphanumerics only'),
            new Statement(sprintf(
                "CREATE TABLE IF NOT EXISTS %s (\n    index_name text NOT NULL,\n    doc_id text NOT NULL,\n    queued_at timestamptz NOT NULL DEFAULT clock_timestamp(),\n    PRIMARY KEY (index_name, doc_id)\n)",
                $this->names->queue(),
            ), 'Sync queue shared by all indexes'),
            new Statement(Guard::createIndex($this->names->index($this->names->queueOrderIndex()), sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (index_name, queued_at)', $this->names->queueOrderIndex(), $this->names->queue())), 'Queue processing order'),
            new Statement(sprintf(
                "CREATE TABLE IF NOT EXISTS %s (
    index_name text PRIMARY KEY,
    layout_version integer NOT NULL,
    definition_hash text NOT NULL,
    documents_hash text,
    library_version text NOT NULL,
    applied_at timestamptz NOT NULL,
    reindexed_at timestamptz
)",
                $this->names->meta(),
            ), 'Layout and definition each index was built from'),
        );
        if (array_any($indexes, static fn(IndexDefinition $i): bool => $i->hasCjk())) {
            array_push($statements, ...$this->cjkFunctions());
        }
        foreach (['rebuild_failed_at' => 'timestamptz', 'rebuild_failures' => 'integer', 'rebuild_error' => 'text'] as $column => $type) {
            $statements[] = $this->addColumn($this->names->meta(), $column, $type, 'The last failure of the full rebuild a TRUNCATE queued (the doctor reports it)');
        }
        foreach (['attempts' => 'integer NOT NULL DEFAULT 0', 'last_error' => 'text', 'failed_at' => 'timestamptz'] as $column => $type) {
            $statements[] = $this->addColumn($this->names->queue(), $column, $type, 'Queue: how often an item failed, the error class and SQLSTATE of the last failure and when (the worker retries it later; the doctor names it)');
        }
        array_push($statements, ...$this->sharedWatch()->shared());

        if ($this->searchLog) {
            array_push(
                $statements,
                new Statement(sprintf(
                    "CREATE TABLE IF NOT EXISTS %s (
    id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    at timestamptz NOT NULL,
    index_name text NOT NULL,
    tenant text,
    actor_user text,
    query text NOT NULL,
    query_norm text NOT NULL,
    hits integer NOT NULL,
    took_ms real NOT NULL,
    used_fuzzy boolean NOT NULL,
    status text NOT NULL
)",
                    $this->names->searchLog(),
                ), 'Search log (opt-in)'),
                $this->addColumn($this->names->searchLog(), 'actor_ip', 'text', 'Search log: the client IP (search_log.ip; stays empty when it is off, and an existing table gets the column here)'),
                $this->addColumn($this->names->searchLog(), 'rescued', 'boolean NOT NULL DEFAULT false', 'Search log: whether the zero-result rescue answered the search (an existing table gets the column here)'),
                new Statement(Guard::createIndex($this->names->index($this->names->searchLogIndexName('index_at')), sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (index_name, at)', $this->names->searchLogIndexName('index_at'), $this->names->searchLog())), 'Search log by index and time'),
                new Statement(Guard::createIndex($this->names->index($this->names->searchLogIndexName('index_norm')), sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (index_name, query_norm)', $this->names->searchLogIndexName('index_norm'), $this->names->searchLog())), 'Search log grouped by query'),
                new Statement(Guard::createIndex($this->names->index($this->names->searchLogIndexName('at')), sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (at)', $this->names->searchLogIndexName('at'), $this->names->searchLog())), 'Search log by time alone (the purge and the doctor look at the oldest rows)'),
            );
        }

        $configs = [];
        foreach ($indexes as $index) {
            if ($index->text->unaccent) {
                $configs[$this->names->textConfigName($index->text)] = $index->text;
            }
        }
        foreach ($configs as $config) {
            $statements[] = $this->textConfig($config);
        }
        $statements[] = $this->recordApply('*', Fingerprint::shared($this->names), 'Record the layout of the shared objects');

        return new SchemaPlan($statements);
    }

    /**
     * The functions of the `cjk` analyzer, created only when an index has a cjk field (PHP twin: CjkTokenizer; the differential test keeps them equal).
     *
     * @return list<Statement>
     */
    private function cjkFunctions(): array
    {
        $schema = $this->names->extensionSchema;
        [$hira, $kata] = CjkTokenizer::kanaPair();
        $head = "LANGUAGE sql IMMUTABLE PARALLEL SAFE STRICT\nSET search_path = pg_catalog, pg_temp\nAS " . self::TAG . ' ';
        $fold = $this->names->cjkFoldFunction();
        $run = CjkTokenizer::runClass();
        $hanKana = CjkTokenizer::hanKanaClass();
        $tokens = "SELECT coalesce(string_agg(CASE WHEN m.g[1] IS NOT NULL THEN ' ' || (SELECT string_agg(substr(m.g[1], i, CASE WHEN i < length(m.g[1]) THEN 2 ELSE 1 END), ' ' ORDER BY i) FROM generate_series(1, length(m.g[1])) AS i) || ' ' ELSE m.g[2] END, '' ORDER BY m.n), '') "
            . 'FROM regexp_matches(regexp_replace(' . $fold . '($1), \'([' . $hanKana . '])[ \t\n\r\f\v]+(?=[' . $hanKana . '])\', \'\1\', \'g\'), \'([' . $run . ']+)|([^' . $run . ']+)\', \'g\') WITH ORDINALITY AS m(g, n)';

        return [
            new Statement(sprintf("CREATE OR REPLACE FUNCTION %s(text) RETURNS text\n%s SELECT translate(normalize($1, NFKC), %s, %s) %s", $fold, $head, Sql::string($hira), Sql::string($kata), self::TAG), 'CJK fold: NFKC (full-width and half-width forms), hiragana to katakana'),
            new Statement(sprintf("CREATE OR REPLACE FUNCTION %s(text) RETURNS text\n%s %s %s", $this->names->cjkTokensFunction(), $head, $tokens, self::TAG), 'CJK tokens: every run of CJK characters as overlapping two-character tokens, the last character on its own (cjk analyzer)'),
            new Statement(sprintf(
                "CREATE OR REPLACE FUNCTION %s(text) RETURNS text\n%s SELECT btrim(regexp_replace(lower(%s.unaccent(%s::regdictionary, %s($1))), '[^[:alnum:]]+', ' ', 'g')) %s",
                $this->names->normFunction(true),
                $head,
                Sql::ident($schema),
                Sql::string(Sql::ident($schema) . '.unaccent'),
                $fold,
                self::TAG,
            ), 'Normaliser of an index with a cjk field: the CJK fold, lowercase, no accents, alphanumerics only'),
        ];
    }

    /**
     * CREATE INDEX CONCURRENTLY IF NOT EXISTS, after dropping an INVALID index of that name (a concurrent build that failed or was
     * cancelled midway leaves one, and IF NOT EXISTS would keep it forever). An index another session is building right now is
     * INVALID too: it is left alone (pg_stat_progress_create_index names it), and so is an index that exists.
     *
     * Two applies at once: the build waits until no other session builds an index on the table (polled with short statements:
     * two concurrent builds on one table wait for each other and one fails with a deadlock).
     *
     * @param string $table      the qualified table
     * @param string $definition the rest of the definition ("USING gin (tsv)")
     *
     * @return list<Statement>
     */
    private function concurrentIndex(string $name, string $table, string $definition, string $description): array
    {
        $index = Sql::string($this->names->index($name));
        $dropInvalid = new Statement(
            'DROP INDEX CONCURRENTLY IF EXISTS {name}',
            $description . ': drop it first when an interrupted concurrent build left it INVALID',
            transactional: false,
            forEach: sprintf(
                'SELECT i.indexrelid::regclass::text AS name FROM pg_index AS i WHERE i.indexrelid = to_regclass(%s) AND NOT i.indisvalid AND NOT EXISTS (SELECT 1 FROM pg_stat_progress_create_index AS p WHERE p.index_relid = i.indexrelid)',
                $index,
            ),
        );

        return [
            $dropInvalid,
            new Statement(
                sprintf('CREATE INDEX CONCURRENTLY IF NOT EXISTS %s ON %s %s', Sql::ident($name), $table, $definition),
                $description,
                transactional: false,
                // valid already: not queued behind another build (an INVALID one is dropped by the repair after the wait and built again)
                skipIf: sprintf('SELECT EXISTS (SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(%s) AND indisvalid)', $index),
                waitWhile: sprintf('SELECT EXISTS (SELECT 1 FROM pg_stat_progress_create_index WHERE relid = to_regclass(%s) AND pid <> pg_backend_pid())', Sql::string($table)),
                // a build of another apply this one waited for may have been cancelled and left the index INVALID
                repair: $dropInvalid,
            ),
        ];
    }

    public function index(IndexDefinition $index): SchemaPlan
    {
        $table = $this->names->sidecar($index);
        $columns = $this->columns($index);

        $definitions = array_map(static fn(string $name, string $type): string => sprintf('    %s %s', Sql::ident($name), $type), array_keys($columns), $columns);
        $statements = [
            $this->rebuildGuard($index),
            new Statement(sprintf("CREATE TABLE IF NOT EXISTS %s (\n%s\n)", $table, implode(",\n", $definitions)), sprintf('Sidecar index table of "%s"', $index->name)),
        ];
        foreach (array_slice($columns, 1, null, true) as $name => $type) {
            $statements[] = $this->addColumn($table, $name, $type, $name === self::CAPPED_COLUMN
                ? sprintf('Keep column "%s" in sync with the definition (phrases and scoped words of a document that is not capped need no extra check; reindex fills it)', $name)
                : sprintf('Keep column "%s" in sync with the definition', $name));
        }
        // before the refresh functions below are replaced: the maps an earlier release's function may have outdated
        $statements[] = ColumnMap::guard($index, $this->names);
        if ($index->hasFuzzy()) {
            $statements[] = new Statement(
                sprintf('CREATE TABLE IF NOT EXISTS %s (word text PRIMARY KEY, freq integer NOT NULL)', $this->names->vocabulary($index)),
                sprintf('Vocabulary of "%s": its words and in how many documents each occurs (filled by fuzzphony:reindex)', $index->name),
            );
        }
        if ($index->manyFields() !== []) {
            $statements[] = $this->valuesTable($index);
            $values = $this->names->values($index);
            $expected = [];
            foreach (SameRow::filters($index) as $filter) {
                // nullable, no default: metadata only (no rewrite); NULL = not known yet, which a search reads as today's document-level filter
                $expected[] = $column = $this->names->sameRowColumnName($filter);
                $statements[] = $this->addColumn($values, $column, 'text[]', sprintf('The value of filter "%s" on each value row of "%s" (same_row_as; the refresh and fuzzphony:reindex fill it)', $filter->name, $filter->many?->sameRowAs));
            }
            // a filter that left same_row_as (or changed its column, field or child table: a new hashed name) leaves a column nothing
            // keeps current: it goes, so turning the option back on never trusts stale values. Metadata only; idempotent; a table
            // without such a column is not locked
            $statements[] = new Statement(
                sprintf(
                    'DO %1$s DECLARE r record; BEGIN FOR r IN SELECT attname FROM pg_attribute WHERE attrelid = to_regclass(%2$s) AND attname ~ \'^fr_\' AND NOT attisdropped AND attname <> ALL (%3$s) LOOP EXECUTE format(\'ALTER TABLE %4$s DROP COLUMN %%I\', r.attname); END LOOP; END %1$s',
                    self::TAG,
                    Sql::string($values),
                    'ARRAY[' . implode(', ', array_map(Sql::string(...), ['', ...$expected])) . ']::text[]',
                    str_replace("'", "''", $values),
                ),
                'Drop the same_row_as column of a filter that no longer declares it (or declares it differently)',
            );
        }
        $statements[] = new Statement($this->refreshFunction($index), 'Builds / removes documents by id');
        $statements[] = new Statement($this->refreshFunction($index, shadow: true), 'Builds / removes documents by id in the table a full reindex builds next to the live one');
        $statements[] = new Statement($this->trackFunction($index), 'Logs which documents change while a full reindex runs');

        foreach ($index->effectiveWatches() as $watch) {
            $watched = Sql::ident($watch->table);
            foreach ($this->obsoleteTriggerNames($index, $watch) as $obsolete) {
                $statements[] = new Statement(Guard::dropTrigger($obsolete, $watched), sprintf('Remove trigger not used in "%s" sync / %s level', $index->sync->value, $index->triggerLevel->value));
            }
            if (!$index->sync->usesTriggers() || SharedWatch::applies($index)) {
                $statements[] = $this->partitionTriggers($index, $watch, false);
                if (SharedWatch::applies($index)) {
                    // the trigger function of an earlier release (one per index and table), once its triggers are gone
                    $statements[] = new Statement(sprintf('DROP FUNCTION IF EXISTS %s()', $this->names->syncFunction($index, $watch)), 'Remove the per-index sync function: the shared trigger of the table replaces it');
                }

                continue;
            }
            $statements[] = new Statement(
                $index->triggerLevel === TriggerLevel::Statement ? $this->statementSyncFunction($index, $watch) : $this->syncFunction($index, $watch),
                sprintf('Sync trigger function for %s', $watch->table),
            );
            foreach ($this->triggerDefinitions($index, $watch) as $name => $definition) {
                $statements[] = new Statement(
                    Guard::createTrigger(
                        $name,
                        $watched,
                        $this->names->syncFunction($index, $watch),
                        $definition['type'],
                        $definition['old'],
                        $definition['new'],
                        sprintf('CREATE OR REPLACE TRIGGER %s %s ON %s %s EXECUTE FUNCTION %s()', Sql::ident($name), $definition['timing'], $watched, $definition['for'], $this->names->syncFunction($index, $watch)),
                    ),
                    sprintf('%s sync on %s (%s level)', ucfirst($index->sync->value), $watch->table, $index->triggerLevel->value),
                );
            }
            $statements[] = $this->partitionTriggers($index, $watch, true);
        }
        if (SharedWatch::applies($index)) {
            $statements[] = new Statement($this->sharedWatch()->drainFunction($index, $this->relevantColumns(...), $this->names->sidecar($index), $this->names->changes($index)), 'Moves the changes the shared trigger logged into the index queue');
        } else {
            $statements[] = new Statement(sprintf('DROP FUNCTION IF EXISTS %s()', $this->names->drainFunction($index)), 'Remove the function that drains the shared change log (this sync mode does not use it)');
        }
        $statements[] = $this->sharedWatch()->register($index, $this->relevantColumns(...));

        foreach ($this->indexes($index) as $name => $definition) {
            array_push($statements, ...$this->concurrentIndex($name, $table, $definition, sprintf('Index %s', $name)));
        }
        foreach ($this->requiredNames($index, true) as $name) {
            $statements[] = new Statement(
                sprintf('ALTER INDEX IF EXISTS %s ALTER COLUMN 1 SET STATISTICS %d', $this->names->index($name), IndexRequirements::STATISTICS),
                sprintf('Statistics target of %s: cheap planning of its trigram conditions', $name),
                skipIf: sprintf('SELECT coalesce((SELECT attstattarget FROM pg_attribute WHERE attrelid = to_regclass(%s) AND attnum = 1), -1) = %d', Sql::string($this->names->index($name)), IndexRequirements::STATISTICS),
            );
        }
        foreach ($index->manyBestFields() as $field) {
            // the values table is small next to the sidecar and has its own partial GIN per field that ranks through its best value
            array_push($statements, ...$this->concurrentIndex(
                $this->names->valuesBestIndexName($index, $field->name),
                $this->names->values($index),
                sprintf('USING gin (t) WHERE field = %s', Sql::string($field->name)),
                sprintf('Index of the values of "%s": its best single value ranks a document (many: { rank: best })', $field->name),
            ));
        }
        if ($index->hasFuzzy()) {
            array_push(
                $statements,
                ...$this->concurrentIndex($this->names->vocabularyIndexName($index), $this->names->vocabulary($index), sprintf('USING gin (word %s.gin_trgm_ops)', $this->names->extension()), 'Index of the vocabulary: the words close to a misspelled one'),
                ...$this->concurrentIndex($this->names->vocabularyPrefixIndexName($index), $this->names->vocabulary($index), '(word text_pattern_ops)', 'Prefix index of the vocabulary: completes the beginning of a word (suggest())'),
            );
        }
        // after the open-class indexes above: one built for other granted fields (or for none any more) is dropped once the right ones exist.
        // The names are read when the plan is applied and each is dropped CONCURRENTLY (no ACCESS EXCLUSIVE lock, so no search queues
        // behind the drop); a drop that fails is a warning and the apply is safe to run again
        $statements[] = new Statement(
            'DROP INDEX CONCURRENTLY IF EXISTS {name}',
            'Drop an open-class index built for other granted fields',
            transactional: false,
            forEach: sprintf(
                'SELECT quote_ident(n.nspname) || \'.\' || quote_ident(c.relname) AS name FROM pg_index AS i JOIN pg_class AS c ON c.oid = i.indexrelid JOIN pg_namespace AS n ON n.oid = c.relnamespace WHERE i.indrelid = to_regclass(%1$s) AND c.relname ~ %2$s AND c.relname <> ALL (%3$s)',
                Sql::string($table),
                Sql::string('_' . OpenClass::NAME_TAIL . '$'),
                'ARRAY[' . implode(', ', array_map(Sql::string(...), [...OpenClass::expectedNames($index, $this->names), ''])) . ']::text[]',
            ),
        );
        if ($this->requirements !== null) {
            // the same for a required index (a linkage profile's per-field trigram GIN) that no profile asks for any more, or asks for another body
            $statements[] = new Statement(
                'DROP INDEX CONCURRENTLY IF EXISTS {name}',
                'Drop a linkage trigram index no profile needs',
                transactional: false,
                forEach: sprintf(
                    'SELECT quote_ident(n.nspname) || \'.\' || quote_ident(c.relname) AS name FROM pg_index AS i JOIN pg_class AS c ON c.oid = i.indexrelid JOIN pg_namespace AS n ON n.oid = c.relnamespace WHERE i.indrelid = to_regclass(%1$s) AND c.relname ~ %2$s AND c.relname <> ALL (%3$s)',
                    Sql::string($table),
                    Sql::string('_' . IndexRequirements::NAME_TAIL . '$'),
                    'ARRAY[' . implode(', ', array_map(Sql::string(...), [...$this->requiredNames($index), ''])) . ']::text[]',
                ),
            );
        }
        if ($index->manyFields() !== []) {
            // the partial index of a field that no longer ranks through its best value (or is gone): the names are read when the plan is applied
            $statements[] = new Statement(
                'DROP INDEX CONCURRENTLY IF EXISTS {name}',
                'Drop a values index of a field that is no longer declared with many: { rank: best }',
                transactional: false,
                forEach: sprintf(
                    'SELECT quote_ident(n.nspname) || \'.\' || quote_ident(c.relname) AS name FROM pg_index AS i JOIN pg_class AS c ON c.oid = i.indexrelid JOIN pg_namespace AS n ON n.oid = c.relnamespace WHERE i.indrelid = to_regclass(%1$s) AND NOT i.indisprimary AND left(c.relname, length(%2$s)) = %2$s AND c.relname <> ALL (%3$s)',
                    Sql::string($this->names->values($index)),
                    Sql::string(substr($this->names->valuesName($index) . '_best_', 0, Names::MAX_IDENTIFIER_BYTES - 9)), // a long name is cut to this much and gets a hash tail (Names::limit()): ours all start with it
                    'ARRAY[' . implode(', ', array_map(Sql::string(...), ['', ...array_map(fn(FieldDefinition $f): string => $this->names->valuesBestIndexName($index, $f->name), $index->manyBestFields())])) . ']::text[]',
                ),
            );
        }
        // a field that left `rank: best` (or is gone) no longer maintains its value count: a stale one would be trusted when it switches back (the one-value
        // shortcut), so the column goes: the same state a full reindex leaves (the shadow table is built without it). Idempotent; a table without such a column is not locked
        $statements[] = new Statement(
            sprintf(
                'DO %1$s DECLARE r record; BEGIN FOR r IN SELECT attname FROM pg_attribute WHERE attrelid = to_regclass(%2$s) AND attname ~ \'^n_\' AND NOT attisdropped AND attname <> ALL (%3$s) LOOP EXECUTE format(\'ALTER TABLE %4$s DROP COLUMN %%I\', r.attname); END LOOP; END %1$s',
                self::TAG,
                Sql::string($table),
                'ARRAY[' . implode(', ', array_map(Sql::string(...), ['', ...array_map(fn(FieldDefinition $f): string => $this->names->valueCountName($f->name), $index->manyBestFields())])) . ']::text[]',
                str_replace("'", "''", $table),
            ),
            'Drop the value count column of a field that is no longer declared with many: { rank: best }',
        );
        $statements[] = $this->recordApply($index->name, Fingerprint::definition($index), sprintf('Record the layout and definition "%s" was built from', $index->name));

        return new SchemaPlan($statements);
    }

    /**
     * Adds a column only when it is missing. `ADD COLUMN IF NOT EXISTS` takes an ACCESS EXCLUSIVE lock on the table even when the
     * column is there, so every apply would queue behind (and stall) the table's long readers and writers; the catalog check
     * before it takes no lock on the table.
     *
     * @param string $table the quoted table name
     */
    private function addColumn(string $table, string $column, string $type, string $description): Statement
    {
        return new Statement(
            sprintf(
                'DO ' . self::TAG . ' BEGIN IF NOT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass(%s) AND attname = %s AND NOT attisdropped) THEN ALTER TABLE %s ADD COLUMN %s %s; END IF; END ' . self::TAG,
                Sql::string($table),
                Sql::string($column),
                $table,
                Sql::ident($column),
                $type,
            ),
            $description,
        );
    }

    /**
     * First in the apply transaction: fails it while a full reindex of the index runs (it holds
     * the rebuild lock, Names::rebuildLockKey()), because the plan replaces the functions that
     * rebuild uses (a new layout would break it), and holds the lock until the transaction ends,
     * so no rebuild starts meanwhile. Also first in drop(). A DO block, so --dump-migration keeps
     * the guard, but a migration is not transactional: there it only refuses while a rebuild is
     * running at that statement.
     */
    private function rebuildGuard(IndexDefinition $index): Statement
    {
        return new Statement(sprintf(
            'DO %1$s BEGIN IF NOT pg_try_advisory_xact_lock(hashtextextended(%2$s, 0)) THEN RAISE EXCEPTION USING MESSAGE = %3$s; END IF; END %1$s',
            self::TAG,
            Sql::string($this->names->rebuildLockKey($index)),
            Sql::string(sprintf('A rebuild of "%s" is running (fuzzphony:reindex): apply the schema again when it has finished, a new layout would break it.', $index->name)),
        ), sprintf('Refuse while a full reindex of "%s" runs', $index->name));
    }

    public function drop(IndexDefinition $index): SchemaPlan
    {
        $statements = [$this->rebuildGuard($index), $this->sharedWatch()->unregister($index)];
        $statements[] = new Statement(sprintf('DROP FUNCTION IF EXISTS %s()', $this->names->drainFunction($index)), 'Remove the function that drains the shared change log');
        foreach ($index->effectiveWatches() as $watch) {
            foreach ($this->allTriggerNames($index, $watch) as $trigger) {
                $statements[] = new Statement(sprintf('DROP TRIGGER IF EXISTS %s ON %s', Sql::ident($trigger), Sql::ident($watch->table)), 'Remove sync trigger');
            }
            $statements[] = $this->partitionTriggers($index, $watch, false);
            $statements[] = new Statement(sprintf('DROP FUNCTION IF EXISTS %s()', $this->names->syncFunction($index, $watch)), 'Remove sync function');
        }
        $statements[] = new Statement(sprintf('DROP FUNCTION IF EXISTS %s(%s[])', $this->names->refreshFunction($index), Types::id($index->idType)), 'Remove refresh function');
        if ($index->manyFields() !== []) {
            $statements[] = new Statement(sprintf('DROP TABLE IF EXISTS %s', $this->names->values($index)), 'Remove the values table');
        }
        $statements[] = new Statement(sprintf('DROP TABLE IF EXISTS %s', $this->names->vocabulary($index)), 'Remove the vocabulary');
        $statements[] = new Statement(sprintf('DROP TABLE IF EXISTS %s', $this->names->sidecar($index)), 'Remove sidecar table');
        $statements[] = new Statement(sprintf('DROP TABLE IF EXISTS %s', $this->names->shadow($index)), 'Remove a rebuild that did not finish');
        $statements[] = new Statement(sprintf('DROP TABLE IF EXISTS %s', $this->names->changes($index)), 'Remove its change log');
        $statements[] = new Statement(sprintf('DROP FUNCTION IF EXISTS %s(%s[])', $this->names->shadowRefreshFunction($index), Types::id($index->idType)), 'Remove the rebuild refresh function');
        $statements[] = new Statement(sprintf('DROP FUNCTION IF EXISTS %s()', $this->names->trackFunction($index)), 'Remove the change log function');
        $statements[] = new Statement(sprintf(
            "DO " . self::TAG . " BEGIN IF to_regclass(%s) IS NOT NULL THEN DELETE FROM %s WHERE index_name = %s; END IF; END " . self::TAG,
            Sql::string($this->names->queue()),
            $this->names->queue(),
            Sql::string($index->name),
        ), 'Forget queued items');
        $statements[] = new Statement(sprintf(
            'DO ' . self::TAG . ' BEGIN IF to_regclass(%s) IS NOT NULL THEN DELETE FROM %s WHERE index_name = %s; END IF; END ' . self::TAG,
            Sql::string($this->names->meta()),
            $this->names->meta(),
            Sql::string($index->name),
        ), 'Forget the version record');

        return new SchemaPlan($statements);
    }

    /** Records that a full reindex rebuilt every document from this definition; a no-op before the meta table exists. */
    public function reindexed(IndexDefinition $index): string
    {
        return sprintf(
            'DO ' . self::TAG . ' BEGIN IF to_regclass(%s) IS NOT NULL THEN UPDATE %s SET documents_hash = %s, reindexed_at = now() WHERE index_name = %s; END IF; END ' . self::TAG,
            Sql::string($this->names->meta()),
            $this->names->meta(),
            Sql::string(Fingerprint::documents($index)),
            Sql::string($index->name),
        );
    }

    /**
     * The meta row upsert. Not transactional, so SchemaPlan::apply() runs it after everything else,
     * including the concurrent index builds: the row only claims what was actually built.
     */
    private function recordApply(string $indexName, string $definitionHash, string $description): Statement
    {
        return new Statement(sprintf(
            "INSERT INTO %s (index_name, layout_version, definition_hash, library_version, applied_at)
VALUES (%s, %d, %s, %s, now())
ON CONFLICT (index_name) DO UPDATE SET layout_version = EXCLUDED.layout_version, definition_hash = EXCLUDED.definition_hash, library_version = EXCLUDED.library_version, applied_at = EXCLUDED.applied_at",
            $this->names->meta(),
            Sql::string($indexName),
            self::LAYOUT_VERSION,
            Sql::string($definitionHash),
            Sql::string(self::libraryVersion()),
        ), $description, transactional: false);
    }

    /** For the record only: the version of the installed package. */
    private static function libraryVersion(): string
    {
        return InstalledVersions::getPrettyVersion('fuzzphony/fuzzphony') ?? 'unknown';
    }

    /**
     * Expected sidecar columns (name => type); the first one is the primary key.
     *
     * @return array<string, string>
     */
    public function columns(IndexDefinition $index): array
    {
        $columns = [
            'id' => Types::idColumn($index) . sprintf(' CONSTRAINT %s PRIMARY KEY', Sql::ident($this->names->indexName($index, 'pkey'))),
            'tsv' => 'tsvector NOT NULL',
            // NULL = not known (a document written before the column existed): treated as capped, see cappedExpression()
            self::CAPPED_COLUMN => 'boolean',
            'fz' => "text NOT NULL DEFAULT ''",
            'exact' => "text NOT NULL DEFAULT ''",
        ];
        if ($index->isMultiSource()) {
            // the key above is the text `<kind>:<id>`; these two say which source a row is from and its raw id
            $columns = ['id' => $columns['id'], 'kind' => 'text NOT NULL', 'src_id' => 'text NOT NULL'] + $columns;
        }
        foreach ($index->fields as $field) {
            $columns[$this->names->fieldVectorName($field->name)] = "tsvector NOT NULL DEFAULT ''";
            if ($field->fuzzy) {
                $columns[$this->names->fieldFuzzyName($field->name)] = "text NOT NULL DEFAULT ''";
            }
        }
        $columns[self::FIELD_MAP_COLUMN] = 'text';
        foreach ($index->manyBestFields() as $field) {
            // NULL = not known (written before the column existed): the document's values are read, a reindex fills it
            $columns[$this->names->valueCountName($field->name)] = 'smallint';
        }
        if ($index->boostColumn !== null) {
            $columns['boost'] = 'double precision';
        }
        if ($index->recencyColumn !== null) {
            $columns['recency_at'] = 'timestamptz';
        }
        foreach ($index->filters as $filter) {
            $columns['f_' . $filter->name] = $filter->many !== null ? 'text[]' : Types::filter($filter->type);
        }
        $columns['indexed_at'] = 'timestamptz NOT NULL DEFAULT now()';

        return $columns;
    }

    /**
     * Which columns of $watch->table an UPDATE must change to warrant a refresh — null means
     * every UPDATE refreshes (today's behavior, unchanged). Explicit Watch::$columns always wins;
     * otherwise, for the automatic self-watch on a table source, the relevant columns are derived
     * from the index's own fields, filters, boost and recency columns.
     *
     * @return list<string>|null
     */
    public function relevantColumns(IndexDefinition $index, Watch $watch): ?array
    {
        if ($watch->columns !== null) {
            return $watch->columns !== [] ? $watch->columns : null;
        }
        $source = $index->sourceOf($watch);
        if ($source->table === null || $watch->table !== $source->table) {
            return null;
        }

        $columns = [];
        foreach ($index->fields as $field) {
            $columns[] = $field->column();
        }
        foreach ($index->filters as $filter) {
            $columns[] = $filter->column();
        }
        if ($index->boostColumn !== null) {
            $columns[] = $index->boostColumn;
        }
        if ($index->recencyColumn !== null) {
            $columns[] = $index->recencyColumn;
        }

        return array_values(array_unique($columns));
    }

    /**
     * Expected secondary indexes (name => "USING ... (...)").
     *
     * @return array<string, string>
     */
    public function indexes(IndexDefinition $index): array
    {
        $indexes = [$this->names->indexName($index, 'tsv') => 'USING gin (tsv)'];
        if ($index->isMultiSource()) {
            $indexes[$this->names->indexName($index, 'kind')] = '(kind)';
        }
        if ($index->hasFuzzy()) {
            $indexes[$this->names->indexName($index, 'fz')] = sprintf('USING gin (fz %s.gin_trgm_ops)', $this->names->extension());
        }
        // an index with a granted field: two more over the open fields, for the viewer who holds none of the granted ones (OpenClass)
        foreach (OpenClass::indexes($index, $this->names) as $suffix => $definition) {
            $indexes[$this->names->indexName($index, $suffix)] = $definition;
        }
        foreach ($index->filters as $filter) {
            // a many filter holds the array of its values: "any of them" is containment, which a GIN index answers
            $indexes[$this->names->indexName($index, 'f_' . $filter->name)] = sprintf($filter->many !== null ? 'USING gin (%s)' : '(%s)', FilterCompiler::column($filter->name));
        }
        foreach ($this->requirements?->indexes($index, $this->names) ?? [] as $suffix => $definition) {
            $indexes[$this->names->indexName($index, $suffix)] = $definition;
        }

        return $indexes;
    }

    /**
     * The names of the indexes the requirements ask for; with $statistics only those whose column takes a statistics target: the trigram
     * GINs over an expression. A btree of the incremental pull has none to set, and neither has a GIN on a bare column (a text pass on a
     * field without also_against): ALTER INDEX .. ALTER COLUMN .. SET STATISTICS is SQLSTATE 0A000 for a plain column.
     *
     * @return list<string>
     */
    private function requiredNames(IndexDefinition $index, bool $statistics = false): array
    {
        $definitions = $this->requirements?->indexes($index, $this->names) ?? [];
        if ($statistics) {
            $definitions = array_filter($definitions, static fn(string $definition): bool => str_starts_with($definition, 'USING gin') && preg_match('/^USING gin \(\("?\w+"?\) /', $definition) !== 1);
        }

        return array_map(fn(string $suffix): string => $this->names->indexName($index, $suffix), array_keys($definitions));
    }

    /**
     * Triggers the definition needs (name => timing / FOR clause); empty when the sync mode uses none.
     *
     * @return array<string, array{timing: string, for: string, type: int, old: ?string, new: ?string}>
     */
    public function triggerDefinitions(IndexDefinition $index, Watch $watch): array
    {
        if (!$index->sync->usesTriggers() || SharedWatch::applies($index)) {
            return [];
        }
        // PostgreSQL never runs DELETE triggers for TRUNCATE and only allows TRUNCATE triggers per
        // statement (without transition tables), so both levels get the same extra trigger.
        $truncate = [$this->names->triggerName($index, $watch, '_trn') => ['timing' => 'AFTER TRUNCATE', 'for' => 'FOR EACH STATEMENT', 'type' => 32, 'old' => null, 'new' => null]];
        if ($index->triggerLevel === TriggerLevel::Row) {
            return [$this->names->triggerName($index, $watch) => ['timing' => 'AFTER INSERT OR UPDATE OR DELETE', 'for' => 'FOR EACH ROW', 'type' => 29, 'old' => null, 'new' => null]] + $truncate;
        }

        // Transition tables require one trigger per event.
        return [
            $this->names->triggerName($index, $watch, '_ins') => ['timing' => 'AFTER INSERT', 'for' => 'REFERENCING NEW TABLE AS fz_new FOR EACH STATEMENT', 'type' => 4, 'old' => null, 'new' => 'fz_new'],
            $this->names->triggerName($index, $watch, '_upd') => ['timing' => 'AFTER UPDATE', 'for' => 'REFERENCING OLD TABLE AS fz_old NEW TABLE AS fz_new FOR EACH STATEMENT', 'type' => 16, 'old' => 'fz_old', 'new' => 'fz_new'],
            $this->names->triggerName($index, $watch, '_del') => ['timing' => 'AFTER DELETE', 'for' => 'REFERENCING OLD TABLE AS fz_old FOR EACH STATEMENT', 'type' => 8, 'old' => 'fz_old', 'new' => null],
        ] + $truncate;
    }

    /** @return list<string> every trigger name this watch can ever have */
    public function allTriggerNames(IndexDefinition $index, Watch $watch): array
    {
        return [
            $this->names->triggerName($index, $watch),
            $this->names->triggerName($index, $watch, '_ins'),
            $this->names->triggerName($index, $watch, '_upd'),
            $this->names->triggerName($index, $watch, '_del'),
            $this->names->triggerName($index, $watch, '_trn'),
        ];
    }

    /** @return list<string> trigger names that must NOT exist for the current sync mode / level */
    public function obsoleteTriggerNames(IndexDefinition $index, Watch $watch): array
    {
        return array_values(array_diff($this->allTriggerNames($index, $watch), array_keys($this->triggerDefinitions($index, $watch))));
    }

    /**
     * The TRUNCATE trigger on every partition of a partitioned watched table, at every level:
     * truncating one partition fires only that partition's triggers. pg_partition_tree() lists the
     * partitions when the plan runs (so the plan stays database-free) and nothing for a table that
     * is not partitioned. Each table's schema and name go through %I, so any name is
     * quoted right. The trigger name is the parent's: trigger names are per table. Row-level
     * triggers are cloned to partitions by PostgreSQL (and removed on DETACH); statement-level
     * ones cannot go on them.
     *
     * A detached partition keeps its TRUNCATE trigger, so the triggers to remove are found by
     * name and sync function on any table: with $create those on a table that is no longer in the
     * partition tree, without it (a sync mode without triggers, drop()) all but the parent's, which
     * the caller drops by name. drop() then drops the sync function, which they depend on.
     */
    private function partitionTriggers(IndexDefinition $index, Watch $watch, bool $create): Statement
    {
        $trigger = Sql::string($this->names->triggerName($index, $watch, '_trn'));
        $function = $this->names->syncFunction($index, $watch);
        $table = Sql::string(Sql::ident($watch->table));
        $loops = [sprintf(
            <<<'SQL'
                FOR r IN SELECT n.nspname, c.relname FROM pg_trigger AS g JOIN pg_class AS c ON c.oid = g.tgrelid JOIN pg_namespace AS n ON n.oid = c.relnamespace WHERE g.tgname = %1$s AND g.tgfoid = to_regprocedure(%2$s) AND %3$s LOOP
                        EXECUTE format('DROP TRIGGER %%I ON %%I.%%I', %1$s, r.nspname, r.relname);
                    END LOOP;
                SQL,
            $trigger,
            Sql::string($function . '()'),
            // pg_partition_tree() is empty for a table that is not partitioned: the parent is excluded on its own
            sprintf('g.tgrelid IS DISTINCT FROM to_regclass(%s)', $table) . ($create ? sprintf(' AND g.tgrelid NOT IN (SELECT t.relid FROM pg_partition_tree(to_regclass(%s)) AS t)', $table) : ''),
        )];
        if ($create) {
            $loops[] = sprintf(
                <<<'SQL'
                    FOR r IN SELECT n.nspname, c.relname FROM pg_partition_tree(to_regclass(%1$s)) AS t JOIN pg_class AS c ON c.oid = t.relid JOIN pg_namespace AS n ON n.oid = c.relnamespace WHERE t.level > 0 AND NOT EXISTS (SELECT 1 FROM pg_trigger AS g WHERE g.tgrelid = t.relid AND g.tgname = %2$s AND g.tgfoid = to_regprocedure(%4$s) AND g.tgenabled = 'O') LOOP
                            EXECUTE format('CREATE OR REPLACE TRIGGER %%I AFTER TRUNCATE ON %%I.%%I FOR EACH STATEMENT EXECUTE FUNCTION %%s()', %2$s, r.nspname, r.relname, %3$s);
                        END LOOP;
                    SQL,
                $table,
                $trigger,
                Sql::string($function),
                Sql::string($function . '()'),
            );
        }

        return new Statement(sprintf(
            <<<'SQL'
                DO %1$s
                DECLARE
                    r record;
                BEGIN
                    %2$s
                END
                %1$s
                SQL,
            self::TAG,
            implode("\n    ", $loops),
        ), sprintf($create ? 'TRUNCATE sync on every partition of %s' : 'No TRUNCATE sync on the partitions of %s', $watch->table));
    }

    /**
     * `SET search_path FROM CURRENT` stores the search_path setting of the session that applied the
     * schema, as written: the embedded source query and watch SQL resolve their (usually
     * unqualified) tables through it, whatever the caller's own search_path is. The setting is
     * stored, not the schemas it named then: with the default `"$user", public`, `$user` is
     * evaluated when the function runs, as the calling role (the functions are SECURITY INVOKER),
     * so a caller with a schema of its own name can still shadow a source table. Fuzzphony's own
     * objects are schema-qualified and never depend on it. With $shadow, the same function for the
     * table a full reindex builds (Names::shadow()): two static functions keep the SQL plan-cached,
     * no EXECUTE per batch.
     *
     * While a full reindex runs, the live function logs every id it is given (ADR 0008): a document
     * the live table never had (queued or not yet refreshed when the rebuild loaded it, deleted
     * since) writes nothing there, so the change log trigger alone would miss it. The log comes after
     * the writes: the function takes the live table's lock before the log's, like the swap, so the two
     * never deadlock. It locks the logged rows (see trackFunction()) in id order, one row per id
     * (DO UPDATE cannot touch a row twice in one statement).
     */
    private function refreshFunction(IndexDefinition $index, bool $shadow = false): string
    {
        $table = $shadow ? $this->names->shadow($index) : $this->names->sidecar($index);
        $columns = ['id', 'tsv', self::CAPPED_COLUMN, 'fz', 'exact'];
        // the joined vector is computed once (the lateral subquery below) and read twice: it is the column, and the flag is made from it
        // and so is each field's vector and each fuzzy field's normalised text (v.fv<n>, v.nz<n>): PostgreSQL computes an expression
        // as often as it is written, and stemming is most of what a refresh costs
        $values = ['doc.fz_id', 'v.fz_tsv', self::cappedExpression('v.fz_tsv'), $this->fuzzyExpression($index), $this->exactExpression($index)];
        if ($index->isMultiSource()) {
            array_splice($columns, 1, 0, ['kind', 'src_id']);
            array_splice($values, 1, 0, ['doc.fz_kind', 'doc.fz_src']);
        }
        // a per-field column whose value another column of the row holds (Names::sharedColumns()) is written empty: the readers take
        // the other column for a row with this field_map, and the column itself for a row written under another definition
        $shared = $this->names->sharedColumns($index);
        foreach ($index->fields as $field) {
            $columns[] = $this->names->fieldVectorName($field->name);
            $values[] = isset($shared[$this->names->fieldVectorName($field->name)]) ? "''::tsvector" : self::fieldVectorRef($index, $field);
            if ($field->fuzzy) {
                $columns[] = $this->names->fieldFuzzyName($field->name);
                $values[] = isset($shared[$this->names->fieldFuzzyName($field->name)]) ? "''" : sprintf("coalesce(%s, '')", self::fieldFuzzyRef($index, $field));
            }
        }
        $map = $this->names->fieldMap($index);
        $columns[] = self::FIELD_MAP_COLUMN;
        $values[] = $map === null ? 'NULL::text' : Sql::string($map);
        foreach ($index->manyBestFields() as $field) {
            // the number of values the values table gets for the document (see valuesRefresh(): the non-null ones, at most `limit`); the key is compared as it is, with no cast on the child column, so its index serves the count
            $many = $field->many ?? throw new \LogicException('A rank: best field has many values.');
            $columns[] = $this->names->valueCountName($field->name);
            $key = $index->compositeKey();
            $values[] = sprintf(
                'least(%d, (SELECT count(*) FROM %s AS c WHERE %s AND c.%s IS NOT NULL))::smallint',
                $many->limit,
                Sql::ident($many->from),
                $key === null
                    ? sprintf('c.%s = doc.fz_id', Sql::ident($many->keyColumns()[0]))
                    : KeySql::rowInColumns($key, array_map(static fn(string $c): string => 'c.' . Sql::ident($c), $many->keyColumns()), 'ARRAY[doc.fz_id]'),
                Sql::ident($many->column),
            );
        }
        if ($index->boostColumn !== null) {
            $columns[] = 'boost';
            $values[] = 'doc.fz_boost::double precision';
        }
        if ($index->recencyColumn !== null) {
            $columns[] = 'recency_at';
            $values[] = 'doc.fz_recency::timestamptz';
        }
        foreach ($index->filters as $filter) {
            $columns[] = 'f_' . $filter->name;
            $values[] = sprintf('doc.%s::%s', Sql::ident('flt_' . $filter->name), $filter->many !== null ? 'text[]' : Types::filter($filter->type));
        }
        $columns[] = 'indexed_at';
        $values[] = 'now()';

        $updates = implode(",\n        ", array_map(
            static fn(string $c): string => sprintf('%1$s = EXCLUDED.%1$s', Sql::ident($c)),
            array_slice($columns, 1),
        ));
        $composite = $index->hasCompositeKey();
        $document = DocumentSql::select($index, 'p_ids', canonical: $composite);

        return sprintf(
            <<<'SQL'
                CREATE OR REPLACE FUNCTION %1$s(p_ids %2$s[]) RETURNS integer
                LANGUAGE plpgsql SET search_path FROM CURRENT AS %8$s
                DECLARE
                    written integer;
                BEGIN
                    IF p_ids IS NULL OR cardinality(p_ids) = 0 THEN
                        RETURN 0;
                    END IF;

                    INSERT INTO %3$s AS s (%4$s)
                    SELECT DISTINCT ON (doc.fz_id)
                        %5$s
                    FROM (%6$s) AS doc
                    CROSS JOIN LATERAL (SELECT f.*, %10$s AS fz_tsv FROM (SELECT %12$s OFFSET 0) AS f OFFSET 0) AS v%14$s
                    ORDER BY doc.fz_id
                    ON CONFLICT (id) DO UPDATE SET
                        %7$s;
                    GET DIAGNOSTICS written = ROW_COUNT;

                    %13$s;%9$s%11$s

                    RETURN written;
                END
                %8$s
                SQL,
            $shadow ? $this->names->shadowRefreshFunction($index) : $this->names->refreshFunction($index),
            Types::id($index->idType),
            $table,
            implode(', ', array_map(Sql::ident(...), $columns)),
            implode(",\n        ", $values),
            $document,
            $updates,
            self::TAG,
            $shadow ? '' : sprintf(
                "

    IF to_regclass(%s) IS NOT NULL THEN
        INSERT INTO %s (id) SELECT DISTINCT u.id FROM unnest(p_ids) AS u(id) WHERE u.id IS NOT NULL ORDER BY u.id ON CONFLICT (id) DO UPDATE SET id = EXCLUDED.id;
    END IF;",
                Sql::string($this->names->changes($index)),
                $this->names->changes($index),
            ),
            $this->tsvectorExpression($index),
            $index->manyFields() === [] ? '' : $this->valuesRefresh($index, $table),
            $this->fieldExpressions($index),
            $this->orphanDelete($index, $table, $document),
            // a composite id: the documents are looked up by canonical keys only, so each has one of p_ids as its id; a filter
            // `fz_id = ANY(p_ids)` would search the whole array for every document (hashed only for a constant array, not in the
            // generic plan PL/pgSQL settles on after a few calls): quadratic in the batch size
            $composite ? '' : "\n    WHERE doc.fz_id = ANY(p_ids)",
        );
    }

    /**
     * The refresh function's DELETE of the ids in p_ids the source no longer returns. A single-column id: an anti-join of the
     * documents of p_ids on fz_id. A composite id cannot do that: fz_id is an expression no index serves and the planner, guessing
     * one key, takes a nested loop that compares every candidate with every document (quadratic in the batch size). A single
     * source's composite id instead anti-joins the canonical keys of p_ids on the source's part columns (its key index serves
     * it); a multi-source index with a composite source looks up each candidate's own key (one probe of its source per row).
     * The sidecar's id is COLLATE "C": the parts decoded from it would carry it and no longer match the source's key index, so
     * the per-row form drops it, like p_ids has none.
     */
    private function orphanDelete(IndexDefinition $index, string $table, string $document): string
    {
        $key = $index->compositeKey();
        if ($key !== null) {
            $match = [];
            foreach (KeySql::columns($key) as $i => $column) {
                $match[] = sprintf('%s = x.p%d', $column, $i + 1);
            }

            return sprintf(
                "DELETE FROM %s AS s\n    USING (%s) AS x\n    WHERE s.id = x.k\n      AND NOT EXISTS (SELECT 1 FROM (%s) AS d WHERE %s)",
                $table,
                KeySql::decodedRows($key, 'p_ids', canonical: true, keyed: true),
                DocumentSql::raw($index),
                implode(' AND ', $match),
            );
        }

        return sprintf(
            "DELETE FROM %s AS s\n    WHERE s.id = ANY(p_ids)\n      AND NOT EXISTS (SELECT 1 FROM (%s) AS doc WHERE doc.fz_id = s.id)",
            $table,
            $index->hasCompositeKey() ? DocumentSql::select($index, 'ARRAY[s.id COLLATE "default"]') : $document,
        );
    }

    /**
     * The values table part of the refresh function (an index with many fields only): the rows of the refreshed documents are
     * deleted and written again, one row per value in DocumentSql::manyRows() order (`ord` counts from 0, the first `limit` values),
     * for the documents the sidecar `$table` holds after the write. A rebuild's function (the shadow one) writes the same live
     * values table: a document has one set of rows, whichever table is being built.
     */
    private function valuesRefresh(IndexDefinition $index, string $table): string
    {
        $parts = [];
        // same_row_as: each value row also stores the filter's value of the SAME child row (`{}` when it has none), the other fields' rows NULL
        $sameRow = SameRow::filters($index);
        foreach ($index->manyFields() as $field) {
            $many = $field->many;
            if ($many === null) {
                continue;
            }
            $selected = '';
            $stored = '';
            foreach ($sameRow as $i => $filter) {
                if ($filter->many?->sameRowAs === $field->name) {
                    $selected .= sprintf(', c.%s::text AS fr%d', Sql::ident($filter->many->column), $i);
                    $stored .= sprintf(", CASE WHEN m.fr%1\$d IS NULL THEN '{}'::text[] ELSE ARRAY[m.fr%1\$d] END", $i);
                } else {
                    $stored .= ', NULL::text[]';
                }
            }
            $key = $index->compositeKey();
            if ($key !== null) {
                // a composite id: the child's key columns (paired with the id parts by position) give the document's text key
                $childKey = array_map(static fn(string $c): string => 'c.' . Sql::ident($c), $many->keyColumns());
                $parts[] = sprintf(
                    "SELECT m.doc, %1\$s, m.ord, m.v, setweight(to_tsvector(%2\$s, m.v), '%3\$s'), %4\$s%11\$s
        FROM (SELECT %5\$s AS doc, c.%6\$s::text AS v, (row_number() OVER (PARTITION BY %7\$s ORDER BY c.%6\$s::text, %8\$s) - 1)::integer AS ord%12\$s
              FROM %9\$s AS c WHERE %13\$s AND c.%6\$s IS NOT NULL) AS m
        WHERE m.ord < %10\$d AND EXISTS (SELECT 1 FROM %14\$s AS s WHERE s.id = m.doc)",
                    Sql::string($field->name),
                    $this->names->regconfig($index->text),
                    $field->weight->value,
                    $field->fuzzy ? sprintf('%s(m.v)', $this->names->normFunction()) : "''",
                    KeySql::encode($key, $childKey),
                    Sql::ident($many->column),
                    implode(', ', $childKey),
                    implode(', ', array_map(static fn(string $c): string => 'c.' . Sql::ident($c), $many->idColumns())),
                    Sql::ident($many->from),
                    $many->limit,
                    $stored,
                    $selected,
                    KeySql::rowInColumns($key, $childKey, 'p_ids'),
                    $table,
                );

                continue;
            }
            $parts[] = sprintf(
                "SELECT m.doc, %1\$s, m.ord, m.v, setweight(to_tsvector(%2\$s, m.v), '%3\$s'), %4\$s%12\$s
        FROM (SELECT c.%5\$s::%6\$s AS doc, c.%7\$s::text AS v, (row_number() OVER (PARTITION BY c.%5\$s ORDER BY c.%7\$s::text, c.%8\$s) - 1)::integer AS ord%13\$s
              FROM %9\$s AS c WHERE c.%5\$s = ANY(p_ids) AND c.%7\$s IS NOT NULL) AS m
        WHERE m.ord < %10\$d AND EXISTS (SELECT 1 FROM %11\$s AS s WHERE s.id = m.doc)",
                Sql::string($field->name),
                $this->names->regconfig($index->text),
                $field->weight->value,
                $field->fuzzy ? sprintf('%s(m.v)', $this->names->normFunction()) : "''",
                Sql::ident($many->keyColumns()[0]),
                Types::id($index->idType),
                Sql::ident($many->column),
                Sql::ident($many->idColumns()[0]),
                Sql::ident($many->from),
                $many->limit,
                $table,
                $stored,
                $selected,
            );
        }

        return sprintf(
            "

    DELETE FROM %1\$s WHERE doc = ANY(p_ids);
    INSERT INTO %1\$s (doc, field, ord, v, t, z%3\$s)
        %2\$s;",
            $this->names->values($index),
            implode("
        UNION ALL
        ", $parts),
            implode('', array_map(fn(FilterDefinition $f): string => ', ' . Sql::ident($this->names->sameRowColumnName($f)), $sameRow)),
        );
    }

    /** The values table of an index with several values per document: one row per value (see valuesRefresh()). */
    private function valuesTable(IndexDefinition $index): Statement
    {
        return new Statement(sprintf(
            "CREATE TABLE IF NOT EXISTS %s (
    doc %s NOT NULL,
    field text NOT NULL,
    ord integer NOT NULL,
    v text NOT NULL,
    t tsvector NOT NULL,
    z text NOT NULL DEFAULT '',
    CONSTRAINT %s PRIMARY KEY (doc, field, ord)
)",
            $this->names->values($index),
            Types::idColumn($index),
            Sql::ident($this->names->valuesIndexName($index, 'pkey')),
        ), sprintf('Values table of "%s": one row per value of its many fields (which value matched, highlight)', $index->name));
    }

    /**
     * Logs the id of every live document that changes while a full reindex runs (a row trigger
     * on the live table, created by beginRebuild(), gone with the old table after the swap). It
     * runs as the writer, in the writer's transaction; beginRebuild() grants the log to them. A
     * conflict updates the logged row, which locks it until the writer commits (DO NOTHING would
     * not): a catch-up batch can neither take the id meanwhile nor refresh it from the old state.
     */
    private function trackFunction(IndexDefinition $index): string
    {
        return sprintf(
            <<<'SQL'
                CREATE OR REPLACE FUNCTION %1$s() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS %3$s
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        INSERT INTO %2$s (id) VALUES (OLD.id) ON CONFLICT (id) DO UPDATE SET id = EXCLUDED.id;
                    ELSE
                        INSERT INTO %2$s (id) VALUES (NEW.id) ON CONFLICT (id) DO UPDATE SET id = EXCLUDED.id;
                    END IF;
                    RETURN NULL;
                END
                %3$s
                SQL,
            $this->names->trackFunction($index),
            $this->names->changes($index),
            self::TAG,
        );
    }

    /**
     * Starts a full rebuild next to the live table, in one statement: drops a leftover one,
     * creates the change log (writable by every role that may write the live table) and the
     * empty rebuild table (the current layout, without secondary indexes: shadowIndexes() adds
     * them after the load), and starts logging the live table. It locks the live table first (the
     * lock CREATE TRIGGER needs anyway), which waits for the transactions writing it, so every later
     * change is logged; writers lock the live table before the log, so dropping a leftover log
     * second cannot deadlock with them.
     */
    public function beginRebuild(IndexDefinition $index): string
    {
        return sprintf(
            <<<'SQL'
                DO %1$s
                DECLARE
                    r record;
                BEGIN
                    LOCK TABLE %9$s IN SHARE ROW EXCLUSIVE MODE;
                    DROP TABLE IF EXISTS %2$s;
                    DROP TABLE IF EXISTS %3$s;
                    CREATE TABLE %3$s (id %4$s PRIMARY KEY);
                    FOR r IN SELECT DISTINCT a.grantee
                             FROM pg_class AS c, aclexplode(coalesce(c.relacl, acldefault('r', c.relowner))) AS a
                             WHERE c.oid = %5$s::regclass AND a.privilege_type IN ('INSERT', 'UPDATE', 'DELETE') LOOP
                        EXECUTE format('GRANT SELECT, INSERT, UPDATE ON %%s TO %%s', %6$s, CASE WHEN r.grantee = 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(r.grantee)) END);
                    END LOOP;
                    %7$s;
                    CREATE OR REPLACE TRIGGER %8$s AFTER INSERT OR UPDATE OR DELETE ON %9$s FOR EACH ROW EXECUTE FUNCTION %10$s();
                END
                %1$s
                SQL,
            self::TAG,
            $this->names->shadow($index),
            $this->names->changes($index),
            Types::idColumn($index),
            Sql::string($this->names->sidecar($index)),
            Sql::string($this->names->changes($index)),
            $this->shadowTable($index),
            Sql::ident($this->names->trackFunctionName($index)),
            $this->names->sidecar($index),
            $this->names->trackFunction($index),
        );
    }

    /** The rebuild table: the current layout (columns()), its primary key named for the swap. */
    private function shadowTable(IndexDefinition $index): string
    {
        $columns = $this->columns($index);
        $columns['id'] = Types::idColumn($index) . ' NOT NULL';
        $definitions = array_map(static fn(string $name, string $type): string => sprintf('    %s %s', Sql::ident($name), $type), array_keys($columns), $columns);
        $definitions[] = sprintf('    CONSTRAINT %s PRIMARY KEY (%s)', Sql::ident($this->names->shadowIndexName($this->names->indexName($index, 'pkey'))), Sql::ident('id'));

        return sprintf("CREATE TABLE %s (\n%s\n)", $this->names->shadow($index), implode(",\n", $definitions));
    }

    /**
     * The rebuild table's secondary indexes, built once it is loaded (faster than maintaining
     * them during the load; the table is not live, so nothing waits), and fresh statistics.
     *
     * @return list<string>
     */
    public function shadowIndexes(IndexDefinition $index): array
    {
        $statements = [];
        foreach ($this->indexes($index) as $name => $definition) {
            $statements[] = sprintf('CREATE INDEX IF NOT EXISTS %s ON %s %s', Sql::ident($this->names->shadowIndexName($name)), $this->names->shadow($index), $definition);
        }
        foreach ($this->requiredNames($index, true) as $name) {
            $statements[] = sprintf('ALTER INDEX %s ALTER COLUMN 1 SET STATISTICS %d', $this->names->index($this->names->shadowIndexName($name)), IndexRequirements::STATISTICS);
        }
        $statements[] = sprintf('ANALYZE %s', $this->names->shadow($index));

        return $statements;
    }

    /**
     * Swaps the rebuild in (run under ACCESS EXCLUSIVE on both tables): it gets the live table's
     * grants and owner (it was created by the reindexing role), the live table goes (with its
     * change log trigger), the rebuild takes the live name, its primary key and indexes the live
     * names. plpgsql resolves tables by name: the drop invalidates the cached plans of the live
     * refresh function, which writes the new table from its next call.
     */
    public function swap(IndexDefinition $index): string
    {
        $sidecar = $this->names->sidecar($index);
        $renames = '';
        foreach (array_keys($this->indexes($index)) as $name) {
            $renames .= sprintf("\n    ALTER INDEX %s RENAME TO %s;", $this->names->index($this->names->shadowIndexName($name)), Sql::ident($name));
        }
        $key = $this->names->indexName($index, 'pkey');

        return sprintf(
            <<<'SQL'
                DO %1$s
                DECLARE
                    r record;
                    v_owner text;
                BEGIN
                    FOR r IN SELECT a.privilege_type, a.is_grantable, CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(a.grantee)) END AS grantee
                             FROM pg_class AS c, aclexplode(c.relacl) AS a
                             WHERE c.oid = %2$s::regclass AND a.grantee <> c.relowner LOOP
                        EXECUTE format('GRANT %%s ON %%s TO %%s%%s', r.privilege_type, %3$s, r.grantee, CASE WHEN r.is_grantable THEN ' WITH GRANT OPTION' ELSE '' END);
                    END LOOP;
                    SELECT quote_ident(pg_get_userbyid(relowner)) INTO v_owner FROM pg_class WHERE oid = %2$s::regclass;
                    IF v_owner <> quote_ident(current_user) THEN
                        EXECUTE format('ALTER TABLE %%s OWNER TO %%s', %3$s, v_owner);
                    END IF;
                    DROP TABLE %4$s;
                    ALTER TABLE %5$s RENAME TO %6$s;
                    ALTER TABLE %4$s RENAME CONSTRAINT %7$s TO %8$s;%9$s
                    DROP TABLE %10$s;%11$s
                END
                %1$s
                SQL,
            self::TAG,
            Sql::string($sidecar),
            Sql::string($this->names->shadow($index)),
            $sidecar,
            $this->names->shadow($index),
            Sql::ident($this->names->sidecarName($index)),
            Sql::ident($this->names->shadowIndexName($key)),
            Sql::ident($key),
            $renames,
            $this->names->changes($index),
            // the values rows of a document the rebuild did not find any more (a rebuild writes the live values table as it goes)
            $index->manyFields() === [] ? '' : sprintf("
                    DELETE FROM %1\$s AS v WHERE NOT EXISTS (SELECT 1 FROM %2\$s AS s WHERE s.id = v.doc);", $this->names->values($index), $sidecar),
        );
    }

    /** Discards a rebuild: the change log trigger, the rebuild table and the log. */
    public function discardRebuild(IndexDefinition $index): string
    {
        return sprintf(
            'DO %1$s BEGIN IF to_regclass(%2$s) IS NOT NULL THEN DROP TRIGGER IF EXISTS %3$s ON %4$s; END IF; DROP TABLE IF EXISTS %5$s; DROP TABLE IF EXISTS %6$s; END %1$s',
            self::TAG,
            Sql::string($this->names->sidecar($index)),
            Sql::ident($this->names->trackFunctionName($index)),
            $this->names->sidecar($index),
            $this->names->shadow($index),
            $this->names->changes($index),
        );
    }

    /**
     * Completes a pending full-rebuild request (the "*" queue row, see truncateBranch()) after a
     * full run that started at $started (the database clock) succeeded: only a job queued before
     * that, since the run read the source after its TRUNCATE; a newer one stays for the next run.
     * Clears the index's recorded rebuild failure too. Each half is skipped without its table (or
     * the failure columns of an older schema) or without the rights to change it.
     */
    public function completeRebuildRequest(IndexDefinition $index, string $started): string
    {
        return sprintf(
            'DO %1$s BEGIN IF to_regclass(%2$s) IS NOT NULL THEN IF has_table_privilege(%2$s, \'SELECT\') AND has_table_privilege(%2$s, \'DELETE\') THEN DELETE FROM %3$s WHERE index_name = %4$s AND %8$s AND queued_at <= %5$s::timestamptz; END IF; END IF; IF EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass(%6$s) AND attname = \'rebuild_failures\' AND NOT attisdropped) THEN IF has_table_privilege(%6$s, \'SELECT\') AND has_table_privilege(%6$s, \'UPDATE\') THEN UPDATE %7$s SET rebuild_failed_at = NULL, rebuild_failures = NULL, rebuild_error = NULL WHERE index_name = %4$s AND rebuild_failures IS NOT NULL; END IF; END IF; END %1$s',
            self::TAG,
            Sql::string($this->names->queue()),
            $this->names->queue(),
            Sql::string($index->name),
            Sql::string($started),
            Sql::string($this->names->meta()),
            $this->names->meta(),
            $index->onlySource !== null ? 'doc_id = ' . Sql::string(IndexSource::rebuildRequestKey($index->onlySource)) : ($index->isMultiSource() ? "(doc_id = '*' OR starts_with(doc_id, '*:'))" : "doc_id = '*'"),
        );
    }

    private function syncFunction(IndexDefinition $index, Watch $watch): string
    {
        $columns = $this->relevantColumns($index, $watch);
        // First, so a TRUNCATE never reaches the NEW / OLD references below.
        $body = [$this->truncateBranch($index, $watch)];
        if ($columns !== null) {
            // The key column must always be treated as relevant: even when it's not itself a
            // field/filter/boost/recency column, a key-column UPDATE moves the row's identity out
            // from under the old document and in under a new one, and both refreshes are required.
            $diff = implode(' OR ', array_map(
                static fn(string $c): string => sprintf('NEW.%1$s IS DISTINCT FROM OLD.%1$s', Sql::ident($c)),
                array_unique([...$columns, ...$watch->keyColumnList()]),
            ));
            $body[] = sprintf("    IF TG_OP = 'UPDATE' AND NOT (%s) THEN\n        RETURN NULL;\n    END IF;", $diff);
        }
        foreach (['NEW' => "TG_OP <> 'DELETE'", 'OLD' => "TG_OP <> 'INSERT'"] as $record => $condition) {
            $affected = WatchSql::affected($watch, $record);
            $action = $index->sync === SyncMode::Trigger
                ? sprintf(
                    'PERFORM %s(ARRAY(SELECT %s FROM (%s) AS %s WHERE %s));',
                    $this->names->refreshFunction($index),
                    $this->keyExpression($index, $watch, false),
                    $affected,
                    WatchSql::documents($index, $watch->source),
                    WatchSql::present($index, $watch->source),
                )
                : sprintf(
                    "INSERT INTO %s (index_name, doc_id)\n        SELECT %s, %s FROM (%s) AS %s WHERE %s\n        ON CONFLICT (index_name, doc_id) DO NOTHING;",
                    $this->names->queue(),
                    Sql::string($index->name),
                    $this->keyExpression($index, $watch, true),
                    $affected,
                    WatchSql::documents($index, $watch->source),
                    WatchSql::present($index, $watch->source),
                );
            $body[] = sprintf("    IF %s THEN\n        %s\n    END IF;", $condition, $action);
        }

        return sprintf(
            "CREATE OR REPLACE FUNCTION %s() RETURNS trigger\nLANGUAGE plpgsql SET search_path FROM CURRENT AS " . self::TAG . "\nBEGIN\n%s\n    RETURN NULL;\nEND\n" . self::TAG,
            $this->names->syncFunction($index, $watch),
            implode("\n", $body),
        );
    }

    private function statementSyncFunction(IndexDefinition $index, Watch $watch): string
    {
        $columns = $this->relevantColumns($index, $watch);
        $body = $columns === null
            ? $this->statementBodyUnfiltered($index, $watch)
            : $this->statementBodyFiltered($index, $watch, $columns);

        // The TRUNCATE branch comes first, so a TRUNCATE never reaches a transition table (none is registered for it).
        return sprintf(
            "CREATE OR REPLACE FUNCTION %s() RETURNS trigger\nLANGUAGE plpgsql SET search_path FROM CURRENT AS " . self::TAG . "\nBEGIN\n%s\n%s\n    RETURN NULL;\nEND\n" . self::TAG,
            $this->names->syncFunction($index, $watch),
            $this->truncateBranch($index, $watch),
            $body,
        );
    }

    /**
     * The TRUNCATE branch of both trigger levels. A TRUNCATE invocation has no NEW / OLD row and
     * no transition table, so this branch never references them and returns right away.
     *
     * - The index's own source table was truncated and the source really is empty now: the index
     *   is emptied too (and, in queue mode, whatever it still had queued is dropped). The emptiness
     *   is checked, not assumed: TRUNCATE ONLY on a table-inheritance parent fires this trigger while
     *   "SELECT * FROM parent" still returns the child tables' rows. Queue rows another transaction
     *   holds (a running worker) are skipped, so this never waits on the worker's row locks; the
     *   worker refreshes those ids itself and the refresh deletes them from the now empty index.
     *   While a full reindex runs, the queue is kept: the worker's refreshes log the ids for it.
     * - Any other watched table (or a source that is not empty): its rows are gone, so the affected
     *   documents cannot be told apart. Trigger mode resyncs every document that is indexed or that
     *   the source now returns, inside the truncating transaction (expensive on a big index). Queue
     *   mode queues one full-rebuild job, the queue row (index, '*'), which the worker runs next to
     *   the live index; processQueue() never takes it. A TRUNCATE while it is queued moves its
     *   queued_at on (the statement's clock, not the transaction's): a full run completes only a
     *   job queued before it started (completeRebuildRequest()).
     */
    private function truncateBranch(IndexDefinition $index, Watch $watch): string
    {
        $sidecar = $this->names->sidecar($index);
        // a multi-source index rebuilds the source of the watch only: its rows (kind) and its documents
        $kind = $index->isMultiSource() ? $watch->source : null;
        $ids = $kind === null ? sprintf(
            'SELECT s.id FROM %s AS s UNION SELECT doc.fz_id::%s FROM (%s) AS doc WHERE doc.fz_id IS NOT NULL',
            $sidecar,
            Types::id($index->idType),
            DocumentSql::select($index),
        ) : sprintf(
            'SELECT s.id FROM %s AS s WHERE s.kind = %s UNION SELECT doc.fz_id FROM (%s) AS doc WHERE doc.fz_id IS NOT NULL',
            $sidecar,
            Sql::string($kind),
            DocumentSql::select($index->withOnlySource($kind)),
        );
        $resync = $index->sync === SyncMode::Trigger
            ? sprintf('PERFORM %s(ARRAY(%s));', $this->names->refreshFunction($index), $ids)
            : sprintf(
                "INSERT INTO %s (index_name, doc_id, queued_at) VALUES (%s, %s, clock_timestamp())
        ON CONFLICT (index_name, doc_id) DO UPDATE SET queued_at = clock_timestamp();",
                $this->names->queue(),
                Sql::string($index->name),
                Sql::string($kind === null ? '*' : IndexSource::rebuildRequestKey($kind)),
            );
        $ownTable = $index->sourceOf($watch)->table;
        if ($ownTable === null || $watch->table !== $ownTable) {
            return sprintf("    IF TG_OP = 'TRUNCATE' THEN
        %s
        RETURN NULL;
    END IF;", $resync);
        }

        $wipe = [$kind === null ? sprintf('DELETE FROM %s;', $sidecar) : sprintf('DELETE FROM %s WHERE kind = %s;', $sidecar, Sql::string($kind))];
        if ($index->manyFields() !== []) {
            $wipe[] = sprintf('DELETE FROM %s;', $this->names->values($index));
        }
        if ($index->sync === SyncMode::Queue) {
            $wipe[] = sprintf(
                // not while a full reindex runs: the worker refreshes those ids (which logs them), a
                // document the rebuild loaded from the queued changes would otherwise survive the swap
                'IF to_regclass(%3$s) IS NULL THEN DELETE FROM %1$s WHERE ctid IN (SELECT ctid FROM %1$s WHERE index_name = %2$s%4$s FOR UPDATE SKIP LOCKED); END IF;',
                $this->names->queue(),
                Sql::string($index->name),
                Sql::string($this->names->changes($index)),
                $kind === null ? '' : sprintf(' AND starts_with(doc_id, %s)', Sql::string($kind . ':')),
            );
        }

        return sprintf(
            "    IF TG_OP = 'TRUNCATE' THEN
        IF NOT EXISTS (SELECT 1 FROM %s) THEN
            %s
        ELSE
            %s
        END IF;
        RETURN NULL;
    END IF;",
            Sql::ident($ownTable),
            implode("\n            ", $wipe),
            str_replace("\n        ", "\n            ", $resync),
        );
    }

    /** Unfiltered: today's two combined-condition branches, unchanged — byte-identical output. */
    private function statementBodyUnfiltered(IndexDefinition $index, Watch $watch): string
    {
        $body = [];
        foreach (['fz_new' => "TG_OP IN ('INSERT', 'UPDATE')", 'fz_old' => "TG_OP IN ('UPDATE', 'DELETE')"] as $rows => $condition) {
            $source = sprintf('%s AS r CROSS JOIN LATERAL (%s) AS %s', $rows, WatchSql::affected($watch, 'r'), WatchSql::documents($index, $watch->source));
            $body[] = sprintf("    IF %s THEN\n        %s\n    END IF;", $condition, $this->statementAction($index, $watch, $source));
        }

        return implode("\n", $body);
    }

    /**
     * Filtered: three mutually exclusive branches (INSERT / UPDATE / DELETE), so a query naming
     * both transition tables is only ever reached during the _upd trigger invocation, where both
     * are actually registered. The UPDATE branch runs twice (once from the new row's perspective,
     * once from the old row's), matching the unfiltered version's existing dual computation; each
     * is restricted via a LEFT JOIN to rows whose relevant columns changed, or whose correlating
     * key has no match on the other side at all (conservatively treated as changed, rather than
     * silently dropped as an inner join would).
     *
     * @param list<string> $columns
     */
    private function statementBodyFiltered(IndexDefinition $index, Watch $watch, array $columns): string
    {
        // a row whose key has no match on the other side: the first key column of the LEFT JOINed row is NULL
        $key = Sql::ident($watch->keyColumnList()[0]);
        $body = [];
        $body[] = sprintf("    IF TG_OP = 'INSERT' THEN\n        %s\n    END IF;", $this->statementAction($index, $watch, $this->statementSource($index, $watch, 'fz_new', 'r')));
        $body[] = sprintf("    IF TG_OP = 'DELETE' THEN\n        %s\n    END IF;", $this->statementAction($index, $watch, $this->statementSource($index, $watch, 'fz_old', 'r')));

        $diffNew = implode(' OR ', array_map(static fn(string $c): string => sprintf('r.%1$s IS DISTINCT FROM o.%1$s', Sql::ident($c)), $columns));
        $diffOld = implode(' OR ', array_map(static fn(string $c): string => sprintf('r.%1$s IS DISTINCT FROM n.%1$s', Sql::ident($c)), $columns));
        // Both perspectives correlate on the same key, from the same "r" alias, so the affected-ids
        // expression itself (not just the key column) is identical either way.
        $affected = WatchSql::affected($watch, 'r');
        $updateNewSource = sprintf('fz_new AS r LEFT JOIN fz_old o ON %s CROSS JOIN LATERAL (%s) AS %s', WatchSql::sameKey($watch, 'o', 'r'), $affected, WatchSql::documents($index, $watch->source));
        $updateOldSource = sprintf('fz_old AS r LEFT JOIN fz_new n ON %s CROSS JOIN LATERAL (%s) AS %s', WatchSql::sameKey($watch, 'n', 'r'), $affected, WatchSql::documents($index, $watch->source));
        $body[] = sprintf(
            "    IF TG_OP = 'UPDATE' THEN\n        %s\n        %s\n    END IF;",
            $this->statementAction($index, $watch, $updateNewSource, sprintf('o.%1$s IS NULL OR (%2$s)', $key, $diffNew)),
            $this->statementAction($index, $watch, $updateOldSource, sprintf('n.%1$s IS NULL OR (%2$s)', $key, $diffOld)),
        );

        return implode("\n", $body);
    }

    private function statementSource(IndexDefinition $index, Watch $watch, string $transitionTable, string $alias): string
    {
        return sprintf('%s AS %s CROSS JOIN LATERAL (%s) AS %s', $transitionTable, $alias, WatchSql::affected($watch, $alias), WatchSql::documents($index, $watch->source));
    }

    /**
     * The stored key of a document id `a.doc_id` a watch query returned: a single-source index casts it to its id type (the queue
     * keeps text); a multi-source index builds `<kind>:<id>` of the watch's source.
     */
    private function keyExpression(IndexDefinition $index, Watch $watch, bool $queue): string
    {
        if ($watch->source !== null && $index->isMultiSource()) {
            return WatchSql::key($index, $watch->source, 'a.doc_id::text');
        }

        return WatchSql::key($index, null, $queue ? 'a.doc_id::text' : 'a.doc_id::' . Types::id($index->idType));
    }

    private function statementAction(IndexDefinition $index, Watch $watch, string $source, ?string $extraWhere = null): string
    {
        $where = $extraWhere !== null ? sprintf('%s AND (%s)', WatchSql::present($index, $watch->source), $extraWhere) : WatchSql::present($index, $watch->source);

        return $index->sync === SyncMode::Trigger
            ? sprintf(
                'PERFORM %s(ARRAY(SELECT DISTINCT %s FROM %s WHERE %s));',
                $this->names->refreshFunction($index),
                $this->keyExpression($index, $watch, false),
                $source,
                $where,
            )
            : sprintf(
                "INSERT INTO %s (index_name, doc_id)\n        SELECT DISTINCT %s, %s FROM %s WHERE %s\n        ON CONFLICT (index_name, doc_id) DO NOTHING;",
                $this->names->queue(),
                Sql::string($index->name),
                $this->keyExpression($index, $watch, true),
                $source,
                $where,
            );
    }

    /** The dictionary that stems (and, for most languages, drops stop words) in the configuration. */
    public function stemDictionaryName(TextConfig $config): string
    {
        return $config->language === 'simple' ? 'simple' : $config->language . '_stem';
    }

    /**
     * unaccent is a filtering dictionary: the stem dictionary after it checks its stop-word list
     * against the unaccented token, so accented stop words ("für", "és", "à") would survive. A
     * stop-word-only dictionary (ACCEPT = false: drops a stop word, passes everything else on)
     * therefore runs first, with the stem dictionary's own list, read from the catalog. Languages
     * whose stem dictionary has no list get none. The mapping is always (re)applied, so running
     * this again repairs a configuration created without the stop-word dictionary.
     */
    private function textConfig(TextConfig $config): Statement
    {
        $name = $this->names->textConfigName($config);
        $stop = $this->names->stopDictionaryName($config);

        return new Statement(sprintf(
            <<<'SQL'
                DO %8$s
                DECLARE
                    v_stopwords text;
                BEGIN
                    IF NOT EXISTS (SELECT 1 FROM pg_ts_config c JOIN pg_namespace n ON n.oid = c.cfgnamespace WHERE c.cfgname = %1$s AND n.nspname = %10$s) THEN
                        CREATE TEXT SEARCH CONFIGURATION %2$s (COPY = %3$s);
                    END IF;
                    SELECT substring(dictinitoption FROM 'stopwords *= *''([[:alnum:]_]+)''') INTO v_stopwords
                    FROM pg_ts_dict WHERE oid = %5$s::regdictionary;
                    IF v_stopwords IS NULL THEN
                        ALTER TEXT SEARCH CONFIGURATION %2$s
                            ALTER MAPPING FOR hword, hword_part, word WITH %4$s.unaccent, %6$s;
                    ELSE
                        IF NOT EXISTS (SELECT 1 FROM pg_ts_dict d JOIN pg_namespace n ON n.oid = d.dictnamespace WHERE d.dictname = %7$s AND n.nspname = %10$s) THEN
                            EXECUTE format('CREATE TEXT SEARCH DICTIONARY %%I.%%I (TEMPLATE = pg_catalog.simple, STOPWORDS = %%L, ACCEPT = false)', %10$s, %7$s, v_stopwords);
                        END IF;
                        ALTER TEXT SEARCH CONFIGURATION %2$s
                            ALTER MAPPING FOR hword, hword_part, word WITH %9$s, %4$s.unaccent, %6$s;
                    END IF;
                END
                %8$s
                SQL,
            Sql::string($name),
            $this->names->textConfig($config),
            Sql::ident($config->language),
            $this->names->extension(),
            Sql::string(Sql::ident($this->stemDictionaryName($config))),
            Sql::ident($this->stemDictionaryName($config)),
            Sql::string($stop),
            self::TAG,
            $this->names->stopDictionary($config),
            Sql::string($this->names->schema),
        ), sprintf('Text search configuration "%s" (%s stemming + accent folding, accented stop words dropped)', $name, $config->language));
    }

    private function tsvectorExpression(IndexDefinition $index): string
    {
        return implode(' || ', array_map(
            static fn(FieldDefinition $field): string => 'f.' . self::fieldVectorAlias($index, $field),
            $index->fields,
        ));
    }

    /** The refresh's per-row values, computed once: each field's vector (fv<n>) and each fuzzy field's normalised text (nz<n>). */
    private function fieldExpressions(IndexDefinition $index): string
    {
        $expressions = [];
        foreach ($index->fields as $field) {
            $expressions[] = sprintf('%s AS %s', $this->fieldVectorExpression($index, $field), self::fieldVectorAlias($index, $field));
        }
        foreach ($index->fuzzyFields() as $field) {
            $expressions[] = sprintf('%s AS %s', $this->fieldFuzzyExpression($index, $field), self::fieldFuzzyAlias($index, $field));
        }

        return implode(",\n            ", $expressions);
    }

    private static function fieldVectorAlias(IndexDefinition $index, FieldDefinition $field): string
    {
        return 'fv' . (int) array_search($field, $index->fields, true);
    }

    private static function fieldFuzzyAlias(IndexDefinition $index, FieldDefinition $field): string
    {
        return 'nz' . (int) array_search($field, $index->fields, true);
    }

    private static function fieldVectorRef(IndexDefinition $index, FieldDefinition $field): string
    {
        return 'v.' . self::fieldVectorAlias($index, $field);
    }

    private static function fieldFuzzyRef(IndexDefinition $index, FieldDefinition $field): string
    {
        return 'v.' . self::fieldFuzzyAlias($index, $field);
    }

    /** One field's part of tsv, and its own t_<field> column. */
    private function fieldVectorExpression(IndexDefinition $index, FieldDefinition $field): string
    {
        return sprintf(
            "setweight(to_tsvector(%s, %s), '%s')",
            $this->names->regconfig($index->text),
            $field->code ? $this->codeText($field) : ($field->isCjk() ? sprintf("%s(coalesce(doc.%s::text, ''))", $this->names->cjkTokensFunction(), Sql::ident('fld_' . $field->name)) : sprintf("coalesce(doc.%s::text, '')", Sql::ident('fld_' . $field->name))),
            $field->weight->value,
        );
    }

    /**
     * A code field's text as it is indexed: every run of non-alphanumeric characters is one space (the normaliser's rule, which is
     * the query compiler's: "INV-001" -> "inv 001", "AB-12/3" -> "ab 12 3"), followed by each blank-separated piece that had
     * separators written without them ("inv001", "ab123"), so "INV001" finds "INV-001" too. The index's own text configuration
     * then reads it like the query side reads a word, so what is typed always reaches what is stored.
     */
    private function codeText(FieldDefinition $field): string
    {
        $norm = $this->names->normFunction();
        $text = sprintf("coalesce(doc.%s::text, '')", Sql::ident('fld_' . $field->name));

        return sprintf(
            "(%1\$s(%2\$s) || coalesce(' ' || (SELECT string_agg(replace(%1\$s(w.piece), ' ', ''), ' ') FROM regexp_split_to_table(%2\$s, '[[:space:]]+') AS w(piece) WHERE %1\$s(w.piece) LIKE '%% %%'), ''))",
            $norm,
            $text,
        );
    }

    private function fuzzyExpression(IndexDefinition $index): string
    {
        $fields = $index->fuzzyFields();
        if ($fields === []) {
            return "''";
        }

        return sprintf("coalesce(concat_ws(' ', %s), '')", implode(', ', array_map(static fn(FieldDefinition $field): string => self::fieldFuzzyRef($index, $field), $fields)));
    }

    /** One fuzzy field's normalised text: its part of fz, and (coalesced) its own z_<field> column. */
    private function fieldFuzzyExpression(IndexDefinition $index, FieldDefinition $field): string
    {
        return sprintf('%s(doc.%s::text)', $this->names->normFunction($index->hasCjk()), Sql::ident('fld_' . $field->name));
    }

    private function exactExpression(IndexDefinition $index): string
    {
        $primary = $index->primaryField();

        return sprintf("coalesce(%s, '')", $primary->fuzzy ? self::fieldFuzzyRef($index, $primary) : $this->fieldFuzzyExpression($index, $primary));
    }
}
