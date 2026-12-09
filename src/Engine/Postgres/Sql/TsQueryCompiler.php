<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Sql;

use Fuzzphony\Core\Definition\Analyzer;
use Fuzzphony\Core\Definition\FieldDefinition;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Query\Ast\AllOf;
use Fuzzphony\Core\Query\Ast\AnyOf;
use Fuzzphony\Core\Query\Ast\FieldScoped;
use Fuzzphony\Core\Query\Ast\Node;
use Fuzzphony\Core\Query\Ast\Not;
use Fuzzphony\Core\Query\Ast\Phrase;
use Fuzzphony\Core\Query\Ast\Term;
use Fuzzphony\Core\Text\CjkTokenizer;

/**
 * @internal Compiles the AST into to_tsquery() input. Every lexeme is reduced to letters and digits,
 * so the result is always syntactically valid and injection-free; it is still bound as a
 * parameter. PostgreSQL then applies the language configuration (stemming, accents).
 *
 *   wireless "usb receiver" -cable   ->   ('wireless' & ('usb' <-> 'receiver') & !'cable')
 *   name:mouse keyb*                 ->   ('mouse':A & 'keyb':*)
 *
 * A word scoped to a field the index has keeps that field's weight label here; the search also
 * checks it against the field's own column (FuzzyQueryCompiler::scope()). An excluded one, or an
 * excluded group with one, is left out of this tsquery entirely: "!'sony':B" would also exclude
 * every other field of weight B. Leaving it out of an AND widens the AND; an OR with such a branch
 * sets no condition at all (dropping the branch would narrow the OR):
 *
 *   wireless (mouse | -brand:logitech)   ->   'wireless'
 */
final class TsQueryCompiler
{
    /** A part left to the field check: no condition here (see the class comment). */
    private const string UNCONSTRAINED = '';

    /** @var list<string> */
    private array $warnings = [];

    /** True while a word is compiled that is searched in a field with the cjk analyzer (or in every field of an index that has one). */
    private Analyzer $cjk;

    /** True for an unscoped word in an index that has both a cjk field and a plain one: the plain fields keep their words whole, so the word is also looked up in its plain form. */
    private bool $alsoPlain = false;

    /**
     * @param bool $positiveOnly every excluded part is left out (as an excluded field-scoped one is): the candidates of a
     *                           restricted viewer's strict branch, where "!'cable'" on the whole tsv would also exclude
     *                           by the hidden fields (SearchSqlBuilder; the allowed-field recheck decides)
     * @param bool $lookupForm       the form for finding candidates on the whole `tsv` where its positions and weights cannot be relied on
     *                               (a restricted viewer's search, and an unrestricted viewer's phrase or scoped word): every phrase (and every
     *                               word that splits into several, "usb-c") is an AND of its words, not a sequence, and the weight
     *                               labels are left out. A superset, and one a hidden field cannot change: `tsv` is the fields' vectors
     *                               joined, whose positions are capped at 16 383, so after a long hidden field a phrase there does not
     *                               match and a lexeme at a clamped position keeps only the highest weight of its fields. The allowed
     *                               fields' own columns decide (FuzzyQueryCompiler::matches(), SearchSqlBuilder)
     */
    public function __construct(
        private readonly IndexDefinition $index,
        private readonly bool $positiveOnly = false,
        private readonly bool $lookupForm = false,
    ) {
        $this->cjk = $index->analyzer();
        $this->alsoPlain = self::mixed($index);
    }

