<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\UiLocale;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/** Sets the interface language of the request (App\Service\UiLocale) and tells caches the answer depends on it. */
final class UiLocaleListener
{
    #[AsEventListener(priority: 100)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $param = $request->query->get('lang');
        $request->setLocale(UiLocale::resolve(\is_string($param) ? $param : null, $request->headers->get('Accept-Language')));
    }

    #[AsEventListener]
    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $response = $event->getResponse();
        $response->headers->set('Vary', 'Accept-Language', false);
        $response->headers->set('Content-Language', $event->getRequest()->getLocale());
    }
}
