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
 * @internal (experimental) With `fuzzphony.authorization.enabled`, a lookup (and clusterOf()) also needs FUZZPHONY_LINK on the profile name, the review queue
 * FUZZPHONY_LINK_REVIEW, decide()/undo() FUZZPHONY_LINK_DECIDE, forget()/`forget --undo`/subjectReport()
 * FUZZPHONY_LINK_ERASE (no voter of the bundle grants it: the application's voter must; a voter can
 * allow search but not linkage: linkage builds dossiers) and the profile's own `granted` attribute when it has one. Outside a firewall
 * (no token) it fails closed, as the search's AuthorizationGuard does.
 */
final readonly class LinkAuthorization implements LinkAuthorizer
{
    public const string ATTRIBUTE = LinkAuthorizer::LINK;

    public function __construct(
        private AuthorizationCheckerInterface $checker,
        private TokenStorageInterface $tokens,
    ) {}

    #[\Override]
    public function check(ProfileDefinition $profile, Actor $actor, string $attribute = LinkAuthorizer::LINK): void
    {
        $denied = new AccessDenied(sprintf('%s profile "%s" is not granted to this actor.', match ($attribute) {
            LinkAuthorizer::REVIEW => 'Reviewing the pairs of linkage',
            LinkAuthorizer::DECIDE => 'Deciding pairs of linkage',
            LinkAuthorizer::ERASE => 'Erasing keys from (or reporting on a key of) linkage',
            default => 'Linking with',
        }, $profile->name));
        if ($this->tokens->getToken() === null) {
            throw $denied;
        }
        try {
            foreach ($profile->granted === null ? [$attribute] : [$attribute, $profile->granted] as $asked) {
                if (!$this->checker->isGranted($asked, $profile->name)) {
                    throw $denied;
                }
            }
        } catch (AuthenticationCredentialsNotFoundException) {
            throw $denied;
        }
    }
}
