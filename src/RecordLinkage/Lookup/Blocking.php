<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Lookup;

use Fuzzphony\Core\Definition\FilterType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\OpenClass;
use Fuzzphony\Engine\Postgres\Sql\FilterCompiler;
use Fuzzphony\Engine\Postgres\Sql\ParameterBag;
use Fuzzphony\Engine\Postgres\Sql\Sql;
use Fuzzphony\RecordLinkage\Compare\IdSchemes;
use Fuzzphony\RecordLinkage\Definition\Block;
use Fuzzphony\RecordLinkage\Definition\Comparator;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Parse\CompanyNameParser;
use Fuzzphony\RecordLinkage\Parse\DateParser;
use Fuzzphony\RecordLinkage\Parse\PersonNameParser;
use Fuzzphony\RecordLinkage\Text\Normalizer;

/**
 * @internal (experimental) The blocking statement of a lookup: one round trip, a UNION ALL of the profile's passes, each over the
 * sidecar with the tenant condition, ordered by a key computed from the compared (visible) columns only, then the id, and cut at the
 * candidate limit plus one (the extra row tells a capped pass). Every probe value is a bound parameter; identifiers come from the
 * validated definition. Passes:
 *
 *   exact key  `f_tax_id = ANY(:values)` (the btree every filter has); an identifier on a fuzzy field compares its `z_` column
 *   date       `f_birth_date = ANY(:date, :day/month swap)` AND, with `with:`, a probe name token of word similarity >= 0.3 on that field
 *              (with `with:` also the same days a year earlier and later: a year off by one is a frequent slip)
 *   text       per alternative of the probe (name orders, nickname forms, married/birth name): every token `<%` the trigram GIN (`fz`, or
 *              the open-class expression of an index with granted fields) and each token's word similarity >= 0.5 on the field's
 *              own `z_` column (or the alsoAgainst field's): the GIN finds a superset, the visible recheck decides; the probe's value of
 *              the alsoAgainst field (a birth name) gives alternatives too
 *              (a profile with trigram_index looks up its own GIN over the field and its alsoAgainst field instead, LinkageIndexes)
 *
 * Frequent-value guards: an identifier shorter than 4 characters or one repeated character is no key; a text pass needs two tokens of
 * at least 2 characters (a company or place name: one of at least 4); a date pass whose `with:` value is not given is not run.
 */
final class Blocking
{
    /** The word similarity a token must reach in a text pass (and the pg_trgm threshold of the statement's `<%`). */
    public const float TEXT_SIMILARITY = 0.5;
    /** The word similarity of a name token in a date pass (the date already narrows to a few hundred rows). */
    public const float WITH_SIMILARITY = 0.3;
    /** The most probe alternatives of one text pass. */
    public const int MAX_ALTERNATIVES = 6;

    private readonly PersonNameParser $names;
    private readonly CompanyNameParser $companies;
    private readonly DateParser $dates;
    private readonly IdSchemes $schemes;
    /** @var list<string>|null the index fields the viewer may see, for the statement being built */
    private ?array $allowed = null;

    public function __construct(
        private readonly IndexDefinition $index,
        private readonly Names $sql,
        private readonly ProfileDefinition $profile,
        private readonly LocalePack $pack,
    ) {
        $this->names = new PersonNameParser($pack);
        $this->companies = new CompanyNameParser($pack);
        $this->dates = new DateParser($pack);
        $this->schemes = new IdSchemes($pack);
    }

    /**
     * @param list<string> $visible the compared fields the viewer may see (a pass that needs another one is not run, its columns are not read)
     * @param list<string>|null $allowed the index fields the viewer may see (null = every one): an alsoAgainst field outside it is not read
     * @param bool|int|float|string|null $tenant normalised for the tenant filter; null on an index without tenant scoping
     *
     * @return array{sql: string, params: array<string, scalar|null>, passes: list<string>, columns: array<string, string>, alt: array<string, string>}|null
     *         null when no pass can run; `columns` maps a compared field to its result column, `alt` an alsoAgainst field to its own
     */
    public function statement(Probe $probe, array $visible, ?array $allowed, bool|int|float|string|null $tenant, int $limit): ?array
    {
        $params = new ParameterBag();
        [$select, $columns, $alt] = $this->select($visible, $allowed);
        $where = $tenant === null || $this->index->tenant === null ? 'TRUE' : sprintf('s.%s = %s', FilterCompiler::column($this->index->tenant), $params->add($tenant));
        $passes = [];
        $parts = [];
        foreach ($this->profile->blocks as $block) {
            if (!in_array($block->key, $visible, true) || ($block->with !== null && !in_array($block->with, $visible, true))) {
                continue;
            }
            $pass = $this->pass($block, $probe, $params);
            if ($pass === null) {
                continue;
            }
            [$condition, $order, $lateral] = $pass + [2 => ''];
            $parts[] = sprintf(
                'SELECT y.*, row_number() OVER (ORDER BY y.o DESC, y.id) AS rn FROM (SELECT s.id, %d AS p, %s AS o, %s FROM %s s%s WHERE %s AND %s ORDER BY 3 DESC, s.id LIMIT %d) y',
                count($passes),
                $order,
                $select,
                $this->sql->sidecar($this->index),
                $lateral,
                $where,
                $condition,
                $limit + 1,
            );
            $passes[] = self::label($block);
        }
        if ($parts === []) {
            return null;
        }

        // the outer ORDER BY fixes the row order of the union (the parts have no order of their own once appended): the training and the
        // lookup then see the same rows in the same order on every run and plan (pass, then rank within the pass; rn is unique per pass)
        return ['sql' => implode("\nUNION ALL\n", $parts) . "\nORDER BY p, rn", 'params' => $params->all(), 'passes' => $passes, 'columns' => $columns, 'alt' => $alt];
    }

