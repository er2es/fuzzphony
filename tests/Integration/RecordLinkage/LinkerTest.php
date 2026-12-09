<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Bundle\Command\LinkageMatchCommand;
use Fuzzphony\Core\Analytics\RecordStatus;
use Fuzzphony\Core\Analytics\SearchLog;
use Fuzzphony\Core\Analytics\SearchRecord;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\AccessDenied;
use Fuzzphony\Core\Exception\ActorRequired;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Exception\RateLimited;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Observability\MetricsCollector;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Search\Access;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Search\SearchGate;
use Fuzzphony\Core\Search\SearchGuard;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\RecordLinkage\Attribute\AsLinkProfile;
use Fuzzphony\RecordLinkage\Definition\Comparator as C;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\LinkProfile;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Exception\LinkageNotTrained;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Scoring\Verdict;
use Fuzzphony\RecordLinkage\Security\LinkAuthorizer;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Lookup end to end on a small corpus: candidates and explanations, tenant isolation, independence from hidden fields, probe values
 * kept out of every log, refusal and message, SQL injection through probe values and keys, deterministic order, one rate-limit token.
 */
final class LinkerTest extends TestCase
{
    /** Values that must never leave a lookup (they are only ever in probes). */
    private const string SECRET_NAME = 'Zebulonné Quixotevna';
    private const string SECRET_DATE = '1911-11-11';

    private const array FAMILIES = ['Kovács', 'Nagy', 'Szabó', 'Tóth', 'Horváth', 'Varga', 'Kiss', 'Molnár', 'Németh', 'Farkas'];
    private const array GIVENS = ['János', 'István', 'Éva', 'Mária', 'Péter', 'Anna', 'László', 'Katalin', 'Zoltán', 'Ilona'];
    private const array PLACES = ['Budapest', 'Debrecen', 'Szeged', 'Pécs', 'Győr'];

