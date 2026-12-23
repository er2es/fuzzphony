<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Schema;

use Fuzzphony\Core\Definition\DefinitionValidator;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\IndexSource;
use Fuzzphony\Core\Definition\SyncMode;
use Fuzzphony\Core\Definition\TriggerLevel;
use Fuzzphony\Core\Definition\Watch;
use Fuzzphony\Core\Schema\Statement;
use Fuzzphony\Engine\Postgres\Sql\Ident;
use Fuzzphony\Engine\Postgres\Sql\Sql;

/**
 * @internal The shared trigger of a watched table and the shared change log (queue sync with statement-level triggers).
 *
 * One set of triggers per watched TABLE, whatever the number of indexes watching it, appends the key of every changed row
 * (and, for an UPDATE, which of the watched columns changed) to one log. Each index keeps its own position in the log
 * (`fuzzphony_watches.cur_xid`) and its drain function turns the entries after that position into queue rows: it maps a key to
 * document ids with the index's own watch query, so the write itself costs one INSERT whatever the number of indexes.
 *
 * An entry is read once its transaction is over: the position is a transaction id and an index reads the entries below the
 * oldest transaction that is still running, so a transaction that commits late can never be skipped. The trigger is rebuilt from
 * the watches (fuzzphony_watch_install()) by every apply and every drop, and removed when the last watch of the table is gone.
 */
