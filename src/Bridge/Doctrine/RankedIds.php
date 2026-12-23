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
     * Replaces the order of the query by the order of the ids; what is ordered later (addOrderBy) breaks ties.
     *
     * @param list<int|string> $ids
     */
    public static function order(QueryBuilder $query, string $idField, array $ids, string $parameter): void
    {
        $query->getEntityManager()->getConfiguration()->addCustomNumericFunction(self::RANK, RankFunction::class);
        $query
            ->addSelect(sprintf('%s(%s.%s, :%s) AS HIDDEN fuzzphony_rank', self::RANK, $query->getRootAliases()[0], $idField, $parameter))
            ->setParameter($parameter, json_encode(array_flip(array_reverse(array_map(strval(...), $ids), true)), JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR))
            ->orderBy('fuzzphony_rank');
    }
}
