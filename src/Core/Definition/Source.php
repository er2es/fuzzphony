<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Definition;

/**
 * Where documents come from: an existing table, or any SELECT (joins allowed) that returns
 * one row per document. Fuzzphony never alters the source; it maintains a sidecar table.
 */
final readonly class Source
{
    private function __construct(
        public ?string $table,
        public ?string $query,
        public string $idColumn,
        /**
         * @internal The parts of a composite id (`id: [order_id, line_no]`); $idColumn then holds the first part. Null: the id is the
         * one column $idColumn.
         */
        public ?CompositeKey $key = null,
    ) {}

    /** @internal The same source identified by a composite key (set when the definition is built: the part types come from id_type). */
    public function withKey(CompositeKey $key): self
    {
        return new self($this->table, $this->query, $key->names()[0] ?? $this->idColumn, $key);
    }

    /** @return list<string> the column(s) of the id */
    public function idColumns(): array
    {
        return $this->key === null ? [$this->idColumn] : $this->key->names();
    }

    public static function table(string $table, string $idColumn = 'id'): self
    {
        return new self($table, null, $idColumn);
    }

    /** @param string $sql A SELECT returning the id column plus every field / filter column. */
    public static function query(string $sql, string $idColumn = 'id'): self
    {
        return new self(null, trim(rtrim(trim($sql), ';')), $idColumn);
    }

    public function isQuery(): bool
    {
        return $this->query !== null;
    }
}
