<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\DemoUser;
use Fuzzphony\Core\Analytics\LoggedSearch;
use Fuzzphony\Core\Analytics\RecordStatus;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Fuzzphony;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What was searched in the catalogue during the last seven days, and who searched what (the latest searches of the catalogue
 * and the intranet notes), from the search log (fuzzphony.search_log).
 */
final class AnalyticsController extends AbstractController
{
    /** The indexes whose log the "Who searched what" list shows: `catalog` is searched by anybody, `intranet` by the Security page's viewers. */
    private const array INDEXES = ['catalog', 'intranet'];

    /** The indexes of the opt-in record linkage (a lookup is logged as a search of its profile's index); the "Linkage" filter value stands for both. */
    private const array LINKAGE_INDEXES = ['lk_people', 'lk_companies', 'lk_tenant_people'];
    private const int RECENT = 20;

    /** A search counts at most this many matches (the default `limits.candidates`): a total at the cap is shown as "2,000+". */
    private const int CAP = 2000;

    #[Route('/under-the-hood/analytics', name: 'analytics')]
    public function analytics(Request $request, Fuzzphony $fuzzphony, #[Autowire('%app.linkage%')] bool $linkage, #[Autowire('%env(demoflag:DEMO_ALLOW_ANALYTICS)%')] bool $recentAllowed = false): Response
    {
        $from = new \DateTimeImmutable('-7 days');
        $top = $zero = [];
        $error = false;
        // The log queries are the slow part of the page (they grow with the log): the page shell comes first with a skeleton, and a lazy Turbo Frame asks
        // for the same address again to fill it. ?inline=1 (the link in <noscript>) renders everything in one go, for a browser without JavaScript.
        $pending = !$request->query->has('inline') && $request->headers->get('Turbo-Frame') !== 'analytics-data';

        try {
            if (!$pending) {
                $top = $fuzzphony->analytics()->topQueries('catalog', $from, null, 15);
                $zero = $fuzzphony->analytics()->zeroResultQueries('catalog', $from, null, 15);
            }
        } catch (FuzzphonyException $e) {
            // A demo database from before 0.9 has no search log table: say how to create it instead of failing. Any other failure
            // (the database is down, a statement timed out) is not the visitor's database being old: it is the error page.
            $error = self::schemaIsOld($e) ? true : throw $e;
        }

        // The filters of the list are links (?index=&who=&status=); anything that is not on the lists falls back to "all".
        $viewers = ['anonymous' => 'Anonymous', '(system)' => 'System'] + array_map(static fn(DemoUser $u): string => $u->name, DemoUser::all());
        $index = $this->choice($request, 'index', [...self::INDEXES, ...($linkage ? ['linkage'] : [])]);
        $who = $this->choice($request, 'who', array_keys($viewers));
        $status = $this->choice($request, 'status', array_map(static fn(RecordStatus $s): string => $s->value, RecordStatus::cases()));

        $recent = [];
        $recentError = false;
        // the list shows every visitor's text and masked address: on a public bind it follows DEMO_ALLOW_ANALYTICS (auto: off on a public bind)
        if (!$pending && !$error && $recentAllowed) {
            try {
                $recent = $this->recent($fuzzphony, $from, $index, $who, $status, $linkage);
            } catch (FuzzphonyException $e) {
                // A demo database from before 0.9.6 has no actor_ip column: the same hint as above.
                $recentError = self::schemaIsOld($e) ? true : throw $e;
            }
        }

        return $this->render('analytics.html.twig', [
            'pending' => $pending,
            'top' => $top,
            'zero' => $zero,
            'error' => $error,
            'recent' => $recent,
            'recentError' => $recentError,
            'recentAllowed' => $recentAllowed,
            'filters' => [
                'index' => ['all' => 'All', 'catalog' => 'Catalogue', 'intranet' => 'Intranet'] + ($linkage ? ['linkage' => 'Linkage'] : []),
                'who' => ['all' => 'Everyone'] + $viewers,
                'status' => ['all' => 'All', 'ok' => 'Answered', 'denied' => 'Denied', 'rate_limited' => 'Rate limited'],
            ],
            'chosen' => ['index' => $index ?? 'all', 'who' => $who ?? 'all', 'status' => $status ?? 'all'],
            'userNames' => array_map(static fn(DemoUser $u): string => $u->name, DemoUser::all()),
            'companies' => DemoUser::COMPANIES,
            'limit' => self::RECENT,
            'cap' => self::CAP,
        ]);
    }

    /** SQLSTATE 42P01 (undefined table) or 42703 (undefined column) somewhere in the chain of causes: the log table or a column of it is missing. */
    private static function schemaIsOld(\Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            $state = match (true) {
                method_exists($e, 'getSQLState') => $e->getSQLState(),
                $e instanceof \PDOException => is_array($e->errorInfo) ? ($e->errorInfo[0] ?? null) : null,
                default => null,
            };
            if (in_array($state, ['42P01', '42703'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The newest searches of the chosen index (or of both), newest first. The list is a showcase for every viewer, so it reads across
     * the tenants: the `intranet` index is tenant-scoped, and a report over a tenant-scoped index must say `allTenants: true`
     * on purpose. A real application would put this page behind an operator role (docs/analytics.md, "Privacy").
     *
     * @return list<LoggedSearch>
     */
    private function recent(Fuzzphony $fuzzphony, \DateTimeImmutable $from, ?string $index, ?string $who, ?string $status, bool $linkage): array
    {
        $rows = [];
        foreach ($index === 'linkage' ? self::LINKAGE_INDEXES : ($index !== null ? [$index] : [...self::INDEXES, ...($linkage ? self::LINKAGE_INDEXES : [])]) as $name) {
            $rows = [...$rows, ...$fuzzphony->analytics()->recentSearches(
                $name,
                $from,
                limit: self::RECENT,
                allTenants: true,
                user: $who !== null && $who !== 'anonymous' ? $who : null,
                anonymousOnly: $who === 'anonymous',
                status: $status !== null ? RecordStatus::from($status) : null,
            )];
        }
        // each list is newest first already; the sort is stable, so two searches of one second keep their order
        usort($rows, static fn(LoggedSearch $a, LoggedSearch $b): int => $b->at <=> $a->at);

        return array_slice($rows, 0, self::RECENT);
    }

    /**
     * @param list<string> $allowed
     *
     * @return string|null the value of the query parameter when it is one of $allowed ("all" and anything else is null: no filter)
     */
    private function choice(Request $request, string $name, array $allowed): ?string
    {
        $value = (string) $request->query->get($name, 'all');

        return in_array($value, $allowed, true) ? $value : null;
    }
}
