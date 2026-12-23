<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Supplier;

/**
 * The other kind of the rows of the same table.
 *
 * @extends ListCrudController<Supplier>
 */
final class SupplierCrudController extends ListCrudController
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Supplier::class;
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('name');
    }
}
