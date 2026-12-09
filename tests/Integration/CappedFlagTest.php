<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\SchemaNotApplied;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use PHPUnit\Framework\TestCase;

/**
 * The sidecar column `tsv_capped` (true when the joined vector `tsv` reached position 16 383): the later fields' vectors are read
 * for a phrase or a scoped word only for a document that is capped, or not known to be (NULL); an install without the column fails with SchemaNotApplied. Index order: notes (long in the capped document), title, body, secret.
 */
final class CappedFlagTest extends TestCase
{
    private const array QUERIES = ['"word1 word2"', 'secret:word1', 'title:"word1 word2"', 'word1-word2', 'word1 -"word1 word2"', '"ends word1"'];

    private Connection $connection;
    private Fuzzphony $fuzzphony;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->connection->execute('DROP TABLE IF EXISTS fz_cap_doc, fuzzphony_cap_docs, fuzzphony_cap_docs__vocab, fuzzphony_cap_docs__next, fuzzphony_cap_docs__changes CASCADE');
        $this->connection->execute('CREATE TABLE fz_cap_doc (id bigint PRIMARY KEY, notes text NOT NULL, title text NOT NULL, body text NOT NULL, secret text NOT NULL)');
        $filler = implode(' ', array_map(static fn(int $i): string => 'h' . $i, range(1, 17_000)));
        // 1 and 3 have the long field, 2 and 4 a short one; 3 and 4 hold the words in other fields
        foreach ([[1, $filler, 'word1 word2', 'plain', 'word1'], [2, 'x', 'word1 word2', 'plain', 'word1'], [3, $filler, 'plain', 'ends word1', 'word2 start'], [4, 'x', 'plain', 'ends word1', 'word2 start']] as [$id, $notes, $title, $body, $secret]) {
            $this->connection->execute('INSERT INTO fz_cap_doc VALUES (:id, :notes, :title, :body, :secret)', ['id' => $id, 'notes' => $notes, 'title' => $title, 'body' => $body, 'secret' => $secret]);
        }
        $this->fuzzphony = $this->engine();
        $this->fuzzphony->schema()->apply($this->connection);
        $this->fuzzphony->reindex('cap_docs');
    }

    /** A fresh engine: it asks again whether the column is there. */
    private function engine(): Fuzzphony
    {
        $builder = IndexDefinition::builder('cap_docs')->fromQuery('SELECT id, notes, title, body, secret FROM fz_cap_doc');
        foreach (['notes' => 'A', 'title' => 'B', 'body' => 'C', 'secret' => 'D'] as $name => $weight) {
            $builder = $builder->field($name, $weight, fuzzy: false);
        }

        return new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$builder->language('english')->sync('manual')->build()]));
    }

    /** @return array<string, list<int|string>> the ids each query finds, in all three fuzzy modes the same */
    private function found(Fuzzphony $fuzzphony): array
    {
        $found = [];
        foreach (self::QUERIES as $text) {
            $ids = function (string $mode) use ($fuzzphony, $text): array {
                $hits = array_map(static fn($hit): int|string => $hit->id, $fuzzphony->in('cap_docs')->query($text)->thresholds(['typo' => ['mode' => $mode]])->get()->hits);
                sort($hits);

                return $hits;
            };
            $never = $ids('never');
            self::assertSame($never, $ids('fallback'), $text . ' fallback');
            self::assertSame($never, $ids('always'), $text . ' always');
            $found[$text] = $never;
        }

        return $found;
    }

    /** @return array<int, bool|null> */
    private function flags(): array
    {
        $flags = [];
        foreach ($this->connection->fetchAll('SELECT id, tsv_capped FROM fuzzphony_cap_docs ORDER BY id') as $row) {
            $flags[Coerce::int($row['id'])] = $row['tsv_capped'] === null ? null : ($row['tsv_capped'] === true || $row['tsv_capped'] === 't' || $row['tsv_capped'] === '1');
        }

        return $flags;
    }

    /** What every document that holds the words must give, with the flag right, NULL or the column missing. */
    private const array EXPECTED = [
        '"word1 word2"' => [1, 2, 3, 4],
        'secret:word1' => [1, 2],
        'title:"word1 word2"' => [1, 2],
        'word1-word2' => [1, 2, 3, 4],
        'word1 -"word1 word2"' => [],
        '"ends word1"' => [3, 4],
    ];

    public function testTheReindexSetsTheFlagFromTheJoinedVector(): void
    {
        self::assertSame([1 => true, 2 => false, 3 => true, 4 => false], $this->flags());
        self::assertSame(self::EXPECTED, $this->found($this->fuzzphony));
    }

    public function testARefreshOfOneDocumentSetsItsFlag(): void
    {
        $this->connection->execute("UPDATE fz_cap_doc SET notes = 'short' WHERE id = 1");
        $this->connection->execute("UPDATE fz_cap_doc SET notes = (SELECT string_agg('g' || g, ' ') FROM generate_series(1, 16400) g) WHERE id = 4");
        $this->fuzzphony->refresh('cap_docs', [1, 4]);

        self::assertSame([1 => false, 2 => false, 3 => true, 4 => true], $this->flags());
    }

    public function testAnUnknownFlagIsTreatedAsCapped(): void
    {
        $this->connection->execute('UPDATE fuzzphony_cap_docs SET tsv_capped = NULL');

        self::assertSame([1 => null, 2 => null, 3 => null, 4 => null], $this->flags());
        self::assertSame(self::EXPECTED, $this->found($this->engine()));
    }

    public function testTheFlagDecidesWhetherTheLaterFieldsAreRead(): void
    {
        // a wrong "false" on a capped document hides what only the later fields' vectors show: the flag is the contract
        $this->connection->execute('UPDATE fuzzphony_cap_docs SET tsv_capped = false');
        $found = $this->found($this->engine());

        self::assertSame([2, 4], $found['"word1 word2"'] ?? null, 'title phrase of the capped documents 1 and 3 is not looked for');
        self::assertSame([1, 2], $found['secret:word1'], 'a scoped word needs no flag: the field decides');
    }

    public function testWithoutTheColumnTheFirstSearchAndRefreshFailWithOneClearException(): void
    {
        $this->connection->execute('ALTER TABLE fuzzphony_cap_docs DROP COLUMN tsv_capped');
        $fuzzphony = $this->engine();

        try {
            $fuzzphony->in('cap_docs')->query('"word1 word2"')->get();
            self::fail('a phrase on an index without the column must not run');
        } catch (SchemaNotApplied $e) {
            self::assertStringContainsString('missing: tsv_capped', $e->getMessage());
            self::assertStringContainsString('fuzzphony:schema --apply', $e->getMessage());
        }
        try {
            $fuzzphony->refresh('cap_docs', [1]);
            self::fail('a refresh on an index without the column must not run');
        } catch (SchemaNotApplied $e) {
            self::assertStringContainsString('missing: tsv_capped', $e->getMessage());
        }

        $drift = array_values(array_filter($fuzzphony->inspect('cap_docs')->checks, static fn($check): bool => $check->name === 'Sidecar columns' && $check->status === CheckStatus::Error));
        self::assertCount(1, $drift);
        self::assertStringContainsString('missing: tsv_capped', $drift[0]->message);
        self::assertStringContainsString('fuzzphony:schema --apply', (string) $drift[0]->fix);

        $this->fuzzphony->schema()->apply($this->connection);
        self::assertSame(self::EXPECTED, $this->found($this->engine()), 'applying the schema is the whole remedy');
    }

    public function testApplyingTheSchemaAddsTheColumnAndTheReindexFillsIt(): void
    {
        $this->connection->execute('ALTER TABLE fuzzphony_cap_docs DROP COLUMN tsv_capped');
        $this->fuzzphony->schema()->apply($this->connection);
        $this->fuzzphony->schema()->apply($this->connection); // again: the column is there, nothing to add

        self::assertSame([1 => null, 2 => null, 3 => null, 4 => null], $this->flags(), 'documents written before the column have no answer yet');
        self::assertSame(self::EXPECTED, $this->found($this->engine()));
        $this->fuzzphony->reindex('cap_docs');
        self::assertSame([1 => true, 2 => false, 3 => true, 4 => false], $this->flags());
    }

    public function testTheFastStatementReadsTheLaterFieldsOnlyForACappedDocument(): void
    {
        $sql = (string) preg_replace('/\s+/', ' ', $this->fuzzphony->in('cap_docs')->query('"word1 word2"')->thresholds(['typo' => ['mode' => 'never']])->explain()->statements[0]['sql']);

        self::assertStringContainsString('s.tsv @@ q.sft0 OR (s.tsv_capped IS NOT FALSE AND EXISTS (SELECT 1 FROM "public"."fuzzphony_cap_docs" AS c WHERE c.id = s.id AND ((c."t_title" || c."t_body" || c."t_secret") @@ q.sft0 OR ', $sql);
        self::assertStringContainsString('CASE WHEN s.tsv_capped IS NOT FALSE AND NOT (s.tsv @@ q.tsq) THEN (SELECT GREATEST(', $sql);
        // the scanned row's later fields are never named outside the subquery: PostgreSQL would fetch them for every row
        self::assertStringNotContainsString(' s."t_secret"', $sql);
    }

    /** @param list<array{int, string, string}> $rows id, notes, title */
    private function load(array $rows): void
    {
        $this->connection->execute('DELETE FROM fz_cap_doc');
        foreach ($rows as [$id, $notes, $title]) {
            $this->connection->execute('INSERT INTO fz_cap_doc VALUES (:id, :notes, :title, :body, :secret)', ['id' => $id, 'notes' => $notes, 'title' => $title, 'body' => 'plain', 'secret' => 'plain']);
        }
        $this->fuzzphony->reindex('cap_docs');
    }

    /** @return list<int|string> */
    private function ids(Fuzzphony $fuzzphony, string $text, string $mode = 'never'): array
    {
        $ids = array_map(static fn($hit): int|string => $hit->id, $fuzzphony->in('cap_docs')->query($text)->thresholds(['typo' => ['mode' => $mode]])->get()->hits);
        sort($ids);

        return $ids;
    }

    public function testALexemeWithTheMostPositionsLosesTheLaterFieldsPositionsWithoutReachingThePositionLimit(): void
    {
        // PostgreSQL keeps at most 256 positions per lexeme; `||` drops the later vector's once the lexeme has them, so a phrase in the
        // title is not on tsv although no position reached 16 383: the flag must be true (the review's case)
        $this->load([[1, str_repeat('foo ', 300), 'foo baz foo bar'], [2, 'x', 'foo bar']]);

        self::assertSame([1 => true, 2 => false], $this->flags());
        foreach (['never', 'fallback', 'always'] as $mode) {
            self::assertSame([1, 2], $this->ids($this->fuzzphony, '"foo bar"', $mode), $mode);
            self::assertSame([1, 2], $this->ids($this->fuzzphony, 'title:"foo bar"', $mode), $mode);
        }
    }

    public function testALexemeJustUnderTheLimitIsNotCapped(): void
    {
        // 253 + 2 = 255 positions of "foo" on tsv: nothing was dropped
        $this->load([[1, str_repeat('foo ', 253), 'foo baz foo bar'], [2, 'x', 'foo bar']]);

        self::assertSame([1 => false, 2 => false], $this->flags());
        self::assertSame([1, 2], $this->ids($this->fuzzphony, '"foo bar"'));
    }

    public function testALexemeRepeatedInTheFirstFieldOnlyIsNotCapped(): void
    {
        $this->load([[1, str_repeat('foo ', 400), 'bar baz'], [2, 'x', 'bar baz']]);

        self::assertSame([1 => false, 2 => false], $this->flags(), 'one vector holds at most 255 positions of a lexeme and nothing is dropped');
        self::assertSame([1, 2], $this->ids($this->fuzzphony, '"bar baz"'));
        self::assertSame([1, 2], $this->ids($this->fuzzphony, 'title:"bar baz"'));
    }

    public function testTheRankOfADocumentTsvDoesNotMatchIsTakenFromTheFields(): void
    {
        $this->load([[1, str_repeat('foo ', 300), 'foo baz foo bar'], [2, 'x', 'foo baz foo bar']]);
        $rank = [];
        foreach ($this->fuzzphony->in('cap_docs')->query('title:"foo bar"')->thresholds(['typo' => ['mode' => 'never']])->get()->hits as $hit) {
            $rank[$hit->id] = round($hit->breakdown->textRank, 6);
        }
        ksort($rank);

        self::assertSame([1, 2], array_keys($rank));
        self::assertGreaterThan(0.0, $rank[1], 'ranked on the title vector: the joined one lost the later positions of the title');
        self::assertSame($rank[2], $rank[1]);
    }

    /** @return list<string> the messages of the doctor's warnings on the sidecar columns */
    private function columnWarnings(): array
    {
        $messages = [];
        foreach ($this->engine()->inspect('cap_docs')->checks as $check) {
            if ($check->name === 'Sidecar columns' && $check->status === CheckStatus::Warning) {
                $messages[] = $check->message;
            }
        }

        return $messages;
    }

    public function testTheDoctorWarnsWhileTheFlagIsNotFilled(): void
    {
        $quiet = $this->columnWarnings();
        self::assertSame([], $quiet, 'a reindexed index has nothing to say');

        $this->connection->execute('UPDATE fuzzphony_cap_docs SET tsv_capped = NULL WHERE id IN (1, 3)');
        $warnings = $this->columnWarnings();
        self::assertCount(1, $warnings);
        self::assertStringContainsString('tsv_capped is not filled for 2 document(s)', $warnings[0]);

        $this->fuzzphony->reindex('cap_docs');
        $after = $this->columnWarnings();
        self::assertSame([], $after);
    }

    public function testTheDoctorStaysQuietForAnIndexWithOneField(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_cap_one, fuzzphony_cap_one, fuzzphony_cap_one__vocab, fuzzphony_cap_one__next, fuzzphony_cap_one__changes CASCADE');
        $this->connection->execute("CREATE TABLE fz_cap_one (id bigint PRIMARY KEY, body text NOT NULL)");
        $this->connection->execute("INSERT INTO fz_cap_one VALUES (1, 'a b')");
        $fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([IndexDefinition::builder('cap_one')->fromQuery('SELECT id, body FROM fz_cap_one')->field('body', 'A')->sync('manual')->build()]));
        $fuzzphony->schema()->apply($this->connection);
        $fuzzphony->reindex('cap_one');
        $this->connection->execute('UPDATE fuzzphony_cap_one SET tsv_capped = NULL');

        self::assertSame([], array_filter($fuzzphony->inspect('cap_one')->checks, static fn($check): bool => $check->status === CheckStatus::Warning && $check->name === 'Sidecar columns'), 'the flag is never read for one field');
    }
}
