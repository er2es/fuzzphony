<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Wizard;

use Fuzzphony\Core\Definition\FilterDefinition;
use Fuzzphony\Core\Definition\FilterType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Definition\Comparator;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileValidator;
use Symfony\Component\Yaml\Yaml;

/**
 * @internal (experimental) The config wizard's opt-in record linkage step: proposes comparators from the fields of an index (by name and type),
 * one basic blocking pass, and the profile as YAML. The result is loaded through the real profile loader and validator before it is returned.
 * Rules, the pepper and the retention are only COMMENTED hints at the end: they change nothing until the owner uncomments them.
 */
final class LinkageSuggester
{
    private const array PERSON = ['name', 'fullname', 'personname', 'customername', 'clientname', 'contactname', 'patientname', 'membername', 'employeename', 'displayname', 'mothername', 'mothersname', 'mothermaidenname'];
    private const array BIRTH_NAME = ['birthname', 'maidenname', 'birthsurname'];
    private const array COMPANY = ['company', 'companyname', 'organisation', 'organization', 'organisationname', 'organizationname', 'employer', 'employername', 'firm', 'firmname', 'business', 'businessname', 'vendor', 'vendorname', 'supplier', 'suppliername', 'legalname', 'tradingname'];
    private const array IDENTIFIER = ['taxid', 'taxnumber', 'taxno', 'vat', 'vatid', 'vatnumber', 'ssn', 'nino', 'ein', 'passport', 'passportnumber', 'nationalid', 'idnumber', 'idcard', 'socialsecuritynumber', 'personalid', 'companyreg', 'companyregistration', 'companynumber', 'registrationnumber', 'regno'];
    private const array PLACE = ['birthplace', 'placeofbirth', 'city', 'town', 'place', 'municipality', 'locality'];

    /**
     * @param list<string> $notes filled with the fields that look like linkage fields but cannot be compared (and why)
     *
     * @return list<LinkageCandidate> the proposed comparators, in a stable order (identifiers, names, birth date, places)
     */
    public function candidates(IndexDefinition $index, array &$notes = []): array
    {
        $birthName = null;
        $found = ['identifier' => [], 'person' => [], 'company' => [], 'date' => [], 'place' => []];
        foreach ($index->fields as $field) {
            $kind = self::kind($field->name);
            if ($kind === null) {
                continue;
            }
            if ($field->granted !== null || $field->many !== null) {
                $notes[] = sprintf('"%s" looks like a linkage field but is %s: left out', $field->name, $field->granted !== null ? 'restricted (granted)' : 'a many field');
            } elseif ($kind === 'birthname') {
                $birthName = $field->fuzzy ? $field->name : null;
            } elseif (!$field->fuzzy) {
                $notes[] = sprintf('"%s" looks like a linkage field but is not fuzzy: set fuzzy: true to compare it', $field->name);
            } else {
                $found[$kind][] = $field->name;
            }
        }
        foreach ($index->filters as $filter) {
            if (!self::isBirthDate($filter)) {
                continue;
            }
            if ($filter->many === null) {
                $found['date'][] = $filter->name;
            } else {
                // a many filter is a string filter and a birth date is a date filter, so no filter is both
                $notes[] = sprintf('"%s" looks like a linkage field but is a many filter: left out', $filter->name); // @codeCoverageIgnore
            }
        }
        $out = [];
        foreach ($found['identifier'] as $f) {
            $out[] = new LinkageCandidate($f, Comparator::IDENTIFIER, 'generic');
        }
        foreach ($found['person'] as $i => $f) {
            $out[] = new LinkageCandidate($f, Comparator::PERSON_NAME, alsoAgainst: $i === 0 ? $birthName : null);
        }
        foreach ($found['company'] as $f) {
            $out[] = new LinkageCandidate($f, Comparator::COMPANY_NAME);
        }
        foreach ($found['date'] as $f) {
            $out[] = new LinkageCandidate($f, Comparator::DATE);
        }
        foreach ($found['place'] as $f) {
            $out[] = new LinkageCandidate($f, Comparator::PLACE);
        }

        return $out;
    }

