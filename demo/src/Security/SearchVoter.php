<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * fuzzphony.authorization asks isGranted('FUZZPHONY_SEARCH', 'intranet') before every search made as an actor: this voter
 * grants it to ROLE_USER. It abstains on every other attribute and index, so a role such as the ROLE_HR of a field
 * (`granted: ROLE_HR`) is decided by Symfony's own role voter.
 *
 * @extends Voter<string, string>
 */
final class SearchVoter extends Voter
{
    public const string ATTRIBUTE = 'FUZZPHONY_SEARCH';
    /** The linkage attributes, granted for the tenant sample's profile only (the subject report needs the erase attribute: ROLE_HR only; decide is never granted). */
    private const array LINK = ['FUZZPHONY_LINK', 'FUZZPHONY_LINK_REVIEW', 'FUZZPHONY_LINK_ERASE'];
    /** The intranet index, the tenant sample's index and its profile: ROLE_USER may use them. */
    private const array SUBJECTS = ['intranet', 'lk_tenant_people', 'tenant_person'];

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::ATTRIBUTE, ...self::LINK], true) && in_array($subject, self::SUBJECTS, true);
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        return in_array($attribute === 'FUZZPHONY_LINK_ERASE' ? 'ROLE_HR' : 'ROLE_USER', $token->getRoleNames(), true);
    }
}
