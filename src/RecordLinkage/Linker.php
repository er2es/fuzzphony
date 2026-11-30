<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\AccessDenied;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Observability\MetricsCollector;
use Fuzzphony\Core\Observability\NullMetricsCollector;
use Fuzzphony\Core\Query\SearchQuery;
use Fuzzphony\Core\Search\SearchGate;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\RecordLinkage\Compare\Comparator;
use Fuzzphony\RecordLinkage\Dedupe\RowFingerprints;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Definition\ProfileValidator;
use Fuzzphony\RecordLinkage\Evaluate\EvaluationReport;
use Fuzzphony\RecordLinkage\Evaluate\PairScorer;
use Fuzzphony\RecordLinkage\Exception\LinkageNotTrained;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Lookup\Blocking;
use Fuzzphony\RecordLinkage\Lookup\Lookup;
use Fuzzphony\RecordLinkage\Lookup\Probe;
use Fuzzphony\RecordLinkage\Privacy\ErasureReport;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use Fuzzphony\RecordLinkage\Privacy\SubjectReport;
use Fuzzphony\RecordLinkage\Review\ClusterInfo;
use Fuzzphony\RecordLinkage\Review\DecisionOutcome;
use Fuzzphony\RecordLinkage\Review\DecisionStore;
use Fuzzphony\RecordLinkage\Review\ReviewPage;
use Fuzzphony\RecordLinkage\Scoring\Thresholds;
use Fuzzphony\RecordLinkage\Scoring\Verdict;
use Fuzzphony\RecordLinkage\Security\LinkAuthorizer;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\RecordLinkage\Weights\WeightsProvider;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;

/**
 * @experimental Public, but without a BC promise until declared stable. The entry point of record linkage: `$linker->profile('person')->asActor($actor)->match([...])`.
 *
 * A lookup is gated as a search of the profile's index, by the same gate as Fuzzphony's searches (actor, asSystem(), tenant, guards,
 * search log): if you may not search the index, you may not link against it. A LinkAuthorizer (the bundle's, with authorization
 * enabled) also asks for FUZZPHONY_LINK on the profile, before the guards. Comparators on fields the guards hide from the viewer are not
 * read, compared, scored or explained, and their keys are refused like unknown ones.
 *
 * The dedupe output (clusterOf(), the review queue, decisions) passes the same gate, as `cluster:`, `review:` and `decide:` of the
 * profile in the search log (keys never), with FUZZPHONY_LINK, FUZZPHONY_LINK_REVIEW and FUZZPHONY_LINK_DECIDE; erasure and subject access
 * (forget(), subjectReport()) as `forget:` and `subject:` with FUZZPHONY_LINK_ERASE and an identified actor. It was computed as system
 * over every compared field, so a viewer from whom any compared field is hidden is refused all three (hidden-field independence: what such
 * a viewer gets cannot depend on a hidden field); explanations are built from the visible fields only all the same. Reads use the
 * application's connection, decisions the writer's (the worker or admin role: the search role only reads __clusters and __review).
 */
final class Linker
{
    /** @var array<string, array{IndexDefinition, Lookup, LocalePack, array<string, Comparator>}> per profile, rebuilt when its index definition changes */
    private array $built = [];
    private readonly SearchGate $gate;
    private readonly PostgresEngine $engine;

