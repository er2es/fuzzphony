<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\EasyAdmin;

use Doctrine\Persistence\ManagerRegistry;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Orm\EntityPaginatorInterface;
use Fuzzphony\Bundle\EasyAdmin\AdminIndexes;
use Fuzzphony\Bundle\EasyAdmin\AdminPaginator;
use Fuzzphony\Bundle\EasyAdmin\AdminSearchListener;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\IndexFreshness;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Service\ServiceProviderInterface;

final class AdminPaginatorTest extends TestCase
{
    /** EasyAdmin's pages ask the paginator that paginate() returns; an application may ask the service itself. */
    public function testEverythingButTheSearchIsThePaginatorsOwn(): void
    {
        $own = self::createStub(EntityPaginatorInterface::class);
        $own->method('generateUrlForPage')->willReturnMap([[3, '/admin/item?page=3']]);
        $own->method('getCurrentPage')->willReturn(4);
        $own->method('getLastPage')->willReturn(9);
        $own->method('getPageRange')->willReturnMap([[1, 2, [1, 2, null, 4]]]);
        $own->method('getPageSize')->willReturn(20);
        $own->method('hasPreviousPage')->willReturn(true);
        $own->method('getPreviousPage')->willReturn(3);
        $own->method('hasNextPage')->willReturn(true);
        $own->method('getNextPage')->willReturn(5);
        $own->method('hasToPaginate')->willReturn(true);
        $own->method('isOutOfRange')->willReturn(true);
        $own->method('getNumResults')->willReturn(171);
        $own->method('getResults')->willReturn(['a row']);
        $own->method('getResultsAsJson')->willReturn('{"results":[]}');

        $engine = new PostgresEngine($connection = self::createStub(Connection::class));
        $services = self::createStub(ServiceProviderInterface::class);
        $paginator = new AdminPaginator($own, new AdminSearchListener(
            new AdminIndexes(self::createStub(ManagerRegistry::class), $services, $services, 'default'),
            new Fuzzphony($engine, new IndexRegistry()),
            $engine,
            new IndexFreshness($connection, new Names(), $engine),
        ));

        self::assertSame(
            ['/admin/item?page=3', 4, 9, [1, 2, null, 4], 20, true, 3, true, 5, true, true, 171, ['a row'], '{"results":[]}'],
            [
                $paginator->generateUrlForPage(3),
                $paginator->getCurrentPage(),
                $paginator->getLastPage(),
                $paginator->getPageRange(1, 2),
                $paginator->getPageSize(),
                $paginator->hasPreviousPage(),
                $paginator->getPreviousPage(),
                $paginator->hasNextPage(),
                $paginator->getNextPage(),
                $paginator->hasToPaginate(),
                $paginator->isOutOfRange(),
                $paginator->getNumResults(),
                $paginator->getResults(),
                $paginator->getResultsAsJson(),
            ],
        );
    }
}
