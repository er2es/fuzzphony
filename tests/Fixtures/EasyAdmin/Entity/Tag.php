<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A reserved word as the table name, and an id that is a UUID. */
#[ORM\Entity]
#[ORM\Table(name: '`order`')]
class Tag
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public string $id,
        #[ORM\Column(name: '`labelText`')]
        public string $label,
        #[ORM\Column]
        public bool $deleted = false,
    ) {}
}
