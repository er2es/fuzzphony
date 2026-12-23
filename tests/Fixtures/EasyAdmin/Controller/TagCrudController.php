<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Tag;

/**
 * A table named like a word of SQL, with a UUID as the id.
 *
 * @extends ListCrudController<Tag>
 */
final class TagCrudController extends ListCrudController
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Tag::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setSearchFields(['id', 'label']);
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('label');
    }
}
