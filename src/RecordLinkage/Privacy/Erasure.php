<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Privacy;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\ConstrainedMerge;
use Fuzzphony\RecordLinkage\Dedupe\DecisionFilter;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\Fingerprint;
use Fuzzphony\RecordLinkage\Dedupe\ReclusterPlan;
use Fuzzphony\RecordLinkage\Dedupe\RowFingerprints;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Incremental\Ledger;
use Fuzzphony\RecordLinkage\Review\AuditChain;
use Fuzzphony\RecordLinkage\Review\DecisionStore;
use Fuzzphony\RecordLinkage\Store\LinkageTables;
use Fuzzphony\RecordLinkage\Store\PgArray;

/**
 * @internal (experimental) Erasure (GDPR spec 3) of ONE profile and tenant, on the writer's connection, after the gate: forget() lists
 * the key's digest sha256(salt || tenant || 0x1f || key) on the block list and, in the same transaction under the per-(profile, tenant)
 * mutation lock the batch swap takes too, deletes the key's pairs, review entries, decisions (both columns) and cluster membership, each in
 * ONE indexed delete (tenant leads every key index), redacts its audit rows (keys, nonce and decision id NULL: the chain still verifies),
 * re-clusters the remaining members of its cluster with ConstrainedMerge over their stored edges (the largest part keeps the id, the other
 * parts get new ids, a part of one row is dissolved) and appends a `forget` audit row without a subject. A key never re-enters linkage:
 * the batch key phase skips it, the swap filters a run that started before the forget, and decisions naming it are never applied.
 *
 * The key needs no row in the index (the source row is usually deleted already); the sidecar row is the application's: the doctor counts
 * listed keys still indexed. A forget of a listed key with nothing left to delete changes nothing and logs nothing (idempotent).
 */
