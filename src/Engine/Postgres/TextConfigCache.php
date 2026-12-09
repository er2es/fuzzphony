<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\Synonyms;
use Fuzzphony\Core\Query\Ast\Node;
use Fuzzphony\Core\Query\SynonymExpander;
use Fuzzphony\Core\Ranking\Thresholds;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\OpenClass;
use Fuzzphony\Engine\Postgres\Sql\Sql;

/**
 * @internal What an engine learns about a text search configuration and a sidecar table and keeps for the life of the process:
 * which leaf tsqueries reduce to nothing (stop words), the stems of the words of the synonyms, the expanders built from them, the
 * digests of the synonyms and whether a sidecar has the optional `tsv_capped` column.
 *
 * They hold as long as the text search configuration (or the table) does not change, which a long-lived process cannot know. A
 * long-lived worker keeps them on purpose (the prepared synonym lookup and the stop-word answers would otherwise be paid again on
 * every request), so nothing resets them by itself: reset() is for an application that changes the configuration while its process runs.
 */
final class TextConfigCache
{
    /**
     * Most stems kept per text configuration; the cache starts over beyond it. The size is checked once per expandSynonyms() call,
     * before the call adds the stems of its own words, so a cache can pass this by one call's words (a query is bounded by max_terms,
     * the synonyms' own words by the list), never grow without limit.
     */
    private const int STEM_CACHE = 5_000;
    /** Most leaf tsqueries remembered per text configuration; the cache starts over beyond it. */
    private const int EMPTY_CACHE = 5_000;
    /** How many words are stemmed per round trip when a whole synonym list is prepared (see stemSynonyms()). */
    private const int STEM_BATCH = 5_000;

    /** The expanders kept at most (the oldest goes first): the key follows the synonyms' content. */
    private const int EXPANDER_CACHE = 64;