    private Connection $connection;
    /** @var list<SearchRecord> */
    public array $records = [];
    /** @var list<string> */
    public array $logLines = [];
    /** @var list<array{string, array<string, string>}> */
    public array $metricEvents = [];
    public int $charges = 0;
    /** @var list<string>|null */
    public ?array $access = null;
    public bool $limited = false;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->connection->execute('DROP TABLE IF EXISTS fz_lk_person CASCADE');
        foreach (['lkt_people', 'lkt_flat'] as $index) {
            $this->connection->execute(sprintf('DROP TABLE IF EXISTS fuzzphony_%1$s, fuzzphony_%1$s__vocab, fuzzphony_%1$s__next, fuzzphony_%1$s__changes CASCADE', $index));
        }
        $this->connection->execute('CREATE TABLE fz_lk_person (id bigint PRIMARY KEY, tenant text NOT NULL, name text, birth_name text, mother_name text, birth_place text, birth_date date, tax_id text, notes text)');
        $fz = $this->fuzzphony();
        $fz->schema()->apply($this->connection);
        $this->load('empty');
    }

    private function index(): IndexDefinition
    {
        return IndexDefinition::builder('lkt_people')->fromTable('fz_lk_person')
            ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('mother_name', 'C', fuzzy: true)
            ->field('birth_place', 'C', fuzzy: true)->field('notes', 'D', fuzzy: true, granted: 'ROLE_NOTES')
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('tenant', 'string')->tenant('tenant')
            ->language('hungarian')->sync('manual')->build();
    }

    private function flat(): IndexDefinition
    {
        return IndexDefinition::builder('lkt_flat')->fromQuery("SELECT id, name, birth_place, tax_id AS code, CASE WHEN tax_id ~ '^[0-9]+$' THEN tax_id::bigint END AS tax_int, birth_date, 1.5::float8 AS score FROM fz_lk_person WHERE tenant = 'a'")
            ->field('name', 'A', fuzzy: true)->field('birth_place', 'C', fuzzy: true)->field('code', 'D', fuzzy: true)
            ->filter('birth_date', 'date')->filter('tax_int', 'int')->filter('score', 'float')
            ->language('hungarian')->sync('manual')->build();
    }

    private function fuzzphony(?SearchGate $gate = null): Fuzzphony
    {
        return new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$this->index(), $this->flat()]), $gate);
    }

    private function gate(bool $guards = true): SearchGate
    {
        $test = $this;
        $log = new class ($test) implements SearchLog {
            public function __construct(private LinkerTest $test) {}

            #[\Override]
            public function record(SearchRecord $record): void
            {
                $this->test->records[] = $record;
            }
        };
        $guard = new class ($test) implements SearchGuard {
            public function __construct(private LinkerTest $test) {}

            #[\Override]
            public function check(IndexDefinition $index, Actor $actor, bool $charge = true): Access
            {
                if ($this->test->limited) {
                    throw new RateLimited(30);
                }
                $this->test->charges += $charge ? 1 : 0;

                return $this->test->access === null ? Access::all() : Access::only($this->test->access);
            }
        };
        $logger = new class ($test) extends AbstractLogger {
            public function __construct(private LinkerTest $test) {}

            #[\Override]
            public function log(mixed $level, \Stringable|string $message, array $context = []): void
            {
                $this->test->logLines[] = (string) $message . ' ' . json_encode($context);
            }
        };

        return new SearchGate($this->metrics(), $logger, $log, guards: $guards ? [$guard] : []);
    }

    private function metrics(): MetricsCollector
    {
        $test = $this;

        return new class ($test) implements MetricsCollector {
            public function __construct(private LinkerTest $test) {}

            #[\Override]
            public function increment(string $event, array $labels = [], int $by = 1): void
            {
                $this->test->metricEvents[] = [$event, array_map(strval(...), $labels)];
            }

            #[\Override]
            public function observe(string $event, float $value, array $labels = []): void
            {
                $this->test->metricEvents[] = [$event, array_map(strval(...), $labels)];
            }

            #[\Override]
            public function gauge(string $event, float $value, array $labels = []): void {}
        };
    }

    /** @param array<string, array<string, mixed>> $rules */
    private function profile(int $candidates = 200, array $rules = []): ProfileDefinition
    {
        return ProfileLoader::fromArray('person', [
            'index' => 'lkt_people',
            'locales' => ['hu', 'en'],
            'compare' => [
                'name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'],
                'mother_name' => 'person_name',
                'birth_place' => 'place',
                'birth_date' => 'date',
                'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id'],
            ],
            'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
            'thresholds' => ['match' => 0.9, 'review' => 0.3],
            'candidates' => $candidates,
            'rules' => $rules,
        ]);
    }

    private static function weightsFor(ProfileDefinition $profile, int $version = 1): Weights
    {
        return new Weights($version, Model::fromPriors(ComparatorFactory::build($profile, PackLoader::load($profile->locales)), 0.1));
    }

    /** @param array<string, array<string, mixed>> $rules */
    private function linker(?SearchGate $gate = null, int $candidates = 200, ?LinkAuthorizer $authorizer = null, bool $trained = true, array $rules = []): Linker
    {
        $profile = $this->profile($candidates, $rules);
        $weights = new InMemoryWeights();
        if ($trained) {
            $weights->set('person', 'a', self::weightsFor($profile))->set('person', 'b', self::weightsFor($profile, 2));
        }

        return Linker::postgres($this->fuzzphony($gate ?? $this->gate()), [$profile], $weights, metrics: $this->metrics(), authorizer: $authorizer);
    }

    /** @param 'empty'|'flood' $notes what the granted field holds: nothing, or the words of every probe of the tests */
    private function load(string $notes): void
    {
        $this->connection->execute('DELETE FROM fz_lk_person');
        $rows = [
            [1, 'a', 'Kovács János', '', 'Szabó Mária', 'Budapest', '1975-03-12', '8123456786'],
            [2, 'a', 'Kovacs Janos', '', 'Szabo Maria', 'Bp.', '1975-03-12', ''],
            [3, 'a', 'Kovácsné Nagy Éva', 'Nagy Éva', 'Kiss Ilona', 'Debrecen', '1980-05-06', ''],
            [4, 'a', 'Nagy Éva', 'Nagy Éva', 'Kiss Ilona', 'Debrecen', '1980-06-05', ''],
            [5, 'a', 'Szabó István', '', 'Tóth Anna', 'Szeged', '1990-01-01', ''],
            [6, 'a', 'Szabo Pista', '', '', 'Szeged', '1990-01-01', ''],
            [7, 'a', 'Tóth Péter', '', '', 'Pécs', '1960-02-02', '8999999999'],
            [1001, 'b', 'Kovács János', '', 'Szabó Mária', 'Budapest', '1975-03-12', '8123456786'],
        ];
        mt_srand(20261126);
        for ($id = 8; $id < 400; ++$id) {
            $rows[] = [$id, 'a', self::FAMILIES[mt_rand(0, 9)] . ' ' . self::GIVENS[mt_rand(0, 9)], '', self::FAMILIES[mt_rand(0, 9)] . ' ' . self::GIVENS[mt_rand(0, 9)], self::PLACES[mt_rand(0, 4)], sprintf('19%02d-%02d-%02d', mt_rand(40, 99), mt_rand(1, 12), mt_rand(1, 28)), ''];
        }
        $flood = 'kovacs janos nagy eva szabo istvan pista toth peter kiss ilona budapest debrecen szeged 8123456786 1975 zebulonne';
        foreach (array_chunk($rows, 200) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $n => $row) {
                $values[] = sprintf('(:a%1$d, :b%1$d, :c%1$d, :d%1$d, :e%1$d, :f%1$d, CAST(:g%1$d AS date), :h%1$d, :i%1$d)', $n);
                foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'] as $i => $key) {
                    $params[$key . $n] = $row[$i];
                }
                $params['i' . $n] = $notes === 'flood' ? $flood : '';
            }
            $this->connection->execute('INSERT INTO fz_lk_person VALUES ' . implode(', ', $values), $params);
        }
        $fz = $this->fuzzphony();
        $fz->reindex('lkt_people');
        $fz->reindex('lkt_flat');
    }

    /** @return list<int|string> */
    private static function ids(\Fuzzphony\RecordLinkage\LinkResult $result): array
    {
        return array_map(static fn($c): int|string => $c->id, $result->candidates);
    }

    /** @return array<string, mixed> the result without its timing */
    private static function snapshot(\Fuzzphony\RecordLinkage\LinkResult $result): array
    {
        $array = $result->toArray();
        unset($array['took_ms']);

        return $array;
    }

    public function testALookupFindsTheDuplicatesAndExplainsThem(): void
    {
        $result = $this->linker()->profile('person')->asSystem()->forTenant('a')
            ->match(['name' => 'Kovács János', 'birth_date' => '1975-03-12', 'mother_name' => 'Szabó Mária', 'birth_place' => '', 'tax_id' => null]);

        self::assertSame([1, 2], array_slice(self::ids($result), 0, 2));
        self::assertSame(Verdict::Match, $result->candidates[0]->verdict);
        self::assertSame('lkt_people', $result->candidates[0]->kind);
        self::assertSame(['birth_date+name', 'name'], $result->candidates[0]->passes);
        self::assertSame(['name', 'mother_name', 'birth_place', 'birth_date', 'tax_id'], array_map(static fn($f): string => $f->name, $result->candidates[0]->fields));
        self::assertSame('exact', $result->candidates[0]->fields[0]->level);
        self::assertSame('missing', $result->candidates[0]->fields[2]->level, 'an empty probe value is no evidence');
        self::assertSame(['birth_place' => 'empty', 'tax_id' => 'empty'], $result->ignored);
        self::assertSame(1, $result->weightsVersion);
        self::assertSame([], $result->capped);
        self::assertGreaterThanOrEqual(2, $result->matched);
        self::assertGreaterThan($result->matched - 1, $result->candidatesScored);
        self::assertSame(json_encode($result->toArray()), json_encode($result));
        self::assertSame($result->candidates[0]->toArray(), $result->candidates[0]->jsonSerialize());
        self::assertSame('person', $result->profile);
    }

    public function testAGazetteerMakesHistoricalAndDistrictPlacesAgreeAndIsOffByDefault(): void
    {
        $dir = sys_get_temp_dir() . '/fz-gaz-it-' . bin2hex(random_bytes(4));
        mkdir($dir);
        copy(__DIR__ . '/../../../src/RecordLinkage/Resources/places/hu.sample.csv', $dir . '/hu.places.csv');
        try {
            $this->connection->execute("UPDATE fz_lk_person SET birth_place = 'Pozsony' WHERE id = 5");
            $this->connection->execute("UPDATE fz_lk_person SET birth_place = 'Budapest XI. kerület' WHERE id = 1");
            $this->fuzzphony()->reindex('lkt_people');
            $profile = $this->profile();
            $weights = (new InMemoryWeights())->set('person', 'a', self::weightsFor($profile));
            $levels = function (array $gazetteerPaths, string $name, string $place, int $id) use ($profile, $weights, $dir): string {
                $linker = Linker::postgres($this->fuzzphony($this->gate()), [$profile], $weights, gazetteerPaths: $gazetteerPaths === [] ? [] : [$dir]);
                $result = $linker->profile('person')->asSystem()->forTenant('a')->includeNonMatches()->match(['name' => $name, 'birth_place' => $place]);

                foreach ($result->candidates as $candidate) {
                    if ($candidate->id === $id) {
                        return $candidate->fields[2]->level;
                    }
                }

                return 'none';
            };

            self::assertSame('disagree', $levels([], 'Szabó István', 'Bratislava', 5));
            self::assertSame('exact', $levels(['on'], 'Szabó István', 'Bratislava', 5));
            self::assertSame('close', $levels(['on'], 'Kovács János', 'Budapest', 1));
        } finally {
            foreach ((array) glob($dir . '/*') as $f) {
                unlink((string) $f);
            }
            rmdir($dir);
        }
    }

    public function testTheMarriedNameTheNicknameAndTheSwappedDateAreFound(): void
    {
        $query = $this->linker()->profile('person')->asSystem()->forTenant('a');
        $married = self::ids($query->match(['name' => 'Kovácsné Nagy Éva', 'birth_date' => '1980.05.06.']));
        self::assertContains(3, $married);
        self::assertContains(4, $married, 'the birth name, and the day/month swap of the date');
        self::assertContains(6, self::ids($query->match(['name' => 'Szabó István', 'birth_date' => new \DateTimeImmutable('1990-01-01')])), 'Pista is István');
        $husband = $query->includeNonMatches()->match(['name' => 'Kovács Jánosné']);
        self::assertSame(['name'], $husband->candidates[0]->passes);
    }

    public function testAGuardDeniedActorGetsTheGuardsRefusalNotLinkageNotTrained(): void
    {
        $linker = $this->linker(trained: false);
        $this->limited = true;
        try {
            $linker->profile('person')->asActor(new Actor('a', 'ada'))->match(['name' => 'Kovács János']);
            self::fail('rate limited');
        } catch (RateLimited) {
        } finally {
            $this->limited = false;
        }
        $deny = new class implements LinkAuthorizer {
            #[\Override]
            public function check(ProfileDefinition $profile, Actor $actor, string $attribute = self::LINK): void
            {
                throw new AccessDenied('no');
            }
        };
        $this->expectException(AccessDenied::class);
        $this->linker(authorizer: $deny, trained: false)->profile('person')->asActor(new Actor('a', 'ada'))->match(['name' => 'Kovács János']);
    }

    public function testAGrantedBirthNameIsRefusedAsAlsoAgainstInsteadOfLosingRecall(): void
    {
        $idx = IndexDefinition::builder('lkt_granted')->fromTable('fz_lk_person')->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true, granted: 'ROLE_X')->field('birth_place', 'C', fuzzy: true)->language('hungarian')->sync('manual')->build();
        $fz = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$idx]));
        $p = ProfileLoader::fromArray('gp', ['index' => 'lkt_granted', 'locales' => ['hu', 'en'], 'compare' => ['name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'], 'birth_place' => 'place'], 'block' => ['name'], 'thresholds' => ['match' => 0.9, 'review' => 0.3]]);
        try {
            Linker::postgres($fz, [$p]);
            self::fail('a granted alsoAgainst field must be refused');
        } catch (InvalidDefinition $e) {
            self::assertStringContainsString('alsoAgainst "birth_name" has granted', implode(' ', $e->violations));
        }
    }

    public function testTheLinkerFailsLoudlyWhenFuzzphonysGateProperyIsGone(): void
    {
        $read = new \ReflectionMethod(Linker::class, 'gateOf');
        self::assertInstanceOf(SearchGate::class, $read->invoke(null, $this->fuzzphony($this->gate()), 'gate'));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('cannot read its search gate');
        $read->invoke(null, $this->fuzzphony(), 'renamed');
    }

    public function testAnotherTenantsIdenticalRowNeverAppears(): void
    {
        $linker = $this->linker();
        $probe = ['name' => 'Kovács János', 'birth_date' => '1975-03-12', 'tax_id' => '8123456786'];
        $a = $linker->profile('person')->asSystem()->forTenant('a')->includeNonMatches()->limit(100)->match($probe);
        self::assertNotContains(1001, self::ids($a));
        $b = $linker->profile('person')->asActor(new Actor('b', 'bob'))->includeNonMatches()->match($probe);
        self::assertSame([1001], self::ids($b));
        self::assertSame(2, $b->weightsVersion, 'the weights of the tenant');

        $this->expectException(AccessDenied::class);
        $linker->profile('person')->asActor(new Actor('b', 'bob'))->forTenant('a')->match($probe);
    }

    public function testATenantScopedIndexNeedsATenant(): void
    {
        $this->expectException(ActorRequired::class);
        $this->linker()->profile('person')->asSystem()->match(['name' => 'Kovács János']);
    }

    public function testWithoutAGateTheTenantRulesStillHold(): void
    {
        $profile = $this->profile();
        $linker = Linker::postgres($this->fuzzphony(), [$profile], (new InMemoryWeights())->set('person', 'a', self::weightsFor($profile)));
        self::assertSame([1, 2], array_slice(self::ids($linker->profile('person')->forTenant('a')->match(['name' => 'Kovács János', 'birth_date' => '1975-03-12'])), 0, 2));
        try {
            $linker->profile('person')->match(['name' => 'Kovács János']);
            self::fail('a tenant is required');
        } catch (InvalidQuery $e) {
            self::assertStringContainsString('requires forTenant()', $e->getMessage());
        }
    }

    public function testTheTaxIdPassFindsTheRecordAlone(): void
    {
        $result = $this->linker()->profile('person')->asSystem()->forTenant('a')->includeNonMatches()->match(['tax_id' => '81234-56786']);
        self::assertSame([1], self::ids($result));
        self::assertSame(['tax_id'], $result->candidates[0]->passes);
        self::assertSame('exact_valid', $result->candidates[0]->fields[4]->level);
        foreach (['0000000000', '812', ''] as $placeholder) {
            self::assertSame([], self::ids($this->linker()->profile('person')->asSystem()->forTenant('a')->includeNonMatches()->match(['tax_id' => $placeholder])), 'a frequent placeholder is no key');
        }
    }

    public function testHiddenFieldsChangeNothingForARestrictedViewer(): void
    {
        $this->access = ['name', 'birth_name', 'mother_name', 'birth_place'];
        $probes = [
            ['name' => 'Kovács János', 'birth_date' => '1975-03-12', 'mother_name' => 'Szabó Mária'],
            ['name' => 'Kovácsné Nagy Éva', 'birth_date' => '1980-05-06'],
            ['name' => 'Szabó István', 'birth_place' => 'Szeged'],
            ['tax_id' => '8123456786', 'name' => 'Kovacs'],
        ];
        $run = function () use ($probes): array {
            $query = $this->linker()->profile('person')->asActor(new Actor('a', 'ada'))->includeNonMatches()->limit(100);

            return array_map(static fn(array $p): array => self::snapshot($query->match($p)), $probes);
        };
        $empty = $run();
        $this->load('flood');
        self::assertSame($empty, $run(), 'a granted field the viewer does not hold, empty or full of the probe words, changes nothing');
        self::assertNotSame([], $empty[0]['candidates']);
    }

    public function testAComparatorTheGuardsHideIsNotUsedAndItsKeyIsRefused(): void
    {
        $this->access = ['name', 'birth_name', 'mother_name']; // birth_place hidden by the guard
        $query = $this->linker()->profile('person')->asActor(new Actor('a', 'ada'))->includeNonMatches();
        $result = $query->match(['name' => 'Szabó István', 'birth_date' => '1990-01-01']);
        self::assertNotContains('birth_place', array_map(static fn($f): string => $f->name, $result->candidates[0]->fields));
        $this->load('flood');
        $this->connection->execute("UPDATE fz_lk_person SET birth_place = 'Zebulon'");
        $this->fuzzphony()->reindex('lkt_people');
        self::assertSame(self::snapshot($result), self::snapshot($query->match(['name' => 'Szabó István', 'birth_date' => '1990-01-01'])), 'a hidden compared field is never read');

        try {
            $query->match(['name' => 'Szabó István', 'birth_place' => self::SECRET_NAME]);
            self::fail('a hidden key is refused like an unknown one');
        } catch (InvalidQuery $e) {
            self::assertSame('Linkage profile "person" has no probe key "birth_place". Did you mean "birth_date"? Keys: name, mother_name, birth_date, tax_id, birth_name.', $e->getMessage());
        }

        $this->access = ['mother_name']; // the name hidden: its passes are not run, the alsoAgainst field is not read either
        $hidden = $this->linker()->profile('person')->asActor(new Actor('a', 'ada'))->includeNonMatches()->match(['birth_date' => '1975-03-12', 'tax_id' => '8123456786']);
        self::assertSame([1], self::ids($hidden), 'only the tax id pass runs: the date pass needs the hidden name');
    }

    public function testTheProbesBirthNameIsEvidenceOnceAndAKeyOnlyWhereTheViewerSeesIt(): void
    {
        $query = $this->linker()->profile('person')->asSystem()->forTenant('a')->includeNonMatches()->limit(100);
        // a second marriage: the new name shares nothing with the records of the first, the birth name does
        $p = static fn(\Fuzzphony\RecordLinkage\LinkResult $r, int $id): ?float => array_values(array_filter($r->candidates, static fn(\Fuzzphony\RecordLinkage\Candidate $c): bool => $c->id === $id))[0]->probability ?? null;
        $without = $query->match(['name' => 'Fehér Éva', 'birth_date' => '1980-05-06', 'mother_name' => 'Kiss Ilona']);
        $with = $query->match(['name' => 'Fehér Éva', 'birth_name' => 'Nagy Éva', 'birth_date' => '1980-05-06', 'mother_name' => 'Kiss Ilona']);
        self::assertGreaterThan($p($without, 3) ?? 0.0, $p($with, 3) ?? 0.0, 'the record with that birth name gains');
        $line = array_values(array_filter($with->candidates[0]->fields, static fn($f): bool => $f->name === 'name'))[0];
        self::assertSame(['via_birth_name', 'birth_name'], [$line->level, $line->note], 'one line for the name, the birth name is not a comparator of its own');
        self::assertCount(5, $with->candidates[0]->fields);
        self::assertSame([], $with->ignored);
        // only the birth name: the name passes look it up
        self::assertContains(4, self::ids($query->match(['birth_name' => 'Nagy Éva'])));
        self::assertSame(['birth_name' => 'empty'], $query->match(['birth_name' => ' ', 'name' => 'Nagy Éva'])->ignored);

        foreach ([['name', 'mother_name'], ['birth_name', 'mother_name']] as $access) {
            $this->access = $access; // the birth name hidden, or the name comparator that reads it hidden
            try {
                $this->linker()->profile('person')->asActor(new Actor('a', 'ada'))->match(['mother_name' => 'Kiss Ilona', 'birth_name' => self::SECRET_NAME]);
                self::fail('the birth name key is refused when the viewer may not use it');
            } catch (InvalidQuery $e) {
                self::assertStringContainsString('has no probe key "birth_name"', $e->getMessage());
                self::assertStringNotContainsString(self::SECRET_NAME, $e->getMessage());
            }
        }
    }

    public function testRulesAreBoundedExplainedLinesAfterTheSumAndReadOnlyVisibleFields(): void
    {
        $rules = [
            'place_veto' => ['all' => ['birth_place' => 'disagree'], 'none' => ['tax_id' => 'agree'], 'cap' => 'non_match'],
            'no_place' => ['all' => ['birth_place' => 'missing', 'name' => 'present'], 'bits' => -1],
            'hard' => ['all' => ['tax_id' => 'exact_valid'], 'floor' => 'match'],
        ];
        $query = $this->linker(rules: $rules)->profile('person')->asSystem()->forTenant('a')->includeNonMatches()->limit(100);
        $plain = $this->linker()->profile('person')->asSystem()->forTenant('a')->includeNonMatches()->limit(100);
        $probe = ['name' => 'Szabó István', 'birth_date' => '1990-01-01', 'birth_place' => 'Pécs'];
        $capped = array_values(array_filter($query->match($probe)->candidates, static fn($c): bool => $c->id === 5))[0];
        $free = array_values(array_filter($plain->match($probe)->candidates, static fn($c): bool => $c->id === 5))[0];
        self::assertSame(Verdict::NonMatch, $capped->verdict, 'a veto caps the verdict');
        self::assertNotSame(Verdict::NonMatch, $free->verdict);
        $line = array_values(array_filter($capped->fields, static fn($f): bool => $f->name === 'rule:place_veto'))[0];
        self::assertSame(['cap', 'non_match'], [$line->level, $line->note]);
        self::assertEqualsWithDelta($capped->weight - $free->weight, $line->weight, 1e-9, 'the rule line is the change in bits');
        self::assertLessThan(0.3, $capped->probability);

        // hard evidence lifts a weak pair over the match cut-off, the tenant filter still holds
        $hard = $query->match(['tax_id' => '8123456786', 'name' => 'Quix Ödön']);
        self::assertSame([1], array_values(array_map(static fn($c): int|string => $c->id, array_filter($hard->candidates, static fn($c): bool => $c->verdict === Verdict::Match))));
        self::assertNotContains(1001, self::ids($hard), "another tenant's identical row never appears");
        self::assertSame(self::snapshot($hard), self::snapshot($query->match(['tax_id' => '8123456786', 'name' => 'Quix Ödön'])), 'deterministic');

        // a rule on a field the viewer may not see: the field is missing to it, whatever the table holds
        $this->access = ['name', 'birth_name', 'mother_name'];
        $viewer = $this->linker(rules: $rules)->profile('person')->asActor(new Actor('a', 'ada'))->includeNonMatches()->limit(100);
        $before = $viewer->match(['name' => 'Szabó István', 'birth_date' => '1990-01-01']);
        self::assertContains('rule:no_place', array_map(static fn($f): string => $f->name, $before->candidates[0]->fields));
        self::assertNotContains('rule:place_veto', array_merge(...array_map(static fn($c): array => array_map(static fn($f): string => $f->name, $c->fields), $before->candidates)));
        $this->connection->execute("UPDATE fz_lk_person SET birth_place = 'Zebulon', tax_id = ''");
        $this->fuzzphony()->reindex('lkt_people');
        self::assertSame(self::snapshot($before), self::snapshot($viewer->match(['name' => 'Szabó István', 'birth_date' => '1990-01-01'])), 'a hidden field never changes what a rule does');
    }

    public function testProbeValuesNeverLeaveTheLookup(): void
    {
        $linker = $this->linker();
        $query = $linker->profile('person')->asActor(new Actor('a', 'ada'));
        $query->match(['name' => self::SECRET_NAME, 'birth_date' => self::SECRET_DATE, 'mother_name' => '']);
        $messages = [];
        foreach ([
            ['nmae' => self::SECRET_NAME],
            ['name' => str_repeat(self::SECRET_NAME, 20)],
            ['name' => [self::SECRET_NAME]],
            ['birth_date' => 3.5],
        ] as $bad) {
            try {
                $query->match($bad);
                self::fail('refused');
            } catch (InvalidQuery $e) {
                $messages[] = $e->getMessage();
            }
        }
        $this->limited = true;
        try {
            $query->match(['name' => self::SECRET_NAME]);
            self::fail('rate limited');
        } catch (RateLimited $e) {
            $messages[] = $e->getMessage();
        }
        $this->limited = false;

        $everything = json_encode([$messages, $this->logLines, $this->metricEvents, array_map(static fn(SearchRecord $r): array => (array) $r, $this->records)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['Zebulon', 'zebulon', 'Quixote', 'quixote', self::SECRET_DATE] as $secret) {
            self::assertStringNotContainsString($secret, $everything);
        }
        self::assertSame('link:person name,mother_name,birth_date', $this->records[0]->query);
        self::assertSame(RecordStatus::Ok, $this->records[0]->status);
        self::assertSame('ada', $this->records[0]->user);
        self::assertSame('a', $this->records[0]->tenant);
        self::assertSame(RecordStatus::RateLimited, $this->records[count($this->records) - 1]->status);
        self::assertContains(['fuzzphony.linkage.lookup', ['profile' => 'person', 'outcome' => 'none']], $this->metricEvents);
        self::assertContains(['fuzzphony.search.rate_limited', ['index' => 'lkt_people']], $this->metricEvents);
    }

    public function testTheSearchLogCountsMatchAndReviewAndUnloggedWritesNothing(): void
    {
        $query = $this->linker()->profile('person')->asSystem()->forTenant('a');
        $result = $query->match(['name' => 'Kovács János', 'birth_date' => '1975-03-12']);
        self::assertSame($result->matched, $this->records[0]->hits);
        self::assertSame(SearchGate::SYSTEM_USER, $this->records[0]->user);
        self::assertContains(['fuzzphony.linkage.lookup', ['profile' => 'person', 'outcome' => 'match']], $this->metricEvents);
        $query->unlogged()->match(['name' => 'Kovács János']);
        self::assertCount(1, $this->records);
        $review = $query->thresholds(match: 0.99999999, review: 0.01)->match(['name' => 'Nagy Éva']);
        self::assertSame(Verdict::Review, $review->candidates[0]->verdict);
        self::assertContains(['fuzzphony.linkage.lookup', ['profile' => 'person', 'outcome' => 'review']], $this->metricEvents);
    }

    public function testSqlInjectionThroughProbeValuesAndKeysDoesNothing(): void
    {
        $query = $this->linker()->profile('person')->asSystem()->forTenant('a')->includeNonMatches();
        $evil = ["x'); DROP TABLE fz_lk_person; --", 'a\\b %_ "q" {1,2}', "'}, {DROP", "8123456786'}"];
        foreach ($evil as $value) {
            $result = $query->match(['name' => $value . ' Kovács János', 'mother_name' => $value, 'tax_id' => $value, 'birth_place' => $value, 'birth_date' => $value]);
            self::assertSame(['birth_date' => 'unparsable'], array_intersect_key($result->ignored, ['birth_date' => true]));
        }
        try {
            $query->match(['name; DROP TABLE fz_lk_person' => 'x']);
            self::fail('an unknown key is refused');
        } catch (InvalidQuery) {
        }
        self::assertSame('400', \Fuzzphony\Core\Support\Coerce::str($this->connection->fetchValue('SELECT count(*) FROM fz_lk_person')));
    }

    public function testTheOrderIsDeterministicAndACappedPassKeepsItsBest(): void
    {
        $query = $this->linker(candidates: 3)->profile('person')->asSystem()->forTenant('a')->includeNonMatches()->limit(100);
        $first = $query->match(['name' => 'Kovács János', 'birth_place' => 'Budapest']);
        self::assertSame(['name'], $first->capped);
        self::assertLessThanOrEqual(3, $first->candidatesScored);
        $this->connection->execute('CLUSTER fz_lk_person USING fz_lk_person_pkey'); // another physical order changes nothing
        self::assertSame(self::snapshot($first), self::snapshot($query->match(['name' => 'Kovács János', 'birth_place' => 'Budapest'])));
        $wide = $this->linker()->profile('person')->asSystem()->forTenant('a')->includeNonMatches()->limit(100)->match(['name' => 'Nagy Mária']);
        $previous = null;
        foreach ($wide->candidates as $candidate) {
            if ($previous !== null) {
                self::assertTrue([$candidate->weight, $candidate->probability] <= [$previous->weight, $previous->probability]);
            }
            $previous = $candidate;
        }
    }

    public function testTheBestCandidateIsOnTopByBitsAndEverySimilarityIsAShareWithItsCoverage(): void
    {
        $result = $this->linker()->profile('person')->asSystem()->forTenant('a')->includeNonMatches()->limit(100)->match(['name' => 'Kovács János', 'birth_place' => 'Budapest', 'birth_date' => '1975-03-12', 'tax_id' => '8123456786']);
        self::assertNotSame([], $result->candidates);
        $weights = array_map(static fn($c): float => $c->weight, $result->candidates);
        $sorted = $weights;
        rsort($sorted);
        self::assertSame($sorted, $weights, 'descending by bits');
        foreach ($result->candidates as $c) {
            self::assertGreaterThanOrEqual(0.0, $c->similarity);
            self::assertLessThanOrEqual(1.0, $c->similarity);
            self::assertSame(4, $c->probedFields);
            self::assertLessThanOrEqual($c->probedFields, $c->comparedFields);
            self::assertSame(['similarity' => $c->similarity, 'comparedFields' => $c->comparedFields, 'probedFields' => 4], array_intersect_key($c->toArray(), ['similarity' => 1, 'comparedFields' => 1, 'probedFields' => 1]));
        }
    }

    public function testOneLookupSpendsOneTokenAndTheSystemNone(): void
    {
        $linker = $this->linker();
        $linker->profile('person')->asActor(new Actor('a', 'ada'))->match(['name' => 'Kovács János', 'birth_date' => '1975-03-12', 'tax_id' => '8123456786']);
        self::assertSame(1, $this->charges);
        $linker->profile('person')->asSystem()->forTenant('a')->match(['name' => 'Kovács János']);
        self::assertSame(1, $this->spent(), 'the system spends none');
    }

    private function spent(): int
    {
        return $this->charges;
    }

    public function testAnUntrainedProfileIsRefusedAfterTheGuardsNotBeforeThem(): void
    {
        try {
            $this->linker(trained: false)->profile('person')->asActor(new Actor('a', 'ada'))->match(['name' => 'Kovács János']);
            self::fail('untrained');
        } catch (LinkageNotTrained $e) {
            self::assertSame('Linkage profile "person" has no trained weights for this tenant: run "bin/console fuzzphony:linkage:train person" --tenant=<tenant>.', $e->getMessage());
        }
        self::assertSame(1, $this->charges, 'the guards run first (the actor is allowed, it is charged), then the missing weights refuse');
        self::assertSame([], $this->records, 'not a refusal of the actor: nothing is recorded');
        $profile = $this->profile();
        $stale = new Model(0.1, ['name' => ['exact' => [0.9, 0.1]]]);
        $linker = Linker::postgres($this->fuzzphony(), [$profile], (new InMemoryWeights())->set('person', 'a', new Weights(3, $stale)));
        $this->expectExceptionMessageMatches('/do not fit the profile \(field "name": unknown level|field "name": the model has no m\/u/');
        $linker->profile('person')->forTenant('a')->match(['name' => 'Kovács János']);
    }

    public function testTheLinkAuthorizerRefusesBeforeTheGuardsAndTheRefusalIsRecorded(): void
    {
        $deny = new class implements LinkAuthorizer {
            public ?string $asked = null;

            #[\Override]
            public function check(ProfileDefinition $profile, Actor $actor, string $attribute = self::LINK): void
            {
                $this->asked = $profile->name . ':' . $actor->user;

                throw new AccessDenied('Linking with profile "person" is not granted to this actor.');
            }
        };
        $linker = $this->linker(authorizer: $deny);
        try {
            $linker->profile('person')->asActor(new Actor('a', 'ada'))->match(['name' => self::SECRET_NAME]);
            self::fail('denied');
        } catch (AccessDenied) {
        }
        self::assertSame('person:ada', $deny->asked);
        self::assertSame(0, $this->charges);
        self::assertSame(RecordStatus::Denied, $this->records[0]->status);
        self::assertSame('link:person name', $this->records[0]->query);
        // the system is not asked
        $linker->profile('person')->asSystem()->forTenant('a')->match(['name' => 'Kovács János']);
    }

    public function testTheQueryOptionsAreChecked(): void
    {
        $query = $this->linker()->profile('person');
        foreach ([static fn() => $query->limit(0), static fn() => $query->limit(101), static fn() => $query->thresholds(match: 0.5, review: 0.6)] as $bad) {
            try {
                $bad();
                self::fail('refused');
            } catch (InvalidQuery $e) {
                self::assertMatchesRegularExpression('/limit must be between 1 and 100|thresholds need 0 < review <= match < 1/', $e->getMessage());
            }
        }
        $result = $query->asSystem()->forTenant('a')->limit(1)->thresholds(review: 0.2)->match(['name' => 'Kovács János', 'birth_date' => '2020-13-45', 'mother_name' => 12]);
        self::assertCount(1, $result->candidates);
        self::assertSame(['birth_date' => 'unparsable'], $result->ignored);
        self::assertSame([], $this->linker()->profile('person')->asSystem()->forTenant('a')->match(['name' => 'Kovács', 'birth_date' => '1975'])->candidates, 'a single name token and a partial date look nothing up');
        self::assertSame([], $this->linker()->profile('person')->asSystem()->forTenant('a')->match(['birth_date' => '1975-03-12'])->candidates, 'a date pass whose name is not given is not run');
        self::assertSame([], $this->linker()->profile('person')->asSystem()->forTenant('a')->match(['name' => 'Kiss Ilona', 'birth_date' => '2000-02-29'])->ignored, 'a leap day: its neighbours a year off do not exist and are left out');
        try {
            $query->asSystem()->forTenant('a')->match(['name' => new \DateTimeImmutable()]);
            self::fail('only a date takes a DateTimeInterface');
        } catch (InvalidQuery $e) {
            self::assertSame('Probe key "name" of linkage profile "person" takes a string.', $e->getMessage());
        }
        self::assertSame(['person'], array_keys($this->linker()->profiles()));
        $this->linker()->resetCaches();
    }

    public function testAnIndexWithoutTenantRefusesOneAndOtherKeyKindsAreLookedUp(): void
    {
        $profile = ProfileLoader::fromArray('flat', [
            'index' => 'lkt_flat', 'locales' => ['hu'],
            'compare' => ['name' => 'company_name', 'birth_place' => 'place', 'code' => 'identifier', 'tax_int' => 'exact', 'score' => 'exact', 'birth_date' => 'date'],
            'block' => ['code', 'tax_int', 'score', 'birth_place', 'name', 'birth_date'],
        ]);
        $linker = Linker::postgres($this->fuzzphony($this->gate(false)), ['flat' => [
            'index' => 'lkt_flat', 'locales' => ['hu'],
            'compare' => ['name' => 'company_name', 'birth_place' => 'place', 'code' => 'identifier', 'tax_int' => 'exact', 'score' => 'exact', 'birth_date' => 'date'],
            'block' => ['code', 'tax_int', 'score', 'birth_place', 'name', 'birth_date'],
        ]], (new InMemoryWeights())->set('flat', null, self::weightsFor($profile)));
        $query = $linker->profile('flat')->includeNonMatches()->limit(100);
        self::assertSame([1], self::ids($query->match(['code' => '8123456786'])), 'an identifier on a fuzzy field');
        self::assertSame([7], self::ids($query->match(['tax_int' => 8999999999])), 'an int filter');
        self::assertSame([], self::ids($query->match(['tax_int' => '89999x99999', 'score' => '1.5555'])), 'not digits; a float filter is no key');
        self::assertContains(5, self::ids($query->match(['birth_place' => 'Szeged'])));
        self::assertContains(3, self::ids($query->match(['name' => 'Kovácsné Kft.'])), 'a single company token of 4+ characters');
        self::assertNotSame([], self::ids($query->match(['birth_date' => '1990-01-01'])), 'a date pass without with:');
        $this->expectException(InvalidQuery::class);
        $linker->profile('flat')->forTenant('a')->match(['name' => 'x']);
    }

    public function testTheMatchCommandPrintsTheCandidatesAndTheirExplanation(): void
    {
        $tester = new CommandTester(new LinkageMatchCommand($this->linker($this->gate(false))));
        self::assertSame(0, $tester->execute(['profile' => 'person', '-s' => ['name=Kovács János', 'birth_date=1975-03-12', 'birth_place='], '--tenant' => 'a', '--user' => 'ops', '-l' => '2', '--match' => '0.9', '--review' => '0.2']));
        $out = $tester->getDisplay();
        self::assertMatchesRegularExpression('/#1 lkt_people 1  \d+ % \(\d\/\d fields\)  P=/', $out);
        self::assertStringContainsString('(passes: birth_date+name, name)', $out);
        self::assertStringContainsString('Not used: birth_place (empty)', $out);
        self::assertMatchesRegularExpression('/name\s+exact\s+\+\d/', $out);
        self::assertSame([], $this->records, 'unlogged unless --log');

        self::assertSame(0, $tester->execute(['profile' => 'person', '--probe' => '{"name": "Kovács János", "tax_id": null}', '--tenant' => 'a', '--format' => 'json', '--include-review' => true, '--log' => true]));
        $json = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertSame('person', $json['profile']);
        self::assertCount(1, $this->records);

        self::assertSame(0, $tester->execute(['profile' => 'person', '--probe' => '{"name": "Kovács János"}', '--tenant' => 'a', '--json' => true, '--all' => true]), 'the old spellings');
        self::assertIsArray(json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR));

        $capped = new CommandTester(new LinkageMatchCommand($this->linker($this->gate(false), candidates: 1)));
        $capped->execute(['profile' => 'person', '-s' => ['name=Kovács János'], '--tenant' => 'a']);
        self::assertStringContainsString('Capped passes (their best candidates were kept): name', $capped->getDisplay());
    }

    public function testTheMatchCommandRefusesBadInputWithoutEchoingValues(): void
    {
        $tester = new CommandTester(new LinkageMatchCommand($this->linker($this->gate(false))));
        $cases = [
            [['-s' => ['name']], 2, '-s takes key=value'],
            [['-s' => ['=x']], 2, '-s takes key=value'],
            [[], 2, 'Give the probe with -s key=value'],
            [['--probe' => '[1]'], 2, '--probe must be a JSON object'],
            [['--probe' => '{bad'], 2, '--probe must be a JSON object'],
            [['--probe' => '{"name": ["Zebulon"]}'], 2, 'the value of "name" must be a string'],
            [['--tenant' => '', '-s' => ['name=x']], 2, '--tenant needs a value'],
            [['--match' => 'Zebulon', '-s' => ['name=x']], 2, '--match must be a number'],
            [['--review' => 'Zebulon', '-s' => ['name=x']], 2, '--review must be a number'],
            [['-s' => ['nmae=Zebulon'], '--tenant' => 'a'], 1, 'has no probe key "nmae"'],
            [['-s' => ['name=Zebulon']], 1, 'requires forTenant()'],
            [['-s' => ['name=Zebulon'], '--tenant' => 'c'], 1, 'has no trained weights for this tenant'],
        ];
        foreach ($cases as [$input, $code, $message]) {
            self::assertSame($code, $tester->execute(['profile' => 'person', ...$input]), $message);
            $out = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
            self::assertStringContainsString($message, $out);
            self::assertStringNotContainsString('Zebulon', $out);
        }
        self::assertSame(1, $tester->execute(['profile' => 'persn', '-s' => ['name=x']]));
        self::assertStringContainsString('did you mean "person"', $tester->getDisplay());
        $completion = new CommandCompletionTester(new LinkageMatchCommand($this->linker()));
        self::assertSame(['person'], $completion->complete(['']));
    }

    public function testPlainPhpTakesProfileClassesAndNeedsPostgres(): void
    {
        $linker = Linker::postgres($this->fuzzphony(), [new LinkerTestProfile()]);
        self::assertSame(['by_class'], array_keys($linker->profiles()));
        $other = new Fuzzphony(self::createStub(\Fuzzphony\Core\Engine\Engine::class), new IndexRegistry([$this->index()]));
        $this->expectException(InvalidConfiguration::class);
        Linker::postgres($other, []);
    }
}

#[AsLinkProfile('by_class', index: 'lkt_people')]
final class LinkerTestProfile
{
    public function build(LinkProfile $p): void
    {
        $p->locales('hu')->compare('name', C::personName())->block('name');
    }
}
