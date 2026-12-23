<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Entity;

use Doctrine\ORM\Mapping as ORM;

/** The id is a text the user types. */
#[ORM\Entity]
#[ORM\Table(name: 'ea_voucher')]
class Voucher
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public string $code,
        #[ORM\Column]
        public string $title,
    ) {}
}