    public static function label(Block $block): string
    {
        return $block->key . ($block->with !== null ? '+' . $block->with : '');
    }

    /**
     * The select list of the compared columns (also the training's sample read): `k` = the key as text, `c<i>` per visible field, `a<i>`
     * per visible alsoAgainst field (one the viewer may not see is not read).
     *
     * @param list<string>      $visible
     * @param list<string>|null $allowed the index fields the viewer may see (null = every one: the training reads as system)
     *
     * @return array{string, array<string, string>, array<string, string>}
     */
    public function select(array $visible, ?array $allowed = null): array
    {
        $this->allowed = $allowed;
        $select = ['CAST(s.id AS text) AS k'];
        $columns = [];
        $alt = [];
        foreach ($visible as $i => $field) {
            $columns[$field] = 'c' . $i;
            $select[] = $this->column($field) . ' AS c' . $i;
            $also = $this->alsoAgainst($field);
            if ($also !== null) {
                $alt[$field] = 'a' . $i;
                $select[] = $this->column($also) . ' AS a' . $i;
            }
        }

        return [implode(', ', $select), $columns, $alt];
    }

    /** The alsoAgainst field of a compared one, when the viewer may see it (a hidden one is never read). */
    private function alsoAgainst(string $field): ?string
    {
        $also = $this->profile->compare[$field]->alsoAgainst;

        return $also !== null && ($this->allowed === null || in_array($also, $this->allowed, true)) ? $also : null;
    }

    /** The expression of a compared name: a fuzzy field's normalised text, or a filter as text (a date as ISO). */
    private function column(string $name): string
    {
        if ($this->index->field($name) !== null) {
            return $this->sql->fieldFuzzy($this->index, $name, 's.');
        }
        $filter = $this->index->filter($name);

        return $filter->type === FilterType::Date
            ? sprintf("to_char(s.%s, 'YYYY-MM-DD')", FilterCompiler::column($name))
            : sprintf('CAST(s.%s AS text)', FilterCompiler::column($name));
    }

    /** @return array{string, string, string}|array{string, string}|null the condition, the order key (and a LATERAL) of one pass, null when the probe gives it nothing to look up */
    private function pass(Block $block, Probe $probe, ParameterBag $params): ?array
    {
        $type = $this->profile->compare[$block->key]->type;
        if (in_array($type, Comparator::TEXT_TYPES, true)) {
            // the probe's value of the alsoAgainst field (a birth name) is looked up as well: the candidate's name may be that one
            $also = $this->alsoAgainst($block->key);
            $texts = array_map(Probe::text(...), array_values(array_filter([$probe->values[$block->key] ?? null, $also === null ? null : $probe->alternatives[$also] ?? null], static fn(string|\DateTimeInterface|null $v): bool => $v !== null)));

            return $texts === [] ? null : $this->textPass($block->key, $texts, $params);
        }
        $value = $probe->values[$block->key] ?? null;
        if ($value === null) {
            return null;
        }

        return $type === Comparator::DATE ? $this->datePass($block, $value, $probe, $params) : $this->exactPass($block->key, Probe::text($value), $params);
    }