    /**
     * @param list<LinkageCandidate> $accepted the confirmed comparators
     * @param list<string> $locales
     */
    public function suggest(IndexDefinition $index, array $accepted, array $locales = ['en']): LinkageSuggestion
    {
        if ($accepted === []) {
            return new LinkageSuggestion(null, ['no comparator was chosen: a profile needs at least one compared field']);
        }
        $block = self::blockKey($accepted);
        if ($block === null) {
            return new LinkageSuggestion(null, ['no field to find candidates with: blocking needs a name, an identifier or a place, not only a date']);
        }
        $compare = [];
        foreach ($accepted as $candidate) {
            $compare[$candidate->field] = $candidate;
        }
        $name = self::profileName($index->name);
        $config = ['index' => $index->name, 'locales' => $locales, 'compare' => array_map(static fn(LinkageCandidate $c): array|string => $c->config(), $compare), 'block' => [$block]];
        $problems = self::problems($name, $index, $config);
        $plain = $this->yaml($name, $index->name, $locales, $compare, $block, null);
        if ($problems === []) {
            $problems = self::roundTrip($name, $config, $plain);
        }
        if ($problems !== []) {
            return new LinkageSuggestion(null, $problems);
        }
        // the commented rule is only printed when uncommenting it would load and validate too
        $rule = self::rule($compare);
        if ($rule === null || self::problems($name, $index, $config + ['rules' => $rule]) !== []) {
            return new LinkageSuggestion($plain);
        }

        return new LinkageSuggestion($this->yaml($name, $index->name, $locales, $compare, $block, $rule));
    }

