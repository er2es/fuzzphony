<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Entity;

use Doctrine\ORM\Mapping as ORM;

/** The property has a harmless name; what it belongs to says that it is a secret. */
#[ORM\Entity]
#[ORM\Table(name: 'ea_api_token')]
class ApiToken
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\Column]
        public string $value,
    ) {}
}
