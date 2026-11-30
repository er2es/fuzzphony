<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\Security;

use Fuzzphony\Bundle\Security\LinkAuthorization;
use Fuzzphony\Core\Exception\AccessDenied;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\RecordLinkage\Definition\Block;
use Fuzzphony\RecordLinkage\Definition\Comparator;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\Tests\Fixtures\FakeAuthorizationChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class LinkAuthorizationTest extends TestCase
{
    private static function profile(?string $granted = null): ProfileDefinition
    {
        return new ProfileDefinition('person', 'people', ['name' => Comparator::personName()], ['hu'], [new Block('name')], granted: $granted);
    }

    private static function check(FakeAuthorizationChecker $checker, ?string $granted = null, bool $token = true): void
    {
        $storage = new TokenStorage();
        if ($token) {
            $storage->setToken(new UsernamePasswordToken(new InMemoryUser('ada', null), 'main'));
        }
        (new LinkAuthorization($checker, $storage))->check(self::profile($granted), new Actor());
    }

    public function testFuzzphonyLinkAndTheProfilesAttributeAreAskedOnTheProfileName(): void
    {
        $checker = new FakeAuthorizationChecker(['FUZZPHONY_LINK' => ['person' => true], 'ROLE_HR' => ['person' => true]]);
        self::check($checker, 'ROLE_HR');
        self::assertSame([['FUZZPHONY_LINK', 'person'], ['ROLE_HR', 'person']], $checker->asked);
    }

    public function testTheReviewAndDecideAttributesAreAskedInsteadOfLink(): void
    {
        $checker = new FakeAuthorizationChecker(['FUZZPHONY_LINK_REVIEW' => ['person' => true], 'FUZZPHONY_LINK_DECIDE' => ['person' => true]]);
        $storage = new TokenStorage();
        $storage->setToken(new UsernamePasswordToken(new InMemoryUser('ada', null), 'main'));
        $authorization = new LinkAuthorization($checker, $storage);
        $authorization->check(self::profile(), new Actor(), LinkAuthorization::REVIEW);
        $authorization->check(self::profile(), new Actor(), LinkAuthorization::DECIDE);
        self::assertSame([['FUZZPHONY_LINK_REVIEW', 'person'], ['FUZZPHONY_LINK_DECIDE', 'person']], $checker->asked);
        foreach ([[LinkAuthorization::REVIEW, 'Reviewing the pairs of linkage profile'], [LinkAuthorization::DECIDE, 'Deciding pairs of linkage profile']] as [$attribute, $message]) {
            try {
                (new LinkAuthorization(new FakeAuthorizationChecker(['FUZZPHONY_LINK' => ['person' => true]]), $storage))->check(self::profile(), new Actor(), $attribute);
                self::fail('a voter that knows only FUZZPHONY_LINK denies it');
            } catch (AccessDenied $e) {
                self::assertStringStartsWith($message, $e->getMessage());
            }
        }
    }

    /** @return iterable<string, array{FakeAuthorizationChecker, ?string, bool}> */
    public static function denials(): iterable
    {
        yield 'search only' => [new FakeAuthorizationChecker(['FUZZPHONY_SEARCH' => ['people' => true]]), null, true];
        yield 'no profile attribute' => [new FakeAuthorizationChecker(['FUZZPHONY_LINK' => ['person' => true]]), 'ROLE_HR', true];
        yield 'no token' => [new FakeAuthorizationChecker(['FUZZPHONY_LINK' => ['person' => true]]), null, false];
        yield 'token gone' => [new FakeAuthorizationChecker([], true), null, true];
    }

    #[DataProvider('denials')]
    public function testItFailsClosed(FakeAuthorizationChecker $checker, ?string $granted, bool $token): void
    {
        $this->expectException(AccessDenied::class);
        $this->expectExceptionMessage('Linking with profile "person" is not granted to this actor.');
        self::check($checker, $granted, $token);
    }
}
