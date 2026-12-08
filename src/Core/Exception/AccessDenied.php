<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Exception;

/** The actor may not search this index (the HTTP layer shows 403). */
final class AccessDenied extends \RuntimeException implements SearchRefused
{
    public static function forIndex(string $index): self
    {
        return new self(sprintf('Searching index "%s" is not granted to this actor.', $index));
    }

    public static function hiddenFilter(string $index, string $filter, string $field): self
    {
        return new self(sprintf('Filter "%s" of index "%s" reads the column of the field "%s", which this actor may not see: it cannot be used in where() or facets().', $filter, $index, $field));
    }

    public static function tenantMismatch(string $index): self
    {
        return new self(sprintf('Searching index "%s" for a tenant other than the actor\'s is not allowed (asSystem() is the way to search across tenants).', $index));
    }

    public static function systemSwitchedOff(string $index): self
    {
        return new self(sprintf('Searching index "%s" as the system is switched off (fuzzphony.authorization.allow_system: false).', $index));
    }
}
