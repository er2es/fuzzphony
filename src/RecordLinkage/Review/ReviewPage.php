<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Review;

/**
 * @experimental Public, but without a BC promise until declared stable. One page of the review queue, the most uncertain pairs first (closest to the match threshold; a suspended
 * decision without a score first of all), ties by the keys. `next` is the opaque cursor of the following page (null: this is the last).
 */
final readonly class ReviewPage implements \JsonSerializable
{
    /**
     * @param list<ReviewPair> $pairs
     *
     * @internal Built by the engine, not by application code.
     */
    public function __construct(
        public array $pairs,
        public ?string $next,
    ) {}

    /** @return array{pairs: list<array<string, mixed>>, next: ?string} */
    public function toArray(): array
    {
        return ['pairs' => array_map(static fn(ReviewPair $p): array => $p->toArray(), $this->pairs), 'next' => $this->next];
    }

    /** @return array{pairs: list<array<string, mixed>>, next: ?string} */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
