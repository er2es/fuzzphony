<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Support\Coerce;

/** @internal The decisions of the tenant between rows that still exist and are on no erasure block list: applied ones and, under on_change: suspend, the suspended ones. */
final readonly class DecisionReader
{
    public function __construct(private RunContext $x) {}

    /**
     * The tenant's decisions between rows that still exist and are on no erasure block list (an erased key never comes back through a
     * decision, whenever it was erased or imported): applied ones and, under on_change: suspend, the ones whose row changed since
     * the decision (their fingerprint differs), which return to the review queue with the previous decision.
     *
     * @return array{array<string, array{string, string, 's'|'d'}>, array<string, array{string, string, 's'|'d'}>, array<string, int>}
     */
    public function read(): array
    {
        $rows = $this->x->connection->fetchAll(sprintf(
            'SELECT CAST(d.a AS text) AS a, CAST(d.b AS text) AS b, d.decision, fa.fp IS NULL OR fb.fp IS NULL AS orphan, (d.fp_a IS NOT DISTINCT FROM fa.fp AND d.fp_b IS NOT DISTINCT FROM fb.fp) AS unchanged FROM %s d LEFT JOIN LATERAL (%s) fa ON true LEFT JOIN LATERAL (%s) fb ON true WHERE d.tenant = :t AND NOT EXISTS (SELECT 1 FROM %s e WHERE e.tenant = :e AND e.digest IN (%s, %s)) ORDER BY d.a, d.b',
            $this->x->t('decisions'),
            $this->x->fingerprintOf('d.a', 'fa'),
            $this->x->fingerprintOf('d.b', 'fb'),
            $this->x->t('erased'),
            Fingerprint::digestSql($this->x->erasureSalt, 'CAST(:ea AS text)', 'CAST(d.a AS text)'),
            Fingerprint::digestSql($this->x->erasureSalt, 'CAST(:eb AS text)', 'CAST(d.b AS text)'),
        ), ['t' => $this->x->tenantKey, 'e' => $this->x->tenantKey, 'ea' => $this->x->tenantKey, 'eb' => $this->x->tenantKey] + $this->x->erasureParams + $this->x->fingerprintParams('fa') + $this->x->fingerprintParams('fb'));
        $applied = $suspended = [];
        $stats = ['decisions' => 0, 'decisions_orphan' => 0, 'decisions_changed' => 0, 'decisions_suspended' => 0];
        foreach ($rows as $row) {
            $a = Coerce::str($row['a']);
            $b = Coerce::str($row['b']);
            $d = $row['decision'] === 's' ? 's' : 'd';
            ++$stats['decisions'];
            $filter = DecisionFilter::of($row['orphan'] === true, $row['unchanged'] === true, $this->x->dedupe->onChange);
            if ($filter === DecisionFilter::Skip) {
                ++$stats['decisions_orphan'];
                continue;
            }
            if ($row['unchanged'] !== true) {
                ++$stats['decisions_changed'];
            }
            if ($filter === DecisionFilter::Suspend) {
                ++$stats['decisions_suspended'];
                $suspended[$a . "\x1f" . $b] = [$a, $b, $d];
                continue;
            }
            $applied[$a . "\x1f" . $b] = [$a, $b, $d];
        }

        return [$applied, $suspended, $stats];
    }
}
