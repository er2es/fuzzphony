<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Doctor;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;

/** @internal (experimental) The doctor's checks of `dedupe.golden`: the overrides table, and the overrides whose member is in no cluster any more (ignored by the golden record). */
final readonly class GoldenDoctor
{
    public function __construct(private Connection $connection, private Names $names) {}

    /** @return list<Check> */
    public function checks(ProfileDefinition $profile): array
    {
        if ($profile->dedupe?->golden === null) {
            return [];
        }
        $name = sprintf('Linkage "%s" golden record', $profile->name);
        $missing = array_values(array_filter(
            DedupeSchema::goldenObjects(),
            fn(string $object): bool => $this->connection->fetchValue('SELECT to_regclass(:t) IS NULL', ['t' => $this->names->linkageDedupe($profile->name, $object)]) === true,
        ));
        if ($missing !== []) {
            return [Check::error($name . ' tables', sprintf('missing: %s', implode(', ', $missing)), 'run bin/console fuzzphony:schema --apply')];
        }
        $override = $this->names->linkageDedupe($profile->name, 'golden_override');
        $clusters = $this->names->linkageDedupe($profile->name, 'clusters');
        $row = $this->connection->fetchAll(sprintf(
            'SELECT count(*) AS total, count(*) FILTER (WHERE NOT EXISTS (SELECT 1 FROM %s c WHERE c.tenant = o.tenant AND c.id = o.member)) AS orphans FROM %s o',
            $clusters,
            $override,
        ))[0] ?? ['total' => 0, 'orphans' => 0];
        $orphans = Coerce::int($row['orphans']);

        return [$orphans > 0
            ? Check::warning($name, sprintf('%d of %d manual overrides name a row that is in no cluster (ignored)', $orphans, Coerce::int($row['total'])), 'they are harmless; forget the row (fuzzphony:linkage:forget) to remove its overrides')
            : Check::ok($name, sprintf('%d manual overrides', Coerce::int($row['total'])))];
    }
}
