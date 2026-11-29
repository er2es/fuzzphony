<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection as Dbal;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\RecordLinkage\Candidate;
use Fuzzphony\RecordLinkage\LinkResult;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Lookup\Blocking;
use Fuzzphony\RecordLinkage\Lookup\Probe;
use Fuzzphony\RecordLinkage\Scoring\Verdict;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What the /linkage page needs besides the Linker itself: the probe fields of each profile, the example chips (picked from the seeded
 * data by deterministic queries), the rows of the candidates, the ground truth badge (the demo-only read of `entity_id`, which no index
 * holds), the blocking statement with its timing and plan, and the stored weights. The lookups are the library's (`Linker`, as system:
 * the data is synthetic and public, like the catalogue pages); everything that reads the tables here is a SELECT.
 */
final readonly class Linkage
{
    /** profile => table, the probe fields in form order (field => label), the columns shown for a candidate, and the sentence under the title. */
    public const array PROFILES = [
        'person' => [
            'label' => 'Person', 'table' => 'lk_person',
            'fields' => ['name' => 'Name', 'birth_name' => 'Birth name', 'birth_date' => 'Birth date', 'birth_place' => 'Birth place', 'mother_name' => "Mother's name", 'tax_id' => 'Tax id'],
            'hints' => ['name' => 'Kovács János', 'birth_name' => 'Nagy Éva', 'birth_date' => '1975-03-12', 'birth_place' => 'Budapest', 'mother_name' => 'Szabó Mária', 'tax_id' => '8123456789'],
            'en' => [
                'hints' => ['name' => 'William Smith', 'birth_name' => 'Mary Jones', 'birth_date' => '1975-03-12', 'birth_place' => 'Leeds', 'mother_name' => 'Susan Brown'],
                'note' => 'English people carry no tax id in this data set, so that field is not offered.',
            ],
            'about' => 'Is this person already in the register? Hungarian and English people, with typos, married names, nicknames, swapped dates and missing values.',
        ],
        'company' => [
            'label' => 'Company', 'table' => 'lk_company',
            'fields' => ['name' => 'Name', 'tax_number' => 'Tax number', 'reg_number' => 'Registration number', 'city' => 'City'],
            'hints' => ['name' => 'Pannon Tanácsadó Kft.', 'tax_number' => '12345678-2-41', 'reg_number' => '01-09-123456', 'city' => 'Győr'],
            'en' => [
                'labels' => ['tax_number' => 'EIN', 'reg_number' => 'Company number'],
                'hints' => ['name' => 'Acme Consulting Ltd', 'tax_number' => '59-8609161', 'reg_number' => '67337433', 'city' => 'Bristol'],
            ],
            'about' => 'Is this company already in the register? Hungarian and English companies, with typos, other legal forms, a missing city or number.',
        ],
    ];

    /**
     * The similarity bands, worst to best (the lower bound in percent): one definition for every view that shows a similarity.
     * White text on each colour is at least 4.5:1 (see the --band-* variables in app.css).
     */
    public const array BANDS = [
        ['key' => 'red', 'from' => 0, 'label' => 'very low similarity'],
        ['key' => 'pink', 'from' => 15, 'label' => 'low similarity'],
        ['key' => 'orange', 'from' => 35, 'label' => 'moderate similarity'],
        ['key' => 'yellow', 'from' => 55, 'label' => 'fair similarity'],
        ['key' => 'green', 'from' => 75, 'label' => 'high similarity'],
        ['key' => 'dark-green', 'from' => 90, 'label' => 'very high similarity'],
    ];

    /** @return array{key: string, from: int, label: string} the band of a similarity (0..1) */
    public static function band(float $similarity): array
    {
        $percent = (int) round($similarity * 100);
        $band = self::BANDS[0];
        foreach (self::BANDS as $candidate) {
            if ($percent >= $candidate['from']) {
                $band = $candidate;
            }
        }

        return $band;
    }

    /** The corruptions an example chip shows, per profile: flag => label (a chip is made for each language that has a row for it). */
    private const array KINDS = [
        'person' => ['typo' => 'typo', 'married_form' => 'married name', 'nickname' => 'nickname', 'day_month_swap' => 'day / month swapped', 'accents' => 'missing accents', 'order_swapped' => 'name order swapped'],
        'company' => ['typo' => 'typo', 'legal_form_changed' => 'other legal form', 'legal_form_dropped' => 'no legal form', 'abbrev_place' => 'abbreviated city', 'tax_typo' => 'tax number typo'],
    ];

    /** A probe no entity belongs to (a made-up name), per language. */
    private const array STRANGERS = [
        'person' => [
            'hu' => ['name' => 'Zsigmondy Bulcsú', 'birth_date' => '1961-02-17', 'birth_place' => 'Mezőkövesd', 'mother_name' => 'Hajdú Zsuzsanna'],
            'en' => ['name' => 'Quentin Fairweather', 'birth_date' => '1983-09-30', 'birth_place' => 'Harrogate', 'mother_name' => 'Imogen Pratt'],
        ],
        'company' => [
            'hu' => ['name' => 'Zsigmondy Hajózási Kft.', 'city' => 'Mezőkövesd'],
            'en' => ['name' => 'Fairweather Pratt Ltd'],
        ],
    ];

    public const int LIMIT = 10;

    public function __construct(
        private Linker $linker,
        private Fuzzphony $fuzzphony,
        private Connection $connection,
        private Dbal $dbal,
        #[Autowire(service: 'app.linkage_cache')] private CacheItemPoolInterface $cache,
    ) {}

    /** @return list<string> the probe fields of a profile */
    public static function fields(string $profile): array
    {
        return array_keys(self::PROFILES[$profile]['fields']);
    }

    /** True when the data set was seeded (DEMO_LINKAGE=1) and both profiles are trained: the page then works. */
    public function rows(string $profile): int
    {
        return (int) $this->dbal->fetchOne('SELECT count(*) FROM ' . self::PROFILES[$profile]['table']);
    }

    /**
     * The example chips of a profile: key => [label, language, probe values, the row it was taken from, the entity's rows]. Picked from the seeded
     * rows with one query (the row with the fewest corruptions that has the flag, of an entity with at least two rows, lowest id first), so the
     * same seed gives the same chips; cached for the row count in /tmp.
     *
     * @return array<string, array{label: string, locale: string, probe: array<string, string>, source: int|null, entity: int|null, size: int}>
     */
    public function chips(string $profile): array
    {
        $table = self::PROFILES[$profile]['table'];
        $rows = $this->rows($profile);
        $item = $this->cache->getItem(sprintf('chips_%s_%d', $profile, $rows));
        if ($item->isHit()) {
            /** @var array<string, array{label: string, locale: string, probe: array<string, string>, source: int|null, entity: int|null, size: int}> */
            return $item->get();
        }
        $columns = implode(', ', array_map(static fn(string $f): string => $f === 'birth_date' ? 'p.birth_date::text AS birth_date' : 'p.' . $f, self::fields($profile)));
        $kinds = implode(', ', array_map(fn(string $k): string => $this->dbal->quote($k), array_keys(self::KINDS[$profile])));
        // tax_typo: only that row's tax number is probed (a tax number only); the others fill every field the row has
        $found = $this->dbal->fetchAllAssociative(<<<SQL
            WITH multi AS (SELECT entity_id, count(*) AS size FROM {$table} GROUP BY entity_id HAVING count(*) > 1)
            SELECT DISTINCT ON (p.locale, k.kind) p.locale, k.kind, p.id, p.entity_id, m.size, {$columns}
            FROM {$table} p JOIN multi m USING (entity_id), unnest(p.flags) AS k(kind)
            WHERE k.kind IN ({$kinds})
            ORDER BY p.locale, k.kind, cardinality(p.flags), p.id
            SQL);
        $chips = [];
        foreach (['hu', 'en'] as $locale) {
            foreach (self::KINDS[$profile] as $kind => $label) {
                foreach ($found as $row) {
                    if ($row['locale'] !== $locale || $row['kind'] !== $kind) {
                        continue;
                    }
                    $probe = [];
                    foreach (self::fields($profile) as $field) {
                        $value = trim((string) ($row[$field] ?? ''));
                        if ($value !== '' && ($kind !== 'tax_typo' || $field === 'tax_number')) {
                            $probe[$field] = $value;
                        }
                    }
                    $chips[$locale . '-' . $kind] = ['label' => $label, 'locale' => $locale, 'probe' => $probe, 'source' => (int) $row['id'], 'entity' => (int) $row['entity_id'], 'size' => (int) $row['size']];
                }
            }
            $chips[$locale . '-new'] = ['label' => 'no match', 'locale' => $locale, 'probe' => self::STRANGERS[$profile][$locale], 'source' => null, 'entity' => null, 'size' => 0];
        }
        $item->set($chips);
        $item->expiresAfter(86400);
        $this->cache->save($item);

        return $chips;
    }

    /**
     * One lookup, as the page shows it.
     *
     * @param array<string, string> $probe  field => text, empty values already left out
     * @param array{source: int|null, entity: int|null, size: int}|null $truth the chip the probe still equals (the ground truth of its entity), or null
     *
     * @return array<string, mixed>
     */
    public function lookup(string $profile, array $probe, ?array $truth): array
    {
        $result = $this->linker->profile($profile)->asSystem()->unlogged()->limit(self::LIMIT)->includeNonMatches()->match($probe);
        $ids = array_map(static fn(Candidate $c): int => (int) $c->id, $result->candidates);
        $rows = $this->records($profile, $ids);
        $found = $foundAsMatch = 0;
        $candidates = [];
        foreach ($result->candidates as $c) {
            $row = $rows[(int) $c->id] ?? [];
            $entity = isset($row['entity_id']) ? (int) $row['entity_id'] : null;
            $isSource = $truth !== null && $truth['source'] === (int) $c->id;
            $same = $truth !== null && $truth['entity'] !== null && $entity === $truth['entity'] && !$isSource;
            if ($same && $c->verdict !== Verdict::NonMatch) {
                ++$found;
                $foundAsMatch += $c->verdict === Verdict::Match ? 1 : 0;
            }
            $candidates[] = ['c' => $c, 'row' => $row, 'same' => $same, 'source' => $isSource];
        }
        $statement = $this->statement($profile, $probe);
        $sqlMs = $statement === null ? 0.0 : $this->timeStatement($statement);

        return [
            'result' => $result,
            'candidates' => $candidates,
            'found' => $found,
            'foundAsMatch' => $foundAsMatch,
            'of' => $truth !== null && $truth['entity'] !== null ? $truth['size'] - 1 : null,
            'sqlMs' => $sqlMs,
            'scoreMs' => max(0.0, $result->tookMs - $sqlMs),
            'statement' => $statement,
        ];
    }

    /**
     * The blocking statement of a probe, as the lookup builds it (the library's own classes, marked @internal there: the SQL tab is the one
     * place the demo reaches into them).
     *
     * @param array<string, string> $probe
     *
     * @return array{sql: string, params: array<string, scalar|null>, passes: list<string>}|null
     */
    public function statement(string $profile, array $probe): ?array
    {
        $definition = $this->linker->profiles()[$profile];
        $engine = $this->fuzzphony->engine();
        \assert($engine instanceof PostgresEngine);
        $pack = PackLoader::load($definition->locales);
        $statement = (new Blocking($this->linker->index($definition), $engine->names(), $definition, $pack))
            ->statement(Probe::of($definition, $definition->fields(), $pack, $probe), $definition->fields(), null, null, $definition->candidates);

        return $statement === null ? null : ['sql' => $statement['sql'], 'params' => $statement['params'], 'passes' => $statement['passes']];
    }

    /** The statement's own time: a warm second run (the lookup above has just read the same pages), in ms. */
    private function timeStatement(array $statement): float
    {
        $engine = $this->fuzzphony->engine();
        \assert($engine instanceof PostgresEngine);
        $started = hrtime(true);
        $engine->linkageRows($statement['sql'], $statement['params'], Blocking::TEXT_SIMILARITY);

        return (hrtime(true) - $started) / 1e6;
    }

    /**
     * EXPLAIN (ANALYZE only when the demo allows it) of the statement, in a transaction that is rolled back, at the word similarity the lookup uses.
     *
     * @param array{sql: string, params: array<string, scalar|null>, passes: list<string>} $statement
     *
     * @return list<string>
     */
    public function plan(array $statement, bool $analyze): array
    {
        $options = $analyze ? 'ANALYZE, BUFFERS' : 'COSTS';
        $lines = [];
        try {
            $this->connection->transactional(function () use ($statement, $options, &$lines): void {
                $this->connection->execute(sprintf("SELECT set_config('pg_trgm.word_similarity_threshold', '%s', true)", Blocking::TEXT_SIMILARITY));
                foreach ($this->connection->fetchAll('EXPLAIN (' . $options . ') ' . $statement['sql'], $statement['params']) as $row) {
                    $lines[] = (string) reset($row);
                }
            });
        } catch (\Throwable $e) {
            return ['The plan could not be read (' . $e::class . ').'];
        }

        return $lines;
    }

    /**
     * The candidates' rows, with the truth column (a demo-only read as the demo's role: the SELECT grant of the table, never an index).
     *
     * @param list<int> $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function records(string $profile, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $columns = implode(', ', array_map(static fn(string $f): string => $f === 'birth_date' ? 'birth_date::text AS birth_date' : $f, self::fields($profile)));
        $rows = [];
        foreach ($this->dbal->fetchAllAssociative(sprintf('SELECT id, locale, entity_id, %s FROM %s WHERE id IN (%s)', $columns, self::PROFILES[$profile]['table'], implode(', ', array_map('intval', $ids)))) as $row) {
            $rows[(int) $row['id']] = $row;
        }

        return $rows;
    }

    /**
     * The trained weights of a profile: the active version, per comparator and level the m, u and weight, lambda and what the training reported.
     *
     * @return array{version: int, trained_at: string, rows: int, lambda: float, iterations: int, converged: bool, fallbacks: array<string, string>, comparators: array<string, array<string, array{m: float, u: float, weight: float}>>, prior: float}|null
     */
    public function weights(string $profile): ?array
    {
        $engine = $this->fuzzphony->engine();
        \assert($engine instanceof PostgresEngine);
        try {
            $versions = (new WeightsStore($this->connection, $engine->names()))->versions($profile, '');
        } catch (\Throwable) {
            return null;
        }
        foreach ($versions as $v) {
            if (!$v['active']) {
                continue;
            }
            $model = $v['weights']->model;
            $comparators = [];
            foreach ($model->params as $field => $levels) {
                foreach ($levels as $level => [$m, $u]) {
                    $comparators[$field][$level] = ['m' => $m, 'u' => $u, 'weight' => log($m / $u, 2)];
                }
            }

            return [
                'version' => $v['version'],
                'trained_at' => $v['trained_at'],
                'rows' => $v['rows_at_train'],
                'lambda' => $model->lambda,
                'iterations' => (int) ($v['stats']['lambda_iterations'] ?? 0),
                'converged' => ($v['stats']['converged'] ?? false) === true,
                'fallbacks' => is_array($v['stats']['fallbacks'] ?? null) ? $v['stats']['fallbacks'] : [],
                'comparators' => $comparators,
                'prior' => $model->priorWeight(),
            ];
        }

        return null;
    }

    /** @return array<string, string> field => the comparator kind of the profile ("person_name", "identifier hu.tax_id") */
    public function comparators(string $profile): array
    {
        $out = [];
        foreach ($this->linker->profiles()[$profile]->compare as $field => $spec) {
            $out[$field] = $spec->type . ($spec->scheme !== null ? ' ' . $spec->scheme : '') . ($spec->alsoAgainst !== null ? ' + ' . $spec->alsoAgainst : '');
        }

        return $out;
    }
}
