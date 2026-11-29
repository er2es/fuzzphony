<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Observability\MetricsCollector;
use Fuzzphony\Core\Observability\NullMetricsCollector;
use Fuzzphony\Core\Query\SearchQuery;
use Fuzzphony\Core\Search\SearchGate;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\RecordLinkage\Compare\Comparator;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Definition\ProfileValidator;
use Fuzzphony\RecordLinkage\Exception\LinkageNotTrained;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Lookup\Blocking;
use Fuzzphony\RecordLinkage\Lookup\Lookup;
use Fuzzphony\RecordLinkage\Lookup\Probe;
use Fuzzphony\RecordLinkage\Scoring\Thresholds;
use Fuzzphony\RecordLinkage\Scoring\Verdict;
use Fuzzphony\RecordLinkage\Security\LinkAuthorizer;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\RecordLinkage\Weights\WeightsProvider;

/**
 * @internal (experimental) The entry point of record linkage: `$linker->profile('person')->asActor($actor)->match([...])`.
 *
 * A lookup is gated as a search of the profile's index, by the same gate as Fuzzphony's searches (actor, asSystem(), tenant, guards,
 * search log): if you may not search the index, you may not link against it. A LinkAuthorizer (the bundle's, with authorization
 * enabled) also asks for FUZZPHONY_LINK on the profile, before the guards. Comparators on fields the guards hide from the viewer are not
 * read, compared, scored or explained, and their keys are refused like unknown ones.
 */
final class Linker
{
    /** @var array<string, array{IndexDefinition, Lookup, LocalePack, array<string, Comparator>}> per profile, rebuilt when its index definition changes */
    private array $built = [];
    private readonly SearchGate $gate;
    private readonly PostgresEngine $engine;

    public function __construct(
        private readonly Fuzzphony $fuzzphony,
        private readonly ProfileRegistry $profiles,
        private readonly WeightsProvider $weights = new InMemoryWeights(),
        private readonly MetricsCollector $metrics = new NullMetricsCollector(),
        private readonly ?LinkAuthorizer $authorizer = null,
    ) {
        $engine = $fuzzphony->engine();
        if (!$engine instanceof PostgresEngine) {
            throw new InvalidConfiguration(sprintf('Record linkage needs the PostgreSQL engine, got %s.', $engine::class));
        }
        $this->engine = $engine;
        // the gate Fuzzphony's searches pass through (null: Fuzzphony was built without one, a plain gate then behaves the same)
        $gate = self::gateOf($fuzzphony, 'gate');
        $this->gate = $gate ?? new SearchGate($metrics);
    }

    /**
     * Plain PHP: a Linker over a Fuzzphony built with Fuzzphony::postgres().
     *
     * @param array<array-key, ProfileDefinition|object|array<array-key, mixed>> $profiles a ProfileDefinition, an instance of a class with
     *                                                                                    #[AsLinkProfile], or name => the YAML keys as an array
     * @param list<string> $localePaths extra/overriding locale pack directories
     */
    public static function postgres(Fuzzphony $fuzzphony, array $profiles, ?WeightsProvider $weights = null, array $localePaths = [], ?MetricsCollector $metrics = null, ?LinkAuthorizer $authorizer = null): self
    {
        $registry = new ProfileRegistry($fuzzphony->registry(), $localePaths);
        foreach ($profiles as $name => $profile) {
            match (true) {
                $profile instanceof ProfileDefinition => $registry->register($profile, 'Linker::postgres()'),
                is_array($profile) => $registry->register(ProfileLoader::fromArray((string) $name, $profile), 'Linker::postgres()'),
                default => $registry->register(ProfileLoader::fromInstance($profile), 'class ' . $profile::class),
            };
        }

        return new self($fuzzphony, $registry, $weights ?? new InMemoryWeights(), $metrics ?? new NullMetricsCollector(), $authorizer);
    }

    public function profile(string $name): LinkQuery
    {
        return new LinkQuery($this, $this->profiles->get($name));
    }

    /** @return array<string, ProfileDefinition> */
    public function profiles(): array
    {
        return $this->profiles->all();
    }

    /** Forgets the comparators and statements built per profile (they are rebuilt on the next lookup). */
    public function resetCaches(): void
    {
        $this->built = [];
    }

    /** the gate of Fuzzphony's private property (the one its searches pass through); a renamed property fails here, not silently as a lookup without guards, rate limit and log */
    private static function gateOf(Fuzzphony $fuzzphony, string $property): ?SearchGate
    {
        if (!property_exists($fuzzphony, $property)) {
            throw new \LogicException(sprintf('%s has no "%s" property any more: the Linker cannot read its search gate, a lookup would run without guards, rate limit and search log.', $fuzzphony::class, $property));
        }

        $gate = (new \ReflectionProperty($fuzzphony, $property))->getValue($fuzzphony);
        \assert($gate === null || $gate instanceof SearchGate);

        return $gate;
    }

