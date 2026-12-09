<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Search\Access;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Search\SearchGate;
use Fuzzphony\Core\Search\SearchGuard;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use PHPUnit\Framework\TestCase;

/** SearchBuilder::with() on indexes identified by several columns: the source row is found by its decoded key, typed parts included. */
final class CompositeIdReturnedFieldsTest extends TestCase
{
    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->drop();
        $this->connection->execute('CREATE TABLE fz_crf_line (tenant text NOT NULL, line_no integer NOT NULL, title text NOT NULL, slug text, secret text, tid integer NOT NULL, PRIMARY KEY (tenant, line_no))');
        $this->connection->execute("INSERT INTO fz_crf_line VALUES ('a|b', 1, 'Wireless mouse', 'pipe-mouse', 'margin zebrafish', 1), ('a', 1, 'Wireless mouse twin', 'plain-mouse', 'twin secret', 2), ('%', 2, 'Wired keyboard', 'percent-keyboard', 'plain', 1)");
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->drop();
    }

    private function drop(): void
    {
        foreach (['crf_lines', 'crf_tenant'] as $name) {
            $this->connection->execute(sprintf('DROP TABLE IF EXISTS fuzzphony_%1$s, fuzzphony_%1$s__next, fuzzphony_%1$s__changes, fuzzphony_%1$s__vocab CASCADE', $name));
        }
        $this->connection->execute('DROP TABLE IF EXISTS fz_crf_line CASCADE');
    }

    private function build(?SearchGate $gate = null): Fuzzphony
    {
        $lines = IndexDefinition::builder('crf_lines')
            ->fromTable('fz_crf_line', ['tenant', 'line_no'])->idType(['tenant' => 'string', 'line_no' => 'int'])
            ->field('title', 'A', fuzzy: true)
            ->field('secret', 'C', granted: 'ROLE_BOSS')
            ->language('english')->sync('manual')
            ->returnable('title', 'slug', 'secret', 'line_no')
            ->build();
        $tenant = IndexDefinition::builder('crf_tenant')
            ->fromTable('fz_crf_line', ['tenant', 'line_no'])->idType(['tenant' => 'string', 'line_no' => 'int'])
            ->field('title', 'A')
            ->filter('tid', 'int')->tenant('tid')
            ->language('english')->sync('manual')
            ->returnable('slug')
            ->build();
        $fz = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$lines, $tenant]), $gate);
        $fz->schema()->apply($this->connection);
        $fz->reindex('crf_lines');
        $fz->reindex('crf_tenant');

        return $fz;
    }

    private static function guarded(): SearchGate
    {
        return new SearchGate(guards: [new class implements SearchGuard {
            #[\Override]
            public function check(IndexDefinition $index, Actor $actor, bool $charge = true): Access
            {
                return $actor->user === 'boss' ? Access::all() : Access::only(array_values(array_diff($index->fieldNames(), ['secret'])));
            }
        }]);
    }

    public function testEveryHitGetsTheValuesOfItsOwnRow(): void
    {
        $hits = $this->build()->in('crf_lines')->query('mouse')->thresholds(['typo' => ['mode' => 'never']])->with('slug', 'line_no')->get()->hits;
        $byId = [];
        foreach ($hits as $hit) {
            $byId[$hit->id] = $hit->data;
        }
        ksort($byId);

        self::assertSame(['a%7Cb|1' => ['slug' => 'pipe-mouse', 'line_no' => 1], 'a|1' => ['slug' => 'plain-mouse', 'line_no' => 1]], $byId, 'the lookalike keys a|b,1 and a,1 never swap their rows');
    }

    public function testARowThatIsGoneComesBackWithoutData(): void
    {
        $fz = $this->build();
        $this->connection->execute("DELETE FROM fz_crf_line WHERE tenant = '%'");

        self::assertSame([], $fz->in('crf_lines')->query('keyboard')->with('slug')->get()->hits[0]->data);
    }

    public function testAGrantedFieldIsReturnedOnlyToWhoHoldsIt(): void
    {
        $fz = $this->build(self::guarded());
        $boss = $fz->in('crf_lines')->query('keyboard')->asActor(new Actor(user: 'boss'));
        self::assertSame(['title' => 'Wired keyboard', 'secret' => 'plain'], $boss->with('title', 'secret')->get()->hits[0]->data);

        $ada = $fz->in('crf_lines')->query('keyboard')->asActor(new Actor(user: 'ada'));
        $hit = $ada->with()->get()->hits[0];
        self::assertSame('%25|2', $hit->id, 'the key identifies the hit whatever the viewer may read');
        self::assertSame(['title' => 'Wired keyboard', 'slug' => 'percent-keyboard', 'line_no' => 2], $hit->data);
        $this->expectException(InvalidQuery::class);
        $ada->with('secret')->get();
    }

    public function testATenantGetsOnlyItsOwnRows(): void
    {
        $fz = $this->build();
        $hits = $fz->in('crf_tenant')->forTenant(2)->query('mouse')->with('slug')->get()->hits;

        self::assertCount(1, $hits);
        self::assertSame('a|1', $hits[0]->id);
        self::assertSame(['slug' => 'plain-mouse'], $hits[0]->data);
    }
}
