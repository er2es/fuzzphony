<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres;

/** @internal What an index can answer right now (IndexFreshness). */
enum Freshness: string
{
    /** Every row of the source is in it as it is. */
    case Current = 'ready';
    /** Rows changed that it has not read yet. */
    case Behind = 'changes are still waiting to be indexed';
    /** It was never filled from this definition. */
    case NotFilled = 'the index is not filled yet';
    /** This database drops the letters of some scripts (C locale). */
    case Locale = 'the locale of the database knows ASCII letters only: see bin/console fuzzphony:doctor';
    /** MySQL, SQLite, or an old PostgreSQL. */
    case Unsupported = 'the database is not PostgreSQL 15 or later';
    /** The doctor names the missing rights and how to give them. */
    case Denied = 'this database user may not read the index: see bin/console fuzzphony:doctor';
    /** Its tables are missing or of another definition. */
    case NotApplied = 'the index is missing or outdated';
}
