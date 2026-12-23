<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Its search fields depend on the role of the user. */
#[ORM\Entity]
#[ORM\Table(name: 'ea_ticket')]
class Ticket
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\Column]
        public string $subject,
        #[ORM\Column(type: 'text')]
        public string $internalNote,
    ) {}
}
