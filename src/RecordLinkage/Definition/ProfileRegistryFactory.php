<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Definition;

use Fuzzphony\Core\Registry\IndexRegistry;

/** @internal (experimental) Builds the ProfileRegistry of the bundle: profile classes first, then YAML profiles (a name in both is an error). */
final class ProfileRegistryFactory
{
    /**
     * @param array<string, array<array-key, mixed>> $yaml name => profile config
     * @param list<string> $localePaths
     * @param iterable<object> $classes the services with #[AsLinkProfile]
     * @param list<string> $gazetteerPaths
     */
    public static function create(IndexRegistry $indexes, array $yaml = [], array $localePaths = [], iterable $classes = [], array $gazetteerPaths = []): ProfileRegistry
    {
        $registry = new ProfileRegistry($indexes, $localePaths, $gazetteerPaths);
        foreach ($classes as $instance) {
            $registry->register(ProfileLoader::fromInstance($instance), 'class ' . $instance::class);
        }
        foreach ($yaml as $name => $config) {
            $registry->register(ProfileLoader::fromArray((string) $name, $config), 'YAML');
        }

        return $registry;
    }
}
