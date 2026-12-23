<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\SearchMode;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;

/** One of the typed words is enough. */
final class AnyTermsItemCrudController extends ItemListCrudController
{
    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setSearchFields(ItemCrudController::SEARCHED)->setSearchMode(SearchMode::ANY_TERMS);
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters->add(ChoiceFilter::new('brand')->setChoices(['Logi' => 'Logi', 'Keyrox' => 'Keyrox'])->canSelectMultiple());
    }
}
