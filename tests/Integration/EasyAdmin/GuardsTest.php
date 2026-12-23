<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

/** Fuzzphony's guards watch the searches of the application. Who may open a list is decided by EasyAdmin, so they leave the admin alone. */
final class GuardsTest extends AdminTestCase
{
    private const string LIST = '/admin/contact';
    private const string TYPED = 'commmon';

    private static function guarded(): AdminApp
    {
        return self::app([
            'easyadmin' => true,
            'actor' => ['user' => 'userIdentifier'],
            'rate_limit' => ['limiter' => 'one_an_hour', 'per' => 'user'],
            'authorization' => ['enabled' => true, 'index_attribute' => 'ROLE_BOSS', 'allow_system' => false],
            'search_log' => ['enabled' => true],
        ]);
    }

    #[\Override]
    protected static function prepare(): void
    {
        self::guarded()->console('cache:pool:clear', ['pools' => ['cache.rate_limiter']]);
        self::guarded()->console('fuzzphony:schema', ['--apply' => true]); // the search log needs its table
        self::guarded()->console('fuzzphony:easyadmin', ['--apply' => true]);
    }

    public function testTheyNeitherStopNorChargeNorLogASearchInTheAdmin(): void
    {
        for ($search = 1; $search <= 5; ++$search) {
            self::assertSame(AdminData::CONTACTS, self::guarded()->search(self::LIST, self::TYPED)->total, 'search ' . $search);
        }
        self::assertSame(AdminData::CONTACTS, self::guarded()->search(self::LIST, self::TYPED, user: 'clerk')->total);

        self::assertSame([200, 429], [$this->shop('boss'), $this->shop('boss')], 'The first search of the application is the first that counts.');
        self::assertSame(403, $this->shop('clerk'));
        self::assertSame(['common'], array_column(self::database()->fetchAll('SELECT DISTINCT query FROM fuzzphony_search_log'), 'query'));
    }

    private function shop(string $user): int
    {
        $browser = self::guarded()->browser($user);
        $browser->request('GET', '/shop', ['query' => 'common']);

        return $browser->getResponse()->getStatusCode();
    }
}
