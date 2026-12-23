<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Its controller needs the current request to tell its search fields. */
#[ORM\Entity]
#[ORM\Table(name: 'ea_memo')]
class Memo
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    /** @param list<string> $keywords */
    public function __construct(
        #[ORM\Column]
        public string $title,
        #[ORM\Column(type: 'simple_array', nullable: true)]
        public array $keywords = [],
        #[ORM\Column]
        public string $author = '',
    ) {}
}
