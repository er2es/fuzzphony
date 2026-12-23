<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\EasyAdmin;

use Doctrine\ORM\Query\Expr\Andx;
use Doctrine\ORM\Query\Expr\Orx;

/**
 * @internal The condition EasyAdmin wrote for the typed words: one OR per word, a part per property. The parts the index can answer are
 * taken out and become a Lookup; whatever it does not know (a property that is not indexed, a condition of the application) stays word
 * for word, so the rows are never fewer than EasyAdmin's own.
 */
final readonly class SearchConditions
{
    /** `LOWER(CONCAT(entity.name, '')) LIKE :query_for_text_1`, with ` ESCAPE '!'` since EasyAdmin 5 */
    private const string CONTAINS = "/^LOWER\\((?:CONCAT\\()?([\\w.]+)(?:, ''\\))?\\) LIKE :(\\w+)( ESCAPE '!')?$/";
    private const string EQUALS = '/^([\w.]+) = :(\w+)$/';

    /**
     * @param array<string, string> $fields the index field of a property as the DQL names it: `entity.name`, `family.name`
     * @param array<string, mixed>  $values the values of the query's parameters
     */
    public function __construct(private array $fields, private string $id, private array $values) {}

    /**
     * EasyAdmin's condition apart from those an earlier listener of the application added to it: only EasyAdmin's may be widened by hits.
     *
     * @return array{Andx|Orx, list<mixed>}
     */
    public static function split(Andx|Orx $where): array
    {
        if ($where instanceof Orx) {
            return [$where, []];
        }
        $search = $foreign = [];
        foreach ($where->getParts() as $part) {
            if (preg_match('/:query_for_|^0 = 1$/', (string) $part) === 1) {
                $search[] = $part;
            } else {
                $foreign[] = $part;
            }
        }

        return [new Andx($search), $foreign];
    }

    /**
     * The index fields of the properties the condition searches as text: EasyAdmin leaves out what the user may not see.
     *
     * @return list<string>
     */
    public function fields(Andx|Orx $where): array
    {
        $fields = [];
        foreach ($where->getParts() as $part) {
            if ($part instanceof Andx || $part instanceof Orx) {
                $fields = [...$fields, ...$this->fields($part)];
            } elseif (is_string($part) && preg_match(self::CONTAINS, $part, $m) === 1 && isset($this->fields[$m[1]])) {
                $fields[] = $this->fields[$m[1]];
            }
        }

        return array_values(array_unique($fields));
    }

    /**
     * The parameters that hold an id typed as it is.
     *
     * @return list<string>
     */
    public function typedIds(Andx|Orx $where): array
    {
        $ids = [];
        foreach ($where->getParts() as $part) {
            if ($part instanceof Andx || $part instanceof Orx) {
                $ids = [...$ids, ...$this->typedIds($part)];
            } elseif (is_string($part) && preg_match(self::EQUALS, $part, $m) === 1 && $m[1] === $this->id) {
                $ids[] = $m[2];
            }
        }

        return $ids;
    }

    /**
     * The condition with its lookups: a Lookup when the index answers all of it.
     *
     * @param \Closure(Lookup): string $dql writes a lookup that is only a part of the condition
     */
    public function rewrite(Andx|Orx $where, \Closure $dql): Andx|Orx|Lookup
    {
        $or = $where instanceof Orx;
        $lookup = null;
        $parts = [];
        foreach ($where->getParts() as $part) {
            $part = $part instanceof Andx || $part instanceof Orx ? $this->rewrite($part, $dql) : ($or && is_string($part) ? $this->part($part) : $part);
            if (!$part instanceof Lookup) {
                $parts[] = $part;
                continue;
            }
            $both = $lookup === null ? $part : ($or ? $lookup->or($part) : $lookup->and($part));
            if ($both === null) {
                $parts[] = $dql($part);
                continue;
            }
            $lookup = $both;
        }
        if ($lookup === null) {
            return $where instanceof Orx ? new Orx($parts) : new Andx($parts);
        }
        if ($parts === []) {
            return $lookup;
        }

        return $or ? new Orx([...$parts, $dql($lookup)]) : new Andx([$dql($lookup), ...$parts]);
    }

    /** One part of an OR: a lookup when the index has the property and the word is long enough for it. */
    private function part(string $part): string|Lookup
    {
        if (preg_match(self::EQUALS, $part, $m) === 1 && $m[1] === $this->id) {
            return new Lookup([], [$m[2]]);
        }
        if (preg_match(self::CONTAINS, $part, $m) !== 1 || !isset($this->fields[$m[1]])) {
            return $part;
        }
        $value = $this->values[$m[2]] ?? null;

        // EasyAdmin 4 takes a typed % or _ for a wildcard: only its own condition knows how
        $wildcard = !isset($m[3]) && is_string($value) && strpbrk(substr($value, 1, -1), '%_\\') !== false;

        // three letters or digits in a row: what a trigram index can look up
        return !$wildcard && is_string($value) && preg_match('/[\p{L}\p{N}]{3}/u', $value) === 1 ? new Lookup([[['parameter' => $m[2], 'fields' => [$this->fields[$m[1]]]]]]) : $part;
    }
}
