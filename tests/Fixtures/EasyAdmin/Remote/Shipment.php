<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Remote;

use Doctrine\ORM\Mapping as ORM;

/** Lives behind another database connection than Fuzzphony's. */
#[ORM\Entity]
#[ORM\Table(name: 'ea_shipment')]
class Shipment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\Column]
        public string $destination,
    ) {}
}
