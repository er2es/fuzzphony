<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** The structure of the record linkage after its refactor: one scoring path, one codec, one array literal, small classes. */
final class RecordLinkageStructureTest extends TestCase
{
    /** @return list<string> the src files (relative, with /) that contain the pattern */
    private static function filesWith(string $pattern): array
    {
        $root = dirname(__DIR__, 2);
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), $pattern)) {
                $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
        sort($found);

        return $found;
    }

    public function testOnlyTheScoringPolicyBuildsAScorerAndTheRules(): void
    {
        self::assertSame(['src/RecordLinkage/Scoring/ScoringPolicy.php'], self::filesWith('new Scorer('));
        self::assertSame(['src/RecordLinkage/Scoring/ScoringPolicy.php'], self::filesWith('RuleSet::of('));
    }

    public function testTheLevelCodecAndTheArrayLiteralHaveOneHome(): void
    {
        self::assertSame(['src/RecordLinkage/Scoring/LevelCodec.php'], self::filesWith('array_flip($c->levels())'));
        self::assertSame([], array_values(array_filter(self::filesWith('function literal('), static fn(string $f): bool => $f !== 'src/RecordLinkage/Scoring/LevelCodec.php')));
        self::assertSame(['src/RecordLinkage/Store/PgArray.php'], self::filesWith("'{' . implode(',', array_map(static fn(mixed \$v)"));
    }

    public function testNoDedupeClassIsBiggerThanItsBudget(): void
    {
        $root = dirname(__DIR__, 2) . '/src/RecordLinkage/Dedupe/';
        self::assertLessThanOrEqual(150, self::lines($root . 'DedupeTask.php'));
        foreach (['KeyPhase', 'PairPhase', 'ScorePhase', 'ClusterPhase', 'SwapPhase', 'ClusterIdCarryOver', 'RunLedger', 'RunContext', 'RunGraph'] as $class) {
            self::assertLessThanOrEqual(300, self::lines($root . $class . '.php'), $class);
        }
    }

    private static function lines(string $path): int
    {
        $lines = file($path);

        return $lines === false ? 0 : count($lines);
    }
}
