<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Sql;

use Fuzzphony\Core\Definition\FilterType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Query\Ast\AllOf;
use Fuzzphony\Core\Query\Ast\AnyOf;
use Fuzzphony\Core\Query\Ast\FieldScoped;
use Fuzzphony\Core\Query\Ast\Node;
use Fuzzphony\Core\Query\Ast\Not;
use Fuzzphony\Core\Query\Ast\Phrase;
use Fuzzphony\Core\Query\Ast\Term;
use Fuzzphony\Core\Query\Filter\Condition;
use Fuzzphony\Core\Query\Filter\Operator;
use Fuzzphony\Core\Ranking\RankingProfile;
use Fuzzphony\Core\Ranking\Thresholds;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\PostgresSchemaGenerator;
use Fuzzphony\Engine\Postgres\Schema\Types;

/**
 * @internal Builds the ranked search statement:
 *
 *   q      -> the compiled query (bound parameters, evaluated once)
 *   fts    -> full-text candidates via the GIN(tsv) index, capped by candidateLimit; when the cap is hit, the best of them by
 *             the page's own sort key (see scored())
 *   fuzzy  -> per-term candidates: each word via GIN(tsv) OR GIN(fz gin_trgm_ops), capped by candidateLimit
 *   cand   -> union of both branches, one row per document
 *   scored -> relevance + bonuses per candidate
 *   page   -> minScore cut, ordering, pagination
 *   meta   -> one row with totals, LEFT JOINed to the page (totals survive empty pages)
 *
 * Only user-derived values are bound; weights and limits come from validated configuration
 * and are inlined so that EXPLAIN output is readable.
 */
final class SearchSqlBuilder
{
    /**
     * @param list<string>|null $allowedFields the fields a restricted viewer may see (SearchQuery::$allowedFields); null =
     *                                         every field, the unrestricted statement. Restricted: every word is rechecked
     *                                         against the allowed fields (FuzzyQueryCompiler), the text rank reads only
     *                                         their vectors, the exact and prefix bonuses are 0 unless the primary field
     *                                         is allowed, and the full-text branch needs the parsed query ($scopedRoot)
     */
    public function __construct(
        private readonly IndexDefinition $index,
        private readonly Names $names = new Names(),
        /** @var array<string, list<int|string>> the ids the trigram words match, from FuzzyQueryCompiler::probes() */
        private readonly array $candidates = [],
        private readonly ?array $allowedFields = null,
        /** Whether a typed word also matches with two neighbouring letters swapped (FuzzyQueryCompiler, Transpositions). */
        private readonly bool $transpositions = false,
        /**
         * How many matches the ordered selection scores (see scored()). The production value is the constant; the parameter is the
         * seam of the tests that prove the budget bounds the work (a small one cuts the scan, a large one shows the division by words).
         *
         * @var positive-int
         */
        private readonly int $scanBudget = self::SCAN_BUDGET,
        /** @var (\Closure(bool=): bool)|null whether the open-class indexes may serve a restricted viewer's lookups (FuzzyQueryCompiler, OpenClass) */
        private readonly ?\Closure $openClass = null,
        /**
         * The rank: best fields whose best value's position the ranked statement reports for the page's rows (`bv_<field>` columns:
         * explainMatches()' ScoreBreakdown::$bestValues, the highlight's shown value); only the ones the viewer may see take part.
         *
         * @var list<string>
         */
        private readonly array $bestValues = [],
        /**
         * manyMatch('single'): the rank: best fields (visible to the viewer, ManyMatchFields::resolve()) of which ONE value must hold
         * every word the document needs from the field (singleValue()); [] keeps every statement as it was. Needs the parsed query
         * ($scopedRoot) in every ranked statement.
         *
         * @var list<string>
         */
        private readonly array $single = [],
        /**
         * The `same_row_as` filters of the single-value check (SameRow::coupled(): their field is in `$single`): a positive condition on one
         * holds for the value row that holds the field's words (couplings()), and its facet counts per that row (facets()). [] keeps every
         * statement as it was.
         *
         * @var array<string, string> filter name => field name
         */
        private readonly array $coupled = [],
        /**
         * Typed word (lowercase) => the word it most likely meant and the score of the hits that have it (Suggestion::$corrections): only
         * the ranked statement's typo scores read it (FuzzyQueryCompiler::leaf()). [] keeps every statement as it was.
         *
         * @var array<string, array{word: string, score: float}>
         */
        private readonly array $corrections = [],
    ) {}

    /**
     * The most matches the ordered selection of a capped full-text branch scores: the full relevance is computed for the first
     * this many matches in index order and the best of those are the candidates, so the work of one search stays bounded
     * however many documents a word matches. Exact up to this many matches, approximate beyond (docs/limitations.md). Not
     * configurable: it is a cost bound, and every setting would be one more way to slow a search down.
     */
    private const int SCAN_BUDGET = 100_000;

    /**
     * The most matches the ordered selection of a capped typo-tolerant branch scores (divided by the number of words, like the
     * strict one). Only a restricted viewer has it (see scored()). A document of this branch costs about seven times what a
     * full-text match does, because every trigram match is rechecked on the text of the typo-tolerant fields (about 8 microseconds
     * on 200 000 short names), so the budget is smaller. Not configurable, for the reason SCAN_BUDGET is not.
     */
    private const int TYPO_SCAN_BUDGET = 30_000;

    /**
     * The work the ordered selection of the typo branch may spend, in bytes of typo-tolerant text with TYPO_ROW_BYTES counted for every
     * row: the recheck of a match grows with the text it reads (measured: 8 microseconds for a 21 byte name, 30 for 80 bytes over
     * several fields, 33 milliseconds for a document of 17 000 words), so the rows it scans are this divided by what a row weighs, the
     * average of the first matches (the window the cheap selection reads anyway), at most TYPO_SCAN_BUDGET and never fewer than the
     * window. Short texts keep the row budget; documents that are long cannot make one search cost seconds.
     */
    private const int TYPO_WORK_BUDGET = 1_500_000;

    /** What a row weighs in the work budget before its text is counted (a trigram lookup and a recheck cost something for an empty text). */
    private const int TYPO_ROW_BYTES = 100;

    /**
     * How many matches the ordered selection scans for a query that looks `$operands` words up: the cost of ranking a document grows
     * with the words, so the budget of one word is divided by their number (a work budget, not a row budget), but it never drops
     * under the window (`$window`: the candidates asked for).
     */
    public static function scanLimit(int $budget, int $operands, int $window): int
    {
        return max($window, intdiv($budget, max(1, $operands)));
    }

    /**
     * How many full-text candidates a search selects: the candidate limit, or more for a page past it (the first
     * `offset + limit` of the best), at most Thresholds::MAX_CANDIDATE_LIMIT.
     */
    public static function window(Thresholds $thresholds, int $limit, int $offset): int
    {
        return min(Thresholds::MAX_CANDIDATE_LIMIT, max($thresholds->limits->candidates, $offset + $limit));
    }

