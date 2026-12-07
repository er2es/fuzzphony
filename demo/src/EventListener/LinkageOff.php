<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Twig\Environment;

/** With DEMO_LINKAGE=0 the /linkage pages answer with one plain "linkage is off in this demo" page (not an error, not empty tables). */
final readonly class LinkageOff
{
    public function __construct(private Environment $twig, #[Autowire('%app.linkage%')] private bool $enabled) {}

    #[AsEventListener(priority: 0)]
    public function __invoke(RequestEvent $event): void
    {
        $route = (string) $event->getRequest()->attributes->get('_route', '');
        if ($this->enabled || !str_starts_with($route, 'linkage')) {
            return;
        }
        $event->setResponse(new Response($this->twig->render('linkage_off.html.twig')));
    }
}
