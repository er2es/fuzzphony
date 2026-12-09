<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Definition;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Registry\IndexRegistry;

/**
 * @internal (experimental) The link profiles of an application, validated against the index registry when they are added: one
 * InvalidDefinition lists every problem of a profile.
 */
final class ProfileRegistry
{
    /** @var array<string, ProfileDefinition> */
    private array $profiles = [];
    /** @var array<string, string> */
    private array $origins = [];

    /**
     * @param list<string> $localePaths extra/overriding locale pack directories
     * @param list<string> $gazetteerPaths directories with `<locale>.places.csv` (opt-in)
     */
    public function __construct(private readonly IndexRegistry $indexes, private readonly array $localePaths = [], private readonly array $gazetteerPaths = []) {}

    public function register(ProfileDefinition $profile, string $origin): void
    {
        if (isset($this->profiles[$profile->name])) {
            throw new InvalidDefinition('linkage profile ' . $profile->name, [sprintf('the profile is defined twice: by %s and by %s.', $this->origins[$profile->name], $origin)]);
        }
        $problems = ProfileValidator::problems($profile, $this->indexes->has($profile->index) ? $this->indexes->get($profile->index) : null, $this->localePaths, array_keys($this->indexes->all()));
        if ($problems !== []) {
            throw new InvalidDefinition(sprintf('linkage profile %s (%s)', $profile->name, $origin), $problems);
        }
        $this->profiles[$profile->name] = $profile;
        $this->origins[$profile->name] = $origin;
    }

    public function has(string $name): bool
    {
        return isset($this->profiles[$name]);
    }

    public function get(string $name): ProfileDefinition
    {
        return $this->profiles[$name] ?? throw new InvalidDefinition('linkage profile ' . $name, [sprintf('unknown profile "%s"%s; profiles: %s', $name, ProfileDefinition::hint($name, array_keys($this->profiles)), $this->profiles === [] ? '(none)' : implode(', ', array_keys($this->profiles)))]);
    }

    /** @return array<string, ProfileDefinition> */
    public function all(): array
    {
        return $this->profiles;
    }

    /** @return list<string> */
    public function localePaths(): array
    {
        return $this->localePaths;
    }

    /** @return list<string> */
    public function gazetteerPaths(): array
    {
        return $this->gazetteerPaths;
    }
}
