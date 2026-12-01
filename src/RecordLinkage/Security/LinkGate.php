<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Security;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\AccessDenied;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Query\SearchQuery;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;

/** @internal The checks every gated linkage call shares (authorizer, tenant, visible and hidden compared fields); the order of the checks stays with the caller. */
final class LinkGate
{
    /**
     * Only an actor (not the system) is checked, and only when an authorizer is configured.
     *
     * @param LinkAuthorizer::LINK|LinkAuthorizer::REVIEW|LinkAuthorizer::DECIDE|LinkAuthorizer::ERASE $attribute
     */
    public static function authorize(?LinkAuthorizer $authorizer, ProfileDefinition $profile, SearchQuery $q, string $attribute = LinkAuthorizer::LINK): void
    {
        if (!$q->system && $q->actor !== null) {
            $authorizer?->check($profile, $q->actor, $attribute);
        }
    }

    /** @throws InvalidQuery a tenant-scoped index without a tenant, or a tenant on an index without scoping */
    public static function requireTenantFit(IndexDefinition $index, SearchQuery $q): void
    {
        if ($index->tenant !== null && $q->tenant === null) {
            throw InvalidQuery::missingTenant($index->name);
        }
        if ($index->tenant === null && $q->tenant !== null) {
            throw InvalidQuery::unexpectedTenant($index->name);
        }
    }

    /** The tenant as the index's filter type normalises it (null on an index without scoping). */
    public static function tenant(IndexDefinition $index, SearchQuery $q): bool|int|float|string|null
    {
        return $index->tenant === null ? null : $index->filter($index->tenant)->type->normalize($q->tenant, $index->tenant);
    }

    /** The normalised tenant coerced to what a weights lookup and a store take: int, string or null. */
    public static function scalarTenant(IndexDefinition $index, SearchQuery $q): int|string|null
    {
        $normal = self::tenant($index, $q);

        return is_int($normal) || is_string($normal) || $normal === null ? $normal : (string) $normal;
    }

    /**
     * @param list<string>|null $allowed the index fields the viewer may see (null = every one)
     *
     * @return list<string> the compared fields the viewer may see
     */
    public static function visible(ProfileDefinition $profile, IndexDefinition $index, ?array $allowed): array
    {
        return array_values(array_filter($profile->fields(), static fn(string $f): bool => $allowed === null || $index->field($f) === null || in_array($f, $allowed, true)));
    }

    /**
     * @param list<string>|null $allowed
     *
     * @return list<string> the compared fields (also_against ones included) the viewer may not see
     */
    public static function hiddenCompared(ProfileDefinition $profile, IndexDefinition $index, ?array $allowed): array
    {
        if ($allowed === null) {
            return [];
        }
        $compared = [];
        foreach ($profile->compare as $field => $spec) {
            $compared[] = (string) $field;
            if ($spec->alsoAgainst !== null) {
                $compared[] = $spec->alsoAgainst;
            }
        }

        return array_values(array_filter($compared, static fn(string $f): bool => $index->field($f) !== null && !in_array($f, $allowed, true)));
    }

    public static function hiddenRefusal(ProfileDefinition $profile): AccessDenied
    {
        return new AccessDenied(sprintf('The dedupe output of linkage profile "%s" was computed on fields this actor may not see: only asSystem() (or a viewer who sees every compared field) may read or decide it.', $profile->name));
    }
}