    /**
     * @param string          $plain        positive words, for the exact / prefix bonuses (q.norm)
     * @param Node|null       $fuzzyRoot    the parsed query when the fuzzy branch runs, else null
     * @param list<Condition> $conditions
     * @param list<string>    $emptyQueries leaf tsqueries the text configuration reduces to nothing (stop words)
     * @param Node|null       $scopedRoot   the parsed query when it has a word scoped to a known field (rechecked in the full-text branch), else null
     *
     * @param bool            $withCandidates also return the ids of every candidate that passes the minimum score, as JSON in the meta row's
     *                                        `cand_ids`: the facets of the search count exactly these documents (facetsOf())
     *
     * @param array{conditions: list<Condition>, filter: string, values: int}|null $wide the one facet that leaves conditions out, counted in this statement
     *                                                                               when it is a strict one (`wide_facet` in the meta row: JSON [[value, n], ...])
     *
     * @return array{sql: string, params: array<string, scalar|null>, readsWordThreshold: bool}
     */
    public function ranked(?string $tsquery, string $plain, ?Node $fuzzyRoot, array $conditions, RankingProfile $profile, Thresholds $thresholds, int $limit, int $offset, array $emptyQueries = [], ?Node $scopedRoot = null, bool $withCandidates = false, ?array $wide = null): array
    {
        ['ctes' => $ctes, 'params' => $params, 'fuzzy' => $fuzzy, 'fast' => $fast, 'fuzzyFast' => $fuzzyFast, 'wideFacet' => $wideFacet, 'bestOrds' => $bestOrds] = $this->scored($tsquery, $plain, $fuzzyRoot, $conditions, $profile, $thresholds, $emptyQueries, $scopedRoot, false, self::window($thresholds, $limit, $offset), $wide);

        $counts = [];
        // what the fast selection found: it hit its limit exactly when the matches were cut off, whatever the ordered one kept
        $counts[] = $tsquery !== null ? sprintf('(SELECT count(*) FROM %s) AS fts_n', $fast) : '0 AS fts_n';
        $counts[] = $fuzzy !== null ? sprintf('(SELECT count(*) FROM %s) AS fuzzy_n', $fuzzyFast) : '0 AS fuzzy_n';
        $minScore = Sql::float($thresholds->relevance->minScore);
        if ($withCandidates) {
            $counts[] = sprintf('(SELECT json_agg(id ORDER BY id) FROM scored WHERE relevance >= %s) AS cand_ids', $minScore);
        }
        if ($wideFacet !== null) {
            $counts[] = $wideFacet;
        }
        $ctes[] = sprintf(
            "page AS (\n    SELECT id, r_text, r_fuzzy, relevance, exact_bonus, prefix_bonus, boost_bonus, recency_bonus,\n        relevance + exact_bonus + prefix_bonus + boost_bonus + recency_bonus AS score\n    FROM scored\n    WHERE relevance >= %s\n    ORDER BY score DESC, id\n    LIMIT %d OFFSET %d\n)",
            $minScore,
            $limit,
            $offset,
        );

        // the best value of a rank: best field, for the page's rows only (see $bestValues)
        $bestColumns = '';
        foreach ($bestOrds as $field => $ord) {
            $bestColumns .= sprintf(', (SELECT %s FROM %s AS s CROSS JOIN q WHERE s.id = page.id) AS %s', $ord, $this->names->sidecar($this->index), Sql::ident('bv_' . $field));
        }
        // The meta row always exists, so totals are known even for pages past the end.
        $sql = sprintf(
            "WITH %s\nSELECT m.total, m.fts_n, m.fuzzy_n%s%s, page.*%s\nFROM (SELECT (SELECT count(*) FROM scored WHERE relevance >= %s) AS total, %s) AS m\nLEFT JOIN page ON TRUE\nORDER BY page.score DESC NULLS LAST, page.id",
            implode(",\n", $ctes),
            $withCandidates ? ', m.cand_ids' : '',
            $wideFacet !== null ? ', m.wide_facet' : '',
            $bestColumns,
            $minScore,
            implode(', ', $counts),
        );

        return ['sql' => $sql, 'params' => $params->all(), 'readsWordThreshold' => $fuzzy?->readsWordThreshold === true];
    }

