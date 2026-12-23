<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Customer extends Party
{
    public function __construct(
        string $name,
        #[ORM\Column(nullable: true)]
        public ?string $loyaltyLevel = null,
    ) {
        parent::__construct($name);
    }
}
