<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Review;

/** @internal (experimental) A human decision on a pair of rows: the same entity, or different ones ("different" wins over a chain of "same"). */
enum Decision: string
{
    case Same = 's';
    case Different = 'd';

    public function label(): string
    {
        return $this === self::Same ? 'same' : 'different';
    }

    public static function fromLabel(string $label): ?self
    {
        return match ($label) {
            'same' => self::Same,
            'different' => self::Different,
            default => null,
        };
    }
}
