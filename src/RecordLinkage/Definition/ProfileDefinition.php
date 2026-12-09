<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Definition;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Support\Closest;
use Fuzzphony\RecordLinkage\Scoring\MatchThresholds;

/**
 * @experimental Public, but without a BC promise until declared stable. A link profile, validated for structure only: which index it links against and how its fields are compared.
 * What needs the index or the locale packs is checked by ProfileValidator when the registry is built.
 */
final readonly class ProfileDefinition
{
    public const int DEFAULT_CANDIDATES = 200;

    /** Whether the profile's text passes have trigram GINs of their own (see the constructor). */
    public bool $trigramIndex;

    /**
     * @param array<string, Comparator> $compare field => comparator (the field is a field or filter of the index)
     * @param list<string> $locales first = default parse order
     * @param list<Block> $blocks
     * @param bool|null $trigramIndex a trigram GIN of its own over each text pass field (with its alsoAgainst field), built by `schema --apply`
     *                                (LinkageIndexes); null = on when the profile has a text pass (docs/benchmarks.md, Linkage), false = off
     * @param array<string, Rule> $rules name => a scoring rule applied after the Fellegi-Sunter sum (bonus / penalty, hard evidence, veto)
     *
     * @internal built by LinkProfile::build() and the profile loaders
     */
    public function __construct(
        public string $name,
        public string $index,
        public array $compare,
        public array $locales,
        /** @internal the blocking passes (Block is not public API) */
        public array $blocks,
        public MatchThresholds $thresholds = new MatchThresholds(),
        public int $candidates = self::DEFAULT_CANDIDATES,
        /** @internal the dedupe options (Dedupe is not public API) */
        public ?Dedupe $dedupe = null,
        public ?string $granted = null,
        ?bool $trigramIndex = null,
        public array $rules = [],
    ) {
        $this->trigramIndex = $trigramIndex ?? self::textKeys($compare, $blocks) !== [];
        $problems = [];
        if (preg_match('/^[a-z][a-z0-9_]{0,40}$/', $name) !== 1) {
            $problems[] = sprintf('the profile name "%s" must match [a-z][a-z0-9_]* (max 41 chars)', $name);
        }
        if ($index === '') {
            $problems[] = 'the profile needs an index';
        }
        if ($compare === []) {
            $problems[] = 'compare at least one field';
        }
        if ($locales === []) {
            $problems[] = 'at least one locale is required';
        }
        if ($blocks === []) {
            $problems[] = 'at least one block() pass is required: the candidates come from the blocking';
        }
        if ($candidates < 1) {
            $problems[] = 'candidates must be at least 1';
        }
        $names = array_map(strval(...), array_keys($compare));
        foreach ($blocks as $block) {
            foreach (array_filter([$block->key, $block->with], static fn(?string $k): bool => $k !== null) as $key) {
                if (!isset($compare[$key])) {
                    $problems[] = sprintf('block "%s" is not a compared field%s; compared: %s', $key, self::hint($key, $names), implode(', ', $names));
                }
            }
            if ($block->with === $block->key) {
                $problems[] = sprintf('block "%s" cannot be combined with itself', $block->key);
            }
            if ($block->with !== null && isset($compare[$block->with]) && !in_array($compare[$block->with]->type, Comparator::TEXT_TYPES, true)) {
                $problems[] = sprintf('block "%s": with "%s" must be a text comparator (%s), its similarity rechecks the pass', $block->key, $block->with, implode(', ', Comparator::TEXT_TYPES));
            }
            if ($block->swapped && isset($compare[$block->key]) && $compare[$block->key]->type !== Comparator::DATE) {
                $problems[] = sprintf('block "%s": swapped is for date comparators', $block->key);
            }
        }
        // a field is evidence once: a field read by two comparators (as an alsoAgainst field and as a comparator of its own) counts an
        // agreement twice, and an unmarried person's birth name (a copy of the name) turns every namesake into a match
        $readers = [];
        foreach ($compare as $field => $spec) {
            if ($spec->alsoAgainst !== null) {
                $readers[$spec->alsoAgainst][] = (string) $field;
            }
        }
        foreach ($readers as $also => $by) {
            if (isset($compare[$also])) {
                $problems[] = sprintf('compare.%s: "%s" is also the also_against field of %s: a field is evidence once; drop the comparator "%s" (the name comparator already reads it)', $also, $also, implode(', ', array_map(static fn(string $f): string => '"' . $f . '"', $by)), $also);
            }
            if (in_array($also, $by, true)) {
                $problems[] = sprintf('compare.%s: also_against names the field itself', $also);
            }
            if (count($by) > 1) {
                $problems[] = sprintf('"%s" is the also_against field of %s: a field is evidence once', $also, implode(' and ', array_map(static fn(string $f): string => '"' . $f . '"', $by)));
            }
        }
        foreach ($rules as $rule => $definition) {
            if (preg_match('/^[a-z][a-z0-9_]{0,40}$/', (string) $rule) !== 1) {
                $problems[] = sprintf('rules: the rule name "%s" must match [a-z][a-z0-9_]* (max 41 chars)', $rule);
            }
            array_push($problems, ...array_map(static fn(string $p): string => sprintf('rules.%s.%s', $rule, $p), $definition->clauseProblems($compare)));
        }
        if ($trigramIndex === true && self::textKeys($compare, $blocks) === []) {
            $problems[] = 'trigram_index: the profile has no text block (a name pass) for the index to serve';
        }
        if ($problems !== []) {
            throw new InvalidDefinition('linkage profile ' . $name, $problems);
        }
    }

    /** @param iterable<string> $candidates */
    public static function hint(string $needle, iterable $candidates): string
    {
        $closest = Closest::of($needle, $candidates);

        return $closest !== null ? sprintf(' (did you mean "%s"?)', $closest) : '';
    }

    /** @return list<string> the keys of the text passes (a block on a text comparator), each once, in block order */
    public function textBlockKeys(): array
    {
        return self::textKeys($this->compare, $this->blocks);
    }

    /**
     * @param array<string, Comparator> $compare
     * @param list<Block> $blocks
     *
     * @return list<string>
     */
    private static function textKeys(array $compare, array $blocks): array
    {
        $keys = [];
        foreach ($blocks as $block) {
            if (isset($compare[$block->key]) && in_array($compare[$block->key]->type, Comparator::TEXT_TYPES, true)) {
                $keys[$block->key] = $block->key;
            }
        }

        return array_values($keys);
    }

    /** @return list<string> the compared field names */
    public function fields(): array
    {
        return array_map(strval(...), array_keys($this->compare));
    }
}
