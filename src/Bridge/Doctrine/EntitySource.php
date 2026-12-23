<?php

declare(strict_types=1);

namespace Fuzzphony\Bridge\Doctrine;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\AssociationMapping;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\InverseSideMapping;
use Doctrine\ORM\Mapping\JoinColumnMapping;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexBuilder;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Support\Identifier;

/**
 * @internal The source query and the watches of an index, made of property paths of an entity (`name`, `family.name`, `tags.label`): the
 * joins come from the Doctrine mapping. A path over a collection becomes one text with every value. Each table on the way is watched, so a
 * renamed family, a new tag link or a deleted child row refreshes the documents it is part of.
 */
final class EntitySource
{
    /** @var ClassMetadata<object> */
    private readonly ClassMetadata $root;
    private readonly DoctrineNamingStrategy $names;

    /** @var list<string> */
    private array $select = [];

    /** @var array<string, string> the joins of the main query, by path */
    private array $joins = [];

    /** @var array<string, array{table: string, key: string, ids: string, columns: array<string, true>|null}> each once, however many paths need it */
    private array $watches = [];

    /** @param class-string $class */
    public function __construct(private readonly EntityManagerInterface $entityManager, string $class)
    {
        $this->names = new DoctrineNamingStrategy($entityManager);
        $this->root = $this->metadata($class);
        $this->select[] = sprintf('t0.%s AS id', Identifier::quote($this->idColumn()));
        $this->watch($this->table($this->root), $this->idColumn(), 'SELECT :id', [$this->idColumn()]);
    }

    /** @throws InvalidDefinition when the path is no property of the entity, or is mapped in a way that has no single join column */
    public function add(string $column, string $path): void
    {
        $metadata = $this->root;
        $rest = $path;
        $alias = 't0';
        $chain = [];
        $many = false;
        $from = '';
        while (!$metadata->hasField($rest)) {
            [$association, $rest] = explode('.', $rest, 2) + [1 => ''];
            if ($rest === '' || !$metadata->hasAssociation($association)) {
                throw $this->unsupported($path, 'it is not a property that can be read as text');
            }
            $next = 't_' . Identifier::snake($from === '' ? $association : str_replace('.', '_', $from) . '_' . $association);
            $many = $many || $metadata->isCollectionValuedAssociation($association);
            $chain[] = $this->hop($metadata, $association, $alias, $next, $chain, $path);
            $metadata = $this->metadata($metadata->getAssociationTargetClass($association));
            $alias = $next;
            $from .= ($from === '' ? '' : '.') . $association;
        }
        $value = sprintf('CAST(%s.%s AS text)', $alias, Identifier::quote($this->names->column($metadata->getName(), $rest)));
        $this->uses($metadata, $this->names->column($metadata->getName(), $rest));
        if ($many) {
            [$first, $others] = [$chain[0], array_slice($chain, 1)];
            $value = sprintf(
                "(SELECT string_agg(DISTINCT %s, ' ') FROM %s%s WHERE %s)",
                $value,
                $first['from'],
                implode('', array_map(static fn(array $hop): string => sprintf(' JOIN %s ON %s', $hop['from'], $hop['on']), $others)),
                $first['on'],
            );
        } else {
            foreach ($chain as $hop) {
                $this->joins[$hop['alias']] = sprintf(' LEFT JOIN %s ON %s', $hop['from'], $hop['on']);
            }
        }
        $this->select[] = sprintf('%s AS %s', $value, Identifier::quote($column));
    }

    /** Gives the index builder the source, the id type, and the watches. */
    public function applyTo(IndexBuilder $builder): IndexBuilder
    {
        $builder->fromQuery(sprintf('SELECT %s FROM %s t0%s', implode(', ', $this->select), Identifier::quote($this->table($this->root)), implode('', $this->joins)))
            ->idType($this->idType());
        foreach ($this->watches as $watch) {
            $builder->watch($watch['table'], $watch['ids'], $watch['key'], $watch['columns'] === null ? null : array_keys($watch['columns']));
        }

        return $builder;
    }

    /** As PostgreSQL stores it: a ulid and the id types of an application are uuid, integer or text columns, and only like compares with like. */
    private function idType(): IdType
    {
        $id = $this->root->getFieldMapping($this->root->getSingleIdentifierFieldName());
        $column = strtoupper(Type::getType($id->type)->getSQLDeclaration(['name' => $id->columnName, 'length' => $id->length, 'precision' => $id->precision ?? 10, 'scale' => $id->scale ?? 0], new PostgreSQLPlatform()));

        return match (true) {
            str_starts_with($column, 'UUID') => IdType::Uuid,
            preg_match('/^(?:BIG|SMALL)?INT/', $column) === 1 => IdType::Int,
            preg_match('/CHAR|TEXT/', $column) === 1 => IdType::String,
            default => throw new InvalidDefinition($this->root->getName(), [sprintf('its id is a %s column: only integer, uuid and text ids can be indexed', $column)]),
        };
    }

