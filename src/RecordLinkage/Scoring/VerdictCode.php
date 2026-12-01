<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Scoring;

/** @internal The one-letter verdict of a stored pair: m match, r review, v veto (a non-match). */
enum VerdictCode: string
{
    case Match = 'm';
    case Review = 'r';
    case Veto = 'v';

    public static function of(Verdict $verdict): self
    {
        return match ($verdict) {
            Verdict::Match => self::Match,
            Verdict::Review => self::Review,
            Verdict::NonMatch => self::Veto,
        };
    }
}
