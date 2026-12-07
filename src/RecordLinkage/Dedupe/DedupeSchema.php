<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Schema\SchemaPlan;
use Fuzzphony\Core\Schema\Statement;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\Types;
use Fuzzphony\Engine\Postgres\Sql\Sql;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;

/**
 * @internal (experimental) The record-linkage objects of fuzzphony:schema: the weights table, the install's fingerprint salt and, per
 * profile with `dedupe:`, its dedupe tables (spec 6 with the 1.1.0 hooks of the incremental and GDPR specs, section 10):
 *
 *   __runs          one row per batch run (kind, watermark, weights version, status, cursor, stats)
 *   __pairs         the scored pairs of a run (edges P >= review, vetoes P < veto) with levels, weights_version and origin
 *   __clusters      the members of the clusters of the last completed run (fingerprint per row); cluster_id from __cluster_seq
 *   __cluster_ids   every cluster id ever issued: status (active, gone, merged) and successor
 *   __review        the open review pairs of the last completed run (review band, guard-cut edges, suspended decisions)
 *   __decisions     the human decisions (never touched by a run), with what the reviewer saw and both fingerprints
 *   __decision_log  the append-only, hash-chained audit of decide, undo, suspend, forget, unforget and purge (keys redacted on erasure)
 *   __erased        the erasure block list (digest of tenant and key; listed_at = when this database got the entry): a run never takes a
 *                   listed key in; the meta row erased_identity:<profile> keeps the identity of the database it lives in (restore check)
 *   __clusters_next, __review_next  UNLOGGED: what a run builds before the swap
 *
 * `tenant` (Weights::tenantKey(), '' without tenant scoping) leads every primary key and index; member keys are typed like the sidecar's id.
 */
final class DedupeSchema
{
    /** @return SchemaPlan the weights table, the salt and the dedupe tables of every profile that declares dedupe */
    public static function plan(Names $names, ProfileRegistry $profiles, Fuzzphony $fuzzphony, ?Pepper $pepper = null): SchemaPlan
    {
        $plan = WeightsStore::schema($names)->merge(self::meta($names, $pepper));
        foreach ($profiles->all() as $profile) {
            if ($profile->dedupe !== null) {
                $plan = $plan->merge(self::tables($names, $profile, $fuzzphony->definition($profile->index)));
            }
        }

        return $plan;
    }

    /** @param Pepper|null $pepper the application's pepper: its check value is stored by the admin that applies the schema (GDPR review M3b); without one the first dedupe run or forget stores it */
    public static function meta(Names $names, ?Pepper $pepper = null): SchemaPlan
    {
        $meta = $names->linkageMeta();

        return new SchemaPlan([
            new Statement(sprintf('CREATE TABLE IF NOT EXISTS %s (name text PRIMARY KEY, value bytea NOT NULL)', $meta), 'Create the record-linkage meta table (the fingerprint salt)'),
            // 32 random bytes from the server's strong random source (two v4 UUIDs, gen_random_uuid() is core since PostgreSQL 13), never printed
            new Statement(sprintf("INSERT INTO %s (name, value) VALUES ('salt', decode(replace(CAST(gen_random_uuid() AS text) || CAST(gen_random_uuid() AS text), '-', ''), 'hex')) ON CONFLICT (name) DO NOTHING", $meta), 'Create the install-wide fingerprint salt once'),
            ...($pepper === null ? [] : [$pepper->checkStatement($names)]),
        ]);
    }

