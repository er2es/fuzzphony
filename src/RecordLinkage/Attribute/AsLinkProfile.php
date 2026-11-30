<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Attribute;

/**
 * @experimental Public, but without a BC promise until declared stable. Marks a class as the record-linkage profile `$name` against the index `$index`. The class needs a public
 * `build(LinkProfile $profile): void`; like an index definition, build() must be pure and deterministic.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class AsLinkProfile
{
    public function __construct(
        public string $name,
        public string $index,
    ) {}
}
