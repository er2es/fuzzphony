<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Training;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Sql\FilterCompiler;
use Fuzzphony\RecordLinkage\Compare\Comparator as Working;
use Fuzzphony\RecordLinkage\Compare\Comparison;
use Fuzzphony\RecordLinkage\Compare\TermFrequency;
use Fuzzphony\RecordLinkage\Definition\Comparator;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Exception\TrainingRefused;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Lookup\Blocking;
use Fuzzphony\RecordLinkage\Lookup\Probe;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Store\RowValues;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * @internal (experimental) Unsupervised training of a profile (spec 3.4), as system, from the index itself (no labels):
 *
 * 1. a seeded sample of rows (md5 of seed and id: the same rows whatever the physical order), of one tenant on a tenant-scoped index;
 * 2. u from random pairs of sample rows (seeded Mt19937): almost all are non-matches;
 * 3. per blocking pass, MAP-EM of m and lambda with u fixed on the pass's candidate pairs of the sample rows (the lookup's own blocking
 *    statement, self excluded); a comparator the pass blocks on (its key, its `with` and the key's alsoAgainst field) is not estimated
 *    there. A comparator's m is the evidence-weighted mean over the passes where it is free; one never free keeps its prior;
 * 4. per comparator, m floored at TrainOptions::$minM, then sanity (Em::sanity): the best level must favour matches, else the comparator
 *    keeps its priors (m and u); a weaker level whose Bayes factor exceeds the last level with evidence is capped at it (its u
 *    raised when the random pairs (almost) never saw the level, else its m lowered);
 * 5. lambda with m and u fixed on the union of the candidates (what a lookup scores), each pair without the comparators the passes that
 *    found it blocked on (selected agreement is no evidence; with them lambda took look-alikes for matches);
 * 6. frequent values of the name comparators (TermFrequency) from a seeded sample, floor and top N (Model::$freq).
 */
final class Trainer
{
    /** Sample rows whose blocking statements go to the database in one round trip (BEGIN, the pg_trgm setting and COMMIT once per batch). */
    private const int BATCH = 50;

    private readonly PostgresEngine $engine;

    public function __construct(
        private readonly Fuzzphony $fuzzphony,
        private readonly Connection $connection,
        private readonly ProfileRegistry $profiles,
    ) {
        $engine = $fuzzphony->engine();
        if (!$engine instanceof PostgresEngine) {
            throw new InvalidConfiguration(sprintf('Record linkage needs the PostgreSQL engine, got %s.', $engine::class));
        }
        $this->engine = $engine;
    }

    /**
     * The tenants with rows in the profile's index (for --all-tenants), in order.
     *
     * @return list<int|string>
     */
    public function tenants(string $profile): array
    {
        $index = $this->fuzzphony->definition($this->profiles->get($profile)->index);
        if ($index->tenant === null) {
            return [];
        }
        $column = 's.' . FilterCompiler::column($index->tenant);
        $sql = sprintf('SELECT DISTINCT %1$s AS t FROM %2$s s WHERE %1$s IS NOT NULL ORDER BY 1', $column, $this->engine->names()->sidecar($index));

        return array_map(static fn(array $row): int|string => is_int($row['t']) ? $row['t'] : Coerce::str($row['t']), $this->connection->fetchAll($sql));
    }

    /**
     * The storage key of a tenant given on the command line or by code (normalised like a lookup's tenant).
     *
     * @throws InvalidQuery a tenant on an index without tenant scoping, none on one with it, or one of the wrong type
     */
    public function tenantKey(string $profile, int|string|null $tenant): string
    {
        return Weights::tenantKey($this->tenant($this->fuzzphony->definition($this->profiles->get($profile)->index), $tenant));
    }

    /**
     * @throws TrainingRefused too few rows or no candidate pairs
     * @throws InvalidQuery    a tenant that does not fit the index
     */
    public function train(string $name, int|string|null $tenant, TrainOptions $options = new TrainOptions()): TrainingResult
    {
        $profile = $this->profiles->get($name);
        $index = $this->fuzzphony->definition($profile->index);
        $tenant = $this->tenant($index, $tenant);
        $pack = PackLoader::load($profile->locales, $this->profiles->localePaths(), $this->profiles->gazetteerPaths());
        $comparators = ComparatorFactory::build($profile, $pack);
        $blocking = new Blocking($index, $this->engine->names(), $profile, $pack);
        $fields = $profile->fields();
        [$where, $params] = $this->where($index, $tenant);
        $sidecar = $this->engine->names()->sidecar($index);

        $rows = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s s WHERE %s', $sidecar, $where), $params));
        if ($rows < $options->minRows) {
            throw new TrainingRefused(sprintf(
                'Linkage profile "%s" has %d rows%s, fewer than the %d a training needs (--min-rows): its weights would be noise.',
                $profile->name,
                $rows,
                $tenant === null ? '' : ' for this tenant',
                $options->minRows,
            ));
        }
        [$select, $columns, $alt] = $blocking->select($fields);
        $sample = $this->sample($select, $sidecar, $where, $params, $options->seed, $options->sample);
        $records = array_map(fn(array $row): array => $this->record($row, $columns, $alt), $sample);

        $levels = array_map(static fn(Working $c): array => array_values(array_filter($c->levels(), static fn(string $l): bool => $l !== Comparison::MISSING)), $comparators);
        $priors = array_map(static fn(Working $c): array => $c->priors(), $comparators);
        $order = array_keys($comparators);

        [$u, $uCounts] = $this->estimateU($records, $comparators, $levels, $priors, $options);
        [$passes, $union, $pairCounts] = $this->candidates($records, $profile, $blocking, $comparators, $levels, $tenant);
        if ($union === []) {
            throw new TrainingRefused(sprintf('Linkage profile "%s": the blocking found no candidate pairs among %d sample rows; nothing to learn from.', $profile->name, count($records)));
        }

        $prior = array_map(static fn(string $field): array => array_map(static fn(string $l): float => $priors[$field][$l][0], $levels[$field]), $order);
        $uList = array_map(static fn(string $field): array => $u[$field], $order);
        $anchors = array_keys(array_filter(array_map(static fn(string $f): bool => $profile->compare[$f]->type === Comparator::IDENTIFIER, $order)));
        $sumM = array_map(static fn(array $l): array => array_fill(0, count($l), 0.0), $prior);
        $weight = array_fill(0, count($order), 0.0);
        $levelEvidence = $sumM;
        $passStats = [];
        $converged = true;
        foreach ($profile->blocks as $block) {
            $label = Blocking::label($block);
            if (isset($passStats[$label])) {
                continue;
            }
            $forced = array_filter([$block->key, $block->with, $profile->compare[$block->key]->alsoAgainst], static fn(?string $f): bool => $f !== null);
            $free = array_map(static fn(string $f): bool => !in_array($f, $forced, true), $order);
            $patterns = $passes[$label] ?? [];
            $fit = Em::fit($patterns, $uList, $prior, $free, $anchors, $options->maxIterations);
            $converged = $converged && ($patterns === [] || $fit['converged']);
            foreach ($order as $k => $field) {
                if ($free[$k] && $fit['evidence'][$k] > 0.0) {
                    $weight[$k] += $fit['evidence'][$k];
                    foreach ($fit['m'][$k] as $l => $value) {
                        $sumM[$k][$l] += $fit['evidence'][$k] * $value;
                        $levelEvidence[$k][$l] += $fit['counts'][$k][$l];
                    }
                }
            }
            $passStats[$label] = [
                'pairs' => $pairCounts[$label] ?? 0,
                'lambda' => round($fit['lambda'], 6),
                'iterations' => $patterns === [] ? 0 : $fit['iterations'],
                'converged' => $patterns === [] || $fit['converged'],
                'free' => array_values(array_filter($order, static fn(string $f): bool => !in_array($f, $forced, true))),
            ];
        }

        $m = [];
        $fallbacks = [];
        $capped = [];
        foreach ($order as $k => $field) {
            if ($weight[$k] <= 0.0) {
                $m[$k] = $prior[$k];
                $fallbacks[$field] = 'never free in a pass with pairs: m keeps its prior';
                continue;
            }
            $m[$k] = Em::floor(array_map(static fn(float $sum): float => $sum / $weight[$k], $sumM[$k]), $options->minM);
            $sanity = Em::sanity($m[$k], $uList[$k], $levelEvidence[$k], $uCounts[$field]);
            if (!$sanity['ok']) {
                $m[$k] = $prior[$k];
                $uList[$k] = array_map(static fn(string $l): float => $priors[$field][$l][1], $levels[$field]);
                $fallbacks[$field] = 'the best level does not favour matches: m and u keep their priors';
                continue;
            }
            $m[$k] = $sanity['m'];
            $uList[$k] = $sanity['u'];
            if ($sanity['capped'] !== []) {
                $capped[$field] = array_map(static fn(int $l): string => $levels[$field][$l], $sanity['capped']);
            }
        }
        $lambda = Em::lambda($union, $m, $uList, $options->maxIterations);
        $converged = $converged && $lambda['converged'];
        $warnings = [];
        if ($lambda['lambda'] > $options->lambdaWarning) {
            $warnings[] = sprintf('lambda %.3f is above %.2f: a match share that high among the candidates usually means EM took look-alikes (same name and place, other or missing identifiers) for matches; check the precision on known pairs before relying on P', $lambda['lambda'], $options->lambdaWarning);
        }

        $trained = [];
        foreach ($order as $k => $field) {
            foreach ($levels[$field] as $l => $level) {
                $trained[$field][$level] = [$m[$k][$l], $uList[$k][$l]];
            }
        }
        $freq = $options->frequentValues ? $this->frequencies($comparators, $blocking, $sidecar, $where, $params, $options) : [];
        $model = new Model($lambda['lambda'], $trained, $freq);

        return new TrainingResult($profile->name, $index->name, Weights::tenantKey($tenant), $model, Weights::hashes($profile, $comparators), $rows, $options->seed, [
            'rows' => $rows,
            'sample' => count($records),
            'random_pairs' => $options->randomPairs,
            'union_pairs' => array_sum($union),
            'passes' => $passStats,
            'lambda_iterations' => $lambda['iterations'],
            'converged' => $converged,
            'fallbacks' => $fallbacks,
            'capped' => $capped,
            'frequent_values' => array_map(count(...), $freq),
            'warnings' => $warnings,
            ...($pack->gazetteer === null ? [] : ['gazetteer' => $pack->gazetteer->fingerprint()]),
        ]);
    }

    /**
     * @param array<string, Working>            $comparators
     * @param array<string, list<string>>       $levels
     * @param array<string, array<string, array{float, float}>> $priors
     * @param list<array{key: string, values: array<string, ?string>, alt: array<string, ?string>}> $records
     *
     * @return array{array<string, array<int, float>>, array<string, array<int, float>>} field => u per level, field => random pairs per level
     */
    private function estimateU(array $records, array $comparators, array $levels, array $priors, TrainOptions $options): array
    {
        $counts = array_map(static fn(array $l): array => array_fill(0, count($l), 0.0), $levels);
        $index = array_map(array_flip(...), $levels);
        $n = count($records);
        if ($n >= 2) {
            $random = new Randomizer(new Mt19937($options->seed));
            for ($pair = 0; $pair < $options->randomPairs; ++$pair) {
                $a = $random->getInt(0, $n - 1);
                $b = $random->getInt(0, $n - 2);
                $b += $b >= $a ? 1 : 0;
                foreach ($comparators as $field => $comparator) {
                    $level = $comparator->compare($records[$a]['values'][$field], $records[$b]['values'][$field], $records[$b]['alt'][$field] ?? null)->level;
                    if ($level !== Comparison::MISSING) {
                        ++$counts[$field][$index[$field][$level]];
                    }
                }
            }
        }

        return [array_map(static fn(string $field): array => Em::smooth($counts[$field], array_map(static fn(string $l): float => $priors[$field][$l][1], $levels[$field])), array_combine(array_keys($levels), array_keys($levels))), $counts];
    }

    /**
     * The candidate pairs of the sample rows, by the lookup's own blocking statement, as level patterns per pass and over their union.
     *
     * @param list<array{key: string, values: array<string, ?string>, alt: array<string, ?string>}> $records
     * @param array<string, Working>      $comparators
     * @param array<string, list<string>> $levels
     *
     * @return array{array<string, array<string, int>>, array<string, int>, array<string, int>} per pass label, the union, pairs per pass
     */
    private function candidates(array $records, ProfileDefinition $profile, Blocking $blocking, array $comparators, array $levels, bool|int|float|string|null $tenant): array
    {
        $index = array_map(array_flip(...), $levels);
        $fields = $profile->fields();
        $passes = [];
        $union = [];
        $pairs = [];
        $pack = PackLoader::load($profile->locales, $this->profiles->localePaths(), $this->profiles->gazetteerPaths());
        $forcedBy = [];
        foreach ($profile->blocks as $block) {
            $forcedBy[Blocking::label($block)] = array_filter([$block->key, $block->with, $profile->compare[$block->key]->alsoAgainst], static fn(?string $f): bool => $f !== null);
        }
        $lookups = [];
        foreach ($records as $record) {
            try {
                $probe = Probe::of($profile, $fields, $pack, array_filter($record['values'], static fn(?string $v): bool => $v !== null));
            } catch (InvalidQuery) {
                continue; // a stored value longer than a probe may be: not a probe
            }
            $statement = $blocking->statement($probe, $fields, null, $tenant, $profile->candidates);
            if ($statement !== null) {
                $lookups[] = [$record, $probe, $statement];
            }
        }
        foreach (array_chunk($lookups, self::BATCH) as $batch) {
            foreach ($this->batchRows($batch) as $i => $rows) {
                [$record, $probe, $statement] = $batch[$i];
                $this->pairs($record, $probe, $statement, $rows, $profile, $comparators, $index, $forcedBy, $passes, $union, $pairs);
            }
        }

        return [$passes, $union, $pairs];
    }

    /**
     * The rows of several lookups' statements in one round trip: each statement as it is (its parameters renamed apart), tagged with its
     * place, in its own order. A statement's rows do not depend on the others, so they are the rows it returns alone.
     *
     * @param list<array{mixed, Probe, array{sql: string, params: array<string, scalar|null>}}> $batch
     *
     * @return array<int, list<array<string, mixed>>> per batch position (a statement without rows is absent)
     */
    private function batchRows(array $batch): array
    {
        $parts = [];
        $params = [];
        foreach ($batch as $i => [, , $statement]) {
            $parts[] = sprintf('SELECT %d AS q, x.* FROM (%s) x', $i, (string) preg_replace('/(?<![:\w]):p(\d+)\b/', ':b' . $i . 'p$1', $statement['sql']));
            foreach ($statement['params'] as $name => $value) {
                $params['b' . $i . $name] = $value;
            }
        }
        $rows = [];
        foreach ($this->engine->linkageRows(implode("\nUNION ALL\n", $parts) . "\nORDER BY q, p, rn", $params, Blocking::TEXT_SIMILARITY) as $row) {
            $rows[Coerce::int($row['q'])][] = $row;
        }

        return $rows;
    }

    /**
     * One sample row's candidate pairs, as level patterns per pass and over their union.
     *
     * @param array{key: string, values: array<string, ?string>, alt: array<string, ?string>} $record
     * @param array{sql: string, params: array<string, scalar|null>, passes: list<string>, columns: array<string, string>, alt: array<string, string>} $statement
     * @param list<array<string, mixed>>       $rows
     * @param array<string, Working>           $comparators
     * @param array<string, array<string, int>> $index
     * @param array<string, array<int, string>> $forcedBy
     * @param array<string, array<string, int>> $passes
     * @param array<string, int>               $union
     * @param array<string, int>               $pairs
     */
    private function pairs(array $record, Probe $probe, array $statement, array $rows, ProfileDefinition $profile, array $comparators, array $index, array $forcedBy, array &$passes, array &$union, array &$pairs): void
    {
        $found = [];
        foreach ($rows as $row) {
            $key = Coerce::str($row['k']);
            if ($key === $record['key'] || Coerce::int($row['rn']) > $profile->candidates) {
                continue;
            }
            $found[$key] ??= ['row' => $row, 'passes' => []];
            $found[$key]['passes'][$statement['passes'][Coerce::int($row['p'])]] = true;
        }
        foreach ($found as $hit) {
            $pattern = [];
            foreach ($comparators as $field => $comparator) {
                $value = $probe->values[$field] ?? null;
                $column = $statement['columns'][$field];
                $alt = isset($statement['alt'][$field]) ? RowValues::trimmed($hit['row'][$statement['alt'][$field]] ?? null) : null;
                $level = $value === null ? Comparison::MISSING : $comparator->compare($value, RowValues::trimmed($hit['row'][$column] ?? null), $alt)->level;
                $pattern[] = $level === Comparison::MISSING ? -1 : $index[$field][$level];
            }
            // the union (lambda) leaves out what the passes that found the pair blocked on: their agreement is selected, not
            // evidence, and u from random pairs would take it for a match signal (an agreeing name lifted lambda to 0.44 on the
            // generator's companies, true share <= 0.24)
            $off = array_merge(...array_map(static fn(string $l): array => $forcedBy[$l], array_keys($hit['passes'])));
            $unforced = implode(',', array_map(static fn(string $field, int $level): int => in_array($field, $off, true) ? -1 : $level, array_keys($comparators), $pattern));
            $union[$unforced] = ($union[$unforced] ?? 0) + 1;
            $pattern = implode(',', $pattern);
            foreach (array_keys($hit['passes']) as $label) {
                $passes[$label][$pattern] = ($passes[$label][$pattern] ?? 0) + 1;
                $pairs[$label] = ($pairs[$label] ?? 0) + 1;
            }
        }
    }

    /**
     * Frequent values of the name comparators: from a seeded sample, f = count / rows with a value of that kind; a value seen at least
     * frequencyFloor times (top frequencyTop) gets the u multiplier f / (sum of f^2 over all values of its kind, rare ones included).
     *
     * @param array<string, Working>     $comparators
     * @param array<string, scalar|null> $params
     *
     * @return array<string, array<string, float>> field => term => u multiplier
     */
    private function frequencies(array $comparators, Blocking $blocking, string $sidecar, string $where, array $params, TrainOptions $options): array
    {
        $counted = array_filter($comparators, static fn(Working $c): bool => $c instanceof TermFrequency);
        if ($counted === []) {
            return [];
        }
        [$select, $columns] = $blocking->select(array_keys($counted));
        $rows = $this->sample($select, $sidecar, $where, $params, $options->seed, $options->frequencySample);
        $freq = [];
        foreach ($counted as $field => $comparator) {
            \assert($comparator instanceof TermFrequency);
            $counts = [];
            $totals = [];
            foreach ($rows as $row) {
                $value = RowValues::trimmed($row[$columns[$field]] ?? null);
                foreach ($value === null ? [] : $comparator->terms($value) as $term) {
                    $kind = strstr($term, ':', true);
                    $counts[$term] = ($counts[$term] ?? 0) + 1;
                    $totals[$kind] = ($totals[$kind] ?? 0) + 1;
                }
            }
            $squares = [];
            foreach ($counts as $term => $count) {
                $kind = strstr((string) $term, ':', true);
                $squares[$kind] = ($squares[$kind] ?? 0.0) + ($count / $totals[$kind]) ** 2;
            }
            $frequent = array_filter($counts, static fn(int $c): bool => $c >= $options->frequencyFloor);
            uksort($frequent, static fn(int|string $a, int|string $b): int => [$frequent[$b], (string) $a] <=> [$frequent[$a], (string) $b]);
            foreach (array_slice($frequent, 0, $options->frequencyTop, true) as $term => $count) {
                $kind = strstr((string) $term, ':', true);
                $freq[$field][(string) $term] = ($count / $totals[$kind]) / $squares[$kind];
            }
        }

        return $freq;
    }

    /**
     * @param array<string, scalar|null> $params
     *
     * @return list<array<string, mixed>>
     */
    private function sample(string $select, string $sidecar, string $where, array $params, int $seed, int $limit): array
    {
        return $this->connection->fetchAll(
            sprintf("SELECT %s FROM %s s WHERE %s ORDER BY md5(CAST(:seed AS text) || ':' || CAST(s.id AS text)), CAST(s.id AS text) LIMIT %d", $select, $sidecar, $where, $limit),
            [...$params, 'seed' => (string) $seed],
        );
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $columns
     * @param array<string, string> $alt
     *
     * @return array{key: string, values: array<string, ?string>, alt: array<string, ?string>}
     */
    private function record(array $row, array $columns, array $alt): array
    {
        return [
            'key' => Coerce::str($row['k']),
            'values' => array_map(static fn(string $c): ?string => RowValues::trimmed($row[$c] ?? null), $columns),
            'alt' => array_map(static fn(string $c): ?string => RowValues::trimmed($row[$c] ?? null), $alt),
        ];
    }

    /** @return array{string, array<string, scalar|null>} */
    private function where(IndexDefinition $index, bool|int|float|string|null $tenant): array
    {
        if ($tenant === null || $index->tenant === null) {
            return ['TRUE', []];
        }

        return [sprintf('s.%s = :tenant', FilterCompiler::column($index->tenant)), ['tenant' => $tenant]];
    }

    private function tenant(IndexDefinition $index, int|string|null $tenant): int|string|null
    {
        if ($index->tenant !== null && $tenant === null) {
            throw InvalidQuery::missingTenant($index->name);
        }
        if ($index->tenant === null && $tenant !== null) {
            throw InvalidQuery::unexpectedTenant($index->name);
        }
        if ($index->tenant === null || $tenant === null) {
            return null;
        }
        $normal = $index->filter($index->tenant)->type->normalize($tenant, $index->tenant);

        return is_int($normal) || is_string($normal) ? $normal : (string) $normal;
    }
}
