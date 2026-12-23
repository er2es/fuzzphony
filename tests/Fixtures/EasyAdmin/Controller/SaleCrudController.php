<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Sale;

/**
 * Nothing but numbers to search in.
 *
 * @extends ListCrudController<Sale>
 */
final class SaleCrudController extends ListCrudController
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Sale::class;
    }
}