    /** @internal built by Linker::postgres() or the bundle */
    public function __construct(
        private readonly Fuzzphony $fuzzphony,
        private readonly ProfileRegistry $profiles,
        private readonly WeightsProvider $weights = new InMemoryWeights(),
        private readonly MetricsCollector $metrics = new NullMetricsCollector(),
        private readonly ?LinkAuthorizer $authorizer = null,
        private readonly ?Connection $connection = null,
        private readonly ?Connection $writer = null,
        private readonly Pepper $pepper = new Pepper(),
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
     * @param Connection|null $connection the connection of the dedupe reads and decisions (clusterOf(), reviewQueue(), decide())
     * @param string          $pepper     an application secret kept outside the database, mixed into the erasure digests (forget());
     *                                    never change it once keys are erased (the doctor warns without one)
     */
    public static function postgres(Fuzzphony $fuzzphony, array $profiles, ?WeightsProvider $weights = null, array $localePaths = [], ?MetricsCollector $metrics = null, ?LinkAuthorizer $authorizer = null, ?Connection $connection = null, string $pepper = ''): self
    {
        $registry = new ProfileRegistry($fuzzphony->registry(), $localePaths);
        foreach ($profiles as $name => $profile) {
            match (true) {
                $profile instanceof ProfileDefinition => $registry->register($profile, 'Linker::postgres()'),
                is_array($profile) => $registry->register(ProfileLoader::fromArray((string) $name, $profile), 'Linker::postgres()'),
                default => $registry->register(ProfileLoader::fromInstance($profile), 'class ' . $profile::class),
            };
        }

        return new self($fuzzphony, $registry, $weights ?? new InMemoryWeights(), $metrics ?? new NullMetricsCollector(), $authorizer, $connection, null, new Pepper($pepper));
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

    /**
     * The blocking statement a probe runs, with its own time (a warm second run) and the planner's lines: a support / demo tool. It is not
     * gated (no actor, guards or log): call it only for a viewer who may see the probe and the SQL. The statement is not a BC promise.
     *
     * @param array<string, string> $probe field => text, as match() takes it
     *
     * @return LinkExplanation|null null when no pass can run for the probe
     */
    public function explain(string $profile, array $probe, bool $analyze = false): ?LinkExplanation
    {
        $definition = $this->profiles->get($profile);
        $index = $this->index($definition);
        if ($index->tenant !== null) {
            throw new InvalidConfiguration(sprintf('explain() has no tenant: the index "%s" of profile "%s" is tenant-scoped, and the statement would read every tenant.', $index->name, $profile));
        }
        [$index, , $pack] = $this->built($definition, $index);
        $statement = (new Blocking($index, $this->engine->names(), $definition, $pack))
            ->statement(Probe::of($definition, $definition->fields(), $pack, $probe), $definition->fields(), null, null, $definition->candidates);
        if ($statement === null) {
            return null;
        }
        $started = hrtime(true);
        $this->engine->linkageRows($statement['sql'], $statement['params'], Blocking::TEXT_SIMILARITY);
        $ms = (hrtime(true) - $started) / 1e6;
        $lines = [];
        try {
            $this->engine->connection()->transactional(static function (Connection $c) use ($statement, $analyze, &$lines): void {
                $c->execute(sprintf("SELECT set_config('pg_trgm.word_similarity_threshold', '%s', true)", Blocking::TEXT_SIMILARITY));
                foreach ($c->fetchAll(($analyze ? 'EXPLAIN (ANALYZE, BUFFERS) ' : 'EXPLAIN (COSTS) ') . $statement['sql'], $statement['params']) as $row) {
                    $lines[] = Coerce::str(reset($row));
                }
            });
        } catch (\Throwable $e) {
            $lines = ['The plan could not be read (' . $e::class . ').'];
        }

        return new LinkExplanation($statement['sql'], $statement['params'], $statement['passes'], $ms, $lines);
    }

    /**
     * The active trained weights of the profile (of a tenant on a tenant-scoped index), or null when it has none (or the weights table
     * does not exist yet). Ungated, operator/demo use only (like explain()): it takes any tenant and checks no actor. A database error
     * (a missing grant, a broken table) is thrown, not hidden.
     */
    public function activeWeights(string $profile, int|string|null $tenant = null): ?LinkWeights
    {
        $this->profiles->get($profile);
        $store = new WeightsStore($this->engine->connection(), $this->engine->names());
        if (!$store->exists()) {
            return null;
        }
        $versions = $store->versions($profile, Weights::tenantKey($tenant));
        foreach ($versions as $v) {
            if (!$v['active']) {
                continue;
            }
            $model = $v['weights']->model;
            $levels = [];
            foreach ($model->params as $field => $perLevel) {
                foreach ($perLevel as $level => [$m, $u]) {
                    $levels[$field][$level] = ['m' => $m, 'u' => $u, 'weight' => log($m / $u, 2)];
                }
            }
            $fallbacks = [];
            foreach (is_array($v['stats']['fallbacks'] ?? null) ? $v['stats']['fallbacks'] : [] as $field => $why) {
                $fallbacks[(string) $field] = Coerce::str($why);
            }

            return new LinkWeights($v['version'], $v['trained_at'], $v['rows_at_train'], $model->lambda, $model->priorWeight(), Coerce::int($v['stats']['lambda_iterations'] ?? 0), ($v['stats']['converged'] ?? false) === true, $fallbacks, $levels);
        }

        return null;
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

    /**
     * @internal LinkQuery::clusterOf(), reviewQueue(), decide(), undo(), forget(), subjectReport(): one gated call on the
     * profile's dedupe output
     *
     * @template T of ClusterInfo|ReviewPage|DecisionOutcome|ErasureReport|SubjectReport|bool|null
     *
     * @param 'cluster'|'review'|'decide'|'forget'|'subject'    $action
     * @param \Closure(DecisionStore, list<string>, string): T  $work   the store, the visible compared fields, the actor's audit id
     *
     * @return T
     */
    public function dedupe(ProfileDefinition $profile, SearchQuery $query, string $action, string $label, \Closure $work): mixed
    {
        $dedupe = $profile->dedupe ?? throw new InvalidQuery(sprintf('Linkage profile "%s" has no dedupe: add `dedupe: true` (or a map) to the profile.', $profile->name));
        $connection = $this->connection ?? throw new InvalidConfiguration('This Linker has no database connection for the dedupe output: pass one (Linker::postgres(connection: ...)); the bundle wires it.');
        $writer = $this->writer ?? $connection;
        $index = $this->index($profile);
        [, , $pack, $comparators] = $this->built($profile, $index);
        $attribute = match ($action) {
            'cluster' => LinkAuthorizer::LINK,
            'review' => LinkAuthorizer::REVIEW,
            'decide' => LinkAuthorizer::DECIDE,
            'forget', 'subject' => LinkAuthorizer::ERASE,
        };
        $tenant = null;
        $check = function (SearchQuery $q) use ($profile, $index, $attribute, $action, &$tenant): void {
            if (!$q->system && $q->actor !== null) {
                $this->authorizer?->check($profile, $q->actor, $attribute);
            }
            if (in_array($action, ['decide', 'forget', 'subject'], true) && !$q->system && ($q->actor->user ?? '') === '') {
                throw new AccessDenied(sprintf('%s linkage profile "%s" needs an identified actor (a user) or asSystem().', match ($action) {
                    'decide' => 'A decision on',
                    'forget' => 'An erasure in',
                    default => 'A subject report of',
                }, $profile->name));
            }
            if ($index->tenant !== null && $q->tenant === null) {
                throw InvalidQuery::missingTenant($index->name);
            }
            if ($index->tenant === null && $q->tenant !== null) {
                throw InvalidQuery::unexpectedTenant($index->name);
            }
            // the hidden-field refusal before the guards charge a rate-limit token, as a refusal of the gate (search log, metrics)
            if (!$q->system && $q->actor !== null && self::hiddenCompared($profile, $index, $this->gate->access($index, $q->actor, false)->fields) !== []) {
                throw self::hiddenRefusal($profile);
            }
            $normal = $index->tenant === null ? null : $index->filter($index->tenant)->type->normalize($q->tenant, $index->tenant);
            $tenant = is_int($normal) || is_string($normal) || $normal === null ? $normal : (string) $normal;
        };
        $took = 0.0;
        $run = function (SearchQuery $q) use ($profile, $dedupe, $index, $pack, $comparators, $connection, $writer, $work, $label, &$tenant, &$took): mixed {
            $started = hrtime(true);
            $allowed = $q->allowedFields;
            if (self::hiddenCompared($profile, $index, $allowed) !== []) {
                throw self::hiddenRefusal($profile); // checked before the guards already; kept as a second line
            }
            $visible = array_values(array_filter($profile->fields(), static fn(string $f): bool => $allowed === null || $index->field($f) === null || in_array($f, $allowed, true)));
            $names = $this->engine->names();
            $store = new DecisionStore($connection, $writer, $names, $profile, $dedupe, $index, $comparators, new RowFingerprints($names, $profile, $index, $pack, $tenant), Weights::tenantKey($tenant), $this->pepper);
            $actor = $q->system ? 'system:' . $label : 'user:' . ($q->actor->user ?? '');
            $result = $work($store, $visible, $actor);
            $took = (hrtime(true) - $started) / 1e6;

            return $result;
        };

        return $this->gate->linked($index, $query, sprintf('%s:%s', $action, $profile->name), $check, $run, static function (mixed $r) use (&$took): array {
            $hits = match (true) {
                $r instanceof ReviewPage => count($r->pairs),
                $r instanceof ClusterInfo => $r->size(),
                $r instanceof DecisionOutcome, $r instanceof ErasureReport => $r->changed ? 1 : 0,
                $r instanceof SubjectReport, $r === true => 1,
                default => 0,
            };

            return [$hits, $took];
        });
    }

    /**
     * @param list<string>|null $allowed
     *
     * @return list<string> the compared fields (also_against ones included) the viewer may not see
     */
    private static function hiddenCompared(ProfileDefinition $profile, IndexDefinition $index, ?array $allowed): array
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

    private static function hiddenRefusal(ProfileDefinition $profile): AccessDenied
    {
        return new AccessDenied(sprintf('The dedupe output of linkage profile "%s" was computed on fields this actor may not see: only asSystem() (or a viewer who sees every compared field) may read or decide it.', $profile->name));
    }

    /**
     * @internal LinkQuery::evaluate(): one gated call that scores labelled pairs of the profile's rows (fuzzphony:linkage:evaluate). Gated
     * as a lookup (FUZZPHONY_LINK, tenant, guards, one rate-limit token, `evaluate:<profile>` in the search log: no keys, no values); a
     * viewer from whom any compared field is hidden is refused, as for the dedupe output.
     *
     * @param \Closure(PairScorer): EvaluationReport $work
     */
    public function evaluate(ProfileDefinition $profile, SearchQuery $query, \Closure $work): EvaluationReport
    {
        $index = $this->index($profile);
        [, , $pack, $comparators] = $this->built($profile, $index);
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
            $normal = $index->tenant === null ? null : $index->filter($index->tenant)->type->normalize($q->tenant, $index->tenant);
            $tenant = is_int($normal) || is_string($normal) || $normal === null ? $normal : (string) $normal;
        };
        $run = function (SearchQuery $q) use ($profile, $index, $pack, $comparators, $work, &$tenant): EvaluationReport {
            $weights = $this->weights($profile, $index, $tenant);
            $allowed = $q->allowedFields;
            $hidden = array_filter($profile->fields(), static fn(string $f): bool => $allowed !== null && $index->field($f) !== null && !in_array($f, $allowed, true));
            if ($hidden !== []) {
                throw new AccessDenied(sprintf('Evaluating linkage profile "%s" reads every compared field: this actor may not see some of them, only asSystem() (or a viewer who sees every compared field) may evaluate it.', $profile->name));
            }
            $visible = array_values(array_filter($profile->fields(), static fn(string $f): bool => $allowed === null || $index->field($f) === null || in_array($f, $allowed, true)));

            return $work(new PairScorer($this->engine, $index, $profile, $pack, $comparators, $weights, $visible, $allowed, $tenant));
        };

        return $this->gate->linked($index, $query, 'evaluate:' . $profile->name, $check, $run, static fn(EvaluationReport $r): array => [$r->scored(), $r->tookMs]);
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
