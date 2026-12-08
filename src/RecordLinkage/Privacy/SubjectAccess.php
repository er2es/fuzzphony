<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Privacy;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Compare\Comparator as Working;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Review\AuditChain;
use Fuzzphony\RecordLinkage\Review\ClusterInfo;
use Fuzzphony\RecordLinkage\Scoring\LevelCodec;
use Fuzzphony\RecordLinkage\Store\LinkageTables;

/**
 * @internal (experimental) The reads behind LinkQuery::subjectReport() for ONE profile and tenant, after the gate, on the writer's
 * connection (the audit log is not readable by the search role). Every read is by (tenant, key) on an index led by the tenant; level
 * names only for the visible compared fields; no value of any row.
 */
final readonly class SubjectAccess
{
    /** Rows listed per section at most (a key in more pairs than this is a blocking problem, not a subject). */
    public const int MAX_ROWS = 1000;

    /** @param array<string, Working> $comparators field => working comparator, in profile order */
    public function __construct(
        private Connection $connection,
        private Names $names,
        private ProfileDefinition $profile,
        private IndexDefinition $index,
        private array $comparators,
        private string $tenantKey,
    ) {}

    /**
     * @param string                                  $key     canonical
     * @param array{reason: string, at: string}|null  $erased
     * @param list<string>                            $visible
     */
    public function report(string $key, ?ClusterInfo $cluster, ?array $erased, array $visible): SubjectReport
    {
        $k = ['t' => $this->tenantKey, 'ka' => $key, 'kb' => $key];
        $either = sprintf('tenant = :t AND (a = %s OR b = %s)', $this->keyExpr('ka'), $this->keyExpr('kb'));
        $other = sprintf('CAST(CASE WHEN a = %s THEN b ELSE a END AS text) AS other', $this->keyExpr('ko'));
        $ko = ['ko' => $key];
        $pairs = array_map(fn(array $r): array => [
            'other' => $this->typed(Coerce::str($r['other'])),
            'probability' => Coerce::float($r['probability']),
            'verdict' => match ($r['verdict']) {
                'm' => 'match', 'r' => 'review', default => 'veto',
            },
            'fields' => $this->levels(Coerce::str($r['l']), $visible),
            'weights_version' => Coerce::int($r['weights_version']),
        ], $this->connection->fetchAll(
            sprintf("SELECT %s, probability, verdict, CAST(levels AS text) AS l, weights_version FROM %s WHERE %s AND run_id = (SELECT max(run_id) FROM %s WHERE tenant = :u AND status = 'done') ORDER BY 1 LIMIT %d", $other, $this->t('pairs'), $either, $this->t('runs'), self::MAX_ROWS),
            $k + $ko + ['u' => $this->tenantKey],
        ));
        $review = array_map(fn(array $r): array => [
            'other' => $this->typed(Coerce::str($r['other'])),
            'probability' => $r['probability'] === null ? null : Coerce::float($r['probability']),
            'fields' => is_string($r['l']) ? $this->levels($r['l'], $visible) : [],
            'guard_cut' => $r['guard_cut'] === true,
            'previous' => match ($r['previous']) {
                's' => 'same', 'd' => 'different', default => null,
            },
        ], $this->connection->fetchAll(sprintf('SELECT %s, probability, CAST(levels AS text) AS l, guard_cut, previous FROM %s WHERE %s ORDER BY 1 LIMIT %d', $other, $this->t('review'), $either, self::MAX_ROWS), $k + $ko));
        $decisions = array_map(fn(array $r): array => [
            'other' => $this->typed(Coerce::str($r['other'])),
            'decision' => $r['decision'] === 's' ? 'same' : 'different',
            'decided_at' => Coerce::str($r['at']),
            'actor' => Coerce::str($r['actor']),
            'has_note' => is_string($r['note']),
        ], $this->connection->fetchAll(sprintf('SELECT %s, decision, %s AS at, actor, note FROM %s WHERE %s ORDER BY 1 LIMIT %d', $other, sprintf(AuditChain::AT, 'decided_at'), $this->t('decisions'), $either, self::MAX_ROWS), $k + $ko));
        $audit = array_map(fn(array $r): array => [
            'seq' => Coerce::int($r['seq']),
            'at' => Coerce::str($r['at']),
            'action' => Coerce::str($r['action']),
            'other' => is_string($r['other']) ? $this->typed($r['other']) : null,
            'decision' => match ($r['decision']) {
                's' => 'same', 'd' => 'different', default => null,
            },
            'previous' => match ($r['previous']) {
                's' => 'same', 'd' => 'different', default => null,
            },
            'actor' => Coerce::str($r['actor']),
            'via' => Coerce::str($r['via']),
            'has_note' => $r['has_note'] === true,
        ], $this->connection->fetchAll(
            sprintf('SELECT seq, %s AS at, action, CAST(CASE WHEN a = %s THEN b ELSE a END AS text) AS other, decision, previous, actor, via, has_note FROM %s WHERE %s ORDER BY seq LIMIT %d', sprintf(AuditChain::AT, 'at'), $this->keyExpr('ko'), $this->t('decision_log'), $either, self::MAX_ROWS),
            $k + $ko,
        ));

        $overrideSql = sprintf('SELECT field, actor, %s AS at FROM %s WHERE tenant = :t AND member = %s ORDER BY field LIMIT %d', sprintf(AuditChain::AT, 'at'), $this->t('golden_override'), $this->keyExpr('ko'), self::MAX_ROWS);
        $overrides = $this->exists('golden_override') ? array_map(static fn(array $r): array => [
            'field' => Coerce::str($r['field']),
            'actor' => Coerce::str($r['actor']),
            'at' => Coerce::str($r['at']),
        ], $this->connection->fetchAll($overrideSql, ['t' => $this->tenantKey] + $ko)) : [];
        $membership = $this->exists('membership_log') ? array_map(fn(array $r): array => [
            'seq' => Coerce::int($r['seq']),
            'at' => Coerce::str($r['at']),
            'action' => Coerce::str($r['action']),
            'cluster_id' => $r['cluster_id'] === null ? null : Coerce::int($r['cluster_id']),
            'other' => is_string($r['other']) ? $this->typed($r['other']) : null,
            'probability' => $r['probability'] === null ? null : Coerce::float($r['probability']),
            'event' => Coerce::str($r['event']),
        ], $this->connection->fetchAll(
            sprintf('SELECT seq, %s AS at, action, cluster_id, CAST(CASE WHEN id = %s THEN other ELSE id END AS text) AS other, probability, event FROM %s WHERE tenant = :t AND (id = %s OR other = %s) ORDER BY seq LIMIT %d', sprintf(AuditChain::AT, 'at'), $this->keyExpr('ko'), $this->t('membership_log'), $this->keyExpr('ka'), $this->keyExpr('kb'), self::MAX_ROWS),
            ['t' => $this->tenantKey] + $ko + ['ka' => $key, 'kb' => $key],
        )) : [];
        $ledgerSql = sprintf('SELECT %s AS seen, fp IS NULL AS dirty FROM %s WHERE tenant = :t AND id = %s', sprintf(AuditChain::AT, 'seen_at'), $this->t('rows'), $this->keyExpr('ko'));
        $ledger = $this->exists('rows') ? ($this->connection->fetchAll($ledgerSql, ['t' => $this->tenantKey] + $ko)[0] ?? null) : null;

        return new SubjectReport($this->typed($key), $this->profile->name, $erased, $cluster, $pairs, $review, $decisions, $audit, $overrides, $membership, $ledger === null ? null : ['seen_at' => Coerce::str($ledger['seen']), 'pending' => $ledger['dirty'] === true]);
    }

    /** Whether an optional table of the profile exists (incremental and golden add tables). */
    private function exists(string $object): bool
    {
        return $this->connection->fetchValue('SELECT to_regclass(:t) IS NOT NULL', ['t' => $this->t($object)]) === true;
    }

    /**
     * @param list<string> $visible
     *
     * @return array<string, string> field => level name, the visible compared fields only
     */
    private function levels(string $literal, array $visible): array
    {
        $levels = LevelCodec::decode($literal);
        $out = [];
        $i = 0;
        foreach ($this->comparators as $field => $comparator) {
            $level = $levels[$i++] ?? null;
            if ($level !== null && in_array($field, $visible, true)) {
                $out[$field] = $comparator->levels()[$level] ?? 'unknown';
            }
        }

        return $out;
    }

    private function tables(): LinkageTables
    {
        return new LinkageTables($this->names, $this->profile, $this->index);
    }

    private function t(string $object): string
    {
        return $this->tables()->t($object);
    }

    private function keyExpr(string $param): string
    {
        return $this->tables()->keyExpr($param);
    }

    private function typed(string $key): int|string
    {
        return $this->tables()->typed($key);
    }
}
