<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Definition;

use Fuzzphony\Core\Exception\InvalidDefinition;

/**
 * @experimental Public, but without a BC promise until declared stable. What a profile says about one compared field: the comparator kind and its options. A description only; the
 * working comparators (Compare\Comparator) are built from it with the locale pack (ComparatorFactory).
 */
final readonly class Comparator
{
    public const string PERSON_NAME = 'person_name';
    public const string COMPANY_NAME = 'company_name';
    public const string DATE = 'date';
    public const string PLACE = 'place';
    public const string STRING = 'string';
    public const string EXACT = 'exact';
    public const string IDENTIFIER = 'identifier';

    public const array TYPES = [self::PERSON_NAME, self::COMPANY_NAME, self::DATE, self::PLACE, self::STRING, self::EXACT, self::IDENTIFIER];

    /** The kinds that read the normalised text column z_<field>, so they need a fuzzy field. */
    public const array TEXT_TYPES = [self::PERSON_NAME, self::COMPANY_NAME, self::PLACE, self::STRING];

    private function __construct(
        public string $type,
        public ?string $scheme = null,
        public ?string $alsoAgainst = null,
        /** `fold: cjk` (text comparators): both values are folded for Japanese / Chinese / Korean text before they are compared (see CjkTokenizer::linkageText). */
        public bool $cjkFold = false,
        /** With `fold: cjk_zh`: traditional Han characters are folded to the simplified ones as well. */
        public bool $cjkZh = false,
    ) {}

    public static function personName(): self
    {
        return new self(self::PERSON_NAME);
    }

    public static function companyName(): self
    {
        return new self(self::COMPANY_NAME);
    }

    public static function date(): self
    {
        return new self(self::DATE);
    }

    public static function place(): self
    {
        return new self(self::PLACE);
    }

    public static function string(): self
    {
        return new self(self::STRING);
    }

    public static function exact(): self
    {
        return new self(self::EXACT);
    }

    /** @param string $scheme an id scheme of the locale packs, e.g. `hu.tax_id`; `generic` is always there */
    public static function identifier(string $scheme = 'generic'): self
    {
        return new self(self::IDENTIFIER, $scheme);
    }

    /** Person names only: also compare the probe's name with this other field of the candidate (a birth name, `via_birth_name` level). */
    public function alsoAgainst(string $field): self
    {
        if ($this->type !== self::PERSON_NAME) {
            throw new InvalidDefinition('linkage comparator', [sprintf('alsoAgainst() is for person_name comparators, not %s.', $this->type)]);
        }

        return new self($this->type, $this->scheme, $field, $this->cjkFold, $this->cjkZh);
    }

    /** Text comparators: fold Japanese / Chinese / Korean text (width forms, hiragana to katakana, no space between Han / kana characters) before comparing. */
    public function foldCjk(bool $zh = false): self
    {
        if (!in_array($this->type, [...self::TEXT_TYPES, self::EXACT], true)) {
            throw new InvalidDefinition('linkage comparator', [sprintf('foldCjk() is for text comparators, not %s.', $this->type)]);
        }

        return new self($this->type, $this->scheme, $this->alsoAgainst, true, $zh);
    }

    /**
     * From a YAML/array entry: `{ comparator: identifier, scheme: hu.tax_id }` (or just the comparator name as a string).
     *
     * @param array<array-key, mixed>|string $config
     * @param list<string> $problems collects what is wrong; the result is then null
     */
    public static function fromConfig(array|string $config, string $where, array &$problems): ?self
    {
        $config = is_string($config) ? ['comparator' => $config] : $config;
        $type = $config['comparator'] ?? null;
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            $problems[] = sprintf('%s: unknown comparator %s%s; known: %s', $where, is_string($type) ? '"' . $type . '"' : '(none given)', is_string($type) ? ProfileDefinition::hint($type, self::TYPES) : '', implode(', ', self::TYPES));

            return null;
        }
        $allowed = ['comparator', ...match ($type) {
            self::IDENTIFIER => ['scheme'],
            self::PERSON_NAME => ['also_against', 'fold'],
            self::COMPANY_NAME, self::PLACE, self::STRING, self::EXACT => ['fold'],
            default => [],
        }];
        $before = count($problems);
        foreach (array_keys($config) as $key) {
            if (!in_array($key, $allowed, true)) {
                $problems[] = sprintf('%s: unknown option "%s" for %s%s; allowed: %s', $where, $key, $type, ProfileDefinition::hint((string) $key, $allowed), implode(', ', $allowed));
            }
        }
        foreach (['scheme', 'also_against'] as $option) {
            if (isset($config[$option]) && (!is_string($config[$option]) || $config[$option] === '')) {
                $problems[] = sprintf('%s: "%s" must be a non-empty string', $where, $option);
            }
        }
        if (count($problems) > $before) {
            return null;
        }
        if (isset($config['fold']) && !in_array($config['fold'], ['cjk', 'cjk_zh'], true)) {
            $problems[] = sprintf('%s: "fold" must be "cjk" or "cjk_zh" (cjk_zh also folds traditional Han characters to simplified ones)', $where);
        }
        if (count($problems) > $before) {
            return null;
        }
        $scheme = is_string($config['scheme'] ?? null) ? $config['scheme'] : null;
        $also = is_string($config['also_against'] ?? null) ? $config['also_against'] : null;

        return new self($type, $type === self::IDENTIFIER ? ($scheme ?? 'generic') : null, $also, in_array($config['fold'] ?? null, ['cjk', 'cjk_zh'], true), ($config['fold'] ?? null) === 'cjk_zh');
    }
}
