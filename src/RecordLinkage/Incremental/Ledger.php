<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Incremental;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\RecordLinkage\Store\LinkageTables;
use Fuzzphony\RecordLinkage\Store\PgArray;

/** @internal (experimental) The writes the review and erasure paths make into the incremental ledger (the tables exist only for a profile with dedupe.incremental). */
final class Ledger
{
    /**
     * Marks rows to be processed again by the next incremental cycle (a decision changed, a key came off the block list): fp NULL; a row without a ledger row gets one.
     *
     * @param list<string> $keys
     */
    public static function markDirty(Connection $c, LinkageTables $tables, string $tenantKey, array $keys): void
    {
        $c->execute(
            sprintf('INSERT INTO %s (tenant, id, fp) SELECT :t, %s, NULL FROM unnest(CAST(:k AS text[])) AS x ON CONFLICT (tenant, id) DO UPDATE SET fp = NULL', $tables->t('rows'), $tables->cast('x')),
            ['t' => $tenantKey, 'k' => PgArray::of($keys)],
        );
    }

    /** A key leaves the ledger and the membership log (an erasure: the log names rows, a forgotten one must not stay in it). */
    public static function forget(Connection $c, LinkageTables $tables, string $tenantKey, string $key): int
    {
        $k = ['t' => $tenantKey, 'k' => $key];

        return $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND id = %s', $tables->t('rows'), $tables->keyExpr('k')), $k)
            + $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND (id = %2$s OR other = %2$s)', $tables->t('membership_log'), $tables->keyExpr('k')), $k);
    }
}
