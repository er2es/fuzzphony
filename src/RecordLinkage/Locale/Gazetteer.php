<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Locale;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Text\Normalizer;

/**
 * @internal (experimental) Places by what they are: every spelling of a place (alias, historical name, district) maps to one stable id, ids form a
 * hierarchy (district -> city -> county -> region). Immutable; built from rows (`id,name,kind,parent,valid_to`), names are normalised like the `z_` columns.
 * A normalised name that two different ids claim is ambiguous: it is dropped (never guessed) and listed in `warnings`.
 */
final readonly class Gazetteer
{
    public const array KINDS = ['canonical', 'alias', 'historical', 'district'];

    /** Deepest hierarchy walked (a cycle is rejected at build time; this only bounds a hand-built object). */
    private const int DEPTH = 16;

    /**
     * @param array<string, string> $names normalised name => id
     * @param array<string, string> $labels id => normalised display name
     * @param array<string, string> $parents id => parent id (only known parents)
     * @param list<string> $warnings ambiguous names, orphan parents
     */
    public function __construct(
        private array $names = [],
        private array $labels = [],
        private array $parents = [],
        public array $warnings = [],
        public int $rows = 0,
    ) {}

    /**
     * @param list<array<array-key, mixed>> $rows each `id`, `name`, `kind`, optional `parent`, `valid_to`
     * @throws InvalidDefinition a malformed row or a cycle in the hierarchy
     */
    public static function fromRows(array $rows, string $origin): self
    {
        $problems = [];
        $names = [];
        $claims = [];
        $labels = [];
        $declared = [];
        $parents = [];
        foreach ($rows as $i => $row) {
            $where = sprintf('row %d', $i + 1);
            $id = self::text($row['id'] ?? null);
            $raw = self::text($row['name'] ?? null);
            $kind = self::text($row['kind'] ?? null);
            $parent = self::text($row['parent'] ?? null);
            $validTo = self::text($row['valid_to'] ?? null);
            $name = Normalizer::normalize($raw);
            if ($id === '' || $name === '') {
                $problems[] = sprintf('%s: id and name are required', $where);
                continue;
            }
            if (!in_array($kind, self::KINDS, true)) {
                $problems[] = sprintf('%s: kind "%s" is not one of %s', $where, $kind, implode(', ', self::KINDS));
                continue;
            }
            if ($validTo !== '' && preg_match('/^\d{4}$/', $validTo) !== 1) {
                $problems[] = sprintf('%s: valid_to "%s" is not a year', $where, $validTo);
                continue;
            }
            $declared[$id] = true;
            $claims[$name][$id] = true;
            // the display name does not depend on the row order: canonical, then district, then any other; the smallest name breaks a tie
            $rank = ['canonical' => 0, 'district' => 1][$kind] ?? 2;
            if (!isset($labels[$id]) || [$rank, $name] < $labels[$id]) {
                $labels[$id] = [$rank, $name];
            }
            if ($parent !== '') {
                if (isset($parents[$id]) && $parents[$id] !== $parent) {
                    $problems[] = sprintf('%s: id "%s" has two different parents', $where, $id);
                }
                $parents[$id] = $parent;
            }
            $names[$name] = $id;
        }
        if ($problems !== []) {
            throw new InvalidDefinition('gazetteer ' . $origin, array_slice($problems, 0, 20));
        }
        $warnings = [];
        foreach ($claims as $name => $ids) {
            if (count($ids) > 1) {
                unset($names[$name]);
                $warnings[] = sprintf('ambiguous name "%s" (%s): dropped', $name, implode(', ', array_keys($ids)));
            }
        }
        foreach ($parents as $id => $parent) {
            if (!isset($declared[$parent])) {
                $warnings[] = sprintf('orphan parent "%s" of "%s": ignored', $parent, $id);
                unset($parents[$id]);
            }
        }
        foreach (array_keys($parents) as $id) {
            $seen = [$id => true];
            for ($at = $parents[$id]; $at !== null; $at = $parents[$at] ?? null) {
                if (isset($seen[$at])) {
                    throw new InvalidDefinition('gazetteer ' . $origin, [sprintf('the hierarchy has a cycle through "%s"', $at)]);
                }
                $seen[$at] = true;
            }
        }

        return new self($names, array_map(static fn(array $l): string => $l[1], $labels), $parents, $warnings, count($rows));
    }

    /** The id of a normalised name, null when unknown or ambiguous. */
    public function canonical(string $normalized): ?string
    {
        return $this->names[$normalized] ?? null;
    }

    /** The normalised display name of an id. */
    public function label(string $id): string
    {
        return $this->labels[$id] ?? $id;
    }

    /** @return list<string> the containing places, nearest first */
    public function ancestors(string $id): array
    {
        $out = [];
        for ($at = $this->parents[$id] ?? null; $at !== null && count($out) < self::DEPTH; $at = $this->parents[$at] ?? null) {
            $out[] = $at;
        }

        return $out;
    }

    /**
     * Several gazetteers in order. A name that two files give to different ids is ambiguous (dropped and reported, as inside one file), the first file
     * names the display label of an id and its parent; a different parent in a later file, or a cycle that only the combination makes (a->b in one file,
     * b->a in another), is reported and the cyclic links are ignored.
     */
    public static function merge(self $first, self ...$rest): self
    {
        $names = $first->names;
        $labels = $first->labels;
        $parents = $first->parents;
        $warnings = $first->warnings;
        $rows = $first->rows;
        $dropped = [];
        foreach ($rest as $next) {
            foreach ($next->names as $name => $id) {
                if (isset($dropped[$name])) {
                    continue;
                }
                if (isset($names[$name]) && $names[$name] !== $id) {
                    $warnings[] = sprintf('ambiguous name "%s" (%s, %s) across files: dropped', $name, $names[$name], $id);
                    unset($names[$name]);
                    $dropped[$name] = true;
                    continue;
                }
                $names[$name] = $id;
            }
            foreach ($next->parents as $id => $parent) {
                if (isset($parents[$id]) && $parents[$id] !== $parent) {
                    $warnings[] = sprintf('id "%s" has the parent "%s" in one file and "%s" in another: the first is kept', $id, $parents[$id], $parent);
                    continue;
                }
                $parents[$id] = $parent;
            }
            $labels += $next->labels;
            array_push($warnings, ...$next->warnings);
            $rows += $next->rows;
        }
        foreach (array_keys($parents) as $id) {
            $seen = [$id => true];
            for ($at = $parents[$id] ?? null; $at !== null; $at = $parents[$at] ?? null) {
                if (isset($seen[$at])) {
                    $warnings[] = sprintf('the hierarchy has a cycle through "%s" across files: the links of the cycle are ignored', $at);
                    foreach (array_keys($seen) as $member) {
                        unset($parents[$member]);
                    }
                    break;
                }
                $seen[$at] = true;
            }
        }

        return new self($names, $labels, $parents, $warnings, $rows);
    }

    public function names(): int
    {
        return count($this->names);
    }

    /** Identifies the content: stored in the weights' stats, so the doctor sees weights trained with another (or no) gazetteer. */
    public function fingerprint(): string
    {
        $names = $this->names;
        $labels = $this->labels;
        $parents = $this->parents;
        ksort($names);
        ksort($labels);
        ksort($parents);

        return substr(hash('sha256', serialize([$names, $labels, $parents])), 0, 16);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : (is_int($value) ? (string) $value : '');
    }
}
