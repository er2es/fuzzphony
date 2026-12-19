<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\CspNonce;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/** The Content-Security-Policy of every answer of the app (nginx adds the other security headers; a nonce has to come from PHP). */
final readonly class ContentSecurityPolicy
{
    public function __construct(private CspNonce $nonce) {}

    #[AsEventListener]
    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || $event->getResponse()->headers->has('Content-Security-Policy')) {
            return;
        }
        $event->getResponse()->headers->set('Content-Security-Policy', $this->nonce->policy());
    }
}
