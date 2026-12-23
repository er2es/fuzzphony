<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin;

use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Event\AfterEntitySearchEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Code of the application around and inside a search. A request turns on what it needs (`?app=not_deleted`), so one kernel
 * serves every case.
 */
final readonly class ApplicationListener
{
    public function __construct(private RequestStack $requests, private EntityManagerInterface $em) {}

    /** `not_deleted`: a soft delete (or tenant) filter for the whole request. `transaction`: one transaction around it. */
    #[AsEventListener]
    public function onRequest(RequestEvent $event): void
    {
        $app = $event->getRequest()->query->get('app');
        if ($app === 'not_deleted') {
            $this->em->getFilters()->enable('not_deleted');
        } elseif ($this->em->getFilters()->isEnabled('not_deleted')) {
            $this->em->getFilters()->disable('not_deleted');
        }
        if ($app === 'transaction') {
            $this->em->beginTransaction();
        }
    }

    #[AsEventListener]
    public function onResponse(ResponseEvent $event): void
    {
        if ($event->getRequest()->query->get('app') === 'transaction') {
            $this->em->commit();
        }
    }

    #[AsEventListener(priority: 1000)]
    public function early(AfterEntitySearchEvent $event): void
    {
        $this->change($event, 'early');
    }

    #[AsEventListener(priority: -1000)]
    public function late(AfterEntitySearchEvent $event): void
    {
        $this->change($event, 'late');
    }

    /** `early_narrow`, `late_narrow`: only cheap rows. `early_widen`, `late_widen`: one more row, whatever was typed. */
    private function change(AfterEntitySearchEvent $event, string $when): void
    {
        $app = $this->requests->getMainRequest()?->query->get('app');
        if ($app === $when . '_narrow') {
            $event->getQueryBuilder()->andWhere('entity.price < :app_limit')->setParameter('app_limit', 50);
        } elseif ($app === $when . '_widen') {
            $event->getQueryBuilder()->orWhere('entity.sku = :app_sku')->setParameter('app_sku', 'PIN-1');
        }
    }
}
