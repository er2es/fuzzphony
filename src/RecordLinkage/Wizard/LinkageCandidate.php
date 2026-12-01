<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Wizard;

use Fuzzphony\RecordLinkage\Definition\Comparator;

/** @internal (experimental) One comparator the wizard proposes for a field of the index. */
final readonly class LinkageCandidate
{
    public function __construct(
        public string $field,
        /** One of the Comparator::TYPES. */
        public string $comparator,
        public ?string $scheme = null,
        public ?string $alsoAgainst = null,
    ) {}

    /** The value of the `compare:` entry as a flow-style YAML scalar or map. */
    public function yaml(): string
    {
        return match (true) {
            $this->comparator === Comparator::IDENTIFIER => sprintf('{ comparator: identifier, scheme: %s }', LinkageSuggester::scalar($this->scheme ?? 'generic')),
            $this->alsoAgainst !== null => sprintf('{ comparator: %s, also_against: %s }', $this->comparator, LinkageSuggester::scalar($this->alsoAgainst)),
            default => $this->comparator,
        };
    }

    /** @return array<string, string>|string the same value as the config the profile loader reads */
    public function config(): array|string
    {
        return match (true) {
            $this->comparator === Comparator::IDENTIFIER => ['comparator' => 'identifier', 'scheme' => $this->scheme ?? 'generic'],
            $this->alsoAgainst !== null => ['comparator' => $this->comparator, 'also_against' => $this->alsoAgainst],
            default => $this->comparator,
        };
    }
}
