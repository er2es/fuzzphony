<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\EasyAdmin;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Expr\Andx;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\Query\Expr\Orx;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\SearchMode;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Event\AfterEntitySearchEvent;
use Fuzzphony\Bridge\Doctrine\MatchFunction;
use Fuzzphony\Bridge\Doctrine\RankedIds;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Freshness;
use Fuzzphony\Engine\Postgres\IndexFreshness;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Types;
use Fuzzphony\Engine\Postgres\Sql\ContainsSql;
use Fuzzphony\Engine\Postgres\Sql\Sql;
use Psr\Log\LoggerInterface;

/**
 * @internal The search box of an EasyAdmin list, answered by the index. EasyAdmin has just written its conditions for the typed words and
 * will add the filters and the order after this event. Its LIKE conditions become lookups in the index and the best hit comes first; when
 * no row contains the typed text, the rows with the closest spelling are found. What the index cannot answer, for any reason,
 * EasyAdmin's own condition answers.
 */
final readonly class AdminSearchListener
{
    /** The most hits that are ranked. The rows that contain the typed text are found whatever their number. */
    private const int RANKED = 1000;

    /** EasyAdmin 5 stops at this many words itself; a longer text is left to its own search. */
    private const int WORDS = 32;

    /** So many similar words stand in for a mistyped one. */
    private const int SPELLINGS = 10;

    private const string HITS = 'fuzzphony_hits';

    public function __construct(
        private AdminIndexes $indexes,
        private Fuzzphony $fuzzphony,
        private PostgresEngine $engine,
        private IndexFreshness $freshness,
        private ?LoggerInterface $logger = null,
        /** Only while developing: the index of a new controller is made after the response of its first search. */
        private ?SetupAfterSearch $setup = null,
    ) {}

    public function __invoke(AfterEntitySearchEvent $event): void
    {
        $entity = $event->getEntityDto()->getFqcn();
        try {
            $connection = $this->engine->connection();
            // a statement that fails inside the application's transaction would take EasyAdmin's own query with it: a savepoint keeps it apart
            $change = $connection->inTransaction() ? $connection->transactional(fn(): ?\Closure => $this->answer($event, $entity)) : $this->answer($event, $entity);
        } catch (\Throwable $e) {
            $this->logger?->warning('EasyAdmin\'s own search answers for {entity}: Fuzzphony failed.', ['entity' => $entity, 'exception' => $e]);

            return;
        }
        $change?->__invoke();
    }

    /** @return (\Closure(): void)|null what to change in the query, once everything that can fail is done */
    private function answer(AfterEntitySearchEvent $event, string $entity): ?\Closure
    {
        $query = $event->getQueryBuilder();
        $where = $query->getDQLPart('where');
        $admin = $this->indexes->of($entity);
        if ($admin?->index === null || !$where instanceof Andx && !$where instanceof Orx) {
            return null;
        }
        [$where, $foreign] = SearchConditions::split($where);
        $index = $admin->index;
        $metadata = $query->getEntityManager()->getClassMetadata($admin->entity);
        $idField = $metadata->getSingleIdentifierFieldName();
        $id = $query->getRootAliases()[0] . '.' . $idField;
        $values = self::values($query);
        $conditions = new SearchConditions(self::properties($query, $metadata, $admin->fields), $id, $values);
        $fields = $conditions->fields($where);
        if ($fields === [] || count($event->getSearchDto()->getQueryTerms()) > self::WORDS) {
            return null;
        }
        $state = $this->freshness->catchUp($index);
        if ($state === Freshness::NotApplied || $state === Freshness::NotFilled) {
            $this->setup?->later($index);
        }
        if ($state !== Freshness::Current) {
            $this->logger?->warning('EasyAdmin\'s own search answers for {entity}: {reason} (bin/console fuzzphony:easyadmin).', ['entity' => $entity, 'reason' => $state->value]);

            return null;
        }

        $dql = fn(Lookup $lookup, bool $hits = false): string => $this->condition($query, $id, $index, $lookup, $hits);
        $found = $conditions->rewrite($where, $dql);
        // the rows that contain the typed text: one more than are ranked says "many"
        $literal = $found instanceof Lookup ? $this->select($index, $found, $values) : [];
        $ranked = $this->ranked($index, $fields, self::text($event->getSearchDto()));
        if ($literal === [] && $ranked === []) {
            $ranked = $this->closest($index, $fields, $event->getSearchDto());
        }
        $many = count($literal) > self::RANKED;
        $hits = $many ? $ranked : array_values(array_unique([...$ranked, ...$literal]));
        $condition = match (true) {
            !$found instanceof Lookup => $hits === [] ? $found : new Orx([$found, $dql(new Lookup([]), true)]),
            default => $dql($many ? $found : new Lookup([]), true),
        };
        $condition = $foreign === [] ? $condition : new Andx([$condition, ...$foreign]);
        $typed = array_filter(array_map(static fn(string $parameter): mixed => $values[$parameter] ?? null, $conditions->typedIds($where)), is_scalar(...));
        $order = array_values(array_unique([...array_map(static fn(mixed $one): string => strtolower(Coerce::str($one)), $typed), ...$ranked]));

        return static function () use ($query, $condition, $hits, $order, $idField, $event): void {
            $query->where($condition);
            if (str_contains($query->getDQL(), ':' . self::HITS)) {
                $query->setParameter(self::HITS, Sql::arrayLiteral($hits));
            }
            self::dropUnused($query);
            if ($order !== [] && $event->getSearchDto()->getCustomSort() === []) {
                RankedIds::order($query, $idField, $order, 'fuzzphony_order');
            }
        };
    }

    /**
     * The property of the index as this query names it: `entity.name`, `family.name` (an alias EasyAdmin joined). An association the
     * application filters (a Doctrine filter: deleted rows, other tenants) is left out: the index knows its text without the filter.
     *
     * @param ClassMetadata<object>  $metadata
     * @param array<string, string>  $fields property path => field of the index
     *
     * @return array<string, string>
     */
    private static function properties(QueryBuilder $query, ClassMetadata $metadata, array $fields): array
    {
        $root = $query->getRootAliases()[0];
        $aliases = [$root => ['', $metadata]];
        $joins = $query->getDQLPart('join');
        foreach (is_array($joins) && is_array($joins[$root] ?? null) ? $joins[$root] : [] as $join) {
            if (!$join instanceof Join || $join->getAlias() === null || $join->getCondition() !== null) {
                continue;
            }
            [$parent, $association] = explode('.', $join->getJoin(), 2) + [1 => ''];
            if (!isset($aliases[$parent]) || !$aliases[$parent][1]->hasAssociation($association)) {
                continue;
            }
            $target = $query->getEntityManager()->getClassMetadata($aliases[$parent][1]->getAssociationTargetClass($association));
            if (!self::filtered($query->getEntityManager(), $target)) {
                $aliases[$join->getAlias()] = [$aliases[$parent][0] . $association . '.', $target];
            }
        }
        $properties = [];
        foreach ($aliases as $alias => [$prefix, $target]) {
            foreach ($fields as $path => $field) {
                if (str_starts_with($path, $prefix) && $target->hasField(substr($path, strlen($prefix)))) {
                    $properties[$alias . '.' . substr($path, strlen($prefix))] = $field;
                }
            }
        }

        return $properties;
    }

    /** @param ClassMetadata<object> $metadata */
    private static function filtered(EntityManagerInterface $manager, ClassMetadata $metadata): bool
    {
        $root = $manager->getClassMetadata($metadata->rootEntityName);

        return array_any($manager->getFilters()->getEnabledFilters(), static fn($filter): bool => $filter->addFilterConstraint($root, 'x') !== '');
    }

    /**
     * The ranked hits, over the fields EasyAdmin searches for this user and no other.
     *
     * @param list<string> $fields
     *
     * @return list<string>
     */
    private function ranked(IndexDefinition $index, array $fields, string $text, bool $similar = false): array
    {
        if ($text === '') {
            return []; // signs only: a search without words would list everything
        }
        $result = $this->fuzzphony->in($index->name)->query($text)->asYouType()->restrictedToFields(...$fields)
            ->thresholds(['typo' => ['mode' => $similar ? 'fallback' : 'never'], 'rescue' => ['drop_unmatched' => false, 'did_you_mean' => false, 'correct_when_empty' => false]])
            ->unlogged()->limit(self::RANKED)->get();

        return array_map(strval(...), $result->ids());
    }

    /**
     * No row has the typed text: the rows with the closest spelling of the words no row has, fewest edits first. The vocabulary knows the
     * words of every field, so each is looked up in the fields of this user, and only what is found there counts.
     *
     * @param list<string> $fields
     *
     * @return list<string>
     */
    private function closest(IndexDefinition $index, array $fields, SearchDto $search): array
    {
        $words = array_values(array_unique(self::words(implode(' ', $search->getQueryTerms()))));
        $letters = array_values(array_filter($words, static fn(string $word): bool => mb_strlen($word) > 3 && preg_match('/\p{N}/u', $word) !== 1));
        $near = $this->engine->nearWords($index, array_values(array_diff($letters, $this->present($index, $fields, $letters))));
        foreach ([1, 2] as $edits) {
            $spellings = [];
            foreach ($near as $word => $candidates) {
                $candidates = array_keys(array_filter($candidates, static fn(int $distance): bool => $distance <= $edits));
                $spellings[$word] = array_slice(count($candidates) > self::SPELLINGS ? $this->present($index, $fields, $candidates) : $candidates, 0, self::SPELLINGS);
            }
            $spellings = array_filter($spellings);
            if ($spellings === []) {
                continue;
            }
            $hits = $this->ranked($index, $fields, implode($search->getSearchMode() === SearchMode::ANY_TERMS ? ' | ' : ' ', array_map(
                static fn(string $word): string => isset($spellings[$word]) ? '(' . implode(' | ', array_map(static fn(string $one): string => $one . '*', $spellings[$word])) . ')' : self::plain($word),
                $words,
            )));
            if ($hits !== []) {
                return $hits;
            }
        }

        // words the vocabulary has not learned yet: by their letters in common
        return $this->ranked($index, $fields, self::text($search), similar: true);
    }

    /**
     * Which of these words some row contains, in these fields.
     *
     * @param list<string> $fields
     * @param list<string> $words
     *
     * @return list<string>
     */
    private function present(IndexDefinition $index, array $fields, array $words): array
    {
        if ($words === []) {
            return [];
        }
        $sql = 'SELECT w.word FROM unnest(CAST(:words AS text[])) AS w(word) WHERE EXISTS (' . ContainsSql::ids($index, $this->engine->names(), [['term' => 'w.word', 'fields' => $fields]], 'text') . ')';

        return array_map(Coerce::str(...), array_column($this->engine->connection()->fetchAll($sql, ['words' => Sql::arrayLiteral($words)]), 'word'));
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', $text, $m);

        return $m[0];
    }

    /** The typed text as a query of Fuzzphony: it is plain text, so signs mean nothing and a term of several words is a phrase. */
    private static function text(SearchDto $search): string
    {
        $terms = array_filter(array_map(static fn(string $term): string => implode(' ', self::words($term)), $search->getQueryTerms()), static fn(string $term): bool => $term !== '');

        return implode($search->getSearchMode() === SearchMode::ANY_TERMS ? ' | ' : ' ', array_map(self::plain(...), $terms));
    }

    /** Several words are a phrase, and a word that is an operator of the query language is a word. */
    private static function plain(string $words): string
    {
        return preg_match('/ |^(?:AND|OR|NOT)$/', $words) === 1 ? '"' . $words . '"' : $words;
    }

    /**
     * The ids a lookup selects, at most one more than are ranked.
     *
     * @param array<string, mixed> $values
     *
     * @return list<string>
     */
    private function select(IndexDefinition $index, Lookup $lookup, array $values): array
    {
        $parameters = [];
        $sql = preg_replace_callback('/\{(\w+)\}/', static function (array $m) use (&$parameters, $values): string {
            $name = 'p' . count($parameters);
            $parameters[$name] = Coerce::str($values[$m[1]] ?? '');

            return ':' . $name;
        }, $this->sql($index, $lookup, false));

        return array_map(Coerce::str(...), array_column($this->engine->connection()->fetchAll(sprintf('SELECT CAST(l.id AS text) AS id FROM (%s) AS l(id) LIMIT %d', $sql, self::RANKED + 1), $parameters), 'id'));
    }

    private function condition(QueryBuilder $query, string $id, IndexDefinition $index, Lookup $lookup, bool $hits): string
    {
        $sql = $this->sql($index, $lookup, $hits);
        preg_match_all('/\{(\w+)\}/', $sql, $m);

        return MatchFunction::condition($query, $id, $sql, array_values(array_unique($m[1])));
    }

    /** The ids of a lookup (and of the ranked hits), with `{name}` for the value of a parameter. */
    private function sql(IndexDefinition $index, Lookup $lookup, bool $hits): string
    {
        $type = Types::id($index->idType);
        $selects = array_map(static fn(string $parameter): string => sprintf('SELECT CAST({%s} AS %s)', $parameter, $type), $lookup->ids);
        foreach ($lookup->any as $words) {
            $selects[] = ContainsSql::ids($index, $this->engine->names(), array_map(static fn(array $word): array => ['term' => '{' . $word['parameter'] . '}', 'fields' => $word['fields']], $words), $type);
        }
        if ($hits) {
            $selects[] = sprintf('SELECT CAST(h AS %s) FROM unnest(CAST({%s} AS text[])) AS h', $type, self::HITS);
        }

        return implode(' UNION ALL ', $selects);
    }

    /** @return array<string, mixed> */
    private static function values(QueryBuilder $query): array
    {
        $values = [];
        $platform = $query->getEntityManager()->getConnection()->getDatabasePlatform();
        foreach ($query->getParameters() as $parameter) {
            $type = $parameter->getType();
            // an id as the database stores it: a ulid is typed as 26 letters and kept as a uuid
            $values[$parameter->getName()] = is_string($type) && Type::hasType($type) ? Type::getType($type)->convertToDatabaseValue($parameter->getValue(), $platform) : $parameter->getValue();
        }

        return $values;
    }

    /** EasyAdmin's parameters of the conditions that are gone: Doctrine refuses a value nobody uses. */
    private static function dropUnused(QueryBuilder $query): void
    {
        $dql = $query->getDQL();
        $query->setParameters(new ArrayCollection(array_values($query->getParameters()->filter(
            static fn(Parameter $p): bool => !str_starts_with($p->getName(), 'query_for_') || preg_match('/:' . preg_quote($p->getName(), '/') . '\b/', $dql) === 1,
        )->toArray())));
    }
}
