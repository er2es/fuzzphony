<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** The demo's own style guide: the design tokens and every component, in the light and the dark scheme side by side (linked from the footer, not the navigation). */
final class StyleguideController extends AbstractController
{
    #[Route('/styleguide', name: 'styleguide', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('styleguide.html.twig');
    }
}
