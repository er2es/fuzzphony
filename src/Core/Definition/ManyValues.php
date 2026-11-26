<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Definition;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Support\Closest;
use Fuzzphony\Core\Support\Identifier;

/**
 * Where the several values of a field or filter come from: one row per value in a child table (a customer with several addresses).
 *
 *   new ManyValues(from: 'address', key: 'customer_id', column: 'city', limit: 50)
 *
 * An index with a composite id links the child rows by one column per id part, paired by position (`key: ['tenant_id', 'order_no']`),
 * and the tie-breaker `id` may be several columns too (`id: ['tenant_id', 'order_no', 'line_no']`).
 *
 * The first `limit` values of a document are indexed, ordered by the value, then by the child's primary key (`id`); the doctor names the
 * documents that have more.
 */
final readonly class ManyValues
{
    public const int DEFAULT_LIMIT = 50;
    public const int MAX_LIMIT = 10000;

    public const array KEYS = ['from', 'key', 'column', 'limit', 'id', 'rank', 'same_row_as'];

    public function __construct(
        /** The child table (optionally schema-qualified). */
        public string $from,
        /**
         * The child column that holds the owning document's id; for a composite id one column per id part, in the order of the id.
         *
         * @var string|list<string>
         */
        public string|array $key,
        /** The child column that holds the value. */
        public string $column,
        /** At most this many values per document are indexed. */
        public int $limit = self::DEFAULT_LIMIT,
        /**
         * The child's primary key column (or columns): the tie-breaker of the value order.
         *
         * @var string|list<string>
         */
        public string|array $id = 'id',
        /** Whole: the values are ranked as one text (the default); Best: the field ranks through its best single value (fields only). */
        public ManyRank $rank = ManyRank::Whole,
        /**
         * Filters only: the many field whose value rows this filter's values share (same child table, key and id). Under
         * `manyMatch('single')` a positive condition on the filter then holds for the SAME child row whose value holds the field's words.
         */
        public ?string $sameRowAs = null,
    ) {}

    /**
     * @param array<array-key, mixed> $config
     *
     * @throws InvalidDefinition
     */
    public static function fromArray(string $index, string $what, array $config): self
    {
        $problems = [];
        $unknown = array_values(array_diff(array_map('strval', array_keys($config)), self::KEYS));
        foreach ($unknown as $key) {
            $closest = Closest::of($key, self::KEYS);
            $problems[] = sprintf('%s: "many" has an unknown option "%s". Allowed: %s.%s', $what, $key, implode(', ', self::KEYS), $closest === null ? '' : sprintf(' Did you mean "%s"?', $closest));
        }
        foreach (['from', 'key', 'column'] as $required) {
            if ($required === 'key' ? self::columns($config['key'] ?? null) === null : (!is_string($config[$required] ?? null) || $config[$required] === '')) {
                $problems[] = sprintf('%s: "many" needs "%s" (a non-empty string), e.g. many: { from: address, key: customer_id, column: city }.', $what, $required);
            }
        }
        if (array_key_exists('id', $config) && self::columns($config['id']) === null) {
            $problems[] = sprintf('%s: many "id" must be the child table\'s primary key column (a non-empty string, or a list of columns).', $what);
        }
        if (array_key_exists('limit', $config) && !is_int($config['limit'])) {
            $problems[] = sprintf('%s: many "limit" must be an integer between 1 and %d.', $what, self::MAX_LIMIT);
        }
        if (array_key_exists('same_row_as', $config) && (!is_string($config['same_row_as']) || $config['same_row_as'] === '')) {
            $problems[] = self::sameRowAsProblem($what);
        }
        $rank = ManyRank::Whole;
        if (array_key_exists('rank', $config)) {
            $parsed = $config['rank'] instanceof ManyRank ? $config['rank'] : (is_string($config['rank']) ? ManyRank::tryFrom($config['rank']) : null);
            if ($parsed === null) {
                $problems[] = self::rankProblem($what, $config['rank']);
            } else {
                $rank = $parsed;
            }
        }
        if ($problems !== []) {
            throw new InvalidDefinition($index, $problems);
        }

        return new self(
            is_string($config['from'] ?? null) ? $config['from'] : '',
            self::columns($config['key'] ?? null) ?? '',
            is_string($config['column'] ?? null) ? $config['column'] : '',
            is_int($config['limit'] ?? null) ? $config['limit'] : self::DEFAULT_LIMIT,
            self::columns($config['id'] ?? null) ?? 'id',
            $rank,
            is_string($config['same_row_as'] ?? null) ? $config['same_row_as'] : null,
        );
    }

    /** @return string|list<string>|null a column name or a non-empty list of them; null for anything else */
    private static function columns(mixed $value): string|array|null
    {
        if (is_string($value)) {
            return $value === '' ? null : $value;
        }
        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            return null;
        }
        $columns = [];
        foreach ($value as $column) {
            if (!is_string($column) || $column === '') {
                return null;
            }
            $columns[] = $column;
        }

        return $columns;
    }

    /** @return list<string> the key columns (one, or one per part of a composite id) */
    public function keyColumns(): array
    {
        return is_array($this->key) ? $this->key : [$this->key];
    }

    /** @return list<string> the tie-breaker columns */
    public function idColumns(): array
    {
        return is_array($this->id) ? $this->id : [$this->id];
    }

    /**
     * The key or id columns as text for a message (`a, b`).
     *
     * @param string|list<string> $columns
     */
    public static function label(string|array $columns): string
    {
        return is_array($columns) ? implode(', ', $columns) : $columns;
    }

    /** The message for a "same_row_as" that is not a non-empty string (also the definition loader's). */
    public static function sameRowAsProblem(string $what): string
    {
        return sprintf('%s: many "same_row_as" must name a many field of the index (a non-empty string), e.g. same_row_as: address.', $what);
    }

    /** The message for a "rank" that is neither "whole" nor "best" (also the definition loader's). */
    public static function rankProblem(string $what, mixed $got): string
    {
        $closest = is_string($got) ? Closest::of($got, array_column(ManyRank::cases(), 'value')) : null;

        return sprintf(
            '%s: many "rank" must be "whole" (the default: the values ranked as one text) or "best" (the best single value), got %s.%s',
            $what,
            is_scalar($got) ? var_export($got, true) : get_debug_type($got),
            $closest === null ? '' : sprintf(' Did you mean "%s"?', $closest),
        );
    }

    /** @return list<string> */
    public function violations(string $what): array
    {
        $v = [];
        if (!Identifier::isTable($this->from)) {
            $v[] = sprintf('%s: many "from" table "%s" is not a valid identifier (use "table" or "schema.table").', $what, $this->from);
        }
        foreach ([['key', $this->keyColumns()], ['column', [$this->column]], ['id', $this->idColumns()]] as [$option, $columns]) {
            foreach ($columns as $column) {
                if (!Identifier::isColumn($column)) {
                    $v[] = sprintf('%s: many "%s" column "%s" is not a valid column name.', $what, $option, $column);
                }
            }
            if (count(array_unique($columns)) !== count($columns)) {
                $v[] = sprintf('%s: many "%s" lists a column twice (%s).', $what, $option, implode(', ', $columns));
            }
        }
        if ($this->limit < 1 || $this->limit > self::MAX_LIMIT) {
            $v[] = sprintf('%s: many "limit" must be between 1 and %d, got %d.', $what, self::MAX_LIMIT, $this->limit);
        }

        return $v;
    }

    /**
     * The definition fingerprint: the rank is part of it only when it is Best, so every 0.11 definition keeps its hash.
     *
     * @return list<int|string>
     */
    public function fingerprint(): array
    {
        return $this->rank === ManyRank::Best ? [...$this->documentsFingerprint(), 'best'] : $this->documentsFingerprint();
    }

    /**
     * What the stored documents depend on: the rank only changes how a search reads the values table, so it is not in here (turning it on
     * needs `schema --apply`, never a reindex). A filter's `same_row_as` is in it (only when set, so every earlier hash stays): the values
     * rows store the filter value of their child row, which a reindex writes.
     *
     * @return list<int|string>
     */
    public function documentsFingerprint(): array
    {
        // a list (composite id) is prefixed and joined, a single column stays as it was (every earlier hash is kept)
        $parts = [$this->from, is_array($this->key) ? 'key:' . self::label($this->key) : $this->key, $this->column, $this->limit, is_array($this->id) ? 'id:' . self::label($this->id) : $this->id];
        if ($this->sameRowAs !== null) {
            $parts[] = 'same_row_as:' . $this->sameRowAs;
        }

        return $parts;
    }

    /** @return array{from: string, key: string|list<string>, column: string, limit?: int, id?: string|list<string>, rank?: string, same_row_as?: string} */
    public function toArray(): array
    {
        $array = ['from' => $this->from, 'key' => $this->key, 'column' => $this->column];
        if ($this->limit !== self::DEFAULT_LIMIT) {
            $array['limit'] = $this->limit;
        }
        if ($this->id !== 'id') {
            $array['id'] = $this->id;
        }
        if ($this->rank === ManyRank::Best) {
            $array['rank'] = $this->rank->value;
        }
        if ($this->sameRowAs !== null) {
            $array['same_row_as'] = $this->sameRowAs;
        }

        return $array;
    }
}
