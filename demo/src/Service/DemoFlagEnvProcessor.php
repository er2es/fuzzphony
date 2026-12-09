<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

/** `%env(demoflag:DEMO_ALLOW_FORGET)%`: the flag as a bool, see DemoFlags (auto follows DEMO_BIND). */
final class DemoFlagEnvProcessor implements EnvVarProcessorInterface
{
    #[\Override]
    public function getEnv(string $prefix, string $name, \Closure $getEnv): bool
    {
        $value = $getEnv($name);
        $bind = $getEnv('DEMO_BIND');

        return DemoFlags::resolve(\is_scalar($value) ? (string) $value : null, \is_scalar($bind) ? (string) $bind : null);
    }

    #[\Override]
    public static function getProvidedTypes(): array
    {
        return ['demoflag' => 'bool'];
    }
}
