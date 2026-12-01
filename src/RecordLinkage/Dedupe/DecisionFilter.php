<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\RecordLinkage\Definition\Dedupe;

/** @internal What a stored decision does to a run: an orphan (a row gone) is skipped, a changed one is suspended under on_change: suspend, any other applies. */
enum DecisionFilter
{
    case Apply;
    case Suspend;
    case Skip;

    public static function of(bool $orphan, bool $unchanged, string $onChange): self
    {
        return match (true) {
            $orphan => self::Skip,
            !$unchanged && $onChange === Dedupe::SUSPEND => self::Suspend,
            default => self::Apply,
        };
    }
}
