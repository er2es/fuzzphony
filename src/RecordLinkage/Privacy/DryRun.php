<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Privacy;

/**
 * @internal Thrown inside a transaction to roll a dry run back with its result (Erasure, Purge: the counts are exactly what a real run
 * would delete, nothing stays).
 */
final class DryRun extends \RuntimeException
{
    public function __construct(public readonly mixed $result)
    {
        parent::__construct('dry run');
    }
}
