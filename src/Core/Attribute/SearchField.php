<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Attribute;

use Fuzzphony\Core\Definition\Analyzer;
use Fuzzphony\Core\Definition\Weight;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class SearchField
{
    public function __construct(
        public Weight|string $weight = Weight::B,
        public bool $fuzzy = false,
        public bool $highlight = true,
        public ?string $column = null,
        /** The role a viewer needs to search and see this field (see FieldDefinition::$granted). */
        public ?string $granted = null,
        /** A code or identifier field (see FieldDefinition::$code). */
        public bool $code = false,
        /** none (default) or cjk: bigram tokens for Japanese / Chinese / Korean text (see Analyzer; needs text language simple). */
        public Analyzer|string $analyzer = Analyzer::None,
        /** Any part of a word is findable through an index (see FieldDefinition::$contains). */
        public bool $contains = false,
    ) {}
}
