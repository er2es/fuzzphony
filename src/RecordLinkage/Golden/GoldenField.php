<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Golden;

/**
 * @experimental Public, but without a BC promise until declared stable. One field of a golden record: the surviving value, the member it comes from, the rule that decided it
 * (`manual`, `source_priority`, `most_recent`, `most_complete`, `most_frequent`, `longest`; `single` when only one candidate had a value, `agreed` when every candidate holds the same value, `key` when the lowest
 * key broke a tie no rule did), how many members had a value to choose from and the recency value when `most_recent` decided.
 * The provenance names the rule, never another field's value.
 */
final readonly class GoldenField implements \JsonSerializable
{
    /** @internal Built by the engine, not by application code (its parameters may change in a minor release). */
    public function __construct(
        public ?string $value,
        public int|string $sourceKey,
        public string $rule,
        public int $candidates,
        public ?string $at = null,
    ) {}

    /** @return array{value: ?string, source_key: int|string, rule: string, candidates: int, at: ?string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'source_key' => $this->sourceKey, 'rule' => $this->rule, 'candidates' => $this->candidates, 'at' => $this->at];
    }

    /** @return array{value: ?string, source_key: int|string, rule: string, candidates: int, at: ?string} */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
