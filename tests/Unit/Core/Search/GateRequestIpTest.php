<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Core\Search;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Search\Access;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Search\ActorResolver;
use Fuzzphony\Core\Search\SearchGate;
use Fuzzphony\Core\Search\SearchGuard;
use PHPUnit\Framework\TestCase;

/** An actor the caller names carries no address; the guards (the per-IP rate limit) still see the request's own. */
final class GateRequestIpTest extends TestCase
{
    public function testAnExplicitActorWithoutAnAddressGetsTheRequestsForTheGuards(): void
    {
        /** @var \ArrayObject<int, Actor> $seen */
        $seen = new \ArrayObject();
        $guard = new class ($seen) implements SearchGuard {
            /** @param \ArrayObject<int, Actor> $seen */
            public function __construct(private \ArrayObject $seen) {}

            #[\Override]
            public function check(IndexDefinition $index, Actor $actor, bool $charge = true): Access
            {
                $this->seen[] = $actor;

                return Access::all();
            }
        };
        $resolver = new class implements ActorResolver {
            #[\Override]
            public function resolve(): Actor
            {
                return new Actor(user: 'someone', ip: '203.0.113.9');
            }
        };
        $gate = new SearchGate(guards: [$guard], actors: $resolver);
        $index = IndexDefinition::builder('gi')->fromTable('t')->field('name')->sync('manual')->build();

        $gate->access($index, new Actor(tenant: 5, user: 'ada'));
        $gate->access($index, new Actor(user: 'bob', ip: '198.51.100.1'));

        [$first, $second] = $seen->getArrayCopy();
        self::assertSame('203.0.113.9', $first->ip);
        self::assertSame('ada', $first->user, 'the named user and tenant stay');
        self::assertSame(5, $first->tenant);
        self::assertSame('198.51.100.1', $second->ip, 'an address the caller gave is kept');
    }
}
