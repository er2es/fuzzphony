<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Parse;

/** @internal A parsed company name: core tokens in written order plus the legal form (canonical, null when absent). */
final readonly class CompanyName
{
    /** @param list<string> $core */
    public function __construct(
        public array $core,
        public ?string $form,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->core === [];
    }

    public function coreText(): string
    {
        return implode(' ', $this->core);
    }
}
