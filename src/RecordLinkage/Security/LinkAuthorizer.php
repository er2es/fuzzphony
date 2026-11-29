<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Security;

use Fuzzphony\Core\Exception\AccessDenied;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;

/**
 * @experimental Public, but without a BC promise until declared stable. Decides whether an actor may link with a profile (or read its
 * review queue, or decide its pairs), on top of searching its index (a voter can allow search but not linkage: linkage builds dossiers).
 * Asked before the guards of the index, so a refusal spends no rate-limit token.
 */
interface LinkAuthorizer
{
    /** A lookup and clusterOf() (cluster ids reveal "these rows are linked", which is what the profile is for). */
    public const string LINK = 'FUZZPHONY_LINK';
    /** The review queue (probabilities and explanations of stored pairs). */
    public const string REVIEW = 'FUZZPHONY_LINK_REVIEW';
    /** decide() and undo(). */
    public const string DECIDE = 'FUZZPHONY_LINK_DECIDE';

    /**
     * @param self::LINK|self::REVIEW|self::DECIDE $attribute
     *
     * @throws AccessDenied
     */
    public function check(ProfileDefinition $profile, Actor $actor, string $attribute = self::LINK): void;
}