    public function compile(Node $node): ?string
    {
        $this->warnings = [];
        $this->cjk = $this->index->analyzer();
        $this->alsoPlain = self::mixed($this->index);
        $tsquery = $this->node($node, '');

        return $tsquery === self::UNCONSTRAINED ? null : $tsquery;
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** True when the query has a word (included or excluded) scoped to a field the index has. */
    public function hasFieldScope(Node $node): bool
    {
        return match (true) {
            $node instanceof FieldScoped => $this->knownScope($node),
            $node instanceof AllOf, $node instanceof AnyOf => array_any($node->nodes, $this->hasFieldScope(...)),
            $node instanceof Not => $this->hasFieldScope($node->node),
            default => false,
        };
    }

    /** True when a position or a weight on `tsv` decides something: a word scoped to a known field, or a phrase. */
    public function dependsOnPositions(Node $node): bool
    {
        return $this->hasFieldScope($node) || $this->hasSequence($node);
    }

    /**
     * True when the query has a phrase, or a word that splits into several ("usb-c"), anywhere (excluded ones too): it is a
     * sequence on `tsv`, whose positions are capped (see $lookupForm).
     */
    public function hasSequence(Node $node, ?Analyzer $cjk = null): bool
    {
        $cjk ??= $this->index->analyzer();

        return match (true) {
            $node instanceof Term => count($this->tokens($node->text, $cjk)) > 1,
            $node instanceof Phrase => count($this->tokens(implode(' ', $node->words), $cjk)) > 1,
            $node instanceof FieldScoped => $this->hasSequence($node->node, ($field = $this->index->field($node->field)) !== null ? $field->analyzer : $cjk),
            $node instanceof Not => $this->hasSequence($node->node, $cjk),
            $node instanceof AllOf, $node instanceof AnyOf => array_any($node->nodes, fn(Node $n): bool => $this->hasSequence($n, $cjk)),
            default => false,
        };
    }

    /**
     * The tsquery without its excluded parts, for ranking: an excluded word is not in a document that an AND with it matches, but
     * ts_rank_cd looks every operand of the query up in every document it ranks, so a query with fifteen exclusions costs sixteen
     * times as much per row as the word it looks for. An excluded part is true wherever it does not hold, so it is left out of an
     * AND, and an OR with one is true as a whole and left out of its parent: the extents the rank is made of are the same (checked
     * on the benchmark catalogue for nested groups, phrases, labels and prefixes). Returns the query itself when it has no exclusion,
     * when nothing but exclusions is left, and when it is not in the form compile() writes: operands `'word'` with an optional `:`
     * label, groups in parentheses that join their parts with one of `&`, `|` and `<->`, and `!` before an operand or a group.
     */
    public static function withoutExclusions(string $tsquery): string
    {
        if (!str_contains($tsquery, '!')) {
            return $tsquery;
        }
        $tokens = preg_match_all("/'[^']*'(?::[*A-D]+)?|<->|[()&|!]/", $tsquery, $m) !== false ? $m[0] : [];
        if (implode('', $tokens) !== str_replace(' ', '', $tsquery)) {
            return $tsquery;
        }
        $at = 0;
        $parsed = self::rankItem($tokens, $at);

        return $at === count($tokens) && is_string($parsed) && $parsed !== '' ? $parsed : $tsquery;
    }

    /**
     * @param list<string> $tokens
     *
     * @return string|false the item without exclusions, '' when it is true whatever the document has, false when the tokens are not in the form
     */
    private static function rankItem(array $tokens, int &$at): string|false
    {
        $negated = ($tokens[$at] ?? '') === '!';
        if ($negated) {
            ++$at;
        }
        $token = $tokens[$at] ?? '';
        if ($token === '') {
            return false;
        }
        if ($token !== '(') {
            ++$at;

            return str_starts_with($token, "'") ? ($negated ? '' : $token) : false;
        }
        ++$at;
        $parts = [];
        $glue = null;
        $true = false;
        while (true) {
            $part = self::rankItem($tokens, $at);
            if ($part === false) {
                return false;
            }
            if ($part === '') {
                $true = true;
            } else {
                $parts[] = $part;
            }
            $next = $tokens[$at] ?? '';
            ++$at;
            if ($next === ')') {
                break;
            }
            if (!in_array($next, ['&', '|', '<->'], true) || ($glue !== null && $glue !== $next)) {
                return false;
            }
            $glue = $next;
        }
        if ($negated || ($true && $glue === '|') || $parts === []) {
            return '';
        }

        return count($parts) === 1 ? $parts[0] : '(' . implode(' ' . $glue . ' ', $parts) . ')';
    }

    /** How many words a tsquery in the form compile() writes looks up. */
    public static function operands(string $tsquery): int
    {
        return max(1, preg_match_all("/'[^']*'/", $tsquery));
    }

    private function knownScope(Node $node): bool
    {
        return $node instanceof FieldScoped && $this->index->field($node->field) !== null;
    }

    /**
     * @param Analyzer $cjk the text is read as an index with a cjk field reads it: folded first (a CJK run stays one word here; the
     *                      bigrams are the tsquery's business, see tokens())
     *
     * @return list<string>
     */
    public static function lexemes(string $text, Analyzer $cjk = Analyzer::None): array
    {
        $split = preg_split('/[^\p{L}\p{N}]+/u', $cjk !== Analyzer::None ? CjkTokenizer::fold($text, $cjk === Analyzer::CjkZh) : $text, -1, PREG_SPLIT_NO_EMPTY);

        return array_map(mb_strtolower(...), $split !== false ? $split : []);
    }

    /**
     * What the text becomes in the tsquery: the words, or with the cjk analyzer the bigrams of its CJK runs (CjkTokenizer).
     *
     * @return list<array{string, bool, int}> lexeme, forced prefix, distance to the next lexeme
     */
    private function tokens(string $text, Analyzer $cjk): array
    {
        return $cjk !== Analyzer::None ? CjkTokenizer::queryTokens($text, $cjk === Analyzer::CjkZh) : array_map(static fn(string $l): array => [$l, false, 1], self::lexemes($text));
    }

    private function node(Node $node, string $weights): ?string
    {
        return match (true) {
            $node instanceof Term => $this->term($node, $weights),
            $node instanceof Phrase => $this->words(implode(' ', $node->words), $weights, false),
            $node instanceof FieldScoped => $this->scoped($node),
            $node instanceof AllOf => $this->group($node->nodes, ' & ', $weights),
            $node instanceof AnyOf => $this->group($node->nodes, ' | ', $weights),
            $node instanceof Not && ($this->positiveOnly || $this->hasFieldScope($node->node)) => self::UNCONSTRAINED,
            $node instanceof Not => ($inner = $this->node($node->node, $weights)) === null ? null : '!' . $inner,
            default => null,
        };
    }

    private function term(Term $term, string $weights): ?string
    {
        return $this->words($term->text, $weights, $term->prefix);
    }

    private static function mixed(IndexDefinition $index): bool
    {
        return $index->hasCjk() && array_any($index->fields, static fn(FieldDefinition $f): bool => !$f->isCjk());
    }

    /** The words as the cjk fields store them, and (index with plain fields too, no field scope) also as the plain fields store them: an OR of the two. */
    private function words(string $text, string $weights, bool $prefix): ?string
    {
        $cjk = $this->sequence($this->tokens($text, $this->cjk), $weights, $prefix);
        if (!$this->alsoPlain || $this->cjk === Analyzer::None) {
            return $cjk;
        }
        $plain = $this->sequence($this->tokens($text, Analyzer::None), $weights, $prefix);

        return $cjk === null || $plain === null || $cjk === $plain ? ($cjk ?? $plain) : '(' . $cjk . ' | ' . $plain . ')';
    }

    private function scoped(FieldScoped $node): ?string
    {
        $field = $this->index->field($node->field);
        if ($field === null) {
            $this->warnings[] = sprintf('Unknown field "%s"; searched in all fields instead.', $node->field);

            return $this->node($node->node, '');
        }

        $outer = $this->cjk;
        $outerPlain = $this->alsoPlain;
        $this->cjk = $field->analyzer;
        $this->alsoPlain = false;
        try {
            return $this->node($node->node, $field->weight->value);
        } finally {
            $this->cjk = $outer;
            $this->alsoPlain = $outerPlain;
        }
    }

    /** @param list<array{string, bool, int}> $tokens */
    private function sequence(array $tokens, string $weights, bool $prefix): ?string
    {
        if ($tokens === []) {
            return null;
        }
        $last = count($tokens) - 1;
        $out = '';
        foreach ($tokens as $i => [$lexeme, $forcedPrefix, $gap]) {
            $label = (($prefix && $i === $last) || $forcedPrefix ? '*' : '') . ($this->lookupForm ? '' : $weights);
            $out .= "'" . $lexeme . "'" . ($label !== '' ? ':' . $label : '');
            if ($i !== $last) {
                $out .= $this->lookupForm ? ' & ' : ($gap === 1 ? ' <-> ' : ' <' . $gap . '> ');
            }
        }

        return $last === 0 ? $out : '(' . $out . ')';
    }

    /** @param list<Node> $nodes */
    private function group(array $nodes, string $glue, string $weights): ?string
    {
        $compiled = array_map(fn(Node $n): ?string => $this->node($n, $weights), $nodes);
        $unconstrained = in_array(self::UNCONSTRAINED, $compiled, true);
        if ($unconstrained && $glue === ' | ') {
            return self::UNCONSTRAINED;
        }
        $parts = array_values(array_filter($compiled, static fn(?string $p): bool => $p !== null && $p !== self::UNCONSTRAINED));

        return match (count($parts)) {
            0 => $unconstrained ? self::UNCONSTRAINED : null,
            1 => $parts[0],
            default => '(' . implode($glue, $parts) . ')',
        };
    }
}