    /** @var array<string, SynonymExpander> an expander per index definition, built once */
    private array $expanders = [];
    /** @var array<string, array<string, string>> text configuration => lowercase word => stem */
    private array $stems = [];
    /** @var array<string, array<string, bool>> text configuration => leaf tsquery => whether it reduces to nothing (a stop word) */
    private array $emptyAnswers = [];
    /** @var array<string, bool> sidecar table => whether a restricted viewer's lookup may use the open-class indexes (see openClass()) */
    private array $openClasses = [];
    /** @var array<string, array<string, true>> values table => the same_row_as columns found in it (see sameRow(); a missing one is not kept) */
    private array $sameRowColumns = [];
    /** @var \WeakMap<Synonyms, string>|null the content digest of each Synonyms object (immutable), made once; see expandSynonyms() */
    private ?\WeakMap $synonymDigests = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly Names $names,
        private readonly EngineGuard $guard,
    ) {}

    /** Forgets everything this cache remembered. */
    public function reset(): void
    {
        $this->expanders = [];
        $this->stems = [];
        $this->emptyAnswers = [];
        $this->openClasses = [];
        $this->sameRowColumns = [];
        $this->synonymDigests = null;
    }

    /**
     * The coupled filters of a search (SameRow::coupled()) whose column (Names::sameRowColumnName()) is in the values table; the others
     * keep the document-level filter. In a rolling deploy the column of the running definition can be missing: a process with the new
     * definition searches before schema --apply adds it, or one with the old definition after the apply dropped it. A column found is
     * kept for the life of the process (no lookup for the next search), a missing one is looked up again on the next coupled search
     * (one catalog lookup while it is missing), so an apply is picked up without a restart. A kept column that an apply dropped
     * later fails the search with "undefined column": forgetSameRow() then forgets the table and the search is retried once.
     *
     * @param array<string, string> $coupled filter name => field name
     *
     * @return array<string, string>
     */
    public function sameRow(IndexDefinition $index, array $coupled): array
    {
        if ($coupled === []) {
            return [];
        }
        $table = $this->names->values($index);
        $columns = [];
        foreach (array_keys($coupled) as $filter) {
            $columns[$filter] = $this->names->sameRowColumnName($index->filter($filter));
        }
        $unknown = array_values(array_filter($columns, fn(string $column): bool => !isset($this->sameRowColumns[$table][$column])));
        if ($unknown !== []) {
            $rows = $this->guard->run('search', fn(): array => $this->connection->fetchAll(
                'SELECT attname FROM pg_attribute WHERE attrelid = to_regclass(:table) AND attname = ANY(CAST(:columns AS text[])) AND NOT attisdropped',
                ['table' => $table, 'columns' => Sql::arrayLiteral($unknown)],
            ), Hints::INDEX);
            foreach ($rows as $row) {
                $this->sameRowColumns[$table][Coerce::str($row['attname'])] = true;
            }
        }

        return array_filter($coupled, fn(string $filter): bool => isset($this->sameRowColumns[$table][$columns[$filter]]), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Whether $failure is PostgreSQL's "undefined column" for a same_row_as column (`fr_...`) of an index with such filters: then the
     * columns kept for its values table are forgotten, so the retried search looks them up again (see sameRow()).
     */
    public function forgetSameRow(IndexDefinition $index, \Throwable $failure): bool
    {
        $table = $this->names->values($index);
        if (!isset($this->sameRowColumns[$table])) {
            return false;
        }
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            $state = $cause instanceof \PDOException ? $cause->getCode() : (method_exists($cause, 'getSQLState') ? $cause->getSQLState() : null);
            if ($state === '42703' && preg_match('/column \S*\bfr_\w+ does not exist/', $cause->getMessage()) === 1) {
                unset($this->sameRowColumns[$table]);

                return true;
            }
        }

        return false;
    }

    /**
     * Whether a restricted viewer who holds none of the index's granted fields may look its words up in the open-class indexes
     * (OpenClass) instead of `fz` / `tsv`: every one of them exists, is valid and ready (a missing or half-built index would send
     * the same statement to a table scan), and each is smaller than the index it replaces (open_fz than `fz` where there is one, open_tsv than `tsv`): when the granted
     * fields hold little of the text the open indexes are no shorter to read. Asked once per table
     * and kept until reset(): an index applied later is used from the next process (or resetCaches()), never wrongly before.
     *
     * @return \Closure(bool=): bool the argument true asks about the per-field indexes (perFieldClass())
     */
    public function openClass(IndexDefinition $index): \Closure
    {
        return function (bool $perField = false) use ($index): bool {
            $table = $this->names->sidecar($index);
            if ($perField) {
                return $this->perFieldClass($index, $table);
            }
            if (isset($this->openClasses[$table])) {
                return $this->openClasses[$table];
            }
            // every open index against the one it replaces: open_fz for fz (a statement of the typo branch), open_tsv for tsv (the strict one)
            $pairs = [];
            foreach (array_keys(OpenClass::indexes($index, $this->names)) as $suffix) {
                $pairs[$this->names->indexName($index, $suffix)] = $this->names->indexName($index, str_starts_with($suffix, OpenClass::TRIGRAM) ? 'fz' : 'tsv');
            }
            if ($pairs === []) {
                return $this->openClasses[$table] = false;
            }
            $sizes = [];
            foreach ($this->connection->fetchAll(
                'SELECT c.relname AS name, pg_relation_size(c.oid) AS size
                   FROM pg_index AS i JOIN pg_class AS c ON c.oid = i.indexrelid
                  WHERE i.indrelid = to_regclass(:table) AND i.indisvalid AND i.indisready AND c.relname = ANY(CAST(:names AS text[]))',
                ['names' => Sql::arrayLiteral([...array_keys($pairs), ...array_values($pairs)]), 'table' => $table],
            ) as $row) {
                $sizes[Coerce::str($row['name'] ?? null)] = Coerce::int($row['size'] ?? null);
            }
            foreach ($pairs as $open => $base) {
                if (!isset($sizes[$open], $sizes[$base]) || $sizes[$open] >= $sizes[$base]) {
                    return $this->openClasses[$table] = false;
                }
            }

            return $this->openClasses[$table] = true;
        };
    }

    /**
     * Whether a viewer who holds some of the granted fields may look its words up in the per-field indexes (OpenClass::fieldIndexes()):
     * every one exists and is valid and ready. No size comparison: they replace nothing it could be measured against (a word is looked
     * up in a field's own column or not at all). Asked once per table, as openClass().
     */
    private function perFieldClass(IndexDefinition $index, string $table): bool
    {
        $key = $table . '#fields';
        if (isset($this->openClasses[$key])) {
            return $this->openClasses[$key];
        }
        $names = array_map(fn(string $suffix): string => $this->names->indexName($index, $suffix), array_keys(OpenClass::fieldLookups($index, $this->names)));
        if ($names === []) {
            return $this->openClasses[$key] = false;
        }
        $ready = $this->connection->fetchAll(
            'SELECT c.relname AS name FROM pg_index AS i JOIN pg_class AS c ON c.oid = i.indexrelid
              WHERE i.indrelid = to_regclass(:table) AND i.indisvalid AND i.indisready AND c.relname = ANY(CAST(:names AS text[]))',
            ['names' => Sql::arrayLiteral($names), 'table' => $table],
        );

        return $this->openClasses[$key] = count($ready) === count(array_unique($names));
    }

    /**
     * The leaf tsqueries the index's text configuration reduces to nothing (stop words such as
     * "for"). The strict tsquery drops them inside PostgreSQL; the per-word fuzzy branch must
     * drop them too, or "mouse for gaming" would require a word similar to "for". Asked right
     * before a fuzzy statement is built, in one round trip.
     *
     * @param list<string> $queries
     *
     * @return list<string>
     */
    public function emptyQueries(IndexDefinition $index, array $queries): array
    {
        // Whether a tsquery reduces to nothing depends only on the text search configuration (its dictionaries and stop word
        // lists), which does not change while a process runs: every answer, "empty" and "not empty", is kept per
        // (configuration, tsquery), and PostgreSQL is asked only for the tsqueries it has not answered yet.
        $config = $this->names->regconfig($index->text);
        if (count($this->emptyAnswers[$config] ?? []) > self::EMPTY_CACHE) {
            $this->emptyAnswers[$config] = [];
        }
        $unknown = array_values(array_unique(array_filter($queries, fn(string $query): bool => !isset($this->emptyAnswers[$config][$query]))));
        if ($unknown !== []) {
            $rows = $this->guard->run('search', fn(): array => $this->connection->fetchAll(
                sprintf(
                    'SELECT t.q FROM unnest(CAST(:queries AS text[])) AS t(q) WHERE numnode(to_tsquery(%s, t.q)) = 0',
                    $config,
                ),
                ['queries' => Sql::arrayLiteral($unknown)],
            ), Hints::INDEX);
            $empty = array_flip(array_map(static fn(array $row): string => Coerce::str($row['q']), $rows));
            foreach ($unknown as $query) {
                $this->emptyAnswers[$config][$query] = isset($empty[$query]);
            }
        }

        return array_values(array_filter($queries, fn(string $query): bool => $this->emptyAnswers[$config][$query]));
    }

    public function stemSynonyms(IndexDefinition $index, Synonyms $synonyms): Synonyms
    {
        $config = $this->names->regconfig($index->text);
        $words = array_values(array_unique(SynonymExpander::wordsOf($synonyms)));
        $stems = [];
        // in batches, so a very long list is not one huge parameter
        foreach (array_chunk($words, self::STEM_BATCH) as $batch) {
            $this->stems[$config] = [];
            $this->fetchStems($config, $batch);
            $stems += $this->stems[$config];
        }
        $this->stems[$config] = [];

        return $synonyms->withStems($config, $stems);
    }

    /**
     * The query with the index's synonyms. PostgreSQL stems the words (the index's text configuration,
     * accents folded; a word with a symbol or a hyphen, `c++`, `wi-fi`, is compared as it is, because
     * PostgreSQL reduces `c++` and `c#` to the same lexeme) in one round trip, and only the words this engine has not seen yet: the stems
     * of the synonyms are fetched once, with the first search, and every expander is kept. The query
     * gets at most four times `max_terms` alternatives, so a large synonym group cannot make a
     * statement huge; a word that would go over is left as typed, with a warning.
     *
     * @param list<string> $warnings
     */
    public function expandSynonyms(IndexDefinition $index, Node $root, Thresholds $thresholds, array &$warnings): Node
    {
        $queryWords = SynonymExpander::queryWords($root);
        if ($queryWords === []) {
            return $root;
        }
        $config = $this->names->regconfig($index->text);
        // the key follows the content of the synonyms (an equal list given again shares the expander); the digest of a long list
        // costs about a millisecond, so it is made once per (immutable) Synonyms object, not on every search
        $this->synonymDigests ??= new \WeakMap();
        $digest = $this->synonymDigests[$index->synonyms] ??= md5(serialize($index->synonyms->toEntries()));
        $key = $index->name . '|' . $config . '|' . $digest;
        if (count($this->stems[$config] ?? []) > self::STEM_CACHE) {
            $this->stems[$config] = [];
        }
        // prepared stems (Fuzzphony::stemSynonyms()) spare the round trip for the members
        $prepared = $index->synonyms->stemConfig === $config;
        $memberWords = isset($this->expanders[$key]) || $prepared ? [] : SynonymExpander::wordsOf($index->synonyms);
        $missing = array_values(array_unique(array_filter([...$memberWords, ...$queryWords], fn(string $word): bool => !isset($this->stems[$config][$word]))));
        $this->fetchStems($config, $missing);
        if (!isset($this->expanders[$key]) && count($this->expanders) >= self::EXPANDER_CACHE) {
            array_shift($this->expanders); // a long-running worker that edits synonyms keeps the newest ones, not every digest it ever saw
        }
        $this->expanders[$key] ??= new SynonymExpander($index->synonyms, $prepared ? $index->synonyms->stems : array_intersect_key($this->stems[$config] ?? [], array_flip($memberWords)));
        $truncated = false;
        $expanded = $this->expanders[$key]->expand($root, array_intersect_key($this->stems[$config] ?? [], array_flip($queryWords)), $thresholds->limits->maxTerms * 4, $truncated);
        if ($truncated) {
            $warnings[] = 'Synonyms were expanded for part of the query only (too many alternatives).';
        }

        return $expanded;
    }

    /** @param list<string> $words lowercase words to stem for $config; the stems land in the per-configuration cache */
    private function fetchStems(string $config, array $words): void
    {
        if ($words === []) {
            return;
        }
        $rows = $this->guard->run('synonyms', fn(): array => $this->connection->fetchAll(
            sprintf("SELECT w, CASE WHEN w ~ '^[[:alnum:]]+\$' THEN coalesce(nullif(array_to_string(tsvector_to_array(to_tsvector(%s, w)), ' '), ''), w) ELSE w END AS s FROM unnest(string_to_array(:words, chr(31))) AS w", $config),
            ['words' => implode(chr(31), $words)],
        ), Hints::INDEX);
        foreach ($rows as $row) {
            $this->stems[$config][Coerce::str($row['w'])] = Coerce::str($row['s']);
        }
    }
}
