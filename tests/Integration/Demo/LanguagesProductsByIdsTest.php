<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Demo;

use App\Service\Languages;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../demo/src/Service/Examples.php';
require_once __DIR__ . '/../../../demo/src/Service/Languages.php';

/** The demo's suggest dropdown reads only the products it shows, and they are the rows the whole-language read had for those ids. */
final class LanguagesProductsByIdsTest extends TestCase
{
    private Connection $db;

    #[\Override]
    protected function setUp(): void
    {
        $dsn = PostgresTestCase::dsn();
        $parts = [];
        foreach (explode(';', substr($dsn, strlen('pgsql:'))) as $pair) {
            [$key, $value] = explode('=', $pair, 2) + [1 => ''];
            $parts[$key] = $value;
        }
        $this->db = DriverManager::getConnection([
            'driver' => 'pdo_pgsql', 'host' => $parts['host'] ?? 'localhost', 'port' => (int) ($parts['port'] ?? 5432),
            'dbname' => $parts['dbname'] ?? '', 'user' => $parts['user'] ?? '', 'password' => $parts['password'] ?? '',
        ]);
        $this->db->executeStatement('CREATE TEMP TABLE lang_product (id int, lang text, name text, description text, category text)');
        $this->db->executeStatement("INSERT INTO lang_product VALUES (1,'hu','b','d1','z'),(2,'hu','a','d2','z'),(3,'hu','c','d3','y'),(4,'de','x','d4','y'),(5,'hu','e','d5','x')");
    }

    public function testOnlyTheNamedProductsOfThatLanguageAreReturnedAsTheWholeLanguageReadHasThem(): void
    {
        $languages = new Languages($this->db);
        $all = $languages->products('hu');
        $some = $languages->productsByIds('hu', [3, '1', 4, 99]);

        self::assertSame([1, 3], array_keys($some), 'id 4 is another language, 99 does not exist');
        foreach ($some as $id => $row) {
            self::assertSame($all[$id], $row);
        }
        self::assertSame([], $languages->productsByIds('hu', []));
    }

    public function testItAsksTheDatabaseForTheIdsOnly(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../../demo/src/Controller/SuggestController.php');
        self::assertStringContainsString('productsByIds(', $source);
        self::assertStringNotContainsString('$languages->products(', $source, 'the dropdown no longer loads a whole language for at most five hits');
    }
}
