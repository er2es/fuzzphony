<?php

declare(strict_types=1);

namespace Fuzzphony\Bridge\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Fuzzphony\Core\Definition\CompositeKey;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Search\FederatedResult;
use Fuzzphony\Core\Search\Hit;
use Fuzzphony\Core\Search\SearchResult;

/** Turns hits into entities with ONE query (a composite identifier: one per 500 keys), keeping the ranking order. */
final readonly class EntityLoader
{
    /** Composite keys per DQL statement (two parameters each for a two-part key). */
    private const int COMPOSITE_BATCH = 500;

    /** @param Fuzzphony|null $fuzzphony needed by loadHits() only: it tells which entity class a hit's index or source maps to */
    public function __construct(private EntityManagerInterface $entityManager, private ?Fuzzphony $fuzzphony = null) {}

    /**
     * Loads the entities of hits of any index and source, without naming a class: a hit's entity class is the `entity` of its source
     * (a multi-source index) or of its index definition (a single-source index). ONE query per entity class, however many hits and
     * indexes; the entities come back in the rank order of the hits (interleaved across classes). A hit is skipped, without an
     * exception, when its entity was deleted meanwhile, when its id cannot be an id of the class, or when its source or index
     * names no entity class.
     *
     * @param iterable<Hit>|SearchResult|FederatedResult $hits
     *
     * @return list<object>
     *
     * @throws \Fuzzphony\Core\Exception\InvalidConfiguration when the loader was built without a Fuzzphony service
     */
    public function loadHits(iterable|SearchResult|FederatedResult $hits): array
    {
        $fuzzphony = $this->fuzzphony ?? throw new \Fuzzphony\Core\Exception\InvalidConfiguration('EntityLoader::loadHits() needs the Fuzzphony service: new EntityLoader($entityManager, $fuzzphony).');
        $list = $hits instanceof SearchResult || $hits instanceof FederatedResult ? $hits->hits : array_values([...$hits]);
        $classes = [];
        $idsOf = [];
        $hitsOf = [];
        foreach ($list as $position => $hit) {
            $definition = $fuzzphony->definition($hit->index);
            $class = $definition->isMultiSource() ? $definition->sourceNamed($hit->kind)?->entityClass : $definition->entityClass;
            if ($class !== null) {
                $classes[$position] = $class;
                $idsOf[$class][] = $hit->id;
                $hitsOf[$class][] = $hit;
            }
        }

        $entities = [];
        foreach ($idsOf as $class => $ids) {
            if (count($this->entityManager->getClassMetadata($class)->getIdentifierFieldNames()) > 1) {
                $entities[$class] = $this->loadComposite($class, $hitsOf[$class]);

                continue;
            }
            $metadata = $this->entityManager->getClassMetadata($class);
            $idField = $metadata->getIdentifierFieldNames()[0];
            $fitting = self::fittingIds($metadata, $idField, $ids);
            if ($fitting === []) {
                continue;
            }
            foreach ($this->entityManager->getRepository($class)->findBy([$idField => $fitting]) as $entity) {
                $id = $metadata->getIdentifierValues($entity)[$idField] ?? null;
                $entities[$class][(string) (is_scalar($id) || $id instanceof \Stringable ? $id : '')] = $entity;
            }
        }

        $out = [];
        foreach ($list as $position => $hit) {
            $entity = isset($classes[$position]) ? ($entities[$classes[$position]][(string) $hit->id] ?? null) : null;
            if ($entity !== null) {
                $out[] = $entity;
            }
        }

        return $out;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<array{hit: Hit, entity: T}> hits whose entity was deleted meanwhile, or whose id cannot be an id of the entity (a string for an integer key), are skipped
     */
    public function load(SearchResult $result, string $class): array
    {
        $hits = $this->fuzzphony === null ? $result->hits : self::hitsOfClass($this->fuzzphony, $result->hits, $class);
        if ($hits === []) {
            return [];
        }
        $metadata = $this->entityManager->getClassMetadata($class);
        if (count($metadata->getIdentifierFieldNames()) > 1) {
            $entities = $this->loadComposite($class, $hits);
        } else {
            $idField = $metadata->getIdentifierFieldNames()[0];
            $ids = self::fittingIds($metadata, $idField, array_map(static fn(Hit $hit): int|string => $hit->id, $hits));
            if ($ids === []) {
                return [];
            }
            $entities = [];
            foreach ($this->entityManager->getRepository($class)->findBy([$idField => $ids]) as $entity) {
                $id = $metadata->getIdentifierValues($entity)[$idField] ?? null;
                $entities[(string) (is_scalar($id) || $id instanceof \Stringable ? $id : '')] = $entity;
            }
        }

        $out = [];
        foreach ($hits as $hit) {
            if (isset($entities[(string) $hit->id])) {
                $out[] = ['hit' => $hit, 'entity' => $entities[(string) $hit->id]];
            }
        }

        return $out;
    }

    /**
     * The entities of a class with a composite identifier by the canonical key of their hit: one DQL per batch of at most
     * COMPOSITE_BATCH keys (`WHERE (e.a = :a0 AND e.b = :b0) OR ...`, Doctrine has no tuple IN). A hit without `idParts`, with parts the
     * class does not have, or with a part that cannot be that field's value is skipped.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     * @param list<Hit>       $hits
     *
     * @return array<string, T> canonical key => entity
     */
    private function loadComposite(string $class, array $hits): array
    {
        $metadata = $this->entityManager->getClassMetadata($class);
        $columns = new DoctrineNamingStrategy($this->entityManager)->idColumns($class);
        $fields = array_combine(array_keys($columns), $metadata->getIdentifierFieldNames());
        $wanted = [];
        foreach ($hits as $hit) {
            $values = [];
            foreach ($fields as $column => $field) {
                if ($hit->idParts === null || !array_key_exists($column, $hit->idParts) || self::fittingIds($metadata, $field, [$hit->idParts[$column]]) === []) {
                    continue 2;
                }
                $values[$field] = $hit->idParts[$column];
            }
            $wanted[(string) $hit->id] = $values;
        }

        $entities = [];
        foreach (array_chunk($wanted, self::COMPOSITE_BATCH) as $batch) {
            $query = $this->entityManager->createQueryBuilder()->select('e')->from($class, 'e');
            $or = [];
            foreach ($batch as $n => $values) {
                $and = [];
                foreach ($values as $field => $value) {
                    $and[] = sprintf('e.%s = :p%d_%s', $field, $n, $field);
                    $query->setParameter(sprintf('p%d_%s', $n, $field), $value);
                }
                $or[] = '(' . implode(' AND ', $and) . ')';
            }
            /** @var list<T> $found */
            $found = $query->where(implode(' OR ', $or))->getQuery()->getResult();
            foreach ($found as $entity) {
                $identifier = $this->entityManager->getUnitOfWork()->getEntityIdentifier($entity);
                $parts = [];
                foreach ($columns as $column => $type) {
                    $value = $identifier[$fields[$column]] ?? null;
                    $text = is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
                    $parts[] = $type === IdType::Uuid ? strtolower($text) : $text;
                }
                $entities[CompositeKey::encode($parts)] = $entity;
            }
        }

        return $entities;
    }

    /**
     * The hits whose id is an id of the entity class: on a multi-source index only the hits of the sources that read the class (a hit of
     * another kind has an id of another table, never to be looked up as this entity); a single-source index: every hit.
     *
     * @param list<Hit> $hits
     *
     * @return list<Hit>
     *
     * @internal
     */
    public static function hitsOfClass(Fuzzphony $fuzzphony, array $hits, string $class): array
    {
        return array_values(array_filter($hits, static function (Hit $hit) use ($fuzzphony, $class): bool {
            $definition = $fuzzphony->definition($hit->index);

            return !$definition->isMultiSource() || $definition->sourceNamed($hit->kind)?->entityClass === $class;
        }));
    }

    /**
     * The ids that can be an id of the entity: an integer key takes integers and integer strings in its range, a guid/uuid key takes UUID strings
     * (PostgreSQL would raise "invalid input syntax" for anything else); other key types take everything.
     *
     * @param ClassMetadata<object> $metadata
     * @param list<int|string>      $ids
     *
     * @return list<int|string>
     *
     * @internal
     */
    public static function fittingIds(ClassMetadata $metadata, string $idField, array $ids): array
    {
        $type = $metadata->getTypeOfField($idField);
        $range = match ($type) {
            'smallint' => [-32768, 32767],
            'integer' => [-2147483648, 2147483647],
            'bigint' => [PHP_INT_MIN, PHP_INT_MAX],
            default => null,
        };
        if ($range !== null) {
            return array_values(array_filter($ids, static fn(int|string $id): bool => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => $range[0], 'max_range' => $range[1]]]) !== false));
        }
        if ($type === 'guid' || $type === 'uuid') {
            return array_values(array_filter($ids, static fn(int|string $id): bool => is_string($id) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1));
        }

        return $ids;
    }
}
