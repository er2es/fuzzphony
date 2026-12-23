<?php

declare(strict_types=1);

namespace Fuzzphony\Bridge\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Fuzzphony\Core\Definition\CompositeKeyNaming;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\NamingStrategy;
use Fuzzphony\Core\Exception\InvalidDefinition;

/** @internal Uses the real table / column names from Doctrine ORM mapping, so #[Searchable] needs no names. */
final readonly class DoctrineNamingStrategy implements NamingStrategy, CompositeKeyNaming
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    #[\Override]
    public function table(string $class): string
    {
        $metadata = $this->entityManager->getClassMetadata($class);
        $schema = $metadata->getSchemaName();

        return self::stored(($schema !== null && $schema !== '' ? $schema . '.' : '') . $metadata->getTableName(), $metadata->table['quoted'] ?? null);
    }

    #[\Override]
    public function column(string $class, string $property): string
    {
        $metadata = $this->entityManager->getClassMetadata($class);
        if ($metadata->hasField($property)) {
            return self::fieldColumn($metadata, $property);
        }
        if ($metadata->hasAssociation($property) && $metadata->isSingleValuedAssociation($property)) {
            return self::joinColumn($metadata, $property);
        }

        return $property;
    }

    #[\Override]
    public function idColumn(string $class): string
    {
        $metadata = $this->entityManager->getClassMetadata($class);
        $identifier = $metadata->getIdentifierFieldNames();
        if (count($identifier) !== 1) {
            throw new InvalidDefinition($class, [sprintf('%s has a composite identifier; Fuzzphony indexes need a single-column id.', $class)]);
        }

        return self::fieldColumn($metadata, $identifier[0]);
    }

    /**
     * The identifier columns in the mapping's order. A part is a field or a to-one association (`#[Id] #[ManyToOne] Order $order` is
     * its join column `order_id`, typed like the target's id); Doctrine allows only one join column there.
     */
    #[\Override]
    public function idColumns(string $class): array
    {
        $metadata = $this->entityManager->getClassMetadata($class);
        $columns = [];
        foreach ($metadata->getIdentifierFieldNames() as $field) {
            if ($metadata->hasAssociation($field)) {
                // Doctrine itself refuses an identifier association with several join columns or to a composite id (MappingException)
                $targetMetadata = $this->entityManager->getClassMetadata($metadata->getAssociationTargetClass($field));
                $targetFields = $targetMetadata->getIdentifierFieldNames();
                $columns[self::joinColumn($metadata, $field)] = self::type($targetMetadata->getTypeOfField($targetFields[0]));

                continue;
            }
            $columns[self::fieldColumn($metadata, $field)] = self::type($metadata->getTypeOfField($field));
        }

        return $columns;
    }

    /**
     * The name as PostgreSQL stores it: Doctrine writes a mapped name without backticks unquoted, which PostgreSQL folds to lower case.
     *
     * @internal
     */
    public static function stored(string $name, ?bool $quoted): string
    {
        return $quoted === true ? $name : strtolower($name);
    }

    /** @param ClassMetadata<object> $metadata */
    private static function fieldColumn(ClassMetadata $metadata, string $field): string
    {
        return self::stored($metadata->getColumnName($field), $metadata->fieldMappings[$field]->quoted ?? null);
    }

    /** @param ClassMetadata<object> $metadata */
    private static function joinColumn(ClassMetadata $metadata, string $association): string
    {
        return self::stored($metadata->getSingleAssociationJoinColumnName($association), $metadata->associationMappings[$association]->joinColumns[0]->quoted ?? null);
    }

    private static function type(?string $doctrineType): IdType
    {
        return match ($doctrineType) {
            'integer', 'bigint', 'smallint' => IdType::Int,
            'uuid', 'guid' => IdType::Uuid,
            default => IdType::String,
        };
    }

    #[\Override]
    public function idType(string $class): IdType
    {
        $metadata = $this->entityManager->getClassMetadata($class);
        $type = $metadata->getTypeOfField($metadata->getIdentifierFieldNames()[0]);

        return match ($type) {
            'integer', 'bigint', 'smallint' => IdType::Int,
            'uuid', 'guid' => IdType::Uuid,
            default => IdType::String,
        };
    }
}
