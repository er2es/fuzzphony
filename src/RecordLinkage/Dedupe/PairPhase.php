<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Definition\Dedupe;

/** @internal The P phase of a dedupe run: the candidate pairs from the block keys, one set-based statement. */
final readonly class PairPhase
{
    public function __construct(private RunContext $x) {}

    public function run(): void
    {
        $keys = $this->x->t('keys_' . $this->x->run);
        $cand = $this->x->t('cand_' . $this->x->run);
        $cap = $this->x->dedupe->blockCap;
        // no primary key while the pairs are inserted (the UNION already dedupes them); it is built once afterwards, about 20% faster at 10M pairs
        $this->x->connection->execute(sprintf(
            <<<'SQL'
                DROP TABLE IF EXISTS %s
                SQL,
            $cand,
        ));
        $this->x->connection->execute(sprintf(
            <<<'SQL'
                CREATE UNLOGGED TABLE %1$s (tenant text NOT NULL DEFAULT '', a %2$s NOT NULL, b %2$s NOT NULL)
                SQL,
            $cand,
            $this->x->type,
        ));
        $this->x->connection->transactional(function (Connection $c) use ($keys, $cand, $cap): void {
            $c->execute("SET LOCAL work_mem = '256MB'");
            $c->execute('SET LOCAL statement_timeout = 0');
            $c->execute(sprintf(
                <<<'SQL'
                    INSERT INTO %2$s (tenant, a, b)
                    WITH sizes AS (SELECT kind, key, count(*) AS n FROM %1$s GROUP BY kind, key HAVING count(*) >= 2),
                         subs AS (SELECT k.kind, k.key, k.sub FROM %1$s k JOIN sizes z ON z.kind = k.kind AND z.key = k.key
                                  WHERE z.n > %3$d AND k.sub <> '' GROUP BY k.kind, k.key, k.sub HAVING count(*) BETWEEN 2 AND %3$d)
                    SELECT :t, x.id, y.id FROM sizes z JOIN %1$s x ON x.kind = z.kind AND x.key = z.key
                      JOIN %1$s y ON y.kind = z.kind AND y.key = z.key AND x.id < y.id WHERE z.n <= %3$d
                    UNION
                    SELECT :u, x.id, y.id FROM subs z JOIN %1$s x ON x.kind = z.kind AND x.key = z.key AND x.sub = z.sub
                      JOIN %1$s y ON y.kind = z.kind AND y.key = z.key AND y.sub = z.sub AND x.id < y.id
                    SQL,
                $keys,
                $cand,
                $cap,
            ), ['t' => $this->x->tenantKey, 'u' => $this->x->tenantKey]);
            $c->execute(sprintf(
                <<<'SQL'
                    ALTER TABLE %s ADD PRIMARY KEY (tenant, a, b)
                    SQL,
                $cand,
            ));
        });
        $giant = $this->x->connection->fetchAll(sprintf(
            "SELECT count(DISTINCT (kind, key)) AS blocks, count(*) FILTER (WHERE n > %2\$d) AS skipped FROM (SELECT kind, key, sub, count(*) AS n FROM %1\$s k WHERE (kind, key) IN (SELECT kind, key FROM %1\$s GROUP BY kind, key HAVING count(*) > %2\$d) GROUP BY kind, key, sub) g",
            $keys,
            $cap,
        ))[0];
        $this->x->connection->execute(sprintf('ANALYZE %s', $cand));
        $this->x->cursor['cand'] = $this->x->count($cand);
        $this->x->stats['candidates'] = $this->x->cursor['cand'];
        $this->x->stats['giant_blocks'] = Coerce::int($giant['blocks']);
        $this->x->stats['giant_blocks_skipped'] = Coerce::int($giant['skipped']);
        $this->x->cursor['phase'] = 'score';
        $this->x->resetScoring();
        $this->x->dropParts(); // a partitioned scoring of earlier candidates
    }
}
