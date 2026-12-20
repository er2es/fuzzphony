<?php

declare(strict_types=1);

namespace Fuzzphony\Bridge\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\Persistence\ObjectManager;
use Fuzzphony\Core\Definition\CompositeKey;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\SyncMode;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Exception\InvalidArgument;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Sync\RefreshDispatcher;

/**
 * Sync mode "orm": collects changed entity ids during a flush and hands them to a RefreshDispatcher
 * right after it: immediately (default) or asynchronously through Symfony Messenger.
 * (Joined data changed by other entities is not seen; use "queue" mode with watches for that.)
 *
 * @internal
 */
final class OrmSyncListener
{
    /** @var array<string, array<string, array{int|string, \WeakReference<ObjectManager>}>> index => id => [id, the manager that changed it] */
    private array $pending = [];

    public function __construct(
        private readonly RefreshDispatcher $dispatcher,
        private readonly IndexRegistry $registry,
    ) {}

    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->track($args->getObject(), $args->getObjectManager(), $args->getObjectManager()->getClassMetadata($args->getObject()::class)->getIdentifierValues($args->getObject()));
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $this->track($args->getObject(), $args->getObjectManager(), $args->getObjectManager()->getClassMetadata($args->getObject()::class)->getIdentifierValues($args->getObject()));
    }

    /** The id is captured before removal because generated ids may be cleared afterwards. */
    public function preRemove(PreRemoveEventArgs $args): void
    {
        $this->track($args->getObject(), $args->getObjectManager(), $args->getObjectManager()->getClassMetadata($args->getObject()::class)->getIdentifierValues($args->getObject()));
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $index => $entries) {
            // a flush that failed never reaches postFlush and Doctrine closes its manager: what that manager collected is
            // dropped here, instead of being refreshed with the next successful flush (of another manager)
            $ids = [];
            foreach ($entries as [$id, $owner]) {
                $manager = $owner->get();
                if ($manager !== null && ($manager === $args->getObjectManager() || !$manager instanceof EntityManagerInterface || $manager->isOpen())) {
                    $ids[] = $id;
                }
            }
            if ($ids !== []) {
                $this->dispatcher->dispatch($this->registry->get($index), $ids);
            }
        }
    }

    /**
     * An entity with a composite identifier: its key is the canonical text of the identifier parts (an association part is the target's
     * id), matched to the index's key columns by column name; an index whose key does not match the mapping is skipped, never an error
     * inside the user's flush.
     */
    private function trackComposite(object $entity, ObjectManager $manager): void
    {
        $class = $entity::class;
        if (!$manager instanceof EntityManagerInterface) {
            return; // @codeCoverageIgnore
        }
        $keys = [];
        foreach ($this->registry->allFor($class) as $index) {
            if ($index->sync === SyncMode::Orm && self::compositeOf($index, $class) !== null) {
                $keys[] = $index;
            }
        }
        if ($keys === []) {
            return;
        }
        try {
            $fields = $manager->getClassMetadata($class)->getIdentifierFieldNames();
            $columns = array_keys(new DoctrineNamingStrategy($manager)->idColumns($class));
            $identifier = $manager->getUnitOfWork()->getEntityIdentifier($entity);
            $byColumn = [];
            foreach ($fields as $i => $field) {
                $value = $identifier[$field] ?? null;
                if (!(is_int($value) || is_string($value) || $value instanceof \Stringable)) {
                    // an identifier part that is no scalar: Doctrine resolves association parts to the target's id, so none arrives here
                    return; // @codeCoverageIgnore
                }
                $byColumn[$columns[$i]] = $value instanceof \Stringable ? (string) $value : $value;
            }
            // @codeCoverageIgnoreStart
        } catch (FuzzphonyException) {
            // the mapping does not fit the index's key: skipped, never an error inside the user's flush
            return;
        }
        // @codeCoverageIgnoreEnd
        foreach ($keys as $index) {
            try {
                $key = self::compositeOf($index, $class)?->canonical($byColumn);
                if ($key !== null && $index->isMultiSource()) {
                    $key = $index->sourceForEntity($class)?->key($key); // the kind of the source that reads this class
                }
                // @codeCoverageIgnoreStart
            } catch (InvalidArgument) {
                // a key that does not fit the index (another type than the mapping): skipped, never an error inside the user's flush
                continue;
            }
            // @codeCoverageIgnoreEnd
            if ($key !== null) {
                $this->pending[$index->name][$key] = [$key, \WeakReference::create($manager)];
            }
        }
    }

    /** The composite id the index reads the class by: its own, or (multi-source) the one of the source that reads the class. */
    private static function compositeOf(IndexDefinition $index, string $class): ?CompositeKey
    {
        return $index->isMultiSource() ? $index->sourceForEntity($class)?->source->key : $index->compositeKey();
    }

    /** @param array<string, mixed> $identifier */
    private function track(object $entity, ObjectManager $manager, array $identifier): void
    {
        $class = $entity::class;
        if (!$this->registry->has($class)) {
            return;
        }
        if (count($identifier) !== 1) {
            $this->trackComposite($entity, $manager);

            return;
        }
        $id = reset($identifier);
        if (!(is_int($id) || is_string($id) || $id instanceof \Stringable)) {
            return;
        }
        $id = $id instanceof \Stringable ? (string) $id : $id;
        // every index that reads the class is refreshed (several indexes per entity, a multi-source index next to an attribute index)
        foreach ($this->registry->allFor($class) as $index) {
            if ($index->sync !== SyncMode::Orm) {
                continue;
            }
            $key = $id;
            if ($index->isMultiSource()) {
                // the source that reads this entity class decides the kind of the stored key
                $source = $index->sourceForEntity($class);
                if ($source === null) {
                    // allFor() lists only the indexes that read the class, so a multi-source one has a source for it
                    continue; // @codeCoverageIgnore
                }
                $key = $source->key($id);
            }
            $this->pending[$index->name][(string) $key] = [$key, \WeakReference::create($manager)];
        }
    }
}
