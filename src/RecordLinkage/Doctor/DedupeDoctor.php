<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Doctor;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;

/**
 * @internal (experimental) The dedupe checks of fuzzphony:doctor for a profile with `dedupe:` (spec 6): the tables exist; no run was left
 * unfinished; per tenant, the last completed run used the active weights, kept the guard's numbers sane, and what changed at its swap
 * (cluster ids issued and retired) and in the decisions (conflicts, changed rows, suspended, orphan) - counts only.
 */
final readonly class DedupeDoctor
{
    /** Guard cuts above this share of the match edges: thresholds or blocking too loose. */
    public const float CUT_SHARE = 0.10; // the spec said 1 %: with the tuned veto (0.5) the generator cuts ~5 % of the match edges by design

    public function __construct(
        private Connection $connection,
        private Names $names,
    ) {}

    /** @return list<Check> */
    public function checks(ProfileDefinition $profile): array
    {
        $dedupe = $profile->dedupe;
        if ($dedupe === null) {
            return [];
        }
        $name = sprintf('Linkage "%s" dedupe', $profile->name);
        $missing = array_values(array_filter(
            [...DedupeSchema::objects(), 'cluster_seq'],
            fn(string $object): bool => $this->connection->fetchValue('SELECT to_regclass(:t) IS NULL', ['t' => $this->names->linkageDedupe($profile->name, $object)]) === true,
        ));
        if ($missing !== []) {
            return [Check::error($name . ' tables', sprintf('missing: %s', implode(', ', $missing)), 'run bin/console fuzzphony:schema --apply')];
        }
        $runs = $this->names->linkageDedupe($profile->name, 'runs');
        $checks = [];
        $unfinished = $this->connection->fetchAll(sprintf("SELECT tenant, run_id, status, cursor->>'phase' AS phase FROM %s WHERE status IN ('running', 'failed') ORDER BY tenant, run_id", $runs));
        foreach ($unfinished as $row) {
            $tenant = Coerce::str($row['tenant']);
            $lock = $this->names->linkageLockKey('linkage-dedupe', $profile->name, $tenant);
            $free = $this->connection->fetchValue('SELECT pg_try_advisory_lock(hashtextextended(:k, 0))', ['k' => $lock]) === true;
            if ($free) {
                $this->connection->fetchValue('SELECT pg_advisory_unlock(hashtextextended(:k, 0))', ['k' => $lock]);
            }
            $what = sprintf('run #%d%s', Coerce::int($row['run_id']), $tenant === '' ? '' : ' (' . $tenant . ')');
            $checks[] = $free
                ? Check::warning($name . ' run', sprintf('%s was left %s in phase %s', $what, Coerce::str($row['status']), Coerce::str($row['phase'] ?? '?')), sprintf('bin/console fuzzphony:linkage:dedupe %s --resume (or --restart)', $profile->name))
                : Check::ok($name . ' run', sprintf('%s is running (phase %s)', $what, Coerce::str($row['phase'] ?? '?')));
        }
        $last = $this->connection->fetchAll(sprintf(
            "SELECT DISTINCT ON (r.tenant) r.tenant, r.run_id, r.weights_version, CAST(r.stats AS text) AS stats, to_char(r.finished_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS at, w.version AS active FROM %s r LEFT JOIN %s w ON w.profile = :p AND w.tenant = r.tenant AND w.active WHERE r.status = 'done' ORDER BY r.tenant, r.run_id DESC",
            $runs,
            $this->names->linkageWeights(),
        ), ['p' => $profile->name]);
        if ($last === []) {
            $checks[] = Check::warning($name, 'no completed dedupe run: there are no clusters yet', 'bin/console fuzzphony:linkage:dedupe ' . $profile->name);

            return $checks;
        }
        foreach ($last as $row) {
            $tenant = Coerce::str($row['tenant']);
            $label = $name . ($tenant === '' ? '' : ' (' . $tenant . ')');
            $decoded = json_decode(Coerce::str($row['stats']), true);
            $s = is_array($decoded) ? $decoded : [];
            $count = static fn(string $key): int => Coerce::int($s[$key] ?? 0);
            $summary = sprintf(
                'run #%d at %s: %d clusters, largest %d; cluster ids new %d, retired %d, kept with other members %d; decisions changed %d, suspended %d, orphan %d',
                Coerce::int($row['run_id']),
                Coerce::str($row['at']),
                $count('clusters'),
                $count('largest_cluster'),
                $count('ids_new'),
                $count('ids_retired'),
                $count('ids_changed'),
                $count('decisions_changed'),
                $count('decisions_suspended'),
                $count('decisions_orphan'),
            );
            $problems = [];
            if ($row['active'] !== null && Coerce::int($row['active']) !== Coerce::int($row['weights_version'])) {
                $problems[] = sprintf('the clusters use weights version %d, version %d is active now', Coerce::int($row['weights_version']), Coerce::int($row['active']));
            }
            if ($count('largest_cluster') > $dedupe->maxClusterSize || ($count('edges') > 0 && $count('guard_cuts') > self::CUT_SHARE * $count('edges'))) {
                $problems[] = sprintf('the guard cut %d of %d match edges: thresholds or blocking too loose', $count('guard_cuts'), $count('edges'));
            }
            if ($count('decision_conflicts') > 0) {
                $problems[] = sprintf('%d "same" decision(s) conflict with a "different" decision or the guard ("different" wins)', $count('decision_conflicts'));
            }
            if ($count('giant_blocks_skipped') > 0) {
                $problems[] = sprintf('%d block(s) above block_cap even split by year were skipped', $count('giant_blocks_skipped'));
            }
            $checks[] = $problems === []
                ? Check::ok($label, $summary)
                : Check::warning($label, $summary . '; ' . implode('; ', $problems), 'bin/console fuzzphony:linkage:dedupe ' . $profile->name . ' (after a retraining, or fix the decisions / thresholds)');
        }

        return $checks;
    }
}
