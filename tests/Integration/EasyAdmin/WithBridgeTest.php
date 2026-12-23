<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

/** Everything a list did before it still does with the bridge, for a mistyped text too. */
final class WithBridgeTest extends ListScenarios
{
    #[\Override]
    protected static function admin(): AdminApp
    {
        return self::on();
    }

    #[\Override]
    protected static function prepare(): void
    {
        self::on()->console('fuzzphony:easyadmin', ['--apply' => true]);
    }

    #[\Override]
    protected static function spellings(string $typed, string $typo): array
    {
        return [$typed, $typo];
    }
}
