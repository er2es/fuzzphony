<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NullFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NumericFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Item;

/** The usual admin of an entity: search over associations of every kind, filters and forms. */
final class ItemCrudController extends ItemListCrudController
{
    /** Text, code, long text, numbers, and paths through to-one and to-many associations. */
    public const array SEARCHED = ['id', 'productName', 'sku', 'details', 'price', 'family.name', 'family.parent.name', 'tags.label', 'reviews.comment'];

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setSearchFields(self::SEARCHED);
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        return $actions;
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield from parent::configureFields($pageName);
        yield TextField::new('sku')->hideOnIndex();
        yield TextareaField::new('details')->hideOnIndex();
        yield AssociationField::new('family')->hideOnIndex()->autocomplete();
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(TextFilter::new('sku'))
            ->add(BooleanFilter::new('active'))
            ->add(NumericFilter::new('price'))
            ->add(DateTimeFilter::new('addedAt'))
            ->add(EntityFilter::new('family'))
            ->add(ChoiceFilter::new('status')->setChoices(['Live' => 'live', 'Draft' => 'draft']))
            ->add(NullFilter::new('brand')->setChoiceLabels('No brand', 'Any brand'));
    }

    #[\Override]
    public function createEntity(string $entityFqcn): Item
    {
        return new Item('', '');
    }
}
