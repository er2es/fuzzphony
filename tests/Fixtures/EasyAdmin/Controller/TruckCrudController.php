<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Truck;

/**
 * The text is spread over two tables.
 *
 * @extends ListCrudController<Truck>
 */
final class TruckCrudController extends ListCrudController
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Truck::class;
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('cargo');
    }
}
