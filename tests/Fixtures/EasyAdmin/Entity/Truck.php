<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ea_truck')]
class Truck extends Vehicle
{
    public function __construct(
        string $plate,
        #[ORM\Column]
        public string $cargo,
    ) {
        parent::__construct($plate);
    }
}
