<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The public search routes search as the system (no guard, so no Fuzzphony rate limit): a per-address limit here keeps one visitor
 * from using every PHP-FPM child. The answer is a short page, not an exception page.
 */
final readonly class PublicRateLimit
{
    private const array ROUTES = ['search', 'suggest', 'relevance'];

    public function __construct(
        #[Autowire(service: 'limiter.fuzzphony_public')]
        private RateLimiterFactoryInterface $limiter,
    ) {}

    #[AsEventListener(after: RouterListener::class)] // needs the matched _route
    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !in_array($request->attributes->get('_route'), self::ROUTES, true)) {
            return;
        }
        $limit = $this->limiter->create($request->getClientIp() ?? 'unknown')->consume();
        if ($limit->isAccepted()) {
            return;
        }
        $retry = max(1, $limit->getRetryAfter()->getTimestamp() - time());
        $event->setResponse(new Response(
            sprintf("Too many requests: the demo allows a few a second for each address. Try again in %d s.\n", $retry),
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $retry, 'Content-Type' => 'text/plain; charset=utf-8'],
        ));
    }
}
