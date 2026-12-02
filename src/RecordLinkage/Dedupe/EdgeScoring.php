<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\RecordLinkage\Compare\Comparator as Working;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Lookup\Probe;
use Fuzzphony\RecordLinkage\Scoring\LevelCodec;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Scoring\ScoringPolicy;
use Fuzzphony\RecordLinkage\Scoring\VerdictCode;

/**
 * @internal (experimental) The scoring of one pair of rows exactly as the batch run does it, shared by the batch score phase and the incremental
 * event processor (one definition: "the same scorer, weights and rules" holds by construction). The row with the lower key is the probe, the other
 * one the candidate; compared values are read trimmed (an empty text is missing).
 */
final readonly class EdgeScoring
{
    /** The minimum of compared fields present on both sides for a pair to be an edge (a row of empty fields never links two entities). */
    public const int MIN_PRESENT = 2;

    private ScoringPolicy $policy;
    private LevelCodec $codec;
    /** @var list<string> */
    private array $fields;

    /** @param array<string, Working> $comparators */
    public function __construct(
        private ProfileDefinition $profile,
        private Dedupe $dedupe,
        Model $model,
        private array $comparators,
        private LocalePack $pack,
    ) {
        $this->policy = new ScoringPolicy($profile, $model, $profile->thresholds); // the same rules as a lookup: a cap / floor holds here too
        $this->codec = LevelCodec::of($comparators);
        $this->fields = $profile->fields();
    }

    /**
     * The probe of a row's trimmed values; null when a stored value is longer than a probe may be (match() could not probe with this row either).
     *
     * @param array<string, ?string> $values
     */
    public function probe(array $values): ?Probe
    {
        try {
            return Probe::of($this->profile, $this->fields, $this->pack, array_filter($values, static fn(?string $v): bool => $v !== null));
        } catch (InvalidQuery) {
            return null;
        }
    }

    /**
     * @param array<string, ?string> $values the candidate's trimmed values
     * @param array<string, ?string> $alt    the candidate's alsoAgainst values
     *
     * @return array{float, string, list<int>, int} the probability, the verdict code (m, r, v), the stored level codes and how many fields are present
     */
    public function score(Probe $probe, array $values, array $alt): array
    {
        $comparisons = [];
        foreach ($probe->values as $field => $value) {
            $comparisons[$field] = $this->comparators[$field]->compare($value, $values[$field] ?? null, $alt[$field] ?? null);
        }
        $pair = $this->policy->pair(null, $comparisons);
        [$levels, $present] = $pair->levels($this->codec, $this->fields);

        return [$pair->score->probability, VerdictCode::of($pair->verdict($this->profile->thresholds))->value, $levels, $present];
    }

    /** @return 'thin'|'veto'|'drop'|'edge' what a scored pair becomes: a thin pair is counted and dropped, a veto is kept as evidence, an edge is stored */
    public function kind(string $verdict, float $probability, int $present): string
    {
        if ($verdict !== 'v' && $present < self::MIN_PRESENT) {
            return 'thin';
        }
        if ($verdict === 'v') {
            return $probability < $this->dedupe->veto ? 'veto' : 'drop';
        }

        return 'edge';
    }
}
