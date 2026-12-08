<?php

declare(strict_types=1);

// The child of GdprTest::testABridgeForgottenDuringARunLeavesItsNeighboursUnlinked(): holds the mutation lock until the run's swap
// waits for it (the run's output is built), forgets the bridge key (argument), then lets the swap go on.
require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use Fuzzphony\Tests\Integration\RecordLinkage\GdprTest;

$c = PostgresTestCase::connect();
GdprTest::useConnection($c);
$lock = DedupeRun::mutationLock(new Names(), 'gdp', 'string:a');
$c->fetchValue('SELECT pg_advisory_lock(hashtextextended(:k, 0))', ['k' => $lock]);
fwrite(STDOUT, "locked\n");
for ($i = 0; $i < 1500; ++$i) {
    if (Coerce::int($c->fetchValue("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND NOT granted")) > 0) {
        break;
    }
    usleep(20_000);
}
GdprTest::linker($c)->profile('gdp')->asSystem()->forTenant('a')->forget((int) ($argv[1] ?? 0));
$c->fetchValue('SELECT pg_advisory_unlock(hashtextextended(:k, 0))', ['k' => $lock]);
fwrite(STDOUT, "forgot\n");
