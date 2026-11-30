<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Attribute;

use Fuzzphony\Core\Definition\SyncMode;
use Fuzzphony\Core\Definition\TriggerLevel;

/**
 * Marks a class as a search index (repeatable: several indexes over one class, each after the first with its own `name`). Everything has a sensible default:
 *
 *   #[Searchable]
 *   final class Product { #[SearchField('A', fuzzy: true)] public string $name; }
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class Searchable
{
    public function __construct(
        /** Index name; defaults to the snake_cased plural of the class name ("Product" -> "products"). */
        public ?string $name = null,
        public string $language = 'english',
        public bool $unaccent = true,
        public SyncMode $sync = SyncMode::Queue,
        /** Source table; defaults to the ORM table name or the snake_cased class name. */
        public ?string $table = null,
        /** Column holding a popularity/priority number used by the "boost" ranking weight. */
        public ?string $boost = null,
        /** Timestamp column used by the "recency" ranking weight. */
        public ?string $recency = null,
        public TriggerLevel $triggerLevel = TriggerLevel::Statement,
        /** Name of the #[SearchFilter] property (its resulting filter name, snake_cased) that scopes every search to one tenant. */
        public ?string $tenant = null,
        /**
         * Query-side synonyms: groups (['tv', 'television']) and one-way rules ('laptop => notebook | portable').
         *
         * @var array<array-key, mixed>
         */
        public array $synonyms = [],
        /** A synonym file in the Solr format, added to `synonyms`. */
        public ?string $synonymsFile = null,
        /** Whether searches on this index go to the search log; false keeps the index out of it. */
        public bool $log = true,
        /**
         * The id column(s) with their types, when they are not the mapping's (or the convention's) single id: a composite id
         * `['order_id' => 'int', 'line_no' => 'int']` (in key order; types int, uuid, string), or one column `['code' => 'string']`.
         *
         * @var array<string, string>|null
         */
        public ?array $id = null,
    ) {}
}
