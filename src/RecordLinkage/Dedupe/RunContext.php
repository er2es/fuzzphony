<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\Types;
use Fuzzphony\Engine\Postgres\Sql\FilterCompiler;
use Fuzzphony\RecordLinkage\Compare\Comparator as Working;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Lookup\Blocking;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use Fuzzphony\RecordLinkage\Store\RowValues;
use Fuzzphony\RecordLinkage\Weights\Weights;

/**
 * @internal Everything the phases of one dedupe run share: the fixed inputs, the run number, the cursor and the stats (the mutable state
 * of the run, saved with each committed batch), and the helpers that name tables, bind the tenant and read rows.
 */
final class RunContext
{
    public int $run = 0;
    /** @var array<string, mixed> */
    public array $cursor = [];
    /** @var array<string, mixed> */
    public array $stats = [];
    public ?Weights $model = null;
    public readonly string $type;
    public readonly string $select;
    /** @var array<string, string> */
    public readonly array $columns;
    /** @var array<string, string> */
    public readonly array $alt;
    /** salt and pepper of the erasure digest */
    public readonly string $erasureSalt;
    /** @var array<string, string> the bound pepper of the erasure salt */
    public readonly array $erasureParams;
    public readonly RowFingerprints $fingerprints;

    /**
     * @param array<string, Working>    $comparators
     * @param \Closure(): Weights       $weights
     * @param (\Closure(string, int): void)|null $progress
     */
    public function __construct(
        public readonly Connection $connection,
        public readonly Names $names,
        public readonly ProfileDefinition $profile,
        public readonly Dedupe $dedupe,
        public readonly IndexDefinition $index,
        public readonly bool|int|float|string|null $tenant,
        public readonly string $tenantKey,
        public readonly LocalePack $pack,
        public readonly array $comparators,
        public readonly \Closure $weights,
        public readonly DedupeOptions $options,
        public readonly ?\Closure $progress,
        Pepper $pepper,
    ) {
        $this->type = Types::id($index->idType);
        [$this->select, $this->columns, $this->alt] = (new Blocking($index, $names, $profile, $pack))->select($profile->fields());
        $this->erasureSalt = $pepper->salt($names);
        $this->erasureParams = $pepper->params();
        $this->fingerprints = new RowFingerprints($names, $profile, $index, $pack, $tenant);
    }

    /** The scoring after the weights: the rules and the thresholds (a resumed run must not mix pairs scored under two rule sets). */
    public function rulesHash(): string
    {
        return hash('sha256', serialize([$this->profile->rules, $this->profile->thresholds]));
    }

    public function count(string $table): int
    {
        if ($this->connection->fetchValue('SELECT to_regclass(:t) IS NOT NULL', ['t' => $table]) !== true) {
            return -1;
        }

        return Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s', $table)));
    }

    public function resetScoring(): void
    {
        $this->cursor['at'] = null;
        foreach (['scored', 'stored', 'vetoed', 'unprobed', 'thin'] as $counter) {
            $this->cursor[$counter] = 0;
        }
    }

    /** The current fingerprint of one row (fp_v1 over Blocking::select()'s columns), as a LATERAL subquery; no row = NULL. */
    public function fingerprintOf(string $id, string $prefix): string
    {
        return $this->fingerprints->sql($id, $prefix);
    }

    /** @return array<string, scalar|null> */
    public function fingerprintParams(string $prefix): array
    {
        return $this->fingerprints->params($prefix, $this->tenantKey);
    }

    public function clearRun(Connection $c, int $run): void
    {
        foreach ([...['pairs', 'clusters_next', 'review_next'], ...($this->dedupe->incremental === null ? [] : ['rows_next'])] as $table) {
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $this->t($table)), ['t' => $this->tenantKey, 'r' => $run]);
        }
    }

    public function dropRuntime(int $run): void
    {
        $this->connection->execute(sprintf('DROP TABLE IF EXISTS %s, %s, %s, %s', $this->t('keys_' . $run), $this->t('cand_' . $run), $this->t('veto_' . $run), $this->t('parts_' . $run)));
    }

    /** Forgets the score partitions of this run (a parallel scoring's progress table): it starts again or is done with. */
    public function dropParts(): void
    {
        $this->connection->execute(sprintf('DROP TABLE IF EXISTS %s', $this->t('parts_' . $this->run)));
    }

    /** The sum of one counter over the score partitions (null: the run has no partition table). */
    public function partsSum(string $counter): int
    {
        return Coerce::int($this->connection->fetchValue(sprintf('SELECT coalesce(sum(coalesce(CAST(cursor->>%s AS bigint), 0)), 0) FROM %s', self::quote($counter), $this->t('parts_' . $this->run))));
    }

    public function t(string $object): string
    {
        return $this->names->linkageDedupe($this->profile->name, $object);
    }

    /** The tenant condition on the sidecar, with its own parameter name (one per occurrence). */
    public function tenantWhere(string $alias, string $param): string
    {
        return $this->tenant === null || $this->index->tenant === null ? 'TRUE' : sprintf('%s%s = :%s_tn', $alias, FilterCompiler::column($this->index->tenant), $param);
    }

    /** @return array<string, scalar|null> */
    public function tenantParams(string $param): array
    {
        return $this->tenant === null || $this->index->tenant === null ? [] : [$param . '_tn' => $this->tenant];
    }

    /**
     * A row's compared values, as the trainer reads them (trimmed, empty = null).
     *
     * @param array<string, mixed> $row
     *
     * @return array{array<string, ?string>, array<string, ?string>}
     */
    public function record(array $row, string $prefix): array
    {
        return [
            RowValues::trimmedColumns($row, $prefix, $this->columns),
            RowValues::trimmedColumns($row, $prefix, $this->alt),
        ];
    }

    public function tick(string $phase, int $done): void
    {
        if ($this->progress !== null) {
            ($this->progress)($phase, $done);
        }
    }

    public function saveCursor(Connection $c): void
    {
        $c->execute(sprintf('UPDATE %s SET cursor = CAST(:c AS jsonb) WHERE tenant = :t AND run_id = :r', $this->t('runs')), ['c' => self::encode($this->cursor), 't' => $this->tenantKey, 'r' => $this->run]);
    }

    public function save(): void
    {
        if (($this->cursor['phase'] ?? null) === 'done') {
            $this->connection->execute(sprintf('UPDATE %s SET stats = CAST(:s AS jsonb) WHERE tenant = :t AND run_id = :r', $this->t('runs')), ['s' => self::encode($this->stats), 't' => $this->tenantKey, 'r' => $this->run]);

            return;
        }
        $this->connection->execute(sprintf('UPDATE %s SET cursor = CAST(:c AS jsonb), stats = CAST(:s AS jsonb) WHERE tenant = :t AND run_id = :r', $this->t('runs')), ['c' => self::encode($this->cursor), 's' => self::encode($this->stats), 't' => $this->tenantKey, 'r' => $this->run]);
    }

    /** @param array<array-key, mixed> $value */
    public static function encode(array $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return array<string, mixed> */
    public static function decode(string $json): array
    {
        $value = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);

        return is_array($value) ? array_filter($value, static fn(int|string $k): bool => is_string($k), \ARRAY_FILTER_USE_KEY) : [];
    }

    public static function quote(string $qualified): string
    {
        return "'" . str_replace("'", "''", $qualified) . "'";
    }
}
