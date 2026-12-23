<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Depot;

/**
 * Searched in an embedded object.
 *
 * @extends ListCrudController<Depot>
 */
final class DepotCrudController extends ListCrudController
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Depot::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setSearchFields(['name', 'address.city', 'address.zip']);
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('name');
    }
}
