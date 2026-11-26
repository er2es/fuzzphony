<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Weights;

use Fuzzphony\RecordLinkage\Scoring\Model;

/** @internal (experimental) The active trained weights of a profile (for one tenant of a tenant-scoped index): its version and the model. */
final readonly class Weights
{
    public function __construct(
        public int $version,
        public Model $model,
    ) {}
}
