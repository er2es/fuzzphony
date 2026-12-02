<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Linkage;
use App\Service\LinkageProcessing;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** How the linkage data of this stack was processed: training and dedupe per profile, from what the run stored (see LinkageProcessing). */
final class LinkageProcessingController extends AbstractController
{
    #[Route('/linkage/processing', name: 'linkage_processing')]
    public function __invoke(LinkageProcessing $processing): Response
    {
        return $this->render('linkage_processing.html.twig', ['profiles' => $processing->report(), 'fields' => ['person' => Linkage::fields('person'), 'company' => Linkage::fields('company')]]);
    }
}
