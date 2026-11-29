<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Security;

use Fuzzphony\Core\Exception\AccessDenied;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;

/**
 * @experimental Public, but without a BC promise until declared stable. Decides whether an actor may link with a profile, on top of searching its index (a voter can allow search but
 * not linkage: linkage builds dossiers). Asked before the guards of the index, so a refusal spends no rate-limit token.
 */
interface LinkAuthorizer
{
    /** @throws AccessDenied */
    public function check(ProfileDefinition $profile, Actor $actor): void;
}
