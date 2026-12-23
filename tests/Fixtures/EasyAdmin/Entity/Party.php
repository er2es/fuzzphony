<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Inheritance in one table. */
#[ORM\Entity]
#[ORM\Table(name: 'ea_party')]
#[ORM\InheritanceType('SINGLE_TABLE')]
#[ORM\DiscriminatorColumn(name: 'kind')]
#[ORM\DiscriminatorMap(['customer' => Customer::class, 'supplier' => Supplier::class])]
abstract class Party
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\Column]
        public string $name,
    ) {}
}
