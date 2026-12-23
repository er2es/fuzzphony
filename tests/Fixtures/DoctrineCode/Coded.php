<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\DoctrineCode;

use Doctrine\ORM\Mapping as ORM;

/** An entity whose id is any text. */
#[ORM\Entity]
#[ORM\Table(name: 'fz_coded')]
class Coded
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'text')]
        public string $code,
    ) {}
}
