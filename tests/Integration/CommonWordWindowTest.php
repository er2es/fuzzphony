<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use PHPUnit\Framework\TestCase;

/**
 * A word more documents match than the candidate window: the ids, their order and the total of a page are those the two-scan
 * statement returned before the single materialised scan replaced it (the digests were recorded on that statement).
 */
final class CommonWordWindowTest extends TestCase
{
    private Connection $connection;
    private Fuzzphony $fuzzphony;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->connection->execute('DROP TABLE IF EXISTS fz_cw_doc, fuzzphony_cw_docs, fuzzphony_cw_docs__vocab, fuzzphony_cw_docs__next, fuzzphony_cw_docs__changes CASCADE');
        $this->connection->execute('CREATE TABLE fz_cw_doc (id bigint PRIMARY KEY, title text NOT NULL, body text NOT NULL, cat int NOT NULL, pop double precision NOT NULL)');
        $this->connection->execute(
            "INSERT INTO fz_cw_doc SELECT g, 'common ' || (ARRAY['red','green','blue','amber','violet','cyan','plum'])[1 + g % 7] || ' item' || g,
                    repeat('common ', 1 + g % 5) || (ARRAY['soft','hard','loud','quiet'])[1 + g % 4] || ' notes', g % 6, (g * 7919) % 1000 / 1000.0
               FROM generate_series(1, 5000) AS g",
        );
        $this->connection->execute("INSERT INTO fz_cw_doc SELECT 5000 + g, 'rareword ' || g, 'rare', g % 6, 0.5 FROM generate_series(1, 30) AS g");
        $definition = IndexDefinition::builder('cw_docs')
            ->fromQuery('SELECT id, title, body, cat, pop FROM fz_cw_doc')
            ->field('title', 'A')
            ->field('body', 'C')
            ->filter('cat', 'int')
            ->boostBy('pop')
            ->language('english')
            ->sync('manual')
            ->build();
        $this->fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$definition]));
        $this->fuzzphony->schema()->apply($this->connection);
        $this->fuzzphony->reindex('cw_docs');
    }

    /** @var array<string, array{string, int|null, int, int}> name => text, cat filter, limit, offset */
    private const array SCENARIOS = [
        'common word, first page' => ['common', null, 20, 0],
        'common word, third page' => ['common', null, 20, 40],
        'two common words' => ['common notes', null, 25, 0],
        'common word and a colour' => ['common amber', null, 25, 0],
        'common word filtered' => ['common', 3, 20, 0],
        'a page deep in the window' => ['common', null, 20, 1960],
        'rare word (fewer matches than the window)' => ['rareword', null, 15, 0],
        'rare word filtered' => ['rareword', 2, 15, 0],
    ];

    public function testASingleScanReturnsTheSamePagesAsTheTwoScanStatementDid(): void
    {
        $digests = [];
        foreach (self::SCENARIOS as $name => [$text, $cat, $limit, $offset]) {
            $query = $this->fuzzphony->in('cw_docs')->query($text);
            $result = ($cat === null ? $query : $query->where('cat', $cat))->limit($limit, $offset)->get();
            self::assertNotSame([], $result->ids(), $name);
            $digests[$name] = md5(implode(',', $result->ids())) . ':' . $result->total;
        }
        self::assertSame(self::EXPECTED, $digests);
    }

    /** @var array<string, string> name => md5 of the ids in order : total, recorded on the two-scan statement */
    private const array EXPECTED = [
        'common word, first page' => '0ba0e6acea8f46c23092d78e1ed6c6b1:2000',
        'common word, third page' => '0afab8eb69843a975a8a7d8eb532b86b:2000',
        'two common words' => '3fdf6fb5177f56332a5a8c38e554418c:2000',
        'common word and a colour' => '359fd33b1f3d6adac29fd51b3d3de31f:714',
        'common word filtered' => 'c774e677aa3995f52f97108f505178f5:833',
        'a page deep in the window' => '748c65539a6ce5b9d8d0ebc25cdda137:2000',
        'rare word (fewer matches than the window)' => '1ce6f0914977bbef51659d560786eacb:30',
        'rare word filtered' => 'cdcc4d852973d3f03dd55bc85ea16262:5',
    ];
}
