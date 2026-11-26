<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Parse;

/** @internal A parsed person name, all parts in the normalised alphabet. */
final readonly class PersonName
{
    /**
     * @param list<string> $tokens core tokens in written order (titles, suffixes and quoted nicknames removed)
     * @param list<string> $family family-name tokens (a married form lists the married and the birth family, a double name both parts)
     * @param list<string> $given given-name tokens
     * @param list<string> $husband the husband's name of a "Kovács Jánosné" form, married suffix removed
     * @param list<string> $birth birth name (family + given) of a married form that carries it ("Kovácsné Nagy Éva")
     * @param list<string> $titles
     * @param list<string> $nicknames quoted or bracketed nicknames of the probe, not part of $tokens
     */
    public function __construct(
        public array $tokens,
        public array $family,
        public array $given,
        public array $husband = [],
        public array $birth = [],
        public bool $married = false,
        public ?string $generation = null,
        public array $titles = [],
        public array $nicknames = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->tokens === [];
    }
}