    /**
     * One association: what to join, on which condition, and the watches that follow it.
     *
     * @param ClassMetadata<object>                                      $metadata the class that has the association, under $alias
     * @param list<array{alias: string, from: string, on: string}> $chain    the hops before it
     *
     * @return array{alias: string, from: string, on: string}
     */
    private function hop(ClassMetadata $metadata, string $association, string $alias, string $next, array $chain, string $path): array
    {
        $mapping = $metadata->getAssociationMapping($association);
        $target = $this->metadata($metadata->getAssociationTargetClass($association));
        $table = $this->table($target);
        $owning = $mapping->isOwningSide() ? $mapping : $target->getAssociationMapping($this->mappedBy($mapping, $path));
        if ($owning instanceof ManyToManyOwningSideMapping) {
            $columns = [$this->single($owning->joinTable->joinColumns, $path), $this->single($owning->joinTable->inverseJoinColumns, $path)];
            [[$here, $hereRef], [$there, $thereRef]] = $mapping->isOwningSide() ? $columns : array_reverse($columns);
            $link = DoctrineNamingStrategy::stored(($owning->joinTable->schema !== null ? $owning->joinTable->schema . '.' : '') . $owning->joinTable->name, $owning->joinTable->quoted);
            $linkAlias = 'l' . $next;
            $on = self::equal($linkAlias, $here, $alias, $hereRef);
            $this->watch($link, $here, $this->documents($chain, self::is($alias, $hereRef)));
            $this->watch($table, $thereRef, $this->documents($chain, self::is($linkAlias, $there), sprintf('%s %s ON %s', Identifier::quote($link), $linkAlias, $on)), []);

            return [
                'alias' => $next,
                'from' => sprintf('(%s %s JOIN %s %s ON %s)', Identifier::quote($link), $linkAlias, Identifier::quote($table), $next, self::equal($next, $thereRef, $linkAlias, $there)),
                'on' => $on,
            ];
        }
        if (!$owning instanceof ToOneOwningSideMapping) {
            throw $this->unsupported($path, 'its association has no join column'); // @codeCoverageIgnore (Doctrine has no other owning side)
        }
        [$key, $reference] = $this->single($owning->joinColumns, $path);
        $from = Identifier::quote($table) . ' ' . $next;
        if ($mapping->isOwningSide()) {
            $this->uses($metadata, $key);
            $this->watch($table, $reference, $this->documents($chain, self::is($alias, $key)), []);

            return ['alias' => $next, 'from' => $from, 'on' => self::equal($next, $reference, $alias, $key)];
        }
        // the key of the watch is the child's foreign key: a deleted child, or one that moved, still names its parent
        $this->watch($table, $key, $this->documents($chain, self::is($alias, $reference)), [$key]);

        return ['alias' => $next, 'from' => $from, 'on' => self::equal($next, $key, $alias, $reference)];
    }

    /**
     * The ids of the documents whose row, followed along the chain, meets the condition.
     *
     * @param list<array{alias: string, from: string, on: string}> $chain
     */
    private function documents(array $chain, string $condition, ?string $join = null): string
    {
        if ($chain === [] && $join === null && $condition === self::is('t0', $this->idColumn())) {
            return 'SELECT :id';
        }
        $joins = array_map(static fn(array $hop): string => sprintf(' JOIN %s ON %s', $hop['from'], $hop['on']), $chain);

        return sprintf('SELECT t0.%s FROM %s t0%s%s WHERE %s', Identifier::quote($this->idColumn()), Identifier::quote($this->table($this->root)), implode('', $joins), $join === null ? '' : ' JOIN ' . $join, $condition);
    }

    /** @param list<string>|null $columns the columns whose change matters; null: every one (a link row has nothing else) */
    private function watch(string $table, string $key, string $ids, ?array $columns = null): void
    {
        $this->watches[$table . '|' . $key . '|' . $ids] ??= ['table' => $table, 'key' => $key, 'ids' => $ids, 'columns' => $columns === null ? null : array_fill_keys($columns, true)];
    }

    /**
     * A column of a class that the document depends on: every watch of its table fires on it.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function uses(ClassMetadata $metadata, string $column): void
    {
        foreach ($this->watches as $name => $watch) {
            if ($watch['table'] === $this->table($metadata) && $watch['columns'] !== null) {
                $this->watches[$name]['columns'][$column] = true;
            }
        }
    }

    private static function is(string $alias, string $column): string
    {
        return sprintf('%s.%s = :id', $alias, Identifier::quote($column));
    }

    private static function equal(string $alias, string $column, string $other, string $otherColumn): string
    {
        return sprintf('%s.%s = %s.%s', $alias, Identifier::quote($column), $other, Identifier::quote($otherColumn));
    }

    private function mappedBy(AssociationMapping $mapping, string $path): string
    {
        return $mapping instanceof InverseSideMapping ? $mapping->mappedBy : throw $this->unsupported($path, 'its association has no owning side');
    }

    /**
     * @param array<array-key, JoinColumnMapping> $columns
     *
     * @return array{string, string} the foreign key column and the column it refers to
     */
    private function single(array $columns, string $path): array
    {
        $column = count($columns) === 1 ? array_values($columns)[0] : throw $this->unsupported($path, 'its association is joined by several columns');

        return [DoctrineNamingStrategy::stored($column->name, $column->quoted), DoctrineNamingStrategy::stored($column->referencedColumnName, $column->quoted)];
    }

    private function idColumn(): string
    {
        return $this->names->idColumn($this->root->getName());
    }

    /** @param ClassMetadata<object> $metadata */
    private function table(ClassMetadata $metadata): string
    {
        return $this->names->table($metadata->getName());
    }

    /**
     * @param class-string $class
     *
     * @return ClassMetadata<object>
     */
    private function metadata(string $class): ClassMetadata
    {
        $metadata = $this->entityManager->getClassMetadata($class);
        if ($metadata->isInheritanceTypeJoined()) {
            throw new InvalidDefinition($class, ['Its columns are spread over several tables (JOINED inheritance).']);
        }

        return $metadata;
    }

    private function unsupported(string $path, string $why): InvalidDefinition
    {
        return new InvalidDefinition($this->root->getName(), [sprintf('"%s" cannot be indexed: %s.', $path, $why)]);
    }
}
