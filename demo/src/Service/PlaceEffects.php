<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;

/**
 * The effect of the gazetteer on real duplicates of the demo register: the people the ground truth says are one person, whose records spell the
 * birth place differently (Pozsony / Bratislava), and the level the place comparison gives the two spellings without and with the gazetteer.
 * The `entity_id` truth column is the demo-only read the Ground truth badge makes too; no index holds it.
 */
final readonly class PlaceEffects
{
    public function __construct(private Connection $connection, private PlaceStore $places) {}

    /** @return list<array{entity: int, a: string, b: string, idA: int, idB: int, without: string, with: string}> where the gazetteer changes the level */
    public function register(int $limit = 8): array
    {
        try {
            /** @var list<array{entity_id: int|string, birth_place: string, id: int|string}> $rows */
            $rows = $this->connection->fetchAllAssociative(
                'SELECT entity_id, birth_place, min(id) AS id FROM lk_person WHERE birth_place IS NOT NULL AND entity_id IN '
                . '(SELECT entity_id FROM lk_person WHERE birth_place IS NOT NULL GROUP BY entity_id HAVING count(DISTINCT birth_place) > 1 LIMIT 4000) '
                . 'GROUP BY entity_id, birth_place ORDER BY entity_id, birth_place',
            );
        } catch (DbalException) {
            return [];
        }
        $byEntity = [];
        foreach ($rows as $row) {
            $byEntity[(int) $row['entity_id']][] = ['place' => $row['birth_place'], 'id' => (int) $row['id']];
        }
        $out = [];
        $seen = [];
        foreach ($byEntity as $entity => $spellings) {
            $a = $spellings[0];
            foreach (array_slice($spellings, 1) as $b) {
                $pair = mb_strtolower($a['place'] . '|' . $b['place']);
                if (isset($seen[$pair])) {
                    continue;
                }
                $compared = $this->places->compare($a['place'], $b['place']);
                if ($compared['with'] !== $compared['without']) {
                    $seen[$pair] = true;
                    $out[] = ['entity' => $entity, 'a' => $a['place'], 'b' => $b['place'], 'idA' => $a['id'], 'idB' => $b['id'], 'without' => $compared['without'], 'with' => $compared['with']];
                    break;
                }
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }
}
