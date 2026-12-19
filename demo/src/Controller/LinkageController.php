<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class LinkageController extends AbstractController
{
    #[Route('/linkage', name: 'linkage')]
    public function __invoke(Request $request): Response
    {
        // The register-wide views (clusters, review, quality, privacy) scan the whole linkage data: the page shell comes first with a skeleton and a lazy
        // Turbo Frame asks for the same address again (?inline=1: no JavaScript). The lookup is the page's own live component and stays as it is.
        $pending = \in_array($request->query->get('view'), ['clusters', 'review', 'quality', 'privacy'], true) && !$request->query->has('inline') && $request->headers->get('Turbo-Frame') !== 'linkage-data';

        return $this->render('linkage.html.twig', ['pending' => $pending]);
    }
}
