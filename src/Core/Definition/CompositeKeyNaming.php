<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Definition;

/**
 * Optional companion of NamingStrategy for a mapping whose entities may be identified by several columns (Doctrine): the id columns
 * of a class with their types, in key order. A strategy that does not implement it only offers single-column ids. A separate
 * interface, because adding a method to NamingStrategy would break every implementer.
 *
 * @internal
 */
interface CompositeKeyNaming
{
    /**
     * @param class-string $class
     *
     * @return array<string, IdType> id column => type, in key order (one entry for a single-column id)
     *
     * @throws \Fuzzphony\Core\Exception\InvalidDefinition when the identifier cannot be a key (an association with several join columns)
     */
    public function idColumns(string $class): array;
}
