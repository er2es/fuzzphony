<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\EngineFailure;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Query\Ast\Node;
use Fuzzphony\Core\Query\Ast\NodeInspector;
use Fuzzphony\Core\Query\QueryRenderer;
use Fuzzphony\Core\Query\SynonymExpander;
use Fuzzphony\Core\Ranking\Thresholds;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Text\CjkTokenizer;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Sql\Delete;
use Fuzzphony\Engine\Postgres\Sql\Transpositions;

/**
 * @internal The vocabulary of an index (the words of its typo-tolerant text with their document counts): building it, completing a
 * prefix from it, and the did-you-mean lookup that corrects a mistyped word with it.
 */
final class VocabularyService
{
    /**
     * The trigram similarity a vocabulary word needs to be a candidate of the did-you-mean lookup (and the rescue). A letter
     * replaced in the middle of a 4-letter word leaves 2 of 8 trigrams in common, exactly 0.25 (0.3 missed 40% of the
     * one-edit typos of 4-letter words); a swap in a 6-letter word leaves 0.27. Lower finds nothing more and reads more.
     */
    private const float SUGGEST_SIMILARITY = 0.25;

    /** How many times the documents of the next candidate the likeliest word needs to be the correction (corrections()). */
    private const int CLEAR_LEAD = 2;

    /** What each edit takes off the score of a correction's hit (1.0, the score of an exact hit, less this per edit). */
    private const float CORRECTION_STEP = 0.05;

    /** The vocabulary word as a LIKE pattern for itself (backslash is the default escape): a word with a percent sign or underscore matches only itself. */
    private const string LIKE_ESCAPED = "replace(replace(replace(v.word, chr(92), chr(92) || chr(92)), '%', chr(92) || '%'), '_', chr(92) || '_')";

