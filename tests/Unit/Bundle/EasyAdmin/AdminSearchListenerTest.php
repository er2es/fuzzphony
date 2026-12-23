<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\EasyAdmin;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Event\AfterEntitySearchEvent;
use Fuzzphony\Bundle\EasyAdmin\AdminIndexes;
use Fuzzphony\Bundle\EasyAdmin\AdminSearchListener;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\IndexFreshness;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Tests\Unit\Core\Observability\RecordingMetricsCollector;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\ServiceProviderInterface;

final class AdminSearchListenerTest extends TestCase
{
    /** The page is EasyAdmin's whatever fails here, a controller that cannot be read included. */
    public function testAFailureInTheDefinitionsLeavesTheQueryAlone(): void
    {
        $controllers = self::createStub(ServiceProviderInterface::class);
        $controllers->method('getProvidedServices')->willThrowException(new \LogicException('a broken controller'));
        $engine = new PostgresEngine($connection = self::createStub(Connection::class));
        $logger = new class extends AbstractLogger {
            /** @var list<mixed> */
            public array $lines = [];

            #[\Override]
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = [$level, $context['entity'], $context['exception'] instanceof \Throwable ? $context['exception']->getMessage() : null];
            }
        };
        $metrics = new RecordingMetricsCollector();
        $listener = new AdminSearchListener(
            new AdminIndexes(self::createStub(ManagerRegistry::class), $controllers, self::createStub(ServiceProviderInterface::class), 'default'),
            new Fuzzphony($engine, new IndexRegistry()),
            $engine,
            new IndexFreshness($connection, new Names(), $engine),
            $logger,
            metrics: $metrics,
        );
        $query = new QueryBuilder(self::createStub(EntityManagerInterface::class))->select('entity')->from(\stdClass::class, 'entity')->where('entity.name LIKE :query');
        $dql = $query->getDQL();

        $listener(new AfterEntitySearchEvent($query, new SearchDto(new Request(), null, 'mouse', [], [], null), new EntityDto(\stdClass::class, new ClassMetadata(\stdClass::class))));

        self::assertSame($dql, $query->getDQL());
        self::assertSame([['warning', \stdClass::class, 'a broken controller']], $logger->lines);
        self::assertSame([['increment', 'fuzzphony.easyadmin.fallback', 1.0, ['index' => '', 'reason' => 'error']]], $metrics->calls);
    }
}
