<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Review;

/** @experimental Public, but without a BC promise until declared stable. A human decision on a pair of rows: the same entity, or different ones ("different" wins over a chain of "same"). */
enum ReviewDecision: string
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