    /** @var array<string, true> vocabulary tables this service has seen exist and be readable; only a positive answer is kept (see suggest()) */
    private array $readable = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly Names $names,
        private readonly SearchSession $session,
        private readonly EngineGuard $guard,
    ) {}

    /** Forgets which vocabulary tables were found readable, so a table created or dropped since is looked at again. */
    public function reset(): void
    {
        $this->readable = [];
    }

    /**
     * The words of the index's typo-tolerant text and in how many documents each occurs, built from
     * the live index table. One transaction deletes the old words and inserts the new ones, so readers
     * (only "did you mean" reads it) keep the old words until it commits and never wait; it takes no
     * ACCESS EXCLUSIVE lock, needs no TRUNCATE or TEMPORARY privilege (the role needs SELECT, INSERT and
     * DELETE on the table) and may join a caller's transaction. An advisory lock keeps two rebuilds of
     * the same index from running at once.
     */
    public function rebuild(IndexDefinition $index): int
    {
        $vocabulary = $this->names->vocabulary($index);

        $hint = sprintf('Run "bin/console fuzzphony:schema --apply" to create %1$s, and give the reindexing role SELECT, INSERT and DELETE on it (GRANT ... ON ALL TABLES IN SCHEMA covers it once the table exists).', $vocabulary);

        return $this->guard->run('vocabulary', function () use ($index, $vocabulary, $hint): int {
            $granted = $this->connection->fetchValue(
                "SELECT to_regclass(:a) IS NOT NULL AND has_table_privilege(to_regclass(:b), 'INSERT') AND has_table_privilege(to_regclass(:c), 'DELETE')",
                ['a' => $vocabulary, 'b' => $vocabulary, 'c' => $vocabulary],
            );
            if ($granted !== true) {
                throw new EngineFailure(sprintf("Fuzzphony vocabulary failed: %s does not exist or this role may not write it.
Hint: %s", $vocabulary, $hint), 0, null, 'vocabulary', $hint);
            }

            return $this->connection->transactional(function (Connection $c) use ($index, $vocabulary): int {
                $c->fetchValue('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', ['key' => $vocabulary]);
                $c->execute(sprintf('DELETE FROM %s', $vocabulary));
                $c->execute(sprintf(
                    "INSERT INTO %s (word, freq) SELECT w, count(*)::integer FROM (SELECT DISTINCT s.id, w FROM %s AS s CROSS JOIN LATERAL unnest(string_to_array(s.fz, ' ')) AS w WHERE char_length(w) >= :min) AS t GROUP BY w",
                    $vocabulary,
                    $this->names->sidecar($index),
                ), ['min' => $index->thresholds->typo->minLength]);

                return Coerce::int($c->fetchValue(sprintf('SELECT count(*) FROM %s', $vocabulary)));
            });
        }, $hint);
    }

    /**
     * Deletes the words no row of the sidecar contains. $words narrows the check to those (normalised like the vocabulary's words);
     * each is one lookup in the trigram index. Without them one anti-join of the vocabulary against the words of every row (the scan a
     * rebuild does, minus the insert). Nothing is added and no count changes; the advisory lock is the rebuild's, so the two never race.
     *
     * @param list<string> $words
     */
    public function prune(IndexDefinition $index, array $words = []): int
    {
        $vocabulary = $this->names->vocabulary($index);
        $hint = strtr('Run "bin/console fuzzphony:schema --apply" to create :v, and give the role SELECT and DELETE on it.', [':v' => $vocabulary]);

        return $this->guard->run('vocabulary', function () use ($index, $vocabulary, $words): int {
            $stale = $words === []
                ? self::unusedWord($this->names, $index)
                : sprintf("v.word IN (SELECT %s(x) FROM unnest(string_to_array(:words, chr(31))) AS x) AND NOT EXISTS (SELECT 1 FROM %s AS s WHERE s.fz LIKE '%%' || %s || '%%' AND ' ' || s.fz || ' ' LIKE '%% ' || %s || ' %%')", $this->names->normFunction($index->hasCjk()), $this->names->sidecar($index), self::LIKE_ESCAPED, self::LIKE_ESCAPED);
            $params = $words === [] ? [] : ['words' => implode(chr(31), $words)];

            return Coerce::int($this->connection->transactional(function (Connection $c) use ($vocabulary, $stale, $params): int {
                $c->fetchValue('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', ['key' => $vocabulary]);

                return $c->execute(Delete::where($vocabulary, $stale, 'v'), $params);
            }));
        }, $hint);
    }

    /** How many words of the vocabulary no row of the sidecar contains (what prune() would delete). */
    public function stale(IndexDefinition $index): int
    {
        return Coerce::int($this->connection->fetchValue(self::staleCountSql($this->names, $index)));
    }

    /** The statement behind stale(), for the doctor. */
    public static function staleCountSql(Names $names, IndexDefinition $index): string
    {
        return sprintf(
            'SELECT count(*) FROM %s AS v WHERE %s',
            $names->vocabulary($index),
            self::unusedWord($names, $index),
        );
    }

    private static function unusedWord(Names $names, IndexDefinition $index): string
    {
        return sprintf("NOT EXISTS (SELECT 1 FROM (SELECT DISTINCT w FROM %s AS s CROSS JOIN LATERAL unnest(string_to_array(s.fz, ' ')) AS w) AS x WHERE x.w = v.word)", $names->sidecar($index));
    }

    /**
     * The vocabulary words each word may be a mistyped form of: at most one edit from a word of four or five letters, two from a longer one,
     * with the number of edits. All of them, and nothing about how often they occur, so a caller that looks them up in the fields a user may
     * see learns nothing about the others. Words with a digit are codes, and the nearest code is another code.
     *
     * @param list<string> $words letters only
     *
     * @return array<string, array<string, int>> word => [vocabulary word => edits], fewest edits first; a word with none is left out
     */
    public function near(IndexDefinition $index, array $words): array
    {
        $vocabulary = $this->names->vocabulary($index);
        if ($words === [] || $index->tenant !== null || !$index->hasFuzzy() || !$this->canRead($vocabulary)) {
            return [];
        }
        $sql = sprintf(
            "SELECT q.w, q.n, c.word FROM (SELECT t.w, %2\$s(t.w) AS n, t.v FROM unnest(string_to_array(:words, chr(31)), string_to_array(:variants, chr(29))) AS t(w, v)) AS q CROSS JOIN LATERAL (SELECT v.word FROM %1\$s AS v WHERE v.word OPERATOR(%3\$s.%%) q.n AND abs(char_length(v.word) - char_length(q.n)) <= 2 AND v.word !~ '[0-9]' UNION SELECT v.word FROM %1\$s AS v WHERE v.word = ANY(string_to_array(q.v, chr(30)))) AS c",
            $vocabulary,
            $this->names->normFunction($index->hasCjk()),
            $this->names->extension(),
        );
        $parameters = [
            'words' => implode(chr(31), $words),
            'variants' => implode(chr(29), array_map(static fn(string $word): string => implode(chr(30), Transpositions::of(mb_strtolower($word))), $words)),
        ];
        $rows = $this->guard->run('did_you_mean', fn() => $this->session->fetch($sql, $parameters, self::SUGGEST_SIMILARITY, SearchSession::SIMILARITY), 'Run "bin/console fuzzphony:schema --apply", then "bin/console fuzzphony:reindex --vocabulary".');
        $near = array_fill_keys($words, []);
        foreach ($rows as $row) {
            $typed = Coerce::str($row['n']);
            $edits = self::distance($typed, Coerce::str($row['word']));
            if ($edits <= (mb_strlen($typed) < 6 ? 1 : 2)) {
                $near[Coerce::str($row['w'])][self::shown($index, Coerce::str($row['word']))] = $edits;
            }
        }
        foreach ($near as &$candidates) {
            ksort($candidates);
            asort($candidates);
        }

        return array_filter($near);
    }

    /** A vocabulary word as it is shown: the typo path of a cjk index keeps Hangul as jamo, shown as syllables again. */
    private static function shown(IndexDefinition $index, string $word): string
    {
        return $index->hasCjk() ? CjkTokenizer::composeHangul($word) : $word;
    }

    /** @return list<string> */
    public function words(IndexDefinition $index, string $prefix, int $limit): array
    {
        if ($index->tenant !== null || !$index->hasFuzzy()) {
            return []; // the vocabulary has no tenant column: it would leak the words of other tenants
        }
        $vocabulary = $this->names->vocabulary($index);

        return $this->guard->run('suggest', function () use ($index, $vocabulary, $prefix, $limit): array {
            // a vocabulary the schema has not created yet, or one this role may not read, suggests nothing instead of failing
            $norm = $this->readableNorm($index, $vocabulary, $prefix);
            if ($norm === null || $norm === '') {
                return [];
            }
            $rows = $this->connection->fetchAll(
                sprintf("SELECT word FROM %s WHERE word LIKE :pattern ESCAPE '!' ORDER BY freq DESC, word LIMIT %d", $vocabulary, $limit),
                ['pattern' => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $norm) . '%'],
            );

            return array_values(array_map(static fn(array $row): string => self::shown($index, Coerce::str($row['word'])), $rows));
        }, Hints::INDEX);
    }

    /**
     * The query with the words it probably meant, for a search that found few hits: a whole word the
     * vocabulary does not have (and that is not a stop word, nor one a synonym expanded) is replaced
     * by the vocabulary word nearest to it. The trigram index picks the ten closest candidates, then
     * the edit distance decides (a trigram ranking alone suggests `most` for `mose`), then how many
     * documents have the word; nothing farther than a third of the word's length away is suggested.
     * The answer holds the statement that looked the words up, for explain().
     *
     * Its `oneEdit` is set, from the same rows, to the query for the zero-result rescue (see SearchRunner): the typed query with every
     * word that has a vocabulary word exactly one edit away replaced by it, and null unless each of those words has exactly one
     * such word among the closest candidates (a tie, `mose` for `mouse` or `moose`, means no rescue) and at least one word has one.
     * Words with no one-edit candidate stay as typed.
     */
    public function suggest(IndexDefinition $index, Node $typed, Node $expanded, Thresholds $thresholds): Suggestion
    {
        // the vocabulary is the words of the whole index: on a tenant-scoped one a suggestion (or its absence) would tell
        // one customer which words another customer's documents have
        if ($index->tenant !== null) {
            return Suggestion::none();
        }
        $skip = SynonymExpander::expandedWords($expanded);
        $words = [];
        foreach (NodeInspector::suggestibleWords($typed) as $word) {
            $lower = mb_strtolower($word);
            // the index's own minimum, whatever this query set: shorter words were never put in the vocabulary;
            // a word with a digit is a code (rtx4090), and the nearest code is not what the user meant
            if (mb_strlen($lower) >= max($thresholds->typo->minLength, $index->thresholds->typo->minLength) && preg_match('/\d/u', $lower) !== 1 && !in_array($lower, $skip, true)) {
                $words[$lower] = true;
            }
        }
        $words = array_slice(array_keys($words), 0, $thresholds->limits->maxTerms);
        if ($words === []) {
            return Suggestion::none();
        }
        $vocabulary = $this->names->vocabulary($index);
        // A table the schema has not created yet, or one this role may not read (an upgrade before "fuzzphony:schema --apply"
        // and the GRANT), is no reason to fail a search, and a failed statement would abort a transaction the caller may have open.
        // A positive answer is kept for the life of the service (reset() forgets it), a negative one never, so the check is one
        // round trip per process, not per search. It is not trusted when the caller may have a transaction open: a lookup that fails
        // there (the table dropped or the privilege revoked since) would abort it, so that case asks every time, as it always did.
        if (($this->session->callerMayHoldTransaction() && !$this->session->ownsTransaction()) || !isset($this->readable[$vocabulary])) {
            if (!$this->canRead($vocabulary)) {
                return Suggestion::none();
            }
            $this->readable[$vocabulary] = true;
        }
        // known: a stop word, a word of the vocabulary, or any word the index finds (a word of a field that is not typo-tolerant,
        // an inflection, a word added since the last full reindex): the search above found what it could
        // The candidates of a word: the ten closest vocabulary words by trigram similarity and, whatever their similarity, the vocabulary
        // words it becomes with two neighbouring letters swapped (a swap in a short word leaves few trigrams: `mosue` shares two of ten with `mouse`)
        $sql = sprintf(
            "SELECT q.w, q.n, (to_tsvector(%2\$s, q.w) = ''::tsvector OR EXISTS (SELECT 1 FROM %1\$s AS v WHERE v.word = q.n) OR EXISTS (SELECT 1 FROM %5\$s AS s WHERE s.tsv @@ plainto_tsquery(%2\$s, q.w))) AS known, c.word, c.freq FROM (SELECT t.w, %3\$s(t.w) AS n, t.v FROM unnest(string_to_array(:words, chr(31)), string_to_array(:variants, chr(29))) AS t(w, v)) AS q LEFT JOIN LATERAL ((SELECT v.word, v.freq FROM %1\$s AS v WHERE v.word OPERATOR(%4\$s.%%) q.n ORDER BY %4\$s.similarity(v.word, q.n) DESC, v.freq DESC LIMIT 10) UNION (SELECT v.word, v.freq FROM %1\$s AS v WHERE v.word = ANY(string_to_array(q.v, chr(30))))) AS c ON true",
            $vocabulary,
            $this->names->regconfig($index->text),
            $this->names->normFunction($index->hasCjk()),
            $this->names->extension(),
            $this->names->sidecar($index),
        );
        $parameters = [
            'words' => implode(chr(31), $words),
            'variants' => implode(chr(29), array_map(static fn(string $word): string => implode(chr(30), Transpositions::of($word)), $words)),
        ];
        $statement = new Statement(StatementKind::Suggest, 'did you mean', $sql, $parameters);
        try {
            // the candidates are the words with a trigram similarity of SUGGEST_SIMILARITY or more, whatever the session has set
            $rows = $this->guard->run('did_you_mean', fn() => $this->session->fetch($sql, $parameters, self::SUGGEST_SIMILARITY, SearchSession::SIMILARITY), 'Run "bin/console fuzzphony:schema --apply", then "bin/console fuzzphony:reindex --vocabulary".');
        } catch (FuzzphonyException $e) {
            // the table may be gone (or unreadable) since it was last seen: the next search asks again
            unset($this->readable[$vocabulary]);

            throw $e;
        }

        /** @var array<string, array{int, int, string}> $best typed word => [distance, -documents, vocabulary word] */
        $best = [];
        /** @var array<string, array<string, true>> $ones typed word => the vocabulary words one edit away */
        $ones = [];
        /** @var array<string, array<string, int>> $nearest typed word => the candidates at its fewest edits, with their document counts */
        $nearest = [];
        /** @var array<string, int> $fewest typed word => its fewest edits */
        $fewest = [];
        foreach ($rows as $row) {
            $word = Coerce::str($row['w']);
            if (in_array($row['known'], [true, 't', 'true', 1, '1'], true)) {
                continue;
            }
            if ($row['word'] === null) {
                continue;
            }
            $normalised = Coerce::str($row['n']);
            $candidate = Coerce::str($row['word']);
            $distance = self::distance($normalised, $candidate);
            if ($distance < 1 || $distance > max(1, intdiv(mb_strlen($normalised), 3))) {
                continue;
            }
            if ($distance === 1) {
                $ones[$word][$candidate] = true;
            }
            if (!isset($fewest[$word]) || $distance < $fewest[$word]) {
                $fewest[$word] = $distance;
                $nearest[$word] = [];
            }
            if ($distance === $fewest[$word]) {
                $nearest[$word][$candidate] = Coerce::int($row['freq']);
            }
            $rank = [$distance, -Coerce::int($row['freq']), $candidate];
            if (!isset($best[$word]) || $rank < $best[$word]) {
                $best[$word] = $rank;
            }
        }
        $oneEdit = null;
        if ($ones !== [] && array_all($ones, static fn(array $candidates): bool => count($candidates) === 1)) {
            $oneEdit = QueryRenderer::render($typed, array_map(static fn(array $candidates): string => self::shown($index, (string) array_key_first($candidates)), $ones));
        }
        $replace = array_map(static fn(array $rank): string => self::shown($index, $rank[2]), $best);

        return new Suggestion($replace === [] ? null : QueryRenderer::render($typed, $replace), $statement, $oneEdit, self::corrections($nearest, $fewest));
    }

    /**
     * The word each typed word most likely meant, for the ranking of its typo hits (FuzzyQueryCompiler): the candidate at the fewest
     * edits when it is the only one there, or has at least CLEAR_LEAD times the documents of the next one (`mose`: `mouse` in 40
     * documents over `moose` in 3); a closer tie corrects nothing. Its score is 1.0 less CORRECTION_STEP per edit.
     *
     * @param array<string, array<string, int>> $nearest typed word => the candidates at its fewest edits => their document counts
     * @param array<string, int>                $fewest  typed word => its fewest edits
     *
     * @return array<string, array{word: string, score: float}>
     */
    private static function corrections(array $nearest, array $fewest): array
    {
        $corrections = [];
        foreach ($nearest as $word => $candidates) {
            arsort($candidates);
            $counts = array_values($candidates);
            if (count($counts) > 1 && $counts[0] < self::CLEAR_LEAD * $counts[1]) {
                continue;
            }
            $corrections[$word] = ['word' => (string) array_key_first($candidates), 'score' => 1.0 - self::CORRECTION_STEP * $fewest[$word]];
        }

        return $corrections;
    }

    /**
     * The edit distance of two words by their characters (PHP's levenshtein() counts bytes), counting two neighbouring letters
     * swapped as one edit (optimal string alignment: a typo the search itself finds, `mosue` for `mouse`).
     */
    public static function distance(string $a, string $b): int
    {
        $x = mb_str_split($a);
        $y = mb_str_split($b);
        $n = count($x);
        $m = count($y);
        $previous = [];
        $row = range(0, $m);
        for ($i = 1; $i <= $n; ++$i) {
            $next = [$i];
            for ($j = 1; $j <= $m; ++$j) {
                $next[$j] = min($row[$j] + 1, $next[$j - 1] + 1, $row[$j - 1] + ($x[$i - 1] === $y[$j - 1] ? 0 : 1));
                if ($i > 1 && $j > 1 && $x[$i - 1] === $y[$j - 2] && $x[$i - 2] === $y[$j - 1]) {
                    $next[$j] = min($next[$j], $previous[$j - 2] + 1);
                }
            }
            $previous = $row;
            $row = $next;
        }

        return $row[$m];
    }

    /**
     * The prefix normalised like the words are, or null when the vocabulary cannot be read: the check and the normalising are one round
     * trip (the function is immutable and does not read the table). Where a failing statement would abort a transaction of the caller,
     * and when it fails (the schema's function is missing), the two statements run one after the other as they always did.
     */
    private function readableNorm(IndexDefinition $index, string $vocabulary, string $prefix): ?string
    {
        $function = $this->names->normFunction($index->hasCjk());
        if (!$this->session->callerMayHoldTransaction()) {
            try {
                $row = $this->connection->fetchAll(
                    sprintf("SELECT to_regclass(:a) IS NOT NULL AND has_table_privilege(to_regclass(:b), 'SELECT') AS ok, %s(:p) AS n", $function),
                    ['a' => $vocabulary, 'b' => $vocabulary, 'p' => $prefix],
                )[0] ?? [];

                return ($row['ok'] ?? false) === true ? Coerce::str($row['n'] ?? '') : null;
            } catch (\Throwable) {
                // fall through: the separate statements decide (an unreadable vocabulary suggests nothing, any other failure is raised by them)
            }
        }
        if (!$this->canRead($vocabulary)) {
            return null;
        }

        return Coerce::str($this->connection->fetchValue(sprintf('SELECT %s(:p)', $function), ['p' => $prefix]));
    }

    /** Whether the table exists and this role may read it. */
    private function canRead(string $vocabulary): bool
    {
        return $this->connection->fetchValue("SELECT to_regclass(:a) IS NOT NULL AND has_table_privilege(to_regclass(:b), 'SELECT')", ['a' => $vocabulary, 'b' => $vocabulary]) === true;
    }
}
