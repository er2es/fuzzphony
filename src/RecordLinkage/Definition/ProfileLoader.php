<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Definition;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Attribute\AsLinkProfile;
use Fuzzphony\RecordLinkage\Scoring\MatchThresholds;

/** @internal (experimental) Builds a ProfileDefinition from a YAML/array entry or from a class with #[AsLinkProfile]; all problems of one profile in one InvalidDefinition. */
final class ProfileLoader
{
    private const array KEYS = ['index', 'locales', 'compare', 'block', 'thresholds', 'candidates', 'granted', 'dedupe', 'trigram_index', 'rules'];

    /** @param array<array-key, mixed> $config */
    public static function fromArray(string $name, array $config): ProfileDefinition
    {
        $where = 'linkage profile ' . $name;
        $problems = [];
        foreach (array_keys($config) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                $problems[] = sprintf('unknown key "%s"%s; known: %s', $key, ProfileDefinition::hint((string) $key, self::KEYS), implode(', ', self::KEYS));
            }
        }
        $index = $config['index'] ?? null;
        if (!is_string($index) || $index === '') {
            $problems[] = 'index: the name of the index this profile links against is required';
        }
        $locales = [];
        foreach (self::list($config['locales'] ?? [], 'locales', $problems) as $locale) {
            if (is_string($locale) && $locale !== '') {
                $locales[] = $locale;
            } else {
                $problems[] = 'locales: every entry must be a locale code like "hu"';
            }
        }
        $compare = [];
        foreach (self::map($config['compare'] ?? [], 'compare', $problems) as $field => $entry) {
            $comparator = is_array($entry) || is_string($entry) ? Comparator::fromConfig($entry, 'compare.' . $field, $problems) : null;
            if ($comparator !== null) {
                $compare[(string) $field] = $comparator;
            } elseif (!is_array($entry) && !is_string($entry)) {
                $problems[] = sprintf('compare.%s: must be a comparator name or a map with "comparator"', $field);
            }
        }
        $blocks = [];
        foreach (self::list($config['block'] ?? [], 'block', $problems) as $i => $entry) {
            $block = self::block($entry, 'block.' . $i, $problems);
            if ($block !== null) {
                $blocks[] = $block;
            }
        }
        $thresholds = self::guard(static function () use ($config, &$problems): MatchThresholds {
            $t = self::map($config['thresholds'] ?? [], 'thresholds', $problems);
            $match = $t['match'] ?? MatchThresholds::DEFAULT_MATCH;
            $review = $t['review'] ?? 0.50;
            if (!(is_int($match) || is_float($match)) || !(is_int($review) || is_float($review))) {
                throw new InvalidDefinition('', ['thresholds: match and review must be numbers']);
            }

            return new MatchThresholds((float) $match, (float) $review);
        }, $problems);
        $candidates = $config['candidates'] ?? ProfileDefinition::DEFAULT_CANDIDATES;
        if (!is_int($candidates)) {
            $problems[] = 'candidates: must be an integer';
            $candidates = ProfileDefinition::DEFAULT_CANDIDATES;
        }
        $granted = $config['granted'] ?? null;
        if ($granted !== null && (!is_string($granted) || $granted === '')) {
            $problems[] = 'granted: must be a Symfony authorization attribute (a non-empty string) or empty';
            $granted = null;
        }
        $trigram = $config['trigram_index'] ?? null;
        if ($trigram !== null && !is_bool($trigram)) {
            $problems[] = 'trigram_index: must be true or false';
            $trigram = null;
        }
        $dedupe = self::guard(static fn(): ?Dedupe => self::dedupe($config['dedupe'] ?? null), $problems);
        $rules = [];
        $ruleConfig = $config['rules'] ?? [];
        if (!is_array($ruleConfig) || ($ruleConfig !== [] && array_is_list($ruleConfig))) {
            $problems[] = 'rules: must be a map of rule name => rule';
        } else {
            foreach ($ruleConfig as $rule => $entry) {
                $built = Rule::fromConfig($entry, 'rules.' . $rule, $problems);
                if ($built !== null) {
                    $rules[(string) $rule] = $built;
                }
            }
        }

        if ($problems !== [] || !is_string($index)) {
            throw new InvalidDefinition($where, $problems);
        }