    /** A YAML key or scalar: bare when it is a plain word, single-quoted otherwise. */
    public static function scalar(string $value): string
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $value) === 1 ? $value : "'" . str_replace("'", "''", $value) . "'";
    }

    /**
     * @param list<string> $locales
     * @param array<string, LinkageCandidate> $compare
     * @param array<string, array{all: array<string, string>, cap: string}>|null $rule
     */
    private function yaml(string $name, string $index, array $locales, array $compare, string $block, ?array $rule): string
    {
        $y = "fuzzphony:\n  linkage:\n    pepper: '%env(FUZZPHONY_LINKAGE_PEPPER)%'\n    profiles:\n      " . self::scalar($name) . ":\n";
        $y .= '        index: ' . self::scalar($index) . "\n";
        $y .= '        locales: [' . implode(', ', array_map(self::scalar(...), $locales)) . "]\n";
        $y .= "        compare:\n";
        foreach ($compare as $field => $candidate) {
            $y .= '          ' . self::scalar((string) $field) . ': ' . $candidate->yaml() . "\n";
        }
        $y .= '        block: [' . self::scalar($block) . "]\n";
        $hints = [];
        if (array_any($compare, static fn(LinkageCandidate $c): bool => $c->comparator === Comparator::IDENTIFIER)) {
            $hints[] = 'Identifiers use the generic scheme; a locale scheme (hu.tax_id, en.uk_nino, ...) also checks the checksum, see docs/linkage.md.';
        }
        if ($rule !== null) {
            $name = (string) array_key_first($rule);
            $all = $rule[$name]['all'];
            $hints[] = 'Optional rule, nothing applies until you uncomment it (same name, different birth date: at most a review):';
            $hints[] = 'rules:';
            $hints[] = '  ' . self::scalar($name) . ': { all: { ' . implode(', ', array_map(static fn(string $f, string $o): string => self::scalar($f) . ': ' . $o, array_keys($all), $all)) . ' }, cap: review }';
        }
        if (self::personal($compare)) {
            $hints[] = 'Personal data: set fuzzphony.linkage.pepper a secret kept outside the database (never change it afterwards) and check fuzzphony.linkage.retention, see docs/linkage-privacy.md.';
        }
        foreach ($hints as $hint) {
            $y .= '        # ' . $hint . "\n";
        }

        return $y;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return list<string>
     */
    private static function problems(string $name, IndexDefinition $index, array $config): array
    {
        try {
            return ProfileValidator::problems(ProfileLoader::fromArray($name, $config), $index);
            // @codeCoverageIgnoreStart
        } catch (InvalidDefinition $e) {
            // a config this class generated itself always loads; the guard turns a future slip into a printed problem
            return $e->violations;
        }
        // @codeCoverageIgnoreEnd
    }

    /**
     * The printed YAML must mean what was validated: parse it back (when symfony/yaml is there) and compare.
     *
     * @param array<string, mixed> $config
     *
     * @return list<string>
     */
    private static function roundTrip(string $name, array $config, string $yaml): array
    {
        // @codeCoverageIgnoreStart
        if (!class_exists(Yaml::class)) {
            return []; // symfony/yaml is a dev dependency of the test run
        }
        // @codeCoverageIgnoreEnd
        try {
            $parsed = Yaml::parse($yaml);
            // @codeCoverageIgnoreStart
        } catch (\Throwable $e) {
            // the printed YAML is generated, so it always parses
            return ['the generated YAML does not parse: ' . $e->getMessage()];
        }
        // @codeCoverageIgnoreEnd
        $profiles = is_array($parsed) && is_array($parsed['fuzzphony'] ?? null) && is_array($parsed['fuzzphony']['linkage'] ?? null) ? ($parsed['fuzzphony']['linkage']['profiles'] ?? null) : null;

        return is_array($profiles) && ($profiles[$name] ?? null) === $config ? [] : ['the generated YAML does not read back as the validated profile'];
    }

    /** @param list<LinkageCandidate> $accepted */
    private static function blockKey(array $accepted): ?string
    {
        foreach ([Comparator::PERSON_NAME, Comparator::COMPANY_NAME, Comparator::IDENTIFIER, Comparator::PLACE] as $type) {
            $hit = array_find($accepted, static fn(LinkageCandidate $c): bool => $c->comparator === $type);
            if ($hit !== null) {
                return $hit->field;
            }
        }

        return null;
    }

    /**
     * @param array<string, LinkageCandidate> $compare
     *
     * @return array<string, array{all: array<string, string>, cap: string}>|null the `rules` config: same name, different birth date is at most a review
     */
    private static function rule(array $compare): ?array
    {
        $name = array_find($compare, static fn(LinkageCandidate $c): bool => $c->comparator === Comparator::PERSON_NAME);
        $date = array_find($compare, static fn(LinkageCandidate $c): bool => $c->comparator === Comparator::DATE);

        return $name === null || $date === null ? null : ['same_name_other_birth_date' => ['all' => [$name->field => 'agree', $date->field => 'disagree'], 'cap' => 'review']];
    }

    /** @param array<string, LinkageCandidate> $compare */
    private static function personal(array $compare): bool
    {
        return array_any($compare, static fn(LinkageCandidate $c): bool => in_array($c->comparator, [Comparator::PERSON_NAME, Comparator::DATE, Comparator::IDENTIFIER], true));
    }

    private static function kind(string $field): ?string
    {
        $n = (string) preg_replace('/[^a-z0-9]/', '', strtolower($field));

        return match (true) {
            in_array($n, self::IDENTIFIER, true) => 'identifier',
            in_array($n, self::BIRTH_NAME, true) => 'birthname',
            in_array($n, self::COMPANY, true) => 'company',
            in_array($n, self::PERSON, true) => 'person',
            in_array($n, self::PLACE, true) => 'place',
            default => null,
        };
    }

    private static function isBirthDate(FilterDefinition $filter): bool
    {
        return $filter->type === FilterType::Date && preg_match('/birth|born|(^|_)dob($|_)|bday/', strtolower($filter->name)) === 1;
    }

    private static function profileName(string $index): string
    {
        $name = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($index)), '_');
        $name = preg_match('/^[a-z]/', $name) === 1 ? $name : 'p_' . $name;

        return rtrim(substr($name, 0, 41), '_');
    }
}
