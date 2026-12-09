<?php

declare(strict_types=1);

namespace App\Service;

/**
 * The starting value of every resettable control of the Tune page, in one place: the Playground's props start from it, the reset button
 * next to a control writes it back, and the template shows the button only while the value differs.
 */
final class TuneDefaults
{
    /** @var array<string, float|int|bool|string> control (the name of the Live prop) => its starting value */
    public const array VALUES = [
        'text' => 1.0,
        'fuzzy' => 0.5,
        'exactBonus' => 0.5,
        'prefixBonus' => 0.2,
        'boost' => 0.0,
        'recency' => 0.0,
        'halfLife' => 30.0,
        'minScore' => 0.01,
        'similarityByLength' => true,
        'similarity' => 0.3,
        'fuzzyMode' => 'fallback',
        'fallbackBelow' => 5,
        'candidateLimit' => 2000,
        'maxPrice' => 0,
        'exactCounts' => false,
    ];

    public static function has(string $control): bool
    {
        return array_key_exists($control, self::VALUES);
    }

    /** Whether the value is the starting one (a slider's float compared with its default by value, not by type). */
    public static function isDefault(string $control, float|int|bool|string $value): bool
    {
        return self::has($control) && (is_string($value) ? $value === self::VALUES[$control] : abs((float) $value - (float) self::VALUES[$control]) < 1e-9);
    }
}
