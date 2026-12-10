<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Query;

use Fuzzphony\Core\Query\Ast\AllOf;
use Fuzzphony\Core\Query\Ast\AnyOf;
use Fuzzphony\Core\Query\Ast\FieldScoped;
use Fuzzphony\Core\Query\Ast\Node;
use Fuzzphony\Core\Query\Ast\Not;
use Fuzzphony\Core\Query\Ast\Phrase;
use Fuzzphony\Core\Query\Ast\Term;

/**
 * @internal Empty-result relaxation, the engine-agnostic part: when a multi-word query finds nothing, an
 * engine may drop the words that match nothing on their own (RescueThresholds::$dropUnmatched) and
 * search once more. A removed word behaves like a dropped stop word: it disappears from its
 * AND / OR group; negations are left alone.
 */
final class Relaxation
{
    /** Longest word shown in a warning, in characters; a longer one is cut and gets an ellipsis. */
    private const int LABEL_LENGTH = 40;

    /**
     * The words a query looks for (not the negated ones), in order. A word with the alternatives its
     * synonyms added is one unit (the expansion): it matches when the word or any alternative does.
     *
     * @return list<Term|Phrase|FieldScoped|AnyOf>
     */
    public static function positiveLeaves(Node $node): array
    {
        return match (true) {
            $node instanceof Term, $node instanceof Phrase, $node instanceof FieldScoped => [$node],
            $node instanceof AnyOf && $node->expansion => [$node],
            $node instanceof AllOf, $node instanceof AnyOf => array_merge(...array_map(self::positiveLeaves(...), $node->nodes)),
            default => [],
        };
    }

    /**
     * The query without the given leaves (compared by instance); null when nothing is left, or
     * when removing them would leave an AND / OR group with only negations: "everything except
     * ..." is not a relaxation, and the search refuses such queries too.
     *
     * @param list<Node> $remove
     */
    public static function without(Node $node, array $remove): ?Node
    {
        $reduced = self::reduce($node, $remove);

        return $reduced === false ? null : $reduced;
    }

    /**
     * @param list<Node> $remove
     *
     * @return Node|null|false null: removed, nothing left of it; false: it would be left with negations only
     */
    private static function reduce(Node $node, array $remove): Node|null|false
    {
        if (in_array($node, $remove, true)) {
            return null;
        }
        if (!$node instanceof AllOf && !$node instanceof AnyOf) {
            return $node;
        }
        $kept = [];
        foreach ($node->nodes as $child) {
            $child = self::reduce($child, $remove);
            if ($child === false) {
                return false;
            }
            if ($child !== null) {
                $kept[] = $child;
            }
        }
        if ($kept !== [] && array_all($kept, static fn(Node $n): bool => $n instanceof Not)) {
            return false;
        }

        return match (count($kept)) {
            0 => null,
            1 => $kept[0],
            default => $node instanceof AllOf ? new AllOf($kept) : new AnyOf($kept, $node->expansion),
        };
    }

    /**
     * The message for SearchResult::$warnings. Plain text, not HTML: it names the user's own
     * words (as typed, minus invisible format characters, cut to LABEL_LENGTH characters, once
     * each), so a caller that renders it as HTML must escape it.
     *
     * @param list<Term|Phrase|FieldScoped|AnyOf> $ignored
     */
    public static function warning(array $ignored): string
    {
        $labels = array_unique(array_map(self::label(...), $ignored));

        return sprintf(
            'No results for all words; ignored words that match nothing: %s.',
            implode(', ', array_map(static fn(string $label): string => '"' . $label . '"', $labels)),
        );
    }

    /** The words of a leaf as typed: alu*, usb receiver, name:foo. */
    private static function label(Term|Phrase|FieldScoped|AnyOf $leaf): string
    {
        $label = self::typed($leaf);
        // format characters (bidi overrides, zero-width spaces, BOM) change how text is displayed, not what it says
        $label = preg_replace('/\p{Cf}/u', '', mb_scrub($label)) ?? '';

        return mb_strlen($label) > self::LABEL_LENGTH ? mb_substr($label, 0, self::LABEL_LENGTH) . '…' : $label;
    }

    private static function typedWord(AnyOf $expansion): Term|Phrase|FieldScoped
    {
        $first = $expansion->nodes[0];
        assert($first instanceof Term || $first instanceof Phrase || $first instanceof FieldScoped, 'an expansion starts with the word the user typed');

        return $first;
    }

    private static function typed(Term|Phrase|FieldScoped|AnyOf $leaf): string
    {
        return match (true) {
            $leaf instanceof Term => (string) $leaf,
            $leaf instanceof Phrase => implode(' ', $leaf->words),
            $leaf instanceof AnyOf => self::typed(self::typedWord($leaf)), // the word the user typed comes first
            default => $leaf->field . ':' . self::typed($leaf->node),
        };
    }
}
