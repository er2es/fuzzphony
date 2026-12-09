<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\AccessDenied;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Search\Access;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Search\FieldRestrictingGuard;
use PHPUnit\Framework\TestCase;

/** A filter over the column of a `granted` field must not hand its values to a viewer who lacks the grant (where, whereIn, facets). */
final class GrantedFilterTest extends TestCase
{
    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->connection->execute('DROP TABLE IF EXISTS fz_gf_doc, fuzzphony_gf_docs, fuzzphony_gf_docs__vocab, fuzzphony_gf_docs__next, fuzzphony_gf_docs__changes CASCADE');
        $this->connection->execute('CREATE TABLE fz_gf_doc (id bigint PRIMARY KEY, title text NOT NULL, secret text NOT NULL, kind text NOT NULL)');
        $this->connection->execute("INSERT INTO fz_gf_doc VALUES (1, 'Plain notebook', 'zebrafish', 'a'), (2, 'Desk lamp', 'plain', 'b')");
    }

    private function fuzzphony(): Fuzzphony
    {
        $index = IndexDefinition::builder('gf_docs')->fromQuery('SELECT id, title, secret, kind FROM fz_gf_doc')
            ->field('title', 'A')->field('secret', 'C', granted: 'ROLE_BOSS')
            ->filter('secret', 'string')->filter('sec_alias', 'string', column: 'secret')->filter('kind', 'string')
            ->language('english')->sync('manual')->build();
        $guard = new class implements FieldRestrictingGuard {
            #[\Override]
            public function check(IndexDefinition $index, Actor $actor, bool $charge = true): Access
            {
                return $actor->user === 'boss' ? Access::all() : Access::only(['title']);
            }
        };
        $fuzzphony = Fuzzphony::postgres($this->connection, [$index], guards: [$guard]);
        $fuzzphony->schema()->apply($this->connection);
        $fuzzphony->reindex('gf_docs');

        return $fuzzphony;
    }

    public function testAClerkCannotFilterOrFacetOnTheColumnOfAGrantedField(): void
    {
        $fz = $this->fuzzphony();
        $clerk = new Actor(user: 'clerk');
        $boss = new Actor(user: 'boss');
        self::assertSame([1], $fz->in('gf_docs')->query('')->where('secret', 'zebrafish')->asActor($boss)->get()->ids());
        self::assertNotSame([], $fz->in('gf_docs')->query('')->facets('secret')->asActor($boss)->get()->facets);
        // an unrelated filter stays usable for the clerk
        self::assertSame([1], $fz->in('gf_docs')->query('')->where('kind', 'a')->asActor($clerk)->get()->ids());
        foreach ([
            static fn(Fuzzphony $f) => $f->in('gf_docs')->query('')->where('secret', 'zebrafish')->asActor($clerk)->get(),
            static fn(Fuzzphony $f) => $f->in('gf_docs')->query('')->whereIn('sec_alias', ['zebrafish'])->asActor($clerk)->get(),
            static fn(Fuzzphony $f) => $f->in('gf_docs')->query('')->facets('secret')->asActor($clerk)->get(),
        ] as $probe) {
            try {
                $probe($fz);
                self::fail('the clerk must be refused');
            } catch (AccessDenied $e) {
                self::assertStringContainsString('may not see', $e->getMessage());
            }
        }
    }
}
