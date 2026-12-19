<?php

declare(strict_types=1);

namespace App\Observability;

/** The two small JSON bodies of /healthz (process up, nothing else is touched) and /readyz (the checks passed in, all must hold). */
final class Health
{
    /** @return array{status: string} */
    public static function live(): array
    {
        return ['status' => 'ok'];
    }

    /**
     * @param array<string, string|null> $checks name => null when it passed, else a short reason (never a connection string or a driver message)
     *
     * @return array{ready: bool, body: array{status: string, checks: array<string, string>}}
     */
    public static function ready(array $checks): array
    {
        $ready = [] === array_filter($checks, static fn(?string $problem): bool => null !== $problem);

        return ['ready' => $ready, 'body' => ['status' => $ready ? 'ready' : 'not ready', 'checks' => array_map(static fn(?string $problem): string => $problem ?? 'ok', $checks)]];
    }
}
