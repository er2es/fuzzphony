<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

/** How EasyAdmin itself behaves: what the bridge has to keep. */
final class WithoutBridgeTest extends ListScenarios
{
    #[\Override]
    protected static function admin(): AdminApp
    {
        return self::off();
    }

    /** Without the bridge a mistyped text finds nothing. */
    #[\Override]
    protected static function spellings(string $typed, string $typo): array
    {
        return [$typed];
    }
}
