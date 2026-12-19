<?php

declare(strict_types=1);

namespace App\Observability;

/**
 * Who may read /metrics. With DEMO_METRICS_TOKEN set the bearer token is required (from anywhere); without a token only a loopback,
 * private-network or otherwise reserved client address is let in, so a stack published on a public address never leaks the numbers.
 */
final class AccessPolicy
{
    public static function metricsAllowed(?string $clientIp, ?string $authorization, string $token): bool
    {
        $token = trim($token);
        if ('' !== $token) {
            return 1 === preg_match('/^Bearer ([^\s]+)$/i', (string) $authorization, $m) && hash_equals($token, $m[1]);
        }

        return null !== $clientIp && false !== filter_var($clientIp, \FILTER_VALIDATE_IP) && false === filter_var($clientIp, \FILTER_VALIDATE_IP, \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE);
    }
}
