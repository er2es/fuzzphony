<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Inspection;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Support\Coerce;

/**
 * @internal The doctor's "Database locale" check: the normaliser (lower(unaccent(...)) and [[:alnum:]]) follows the database's
 * LC_CTYPE, so in a C/POSIX database only ASCII letters count and Cyrillic, Greek or CJK text turns into blanks in the trigram and
 * exact columns. A warning, because the data may well be ASCII-only (the check cannot see it).
 */
final readonly class DatabaseLocaleCheck
{
    public const string NAME = 'Database locale';

    public function __construct(private Connection $probe) {}

    public function check(): Check
    {
        $row = Coerce::str($this->probe->fetchValue(
            "SELECT d.datlocprovider::text || '|' || d.datctype || '|' || coalesce(to_jsonb(d)->>'datlocale', '') FROM pg_database AS d WHERE d.datname = current_database()",
        ));
        [$provider, $ctype, $locale] = [...explode('|', $row, 3), '', '', ''];
        $ascii = match ($provider) {
            'c' => in_array($ctype, ['C', 'POSIX'], true),
            'b' => $locale === 'C',
            default => false, // an ICU database case-maps and classifies letters by Unicode
        };
        if (!$ascii) {
            return Check::ok(self::NAME, sprintf('LC_CTYPE %s: letters outside ASCII are case-folded and kept', $ctype));
        }

        return Check::warning(
            self::NAME,
            sprintf('the database LC_CTYPE is %s: only ASCII letters count, other scripts (Cyrillic, Greek, CJK, accented capitals) turn into blanks in the normalised columns', $provider === 'b' ? 'the builtin C locale' : $ctype),
            'create the database with a UTF-8 locale (en_US.UTF-8, C.UTF-8 or, on PostgreSQL 17+, the builtin C.UTF-8 provider) and reindex; ignore this if all your text is ASCII; see docs/production.md',
        );
    }
}
