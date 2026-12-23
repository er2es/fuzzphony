<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\EasyAdmin;

use Fuzzphony\Core\Definition\IndexDefinition;

/** @internal What the bridge made of an entity with a CRUD controller: its index, or the reason it has none. */
final readonly class AdminIndex
{
    /**
     * @param class-string               $entity
     * @param list<string>               $controllers the CRUD controllers of the entity
     * @param array<string, string>      $fields      property path (`family.name`) => field of the index
     * @param string                     $skipped     why EasyAdmin's own search answers for this entity; '' = it has an index
     */
    public function __construct(
        public string $entity,
        public array $controllers,
        public ?IndexDefinition $index = null,
        public array $fields = [],
        public string $skipped = '',
    ) {}
}
