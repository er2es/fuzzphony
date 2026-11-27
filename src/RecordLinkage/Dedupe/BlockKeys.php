<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\RecordLinkage\Compare\IdSchemes;
use Fuzzphony\RecordLinkage\Definition\Comparator;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Parse\CompanyNameParser;
use Fuzzphony\RecordLinkage\Parse\DateParser;
use Fuzzphony\RecordLinkage\Parse\PersonNameParser;
use Fuzzphony\RecordLinkage\Text\Normalizer;

/**
 * @internal (experimental) The equality block keys of one row for the set-based pair phase of dedupe (spec 13.1), one key family per
 * block() entry, computed by the lookup's parsers. Two rows become a candidate pair when they share a key of one kind (and the block is
 * not larger than the cap; a larger block is split by the row's `sub` part, the birth year). The keys mirror the lookup passes:
 *
 *   identifier / exact  the normalised value (and the scheme's core, e.g. the 8-digit tax number core); the lookup's frequent-value guard
 *                       (at least 4 characters, not one repeated character)
 *   date (with: name)   month and day (sorted when the block allows the day/month swap) + the first 3 letters of a token of the `with`
 *                       field or its alsoAgainst field; no year in the key, so a year off by one still pairs (sub = the year)
 *   date (alone)        the full date (day/month sorted when swapped)
 *   person name         per reading order and family token: family + first 3 letters of the (nickname-canonical) given name, and first
 *                       3 letters of the family + the given name, so a typo after the third letter of either token keeps one key;
 *                       the birth name of a married form, and the alsoAgainst value, give keys the same way
 *   company name, text  the first two core tokens (sorted) the same way; one token of at least 4 letters alone
 *
 * Keys are strings `<kind>|<key>`; kind = 4 x block position + variant. Nothing here reads the truth, and the same row gives the same keys.
 */
final class BlockKeys
{
    public const int PREFIX = 3;

    private readonly PersonNameParser $names;
    private readonly CompanyNameParser $companies;
    private readonly DateParser $dates;
    private readonly IdSchemes $schemes;
    private readonly ?string $yearField;

    public function __construct(
        private readonly ProfileDefinition $profile,
        private readonly LocalePack $pack,
    ) {
        $this->names = new PersonNameParser($pack);
        $this->companies = new CompanyNameParser($pack);
        $this->dates = new DateParser($pack);
        $this->schemes = new IdSchemes($pack);
        $year = null;
        foreach ($profile->compare as $field => $spec) {
            if ($spec->type === Comparator::DATE) {
                $year = (string) $field;
                break;
            }
        }
        $this->yearField = $year;
    }

    /**
     * @param array<string, ?string> $values field => the sidecar's compared value (normalised text, a date as ISO), null = empty
     * @param array<string, ?string> $alt    field => the value of its alsoAgainst field
     *
     * @return list<array{int, string, string}> kind, key, sub; each distinct
     */
    public function of(array $values, array $alt = []): array
    {
        $sub = '';
        if ($this->yearField !== null && ($values[$this->yearField] ?? null) !== null) {
            $date = $this->dates->parse((string) $values[$this->yearField]);
            $sub = $date === null ? '' : (string) $date->year;
        }
        $keys = [];
        foreach ($this->profile->blocks as $position => $block) {
            $value = $values[$block->key] ?? null;
            $spec = $this->profile->compare[$block->key];
            $kind = 4 * $position;
            switch ($spec->type) {
                case Comparator::IDENTIFIER:
                case Comparator::EXACT:
                    if ($value === null) {
                        break;
                    }
                    $scheme = $spec->type === Comparator::IDENTIFIER ? $this->schemes->get($spec->scheme ?? 'generic') : null;
                    $normal = $scheme !== null ? $scheme->normalize($value) : Normalizer::normalize($value);
                    if (mb_strlen($normal) < 4 || preg_match('/^(.)\1*$/u', $normal) === 1) {
                        break;
                    }
                    $keys[] = [$kind, $normal, ''];
                    $core = $scheme?->core($normal);
                    if ($core !== null && $core !== $normal && mb_strlen($core) >= 4) {
                        $keys[] = [$kind + 1, $core, ''];
                    }
                    break;
                case Comparator::DATE:
                    $date = $value === null ? null : $this->dates->parse($value);
                    if ($date === null || $date->month === null || $date->day === null) {
                        break;
                    }
                    $md = [$date->month, $date->day];
                    if ($block->swapped && $date->day <= 12) {
                        sort($md);
                    }
                    $day = sprintf('%02d%02d', ...$md);
                    if ($block->with === null) {
                        $keys[] = [$kind, $date->year . $day, ''];
                        break;
                    }
                    $tokens = [];
                    foreach ([$values[$block->with] ?? null, $alt[$block->with] ?? null] as $text) {
                        foreach ($text === null ? [] : array_slice(Normalizer::tokens($text), 0, 4) as $token) {
                            if (mb_strlen($token) >= 2) {
                                $tokens[mb_substr($token, 0, self::PREFIX)] = true;
                            }
                        }
                    }
                    foreach (array_keys($tokens) as $token) {
                        $keys[] = [$kind, $day . ' ' . $token, (string) $date->year];
                    }
                    break;
                default:
                    foreach ($this->pairs($spec->type, array_values(array_filter([$value, $alt[$block->key] ?? null], static fn(?string $v): bool => $v !== null))) as $pair) {
                        if (count($pair) === 1) {
                            $keys[] = [$kind + 2, $pair[0], $sub];
                            continue;
                        }
                        [$first, $second] = $pair;
                        $keys[] = [$kind, $first . ' ' . mb_substr($second, 0, self::PREFIX), $sub];
                        $keys[] = [$kind + 1, mb_substr($first, 0, self::PREFIX) . ' ' . $second, $sub];
                    }
            }
        }
        $unique = [];
        foreach ($keys as $key) {
            $unique[$key[0] . '|' . $key[1]] = $key;
        }

        return array_values($unique);
    }

    /**
     * The token pairs of a text value (person: family, given; other text: the first two tokens sorted) or a single long token.
     *
     * @param list<string> $texts
     *
     * @return list<list<string>>
     */
    private function pairs(string $type, array $texts): array
    {
        $pairs = [];
        foreach ($texts as $text) {
            if ($type === Comparator::PERSON_NAME) {
                foreach ($this->names->variants($text) as $name) {
                    $givens = $name->given !== [] ? [$name->given[0]] : array_slice($name->husband, 1, 1);
                    foreach (array_slice($name->family, 0, 2) as $family) {
                        foreach ($givens as $given) {
                            $pairs[] = [$family, $this->pack->nicknames[$given] ?? $given];
                        }
                    }
                    if (count($name->birth) >= 2) {
                        $pairs[] = [$name->birth[0], $this->pack->nicknames[$name->birth[1]] ?? $name->birth[1]];
                    }
                }
                continue;
            }
            $tokens = $type === Comparator::COMPANY_NAME ? $this->companies->parse($text)->core : Normalizer::tokens($text);
            $tokens = array_values(array_filter(array_slice($tokens, 0, 2), static fn(string $t): bool => mb_strlen($t) >= 2));
            sort($tokens);
            if (count($tokens) === 2) {
                $pairs[] = $tokens;
            } elseif (count($tokens) === 1 && mb_strlen($tokens[0]) >= 4) {
                $pairs[] = $tokens;
            }
        }

        return array_values(array_filter($pairs, static fn(array $p): bool => count($p) === 1 || (mb_strlen($p[0]) >= 2 && mb_strlen($p[1]) >= 2)));
    }
}
