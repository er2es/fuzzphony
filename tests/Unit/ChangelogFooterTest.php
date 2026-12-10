<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A release must not skip the link definitions at the foot of CHANGELOG.md.
 */
final class ChangelogFooterTest extends TestCase
{
    private string $text;

    #[\Override]
    protected function setUp(): void
    {
        $this->text = (string) file_get_contents(__DIR__ . '/../../CHANGELOG.md');
    }

    public function testEveryVersionHeadingHasAFooterDefinition(): void
    {
        preg_match_all('/^## \[([^\]]+)\]/m', $this->text, $headings);
        preg_match_all('/^\[([^\]]+)\]: https:\/\/\S+$/m', $this->text, $defs);

        self::assertNotEmpty($headings[1]);
        self::assertSame([], array_values(array_diff($headings[1], $defs[1])), 'headings without a footer link definition');
    }

    public function testUnreleasedComparesFromTheNewestListedVersion(): void
    {
        preg_match_all('/^## \[(\d+\.\d+\.\d+)\]/m', $this->text, $versions);
        $newest = $versions[1][0];

        self::assertStringContainsString(
            "\n[Unreleased]: https://github.com/er2es/fuzzphony/compare/v{$newest}...HEAD\n",
            $this->text,
        );
    }
}
