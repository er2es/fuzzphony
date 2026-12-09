<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Privacy;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\EngineFailure;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\Types;
use Fuzzphony\Engine\Postgres\Sql\FilterCompiler;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Dedupe\Fingerprint;
use Fuzzphony\RecordLinkage\Dedupe\RowFingerprints;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Doctor\DecisionDoctor;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Review\AuditChain;
use Fuzzphony\RecordLinkage\Store\PgArray;
use Fuzzphony\RecordLinkage\Weights\Weights;

/**
 * @internal (experimental) The operator side of linkage data protection, as system on the admin connection (the commands and the
 * worker's PurgeJob): tenant offboarding, the retention purge (GDPR spec 6.1), the erasure-log export and import for backup restores
 * (3.4) and the audit chain's verification and anchor (4.3). Everything per profile with `dedupe:` and per tenant key.
 *
 * The purge, per profile and tenant, in ONE transaction under the mutation lock: marks decisions whose row is gone (orphan_since) and
 * clears the mark of those whose row is back; deletes orphan decisions past orphan_decisions_days and decisions past decisions_days
 * (one `purge` audit row each, with the keys: the rows are gone, not erased), review entries and cluster members of runs that finished
 * past review_days / clusters_days, and the oldest audit rows past audit_days (a prefix of the chain, so the rest still verifies); one
 * subject-less `purge` audit row when anything but decisions went. At most max_rows per table and call; counts only, never a key.
 */
