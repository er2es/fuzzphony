<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Catalog;
use App\Service\CjkSampleConfig;
use App\Service\ErpSampleConfig;
use App\Service\Examples;
use App\Service\PrivacyDesk;
use App\Service\Measure;
use App\Service\SampleConfig;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\InspectOptions;
use Fuzzphony\Core\Wizard\Wizard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

final class PagesController extends AbstractController
{
    /** benchmarkRow() below measures ILIKE and Fuzzphony, one Measure::median() call each: always these two. */
    private const int ENGINES = 2;

    private const array LANGUAGES = ['english', 'german', 'french', 'spanish', 'italian', 'hungarian', 'dutch', 'simple'];

    #[Route('/tune', name: 'tune')]
    public function tune(Request $request): Response
    {
        // old links used `query` for the text: `q` is the name on every page
        if ($request->query->has('query') && !$request->query->has('q')) {
            $params = $request->query->all();
            $params['q'] = $params['query'];
            unset($params['query']);

            return $this->redirectToRoute('tune', $params);
        }
        // ?start=sample: the sliders start from the Config wizard's sample configuration (the link on that page)
        return $this->render('playground.html.twig', ['start' => $request->query->getString('start') === 'sample' ? 'sample' : '']);
    }

    #[Route('/under-the-hood/wizard', name: 'wizard')]
    public function wizard(Request $request, Fuzzphony $fuzzphony, SampleConfig $sample, ErpSampleConfig $erpSample, CjkSampleConfig $cjkSample): Response
    {
        $wizard = $fuzzphony->wizard();
        $tables = $wizard->tables();
        // The picker offers the meaningful sample sources only: the demo's own bookkeeping, the linkage lookup tables (rates, place aliases) and the library's schema objects stay out
        // (they are still valid when named in the address, so a link keeps working).
        $offered = array_values(array_filter($tables, static fn(array $t): bool => preg_match('/^(demo_|fuzzphony_|messenger_|doctrine_|lk_corruption_|lk_place_alias)/', $t['table']) !== 1));
        $table = (string) $request->query->get('table', ($offered[0] ?? $tables[0] ?? [])['table'] ?? '');
        $language = (string) $request->query->get('language', 'english');
        // Only the introspector's own list (user tables, never pg_catalog or other system relations) is described.
        if ($table !== '' && !in_array($table, array_column($tables, 'table'), true)) {
            throw $this->createNotFoundException(sprintf('Unknown table "%s".', $table));
        }
        if (!in_array($language, self::LANGUAGES, true)) {
            throw new BadRequestHttpException(sprintf('Unknown language "%s".', $language));
        }
        $suggestion = $exports = null;
        $error = null;
        // ?sample=1: the sample configuration (src/Service/SampleConfig.php) instead of a table's suggestion
        // ?sample=erp: the second sample, for the ERP tables (src/Service/ErpSampleConfig.php)
        $isErp = (string) $request->query->get('sample') === 'erp';
        $isCjk = (string) $request->query->get('sample') === 'cjk';
        $isTwo = (string) $request->query->get('sample') === 'two';
        $isSample = $isErp || $isCjk || (!$isTwo && $request->query->getBoolean('sample'));

        if ($isSample) {
            try {
                $exports = $this->exports($wizard, $isErp ? $erpSample->definition() : ($isCjk ? $cjkSample->definition() : $sample->definition()));
                if ($isErp) {
                    $exports['class'] = $erpSample->definitionClass($exports['builder']);
                }
            } catch (FuzzphonyException $e) {
                $error = $e->getMessage();
            }
        } elseif ($table !== '') {
            try {
                $suggestion = $wizard->suggest($table, null, $language);
                if ($suggestion->definition !== null) {
                    $exports = $this->exports($wizard, $suggestion->definition);
                }
            } catch (FuzzphonyException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->render('wizard.html.twig', [
            'tables' => $offered === [] ? $tables : $offered,
            'table' => $table,
            'language' => $language,
            'languages' => self::LANGUAGES,
            'suggestion' => $suggestion,
            'exports' => $exports,
            'error' => $error,
            'sample' => $isErp ? ErpSampleConfig::NOTES : ($isCjk ? CjkSampleConfig::NOTES : ($isSample ? SampleConfig::NOTES : null)),
            'two' => $isTwo,
            'twoCode' => $isTwo ? ErpSampleConfig::TWO_INDEXES : '',
            'sampleKind' => $isErp ? 'erp' : ($isCjk ? 'cjk' : ($isSample ? 'catalogue' : null)),
        ]);
    }

    /** @return array{yaml: string, builder: string, attributes: string, class?: string} */
    private function exports(Wizard $wizard, IndexDefinition $definition): array
    {
        return [
            'yaml' => $wizard->yaml($definition),
            'builder' => $wizard->builder($definition),
            'attributes' => $wizard->attributes($definition)
                ?? '// Attributes cannot express this definition (a joined source, extra watches, ranking profiles or thresholds); use the YAML or builder version.',
        ];
    }

    /** The page shell is instant; every row is measured by its own request (see sequence_controller.js). */
    #[Route('/under-the-hood/benchmark', name: 'benchmark')]
    public function benchmark(Catalog $catalog): Response
    {
        return $this->render('benchmark.html.twig', [
            'queries' => Examples::BENCHMARK,
            'table' => Catalog::TABLE,
            'rowEstimate' => $catalog->estimatedProductCount(),
            'warmRuns' => Measure::WARM_RUNS,
            'engines' => self::ENGINES,
        ]);
    }

    /**
     * One benchmark row, requested one at a time so the measurements never compete with each other. A row is a cold run plus five warm ones
     * of a full-table ILIKE, so it counts against the same limit as the Speed view's bars (SearchController::ilike()).
     */
    #[Route('/under-the-hood/benchmark/row/{index}', name: 'benchmark_row', requirements: ['index' => '\d+'])]
    public function benchmarkRow(int $index, Request $request, Fuzzphony $fuzzphony, Catalog $catalog, #[Autowire(service: 'limiter.fuzzphony_heavy')] RateLimiterFactoryInterface $limiter): Response
    {
        $entry = array_slice(Examples::BENCHMARK, $index, 1, true);
        if ($entry === []) {
            throw $this->createNotFoundException();
        }
        $limit = $limiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$limit->isAccepted()) {
            $retry = max(1, $limit->getRetryAfter()->getTimestamp() - time());

            return new Response(
                sprintf('Too many measurements: the demo allows a few a minute. Try again in %d s.', $retry),
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $retry, 'Content-Type' => 'text/plain; charset=utf-8'],
            );
        }
        $label = (string) array_key_first($entry);
        $q = $entry[$label];
        $without = Measure::median(static fn (): array => $catalog->ilike($q));
        $with = Measure::median(static fn () => $fuzzphony->in('catalog')->asSystem()->query($q)->limit(20)->unlogged()->get()); // measuring searches (1 cold + warm runs) would skew the Analytics page

        return $this->render('benchmark_row.html.twig', ['r' => ['label' => $label, 'q' => $q, 'without' => $without, 'with' => $with]]);
    }

    /** Exact counts (?deep=1) scan the whole catalogue, so they are only offered when DEMO_ALLOW_DEEP_DOCTOR=1. */
    #[Route('/under-the-hood/doctor', name: 'doctor')]
    public function doctor(
        Request $request,
        Fuzzphony $fuzzphony,
        ?PrivacyDesk $linkage,
        #[Autowire('%app.linkage%')] bool $enabled,
        #[Autowire('%env(demoflag:DEMO_ALLOW_DEEP_DOCTOR)%')] bool $deepAllowed,
    ): Response {
        $deep = $deepAllowed && $request->query->getBoolean('deep');
        $index = $this->indexParameter($request);

        return $this->render('doctor.html.twig', [
            'index' => $index,
            'cjk' => Examples::CJK,
            'report' => $fuzzphony->inspect($index, new InspectOptions(deep: $deep && $index === 'catalog')),
            'linkage' => $enabled ? $linkage?->doctorSection() : null,
            'deep' => $deep,
            'deep_allowed' => $deepAllowed,
            'deep_refused' => !$deepAllowed && $request->query->getBoolean('deep'),
        ]);
    }

    #[Route('/under-the-hood/observability', name: 'observability')]
    public function observability(Request $request, Fuzzphony $fuzzphony, ?PrivacyDesk $linkage, #[Autowire('%app.linkage%')] bool $enabled): Response
    {
        $q = trim($request->query->getString('q'));
        $query = $q !== '' ? $q : Examples::TYPO;
        if (mb_strlen($query) > 256) {
            throw new BadRequestHttpException('The query is too long.');
        }
        $index = $this->indexParameter($request);
        $explanation = $fuzzphony->in($index)->asSystem()->query($query)->explain();
        $fallback = array_any($explanation->statements, static fn(array $s): bool => str_ends_with($s['label'], 'fallback: full-text + fuzzy'));
        $queueCheck = null;
        foreach ($fuzzphony->inspect($index)->checks as $check) {
            if ($check->name === 'Sync queue') {
                $queueCheck = $check;
            }
        }

        return $this->render('observability.html.twig', [
            'query' => $query,
            'index' => $index,
            'cjk' => Examples::CJK,
            'examples' => Examples::CJK[$index][1] ?? Examples::CATALOGUE,
            'took_ms' => $explanation->result->tookMs,
            'total' => $explanation->result->total,
            'fallback' => $fallback,
            'rescued' => $explanation->result->correctedFrom !== null,
            'interpreted' => $explanation->result->interpretedAs,
            'statements' => count($explanation->statements),
            'queue' => $queueCheck,
            'linkage' => $enabled ? $linkage?->doctorSection() : null,
        ]);
    }

    /** `?index=` of the Doctor and Observability pages: the catalogue, or one of the indexes with the cjk analyzer. */
    private function indexParameter(Request $request): string
    {
        $index = $request->query->getString('index', 'catalog');
        if ($index !== 'catalog' && !isset(Examples::CJK[$index])) {
            throw $this->createNotFoundException(sprintf('Unknown index "%s".', $index));
        }

        return $index;
    }
}
