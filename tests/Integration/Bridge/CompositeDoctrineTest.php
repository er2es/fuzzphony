<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Bridge;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Fuzzphony\Bridge\Doctrine\DoctrineIndexDiscovery;
use Fuzzphony\Bridge\Doctrine\DoctrineNamingStrategy;
use Fuzzphony\Bridge\Doctrine\EntityLoader;
use Fuzzphony\Bridge\Doctrine\OrmSyncListener;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Search\Hit;
use Fuzzphony\Core\Sync\ImmediateRefreshDispatcher;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Tests\Fixtures\DoctrineComposite\CustOrder;
use Fuzzphony\Tests\Fixtures\DoctrineComposite\OrderLine;
use Fuzzphony\Tests\Fixtures\DoctrineComposite\Part;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;

/** Doctrine entities with a composite identifier: mapping, orm sync, and loading hits by their composite key. */
final class CompositeDoctrineTest extends TestCase
{
    private Connection $connection;
    private EntityManagerInterface $em;
    private Fuzzphony $fuzzphony;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->drop();
        $this->connection->execute('CREATE TABLE fz_cc_order (id integer PRIMARY KEY)');
        $this->connection->execute('CREATE TABLE fz_cc_order_line (order_id integer NOT NULL REFERENCES fz_cc_order (id), line_no integer NOT NULL, name text NOT NULL, PRIMARY KEY (order_id, line_no))');
        $this->connection->execute('CREATE TABLE fz_cc_part (tenant varchar(100) NOT NULL, no integer NOT NULL, label text NOT NULL, PRIMARY KEY (tenant, no))');
        $this->em = new EntityManager(DoctrineTestCase::dbalConnection(), DoctrineTestCase::attributeConfig([__DIR__ . '/../../Fixtures/DoctrineComposite']));
        $registry = new IndexRegistry(new DoctrineIndexDiscovery($this->em)->discover());
        $engine = new PostgresEngine($this->connection);
        $this->fuzzphony = new Fuzzphony($engine, $registry);
        $this->fuzzphony->schema()->apply($this->connection);
        $this->em->getEventManager()->addEventListener(['postPersist', 'postUpdate', 'preRemove', 'postFlush'], new OrmSyncListener(new ImmediateRefreshDispatcher($engine), $registry));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->drop();
    }

    private function drop(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_cc_order_line, fz_cc_order, fz_cc_part, fuzzphony_order_lines, fuzzphony_parts, fuzzphony_cc_site CASCADE');
        foreach (['order_lines', 'part', 'cc_site'] as $name) {
            $this->connection->execute(sprintf('DROP TABLE IF EXISTS fuzzphony_%1$s__changes, fuzzphony_%1$s__next, fuzzphony_%1$s__vocab CASCADE', $name));
        }
    }

    public function testTheMappingGivesTheKeyColumnsAndTypes(): void
    {
        $naming = new DoctrineNamingStrategy($this->em);

        self::assertSame(['order_id' => IdType::Int, 'line_no' => IdType::Int], $naming->idColumns(OrderLine::class), 'an association part is its join column, typed like the target id');
        self::assertSame(['tenant' => IdType::String, 'no' => IdType::Int], $naming->idColumns(Part::class));
        self::assertSame(['order_id', 'line_no'], $this->fuzzphony->definition('order_lines')->compositeKey()?->names());
    }

    public function testFlushingEntitiesKeepsTheIndexInSyncAndHitsLoadByKey(): void
    {
        $order = new CustOrder(10);
        $this->em->persist($order);
        $this->em->persist(new OrderLine($order, 1, 'blue widget'));
        $this->em->persist(new OrderLine($order, 2, 'red widget'));
        $this->em->persist(new Part('a|b', 1, 'pipe widget'));
        $this->em->persist(new Part('%', 2, 'percent widget'));
        $this->em->persist(new Part('é', 3, 'accent widget'));
        $this->em->flush();

        $lines = $this->fuzzphony->in('order_lines')->query('widget')->get();
        self::assertEqualsCanonicalizing(['10|1', '10|2'], $lines->ids());
        $hit = $this->fuzzphony->in('order_lines')->query('blue')->get()->hits[0];
        self::assertSame('10|1', $hit->id);
        self::assertSame(['order_id' => 10, 'line_no' => 1], $hit->idParts);

        $loader = new EntityLoader($this->em, $this->fuzzphony);
        $loaded = $loader->load($this->fuzzphony->in('order_lines')->query('widget')->get(), OrderLine::class);
        self::assertEqualsCanonicalizing(['blue widget', 'red widget'], array_map(static fn(array $r): string => $r['entity']->name, $loaded));

        $parts = $this->fuzzphony->in('parts')->query('widget')->get();
        self::assertEqualsCanonicalizing(['a%7Cb|1', '%25|2', 'é|3'], $parts->ids());
        $entities = $loader->loadHits($parts);
        self::assertCount(3, $entities);
        self::assertEqualsCanonicalizing(['a|b', '%', 'é'], array_map(static fn(Part $p): string => $p->tenant, array_filter($entities, static fn(object $e): bool => $e instanceof Part)));

        $loaded[0]['entity']->name = 'green gizmo';
        $this->em->flush();
        self::assertSame(['10|' . $loaded[0]['entity']->lineNo], $this->fuzzphony->in('order_lines')->query('gizmo')->get()->ids());

        $this->em->remove($loaded[1]['entity']);
        $this->em->flush();
        self::assertCount(1, $this->fuzzphony->in('order_lines')->query('widget gizmo')->get()->hits, 'the removed line left the index');
    }

    /** @param array<string, int|string>|null $parts */
    private static function hit(string $id, ?array $parts): Hit
    {
        return new Hit('parts', $id, 1.0, new \Fuzzphony\Core\Search\ScoreBreakdown(), idParts: $parts);
    }

    public function testAHitWithoutKeyPartsOrWithAPartThatIsNoValueOfItsFieldIsSkipped(): void
    {
        $this->em->persist(new Part('acme', 5, 'steady widget'));
        $this->em->flush();
        $this->em->clear();
        $good = $this->fuzzphony->in('parts')->query('steady')->get()->hits[0];
        $result = new \Fuzzphony\Core\Search\SearchResult([self::hit('x1', null), self::hit('x2', ['tenant' => 'acme']), self::hit('x3', ['tenant' => 'acme', 'no' => 'not a number']), $good], 4, false, 0.0, false, [], 10, 0);

        $loaded = new EntityLoader($this->em, $this->fuzzphony)->load($result, Part::class);

        self::assertCount(1, $loaded, 'only the hit that carries both parts as values of their fields');
        self::assertSame('steady widget', $loaded[0]['entity']->label);
    }

    public function testLoadingMoreThanOneBatchAndSkippingWhatIsGone(): void
    {
        for ($i = 1; $i <= 620; $i++) {
            $this->em->persist(new Part($i % 2 === 0 ? 'even|' : 'odd%', $i, 'bulk widget ' . $i));
        }
        $this->em->flush();
        $this->em->clear();

        $result = $this->fuzzphony->in('parts')->query('bulk')->limit(620)->get();
        self::assertCount(620, $result->hits);
        $this->connection->execute("DELETE FROM fz_cc_part WHERE no = 7");
        $loaded = new EntityLoader($this->em, $this->fuzzphony)->load($result, Part::class);

        self::assertCount(619, $loaded, 'a hit whose row vanished is skipped');
        self::assertSame($result->hits[0]->id, $loaded[0]['hit']->id, 'the ranking order is kept');
    }

    public function testAMultiSourceIndexWithCompositeSourcesFollowsFlushesAndLoadsByKindAndKey(): void
    {
        $site = IndexDefinition::builder('cc_site')
            ->source('part', 'SELECT tenant, no, label FROM fz_cc_part', entity: Part::class, idType: ['tenant' => 'string', 'no' => 'int'], idColumn: ['tenant', 'no'])
            ->source('line', 'SELECT order_id, line_no, name AS label FROM fz_cc_order_line', entity: OrderLine::class, idType: 'int', idColumn: ['order_id', 'line_no'])
            ->field('label', 'A')->language('english')->sync('orm')->build();
        $registry = new IndexRegistry([...new DoctrineIndexDiscovery($this->em)->discover(), $site]);
        $engine = new PostgresEngine($this->connection);
        $fuzzphony = new Fuzzphony($engine, $registry);
        $fuzzphony->schema()->apply($this->connection);
        $em = new EntityManager(DoctrineTestCase::dbalConnection(), DoctrineTestCase::attributeConfig([__DIR__ . '/../../Fixtures/DoctrineComposite']));
        $em->getEventManager()->addEventListener(['postPersist', 'postUpdate', 'preRemove', 'postFlush'], new OrmSyncListener(new ImmediateRefreshDispatcher($engine), $registry));

        $order = new CustOrder(10);
        $em->persist($order);
        $em->persist(new OrderLine($order, 1, 'blue widget'));
        $em->persist(new Part('a|b', 1, 'pipe widget'));
        $em->flush();

        $hits = $fuzzphony->in('cc_site')->query('widget')->get()->hits;
        $keys = array_map(static fn(Hit $h): string => $h->kind . ':' . $h->id, $hits);
        sort($keys);
        self::assertSame(['line:10|1', 'part:a%7Cb|1'], $keys);
        $entities = new EntityLoader($em, $fuzzphony)->loadHits($hits);
        self::assertCount(2, $entities);
        $labels = array_map(static fn(object $e): string => $e instanceof Part ? $e->label : ($e instanceof OrderLine ? $e->name : ''), $entities);
        sort($labels);
        self::assertSame(['blue widget', 'pipe widget'], $labels);

        foreach ($entities as $entity) {
            $em->remove($entity);
        }
        $em->flush();
        self::assertSame([], $fuzzphony->in('cc_site')->query('widget')->get()->hits, 'a removed entity leaves the index');
    }
}
