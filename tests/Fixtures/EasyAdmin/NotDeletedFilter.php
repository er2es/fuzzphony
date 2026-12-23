<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin;

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;

/** The usual soft delete: rows marked as deleted do not exist for the ORM, on the listed entity and on every joined one. */
final class NotDeletedFilter extends SQLFilter
{
    #[\Override]
    public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        return $targetEntity->hasField('deleted') ? $targetTableAlias . '.deleted = false' : '';
    }
}
