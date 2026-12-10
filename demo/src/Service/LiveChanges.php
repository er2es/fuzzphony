<?php

declare(strict_types=1);

namespace App\Service;

use App\Linkage\Tables;
use Doctrine\DBAL\Connection as Dbal;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\RecordLinkage\Linker;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The Live changes page (/linkage/live): a visitor inserts, edits or deletes a demo person row, the library syncs the index (`Fuzzphony::refresh()`),
 * and the `worker` container's incremental cycle (`dedupe.incremental` of the person profile) brings the clusters up to date. This class does the write
 * (only with DEMO_ALLOW_LIVE, only the columns the database role was granted) and reads what the page shows: the cluster before and after
 * (`LinkQuery::clusterOf()`), the membership steps (`LinkQuery::whyClustered()`), and, with plain SELECTs on the dedupe tables like the Processing page,
 * the ledger row, the watermark and the backlog.
 */
final readonly class LiveChanges
{
    /** The columns a visitor may write (and the column of the form), field => label, max length. */
    public const array FIELDS = ['name' => ['Name', 80], 'birth_date' => ['Birth date', 10], 'birth_place' => ['Birth place', 60], 'mother_name' => ["Mother's name", 80], 'tax_id' => ['Tax id', 11]];

    /** After this many seconds without an event the page says the worker is slow (it keeps waiting). */
    public const int SLOW = 30;

    /** Members listed before and after (a cluster is at most 50). */
    public const int SHOWN = 12;

    public function __construct(
        private Dbal $dbal,
        private Linker $linker,
        private Fuzzphony $fuzzphony,
        private Tables $tables,
        #[Autowire('%env(demoflag:DEMO_ALLOW_LIVE)%')] private bool $allowed = false,
    ) {}

    public function allowed(): bool
    {
        return $this->allowed;
    }

    /** @return array<string, mixed>|null the row (the compared columns and the truth `entity_id`), null when there is none */
    public function row(int $id): ?array
    {
        $row = $this->dbal->fetchAssociative('SELECT id, locale, name, mother_name, birth_place, birth_date::text AS birth_date, tax_id, entity_id, \'live\' = ANY (flags) AS live FROM lk_person WHERE id = :id', ['id' => $id]);

        return $row === false ? null : $row;
    }

    /**
     * A few rows that are in a small cluster, to start an edit from (their members are listed): the first clusters of two or three rows.
     *
     * @return list<array{id: int, members: list<int>}>
     */
    public function examples(): array
    {
        $clusters = $this->tables->find('person', 'clusters');
        if ($clusters === null) {
            return [];
        }
        $out = [];
        foreach ($this->dbal->fetchAllAssociative(sprintf("SELECT cluster_id, array_agg(id ORDER BY id)::text AS members FROM %1\$s WHERE tenant = '' AND cluster_id IN (SELECT cluster_id FROM %1\$s WHERE tenant = '' AND cluster_id < 5000 GROUP BY cluster_id HAVING count(*) BETWEEN 2 AND 3 ORDER BY cluster_id LIMIT 3) GROUP BY cluster_id ORDER BY cluster_id", $clusters)) as $r) {
            $members = array_map('intval', explode(',', trim((string) $r['members'], '{}')));
            $out[] = ['id' => $members[0], 'members' => $members];
        }

        return $out;
    }

    /** True when this stack's person profile is incremental and has its ledger (a batch run was made): the page has something to show. */
    public function ready(): bool
    {
        $rows = $this->tables->find('person', 'rows');

        return $rows !== null && (bool) $this->dbal->fetchOne(sprintf('SELECT EXISTS (SELECT 1 FROM %s)', $rows));
    }

    /**
     * Cleans the form: the five fields as trimmed strings of at most their length. Returns the fields and the error ('' = none).
     *
     * @param array<string, mixed> $input
     *
     * @return array{0: array<string, string>, 1: string}
     */
    public static function clean(array $input): array
    {
        $out = [];
        foreach (self::FIELDS as $field => [, $max]) {
            $value = $input[$field] ?? '';
            $out[$field] = mb_substr(trim(\is_string($value) ? $value : ''), 0, $max);
        }
        if ($out['name'] === '') {
            return [$out, 'The name is required.'];
        }
        if ($out['birth_date'] !== '' && (1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', $out['birth_date']) || !checkdate((int) substr($out['birth_date'], 5, 2), (int) substr($out['birth_date'], 8, 2), (int) substr($out['birth_date'], 0, 4)))) {
            return [$out, 'The birth date must be a date like 1975-03-12 (or empty).'];
        }
        if ($out['tax_id'] !== '' && 1 !== preg_match('/^\d{1,11}$/', $out['tax_id'])) {
            return [$out, 'The tax id is digits only.'];
        }

        return [$out, ''];
    }

    /**
     * Writes the change and syncs the index; returns the state the page starts from (the cluster before, the database clock at the change).
     *
     * @param array<string, string> $fields cleaned by clean(); ignored by a delete
     *
     * @return array<string, mixed>
     */
    public function change(string $action, ?int $id, array $fields): array
    {
        $before = $id === null ? null : $this->cluster($id);
        $t0 = (string) $this->dbal->fetchOne('SELECT clock_timestamp()::text');
        $columns = array_map(static fn(string $v): ?string => $v === '' ? null : $v, $fields);
        if ($action === 'insert') {
            // entity_id is the generator's truth column: a row added here is its own (random, negative) entity; flags 'live' marks it deletable
            $id = (int) $this->dbal->fetchOne(
                "INSERT INTO lk_person (locale, name, mother_name, birth_place, birth_date, tax_id, entity_id, flags) VALUES ('hu', :name, :mother_name, :birth_place, :birth_date, :tax_id, :entity, ARRAY['live']) RETURNING id",
                [...$columns, 'entity' => -random_int(1, \PHP_INT_MAX)],
            );
        } elseif ($action === 'update') {
            $this->dbal->executeStatement('UPDATE lk_person SET name = :name, mother_name = :mother_name, birth_place = :birth_place, birth_date = :birth_date, tax_id = :tax_id WHERE id = :id', [...$columns, 'id' => $id]);
        } else {
            $this->dbal->executeStatement("DELETE FROM lk_person WHERE id = :id AND 'live' = ANY (flags)", ['id' => $id]);
        }
        // manual sync: the write reaches the sidecar (which stamps indexed_at, what the worker's cycle reads) through refresh()
        $this->fuzzphony->refresh('lk_people', [(int) $id]);

        return ['action' => $action, 'id' => (int) $id, 'at' => microtime(true), 't0' => $t0, 'before' => $before, 'fields' => $action === 'delete' ? [] : $fields];
    }

    /**
     * What the page shows for a change: has the worker's cycle handled it, what the cluster is now and the membership steps.
     *
     * @param array<string, mixed> $state what change() returned
     *
     * @return array<string, mixed>
     */
    public function status(array $state): array
    {
        $id = (int) $state['id'];
        $t0 = (string) $state['t0'];
        $ledger = $this->tables->find('person', 'rows');
        $log = $this->tables->find('person', 'state');
        $row = $ledger === null ? false : $this->dbal->fetchAssociative(sprintf("SELECT fp IS NULL AS dirty, seen_at >= :t0::timestamptz AS fresh, extract(epoch FROM seen_at - :t0::timestamptz) AS lag, to_char(seen_at AT TIME ZONE 'UTC', 'HH24:MI:SS.MS') AS seen FROM %s WHERE tenant = '' AND id = :id", $ledger), ['id' => $id, 't0' => $t0]);
        $dirtyAll = $ledger === null ? 0 : (int) $this->dbal->fetchOne(sprintf("SELECT count(*) FROM %s WHERE tenant = '' AND fp IS NULL", $ledger));
        $cycle = $log === null ? false : $this->dbal->fetchAssociative(sprintf("SELECT backlog, parked, to_char(watermark AT TIME ZONE 'UTC', 'HH24:MI:SS') AS watermark, to_char(cycle_at AT TIME ZONE 'UTC', 'HH24:MI:SS') AS cycle, extract(epoch FROM now() - cycle_at) AS cycle_age FROM %s WHERE tenant = ''", $log));
        $deleted = $state['action'] === 'delete';
        // handled = the ledger row carries a fingerprint stamped after the change (a delete: the row left the ledger)
        $done = $deleted ? $row === false : ($row !== false && !$row['dirty'] && $row['fresh']);
        // an update that changed no compared value leaves the ledger row alone (no event): the cycle has handled it once its watermark passed the row's indexing time
        $unchanged = false;
        if (!$done && !$deleted && $row !== false && !$row['dirty'] && $log !== null) {
            $unchanged = (bool) $this->dbal->fetchOne(sprintf("SELECT s.watermark >= (SELECT indexed_at FROM fuzzphony.fuzzphony_lk_people WHERE id = :id) FROM %s s WHERE s.tenant = ''", $log), ['id' => $id]);
            $done = $unchanged;
        }
        $elapsed = microtime(true) - (float) $state['at'];
        $lag = $done && is_array($row) ? max(0.0, (float) $row['lag']) : null;
        $steps = $this->steps($id, $t0);
        $after = $deleted ? null : $this->cluster($id);

        return [
            'id' => $id, 'action' => $state['action'], 'fields' => $state['fields'], 'done' => $done, 'slow' => !$done && $elapsed > self::SLOW, 'elapsed' => $elapsed, 'lag' => $lag,
            'seen' => is_array($row) ? $row['seen'] : null, 'dirty' => $dirtyAll, 'unchanged' => $unchanged,
            'backlog' => is_array($cycle) ? (int) $cycle['backlog'] : null, 'parked' => is_array($cycle) ? $cycle['parked'] : null,
            'watermark' => is_array($cycle) ? $cycle['watermark'] : null, 'cycle' => is_array($cycle) ? $cycle['cycle'] : null, 'cycleAge' => is_array($cycle) && $cycle['cycle_age'] !== null ? (float) $cycle['cycle_age'] : null,
            'before' => $state['before'], 'after' => $after, 'steps' => $steps, 'outcome' => $done ? self::outcome($state['action'], $state['before'], $after, $steps) : null,
        ];
    }

    /**
     * The membership steps since the change (`LinkQuery::whyClustered()`: keys, numbers and ids, never a value), oldest first.
     *
     * @return list<array<string, mixed>>
     */
    private function steps(int $id, string $t0): array
    {
        try {
            $trail = $this->linker->profile('person')->asSystem()->whyClustered($id);
        } catch (FuzzphonyException) {
            return [];
        }
        $out = [];
        foreach ($trail->steps as $step) {
            if (strtotime($step->at) >= strtotime($t0) - 1) {
                $out[] = $step->jsonSerialize();
            }
        }

        return $out;
    }

    /** @return array{id: int, size: int, members: list<int|string>}|null */
    private function cluster(int $id): ?array
    {
        try {
            $info = $this->linker->profile('person')->asSystem()->clusterOf($id);
        } catch (FuzzphonyException) {
            return null;
        }

        return $info === null ? null : ['id' => $info->clusterId, 'size' => $info->size(), 'members' => array_slice($info->members, 0, 50)];
    }

    /**
     * One sentence for what the event did, from the cluster before and after.
     *
     * @param array{id: int, size: int, members: list<int|string>}|null $before
     * @param array{id: int, size: int, members: list<int|string>}|null $after
     * @param list<array<string, mixed>>                                $steps
     */
    public static function outcome(string $action, ?array $before, ?array $after, array $steps): string
    {
        if ($action === 'delete') {
            return $before === null ? 'The row left the register; it was in no cluster.' : sprintf('The row left cluster #%d (%d members before); the rest of it was re-checked.', $before['id'], $before['size']);
        }
        if ($after === null) {
            return $before === null ? 'Stayed a single row: nothing in the register matches it, so it is in no cluster of two or more.' : sprintf('Left cluster #%d (%d members): it is now a single row.', $before['id'], $before['size']);
        }
        if ($before === null) {
            return $after['size'] === 1 ? sprintf('A new cluster, #%d, of one row: nothing in the register is the same person.', $after['id']) : sprintf('Joined cluster #%d (now %d members): the lookup found the same person.', $after['id'], $after['size']);
        }
        if ($before['id'] === $after['id']) {
            return $before['size'] === $after['size'] && array_diff($after['members'], $before['members']) === [] && array_diff($before['members'], $after['members']) === []
                ? sprintf('Stayed in cluster #%d (%d members): the change did not move it.', $after['id'], $after['size'])
                : sprintf('Stayed in cluster #%d, now %d members (was %d): other rows joined or left with it.', $after['id'], $after['size'], $before['size']);
        }
        $kept = array_values(array_intersect($before['members'], $after['members']));
        if (count($after['members']) > count($before['members']) && array_diff($before['members'], $after['members']) === []) {
            return sprintf('Merged: cluster #%d (%d members) is now part of #%d (%d members).', $before['id'], $before['size'], $after['id'], $after['size']);
        }
        if ($after['size'] === 1 || count($kept) < $before['size']) {
            return sprintf('Split: the row left cluster #%d (%d members) and is now in #%d (%d members).', $before['id'], $before['size'], $after['id'], $after['size']);
        }

        return sprintf('Moved from cluster #%d to #%d (%d members).', $before['id'], $after['id'], $after['size']);
    }
}
