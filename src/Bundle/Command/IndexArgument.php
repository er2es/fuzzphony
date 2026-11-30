<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Fuzzphony;
use Symfony\Component\Console\Input\InputInterface;

/** @internal Resolves an optional "index" argument into definitions, with a helpful error. */
final class IndexArgument
{
    /** What schema, reindex and doctor print (exit code 0, no work) when nothing is configured. */
    public const string NONE = 'No search index is configured: nothing to do.';

    /** @return list<IndexDefinition> */
    public static function resolve(Fuzzphony $fuzzphony, InputInterface $input, string $name = 'index'): array
    {
        $all = $fuzzphony->registry()->all();
        if ($all === []) {
            throw new InvalidConfiguration('No search index is configured. Add #[Searchable] to an entity or define one under "fuzzphony.indexes".');
        }
        $value = $input->hasArgument($name) ? $input->getArgument($name) : $input->getOption($name);
        if (!is_string($value) || $value === '') {
            return array_values($all);
        }

        return [$fuzzphony->registry()->get($value)];
    }

    /** @return list<string> */
    public static function names(Fuzzphony $fuzzphony): array
    {
        return array_keys($fuzzphony->registry()->all());
    }
}
