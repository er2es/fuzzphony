<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Incremental;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Dedupe\Fingerprint;
use Fuzzphony\RecordLinkage\Dedupe\RunContext;
use Fuzzphony\RecordLinkage\Store\LinkageTables;

/**
 * @internal (experimental) The statements that find what incremental linkage has to do (incremental spec 2.1): the rows of the sidecar whose fingerprint
 * differs from the ledger (new, changed, or marked dirty) inside a time window or everywhere, the dirty rows, and the ledger rows whose source row is
 * gone or erased. All of them are set-based (the fingerprint is the SQL twin of the PHP one), per tenant, and never read a column the profile
 * does not compare.
 */
final readonly class ChangeScan
{
    private LinkageTables $tables;

    public function __construct(private RunContext $x)
    {
        $this->tables = new LinkageTables($x->names, $x->profile, $x->index);
    }

    /**
     * The changed rows in key order of (indexed_at, key): from the window start (null = every row) up to $to, after a keyset position. A row whose event
     * failed and that did not change since is not one of them: it waits for its next try (failed()).
     *
     * @param array{string, string}|null $after the last (indexed_at, key) of the previous page
     *
     * @return list<array{string, string}> key, indexed_at
     */
    public function changed(Connection $c, ?string $from, ?string $to, int $limit, ?array $after = null): array
    {
        [$sql, $params] = $this->changedSql($from, $to, $after);
        $rows = $c->fetchAll(sprintf('%s ORDER BY q.ia, q.sid LIMIT %d', $sql, $limit), $params);

        return array_map(static fn(array $r): array => [Coerce::str($r['k']), Coerce::str($r['ia'])], $rows);
    }

    /** How many rows differ, counted up to $cap + 1 (the backlog check: more than the limit is "run a batch"). */
    public function count(Connection $c, ?string $from, ?string $to, int $cap): int
    {
        [$sql, $params] = $this->changedSql($from, $to, null);

        return Coerce::int($c->fetchValue(sprintf('SELECT count(*) FROM (%s LIMIT %d) z', $sql, $cap + 1), $params));
    }

    /** @return list<string> keys marked dirty (fp NULL: a decision changed, a forced replay), in key order after $after; the ones that failed are in failed() */
    public function dirty(Connection $c, int $limit, ?string $after = null): array
    {
        return array_map(
            static fn(array $r): string => Coerce::str($r['k']),
            $c->fetchAll(
                sprintf('SELECT CAST(id AS text) AS k FROM %s WHERE tenant = :t AND fp IS NULL AND fp_version > 0%s ORDER BY id LIMIT %d', $this->x->t('rows'), $after === null ? '' : ' AND id > ' . $this->tables->keyExpr('a'), $limit),
                ['t' => $this->x->tenantKey] + ($after === null ? [] : ['a' => $after]),
            ),
        );
    }

    /** @return list<string> keys whose last event failed and whose pause is over (Ledger::markFailed), the one tried longest ago first */
    public function failed(Connection $c, int $limit): array
    {
        return array_map(
            static fn(array $r): string => Coerce::str($r['k']),
            $c->fetchAll(
                sprintf(
                    'SELECT CAST(id AS text) AS k FROM %s WHERE tenant = :t AND fp IS NULL AND fp_version < 0 AND seen_at <= now() - make_interval(secs => %s) ORDER BY seen_at, id LIMIT %d',
                    $this->x->t('rows'),
                    Ledger::PAUSE,
                    $limit,
                ),
                ['t' => $this->x->tenantKey],
            ),
        );
    }

    /** @return list<string> ledger rows whose source row is gone from the sidecar or on the erasure block list (one that failed waits for its next try: failed()) */
    public function deleted(Connection $c, int $limit): array
    {
        $sidecar = $this->x->names->sidecar($this->x->index);

        return array_map(
            static fn(array $r): string => Coerce::str($r['k']),
            $c->fetchAll(
                sprintf(
                    'SELECT CAST(r.id AS text) AS k FROM %1$s r WHERE r.tenant = :t AND r.fp_version > 0 AND (NOT EXISTS (SELECT 1 FROM %2$s s WHERE s.id = r.id AND %3$s) OR EXISTS (SELECT 1 FROM %4$s e WHERE e.tenant = :e AND e.digest = %5$s)) ORDER BY r.id LIMIT %6$d',
                    $this->x->t('rows'),
                    $sidecar,
                    $this->x->fingerprints->tenantCondition('d'),
                    $this->x->t('erased'),
                    Fingerprint::digestSql($this->x->erasureSalt, 'CAST(:ef AS text)', 'CAST(r.id AS text)'),
                    $limit,
                ),
                ['t' => $this->x->tenantKey, 'e' => $this->x->tenantKey, 'ef' => $this->x->tenantKey] + $this->x->erasureParams + $this->x->tenantParams('d'),
            ),
        );
    }

    /** The greatest indexed_at of the tenant's sidecar rows (the position a drained scan moves the watermark to), as text; null = no rows. */
    public function latest(Connection $c): ?string
    {
        $sql = sprintf('SELECT CAST(max(s.indexed_at) AS text) FROM %s s WHERE %s', $this->x->names->sidecar($this->x->index), $this->x->fingerprints->tenantCondition('w'));
        $value = $c->fetchValue($sql, $this->x->tenantParams('w'));

        return $value === null ? null : Coerce::str($value);
    }

    /** @return int the tenant's sidecar rows (the backlog limit's base): an estimate is enough, so the planner's count of the index */
    public function rows(Connection $c): int
    {
        return Coerce::int($c->fetchValue(sprintf('SELECT count(*) FROM %s s WHERE %s', $this->x->names->sidecar($this->x->index), $this->x->fingerprints->tenantCondition('w')), $this->x->tenantParams('w')));
    }

    /**
     * @param array{string, string}|null $after
     *
     * @return array{string, array<string, scalar|null>}
     */
    private function changedSql(?string $from, ?string $to, ?array $after): array
    {
        $fp = $this->x->fingerprints;
        $params = ['t' => $this->x->tenantKey, 'e' => $this->x->tenantKey, 'ef' => $this->x->tenantKey] + $this->x->erasureParams + $fp->params('w', $this->x->tenantKey);
        $where = [$fp->tenantCondition('w')];
        if ($from !== null) {
            $where[] = 's.indexed_at > CAST(:from AS timestamptz)';
            $params['from'] = $from;
        }
        if ($to !== null) {
            $where[] = 's.indexed_at <= CAST(:to AS timestamptz)';
            $params['to'] = $to;
        }
        if ($after !== null) {
            $where[] = sprintf('(s.indexed_at, s.id) > (CAST(:lia AS timestamptz), %s)', $this->tables->cast(':lid'));
            $params['lia'] = $after[1];
            $params['lid'] = $after[0];
        }
        $sql = sprintf(
            'SELECT CAST(q.sid AS text) AS k, CAST(q.ia AS text) AS ia FROM (SELECT x.sid, x.ia, %1$s AS fp FROM (SELECT %2$s, s.id AS sid, s.indexed_at AS ia FROM %3$s s WHERE %4$s) x) q '
            . 'WHERE NOT EXISTS (SELECT 1 FROM %5$s e WHERE e.tenant = :e AND e.digest = %6$s) AND (SELECT CASE WHEN r.fp_version < 0 AND q.ia <= r.seen_at THEN q.fp ELSE r.fp END FROM %7$s r WHERE r.tenant = :t AND r.id = q.sid) IS DISTINCT FROM q.fp',
            $fp->expr('CAST(:w_fk AS text)', 'x'),
            $fp->select,
            $this->x->names->sidecar($this->x->index),
            implode(' AND ', $where),
            $this->x->t('erased'),
            Fingerprint::digestSql($this->x->erasureSalt, 'CAST(:ef AS text)', 'CAST(q.sid AS text)'),
            $this->x->t('rows'),
        );

        return [$sql, $params];
    }
}
