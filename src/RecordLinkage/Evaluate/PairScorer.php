<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Evaluate;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Types;
use Fuzzphony\Engine\Postgres\Sql\FilterCompiler;
use Fuzzphony\Engine\Postgres\Sql\ParameterBag;
use Fuzzphony\Engine\Postgres\Sql\Sql;
use Fuzzphony\RecordLinkage\Compare\Comparator;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Lookup\Blocking;
use Fuzzphony\RecordLinkage\Lookup\Probe;
use Fuzzphony\RecordLinkage\Scoring\RuleSet;
use Fuzzphony\RecordLinkage\Scoring\Score;
use Fuzzphony\RecordLinkage\Scoring\Scorer;
use Fuzzphony\RecordLinkage\Weights\Weights;

/**
 * @internal (experimental) Scores a PAIR of rows of a profile's index exactly as a lookup scores a candidate: row a is the probe (its
 * usable visible values), row b the candidate, the same comparators, the same model, the same marginalisation of a hidden field. Built by
 * Linker::evaluate() after the gate, so only the fields the viewer may see are read, and only inside the actor's tenant.
 */
final class PairScorer
{
    private readonly Blocking $blocking;
    private readonly Scorer $scorer;
    private readonly RuleSet $rules;
    /** @var array<string, string> field => result column */
    private readonly array $columns;
    /** @var array<string, string> field => result column of its alsoAgainst */
    private readonly array $alt;
    private readonly string $select;

    /**
     * @param array<string, Comparator>  $comparators
     * @param list<string>               $visible     the compared fields the viewer may see
     * @param list<string>|null          $allowed     the index fields the viewer may see
     * @param bool|int|float|string|null $tenant      normalised for the tenant filter
     */
    public function __construct(
        private readonly PostgresEngine $engine,
        public readonly IndexDefinition $index,
        public readonly ProfileDefinition $profile,
        private readonly LocalePack $pack,
        private readonly array $comparators,
        public readonly Weights $weights,
        private readonly array $visible,
        ?array $allowed,
        public readonly bool|int|float|string|null $tenant,
    ) {
        $this->blocking = new Blocking($index, $engine->names(), $profile, $pack);
        [$this->select, $this->columns, $this->alt] = $this->blocking->select($visible, $allowed);
        $this->scorer = new Scorer($weights->model);
        $this->rules = RuleSet::of($profile, $profile->thresholds);
    }

    /**
     * The rows of these canonical keys of the actor's tenant, by key; a key with no row (missing, hidden by the tenant) is just absent.
     *
     * @param list<string> $keys
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $params = new ParameterBag();
        $tenant = $this->tenant === null || $this->index->tenant === null ? 'TRUE' : sprintf('s.%s = %s', FilterCompiler::column($this->index->tenant), $params->add($this->tenant));
        $sql = sprintf(
            'SELECT %s FROM %s s WHERE %s AND s.id = ANY(CAST(%s AS %s[]))',
            $this->select,
            $this->engine->names()->sidecar($this->index),
            $tenant,
            $params->add(Sql::arrayLiteral($keys)),
            $this->index->hasCompositeKey() ? 'text' : Types::id($this->index->idType),
        );
        $rows = [];
        foreach ($this->engine->linkageRows($sql, $params->all(), Blocking::TEXT_SIMILARITY) as $row) {
            $rows[Coerce::str($row['k'])] = $row;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $a the probe row
     * @param array<string, mixed> $b the candidate row
     *
     * @return array{Score, float} the score and the lookup's similarity
     */
    public function score(array $a, array $b): array
    {
        $input = [];
        foreach ($this->columns as $field => $column) {
            $value = $a[$column] ?? null;
            $input[$field] = $value === null ? null : mb_substr(Coerce::str($value), 0, Probe::MAX_LENGTH);
        }
        $probe = Probe::of($this->profile, $this->visible, $this->pack, $input);
        $comparisons = [];
        $selfComparisons = [];
        foreach ($probe->values as $field => $value) {
            $selfComparisons[$field] = $this->comparators[$field]->compare($value, $value);
            $alt = isset($this->alt[$field]) ? self::text($b[$this->alt[$field]] ?? null) : null;
            $comparisons[$field] = $this->comparators[$field]->compare($value, self::text($b[$this->columns[$field]] ?? null), $alt);
        }
        $score = $this->rules->apply($this->scorer->score($comparisons), $comparisons); // the profile's rules too, exactly as a lookup

        return [$score, $this->scorer->similarity($score, $this->scorer->score($selfComparisons))];
    }

    /** @return list<array{name: string, level: string, bits: float}> the visible fields only: name, level, bits (no value) */
    public function explain(Score $score): array
    {
        $out = [];
        foreach ($score->fields as $field) {
            if (in_array($field->name, $this->visible, true) || str_starts_with($field->name, 'rule:')) {
                $out[] = ['name' => $field->name, 'level' => $field->level, 'bits' => round($field->weight, 4)];
            }
        }

        return $out;
    }

    private static function text(mixed $value): ?string
    {
        return $value === null ? null : Coerce::str($value);
    }
}
