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
use Fuzzphony\RecordLinkage\Active\Advice;
use Fuzzphony\RecordLinkage\Active\Label;
use Fuzzphony\RecordLinkage\Active\NextLabel;
use Fuzzphony\RecordLinkage\Active\Refit;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Evaluate\EvaluationReport;
use Fuzzphony\RecordLinkage\Evaluate\Evaluator;
use Fuzzphony\RecordLinkage\Evaluate\PairScorer;
use Fuzzphony\RecordLinkage\Evaluate\PairsFile;
use Fuzzphony\RecordLinkage\Exception\LinkageNotTrained;
use Fuzzphony\RecordLinkage\Golden\GoldenRecord;
use Fuzzphony\RecordLinkage\Golden\GoldenStore;
use Fuzzphony\RecordLinkage\Privacy\ErasureOptions;
use Fuzzphony\RecordLinkage\Privacy\ErasureReport;
use Fuzzphony\RecordLinkage\Privacy\SubjectReport;
use Fuzzphony\RecordLinkage\Review\BulkCriteria;
use Fuzzphony\RecordLinkage\Review\BulkOptions;
use Fuzzphony\RecordLinkage\Review\BulkOutcome;
use Fuzzphony\RecordLinkage\Review\ClusterInfo;
use Fuzzphony\RecordLinkage\Review\DecisionOutcome;
use Fuzzphony\RecordLinkage\Review\DecisionStore;
use Fuzzphony\RecordLinkage\Review\MembershipTrail;
use Fuzzphony\RecordLinkage\Review\ReviewDecision;
use Fuzzphony\RecordLinkage\Review\ReviewPage;
use Fuzzphony\RecordLinkage\Scoring\MatchThresholds;

/**
 * @experimental Public, but without a BC promise until declared stable. One lookup against a profile, built like a search: asActor() / asSystem() / forTenant() follow the rules of
 * SearchBuilder (the profile's index is what is searched), limit() the candidates returned, thresholds() the verdict cut-offs for
 * this call, includeNonMatches() also returns the candidates below review. Immutable: every call returns a new query.
 */
final class LinkQuery
{
    public const int MAX_LIMIT = 100;
    /** The default and the default ceiling of the pairs one bulk decision covers (see decideWhere() and bulkCeiling()). */
    public const int BULK_DEFAULT = 1000;
    public const int BULK_CEILING = 10000;

    private SearchQuery $query;
    private int $limit = 10;
    private ?MatchThresholds $thresholds = null;
    private bool $nonMatches = false;
    private string $label = 'api';
    private int $bulkCeiling = self::BULK_CEILING;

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
            $thresholds = new MatchThresholds($match ?? $base->match, $review ?? $base->review);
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

