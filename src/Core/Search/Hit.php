<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Search;

/**
 * One hit of a search. `$index` says which index it comes from (a federated search mixes them), `$kind` which source inside that
 * index (the index name for a single-source index, the source name for a multi-source one), `$id` is the raw key of the document typed
 * by the source's id type (an int for an integer key, a string for a uuid or string key): index and kind tell which entity to load for it.
 * A composite id (`id: [order_id, line_no]`) is its canonical text key (`"10|2"`, `"ACME|a%7Cb"`: parts joined with `|`, `%` and `|` escaped as
 * `%25` and `%7C`) and `$idParts` holds the typed parts; pass the key, or the parts as an array, to Fuzzphony::refresh().
 */
final readonly class Hit implements \JsonSerializable
{
    /**
     * @param string                    $kind        the source inside the index the hit comes from (the index name for a single-source index)
     * @param array<string, string>     $highlights  field => HTML-safe snippet with <mark> tags (the text is escaped: put it into HTML as it is)
     * @param float|null                $mergedScore the reciprocal-rank-fusion score a federated search orders its merged list by (weight / (60 + rank in its index)), comparable across indexes, unlike `$score`; the hits of a rescued index (SearchResult::$correctedFrom) follow the others whatever this score; null outside a federated search
     * @param list<MatchedWord>|null    $matches     which word matched in which field and how: only with SearchBuilder::explainMatches(), null otherwise
     * @param string|null               $index       the index the hit comes from; null = the same as `$kind` (a single-source index)
     * @param array<string, scalar|list<string>|null> $data       field => value of the hit's source row, only with SearchBuilder::with() (empty otherwise, or when the row vanished)
     * @param array<string, int|string>|null $idParts the parts of a composite id by column name in key order (`['order_id' => 10, 'line_no' => 2]`, int parts as int); null for a single-column id and for a multi-source index
     *
     * @internal Built by the engine, not by application code.
     */
    public function __construct(
        public string $kind,
        public int|string $id,
        public float $score,
        public ScoreBreakdown $breakdown,
        public array $highlights = [],
        public ?float $mergedScore = null,
        public ?array $matches = null,
        ?string $index = null,
        public array $data = [],
        public ?array $idParts = null,
    ) {
        $this->index = $index ?? $kind;
    }

    /** The index the hit comes from. */
    public string $index;

    /** @internal */
    public function withMergedScore(float $mergedScore): self
    {
        return new self($this->kind, $this->id, $this->score, $this->breakdown, $this->highlights, $mergedScore, $this->matches, $this->index, $this->data, $this->idParts);
    }

    /**
     * @param list<MatchedWord> $matches
     *
     * @internal
     */
    public function withMatches(array $matches): self
    {
        return new self($this->kind, $this->id, $this->score, $this->breakdown, $this->highlights, $this->mergedScore, $matches, $this->index, $this->data, $this->idParts);
    }

    /**
     * @param array<string, scalar|list<string>|null> $data
     *
     * @internal
     */
    public function withData(array $data): self
    {
        return new self($this->kind, $this->id, $this->score, $this->breakdown, $this->highlights, $this->mergedScore, $this->matches, $this->index, $data, $this->idParts);
    }

    /**
     * Stable keys: index, kind, id, score, breakdown (see ScoreBreakdown::toArray()), highlights (HTML-escaped, with <mark>), mergedScore
     * (null outside a federated search), matches (null unless explainMatches() was asked; else a list of field, word, via, similarity), data (field => value, only when SearchBuilder::with() returned something) and idParts (only for a composite id).
     *
     * @return array{index: string, kind: string, id: int|string, score: float, breakdown: array<string, float>, highlights: array<string, string>, mergedScore: float|null, matches: list<array{field: string, word: string, via: string, similarity: float|null}>|null, data?: array<string, scalar|list<string>|null>, idParts?: array<string, int|string>}
     */
    public function toArray(): array
    {
        return [...[
            'index' => $this->index,
            'kind' => $this->kind,
            'id' => $this->id,
            'score' => $this->score,
            'breakdown' => $this->breakdown->toArray(),
            'highlights' => $this->highlights,
            'mergedScore' => $this->mergedScore,
            'matches' => $this->matches === null ? null : array_map(static fn(MatchedWord $m): array => $m->toArray(), $this->matches),
        ], ...($this->data === [] ? [] : ['data' => $this->data]), ...($this->idParts === null ? [] : ['idParts' => $this->idParts])];
    }

    /** @return array{index: string, kind: string, id: int|string, score: float, breakdown: array<string, float>, highlights: array<string, string>, mergedScore: float|null, matches: list<array{field: string, word: string, via: string, similarity: float|null}>|null, data?: array<string, scalar|list<string>|null>, idParts?: array<string, int|string>} */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
