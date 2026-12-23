<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use Fuzzphony\Tests\Fixtures\EasyAdmin\ItemVoter;

/** Every row is asked for its permission, after the query. */
final class VotedItemCrudController extends ItemListCrudController
{
    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setSearchFields(['productName'])->setEntityPermission(ItemVoter::SEE);
    }
}
