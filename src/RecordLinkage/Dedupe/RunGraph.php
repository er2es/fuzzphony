<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Support\Coerce;

/**
 * @internal The rows and the pairs of one run as the cluster phase reads them: the nodes in key order with their rank, the stored pairs, the
 * decisions that apply and the suspended ones. `linked` and `linkedApplied` hold the pairs (decisions) whose two endpoints are both ranked: an
 * endpoint may have left the run's rows meanwhile (erased between the key phase and the cluster phase), and such a pair links nothing.
 */
final readonly class RunGraph
{
    /**
     * @param list<string>                                                        $nodes
     * @param array<string, int>                                                  $rank
     * @param array<string, array{string, string, float, string, string}>         $pairs         a\x1fb => a, b, P, verdict, levels (every stored pair)
     * @param array<string, array{string, string, float, string, string}>         $linked        the pairs with both endpoints ranked, in the same order
     * @param array<string, array{string, string, 's'|'d'}>                       $applied
     * @param array<string, array{string, string, 's'|'d'}>                       $linkedApplied the applied decisions with both endpoints ranked
     * @param array<string, array{string, string, 's'|'d'}>                       $suspended
     * @param array<string, int>                                                  $decisionStats
     */
    private function __construct(
        public array $nodes,
        public array $rank,
        public array $pairs,
        public array $linked,
        public array $applied,
        public array $linkedApplied,
        public array $suspended,
        public array $decisionStats,
    ) {}

    public static function load(RunContext $x): self
    {
        $pairsTable = $x->t('pairs');
        $decisionsTable = $x->t('decisions');
        $nodes = array_map(
            static fn(array $r): string => Coerce::str($r['k']),
            $x->connection->fetchAll(
                sprintf('SELECT CAST(id AS text) AS k FROM (SELECT a AS id FROM %1$s WHERE tenant = :t1 AND run_id = :r1 UNION SELECT b FROM %1$s WHERE tenant = :t2 AND run_id = :r2 UNION SELECT a FROM %2$s WHERE tenant = :t3 UNION SELECT b FROM %2$s WHERE tenant = :t4) n ORDER BY id', $pairsTable, $decisionsTable),
                ['t1' => $x->tenantKey, 't2' => $x->tenantKey, 't3' => $x->tenantKey, 't4' => $x->tenantKey, 'r1' => $x->run, 'r2' => $x->run],
            ),
        );
        $rank = array_flip($nodes);
        $pairs = [];
        foreach ($x->connection->fetchAll(sprintf('SELECT CAST(a AS text) AS a, CAST(b AS text) AS b, probability AS p, verdict AS v, CAST(levels AS text) AS l FROM %s WHERE tenant = :t AND run_id = :r ORDER BY a, b', $pairsTable), ['t' => $x->tenantKey, 'r' => $x->run]) as $row) {
            $a = Coerce::str($row['a']);
            $b = Coerce::str($row['b']);
            $pairs[$a . "\x1f" . $b] = [$a, $b, Coerce::float($row['p']), Coerce::str($row['v']), Coerce::str($row['l'])];
        }
        [$applied, $suspended, $decisionStats] = (new DecisionReader($x))->read();

        return new self(
            $nodes,
            $rank,
            $pairs,
            array_filter($pairs, static fn(array $p): bool => isset($rank[$p[0]], $rank[$p[1]])),
            $applied,
            array_filter($applied, static fn(array $d): bool => isset($rank[$d[0]], $rank[$d[1]])),
            $suspended,
            $decisionStats,
        );
    }
}
