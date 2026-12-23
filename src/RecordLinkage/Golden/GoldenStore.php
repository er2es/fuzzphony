<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Golden;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\Types;
use Fuzzphony\Engine\Postgres\Sql\DocumentSql;
use Fuzzphony\Engine\Postgres\Sql\Sql;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Definition\Golden;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Review\AuditChain;
use Fuzzphony\RecordLinkage\Review\DecisionStore;
use Fuzzphony\RecordLinkage\Store\LinkageTables;

/**
 * @internal (experimental) The golden record of one profile and tenant (spec 6, G3): computed at read time from the cluster's members' own values
 * (the index's document SQL, original values, current), field by field by Survivorship. Nothing is stored but the manual overrides
 * (`__golden_override`: a member wins a field; no typed value). The gate has run before: the visible index fields arrive as `$allowed` (null = all);
 * a hidden field is never read from the source and never decided, only counted. The members come from the tenant's own cluster rows, and their
 * values only from rows that are the tenant's now, so a golden record never crosses tenants.
 */
final readonly class GoldenStore
{
    public function __construct(
        private Connection $read,
        private Connection $write,
        private Names $names,
        private ProfileDefinition $profile,
        private Golden $golden,
        private IndexDefinition $index,
        private bool|int|float|string|null $tenant,
        private string $tenantKey,
        private string $auditChainTable,
        private bool $auditChain,
    ) {}

    /**
     * The golden record of the cluster the row is in; null when it is in none.
     *
     * @param list<string>|null $fields  the fields asked for (null = every index field)
     * @param list<string>|null $allowed the index fields the viewer may see (null = every one)
     *
     * @throws InvalidQuery a field the index does not have (for a viewer who sees every field; a restricted one gets it counted as hidden)
     */
    public function of(mixed $key, ?array $fields, ?array $allowed): ?GoldenRecord
    {
        $tables = $this->tables();

        return $this->build($this->read->fetchAll(
            sprintf('SELECT c.cluster_id, CAST(m.id AS text) AS id FROM %1$s c JOIN %1$s m ON m.tenant = c.tenant AND m.cluster_id = c.cluster_id WHERE c.tenant = :t AND c.id = %2$s ORDER BY m.id', $tables->t('clusters'), $tables->keyExpr('k')),
            ['t' => $this->tenantKey, 'k' => DecisionStore::key($this->index, $key)],
        ), $fields, $allowed)[0] ?? null;
    }

    /**
     * The golden record of a cluster by its id (the id of the last completed run); null when the tenant has no such cluster.
     *
     * @param list<string>|null $fields
     * @param list<string>|null $allowed
     *
     * @throws InvalidQuery a field the index does not have (for a viewer who sees every field)
     */
    public function byCluster(int $clusterId, ?array $fields, ?array $allowed): ?GoldenRecord
    {
        $tables = $this->tables();

        return $this->build($this->read->fetchAll(
            sprintf('SELECT cluster_id, CAST(id AS text) AS id FROM %s WHERE tenant = :t AND cluster_id = :c ORDER BY id', $tables->t('clusters')),
            ['t' => $this->tenantKey, 'c' => $clusterId],
        ), $fields, $allowed)[0] ?? null;
    }

    /**
     * The golden records of the tenant's next clusters after `$after`, in cluster id order: the keyset page an export walks (three statements a page).
     *
     * @param list<string>|null $fields
     * @param list<string>|null $allowed
     *
     * @return list<GoldenRecord> empty = no more clusters
     *
     * @throws InvalidQuery a field the index does not have (for a viewer who sees every field)
     */
    public function page(int $after, int $limit, ?array $fields, ?array $allowed): array
    {
        $tables = $this->tables();

        return $this->build($this->read->fetchAll(
            sprintf('SELECT cluster_id, CAST(id AS text) AS id FROM %1$s WHERE tenant = :t AND cluster_id IN (SELECT DISTINCT cluster_id FROM %1$s WHERE tenant = :u AND cluster_id > :a ORDER BY cluster_id LIMIT :n) ORDER BY cluster_id, id', $tables->t('clusters')),
            ['t' => $this->tenantKey, 'u' => $this->tenantKey, 'a' => $after, 'n' => max(1, $limit)],
        ), $fields, $allowed);
    }

    /**
     * @param list<array<string, mixed>> $rows    the members (cluster_id, id) of whole clusters, the members of a cluster in key order
     * @param list<string>|null          $fields
     * @param list<string>|null          $allowed
     *
     * @return list<GoldenRecord> one per cluster, in the order of the rows
     */
    private function build(array $rows, ?array $fields, ?array $allowed): array
    {
        $tables = $this->tables();
        $all = array_map(static fn($f): string => $f->name, $this->index->fields);
        $want = $fields ?? $all;
        foreach ($want as $name) {
            if ($allowed === null && !in_array($name, $all, true)) { // a restricted viewer: an unknown name is counted like a hidden one, so the two cannot be told apart
                throw new InvalidQuery(sprintf('Index "%s" has no field "%s" for a golden record.', $this->index->name, $name));
            }
        }
        // a field whose `most_recent` filter reads a field the viewer may not see is left out like a hidden one (its winner would depend on hidden data)
        $see = fn(string $f): bool => $allowed === null || (in_array($f, $allowed, true) && in_array($this->golden->recentFilter($f)['field'] ?? $f, $allowed, true));
        $visible = array_values(array_filter($want, $see));
        if ($rows === []) {
            return [];
        }
        $clusters = [];
        foreach ($rows as $r) {
            $clusters[Coerce::int($r['cluster_id'])][] = Coerce::str($r['id']);
        }
        $members = array_merge(...$clusters);
        $gates = array_values(array_unique(array_map(fn(string $f): string => $this->golden->recentFilter($f)['field'] ?? '', $visible)));
        $values = $this->values($members, $visible, array_values(array_filter($gates, static fn(string $g): bool => $g !== '')));
        $overrides = $this->overrides($members);
        $kinds = $this->index->isMultiSource() ? array_map(static fn($s): string => $s->name, $this->index->activeSources()) : [];
        $records = [];
        foreach ($clusters as $cluster => $members) {
            $wins = [];
            foreach ($overrides as [$field, $member]) {
                if (in_array($member, $members, true)) {
                    $wins[$field] = $member;
                }
            }
            $golden = [];
            foreach ($visible as $field) {
                $filter = $this->golden->recentFilter($field);
                $candidates = [];
                foreach ($members as $m) {
                    $v = $values[$m] ?? null;
                    $candidates[] = ['key' => $tables->typed($m), 'value' => $v['fields'][$field] ?? null, 'kind' => $v['kind'] ?? null, 'recency' => $v['recency'] ?? null, 'at' => $v['at'] ?? null, 'gate' => $filter === null ? null : ($v['fields'][$filter['field']] ?? null)];
                }
                $golden[$field] = Survivorship::decide($candidates, $this->golden->chain($field), $kinds, $wins[$field] ?? null, $filter['in'] ?? null);
            }
            $records[] = new GoldenRecord($cluster, count($members), $golden, count($want) - count($visible));
        }

        return $records;
    }

    /**
     * Clears the manual override of a field of the row's cluster (whichever member holds it): the chain decides the field again. Audited like setting one
     * (`golden_clear`, naming the member whose override went). False when the field had none.
     *
     * @param list<string>|null $allowed the index fields the viewer may see (null = every one)
     *
     * @throws InvalidQuery a field that is not an index field or that the viewer may not see, a row in no cluster
     */
    public function clearOverride(mixed $key, string $field, ?array $allowed, string $actor, string $via): bool
    {
        if (!array_any($this->index->fields, static fn($f): bool => $f->name === $field) || ($allowed !== null && !in_array($field, $allowed, true))) {
            throw new InvalidQuery(sprintf('Index "%s" has no field "%s" for a golden override.', $this->index->name, $field));
        }
        $canonical = DecisionStore::key($this->index, $key);
        $tables = $this->tables();

        return $this->write->transactional(function (Connection $c) use ($canonical, $field, $actor, $via, $tables): bool {
            $c->fetchValue('SELECT pg_advisory_xact_lock(hashtextextended(:k, 0))', ['k' => DedupeRun::mutationLock($this->names, $this->profile->name, $this->tenantKey)]);
            $removed = $this->dropOverrides($c, $tables, $this->clusterIdOf($c, $tables, $canonical, 'clear'), $field);
            foreach ($removed as $member) {
                AuditChain::append($c, $this->auditChainTable, $this->auditChain, $this->tenantKey, 'golden_clear', $member, null, $tables->keyType(), null, null, null, $actor, $via, false);
            }

            return $removed !== [];
        });
    }

    /**
     * Makes the member win a field of its cluster (replacing another member's override of that field). Idempotent: false when it already does (its own override exists and wins).
     * An override follows its member (a merge or split moves it with the member); one whose member left every cluster is ignored.
     *
     * @param list<string>|null $allowed the index fields the viewer may see (null = every one)
     *
     * @throws InvalidQuery a field that is not an index field or that the viewer may not see, a row in no cluster
     */
    public function override(mixed $key, string $field, ?array $allowed, string $actor, string $via): bool
    {
        if (!array_any($this->index->fields, static fn($f): bool => $f->name === $field)) {
            throw new InvalidQuery(sprintf('Index "%s" has no field "%s" for a golden override.', $this->index->name, $field));
        }
        if ($allowed !== null && !in_array($field, $allowed, true)) {
            throw new InvalidQuery(sprintf('Index "%s" has no field "%s" for a golden override.', $this->index->name, $field)); // the message of an unknown field: a hidden one is not confirmed
        }
        $canonical = DecisionStore::key($this->index, $key);
        $tables = $this->tables();

        return $this->write->transactional(function (Connection $c) use ($canonical, $field, $actor, $via, $tables): bool {
            $c->fetchValue('SELECT pg_advisory_xact_lock(hashtextextended(:k, 0))', ['k' => DedupeRun::mutationLock($this->names, $this->profile->name, $this->tenantKey)]);
            $cluster = $this->clusterIdOf($c, $tables, $canonical, 'override');
            $same = '(SELECT id FROM ' . $tables->t('clusters') . ' WHERE tenant = :t2 AND cluster_id = :c)';
            $current = $c->fetchValue(sprintf('SELECT CAST(member AS text) FROM %s WHERE tenant = :t AND field = :f AND member IN %s ORDER BY at, member LIMIT 1', $tables->t('golden_override'), $same), ['t' => $this->tenantKey, 'f' => $field, 't2' => $this->tenantKey, 'c' => Coerce::int($cluster)]);
            if ($current === $canonical) {
                return false;
            }
            $this->dropOverrides($c, $tables, $cluster, $field);
            $c->execute(sprintf('INSERT INTO %s (tenant, member, field, actor) VALUES (:t, %s, :f, :a)', $tables->t('golden_override'), $tables->keyExpr('k')), ['t' => $this->tenantKey, 'k' => $canonical, 'f' => $field, 'a' => $actor]);
            AuditChain::append($c, $this->auditChainTable, $this->auditChain, $this->tenantKey, 'golden', $canonical, null, $tables->keyType(), null, null, null, $actor, $via, false);

            return true;
        });
    }

    /** @throws InvalidQuery the row is in no cluster of the last completed run */
    private function clusterIdOf(Connection $c, LinkageTables $tables, string $canonical, string $what): int
    {
        $cluster = $c->fetchValue(sprintf('SELECT cluster_id FROM %s WHERE tenant = :t AND id = %s', $tables->t('clusters'), $tables->keyExpr('k')), ['t' => $this->tenantKey, 'k' => $canonical]);
        if ($cluster === null || $cluster === false) {
            throw new InvalidQuery(sprintf('That row is in no cluster of the last completed run: nothing to %s.', $what));
        }

        return Coerce::int($cluster);
    }

    /**
     * Deletes the overrides of a field held by members of a cluster.
     *
     * @return list<string> the members whose override went
     */
    private function dropOverrides(Connection $c, LinkageTables $tables, int $cluster, string $field): array
    {
        $same = '(SELECT id FROM ' . $tables->t('clusters') . ' WHERE tenant = :t2 AND cluster_id = :c)';

        return array_map(static fn(array $r): string => Coerce::str($r['member']), $c->fetchAll(sprintf('DELETE FROM %s WHERE tenant = :t AND field = :f AND member IN %s RETURNING CAST(member AS text) AS member', $tables->t('golden_override'), $same), ['t' => $this->tenantKey, 'f' => $field, 't2' => $this->tenantKey, 'c' => $cluster]));
    }

    /**
     * The members' values of the fields, read with the index's own document SQL for exactly these keys, and only from rows of the tenant: a key whose
     * row belongs to another tenant since the last run is found like a deleted one (not at all).
     *
     * @param list<string> $members canonical keys
     * @param list<string> $fields  the visible fields: only their columns are selected
     * @param list<string> $extra   the filter fields a `most_recent` filter reads (selected too, visible to the viewer)
     *
     * @return array<string, array{kind: ?string, recency: ?float, at: ?string, fields: array<string, ?string>}>
     */
    private function values(array $members, array $fields, array $extra = []): array
    {
        $fields = array_values(array_unique([...$fields, ...$extra]));
        if ($fields === []) {
            return [];
        }
        $columns = ['CAST(d.fz_id AS text) AS k'];
        foreach ($fields as $i => $field) {
            $columns[] = sprintf('CAST(d.%s AS text) AS v%d', Sql::ident('fld_' . $field), $i);
        }
        if ($this->index->isMultiSource()) {
            $columns[] = 'd.fz_kind AS kind';
        }
        if ($this->index->recencyColumn !== null) {
            $columns[] = 'EXTRACT(EPOCH FROM CAST(d.fz_recency AS timestamptz)) AS rs';
            $columns[] = "to_char(CAST(d.fz_recency AS timestamptz) AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS at";
        }
        $text = $this->index->isMultiSource() || $this->index->hasCompositeKey();
        $scoped = $this->index->tenant !== null && $this->tenant !== null;
        $sql = sprintf(
            'SELECT %s FROM (%s) AS d WHERE d.fz_id = ANY(CAST(:ids2 AS %s[]))%s',
            implode(', ', $columns),
            DocumentSql::select($this->index, $text ? 'CAST(:ids1 AS text[])' : null),
            $text ? 'text' : Types::id($this->index->idType),
            $scoped ? sprintf(' AND CAST(d.%s AS %s) = :tn', Sql::ident('flt_' . $this->index->tenant), Types::filter($this->index->filter($this->index->tenant)->type)) : '',
        );
        $literal = Sql::arrayLiteral($members);
        $found = [];
        foreach ($this->read->fetchAll($sql, ['ids2' => $literal] + ($text ? ['ids1' => $literal] : []) + ($scoped ? ['tn' => $this->tenant] : [])) as $row) {
            $values = [];
            foreach ($fields as $i => $field) {
                $v = $row['v' . $i] ?? null;
                $values[$field] = $v === null ? null : Coerce::str($v);
            }
            $found[Coerce::str($row['k'])] = [
                'kind' => isset($row['kind']) ? Coerce::str($row['kind']) : null,
                'recency' => isset($row['rs']) ? Coerce::float($row['rs']) : null,
                'at' => isset($row['at']) ? Coerce::str($row['at']) : null,
                'fields' => $values,
            ];
        }

        return $found;
    }

    /**
     * @param list<string> $members
     *
     * @return list<array{string, string}> field, the key of the member that wins it; the last one of a cluster counts, which is the oldest (a merge keeps the survivor's first, then the absorbed one's for fields not set)
     */
    private function overrides(array $members): array
    {
        $tables = $this->tables();

        return array_map(static fn(array $row): array => [Coerce::str($row['field']), Coerce::str($row['member'])], $this->read->fetchAll(
            sprintf('SELECT field, CAST(member AS text) AS member FROM %s WHERE tenant = :t AND member = ANY(CAST(:ids AS %s[])) ORDER BY at DESC, member DESC', $tables->t('golden_override'), $tables->keyType()),
            ['t' => $this->tenantKey, 'ids' => Sql::arrayLiteral($members)],
        ));
    }

    private function tables(): LinkageTables
    {
        return new LinkageTables($this->names, $this->profile, $this->index);
    }
}
