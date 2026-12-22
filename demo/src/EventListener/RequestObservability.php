<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Observability\Metrics;
use App\Observability\RequestId;
use App\Observability\RequestTelemetry;
use App\Observability\Tracer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;

/**
 * Every request gets an id (a safe incoming X-Request-Id is kept, see RequestId) that is echoed in the response, a Server-Timing header with
 * the database / PHP split, and after the answer is sent: one JSON log line, the /metrics counters and, only when OTEL_EXPORTER_OTLP_ENDPOINT
 * is set, a trace. The log line holds the route name, never the path, query string, address or a parameter (the demo's log policy).
 */
final class RequestObservability
{
    /** The operational routes: neither counted nor logged (a probe every few seconds would drown the numbers) */
    private const array QUIET = ['healthz', 'readyz', 'metrics', 'linkage_live_stream'];

    private const array SEARCHES = ['search', 'suggest', 'relevance'];

    private ?Tracer $tracer = null;

    public function __construct(
        private readonly RequestTelemetry $telemetry,
        #[Autowire(service: 'app.metrics')]
        private readonly Metrics $metrics,
        #[Autowire('%env(bool:DEMO_REQUEST_LOG)%')]
        private readonly bool $log,
    ) {}

    #[AsEventListener(before: UiLocaleListener::class)] // first of the app: the request id and the timer start before anything else of ours
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $this->telemetry->id = RequestId::resolve($request->headers->get(RequestId::HEADER));
        // with OTEL_EXPORTER_OTLP_ENDPOINT unset this is one getenv() and nothing else
        $endpoint = getenv('OTEL_EXPORTER_OTLP_ENDPOINT');
        if (false !== $endpoint && '' !== $endpoint) {
            $this->tracer = Tracer::fromEnv($endpoint, $request->headers->get('traceparent'), (string) getenv('OTEL_SERVICE_NAME'), (string) getenv('OTEL_SDK_DISABLED'));
        }
    }

    #[AsEventListener(priority: -10)]
    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $headers = $event->getResponse()->headers;
        $headers->set(RequestId::HEADER, $this->telemetry->id);
        $headers->set('Server-Timing', $this->telemetry->serverTiming());
        if (null !== $this->tracer) {
            $headers->set('traceparent', $this->tracer->traceparent());
        }
    }

    #[AsEventListener]
    public function onTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        $route = (string) $request->attributes->get('_route', 'other');
        if (\in_array($route, self::QUIET, true)) {
            return;
        }
        $status = $event->getResponse()->getStatusCode();
        $seconds = $this->telemetry->totalSeconds();
        $this->metrics->record($route, $status, $seconds, \in_array($route, self::SEARCHES, true));
        if ($this->log) {
            @file_put_contents('php://stderr', json_encode([
                'ts' => gmdate('Y-m-d\TH:i:s\Z'), 'level' => 'info', 'msg' => 'request', 'request_id' => $this->telemetry->id, 'method' => $request->getMethod(),
                'route' => $route, 'status' => $status, 'duration_ms' => round($seconds * 1000, 1), 'db_ms' => round($this->telemetry->dbSeconds() * 1000, 1), 'db_queries' => $this->telemetry->dbQueries(),
            ] + (null === $this->tracer ? [] : ['trace_id' => $this->tracer->traceId]), \JSON_UNESCAPED_SLASHES) . "\n", \FILE_APPEND);
        }
        if (null !== $this->tracer) {
            $tracer = $this->tracer;
            foreach ($this->telemetry->dbSpans() as [$start, $end]) {
                $tracer->span('db query', $this->telemetry->unixNs($start), $this->telemetry->unixNs($end), ['db.system' => 'postgresql']);
            }
            $end = $this->telemetry->unixNs(hrtime(true));
            $tracer->export($tracer->payload($request->getMethod() . ' ' . $route, $this->telemetry->startNs(), $end, $status >= 500, [
                'http.request.method' => $request->getMethod(), 'http.route' => $route, 'http.response.status_code' => $status, 'fuzzphony.request_id' => $this->telemetry->id,
            ]));
        }
    }
}
