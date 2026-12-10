<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Cjk;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;

/** A small corpus in one language, indexed with the cjk analyzer (title A and fuzzy, body B, tag C plain). */
abstract class CjkCorpusTestCase extends TestCase
{
    protected Connection $connection;
    protected Fuzzphony $fuzzphony;

    /** @return array<int, array{string, string, string}> id => title, body, tag */
    abstract protected static function rows(): array;

    /** @return list<array{string, list<string>}> synonym groups */
    protected static function synonyms(): array
    {
        return [];
    }

    abstract protected static function corpus(): string;

    protected static function analyzer(): string
    {
        return 'cjk';
    }

    #[\Override]
    protected function setUp(): void
    {
        $name = static::corpus();
        $this->connection = PostgresTestCase::connect();
        $this->connection->execute(sprintf('DROP TABLE IF EXISTS fz_%s_doc CASCADE', $name));
        $this->connection->execute(sprintf('DROP TABLE IF EXISTS fuzzphony_%1$s, fuzzphony_%1$s__next, fuzzphony_%1$s__changes CASCADE', $name));
        $this->connection->execute(sprintf('CREATE TABLE fz_%s_doc (id bigint PRIMARY KEY, title text NOT NULL, body text NOT NULL, tag text NOT NULL)', $name));
        foreach (static::rows() as $id => [$title, $body, $tag]) {
            $this->connection->execute(sprintf('INSERT INTO fz_%s_doc (id, title, body, tag) VALUES (:id, :t, :b, :g)', $name), ['id' => $id, 't' => $title, 'b' => $body, 'g' => $tag]);
        }
        $index = IndexDefinition::builder($name)->fromTable(sprintf('fz_%s_doc', $name))->field('title', 'A', fuzzy: true, analyzer: static::analyzer())->field('body', 'B', analyzer: static::analyzer())->field('tag', 'C')
            ->language('simple')->sync('manual')->synonyms(array_map(static fn(array $g): array => $g[1], static::synonyms()))->build();
        $this->fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$index]));
        $this->fuzzphony->schema()->apply($this->connection);
        $this->fuzzphony->reindex($name);
    }

    /** @return list<int|string> */
    protected function ids(string $query, bool $typo = false): array
    {
        $search = $this->fuzzphony->in(static::corpus())->query($query);
        if (!$typo) {
            $search = $search->thresholds(['typo' => ['mode' => 'never']]);
        }

        return $search->get()->ids();
    }

    /**
     * Recall and precision of a list of [query, expected ids] over the whole corpus (micro-averaged), written to the system temp directory
     * for the report, and asserted against a floor.
     *
     * @param iterable<string, array{string, list<int>}> $cases
     *
     * @return array{recall: float, precision: float, queries: int}
     */
    protected function measure(string $label, iterable $cases): array
    {
        $relevant = 0;
        $found = 0;
        $returned = 0;
        $queries = 0;
        foreach ($cases as [$query, $expected]) {
            $got = $this->ids($query);
            $relevant += count($expected);
            $returned += count($got);
            $found += count(array_intersect($expected, $got));
            ++$queries;
        }
        $result = ['recall' => $relevant === 0 ? 1.0 : $found / $relevant * 1.0, 'precision' => $returned === 0 ? 1.0 : $found / $returned * 1.0, 'queries' => $queries];
        @mkdir(sys_get_temp_dir() . '/fz117', 0777, true);
        file_put_contents(sys_get_temp_dir() . '/fz117/metrics-' . $label . '.json', json_encode($result + ['relevant' => $relevant, 'returned' => $returned, 'found' => $found]));

        return $result;
    }
}
