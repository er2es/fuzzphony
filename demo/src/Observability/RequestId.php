<?php

declare(strict_types=1);

namespace App\Observability;

/**
 * The id of a request: an incoming X-Request-Id is kept only if it is a short token of safe characters (it ends up in a response header
 * and in the log line, so nothing with a space, a quote or a line break is ever echoed); anything else is replaced by a fresh random id.
 */
final class RequestId
{
    public const string HEADER = 'X-Request-Id';

    private const string SAFE = '/^[A-Za-z0-9][A-Za-z0-9._-]{7,63}$/D';

    public static function resolve(mixed $incoming): string
    {
        return \is_string($incoming) && 1 === preg_match(self::SAFE, $incoming) ? $incoming : self::generate();
    }

    public static function generate(): string
    {
        return bin2hex(random_bytes(8));
    }
}
