<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection as Dbal;

/** The seeded rows of a profile: how many there are, and a set of them by id (with the generator's truth column, a demo-only read). */
final readonly class DemoRecords
{
    public function __construct(private Dbal $dbal) {}

    public function rows(string $profile): int
    {
        return (int) $this->dbal->fetchOne('SELECT count(*) FROM ' . Linkage::PROFILES[$profile]['table']);
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array<string, mixed>>
     */
    public function records(string $profile, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $columns = implode(', ', array_map(static fn(string $f): string => $f === 'birth_date' ? 'birth_date::text AS birth_date' : $f, Linkage::fields($profile)));
        $rows = [];
        foreach ($this->dbal->fetchAllAssociative(sprintf('SELECT id, locale, entity_id, %s FROM %s WHERE id IN (%s)', $columns, Linkage::PROFILES[$profile]['table'], implode(', ', array_map('intval', $ids)))) as $row) {
            $rows[(int) $row['id']] = $row;
        }

        return $rows;
    }
}
