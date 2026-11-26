<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\DoctrineComposite;

use Doctrine\ORM\Mapping as ORM;
use Fuzzphony\Core\Attribute\Searchable;
use Fuzzphony\Core\Attribute\SearchField;
use Fuzzphony\Core\Definition\SyncMode;

/** A composite identifier of two fields, a string and an int: parts `(tenant, no)`. */
#[ORM\Entity]
#[ORM\Table(name: 'fz_cc_part')]
#[Searchable(sync: SyncMode::Orm, language: 'english', unaccent: false)]
class Part
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'string', length: 100)]
        public string $tenant,
        #[ORM\Id]
        #[ORM\Column(name: 'no', type: 'integer')]
        public int $no,
        #[ORM\Column(type: 'text')]
        #[SearchField('A')]
        public string $label,
    ) {}
}
