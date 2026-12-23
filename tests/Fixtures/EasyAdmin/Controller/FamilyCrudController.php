<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Family;

/**
 * No search field configured: every property of the entity is searched.
 *
 * @extends ListCrudController<Family>
 */
final class FamilyCrudController extends ListCrudController
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Family::class;
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('name');
    }
}
