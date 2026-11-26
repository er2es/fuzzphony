<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Support\Closest;
use Fuzzphony\RecordLinkage\Locale\LocalePack;

/**
 * @internal The identifier schemes a locale pack offers (plus `generic`, always). A scheme is a few pure functions registered by
 * name here; adding one is code. Hungarian: tax id (adóazonosító jel, 10 digits, check digit), tax number (adószám 8-1-2, check
 * digit), company registration (cégjegyzékszám cc-ff-nnnnnn, format and the pack's form codes). English: UK company number
 * and National Insurance number (format), US EIN (format and prefix list).
 */
final class IdSchemes
{
    private const array EIN_PREFIXES = [1, 2, 3, 4, 5, 6, 10, 11, 12, 13, 14, 15, 16, 20, 21, 22, 23, 24, 25, 26, 27, 30, 31, 32, 33, 34, 35, 36, 37, 38,
        39, 40, 41, 42, 43, 44, 45, 46, 47, 48, 50, 51, 52, 53, 54, 55, 56, 57, 58, 59, 60, 61, 62, 63, 64, 65, 66, 67, 68, 71, 72, 73, 74, 75, 76, 77,
        80, 81, 82, 83, 84, 85, 86, 87, 88, 90, 91, 92, 93, 94, 95, 98, 99];

    /** @var array<string, IdScheme> */
    private array $schemes;

    public function __construct(private readonly LocalePack $pack)
    {
        $alnum = static fn(string $raw): string => strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $raw));
        $digits = static fn(string $raw): string => (string) preg_replace('/\D/', '', $raw);
        $none = static fn(string $id): ?string => null;
        $this->schemes = [
            'generic' => new IdScheme('generic', $alnum, static fn(string $id): bool => strlen($id) >= 3, $none),
            'hu.tax_id' => new IdScheme('hu.tax_id', $digits, self::huTaxId(...), $none),
            'hu.tax_number' => new IdScheme('hu.tax_number', $digits, self::huTaxNumber(...), static fn(string $id): ?string => strlen($id) >= 8 ? substr($id, 0, 8) : null),
            'hu.company_reg' => new IdScheme('hu.company_reg', $digits, $this->huCompanyReg(...), $none),
            'en.uk_company' => new IdScheme('en.uk_company', $alnum, static fn(string $id): bool => preg_match('/^(?:\d{8}|[A-Z]{2}\d{6})$/', $id) === 1, $none),
            'en.uk_nino' => new IdScheme('en.uk_nino', $alnum, self::ukNino(...), static fn(string $id): ?string => strlen($id) === 9 ? substr($id, 0, 8) : null),
            'en.us_ein' => new IdScheme('en.us_ein', $digits, static fn(string $id): bool => preg_match('/^\d{9}$/', $id) === 1 && in_array((int) substr($id, 0, 2), self::EIN_PREFIXES, true), $none),
        ];
    }

    /** @return list<string> the scheme names this pack offers (`generic` is always available) */
    public function available(): array
    {
        return ['generic', ...$this->pack->idSchemes];
    }

    public function get(string $name): IdScheme
    {
        if (!isset($this->schemes[$name]) || !in_array($name, $this->available(), true)) {
            $hint = Closest::of($name, $this->available());
            throw new InvalidDefinition('identifier scheme ' . $name, [sprintf('unknown scheme "%s"%s; offered: %s', $name, $hint !== null ? sprintf(' (did you mean "%s"?)', $hint) : '', implode(', ', $this->available()))]);
        }

        return $this->schemes[$name];
    }

    /** Adóazonosító jel: 10 digits, the first is 8, the tenth is sum(i * d_i, i = 1..9) mod 11 (a remainder of 10 is never issued). */
    public static function huTaxId(string $id): bool
    {
        if (preg_match('/^8\d{9}$/', $id) !== 1) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 9; ++$i) {
            $sum += ($i + 1) * (int) $id[$i];
        }

        return $sum % 11 === (int) $id[9];
    }

    /** Adószám: 8 digits (the 8th is the check digit, weights 9,7,3,1,9,7,3 mod 10), optionally + VAT code 1-5 + county code 02-44 / 51. */
    public static function huTaxNumber(string $id): bool
    {
        if (preg_match('/^\d{8}(?:\d{3})?$/', $id) !== 1) {
            return false;
        }
        $sum = 0;
        foreach ([9, 7, 3, 1, 9, 7, 3] as $i => $weight) {
            $sum += $weight * (int) $id[$i];
        }
        if ((10 - $sum % 10) % 10 !== (int) $id[7]) {
            return false;
        }
        if (strlen($id) === 8) {
            return true;
        }
        $county = (int) substr($id, 9, 2);

        return $id[8] >= '1' && $id[8] <= '5' && (($county >= 2 && $county <= 44 && $county !== 21) || $county === 51);
    }

    /** Cégjegyzékszám: 10 digits cc-ff-nnnnnn, court 01-20, form code from the pack. Format only: the number has no checksum. */
    public function huCompanyReg(string $id): bool
    {
        if (preg_match('/^\d{10}$/', $id) !== 1) {
            return false;
        }
        $court = (int) substr($id, 0, 2);

        return $court >= 1 && $court <= 20 && in_array(substr($id, 2, 2), $this->pack->companyRegForms, true);
    }

    /** UK National Insurance number: two prefix letters, six digits, a suffix letter A-D; excluded prefixes per HMRC. */
    public static function ukNino(string $id): bool
    {
        if (preg_match('/^([A-CEGHJ-PR-TW-Z])([A-CEGHJ-NPR-TW-Z])\d{6}[A-D]?$/', $id, $m) !== 1) {
            return false;
        }

        return !in_array($m[1] . $m[2], ['BG', 'GB', 'NK', 'KN', 'TN', 'NT', 'ZZ'], true);
    }
}
