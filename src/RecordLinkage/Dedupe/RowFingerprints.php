<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Sql\FilterCompiler;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Lookup\Blocking;

/**
 * @internal (experimental) The current fp_v1 of a sidecar row, as a SQL subquery: the one definition the batch run (members, decisions
 * under on_change) and decide() (fp_a, fp_b at decide time) share, so a decision on unchanged rows is always recognised as unchanged.
 */
final readonly class RowFingerprints
{
    public string $select;
    /** @var list<string> the compared columns of the select, in the fingerprint's order */
    private array $values;
    private string $salt;

    public function __construct(
        private Names $names,
        ProfileDefinition $profile,
        private IndexDefinition $index,
        LocalePack $pack,
        private bool|int|float|string|null $tenant,
    ) {
        [$this->select, $columns, $alt] = (new Blocking($index, $names, $profile, $pack))->select($profile->fields());
        $values = [];
        foreach ($profile->fields() as $field) {
            $values[] = $columns[$field];
            if (isset($alt[$field])) {
                $values[] = $alt[$field];
            }
        }
        $this->values = $values;
        $this->salt = self::salt($names);
    }

    /** The install's salt as a bytea expression. */
    public static function salt(Names $names): string
    {
        return sprintf("(SELECT value FROM %s WHERE name = 'salt')", $names->linkageMeta());
    }

    /** The fingerprint as a bytea expression over the select's columns of a row aliased $alias; $tenant is an expression of text. */
    public function expr(string $tenant, string $alias): string
    {
        return Fingerprint::sql($this->salt, $tenant, $alias . '.k', array_map(static fn(string $c): string => $alias . '.' . $c, $this->values));
    }

    /** The columns of the select, the fingerprint (column fp__) and the row's key lookup, for one key; no row = no result. */
    public function rowSql(string $id, string $prefix): string
    {
        return sprintf(
            'SELECT q.*, %s AS fp__ FROM (SELECT %s FROM %s s WHERE s.id = %s AND %s) q',
            $this->expr(sprintf('CAST(:%s_fk AS text)', $prefix), 'q'),
            $this->select,
            $this->names->sidecar($this->index),
            $id,
            $this->tenantCondition($prefix),
        );
    }

    public function tenantCondition(string $prefix, string $alias = 's'): string
    {
        return $this->tenant === null || $this->index->tenant === null ? 'TRUE' : sprintf('%s.%s = :%s_tn', $alias, FilterCompiler::column($this->index->tenant), $prefix);
    }

    /** The fingerprint of the row with key $id (an SQL expression of the key type) as a LATERAL subquery (column fp); no row = no fp. */
    public function sql(string $id, string $prefix): string
    {
        return sprintf(
            'SELECT %s AS fp FROM (SELECT %s FROM %s s WHERE s.id = %s AND %s) q',
            $this->expr(sprintf('CAST(:%s_fk AS text)', $prefix), 'q'),
            $this->select,
            $this->names->sidecar($this->index),
            $id,
            $this->tenant === null || $this->index->tenant === null ? 'TRUE' : sprintf('s.%s = :%s_tn', FilterCompiler::column($this->index->tenant), $prefix),
        );
    }

    /** @return array<string, scalar|null> the parameters of sql() */
    public function params(string $prefix, string $tenantKey): array
    {
        return [$prefix . '_fk' => $tenantKey] + ($this->tenant === null || $this->index->tenant === null ? [] : [$prefix . '_tn' => $this->tenant]);
    }
}
