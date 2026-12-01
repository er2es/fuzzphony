<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Wizard;

/** @internal (experimental) The wizard's linkage profile: the YAML when it is sound, otherwise what is wrong with it. */
final readonly class LinkageSuggestion
{
    /** @param list<string> $problems */
    public function __construct(
        public ?string $yaml,
        public array $problems = [],
    ) {}
}
