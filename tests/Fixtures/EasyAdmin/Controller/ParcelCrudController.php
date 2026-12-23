<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Ids\Parcel;

/**
 * The id is a ULID.
 *
 * @extends ListCrudController<Parcel>
 */
final class ParcelCrudController extends ListCrudController
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Parcel::class;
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
