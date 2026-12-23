<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\EasyAdmin;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\Query\Expr\Andx;
use Doctrine\ORM\Query\Expr\Orx;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\SearchMode;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use Fuzzphony\Bridge\Doctrine\MatchFunction;
use Fuzzphony\Bridge\Doctrine\RankedIds;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Types;
use Fuzzphony\Engine\Postgres\Sql\ContainsSql;
use Fuzzphony\Engine\Postgres\Sql\FilterCompiler;
use Fuzzphony\Engine\Postgres\Sql\Sql;

/**
 * @internal One search in one list. The rows that contain the typed text are listed; when the list has none, the rows with the closest
 * spelling are. "The list has none" is asked of the list's own query, with the conditions of the application and the Doctrine filters in
 * it: a row the user may not see decides nothing.
 */
final class AdminSearch
{
    /** The most rows that are ranked; the others follow in the order of the list. */
    private const int RANKED = 1000;

    /** Up to so many rows the list is their ids: EasyAdmin's count and page do not search again. */
    private const int KNOWN = 10_000;

    /** So many similar words take part in the ranking for a mistyped one. All of them are found. */
    private const int SPELLINGS = 10;

    /** How much a word must look like the typed one, when the vocabulary knows no spelling (strict_word_similarity). */
    private const float ALIKE = 0.35;

    private const string ROWS = 'fuzzphony_rows';
    private const string ORDER = 'fuzzphony_order';
    private const string WORD = 'fuzzphony_word_';

    /** What stands in the query for the typed words, and the query it stood in when it was written. */
    private string $condition = '';
    private string $written = '';

    /**
     * The order of what is listed, and whether it chose among more rows or words than it takes: then another list has another best.
     *
     * @var (\Closure(list<string>|null): array<int|string, int>)|null
     */
    private ?\Closure $order = null;
    private bool $chosen = false;

    /** @var array<int|string, int> the ids typed as they are, before all others */
    private array $typed = [];

    /**
     * What the typed words were corrected to: words of the vocabulary, or how the words of a row are known that the search has found.
     *
     * @var array{words: list<string>, are: 'part'|'form'|'alike'}|null null = the rows contain what was typed
     */
    private ?array $corrected = null;

    /** @param list<string> $fields the fields of the index EasyAdmin searches for this user: nothing here reads another one */
    public function __construct(
        private readonly Fuzzphony $fuzzphony,
        private readonly PostgresEngine $engine,
        private readonly IndexDefinition $index,
        private readonly array $fields,
        private readonly SearchDto $search,
        private readonly string $alias,
        private readonly string $idField,
    ) {}

    /**
     * @param list<string|\Stringable> $foreign  conditions of the application that were there before
     * @param bool                     $widened  with OR: they list more rows, whatever was typed
     * @param list<string>             $typedIds ids typed as they are: these rows come first
     *
     * @return \Closure(): void what to change in the query, once everything that can fail is done
     */
    public function first(QueryBuilder $query, Andx|Orx|Lookup $found, array $foreign, bool $widened, array $typedIds): \Closure
    {
        $condition = $found instanceof Lookup ? $this->lookup($query, $found) : '(' . $found . ')';
        $this->condition = $condition;
        $list = clone $query;
        self::keepUsed($list, [], static fn(): QueryBuilder => $list->where(new Andx([$condition, ...($widened ? [] : $foreign)])));
        [$condition, $parameters, $order] = $this->settle($list, $condition, [], fn(?array $rows): array => $this->ranked($this->text(), $rows)) ?? $this->closest($list) ?? [$condition, [], []];
        $this->typed = array_fill_keys(array_map(strtolower(...), $typedIds), -1);

        return function () use ($query, $foreign, $widened, $condition, $parameters, $order): void {
            self::keepUsed($query, $parameters, static fn(): QueryBuilder => $query->where($widened ? new Orx([$condition, ...$foreign]) : new Andx([$condition, ...$foreign])));
            $this->condition = $condition;
            if ($this->search->getCustomSort() === []) {
                RankedIds::order($query, $this->idField, $this->typed + $order, self::ORDER);
            }
            $this->written = self::restrictions($query);
        };
    }

    /** The query is finished: a select() of the application's own has replaced the column we order by, and perhaps its order too. */
    public function finish(QueryBuilder $query): void
    {
        $dql = $query->getDQL();
        if (str_contains($dql, ':' . self::ORDER)) {
            return;
        }
        if (str_contains($dql, RankedIds::COLUMN)) {
            RankedIds::select($query, $this->idField, self::ORDER);
        } else {
            $query->setParameters(new ArrayCollection(array_values($query->getParameters()->filter(static fn(Parameter $p): bool => $p->getName() !== self::ORDER)->toArray())));
        }
    }

