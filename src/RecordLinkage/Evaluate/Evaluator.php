<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Evaluate;

use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\RecordLinkage\Review\DecisionStore;
use Fuzzphony\RecordLinkage\Scoring\MatchThresholds;
use Fuzzphony\RecordLinkage\Scoring\Verdict;

/**
 * @internal (experimental) Precision, recall and F1 of a profile on the operator's own labelled pairs. Streams the file, loads the rows of
 * a batch of pairs with one statement, scores every pair as a lookup would, and keeps only counters (one per threshold) and the worst few
 * errors: the memory does not grow with the file. A pair whose row is missing, not visible or of another tenant is skipped and counted
 * (never which of them, never an error per pair).
 */
final class Evaluator
{
    public const array DEFAULT_THRESHOLDS = [0.5, 0.8, 0.9, 0.95, 0.99, 0.999];
    public const int BATCH = 500;
    public const int MAX_ERRORS = 100;
    public const int MAX_THRESHOLDS = 60;

    /**
     * @param list<float> $thresholds the sweep's probability thresholds
     *
     * @throws InvalidQuery a threshold outside 0..1, too many, an errors count outside 0..MAX_ERRORS, an unreadable or invalid file
     */
    public function evaluate(PairScorer $scorer, PairsFile $file, string $path, array $thresholds = self::DEFAULT_THRESHOLDS, ?MatchThresholds $whatIf = null, int $errors = 0): EvaluationReport
    {
        $started = hrtime(true);
        self::validate($thresholds, $errors);
        $profile = $scorer->profile->thresholds;
        $sweep = new Sweep(array_merge($thresholds, [$profile->match, $profile->review], $whatIf === null ? [] : [$whatIf->match, $whatIf->review]));
        $judge = $whatIf ?? $profile; // the errors are those of the thresholds the operator looks at
        $falsePositives = new WorstErrors($errors, true);
        $falseNegatives = new WorstErrors($errors, false);
        $counts = ['lines' => 0, 'labelled_same' => 0, 'labelled_different' => 0, 'scored' => 0, 'scored_same' => 0, 'scored_different' => 0, 'skipped' => ['malformed' => 0, 'same_key' => 0, 'unavailable' => 0, 'tenant_mismatch' => 0]];
        /** @var list<array{a: string, b: string, same: bool}> $batch */
        $batch = [];
        $badKeys = 0;
        $flush = function () use (&$batch, &$counts, $scorer, $sweep, $judge, $falsePositives, $falseNegatives): void {
            /** @var array<int|string, true> $keys */
            $keys = [];
            foreach ($batch as $pair) {
                $keys[$pair['a']] = true;
                $keys[$pair['b']] = true;
            }
            $rows = $scorer->rows(array_map(strval(...), array_keys($keys)));
            foreach ($batch as $pair) {
                $a = $rows[$pair['a']] ?? null;
                $b = $rows[$pair['b']] ?? null;
                if ($a === null || $b === null) {
                    ++$counts['skipped']['unavailable'];
                    continue;
                }
                [$score, $similarity] = $scorer->score($a, $b);
                $sweep->add($score->probability, $pair['same']);
                ++$counts['scored'];
                ++$counts[$pair['same'] ? 'scored_same' : 'scored_different'];
                if (!$pair['same'] && $judge->verdict($score->probability) === Verdict::Match) {
                    $falsePositives->offer($pair['a'], $pair['b'], $score, $similarity, $scorer);
                } elseif ($pair['same'] && $judge->verdict($score->probability) === Verdict::NonMatch) {
                    $falseNegatives->offer($pair['a'], $pair['b'], $score, $similarity, $scorer);
                }
            }
            $batch = [];
        };
        $tenant = $scorer->tenant === null ? null : (string) $scorer->tenant;
        foreach ($file->read($path) as $pair) {
            ++$counts['lines'];
            if ($pair['tenant'] !== null && $pair['tenant'] !== $tenant) {
                ++$counts[$pair['same'] ? 'labelled_same' : 'labelled_different'];
                ++$counts['skipped']['tenant_mismatch'];
                continue;
            }
            try {
                $a = DecisionStore::key($scorer->index, $pair['a']);
                $b = DecisionStore::key($scorer->index, $pair['b']);
            } catch (InvalidQuery) {
                $file->reject($pair['line']);
                ++$badKeys;
                continue;
            }
            ++$counts[$pair['same'] ? 'labelled_same' : 'labelled_different'];
            if ($a === $b) {
                ++$counts['skipped']['same_key'];
                continue;
            }
            $batch[] = ['a' => $a, 'b' => $b, 'same' => $pair['same']];
            if (count($batch) >= self::BATCH) {
                $flush();
            }
        }
        $flush();
        $counts['lines'] += $file->malformed() - $badKeys; // the lines the file itself could not parse
        $counts['skipped']['malformed'] = $file->malformed();

        return new EvaluationReport(
            $scorer->profile->name,
            $scorer->weights->version,
            $counts,
            $file->malformedLines(),
            ['match' => $profile->match, 'review' => $profile->review],
            self::at($sweep, $profile),
            $whatIf === null ? null : ['match' => $whatIf->match, 'review' => $whatIf->review],
            $whatIf === null ? null : self::at($sweep, $whatIf),
            array_values(array_filter($sweep->rows(), static fn(Confusion $c): bool => in_array($c->threshold, $thresholds, true))),
            $sweep->best()?->threshold,
            $falsePositives->all(),
            $falseNegatives->all(),
            round((hrtime(true) - $started) / 1e6, 3),
        );
    }

    /**
     * @return list<float>
     *
     * @throws InvalidQuery
     */
    public static function parseThresholds(string $list): array
    {
        $out = [];
        foreach (explode(',', $list) as $item) {
            $item = trim($item);
            if (!is_numeric($item)) {
                throw new InvalidQuery('--thresholds is a comma-separated list of numbers between 0 and 1.');
            }
            $out[] = (float) $item;
        }

        return $out;
    }

    /**
     * @param list<float> $thresholds
     *
     * @throws InvalidQuery
     */
    private static function validate(array $thresholds, int $errors): void
    {
        if ($thresholds === [] || count($thresholds) > self::MAX_THRESHOLDS) {
            throw new InvalidQuery(sprintf('Give between 1 and %d thresholds.', self::MAX_THRESHOLDS));
        }
        foreach ($thresholds as $threshold) {
            if (!($threshold > 0.0 && $threshold < 1.0)) {
                throw new InvalidQuery('A threshold must be above 0 and below 1.');
            }
        }
        if ($errors < 0 || $errors > self::MAX_ERRORS) {
            throw new InvalidQuery(sprintf('--errors takes a number from 0 to %d.', self::MAX_ERRORS));
        }
    }

    /** @return array{match: array<string, mixed>, review: array<string, mixed>, band: array{size: int, same: int, different: int}} */
    private static function at(Sweep $sweep, MatchThresholds $t): array
    {
        return ['match' => $sweep->at($t->match)->toArray(), 'review' => $sweep->at($t->review)->toArray(), 'band' => $sweep->band($t->review, $t->match)];
    }
}
