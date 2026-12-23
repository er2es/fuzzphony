<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\EasyAdmin;

use Doctrine\Persistence\ManagerRegistry;
use Fuzzphony\Bundle\EasyAdmin\AdminIndex;
use Fuzzphony\Bundle\EasyAdmin\AdminIndexes;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Controller\ContactCrudController;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Contact;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\Service\ServiceProviderInterface;

/** Where the definitions come from; what they contain is tested with the real EasyAdmin. */
final class AdminIndexesTest extends TestCase
{
    private const string KEY = 'fuzzphony_easyadmin_indexes';

    public function testAPageTakesThemFromTheCacheAndACommandNever(): void
    {
        $cache = new ArrayAdapter();
        $kept = [\stdClass::class => new AdminIndex(\stdClass::class, ['a controller'], skipped: 'from the cache')];
        $cache->save($cache->getItem(self::KEY)->set($kept));

        self::assertEquals($kept, self::indexes($cache, page: true)->all());
        self::assertSame([Contact::class], array_keys(self::indexes($cache)->all()));
        self::assertSame([Contact::class], array_keys(self::indexes($cache, page: true)->all()), 'The command has left the new ones for the pages.');
    }

    public function testAnotherValueInTheCacheIsNotTaken(): void
    {
        $cache = new ArrayAdapter();
        $cache->save($cache->getItem(self::KEY)->set(['of an older version']));

        self::assertSame([Contact::class], array_keys(self::indexes($cache, page: true)->all()));
    }

    public function testTheWarmerFillsTheCache(): void
    {
        $cache = new ArrayAdapter();
        $warmer = self::indexes($cache, page: true);

        self::assertTrue($warmer->isOptional());
        self::assertSame([], $warmer->warmUp('unused'));
        self::assertIsArray($kept = $cache->getItem(self::KEY)->get());
        self::assertSame([Contact::class], array_keys($kept));
    }

    public function testACacheThatCannotBeWrittenCostsOnlyTheWork(): void
    {
        $cache = self::createStub(CacheItemPoolInterface::class);
        $cache->method('save')->willThrowException(new \RuntimeException('the disk is full'));

        self::assertSame([Contact::class], array_keys(self::indexes($cache)->all()));
    }

    /** The controller cannot be made without a request here: its class says which entity it is for. A service that is no controller is passed over. */
    private static function indexes(CacheItemPoolInterface $cache, bool $page = false): AdminIndexes
    {
        $controllers = self::createStub(ServiceProviderInterface::class);
        $controllers->method('getProvidedServices')->willReturn([ContactCrudController::class => '?', 'another' => '?']);
        $controllers->method('get')->willReturnCallback(static fn(string $id): object => $id === 'another' ? new \stdClass() : throw new \LogicException('There is no request.'));

        return new AdminIndexes(self::createStub(ManagerRegistry::class), $controllers, self::createStub(ServiceProviderInterface::class), 'default', cache: $cache, cacheInCli: $page);
    }
}
