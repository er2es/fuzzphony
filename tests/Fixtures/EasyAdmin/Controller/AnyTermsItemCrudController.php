<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\SearchMode;

/** One of the typed words is enough. */
final class AnyTermsItemCrudController extends ItemListCrudController
{
    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setSearchFields(ItemCrudController::SEARCHED)->setSearchMode(SearchMode::ANY_TERMS);
    }
}
