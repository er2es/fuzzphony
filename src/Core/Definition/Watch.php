<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Definition;

/**
 * "When a row of $table changes, which documents must be reindexed?"
 *
 * $affectedIds is a SELECT returning document ids; ":id" is replaced with the changed row's key.
 * Example (brand renamed -> its products): table "brand", affectedIds "SELECT id FROM product WHERE brand_id = :id".
 */
final readonly class Watch
{
    /**
     * The placeholders of a composite watch key (`:order_id`), in group 1: never the second colon of a cast (`x::bigint`), never
     * inside a string literal (`'a:b'`, `''` escapes) or a quoted identifier (`"x:y"`): those match without group 1 and stay as they
     * are. Matched case-sensitively, on purpose: `:Tenant` is not the key column `tenant` (the validator names it). An E'...' string
     * with a backslash-escaped quote, a dollar-quoted string or a comment is not recognised: write such text without a colon.
     */
    public const string PLACEHOLDER = '/\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"|(?<![:\w]):([A-Za-z_]\w*)/';

    /**
     * @param list<string>|null $columns Restrict UPDATE-triggered refreshes to changes in these
     *     columns of $table; null (the default) refreshes on every UPDATE, same as before this
     *     option existed. Has no effect on the implicit, automatically-registered self-watch
     *     (the one Fuzzphony adds for a table source with no explicit .watch() call at all) —
     *     its relevant columns are always derived automatically from the index's own
     *     fields/filters/boost/recency. An explicit .watch($table, columns: [...]) call, even
     *     one naming the index's own source table, is a joined watch as far as this property is
     *     concerned: its explicit columns always take precedence over auto-derivation.
     */
    public function __construct(
        public string $table,
        public string $affectedIds = 'SELECT :id',
        public string $keyColumn = 'id',
        public ?array $columns = null,
        /** The source of a multi-source index this watch belongs to; null for a single-source index. */
        public ?string $source = null,
        /**
         * A composite key of the changed row (`key: [order_id, line_no]`): its columns, each bound in $affectedIds as `:<column>`;
         * $keyColumn then holds the first of them. Empty (the default): the key is the one column $keyColumn, bound as `:id`.
         *
         * @var list<string>
         */
        public array $keyColumns = [],
    ) {}

    /**
     * @internal
     *
     * @return list<string> the column(s) of the changed row's key
     */
    public function keyColumnList(): array
    {
        return $this->keyColumns === [] ? [$this->keyColumn] : $this->keyColumns;
    }

    /**
     * @internal The automatic watch of a table source on its own table: `SELECT :id` keyed by the id column, or for a composite id
     * `SELECT :order_id, :line_no` keyed by every part.
     */
    public static function ofSource(string $table, Source $source): self
    {
        if ($source->key === null) {
            return new self($table, 'SELECT :id', $source->idColumn);
        }
        $names = $source->key->names();

        return new self($table, 'SELECT ' . implode(', ', array_map(static fn(string $n): string => ':' . $n, $names)), $names[0], keyColumns: $names);
    }

    /** @internal A copy of this watch belonging to a source of a multi-source index. */
    public function forSource(?string $source): self
    {
        return new self($this->table, $this->affectedIds, $this->keyColumn, $this->columns, $source, $this->keyColumns);
    }
}
