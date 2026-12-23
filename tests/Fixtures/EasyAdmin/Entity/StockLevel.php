<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Two columns are the id: EasyAdmin has no list for it. */
#[ORM\Entity]
#[ORM\Table(name: 'ea_stock_level')]
class StockLevel
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $depot,
        #[ORM\Id]
        #[ORM\Column]
        public int $item,
        #[ORM\Column]
        public string $remark,
    ) {}
}
