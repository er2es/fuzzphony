<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Schema;

use Fuzzphony\Core\Definition\Analyzer;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\SyncMode;
use Fuzzphony\Core\Definition\TriggerLevel;
use Fuzzphony\Engine\Postgres\Sql\Ident;

/**
 * @internal The least-privilege matrix (docs/roles.md): which privilege on which object each of the three database roles needs
 * for the indexes given. fuzzphony:schema --dump-grants prints it as GRANT statements and fuzzphony:doctor asks the catalog
 * whether the roles hold it. Every row comes from what the code does with the object (a test runs each role's operations with
 * exactly these grants and nothing more); every Fuzzphony function is SECURITY INVOKER, so a role needs the rights on the
 * objects a function touches, never on the function's owner's behalf.
 */
final readonly class Grants
{
    public function __construct(
        private Names $names,
        private bool $searchLog,
        /** Record linkage is configured: its weights table is read by lookups and owned by the admin role. */
        private bool $linkage = false,
        /** @var iterable<string> the linkage profiles with dedupe: their clusters and review queue (read by the application), decisions (written by the worker) */
        private iterable $dedupe = [],
        /** @var iterable<string> the profiles with dedupe.incremental: the ledger, the state and the membership log tables */
        private iterable $incremental = [],
        /** @var iterable<string> the profiles with dedupe.golden: the manual overrides table */
        private iterable $golden = [],
    ) {}

    /**
     * @param list<IndexDefinition> $indexes
     *
     * @return list<Grant>
     */
    public function for(GrantRole $role, array $indexes, string $database = ''): array
    {
        $n = $this->names;
        $grants = $database !== '' ? [new Grant(Grant::DATABASE, Ident::quote($database), ['CONNECT'], 'connecting')] : [];
        $grants[] = new Grant(Grant::SCHEMA, $n->quotedSchema(), ['USAGE'], 'Fuzzphony\'s own tables and functions');
        if ($n->extensionSchema !== $n->schema) {
            $grants[] = new Grant(Grant::SCHEMA, $n->extension(), ['USAGE'], 'the operators and functions of pg_trgm and unaccent');
        }

        $grants = [...$grants, ...match ($role) {
            GrantRole::Search => $this->search($indexes),
            GrantRole::Worker => $this->worker($indexes),
            GrantRole::Admin => $this->admin($indexes, $database),
        }];
        if ($this->linkage && $role === GrantRole::Search) {
            $grants[] = new Grant(Grant::TABLE, $this->names->linkageWeights(), ['SELECT'], 'record-linkage lookups read the active trained weights');
        }
        foreach ($this->linkage ? $this->dedupe : [] as $profile) {
            array_push($grants, ...$this->dedupeGrants($role, $profile));
        }
        foreach ($this->linkage ? $this->incremental : [] as $profile) {
            array_push($grants, ...$this->incrementalGrants($role, $profile));
        }

        foreach ($this->linkage ? $this->golden : [] as $key => $value) { // profile => index name (a plain list of profiles: no source grant)
            array_push($grants, ...$this->goldenGrants($role, is_string($key) ? $key : $value, is_string($key) ? $this->indexNamed($indexes, $value) : null));
        }

        return $grants;
    }

    /**
     * The Fuzzphony tables the admin role must own (or be a member of the owner of): ALTER, DROP, the swap of a reindex and
     * the triggers need ownership, which no GRANT can give.
     *
     * @param list<IndexDefinition> $indexes
     *
     * @return list<string> quoted and qualified table names
     */
    public function owned(array $indexes): array
    {
        $tables = [$this->names->queue(), $this->names->meta(), $this->names->watchLog(), $this->names->watches()];
        foreach ($indexes as $index) {
            $tables[] = $this->names->sidecar($index);
            if ($index->hasFuzzy()) {
                $tables[] = $this->names->vocabulary($index);
            }
            if ($index->manyFields() !== []) {
                $tables[] = $this->names->values($index);
            }
        }
        if ($this->searchLog) {
            $tables[] = $this->names->searchLog();
        }
        if ($this->linkage) {
            $tables[] = $this->names->linkageWeights(); // fuzzphony:linkage:train writes and activates versions
            foreach ($this->dedupe as $profile) { // fuzzphony:linkage:dedupe swaps them
                $tables[] = $this->names->linkageMeta();
                foreach (['runs', 'pairs', 'clusters', 'clusters_next', 'cluster_ids', 'review', 'review_next', 'decisions', 'decision_log', 'erased'] as $object) {
                    $tables[] = $this->names->linkageDedupe($profile, $object);
                }
            }
            foreach ($this->incremental as $profile) { // the worker's incremental job writes them as the admin
                foreach (['rows', 'rows_next', 'state', 'membership_log'] as $object) {
                    $tables[] = $this->names->linkageDedupe($profile, $object);
                }
            }
        }

        foreach ($this->linkage ? $this->golden : [] as $profile) { // the overrides are written by the worker, owned by the admin
            $tables[] = $this->names->linkageDedupe($profile, 'golden_override');
        }

        return array_values(array_unique($tables));
    }

    /**
     * The dedupe tables of one profile: the application reads the clusters and the review queue only (Linker::clusterOf(), reviewQueue());
     * the worker writes the decisions (decide(), undo()): the decision and its audit row, the open pair taken out of the queue, reading
     * what the reviewer saw and the fingerprint salt; forget() and `forget --undo` (the block list, the key's rows, the re-clustered members).
     * An audit row is inserted complete (number, time and hash computed before the insert): the worker never updates one, except the key
     * columns of a row an erasure redacts. The admin owns every table (the batch run).
     *
     * @return list<Grant>
     */
    private function dedupeGrants(GrantRole $role, string $profile): array
    {
        $t = fn(string $object): string => $this->names->linkageDedupe($profile, $object);
        $why = static fn(string $what): string => sprintf('linkage "%s": %s', $profile, $what);

        return match ($role) {
            GrantRole::Search => [
                new Grant(Grant::TABLE, $t('clusters'), ['SELECT'], $why('clusterOf() reads the clusters')),
                new Grant(Grant::TABLE, $t('review'), ['SELECT'], $why('reviewQueue() reads the open pairs')),
            ],
            GrantRole::Worker => [
                new Grant(Grant::TABLE, $this->names->linkageMeta(), ['SELECT'], $why('decide() fingerprints both rows with the salt of the install')),
                new Grant(Grant::TABLE, $this->names->linkageWeights(), ['SELECT'], $why('the explanation of a pair')),
                new Grant(Grant::TABLE, $t('decisions'), ['SELECT', 'INSERT', 'UPDATE', 'DELETE'], $why('decide() and undo()')),
                new Grant(Grant::TABLE, $t('decision_log'), ['SELECT', 'INSERT'], $why('the decision audit log')),
                new Grant(Grant::TABLE, $t('audit_seq'), ['UPDATE'], $why('the number of an audit row, taken before the insert (nextval)')),
                new Grant(Grant::TABLE, $t('decision_log'), ['UPDATE'], $why('forget() redacts the keys of an audit row, nothing else'), false, ['a', 'b', 'nonce', 'decision_id']),
                new Grant(Grant::TABLE, $t('review'), ['SELECT', 'DELETE'], $why('a decided or forgotten pair leaves the review queue')),
                new Grant(Grant::TABLE, $t('pairs'), ['SELECT', 'DELETE'], $why('what the reviewer saw (a pair outside the queue); forget() deletes the pairs of a key')),
                new Grant(Grant::TABLE, $t('runs'), ['SELECT'], $why('the last completed run')),
                new Grant(Grant::TABLE, $t('clusters'), ['SELECT', 'DELETE'], $why('forget() takes a key out of its cluster')),
                new Grant(Grant::TABLE, $t('clusters'), ['UPDATE'], $why('forget() re-clusters the rest: the cluster id and the guard flag only'), false, ['cluster_id', 'guard_cut']),
                new Grant(Grant::TABLE, $t('cluster_ids'), ['SELECT', 'INSERT'], $why('forget(): the ids of a split cluster')),
                new Grant(Grant::TABLE, $t('cluster_ids'), ['UPDATE'], $why('forget(): a dissolved cluster id is marked gone'), false, ['status', 'successor', 'changed_at']),
                new Grant(Grant::TABLE, $t('cluster_seq'), ['UPDATE'], $why('forget(): a new id for a split part (nextval)')),
                new Grant(Grant::TABLE, $t('erased'), ['SELECT', 'INSERT'], $why('forget() lists a key on the block list (taking one off is the admin\'s: fuzzphony:linkage:forget --undo)')),
            ],
            GrantRole::Admin => [],
        };
    }

    /**
     * The manual overrides of `dedupe.golden`: the application reads them (golden() decides the fields with them), the worker's overrideGolden()
     * writes them and forget() takes a key's overrides out. The admin owns the table.
     *
     * @return list<Grant>
     */
    private function goldenGrants(GrantRole $role, string $profile, ?IndexDefinition $index = null): array
    {
        $table = $this->names->linkageDedupe($profile, 'golden_override');
        $why = static fn(string $what): string => sprintf('linkage "%s" golden record: %s', $profile, $what);

        return match ($role) {
            GrantRole::Search => [
                new Grant(Grant::TABLE, $table, ['SELECT'], $why('golden() reads the manual overrides')),
                ...($index === null ? [] : $this->goldenSourceGrants($index, $why)),
            ],
            GrantRole::Worker => [new Grant(Grant::TABLE, $table, ['SELECT', 'INSERT', 'DELETE'], $why('overrideGolden() replaces an override; forget() takes the overrides of a key out'))],
            GrantRole::Admin => [],
        };
    }

    /**
     * golden() reads the member values with the index's document query (the source tables and the child tables of many fields) as the search role.
     *
     * @return list<Grant>
     */
    private function goldenSourceGrants(IndexDefinition $index, \Closure $why): array
    {
        /** @var \Closure(string): string $why */
        $tables = $this->sourceTables($index);
        foreach ($index->manyFields() as $field) {
            $tables[] = Ident::quote($field->many->from ?? '');
        }

        return array_map(static fn(string $table): Grant => new Grant(Grant::TABLE, $table, ['SELECT'], $why(sprintf('golden() reads the field values of "%s" from its source', $index->name)), true), array_values(array_unique($tables)));
    }

    /** @param list<IndexDefinition> $indexes */
    private function indexNamed(array $indexes, string $name): ?IndexDefinition
    {
        return array_find($indexes, static fn(IndexDefinition $i): bool => $i->name === $name);
    }

    /**
     * The tables of `dedupe.incremental`: the worker's decide() marks both rows of a decision to be processed again (the ledger's fingerprint) and
     * forget() takes a key out of the ledger and the membership log; the application reads the log (why a row is in its cluster). The admin owns them.
     *
     * @return list<Grant>
     */
    private function incrementalGrants(GrantRole $role, string $profile): array
    {
        $t = fn(string $object): string => $this->names->linkageDedupe($profile, $object);
        $why = static fn(string $what): string => sprintf('linkage "%s" incremental: %s', $profile, $what);

        return match ($role) {
            GrantRole::Search => [new Grant(Grant::TABLE, $t('membership_log'), ['SELECT'], $why('whyClustered() reads the membership log'))],
            GrantRole::Worker => [
                new Grant(Grant::TABLE, $t('rows'), ['SELECT', 'INSERT', 'DELETE'], $why('forget() takes a key out of the ledger; decide() and forget --undo mark rows to be processed again')),
                new Grant(Grant::TABLE, $t('rows'), ['UPDATE'], $why('decide() marks the two rows to be processed again'), false, ['fp']),
                new Grant(Grant::TABLE, $t('membership_log'), ['SELECT', 'DELETE'], $why('forget() takes a key out of the membership log')),
            ],
            GrantRole::Admin => [],
        };
    }
    /**
     * SEARCH: reads the sidecar tables and the vocabulary; its writes to the source tables fire the shared trigger, which runs
     * as the writer and appends to the watch log; the search log is written by the search itself.
     *
     * @param list<IndexDefinition> $indexes
     *
     * @return list<Grant>
     */
    private function search(array $indexes): array
    {
        $grants = [new Grant(Grant::FUNCTION, $this->names->normFunction() . '(text)', ['EXECUTE'], 'the query normaliser')];
        if (array_any($indexes, static fn(IndexDefinition $i): bool => $i->hasCjk())) {
            $grants[] = new Grant(Grant::FUNCTION, $this->names->normFunction(true) . '(text)', ['EXECUTE'], 'the query normaliser of an index with a cjk field');
            $grants[] = new Grant(Grant::FUNCTION, $this->names->cjkFoldFunction() . '(text)', ['EXECUTE'], 'the CJK fold the normaliser calls');
            $grants[] = new Grant(Grant::FUNCTION, $this->names->cjkJamoFunction() . '(text)', ['EXECUTE'], 'the Hangul jamo the normaliser calls');
        }
        foreach ($indexes as $index) {
            $grants[] = new Grant(Grant::TABLE, $this->names->sidecar($index), ['SELECT'], sprintf('search "%s"', $index->name));
            if ($index->hasFuzzy()) {
                $grants[] = new Grant(Grant::TABLE, $this->names->vocabulary($index), ['SELECT'], sprintf('"did you mean" of "%s"', $index->name));
            }
            if ($index->hasReturnable() && $index->sync !== SyncMode::Trigger) { // sync: trigger grants the same tables below
                // SearchBuilder::with() reads the returnable columns from the source query, as the search role
                foreach ($this->sourceTables($index) as $table) {
                    $grants[] = new Grant(Grant::TABLE, $table, ['SELECT'], sprintf('with() of "%s" reads its returnable columns from the source', $index->name), true);
                }
            }
            if ($index->hasReturnable()) {
                // the values of a returnable many field are read from its child table
                foreach (array_unique(array_map(static fn(\Fuzzphony\Core\Definition\FieldDefinition $f): string => Ident::quote($f->many->from ?? ''), $index->returnableManyFields())) as $table) {
                    $grants[] = new Grant(Grant::TABLE, $table, ['SELECT'], sprintf('with() of "%s" reads the values of its returnable several-valued fields', $index->name), true);
                }
            }
            if ($index->manyFields() !== []) {
                $grants[] = new Grant(Grant::TABLE, $this->names->values($index), ['SELECT'], sprintf('the matched value and the highlight of the several-valued fields of "%s"', $index->name));
            }
        }
        if (array_any($indexes, SharedWatch::applies(...))) {
            $grants[] = new Grant(Grant::TABLE, $this->names->watchLog(), ['INSERT'], 'the shared trigger of a watched table appends here as the role that writes the table');
        }
        foreach ($indexes as $index) {
            if ($index->sync === SyncMode::Queue && $index->triggerLevel === TriggerLevel::Row) {
                $grants[] = new Grant(Grant::TABLE, $this->names->queue(), ['INSERT', 'UPDATE'], sprintf('the row-level triggers of "%s" queue a changed row as the role that writes the table', $index->name));
                $grants[] = $this->queueConflictColumns($index);
            } elseif ($index->sync === SyncMode::Queue && !SharedWatch::applies($index)) {
                $grants[] = new Grant(Grant::TABLE, $this->names->queue(), ['INSERT', 'UPDATE'], sprintf('the statement-level triggers of "%s" (a composite key) queue the changed rows as the role that writes the table', $index->name));
                $grants[] = $this->queueConflictColumns($index);
            }
            if ($index->sync === SyncMode::Trigger) {
                // the refresh runs inside the writing statement, as the writing role: it needs what the worker needs for this index
                $grants[] = new Grant(Grant::TABLE, $this->names->sidecar($index), ['INSERT', 'UPDATE', 'DELETE'], sprintf('sync: trigger refreshes "%s" inside the writing statement', $index->name));
                if ($index->manyFields() !== []) {
                    $grants[] = new Grant(Grant::TABLE, $this->names->values($index), ['INSERT', 'DELETE'], sprintf('sync: trigger rewrites the values rows of "%s" inside the writing statement', $index->name));
                }
                $grants[] = new Grant(Grant::FUNCTION, sprintf('%s(%s[])', $this->names->refreshFunction($index), Types::id($index->idType)), ['EXECUTE'], sprintf('sync: trigger refreshes "%s"', $index->name));
                foreach ($this->sourceTables($index) as $table) {
                    $grants[] = new Grant(Grant::TABLE, $table, ['SELECT'], sprintf('the refresh of "%s" reads its source', $index->name), true);
                }
            }
        }
        if ($this->searchLog) {
            $grants[] = new Grant(Grant::TABLE, $this->names->searchLog(), ['INSERT'], 'the search log');
        }

        return $grants;
    }

    /**
     * The queue triggers write `INSERT ... ON CONFLICT (index_name, doc_id)`: the conflict target needs SELECT on those two columns
     * (a column privilege: the writer still cannot read queued_at, nor DELETE).
     */
    private function queueConflictColumns(IndexDefinition $index): Grant
    {
        return new Grant(Grant::TABLE, $this->names->queue(), ['SELECT'], sprintf('the queue triggers of "%s" skip an already queued document (ON CONFLICT (index_name, doc_id))', $index->name), columns: ['index_name', 'doc_id']);
    }

    /**
     * WORKER: drains the watch log into the queue (reading the source tables with the watch queries), refreshes the sidecar
     * tables from the queue and records a failed rebuild; no DDL (a full rebuild then runs in place).
     *
     * @param list<IndexDefinition> $indexes
     *
     * @return list<Grant>
     */
    private function worker(array $indexes): array
    {
        $n = $this->names;
        $grants = [
            new Grant(Grant::FUNCTION, $n->normFunction() . '(text)', ['EXECUTE'], 'the normaliser the refresh uses'),
            ...(array_any($indexes, static fn(IndexDefinition $i): bool => $i->hasCjk()) ? [
                new Grant(Grant::FUNCTION, $n->normFunction(true) . '(text)', ['EXECUTE'], 'the normaliser the refresh uses for an index with a cjk field'),
                new Grant(Grant::FUNCTION, $n->cjkFoldFunction() . '(text)', ['EXECUTE'], 'the CJK fold'),
                new Grant(Grant::FUNCTION, $n->cjkJamoFunction() . '(text)', ['EXECUTE'], 'the Hangul jamo of the CJK normaliser'),
                new Grant(Grant::FUNCTION, $n->cjkTokensFunction() . '(text)', ['EXECUTE'], 'the CJK tokens of a cjk field the refresh stores'),
                ...(array_any($indexes, static fn(IndexDefinition $i): bool => $i->analyzer() === Analyzer::CjkZh) ? [
                    new Grant(Grant::FUNCTION, $n->cjkFoldFunction(true) . '(text)', ['EXECUTE'], 'the CJK fold of a cjk_zh field'),
                    new Grant(Grant::FUNCTION, $n->cjkTokensFunction(true) . '(text)', ['EXECUTE'], 'the CJK tokens of a cjk_zh field the refresh stores'),
                ] : []),
            ] : []),
            new Grant(Grant::TABLE, $n->queue(), ['SELECT', 'INSERT', 'UPDATE', 'DELETE'], 'the queue: drained into, taken from, failures recorded'),
            new Grant(Grant::TABLE, $n->watchLog(), ['SELECT', 'UPDATE', 'DELETE'], 'the shared change log: read, then trimmed (DELETE ... FOR UPDATE needs UPDATE too)'),
            new Grant(Grant::TABLE, $n->watches(), ['SELECT'], 'who watches which table'),
            // a column privilege only: the admin trusts the stored table names, so the worker must not be able to rewrite them (FOR UPDATE needs UPDATE on one column)
            new Grant(Grant::TABLE, $n->watches(), ['UPDATE'], 'each index\'s position in the log (cur_xid) and the count of log rows it skipped; nothing else', false, ['cur_xid', 'bad_rows', 'bad_at']),
            new Grant(Grant::TABLE, $n->meta(), ['SELECT', 'UPDATE'], 'the record of a failed full rebuild'),
        ];
        foreach ($indexes as $index) {
            $grants[] = new Grant(Grant::TABLE, $n->sidecar($index), ['SELECT', 'INSERT', 'UPDATE', 'DELETE'], sprintf('refresh "%s"', $index->name));
            if ($index->hasFuzzy()) {
                $grants[] = new Grant(Grant::TABLE, $n->vocabulary($index), ['SELECT', 'INSERT', 'UPDATE', 'DELETE'], sprintf('the vocabulary of "%s"', $index->name));
            }
            if ($index->manyFields() !== []) {
                $grants[] = new Grant(Grant::TABLE, $n->values($index), ['SELECT', 'INSERT', 'DELETE'], sprintf('the values rows (one per value of the several-valued fields) of "%s"', $index->name));
            }
            $grants[] = new Grant(Grant::FUNCTION, sprintf('%s(%s[])', $n->refreshFunction($index), Types::id($index->idType)), ['EXECUTE'], sprintf('refresh "%s"', $index->name));
            $grants[] = new Grant(Grant::FUNCTION, $n->drainFunction($index) . '()', ['EXECUTE'], sprintf('drain the watch log into the queue of "%s"', $index->name));
            foreach ($this->sourceTables($index) as $table) {
                $grants[] = new Grant(Grant::TABLE, $table, ['SELECT'], sprintf('the source of "%s" (documents and watch queries)', $index->name), true);
            }
        }

        return $grants;
    }

    /**
     * ADMIN: creates and alters everything (CREATE on the schema; ownership of the objects, see owned()), creates the triggers on
     * the watched tables (TRIGGER) and reads the source tables to reindex.
     *
     * @param list<IndexDefinition> $indexes
     *
     * @return list<Grant>
     */
    private function admin(array $indexes, string $database): array
    {
        $grants = [];
        if ($database !== '' && $this->names->schema !== 'public') {
            // CREATE SCHEMA IF NOT EXISTS checks CREATE on the database before it looks whether the schema is there
            $grants[] = new Grant(Grant::DATABASE, Ident::quote($database), ['CREATE'], 'fuzzphony:schema --apply runs CREATE SCHEMA IF NOT EXISTS, which PostgreSQL checks against the database even when the schema exists');
        }
        $grants[] = new Grant(Grant::SCHEMA, $this->names->quotedSchema(), ['CREATE'], 'creating, swapping and dropping the index tables, functions and text search configurations');
        foreach ($indexes as $index) {
            foreach ($this->sourceTables($index) as $table) {
                $grants[] = new Grant(Grant::TABLE, $table, ['SELECT', 'TRIGGER'], sprintf('reindex "%s", and the triggers of its sync', $index->name), true);
            }
        }

        return $grants;
    }

    /** @return list<string> */
    private function sourceTables(IndexDefinition $index): array
    {
        $tables = $index->source->table !== null ? [$index->source->table] : [];
        foreach ($index->sources as $source) {
            // a multi-source index: every source's own table (its watched tables come with effectiveWatches() below)
            if ($source->source->table !== null) {
                $tables[] = $source->source->table;
            }
        }
        foreach ($index->effectiveWatches() as $watch) {
            $tables[] = $watch->table;
        }

        return array_values(array_unique(array_map(Ident::quote(...), $tables)));
    }
}
