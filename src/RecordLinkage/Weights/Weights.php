<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Weights;

use Fuzzphony\RecordLinkage\Compare\Comparator as Working;
use Fuzzphony\RecordLinkage\Compare\PlaceComparator;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Scoring\Model;

/**
 * @internal (experimental) The active trained weights of a profile (for one tenant of a tenant-scoped index): its version, the model and,
 * for stored weights, the definition hash of each comparator they were trained for (empty = not checked: weights an application holds).
 */
final readonly class Weights
{
    /** @param array<string, string> $hashes field => Weights::hashes() at training time */
    public function __construct(
        public int $version,
        public Model $model,
        public array $hashes = [],
    ) {}

    /**
     * What the weights of a field were trained for: the comparator kind and options, its levels, the profile's locales and, for a place field, the gazetteer's content (labels, names, hierarchy). A change of any
     * of these needs a new training; the locale packs' word lists do not (a new nickname is not a new model).
     *
     * @param array<string, Working> $comparators field => working comparator of the profile
     *
     * @return array<string, string> field => 16 hex characters
     */
    public static function hashes(ProfileDefinition $profile, array $comparators): array
    {
        $hashes = [];
        foreach ($profile->compare as $field => $spec) {
            $hashes[$field] = substr(hash('sha256', json_encode([$spec->type, $spec->scheme, $spec->alsoAgainst, $comparators[$field]->levels(), $profile->locales, $comparators[$field] instanceof PlaceComparator ? $comparators[$field]->gazetteerFingerprint() : null], \JSON_THROW_ON_ERROR)), 0, 16);
        }

        return $hashes;
    }

    /**
     * The storage key of a lookup's tenant: '' on an index without tenant scoping, else its type and value (tenant 7 and "7" differ).
     * A tenant of another scalar type arrives at the lookup as its string.
     */
    public static function tenantKey(int|string|null $tenant): string
    {
        return $tenant === null ? '' : get_debug_type($tenant) . ':' . $tenant;
    }
}