    /**
     * The best rows were chosen before the list had all its conditions: the best of those it has now.
     *
     * @return (\Closure(): void)|null null when the order is right as it is
     */
    public function rank(QueryBuilder $query): ?\Closure
    {
        if (!$this->chosen || $this->order === null || $query->getParameter(self::ORDER) === null || $this->written === self::restrictions($query)) {
            return null;
        }
        $rows = $this->listed($query, $this->condition, [], self::KNOWN + 1);
        if ($rows === [] || count($rows) > self::KNOWN) {
            return null;
        }
        $order = RankedIds::parameter($this->typed + ($this->order)($rows));

        return static function () use ($query, $order): void {
            $query->setParameter(self::ORDER, $order);
        };
    }

    /**
     * The finished list is empty: conditions that came later (an own createIndexQueryBuilder(), the filters of the page) leave none of the
     * rows. The closest spelling again, among the rows they do leave.
     *
     * @return (\Closure(): void)|null null when there is nothing else to list
     */
    public function again(QueryBuilder $query): ?\Closure
    {
        if ($this->written === self::restrictions($query) || ($closest = $this->closest($query)) === null) {
            return null;
        }
        [$condition, $parameters, $order] = $closest;

        return function () use ($query, $condition, $parameters, $order): void {
            $this->replace($query, $condition, $parameters);
            if ($query->getParameter(self::ORDER) !== null) {
                $query->setParameter(self::ORDER, RankedIds::parameter($order));
            }
        };
    }

    /**
     * The words of these rows the typed ones were corrected to, without accents and in lower case. Only words of the fields this user may
     * search, in rows they are shown: the vocabulary, which knows those of everybody, does not get to the page.
     *
     * @param list<string> $ids rows of the list, as the database has their ids
     *
     * @return list<string>
     */
    public function corrections(array $ids): array
    {
        if ($this->corrected === null || $ids === []) {
            return [];
        }
        $names = $this->engine->names();
        $norm = $names->normFunction($this->index->hasCjk());
        $config = $names->regconfig($this->index->text);
        $sql = sprintf(
            "SELECT DISTINCT w.word FROM %s AS s CROSS JOIN LATERAL string_to_table(concat_ws(' ', %s), ' ') AS w(word) WHERE s.id = ANY(CAST(:ids AS %s[])) AND EXISTS (SELECT 1 FROM unnest(CAST(:words AS text[])) AS c(word) WHERE %s) ORDER BY w.word",
            $names->sidecar($this->index),
            implode(', ', array_map(fn(string $field): string => $names->fieldFuzzy($this->index, $field), $this->fields)),
            Types::id($this->index->idType),
            match ($this->corrected['are']) {
                'part' => 'strpos(w.word, c.word) > 0',
                'form' => sprintf('to_tsvector(%1$s, w.word) @@ plainto_tsquery(%1$s, c.word)', $config),
                'alike' => sprintf('%s.strict_word_similarity(%s(c.word), w.word) >= %s', $names->extension(), $norm, Sql::float(self::ALIKE)),
            },
        );

        return array_map(Coerce::str(...), array_column($this->engine->connection()->fetchAll($sql, ['ids' => Sql::arrayLiteral($ids), 'words' => Sql::arrayLiteral($this->corrected['words'])]), 'word'));
    }

    /** What decides which rows the query lists: its joins and conditions. */
    private static function restrictions(QueryBuilder $query): string
    {
        return (clone $query)->select($query->getRootAliases()[0])->resetDQLPart('orderBy')->getDQL();
    }

