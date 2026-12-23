<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * SQL text is assembled from typed pieces only: an identifier through Sql\Ident, an operator through Sql\Op, a value as a bound
 * parameter or Sql::string()/float(), a number as an int. This test finds the lines of src/ that put a string-typed value into SQL
 * (sprintf %s, a concatenated variable, an interpolated variable) and compares their number per file with tests/Fixtures/sql-hygiene-baseline.json:
 * a file may never hold more than its baseline (a new offender fails), and a baseline above the count fails too, so the file only shrinks.
 * Files of trusted configuration SQL (the developer's source query, the watch affected-ids query, the generated DDL) are allowlisted by path.
 */
final class SqlHygieneTest extends TestCase
{
    private const array ALLOWED = [
        'src/Bridge/Doctrine/EntitySource.php',
        'src/Engine/Postgres/Sql/DocumentSql.php',
        'src/Engine/Postgres/IndexMaintenance.php',
        'src/Engine/Postgres/Schema/SharedWatch.php',
        'src/Engine/Postgres/Schema/WatchSql.php',
        'src/Engine/Postgres/Sql/Delete.php',
        'src/Engine/Postgres/Sql/Ident.php',
        'src/Engine/Postgres/Sql/Sql.php',
        'src/RecordLinkage/Weights/Trainer.php',
    ];

    private const string KEYWORD = '/(?:\b(?:SELECT|INSERT INTO|UPDATE|DELETE FROM|FROM|WHERE|JOIN|ORDER BY|GROUP BY|CREATE|ALTER|DROP|SET|LIMIT|OFFSET)\b)/';

    public function testNoNewStringValueReachesSql(): void
    {
        $baseline = json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/sql-hygiene-baseline.json'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($baseline);
        $found = self::scan(dirname(__DIR__, 2));
        $grew = [];
        $shrank = [];
        foreach ($found + $baseline as $file => $_) {
            $now = $found[$file] ?? 0;
            $was = is_int($baseline[$file] ?? null) ? $baseline[$file] : 0;
            if ($now > $was) {
                $grew[] = sprintf('%s: %d (baseline %d)', $file, $now, $was);
            } elseif ($now < $was) {
                $shrank[] = sprintf('%s: %d (baseline %d)', $file, $now, $was);
            }
        }
        self::assertSame([], $grew, 'a string-typed value reaches SQL: use Sql\\Ident, Sql\\Op, a bound parameter, Sql::string() or an int, or (trusted configuration SQL only) allowlist the file');
        self::assertSame([], $shrank, 'good: lower the numbers in tests/Fixtures/sql-hygiene-baseline.json (run tools/sql-hygiene-baseline.php --write) so the baseline only shrinks');
    }

    public function testTheDetectorFindsWhatItShould(): void
    {
        self::assertTrue(self::offends('$sql = sprintf("SELECT %s FROM t", $col);'));
        self::assertTrue(self::offends('$sql = "SELECT a FROM t WHERE x = " . $value;'));
        self::assertTrue(self::offends('$sql = "SELECT a FROM t WHERE x = $value";'));
        self::assertTrue(self::offends('$sql = "SELECT a FROM t WHERE x = {$this->v}";'));
        self::assertFalse(self::offends('$sql = sprintf("SELECT a FROM t LIMIT %d", $n);'));
        self::assertFalse(self::offends('$sql = "SELECT a FROM " . Ident::quote($t) . " LIMIT " . (int) $n;'));
        self::assertFalse(self::offends('$sql = sprintf("SELECT a FROM %s", $this->names->docs());'));
        self::assertFalse(self::offends('$sql = "SELECT a FROM t WHERE x = :x";'));
        self::assertFalse(self::offends('$sql = sprintf("DELETE FROM %s WHERE tenant = :t", $tables->t("runs"));'));
        self::assertFalse(self::offends('$sql = "DELETE FROM " . $t("runs") . " WHERE tenant = :t";'));
        self::assertTrue(self::offends('$sql = sprintf("DELETE FROM %s WHERE tenant = :t", $runs);'));
        self::assertTrue(self::offends('$sql = "DELETE FROM " . $runs . " WHERE tenant = :t";'));
        self::assertFalse(self::offends('$label = sprintf("%s was not found", $name);'));
    }

    /** @return array<string, int> offending lines per file (allowlisted files excluded) */
    public static function scan(string $root): array
    {
        $out = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (in_array($relative, self::ALLOWED, true)) {
                continue;
            }
            $count = 0;
            foreach ((array) preg_split('/\R/', (string) file_get_contents($file->getPathname())) as $line) {
                if (self::offends((string) $line)) {
                    ++$count;
                }
            }
            if ($count > 0) {
                $out[$relative] = $count;
            }
        }
        ksort($out);

        return $out;
    }

    /** A line with an SQL keyword inside a string literal and a string-typed value going into it. */
    public static function offends(string $line): bool
    {
        if (preg_match('/^\s*(?:\/\/|\*|\/\*)/', $line) === 1 || preg_match('/([\'"])[^\'"]*' . trim(self::KEYWORD, '/') . '/', $line) !== 1) {
            return false;
        }
        // not SQL when the keyword is lower-case prose: SQL keywords here are upper-case
        if (preg_match('/[\'"][^\'"]*\b(?:SELECT|INSERT INTO|UPDATE|DELETE FROM|FROM|WHERE|JOIN|ORDER BY|GROUP BY|CREATE|ALTER|DROP|SET|LIMIT|OFFSET)\b/', $line) !== 1) {
            return false;
        }
        // sprintf: a %s (or %1$s) conversion fed by anything but a typed helper
        if (preg_match('/%(?:\d+\$)?s/', $line) === 1 && preg_match('/sprintf\(/', $line) === 1) {
            $args = substr($line, (int) strpos($line, 'sprintf('));
            $stripped = (string) preg_replace('/(?:Ident::quote|Sql::ident|Sql::string|Sql::float|Sql::arrayLiteral|\$this->names->[a-zA-Z]+|\$n->[a-zA-Z]+|\$names->[a-zA-Z]+|\$this->qualify|\$t|\$tables->t|\$this->t|\$this->tables\(\)->t|\$this->linkageTables\(\)->t|\$this->keyExpr|\$tables->keyExpr|\(int\)|\(string\) \$this->names)\([^()]*(?:\([^()]*\)[^()]*)*\)/', '', $args);

            return preg_match('/\$[a-zA-Z_]/', (string) preg_replace('/^sprintf\((?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')/', '', $stripped)) === 1 && preg_match('/%(?:\d+\$)?s/', $line) === 1;
        }
        // an interpolated variable in a double-quoted string
        if (preg_match('/"[^"]*(?:\$[a-zA-Z_]|\{\$)[^"]*"/', $line) === 1 && preg_match('/"[^"]*\b(?:SELECT|INSERT INTO|UPDATE|DELETE FROM|FROM|WHERE|JOIN|ORDER BY|GROUP BY|CREATE|ALTER|DROP|SET|LIMIT|OFFSET)\b[^"]*(?:\$[a-zA-Z_]|\{\$)/', $line) === 1) {
            return true;
        }

        // a variable concatenated onto the literal, unless it is cast to int or comes from a typed helper
        $rest = (string) preg_replace('/(?:Ident::quote|Sql::ident|Sql::string|Sql::float|Sql::arrayLiteral|\$this->names->[a-zA-Z]+|\$names->[a-zA-Z]+|\$t|\$tables->t|\$this->t|\$this->tables\(\)->t|\$this->linkageTables\(\)->t|\$this->keyExpr|\$tables->keyExpr)\([^()]*(?:\([^()]*\)[^()]*)*\)|\(int\) *\$[a-zA-Z_>-]+/', '', $line);

        return preg_match('/["\']\s*\.\s*\$[a-zA-Z_]|\$[a-zA-Z_][a-zA-Z0-9_>\[\]\'-]*\s*\.\s*["\'][^"\']*\b(?:FROM|WHERE|AND|ON|SET)\b/', $rest) === 1;
    }
}
