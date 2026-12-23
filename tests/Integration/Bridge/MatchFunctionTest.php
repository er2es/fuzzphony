<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Bridge;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Fuzzphony\Bridge\Doctrine\MatchFunction;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Tests\Fixtures\DoctrineCode\Coded;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;

/** The rows a query of the index selects, as a condition of a Doctrine query. */
final class MatchFunctionTest extends TestCase
{
    private EntityManagerInterface $em;

    #[\Override]
    protected function setUp(): void
    {
        $connection = PostgresTestCase::connect();
        $connection->execute('DROP TABLE IF EXISTS fz_coded CASCADE');
        $connection->execute("CREATE TABLE fz_coded AS SELECT 'c' || n AS code FROM generate_series(1, 5000) AS n");
        $connection->execute('ALTER TABLE fz_coded ADD PRIMARY KEY (code)');
        $connection->execute('ANALYZE fz_coded');
        $this->em = new EntityManager(DoctrineTestCase::dbalConnection(), DoctrineTestCase::attributeConfig([__DIR__ . '/../../Fixtures/DoctrineCode']));
    }

    #[\Override]
    protected function tearDown(): void
    {
        PostgresTestCase::connect()->execute('DROP TABLE IF EXISTS fz_coded CASCADE');
    }

    public function testParametersMayBeUsedInAnyOrderAndMoreThanOnceBetweenOtherConditions(): void
    {
        $query = $this->em->getRepository(Coded::class)->createQueryBuilder('c');
        $query->andWhere('c.code <> :other')
            ->andWhere(MatchFunction::condition($query, 'c.code', "SELECT x FROM unnest(CAST({ids} AS text[])) AS x WHERE x <> {not} AND x <> 'it''s' AND {not} <> 'c1'", ['not', 'ids']))
            ->andWhere('c.code <> :last')
            ->setParameter('ids', '{c1,c2,c3,c4,c5,missing}')->setParameter('not', 'c2')->setParameter('other', 'c3')->setParameter('last', 'c4')
            ->orderBy('c.code')->setMaxResults(1);

        $page = new Paginator($query);
        self::assertCount(2, $page);
        self::assertSame(['c1'], array_map(static fn(mixed $row): string => $row instanceof Coded ? $row->code : '', iterator_to_array($page, false)));
    }

    public function testPostgresLooksTheRowsUpInsteadOfReadingTheTable(): void
    {
        $query = $this->em->getRepository(Coded::class)->createQueryBuilder('c');
        $query->andWhere(MatchFunction::condition($query, 'c.code', 'SELECT x FROM unnest(CAST({ids} AS text[])) AS x', ['ids']))->setParameter('ids', '{c1,c2}');
        $sql = $query->getQuery()->getSQL();
        self::assertIsString($sql);

        $plan = implode("\n", array_map(static fn(array $row): string => Coerce::str($row['QUERY PLAN']), PostgresTestCase::connect()->fetchAll('EXPLAIN ' . str_replace('?', "'{c1,c2}'", $sql))));
        self::assertStringContainsString('Nested Loop', $plan);
        self::assertStringNotContainsString('Seq Scan', $plan);
        self::assertStringNotContainsString('SubPlan', $plan);
    }
}