    /**
     * The rows with the closest spelling of the words no row of the list has, fewest edits first. The vocabulary knows the words of every
     * row and field, so what it proposes counts only as far as the list has it.
     *
     * @return array{string, array<string, string>, array<int|string, int>}|null
     */
    private function closest(QueryBuilder $list): ?array
    {
        $words = array_values(array_unique(self::words(implode(' ', $this->search->getQueryTerms()))));
        // other forms of the word, when the index has a language
        $answer = $this->hits($list, fn(?array $rows): array => $this->ranked($this->text(), $rows));
        if ($answer !== null) {
            $this->corrected = ['words' => $words, 'are' => 'form'];

            return $answer;
        }
        $letters = array_filter($words, static fn(string $word): bool => mb_strlen($word) > 3 && preg_match('/\p{N}/u', $word) !== 1);
        $unknown = $this->unknown($list, array_values($letters));
        if ($unknown === []) {
            return null; // the list has every word, only not together
        }
        $near = $this->engine->nearWords($this->index, $unknown);
        $tried = [];
        foreach ([1, 2] as $edits) {
            $spellings = array_filter(array_map(static fn(array $candidates): array => array_keys(array_filter($candidates, static fn(int $distance): bool => $distance <= $edits)), $near));
            if ($spellings === $tried) {
                continue;
            }
            $tried = $spellings;
            [$condition, $parameters] = $this->spelled($list, array_map(static fn(string $word): array => $spellings[$word] ?? [$word], $words));
            $answer = $this->settle($list, $condition, $parameters, fn(?array $rows): array => $this->ranked(implode($this->any() ? ' | ' : ' ', $this->alternatives($words, $spellings, $rows)), $rows));
            if ($answer !== null) {
                $this->corrected = ['words' => array_merge(...array_values($spellings)), 'are' => 'part'];

                return $answer;
            }
        }

        // words the vocabulary has not learned yet: by their letters in common
        $answer = $this->hits($list, fn(?array $rows): array => $this->alike($words, $unknown, $rows));
        if ($answer !== null) {
            $this->corrected = ['words' => $unknown, 'are' => 'alike'];
        }

        return $answer;
    }

    /**
     * The words no row of the list has. One question for all of them, unless too many rows have one.
     *
     * @param list<string> $words
     *
     * @return list<string>
     */
    private function unknown(QueryBuilder $list, array $words): array
    {
        $rows = $words === [] ? [] : $this->listed($list, ...[...$this->spelled($list, [$words]), self::KNOWN + 1]);

        return match (true) {
            $rows === [] => $words,
            count($rows) > self::KNOWN => array_values(array_filter($words, fn(string $word): bool => $this->listed($list, ...$this->spelled($list, [[$word]])) === [])),
            default => array_values(array_diff($words, $this->present($words, $rows))),
        };
    }

    /**
     * The rows of the list under a condition, and their order; null when there are none.
     *
     * @param array<string, string>                              $parameters
     * @param \Closure(list<string>|null): array<int|string, int> $order the ids of the rows, null when there are too many to know them
     * @param (\Closure(list<string>|null): array<int|string, int>)|null $again the order when the list has changed; null = the same
     *
     * @return array{string, array<string, string>, array<int|string, int>}|null
     */
    private function settle(QueryBuilder $list, string $condition, array $parameters, \Closure $order, ?\Closure $again = null): ?array
    {
        $rows = $this->listed($list, $condition, $parameters, self::KNOWN + 1);
        $this->order = $again ?? $order;

        return match (true) {
            $rows === [] => null,
            count($rows) > self::KNOWN => [$condition, $parameters, $order(null)],
            default => [$this->rows($list), [self::ROWS => Sql::arrayLiteral($rows)], $order($rows)], // known now: EasyAdmin counts and reads them by id
        };
    }

    /**
     * The rows of the list among the best hits of the index.
     *
     * @param \Closure(list<string>|null): array<int|string, int> $best the hits and their order, of these rows or of all
     *
     * @return array{string, array<string, string>, array<int|string, int>}|null
     */
    private function hits(QueryBuilder $list, \Closure $best): ?array
    {
        $this->chosen = false;
        $hits = $best(null);
        if ($this->chosen && count($rows = $this->listed($list, '1 = 1', [], self::KNOWN + 1)) <= self::KNOWN) {
            $this->chosen = false;
            $hits = $best($rows); // rows of others may have taken the places
        }

        return $hits === [] ? null : $this->settle($list, $this->rows($list), [self::ROWS => Sql::arrayLiteral(array_keys($hits))], static fn(): array => $hits, $best);
    }

    /**
     * The rows that have every typed word (one of them, when the list is searched that way), an unknown one as a word that looks like it.
     *
     * @param list<string>      $words
     * @param list<string>      $unknown the words no row of the list has
     * @param list<string>|null $rows    only these rows
     *
     * @return array<int|string, int>
     */
    private function alike(array $words, array $unknown, ?array $rows): array
    {
        $hits = $this->ranked(implode($this->any() ? ' | ' : ' ', array_map(self::plain(...), $words)), $rows, similar: true);
        $parameters = ['rows' => Sql::arrayLiteral(array_keys($hits))];
        $terms = [];
        foreach ($words as $n => $word) {
            $parameters['word' . $n] = $word;
            $terms[] = ['term' => ':word' . $n, 'fields' => $this->fields] + (in_array($word, $unknown, true) ? ['alike' => self::ALIKE] : []);
        }
        $type = Types::id($this->index->idType);
        $selects = array_map(fn(array $all): string => ContainsSql::ids($this->index, $this->engine->names(), $all, $type), $this->any() ? array_chunk($terms, 1) : [$terms]);
        // the search finds a part of a word that looks like it, too: "household" for "mouse"
        $sql = 'SELECT r.id FROM (' . implode(' UNION ALL ', $selects) . ') AS r(id) WHERE r.id = ANY(CAST(:rows AS ' . $type . '[]))';

        return $hits === [] ? [] : array_intersect_key($hits, array_flip(array_map(Coerce::str(...), array_column($this->engine->connection()->fetchAll($sql, $parameters), 'id'))));
    }

