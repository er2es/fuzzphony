<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Catalog;
use App\Service\Languages;
use App\Service\SynonymStore;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Fuzzphony;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Edits the synonyms of an index (one list per index, so per language) and tries a word against them.
 * No reindex: Fuzzphony expands them on the query. The list is plain text in the Solr format, so a long
 * one can be pasted in.
 */
final class SynonymsController extends AbstractController
{
    private const int MAX_QUERY = 100;

    /** Index => queries worth trying with the seeded lists. */
    private const array EXAMPLES = [
        'catalog' => ['mice', 'display', 'headset'],
        'lang_en' => ['tv', 'telly', 'laptop'],
        'lang_de' => ['fernseher', 'tv', 'kopfhörer'],
        'lang_fr' => ['télé', 'tv', 'écouteurs'],
        'lang_es' => ['tele', 'televisor', 'auriculares'],
        'lang_hu' => ['tévé', 'televízió', 'fülhallgató'],
        'lang_ja' => ['ヘッドフォン', 'PC', 'ケトル'],
        'lang_zh' => ['滑鼠', '耳麦', '计算机'],
        'lang_ko' => ['헤드셋', '랩톱', '포트'],
    ];

    #[Route('/under-the-hood/synonyms', name: 'synonyms', methods: ['GET', 'POST'])]
    public function __invoke(Request $request, Fuzzphony $fuzzphony, SynonymStore $store, Catalog $catalog, Languages $languages,
        #[Autowire(service: 'limiter.fuzzphony_synonyms')]
        RateLimiterFactoryInterface $limiter,
        // the editor rewrites the search behaviour of every visitor: it follows the editing switch of the demo (DEMO_ALLOW_PLACES; auto = on for a loopback bind)
        #[Autowire('%env(demoflag:DEMO_ALLOW_PLACES)%')] bool $editable = false,
    ): Response {
        $indexes = ['catalog' => 'Catalogue (English)'];
        $codes = [];
        foreach (Languages::LANGUAGES as $code => $language) {
            $indexes[$language['index']] = $language['name'];
            $codes[$language['index']] = $code;
        }
        $index = (string) $request->query->get('index', 'catalog');
        if (!isset($indexes[$index])) {
            throw $this->createNotFoundException(sprintf('Unknown index "%s".', $index));
        }
        $q = mb_substr(trim((string) $request->query->get('q', '')), 0, self::MAX_QUERY);

        $problems = [];
        $saved = false;
        $text = null;
        $flash = $request->hasSession() ? $request->getSession()->getFlashBag() : null;
        if ($request->isMethod('POST')) {
            // The optimistic editor (assets/controllers/optimistic_controller.js) asks for JSON: the same checks and the same write, the outcome is the answer.
            $json = str_contains((string) $request->headers->get('Accept', ''), 'application/json');
            $fail = static fn(array $problems, int $status): JsonResponse => new JsonResponse(['ok' => false, 'error' => implode(' ', $problems), 'problems' => $problems], $status);
            if (!$this->isCsrfTokenValid('synonyms', (string) $request->request->get('_token'))) {
                if ($json) {
                    return $fail(['Invalid token.'], Response::HTTP_FORBIDDEN);
                }
                throw $this->createAccessDeniedException('Invalid token.');
            }
            if (!$editable) {
                $off = 'Editing synonyms is off in this demo (DEMO_ALLOW_PLACES=1 enables it).';

                return $json ? $fail([$off], Response::HTTP_FORBIDDEN) : new Response($off, Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=utf-8']);
            }
            if (!$limiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
                $limited = 'Too many saves: the demo allows a few a minute. Try again in a moment.';
                if ($json) {
                    return $fail([$limited], Response::HTTP_TOO_MANY_REQUESTS);
                }
                $flash?->add('synonyms', ['text' => (string) $request->request->get('body', ''), 'problems' => [$limited]]);

                return $this->redirectToRoute('synonyms', ['index' => $index === 'catalog' ? null : $index, 'q' => $q !== '' ? $q : null], Response::HTTP_SEE_OTHER);
            }
            // Post / redirect / get: the answer to a form is a redirect (Turbo Drive renders no other); the outcome rides in the session for one request
            $text = str_replace("\r\n", "\n", (string) $request->request->get('body', ''));
            $problems = $store->save($fuzzphony, $index, $text);
            if ($json) {
                return $problems === [] ? new JsonResponse(['ok' => true, 'message' => 'Saved. The next search uses the new list.']) : $fail($problems, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $flash?->add('synonyms', ['text' => $text, 'problems' => $problems]);

            return $this->redirectToRoute('synonyms', ['index' => $index === 'catalog' ? null : $index, 'q' => $q !== '' ? $q : null], Response::HTTP_SEE_OTHER);
        }
        if ($request->hasPreviousSession() && $flash !== null && ($outcome = $flash->get('synonyms')) !== []) {
            $text = $outcome[0]['text'];
            $problems = $outcome[0]['problems'];
            $saved = $problems === [];
        }

        $result = $error = null;
        $names = [];
        if ($q !== '') {
            try {
                $result = $fuzzphony->in($index)->asSystem()->query($q)->limit(10)->unlogged()->thresholds(['rescue' => ['correct_when_empty' => false]])->get(); // the page tries a word against the synonym list: a typo is not silently corrected, and trying is not a search to log
            } catch (FuzzphonyException $e) {
                $error = $e->getMessage();
            }
            if ($index === 'catalog') {
                foreach ($catalog->rows($result?->ids() ?? []) as $id => $row) {
                    $names[$id] = $row['name'];
                }
            } else {
                foreach ($languages->products($codes[$index]) as $id => $row) {
                    $names[$id] = $row['name'];
                }
            }
        }

        return $this->render('synonyms.html.twig', [
            'indexes' => $indexes,
            'index' => $index,
            'text' => $text ?? $store->text($index),
            'problems' => $problems,
            'saved' => $saved,
            'q' => $q,
            'result' => $result,
            'names' => $names,
            'error' => $error,
            'examples' => self::EXAMPLES[$index] ?? [],
            'editable' => $editable,
        ]);
    }
}
