<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\StockLevel;

/**
 * EasyAdmin itself refuses an entity with two id columns.
 *
 * @extends ListCrudController<StockLevel>
 */
final class StockLevelCrudController extends ListCrudController
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return StockLevel::class;
    }
}
