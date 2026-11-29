<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Scoring;

/** @experimental Public, but without a BC promise until declared stable. The verdict on a candidate: match, review or non-match, by the profile thresholds. */
enum Verdict: string
{
    case Match = 'match';
    case Review = 'review';
    case NonMatch = 'non_match';
}
