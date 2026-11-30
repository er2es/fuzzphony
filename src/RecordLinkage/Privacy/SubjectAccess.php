<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Privacy;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\Types;
use Fuzzphony\RecordLinkage\Compare\Comparator as Working;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Review\AuditChain;
use Fuzzphony\RecordLinkage\Review\ClusterInfo;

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
                'm' => 'match', 'r' => 'review', default => 'veto'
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
                's' => 'same', 'd' => 'different', default => null
            },
        ], $this->connection->fetchAll(sprintf('SELECT %s, probability, CAST(levels AS text) AS l, guard_cut, previous FROM %s WHERE %s ORDER BY 1 LIMIT %d', $other, $this->t('review'), $either, self::MAX_ROWS), $k + $ko));
        $decisions = array_map(fn(array $r): array => [
            'other' => $this->typed(Coerce::str($r['other'])),
            'decision' => $r['decision'] === 's' ? 'same' : 'different',
            'decided_at' => Coerce::str($r['at']),
            'actor' => Coerce::str($r['actor']),
            'note' => is_string($r['note']) ? $r['note'] : null,
        ], $this->connection->fetchAll(sprintf('SELECT %s, decision, %s AS at, actor, note FROM %s WHERE %s ORDER BY 1 LIMIT %d', $other, sprintf(AuditChain::AT, 'decided_at'), $this->t('decisions'), $either, self::MAX_ROWS), $k + $ko));
        $audit = array_map(fn(array $r): array => [
            'seq' => Coerce::int($r['seq']),
            'at' => Coerce::str($r['at']),
            'action' => Coerce::str($r['action']),
            'other' => is_string($r['other']) ? $this->typed($r['other']) : null,
            'decision' => match ($r['decision']) {
                's' => 'same', 'd' => 'different', default => null
            },
            'previous' => match ($r['previous']) {
                's' => 'same', 'd' => 'different', default => null
            },
            'actor' => Coerce::str($r['actor']),
            'via' => Coerce::str($r['via']),
            'has_note' => $r['has_note'] === true,
        ], $this->connection->fetchAll(
            sprintf('SELECT seq, %s AS at, action, CAST(CASE WHEN a = %s THEN b ELSE a END AS text) AS other, decision, previous, actor, via, has_note FROM %s WHERE %s ORDER BY seq LIMIT %d', sprintf(AuditChain::AT, 'at'), $this->keyExpr('ko'), $this->t('decision_log'), $either, self::MAX_ROWS),
            $k + $ko,
        ));

        return new SubjectReport($this->typed($key), $this->profile->name, $erased, $cluster, $pairs, $review, $decisions, $audit);
    }

    /**
     * @param list<string> $visible
     *
     * @return array<string, string> field => level name, the visible compared fields only
     */
    private function levels(string $literal, array $visible): array
    {
        $inner = trim($literal, '{}');
        $levels = $inner === '' ? [] : array_map(intval(...), explode(',', $inner));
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

    private function typed(string $key): int|string
    {
        return $this->index->compositeKey() === null && $this->index->idType === IdType::Int ? (int) $key : $key;
    }

    private function keyExpr(string $param): string
    {
        return $this->index->hasCompositeKey() ? sprintf('CAST(:%s AS text) COLLATE "C"', $param) : sprintf('CAST(:%s AS %s)', $param, Types::id($this->index->idType));
    }

    private function t(string $object): string
    {
        return $this->names->linkageDedupe($this->profile->name, $object);
    }
}
