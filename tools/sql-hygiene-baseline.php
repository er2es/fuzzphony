<?php

declare(strict_types=1);

/** Rewrites tests/Fixtures/sql-hygiene-baseline.json from the current source (run after the numbers went down). Usage: php tools/sql-hygiene-baseline.php --write */

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/tests/Unit/SqlHygieneTest.php';

$found = Fuzzphony\Tests\Unit\SqlHygieneTest::scan(dirname(__DIR__));
$json = json_encode($found, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . "\n";
if (in_array('--write', $argv, true)) {
    file_put_contents(dirname(__DIR__) . '/tests/Fixtures/sql-hygiene-baseline.json', $json);
    echo count($found), " files, ", array_sum($found), " lines written\n";
} else {
    echo $json;
}
