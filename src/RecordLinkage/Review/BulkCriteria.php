<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Review;

use Fuzzphony\Core\Exception\InvalidQuery;

/**
 * @experimental Public, but without a BC promise until declared stable. The conditions of a bulk decision (LinkQuery::decideWhere()), ANDed:
 * probability relations (a bound is required) and relations of one compared field between the two rows of a pair. Parsed from the
 * strings of the console command: `>=0.97`, `<0.6`, `between:0.9,0.99` and `tax_id:equal`. The relations are a closed set: nothing a caller
 * gives reaches SQL as text (a field becomes an index into the compared fields, a number a bound parameter).
 */
final readonly class BulkCriteria
{
    public const string NEEDS_PROBABILITY = 'decide-where needs a probability bound, e.g. --p=">=0.97" (review pairs only; see docs/linkage.md#bulk-decisions)';
    /** The pair relations of one field; "equal" and "different" need the field present (not empty) on both rows. */
    public const array FIELD_RELATIONS = ['equal', 'different', 'both-present'];
    private const string NUMBER = '(?:[0-9]{1,3}(?:\.[0-9]{1,9})?|\.[0-9]{1,9})';
    private const array OPERATORS = ['=' => '=', '!=' => '<>', '<' => '<', '<=' => '<=', '>' => '>', '>=' => '>='];

    /**
     * @param list<array{string, list<float>}> $probability [SQL operator or "between", the bound(s)]
     * @param list<array{string, string}>      $fields      [field, relation]
     */
    public function __construct(public array $probability, public array $fields = [])
    {
        self::validate($probability, $fields);
    }

    /** Runtime check of what the types promise: the operator reaches SQL as text, so only the closed set passes. */
    private static function validate(mixed $probability, mixed $fields): void
    {
        foreach (is_array($probability) ? $probability : [] as $condition) {
            $bounds = is_array($condition) ? ($condition[1] ?? null) : null;
            $op = is_array($condition) ? ($condition[0] ?? null) : null;
            $count = $op === 'between' ? 2 : 1;
            if (!is_string($op) || ($op !== 'between' && !in_array($op, self::OPERATORS, true)) || !is_array($bounds) || !array_is_list($bounds) || count($bounds) !== $count) {
                throw new InvalidQuery('A probability condition is an operator (=, <>, <, <=, >, >= or between) with its bound(s).');
            }
            foreach ($bounds as $bound) {
                if (!is_float($bound) && !is_int($bound) || !is_finite((float) $bound) || $bound < 0 || $bound > 1) {
                    throw new InvalidQuery('A probability bound is a number from 0 to 1.');
                }
            }
            if ($op === 'between' && $bounds[0] > $bounds[1]) {
                throw new InvalidQuery('Probability condition: the lower bound is above the upper one.');
            }
        }
        foreach (is_array($fields) ? $fields : [] as $condition) {
            if (!is_array($condition) || count($condition) !== 2 || !is_string($condition[0] ?? null) || $condition[0] === '' || !in_array($condition[1] ?? null, self::FIELD_RELATIONS, true)) {
                throw new InvalidQuery('A field condition is [field, equal|different|both-present].');
            }
        }
    }

    /**
     * @param list<string> $probability e.g. [">=0.97"]
     * @param list<string> $fields      e.g. ["tax_id:equal"]
     *
     * @throws InvalidQuery
     */
    public static function parse(array $probability, array $fields = []): self
    {
        $p = [];
        foreach ($probability as $text) {
            $t = trim($text);
            if (preg_match('/^between:\s*(' . self::NUMBER . ')\s*,\s*(' . self::NUMBER . ')\z/i', $t, $m) === 1) {
                [$low, $high] = [(float) $m[1], (float) $m[2]];
                if ($low > $high) {
                    throw new InvalidQuery(sprintf('Probability condition "%s": the lower bound is above the upper one.', $t));
                }
                self::inRange($t, $low, $high);
                $p[] = ['between', [$low, $high]];
            } elseif (preg_match('/^(>=|<=|!=|=|<|>)\s*(' . self::NUMBER . ')\z/', $t, $m) === 1) {
                self::inRange($t, (float) $m[2]);
                $p[] = [self::OPERATORS[$m[1]], [(float) $m[2]]];
            } else {
                throw new InvalidQuery(sprintf('Probability condition "%s" is not understood: use =, !=, <, <=, >, >= with a number from 0 to 1 (e.g. ">=0.97"), or between:LOW,HIGH.', $t));
            }
        }
        $f = [];
        foreach ($fields as $text) {
            $parts = explode(':', trim($text), 2);
            if (count($parts) !== 2 || !in_array($parts[1], self::FIELD_RELATIONS, true) || $parts[0] === '') {
                throw new InvalidQuery(sprintf('Field condition "%s" is not understood: use FIELD:equal, FIELD:different or FIELD:both-present.', trim($text)));
            }
            $f[] = [$parts[0], $parts[1]];
        }

        return new self($p, $f);
    }

    private static function inRange(string $text, float ...$bounds): void
    {
        foreach ($bounds as $b) {
            if ($b > 1.0) {
                throw new InvalidQuery(sprintf('Probability condition "%s": a probability is a number from 0 to 1.', $text));
            }
        }
    }

    /** @throws InvalidQuery without a probability condition */
    public function assertBounded(): void
    {
        if ($this->probability === []) {
            throw new InvalidQuery(self::NEEDS_PROBABILITY);
        }
    }

    /** A stable text of the conditions (the sample's seed). */
    public function canonical(): string
    {
        return json_encode([$this->probability, $this->fields], \JSON_THROW_ON_ERROR);
    }
}
