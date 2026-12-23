<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Definition;

/** A searchable text field of the document. */
final readonly class FieldDefinition
{
    public function __construct(
        public string $name,
        public Weight $weight = Weight::B,
        /** Also index this field for typo-tolerant (trigram) matching. */
        public bool $fuzzy = false,
        /** Allow highlighted snippets for this field. */
        public bool $highlight = true,
        /** Column of the source / document query; defaults to the field name. */
        public ?string $column = null,
        /** The role (a Symfony security attribute) a viewer needs to search and see this field; null = open to everyone. Not part of the definition hash. */
        public ?string $granted = null,
        /** A code or identifier field ("INV-001"): indexed with its separators turned into spaces (and the code without them), so every spelling of the code finds it. */
        public bool $code = false,
        /** The values come from a child table (several per document); null = one value from the source row. */
        public ?ManyValues $many = null,
        /** How the text is split into tokens: none (the engine's rule) or cjk (bigrams for Japanese / Chinese / Korean; experimental). */
        public Analyzer $analyzer = Analyzer::None,
        /** Any part of a word is findable through an index of its own (a LIKE '%part%' that does not read the table); a plain search does not use it. */
        public bool $contains = false,
    ) {}

    public function isCjk(): bool
    {
        return $this->analyzer !== Analyzer::None;
    }

    public function column(): string
    {
        return $this->column ?? $this->name;
    }
}
