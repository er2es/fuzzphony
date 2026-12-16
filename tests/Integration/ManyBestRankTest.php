<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Search\SearchBuilder;
use Fuzzphony\Core\Search\SearchResult;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use PHPUnit\Framework\TestCase;

/**
 * many: { rank: best }: a field with several values ranks a document by its best single value (spec 0.12 section 5). Two indexes over the
 * same customers: `bcust` (rank: best) and `wcust` (rank: whole, the 0.11 rank), so every test can compare with the whole-field rank.
 */
final class ManyBestRankTest extends TestCase
{
    private Connection $connection;
    private PostgresEngine $engine;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->engine = new PostgresEngine($this->connection);
        $this->drop();
        $this->connection->execute('CREATE TABLE mb_customer (id bigint PRIMARY KEY, name text NOT NULL, note text NOT NULL DEFAULT \'\', tid integer NOT NULL DEFAULT 1)');
        $this->connection->execute('CREATE TABLE mb_address (id serial PRIMARY KEY, customer_id bigint NOT NULL, line text)');
        $this->connection->execute('CREATE INDEX mb_address_customer ON mb_address (customer_id)');
        $this->connection->execute("INSERT INTO mb_customer (id, name) VALUES (1, 'Kiss Anna'), (2, 'Nagy Béla'), (3, 'Tóth Ede'), (4, 'Szeged Kft'), (5, 'Tóth Edit')");
        $this->connection->execute("INSERT INTO mb_address (customer_id, line) VALUES (1, 'Budapest, Fő utca 1'), (1, 'Szeged, Kossuth tér 2'), (2, 'Szeged, Fő utca 5'),
            (3, 'Budapest, Fő utca 7'), (3, 'Budapest, Fő utca 9'), (4, 'Pécs, Fő tér 1'), (5, 'Budapest, Fő utca 7')");
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->drop();
    }

    private function drop(): void
    {
        $tables = [];
        foreach (['bcust', 'wcust', 'other'] as $index) {
            array_push($tables, 'fuzzphony_' . $index, 'fuzzphony_' . $index . '__next', 'fuzzphony_' . $index . '__changes', 'fuzzphony_' . $index . '__vocab', 'fuzzphony_' . $index . '__values');
        }
        $this->connection->execute('DROP TABLE IF EXISTS ' . implode(', ', $tables) . ', mb_address, mb_customer, fuzzphony_queue, fuzzphony_watches, fuzzphony_watch_log, fuzzphony_meta CASCADE');
    }

    private static function definition(string $name, string $rank, ?string $granted = null, int $limit = 50, bool $note = false): IndexDefinition
    {
        $builder = IndexDefinition::builder($name)->fromTable('mb_customer')
            ->field('name', 'A', fuzzy: true)
            ->field('address', 'C', fuzzy: true, granted: $granted, many: ['from' => 'mb_address', 'key' => 'customer_id', 'column' => 'line', 'limit' => $limit, 'rank' => $rank]);
        if ($note) {
            $builder->field('note', 'B', granted: 'ROLE_NOTE');
        }

        return $builder->sync('manual')->build();
    }

    /** @param list<IndexDefinition> $indexes */
    private function install(array $indexes): Fuzzphony
    {
        $fuzzphony = new Fuzzphony($this->engine, new IndexRegistry($indexes));
        $fuzzphony->schema()->apply($this->connection);
        foreach ($indexes as $index) {
            $fuzzphony->reindex($index->name);
        }

        return $fuzzphony;
    }

    private function both(?string $granted = null, int $limit = 50): Fuzzphony
    {
        return $this->install([self::definition('bcust', 'best', $granted, $limit), self::definition('wcust', 'whole', $granted, $limit)]);
    }

    private static function strict(SearchBuilder $search): SearchBuilder
    {
        return $search->thresholds(['typo' => ['mode' => 'never']]);
    }

    /** @return list<int|string> the ids in result order */
    private static function order(SearchResult $result): array
    {
        return array_map(static fn($h): int|string => $h->id, $result->hits);
    }

    private static function hit(SearchResult $result, int $id): \Fuzzphony\Core\Search\Hit
    {
        foreach ($result->hits as $hit) {
            if ($hit->id === $id) {
                return $hit;
            }
        }

        self::fail('no hit ' . $id);
    }

