<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Doctor;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;

/** @internal (experimental) The doctor's checks of `dedupe.incremental`: the tables, then per tenant the state (parked, backlog, how long ago a cycle ran, rows waiting, failures of the last cycle). */
final readonly class IncrementalDoctor
{
    /** A cycle older than this many multiples of the profile's interval means the worker is not running the job. */
    private const int STALE_FACTOR = 12;

    public function __construct(private Connection $connection, private Names $names) {}

    /** @return list<Check> */
    public function checks(ProfileDefinition $profile): array
    {
        $incremental = $profile->dedupe?->incremental;
        if ($incremental === null) {
            return [];
        }
        $name = sprintf('Linkage "%s" incremental', $profile->name);
        $missing = array_values(array_filter(
            DedupeSchema::incrementalObjects(),
            fn(string $object): bool => $this->connection->fetchValue('SELECT to_regclass(:t) IS NULL', ['t' => $this->names->linkageDedupe($profile->name, $object)]) === true,
        ));
        if ($missing !== []) {
            return [Check::error($name . ' tables', sprintf('missing: %s', implode(', ', $missing)), 'run bin/console fuzzphony:schema --apply')];
        }
        $state = $this->names->linkageDedupe($profile->name, 'state');
        $rows = $this->names->linkageDedupe($profile->name, 'rows');
        $found = $this->connection->fetchAll(sprintf(
            'SELECT s.tenant, s.parked, s.backlog, extract(epoch FROM now() - s.cycle_at) AS age, extract(epoch FROM now() - s.watermark) AS lag, CAST(s.stats AS text) AS stats, (SELECT count(*) FROM %s r WHERE r.tenant = s.tenant) AS rows, (SELECT count(*) FROM %s r WHERE r.tenant = s.tenant AND r.fp IS NULL) AS dirty FROM %s s ORDER BY s.tenant',
            $rows,
            $rows,
            $state,
        ));
        if ($found === []) {
            return [Check::warning($name, 'no cycle has run yet: the worker has not seen the profile (or no batch run gave it a ledger)', 'run bin/console fuzzphony:worker (the job runs there) or bin/console fuzzphony:linkage:incremental ' . $profile->name)];
        }
        $checks = [];
        foreach ($found as $row) {
            $tenant = Coerce::str($row['tenant']);
            $label = $name . ($tenant === '' ? '' : ' (' . $tenant . ')');
            $decoded = json_decode(Coerce::str($row['stats'] ?? '{}'), true);
            $stats = is_array($decoded) ? $decoded : [];
            $failures = Coerce::int($stats['failures'] ?? 0);
            $summary = sprintf('%d rows in the ledger, %d waiting%s', Coerce::int($row['rows']), Coerce::int($row['dirty']), $row['lag'] === null ? '' : sprintf(', watermark %ds behind', (int) Coerce::float($row['lag'])));
            $checks[] = match (true) {
                $row['parked'] === 'backlog' => Check::warning($label, sprintf('parked: %d changes wait, above max_backlog; %s', Coerce::int($row['backlog']), $summary), 'run bin/console fuzzphony:linkage:dedupe ' . $profile->name . ' (a batch run is cheaper above that size and resets the watermark)'),
                $row['parked'] !== null => Check::warning($label, sprintf('parked: %s; %s', Coerce::str($row['parked']), $summary), 'bin/console fuzzphony:linkage:train ' . $profile->name . ' (the tenant needs active weights)'),
                $failures > 0 => Check::warning($label, sprintf('%d event(s) failed in the last cycle; %s', $failures, $summary), 'see the worker log (class and SQLSTATE of the failure); the rows stay waiting'),
                $row['age'] !== null && Coerce::float($row['age']) > self::STALE_FACTOR * max(1, $incremental->interval) + 60 => Check::warning($label, sprintf('the last cycle ran %ds ago; %s', (int) Coerce::float($row['age']), $summary), 'is bin/console fuzzphony:worker running (it runs the incremental job)?'),
                default => Check::ok($label, $summary),
            };
        }

        return $checks;
    }
}