        return new ProfileDefinition($name, $index, $compare, $locales, $blocks, $thresholds ?? new MatchThresholds(), $candidates, $dedupe, $granted, $trigram, $rules);
    }

    /** @param object $instance a class with #[AsLinkProfile] and a build(LinkProfile $profile): void method */
    public static function fromInstance(object $instance): ProfileDefinition
    {
        $class = $instance::class;
        $attributes = (new \ReflectionClass($class))->getAttributes(AsLinkProfile::class);
        if ($attributes === []) {
            throw new InvalidDefinition($class, [sprintf('"%s" has no #[AsLinkProfile] attribute.', $class)]);
        }
        $attribute = $attributes[0]->newInstance();
        if (!method_exists($instance, 'build')) {
            throw new InvalidDefinition('linkage profile ' . $attribute->name, [sprintf('"%s" has no build(LinkProfile $profile): void method.', $class)]);
        }
        $profile = new LinkProfile($attribute->name, $attribute->index);
        $instance->build($profile);

        return $profile->build();
    }

    /**
     * @param list<string> $problems
     *
     * @return array<array-key, mixed>
     */
    private static function map(mixed $value, string $key, array &$problems): array
    {
        if (!is_array($value)) {
            $problems[] = sprintf('%s: must be a map', $key);

            return [];
        }

        return $value;
    }

    /**
     * @param list<string> $problems
     *
     * @return array<array-key, mixed>
     */
    private static function list(mixed $value, string $key, array &$problems): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $problems[] = sprintf('%s: must be a list', $key);

            return [];
        }

        return $value;
    }

    /** @param list<string> $problems */
    private static function block(mixed $entry, string $where, array &$problems): ?Block
    {
        if (is_string($entry) && $entry !== '') {
            return new Block($entry);
        }
        $allowed = ['key', 'swapped', 'with'];
        if (!is_array($entry) || !is_string($entry['key'] ?? null)) {
            $problems[] = sprintf('%s: a compared field name, or a map with "key" (and optionally "swapped", "with")', $where);

            return null;
        }
        $before = count($problems);
        foreach (array_keys($entry) as $key) {
            if (!in_array($key, $allowed, true)) {
                $problems[] = sprintf('%s: unknown option "%s"%s; allowed: %s', $where, $key, ProfileDefinition::hint((string) $key, $allowed), implode(', ', $allowed));
            }
        }
        $swapped = $entry['swapped'] ?? false;
        $with = $entry['with'] ?? null;
        if (!is_bool($swapped)) {
            $problems[] = sprintf('%s: swapped must be true or false', $where);
        }
        if ($with !== null && !is_string($with)) {
            $problems[] = sprintf('%s: with must be a compared field name', $where);
        }

        return count($problems) > $before ? null : new Block($entry['key'], $swapped === true, is_string($with) ? $with : null);
    }

    private static function dedupe(mixed $value): ?Dedupe
    {
        if ($value === null || $value === false) {
            return null;
        }
        $value = $value === true ? [] : $value;
        if (!is_array($value)) {
            throw new InvalidDefinition('', ['dedupe: must be false, true or a map with max_cluster_size, veto, block_cap, on_change, notes, audit_chain, workers, worker_timeout, incremental and golden']);
        }
        foreach (array_keys($value) as $key) {
            if (!in_array($key, Dedupe::KEYS, true)) {
                throw new InvalidDefinition('', [sprintf('dedupe: unknown key "%s"%s; known: %s', $key, ProfileDefinition::hint((string) $key, Dedupe::KEYS), implode(', ', Dedupe::KEYS))]);
            }
        }
        $size = $value['max_cluster_size'] ?? 50;
        $veto = $value['veto'] ?? Dedupe::VETO;
        $cap = $value['block_cap'] ?? 500;
        $incrementalOn = ($value['incremental'] ?? false) !== false;
        $onChange = $value['on_change'] ?? ($incrementalOn ? Dedupe::SUSPEND : Dedupe::KEEP); // a rewritten row's decision is stale: incremental linkage suspends it unless told otherwise
        $notes = $value['notes'] ?? true;
        $chain = $value['audit_chain'] ?? true;
        $workers = $value['workers'] ?? 1;
        $timeout = $value['worker_timeout'] ?? Dedupe::WORKER_TIMEOUT;
        $incremental = $value['incremental'] ?? false;
        if (!is_bool($incremental) && !is_array($incremental)) {
            throw new InvalidDefinition('', ['dedupe: incremental must be true, false or a map with interval, slice, batch, overlap, delete_every and max_backlog']);
        }
        $golden = $value['golden'] ?? false;
        if (!is_bool($golden) && !is_array($golden)) {
            throw new InvalidDefinition('', ['dedupe: golden must be true, false or a map with fields']);
        }
        if (!is_int($size) || !(is_int($veto) || is_float($veto)) || !is_int($cap) || !is_string($onChange) || !is_bool($notes) || !is_bool($chain) || !is_int($workers) || !is_int($timeout)) {
            throw new InvalidDefinition('', ['dedupe: max_cluster_size and block_cap must be integers, veto a number, on_change keep or suspend, notes and audit_chain booleans, workers and worker_timeout integers']);
        }

        return new Dedupe($size, (float) $veto, $cap, $onChange, $notes, $chain, $workers, Incremental::parse($incremental), Golden::parse($golden), $timeout);
    }

    /**
     * Runs a constructor that throws InvalidDefinition and turns its violations into entries of $problems.
     *
     * @template T
     *
     * @param \Closure(): T $make
     * @param list<string> $problems
     *
     * @return T|null
     */
    private static function guard(\Closure $make, array &$problems): mixed
    {
        try {
            return $make();
        } catch (InvalidDefinition $e) {
            array_push($problems, ...$e->violations);

            return null;
        }
    }
}
