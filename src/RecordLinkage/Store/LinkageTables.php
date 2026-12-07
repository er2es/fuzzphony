<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Store;

use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\Types;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;

/** @internal The dedupe objects of one profile and the key column of its index: table names and the typing of a key in a statement. */
final readonly class LinkageTables
{
    public function __construct(
        private Names $names,
        private ProfileDefinition $profile,
        private IndexDefinition $index,
    ) {}

    /** A dedupe object of the profile, qualified. */
    public function t(string $object): string
    {
        return $this->names->linkageDedupe($this->profile->name, $object);
    }

    /** A bound key parameter cast to the key column's type (a composite key compared bytewise, as its column). */
    public function keyExpr(string $param): string
    {
        return $this->index->hasCompositeKey() ? sprintf('CAST(:%s AS text) COLLATE "C"', $param) : sprintf('CAST(:%s AS %s)', $param, Types::id($this->index->idType));
    }

    /** An SQL expression of text (a bound or selected key) cast like the key column, to compare or order it as the column is. */
    public function cast(string $expr): string
    {
        return $this->index->hasCompositeKey() ? sprintf('CAST(%s AS text) COLLATE "C"', $expr) : sprintf('CAST(%s AS %s)', $expr, Types::id($this->index->idType));
    }

    public function keyType(): string
    {
        return $this->index->hasCompositeKey() ? 'text' : Types::id($this->index->idType);
    }

    /** The key as the caller gets it: an int key as int, any other as its canonical string. */
    public function typed(string $key): int|string
    {
        return $this->index->compositeKey() === null && $this->index->idType === IdType::Int ? (int) $key : $key;
    }

    /** A qualified name as a SQL string literal. */
    public static function quote(string $qualified): string
    {
        return "'" . str_replace("'", "''", $qualified) . "'";
    }
}
