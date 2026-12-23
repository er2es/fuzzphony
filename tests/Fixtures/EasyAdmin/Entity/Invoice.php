<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Every user has invoices of their own, and may not know of the others. */
#[ORM\Entity]
#[ORM\Table(name: 'ea_invoice')]
class Invoice
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\Column]
        public string $recipient,
        #[ORM\Column]
        public string $owner,
    ) {}
}
