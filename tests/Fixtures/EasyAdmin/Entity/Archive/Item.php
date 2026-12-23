<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Archive;

use Doctrine\ORM\Mapping as ORM;

/** The same short name as the other Item. */
#[ORM\Entity]
#[ORM\Table(name: 'ea_archived_item')]
class Item
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\Column]
        public string $title,
    ) {}
}
