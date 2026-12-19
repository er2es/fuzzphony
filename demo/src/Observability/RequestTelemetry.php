<?php

declare(strict_types=1);

namespace App\Observability;

use Twig\Attribute\AsTwigFunction;

/**
 * What one request knows about its own cost: its id, when it started and how long the database took (fed by Db\TimingMiddleware).
 * The Server-Timing header, the hover text of the "took N ms" figure, the JSON log line, /metrics and the trace all read it.
 */
final class RequestTelemetry
{
    public string $id = '';

    private float $startedAt;

    private int $startedHr;

    private float $dbSeconds = 0.0;

    private int $dbQueries = 0;

    /** @var list<array{int, int}> start and end, hrtime */
    private array $dbSpans = [];

    public function __construct()
    {
        $this->startedAt = $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true);
        $this->startedHr = hrtime(true) - (int) ((microtime(true) - $this->startedAt) * 1e9);
    }


    /** @param int $startHr hrtime(true) before the call */
    public function db(int $startHr): void
    {
        $end = hrtime(true);
        $this->dbSeconds += ($end - $startHr) / 1e9;
        ++$this->dbQueries;
        if (\count($this->dbSpans) < 100) {
            $this->dbSpans[] = [$startHr, $end];
        }
    }

    public function totalSeconds(): float
    {
        return (hrtime(true) - $this->startedHr) / 1e9;
    }

    public function dbSeconds(): float
    {
        return $this->dbSeconds;
    }

    public function dbQueries(): int
    {
        return $this->dbQueries;
    }

    /** hrtime to unix nanoseconds (for the trace) */
    public function unixNs(int $hr): int
    {
        return (int) ($this->startedAt * 1e9) + ($hr - $this->startedHr);
    }

    public function startNs(): int
    {
        return (int) ($this->startedAt * 1e9);
    }

    /** @return list<array{int, int}> */
    public function dbSpans(): array
    {
        return $this->dbSpans;
    }

    /** The Server-Timing header value: database and the rest of PHP, then the total (milliseconds, 1 decimal). */
    public function serverTiming(): string
    {
        $total = $this->totalSeconds() * 1000;
        $db = min($this->dbSeconds * 1000, $total);

        return sprintf('db;dur=%.1f;desc="database, %d queries", php;dur=%.1f;desc="PHP and the rest", total;dur=%.1f', $db, $this->dbQueries, max(0.0, $total - $db), $total);
    }

    /** The hover text of the "took N ms" figure: the server's own cost of this answer so far (the page is still being rendered). */
    #[AsTwigFunction('server_cost')]
    public function cost(): string
    {
        $total = $this->totalSeconds() * 1000;
        $db = min($this->dbSeconds * 1000, $total);

        return sprintf('Server time so far: database %.1f ms in %d %s, PHP %.1f ms, together %.1f ms. Request id %s.', $db, $this->dbQueries, 1 === $this->dbQueries ? 'query' : 'queries', max(0.0, $total - $db), $total, $this->id);
    }
}