    /** @return array<int|string, float> id => text rank */
    private static function ranks(SearchResult $result): array
    {
        $out = [];
        foreach ($result->hits as $hit) {
            $out[$hit->id] = round($hit->breakdown->textRank, 9);
        }

        return $out;
    }

    public function testTheSingleValueMatchRanksAboveTheSpreadOneWhichKeepsItsWholeFieldRank(): void
    {
        $f = $this->both();

        $best = self::strict($f->in('bcust')->query('fo utca szeged'))->explainMatches()->get();
        $whole = self::strict($f->in('wcust')->query('fo utca szeged'))->get();
        self::assertSame([2, 1], self::order($best), 'both customers in the default mode, the one-address match first');
        self::assertSame(self::ranks($whole)[1], self::ranks($best)[1], 'the words spread over two addresses: the 0.11 rank (no extra penalty)');
        self::assertGreaterThan(self::ranks($whole)[2], self::ranks($best)[2] + 1e-12, 'the one-address match is ranked on its value');
        self::assertSame([], $best->hits[0]->breakdown->bestValues, 'a one-value document: ranked on the whole field, no best value named');
        self::assertSame([], $best->hits[1]->breakdown->bestValues, 'no single value holds a cover: no best value');
    }

    public function testTheOneScanSelectsAndRanksLikeAWindowThatHoldsEveryMatch(): void
    {
        // 40 more customers with two addresses each, the words at different distances, so the ranks differ
        $this->connection->execute("INSERT INTO mb_customer (id, name) SELECT i, 'Vevő ' || i FROM generate_series(6, 45) AS i");
        $this->connection->execute("INSERT INTO mb_address (customer_id, line) SELECT i, CASE i % 4 WHEN 0 THEN 'Budapest, Fő utca ' || i WHEN 1 THEN 'Szeged, Petőfi tér ' || i || ', Fő' WHEN 2 THEN 'Fő utca Budapest ' || i ELSE 'Pécs, Kossuth ' || repeat('hosszú ', i % 7) || 'utca' END FROM generate_series(6, 45) AS i
            UNION ALL SELECT i, CASE i % 3 WHEN 0 THEN 'Szeged, Fő ' || repeat('kis ', i % 5) || 'utca' WHEN 1 THEN 'Debrecen, Piac utca ' || i ELSE 'Budapest' END FROM generate_series(6, 45) AS i");
        $f = $this->both('ROLE_ADDRESS');

        // a window of 10 (the matches fill it: the ordered selection from the one scan) against one that holds every match
        foreach ([null, ['name', 'address'], ['name']] as $allowed) {
            foreach (['fo', 'fo utca', 'budapest fo', 'szeged'] as $text) {
                $small = self::strict($f->in('bcust')->query($text))->limit(10)->thresholds(['limits' => ['candidates' => 10]])->explainMatches()->highlight('address');
                $large = self::strict($f->in('bcust')->query($text))->limit(10)->explainMatches()->highlight('address');
                if ($allowed !== null) {
                    $small = $small->restrictedToFields(...$allowed);
                    $large = $large->restrictedToFields(...$allowed);
                }
                $a = $small->get();
                $b = $large->get();
                $label = $text . ' / ' . json_encode($allowed);
                self::assertSame(self::order($b), self::order($a), $label);
                self::assertSame(self::ranks($b), self::ranks($a), $label);
                self::assertSame(array_map(static fn($h): array => $h->breakdown->bestValues, $b->hits), array_map(static fn($h): array => $h->breakdown->bestValues, $a->hits), $label);
                self::assertSame(array_map(static fn($h): array => $h->highlights, $b->hits), array_map(static fn($h): array => $h->highlights, $a->hits), $label);
            }
        }
        $sql = implode("\n", array_column(self::strict($f->in('bcust')->query('fo utca'))->restrictedToFields('name', 'address')->explain()->statements, 'sql'));
        self::assertStringContainsString('fts_scan AS MATERIALIZED', $sql, 'a viewer of the granted field: the one scan');
        $sql = implode("\n", array_column(self::strict($f->in('bcust')->query('fo utca'))->restrictedToFields('name')->explain()->statements, 'sql'));
        self::assertStringContainsString('fts_scan AS MATERIALIZED', $sql, 'a viewer without the field: the whole-field rank, from the same one scan');
    }

    public function testTheBestValueCountsNotTheSumOfSeveralMatchingValues(): void
    {
        $f = $this->both();

        $best = self::strict($f->in('bcust')->query('fo utca budapest'))->explainMatches()->get();
        self::assertSame([1, 3, 5], self::order($best), 'equal ranks, ordered by id');
        $ranks = self::ranks($best);
        self::assertSame($ranks[1], $ranks[3], 'two matching addresses rank like one');
        self::assertSame($ranks[1], $ranks[5]);
        $phrase = self::ranks(self::strict($f->in('bcust')->query('"fo utca"'))->get());
        self::assertSame($phrase[5], $phrase[3], 'a phrase: two matching addresses rank like one');
        self::assertSame(['address' => 0], $best->hits[0]->breakdown->bestValues, 'the first address of customer 1 (positions from 0)');
        self::assertSame(['address' => 0], $best->hits[1]->breakdown->bestValues, 'of two equal values the first');

        $whole = self::strict($f->in('wcust')->query('fo utca budapest'))->get();
        self::assertSame(3, $whole->hits[0]->id, 'the whole-field rank counts both covers of customer 3');
        self::assertGreaterThan(self::ranks($whole)[5], self::ranks($whole)[3]);
    }

    public function testCrossFieldCoversAndTheFallback(): void
    {
        $f = $this->both();

        $kiss = self::strict($f->in('bcust')->query('kiss szeged'))->explainMatches()->highlight('address')->get();
        self::assertSame([1], self::order($kiss));
        self::assertSame(['address' => 1], $kiss->hits[0]->breakdown->bestValues, 'name + the Szeged address');
        self::assertSame('<mark>Szeged</mark>, Kossuth tér 2', $kiss->hits[0]->highlights['address'] ?? null, 'the value the hit was ranked by');

        $kft = self::strict($f->in('bcust')->query('szeged fo ter'))->explainMatches()->get();
        self::assertSame([4, 1], self::order($kft), 'name + one value first; customer 1 has the words spread over its addresses');
        self::assertSame([], $kft->hits[0]->breakdown->bestValues, 'a one-value document is ranked on the whole field: no best value named');
        self::assertSame([], $kft->hits[1]->breakdown->bestValues);

        foreach (['kossuth fo', 'kiss anna', 'nagy', 'kiss OR nagy', 'address:szeged', 'tóth -edit'] as $text) {
            self::assertSame(
                self::ranks(self::strict($f->in('wcust')->query($text))->get()),
                self::ranks(self::strict($f->in('bcust')->query($text))->get()),
                sprintf('"%s": no single value gives a better cover, or the query does not touch the field: the whole-field rank', $text),
            );
        }
    }

    public function testTypoAndAsYouType(): void
    {
        $f = $this->both();

        $typo = $f->in('bcust')->query('fo utca szgeed')->thresholds(['typo' => ['mode' => 'always']])->get();
        $wholeTypo = $f->in('wcust')->query('fo utca szgeed')->thresholds(['typo' => ['mode' => 'always']])->get();
        $ids = self::order($typo);
        sort($ids);
        self::assertSame([1, 2], $ids);
        self::assertSame(
            array_map(static fn($h): array => [$h->id, round($h->score, 9)], $wholeTypo->hits),
            array_map(static fn($h): array => [$h->id, round($h->score, 9)], $typo->hits),
            'a typo match is scored on the joined text (r_fuzzy unchanged), the strict word misses',
        );

        $prefix = self::strict($f->in('bcust')->query('fo utca sze')->asYouType())->explainMatches()->get();
        self::assertSame([2, 1], self::order($prefix));
        self::assertSame([], $prefix->hits[0]->breakdown->bestValues, 'one value: the whole-field rank');
    }

    public function testTheHighlightAndTheBestValueStayOffUnlessAsked(): void
    {
        $f = $this->both();

        $plain = self::strict($f->in('bcust')->query('fo utca szeged'))->explain();
        self::assertStringNotContainsString('bv_address', $plain->statements[0]['sql']);
        self::assertSame([], $plain->result->hits[0]->breakdown->bestValues);
        $marked = self::strict($f->in('bcust')->query('fo utca szeged'))->highlight('address')->explain();
        self::assertStringContainsString('bv_address', $marked->statements[0]['sql']);
        self::assertSame([], $marked->result->hits[0]->breakdown->bestValues, 'reported only with explainMatches()');
        self::assertSame('Szeged, <mark>Fő</mark> <mark>utca</mark> 5', str_replace('<mark>Szeged</mark>', 'Szeged', $marked->result->hits[0]->highlights['address'] ?? ''));
    }

    /** @return array<int, int|null> customer => the stored value count of its address field */
    private function counts(string $index): array
    {
        $out = [];
        foreach ($this->connection->fetchAll(sprintf('SELECT id, n_address FROM fuzzphony_%s ORDER BY id', $index)) as $row) {
            $out[\Fuzzphony\Core\Support\Coerce::int($row['id'])] = $row['n_address'] === null ? null : \Fuzzphony\Core\Support\Coerce::int($row['n_address']);
        }

        return $out;
    }

    public function testTheValueCountIsStoredAndKeptUpToDateByTheDrain(): void
    {
        $index = self::definition('bcust', 'best', limit: 2)->withSync(\Fuzzphony\Core\Definition\SyncMode::Queue);
        $f = $this->install([$index, self::definition('wcust', 'whole')]);
        self::assertSame([1 => 2, 2 => 1, 3 => 2, 4 => 1, 5 => 1], $this->counts('bcust'), 'one and several values');
        self::assertStringNotContainsString('n_address', implode(',', array_map(\Fuzzphony\Core\Support\Coerce::str(...), array_column($this->connection->fetchAll("SELECT attname FROM pg_attribute WHERE attrelid = 'fuzzphony_wcust'::regclass"), 'attname'))), 'rank: whole has no count');

        $worker = new \Fuzzphony\Core\Sync\Worker($this->engine);
        $this->connection->execute("INSERT INTO mb_address (customer_id, line) VALUES (2, 'Szeged, Fő utca 6'), (2, 'Debrecen, Fő utca 8'), (5, NULL)");
        $worker->runOnce([$index]);
        self::assertSame([1 => 2, 2 => 2, 3 => 2, 4 => 1, 5 => 1], $this->counts('bcust'), 'at most the limit; a NULL value is not counted');
        $this->connection->execute('UPDATE mb_address SET customer_id = 4 WHERE customer_id = 3');
        $worker->runOnce([$index]);
        self::assertSame([1 => 2, 2 => 2, 3 => 0, 4 => 2, 5 => 1], $this->counts('bcust'), 'a moved child row recounts both owners');
        $this->connection->execute('DELETE FROM mb_address WHERE customer_id = 1');
        $worker->runOnce([$index]);
        self::assertSame(0, $this->counts('bcust')[1]);

        // ranks with and without the counts (NULL: the values are read) are the same
        $ranked = fn(): array => array_map(static fn($h): array => [$h->id, $h->score], self::strict($f->in('bcust')->query('fo utca szeged OR budapest OR fo'))->get()->hits);
        $with = $ranked();
        $this->connection->execute('UPDATE fuzzphony_bcust SET n_address = NULL');
        self::assertSame($with, $ranked());
        self::assertStringContainsString('no value count yet', implode(' ', array_map(static fn($c): string => $c->message, $f->inspect('bcust')->checks)));
    }

    public function testFederatedRanksByTheBestValue(): void
    {
        $f = $this->install([self::definition('bcust', 'best'), IndexDefinition::builder('other')->fromTable('mb_customer')->field('name', 'A')->sync('manual')->build()]);

        $hits = iterator_to_array($f->federated()->index('bcust')->index('other')->query('fo utca szeged')->get(), false);
        self::assertSame([2, 1], array_map(static fn($h): int|string => $h->id, array_values(array_filter($hits, static fn($h): bool => $h->index === 'bcust'))));
    }

    public function testValuesPastTheLimitTakeNoPart(): void
    {
        $this->connection->execute("INSERT INTO mb_address (customer_id, line) VALUES (2, 'Zala utca 3')");
        $f = $this->both(limit: 1);

        self::assertSame([], self::order(self::strict($f->in('bcust')->query('zala'))->get()), 'the second value (by order) is past the limit');
        $best = self::strict($f->in('bcust')->query('fo utca szeged'))->explainMatches()->get();
        self::assertSame([2], self::order($best), 'customer 1 keeps only its first address (Budapest): Szeged is past the limit');
        self::assertSame([], $best->hits[0]->breakdown->bestValues, 'one value left: the whole-field rank');
    }

    public function testAHiddenBestFieldChangesNothingForARestrictedViewer(): void
    {
        $f = $this->both('ROLE_ADDRESS');

        $outcomes = [];
        foreach (['none' => [], 'one' => ['Budapest'], 'matching' => ['Kiss Anna', 'Kiss', 'Szeged Kft', 'Nagy Béla Szeged'], 'many' => array_map(static fn(int $i): string => 'Kiss utca ' . $i, range(1, 60))] as $variant => $lines) {
            $this->connection->execute('DELETE FROM mb_address');
            foreach ($lines as $line) {
                $this->connection->execute('INSERT INTO mb_address (customer_id, line) VALUES (1, :l), (4, :l)', ['l' => $line]);
            }
            $f->reindex('bcust');
            $f->reindex('wcust');
            foreach (['kiss', 'kiss OR nagy', 'szeged', 'kiss anna', 'kis', 'name:kiss', 'kiss -nagy', 'szeged kft', 'kis*'] as $text) {
                foreach (['bcust', 'wcust'] as $index) {
                    $explained = $f->in($index)->query($text)->restrictedToFields('name')->explainMatches()->highlight('name', 'address')->facets()->explain();
                    $result = $explained->result;
                    $outcomes[$text][$variant . '/' . $index] = [
                        array_map(static fn($hit): array => [$hit->id, round($hit->score, 9), $hit->breakdown->bestValues, $hit->highlights, array_map(static fn($m): array => $m->toArray(), ($hit->matches ?? []))], $result->hits),
                        $result->total,
                        $result->didYouMean,
                        array_map(static fn(array $st): array => [$st['label'], str_replace('wcust', 'bcust', $st['sql']), $st['params']], $explained->statements),
                    ];
                }
            }
        }
        foreach ($outcomes as $text => $byVariant) {
            foreach ($byVariant as $variant => $outcome) {
                self::assertSame($byVariant['none/bcust'] ?? null, $outcome, sprintf('"%s": the hidden values (%s) changed the outcome', $text, $variant));
            }
        }
    }

    /** @param string $winner the field with a second value holding the word: the other one ranks higher (it keeps more of the document) */
    private function twoFields(string $tagWeight, ?string $tagGranted = null, string $winner = 'tag'): Fuzzphony
    {
        $this->connection->execute('CREATE TABLE mb_tag (id serial PRIMARY KEY, customer_id bigint NOT NULL, line text)');
        $this->connection->execute('CREATE INDEX mb_tag_customer ON mb_tag (customer_id)');
        $this->connection->execute("INSERT INTO mb_tag (customer_id, line) VALUES (1, 'alpha'), (1, 'Szeged beta'), (3, 'gamma')");
        $this->connection->execute($winner === 'tag' ? "INSERT INTO mb_address (customer_id, line) VALUES (1, 'Szeged, Fő utca 3')" : "INSERT INTO mb_tag (customer_id, line) VALUES (1, 'Szeged gamma')");

        return $this->install([IndexDefinition::builder('bcust')->fromTable('mb_customer')
            ->field('name', 'A')
            ->field('address', 'C', many: ['from' => 'mb_address', 'key' => 'customer_id', 'column' => 'line', 'rank' => 'best'])
            ->field('tag', $tagWeight, granted: $tagGranted, many: ['from' => 'mb_tag', 'key' => 'customer_id', 'column' => 'line', 'rank' => 'best'])
            ->sync('manual')->build()]);
    }

    public function testOnlyTheFieldThatProducedTheRankIsNamed(): void
    {
        try {
            $f = $this->twoFields('B');
            $win = self::strict($f->in('bcust')->query('szeged'))->explainMatches()->highlight('address', 'tag')->get();
            self::assertSame(['tag' => 1], self::hit($win, 1)->breakdown->bestValues, 'the heavier tag field gave the rank, the address did not');
            self::assertSame('<mark>Szeged</mark> beta', self::hit($win, 1)->highlights['tag'] ?? null);
            self::assertSame('<mark>Szeged</mark>, Fő utca 3', self::hit($win, 1)->highlights['address'] ?? null, 'the other field: its plain highlight');
        } finally {
            $this->connection->execute('DROP TABLE IF EXISTS mb_tag CASCADE');
        }
    }

    public function testTheFirstFieldNamesItselfWhenItsRankWins(): void
    {
        try {
            $f = $this->twoFields('B', null, 'address');
            $win = self::strict($f->in('bcust')->query('szeged'))->explainMatches()->get();
            self::assertSame(['address' => 1], self::hit($win, 1)->breakdown->bestValues, 'the address field gave the rank');
        } finally {
            $this->connection->execute('DROP TABLE IF EXISTS mb_tag CASCADE');
        }
    }

    public function testAHiddenBestFieldNeverDecidesWhichValueIsNamed(): void
    {
        try {
            $f = $this->twoFields('B', 'ROLE_TAG');
            $viewer = self::strict($f->in('bcust')->query('szeged'))->restrictedToFields('name', 'address')->explainMatches()->highlight('address')->get();
            self::assertSame(['address' => 1], self::hit($viewer, 1)->breakdown->bestValues, 'the viewer who cannot see tag: the address, whatever tag holds');
            self::assertSame('<mark>Szeged</mark>, Fő utca 3', self::hit($viewer, 1)->highlights['address'] ?? null, 'the named value (ord 1)');
            $both = self::strict($f->in('bcust')->query('szeged'))->explainMatches()->get();
            self::assertSame(['tag' => 1], self::hit($both, 1)->breakdown->bestValues);
        } finally {
            $this->connection->execute('DROP TABLE IF EXISTS mb_tag CASCADE');
        }
    }

    public function testAStaleOrMissingCountNamesNoValue(): void
    {
        $f = $this->both();
        // the stale count says one value, the whole-field rank is used
        $this->connection->execute('UPDATE fuzzphony_bcust SET n_address = 1 WHERE id = 1');
        $stale = self::strict($f->in('bcust')->query('kossuth'))->explainMatches()->get();
        self::assertSame([], self::hit($stale, 1)->breakdown->bestValues);
        // no count: the values are read and the best one is named
        $this->connection->execute('UPDATE fuzzphony_bcust SET n_address = NULL WHERE id = 1');
        $none = self::strict($f->in('bcust')->query('kossuth'))->explainMatches()->get();
        self::assertSame(['address' => 1], self::hit($none, 1)->breakdown->bestValues);
    }

    public function testAHiddenOtherFieldChangesNothingForAViewerOfTheBestField(): void
    {
        $f = $this->install([self::definition('bcust', 'best', note: true)]);

        $outcomes = [];
        foreach (['empty' => '', 'words' => 'Szeged fo utca Kiss Kossuth', 'long' => str_repeat('szeged utca ', 400)] as $variant => $note) {
            $this->connection->execute('UPDATE mb_customer SET note = :n', ['n' => $note]);
            $f->reindex('bcust');
            foreach (['fo utca szeged', 'kiss szeged', 'fo utca budapest', 'szeged', 'fo utca sze*'] as $text) {
                $explained = $f->in('bcust')->query($text)->restrictedToFields('name', 'address')->explainMatches()->highlight('address')->explain();
                $outcomes[$text][$variant] = [
                    array_map(static fn($hit): array => [$hit->id, round($hit->score, 9), $hit->breakdown->bestValues, $hit->highlights], $explained->result->hits),
                    $explained->result->total,
                    array_map(static fn(array $st): array => [$st['label'], $st['sql'], $st['params']], $explained->statements),
                ];
            }
        }
        foreach ($outcomes as $text => $byVariant) {
            foreach ($byVariant as $variant => $outcome) {
                self::assertSame($byVariant['empty'] ?? null, $outcome, sprintf('"%s": the hidden note (%s) changed the outcome', $text, $variant));
            }
        }
        // and the viewer of the address field gets the best-value rank
        self::assertSame([2, 1], self::order($f->in('bcust')->query('fo utca szeged')->restrictedToFields('name', 'address')->thresholds(['typo' => ['mode' => 'never']])->get()));
    }
}
