<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Login;

/**
 * It names every secret as a search field.
 *
 * @extends ListCrudController<Login>
 */
final class LoginCrudController extends ListCrudController
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Login::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setSearchFields([
            'id', 'name', 'email', 'shippingNote', 'spinner', 'hotplate',
            'apiToken.value', 'password', 'pwd', 'passphrase', 'credentials', 'accessKey', 'recoveryCode', 'pin', 'cvv', 'otp',
        ]);
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('name');
    }
}
