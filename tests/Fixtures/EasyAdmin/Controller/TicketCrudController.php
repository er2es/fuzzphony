<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Ticket;

/**
 * What is searched depends on who searches.
 *
 * @extends ListCrudController<Ticket>
 */
final class TicketCrudController extends ListCrudController
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Ticket::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setSearchFields($this->isGranted('ROLE_BOSS') ? ['subject', 'internalNote'] : ['subject']);
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('subject');
    }
}