    /**
     * The ids the list has with this condition in place of ours. Never with LIMIT 1, also to see whether there is any: for a word nobody
     * has PostgreSQL would then rather read the whole table than ask the index.
     *
     * @param array<string, string> $parameters
     *
     * @return list<string>
     */
    private function listed(QueryBuilder $list, string $condition, array $parameters, int $limit = 100): array
    {
        $rows = clone $list;
        $this->replace($rows, $condition, $parameters, fn(): QueryBuilder => $rows->select($this->alias . '.' . $this->idField)->resetDQLPart('orderBy'));

        // as the database has them, whatever object the entity makes of its id
        return array_values(array_map(Coerce::str(...), $rows->setFirstResult(0)->setMaxResults($limit)->getQuery()->getSingleColumnResult()));
    }

    /**
     * Another condition in place of ours. The parameters only the old one used go with it: Doctrine refuses a value nobody uses.
     *
     * @param array<string, string>            $parameters
     * @param (\Closure(): QueryBuilder)|null $change
     */
    private function replace(QueryBuilder $query, string $condition, array $parameters, ?\Closure $change = null): void
    {
        $where = $query->getDQLPart('where');
        self::keepUsed($query, $parameters, function () use ($query, $where, $condition, $change): void {
            if (is_string($where) || is_object($where)) {
                $query->add('where', $this->replaced($where, $condition));
            }
            $change?->__invoke();
        });
    }

