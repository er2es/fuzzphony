<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\LinkageDoctor;
use App\Service\PlaceEffects;
use App\Service\PlaceStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Places (experimental, opt-in): the place gazetteer of the person profile (one file per locale, `fuzzphony.linkage.gazetteer_paths`), listed, edited
 * and tried. The edits follow DEMO_ALLOW_PLACES (off on a public bind), are POSTs with a token, twelve a minute for each client address, and
 * touch only the demo's own place files. Nothing here is a search, so nothing is logged.
 */
final class LinkagePlacesController extends AbstractController
{
    private const int PER_PAGE = 40;
    private const int MAX_TEXT = 100;

    /** Locale => place pairs worth trying (spellings of one place, a city and its district, two cities of a region, two far places). */
    private const array EXAMPLES = [
        'hu' => [['Pozsony', 'Bratislava'], ['Bp.', 'Budapest XI. ker.'], ['Kolozsvár', 'Cluj-Napoca'], ['Budapest', 'Szentendre'], ['Debrecen', 'Pécs']],
        'en' => [['Vienna', 'Wien'], ['Cologne', 'Koeln'], ['Florence', 'Firenze'], ['Leeds', 'Bradford'], ['Brooklyn', 'New York City'], ['Leeds', 'Houston']],
    ];

    #[Route('/linkage/places', name: 'linkage_places', methods: ['GET'])]
    public function __invoke(Request $request, PlaceStore $store, PlaceEffects $effects, LinkageDoctor $doctor): Response
    {
        $locale = (string) $request->query->get('locale', 'hu');
        if (!isset(PlaceStore::LOCALES[$locale])) {
            throw $this->createNotFoundException('Unknown locale.');
        }
        $store->seed();
        $q = mb_substr(trim((string) $request->query->get('q', '')), 0, self::MAX_TEXT);
        $rows = [];
        foreach ($store->rows($locale) as $i => $row) {
            $rows[$i + 1] = $row;
        }
        $every = $rows;
        $total = count($rows);
        if ($q !== '') {
            $needle = mb_strtolower($q);
            $rows = array_filter($rows, static fn(array $r): bool => str_contains(mb_strtolower($r['id'] . ' ' . $r['name'] . ' ' . $r['parent']), $needle));
        }
        $pages = max(1, (int) ceil(count($rows) / self::PER_PAGE));
        $page = clamp($request->query->getInt('page', 1), 1, $pages); // PHP 8.6
        $shown = array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE, true);
        // what the bare rows hide: the other names of the same id (the same place) and the name of the containing place
        $names = [];
        foreach ($every as $line => $r) {
            $names[$r['id']][$line] = $r['name'] . ' (' . $r['kind'] . ')';
        }
        $canonical = [];
        foreach ($every as $r) {
            $canonical[$r['id']] ??= $r['name'];
            if ($r['kind'] === 'canonical') {
                $canonical[$r['id']] = $r['name'];
            }
        }
        $also = [];
        foreach ($shown as $line => $r) {
            $also[$line] = array_values(array_diff_key($names[$r['id']] ?? [], [$line => true]));
        }
        $edit = $request->query->getInt('edit');
        $a = mb_substr(trim((string) $request->query->get('a', '')), 0, self::MAX_TEXT);
        $b = mb_substr(trim((string) $request->query->get('b', '')), 0, self::MAX_TEXT);
        $session = $request->getSession();
        $infos = [];
        foreach (array_keys(PlaceStore::LOCALES) as $l) {
            $infos[$l] = $store->gazetteer($l);
        }
        $gazetteer = $infos[$locale];
        $all = array_filter(array_map(static fn(?array $i): string => $i['fingerprint'] ?? '', $infos));