final readonly class SharedWatch
{
    private const string TAG = DefinitionValidator::DOLLAR_QUOTE_TAG;

    /**
     * The log entries one drain call moves at most (it stops before the transaction that would pass it; a single transaction is never
     * split, so one that logged more is moved whole). The drain is called again until the log is empty: a bulk change becomes several
     * short transactions instead of one that holds the registry row and the xmin back.
     */
    public const int DRAIN_LOG_ROWS = 20000;

    /**
     * True for a watch `w` whose position is ahead of every transaction id this cluster has handed out: the row came with a logical
     * restore (pg_dump), so the positions and the log entries carry the ids of another cluster and nothing would be read until this one
     * catches up with them.
     */
    public const string RESTORED = 'w.cur_xid > pg_snapshot_xmax(pg_current_snapshot())::text::bigint';

    public function __construct(private Names $names) {}

    /**
     * Whether the index's changes go through the shared trigger: queue sync at statement level (the defaults). An index with a
     * composite id or a composite watch key keeps its own statement-level triggers that write its queue directly: the shared log
     * holds the text of one key column per row, and the install function every watched table shares stays as it is.
     */
    public static function applies(IndexDefinition $index): bool
    {
        return $index->sync === SyncMode::Queue && $index->triggerLevel === TriggerLevel::Statement && !self::compositeKeyed($index);
    }

    /** Whether the index has a composite id or watches a table by a composite key. */
    public static function compositeKeyed(IndexDefinition $index): bool
    {
        return $index->hasCompositeKey() || array_any($index->effectiveWatches(), static fn(Watch $w): bool => $w->keyColumns !== []);
    }

    /** @return list<Statement> the shared log, the watches and the function that builds the shared trigger */
    public function shared(): array
    {
        return [
            new Statement(sprintf(
                "CREATE TABLE IF NOT EXISTS %s (\n    tbl text NOT NULL,\n    xid bigint NOT NULL,\n    at timestamptz NOT NULL DEFAULT now(),\n    op text NOT NULL,\n    key_column text NOT NULL,\n    key text,\n    chg jsonb\n)",
                $this->names->watchLog(),
            ), 'Change log shared by all indexes: the keys of the rows that changed in a watched table'),
            new Statement(Guard::createIndex($this->names->index($this->names->watchLogIndexName()), sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (tbl, xid)', Ident::quote($this->names->watchLogIndexName()), $this->names->watchLog())), 'Change log by table and transaction'),
            new Statement(sprintf(
                "CREATE TABLE IF NOT EXISTS %s (\n    index_name text NOT NULL,\n    watch_no integer NOT NULL,\n    tbl text NOT NULL,\n    fn text NOT NULL,\n    key_column text NOT NULL,\n    columns jsonb,\n    cur_xid bigint NOT NULL,\n    bad_rows bigint NOT NULL DEFAULT 0,\n    bad_at timestamptz,\n    PRIMARY KEY (index_name, watch_no)\n)",
                $this->names->watches(),
            ), 'Which index watches which table, how far in the change log it has read, and how many log rows it could not apply'),
            ...array_map(fn(array $c): Statement => new Statement(sprintf('DO %1$s BEGIN IF NOT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass(%2$s) AND attname = %3$s AND NOT attisdropped) THEN ALTER TABLE %4$s ADD COLUMN %6$s %5$s; END IF; END %1$s', self::TAG, Sql::string($this->names->watches()), Sql::string($c[0]), $this->names->watches(), $c[1], $c[0]), 'Count of log rows with an unusable key (skipped, never retried)'), [['bad_rows', 'bigint NOT NULL DEFAULT 0'], ['bad_at', 'timestamptz']]),
            new Statement(sprintf('DO %1$s BEGIN IF NOT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass(%2$s) AND attname = \'source\' AND NOT attisdropped) THEN ALTER TABLE %3$s ADD COLUMN source text NOT NULL DEFAULT \'\'; END IF; END %1$s', self::TAG, Sql::string($this->names->watches()), $this->names->watches()), 'Which source of a multi-source index a watch belongs to (empty for a single-source index)'),
            new Statement(Guard::createIndex($this->names->index($this->names->watchLogIndexName() . '_w'), sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (tbl)', Ident::quote($this->names->watchLogIndexName() . '_w'), $this->names->watches())), 'Watches by table'),
            new Statement($this->installFunction(), 'Builds (or removes) the shared trigger of a watched table from the watches'),
        ];
    }

    /**
     * Records the index's watches and rebuilds the shared trigger of every table it watches, or watched until now.
     *
     * @param callable(IndexDefinition, Watch): ?list<string> $columns
     */
    public function register(IndexDefinition $index, callable $columns): Statement
    {
        $name = Sql::string($index->name);
        $reg = $this->names->watches();
        $rows = [];
        $compare = [];
        $new = [];
        $multi = $index->isMultiSource();
        if (self::applies($index)) {
            foreach ($index->effectiveWatches() as $no => $watch) {
                $cols = $columns($index, $watch);
                $tbl = Sql::string(Ident::quote($watch->table));
                $fn = Sql::string($this->names->watchFunctionName($watch->table));
                $rows[] = sprintf(
                    '(%1$s, %2$d, %3$s, %4$s, %5$s, %6$s, coalesce((v_old ->> %3$s)::bigint, pg_snapshot_xmin(pg_current_snapshot())::text::bigint)%7$s)',
                    $name,
                    $no,
                    $tbl,
                    $fn,
                    Sql::string($watch->keyColumn),
                    $cols === null ? 'NULL::jsonb' : 'to_jsonb(ARRAY[' . implode(', ', array_map(Sql::string(...), $cols)) . ']::text[])',
                    $multi ? ', ' . Sql::string((string) $watch->source) : '',
                );
                $compare[] = sprintf('(%d, %s, %s, %s, %s%s)', $no, $tbl, $fn, Sql::string($watch->keyColumn), $cols === null ? 'NULL::jsonb' : 'to_jsonb(ARRAY[' . implode(', ', array_map(Sql::string(...), $cols)) . ']::text[])', $multi ? ', ' . Sql::string((string) $watch->source) : '');
                $new[] = sprintf('jsonb_build_array(%s, %s)', $tbl, $fn);
            }
        }
        $upsert = $rows === [] ? '' : sprintf(
            "INSERT INTO %1\$s AS w (index_name, watch_no, tbl, fn, key_column, columns, cur_xid%3\$s) VALUES\n        %2\$s\n        ON CONFLICT (index_name, watch_no) DO UPDATE SET fn = EXCLUDED.fn, key_column = EXCLUDED.key_column, columns = EXCLUDED.columns,%4\$s\n            cur_xid = EXCLUDED.cur_xid, tbl = EXCLUDED.tbl;",
            $reg,
            implode(",\n        ", $rows),
            $multi ? ', source' : '',
            $multi ? ' source = EXCLUDED.source,' : '',
        );
        if ($upsert !== '') {
            // upsert only when the registered rows differ: a drain holds its row FOR UPDATE for the whole transaction, so even a no-op
            // ON CONFLICT DO UPDATE would wait for it (and fail after lock_timeout)
            $cols = 'tbl, fn, key_column, columns' . ($multi ? ', source' : '');
            $upsert = sprintf(
                "IF (SELECT count(*) FROM %1\$s WHERE index_name = %2\$s AND watch_no < %3\$d) <> %3\$d OR EXISTS (SELECT 1 FROM (VALUES %4\$s) AS v(watch_no, %5\$s) LEFT JOIN %1\$s AS w ON w.index_name = %2\$s AND w.watch_no = v.watch_no WHERE ROW(w.%6\$s) IS DISTINCT FROM ROW(v.%7\$s)) THEN
        %8\$s
        END IF;",
                $reg,
                $name,
                count($rows),
                implode(', ', $compare),
                $cols,
                str_replace(', ', ', w.', $cols),
                str_replace(', ', ', v.', $cols),
                $upsert,
            );
        }

        return new Statement(sprintf(
            <<<'SQL'
                DO %1$s
                DECLARE
                    r record;
                    v_old jsonb := coalesce((SELECT jsonb_object_agg(tbl, pos) FROM (SELECT tbl, min(cur_xid) AS pos FROM %2$s WHERE index_name = %3$s GROUP BY tbl) AS o), '{}'::jsonb);
                    v_tables jsonb := jsonb_build_array(%4$s) || coalesce((SELECT jsonb_agg(DISTINCT jsonb_build_array(tbl, fn)) FROM %2$s WHERE index_name = %3$s), '[]'::jsonb);
                BEGIN
                    DELETE FROM %2$s WHERE index_name = %3$s AND watch_no >= %5$d;
                    %6$s
                    FOR r IN SELECT e->>0 AS tbl, e->>1 AS fn FROM jsonb_array_elements(v_tables) WITH ORDINALITY AS t(e, n) GROUP BY 1, 2 ORDER BY min(n) LOOP
                        PERFORM %7$s(r.tbl, r.fn);
                    END LOOP;
                END
                %1$s
                SQL,
            self::TAG,
            $reg,
            $name,
            $new === [] ? '' : implode(', ', $new),
            count($rows),
            $upsert,
            $this->names->watchInstallFunction(),
        ), sprintf($rows === [] ? 'No shared trigger for "%s" (%s sync, %s level)' : 'Shared trigger and change log watches of "%s"', $index->name, $index->sync->value, $index->triggerLevel->value));
    }

    /** Forgets the watches of an index and removes the shared trigger of every table nobody watches any more. */
    public function unregister(IndexDefinition $index): Statement
    {
        return new Statement(sprintf(
            <<<'SQL'
                DO %1$s
                DECLARE
                    r record;
                    v_tables jsonb;
                BEGIN
                    IF to_regclass(%2$s) IS NOT NULL THEN
                        WITH gone AS (DELETE FROM %3$s WHERE index_name = %4$s RETURNING tbl, fn)
                        SELECT coalesce(jsonb_agg(DISTINCT jsonb_build_array(tbl, fn)), '[]'::jsonb) INTO v_tables FROM gone;
                        IF to_regprocedure(%5$s) IS NOT NULL THEN
                            FOR r IN SELECT e->>0 AS tbl, e->>1 AS fn FROM jsonb_array_elements(v_tables) AS e LOOP
                                PERFORM %6$s(r.tbl, r.fn);
                            END LOOP;
                        END IF;
                    END IF;
                END
                %1$s
                SQL,
            self::TAG,
            Sql::string($this->names->watches()),
            $this->names->watches(),
            Sql::string($index->name),
            Sql::string($this->names->watchInstallFunction() . '(text, text)'),
            $this->names->watchInstallFunction(),
        ), sprintf('Remove the watches of "%s" and the shared triggers nobody needs any more', $index->name));
    }

    /**
     * Moves what the shared log has recorded for the index since its last drain into its queue: for every watch the document ids
     * its query returns for the changed keys (only the changes that touch a column it lists, when it lists some) and the effect of
     * a TRUNCATE. Returns the number of queue rows added. Several workers may call it at once: a watch another one is draining is
     * skipped.
     *
     * @param callable(IndexDefinition, Watch): ?list<string> $columns
     */
    public function drainFunction(IndexDefinition $index, callable $columns, string $sidecar, string $changesTable): string
    {
        $name = Sql::string($index->name);
        $log = $this->names->watchLog();
        $reg = $this->names->watches();
        $queue = $this->names->queue();
        $body = [];
        $tables = [];
        foreach ($index->effectiveWatches() as $no => $watch) {
            $tbl = Ident::quote($watch->table);
            $cols = $columns($index, $watch);
            $tables[$tbl] = true;
            $relevant = $cols === null ? 'true' : sprintf("(r.op <> 'U' OR jsonb_exists_any(r.chg, ARRAY[%s]::text[]))", implode(', ', array_map(Sql::string(...), ['*', ...$cols])));
            // a key that can be cast to the key column's type (v_kind: 1 smallint, 2 integer, 3 bigint, 4 uuid, otherwise no check)
            $usable = "(r.key IS NULL OR CASE v_kind WHEN 1 THEN CASE WHEN r.key ~ '^-?[0-9]{1,30}\$' THEN r.key::numeric BETWEEN -32768 AND 32767 ELSE false END "
                . "WHEN 2 THEN CASE WHEN r.key ~ '^-?[0-9]{1,30}\$' THEN r.key::numeric BETWEEN -2147483648 AND 2147483647 ELSE false END "
                . "WHEN 3 THEN CASE WHEN r.key ~ '^-?[0-9]{1,30}\$' THEN r.key::numeric BETWEEN -9223372036854775808 AND 9223372036854775807 ELSE false END "
                . "WHEN 4 THEN r.key ~* '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\$' ELSE true END)";
            $affected = (string) preg_replace('/:id\b/', 'k.' . Ident::quote($watch->keyColumn), $watch->affectedIds, 1);
            $range = sprintf('tbl = %s AND op = \'T\' AND xid >= v_lo AND xid < v_top', Sql::string($tbl));
            $kind = $index->isMultiSource() ? $watch->source : null;
            $resync = sprintf("INSERT INTO %s (index_name, doc_id, queued_at) VALUES (%s, %s, clock_timestamp())\n                    ON CONFLICT (index_name, doc_id) DO UPDATE SET queued_at = clock_timestamp();", $queue, $name, $kind === null ? "'*'" : Sql::string(IndexSource::rebuildRequestKey($kind)));
            $ownTable = $index->sourceOf($watch)->table;
            if ($ownTable !== null && $watch->table === $ownTable) {
                $truncate = sprintf(
                    <<<'SQL'
                            IF NOT EXISTS (SELECT 1 FROM %1$s) THEN
                                DELETE FROM %2$s%7$s;
                                IF to_regclass(%3$s) IS NULL THEN
                                    DELETE FROM %4$s WHERE ctid IN (SELECT ctid FROM %4$s WHERE index_name = %5$s%8$s FOR UPDATE SKIP LOCKED);
                                END IF;
                            ELSE
                                %6$s
                            END IF;
                        SQL,
                    $tbl,
                    $sidecar,
                    Sql::string($changesTable),
                    $queue,
                    $name,
                    $resync,
                    $kind === null ? '' : ' WHERE kind = ' . Sql::string($kind),
                    $kind === null ? '' : ' AND starts_with(doc_id, ' . Sql::string($kind . ':') . ')',
                );
            } else {
                $truncate = '        ' . $resync;
            }
            $body[] = sprintf(
                <<<'SQL'
                        -- nothing logged past the cursor: no row lock, so an idle drain writes nothing and spends no transaction id
                        SELECT w.cur_xid INTO v_lo FROM %1$s AS w WHERE w.index_name = %2$s AND w.watch_no = %3$d
                           AND EXISTS (SELECT 1 FROM %4$s AS e WHERE e.tbl = %11$s AND e.xid >= w.cur_xid AND e.xid < v_hi) FOR UPDATE OF w SKIP LOCKED;
                        IF FOUND AND v_lo < v_hi THEN
                            v_bad := 0;
                            -- one drain moves a bounded stretch of the log (whole transactions, at least the oldest one), the next call the rest
                            v_top := v_hi;
                            SELECT min(c.xid) INTO v_first FROM %4$s AS c WHERE c.tbl = %11$s AND c.xid >= v_lo AND c.xid < v_hi;
                            SELECT c.xid INTO v_cap FROM %4$s AS c WHERE c.tbl = %11$s AND c.xid >= v_lo AND c.xid < v_hi ORDER BY c.xid OFFSET %15$d LIMIT 1;
                            IF FOUND THEN
                                v_top := CASE WHEN v_cap > v_first THEN v_cap ELSE v_first + 1 END;
                            END IF;
                            -- the key of a log row is text that any role with INSERT on the log can write. The keys that cannot be cast to the key's type are
                            -- found once, set-based (anchored regexes by type), skipped and counted (they can never succeed, so never retried). A key type
                            -- without such a check, or a surprise, falls back to retrying the batch key by key.
                            v_kind := NULL;
                            SELECT CASE a.atttypid WHEN 'int2'::regtype THEN 1 WHEN 'int4'::regtype THEN 2 WHEN 'int8'::regtype THEN 3 WHEN 'uuid'::regtype THEN 4 ELSE 0 END INTO v_kind
                              FROM pg_attribute AS a WHERE a.attrelid = to_regclass(%11$s) AND a.attname = %9$s AND NOT a.attisdropped;
                            SELECT count(*) INTO v_bad FROM %4$s AS r WHERE r.tbl = %11$s AND r.key_column = %9$s AND r.op <> 'T' AND r.xid >= v_lo AND r.xid < v_top AND %12$s AND NOT %13$s;
                            BEGIN
                                INSERT INTO %7$s (index_name, doc_id)
                                WITH g AS MATERIALIZED (
                                    SELECT DISTINCT r.key FROM %4$s AS r WHERE r.tbl = %11$s AND r.key_column = %9$s AND r.op <> 'T' AND r.xid >= v_lo AND r.xid < v_top AND %12$s AND %13$s
                                )
                                SELECT DISTINCT %2$s, %14$s
                                  FROM g AS r
                                  CROSS JOIN LATERAL jsonb_populate_record(NULL::%8$s, jsonb_build_object(%9$s, r.key)) AS k
                                  CROSS JOIN LATERAL (%10$s) AS a(doc_id)
                                 WHERE a.doc_id IS NOT NULL
                                ON CONFLICT (index_name, doc_id) DO NOTHING;
                                GET DIAGNOSTICS v_m = ROW_COUNT;
                            EXCEPTION WHEN data_exception THEN
                                v_m := 0;
                                FOR v_key, v_cnt IN SELECT r.key, count(*) FROM %4$s AS r WHERE r.tbl = %11$s AND r.key_column = %9$s AND r.op <> 'T' AND r.xid >= v_lo AND r.xid < v_top AND r.key IS NOT NULL AND %12$s AND %13$s GROUP BY r.key LOOP
                                    BEGIN
                                        INSERT INTO %7$s (index_name, doc_id)
                                        SELECT DISTINCT %2$s, %14$s
                                          FROM jsonb_populate_record(NULL::%8$s, jsonb_build_object(%9$s, v_key)) AS k
                                          CROSS JOIN LATERAL (%10$s) AS a(doc_id)
                                         WHERE a.doc_id IS NOT NULL
                                        ON CONFLICT (index_name, doc_id) DO NOTHING;
                                        GET DIAGNOSTICS v_m2 = ROW_COUNT;
                                        v_m := v_m + v_m2;
                                    EXCEPTION WHEN data_exception THEN
                                        v_bad := v_bad + v_cnt;
                                    END;
                                END LOOP;
                            END;
                            v_n := v_n + v_m;
                            IF EXISTS (SELECT 1 FROM %4$s WHERE %5$s) THEN
                    %6$s
                            END IF;
                            UPDATE %1$s SET cur_xid = v_top, bad_rows = bad_rows + v_bad, bad_at = CASE WHEN v_bad > 0 THEN now() ELSE bad_at END WHERE index_name = %2$s AND watch_no = %3$d;
                            v_done := true;
                        END IF;
                    SQL,
                $reg,
                $name,
                $no,
                $log,
                $range,
                $truncate,
                $queue,
                $tbl,
                Sql::string($watch->keyColumn),
                $affected,
                Sql::string($tbl),
                $relevant,
                $usable,
                $kind === null ? 'a.doc_id::text' : sprintf('%s || a.doc_id::text', Sql::string($kind . ':')),
                self::DRAIN_LOG_ROWS,
            );
        }
        $prune = [];
        foreach (array_keys($tables) as $tbl) {
            // what every index has read: the shared log keeps nothing else (an entry another worker holds is left for the next drain)
            $prune[] = sprintf(
                'DELETE FROM %1$s WHERE ctid IN (SELECT l.ctid FROM %1$s AS l WHERE l.tbl = %2$s AND l.xid < (SELECT min(w.cur_xid) FROM %3$s AS w WHERE w.tbl = %2$s) FOR UPDATE SKIP LOCKED);',
                $log,
                Sql::string($tbl),
                $reg,
            );
        }

        return sprintf(
            "CREATE OR REPLACE FUNCTION %1\$s() RETURNS integer\nLANGUAGE plpgsql SET search_path FROM CURRENT AS %2\$s\nDECLARE\n    v_hi bigint := pg_snapshot_xmin(pg_current_snapshot())::text::bigint;\n    v_lo bigint;\n    v_top bigint;\n    v_first bigint;\n    v_cap bigint;\n    v_n integer := 0;\n    v_m integer;\n    v_m2 integer;\n    v_bad integer := 0;\n    v_kind integer;\n    v_cnt bigint;\n    v_key text;\n    v_done boolean := false;\nBEGIN\n%5\$s\n%3\$s\n    IF v_done THEN\n        %4\$s\n    END IF;\n    RETURN v_n;\nEND\n%2\$s",
            $this->names->drainFunction($index),
            self::TAG,
            implode("\n", $body),
            implode("\n        ", $prune),
            // every position and every entry of the other cluster starts over (an entry an index had read is applied once more, which
            // changes nothing); only the ids matter, so nothing has to be rebuilt
            sprintf(
                "    IF EXISTS (SELECT 1 FROM %1\$s AS w WHERE w.index_name = %2\$s AND %3\$s) THEN\n        UPDATE %4\$s SET xid = 0 WHERE xid >= pg_snapshot_xmax(pg_current_snapshot())::text::bigint;\n        UPDATE %1\$s SET cur_xid = 0;\n    END IF;",
                $reg,
                $name,
                self::RESTORED,
                $log,
            ),
        );
    }

    private function installFunction(): string
    {
        $log = $this->names->watchLog();
        $reg = $this->names->watches();
        $sql = <<<'SQL'
            CREATE OR REPLACE FUNCTION @FN@(p_tbl text, p_fn text) RETURNS void
            LANGUAGE plpgsql SET search_path FROM CURRENT AS $fzi$
            DECLARE
                -- the name is derived from the table, never taken from the stored watches (a forged row must not point the cleanup at someone else's function)
                v_base text := 'fuzzphony_watch__' || left(trim(both '_' from regexp_replace(p_tbl, '[^A-Za-z0-9_]+', '_', 'g')), 32) || '_' || substr(md5(p_tbl), 1, 8);
                v_fn text := format('%I.%I', @SCHEMA@::text, v_base);
                v_own text := left(v_base, -8) || substr(md5(@SCHEMA@::text || '.' || p_tbl), 1, 8);
                v_trg text := v_base;
                v_rel regclass := to_regclass(p_tbl);
                v_rels text;
                v_n integer;
                v_keys text[];
                v_cols text[];
                v_any boolean;
                v_k text;
                v_ins text := '';
                v_del text := '';
                v_upd text := '';
                v_diff text;
                v_t1 text;
                v_t2 text;
                r record;
            BEGIN
                SELECT count(*), coalesce(array_agg(DISTINCT w.key_column), '{}'), coalesce(bool_or(w.columns IS NULL), false)
                  INTO v_n, v_keys, v_any FROM @REG@ AS w WHERE w.tbl = p_tbl;
                IF v_n = 0 THEN
                    FOR r IN SELECT n.nspname, c.relname, g.tgname FROM pg_trigger AS g JOIN pg_class AS c ON c.oid = g.tgrelid JOIN pg_namespace AS n ON n.oid = c.relnamespace
                              WHERE g.tgfoid = to_regprocedure(v_fn || '()') AND left(g.tgname, -5) IN (v_base, v_own) LOOP
                        EXECUTE format('DROP TRIGGER %I ON %I.%I', r.tgname, r.nspname, r.relname);
                    END LOOP;
                    EXECUTE 'DROP FUNCTION IF EXISTS ' || v_fn || '()';
                    DELETE FROM @LOG@ WHERE tbl = p_tbl;
                    RETURN;
                END IF;
                IF v_rel IS NULL THEN
                    RAISE EXCEPTION 'fuzzphony_watch_install: the watched table % does not exist', p_tbl;
                END IF;
                v_rels := v_rel::text;
                -- a table has each trigger name once: when the Fuzzphony of another schema (a second application) has these, ours are named after our schema
                IF EXISTS (SELECT 1 FROM pg_trigger AS g JOIN pg_proc AS f ON f.oid = g.tgfoid WHERE g.tgrelid = v_rel
                            AND (g.tgname = v_own || '__ins' OR left(g.tgname, -5) = v_base AND f.proname = v_base AND g.tgfoid IS DISTINCT FROM to_regprocedure(v_fn || '()'))) THEN
                    v_trg := v_own;
                END IF;
                SELECT coalesce(array_agg(DISTINCT x), '{}') INTO v_cols FROM @REG@ AS w, jsonb_array_elements_text(w.columns) AS x WHERE w.tbl = p_tbl AND w.columns IS NOT NULL;
                FOREACH v_k IN ARRAY v_keys LOOP
                    v_ins := v_ins || format('INSERT INTO @LOG@ (tbl, xid, op, key_column, key) SELECT %L, v_x, ''I'', %L, r.%I::text FROM fz_new AS r; ', p_tbl, v_k, v_k);
                    v_del := v_del || format('INSERT INTO @LOG@ (tbl, xid, op, key_column, key) SELECT %L, v_x, ''D'', %L, r.%I::text FROM fz_old AS r; ', p_tbl, v_k, v_k);
                    IF cardinality(v_cols) = 0 THEN
                        v_upd := v_upd || format('INSERT INTO @LOG@ (tbl, xid, op, key_column, key) SELECT %1$L, v_x, ''U'', %2$L, u.k FROM (SELECT r.%2$I::text AS k FROM fz_new AS r UNION SELECT r.%2$I::text FROM fz_old AS r) AS u; ', p_tbl, v_k);
                    ELSE
                        SELECT string_agg(format('CASE WHEN r.%1$I IS DISTINCT FROM o.%1$I THEN %1$L END', x), ', ') INTO v_diff FROM unnest(v_cols) AS x;
                        -- a big UPDATE runs as dynamic SQL: a plan cached for a 1-row firing (nested loop) would make a later bulk UPDATE in the same session crawl
                        v_t1 := 'INSERT INTO @LOG@ (tbl, xid, op, key_column, key, chg) SELECT %1$L, %5$s, ''U'', %2$L, r.%2$I::text, x.chg FROM fz_new AS r LEFT JOIN fz_old AS o ON o.%2$I = r.%2$I CROSS JOIN LATERAL (SELECT CASE WHEN o.%2$I IS NULL THEN ''["*"]''::jsonb ELSE to_jsonb(array_remove(ARRAY[%3$s]::text[], NULL)) END AS chg) AS x WHERE %4$s OR jsonb_array_length(x.chg) > 0';
                        v_t2 := 'INSERT INTO @LOG@ (tbl, xid, op, key_column, key, chg) SELECT %1$L, %5$s, ''U'', %2$L, r.%2$I::text, ''["*"]''::jsonb FROM fz_old AS r WHERE NOT EXISTS (SELECT 1 FROM fz_new AS n WHERE n.%2$I = r.%2$I)';
                        v_upd := v_upd || format(
                            'IF (SELECT count(*) FROM fz_new) <= 64 THEN %1$s; %2$s; ELSE EXECUTE %3$L USING v_x; EXECUTE %4$L USING v_x; END IF; ',
                            format(v_t1, p_tbl, v_k, v_diff, v_any::text, 'v_x'),
                            format(v_t2, p_tbl, v_k, v_diff, v_any::text, 'v_x'),
                            format(v_t1, p_tbl, v_k, v_diff, v_any::text, '$1'),
                            format(v_t2, p_tbl, v_k, v_diff, v_any::text, '$1'));
                    END IF;
                END LOOP;
                EXECUTE format($b$CREATE OR REPLACE FUNCTION %1$s() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fzb$
            DECLARE
                v_x bigint := pg_current_xact_id()::text::bigint;
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    INSERT INTO @LOG@ (tbl, xid, op, key_column) VALUES (%2$L, v_x, 'T', '');
                    RETURN NULL;
                END IF;
                IF TG_OP = 'INSERT' THEN %3$s END IF;
                IF TG_OP = 'DELETE' THEN %4$s END IF;
                IF TG_OP = 'UPDATE' THEN %5$s END IF;
                RETURN NULL;
            END
            $fzb$$b$, v_fn, p_tbl, v_ins, v_del, v_upd);
                -- only when missing or different: CREATE OR REPLACE TRIGGER locks the table even when nothing changes
                IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgrelid = v_rel AND tgname = v_trg || '__ins' AND tgfoid = to_regprocedure(v_fn || '()') AND tgtype = 4 AND tgenabled = 'O' AND tgqual IS NULL AND tgoldtable IS NULL AND tgnewtable = 'fz_new') THEN
                    EXECUTE format('CREATE OR REPLACE TRIGGER %I AFTER INSERT ON %s REFERENCING NEW TABLE AS fz_new FOR EACH STATEMENT EXECUTE FUNCTION %s()', v_trg || '__ins', v_rels, v_fn);
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgrelid = v_rel AND tgname = v_trg || '__upd' AND tgfoid = to_regprocedure(v_fn || '()') AND tgtype = 16 AND tgenabled = 'O' AND tgqual IS NULL AND tgoldtable = 'fz_old' AND tgnewtable = 'fz_new') THEN
                    EXECUTE format('CREATE OR REPLACE TRIGGER %I AFTER UPDATE ON %s REFERENCING OLD TABLE AS fz_old NEW TABLE AS fz_new FOR EACH STATEMENT EXECUTE FUNCTION %s()', v_trg || '__upd', v_rels, v_fn);
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgrelid = v_rel AND tgname = v_trg || '__del' AND tgfoid = to_regprocedure(v_fn || '()') AND tgtype = 8 AND tgenabled = 'O' AND tgqual IS NULL AND tgoldtable = 'fz_old' AND tgnewtable IS NULL) THEN
                    EXECUTE format('CREATE OR REPLACE TRIGGER %I AFTER DELETE ON %s REFERENCING OLD TABLE AS fz_old FOR EACH STATEMENT EXECUTE FUNCTION %s()', v_trg || '__del', v_rels, v_fn);
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgrelid = v_rel AND tgname = v_trg || '__trn' AND tgfoid = to_regprocedure(v_fn || '()') AND tgtype = 32 AND tgenabled = 'O' AND tgqual IS NULL AND tgoldtable IS NULL AND tgnewtable IS NULL) THEN
                    EXECUTE format('CREATE OR REPLACE TRIGGER %I AFTER TRUNCATE ON %s FOR EACH STATEMENT EXECUTE FUNCTION %s()', v_trg || '__trn', v_rels, v_fn);
                END IF;
                -- truncating one partition fires only that partition's triggers
                FOR r IN SELECT n.nspname, c.relname FROM pg_partition_tree(v_rel) AS t JOIN pg_class AS c ON c.oid = t.relid JOIN pg_namespace AS n ON n.oid = c.relnamespace WHERE t.level > 0
                          AND NOT EXISTS (SELECT 1 FROM pg_trigger AS g WHERE g.tgrelid = t.relid AND g.tgname = v_trg || '__trn' AND g.tgfoid = to_regprocedure(v_fn || '()') AND g.tgenabled = 'O') LOOP
                    EXECUTE format('CREATE OR REPLACE TRIGGER %I AFTER TRUNCATE ON %I.%I FOR EACH STATEMENT EXECUTE FUNCTION %s()', v_trg || '__trn', r.nspname, r.relname, v_fn);
                END LOOP;
                -- a detached partition keeps its TRUNCATE trigger
                FOR r IN SELECT n.nspname, c.relname, g.tgname FROM pg_trigger AS g JOIN pg_class AS c ON c.oid = g.tgrelid JOIN pg_namespace AS n ON n.oid = c.relnamespace
                          WHERE g.tgfoid = to_regprocedure(v_fn || '()') AND g.tgname = v_trg || '__trn' AND g.tgrelid IS DISTINCT FROM v_rel AND g.tgrelid NOT IN (SELECT t.relid FROM pg_partition_tree(v_rel) AS t) LOOP
                    EXECUTE format('DROP TRIGGER %I ON %I.%I', r.tgname, r.nspname, r.relname);
                END LOOP;
            END
            $fzi$
            SQL;

        return strtr($sql, [
            '@FN@' => $this->names->watchInstallFunction(),
            '@SCHEMA@' => Sql::string($this->names->schema),
            '@LOG@' => $log,
            '@REG@' => $reg,
        ]);
    }
}
