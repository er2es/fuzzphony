<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Demo;

use App\Observability\AccessPolicy;
use App\Observability\Health;
use App\Observability\Metrics;
use App\Observability\RequestId;
use App\Observability\StreamGate;
use App\Observability\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

foreach (['RequestId', 'AccessPolicy', 'Health', 'Metrics', 'StreamGate', 'Tracer'] as $class) {
    require_once __DIR__ . '/../../../demo/src/Observability/' . $class . '.php';
}

final class ObservabilityTest extends TestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fz-obs-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ((array) glob($this->dir . '/*') as $file) {
            unlink((string) $file);
        }
        rmdir($this->dir);
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function ids(): iterable
    {
        yield 'uuid' => ['3f2504e0-4f89-41d3-9a0c-0305e82c3301', true];
        yield 'hex' => ['0123456789abcdef', true];
        yield 'dots and underscores' => ['svc.a_b-1234', true];
        yield 'too short' => ['abc', false];
        yield 'too long' => [str_repeat('a', 65), false];
        yield 'space' => ['abcd efgh1234', false];
        yield 'header injection' => ["abcdefgh1234\r\nSet-Cookie: x=1", false];
        yield 'trailing newline' => ["abcdefgh1234\n", false];
        yield 'quote and tag' => ['"><script>alert(1)', false];
        yield 'non ascii' => ['abcdefgh1234é', false];
        yield 'empty' => ['', false];
        yield 'null' => [null, false];
        yield 'array' => [['abcdefgh1234'], false];
    }

    #[DataProvider('ids')]
    public function testRequestIdKeepsOnlySafeIncomingValues(mixed $incoming, bool $kept): void
    {
        $id = RequestId::resolve($incoming);
        if ($kept) {
            self::assertSame($incoming, $id);
        } else {
            self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $id);
        }
    }

    public function testGeneratedIdsDiffer(): void
    {
        self::assertNotSame(RequestId::generate(), RequestId::generate());
    }

    /** @return iterable<string, array{?string, ?string, string, bool}> */
    public static function access(): iterable
    {
        yield 'loopback no token' => ['127.0.0.1', null, '', true];
        yield 'ipv6 loopback' => ['::1', null, '', true];
        yield 'docker network' => ['172.18.0.3', null, '', true];
        yield 'private 10' => ['10.1.2.3', null, '', true];
        yield 'private 192' => ['192.168.1.20', null, '', true];
        yield 'unique local ipv6' => ['fd00::5', null, '', true];
        yield 'public no token' => ['203.0.113.9', null, '', false];
        yield 'public ipv6 no token' => ['2606:4700::1111', null, '', false];
        yield 'no address' => [null, null, '', false];
        yield 'garbage address' => ['not-an-ip', null, '', false];
        yield 'token right from public' => ['203.0.113.9', 'Bearer s3cret', 's3cret', true];
        yield 'token right, scheme case' => ['203.0.113.9', 'bearer s3cret', 's3cret', true];
        yield 'token wrong' => ['127.0.0.1', 'Bearer nope', 's3cret', false];
        yield 'token missing from loopback' => ['127.0.0.1', null, 's3cret', false];
        yield 'token not bearer' => ['127.0.0.1', 's3cret', 's3cret', false];
        yield 'token with spaces config' => ['203.0.113.9', 'Bearer s3cret', '  s3cret ', true];
    }

    #[DataProvider('access')]
    public function testMetricsAccess(?string $ip, ?string $authorization, string $token, bool $allowed): void
    {
        self::assertSame($allowed, AccessPolicy::metricsAllowed($ip, $authorization, $token));
    }

    public function testMetricsRenderTheTextFormat(): void
    {
        $m = new Metrics($this->dir . '/m.json');
        $m->record('search', 200, 0.03, true);
        $m->record('search', 200, 0.7, true);
        $m->record('search', 429, 0.001, false);
        $m->record('Not Valid!', 500, 20.0, false);
        $text = $m->render(true);
        self::assertStringContainsString('fuzzphony_demo_http_requests_total{route="search",code="2xx"} 2', $text);
        self::assertStringContainsString('fuzzphony_demo_http_requests_total{route="search",code="4xx"} 1', $text);
        self::assertStringContainsString('fuzzphony_demo_http_requests_total{route="other",code="5xx"} 1', $text);
        self::assertStringContainsString('fuzzphony_demo_http_request_duration_seconds_bucket{route="search",code="2xx",le="0.05"} 1', $text);
        self::assertStringContainsString('fuzzphony_demo_http_request_duration_seconds_bucket{route="search",code="2xx",le="1"} 2', $text);
        self::assertStringContainsString('fuzzphony_demo_http_request_duration_seconds_bucket{route="other",code="5xx",le="10"} 0', $text);
        self::assertStringContainsString('fuzzphony_demo_http_request_duration_seconds_bucket{route="search",code="2xx",le="+Inf"} 2', $text);
        self::assertStringContainsString('fuzzphony_demo_http_request_duration_seconds_sum{route="search",code="2xx"} 0.730000', $text);
        self::assertStringContainsString("fuzzphony_demo_searches_total 2\n", $text);
        self::assertStringContainsString("fuzzphony_demo_db_up 1\n", $text);
        self::assertStringContainsString('fuzzphony_demo_db_up 0', $m->render(false));
        self::assertStringNotContainsString('fuzzphony_demo_db_up', $m->render(null));
        self::assertStringEndsWith("\n", $text);
    }

    public function testDisabledMetricsRecordNothing(): void
    {
        $m = new Metrics($this->dir . '/off.json', false);
        $m->record('search', 200, 0.1, true);
        self::assertFileDoesNotExist($this->dir . '/off.json');
        self::assertStringContainsString('searches_total 0', $m->render(null));
    }

    public function testMetricsSurviveAnUnwritableFile(): void
    {
        $m = new Metrics($this->dir . '/missing/m.json');
        $m->record('search', 200, 0.1, true);
        self::assertStringContainsString('searches_total 0', $m->render(true));
    }

    public function testHealthBodies(): void
    {
        self::assertSame(['status' => 'ok'], Health::live());
        $ok = Health::ready(['database' => null, 'schema' => null]);
        self::assertTrue($ok['ready']);
        self::assertSame(['status' => 'ready', 'checks' => ['database' => 'ok', 'schema' => 'ok']], $ok['body']);
        $bad = Health::ready(['database' => null, 'schema' => 'layout 1 but the library expects 2']);
        self::assertFalse($bad['ready']);
        self::assertSame('not ready', $bad['body']['status']);
        self::assertSame('layout 1 but the library expects 2', $bad['body']['checks']['schema']);
    }

    public function testStreamGateCapsConcurrentStreams(): void
    {
        $gate = new StreamGate($this->dir, 2);
        $a = $gate->acquire();
        $b = $gate->acquire();
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertNull($gate->acquire(), 'a third stream is refused');
        $gate->release($a);
        $c = $gate->acquire();
        self::assertNotNull($c, 'a released slot is free again');
        $gate->release($b);
        $gate->release($c);
        self::assertNull(new StreamGate($this->dir, 0)->acquire(), 'a cap of 0 refuses every stream');
    }

    public function testTracerStaysOffWithoutAnEndpoint(): void
    {
        foreach ([null, '', '  ', 'ftp://x', 'jaeger:4318'] as $endpoint) {
            self::assertNull(Tracer::fromEnv($endpoint, null), var_export($endpoint, true));
        }
        self::assertNull(Tracer::fromEnv('http://jaeger:4318', null, null, 'true'));
    }

    public function testTracerContinuesAValidTraceparentAndBuildsOtlpJson(): void
    {
        $in = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
        $t = Tracer::fromEnv('http://jaeger:4318/', $in, 'demo');
        self::assertNotNull($t);
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $t->traceId);
        self::assertMatchesRegularExpression('/^00-4bf92f3577b34da6a3ce929d0e0e4736-[0-9a-f]{16}-01$/', $t->traceparent());
        $t->span('db query', 1_000, 2_000, ['db.system' => 'postgresql']);
        $payload = $t->payload('GET search', 500, 3_000, false, ['http.response.status_code' => 200]);
        $spans = $payload['resourceSpans'][0]['scopeSpans'][0]['spans'];
        self::assertCount(2, $spans);
        self::assertSame('00f067aa0ba902b7', $spans[0]['parentSpanId']);
        self::assertSame($t->rootId, $spans[1]['parentSpanId']);
        self::assertSame('3000', $spans[0]['endTimeUnixNano']);
        self::assertStringContainsString('"intValue":"200"', (string) json_encode($spans[0]['attributes']));
        self::assertStringContainsString('"stringValue":"demo"', (string) json_encode($payload['resourceSpans'][0]['resource']));
        self::assertStringContainsString('"code":2', (string) json_encode($t->payload('x', 1, 2, true, [])['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['status']));
    }

    public function testTracerStartsANewTraceForABadTraceparent(): void
    {
        foreach (['garbage', '00-00000000000000000000000000000000-00f067aa0ba902b7-01', '00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01'] as $bad) {
            $t = Tracer::fromEnv('https://otel.example', $bad);
            self::assertNotNull($t);
            self::assertNotSame('4bf92f3577b34da6a3ce929d0e0e4736', $t->traceId);
            self::assertSame('', $t->payload('x', 1, 2, false, [])['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['parentSpanId']);
        }
    }
}
