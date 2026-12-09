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
    /** Distinct spelling pairs asked of the library at most (one call). */
    private const int PAIRS = 400;

    public function __construct(private Connection $connection, private PlaceStore $places) {}

    /** @return list<array{entity: int, a: string, b: string, idA: int, idB: int, without: string, with: string}> the pairs where the gazetteer changes the level */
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
        $candidates = [];
        foreach ($byEntity as $entity => $spellings) {
            $a = $spellings[0];
            foreach (array_slice($spellings, 1) as $b) {
                $key = mb_strtolower($a['place'] . '|' . $b['place']);
                if (!isset($candidates[$key])) {
                    $candidates[$key] = ['entity' => $entity, 'a' => $a, 'b' => $b];
                }
            }
            if (count($candidates) >= self::PAIRS) {
                break;
            }
        }
        $candidates = array_values($candidates);
        $compared = $this->places->compare(array_map(static fn(array $c): array => [$c['a']['place'], $c['b']['place']], $candidates));
        $out = [];
        foreach ($candidates as $i => $c) {
            $r = $compared[$i] ?? null;
            if ($r !== null && $r['with']['level'] !== $r['without']['level']) {
                $out[] = ['entity' => $c['entity'], 'a' => $c['a']['place'], 'b' => $c['b']['place'], 'idA' => $c['a']['id'], 'idB' => $c['b']['id'], 'without' => $r['without']['level'], 'with' => $r['with']['level']];
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }
}
