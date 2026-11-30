<?php

declare(strict_types=1);

/**
 * Proves the generated ids agree with the PHP checksum rules of src/RecordLinkage/Compare/IdSchemes:
 * every id the generator did NOT corrupt must validate, corrupted ones must (mostly) fail.
 *
 *   php tools/linkage/verify-ids.php [pgsql-dsn]      (default: FUZZPHONY_LINKAGE_DSN or the throwaway DB on port 55439)
 *
 * Exit code 1 when an uncorrupted id fails or a checksummed id typo still validates. Needs no composer autoloader.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Fuzzphony\\';
    if (str_starts_with($class, $prefix)) {
        $parts = explode('\\', substr($class, strlen($prefix)));
        $file = dirname(__DIR__, 2) . '/src/' . implode('/', array_map(static fn(string $p): string => $p, $parts)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use Fuzzphony\RecordLinkage\Compare\IdSchemes;
use Fuzzphony\RecordLinkage\Locale\PackLoader;

$env = getenv('FUZZPHONY_LINKAGE_DSN');
$dsn = $argv[1] ?? (is_string($env) && $env !== '' ? $env : 'pgsql:host=127.0.0.1;port=55439;dbname=fz_test;user=postgres;password=pw');
$pdo = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schemes = new IdSchemes(PackLoader::load(['hu', 'en']));

// [table, column, scheme, locale, typo flag, missing flag, checksummed]
$checks = [
    ['lk_person', 'tax_id', 'hu.tax_id', 'hu', 'id_typo', 'id_missing', true],
    ['lk_company', 'tax_number', 'hu.tax_number', 'hu', 'tax_typo', 'tax_missing', true],
    ['lk_company', 'reg_number', 'hu.company_reg', 'hu', 'reg_typo', 'reg_missing', false],
    ['lk_company', 'tax_number', 'en.us_ein', 'en', 'tax_typo', 'tax_missing', false],
    ['lk_company', 'reg_number', 'en.uk_company', 'en', 'reg_typo', 'reg_missing', false],
];

$bad = 0;
printf("%-12s %-11s %-15s %9s %9s %9s %9s\n", 'table', 'column', 'scheme', 'clean', 'clean ok', 'typo', 'typo fail');
foreach ($checks as [$table, $column, $name, $locale, $typoFlag, $missingFlag, $checksummed]) {
    $scheme = $schemes->get($name);
    $stmt = $pdo->prepare(sprintf('SELECT %1$s AS id, %2$s = ANY(flags) AS typo FROM %3$s WHERE locale = ? AND NOT (%4$s = ANY(flags))', $column, $pdo->quote($typoFlag), $table, $pdo->quote($missingFlag)));
    $stmt->execute([$locale]);
    $clean = $cleanOk = $typo = $typoFail = 0;
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $ok = $scheme->isValid($scheme->normalize(is_string($row['id']) ? $row['id'] : ''));
        if ($row['typo'] === true) {
            ++$typo;
            $typoFail += $ok ? 0 : 1;
        } else {
            ++$clean;
            $cleanOk += $ok ? 1 : 0;
        }
    }
    printf("%-12s %-11s %-15s %9d %8.2f%% %9d %8.2f%%%s\n", $table, $column, $name, $clean, $clean > 0 ? 100 * $cleanOk / $clean : 0, $typo, $typo > 0 ? 100 * $typoFail / $typo : 0, $checksummed ? '' : '  (format only: typos can stay valid)');
    if ($cleanOk !== $clean || ($checksummed && $typoFail !== $typo)) {
        ++$bad;
    }
}

echo $bad === 0 ? "OK\n" : "FAILED\n";
exit($bad === 0 ? 0 : 1);
