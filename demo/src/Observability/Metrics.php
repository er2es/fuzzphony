<?php

declare(strict_types=1);

namespace App\Observability;

/**
 * The few counters behind /metrics, kept in one small JSON file under flock (the php container's /tmp: APCu is not part of the image, and one
 * file is shared by every FPM child). Counters restart with the container, which Prometheus handles as a counter reset.
 *
 * Labels are bounded on purpose: the route name (a fixed set; anything else is "other") and the status class (2xx..5xx). Nothing a visitor typed is stored.
 */
final class Metrics
{
    public const array BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0];

    public function __construct(private readonly string $file, public readonly bool $enabled = true) {}

    public function record(string $route, int $status, float $seconds, bool $search): void
    {
        if (!$this->enabled) {
            return;
        }
        $label = 1 === preg_match('/^[a-z][a-z0-9_]{0,48}$/', $route) ? $route : 'other';
        $key = $label . '|' . intdiv(max(100, min(599, $status)), 100) . 'xx';
        $this->update(static function (array $d) use ($key, $seconds, $search): array {
            $d['count'][$key] = ($d['count'][$key] ?? 0) + 1;
            $d['sum'][$key] = ($d['sum'][$key] ?? 0.0) + $seconds;
            foreach (self::BUCKETS as $i => $le) {
                if ($seconds <= $le) {
                    $d['bucket'][$key][$i] = ($d['bucket'][$key][$i] ?? 0) + 1;
                }
            }
            $d['search'] = ($d['search'] ?? 0) + ($search ? 1 : 0);

            return $d;
        });
    }

    /** The Prometheus text exposition format (version 0.0.4). */
    public function render(?bool $dbUp): string
    {
        $d = $this->read();
        $out = "# HELP fuzzphony_demo_http_requests_total Requests handled, by route and status class.\n# TYPE fuzzphony_demo_http_requests_total counter\n";
        $keys = array_keys($d['count']);
        sort($keys);
        foreach ($keys as $key) {
            $out .= 'fuzzphony_demo_http_requests_total{' . self::labels($key) . '} ' . $d['count'][$key] . "\n";
        }
        $out .= "# HELP fuzzphony_demo_http_request_duration_seconds Time from the first byte of the request to the answer, by route and status class.\n# TYPE fuzzphony_demo_http_request_duration_seconds histogram\n";
        foreach ($keys as $key) {
            $labels = self::labels($key);
            foreach (self::BUCKETS as $i => $le) {
                $out .= sprintf("fuzzphony_demo_http_request_duration_seconds_bucket{%s,le=\"%s\"} %d\n", $labels, rtrim(rtrim(sprintf('%.3f', $le), '0'), '.'), $d['bucket'][$key][$i] ?? 0);
            }
            $out .= sprintf("fuzzphony_demo_http_request_duration_seconds_bucket{%s,le=\"+Inf\"} %d\n", $labels, $d['count'][$key]);
            $out .= sprintf("fuzzphony_demo_http_request_duration_seconds_sum{%s} %.6f\n", $labels, $d['sum'][$key] ?? 0.0);
            $out .= sprintf("fuzzphony_demo_http_request_duration_seconds_count{%s} %d\n", $labels, $d['count'][$key]);
        }
        $out .= "# HELP fuzzphony_demo_searches_total Searches of the public search routes (counted, never logged here).\n# TYPE fuzzphony_demo_searches_total counter\nfuzzphony_demo_searches_total " . ($d['search'] ?? 0) . "\n";
        if (null !== $dbUp) {
            $out .= "# HELP fuzzphony_demo_db_up 1 when the database answered a trivial query just now.\n# TYPE fuzzphony_demo_db_up gauge\nfuzzphony_demo_db_up " . ($dbUp ? 1 : 0) . "\n";
        }

        return $out;
    }

    private static function labels(string $key): string
    {
        [$route, $class] = explode('|', $key, 2);

        return sprintf('route="%s",code="%s"', $route, $class);
    }

    /** @return array{count: array<string, int>, sum: array<string, float>, bucket: array<string, array<int, int>>, search: int} */
    private function read(): array
    {
        $h = @fopen($this->file, 'cb+');
        if (false === $h) {
            return ['count' => [], 'sum' => [], 'bucket' => [], 'search' => 0];
        }
        flock($h, \LOCK_SH);
        $d = $this->load($h);
        fclose($h);

        return $d;
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $change */
    private function update(callable $change): void
    {
        $h = @fopen($this->file, 'cb+');
        if (false === $h) {
            return; // metrics are best effort: an unwritable /tmp must never fail a request
        }
        flock($h, \LOCK_EX);
        $d = $change($this->load($h));
        rewind($h);
        ftruncate($h, 0);
        fwrite($h, json_encode($d, \JSON_THROW_ON_ERROR));
        fclose($h);
    }

    /**
     * @param resource $h
     *
     * @return array{count: array<string, int>, sum: array<string, float>, bucket: array<string, array<int, int>>, search: int}
     */
    private function load($h): array
    {
        $raw = stream_get_contents($h);
        $d = \is_string($raw) && '' !== $raw ? json_decode($raw, true) : null;
        $d = \is_array($d) ? $d : [];

        /** @var array{count: array<string, int>, sum: array<string, float>, bucket: array<string, array<int, int>>, search: int} */
        return $d + ['count' => [], 'sum' => [], 'bucket' => [], 'search' => 0];
    }
}
