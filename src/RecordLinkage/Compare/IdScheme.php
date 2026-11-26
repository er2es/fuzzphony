<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

/** @internal One identifier scheme: how to normalise a written id, whether it is well formed (checksum included) and its comparable core. */
final readonly class IdScheme
{
    /**
     * @param \Closure(string): string $normalize digits/letters only, uppercased
     * @param \Closure(string): bool $validate takes a normalised id
     * @param \Closure(string): ?string $core takes a normalised id
     */
    public function __construct(
        public string $name,
        private \Closure $normalize,
        private \Closure $validate,
        private \Closure $core,
    ) {
    }

    public function normalize(string $raw): string
    {
        return ($this->normalize)($raw);
    }

    public function isValid(string $normalized): bool
    {
        return ($this->validate)($normalized);
    }

    public function core(string $normalized): ?string
    {
        return ($this->core)($normalized);
    }
}
