<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Active;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Scoring\LevelCodec;
use Fuzzphony\RecordLinkage\Store\LinkageTables;

/**
 * @internal (experimental) The reads behind active learning, of one profile and tenant: the undecided pairs of the last completed run worth a
 * label, and the decisions as training examples (levels and label, no keys).
 */
final readonly class ActiveQueries
{
    public function __construct(
        private Connection $read,
        private LinkageTables $tables,
        private string $tenantKey,
    ) {}

    /**
     * The undecided pairs of the last done run nearest to a threshold (at most NextLabels::POOL), as NextLabels::select() takes them.
     *
     * @return list<array{a: string, b: string, p: float, levels: string, version: ?int}>
     */
    public function candidates(float $match, float $review): array
    {
        $lm = NextLabels::logit($match);
        $lr = NextLabels::logit($review);
        $rows = $this->read->fetchAll(sprintf(
            'SELECT CAST(p.a AS text) AS a, CAST(p.b AS text) AS b, p.probability, CAST(p.levels AS text) AS l, p.weights_version
             FROM %1$s p WHERE p.tenant = :t AND p.run_id = (SELECT max(run_id) FROM %2$s WHERE tenant = :u AND status = \'done\')
               AND NOT EXISTS (SELECT 1 FROM %3$s d WHERE d.tenant = p.tenant AND d.a = p.a AND d.b = p.b)
             ORDER BY least(abs(ln(greatest(p.probability, 1e-9)::float8 / greatest(1 - p.probability, 1e-9)::float8) - CAST(:lm AS float8)), abs(ln(greatest(p.probability, 1e-9)::float8 / greatest(1 - p.probability, 1e-9)::float8) - CAST(:lr AS float8))), p.a, p.b
             LIMIT %4$d',
            $this->tables->t('pairs'),
            $this->tables->t('runs'),
            $this->tables->t('decisions'),
            NextLabels::POOL,
        ), ['t' => $this->tenantKey, 'u' => $this->tenantKey, 'lm' => $lm, 'lr' => $lr]);

        return array_map(static fn(array $r): array => [
            'a' => Coerce::str($r['a']), 'b' => Coerce::str($r['b']), 'p' => Coerce::float($r['probability']), 'levels' => Coerce::str($r['l']),
            'version' => $r['weights_version'] === null ? null : Coerce::int($r['weights_version']),
        ], $rows);
    }

    /**
     * The decisions of the tenant that carry the levels the reviewer saw (an orphaned decision, one whose row is gone, is left out).
     *
     * @return list<Label>
     */
    public function labels(): array
    {
        $rows = $this->read->fetchAll(sprintf(
            'SELECT decision_id, decision, CAST(levels AS text) AS l, weights_version FROM %s WHERE tenant = :t AND levels IS NOT NULL AND orphan_since IS NULL ORDER BY decision_id',
            $this->tables->t('decisions'),
        ), ['t' => $this->tenantKey]);

        return array_map(static fn(array $r): Label => new Label(Coerce::int($r['decision_id']), LevelCodec::decode(Coerce::str($r['l'])), $r['decision'] === 's', $r['weights_version'] === null ? null : Coerce::int($r['weights_version'])), $rows);
    }
}