    /** @internal the current definition of the profile's index */
    public function index(ProfileDefinition $profile): IndexDefinition
    {
        return $this->fuzzphony->definition($profile->index);
    }

    /**
     * @internal LinkQuery::match()
     *
     * @param array<mixed, mixed> $input
     */
    public function run(ProfileDefinition $profile, SearchQuery $query, array $input, Thresholds $thresholds, int $limit, bool $nonMatches): LinkResult
    {
        $index = $this->index($profile);
        [, $lookup, $pack] = $this->built($profile, $index);
        // the keys, never the values (an unknown key is not listed: the lookup refuses it)
        $typed = sprintf('link:%s %s', $profile->name, implode(',', array_values(array_filter($profile->fields(), static fn(string $f): bool => array_key_exists($f, $input)))));
        $tenant = null;
        $check = function (SearchQuery $q) use ($profile, $index, &$tenant): void {
            if (!$q->system && $q->actor !== null) {
                $this->authorizer?->check($profile, $q->actor);
            }
            if ($index->tenant !== null && $q->tenant === null) {
                throw InvalidQuery::missingTenant($index->name);
            }
            if ($index->tenant === null && $q->tenant !== null) {
                throw InvalidQuery::unexpectedTenant($index->name);
            }
            $tenant = $index->tenant === null ? null : $index->filter($index->tenant)->type->normalize($q->tenant, $index->tenant);
        };
        $run = function (SearchQuery $q) use ($profile, $index, $lookup, $pack, $input, $thresholds, $limit, $nonMatches, &$tenant): LinkResult {
            $started = hrtime(true);
            // after the guards: a refused actor gets AccessDenied, never "not trained"
            $weights = $this->weights($profile, $index, is_int($tenant) || is_string($tenant) || $tenant === null ? $tenant : (string) $tenant);
            $allowed = $q->allowedFields;
            $visible = array_values(array_filter($profile->fields(), static fn(string $f): bool => $allowed === null || $index->field($f) === null || in_array($f, $allowed, true)));
            // the alsoAgainst fields the viewer may see (a birth name) are probe keys too, compared by their name comparator only
            $also = array_values(array_unique(array_filter(array_map(static fn(Definition\Comparator $c): ?string => $c->alsoAgainst, $profile->compare), static fn(?string $f): bool => $f !== null && ($allowed === null || in_array($f, $allowed, true)))));
            $probe = Probe::of($profile, $visible, $pack, $input, $also);
            $result = $lookup->run($probe, $visible, $allowed, $tenant, $weights, $thresholds, $limit, $nonMatches, (float) $started);
            $outcome = match (true) {
                array_any($result->candidates, static fn(Candidate $c): bool => $c->verdict === Verdict::Match) => 'match',
                $result->matched > 0 => 'review',
                default => 'none',
            };
            $this->metrics->increment('fuzzphony.linkage.lookup', ['profile' => $profile->name, 'outcome' => $outcome]);
            $this->metrics->observe('fuzzphony.linkage.lookup.duration_ms', $result->tookMs, ['profile' => $profile->name]);

            return $result;
        };

        return $this->gate->linked($index, $query, $typed, $check, $run, static fn(LinkResult $r): array => [$r->matched, $r->tookMs]);
    }

    private function weights(ProfileDefinition $profile, IndexDefinition $index, int|string|null $tenant): Weights
    {
        $weights = $this->weights->active($profile->name, $tenant) ?? throw LinkageNotTrained::forProfile($profile->name, $index->tenant !== null);
        $comparators = $this->built($profile, $index)[3];
        $problems = ProfileValidator::modelProblems($comparators, $weights->model);
        if ($problems === [] && $weights->hashes !== []) {
            $problems = ProfileValidator::hashProblems(Weights::hashes($profile, $comparators), $weights->hashes);
        }
        if ($problems !== []) {
            throw LinkageNotTrained::stale($profile->name, $problems);
        }

        return $weights;
    }

    /** @return array{IndexDefinition, Lookup, LocalePack, array<string, Comparator>} */
    private function built(ProfileDefinition $profile, IndexDefinition $index): array
    {
        $built = $this->built[$profile->name] ?? null;
        if ($built === null || $built[0] !== $index) {
            $pack = PackLoader::load($profile->locales, $this->profiles->localePaths());
            $blocking = new Blocking($index, $this->engine->names(), $profile, $pack);
            $comparators = ComparatorFactory::build($profile, $pack);
            $built = $this->built[$profile->name] = [$index, new Lookup($this->engine, $index, $profile, $blocking, $comparators), $pack, $comparators];
        }

        return $built;
    }
}
