<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Support\Coerce;

/**
 * Runs tools/linkage/generate.sql over a Connection (the tests have no psql): it understands exactly the psql features the script uses,
 * `\set`, `\if :{?var}` (the variables are always given here), `\ir`, `:var` substitution and `\gset`. Statements end with `;` at the end
 * of a line (the script's dollar-quoted functions end their body there too).
 */
final class LinkageGenerator
{
    public static function run(Connection $connection, int $rows, int $seed): void
    {
        $vars = ['rows' => (string) $rows, 'seed' => (string) $seed];
        $statement = '';
        $skipping = false;
        foreach (self::lines(dirname(__DIR__, 3) . '/tools/linkage/generate.sql') as $line) {
            $trimmed = trim($line);
            if (str_starts_with($trimmed, '\if')) {
                $skipping = true;
                continue;
            }
            if (str_starts_with($trimmed, '\endif')) {
                $skipping = false;
                continue;
            }
            if ($skipping || $trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '\set')) {
                continue;
            }
            $line = (string) preg_replace_callback('/(?<![:\w]):(\w+)\b/', static fn(array $m): string => $vars[$m[1]] ?? $m[0], $line);
            if (str_ends_with($trimmed, '\gset')) {
                $row = $connection->fetchAll($statement . substr($line, 0, (int) strrpos($line, '\gset')))[0];
                foreach ($row as $name => $value) {
                    $vars[$name] = Coerce::str($value);
                }
                $statement = '';
                continue;
            }
            $statement .= $line . "\n";
            if (str_ends_with($trimmed, ';')) {
                $connection->execute($statement);
                $statement = '';
            }
        }
    }

    /** @return list<string> the script with its `\ir` includes inlined */
    private static function lines(string $file): array
    {
        $lines = [];
        $all = file($file, \FILE_IGNORE_NEW_LINES);
        if ($all === false) {
            throw new \RuntimeException('Cannot read ' . $file);
        }
        foreach ($all as $line) {
            if (preg_match('/^\\\\ir\s+(\S+)/', trim($line), $m) === 1) {
                array_push($lines, ...self::lines(dirname($file) . '/' . $m[1]));
            } else {
                $lines[] = $line;
            }
        }

        return $lines;
    }
}
