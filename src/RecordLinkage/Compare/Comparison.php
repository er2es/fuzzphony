<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

/** @internal The outcome of one comparator on one pair of values: the agreement level, a raw similarity when there is one, a translatable note key. */
final readonly class Comparison
{
    public const string MISSING = 'missing';

    public function __construct(
        public string $level,
        public ?float $similarity = null,
        public ?string $note = null,
    ) {
    }

    public static function missing(?string $note = null): self
    {
        return new self(self::MISSING, null, $note);
    }

    public function isMissing(): bool
    {
        return $this->level === self::MISSING;
    }
}
