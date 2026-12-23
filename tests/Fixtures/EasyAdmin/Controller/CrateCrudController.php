<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Ids\Crate;

/**
 * The id is a UUID, as an object.
 *
 * @extends ListCrudController<Crate>
 */
final class CrateCrudController extends ListCrudController
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Crate::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setDefaultSort(['label' => 'ASC']);
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('label');
    }
}
