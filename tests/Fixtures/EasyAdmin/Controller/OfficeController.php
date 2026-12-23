<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;

/** A second dashboard that sets the search fields of all its lists itself. */
#[AdminDashboard(routePath: '/office', routeName: 'office', allowedControllers: [ReviewCrudController::class])]
final class OfficeController extends AbstractDashboardController
{
    #[\Override]
    public function configureCrud(): Crud
    {
        return parent::configureCrud()->setSearchFields(['comment', 'item.productName']);
    }
}
