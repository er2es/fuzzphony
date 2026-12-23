<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Bridge;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Fuzzphony\Bridge\Doctrine\RankedIds;
use Fuzzphony\Tests\Fixtures\DoctrineCode\Coded;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;

/** The order of a list of ids on a Doctrine query: every id text survives the trip through one array parameter. */
final class RankedIdsTest extends TestCase
{
    private const array CODES = ['plain', 'with,comma', 'with "quote"', 'back\\slash', '{braces}', 'NULL', ' spaces ', "it's", 'ékezet'];

    private EntityManagerInterface $em;

    #[\Override]
    protected function setUp(): void
    {
        $connection = PostgresTestCase::connect();
        $connection->execute('DROP TABLE IF EXISTS fz_coded CASCADE');
        $connection->execute('CREATE TABLE fz_coded (code text PRIMARY KEY)');
        foreach ([...self::CODES, 'not asked for'] as $code) {
            $connection->execute('INSERT INTO fz_coded (code) VALUES (:c)', ['c' => $code]);
        }
        $this->em = new EntityManager(DoctrineTestCase::dbalConnection(), DoctrineTestCase::attributeConfig([__DIR__ . '/../../Fixtures/DoctrineCode']));
    }

    #[\Override]
    protected function tearDown(): void
    {
        PostgresTestCase::connect()->execute('DROP TABLE IF EXISTS fz_coded CASCADE');
    }

    public function testRowsComeBackInTheOrderOfTheIdsWhateverTheIdTextIs(): void
    {
        $ids = array_reverse(self::CODES);
        $query = $this->em->getRepository(Coded::class)->createQueryBuilder('c');
        RankedIds::only($query, 'code', $ids, 'wanted');
        RankedIds::order($query, 'code', RankedIds::positions($ids), 'wanted_order');

        /** @var list<Coded> $rows */
        $rows = $query->getQuery()->getResult();
        self::assertSame($ids, array_map(static fn(Coded $row): string => $row->code, $rows));
    }

    public function testTheOrderComesBeforeAnOrderAddedLaterAndSurvivesThePaginator(): void
    {
        $ids = ['plain', 'NULL', '{braces}'];
        $query = $this->em->getRepository(Coded::class)->createQueryBuilder('c');
        RankedIds::only($query, 'code', $ids, 'wanted');
        RankedIds::order($query, 'code', RankedIds::positions($ids), 'wanted_order');
        $query->addOrderBy('c.code', 'ASC')->setFirstResult(1)->setMaxResults(2);

        $page = new Paginator($query);
        self::assertCount(3, $page);
        $codes = [];
        foreach ($page as $row) {
            self::assertInstanceOf(Coded::class, $row);
            $codes[] = $row->code;
        }
        self::assertSame(['NULL', '{braces}'], $codes);
    }

    public function testIdsOfOnePositionKeepTheOrderAddedLater(): void
    {
        $query = $this->em->getRepository(Coded::class)->createQueryBuilder('c');
        RankedIds::only($query, 'code', ['NULL', 'plain', '{braces}'], 'wanted');
        RankedIds::order($query, 'code', ['NULL' => 1, '{braces}' => 0, 'plain' => 1], 'wanted_order');
        $query->addOrderBy('c.code', 'DESC');

        /** @var list<Coded> $rows */
        $rows = $query->getQuery()->getResult();
        self::assertSame(['{braces}', 'plain', 'NULL'], array_map(static fn(Coded $row): string => $row->code, $rows));
    }

    public function testNoIdsMatchNothing(): void
    {
        $query = $this->em->getRepository(Coded::class)->createQueryBuilder('c');
        RankedIds::only($query, 'code', [], 'wanted');

        self::assertSame([], $query->getQuery()->getResult());
    }
}
