<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Its search fields are not configured: EasyAdmin searches every property. */
#[ORM\Entity]
#[ORM\Table(name: 'ea_family')]
class Family
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\Column]
        public string $name,
        #[ORM\ManyToOne]
        public ?Family $parent = null,
        #[ORM\Column]
        public string $apiToken = 'tok-quicksilver',
        #[ORM\Column]
        public bool $deleted = false,
    ) {}

    #[\Override]
    public function __toString(): string
    {
        return $this->name;
    }
}
