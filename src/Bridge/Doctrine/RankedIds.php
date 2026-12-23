<?php

declare(strict_types=1);

namespace Fuzzphony\Bridge\Doctrine;

use Doctrine\ORM\QueryBuilder;

/**
 * @internal The ids a search found, on a Doctrine query of the entity (its root alias): the restriction to them, and their order. The
 * order is one array parameter and one function call; a CASE with a branch and a parameter per id costs three times as much at 1000 ids.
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
        // an array literal of PostgreSQL: every element quoted, so commas, braces and NULL are text
        $elements = array_map(static fn(int|string $id): string => '"' . addcslashes((string) $id, '"\\') . '"', $ids);
        $query
            ->addSelect(sprintf('%s(%s.%s, :%s) AS HIDDEN fuzzphony_rank', self::RANK, $query->getRootAliases()[0], $idField, $parameter))
            ->setParameter($parameter, '{' . implode(',', $elements) . '}')
            ->orderBy('fuzzphony_rank', 'ASC');
    }
}