final readonly class LinkagePrivacy
{
    public const string FORMAT = 'fuzzphony-linkage-erased';
    public const int VERSION = 1;
    /**
     * Orphans are marked only while the index holds at least this share of the rows of the last completed dedupe run: an empty or
     * rebuilding sidecar must not turn every decision into an orphan that the purge deletes 30 days later (GDPR review M5).
     */
    public const float ORPHAN_GUARD = 0.5;
    private const int MAX_TENANT = 200;

    private Names $names;

    public function __construct(
        private Fuzzphony $fuzzphony,
        private Connection $connection,
        private ProfileRegistry $profiles,
        private Retention $retention = new Retention(),
        private Pepper $pepper = new Pepper(),
    ) {
        $engine = $fuzzphony->engine();
        if (!$engine instanceof PostgresEngine) {
            throw new InvalidConfiguration(sprintf('Record linkage needs the PostgreSQL engine, got %s.', $engine::class));
        }
        $this->names = $engine->names();
    }

    public function retention(): Retention
    {
        return $this->retention;
    }

    public function pepper(): Pepper
    {
        return $this->pepper;
    }

    /** @return list<ProfileDefinition> the profiles with dedupe (and their tables) */
    public function dedupeProfiles(?string $only = null): array
    {
        $out = [];
        foreach ($only === null ? $this->profiles->all() : [$this->profiles->get($only)] as $profile) {
            if ($profile->dedupe === null) {
                if ($only !== null) {
                    throw new InvalidQuery(sprintf('Linkage profile "%s" has no dedupe: add `dedupe: true` (or a map) to the profile.', $profile->name));
                }
                continue;
            }
            $out[] = $profile;
        }

        return $out;
    }

    /** The stored tenant key of a tenant given on the command line (null on an index without tenant scoping). */
    public function tenantKey(ProfileDefinition $profile, ?string $tenant): string
    {
        $index = $this->index($profile);
        if ($index->tenant === null) {
            if ($tenant !== null) {
                throw InvalidQuery::unexpectedTenant($index->name);
            }

            return '';
        }
        if ($tenant === null) {
            throw InvalidQuery::missingTenant($index->name);
        }
        $value = $index->filter($index->tenant)->type->normalize($tenant, $index->tenant);

        return Weights::tenantKey(is_int($value) || is_string($value) ? $value : Coerce::str($value));
    }

    public function erasure(ProfileDefinition $profile, string $tenantKey): Erasure
    {
        $dedupe = $this->dedupe($profile);
        $index = $this->index($profile);
        $fingerprints = new RowFingerprints($this->names, $profile, $index, PackLoader::load($profile->locales, $this->profiles->localePaths(), $this->profiles->gazetteerPaths()), DecisionDoctor::tenant($tenantKey));

        return new Erasure($this->connection, $this->names, $profile, $dedupe, $index, $fingerprints, $tenantKey, $this->pepper);
    }

    /** @return list<string> the tenant keys with linkage rows of the profile (decisions, audit, review, members or the block list) */
    public function tenants(ProfileDefinition $profile): array
    {
        $t = fn(string $o): string => $this->names->linkageDedupe($profile->name, $o);
        if ($this->connection->fetchValue('SELECT to_regclass(:t) IS NOT NULL', ['t' => $t('erased')]) !== true) {
            return [];
        }

        return array_map(static fn(array $r): string => Coerce::str($r['tenant']), $this->connection->fetchAll(sprintf(
            'SELECT tenant FROM %s UNION SELECT tenant FROM %s UNION SELECT tenant FROM %s UNION SELECT tenant FROM %s UNION SELECT tenant FROM %s ORDER BY 1',
            $t('decisions'),
            $t('decision_log'),
            $t('review'),
            $t('clusters'),
            $t('erased'),
        )));
    }

    // ------------------------------------------------------------------------------------------------------------------ retention

    /**
     * @return list<array{profile: string, tenant: string, counts: array<string, int>}> what was (or, dry, would be) purged, per profile and tenant
     */
    public function purge(?string $only = null, bool $dryRun = false): array
    {
        return EngineFailure::around('linkage purge', fn(): array => $this->purgeGuarded($only, $dryRun), 'Check the database connection and the linkage tables (fuzzphony:schema --apply, fuzzphony:doctor).');
    }

    /**
     * @return list<array{profile: string, tenant: string, counts: array<string, int>}> what was (or, dry, would be) purged, per profile and tenant
     */
    private function purgeGuarded(?string $only = null, bool $dryRun = false): array
    {
        $out = [];
        foreach ($this->dedupeProfiles($only) as $profile) {
            foreach ($this->tenants($profile) as $tenantKey) {
                $counts = $this->purgeTenant($profile, $tenantKey, $dryRun);
                if (array_sum($counts) > 0) {
                    $out[] = ['profile' => $profile->name, 'tenant' => $tenantKey, 'counts' => $counts];
                }
            }
        }

        return $out;
    }

    /** @return array<string, int> */
    private function purgeTenant(ProfileDefinition $profile, string $tenantKey, bool $dryRun): array
    {
        $dedupe = $this->dedupe($profile);
        $index = $this->index($profile);
        $fp = new RowFingerprints($this->names, $profile, $index, PackLoader::load($profile->locales, $this->profiles->localePaths(), $this->profiles->gazetteerPaths()), DecisionDoctor::tenant($tenantKey));
        $t = fn(string $o): string => $this->names->linkageDedupe($profile->name, $o);
        $r = $this->retention;
        $work = function (Connection $c) use ($profile, $dedupe, $index, $fp, $t, $r, $tenantKey): array {
            $c->fetchValue('SELECT pg_advisory_xact_lock(hashtextextended(:k, 0))', ['k' => DedupeRun::mutationLock($this->names, $profile->name, $tenantKey)]);
            $tk = ['t' => $tenantKey];
            $keyType = $index->hasCompositeKey() ? 'text' : Types::id($index->idType);
            $counts = ['orphans_marked' => 0, 'orphan_decisions' => 0, 'decisions' => 0, 'review' => 0, 'clusters' => 0, 'audit' => 0, 'membership' => 0, 'orphan_guard' => 0];
            $guarded = $r->orphanDecisionDays !== null && $this->orphanGuard($c, $profile, $tenantKey);
            $counts['orphan_guard'] = $guarded ? 1 : 0;
            if ($r->orphanDecisionDays !== null && !$guarded) {
                $orphan = sprintf('SELECT d2.a, d2.b, (fa.fp IS NULL OR fb.fp IS NULL) AS gone FROM %s d2 LEFT JOIN LATERAL (%s) fa ON true LEFT JOIN LATERAL (%s) fb ON true WHERE d2.tenant = :t', $t('decisions'), $fp->sql('d2.a', 'fa'), $fp->sql('d2.b', 'fb'));
                $params = $tk + $fp->params('fa', $tenantKey) + $fp->params('fb', $tenantKey);
                $counts['orphans_marked'] = $c->execute(sprintf('UPDATE %s d SET orphan_since = now() FROM (%s) o WHERE d.tenant = :t AND d.a = o.a AND d.b = o.b AND o.gone AND d.orphan_since IS NULL', $t('decisions'), $orphan), $params);
                $c->execute(sprintf('UPDATE %s d SET orphan_since = NULL FROM (%s) o WHERE d.tenant = :t AND d.a = o.a AND d.b = o.b AND NOT o.gone AND d.orphan_since IS NOT NULL', $t('decisions'), $orphan), $params);
                $counts['orphan_decisions'] = $this->purgeDecisions($c, $t, $dedupe, $tenantKey, $keyType, sprintf('orphan_since < now() - make_interval(days => %d)', $r->orphanDecisionDays));
            }
            if ($r->decisionDays !== null) {
                $counts['decisions'] = $this->purgeDecisions($c, $t, $dedupe, $tenantKey, $keyType, sprintf('decided_at < now() - make_interval(days => %d)', $r->decisionDays));
            }
            $oldRuns = static fn(int $days): string => sprintf("run_id IN (SELECT run_id FROM %s WHERE tenant = :u AND status = 'done' AND finished_at < now() - make_interval(days => %d))", $t('runs'), $days);
            if ($r->reviewDays !== null) {
                // never the open queue of the last completed run (dedupe not run for a while is a doctor warning, not a silent loss)
                $counts['review'] = $c->execute(sprintf("DELETE FROM %1\$s WHERE tenant = :t AND (a, b) IN (SELECT a, b FROM %1\$s WHERE tenant = :t2 AND %2\$s AND run_id <> coalesce((SELECT max(run_id) FROM %4\$s WHERE tenant = :u2 AND status = 'done'), 0) LIMIT %3\$d)", $t('review'), $oldRuns($r->reviewDays), $r->maxRows, $t('runs')), $tk + ['t2' => $tenantKey, 'u' => $tenantKey, 'u2' => $tenantKey]);
            }
            if ($r->clusterDays !== null) {
                $counts['clusters'] = $c->execute(sprintf('DELETE FROM %1$s WHERE tenant = :t AND id IN (SELECT id FROM %1$s WHERE tenant = :t2 AND %2$s LIMIT %3$d)', $t('clusters'), $oldRuns($r->clusterDays), $r->maxRows), $tk + ['t2' => $tenantKey, 'u' => $tenantKey]);
            }
            if ($r->membershipDays !== null && $this->connection->fetchValue('SELECT to_regclass(:t) IS NOT NULL', ['t' => $t('membership_log')]) === true) {
                $counts['membership'] = $c->execute(sprintf('DELETE FROM %1$s WHERE tenant = :t AND seq IN (SELECT seq FROM %1$s WHERE tenant = :t2 AND at < now() - make_interval(days => %2$d) ORDER BY seq LIMIT %3$d)', $t('membership_log'), $r->membershipDays, $r->maxRows), $tk + ['t2' => $tenantKey]);
            }
            // a prefix of the chain only: every row up to the newest one past the cutoff
            $counts['audit'] = $c->execute(
                sprintf('DELETE FROM %1$s WHERE tenant = :t AND seq IN (SELECT seq FROM %1$s WHERE tenant = :t2 AND seq <= (SELECT max(seq) FROM %1$s WHERE tenant = :t3 AND at < now() - make_interval(days => %2$d)) ORDER BY seq LIMIT %3$d)', $t('decision_log'), $r->auditDays, $r->maxRows),
                $tk + ['t2' => $tenantKey, 't3' => $tenantKey],
            );
            if ($counts['review'] + $counts['clusters'] + $counts['membership'] + $counts['audit'] > 0) {
                AuditChain::append($c, $t('decision_log'), $dedupe->auditChain, $tenantKey, 'purge', null, null, $keyType, null, null, null, 'system:retention', 'worker', false);
            }

            return $counts;
        };
        if (!$dryRun) {
            return $this->connection->transactional($work);
        }
        try {
            $this->connection->transactional(static function (Connection $c) use ($work): void {
                throw new DryRun($work($c));
            });
        } catch (DryRun $rollback) {
            /** @var array<string, int> */
            return $rollback->result;
        }

    }

    /** Whether the orphan marking is held back: no completed run to compare with, or the index far below the last run's rows. */
    private function orphanGuard(Connection $c, ProfileDefinition $profile, string $tenantKey): bool
    {
        $last = $c->fetchValue(sprintf("SELECT CAST(stats->>'rows' AS bigint) FROM %s WHERE tenant = :t AND status = 'done' ORDER BY run_id DESC LIMIT 1", $this->names->linkageDedupe($profile->name, 'runs')), ['t' => $tenantKey]);
        if ($last === null) {
            return true;
        }
        $index = $this->index($profile);
        $tenant = DecisionDoctor::tenant($tenantKey);
        $where = $index->tenant === null || $tenant === null ? 'TRUE' : sprintf('s.%s = :tv', FilterCompiler::column($index->tenant));
        $now = Coerce::int($c->fetchValue(sprintf('SELECT count(*) FROM %s s WHERE %s', $this->names->sidecar($index), $where), $where === 'TRUE' ? [] : ['tv' => $tenant]));

        return $now < self::ORPHAN_GUARD * Coerce::int($last);
    }

    /** @param \Closure(string): string $t */
    private function purgeDecisions(Connection $c, \Closure $t, Dedupe $dedupe, string $tenantKey, string $keyType, string $condition): int
    {
        $rows = $c->fetchAll(sprintf('DELETE FROM %1$s WHERE tenant = :t AND (a, b) IN (SELECT a, b FROM %1$s WHERE tenant = :t2 AND %2$s ORDER BY a, b LIMIT %3$d) RETURNING CAST(a AS text) AS a, CAST(b AS text) AS b, decision, decision_id', $t('decisions'), $condition, $this->retention->maxRows), ['t' => $tenantKey, 't2' => $tenantKey]);
        foreach ($rows as $row) {
            AuditChain::append($c, $t('decision_log'), $dedupe->auditChain, $tenantKey, 'purge', Coerce::str($row['a']), Coerce::str($row['b']), $keyType, null, Coerce::str($row['decision']), Coerce::int($row['decision_id']), 'system:retention', 'worker', false);
        }

        return count($rows);
    }

    /**
     * Rows past a retention right now (the doctor's check; nothing is changed).
     *
     * @return array{audit: int, membership: int, orphan_decisions: int, review: int, stale_run: int, orphan_guard: int}
     */
    public function overdue(ProfileDefinition $profile, string $tenantKey): array
    {
        $t = fn(string $o): string => $this->names->linkageDedupe($profile->name, $o);
        $r = $this->retention;
        $tk = ['t' => $tenantKey];

        return [
            'audit' => Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE tenant = :t AND at < now() - make_interval(days => %d)', $t('decision_log'), $r->auditDays), $tk)),
            'membership' => $r->membershipDays === null || $this->connection->fetchValue('SELECT to_regclass(:t) IS NOT NULL', ['t' => $t('membership_log')]) !== true ? 0 : Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE tenant = :t AND at < now() - make_interval(days => %d)', $t('membership_log'), $r->membershipDays), $tk)),
            'orphan_decisions' => $r->orphanDecisionDays === null ? 0 : Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE tenant = :t AND orphan_since < now() - make_interval(days => %d)', $t('decisions'), $r->orphanDecisionDays), $tk)),
            'review' => $r->reviewDays === null ? 0 : Coerce::int($this->connection->fetchValue(sprintf("SELECT count(*) FROM %1\$s WHERE tenant = :t AND run_id IN (SELECT run_id FROM %2\$s WHERE tenant = :u AND status = 'done' AND finished_at < now() - make_interval(days => %3\$d)) AND run_id <> coalesce((SELECT max(run_id) FROM %2\$s WHERE tenant = :u2 AND status = 'done'), 0)", $t('review'), $t('runs'), $r->reviewDays), $tk + ['u' => $tenantKey, 'u2' => $tenantKey])),
            // the last completed run is older than the review retention: its queue is kept, but dedupe should run again
            'stale_run' => $r->reviewDays === null ? 0 : Coerce::int($this->connection->fetchValue(sprintf("SELECT count(*) FROM (SELECT finished_at FROM %s WHERE tenant = :t AND status = 'done' ORDER BY run_id DESC LIMIT 1) l WHERE l.finished_at < now() - make_interval(days => %d)", $t('runs'), $r->reviewDays), $tk)),
            'orphan_guard' => $r->orphanDecisionDays !== null && $this->orphanGuard($this->connection, $profile, $tenantKey) ? 1 : 0,
        ];
    }

    // ------------------------------------------------------------------------------------------------------------- erasure log

    /**
     * Writes the profile's block list (all tenants, or one) as versioned JSON lines: a header, one line per entry (tenant key, digest,
     * when, reason: no key, no actor) and a MAC line sha256(salt || sha256(every line before it)). The digests are not reversible
     * without the salt and the key; the MAC can only be made with the database's salt, so an edited, added or dropped line is refused
     * at import.
     *
     * @param resource $out
     *
     * @return int the entries written
     */
    public function export(ProfileDefinition $profile, ?string $tenantKey, $out): int
    {
        return EngineFailure::around('linkage export', fn(): int => $this->exportGuarded($profile, $tenantKey, $out), 'Check the database connection and the linkage tables (fuzzphony:schema --apply, fuzzphony:doctor).');
    }

    /**
     * Writes the profile's block list (all tenants, or one) as versioned JSON lines: a header, one line per entry (tenant key, digest,
     * when, reason: no key, no actor) and a MAC line sha256(salt || sha256(every line before it)). The digests are not reversible
     * without the salt and the key; the MAC can only be made with the database's salt, so an edited, added or dropped line is refused
     * at import.
     *
     * @param resource $out
     *
     * @return int the entries written
     */
    private function exportGuarded(ProfileDefinition $profile, ?string $tenantKey, $out): int
    {
        $this->pepper->assert($this->connection, $this->names);
        $t = $this->names->linkageDedupe($this->dedupeProfiles($profile->name)[0]->name, 'erased');
        $rows = $this->connection->fetchAll(
            sprintf("SELECT tenant, encode(digest, 'hex') AS digest, %s AS at, reason FROM %s%s ORDER BY tenant, at, digest", sprintf(AuditChain::AT, 'at'), $t, $tenantKey === null ? '' : ' WHERE tenant = :t'),
            $tenantKey === null ? [] : ['t' => $tenantKey],
        );
        $hash = hash_init('sha256');
        $write = static function (string $line) use ($out, $hash): void {
            hash_update($hash, $line . "\n");
            fwrite($out, $line . "\n");
        };
        $write(json_encode(['format' => self::FORMAT, 'version' => self::VERSION, 'profile' => $profile->name, 'tenant' => $tenantKey, 'entries' => count($rows)], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
        foreach ($rows as $row) {
            $write(json_encode(['tenant' => Coerce::str($row['tenant']), 'digest' => Coerce::str($row['digest']), 'at' => Coerce::str($row['at']), 'reason' => Coerce::str($row['reason'])], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
        }
        fwrite($out, json_encode(['mac' => $this->mac(hash_final($hash, true))], \JSON_THROW_ON_ERROR) . "\n");

        return count($rows);
    }

    /**
     * Re-applies an export after a restore: refuses a file that is not one of ours, of another profile or whose MAC does not verify
     * (before any write); lists every entry (keeping its `at`; listed_at = now, so a dedupe run that is running filters it at its swap),
     * then forgets every key still found in a linkage table whose digest is listed (the restored rows go, with a `forget` audit row), and
     * stores the database's current identity (the doctor's restore check is satisfied).
     *
     * @return array{entries: int, listed: int, keys: int}
     *
     * @throws InvalidQuery a file that is not a valid export of this profile
     */
    public function import(ProfileDefinition $profile, string $contents, string $actor): array
    {
        return EngineFailure::around('linkage import', fn(): array => $this->importGuarded($profile, $contents, $actor), 'Check the database connection and the linkage tables (fuzzphony:schema --apply, fuzzphony:doctor).');
    }

    /**
     * Re-applies an export after a restore: refuses a file that is not one of ours, of another profile or whose MAC does not verify
     * (before any write); lists every entry (keeping its `at`; listed_at = now, so a dedupe run that is running filters it at its swap),
     * then forgets every key still found in a linkage table whose digest is listed (the restored rows go, with a `forget` audit row), and
     * stores the database's current identity (the doctor's restore check is satisfied).
     *
     * @return array{entries: int, listed: int, keys: int}
     */
    private function importGuarded(ProfileDefinition $profile, string $contents, string $actor): array
    {
        $profile = $this->dedupeProfiles($profile->name)[0];
        $this->pepper->assert($this->connection, $this->names, true);
        $entries = $this->parse($profile, $contents);
        $t = fn(string $o): string => $this->names->linkageDedupe($profile->name, $o);
        $listed = 0;
        foreach (array_chunk($entries, 5000) as $chunk) {
            $listed += $this->connection->execute(
                sprintf("INSERT INTO %s (tenant, digest, at, actor, reason) SELECT x.t, decode(x.d, 'hex'), CAST(x.a AS timestamptz), :actor, x.r FROM unnest(CAST(:t AS text[]), CAST(:d AS text[]), CAST(:a AS text[]), CAST(:r AS text[])) AS x(t, d, a, r) ON CONFLICT (tenant, digest) DO NOTHING", $t('erased')),
                ['actor' => $actor, 't' => PgArray::of(array_column($chunk, 'tenant')), 'd' => PgArray::of(array_column($chunk, 'digest')), 'a' => PgArray::of(array_column($chunk, 'at')), 'r' => PgArray::of(array_column($chunk, 'reason'))],
            );
        }
        $keys = 0;
        foreach ($this->tenants($profile) as $tenantKey) {
            $erasure = $this->erasure($profile, $tenantKey);
            foreach ($this->listedKeys($profile, $tenantKey) as [$key, $reason]) {
                $erasure->forget($key, $reason, $actor, 'command');
                ++$keys;
            }
        }
        $this->connection->execute(
            sprintf("INSERT INTO %s (name, value) VALUES (:n, convert_to(%s, 'UTF8')) ON CONFLICT (name) DO UPDATE SET value = EXCLUDED.value", $this->names->linkageMeta(), DedupeSchema::identitySql($t('erased'))),
            ['n' => DedupeSchema::identityName($profile->name)],
        );

        return ['entries' => count($entries), 'listed' => $listed, 'keys' => $keys];
    }

    /**
     * The keys still present in a linkage table of the tenant whose digest is on the block list (one scan per table, one hash per row).
     *
     * @return list<array{string, string}> key, reason
     */
    public function listedKeys(ProfileDefinition $profile, string $tenantKey): array
    {
        $this->pepper->assert($this->connection, $this->names);
        $t = fn(string $o): string => $this->names->linkageDedupe($profile->name, $o);
        $salt = $this->pepper->salt($this->names);
        $union = [];
        $sources = [['clusters', 'id'], ['pairs', 'a'], ['pairs', 'b'], ['review', 'a'], ['review', 'b'], ['decisions', 'a'], ['decisions', 'b'], ['decision_log', 'a'], ['decision_log', 'b'], ['clusters_next', 'id'], ['review_next', 'a'], ['review_next', 'b']];
        foreach ([['rows', 'id'], ['rows_next', 'id'], ['membership_log', 'id'], ['membership_log', 'other'], ['golden_override', 'member']] as $optional) { // incremental and golden tables exist only when the profile uses them
            if ($this->connection->fetchValue('SELECT to_regclass(:t) IS NOT NULL', ['t' => $t($optional[0])]) === true) {
                $sources[] = $optional;
            }
        }
        $runIds = sprintf("SELECT run_id FROM %s WHERE tenant = :t", $t('runs'));
        $runs = $this->connection->fetchAll($runIds, ['t' => $tenantKey]); // the run-time tables of the tenant's runs (any status: a finished run's are dropped, a crashed one's hold keys)
        foreach ($runs as $run) {
            $id = Coerce::int($run['run_id']);
            foreach ([['keys_', 'id'], ['cand_', 'a'], ['cand_', 'b'], ['veto_', 'a'], ['veto_', 'b']] as [$prefix, $column]) {
                if ($this->connection->fetchValue('SELECT to_regclass(:t) IS NOT NULL', ['t' => $t($prefix . $id)]) === true) {
                    $sources[] = [$prefix . $id, $column, false];
                }
            }
        }
        foreach ($sources as $i => $source) {
            $union[] = sprintf('SELECT CAST(%s AS text) AS k FROM %s WHERE %s%s IS NOT NULL', $source[1], $t($source[0]), ($source[2] ?? true) ? sprintf('tenant = :t%d AND ', $i) : '', $source[1]);
        }
        $params = ['e' => $tenantKey, 'dt' => $tenantKey] + $this->pepper->params();
        foreach ($sources as $i => $source) {
            if ($source[2] ?? true) {
                $params['t' . $i] = $tenantKey;
            }
        }

        return array_map(static fn(array $r): array => [Coerce::str($r['k']), Coerce::str($r['reason'])], $this->connection->fetchAll(
            sprintf("SELECT DISTINCT x.k, e.reason FROM (%s) x JOIN %s e ON e.tenant = :e AND e.digest = %s ORDER BY 1", implode(' UNION ', $union), $t('erased'), Fingerprint::digestSql($salt, 'CAST(:dt AS text)', 'x.k')),
            $params,
        ));
    }

    /**
     * @return list<array{tenant: string, digest: string, at: string, reason: string}>
     */
    private function parse(ProfileDefinition $profile, string $contents): array
    {
        $lines = explode("\n", rtrim($contents, "\n"));
        $invalid = static fn(string $why): InvalidQuery => new InvalidQuery(sprintf('Not a valid erasure-log export: %s.', $why));
        if (count($lines) < 2) {
            throw $invalid('a header and a MAC line are needed');
        }
        $macLine = json_decode((string) array_pop($lines), true);
        $mac = is_array($macLine) && is_string($macLine['mac'] ?? null) ? $macLine['mac'] : throw $invalid('the last line is not the MAC');
        if (!hash_equals($this->mac(hash('sha256', implode("\n", $lines) . "\n", true)), $mac)) {
            throw $invalid('the MAC does not verify (the file was edited, or it comes from another database)');
        }
        $header = json_decode($lines[0], true);
        if (!is_array($header) || ($header['format'] ?? null) !== self::FORMAT || ($header['version'] ?? null) !== self::VERSION) {
            throw $invalid(sprintf('the header is not %s version %d', self::FORMAT, self::VERSION));
        }
        if (($header['profile'] ?? null) !== $profile->name) {
            throw $invalid(sprintf('it was exported for another profile, not "%s"', $profile->name));
        }
        $entries = [];
        foreach (array_slice($lines, 1) as $n => $line) {
            $e = json_decode($line, true);
            if (!is_array($e) || !is_string($e['tenant'] ?? null) || strlen($e['tenant']) > self::MAX_TENANT || !is_string($e['digest'] ?? null) || preg_match('/^[0-9a-f]{64}\z/', $e['digest']) !== 1
                || !is_string($e['at'] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/', $e['at']) !== 1 || !in_array($e['reason'] ?? null, Erasure::REASONS, true)) {
                throw $invalid(sprintf('entry %d is malformed', $n + 1));
            }
            $entries[] = ['tenant' => $e['tenant'], 'digest' => $e['digest'], 'at' => $e['at'], 'reason' => $e['reason']];
        }
        if (($header['entries'] ?? null) !== count($entries)) {
            throw $invalid('the entry count does not match the header');
        }

        return $entries;
    }

    /** sha256(salt || $digest) in the database: the salt never leaves it. */
    private function mac(string $digest): string
    {
        return Coerce::str($this->connection->fetchValue(sprintf("SELECT encode(sha256(%s || decode(:h, 'hex')), 'hex')", RowFingerprints::salt($this->names)), ['h' => bin2hex($digest)]));
    }

    // ------------------------------------------------------------------------------------------------------------------- audit

    /** @return array{checked: int, unchained: int, broken: ?int} */
    public function verifyAudit(ProfileDefinition $profile, string $tenantKey): array
    {
        return EngineFailure::around('linkage verifyAudit', fn(): array => $this->verifyAuditGuarded($profile, $tenantKey), 'Check the database connection and the linkage tables (fuzzphony:schema --apply, fuzzphony:doctor).');
    }

    /** @return array{checked: int, unchained: int, broken: ?int} */
    private function verifyAuditGuarded(ProfileDefinition $profile, string $tenantKey): array
    {
        return AuditChain::verify($this->connection, $this->names->linkageDedupe($this->dedupeProfiles($profile->name)[0]->name, 'decision_log'), $tenantKey);
    }

    /** @return array{seq: int, at: string, hash: ?string}|null the newest audit row: keep its hash outside the database (the anchor) */
    public function anchor(ProfileDefinition $profile, string $tenantKey): ?array
    {
        return EngineFailure::around('linkage anchor', fn(): ?array => $this->anchorGuarded($profile, $tenantKey), 'Check the database connection and the linkage tables (fuzzphony:schema --apply, fuzzphony:doctor).');
    }

    /** @return array{seq: int, at: string, hash: ?string}|null the newest audit row: keep its hash outside the database (the anchor) */
    private function anchorGuarded(ProfileDefinition $profile, string $tenantKey): ?array
    {
        $row = $this->connection->fetchAll(sprintf("SELECT seq, %s AS at, encode(row_hash, 'hex') AS hash FROM %s WHERE tenant = :t ORDER BY seq DESC LIMIT 1", sprintf(AuditChain::AT, 'at'), $this->names->linkageDedupe($this->dedupeProfiles($profile->name)[0]->name, 'decision_log')), ['t' => $tenantKey])[0] ?? null;

        return $row === null ? null : ['seq' => Coerce::int($row['seq']), 'at' => Coerce::str($row['at']), 'hash' => is_string($row['hash']) ? $row['hash'] : null];
    }

    /** Whether the anchor (seq and hash kept elsewhere) is still the row's hash and that row is still in the chain. */
    public function anchorHolds(ProfileDefinition $profile, string $tenantKey, int $seq, string $hash): bool
    {
        return EngineFailure::around('linkage anchorHolds', fn(): bool => $this->anchorHoldsGuarded($profile, $tenantKey, $seq, $hash), 'Check the database connection and the linkage tables (fuzzphony:schema --apply, fuzzphony:doctor).');
    }

    /** Whether the anchor (seq and hash kept elsewhere) is still the row's hash and that row is still in the chain. */
    private function anchorHoldsGuarded(ProfileDefinition $profile, string $tenantKey, int $seq, string $hash): bool
    {
        $stored = $this->connection->fetchValue(sprintf("SELECT encode(row_hash, 'hex') FROM %s WHERE tenant = :t AND seq = :s", $this->names->linkageDedupe($this->dedupeProfiles($profile->name)[0]->name, 'decision_log')), ['t' => $tenantKey, 's' => $seq]);

        return is_string($stored) && hash_equals($stored, strtolower($hash));
    }

    private function dedupe(ProfileDefinition $profile): Dedupe
    {
        return $profile->dedupe ?? throw new InvalidQuery(sprintf('Linkage profile "%s" has no dedupe: add `dedupe: true` (or a map) to the profile.', $profile->name));
    }

    private function index(ProfileDefinition $profile): IndexDefinition
    {
        return $this->fuzzphony->definition($profile->index);
    }

}
