<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Item;

/**
 * The items in alphabetical order. Every subclass searches them in its own way.
 *
 * @extends ListCrudController<Item>
 */
abstract class ItemListCrudController extends ListCrudController
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Item::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setDefaultSort(['productName' => 'ASC']);
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('productName');
        yield IntegerField::new('price');
    }
}
