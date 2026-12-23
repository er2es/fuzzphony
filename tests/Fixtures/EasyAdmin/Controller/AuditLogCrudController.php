<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\AuditLog;

/**
 * The search is switched off.
 *
 * @extends ListCrudController<AuditLog>
 */
final class AuditLogCrudController extends ListCrudController
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return AuditLog::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setSearchFields(null);
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('message');
    }
}
