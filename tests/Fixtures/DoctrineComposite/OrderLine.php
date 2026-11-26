<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\DoctrineComposite;

use Doctrine\ORM\Mapping as ORM;
use Fuzzphony\Core\Attribute\Searchable;
use Fuzzphony\Core\Attribute\SearchField;
use Fuzzphony\Core\Definition\SyncMode;

/** A composite identifier of an association (one join column) and a field: parts `(order_id, line_no)`. */
#[ORM\Entity]
#[ORM\Table(name: 'fz_cc_order_line')]
#[Searchable(sync: SyncMode::Orm, language: 'english', unaccent: false)]
class OrderLine
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: CustOrder::class)]
        #[ORM\JoinColumn(name: 'order_id', nullable: false)]
        public CustOrder $order,
        #[ORM\Id]
        #[ORM\Column(name: 'line_no', type: 'integer')]
        public int $lineNo,
        #[ORM\Column(type: 'text')]
        #[SearchField('A', fuzzy: true)]
        public string $name,
    ) {}
}
