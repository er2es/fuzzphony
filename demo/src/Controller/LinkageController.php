<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class LinkageController extends AbstractController
{
    #[Route('/linkage', name: 'linkage')]
    public function __invoke(): Response
    {
        return $this->render('linkage.html.twig');
    }
}
