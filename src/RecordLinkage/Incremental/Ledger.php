<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Incremental;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\RecordLinkage\Store\LinkageTables;
use Fuzzphony\RecordLinkage\Store\PgArray;

/** @internal (experimental) The writes the review and erasure paths make into the incremental ledger (the tables exist only for a profile with dedupe.incremental). */
final class Ledger
{
    /** Failures in a row that still make the pause longer: 2^12 - 1 seconds, a little over an hour. */
    private const int MAX_FAILURES = 13;

    /** The pause after the failures counted in fp_version (SQL, seconds): none after the first one, then 1, 3, 7, 15 … */
    public const string PAUSE = 'power(2, -1 - fp_version) - 1';

    /**
     * Marks rows to be processed again by the next incremental cycle (a decision changed, a key came off the block list): fp NULL; a row without a ledger row gets one.
     * Failures counted before (markFailed) are forgotten.
     *
     * @param list<string> $keys
     */
    public static function markDirty(Connection $c, LinkageTables $tables, string $tenantKey, array $keys): void
    {
        $c->execute(
            sprintf('INSERT INTO %s (tenant, id, fp) SELECT :t, %s, NULL FROM unnest(CAST(:k AS text[])) AS x ON CONFLICT (tenant, id) DO UPDATE SET fp = NULL, fp_version = EXCLUDED.fp_version', $tables->t('rows'), $tables->cast('x')),
            ['t' => $tenantKey, 'k' => PgArray::of($keys)],
        );
    }

    /**
     * Marks a row whose event failed: dirty, tried again after PAUSE. Without a fingerprint fp_version has nothing to describe, so below zero it counts the
     * failures in a row, and seen_at is the last try.
     */
    public static function markFailed(Connection $c, LinkageTables $tables, string $tenantKey, string $key): void
    {
        $c->execute(
            sprintf('INSERT INTO %1$s AS r (tenant, id, fp, fp_version) VALUES (:t, %2$s, NULL, -1) ON CONFLICT (tenant, id) DO UPDATE SET fp = NULL, fp_version = greatest(least(r.fp_version, 0) - 1, -%3$d), seen_at = now()', $tables->t('rows'), $tables->keyExpr('k'), self::MAX_FAILURES),
            ['t' => $tenantKey, 'k' => $key],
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
