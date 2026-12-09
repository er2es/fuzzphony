<?php

declare(strict_types=1);

namespace App\Service;

/**
 * The six DEMO_ALLOW_* switches (ANALYZE, DEEP_DOCTOR, EXACT, DECIDE, FORGET, EXPORT): "the demo shows everything" on a
 * loopback-only stack, nothing that expensive or writing on a stack other machines can reach.
 * An explicit 0/1 (also true/false/yes/no/on/off) always wins; unset, empty or "auto" follows DEMO_BIND.
 */
final class DemoFlags
{
    public static function resolve(?string $value, ?string $bind): bool
    {
        $value = strtolower(trim((string) $value));
        if (\in_array($value, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (\in_array($value, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return self::isLoopback($bind);
    }

    /** 127.x.x.x, localhost, ::1 and [::1] are loopback; 0.0.0.0, any other address and a garbled value are public. Unset/empty = the compose default 127.0.0.1. */
    public static function isLoopback(?string $bind): bool
    {
        $bind = strtolower(trim((string) $bind));
        if ('' === $bind) {
            return true;
        }

        return 'localhost' === $bind || '::1' === $bind || '[::1]' === $bind || 1 === preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $bind);
    }
}
