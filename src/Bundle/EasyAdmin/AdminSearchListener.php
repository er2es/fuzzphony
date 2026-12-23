<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\EasyAdmin;

use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Expr\Andx;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\Query\Expr\Orx;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Dto\AssetDto;
use EasyCorp\Bundle\EasyAdminBundle\Event\AfterEntitySearchEvent;
use EasyCorp\Bundle\EasyAdminBundle\Provider\AdminContextProvider;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Observability\MetricsCollector;
use Fuzzphony\Core\Observability\NullMetricsCollector;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Support\ErrorSummary;
use Fuzzphony\Engine\Postgres\Freshness;
use Fuzzphony\Engine\Postgres\IndexFreshness;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Psr\Log\LoggerInterface;

/**
 * @internal The search box of an EasyAdmin list, answered by the index. EasyAdmin has just written its conditions for the typed words and
 * will add the filters and the order after this event. What the index cannot answer, for any reason, EasyAdmin's own condition answers,
 * and a warning and a counter say so.
 */
final readonly class AdminSearchListener
{
    /** A longer text is left to EasyAdmin's own search: every word of it would be looked up. */
    private const int WORDS = 32;
    private const int LETTERS = 255;

    /** The asset package of the bundle, and the script in it that marks the corrected words (src/Bundle/public). */
    public const string ASSETS = 'fuzzphony';
    public const string SCRIPT = 'easyadmin-highlight.js';

    /** @var \WeakMap<QueryBuilder, AdminSearch> the searches of this request, for retry() */
    private \WeakMap $searches;

    public function __construct(
        private AdminIndexes $indexes,
        private Fuzzphony $fuzzphony,
        private PostgresEngine $engine,
        private IndexFreshness $freshness,
        private ?LoggerInterface $logger = null,
        /** Only while developing: the index of a new controller is made after the response of its first search. */
        private ?SetupAfterSearch $setup = null,
        private MetricsCollector $metrics = new NullMetricsCollector(),
        private ?AdminContextProvider $context = null,
    ) {
        $this->searches = new \WeakMap();
    }

    public function __invoke(AfterEntitySearchEvent $event): void
    {
        $this->change($event->getEntityDto()->getFqcn(), fn(): ?\Closure => $this->answer($event));
    }

    /** The query of a list is finished (AdminPaginator). */
    public function finish(QueryBuilder $query): void
    {
        $search = $this->searches[$query] ?? null;
        $search?->finish($query);
        if ($search !== null) {
            $this->change($query->getRootEntities()[0], static fn(): ?\Closure => $search->rank($query));
        }
    }

    /** The finished list is empty (AdminPaginator): whether it has rows now. */
    public function retry(QueryBuilder $query): bool
    {
        $search = $this->searches[$query] ?? null;

        return $search !== null && $this->change($query->getRootEntities()[0], static fn(): ?\Closure => $search->again($query));
    }

    /**
     * The page is read (AdminPaginator): when the search was corrected, the page gets the words that were found and the script that marks
     * them. EasyAdmin marks what was typed, and that is in none of the rows.
     *
     * @param iterable<mixed> $rows
     */
    public function highlight(QueryBuilder $query, iterable $rows): void
    {
        $search = $this->searches[$query] ?? null;
        $assets = $this->context?->getContext()?->getAssets();
        if ($search === null || $assets === null || isset($assets->getJsAssets()[self::SCRIPT])) {
            return;
        }
        $this->change($query->getRootEntities()[0], static function () use ($query, $rows, $search, $assets): ?\Closure {
            $words = $search->corrections(self::ids($query, $rows));

            return $words === [] ? null : static function () use ($words, $assets): void {
                $script = new AssetDto(self::SCRIPT);
                $script->setPackageName(self::ASSETS);
                $assets->addJsAsset($script);
                $assets->addHtmlContentToBody(sprintf('<span data-fuzzphony-words="%s" hidden></span>', htmlspecialchars(json_encode($words, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), \ENT_QUOTES)));
            };
        });
    }

    /**
     * @param iterable<mixed> $rows entities, or arrays that begin with one
     *
     * @return list<string> their ids as the database has them
     */
    private static function ids(QueryBuilder $query, iterable $rows): array
    {
        $manager = $query->getEntityManager();
        $metadata = $manager->getClassMetadata($query->getRootEntities()[0]);
        $idField = $metadata->getSingleIdentifierFieldName();
        $type = Type::getType((string) $metadata->getTypeOfField($idField));
        $ids = [];
        foreach ($rows as $row) {
            $entity = is_array($row) ? $row[0] ?? null : $row;
            if ($entity instanceof $metadata->name) {
                $ids[] = Coerce::str($type->convertToDatabaseValue($metadata->getIdentifierValues($entity)[$idField], $manager->getConnection()->getDatabasePlatform()));
            }
        }

        return $ids;
    }

    /** @param \Closure(): ((\Closure(): void)|null) $prepare what to change in the query; nothing is changed when it fails */
    private function change(string $entity, \Closure $prepare): bool
    {
        try {
            $connection = $this->engine->connection();
            // a statement that fails inside the application's transaction would take EasyAdmin's own query with it: a savepoint keeps it apart
            $change = $connection->inTransaction() ? $connection->transactional($prepare) : $prepare();
        } catch (\Throwable $e) {
            [$reason, $message] = ErrorSummary::denied($e) ? ['denied', Freshness::Denied->value] : ['error', 'Fuzzphony failed'];
            $this->fellBack($entity, $reason, $message, $e);

            return false;
        }
        $change?->__invoke();

        return $change !== null;
    }

    private function fellBack(string $entity, string $reason, string $message, ?\Throwable $e = null): void
    {
        try {
            $index = $this->indexes->of($entity)->index->name ?? '';
        } catch (\Throwable) {
            $index = ''; // the definitions themselves are what failed
        }
        $this->metrics->increment('fuzzphony.easyadmin.fallback', ['index' => $index, 'reason' => $reason]);
        $this->logger?->warning('EasyAdmin\'s own search answers for {entity}: {reason}. bin/console fuzzphony:easyadmin shows the state of every list.', ['entity' => $entity, 'reason' => $message] + ($e === null ? [] : ['exception' => $e]));
    }

    /** @return (\Closure(): void)|null */
    private function answer(AfterEntitySearchEvent $event): ?\Closure
    {
        $query = $event->getQueryBuilder();
        $where = $query->getDQLPart('where');
        $admin = $this->indexes->of($event->getEntityDto()->getFqcn());
        if ($admin?->index === null || !$where instanceof Andx && !$where instanceof Orx) {
            return null;
        }
        [$where, $foreign] = SearchConditions::split($where);
        $metadata = $query->getEntityManager()->getClassMetadata($admin->entity);
        $alias = $query->getRootAliases()[0];
        $idField = $metadata->getSingleIdentifierFieldName();
        $values = self::values($query);
        $conditions = new SearchConditions(self::properties($query, $metadata, $admin->fields), $alias . '.' . $idField, $values);
        $fields = $conditions->fields($where);
        $typed = $event->getSearchDto()->getQuery();
        if ($fields === [] || mb_strlen($typed) > self::LETTERS || max(count($event->getSearchDto()->getQueryTerms()), count(AdminSearch::words($typed))) > self::WORDS) {
            return null;
        }
        $state = $this->freshness->catchUp($admin->index);
        if ($state === Freshness::NotApplied || $state === Freshness::NotFilled) {
            $this->setup?->later($admin->index);
        }
        if ($state !== Freshness::Current) {
            $this->fellBack($admin->entity, strtolower((string) preg_replace('/\B[A-Z]/', '_$0', $state->name)), $state->value);

            return null;
        }
        $search = new AdminSearch($this->fuzzphony, $this->engine, $admin->index, $fields, $event->getSearchDto(), $alias, $idField);
        $ids = array_filter(array_map(static fn(string $parameter): mixed => $values[$parameter] ?? null, $conditions->typedIds($where)), is_scalar(...));

        $change = $search->first($query, $conditions->rewrite($where, static fn(Lookup $part): string => $search->lookup($query, $part)), $foreign, $where instanceof Orx, array_values(array_map(Coerce::str(...), $ids)));
        $this->searches[$query] = $search;

        return $change;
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
}