    /** @return array{string, string}|null */
    private function exactPass(string $field, string $value, ParameterBag $params): ?array
    {
        $spec = $this->profile->compare[$field];
        $normal = $spec->type === Comparator::IDENTIFIER ? $this->schemes->get($spec->scheme ?? 'generic')->normalize($value) : Normalizer::normalize($value);
        if (mb_strlen($normal) < 4 || preg_match('/^(.)\1*$/u', $normal) === 1) {
            return null; // a frequent placeholder ("0000", "x") or too short to be a key
        }
        if ($this->index->field($field) !== null) {
            $lookup = $this->lookupColumn();
            $ext = $this->sql->extension();
            $norm = $this->sql->normFunction($this->index->hasCjk());

            return [sprintf('%1$s(%2$s) OPERATOR(%3$s.<%%) %4$s AND %5$s = %1$s(%6$s)', $norm, $params->add($value), $ext, $lookup, $this->column($field), $params->add($value)), '0'];
        }
        $filter = $this->index->filter($field);
        $column = 's.' . FilterCompiler::column($field);
        if ($filter->type === FilterType::Int) {
            return preg_match('/^\d{1,18}$/', $normal) === 1 ? [sprintf('%s = %s', $column, $params->add((int) $normal)), '0'] : null;
        }
        if ($filter->type !== FilterType::String) {
            return null; // a key of another type is compared, never looked up
        }
        $values = array_values(array_unique([$normal, trim($value)]));

        return [sprintf('%s = ANY(CAST(%s AS text[]))', $column, $params->add(Sql::arrayLiteral($values))), '0'];
    }

    /** @return array{string, string}|null */
    private function datePass(Block $block, string|\DateTimeInterface $value, Probe $probe, ParameterBag $params): ?array
    {
        $date = $this->dates->parse($value);
        if ($date === null || $date->month === null || $date->day === null) {
            return null; // a partial date is scored, not looked up
        }
        // with a name to recheck, a year off by one is looked up too (a frequent slip); the date alone keeps the exact day
        $years = $block->with === null ? [$date->year] : [$date->year, $date->year - 1, $date->year + 1];
        $days = [[$date->month, $date->day]];
        if ($block->swapped && $date->day <= 12 && $date->day !== $date->month) {
            $days[] = [$date->day, $date->month];
        }
        $dates = [];
        foreach ($years as $year) {
            foreach ($days as [$month, $day]) {
                if (checkdate($month, $day, $year)) {
                    $dates[] = sprintf('%04d-%02d-%02d', $year, $month, $day);
                }
            }
        }
        $with = $block->with === null ? null : $probe->values[$block->with] ?? null;
        $tokens = $with === null ? [] : array_slice(array_values(array_unique(array_filter(Normalizer::tokens(Probe::text($with)), static fn(string $t): bool => mb_strlen($t) >= 2))), 0, 4);
        if ($block->with !== null && $tokens === []) {
            return null; // a date alone is not a key: the name it is paired with is missing (checked before a parameter is bound: an unused one fails the statement)
        }
        $condition = sprintf('s.%s = ANY(CAST(%s AS date[]))', FilterCompiler::column($block->key), $params->add(Sql::arrayLiteral($dates)));
        if ($block->with === null) {
            return [$condition, '0'];
        }
        [$lateral, $refs] = $this->similarities($tokens, $block->with, $params);
        $best = count($refs) === 1 ? reset($refs) : 'GREATEST(' . implode(', ', $refs) . ')';

        return [sprintf('%s AND %s >= %s', $condition, $best, Sql::float(self::WITH_SIMILARITY)), $best, $lateral];
    }

    /**
     * The word similarity of each token to the text of a field (and its alsoAgainst field), computed once per row in a LATERAL that is not
     * flattened (OFFSET 0): the recheck and the order key read the same values instead of calling word_similarity() again.
     *
     * @param list<string> $tokens
     *
     * @return array{string, array<string, string>} the LATERAL clause and, per token, the reference to its similarity
     */
    private function similarities(array $tokens, string $field, ParameterBag $params): array
    {
        $columns = $this->textColumns($field);
        $text = count($columns) === 1 ? $columns[0] : sprintf("concat_ws(' ', %s)", implode(', ', $columns));
        $select = [];
        $refs = [];
        foreach (array_values($tokens) as $i => $token) {
            $select[] = sprintf('%s.word_similarity(%s(%s), %s) AS w%d', $this->sql->extension(), $this->sql->normFunction($this->index->hasCjk()), $params->add($token), $text, $i);
            $refs[$token] = 'w.w' . $i;
        }

        return [sprintf(' CROSS JOIN LATERAL (SELECT %s OFFSET 0) w', implode(', ', $select)), $refs];
    }

