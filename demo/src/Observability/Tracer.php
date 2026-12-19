<?php

declare(strict_types=1);

namespace App\Observability;

/**
 * OpenTelemetry tracing, opt-in and dependency-free: W3C `traceparent` propagation and an OTLP/HTTP JSON export of the spans of one request.
 * Nothing here exists unless OTEL_EXPORTER_OTLP_ENDPOINT is set (fromEnv() returns null and the class is never instantiated); the spans carry
 * route, method, status and timings, never a query text, an address or a parameter.
 *
 * Why not open-telemetry/sdk: its OTLP exporter needs a PSR-18 client, a PSR-17 factory set and a handful of further packages in the
 * image for what is, per request, one POST of one JSON document.
 *
 * @internal
 */
final class Tracer
{
    private const string TRACEPARENT = '/^00-(?!0{32})([0-9a-f]{32})-(?!0{16})([0-9a-f]{16})-[0-9a-f]{2}$/D';

    /** @var list<array{id: string, parent: string, name: string, start: int, end: int, attrs: array<string, string|int|float|bool>}> */
    private array $spans = [];

    private function __construct(
        private readonly string $endpoint,
        private readonly string $service,
        public readonly string $traceId,
        public readonly string $rootId,
        private readonly ?string $remoteParent,
    ) {}

    /** Null (and nothing else loaded or done) while the endpoint is empty, not http(s), or OTEL_SDK_DISABLED is true. */
    public static function fromEnv(?string $endpoint, ?string $incomingTraceparent, ?string $service = null, ?string $disabled = null): ?self
    {
        $endpoint = trim((string) $endpoint);
        if ('' === $endpoint || 1 !== preg_match('~^https?://[^\s]+$~i', $endpoint) || 'true' === strtolower(trim((string) $disabled))) {
            return null;
        }
        $traceId = bin2hex(random_bytes(16));
        $parent = null;
        if (null !== $incomingTraceparent && 1 === preg_match(self::TRACEPARENT, $incomingTraceparent, $m)) {
            [$traceId, $parent] = [$m[1], $m[2]];
        }
        $service = trim((string) $service);

        return new self(rtrim($endpoint, '/') . '/v1/traces', '' === $service ? 'fuzzphony-demo' : $service, $traceId, bin2hex(random_bytes(8)), $parent);
    }

    /** The header to send downstream (and to echo): this request's root span is the parent. */
    public function traceparent(): string
    {
        return '00-' . $this->traceId . '-' . $this->rootId . '-01';
    }

    /** @param array<string, string|int|float|bool> $attrs */
    public function span(string $name, int $startUnixNs, int $endUnixNs, array $attrs = [], ?string $id = null, ?string $parent = null): void
    {
        $this->spans[] = ['id' => $id ?? bin2hex(random_bytes(8)), 'parent' => $parent ?? $this->rootId, 'name' => $name, 'start' => $startUnixNs, 'end' => max($startUnixNs, $endUnixNs), 'attrs' => $attrs];
    }

    /**
     * @param array<string, string|int|float|bool> $rootAttrs
     *
     * @return array{resourceSpans: list<array{resource: array<string, mixed>, scopeSpans: list<array{scope: array<string, string>, spans: list<array<string, mixed>>}>}>} the OTLP/HTTP JSON body (ExportTraceServiceRequest)
     */
    public function payload(string $rootName, int $startUnixNs, int $endUnixNs, bool $error, array $rootAttrs): array
    {
        $spans = [['id' => $this->rootId, 'parent' => $this->remoteParent ?? '', 'name' => $rootName, 'start' => $startUnixNs, 'end' => max($startUnixNs, $endUnixNs), 'attrs' => $rootAttrs, 'kind' => 2, 'error' => $error]];
        foreach ($this->spans as $s) {
            $spans[] = $s + ['kind' => 3, 'error' => false];
        }

        return ['resourceSpans' => [[
            'resource' => ['attributes' => [self::attr('service.name', $this->service)]],
            'scopeSpans' => [['scope' => ['name' => 'fuzzphony-demo'], 'spans' => array_map(fn(array $s): array => [
                'traceId' => $this->traceId, 'spanId' => $s['id'], 'parentSpanId' => $s['parent'], 'name' => $s['name'], 'kind' => $s['kind'],
                'startTimeUnixNano' => (string) $s['start'], 'endTimeUnixNano' => (string) $s['end'],
                'attributes' => array_map(static fn(string $k, string|int|float|bool $v): array => self::attr($k, $v), array_keys($s['attrs']), array_values($s['attrs'])),
                'status' => ['code' => $s['error'] ? 2 : 1],
            ], $spans)]],
        ]]];
    }

    /** One POST, one second at most, failures ignored: telemetry must never fail or slow down an answer (this runs after the response is sent). */
    /** @param array<string, mixed> $payload */
    public function export(array $payload): void
    {
        $context = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => json_encode($payload, \JSON_THROW_ON_ERROR), 'timeout' => 1.0, 'ignore_errors' => true]]);
        @file_get_contents($this->endpoint, false, $context);
    }

    /** @return array{key: string, value: array<string, string|int|float|bool>} */
    private static function attr(string $key, string|int|float|bool $value): array
    {
        return ['key' => $key, 'value' => match (true) {
            \is_int($value) => ['intValue' => (string) $value],
            \is_float($value) => ['doubleValue' => $value],
            \is_bool($value) => ['boolValue' => $value],
            default => ['stringValue' => $value],
        }];
    }
}
