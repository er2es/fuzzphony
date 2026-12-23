<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Memo;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The configuration cannot be read without a request, so not in the console.
 *
 * @extends ListCrudController<Memo>
 */
final class MemoCrudController extends ListCrudController
{
    public function __construct(private readonly RequestStack $requests) {}

    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Memo::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        $request = $this->requests->getCurrentRequest() ?? throw new \LogicException('There is no request.');

        return parent::configureCrud($crud)->setSearchFields($request->query->has('titles') ? ['title'] : ['title', 'keywords']);
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('title');
    }
}
