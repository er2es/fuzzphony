<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres;

/** @internal What an index can answer right now (IndexFreshness). */
enum Freshness: string
{
    /** Every row of the source is in it as it is. */
    case Current = 'ready';
    /** It can be searched, but rows changed that it has not read yet. */
    case Behind = 'changes are waiting: run bin/console fuzzphony:worker';
    /** It can be searched, but was never filled from this definition. */
    case NotFilled = 'not filled yet: run bin/console fuzzphony:reindex';
    /** It can be searched, but this database drops the letters of some scripts (C locale). */
    case Locale = 'the locale of the database knows ASCII letters only: see bin/console fuzzphony:doctor';
    /** Its tables are missing or of another definition. */
    case NotApplied = 'the schema is missing or outdated: run bin/console fuzzphony:schema --apply';

    public function searchable(): bool
    {
        return $this !== self::NotApplied;
    }
}
