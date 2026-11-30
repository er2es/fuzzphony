<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Lookup;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\RecordLinkage\Candidate;
use Fuzzphony\RecordLinkage\Compare\Comparator;
use Fuzzphony\RecordLinkage\Compare\PersonNameComparator;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\LinkResult;
use Fuzzphony\RecordLinkage\Scoring\FieldComparison;
use Fuzzphony\RecordLinkage\Scoring\RuleSet;
use Fuzzphony\RecordLinkage\Scoring\Scorer;
use Fuzzphony\RecordLinkage\Scoring\Thresholds;
use Fuzzphony\RecordLinkage\Scoring\Verdict;
use Fuzzphony\RecordLinkage\Weights\Weights;

/**
 * @internal (experimental) Runs the blocking statement of a probe and scores its candidates with the trained model. Only what the viewer
 * may see is read, compared, scored and explained; a comparator left out is exactly marginalised (weight 0), so the probability is the
 * posterior on the visible evidence. Candidates are ordered by probability, then by id: the same data gives the same answer.
 */
final readonly class Lookup
{
    /** @param array<string, Comparator> $comparators field => working comparator */
    public function __construct(
        private PostgresEngine $engine,
        private IndexDefinition $index,
        private ProfileDefinition $profile,
        private Blocking $blocking,
        private array $comparators,
    ) {}

    /**
     * @param list<string>               $visible the compared fields the viewer may see, in the profile's order
     * @param list<string>|null          $allowed the index fields the viewer may see (null = every one)
     * @param bool|int|float|string|null $tenant  normalised for the tenant filter
     */
    public function run(Probe $probe, array $visible, ?array $allowed, bool|int|float|string|null $tenant, Weights $weights, Thresholds $thresholds, int $limit, bool $nonMatches, float $started): LinkResult
    {
        $statement = $this->blocking->statement($probe, $visible, $allowed, $tenant, $this->profile->candidates);
        $rows = $statement === null ? [] : $this->engine->linkageRows($statement['sql'], $statement['params'], Blocking::TEXT_SIMILARITY);
        $capped = [];
        $found = [];
        foreach ($rows as $row) {
            $pass = Coerce::int($row['p']);
            if (Coerce::int($row['rn']) > $this->profile->candidates) {
                $capped[$pass] = true;
                continue;
            }
            $key = Coerce::str($row['k']);
            $found[$key] ??= ['key' => $key, 'row' => $row, 'passes' => []]; // a numeric key becomes an int array key: the text is kept
            $found[$key]['passes'][$pass] = true;
        }
        $passes = $statement['passes'] ?? [];
        $scorer = new Scorer($weights->model);
        $rules = RuleSet::of($this->profile, $thresholds);
        $candidates = [];
        $matched = 0;
        $selfComparisons = [];
        foreach ($probe->values as $field => $value) {
            $selfComparisons[$field] = $this->comparators[$field]->compare($value, $value); // the perfect candidate of this probe: the probe itself
        }
        $self = $scorer->score($selfComparisons);
        foreach ($found as $hit) {
            $comparisons = [];
            foreach ($this->profile->compare as $field => $spec) {
                $value = $probe->values[$field] ?? null;
                // the probe's own value of the alsoAgainst field (its birth name): only when the viewer may see that field (Probe, Blocking)
                $also = $spec->alsoAgainst !== null && isset($statement['alt'][$field]) ? $probe->alternatives[$spec->alsoAgainst] ?? null : null;
                if ($value === null && $also === null) {
                    continue;
                }
                $column = $statement['columns'][$field] ?? null; // a usable probe value is a visible field: it has a column
                $candidate = self::text($hit['row'][(string) $column] ?? null);
                $alt = isset($statement['alt'][$field]) ? self::text($hit['row'][$statement['alt'][$field]] ?? null) : null;
                $comparator = $this->comparators[$field];
                $comparisons[$field] = $also !== null && $comparator instanceof PersonNameComparator
                    ? $comparator->compareWithBirthName($value === null ? null : Probe::text($value), Probe::text($also), $candidate, $alt)
                    : $comparator->compare($value, $candidate, $alt);
            }
            $score = $rules->apply($scorer->score($comparisons), $comparisons);
            $verdict = $thresholds->verdict($score->probability);
            if ($verdict !== Verdict::NonMatch) {
                ++$matched;
            }
            [$kind, $id] = $this->index->parseKey($hit['key']);
            ksort($hit['passes']);
            $candidates[] = new Candidate(
                $kind,
                $id,
                $score->probability,
                $scorer->similarity($score, $self),
                $scorer->compared($score, $self),
                $scorer->compared($self, $self),
                $verdict,
                $score->weight,
                // the visible fields' lines and the rules' (a rule reads visible comparisons only: a hidden field is missing to it)
                array_values(array_filter($score->fields, static fn(FieldComparison $f): bool => in_array($f->name, $visible, true) || str_starts_with($f->name, 'rule:'))),
                array_map(static fn(int $p): string => $passes[$p], array_keys($hit['passes'])),
            );
        }
        usort($candidates, self::order(...));
        $scored = count($candidates);
        if (!$nonMatches) {
            $candidates = array_values(array_filter($candidates, static fn(Candidate $c): bool => $c->verdict !== Verdict::NonMatch));
        }
        ksort($capped);

        return new LinkResult(
            $this->profile->name,
            array_slice($candidates, 0, $limit),
            round((hrtime(true) - $started) / 1e6, 3),
            $scored,
            $matched,
            $weights->version,
            $probe->ignored,
            array_map(static fn(int $p): string => $passes[$p], array_keys($capped)),
        );
    }

    /** The total weight in bits (the probability is monotone in it but saturates at 1, a similarity would rank a one-field candidate over a four-field one), then the probability, then the kind (a multi-source index) and the id: ints by value, any other id byte by byte. */
    private static function order(Candidate $a, Candidate $b): int
    {
        $byId = is_int($a->id) && is_int($b->id) ? $a->id <=> $b->id : strcmp((string) $a->id, (string) $b->id);

        return [$b->weight, $b->probability, strcmp($a->kind, $b->kind), $byId] <=> [$a->weight, $a->probability, 0, 0];
    }

    private static function text(mixed $value): ?string
    {
        return $value === null ? null : Coerce::str($value);
    }
}
