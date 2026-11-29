<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage;

use Fuzzphony\Core\Exception\AccessDenied;
use Fuzzphony\Core\Exception\ActorRequired;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Exception\RateLimited;
use Fuzzphony\Core\Query\SearchQuery;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Search\SearchGate;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Exception\LinkageNotTrained;
use Fuzzphony\RecordLinkage\Scoring\Thresholds;

/**
 * @experimental Public, but without a BC promise until declared stable. One lookup against a profile, built like a search: asActor() / asSystem() / forTenant() follow the rules of
 * SearchBuilder (the profile's index is what is searched), limit() the candidates returned, thresholds() the verdict cut-offs for
 * this call, includeNonMatches() also returns the candidates below review. Immutable: every call returns a new query.
 */
final class LinkQuery
{
    public const int MAX_LIMIT = 100;

    private SearchQuery $query;
    private int $limit = 10;
    private ?Thresholds $thresholds = null;
    private bool $nonMatches = false;

    /** @internal built by Linker::profile() */
    public function __construct(
        private readonly Linker $linker,
        private readonly ProfileDefinition $profile,
    ) {
        $this->query = new SearchQuery();
    }

    public function asActor(Actor $actor): self
    {
        $next = clone $this;
        $next->query = SearchGate::withActor($this->linker->index($this->profile), $this->query, $actor);

        return $next;
    }

    public function asSystem(): self
    {
        $next = clone $this;
        $next->query = $this->query->asSystem();

        return $next;
    }

    public function forTenant(mixed $tenant): self
    {
        $next = clone $this;
        $next->query = $this->query->forTenant($tenant);

        return $next;
    }

    /** Keeps the lookup out of the search log (a refusal is recorded all the same). */
    public function unlogged(): self
    {
        $next = clone $this;
        $next->query = $this->query->unlogged();

        return $next;
    }

    /** @throws InvalidQuery outside 1 to MAX_LIMIT */
    public function limit(int $limit): self
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidQuery(sprintf('The linkage limit must be between 1 and %d, got %d.', self::MAX_LIMIT, $limit));
        }
        $next = clone $this;
        $next->limit = $limit;

        return $next;
    }

    /** @throws InvalidQuery unless 0 < review <= match < 1 */
    public function thresholds(?float $match = null, ?float $review = null): self
    {
        $base = $this->thresholds ?? $this->profile->thresholds;
        try {
            $thresholds = new Thresholds($match ?? $base->match, $review ?? $base->review);
        } catch (InvalidDefinition $e) {
            throw new InvalidQuery(sprintf('Linkage thresholds: %s.', implode('; ', $e->violations)));
        }
        $next = clone $this;
        $next->thresholds = $thresholds;

        return $next;
    }

    public function includeNonMatches(bool $include = true): self
    {
        $next = clone $this;
        $next->nonMatches = $include;

        return $next;
    }

    /**
     * Looks the probe up. Keys are the profile's compared fields the viewer may see; values are strings (a DateTimeInterface for a
     * date), null or empty = not given. One rate-limit token; one search-log row with the keys, never the values.
     *
     * @param array<mixed, mixed> $probe
     *
     * @throws InvalidQuery      an unknown or hidden key, a value that is not a string, a missing or unexpected tenant
     * @throws LinkageNotTrained the profile has no trained weights (for this tenant)
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function match(array $probe): LinkResult
    {
        return $this->linker->run($this->profile, $this->query, $probe, $this->thresholds ?? $this->profile->thresholds, $this->limit, $this->nonMatches);
    }
}
