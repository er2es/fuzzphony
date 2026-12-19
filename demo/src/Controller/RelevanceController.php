<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Catalog;
use App\Service\Examples;
use App\Service\MatchReason;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Search\SearchResult;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Relevance: what 0.7 changed in matching quality, on the catalogue. One query, searched with the typo
 * tolerance that depends on the word's length (the default) and with a flat 0.3 (what 0.6 did), then what
 * the synonyms of the catalogue and the vocabulary made of it.
 */
final class RelevanceController extends AbstractController
{
    private const int MAX_QUERY = 100;

    #[Route('/relevance', name: 'relevance')]
    public function __invoke(Request $request, Fuzzphony $fuzzphony, Catalog $catalog, MatchReason $reasons): Response
    {
        $q = mb_substr(trim((string) $request->query->get('q', '')), 0, self::MAX_QUERY);
        $byLength = $flat = null;
        // The searches are the slow part: the page shell comes first with a skeleton and a lazy Turbo Frame asks for the same address again (?inline=1: no JavaScript)
        $pending = $q !== '' && !$request->query->has('inline') && $request->headers->get('Turbo-Frame') !== 'relevance-data';
        if ($q !== '' && !$pending) {
            // always: typo tolerance runs even when exact matching finds plenty, so the two columns differ only by the similarity rule
            $search = $fuzzphony->in('catalog')->asSystem()->query($q)->highlight('name', 'brand', 'category')->limit(8)->unlogged()->explainMatches()->thresholds(['typo' => ['mode' => 'always'], 'rescue' => ['correct_when_empty' => false]]); // no zero-result rescue: this page shows what each rule finds, `mpuse` included
            // unlogged: the page runs several searches of its own (typo tolerance forced on, a flat similarity, the suggestion); none is a search
            // somebody made, and the log would list them as ones that found nothing or as `mpuse` searched twice
            $byLength = $search->get();
            $flat = $search->thresholds(['typo' => ['similarity' => 0.3]])->get();
        }
        // why each row was found, in words: the fields that carry a highlight, and for the typo-found rows the word pair and its similarity (Hit::$matches, explainMatches())
        $why = [$byLength === null ? [] : $reasons->explain($byLength->hits, $q), $flat === null ? [] : $reasons->explain($flat->hits, $q)];
        $rows = $catalog->rows(array_merge($byLength?->ids() ?? [], $flat?->ids() ?? []));

        return $this->render('relevance.html.twig', [
            'q' => $q,
            'pending' => $pending,
            'examples' => Examples::RELEVANCE,
            'byLength' => $byLength,
            'flat' => $flat,
            'rows' => $rows,
            'whyByLength' => $why[0],
            'whyFlat' => $why[1],
            // the rows only one of the two rules finds: that is the point of the page
            'onlyByLength' => array_values(array_diff($byLength?->ids() ?? [], $flat?->ids() ?? [])),
            'onlyFlat' => array_values(array_diff($flat?->ids() ?? [], $byLength?->ids() ?? [])),
            'suggestion' => $pending ? null : $this->suggestion($fuzzphony, $q),
        ]);
    }

    /** The suggestion of the search as an application would run it (typo tolerance in its default mode). */
    private function suggestion(Fuzzphony $fuzzphony, string $q): ?SearchResult
    {
        return $q === '' ? null : $fuzzphony->in('catalog')->asSystem()->query($q)->limit(1)->unlogged()->thresholds(['rescue' => ['correct_when_empty' => false]])->get(); // a rescued search would have no suggestion to show
    }
}
