<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Ids;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/** Its id and one more column are objects of symfony/uid. */
#[ORM\Entity]
#[ORM\Table(name: 'ea_parcel')]
class Parcel
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $id,
        #[ORM\Column(type: 'uuid')]
        public Uuid $reference,
        #[ORM\Column]
        public string $label,
    ) {}
}
