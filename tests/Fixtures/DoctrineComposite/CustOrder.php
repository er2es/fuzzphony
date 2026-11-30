<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\DoctrineComposite;

use Doctrine\ORM\Mapping as ORM;

/** The parent of OrderLine: its id is the association part of OrderLine's composite identifier. */
#[ORM\Entity]
#[ORM\Table(name: 'fz_cc_order')]
class CustOrder
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'integer')]
        public int $id,
    ) {}
}