final readonly class Erasure
{
    public const array REASONS = ['erasure', 'objection'];

    public function __construct(
        private Connection $connection,
        private Names $names,
        private ProfileDefinition $profile,
        private Dedupe $dedupe,
        private IndexDefinition $index,
        private RowFingerprints $fingerprints,
        private string $tenantKey,
        private Pepper $pepper = new Pepper(),
    ) {}

    /**
     * @throws InvalidQuery a key not of the index's type, a reason other than erasure or objection
     */
    public function forget(mixed $key, string $reason, string $actor, string $via, bool $dryRun = false): ErasureReport
    {
        if (!in_array($reason, self::REASONS, true)) {
            throw new InvalidQuery(sprintf('The reason of a forget is one of %s.', implode(', ', self::REASONS)));
        }
        $key = DecisionStore::key($this->index, $key);
        $this->tables(true);

        return $this->maybeDry($dryRun, fn(Connection $c): ErasureReport => $this->erase($c, $key, $reason, $actor, $via, $dryRun));
    }

    /** Takes the key off the block list (a mistaken objection only; logged as `unforget`). Nothing that was deleted comes back. */
    public function unforget(mixed $key, string $actor, string $via): bool
    {
        $key = DecisionStore::key($this->index, $key);
        $this->tables();

        return $this->connection->transactional(function (Connection $c) use ($key, $actor, $via): bool {
            $this->lock($c);
            $removed = $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND digest = %s', $this->linkageTables()->t('erased'), $this->digest()), ['t' => $this->tenantKey] + $this->digestParams($key));
            if ($removed > 0 && $this->dedupe->incremental !== null) {
                Ledger::markDirty($c, $this->linkageTables(), $this->tenantKey, [$key]); // the next incremental cycle looks at the row again
            }
            if ($removed > 0) {
                AuditChain::append($c, $this->linkageTables()->t('decision_log'), $this->dedupe->auditChain, $this->tenantKey, 'unforget', null, null, $this->linkageTables()->keyType(), null, null, null, $actor, $via, false);
            }

            return $removed > 0;
        });
    }

    /** Whether the canonical key is on the block list (inside the caller's transaction: decide() under the mutation lock). */
    public function listedIn(Connection $c, string $key): bool
    {
        $this->pepper->assert($c, $this->names); // another pepper would not recognise an erased key (GDPR review M3a)
        return $c->fetchValue(sprintf('SELECT EXISTS (SELECT 1 FROM %s WHERE tenant = :t AND digest = %s)', $this->linkageTables()->t('erased'), $this->digest()), ['t' => $this->tenantKey] + $this->digestParams($key)) === true;
    }

    /** @return array{reason: string, at: string}|null the block list entry of the key */
    public function listed(mixed $key): ?array
    {
        $this->pepper->assert($this->connection, $this->names);
        $key = DecisionStore::key($this->index, $key);
        $row = $this->connection->fetchAll(sprintf('SELECT reason, %s AS at FROM %s WHERE tenant = :t AND digest = %s', sprintf(AuditChain::AT, 'at'), $this->linkageTables()->t('erased'), $this->digest()), ['t' => $this->tenantKey] + $this->digestParams($key))[0] ?? null;

        return $row === null ? null : ['reason' => Coerce::str($row['reason']), 'at' => Coerce::str($row['at'])];
    }

    /**
     * Tenant offboarding (`forget --offboard --tenant=X`): every linkage row of the tenant for this profile goes (pairs, members, cluster ids,
     * review, decisions, runs and their run-time tables, the tenant's weights), its audit rows are redacted, one `forget` audit row is
     * appended. The block list stays (it is never purged). Refused while a dedupe run of the tenant runs.
     *
     * @return array<string, int> rows per table
     */
    public function offboard(string $actor, string $via, bool $dryRun = false): array
    {
        $this->tables();

        return $this->maybeDry($dryRun, function (Connection $c) use ($actor, $via): array {
            $this->lock($c);
            if ($c->fetchValue('SELECT pg_try_advisory_xact_lock(hashtextextended(:k, 0))', ['k' => $this->names->linkageLockKey('linkage-dedupe', $this->profile->name, $this->tenantKey)]) !== true) {
                throw new InvalidQuery(sprintf('A dedupe run of linkage profile "%s" is running for this tenant: offboard after it ends.', $this->profile->name));
            }
            $t = ['t' => $this->tenantKey];
            foreach ($c->fetchAll(sprintf('SELECT run_id FROM %s WHERE tenant = :t', $this->linkageTables()->t('runs')), $t) as $run) {
                $id = Coerce::int($run['run_id']);
                $c->execute(sprintf('DROP TABLE IF EXISTS %s, %s, %s, %s', $this->linkageTables()->t('keys_' . $id), $this->linkageTables()->t('cand_' . $id), $this->linkageTables()->t('veto_' . $id), $this->linkageTables()->t('parts_' . $id)));
            }
            $counts = [];
            foreach ([...['pairs', 'clusters', 'clusters_next', 'cluster_ids', 'review', 'review_next', 'decisions', 'runs'], ...($this->dedupe->incremental === null ? [] : ['rows', 'rows_next', 'state', 'membership_log']), ...($this->hasOverrides($c) ? ['golden_override'] : [])] as $table) {
                $counts[$table] = $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t', $this->linkageTables()->t($table)), $t);
            }
            $counts['weights'] = $c->execute(sprintf('DELETE FROM %s WHERE profile = :p AND tenant = :t', $this->names->linkageWeights()), ['p' => $this->profile->name] + $t);
            $counts['audit_redacted'] = $c->execute(sprintf('UPDATE %s SET a = NULL, b = NULL, nonce = NULL, decision_id = NULL WHERE tenant = :t AND (a IS NOT NULL OR b IS NOT NULL OR nonce IS NOT NULL OR decision_id IS NOT NULL)', $this->linkageTables()->t('decision_log')), $t);
            AuditChain::append($c, $this->linkageTables()->t('decision_log'), $this->dedupe->auditChain, $this->tenantKey, 'forget', null, null, $this->linkageTables()->keyType(), null, null, null, $actor, $via, false);

            return $counts;
        });
    }

    /**
     * The run-time tables (keys_N, cand_N, veto_N, parts_N), the run's own build tables and the cursor of a run that is not finished hold the
     * key in clear text. No dedupe run of the tenant is alive (the run lock is free): every running (crashed) or failed run is aborted (its
     * tables dropped, its rows in the build tables and its cursor cleared; the next run starts clean). A run that is alive keeps going: the
     * key is deleted from its run-time tables (its build tables keep it until the swap, which drops listed keys and re-clusters around them).
     *
     * @return int the runs aborted, or the rows deleted from the tables of the live run
     */
    private function unfinishedRuns(Connection $c, string $key): int
    {
        $tables = $this->linkageTables();
        $t = ['t' => $this->tenantKey];
        $alive = $c->fetchValue('SELECT pg_try_advisory_xact_lock(hashtextextended(:k, 0))', ['k' => $this->names->linkageLockKey('linkage-dedupe', $this->profile->name, $this->tenantKey)]) !== true;
        $next = ['clusters_next' => ['id'], 'review_next' => ['a', 'b'], ...($this->dedupe->incremental === null ? [] : ['rows_next' => ['id']])];
        $n = 0;
        $openRuns = sprintf("SELECT run_id FROM %s WHERE tenant = :t AND status IN ('running', 'failed') ORDER BY run_id", $tables->t('runs'));
        foreach ($c->fetchAll($openRuns, $t) as $run) {
            $id = Coerce::int($run['run_id']);
            if (!$alive) {
                foreach (array_keys($next) as $table) {
                    $clear = sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $tables->t($table));
                    $n += $c->execute($clear, $t + ['r' => $id]);
                }
                $c->execute(sprintf('DROP TABLE IF EXISTS %s, %s, %s, %s', $tables->t('keys_' . $id), $tables->t('cand_' . $id), $tables->t('veto_' . $id), $tables->t('parts_' . $id)));
                $abort = sprintf("UPDATE %s SET status = 'aborted', finished_at = now(), cursor = '{}' WHERE tenant = :t AND run_id = :r", $tables->t('runs'));
                $c->execute($abort, $t + ['r' => $id]);
                ++$n;
                continue;
            }
            foreach (['keys_' => ['id'], 'cand_' => ['a', 'b'], 'veto_' => ['a', 'b']] as $prefix => $columns) {
                if ($c->fetchValue('SELECT to_regclass(:t) IS NOT NULL', ['t' => $tables->t($prefix . $id)]) === true) {
                    $n += $this->deleteKey($c, $prefix . $id, $columns, $key, '', [], false);
                }
            }
        }

        return $n;
    }

    /**
     * @param list<string>               $columns
     * @param array<string, scalar|null> $extra
     */
    private function deleteKey(Connection $c, string $object, array $columns, string $key, string $and, array $extra, bool $tenant = true): int
    {
        $params = $extra + ($tenant ? ['t' => $this->tenantKey] : []);
        $parts = [];
        foreach ($columns as $i => $column) {
            $parts[] = sprintf('%s = %s', $column, $this->linkageTables()->keyExpr('k' . $i));
            $params['k' . $i] = $key;
        }

        return $c->execute(sprintf('DELETE FROM %s WHERE %s(%s)%s', $this->linkageTables()->t($object), $tenant ? 'tenant = :t AND ' : '', implode(' OR ', $parts), $and), $params);
    }

    private function hasOverrides(Connection $c): bool
    {
        return $c->fetchValue('SELECT to_regclass(:t) IS NOT NULL', ['t' => $this->linkageTables()->t('golden_override')]) === true;
    }

    private function erase(Connection $c, string $key, string $reason, string $actor, string $via, bool $dryRun): ErasureReport
    {
        $this->lock($c);
        $listed = $c->fetchValue(
            sprintf('INSERT INTO %s (tenant, digest, actor, reason) VALUES (:t, %s, :actor, :reason) ON CONFLICT (tenant, digest) DO NOTHING RETURNING true', $this->linkageTables()->t('erased'), $this->digest()),
            ['t' => $this->tenantKey, 'actor' => $actor, 'reason' => $reason] + $this->digestParams($key),
        ) === true;
        $k = ['t' => $this->tenantKey, 'ka' => $key, 'kb' => $key];
        $either = sprintf('tenant = :t AND (a = %s OR b = %s)', $this->linkageTables()->keyExpr('ka'), $this->linkageTables()->keyExpr('kb'));
        $cluster = $c->fetchValue(sprintf('SELECT cluster_id FROM %s WHERE tenant = :t AND id = %s', $this->linkageTables()->t('clusters'), $this->linkageTables()->keyExpr('k')), ['t' => $this->tenantKey, 'k' => $key]);
        $pairs = $c->execute(sprintf('DELETE FROM %s WHERE %s', $this->linkageTables()->t('pairs'), $either), $k);
        $review = $c->execute(sprintf('DELETE FROM %s WHERE %s', $this->linkageTables()->t('review'), $either), $k);
        $decisions = $c->execute(sprintf('DELETE FROM %s WHERE %s', $this->linkageTables()->t('decisions'), $either), $k);
        $members = $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND id = %s', $this->linkageTables()->t('clusters'), $this->linkageTables()->keyExpr('k')), ['t' => $this->tenantKey, 'k' => $key]);
        if ($this->hasOverrides($c)) { // (also when golden is off now: the table stays) a golden override names the key as the member that wins a field: it goes with the key (counted with the members)
            $members += $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND member = %s', $this->linkageTables()->t('golden_override'), $this->linkageTables()->keyExpr('k')), ['t' => $this->tenantKey, 'k' => $key]);
        }
        if ($this->dedupe->incremental !== null) {
            $members += Ledger::forget($c, $this->linkageTables(), $this->tenantKey, $key);
        }
        $members += $this->unfinishedRuns($c, $key);
        $redacted = AuditChain::redact($c, $this->linkageTables()->t('decision_log'), $this->tenantKey, $this->linkageTables()->keyExpr('ka'), $this->linkageTables()->keyExpr('kb'), ['ka' => $key, 'kb' => $key]);
        [$split, $dissolved] = $cluster === null ? [0, false] : $this->recluster($c, Coerce::int($cluster));
        $changed = $listed || $pairs + $review + $decisions + $members + $redacted > 0;
        if ($changed) {
            AuditChain::append($c, $this->linkageTables()->t('decision_log'), $this->dedupe->auditChain, $this->tenantKey, 'forget', null, null, $this->linkageTables()->keyType(), null, null, null, $actor, $via, false);
        }

        return new ErasureReport($reason, $listed, $changed, $pairs, $review, $decisions, $members, $redacted, $split, $dissolved, $dryRun);
    }

    /**
     * The remaining members of the erased key's cluster, merged again by ConstrainedMerge over their stored edges and vetoes of the last
     * completed run and the decisions between them that apply (not orphan; under on_change: suspend, rows unchanged).
     *
     * @return array{int, bool} the new clusters a split made, whether the cluster was dissolved
     */
    private function recluster(Connection $c, int $cluster): array
    {
        $t = ['t' => $this->tenantKey];
        $members = array_map(static fn(array $r): string => Coerce::str($r['k']), $c->fetchAll(sprintf('SELECT CAST(id AS text) AS k FROM %s WHERE tenant = :t AND cluster_id = :c ORDER BY id', $this->linkageTables()->t('clusters')), $t + ['c' => $cluster]));
        if (count($members) < 2) {
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND cluster_id = :c', $this->linkageTables()->t('clusters')), $t + ['c' => $cluster]);
            $c->execute(sprintf("UPDATE %s SET status = 'gone', successor = NULL, changed_at = now() WHERE tenant = :t AND cluster_id = :c", $this->linkageTables()->t('cluster_ids')), $t + ['c' => $cluster]);

            return [0, true];
        }
        $in = sprintf('= ANY(CAST(:%%s AS %s[]))', $this->linkageTables()->keyType());
        $list = PgArray::of($members);
        $edges = $vetoes = [];
        foreach ($c->fetchAll(
            sprintf("SELECT CAST(a AS text) AS a, CAST(b AS text) AS b, probability AS p, verdict AS v FROM %s WHERE tenant = :t AND run_id = (SELECT max(run_id) FROM %s WHERE tenant = :u AND status = 'done') AND a %s AND b %s AND verdict IN ('m', 'v') ORDER BY a, b", $this->linkageTables()->t('pairs'), $this->linkageTables()->t('runs'), sprintf($in, 'ma'), sprintf($in, 'mb')),
            $t + ['u' => $this->tenantKey, 'ma' => $list, 'mb' => $list],
        ) as $row) {
            $pair = [Coerce::str($row['a']), Coerce::str($row['b']), Coerce::float($row['p'])];
            if ($row['v'] === 'm') {
                $edges[] = $pair;
            } else {
                $vetoes[] = $pair;
            }
        }
        $decisions = [];
        foreach ($c->fetchAll(
            sprintf(
                'SELECT CAST(d.a AS text) AS a, CAST(d.b AS text) AS b, d.decision, fa.fp IS NULL OR fb.fp IS NULL AS orphan, (d.fp_a IS NOT DISTINCT FROM fa.fp AND d.fp_b IS NOT DISTINCT FROM fb.fp) AS unchanged FROM %s d LEFT JOIN LATERAL (%s) fa ON true LEFT JOIN LATERAL (%s) fb ON true WHERE d.tenant = :t AND d.a %s AND d.b %s ORDER BY d.a, d.b',
                $this->linkageTables()->t('decisions'),
                $this->fingerprints->sql('d.a', 'fa'),
                $this->fingerprints->sql('d.b', 'fb'),
                sprintf($in, 'da'),
                sprintf($in, 'db'),
            ),
            $t + ['da' => $list, 'db' => $list] + $this->fingerprints->params('fa', $this->tenantKey) + $this->fingerprints->params('fb', $this->tenantKey),
        ) as $row) {
            if (DecisionFilter::of($row['orphan'] === true, $row['unchanged'] === true, $this->dedupe->onChange) !== DecisionFilter::Apply) {
                continue;
            }
            $decisions[] = [Coerce::str($row['a']), Coerce::str($row['b']), $row['decision'] === 's' ? 's' : 'd'];
        }
        $result = ConstrainedMerge::run($members, $edges, $vetoes, $decisions, $this->dedupe->maxClusterSize);
        $plan = ReclusterPlan::of($members, $result);
        $parts = $plan->parts;
        $gone = $plan->alone;
        if ($gone !== []) {
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND id = ANY(CAST(:g AS %s[]))', $this->linkageTables()->t('clusters'), $this->linkageTables()->keyType()), $t + ['g' => PgArray::of($gone)]);
        }
        if ($parts === []) {
            $c->execute(sprintf("UPDATE %s SET status = 'gone', successor = NULL, changed_at = now() WHERE tenant = :t AND cluster_id = :c", $this->linkageTables()->t('cluster_ids')), $t + ['c' => $cluster]);

            return [0, true];
        }
        $c->execute(sprintf('UPDATE %s SET changed_at = now() WHERE tenant = :t AND cluster_id = :c', $this->linkageTables()->t('cluster_ids')), $t + ['c' => $cluster]);
        foreach (array_slice($parts, 1) as $part) {
            $id = Coerce::int($c->fetchValue(sprintf('SELECT nextval(CAST(%s AS regclass))', LinkageTables::quote($this->linkageTables()->t('cluster_seq')))));
            $c->execute(sprintf("INSERT INTO %s (tenant, cluster_id, status) VALUES (:t, :c, 'active') ON CONFLICT (tenant, cluster_id) DO NOTHING", $this->linkageTables()->t('cluster_ids')), $t + ['c' => $id]);
            $c->execute(sprintf('UPDATE %s SET cluster_id = :c WHERE tenant = :t AND id = ANY(CAST(:p AS %s[]))', $this->linkageTables()->t('clusters'), $this->linkageTables()->keyType()), $t + ['c' => $id, 'p' => PgArray::of($part)]);
        }
        if ($plan->cut !== []) {
            $c->execute(sprintf('UPDATE %s SET guard_cut = true WHERE tenant = :t AND id = ANY(CAST(:p AS %s[]))', $this->linkageTables()->t('clusters'), $this->linkageTables()->keyType()), $t + ['p' => PgArray::of($plan->cut)]);
        }

        return [count($parts) - 1, false];
    }

    /**
     * @template T
     *
     * @param \Closure(Connection): T $work
     *
     * @return T
     */
    private function maybeDry(bool $dryRun, \Closure $work): mixed
    {
        if (!$dryRun) {
            return $this->connection->transactional($work);
        }
        try {
            $this->connection->transactional(static function (Connection $c) use ($work): void {
                throw new DryRun($work($c));
            });
        } catch (DryRun $rollback) {
            /** @var T */
            return $rollback->result;
        }
    }

    /** @param bool $listing a forget lists a key: the pepper check value must exist (stored here when this role can, else refused) */
    private function tables(bool $listing = false): void
    {
        if ($this->connection->fetchValue('SELECT to_regclass(:e) IS NOT NULL AND to_regclass(:m) IS NOT NULL', ['e' => $this->linkageTables()->t('erased'), 'm' => $this->names->linkageMeta()]) !== true) {
            throw new InvalidConfiguration(sprintf('The dedupe tables of linkage profile "%s" are missing: run bin/console fuzzphony:schema --apply.', $this->profile->name));
        }
        if ($listing) {
            $this->pepper->ensure($this->connection, $this->names);
        } else {
            $this->pepper->assert($this->connection, $this->names);
        }
    }

    private function lock(Connection $c): void
    {
        $c->fetchValue('SELECT pg_advisory_xact_lock(hashtextextended(:k, 0))', ['k' => DedupeRun::mutationLock($this->names, $this->profile->name, $this->tenantKey)]);
    }

    /** The erasure digest of the bound key (:dk) for the bound tenant (:dt), as the batch run computes it over CAST(id AS text). */
    private function digest(): string
    {
        return Fingerprint::digestSql($this->pepper->salt($this->names), 'CAST(:dt AS text)', sprintf('CAST(%s AS text)', $this->linkageTables()->keyExpr('dk')));
    }

    /** @return array<string, string> */
    private function digestParams(string $key): array
    {
        return ['dt' => $this->tenantKey, 'dk' => $key] + $this->pepper->params();
    }

    private function linkageTables(): LinkageTables
    {
        return new LinkageTables($this->names, $this->profile, $this->index);
    }
}