    /**
     * The cluster of a row in the last completed dedupe run (keys only), null when the row is in none. Needs FUZZPHONY_LINK.
     *
     * @param int|string|array<array-key, mixed> $key the row's key (a composite key as its parts or encoded)
     *
     * @throws InvalidQuery a key that is not one of the index's type, a profile without dedupe
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function clusterOf(int|string|array $key): ?ClusterInfo
    {
        return $this->linker->dedupe($this->profile, $this->query, 'cluster', $this->label, static fn(DecisionStore $s): ?ClusterInfo => $s->clusterOf($key));
    }

    /**
     * The golden record of the cluster a row is in (opt-in: `dedupe.golden`), null when the row is in none: the surviving value of every index
     * field the viewer may see, each with its provenance (source member, deciding rule), computed now from the members' own values. A field the
     * viewer may not see is left out and only counted. Needs FUZZPHONY_LINK; gated, rate limited and logged (`golden:<profile>`, never a value)
     * like clusterOf().
     *
     * @param int|string|array<array-key, mixed> $key    a member's key
     * @param list<string>|null                  $fields the index fields wanted (null = all)
     *
     * @throws InvalidQuery a profile without golden, a key that is not one of the index's type, a field the index does not have
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function golden(int|string|array $key, ?array $fields = null): ?GoldenRecord
    {
        $this->requireGolden();

        return $this->linker->dedupe($this->profile, $this->query, 'golden', $this->label, static fn(DecisionStore $s, array $visible, string $actor, ?array $allowed): ?GoldenRecord => $s->golden()->of($key, $fields, $allowed));
    }

    /**
     * The golden record of a cluster by its id (`ClusterInfo::$clusterId`, `GoldenRecord::$clusterId`), null when the tenant has no such cluster. Gated,
     * rate limited and logged like golden().
     *
     * @param list<string>|null $fields the index fields wanted (null = all)
     *
     * @throws InvalidQuery a profile without golden, a field the index does not have
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function goldenOfCluster(int $clusterId, ?array $fields = null): ?GoldenRecord
    {
        $this->requireGolden();

        return $this->linker->dedupe($this->profile, $this->query, 'golden', $this->label, static fn(DecisionStore $s, array $visible, string $actor, ?array $allowed): ?GoldenRecord => $s->golden()->byCluster($clusterId, $fields, $allowed));
    }

    /**
     * Every golden record of the tenant, one cluster at a time in cluster-id order, read in keyset pages (memory is one cluster, never the register); an
     * erased key is in no cluster, so it is not in an export. The gate, rate limit and log run once, when the iteration starts. Meant for a batch
     * export (`fuzzphony:linkage:golden:export`); the records are as current as the last completed run.
     *
     * @param list<string>|null $fields the index fields wanted (null = all)
     *
     * @return \Generator<int, GoldenRecord>
     *
     * @throws InvalidQuery a profile without golden, a field the index does not have
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function goldenExport(?array $fields = null, int $pageSize = 200): \Generator
    {
        $this->requireGolden();
        // the gate, the rate limit and the log run here, at the first iteration; the pages are read after it
        $allowed = null;
        $store = $this->linker->dedupe($this->profile, $this->query, 'golden', $this->label, static function (DecisionStore $s, array $visible, string $actor, ?array $viewer) use (&$allowed): GoldenStore {
            $allowed = $viewer;

            return $s->golden();
        });
        for ($after = 0; ($ids = $store->clusterIdsAfter($after, $pageSize)) !== []; $after = $ids[array_key_last($ids)]) {
            foreach ($ids as $id) {
                $record = $store->byCluster($id, $fields, $allowed);
                if ($record !== null) {
                    yield $record;
                }
            }
        }
    }

    /**
     * Clears the manual override of a field of a row's cluster (whichever member holds it); the survivorship chain decides the field again. Audit-logged as
     * `golden_clear` naming the member whose override went. False when the field had none. Needs FUZZPHONY_LINK_DECIDE and an identified actor.
     *
     * @param int|string|array<array-key, mixed> $key
     *
     * @throws InvalidQuery a profile without golden, a field the index does not have (or the viewer may not see), a row in no cluster
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function clearGoldenOverride(int|string|array $key, string $field): bool
    {
        $this->requireGolden();
        $via = $this->via();

        return $this->linker->dedupe($this->profile, $this->query, 'decide', $this->label, static fn(DecisionStore $s, array $visible, string $actor, ?array $allowed): bool => $s->golden()->clearOverride($key, $field, $allowed, $actor, $via));
    }

    /**
     * Makes a member's value win a field of its cluster's golden record (a manual override: it names the member, never a typed value; replaces
     * another member's override of the field; follows the member through merges and splits; audit-logged as `golden`). Idempotent: false when
     * it already wins. Needs FUZZPHONY_LINK_DECIDE and an identified actor.
     *
     * @param int|string|array<array-key, mixed> $key
     *
     * @throws InvalidQuery a profile without golden, a field the index does not have (or the viewer may not see), a row in no cluster
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function overrideGolden(int|string|array $key, string $field): bool
    {
        $this->requireGolden();
        $via = $this->via();

        return $this->linker->dedupe($this->profile, $this->query, 'decide', $this->label, static fn(DecisionStore $s, array $visible, string $actor, ?array $allowed): bool => $s->golden()->override($key, $field, $allowed, $actor, $via));
    }

    /**
     * Why a row is in its cluster (incremental profiles): the steps of its membership, oldest first, each with the deciding edge (the other row, its
     * probability, the weights version). Empty for a row that only ever was in batch clusters. Keys and numbers only. Needs FUZZPHONY_LINK.
     *
     * @param int|string|array<array-key, mixed> $key
     *
     * @throws InvalidQuery a profile that is not incremental, a key that is not one of the index's type
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function whyClustered(int|string|array $key): MembershipTrail
    {
        return $this->linker->dedupe($this->profile, $this->query, 'cluster', $this->label, static fn(DecisionStore $s): MembershipTrail => $s->why($key));
    }

    /**
     * One page of the open review pairs of the last completed run, the most uncertain first, with the explanation of each pair. Needs
     * FUZZPHONY_LINK_REVIEW; a viewer from whom any compared field is hidden is refused.
     *
     * @param string|null $after the `next` of the previous page
     *
     * @throws InvalidQuery a limit outside 1 to 100, a cursor that is not one this queue gave
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function reviewQueue(int $limit = 20, ?string $after = null): ReviewPage
    {
        return $this->linker->dedupe($this->profile, $this->query, 'review', $this->label, static fn(DecisionStore $s, array $visible): ReviewPage => $s->reviewQueue($limit, $after, $visible));
    }

    /**
     * The next pairs worth a human label (active learning): the undecided pairs of the last completed run nearest to the match or review
     * threshold, spread over different comparator-level patterns, never a pair that already has a decision. Same gate as reviewQueue().
     *
     * @return list<NextLabel>
     *
     * @throws InvalidQuery a limit outside 1 to 50
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function nextLabels(int $limit = 10): array
    {
        return $this->linker->dedupe($this->profile, $this->query, 'review', $this->label, static fn(DecisionStore $s, array $visible): array => $s->nextLabels($limit, $visible));
    }

    /**
     * @internal fuzzphony:linkage:refit and :advise: the decisions of the tenant as training examples (levels and label only). Same gate as reviewQueue().
     *
     * @return list<Label>
     *
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function labels(): array
    {
        return $this->linker->dedupe($this->profile, $this->query, 'review', $this->label, static fn(DecisionStore $s): array => $s->labels());
    }

    /**
     * Read-only threshold advice computed from the decisions of the tenant (the logic of fuzzphony:linkage:advise). Changes no weight and no
     * threshold. Same gate as reviewQueue().
     *
     * @throws LinkageNotTrained no active weights
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function advise(float $targetPrecision = 0.99, float $targetRecall = 0.95, int $minPerClass = Refit::MIN_PER_CLASS): Advice
    {
        $name = $this->profile->name;
        $tuning = $this->linker->tuning();

        return $this->linker->dedupe($this->profile, $this->query, 'review', $this->label, static fn(DecisionStore $s): Advice => $tuning->advise($name, $s->tenantKey(), $s->labels(), $targetPrecision, $targetRecall, $minPerClass));
    }

    /**
     * The refit as a dry run only (fuzzphony:linkage:refit --dry-run): the held-out check of a candidate fitted from the decisions. It stores
     * nothing and activates nothing. Same gate as reviewQueue().
     *
     * @return array<string, mixed> the report; `reason` says why no candidate would be stored
     *
     * @throws LinkageNotTrained no active weights
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function refitDryRun(int $priorWeight = Refit::PRIOR_WEIGHT, int $minPerClass = Refit::MIN_PER_CLASS, float $holdout = Refit::HOLDOUT): array
    {
        $name = $this->profile->name;
        $tuning = $this->linker->tuning();

        return $this->linker->dedupe($this->profile, $this->query, 'review', $this->label, static fn(DecisionStore $s): array => $tuning->refit($name, $s->tenantKey(), $s->labels(), $priorWeight, $minPerClass, $holdout, true));
    }

    /**
     * Stores a human decision on two rows (applied by the next dedupe run; "different" wins over a chain of "same"). Who decided is the
     * gate's actor (`user:<id>`), or `system:<label>` for asSystem(); the note (optional, at most 500 characters, never copied to the
     * audit log) must not hold personal data. Needs FUZZPHONY_LINK_DECIDE and an identified actor.
     *
     * @param int|string|array<array-key, mixed> $a
     * @param int|string|array<array-key, mixed> $b
     *
     * @throws InvalidQuery a key that is no row of the index (of this tenant), the same row twice, a note too long or not allowed
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function decide(int|string|array $a, int|string|array $b, ReviewDecision $decision, ?string $note = null): DecisionOutcome
    {
        $via = $this->via();

        return $this->linker->dedupe($this->profile, $this->query, 'decide', $this->label, static fn(DecisionStore $s, array $visible, string $actor): DecisionOutcome => $s->decide($a, $b, $decision, $note, $actor, $via));
    }

    /**
     * Removes the decision on two rows (logged as an undo). Needs FUZZPHONY_LINK_DECIDE and an identified actor.
     *
     * @param int|string|array<array-key, mixed> $a
     * @param int|string|array<array-key, mixed> $b
     *
     * @throws InvalidQuery|AccessDenied|ActorRequired|RateLimited
     */
    public function undo(int|string|array $a, int|string|array $b): DecisionOutcome
    {
        $via = $this->via();

        return $this->linker->dedupe($this->profile, $this->query, 'decide', $this->label, static fn(DecisionStore $s, array $visible, string $actor): DecisionOutcome => $s->undo($a, $b, $actor, $via));
    }

