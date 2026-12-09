<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Lookup;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Engine\Postgres\Schema\IndexRequirements;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Sql\FilterCompiler;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;

/**
 * @internal (experimental) The per-field trigram GIN of the profiles that opt in (`trigram_index: true`): one per text pass field, over
 * its `z_` column joined with its alsoAgainst field's (`z_name || ' ' || z_birth_name`). The text pass looks its tokens up in that
 * expression instead of `fz` (Blocking): `fz` holds every fuzzy field, so a frequent name is found in rows where it is only a mother's
 * name or a place too, and each of them is rechecked. The recheck reads the same text (word_similarity() of a token to the field joined
 * with its alsoAgainst field), so the candidates are the same with and without the index: only the work differs.
 *
 * Only for an index that such a profile links against; every other index and every install without one keeps its schema byte for byte.
 */
final class LinkageIndexes implements IndexRequirements
{
    /** @var list<ProfileDefinition>|null */
    private ?array $profiles = null;

    /** @param \Closure(): (ProfileRegistry|iterable<ProfileDefinition>) $source called once, when the first index is asked for (the registry needs the index registry) */
    public function __construct(private readonly \Closure $source) {}

    #[\Override]
    public function indexes(IndexDefinition $index, Names $names): array
    {
        $indexes = [];
        foreach ($this->profiles() as $profile) {
            if ($profile->index === $index->name && $profile->dedupe?->incremental !== null) {
                // the pull of incremental linkage: the changes of a tenant in time order (survives the shadow rebuild like the other ones)
                $definition = sprintf('USING btree (%sindexed_at, id)', $index->tenant === null ? '' : FilterCompiler::column($index->tenant) . ', ');
                $indexes['link_fz_' . hash('crc32b', $definition)] = $definition;
            }
            if ($profile->index !== $index->name || !$profile->trigramIndex) {
                continue;
            }
            foreach ($profile->textBlockKeys() as $field) {
                $expression = self::expression($index, $names, $profile, $field, '');
                if ($expression !== null) {
                    $definition = sprintf('USING gin ((%s) %s.gin_trgm_ops)', $expression, $names->extension());
                    $indexes['link_fz_' . hash('crc32b', $definition)] = $definition;
                }
            }
        }
        ksort($indexes);

        return $indexes;
    }

    /**
     * The text a text pass of an opted-in profile looks up: the field's `z_` column joined with its alsoAgainst field's (both NOT NULL,
     * so `||` is immutable and indexable, and pg_trgm reads the same trigrams as the recheck's concat_ws()). Null when the profile did not
     * opt in or the field is not a fuzzy field of the index.
     */
    public static function expression(IndexDefinition $index, Names $names, ProfileDefinition $profile, string $field, string $alias): ?string
    {
        if (!$profile->trigramIndex || !isset($profile->compare[$field]) || $index->field($field)?->fuzzy !== true) {
            return null;
        }
        $columns = [$names->fieldFuzzy($index, $field, $alias)];
        $also = $profile->compare[$field]->alsoAgainst;
        if ($also !== null && $index->field($also)?->fuzzy === true) {
            $columns[] = $names->fieldFuzzy($index, $also, $alias);
        }

        return implode(" || ' ' || ", $columns);
    }

    /** @return list<ProfileDefinition> */
    private function profiles(): array
    {
        if ($this->profiles === null) {
            $profiles = ($this->source)();
            $this->profiles = array_values($profiles instanceof ProfileRegistry ? $profiles->all() : [...$profiles]);
        }

        return $this->profiles;
    }
}
