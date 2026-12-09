<?php

/**
 * Regenerates the tables of the native-speaker review kits (docs/review-kits) from the shipped data and code.
 *
 *     php tools/linkage/review-kit-export.php            # rewrite the kit files
 *     php tools/linkage/review-kit-export.php --check    # exit 1 when a kit is out of date (CI / pre-release)
 */
declare(strict_types=1);

$root = dirname(__DIR__, 2);
if (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';
} else {
    spl_autoload_register(static function (string $class) use ($root): void {
        if (str_starts_with($class, 'Fuzzphony\\')) {
            $file = $root . '/src/' . str_replace('\\', '/', substr($class, 10)) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
}
require_once __DIR__ . '/ReviewKit.php';

$stale = [];
foreach ((new Fuzzphony\Tools\Linkage\ReviewKit($root))->files() as $file => $content) {
    $path = $root . '/' . $file;
    $current = is_file($path) ? str_replace("\r\n", "\n", (string) file_get_contents($path)) : '';
    if ($current === $content) {
        continue;
    }
    if (in_array('--check', $argv, true)) {
        $stale[] = $file;
    } else {
        file_put_contents($path, $content);
        echo 'wrote ', $file, "\n";
    }
}
if ($stale !== []) {
    fwrite(STDERR, "out of date, run php tools/linkage/review-kit-export.php: " . implode(', ', $stale) . "\n");
    exit(1);
}