    /** The most pairs one decideWhere() call may cover (default BULK_CEILING): a call above it is refused. @throws InvalidQuery below 1 */
    public function bulkCeiling(int $ceiling): self
    {
        if ($ceiling < 1) {
            throw new InvalidQuery('The bulk ceiling must be at least 1.');
        }
        $next = clone $this;
        $next->bulkCeiling = $ceiling;

        return $next;
    }

    /**
     * Decides (or with $undo reverts) every open review pair the conditions select, as ONE gated call (the gate of decide(): FUZZPHONY_LINK_DECIDE,
     * an identified actor, the tenant, the hidden-field refusal, one rate-limit token for the whole call; the audit chain gets one row per
     * pair, `via` marks the bulk call, a stored note starts with "bulk"). A dry run ($apply false, the default) changes nothing and reports the
     * count, a seeded sample of keys and the probability range. An applied call is all or nothing; more pairs than $max are refused. The
     * criteria need a probability bound. With $undo the selection is the pairs already decided as $decision.
     *
     * @throws InvalidQuery no probability bound, an unknown or hidden field, $max outside 1..the ceiling, more pairs than $max, a note too long or not allowed
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function decideWhere(BulkCriteria $criteria, ReviewDecision $decision, ?string $note = null, BulkOptions $options = new BulkOptions(self::BULK_DEFAULT)): BulkOutcome
    {
        $criteria->assertBounded(); // refused before the gate charges a token
        if ($options->max < 1 || $options->max > $this->bulkCeiling) {
            throw new InvalidQuery(sprintf('A bulk decision covers at most %d pairs (--max between 1 and %d), got %d.', $this->bulkCeiling, $this->bulkCeiling, $options->max));
        }
        if ($note !== null && mb_strlen(trim($note)) > DecisionStore::MAX_NOTE - 6) {
            throw new InvalidQuery(sprintf('A bulk decision note is at most %d characters.', DecisionStore::MAX_NOTE - 6));
        }
        $via = 'bulk-' . $this->via();
        $ceiling = $this->bulkCeiling;

        return $this->linker->dedupe($this->profile, $this->query, 'decide', $this->label, static fn(DecisionStore $s, array $visible, string $actor): BulkOutcome => $s->decideWhere($criteria, $decision, $note, $options->max, $ceiling, $options->apply, $options->undo, $visible, $actor, $via));
    }

    /**
     * Erases a key from the profile's linkage (GDPR Art. 17, or an objection, Art. 21): puts its digest on the block list (no batch run
     * or decision ever takes it in again, also a run that is running), deletes its pairs, review entries, decisions and cluster
     * membership, redacts its audit rows (the hash chain stays valid) and re-clusters the remaining members of its cluster. The source
     * row is the application's to delete. Idempotent; a dry run reports the counts and changes nothing. Needs FUZZPHONY_LINK_ERASE and an
     * identified actor (logged as a `forget` audit row without a subject).
     *
     * @param int|string|array<array-key, mixed> $key
     * @param 'erasure'|'objection'              $reason
     *
     * @throws InvalidQuery a key that is not one of the index's type, another reason, a missing or unexpected tenant
     * @throws AccessDenied|ActorRequired|RateLimited
     */
    public function forget(int|string|array $key, string $reason = 'erasure', ErasureOptions $options = new ErasureOptions()): ErasureReport
    {
        $via = $this->via();

        return $this->linker->dedupe($this->profile, $this->query, 'forget', $this->label, static fn(DecisionStore $s, array $visible, string $actor): ErasureReport => $s->erasure()->forget($key, $reason, $actor, $via, $options->dryRun));
    }

