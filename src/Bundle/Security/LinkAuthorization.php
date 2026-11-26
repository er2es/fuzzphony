<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Security;

use Fuzzphony\Core\Exception\AccessDenied;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Security\LinkAuthorizer;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;

/**
 * @internal (experimental) With `fuzzphony.authorization.enabled`, a lookup also needs FUZZPHONY_LINK on the profile name (a voter can
 * allow search but not linkage: linkage builds dossiers) and the profile's own `granted` attribute when it has one. Outside a firewall
 * (no token) it fails closed, as the search's AuthorizationGuard does.
 */
final readonly class LinkAuthorization implements LinkAuthorizer
{
    public const string ATTRIBUTE = 'FUZZPHONY_LINK';

    public function __construct(
        private AuthorizationCheckerInterface $checker,
        private TokenStorageInterface $tokens,
    ) {}

    public function check(ProfileDefinition $profile, Actor $actor): void
    {
        $denied = new AccessDenied(sprintf('Linking with profile "%s" is not granted to this actor.', $profile->name));
        if ($this->tokens->getToken() === null) {
            throw $denied;
        }
        try {
            foreach ($profile->granted === null ? [self::ATTRIBUTE] : [self::ATTRIBUTE, $profile->granted] as $attribute) {
                if (!$this->checker->isGranted($attribute, $profile->name)) {
                    throw $denied;
                }
            }
        } catch (AuthenticationCredentialsNotFoundException) {
            throw $denied;
        }
    }
}
