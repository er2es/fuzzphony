<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Doctor;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Sql\FilterCompiler;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Dedupe\Fingerprint;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Privacy\LinkagePrivacy;
use Fuzzphony\RecordLinkage\Privacy\Pepper;

/**
 * @internal (experimental) The data-protection checks of fuzzphony:doctor for a profile with `dedupe:` (counts only, never a key):
 * the erasure block list (entries per reason, listed keys still in the index: the application must delete their source rows), a restore
 * or recreated block list since the last erasure-log import (the identity in the meta table differs from the database's: re-import the
 * export), and rows past a retention (the purge job is off or behind).
 */
final readonly class PrivacyDoctor
{
    public function __construct(
        private Connection $connection,
        private Names $names,
        private ?LinkagePrivacy $privacy = null,
        private Pepper $pepper = new Pepper(),
    ) {}

    /** @return list<Check> nothing when the tables are missing (DedupeDoctor reports them) */
    public function checks(ProfileDefinition $profile, IndexDefinition $index): array
    {
        $erased = $this->names->linkageDedupe($profile->name, 'erased');
        if ($profile->dedupe === null || $this->connection->fetchValue('SELECT to_regclass(:e) IS NOT NULL AND to_regclass(:m) IS NOT NULL', ['e' => $erased, 'm' => $this->names->linkageMeta()]) !== true) {
            return [];
        }
        $label = sprintf('Linkage "%s" data protection', $profile->name);
        $checks = [];
        $problem = $this->pepper->problem($this->connection, $this->names);
        if ($problem !== null) {
            return [Check::error($label . ': pepper', $problem, 'set fuzzphony.linkage.pepper back to the secret the block list was made with')];
        }
        if (!$this->pepper->isSet()) {
            $checks[] = Check::warning($label . ': pepper', 'no application secret in the erasure digests: with a copy of the database, integer keys can be guessed back from the block list', 'pass a secret kept outside the database (the bundle uses fuzzphony.linkage.pepper, by default the kernel secret)');
        }
        $counts = $this->connection->fetchAll(sprintf("SELECT count(*) FILTER (WHERE reason = 'erasure') AS erasure, count(*) FILTER (WHERE reason = 'objection') AS objection FROM %s", $erased))[0];
        $indexed = $this->stillIndexed($profile, $index, $erased);
        $summary = sprintf('erasure block list: %d erased, %d objected; %d listed key(s) still in the index', Coerce::int($counts['erasure']), Coerce::int($counts['objection']), $indexed);
        $checks[] = $indexed > 0
            ? Check::warning($label, $summary, 'linkage never takes them in again, but their source rows still exist: delete them in the application (its own erasure process)')
            : Check::ok($label, $summary);

        $stored = $this->connection->fetchValue(sprintf("SELECT convert_from(value, 'UTF8') FROM %s WHERE name = :n", $this->names->linkageMeta()), ['n' => DedupeSchema::identityName($profile->name)]);
        $current = $this->connection->fetchValue('SELECT ' . DedupeSchema::identitySql($erased));
        if (is_string($stored) && $stored !== $current) {
            $checks[] = Check::warning(
                $label . ': restore',
                'the erasure block list lives in another database, timeline or table than at its last erasure-log import (a restore, a failover or a recreated table): erasures made after the backup may be missing',
                sprintf('import the latest export: bin/console fuzzphony:linkage:erased %s --import=<file> (idempotent; it also re-erases restored rows)', $profile->name),
            );
        }

        if ($this->privacy !== null) {
            $listed = 0;
            foreach ($this->privacy->tenants($profile) as $tenantKey) {
                $listed += count($this->privacy->listedKeys($profile, $tenantKey));
            }
            if ($listed > 0) {
                $checks[] = Check::error($label . ': erased keys', sprintf('%d erased key(s) still have linkage rows (a restore, or rows written around the block list)', $listed), sprintf('bin/console fuzzphony:linkage:erased %s --import=<your latest export> (it erases them again)', $profile->name));
            }
        }
        $runtime = Coerce::int($this->connection->fetchValue(
            sprintf("SELECT count(*) FROM pg_class c WHERE c.relkind = 'r' AND c.relname ~ :p AND c.relnamespace = to_regnamespace(:s) AND NOT EXISTS (SELECT 1 FROM %s r WHERE r.status IN ('running', 'failed') AND CAST(substring(c.relname FROM '[0-9]+$') AS bigint) = r.run_id)", $this->names->linkageDedupe($profile->name, 'runs')),
            ['p' => '^' . preg_quote($this->names->linkageDedupeName($profile->name, ''), '/') . '(keys|cand|veto|parts)_[0-9]+$', 's' => $this->schema()],
        ));
        if ($runtime > 0) {
            $checks[] = Check::warning($label . ': run-time tables', sprintf('%d table(s) of finished or crashed dedupe runs still hold keys', $runtime), sprintf('the next bin/console fuzzphony:linkage:dedupe %s drops those of its last runs; or drop them by hand', $profile->name));
        }
        if ($this->privacy !== null) {
            $overdue = ['audit' => 0, 'membership' => 0, 'orphan_decisions' => 0, 'review' => 0, 'stale_run' => 0, 'orphan_guard' => 0];
            foreach ($this->privacy->tenants($profile) as $tenantKey) {
                foreach ($this->privacy->overdue($profile, $tenantKey) as $what => $n) {
                    $overdue[$what] += $n;
                }
            }
            $retention = $this->privacy->retention();
            $text = sprintf('past retention: %d audit row(s) (%d days), %d membership step(s), %d orphan decision(s), %d review entr(ies)', $overdue['audit'], $retention->auditDays, $overdue['membership'], $overdue['orphan_decisions'], $overdue['review'])
                . ($overdue['stale_run'] > 0 ? sprintf('; the last dedupe run of %d tenant(s) is older than review_days (its queue is kept)', $overdue['stale_run']) : '')
                . ($overdue['orphan_guard'] > 0 ? sprintf('; orphan marking held back for %d tenant(s): no completed run, or the index has less than half the rows of the last run', $overdue['orphan_guard']) : '');
            $checks[] = array_sum($overdue) > 0
                ? Check::warning($label . ': retention', $text, 'run bin/console fuzzphony:linkage:purge (the worker does it daily unless fuzzphony.linkage.retention is false)')
                : Check::ok($label . ': retention', $text);
        }

        return $checks;
    }

    private function schema(): string
    {
        $qualified = $this->names->linkageMeta();

        return str_contains($qualified, '.') ? trim(explode('.', $qualified, 2)[0], '"') : 'public';
    }

    /** Listed keys whose row is still in the sidecar (one scan of the sidecar, one hash per row). */
    private function stillIndexed(ProfileDefinition $profile, IndexDefinition $index, string $erased): int
    {
        if ($this->connection->fetchValue(sprintf('SELECT EXISTS (SELECT 1 FROM %s)', $erased)) !== true) {
            return 0;
        }
        $tenant = "''";
        // the stored tenant key is get_debug_type(value) . ':' . value: int or string
        if ($index->tenant !== null) {
            $tenant = sprintf("CASE WHEN pg_typeof(s.%1\$s) IN ('integer'::regtype, 'bigint'::regtype, 'smallint'::regtype) THEN 'int:' ELSE 'string:' END || CAST(s.%1\$s AS text)", FilterCompiler::column($index->tenant));
        }

        return Coerce::int($this->connection->fetchValue(sprintf(
            'SELECT count(*) FROM %s s JOIN %s e ON e.tenant = %s AND e.digest = %s',
            $this->names->sidecar($index),
            $erased,
            $tenant,
            Fingerprint::digestSql($this->pepper->salt($this->names), $tenant, 'CAST(s.id AS text)'),
        ), $this->pepper->params()));
    }
}
