<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Scoring;

/** @internal */
enum Verdict: string
{
    case Match = 'match';
    case Review = 'review';
    case NonMatch = 'non_match';
}
