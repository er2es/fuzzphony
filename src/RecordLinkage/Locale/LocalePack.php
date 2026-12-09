<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Locale;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Support\Closest;
use Fuzzphony\RecordLinkage\Text\Normalizer;

/**
 * @internal Language data for the parsers, loaded from a plain PHP data file. All entries are in the normalised (`z_`) alphabet.
 * Maps from several packs union in order (first wins on a conflict).
 */
final readonly class LocalePack
{
    public const array KEYS = ['name_order', 'titles', 'suffixes', 'married', 'nicknames', 'legal_forms', 'company_stop', 'places', 'regions', 'date_order', 'id_schemes', 'company_reg_forms'];

    /**
     * @param list<string> $titles
     * @param list<string> $suffixes
     * @param array<string, string> $nicknames diminutive => canonical
     * @param array<string, string> $legalForms phrase => canonical form
     * @param list<string> $companyStop
     * @param array<string, string> $places alias => canonical place
     * @param array<string, string> $regions place => region
     * @param list<string> $idSchemes
     * @param list<string> $companyRegForms
     * @param Gazetteer|null $gazetteer places by id and hierarchy (opt-in, fuzzphony.linkage.gazetteer_paths); null = the maps above only
     */
    public function __construct(
        public string $nameOrder = 'family_given',
        public array $titles = [],
        public array $suffixes = [],
        public ?string $marriedSuffix = null,
        public array $nicknames = [],
        public array $legalForms = [],
        public array $companyStop = [],
        public array $places = [],
        public array $regions = [],
        public string $dateOrder = 'ymd',
        public array $idSchemes = [],
        public array $companyRegForms = [],
        public ?Gazetteer $gazetteer = null,
    ) {}

    public function withGazetteer(?Gazetteer $gazetteer): self
    {
        return new self($this->nameOrder, $this->titles, $this->suffixes, $this->marriedSuffix, $this->nicknames, $this->legalForms, $this->companyStop, $this->places, $this->regions, $this->dateOrder, $this->idSchemes, $this->companyRegForms, $gazetteer);
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(string $name, array $data): self
    {
        $problems = [];
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                $hint = Closest::of((string) $key, self::KEYS);
                $problems[] = sprintf('unknown key "%s"%s', $key, $hint !== null ? sprintf(' (did you mean "%s"?)', $hint) : '');
            }
        }
        $order = self::enum($data, 'name_order', ['family_given', 'given_family'], 'family_given', $problems);
        $dateOrder = self::enum($data, 'date_order', ['ymd', 'dmy', 'mdy'], 'ymd', $problems);
        $married = $data['married'] ?? [];
        $marriedSuffix = null;
        if (!is_array($married) || array_diff(array_keys($married), ['suffix']) !== []) {
            $problems[] = 'married must be an array with the key "suffix" only';
        } elseif (isset($married['suffix'])) {
            $marriedSuffix = self::normalForm('married.suffix', $married['suffix'], $problems);
        }
        $pack = new self(
            $order,
            self::list($data, 'titles', $problems),
            self::list($data, 'suffixes', $problems),
            $marriedSuffix,
            self::map($data, 'nicknames', $problems),
            self::map($data, 'legal_forms', $problems),
            self::list($data, 'company_stop', $problems),
            self::map($data, 'places', $problems),
            self::map($data, 'regions', $problems),
            $dateOrder,
            self::rawList($data, 'id_schemes', $problems),
            self::list($data, 'company_reg_forms', $problems),
        );
        if ($problems !== []) {
            throw new InvalidDefinition('locale pack ' . $name, $problems);
        }

        return $pack;
    }

    /** Packs merged in order: lists and maps union, the first pack wins on a map conflict and for the scalar settings. */
    public static function merge(self $first, self ...$rest): self
    {
        $merged = $first;
        foreach ($rest as $next) {
            $merged = new self(
                $merged->nameOrder,
                array_values(array_unique([...$merged->titles, ...$next->titles])),
                array_values(array_unique([...$merged->suffixes, ...$next->suffixes])),
                $merged->marriedSuffix ?? $next->marriedSuffix,
                $merged->nicknames + $next->nicknames,
                $merged->legalForms + $next->legalForms,
                array_values(array_unique([...$merged->companyStop, ...$next->companyStop])),
                $merged->places + $next->places,
                $merged->regions + $next->regions,
                $merged->dateOrder,
                array_values(array_unique([...$merged->idSchemes, ...$next->idSchemes])),
                array_values(array_unique([...$merged->companyRegForms, ...$next->companyRegForms])),
                $merged->gazetteer,
            );
        }

        return $merged;
    }

    /** @param list<string> $problems */
    private static function normalForm(string $where, mixed $value, array &$problems): ?string
    {
        if (!is_string($value) || $value === '') {
            $problems[] = sprintf('%s: expected a non-empty string', $where);

            return null;
        }
        if (Normalizer::normalize($value) !== $value) {
            $problems[] = sprintf('%s: "%s" is not in the normalised form ("%s")', $where, $value, Normalizer::normalize($value));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string> $allowed
     * @param list<string> $problems
     */
    private static function enum(array $data, string $key, array $allowed, string $default, array &$problems): string
    {
        $value = $data[$key] ?? $default;
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            $problems[] = sprintf('%s must be one of %s', $key, implode(', ', $allowed));

            return $default;
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string> $problems
     * @return list<string>
     */
    private static function list(array $data, string $key, array &$problems): array
    {
        $out = [];
        $value = $data[$key] ?? [];
        if (!is_array($value) || !array_is_list($value)) {
            $problems[] = sprintf('%s must be a list of strings', $key);

            return [];
        }
        foreach ($value as $i => $entry) {
            $out[] = self::normalForm(sprintf('%s[%d]', $key, $i), $entry, $problems) ?? '';
        }

        return $out;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string> $problems
     * @return list<string>
     */
    private static function rawList(array $data, string $key, array &$problems): array
    {
        $value = $data[$key] ?? [];
        $strings = is_array($value) && array_is_list($value) ? array_filter($value, static fn(mixed $v): bool => is_string($v) && $v !== '') : [];
        if (!is_array($value) || count($strings) !== count($value)) {
            $problems[] = sprintf('%s must be a list of non-empty strings', $key);

            return [];
        }

        return array_values($strings);
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string> $problems
     * @return array<string, string>
     */
    private static function map(array $data, string $key, array &$problems): array
    {
        $out = [];
        $value = $data[$key] ?? [];
        if (!is_array($value)) {
            $problems[] = sprintf('%s must be a map of strings', $key);

            return [];
        }
        foreach ($value as $from => $to) {
            $from = (string) $from;
            self::normalForm(sprintf('%s key', $key), $from, $problems);
            $out[$from] = self::normalForm(sprintf('%s[%s]', $key, $from), $to, $problems) ?? '';
        }

        return $out;
    }
}
