<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Security;

use Fuzzphony\Core\Exception\AccessDenied;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;

/**
 * @experimental Public, but without a BC promise until declared stable. Decides whether an actor may link with a profile (or read its
 * review queue, decide its pairs, or erase and report on a key), on top of searching its index (a voter can allow search but not linkage: linkage builds dossiers).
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
    /** forget(), unforget() and subjectReport() (GDPR erasure and subject access); a voter that knows nothing of it denies it. */
    public const string ERASE = 'FUZZPHONY_LINK_ERASE';

    /**
     * @param self::LINK|self::REVIEW|self::DECIDE|self::ERASE $attribute
     *
     * @throws AccessDenied
     */
    public function check(ProfileDefinition $profile, Actor $actor, string $attribute = self::LINK): void;
}
