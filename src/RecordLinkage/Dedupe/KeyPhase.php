<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Store\PgArray;

/** @internal The K phase of a dedupe run: the block keys of every row, written in keyset batches with the cursor. */
final class KeyPhase
{
    public function __construct(private readonly RunContext $x) {}

    public function run(): void
    {
        $keys = $this->x->t('keys_' . $this->x->run);
        $this->x->connection->execute(sprintf("CREATE UNLOGGED TABLE IF NOT EXISTS %s (tenant text NOT NULL DEFAULT '', kind smallint NOT NULL, key text NOT NULL, sub text NOT NULL, id %s NOT NULL)", $keys, $this->x->type));
        if ($this->x->cursor['last'] === null) {
            $this->x->connection->execute(sprintf('TRUNCATE %s', $keys));
            $this->x->cursor['rows'] = 0;
            $this->x->cursor['keys'] = 0;
        }
        $blockKeys = new BlockKeys($this->x->profile, $this->x->pack);
        while (true) {
            $params = ['e' => $this->x->tenantKey] + $this->x->erasureParams + $this->x->tenantParams('t');
            $after = '';
            if ($this->x->cursor['last'] !== null) {
                $after = sprintf(' AND s.id > CAST(:last AS %s)', $this->x->type);
                $params['last'] = Coerce::str($this->x->cursor['last']);
            }
            $rows = $this->x->connection->fetchAll(sprintf(
                'SELECT %s FROM %s s WHERE %s%s AND NOT EXISTS (SELECT 1 FROM %s e WHERE e.tenant = :e AND e.digest = %s) ORDER BY s.id LIMIT %d',
                $this->x->select,
                $this->x->names->sidecar($this->x->index),
                $this->x->tenantWhere('s.', 't'),
                $after,
                $this->x->t('erased'),
                Fingerprint::digestSql($this->x->erasureSalt, 'CAST(:e AS text)', 'CAST(s.id AS text)'),
                $this->x->options->batch,
            ), $params);
            if ($rows === []) {
                break;
            }
            $kinds = $texts = $subs = $ids = [];
            foreach ($rows as $row) {
                [$values, $alt] = $this->x->record($row, '');
                foreach ($blockKeys->of($values, $alt) as [$kind, $key, $sub]) {
                    $kinds[] = $kind;
                    $texts[] = $key;
                    $subs[] = $sub;
                    $ids[] = Coerce::str($row['k']);
                }
            }
            $this->x->cursor['last'] = Coerce::str($rows[count($rows) - 1]['k']);
            $this->x->cursor['rows'] = Coerce::int($this->x->cursor['rows']) + count($rows);
            $this->x->cursor['keys'] = Coerce::int($this->x->cursor['keys']) + count($ids);
            $this->x->connection->transactional(function (Connection $c) use ($keys, $kinds, $texts, $subs, $ids): void {
                if ($ids !== []) {
                    $c->execute(
                        sprintf('INSERT INTO %s (tenant, kind, key, sub, id) SELECT :t, x.k, x.y, x.s, CAST(x.i AS %s) FROM unnest(CAST(:k AS smallint[]), CAST(:y AS text[]), CAST(:s AS text[]), CAST(:i AS text[])) AS x(k, y, s, i)', $keys, $this->x->type),
                        ['t' => $this->x->tenantKey, 'k' => PgArray::of($kinds), 'y' => PgArray::of($texts), 's' => PgArray::of($subs), 'i' => PgArray::of($ids)],
                    );
                }
                $this->x->saveCursor($c);
            });
            $this->x->tick('keys', Coerce::int($this->x->cursor['rows']));
        }
        $this->x->connection->execute(sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (kind, key, sub)', $this->x->names->linkageDedupeName($this->x->profile->name, 'keys_' . $this->x->run . '_k'), $keys));
        $this->x->connection->execute(sprintf('ANALYZE %s', $keys));
        $this->x->stats['rows'] = $this->x->cursor['rows'];
        $this->x->stats['keys'] = $this->x->cursor['keys'];
        $this->x->cursor = ['phase' => 'pairs', 'rows' => $this->x->cursor['rows'], 'keys' => $this->x->cursor['keys'], 'rules' => $this->x->cursor['rules'] ?? null];
    }
}
