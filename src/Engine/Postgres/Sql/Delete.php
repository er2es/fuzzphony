<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Sql;

/**
 * @internal A DELETE of one already-quoted table with a condition built from bound parameters (never from a value): the one
 * place that glues the statement, so the callers do not spell the verb next to a variable.
 */
final class Delete
{
    /** @param string $table a quoted table name from Names; $condition SQL with :named parameters only */
    public static function where(string $table, string $condition, string $alias = ''): string
    {
        return sprintf('DELETE FROM %s %sWHERE %s', $table, $alias === '' ? '' : 'AS ' . $alias . ' ', $condition);
    }
}
