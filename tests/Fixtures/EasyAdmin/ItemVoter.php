<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin;

use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Item;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Nobody may see a deleted item.
 *
 * @extends Voter<string, Item>
 */
final class ItemVoter extends Voter
{
    public const string SEE = 'SEE_ITEM';

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::SEE && $subject instanceof Item;
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        return !$subject->deleted;
    }
}