    /** @param array<string, string> $parameters */
    private static function keepUsed(QueryBuilder $query, array $parameters, \Closure $change): void
    {
        $uses = static fn(string $dql, string $name): bool => preg_match('/:' . preg_quote($name, '/') . '\b/', $dql) === 1;
        $before = $query->getDQL();
        $change();
        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value);
        }
        $after = $query->getDQL();
        $query->setParameters(new ArrayCollection(array_values($query->getParameters()->filter(static fn(Parameter $p): bool => $uses($after, $p->getName()) || !$uses($before, $p->getName()))->toArray())));
    }

    private function replaced(string|object $part, string $condition): string|object
    {
        return match (true) {
            $part instanceof Andx => new Andx(array_map(fn(string|object $one): string|object => $this->replaced($one, $condition), $part->getParts())),
            $part instanceof Orx => new Orx(array_map(fn(string|object $one): string|object => $this->replaced($one, $condition), $part->getParts())),
            is_string($part) => str_replace($this->condition, $condition, $part),
            default => $part,
        };
    }

    /**
     * The best hits over the fields of this user, with their positions: rows that are equally good share one, so the list's own order decides.
     *
     * @param list<string>|null $rows only these rows
     *
     * @return array<int|string, int>
     */
    private function ranked(string $text, ?array $rows = null, bool $similar = false): array
    {
        if ($text === '') {
            return []; // signs only: a search without words would list everything
        }
        $search = $this->fuzzphony->in($this->index->name)->query($text)->asYouType()->restrictedToFields(...$this->fields);
        // always, not only when few rows have the word: those may be hidden ones
        $result = ($rows === null ? $search : $search->whereIn(FilterCompiler::IDS, $rows))
            ->thresholds(['typo' => ['mode' => $similar ? 'always' : 'never'], 'rescue' => ['drop_unmatched' => false, 'did_you_mean' => false, 'correct_when_empty' => false]])
            ->unlogged()->limit(self::RANKED)->get();
        $positions = [];
        $position = 0;
        $last = null;
        foreach ($result->hits as $hit) {
            $score = round($hit->score, 6);
            $position += $last !== null && $score !== $last ? 1 : 0;
            $positions[$hit->id] = $position;
            $last = $score;
        }
        $this->chosen = $this->chosen || count($positions) === self::RANKED;

        return $positions;
    }

    /**
     * The typed words as the ranking looks for them, a mistyped one as its closest spellings.
     *
     * @param list<string>                $words
     * @param array<string, list<string>> $spellings
     * @param list<string>|null           $rows      the ids of the list
     *
     * @return list<string>
     */
    private function alternatives(array $words, array $spellings, ?array $rows): array
    {
        return array_map(function (string $word) use ($spellings, $rows): string {
            $near = $spellings[$word] ?? [];
            if ($near === []) {
                return self::plain($word);
            }
            $this->chosen = $this->chosen || count($near) > self::SPELLINGS;

            return '(' . implode(' | ', array_map(static fn(string $one): string => $one . '*', array_slice(count($near) > self::SPELLINGS ? $this->present($near, $rows) : $near, 0, self::SPELLINGS))) . ')';
        }, $words);
    }

    /**
     * Which of these words some row contains, in these fields.
     *
     * @param list<string>      $words
     * @param list<string>|null $rows  only these rows
     *
     * @return list<string>
     */
    private function present(array $words, ?array $rows): array
    {
        $sql = 'SELECT w.word FROM unnest(CAST(:words AS text[])) AS w(word) WHERE EXISTS (SELECT 1 FROM (' . ContainsSql::ids($this->index, $this->engine->names(), [['term' => 'w.word', 'fields' => $this->fields]], 'text') . ') AS r(id)' . ($rows === null ? '' : ' WHERE r.id = ANY(CAST(:rows AS text[]))') . ')';

        return array_map(Coerce::str(...), array_column($this->engine->connection()->fetchAll($sql, ['words' => Sql::arrayLiteral($words)] + ($rows === null ? [] : ['rows' => Sql::arrayLiteral($rows)])), 'word'));
    }

    /** @return list<string> */
    public static function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', $text, $m);

        return $m[0];
    }

    /** The typed text as a query of Fuzzphony: it is plain text, so signs mean nothing and a term of several words is a phrase. */
    private function text(): string
    {
        $terms = array_filter(array_map(static fn(string $term): string => implode(' ', self::words($term)), $this->search->getQueryTerms()), static fn(string $term): bool => $term !== '');

        return implode($this->any() ? ' | ' : ' ', array_map(self::plain(...), $terms));
    }

    /** Several words are a phrase, and a word that is an operator of the query language is a word. */
    private static function plain(string $words): string
    {
        return preg_match('/ |^(?:AND|OR|NOT)$/', $words) === 1 ? '"' . $words . '"' : $words;
    }

    /** Whether one of the typed words is enough. */
    private function any(): bool
    {
        return $this->search->getSearchMode() === SearchMode::ANY_TERMS;
    }

    private function rows(QueryBuilder $query): string
    {
        return $this->condition($query, sprintf('SELECT CAST(h AS %s) FROM unnest(CAST({%s} AS text[])) AS h', Types::id($this->index->idType), self::ROWS));
    }

    /** The condition "the index has it", for a part of EasyAdmin's condition. */
    public function lookup(QueryBuilder $query, Lookup $lookup): string
    {
        $type = Types::id($this->index->idType);
        $selects = array_map(static fn(string $parameter): string => sprintf('SELECT CAST({%s} AS %s)', $parameter, $type), $lookup->ids);
        foreach ($lookup->any as $words) {
            $selects[] = ContainsSql::ids($this->index, $this->engine->names(), array_map(static fn(array $word): array => ['term' => '{' . $word['parameter'] . '}', 'fields' => $word['fields']], $words), $type);
        }

        return $this->condition($query, implode(' UNION ALL ', $selects));
    }

    /**
     * The rows that contain a spelling of every word (of one word, when the list is searched that way).
     *
     * @param list<list<string>> $words the spellings of each
     *
     * @return array{string, array<string, string>}
     */
    private function spelled(QueryBuilder $query, array $words): array
    {
        $parameters = $terms = [];
        foreach ($words as $n => $spellings) {
            $parameters[self::WORD . $n] = implode(' ', $spellings);
            $terms[] = ['term' => '{' . self::WORD . $n . '}', 'fields' => $this->fields, 'any' => true];
        }
        $selects = array_map(fn(array $all): string => ContainsSql::ids($this->index, $this->engine->names(), $all, Types::id($this->index->idType)), $this->any() ? array_chunk($terms, 1) : [$terms]);

        return [$this->condition($query, implode(' UNION ALL ', $selects)), $parameters];
    }

    private function condition(QueryBuilder $query, string $sql): string
    {
        preg_match_all('/\{(\w+)\}/', $sql, $m);

        return MatchFunction::condition($query, $this->alias . '.' . $this->idField, $sql, array_values(array_unique($m[1])));
    }
}
