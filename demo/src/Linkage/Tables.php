<?php

declare(strict_types=1);

namespace App\Linkage;

use Doctrine\DBAL\Connection as Dbal;

/** Where the dedupe tables of a profile are (found in the catalog, so the demo needs no knowledge of their naming). */
final readonly class Tables
{
    public function __construct(private Dbal $dbal) {}

    /** The dedupe table of a profile (`clusters`, `runs`, ...): found in the catalog, so the demo needs no knowledge of the naming. */
    public function find(string $profile, string $object): ?string
    {
        $found = $this->dbal->fetchOne(
            "SELECT format('%I.%I', schemaname, tablename) FROM pg_tables WHERE tablename LIKE :n ORDER BY schemaname LIMIT 1",
            ['n' => '%lk\\_' . $profile . '\\_\\_' . $object],
        );

        return is_string($found) ? $found : null;
    }
}
