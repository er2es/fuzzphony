<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Weights;

/**
 * @experimental Public, but without a BC promise until declared stable. Where a lookup finds the trained weights of a profile. Weights are per tenant on a tenant-scoped index
 * ($tenant is the lookup's tenant, null on an index without tenant scoping). Null = not trained: the lookup is refused
 * (LinkageNotTrained); the shipped priors are only the start values of the training.
 */
interface WeightsProvider
{
    /** @internal implemented by the library (the stored weights, or the ones a test or benchmark holds) */
    public function active(string $profile, int|string|null $tenant): ?Weights;
}
