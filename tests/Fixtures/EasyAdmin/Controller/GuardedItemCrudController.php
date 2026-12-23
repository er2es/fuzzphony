<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/** The two notes and the family are for the boss alone. */
final class GuardedItemCrudController extends ItemListCrudController
{
    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setSearchFields(['productName', 'purchaseNote', 'secretNote', 'family.name']);
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield from parent::configureFields($pageName);
        yield TextField::new('purchaseNote')->setPermission('ROLE_BOSS');
        yield TextField::new('secretNote')->setPermission('ROLE_BOSS');
        yield AssociationField::new('family')->setPermission('ROLE_BOSS');
    }
}
