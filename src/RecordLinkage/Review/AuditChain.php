<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Review;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Support\Coerce;

/**
 * @internal (experimental) The decision audit log (GDPR spec 4): one row per decide, undo, suspend, forget, unforget and purge with who, when, via what, the decision and the
 * state before it, never the note (only whether there was one) and never a value. The subject is a digest sha256(nonce || tenant || a || b)
 * that stays verifiable after a later erasure redacts the keys and the nonce. With `audit_chain` (default on) every row carries
 *
 *   row_hash = sha256(prev_hash || tenant || seq || at || action || decision || previous || actor || via || has_note || subject_digest)
 *
 * (fields joined by 0x1f, NULL as an empty field, `at` as UTC ISO-8601 with microseconds), prev_hash being the row_hash of the tenant's
 * previous row (NULL when that row has none). Rows are appended under the per-(profile, tenant) mutation lock, so the chain is a line.
 * verify() finds the first row an edit outside this code path broke, also a subject (a, b) that does not match its digest and nonce (a row without a hash while the chain is on counts as unchained: the
 * doctor warns; the worker role cannot update the hash of an audit row). A DBA who rewrites the whole chain or deletes its newest rows is
 * caught only by an anchor kept elsewhere: `fuzzphony:linkage:audit --anchor` prints the latest row hash. A retention purge deletes the
 * oldest rows only (a prefix of the chain): the rest still verifies from its first row.
 */
final class AuditChain
{
    public const string AT = "to_char(%s AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"')";

    public static function subjectDigest(string $nonce, string $tenantKey, string $a, string $b): string
    {
        return hash('sha256', $nonce . $tenantKey . "\x1f" . $a . "\x1f" . $b, true);
    }

    public static function rowHash(?string $prev, string $tenantKey, int $seq, string $at, string $action, ?string $decision, ?string $previous, string $actor, string $via, bool $hasNote, string $digest): string
    {
        return hash('sha256', implode("\x1f", [$prev ?? '', $tenantKey, (string) $seq, $at, $action, $decision ?? '', $previous ?? '', $actor, $via, $hasNote ? '1' : '0', $digest]), true);
    }

    /**
     * Appends one row (inside the caller's transaction, which holds the mutation lock), complete with its hash.
     *
     * @return int the row's seq
     */
    public static function append(Connection $c, string $table, bool $chain, string $tenantKey, string $action, ?string $a, ?string $b, string $keyType, ?string $decision, ?string $previous, ?int $decisionId, string $actor, string $via, bool $hasNote): int
    {
        // a row without a subject (forget, unforget, purge) keeps no nonce: its digest links to nothing from the start
        $nonce = random_bytes(16);
        $keep = $a !== null || $b !== null;
        $digest = self::subjectDigest($nonce, $tenantKey, $a ?? '', $b ?? '');
        // the number and the time first, so the row is inserted complete with its hash (nobody needs to UPDATE an audit row)
        $row = $c->fetchAll(sprintf("SELECT nextval(pg_get_serial_sequence(:tbl, 'seq')) AS seq, %s AS at", sprintf(self::AT, 'now()')), ['tbl' => $table])[0];
        $seq = Coerce::int($row['seq']);
        $at = Coerce::str($row['at']);
        $prev = $hash = null;
        if ($chain) {
            $last = $c->fetchValue(sprintf("SELECT encode(row_hash, 'hex') FROM %s WHERE tenant = :t ORDER BY seq DESC LIMIT 1", $table), ['t' => $tenantKey]);
            $prev = is_string($last) ? $last : null;
            $hash = bin2hex(self::rowHash($prev === null ? null : (string) hex2bin($prev), $tenantKey, $seq, $at, $action, $decision, $previous, $actor, $via, $hasNote, $digest));
        }
        $c->execute(
            sprintf("INSERT INTO %s (tenant, seq, at, action, a, b, decision, previous, decision_id, actor, via, has_note, nonce, subject_digest, prev_hash, row_hash) VALUES (:t, :seq, CAST(:at AS timestamptz), :action, CAST(:a AS %s), CAST(:b AS %s), :d, :p, :id, :actor, :via, :note, decode(:nonce, 'hex'), decode(:digest, 'hex'), decode(:prev, 'hex'), decode(:hash, 'hex'))", $table, $keyType, $keyType),
            ['t' => $tenantKey, 'seq' => $seq, 'at' => $at, 'action' => $action, 'a' => $a, 'b' => $b, 'd' => $decision, 'p' => $previous, 'id' => $decisionId, 'actor' => $actor, 'via' => $via, 'note' => $hasNote, 'nonce' => $keep ? bin2hex($nonce) : null, 'digest' => bin2hex($digest), 'prev' => $prev, 'hash' => $hash],
        );

        return $seq;
    }

