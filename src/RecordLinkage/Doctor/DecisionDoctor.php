<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Doctor;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\Fingerprint;
use Fuzzphony\RecordLinkage\Dedupe\RowFingerprints;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use Fuzzphony\RecordLinkage\Review\AuditChain;

/**
 * @internal (experimental) The decision checks of fuzzphony:doctor for a profile with `dedupe:`, live (not from the last run's stats),
 * per tenant, counts only: decisions, those made since the last completed run (applied by the next one), those whose rows changed since
 * (under on_change: suspend they are suspended), orphans (a row gone or erased), and the audit chain over the last rows.
 */
final readonly class DecisionDoctor
{
    /** Audit rows verified per tenant. */
    public const int CHAIN_ROWS = 1000;

    public function __construct(
        private Connection $connection,
        private Names $names,
        private Pepper $pepper = new Pepper(),
    ) {}

    /** @return list<Check> nothing when the tables are missing (DedupeDoctor reports them) */
    public function checks(ProfileDefinition $profile, IndexDefinition $index, LocalePack $pack): array
    {
        $dedupe = $profile->dedupe;
        $t = fn(string $object): string => $this->names->linkageDedupe($profile->name, $object);
        if ($dedupe === null || $this->connection->fetchValue('SELECT to_regclass(:d) IS NOT NULL AND to_regclass(:l) IS NOT NULL', ['d' => $t('decisions'), 'l' => $t('decision_log')]) !== true) {
            return [];
        }
        $tenants = array_map(static fn(array $r): string => Coerce::str($r['tenant']), $this->connection->fetchAll(sprintf('SELECT tenant FROM %s UNION SELECT tenant FROM %s ORDER BY 1', $t('decisions'), $t('decision_log'))));
        $problem = $this->pepper->problem($this->connection, $this->names);
        if ($problem !== null) {
            // the erased-key comparison below would be wrong under another pepper: no numbers rather than false ones
            return [Check::error(sprintf('Linkage "%s" decisions: pepper', $profile->name), $problem, 'set fuzzphony.linkage.pepper back to the secret the block list was made with (up to 1.1.7 the default was the kernel secret: pepper: "%kernel.secret%")')];
        }
        $checks = [];
        foreach ($tenants as $tenantKey) {
            $label = sprintf('Linkage "%s" decisions%s', $profile->name, $tenantKey === '' ? '' : ' (' . $tenantKey . ')');
            $fp = new RowFingerprints($this->names, $profile, $index, $pack, self::tenant($tenantKey));
            $row = $this->connection->fetchAll(sprintf(
                "SELECT count(*) AS total,
                        count(*) FILTER (WHERE d.decided_at > coalesce((SELECT max(finished_at) FROM %s WHERE tenant = :r AND status = 'done'), '-infinity')) AS pending,
                        count(*) FILTER (WHERE fa.fp IS NULL OR fb.fp IS NULL OR EXISTS (SELECT 1 FROM %s e WHERE e.tenant = :e AND e.digest IN (%s, %s))) AS orphan,
                        count(*) FILTER (WHERE fa.fp IS NOT NULL AND fb.fp IS NOT NULL AND (d.fp_a IS DISTINCT FROM fa.fp OR d.fp_b IS DISTINCT FROM fb.fp)) AS changed
                 FROM %s d LEFT JOIN LATERAL (%s) fa ON true LEFT JOIN LATERAL (%s) fb ON true WHERE d.tenant = :t",
                $t('runs'),
                $t('erased'),
                Fingerprint::digestSql($this->pepper->salt($this->names), 'CAST(:ea AS text)', 'CAST(d.a AS text)'),
                Fingerprint::digestSql($this->pepper->salt($this->names), 'CAST(:eb AS text)', 'CAST(d.b AS text)'),
                $t('decisions'),
                $fp->sql('d.a', 'fa'),
                $fp->sql('d.b', 'fb'),
            ), ['r' => $tenantKey, 'e' => $tenantKey, 'ea' => $tenantKey, 'eb' => $tenantKey, 't' => $tenantKey] + $this->pepper->params() + $fp->params('fa', $tenantKey) + $fp->params('fb', $tenantKey))[0];
            $changed = Coerce::int($row['changed']);
            $chain = AuditChain::verify($this->connection, $t('decision_log'), $tenantKey, self::CHAIN_ROWS);
            $summary = sprintf(
                '%d decision(s), %d not applied yet (the next dedupe run applies them), %d whose rows changed since (%s), %d orphan (a row gone or erased); audit chain: %s',
                Coerce::int($row['total']),
                Coerce::int($row['pending']),
                $changed,
                $dedupe->onChange === Dedupe::SUSPEND ? 'suspended: back in review' : 'kept: on_change keep',
                Coerce::int($row['orphan']),
                $chain['broken'] !== null ? sprintf('BROKEN at seq %d', $chain['broken']) : sprintf('%d row(s) verified%s', $chain['checked'], $chain['unchained'] > 0 ? sprintf(', %d without a hash (%s)', $chain['unchained'], $dedupe->auditChain ? 'blanked, or written while audit_chain was off' : 'audit_chain is off') : ''),
            );
            $checks[] = match (true) {
                $chain['broken'] !== null => Check::error($label, $summary, 'an audit row was edited outside Fuzzphony: compare with your backups and the anchor you keep'),
                $chain['unchained'] > 0 && $dedupe->auditChain => Check::warning($label, $summary, 'rows without a hash while audit_chain is on: they were written with the chain off or their hash was removed outside Fuzzphony; compare with your backups and the anchor you keep (fuzzphony:linkage:audit --anchor)'),
                $changed > 0 && $dedupe->onChange === Dedupe::KEEP => Check::warning($label, $summary, sprintf('review the changed pairs: bin/console fuzzphony:linkage:decide %s <a> <b> same|different (or on_change: suspend)', $profile->name)),
                default => Check::ok($label, $summary),
            };
        }

        return $checks;
    }

    /** The tenant value of a stored tenant key ('' = none, 'int:7' = 7, 'string:hu' = 'hu'). */
    public static function tenant(string $tenantKey): int|string|null
    {
        if ($tenantKey === '') {
            return null;
        }
        [$type, $value] = explode(':', $tenantKey, 2) + [1 => ''];

        return $type === 'int' ? (int) $value : $value;
    }
}
