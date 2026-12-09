<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

/**
 * @internal (experimental) fp_v1, the salted fingerprint of a row's compared values (incremental spec 8.6):
 * sha256(salt || tenant || 0x1f || key || 0x1f || len_1 ':' value_1 || 0x1f || ... || len_n ':' value_n), each value prefixed by its
 * length in bytes (a value holding 0x1f cannot shift into the next one), a NULL value as one 0x00 byte, the values in the
 * profile's order (each compared field, followed by its alsoAgainst field when it has one: Blocking::select()'s columns). The salt is
 * install-wide and secret, and the key is part of the hash, so equal values give different fingerprints and none is reversible without the
 * salt. Computed identically in PHP (of()) and SQL (sql()): a differential test holds them equal.
 */
final class Fingerprint
{
    public const int VERSION = 1;

    /** @param list<?string> $values */
    public static function of(#[\SensitiveParameter] string $salt, string $tenantKey, string $key, array $values): string
    {
        return hash('sha256', $salt . $tenantKey . "\x1f" . $key . implode('', array_map(static fn(?string $v): string => "\x1f" . ($v === null ? "\x00" : strlen($v) . ':' . $v), $values)), true);
    }

    /**
     * The same as a SQL expression of bytea.
     *
     * @param string       $salt   an expression of bytea
     * @param string       $tenant an expression of text
     * @param string       $key    an expression of text
     * @param list<string> $values expressions of text (NULL allowed)
     */
    public static function sql(#[\SensitiveParameter] string $salt, string $tenant, string $key, array $values): string
    {
        $parts = [$salt, sprintf("convert_to(%s, 'UTF8')", $tenant), "'\\x1f'::bytea", sprintf("convert_to(%s, 'UTF8')", $key)];
        foreach ($values as $value) {
            $parts[] = "'\\x1f'::bytea";
            $parts[] = sprintf("coalesce(convert_to(CAST(octet_length(convert_to(%1\$s, 'UTF8')) AS text) || ':', 'UTF8') || convert_to(%1\$s, 'UTF8'), '\\x00'::bytea)", $value);
        }

        return 'sha256(' . implode(' || ', $parts) . ')';
    }

    /** The erasure digest of a key (GDPR spec 3.2): sha256(salt || tenant || 0x1f || key); the block list holds it. */
    public static function digestSql(#[\SensitiveParameter] string $salt, string $tenant, string $key): string
    {
        return sprintf("sha256(%s || convert_to(%s, 'UTF8') || '\\x1f'::bytea || convert_to(%s, 'UTF8'))", $salt, $tenant, $key);
    }

    public static function digest(#[\SensitiveParameter] string $salt, string $tenantKey, string $key): string
    {
        return hash('sha256', $salt . $tenantKey . "\x1f" . $key, true);
    }
}
