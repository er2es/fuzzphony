<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Ids;

use Doctrine\ORM\Mapping as ORM;

/** The id is an object of the application, an integer in the database. */
#[ORM\Entity]
#[ORM\Table(name: 'ea_badge')]
class Badge
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'badge_number')]
        public BadgeNumber $id,
        #[ORM\Column]
        public string $holder,
    ) {}
}