        return $this->render('linkage_places.html.twig', [
            'allowed' => $store->allowed(), 'locales' => PlaceStore::LOCALES, 'locale' => $locale, 'q' => $q,
            'rows' => $shown, 'also' => $also, 'canonical' => $canonical, 'total' => $total, 'matching' => count($rows), 'page' => $page, 'pages' => $pages,
            'edit' => $edit > 0 && isset($every[$edit]) ? $every[$edit] + ['line' => $edit] : null,
            'kinds' => PlaceStore::KINDS,
            'warnings' => $gazetteer['warnings'] ?? [], 'problems' => $gazetteer['problems'] ?? [], 'fingerprint' => ($gazetteer['fingerprint'] ?? '') ?: null, 'fingerprints' => $all,
            'examples' => self::EXAMPLES[$locale], 'a' => $a, 'b' => $b,
            'compared' => $a !== '' && $b !== '' ? ($store->compare([[$a, $b]])[0] ?? null) : null,
            'effects' => $effects->register(), 'doctor' => array_values(array_filter($doctor->lines(), static fn(string $l): bool => stripos($l, 'gazetteer') !== false)),
            'flash' => $session->getFlashBag()->get('places'),
        ]);
    }

    #[Route('/linkage/places/edit', name: 'linkage_places_edit', methods: ['POST'])]
    public function edit(
        Request $request,
        PlaceStore $store,
        #[Autowire(service: 'limiter.fuzzphony_places')]
        RateLimiterFactoryInterface $limiter,
    ): Response {
        // The optimistic page (assets/controllers/optimistic_controller.js) asks for JSON: the same checks and the same writes, but the outcome is the answer, not a flash and a redirect.
        $json = str_contains((string) $request->headers->get('Accept', ''), 'application/json');
        $fail = static fn(string $message, int $status): JsonResponse => new JsonResponse(['ok' => false, 'error' => $message], $status);
        if (!$this->isCsrfTokenValid('places', (string) $request->request->get('_token'))) {
            if ($json) {
                return $fail('Invalid token.', Response::HTTP_FORBIDDEN);
            }
            throw $this->createAccessDeniedException('Invalid token.');
        }
        $locale = (string) $request->request->get('locale', '');
        $back = fn(array $query = []): Response => $this->redirectToRoute('linkage_places', ['locale' => $locale] + $query, Response::HTTP_SEE_OTHER);
        if (!isset(PlaceStore::LOCALES[$locale])) {
            return $json ? $fail('Unknown locale.', Response::HTTP_BAD_REQUEST) : new Response('Unknown locale.', Response::HTTP_BAD_REQUEST, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        if (!$store->allowed()) {
            $off = 'Editing places is off in this demo (DEMO_ALLOW_PLACES=1 enables it).';

            return $json ? $fail($off, Response::HTTP_FORBIDDEN) : new Response($off, Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $flash = $request->getSession()->getFlashBag();
        if (!$limiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            $limited = 'Too many changes: the demo allows a few a minute. Try again in a moment.';
            if ($json) {
                return $fail($limited, Response::HTTP_TOO_MANY_REQUESTS);
            }
            $flash->add('places', $limited);

            return $back();
        }
        $action = (string) $request->request->get('action', '');
        $line = (int) $request->request->get('line', 0);
        $store->seed();
        $before = $this->fingerprint($store);
        $problems = match ($action) {
            'save' => $store->save($locale, $line > 0 ? $line : null, $request->request->all(), $line > 0 ? (string) $request->request->get('expect', '') : null),
            'delete' => $line > 0 ? $store->delete($locale, $line, (string) $request->request->get('expect', '')) : ['There is no such row.'],
            'reset' => $store->reset($locale),
            default => ['Unknown action.'],
        };
        if ($problems !== []) {
            $message = 'Not saved: ' . implode(' ', array_slice($problems, 0, 5));
            if ($json) {
                return $fail($message, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $flash->add('places', $message);

            return $back($line > 0 ? ['edit' => $line] : []);
        }
        $message = match ($action) {
            'delete' => 'Row deleted.', 'reset' => 'The shipped sample is back.', default => $line > 0 ? 'Row saved.' : 'Row added.',
        } . ($before === $this->fingerprint($store) ? ' The gazetteer is the same as before (same fingerprint).' : ' The gazetteer fingerprint changed: re-train the person profile (below).');
        if ($json) {
            // `line`: where the row is now (an added row is the last one), so the page can undo an add with a delete
            return new JsonResponse(['ok' => true, 'message' => $message, 'line' => $action === 'delete' ? 0 : ($line > 0 ? $line : count($store->rows($locale)))]);
        }
        $flash->add('places', $message);

        return $back();
    }

    private function fingerprint(PlaceStore $store): string
    {
        return implode('|', array_map(static fn(string $l): string => $store->gazetteer($l)['fingerprint'] ?? '', array_keys(PlaceStore::LOCALES)));
    }
}