    /**
     * Redacts every audit row naming the key (GDPR spec 4.2): the keys, the nonce and the decision id become NULL; action, actor, time,
     * decision and the subject digest stay, so the chain still verifies and the digest links to nobody. Inside the caller's transaction.
     *
     * @param string                     $keyA   an SQL expression of the key column's type (a bound parameter)
     * @param string                     $keyB   the same with its own parameter (PDO binds each name once)
     * @param array<string, scalar|null> $params
     *
     * @return int the rows redacted
     */
    public static function redact(Connection $c, string $table, string $tenantKey, string $keyA, string $keyB, array $params): int
    {
        return $c->execute(sprintf('UPDATE %s SET a = NULL, b = NULL, nonce = NULL, decision_id = NULL WHERE tenant = :rt AND (a = %s OR b = %s)', $table, $keyA, $keyB), ['rt' => $tenantKey] + $params);
    }

    /**
     * Checks the tenant's chain (the last $last rows, null = all): the first row whose row_hash does not match its content, or whose
     * prev_hash is not its predecessor's row_hash. Rows written with the chain off (no row_hash) are skipped.
     *
     * @return array{checked: int, unchained: int, broken: ?int} broken = the seq of the first broken row
     */
    public static function verify(Connection $c, string $table, string $tenantKey, ?int $last = null): array
    {
        $sql = sprintf(
            "SELECT seq, %s AS at, action, decision, previous, actor, via, has_note, encode(subject_digest, 'hex') AS digest, encode(nonce, 'hex') AS nonce, CAST(a AS text) AS a, CAST(b AS text) AS b, encode(prev_hash, 'hex') AS prev, encode(row_hash, 'hex') AS hash FROM %s WHERE tenant = :t ORDER BY seq DESC%s",
            sprintf(self::AT, 'at'),
            $table,
            $last === null ? '' : sprintf(' LIMIT %d', max(1, $last)),
        );
        $rows = array_reverse($c->fetchAll($sql, ['t' => $tenantKey]));
        $checked = $unchained = 0;
        $expected = false; // false = the predecessor is outside the window: its link cannot be checked
        foreach ($rows as $row) {
            $hash = is_string($row['hash']) ? $row['hash'] : null;
            $prev = is_string($row['prev']) ? $row['prev'] : null;
            if ($hash === null) {
                ++$unchained;
                $expected = null;
                continue;
            }
            ++$checked;
            $seq = Coerce::int($row['seq']);
            $computed = bin2hex(self::rowHash(
                $prev === null ? null : (string) hex2bin($prev),
                $tenantKey,
                $seq,
                Coerce::str($row['at']),
                Coerce::str($row['action']),
                is_string($row['decision']) ? $row['decision'] : null,
                is_string($row['previous']) ? $row['previous'] : null,
                Coerce::str($row['actor']),
                Coerce::str($row['via']),
                $row['has_note'] === true,
                (string) hex2bin(Coerce::str($row['digest'])),
            ));
            // the subject: with a nonce the digest must be the one of (nonce, tenant, a, b); without one (redacted, or a row without a
            // subject) no key may be there: a rewritten or swapped subject breaks the row like an edited hash (GDPR review M1)
            $nonce = is_string($row['nonce']) ? $row['nonce'] : null;
            $a = is_string($row['a']) ? $row['a'] : null;
            $b = is_string($row['b']) ? $row['b'] : null;
            $subject = $nonce === null
                ? $a === null && $b === null
                : hash_equals(Coerce::str($row['digest']), bin2hex(self::subjectDigest((string) hex2bin($nonce), $tenantKey, $a ?? '', $b ?? '')));
            if (!$subject || !hash_equals($computed, $hash) || ($expected !== false && $expected !== $prev)) {
                return ['checked' => $checked, 'unchained' => $unchained, 'broken' => $seq];
            }
            $expected = $hash;
        }

        return ['checked' => $checked, 'unchained' => $unchained, 'broken' => null];
    }
}
