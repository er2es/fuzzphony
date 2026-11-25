<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures;

use Fuzzphony\Core\Attribute\Searchable;
use Fuzzphony\Core\Attribute\SearchField;

/** An order line identified by (order_id, line_no): the attribute form of a composite id. */
#[Searchable(table: 'order_line', id: ['order_id' => 'int', 'line_no' => 'int'])]
final class CompositeOrderLine
{
    #[SearchField('A', fuzzy: true)]
    public string $description;
}