    public static function tables(Names $names, ProfileDefinition $profile, IndexDefinition $index): SchemaPlan
    {
        $t = static fn(string $object): string => $names->linkageDedupe($profile->name, $object);
        $i = static fn(string $object): string => $names->linkageDedupeName($profile->name, $object);
        $key = Types::idColumn($index);
        $sql = [
            [sprintf('CREATE SEQUENCE IF NOT EXISTS %s AS bigint', $t('cluster_seq')), 'cluster ids'],
            [<<<SQL
                CREATE TABLE IF NOT EXISTS {$t('runs')} (
                  tenant text NOT NULL DEFAULT '', run_id bigint GENERATED ALWAYS AS IDENTITY, kind text NOT NULL DEFAULT 'batch',
                  weights_version int, watermark timestamptz, started_at timestamptz NOT NULL DEFAULT now(), finished_at timestamptz,
                  status text NOT NULL DEFAULT 'running', cursor jsonb NOT NULL DEFAULT '{}', stats jsonb NOT NULL DEFAULT '{}',
                  PRIMARY KEY (tenant, run_id)
                )
                SQL, 'runs'],
            [<<<SQL
                CREATE TABLE IF NOT EXISTS {$t('pairs')} (
                  tenant text NOT NULL DEFAULT '', a {$key} NOT NULL, b {$key} NOT NULL, run_id bigint NOT NULL, probability real NOT NULL,
                  verdict char(1) NOT NULL, levels smallint[] NOT NULL, weights_version int NOT NULL, origin char(1) NOT NULL DEFAULT 'b',
                  PRIMARY KEY (tenant, a, b, run_id)
                )
                SQL, 'scored pairs'],
            [sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (tenant, b)', $i('pairs_b'), $t('pairs')), 'pairs by b'],
            [sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (tenant, run_id)', $i('pairs_run'), $t('pairs')), 'pairs by run'],
            [<<<SQL
                CREATE TABLE IF NOT EXISTS {$t('clusters')} (
                  tenant text NOT NULL DEFAULT '', id {$key} NOT NULL, cluster_id bigint NOT NULL, run_id bigint NOT NULL,
                  guard_cut boolean NOT NULL DEFAULT false, fp bytea, fp_version smallint NOT NULL DEFAULT 1, PRIMARY KEY (tenant, id)
                )
                SQL, 'cluster members'],
            [sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (tenant, cluster_id)', $i('clusters_cid'), $t('clusters')), 'members by cluster'],
            [<<<SQL
                CREATE UNLOGGED TABLE IF NOT EXISTS {$t('clusters_next')} (
                  tenant text NOT NULL DEFAULT '', run_id bigint NOT NULL, id {$key} NOT NULL, local int NOT NULL, cluster_id bigint,
                  guard_cut boolean NOT NULL DEFAULT false, PRIMARY KEY (tenant, run_id, id)
                )
                SQL, 'the members a run builds'],
            [<<<SQL
                CREATE TABLE IF NOT EXISTS {$t('cluster_ids')} (
                  tenant text NOT NULL DEFAULT '', cluster_id bigint NOT NULL, status text NOT NULL DEFAULT 'active', successor bigint,
                  created_at timestamptz NOT NULL DEFAULT now(), changed_at timestamptz NOT NULL DEFAULT now(), PRIMARY KEY (tenant, cluster_id)
                )
                SQL, 'cluster id history'],
            [<<<SQL
                CREATE TABLE IF NOT EXISTS {$t('review')} (
                  tenant text NOT NULL DEFAULT '', a {$key} NOT NULL, b {$key} NOT NULL, run_id bigint NOT NULL, probability real,
                  levels smallint[], weights_version int, guard_cut boolean NOT NULL DEFAULT false, previous char(1),
                  PRIMARY KEY (tenant, a, b)
                )
                SQL, 'review queue'],
            [sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (tenant, b)', $i('review_b'), $t('review')), 'review by b'],
            [<<<SQL
                CREATE UNLOGGED TABLE IF NOT EXISTS {$t('review_next')} (
                  tenant text NOT NULL DEFAULT '', run_id bigint NOT NULL, a {$key} NOT NULL, b {$key} NOT NULL, probability real,
                  levels smallint[], weights_version int, guard_cut boolean NOT NULL DEFAULT false, previous char(1),
                  PRIMARY KEY (tenant, run_id, a, b)
                )
                SQL, 'the review queue a run builds'],
            [<<<SQL
                CREATE TABLE IF NOT EXISTS {$t('decisions')} (
                  tenant text NOT NULL DEFAULT '', a {$key} NOT NULL, b {$key} NOT NULL, decision char(1) NOT NULL CHECK (decision IN ('s', 'd')),
                  decision_id bigint GENERATED ALWAYS AS IDENTITY, actor text NOT NULL, decided_at timestamptz NOT NULL DEFAULT now(),
                  note text CHECK (char_length(note) <= 500), levels smallint[], probability real, weights_version int,
                  fp_a bytea, fp_b bytea, fp_version smallint NOT NULL DEFAULT 1, orphan_since timestamptz, PRIMARY KEY (tenant, a, b), CHECK (a < b)
                )
                SQL, 'decisions'],
            [sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (tenant, b)', $i('decisions_b'), $t('decisions')), 'decisions by b'],
            [sprintf('CREATE SEQUENCE IF NOT EXISTS %s AS bigint', $t('audit_seq')), 'audit row numbers (taken before the insert: the row hash covers the number)'],
            [<<<SQL
                CREATE TABLE IF NOT EXISTS {$t('decision_log')} (
                  tenant text NOT NULL DEFAULT '', seq bigint NOT NULL, at timestamptz NOT NULL DEFAULT now(),
                  action text NOT NULL, a {$key}, b {$key}, decision char(1), previous char(1), decision_id bigint, actor text NOT NULL,
                  via text NOT NULL, has_note boolean NOT NULL, nonce bytea, subject_digest bytea NOT NULL, prev_hash bytea, row_hash bytea,
                  PRIMARY KEY (tenant, seq)
                )
                SQL, 'decision audit log'],
            [sprintf('ALTER SEQUENCE %s OWNED BY %s.seq', $t('audit_seq'), $t('decision_log')), 'the audit row numbers go with the audit log'],
            [sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (tenant, a)', $i('decision_log_a'), $t('decision_log')), 'audit by a'],
            [sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (tenant, b)', $i('decision_log_b'), $t('decision_log')), 'audit by b'],
            [sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (tenant, at)', $i('decision_log_at'), $t('decision_log')), 'audit by time'],
            [<<<SQL
                CREATE TABLE IF NOT EXISTS {$t('erased')} (
                  tenant text NOT NULL DEFAULT '', digest bytea NOT NULL, at timestamptz NOT NULL DEFAULT now(), actor text NOT NULL,
                  reason text NOT NULL, listed_at timestamptz NOT NULL DEFAULT now(), PRIMARY KEY (tenant, digest)
                )
                SQL, 'erasure block list'],
            // the identity of the database the block list lives in (restore detection: the doctor compares it with the current one)
            [sprintf("INSERT INTO %s (name, value) VALUES (%s, convert_to(%s, 'UTF8')) ON CONFLICT (name) DO NOTHING", $names->linkageMeta(), Sql::string(self::identityName($profile->name)), self::identitySql($t('erased'))), 'the identity of the erasure block list (restore detection)'],
        ];

        if ($profile->dedupe?->incremental !== null) {
            array_push($sql, ...self::incremental($t, $i, $key));
        }

        if ($profile->dedupe?->golden !== null) {
            array_push($sql, ...self::golden($t, $i, $key));
        }

        return new SchemaPlan(array_map(static fn(array $s): Statement => new Statement($s[0], sprintf('Linkage "%s" dedupe: %s', $profile->name, $s[1])), $sql));
    }

    /**
     * The objects of `dedupe.incremental` (incremental spec 2, 3): the ledger of every row (fingerprint, NULL = dirty), the batch run's ledger
     * before the swap, the per-tenant watermark and the membership log of the incremental events.
     *
     * @param \Closure(string): string $t
     * @param \Closure(string): string $i
     *
     * @return list<array{string, string}>
     */
    private static function incremental(\Closure $t, \Closure $i, string $key): array
    {
        return [
            [<<<SQL
                CREATE TABLE IF NOT EXISTS {$t('rows')} (
                  tenant text NOT NULL DEFAULT '', id {$key} NOT NULL, fp bytea, fp_version smallint NOT NULL DEFAULT 1,
                  seen_at timestamptz NOT NULL DEFAULT now(), PRIMARY KEY (tenant, id)
                )
                SQL, 'incremental: the fingerprint of every row (NULL = to be processed again)'],
            [sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (tenant, id) WHERE fp IS NULL', $i('rows_dirty'), $t('rows')), 'incremental: rows waiting to be processed'],
            [<<<SQL
                CREATE UNLOGGED TABLE IF NOT EXISTS {$t('rows_next')} (
                  tenant text NOT NULL DEFAULT '', run_id bigint NOT NULL, id {$key} NOT NULL, fp bytea, PRIMARY KEY (tenant, run_id, id)
                )
                SQL, 'incremental: the rows a batch run saw (fingerprints), swapped in with the run'],
            [<<<SQL
                CREATE TABLE IF NOT EXISTS {$t('state')} (
                  tenant text NOT NULL DEFAULT '' PRIMARY KEY, watermark timestamptz, reindexed_seen timestamptz, deletes_at timestamptz,
                  parked text, backlog int NOT NULL DEFAULT 0, cycle_at timestamptz, stats jsonb NOT NULL DEFAULT '{}'
                )
                SQL, 'incremental: the watermark and state per tenant'],
            [<<<SQL
                CREATE TABLE IF NOT EXISTS {$t('membership_log')} (
                  tenant text NOT NULL DEFAULT '', seq bigint GENERATED ALWAYS AS IDENTITY, at timestamptz NOT NULL DEFAULT now(), id {$key} NOT NULL,
                  cluster_id bigint, action text NOT NULL, other {$key}, probability real, weights_version int, levels smallint[], origin char(1) NOT NULL DEFAULT 'i',
                  event text NOT NULL, PRIMARY KEY (tenant, seq)
                )
                SQL, 'incremental: why a row joined, left, split or merged'],
            [sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (tenant, id)', $i('membership_log_id'), $t('membership_log')), 'membership log by row'],
            [sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (tenant, other)', $i('membership_log_other'), $t('membership_log')), 'membership log by the deciding row'],
        ];
    }

    /**
     * The manual overrides of `dedupe.golden`: (tenant, member, field) -> the member whose value wins the field. It names a member, never a typed
     * value (no new personal data), follows the member through merges and splits, and goes with the member's erasure.
     *
     * @param \Closure(string): string $t
     * @param \Closure(string): string $i
     *
     * @return list<array{string, string}>
     */
    private static function golden(\Closure $t, \Closure $i, string $key): array
    {
        return [
            [<<<SQL
                CREATE TABLE IF NOT EXISTS {$t('golden_override')} (
                  tenant text NOT NULL DEFAULT '', member {$key} NOT NULL, field text NOT NULL, actor text NOT NULL,
                  at timestamptz NOT NULL DEFAULT now(), PRIMARY KEY (tenant, member, field)
                )
                SQL, 'golden record: the manual overrides (a member wins a field)'],
        ];
    }

    /** @return list<string> the objects `dedupe.golden` adds (the doctor checks them) */
    public static function goldenObjects(): array
    {
        return ['golden_override'];
    }

    /** @return list<string> the objects `dedupe.incremental` adds (the doctor checks them) */
    public static function incrementalObjects(): array
    {
        return ['rows', 'rows_next', 'state', 'membership_log'];
    }

    /** The meta row holding the identity of a profile's block list. */
    public static function identityName(string $profile): string
    {
        return 'erased_identity:' . $profile;
    }

    /**
     * The identity of the block list table as text: the cluster's system identifier, its timeline and the table's oid. A logical restore
     * (pg_restore into a new database), a recreated table (schema --drop, then --apply) and a point-in-time or failover recovery (a new
     * timeline) change it; `fuzzphony:linkage:erased --import` stores the current one again.
     */
    public static function identitySql(string $erasedTable): string
    {
        return sprintf("(SELECT CAST(system_identifier AS text) FROM pg_control_system()) || ':' || (SELECT CAST(timeline_id AS text) FROM pg_control_checkpoint()) || ':' || CAST(CAST(to_regclass(%s) AS oid) AS text)", Sql::string($erasedTable));
    }

    /** @return list<string> the tables of a profile's dedupe (the doctor checks them; the cluster sequence comes with them) */
    public static function objects(): array
    {
        return ['runs', 'pairs', 'clusters', 'clusters_next', 'cluster_ids', 'review', 'review_next', 'decisions', 'decision_log', 'erased'];
    }
}
