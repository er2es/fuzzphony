<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\CompositeKey;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Engine\Postgres\Sql\KeySql;
use Fuzzphony\Tests\Unit\Core\Definition\CompositeKeyTest;
use PHPUnit\Framework\TestCase;

/** PostgreSQL and PHP build and take apart a composite key byte for byte the same way. */
final class CompositeKeySqlAgreementTest extends TestCase
{
    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
    }

    public function testStringPartsEncodeAndDecodeIdenticallyInSqlAndPhp(): void
    {
        foreach (CompositeKeyTest::adversarialParts() as $parts) {
            $key = new CompositeKey(array_fill_keys(array_map(static fn(int $i): string => 'p' . $i, array_keys($parts)), IdType::String));
            $params = [];
            $expressions = [];
            foreach ($parts as $i => $part) {
                $params['p' . $i] = $part;
                $expressions[] = sprintf('CAST(:p%d AS text)', $i);
            }
            $sql = KeySql::encode($key, $expressions);
            $encoded = $this->connection->fetchValue('SELECT ' . $sql, $params);

            self::assertSame(CompositeKey::encode($parts), $encoded);
            $decoded = $this->connection->fetchValue(
                sprintf('SELECT json_agg(%s ORDER BY o) FROM unnest(string_to_array(CAST(:k AS text), %s)) WITH ORDINALITY AS u(p, o)', KeySql::decodePart('u.p'), "'|'"),
                ['k' => $encoded],
            );
            self::assertSame($parts, json_decode(is_string($decoded) ? $decoded : '', true), 'decoded in SQL: ' . json_encode($parts));
        }
    }

    public function testIntAndUuidPartsAreTheirCanonicalText(): void
    {
        $key = new CompositeKey(['a' => IdType::Int, 'b' => IdType::Uuid, 'c' => IdType::Int]);
        $sql = KeySql::encode($key, ['CAST(:a AS bigint)', 'CAST(:b AS uuid)', 'CAST(:c AS integer)']);

        foreach ([['-9223372036854775808', '0A0B0C0D-0000-4000-8000-0000000000FF', '7'], ['9223372036854775807', '{0a0b0c0d-0000-4000-8000-0000000000ff}', '-2147483648']] as [$a, $b, $c]) {
            $encoded = $this->connection->fetchValue('SELECT ' . $sql, ['a' => $a, 'b' => $b, 'c' => $c]);

            self::assertSame($key->canonical(['a' => $a, 'b' => strtolower(trim($b, '{}')), 'c' => $c]), $encoded);
        }
    }

    public function testANullPartMakesTheWholeKeyNull(): void
    {
        $key = new CompositeKey(['a' => IdType::Int, 'b' => IdType::String]);

        self::assertNull($this->connection->fetchValue('SELECT ' . KeySql::encode($key, ['CAST(NULL AS bigint)', "'x'"])));
        self::assertNull($this->connection->fetchValue('SELECT ' . KeySql::encode($key, ['1', 'CAST(NULL AS text)'])));
    }
}