    /**
     * The CTEs up to `scored` (see the class comment); `$uncapped` drops the candidate limit, for exact counts.
     *
     * `$window` (the ranked search and the facets; an exact count keeps the fast selection) selects the candidates by quality when
     * the matches are more than the window: `fts_fast` is the first `$window` matches the index returns (the cheap selection), and
     * `fts` is that when they are fewer, else the best `$window` by the page's own sort key, scored over the first SCAN_BUDGET
     * matches. The typo-tolerant branch does the same (`fuzzy_fast`, `fuzzy`) with the candidate limit as its window and the
     * sort key of a document found by typo tolerance alone. A search with fewer matches never runs the second select (its guard
     * is false: "never executed" in EXPLAIN ANALYZE). The second has the same lookup, recheck, tenant and filter conditions, the
     * text rank of the viewer's own vectors and the same bonus expressions as `scored`, so a viewer who may not see a field is
     * ordered as if it did not exist.
     *
     * @param list<Condition> $conditions
     * @param list<string>    $emptyQueries
     *
     * @param array{conditions: list<Condition>, filter: string, values: int}|null $wide one facet that leaves conditions out, carried by the strict selection (wideSelection())
     *
     * @param bool $coupledFacet a facet of a coupled filter is counted over the result (facets()): the single-value parts are built even
     *                           when the branch itself needs no check (one word)
     *
     * @return array{ctes: list<string>, params: ParameterBag, fuzzy: ?FuzzyMatch, fast: string, fuzzyFast: string, wideFacet: ?string, bestOrds: array<string, string>,
     *     single: array{fts: array{within: string, holds: array<string, ?string>}|false|null, fuzzy: array{within: string, holds: array<string, ?string>}|false|null},
     *     couplings: array<string, list<string>>}
     */
    private function scored(?string $tsquery, string $plain, ?Node $fuzzyRoot, array $conditions, RankingProfile $profile, Thresholds $thresholds, array $emptyQueries, ?Node $scopedRoot, bool $uncapped, ?int $window = null, ?array $wide = null, bool $coupledFacet = false): array
    {
        $params = new ParameterBag();
        $filters = new FilterCompiler($this->index);
        $table = $this->names->sidecar($this->index);
        $config = $this->names->regconfig($this->index->text);
        // an exact count reads every match; a search and its approximate counts stop at the window (the candidate limit, or more for a page past it)
        $limit = $window ?? $thresholds->limits->candidates;
        $cap = $uncapped ? '' : "\n    LIMIT " . $limit;

        $q = [];
        // the full-text branch finds its candidates through GIN(tsv): "s.tsv @@ <lookup>"
        $lookupQuery = 'q.tsq';
        $lookup = 's.tsv @@ ' . $lookupQuery;
        // A phrase or a scoped word of an unrestricted viewer on an index with several fields: tsv reads them in one vector whose
        // positions are capped at 16 383, so after a long field they and their weights are unreliable (see TsQueryCompiler); the
        // candidates are then looked up in the form a restricted viewer's are, and the recheck decides
        $positional = $this->allowedFields === null && $scopedRoot !== null && count($this->index->fields) > 1
            && (new TsQueryCompiler($this->index))->dependsOnPositions($scopedRoot);
        // the text rank looks every word of its query up in every document: the query without its exclusions (an excluded word is not in a
        // document that matches, so the rank is the same), see TsQueryCompiler::withoutExclusions()
        $rankQuery = 'q.tsq';
        $operands = 1;
        // same_row_as: the positive conditions on a coupled filter, as tests of the value row (nothing, and no bind, without one)
        $couplings = $this->coupled === [] ? [] : $this->couplings($conditions, $params);
        $rankForm = $tsquery === null ? null : TsQueryCompiler::withoutExclusions($tsquery);
        $best = new BestValueRank($this->index, $this->names, $this->allowedFields, $couplings, $rankForm);
        if ($tsquery !== null && $rankForm !== null) {
            $q[] = sprintf('to_tsquery(%s, %s) AS tsq', $config, $params->add($tsquery));
            if ($rankForm !== $tsquery) {
                $q[] = sprintf('to_tsquery(%s, %s) AS tsr', $config, $params->add($rankForm));
                $rankQuery = 'q.tsr';
            }
            $operands = TsQueryCompiler::operands($rankForm);
            // a many field with rank: best ranks by its best single value (BestValueRank): one more q column with the positive words
            // OR-ed, and the work of a ranked document grows with the fields, so the scan budget counts each like BestValueRank::OPERANDS words
            $any = $best->fields === [] ? null : BestValueRank::anyQuery($rankForm);
            if ($any !== null) {
                $q[] = sprintf('to_tsquery(%s, %s) AS tsany', $config, $params->add($any));
                $operands += BestValueRank::OPERANDS * count($best->fields);
            } else {
                $best = null;
            }
            if ($this->allowedFields !== null || $positional) {
                // An excluded word would exclude by every field, the hidden ones too: the lookup is the positive part
                // only (a superset), the recheck below decides; nothing positive to look up leaves the recheck alone.
                // The lookup is in the form a hidden field cannot change: phrases as the AND of their words, no weight labels (the
                // positions of tsv are capped at 16 383, so a long hidden field in front of an allowed one would decide whether a
                // phrase or a weighted word of the allowed field is found there; see TsQueryCompiler).
                $positive = (new TsQueryCompiler($this->index, true, true))->compile($scopedRoot ?? throw new \LogicException('A restricted full-text branch needs the parsed query to recheck.'));
                if ($positive === null) {
                    $lookup = null;
                } elseif ($positive !== $tsquery) {
                    $q[] = sprintf('to_tsquery(%s, %s) AS tsp', $config, $params->add($positive));
                    $lookupQuery = 'q.tsp';
                    $lookup = 's.tsv @@ ' . $lookupQuery;
                }
            }
        }
        $q[] = $plain !== ''
            ? sprintf('%s(%s) AS norm', $this->names->normFunction($this->index->hasCjk()), $params->add($plain))
            : "''::text AS norm";
        $compiler = new FuzzyQueryCompiler($this->index, $thresholds, $this->names, $this->candidates, $this->allowedFields, $this->transpositions, $this->openClass, $this->corrections);
        if ($lookup !== null && $this->allowedFields !== null) {
            // a viewer who holds none of the granted fields looks its words up in the open fields' vectors alone (OpenClass)
            $lookup = $compiler->vectorLookup($lookupQuery);
        }
        // A word scoped to a known field is rechecked against the field's own column (q.sft<n>); a restricted viewer's
        // every word against the allowed fields' columns.
        $scope = $scopedRoot === null ? null : $compiler->scope($scopedRoot, $params, $emptyQueries);
        if ($scope !== null) {
            array_push($q, ...$scope['columns']);
            if ($lookup !== null && $compiler->perFieldLookups()) {
                $lookup = null; // each word is looked up in the allowed fields' own GINs by its predicate: no whole-query `tsv` condition
            }
        }
        $strict = array_values(array_filter([
            $lookup,
            // a restricted query of stop words only has nothing to recheck: it finds nothing, as its tsquery does
            $scope['predicate'] ?? ($this->allowedFields !== null ? 'false' : null),
        ], static fn(?string $part): bool => $part !== null));
        // Per-term fuzzy branch: every word is satisfied exactly or fuzzily, through the query's
        // own AND / OR / NOT. Its per-word values are extra q columns.
        $ordered = $window !== null && !$uncapped;
        // The typo branch selects its best candidates only for a restricted viewer: the first matches the trigram index returns are the
        // first in the physical order of the table, which the size of every field, a hidden one included, shapes. For everyone else that
        // order reveals nothing and the cheap selection (the first matches) stands; a strict match outside it keeps its typo score (below)
        $orderedFuzzy = $ordered && $this->allowedFields !== null;
        $fuzzy = $fuzzyRoot === null ? null : $compiler->compile($fuzzyRoot, $params, $emptyQueries);
        if ($fuzzy !== null) {
            array_push($q, ...$fuzzy->columns);
        }
        $fuzzyPredicate = $fuzzy?->predicate;
        $singleStrict = null;
        $singleFuzzy = null;
        if ($this->single !== [] && $scopedRoot !== null) {
            // manyMatch('single'): the full-text branch and the typo branch (and so the totals, facets and candidates) keep a document
            // only when one value of each named field holds the field's words (singleExists()). One word of one lexeme is in one value
            // by definition, unless the value must also hold a coupled filter value (same_row_as): then, and for the facet of such a
            // filter, the value rows are read
            $oneWord = self::oneWord($scopedRoot);
            if ($tsquery !== null && (!$oneWord || $couplings !== [] || $coupledFacet) && ($singleStrict = $this->singleParts($scopedRoot, $params, $emptyQueries, $thresholds, false, $q)) !== null
                && (!$oneWord || $couplings !== [])) {
                $strict[] = $this->singleExists($singleStrict, $couplings, false);
            }
            if ($fuzzyPredicate !== null && $fuzzyRoot !== null && ($singleFuzzy = $this->singleParts($fuzzyRoot, $params, $emptyQueries, $thresholds, true, $q)) !== null) {
                $fuzzyPredicate .= ' AND ' . $this->singleExists($singleFuzzy, $couplings, true);
            }
        }
        // MATERIALIZED: one row computed once, and the planner must not see the per-word values (see FuzzyQueryCompiler)
        $ctes = ['q AS MATERIALIZED (SELECT ' . implode(', ', $q) . ')'];

        $branches = [];
        // the exact column is the primary field's text: a viewer who may not see it gets no bonus from it
        $primaryAllowed = $this->allowedFields === null || in_array($this->index->primaryField()->name, $this->allowedFields, true);
        $bonuses = [
            $primaryAllowed ? sprintf("CASE WHEN q.norm <> '' AND s.exact = q.norm THEN %s ELSE 0 END::double precision", Sql::float($profile->exactBonus)) : '0::double precision',
            $primaryAllowed ? sprintf("CASE WHEN q.norm <> '' AND s.exact <> q.norm AND left(s.exact, length(q.norm)) = q.norm THEN %s ELSE 0 END::double precision", Sql::float($profile->prefixBonus)) : '0::double precision',
            $this->boostExpression($profile),
            $this->recencyExpression($profile),
        ];
        $filterSql = $filters->compile($conditions, $params);
        $fast = 'fts';
        $wideFacet = null;
        $bestOrds = [];
        if ($tsquery !== null) {
            $fast = $ordered ? 'fts_fast' : 'fts';
            $rank = $this->textRank($profile, $positional, $rankQuery);
            if ($best !== null) {
                $whole = $rank;
                $rank = $best->rank($whole, self::tsRankWeights($profile), $rankQuery);
                foreach (array_values(array_intersect($best->fields, $this->bestValues)) as $field) {
                    $bestOrds[$field] = $best->bestOrd($field, $whole, self::tsRankWeights($profile), $rankQuery);
                }
            }
            $rank .= '::double precision';
            $where = implode(' AND ', $strict) . ' AND ' . $filterSql;
            $n = (int) $window;
            $min = $fuzzy === null && $thresholds->relevance->minScore > 0.0 ? sprintf(' AND %s * w.r_text >= %s', Sql::float($profile->text), Sql::float($thresholds->relevance->minScore)) : '';
            if ($ordered && $wide !== null && $fuzzy === null) {
                $selection = $this->wideSelection($wide, $strict, $rank, $bonuses, $table, $where, $conditions, $filters, $params, $profile, $thresholds, $n, self::scanLimit($this->scanBudget, $operands, $n), $min);
                array_push($ctes, ...$selection['ctes']);
                $wideFacet = $selection['facet'];
            } elseif ($ordered && $best !== null) {
                // With a rank: best field (whose rank is the costly part of a row) every match is ranked once: one scan of the first
                // matches (`fts_scan`, the scan the ordered selection reads) feeds both the fast selection (its first `window` ids,
                // counted only) and the ordered one. When the matches are fewer than the window that scan holds them all, as the
                // fast selection did; when they are more, the fast selection's own ranks were thrown away anyway. A rank: whole
                // index keeps the two scans below (its statement is unchanged).
                $ctes[] = sprintf(
                    "fts_scan AS MATERIALIZED (
    SELECT s.id, %2\$s AS r_text, %3\$s AS exact_bonus, %4\$s AS prefix_bonus, %5\$s AS boost_bonus, %6\$s AS recency_bonus
    FROM %7\$s AS s CROSS JOIN q
    WHERE %8\$s
    LIMIT %9\$d
),
fts_fast AS (
    SELECT id FROM fts_scan LIMIT %1\$d
),
fts AS (
    SELECT id, r_text FROM fts_scan WHERE (SELECT count(*) FROM fts_fast) < %1\$d
    UNION ALL
    SELECT id, r_text FROM (
        SELECT w.id, w.r_text FROM fts_scan AS w
        WHERE (SELECT count(*) FROM fts_fast) >= %1\$d%10\$s
        ORDER BY %11\$s * w.r_text + w.exact_bonus + w.prefix_bonus + w.boost_bonus + w.recency_bonus DESC, w.id
        LIMIT %1\$d
    ) AS o
)",
                    $n,
                    $rank,
                    $bonuses[0],
                    $bonuses[1],
                    $bonuses[2],
                    $bonuses[3],
                    $table,
                    $where,
                    self::scanLimit($this->scanBudget, $operands, $n),
                    $min,
                    Sql::float($profile->text),
                );
            } else {
                $ctes[] = sprintf(
                    "%s AS (
    SELECT s.id, %s AS r_text
    FROM %s AS s CROSS JOIN q
    WHERE %s%s
)",
                    $fast,
                    $rank,
                    $table,
                    $where,
                    $ordered ? "
    LIMIT " . $window : $cap,
                );
                if ($ordered) {
                    $n = (int) $window;
                    // a minimum relevance keeps the documents under it out of the slots; with typo tolerance in the same statement a
                    // document may pass on its typo similarity, so the fast selection's rule (no cut here) stands
                    $min = $fuzzy === null && $thresholds->relevance->minScore > 0.0 ? sprintf(' AND %s * w.r_text >= %s', Sql::float($profile->text), Sql::float($thresholds->relevance->minScore)) : '';
                    $ctes[] = sprintf(
                        "fts AS (
    SELECT id, r_text FROM fts_fast WHERE (SELECT count(*) FROM fts_fast) < %1\$d
    UNION ALL
    SELECT id, r_text FROM (
        SELECT w.id, w.r_text FROM (
            SELECT s.id, %2\$s AS r_text, %3\$s AS exact_bonus, %4\$s AS prefix_bonus, %5\$s AS boost_bonus, %6\$s AS recency_bonus
            FROM %7\$s AS s CROSS JOIN q
            WHERE %8\$s
            LIMIT %9\$d
        ) AS w
        WHERE (SELECT count(*) FROM fts_fast) >= %1\$d%10\$s
        ORDER BY %11\$s * w.r_text + w.exact_bonus + w.prefix_bonus + w.boost_bonus + w.recency_bonus DESC, w.id
        LIMIT %1\$d
    ) AS o
)",
                        $n,
                        $rank,
                        $bonuses[0],
                        $bonuses[1],
                        $bonuses[2],
                        $bonuses[3],
                        $table,
                        $where,
                        self::scanLimit($this->scanBudget, $operands, $n),
                        $min,
                        Sql::float($profile->text),
                    );
                }
            }
        }
        $fuzzyFast = 'fuzzy';
        if ($fuzzy !== null) {
            $fuzzyFast = $orderedFuzzy ? 'fuzzy_fast' : 'fuzzy';
            $ctes[] = sprintf(
                "%s AS (
    SELECT s.id, (%s)::double precision AS r_fuzzy%s
    FROM %s AS s CROSS JOIN q
    WHERE %s AND %s%s
)",
                $fuzzyFast,
                $fuzzy->score,
                $orderedFuzzy ? ', (' . $this->visibleTextSize() . ')::bigint AS w' : '',
                $table,
                $fuzzyPredicate,
                $filterSql,
                $cap,
            );
            if ($orderedFuzzy) {
                $select = sprintf(
                    "SELECT s.id, (%1\$s)::double precision AS r_fuzzy, %2\$s AS exact_bonus, %3\$s AS prefix_bonus, %4\$s AS boost_bonus, %5\$s AS recency_bonus
            FROM %6\$s AS s CROSS JOIN q
            WHERE %7\$s AND %8\$s
            LIMIT %9\$s",
                    $fuzzy->score,
                    $bonuses[0],
                    $bonuses[1],
                    $bonuses[2],
                    $bonuses[3],
                    $table,
                    $fuzzyPredicate,
                    $filterSql,
                    // the rows the work budget allows, by what the first matches weigh in the fields the viewer may see (never a hidden field)
                    sprintf(
                        'greatest(%d, least(%d, (%d / (%d + coalesce((SELECT avg(w) FROM fuzzy_fast), 0)) / %d)::bigint))',
                        $limit,
                        self::scanLimit(min($this->scanBudget, self::TYPO_SCAN_BUDGET), $fuzzy->words, $limit),
                        self::TYPO_WORK_BUDGET,
                        self::TYPO_ROW_BYTES,
                        $fuzzy->words,
                    ),
                );
                $ctes[] = sprintf(
                    "fuzzy AS (
    SELECT id, r_fuzzy FROM fuzzy_fast WHERE (SELECT count(*) FROM fuzzy_fast) < %1\$d
    UNION ALL
    SELECT id, r_fuzzy FROM (
        SELECT w.id, w.r_fuzzy FROM (
            %2\$s
        ) AS w
        WHERE (SELECT count(*) FROM fuzzy_fast) >= %1\$d
        ORDER BY %3\$s * w.r_fuzzy + w.exact_bonus + w.prefix_bonus + w.boost_bonus + w.recency_bonus DESC, w.id
        LIMIT %1\$d
    ) AS o
)",
                    $limit,
                    $select,
                    Sql::float($profile->fuzzy),
                );
            }
            $branches[] = 'SELECT id, 0::double precision AS r_text, r_fuzzy FROM fuzzy';
        }
        if ($tsquery !== null) {
            // A full-text match keeps its typo score when the typo branch cut its candidates off (it holds as many as it may): the
            // match can be outside them, and then it would rank below every typo match inside, an exact word below its look-alikes.
            // The score is the one the typo branch gives it, so a search whose typo branch is not capped is as it was.
            $rescored = $fuzzy !== null && !$uncapped;
            $branches[] = $rescored
                ? sprintf(
                    "SELECT t.id, t.r_text, CASE WHEN (SELECT count(*) FROM %s) >= %d THEN (%s)::double precision ELSE 0::double precision END AS r_fuzzy FROM fts AS t JOIN %s AS s ON s.id = t.id CROSS JOIN q",
                    $fuzzyFast,
                    $limit,
                    $fuzzy->score,
                    $table,
                )
                : 'SELECT id, r_text, 0::double precision AS r_fuzzy FROM fts';
        }
        if ($branches === []) {
            throw new \LogicException('A ranked search needs a full-text query or a fuzzy branch.');
        }
        $ctes[] = sprintf(
            "cand AS (\n    SELECT id, max(r_text) AS r_text, max(r_fuzzy) AS r_fuzzy\n    FROM (%s) AS u\n    GROUP BY id\n)",
            implode(' UNION ALL ', $branches),
        );
        $ctes[] = sprintf(
            "scored AS (
    SELECT c.id, c.r_text, c.r_fuzzy,
        %s * c.r_text + %s * c.r_fuzzy AS relevance,
        %s AS exact_bonus,
        %s AS prefix_bonus,
        %s AS boost_bonus,
        %s AS recency_bonus
    FROM cand AS c JOIN %s AS s ON s.id = c.id CROSS JOIN q
)",
            Sql::float($profile->text),
            Sql::float($profile->fuzzy),
            $bonuses[0],
            $bonuses[1],
            $bonuses[2],
            $bonuses[3],
            $table,
        );

        return ['ctes' => $ctes, 'params' => $params, 'fuzzy' => $fuzzy, 'fast' => $fast, 'fuzzyFast' => $fuzzyFast, 'wideFacet' => $wideFacet, 'bestOrds' => $bestOrds,
            'single' => ['fts' => $tsquery === null ? false : $singleStrict, 'fuzzy' => $fuzzy === null ? false : $singleFuzzy], 'couplings' => $couplings];
    }

    /**
     * The facets of a group in one statement, whatever their number: the candidates are evaluated once (`fc` holds the filter column
     * of each facet for every match) and each facet is one `GROUP BY` branch, tagged with its position in `$filters` (`f`).
     * `$conditions` are the conditions of the group: the search's own, or without the ones on the filters of a facet that leaves
     * its own out (such a group selects its own candidates).
     * Rows: f, rk (the facet's own order: count descending, then the value), value (as text), n; ordered by f, rk.
     *
     * @param non-empty-list<string> $filters
     * @param list<Condition>        $conditions
     * @param list<string>           $emptyQueries
     *
     * @return array{sql: string, params: array<string, scalar|null>, readsWordThreshold: bool}
     */
    public function facets(array $filters, ?string $tsquery, string $plain, ?Node $fuzzyRoot, array $conditions, RankingProfile $profile, Thresholds $thresholds, int $values, bool $exact, array $emptyQueries = [], ?Node $scopedRoot = null): array
    {
        $coupled = array_values(array_filter($filters, fn(string $f): bool => isset($this->coupled[$f])));
        ['ctes' => $ctes, 'params' => $params, 'fuzzy' => $fuzzy, 'single' => $single, 'couplings' => $couplings] = $this->scored($tsquery, $plain, $fuzzyRoot, $conditions, $profile, $thresholds, $emptyQueries, $scopedRoot, $exact, $thresholds->limits->candidates, coupledFacet: $coupled !== []);
        $ctes[] = sprintf(
            "fc AS (
    SELECT %s
    FROM scored AS sc JOIN %s AS s ON s.id = sc.id%s
    WHERE sc.relevance >= %s
)",
            $coupled === [] ? self::facetColumns($filters) : implode(', ', array_map(fn(string $filter, int $i): string => sprintf(
                '%s AS v%d',
                in_array($filter, $coupled, true) ? $this->coupledValues($filter, $single, $couplings) : 's.' . FilterCompiler::column($filter),
                $i,
            ), $filters, array_keys($filters))),
            $this->names->sidecar($this->index),
            $coupled === [] ? '' : ' CROSS JOIN q',
            Sql::float($thresholds->relevance->minScore),
        );

        return ['sql' => $this->facetBranches($ctes, $filters, $values, $coupled), 'params' => $params->all(), 'readsWordThreshold' => $fuzzy?->readsWordThreshold === true];
    }

    /**
     * The facet values of a coupled filter (same_row_as) for the candidate `s`: the values `x` of its document-level array for which the
     * search with `filter = x` added finds the document, i.e. a branch that found it also finds it when the value row that holds the words
     * must hold `x` (with the search's own coupled conditions). So choosing a facet value shows as many hits as it counts. A document with
     * no value at all keeps NULL (the "no value" bucket, the document-level null check); one whose values all fail counts in no bucket.
     *
     * @param array{fts: array{within: string, holds: array<string, ?string>}|false|null, fuzzy: array{within: string, holds: array<string, ?string>}|false|null} $single
     * @param array<string, list<string>>                                                                                                                         $couplings
     */
    private function coupledValues(string $filter, array $single, array $couplings): string
    {
        $field = $this->coupled[$filter];
        $column = 's.' . FilterCompiler::column($filter);
        $withX = $couplings;
        $withX[$field][] = self::coupling($this->names->sameRowColumnName($this->index->filter($filter)), 'ARRAY[u.x]');
        $branches = [];
        foreach (['fts' => false, 'fuzzy' => true] as $cte => $fuzzy) {
            $parts = $single[$cte];
            if ($parts === false) {
                continue; // the search has no such branch
            }
            $found = sprintf('EXISTS (SELECT 1 FROM %s AS b WHERE b.id = s.id)', $cte);
            // no single-value check in the branch (no word asks a value): the document-level filter decides, as the search does
            $branches[] = $parts === null ? $found : $found . ' AND ' . $this->singleExists($parts, $withX, true);
        }

        return sprintf(
            'CASE WHEN coalesce(cardinality(%1$s), 0) = 0 THEN NULL ELSE ARRAY(SELECT u.x FROM unnest(%1$s) AS u(x) WHERE %2$s) END',
            $column,
            $branches === [] ? 'true' : '(' . implode(') OR (', $branches) . ')',
        );
    }

    /**
     * The facets over the very documents a ranked search selected (its `cand_ids`, see ranked()): the same candidates as the hits, found
     * once, and no second selection that could differ. One statement for any number of facets, in the form of facets().
     *
     * @param list<int|string>       $ids
     * @param non-empty-list<string> $filters
     *
     * @return array{sql: string, params: array<string, scalar|null>}
     */
    public function facetsOf(array $ids, array $filters, int $values): array
    {
        $params = new ParameterBag();
        $ctes = [sprintf(
            "fc AS (
    SELECT %s
    FROM %s AS s
    WHERE s.id = ANY(CAST(%s AS %s[]))
)",
            self::facetColumns($filters),
            $this->names->sidecar($this->index),
            $params->add(Sql::arrayLiteral($ids)),
            Types::id($this->index->idType),
        )];

        return ['sql' => $this->facetBranches($ctes, $filters, $values), 'params' => $params->all()];
    }

    /**
     * The facets of a search without text in one statement (see facets()).
     *
     * @param non-empty-list<string> $filters
     * @param list<Condition>        $conditions
     *
     * @return array{sql: string, params: array<string, scalar|null>}
     */
    public function browseFacets(array $filters, array $conditions, Thresholds $thresholds, int $values, bool $exact): array
    {
        $params = new ParameterBag();
        $ctes = [sprintf(
            "fc AS (
    SELECT %s FROM %s AS s WHERE %s%s
)",
            self::facetColumns($filters),
            $this->names->sidecar($this->index),
            (new FilterCompiler($this->index))->compile($conditions, $params),
            $exact ? '' : self::firstById($thresholds->limits->candidates),
        )];

        return ['sql' => $this->facetBranches($ctes, $filters, $values), 'params' => $params->all()];
    }

    /**
     * The documents a capped count over a search without text reads: the first `$limit` by id, whatever the order of the heap
     * (which the size of every field, a hidden one included, shapes). Lower bounds, like every capped count.
     */
    private static function firstById(int $limit): string
    {
        return "
    ORDER BY s.id
    LIMIT " . $limit;
    }

    /**
     * @param non-empty-list<string> $filters
     */
    private static function facetColumns(array $filters): string
    {
        return implode(', ', array_map(static fn(string $filter, int $i): string => sprintf('s.%s AS v%d', FilterCompiler::column($filter), $i), $filters, array_keys($filters)));
    }

    /**
     * The strict selection of a page and of ONE facet that leaves a condition out, from one scan. The page counts the matches that
     * pass every condition; the facet the matches that pass all but the left-out ones, so its candidates are the best `$n` of a
     * wider set. `wide` scans that wider set once (at most `$scan` matches, the bound of the ordered selection) and flags the
     * matches that also pass the left-out conditions (`in_page`). When the scan was not cut (fewer than `$scan` rows) the matches
     * of the page are exactly the flagged ones, so the page selects from `wide`; when it was cut, the page keeps its own scan
     * (the first `$scan` matches that pass every condition), which only then runs ("never executed" otherwise). The facet
     * always selects from `wide`: that is the scan its own statement would have made.
     *
     * @param array{conditions: list<Condition>, filter: string, values: int} $wide
     * @param list<string>                                                      $strict
     * @param list<string>                                                      $bonuses
     * @param list<Condition>                                                   $conditions
     *
     * @return array{ctes: list<string>, facet: string}
     */
    private function wideSelection(array $wide, array $strict, string $rank, array $bonuses, string $table, string $where, array $conditions, FilterCompiler $filters, ParameterBag $params, RankingProfile $profile, Thresholds $thresholds, int $n, int $scan, string $min): array
    {
        $left = array_values(array_filter($conditions, static fn(Condition $c): bool => !in_array($c, $wide['conditions'], true)));
        $wideWhere = implode(' AND ', $strict) . ' AND ' . $filters->compile($wide['conditions'], $params);
        $inPage = $filters->compile($left, $params);
        $complete = sprintf('(SELECT count(*) FROM wide) < %d', $scan);
        $cut = sprintf('(SELECT count(*) FROM wide) >= %d', $scan);
        $order = sprintf('%s * w.r_text + w.e0 + w.e1 + w.e2 + w.e3 DESC, w.id', Sql::float($profile->text));
        $ctes = [
            sprintf(
                "wide AS MATERIALIZED (\n    SELECT s.id, %s AS r_text, %s AS e0, %s AS e1, %s AS e2, %s AS e3, (%s) AS in_page, s.%s AS v0\n    FROM %s AS s CROSS JOIN q\n    WHERE %s\n    LIMIT %d\n)",
                $rank,
                $bonuses[0],
                $bonuses[1],
                $bonuses[2],
                $bonuses[3],
                $inPage,
                FilterCompiler::column($wide['filter']),
                $table,
                $wideWhere,
                $scan,
            ),
            sprintf(
                "fts_fast AS (\n    SELECT x.id, x.r_text FROM (SELECT id, r_text FROM wide WHERE in_page LIMIT %1\$d) AS x WHERE %2\$s\n    UNION ALL\n    SELECT y.id, y.r_text FROM (SELECT s.id, %3\$s AS r_text FROM %4\$s AS s CROSS JOIN q WHERE %5\$s LIMIT %1\$d) AS y WHERE %6\$s\n)",
                $n,
                $complete,
                $rank,
                $table,
                $where,
                $cut,
            ),
            sprintf(
                "fts AS (
    SELECT id, r_text FROM fts_fast WHERE (SELECT count(*) FROM fts_fast) < %1\$d
    UNION ALL
    SELECT id, r_text FROM (
        SELECT w.id, w.r_text FROM (
            SELECT id, r_text, e0, e1, e2, e3 FROM wide WHERE in_page AND %2\$s
            UNION ALL
            SELECT t.id, t.r_text, t.e0, t.e1, t.e2, t.e3 FROM (
                SELECT s.id, %3\$s AS r_text, %4\$s AS e0, %5\$s AS e1, %6\$s AS e2, %7\$s AS e3
                FROM %8\$s AS s CROSS JOIN q
                WHERE %9\$s
                LIMIT %10\$d
            ) AS t WHERE %11\$s
        ) AS w
        WHERE (SELECT count(*) FROM fts_fast) >= %1\$d%12\$s
        ORDER BY %13\$s
        LIMIT %1\$d
    ) AS o
)",
                $n,
                $complete,
                $rank,
                $bonuses[0],
                $bonuses[1],
                $bonuses[2],
                $bonuses[3],
                $table,
                $where,
                $scan,
                $cut,
                $min,
                $order,
            ),
            sprintf(
                "wfts AS (
    SELECT id, r_text FROM wide WHERE %2\$s
    UNION ALL
    SELECT id, r_text FROM (
        SELECT w.id, w.r_text FROM wide AS w
        WHERE (SELECT count(*) FROM wide) >= %1\$d%3\$s
        ORDER BY %4\$s
        LIMIT %1\$d
    ) AS o
)",
                $n,
                sprintf('(SELECT count(*) FROM wide) < %d', $n),
                $min,
                $order,
            ),
            sprintf(
                "wf AS (\n    SELECT w.v0 FROM wfts AS f JOIN wide AS w ON w.id = f.id\n    WHERE %s * f.r_text + %s * 0::double precision >= %s\n)",
                Sql::float($profile->text),
                Sql::float($profile->fuzzy),
                Sql::float($thresholds->relevance->minScore),
            ),
        ];
        $branch = $this->facetBranch(0, $wide['filter'], $wide['values'], 'wf');

        return ['ctes' => $ctes, 'facet' => sprintf('(SELECT json_agg(json_build_array(b.value, b.n) ORDER BY b.rk) FROM (%s) AS b) AS wide_facet', $branch)];
    }

    /** One GROUP BY branch of a facet over `$from`: see facetBranches(). */
    private function facetBranch(int $i, string $filter, int $values, string $from, bool $coupled = false): string
    {
        $cast = $this->index->filter($filter)->type === FilterType::Bool ? 'g.value::int::text' : 'g.value::text';
        if ($this->index->filter($filter)->many !== null) {
            // a many filter's column holds the array of the document's distinct values: one row per value, so a document counts once
            // for each of its values (and in the NULL bucket when it has none), never twice for the same one. A coupled filter's
            // (coupledValues()) is NULL for no value at all and empty when no value finds the document: that one counts nowhere
            $from = sprintf('(SELECT u.x AS v%1$d FROM %2$s AS t LEFT JOIN LATERAL unnest(t.v%1$d) AS u(x) ON true%3$s) AS mv', $i, $from, $coupled ? sprintf(' WHERE t.v%d IS NULL OR u.x IS NOT NULL', $i) : '');
        }

        return sprintf(
            'SELECT %1$d AS f, g.rk, %2$s AS value, g.n FROM (SELECT v%1$d AS value, count(*) AS n, row_number() OVER (ORDER BY count(*) DESC, v%1$d NULLS LAST) AS rk FROM %4$s GROUP BY v%1$d ORDER BY rk LIMIT %3$d) AS g',
            $i,
            $cast,
            $values,
            $from,
        );
    }

    /**
     * One GROUP BY branch per facet over `fc`: the same order and limit as facet() (count descending, then the value in
     * its own type, NULL last), kept in `rk`; the value travels as text (a bool as 1 / 0) so the branches can be united.
     *
     * @param list<string>           $ctes
     * @param non-empty-list<string> $filters
     * @param list<string>           $coupled the filters whose column holds coupledValues()
     */
    private function facetBranches(array $ctes, array $filters, int $values, array $coupled = []): string
    {
        $branches = [];
        foreach ($filters as $i => $filter) {
            $branches[] = $this->facetBranch($i, $filter, $values, 'fc', in_array($filter, $coupled, true));
        }

        return sprintf("WITH %s
%s
ORDER BY f, rk", implode(",
", $ctes), implode("
UNION ALL
", $branches));
    }

    /**
     * The exact number of documents a ranked search finds, without the candidate limit.
     *
     * @param list<Condition> $conditions
     * @param list<string>    $emptyQueries
     *
     * @return array{sql: string, params: array<string, scalar|null>, readsWordThreshold: bool}
     */
    public function exactTotal(?string $tsquery, string $plain, ?Node $fuzzyRoot, array $conditions, RankingProfile $profile, Thresholds $thresholds, array $emptyQueries = [], ?Node $scopedRoot = null): array
    {
        ['ctes' => $ctes, 'params' => $params, 'fuzzy' => $fuzzy] = $this->scored($tsquery, $plain, $fuzzyRoot, $conditions, $profile, $thresholds, $emptyQueries, $scopedRoot, true);
        $sql = sprintf("WITH %s\nSELECT count(*) AS total FROM scored WHERE relevance >= %s", implode(",\n", $ctes), Sql::float($thresholds->relevance->minScore));

        return ['sql' => $sql, 'params' => $params->all(), 'readsWordThreshold' => $fuzzy?->readsWordThreshold === true];
    }

    /**
     * The exact number of documents a search without text finds.
     *
     * @param list<Condition> $conditions
     *
     * @return array{sql: string, params: array<string, scalar|null>}
     */
    public function browseExactTotal(array $conditions): array
    {
        $params = new ParameterBag();
        $sql = sprintf('SELECT count(*) AS total FROM %s AS s WHERE %s', $this->names->sidecar($this->index), (new FilterCompiler($this->index))->compile($conditions, $params));

        return ['sql' => $sql, 'params' => $params->all()];
    }

    /**
     * The empty-result relaxation probe: per leaf, whether at least one document of the searched
     * set (filters and tenant included) matches it on its own, with the condition the search
     * uses for it. One row, one boolean column l<i> per leaf (NULL for a stop word); each EXISTS
     * stops at the first row of its materialized CTE.
     *
     * @param list<Node>      $leaves
     * @param bool            $fuzzy        whether the fuzzy branch is eligible (then long enough words may match by trigram)
     * @param list<Condition> $conditions
     * @param list<string>    $emptyQueries leaf tsqueries the text configuration reduces to nothing (stop words)
     *
     * @return array{sql: string, params: array<string, scalar|null>, readsWordThreshold: bool}
     */
    public function probe(array $leaves, bool $fuzzy, array $conditions, Thresholds $thresholds, array $emptyQueries = []): array
    {
        $params = new ParameterBag();
        $filters = new FilterCompiler($this->index);
        $table = $this->names->sidecar($this->index);
        $compiler = new FuzzyQueryCompiler($this->index, $thresholds, $this->names, [], $this->allowedFields, $this->transpositions, $this->openClass);
        $compiled = $compiler->leafConditions($leaves, $params, $emptyQueries, $fuzzy);
        if (array_filter($compiled['predicates'], static fn(?string $p): bool => $p !== null) === []) {
            throw new \LogicException('A relaxation probe needs at least one leaf that is not a stop word.');
        }
        // a restricted viewer's word on a field it may not see is "false", with no value: q still needs a column
        if ($compiled['columns'] === []) {
            $compiled['columns'] = ['NULL AS none'];
        }

        // One MATERIALIZED CTE per leaf: it is planned for full retrieval, so the planner reads the
        // GIN indexes (bitmap scans) instead of a scan that stops at the first match, which reads
        // the whole table for a word that matches nothing; EXISTS over it still stops at the first
        // row. Planner settings (enable_seqscan ...) would do the same, but they would leak into
        // the caller's transaction.
        $ctes = ['q AS MATERIALIZED (SELECT ' . implode(', ', $compiled['columns']) . ')'];
        $columns = [];
        foreach ($compiled['predicates'] as $i => $predicate) {
            if ($predicate === null) {
                $columns[] = sprintf('    NULL::boolean AS l%d', $i);

                continue;
            }
            $ctes[] = sprintf('m%d AS MATERIALIZED (SELECT 1 FROM %s AS s CROSS JOIN q WHERE %s AND %s)', $i, $table, $predicate, $filters->compile($conditions, $params));
            $columns[] = sprintf('    EXISTS (SELECT 1 FROM m%1$d) AS l%1$d', $i);
        }
        $sql = sprintf("WITH %s
SELECT
%s", implode(",
     ", $ctes), implode(",
", $columns));

        return ['sql' => $sql, 'params' => $params->all(), 'readsWordThreshold' => $compiler->readsWordThreshold()];
    }

    /**
     * No search text: filter-only browsing, ordered by boost / recency, then id, over the first `window` documents of that order
     * (the candidate limit, or more for a page past it).
     *
     * @param list<Condition> $conditions
     *
     * @return array{sql: string, params: array<string, scalar|null>}
     */
    public function browse(array $conditions, RankingProfile $profile, Thresholds $thresholds, int $limit, int $offset): array
    {
        $params = new ParameterBag();
        $where = (new FilterCompiler($this->index))->compile($conditions, $params);
        $table = $this->names->sidecar($this->index);
        $score = sprintf('(%s + %s)', $this->boostExpression($profile), $this->recencyExpression($profile));

        $sql = sprintf(
            "WITH b AS (\n    SELECT s.id, %s AS boost_bonus, %s AS recency_bonus, %s AS sort_score\n    FROM %s AS s\n    WHERE %s\n    ORDER BY sort_score DESC, s.id\n    LIMIT %d\n), page AS (\n    SELECT id, 0::double precision AS r_text, 0::double precision AS r_fuzzy, 0::double precision AS relevance,\n        0::double precision AS exact_bonus, 0::double precision AS prefix_bonus, boost_bonus, recency_bonus,\n        boost_bonus + recency_bonus AS score\n    FROM b\n    ORDER BY score DESC, id\n    LIMIT %d OFFSET %d\n)\nSELECT m.total, 0 AS fts_n, 0 AS fuzzy_n, page.*\nFROM (SELECT count(*) AS total FROM b) AS m\nLEFT JOIN page ON TRUE\nORDER BY page.score DESC NULLS LAST, page.id",
            $this->boostExpression($profile),
            $this->recencyExpression($profile),
            $score,
            $table,
            $where,
            self::window($thresholds, $limit, $offset),
            $limit,
            $offset,
        );

        return ['sql' => $sql, 'params' => $params->all()];
    }

    /**
     * manyMatch('single') (spec 0.12 section 5.3): one value of each named field must hold every word the document needs from it.
     *
     *   ([full-text branch: s.n_F <= 1 OR] EXISTS (SELECT 1 FROM (SELECT ''::tsvector AS t, ''::text AS z
     *                          UNION ALL SELECT v.t, v.z FROM <values> AS v WHERE v.doc = s.id AND v.field = 'F') AS v1 [CROSS JOIN ... AS v2]
     *           WHERE <the positive part of the query, word by word on the visible fields' own columns, F's bound to v1.t / v1.z>))
     *
     * The empty row is "no value needed" (every word in another field); several named fields are their values' cross product (at most
     * `limit` x `limit` rows per candidate). Only the viewer's visible fields' columns are read (FuzzyQueryCompiler::withinValues() on
     * a compiler made with them), and only the rows of a named field, which ManyMatchFields made sure the viewer may see. An excluded
     * word is not in it: the statement's own predicate excludes the document when any value holds it. The q columns it adds are
     * named after `$fuzzy` (`me…`, `mf…`).
     *
     * same_row_as: `$couplings` adds, per field, conditions on the value row itself (couplings()): the row that holds the words must also
     * hold the filter value. With one, the full-text shortcut on the value count is not taken (one value holding the words says nothing
     * about the city of a child row whose value is NULL, which the filter's document-level array still holds).
     *
     * @param array{within: string, holds: array<string, ?string>} $parts     from singleParts()
     * @param array<string, list<string>>                          $couplings field => conditions on its value row `v`
     */
    private function singleExists(array $parts, array $couplings, bool $fuzzy): string
    {
        $from = [];
        $few = [];
        foreach ($this->single as $i => $field) {
            $conditions = array_values(array_filter([$parts['holds'][$field] ?? null, ...($couplings[$field] ?? [])], static fn(?string $c): bool => $c !== null));
            // the empty row first: a document whose words are all in other fields passes without reading a value
            $from[] = sprintf(
                "(SELECT ''::tsvector AS t, ''::text AS z UNION ALL SELECT v.t, v.z FROM %s AS v WHERE v.doc = s.id AND v.field = %s%s) AS v%d",
                $this->names->values($this->index),
                Sql::string($field),
                $conditions === [] ? '' : ' AND ' . implode(' AND ', $conditions),
                $i + 1,
            );
            $few[] = sprintf('s.%s <= 1', Sql::ident($this->names->valueCountName($field)));
        }
        $exists = sprintf('EXISTS (SELECT 1 FROM %s WHERE %s)', implode(' CROSS JOIN ', $from), $parts['within']);

        // The full-text branch: a document with at most one value in each named field (its stored count; NULL before the reindex
        // wrote it: the values are read) passes on the statement's own predicate, which is then exactly the per-field form: every
        // word is a lexeme of one field's column (tsv is the fields joined, so a phrase over a field boundary is the per-field
        // form's joined vectors), and the one value is the field's whole column. The typo branch has no such shortcut: its own
        // predicate reads `fz` (every field joined) for an unrestricted viewer, where a typo word can match ACROSS a field boundary
        // ("kisanna" over the name "Kiss" and the address "Anna utca 1"), which the per-field form never does; the result must not
        // depend on how many values a document has, nor on whether the count is filled.
        return $fuzzy || $couplings !== [] ? $exists : sprintf('(%s OR %s)', implode(' AND ', $few), $exists);
    }

    /**
     * The `same_row_as` conditions of a search, per field: each positive condition (`=` a value, IN) on a coupled filter (`$this->coupled`)
     * as a test of the value row `v`: `coalesce(v.fr && ARRAY[...], true)`, so a row that does not know its value yet (NULL: written before
     * the option) passes as the document-level filter did. Null checks and the other operators stay document-level. Binds the values as
     * FilterCompiler does; [] (and no bind) when nothing is coupled.
     *
     * @param list<Condition> $conditions
     *
     * @return array<string, list<string>>
     */
    private function couplings(array $conditions, ParameterBag $params): array
    {
        $couplings = [];
        foreach ($conditions as $condition) {
            $field = $this->coupled[$condition->filter] ?? null;
            if ($field === null || $condition->value === null || ($condition->operator !== Operator::Eq && $condition->operator !== Operator::In)) {
                continue;
            }
            $filter = $this->index->filter($condition->filter);
            $values = $condition->operator === Operator::In ? (is_array($condition->value) ? array_values($condition->value) : []) : [$condition->value];
            if ($values === []) {
                continue; // IN () finds nothing at the document level already
            }
            $couplings[$field][] = self::coupling($this->names->sameRowColumnName($filter), 'ARRAY[' . implode(', ', array_map(static fn(mixed $v): string => $params->add($filter->type->normalize($v, $filter->name)), $values)) . ']::text[]');
        }

        return $couplings;
    }

    /** One condition on the value row `v`: its filter value is in `$array`, or it is not known (NULL: today's document-level filter). */
    private static function coupling(string $column, string $array): string
    {
        return sprintf('coalesce(v.%s && %s, true)', Sql::ident($column), $array);
    }

    /**
     * @param list<string> $emptyQueries
     * @param list<string> $q            the q columns, extended
     *
     * @return array{within: string, holds: array<string, ?string>}|null see singleExists(); null when the query asks nothing of a value
     */
    private function singleParts(Node $root, ParameterBag $params, array $emptyQueries, Thresholds $thresholds, bool $fuzzy, array &$q): ?array
    {
        $prefix = $fuzzy ? 'mf' : 'me';
        $aliases = [];
        foreach ($this->single as $i => $field) {
            $aliases[$field] = 'v' . ($i + 1);
        }
        $compiler = new FuzzyQueryCompiler($this->index, $thresholds, $this->names, [], $this->allowedFields ?? $this->index->fieldNames(), $this->transpositions);
        $within = $compiler->withinValues($root, $params, $emptyQueries, $aliases, $fuzzy, $prefix);
        if ($within === null) {
            return null;
        }
        array_push($q, ...$within['columns']);
        $words = self::mayHold($root);
        $holds = [];
        foreach ($this->single as $i => $field) {
            // Only the values that can hold a word of the query take part: every leaf, and each lexeme of a leaf of several (a
            // phrase over the field's boundary needs one of them), on the value alone (a compiler that sees the field only). Exact:
            // a value that holds none satisfies no word the empty row does not, and joined between two columns it can only part
            // a phrase, so the empty row passes whenever it would; the cross product of several fields spans only these values.
            $one = (new FuzzyQueryCompiler($this->index, $thresholds, $this->names, [], [$field], $this->transpositions))
                ->withinValues(new AnyOf($words), $params, $emptyQueries, [$field => 'v'], $fuzzy, $prefix . 'r' . ($i + 1));
            if ($one !== null) {
                array_push($q, ...$one['columns']);
            }
            $holds[$field] = $one['predicate'] ?? null;
        }

        return ['within' => $within['predicate'], 'holds' => $holds];
    }

    /**
     * Whether the positive part of the query is ONE word of one lexeme (`budapest`, `address:szeged`, `buda*`): a full-text match of it
     * is in one value (or in another field) by definition, so the single-value check of the full-text branch can only agree.
     */
    private static function oneWord(Node $root): bool
    {
        $leaves = self::positive($root);
        if (count($leaves) !== 1) {
            return false;
        }
        $leaf = $leaves[0] instanceof FieldScoped ? $leaves[0]->node : $leaves[0];

        return $leaf instanceof Term && count(TsQueryCompiler::lexemes($leaf->text)) === 1;
    }

    /**
     * The words a value must hold one of to take part in the single-value check: the positive leaves, and for a leaf of several lexemes
     * (a phrase, `usb-c`) each lexeme as a prefix word (a superset: the value may hold one end of a phrase over a boundary).
     *
     * @return list<Node>
     */
    private static function mayHold(Node $root): array
    {
        $words = [];
        foreach (self::positive($root) as $leaf) {
            $words[] = $leaf;
            $inner = $leaf instanceof FieldScoped ? $leaf->node : $leaf;
            assert($inner instanceof Term || $inner instanceof Phrase, 'a positive leaf is a word or a phrase, scoped or not');
            $lexemes = TsQueryCompiler::lexemes($inner instanceof Term ? $inner->text : implode(' ', $inner->words));
            if (count($lexemes) > 1) {
                foreach ($lexemes as $lexeme) {
                    $term = new Term($lexeme, true, true);
                    $words[] = $leaf instanceof FieldScoped ? new FieldScoped($leaf->field, $term) : $term;
                }
            }
        }

        return $words;
    }

    /** @return list<Node> the positive leaves */
    private static function positive(Node $node): array
    {
        return match (true) {
            $node instanceof Not => [],
            $node instanceof AllOf, $node instanceof AnyOf => array_merge([], ...array_map(self::positive(...), $node->nodes)),
            default => [$node],
        };
    }

    /**
     * The text rank of a full-text candidate: ts_rank_cd of the vector the viewer reads (Names::visibleVector()). A document that `tsv`
     * does not match but the search found anyway (a phrase or a scoped word after a long field, see TsQueryCompiler) has no
     * usable rank on tsv, whose positions and weights were capped: it is ranked on the fields' own vectors (the best of the
     * first field's and of every run of later fields, Names::laterVectors()). A document tsv matches keeps its rank. Thanks to the
     * tsv_capped column only a document that is capped (or not known to be: NULL) can be one of those, so every other document
     * is ranked on tsv without even the check.
     */
    private function textRank(RankingProfile $profile, bool $positional, string $rankQuery = 'q.tsq'): string
    {
        $weights = self::tsRankWeights($profile);
        $rank = static fn(string $vector): string => sprintf("ts_rank_cd('%s'::real[], %s, %s, 32)", $weights, $vector, $rankQuery);
        if (!$positional) {
            return $rank($this->names->visibleVector($this->index, $this->allowedFields));
        }
        // the fields' vectors come from a subquery on the document's own row (see FuzzyQueryCompiler::matches()): the other rows pay nothing
        $own = [$this->names->fieldVector($this->index, $this->index->fieldNames()[0], 'c.'), ...array_map(static fn(string $v): string => '(' . $v . ')', $this->names->laterVectors($this->index, 'c'))];

        return sprintf(
            'CASE WHEN s.%s IS NOT FALSE AND NOT (s.tsv @@ q.tsq) THEN (SELECT GREATEST(%s) FROM %s AS c WHERE c.id = s.id) ELSE %s END',
            PostgresSchemaGenerator::CAPPED_COLUMN,
            implode(', ', array_map($rank, $own)),
            $this->names->sidecar($this->index),
            $rank('s.tsv'),
        );
    }

    /**
     * The uncompressed size of the typo-tolerant text a restricted viewer may see, as a SQL expression of the row: the work budget of the ordered
     * typo selection counts it. Only the allowed fields' own columns, never `fz` or a hidden field's: the budget, and with it the
     * candidates, must not depend on what a hidden field holds.
     */
    private function visibleTextSize(): string
    {
        $parts = [];
        foreach ($this->index->fields as $field) {
            if ($field->fuzzy && in_array($field->name, $this->allowedFields ?? [], true)) {
                $parts[] = sprintf('coalesce(octet_length(%s), 0)', $this->names->fieldFuzzy($this->index, $field->name));
            }
        }

        return $parts === [] ? '0' : implode(' + ', $parts);
    }

    private function boostExpression(RankingProfile $profile): string
    {
        return $this->index->boostColumn !== null && $profile->boost > 0.0
            ? sprintf('%s * coalesce(s.boost, 0)', Sql::float($profile->boost))
            : '0::double precision';
    }

    /** Exponential decay: a document $halfLife days old gets half of the recency weight. */
    private function recencyExpression(RankingProfile $profile): string
    {
        if ($this->index->recencyColumn === null || $profile->recency <= 0.0) {
            return '0::double precision';
        }

        return sprintf(
            'coalesce(%s * exp(-0.6931471805599453 * greatest(extract(epoch FROM (now() - s.recency_at)), 0) / (86400.0 * %s)), 0)',
            Sql::float($profile->recency),
            Sql::float($profile->recencyHalfLifeDays),
        );
    }

    /** PostgreSQL ts_rank weights array literal, ordered {D, C, B, A}. */
    private static function tsRankWeights(RankingProfile $profile): string
    {
        $w = $profile->labelWeights;

        return sprintf('{%s,%s,%s,%s}', Sql::float($w['D']), Sql::float($w['C']), Sql::float($w['B']), Sql::float($w['A']));
    }
}
