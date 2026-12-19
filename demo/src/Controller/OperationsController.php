<?php

declare(strict_types=1);

namespace App\Controller;

use App\Observability\AccessPolicy;
use App\Observability\Health;
use App\Observability\Metrics;
use Doctrine\DBAL\Connection;
use Fuzzphony\Engine\Postgres\Schema\PostgresSchemaGenerator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The operational endpoints: /healthz (the process answers; behind nginx the web tier's own /healthz answers first, this one serves a stack
 * without it), /readyz (database, index and schema layout) and /metrics (Prometheus text format, DEMO_METRICS, see AccessPolicy).
 * None of them touches the search log, the rate limits or the counters of /metrics itself.
 */
final class OperationsController
{
    #[Route('/healthz', name: 'healthz', methods: ['GET'])]
    public function healthz(): JsonResponse
    {
        return $this->noStore(new JsonResponse(Health::live()));
    }

    #[Route('/readyz', name: 'readyz', methods: ['GET'])]
    public function readyz(Connection $connection): JsonResponse
    {
        $checks = ['database' => null, 'index' => null, 'schema' => null];
        try {
            $connection->fetchOne('SELECT 1');
            // the demo's one index; the version record is written by fuzzphony:schema --apply
            $layout = $connection->fetchOne("SELECT layout_version FROM fuzzphony.fuzzphony_meta WHERE index_name = 'catalog'");
            $checks['index'] = false === $layout ? 'no version record for the catalog index (init has not applied the schema)' : null;
            $checks['schema'] = false === $layout ? 'unknown' : (PostgresSchemaGenerator::LAYOUT_VERSION === (int) $layout ? null : 'layout ' . (int) $layout . ' but the library expects ' . PostgresSchemaGenerator::LAYOUT_VERSION);
        } catch (\Throwable) {
            // the driver's message can carry the host and the user: only the fact is reported
            $checks = ['database' => 'unreachable or the schema is missing', 'index' => 'not checked', 'schema' => 'not checked'];
        }
        $ready = Health::ready($checks);

        return $this->noStore(new JsonResponse($ready['body'], $ready['ready'] ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE));
    }

    #[Route('/metrics', name: 'metrics', methods: ['GET'])]
    public function metrics(
        Request $request,
        Connection $connection,
        #[Autowire(service: 'app.metrics')]
        Metrics $metrics,
        #[Autowire('%env(DEMO_METRICS_TOKEN)%')]
        string $token,
    ): Response {
        if (!$metrics->enabled) {
            return new Response("Metrics are off (DEMO_METRICS=1 switches them on).\n", Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        if (!AccessPolicy::metricsAllowed($request->getClientIp(), $request->headers->get('Authorization'), $token)) {
            return new Response("Forbidden: set DEMO_METRICS_TOKEN and send it as a Bearer token, or scrape from the internal network.\n", Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=utf-8', 'WWW-Authenticate' => 'Bearer']);
        }
        try {
            $up = 1 === (int) $connection->fetchOne('SELECT 1');
        } catch (\Throwable) {
            $up = false;
        }

        return $this->noStore(new Response($metrics->render($up), Response::HTTP_OK, ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8']));
    }

    /**
     * @template T of Response
     *
     * @param T $response
     *
     * @return T
     */
    private function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
