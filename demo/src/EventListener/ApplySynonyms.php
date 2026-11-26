<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\SynonymStore;
use Fuzzphony\Core\Fuzzphony;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/** Every request that can search starts with the synonyms the demo keeps in its database (see SynonymStore). */
final readonly class ApplySynonyms
{
    /** Pages that never search: they would pay a connection, the registry and a query for nothing. */
    public const array NO_SEARCH_ROUTES = [
        'analytics', 'doctor', 'observability', 'benchmark', 'benchmark_row', 'erp_sync', 'erp_sync_status',
    ];

    public function __construct(private SynonymStore $store, private Fuzzphony $fuzzphony) {}

    #[AsEventListener]
    public function __invoke(RequestEvent $event): void
    {
        if ($event->isMainRequest() && !in_array($event->getRequest()->attributes->get('_route'), self::NO_SEARCH_ROUTES, true)) {
            $this->store->apply($this->fuzzphony);
        }
    }
}