    /**
     * @param non-empty-list<string> $values
     *
     * @return array{string, string, string}|null
     */
    private function textPass(string $field, array $values, ParameterBag $params): ?array
    {
        $alternatives = array_slice(array_values(array_unique(array_merge(...array_map(fn(string $v): array => $this->alternatives($field, $v), $values)), \SORT_REGULAR)), 0, self::MAX_ALTERNATIVES);
        if ($alternatives === []) {
            return null;
        }
        $ext = $this->sql->extension();
        $norm = $this->sql->normFunction($this->index->hasCjk());
        // an opted-in profile looks the tokens up in its own trigram GIN over the field (and its alsoAgainst field): the text the recheck reads
        // the first pass fetches the ids the trigram GIN finds (one scan per alternative, so every `<%` is evaluated once per heap row instead of
        // again by the planner's factored filter); the outer statement then reads those rows by key and scores them
        $own = LinkageIndexes::expression($this->index, $this->sql, $this->profile, $field, 'h.');
        $lookup = $own === null ? $this->lookupColumn('h.') : '(' . $own . ')';
        [$lateral, $refs] = $this->similarities(array_values(array_unique(array_merge(...$alternatives))), $field, $params);
        $found = [];
        $rechecks = [];
        $scores = [];
        foreach ($alternatives as $tokens) {
            $found[] = sprintf('SELECT h.id FROM %s h WHERE ', $this->sql->sidecar($this->index)) . implode(' AND ', array_map(static fn(string $t): string => sprintf('%s(%s) OPERATOR(%s.<%%) %s', $norm, $params->add($t), $ext, $lookup), $tokens));
            $rechecks[] = '(' . implode(' AND ', array_map(static fn(string $t): string => $refs[$t] . ' >= ' . Sql::float(self::TEXT_SIMILARITY), $tokens)) . ')';
            $scores[] = implode(' + ', array_map(static fn(string $t): string => $refs[$t], $tokens));
        }

        // the trigram lookup is a condition on the sidecar alone (so the GIN serves it); the recheck, on the LATERAL, implies it (the
        // lookup text holds the field's), so splitting the OR of (lookup AND recheck) into two ORs keeps the same rows
        return [
            sprintf('s.id = ANY(ARRAY(%s)) AND (%s)', implode(' UNION ', $found), implode(' OR ', $rechecks)),
            count($scores) === 1 ? $scores[0] : 'GREATEST(' . implode(', ', $scores) . ')',
            $lateral,
        ];
    }

    /** @return list<string> the columns a text pass rechecks: the field's own `z_`, and the alsoAgainst field's when the viewer may see it */
    private function textColumns(string $field): array
    {
        $also = $this->alsoAgainst($field);

        return $also === null ? [$this->column($field)] : [$this->column($field), $this->column($also)];
    }

    /** The trigram GIN's expression: the open-class one of an index with granted fuzzy fields (it holds every compared text), else `fz`. */
    private function lookupColumn(string $alias = 's.'): string
    {
        $open = OpenClass::trigram($this->index, $this->sql, $alias);

        return $open === null ? $alias . 'fz' : (str_contains($open, ' || ') ? '(' . $open . ')' : $open);
    }

    /**
     * The token sets a text pass looks up, each a list of 1-2 normalised tokens (sorted, distinct sets), at most MAX_ALTERNATIVES.
     *
     * @return list<list<string>>
     */
    private function alternatives(string $field, string $value): array
    {
        $usable = static fn(string $t): bool => mb_strlen($t) >= 2;
        $sets = [];
        switch ($this->profile->compare[$field]->type) {
            case Comparator::PERSON_NAME:
                foreach ($this->names->variants($value) as $name) {
                    $givens = $name->given !== [] ? [$name->given[0]] : array_slice($name->husband, 1, 1);
                    foreach (array_slice($name->family, 0, 2) as $family) {
                        foreach ($givens as $given) {
                            // a nickname also as its canonical name (the other way round, one name would fan out into its nicknames: the date pass covers it)
                            foreach (array_unique([$given, $this->pack->nicknames[$given] ?? $given]) as $form) {
                                $sets[] = [$family, $form];
                            }
                        }
                    }
                    if (count($name->birth) >= 2) {
                        $sets[] = [$name->birth[0], $name->birth[1]];
                    }
                }
                break;
            case Comparator::COMPANY_NAME:
                $core = $this->companies->parse($value)->core;
                $sets[] = array_slice($core, 0, 2);
                break;
            default:
                $sets[] = array_slice(Normalizer::tokens($value), 0, 2);
        }
        $unique = [];
        foreach ($sets as $set) {
            $set = array_values(array_unique(array_filter($set, $usable)));
            sort($set);
            $single = count($set) === 1 && $this->profile->compare[$field]->type !== Comparator::PERSON_NAME && mb_strlen($set[0]) >= 4;
            if (count($set) === 2 || $single) {
                $unique[implode(' ', $set)] = $set;
            }
        }

        return array_values($unique);
    }
}
