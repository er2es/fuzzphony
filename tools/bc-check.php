<?php

declare(strict_types=1);

/**
 * Compares the public API (tests/Unit/PublicApiTest::PUBLIC, the bundle configuration, the console commands) with the baseline
 * tests/bc-baseline.json. Removal or narrowing is a violation, an addition is allowed; waivers go in bc-allowed.json.
 *
 *     php tools/bc-check.php           check; exit 1 on an unwaived violation in stable code
 *     php tools/bc-check.php --write   regenerate the baseline (at release time)
 */

use Fuzzphony\Bundle\FuzzphonyBundle;
use Fuzzphony\Tools\BcCheck;
use Symfony\Component\Console\Command\Command;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once __DIR__ . '/BcCheck.php';

/** @var list<class-string> $public */
$public = (new ReflectionClassConstant(Fuzzphony\Tests\Unit\PublicApiTest::class, 'PUBLIC'))->getValue();
$commands = [];
$files = glob($root . '/src/Bundle/Command/*Command.php');
foreach ($files === false ? [] : $files as $file) {
    $class = 'Fuzzphony\\Bundle\\Command\\' . basename($file, '.php');
    if (is_a($class, Command::class, true) && (new ReflectionClass($class))->isInstantiable()) {
        $commands[] = $class;
    }
}
sort($commands);
$live = BcCheck::snapshot($public, $commands, FuzzphonyBundle::class);
$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
$baselineFile = $root . '/tests/bc-baseline.json';

if (in_array('--write', $argv, true)) {
    file_put_contents($baselineFile, json_encode($live, $flags) . "\n");
    echo sprintf("Wrote %s (%d classes, %d config keys, %d commands).\n", $baselineFile, count($live['classes']), count($live['config']), count($live['commands']));
    exit(0);
}

$baseline = json_decode((string) file_get_contents($baselineFile), true, 512, JSON_THROW_ON_ERROR);
$allowedFile = $root . '/bc-allowed.json';
$allowed = is_file($allowedFile) ? json_decode((string) file_get_contents($allowedFile), true, 512, JSON_THROW_ON_ERROR) : [];
$ids = [];
foreach (is_array($allowed) ? $allowed : [] as $entry) {
    if (is_array($entry) && is_string($entry['id'] ?? null) && is_string($entry['reason'] ?? null) && $entry['reason'] !== '') {
        $ids[] = $entry['id'];
    }
}

$result = BcCheck::judge(BcCheck::compare(is_array($baseline) ? $baseline : [], $live), $ids);
foreach ($result['waived'] as $id) {
    echo "waived: $id\n";
}
foreach ($result['unused'] as $id) {
    echo "warning: bc-allowed.json entry not needed: $id\n";
}
foreach ($result['warnings'] as $id) {
    echo "warning (experimental): $id\n";
}
foreach ($result['errors'] as $id) {
    fwrite(STDERR, "BC break: $id\n");
}
if ($result['errors'] !== []) {
    fwrite(STDERR, sprintf("\n%d BC break%s. Fix it, or waive it in bc-allowed.json with a reason and a CHANGELOG entry.\n", count($result['errors']), count($result['errors']) === 1 ? '' : 's'));
    exit(1);
}
echo "No BC break against tests/bc-baseline.json.\n";
