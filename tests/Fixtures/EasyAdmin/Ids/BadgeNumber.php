<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Ids;

final readonly class BadgeNumber implements \Stringable
{
    public function __construct(public int $number) {}

    #[\Override]
    public function __toString(): string
    {
        return (string) $this->number;
    }
}
