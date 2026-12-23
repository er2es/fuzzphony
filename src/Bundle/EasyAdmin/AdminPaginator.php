<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\EasyAdmin;

use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Orm\EntityPaginatorInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\PaginatorDto;

/**
 * @internal EasyAdmin's paginator, the first to see the finished query of a list. An empty one gets a second look: a restriction that was
 * added after the search (an own createIndexQueryBuilder(), a filter) may leave none of the rows that were found, and another spelling
 * may be among those it does leave. Everything but paginate() is the paginator's own.
 */
final readonly class AdminPaginator implements EntityPaginatorInterface
{
    public function __construct(private EntityPaginatorInterface $paginator, private AdminSearchListener $search) {}

    #[\Override]
    public function paginate(PaginatorDto $paginatorDto, QueryBuilder $queryBuilder): EntityPaginatorInterface
    {
        $this->search->finish($queryBuilder);
        $paginator = $this->paginator->paginate($paginatorDto, $queryBuilder);

        if ($paginator->getNumResults() === 0 && $this->search->retry($queryBuilder)) {
            $paginator = $this->paginator->paginate($paginatorDto, $queryBuilder);
        }
        $this->search->highlight($queryBuilder, $paginator->getResults() ?? []);

        return $paginator;
    }

    #[\Override]
    public function generateUrlForPage(int $page): string
    {
        return $this->paginator->generateUrlForPage($page);
    }

    #[\Override]
    public function getCurrentPage(): int
    {
        return $this->paginator->getCurrentPage();
    }

    #[\Override]
    public function getLastPage(): int
    {
        return $this->paginator->getLastPage();
    }

    #[\Override]
    public function getPageRange(?int $pagesOnEachSide = null, ?int $pagesOnEdges = null): iterable
    {
        return $this->paginator->getPageRange($pagesOnEachSide, $pagesOnEdges);
    }

    #[\Override]
    public function getPageSize(): int
    {
        return $this->paginator->getPageSize();
    }

    #[\Override]
    public function hasPreviousPage(): bool
    {
        return $this->paginator->hasPreviousPage();
    }

    #[\Override]
    public function getPreviousPage(): int
    {
        return $this->paginator->getPreviousPage();
    }

    #[\Override]
    public function hasNextPage(): bool
    {
        return $this->paginator->hasNextPage();
    }

    #[\Override]
    public function getNextPage(): int
    {
        return $this->paginator->getNextPage();
    }

    #[\Override]
    public function hasToPaginate(): bool
    {
        return $this->paginator->hasToPaginate();
    }

    #[\Override]
    public function isOutOfRange(): bool
    {
        return $this->paginator->isOutOfRange();
    }

    #[\Override]
    public function getNumResults(): int
    {
        return $this->paginator->getNumResults();
    }

    #[\Override]
    public function getResults(): ?iterable
    {
        return $this->paginator->getResults();
    }

    /** The parameters differ between EasyAdmin 4 and 5. */
    #[\Override]
    public function getResultsAsJson(mixed ...$arguments): string
    {
        return $this->paginator->getResultsAsJson(...$arguments);
    }
}
