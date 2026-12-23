<?php

declare(strict_types=1);

namespace Fuzzphony\Bridge\Doctrine;

use Doctrine\ORM\QueryBuilder;

/**
 * @internal The ids a search found, on a Doctrine query of the entity (its root alias): the restriction to them, and their order. The
 * order is one JSON parameter with a lookup by key per row; a CASE with a branch and a parameter per id costs three times as much at 1000
 * ids, and array_position() walks the whole list for every row.
 */
final readonly class RankedIds
{
    /** The name of the hidden select column that is ordered by. */
    public const string COLUMN = 'fuzzphony_rank';

    private const string RANK = 'FUZZPHONY_RANK';

    /** @param list<int|string> $ids */
    public static function only(QueryBuilder $query, string $idField, array $ids, string $parameter): void
    {
        if ($ids === []) {
            $query->andWhere('1 = 0');

            return;
        }
        $query->andWhere(sprintf('%s.%s IN (:%s)', $query->getRootAliases()[0], $idField, $parameter))->setParameter($parameter, $ids);
    }

    /**
     * Replaces the order of the query by the position of each id; what is ordered later (addOrderBy) breaks ties.
     *
     * @param array<int|string, int> $positions id => position; the same number twice is a tie
     */
    public static function order(QueryBuilder $query, string $idField, array $positions, string $parameter): void
    {
        self::select($query, $idField, $parameter);
        $query->setParameter($parameter, self::parameter($positions))->orderBy(self::COLUMN);
    }

    /** The hidden column alone: for a query whose select was replaced after order(). */
    public static function select(QueryBuilder $query, string $idField, string $parameter): void
    {
        $query->getEntityManager()->getConfiguration()->addCustomNumericFunction(self::RANK, RankFunction::class);
        $query->addSelect(sprintf('%s(%s.%s, :%s) AS HIDDEN %s', self::RANK, $query->getRootAliases()[0], $idField, $parameter, self::COLUMN));
    }

    /** @param array<int|string, int> $positions */
    public static function parameter(array $positions): string
    {
        return json_encode($positions, JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR);
    }

    /**
     * A list of ids, best first, as positions.
     *
     * @param list<int|string> $ids
     *
     * @return array<int|string, int>
     */
    public static function positions(array $ids): array
    {
        return array_flip(array_reverse($ids, true));
    }
}