    /**
     * What linkage holds about a key (GDPR Art. 15/20): block list entry, cluster, pairs, review entries, decisions and audit rows, keys
     * and level names only. Needs FUZZPHONY_LINK_ERASE and an identified actor; a viewer from whom a compared field is hidden is refused.
     *
     * @param int|string|array<array-key, mixed> $key
     *
     * @throws InvalidQuery|AccessDenied|ActorRequired|RateLimited
     */
    public function subjectReport(int|string|array $key): SubjectReport
    {
        return $this->linker->dedupe($this->profile, $this->query, 'subject', $this->label, static fn(DecisionStore $s, array $visible): SubjectReport => $s->subject($key, $visible));
    }

    /**
     * @internal fuzzphony:linkage:evaluate: the labelled pairs of the file scored like lookup candidates, gated like a lookup
     *
     * @param list<float>                            $thresholds the sweep's probability thresholds
     * @param array{match?: float, review?: float}|null $whatIf     hypothetical verdict thresholds (the profile's for the one left out)
     *
     * @throws InvalidQuery|LinkageNotTrained|AccessDenied|ActorRequired|RateLimited
     */
    public function evaluate(string $pairsFile, array $thresholds = Evaluator::DEFAULT_THRESHOLDS, ?array $whatIf = null, int $errors = 0): EvaluationReport
    {
        $hypothetical = null;
        if ($whatIf !== null) {
            $hypothetical = $this->thresholds($whatIf['match'] ?? null, $whatIf['review'] ?? null)->thresholds;
        }
        $file = new PairsFile();

        return $this->linker->evaluate($this->profile, $this->query, static fn(PairScorer $scorer): EvaluationReport => (new Evaluator())->evaluate($scorer, $file, $pairsFile, $thresholds, $hypothetical, $errors));
    }

    /**
     * @internal the console commands: a system decision is recorded as `system:<command>` via `command`
     */
    public function viaCommand(string $command): self
    {
        $next = clone $this;
        $next->label = $command;

        return $next;
    }

    private function requireGolden(): void
    {
        if ($this->profile->dedupe?->golden === null) {
            throw new InvalidQuery(sprintf('Linkage profile "%s" has no golden record: add `golden: true` to its dedupe.', $this->profile->name));
        }
    }

    private function via(): string
    {
        return $this->label === 'api' ? 'api' : 'command';
    }
}
