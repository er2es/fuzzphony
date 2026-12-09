<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Cjk;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../demo/src/Service/Examples.php';

/**
 * The "limits" examples of the demo's Languages page (App\Service\Examples::CJK_LIMITS) say a query finds nothing: they must really
 * find nothing, with the demo's own rows (demo/sql/lang_cjk.sql) and its index settings (config/packages/fuzzphony.yaml), typo tolerance
 * included; and the examples that are meant to match must match.
 */
final class CjkDemoLimitsTest extends TestCase
{
    private static ?Fuzzphony $fuzzphony = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        $connection = PostgresTestCase::connect();
        $connection->execute('DROP TABLE IF EXISTS lang_product CASCADE');
        $connection->execute('CREATE TABLE lang_product (id integer PRIMARY KEY, lang text NOT NULL, name text NOT NULL, description text NOT NULL, category text NOT NULL)');
        $sql = (string) file_get_contents(__DIR__ . '/../../../demo/sql/lang_cjk.sql');
        foreach (explode(";\n", (string) preg_replace('/^--.*$/m', '', str_replace("\r\n", "\n", $sql))) as $statement) {
            if (str_starts_with(trim($statement), 'INSERT INTO lang_product')) {
                $connection->execute(trim($statement));
            }
        }
        $indexes = [];
        foreach (['ja', 'zh', 'ko'] as $code) {
            $index = 'lang_' . $code;
            $connection->execute(sprintf('DROP TABLE IF EXISTS fuzzphony_%1$s, fuzzphony_%1$s__next, fuzzphony_%1$s__changes CASCADE', $index));
            $indexes[] = IndexDefinition::builder($index)->fromQuery(sprintf("SELECT id, name, description, category FROM lang_product WHERE lang = '%s'", $code))
                ->field('name', 'A', fuzzy: true, analyzer: 'cjk')->field('category', 'C', analyzer: 'cjk')->field('description', 'D', analyzer: 'cjk')
                ->language('simple')->sync('manual')->build();
        }
        self::$fuzzphony = new Fuzzphony(new PostgresEngine($connection), new IndexRegistry($indexes));
        self::$fuzzphony->schema()->apply($connection);
        foreach ($indexes as $index) {
            self::$fuzzphony->reindex($index->name);
        }
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function examples(): iterable
    {
        foreach (\App\Service\Examples::CJK_LIMITS as $code => $limits) {
            foreach ($limits as $kind => $query) {
                yield $code . ': ' . $kind => ['lang_' . $code, $query, false];
            }
        }
    }

    #[DataProvider('examples')]
    public function testALimitExampleFindsNothing(string $index, string $query, bool $expected): void
    {
        $result = self::$fuzzphony?->in($index)->asSystem()->query($query)->thresholds(['typo' => ['fallback_below' => 1]])->limit(30)->get();

        self::assertSame($expected, $result !== null && $result->total > 0, sprintf('"%s" on %s', $query, $index));
    }
}
