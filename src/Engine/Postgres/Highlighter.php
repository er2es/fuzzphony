<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\Analyzer;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\Types;
use Fuzzphony\Engine\Postgres\Sql\DocumentSql;
use Fuzzphony\Engine\Postgres\Sql\FuzzyQueryCompiler;
use Fuzzphony\Engine\Postgres\Sql\ParameterBag;
use Fuzzphony\Engine\Postgres\Sql\Sql;

/**
 * @internal ts_headline() does not escape the source text. We let PostgreSQL mark matches with
 * private-use characters, HTML-escape the whole snippet in PHP, then turn the markers into <mark>.
 * Stored XSS through highlighted snippets is therefore impossible.
 */
final readonly class Highlighter
{
    public const string START = "\u{E000}";
    public const string STOP = "\u{E001}";
    /** A text longer than this is looked at up to here for typo matches (ts_headline reads all of it). */
    private const int MAX_CHARS = 10_000;
    /** The most distinct words (or runs of words) one page asks PostgreSQL to compare. */
    private const int MAX_WORDS = 4_000;
    /** The typo marks are made for the first hits of the page only (a page can hold a thousand): the others keep ts_headline's snippet. */
    private const int MAX_HITS = 200;
    /** The runs of words (see TypoMarker::cost()) the typo marks of one page may go through; a hit that would pass it keeps ts_headline's snippet. */
    private const int MAX_RUNS = 100_000;
    /** A text of at most this many characters (about MaxWords words) is highlighted whole, a longer one as fragments. */
    private const int WHOLE_TEXT_CHARS = 200;
    private const string TYPO = 'fz_typo';
    private const string TEXT = 'x_';

    public function __construct(
        private Connection $connection,
        private Names $names = new Names(),
    ) {}

    /**
     * @param list<string>     $fields
     * @param list<int|string> $ids
     * @param TypoPlan|null    $typo   the typo-tolerant words and the page's ids the strict branch did not find: their fields get
     *                                 the typo marks (see typoMarks()); null: ts_headline's output as it is
     * @param array<string, array<string, int>> $bestValues id => field => position of the value a `many: { rank: best }` field
     *                                                       ranked the hit by (SearchSqlBuilder): that value is the one shown
     *
     * @return array<string, array<string, string>> id => field => html
     */
    public function highlight(IndexDefinition $index, array $fields, string $tsquery, array $ids, ?TypoPlan $typo = null, array $bestValues = []): array
    {
        if ($fields === [] || $ids === []) {
            return [];
        }
        self::assertHighlightable($index, $fields);

        $params = new ParameterBag();
        $config = $this->names->regconfig($index->text);
        $options = sprintf('StartSel="%s", StopSel="%s", MaxWords=30, MinWords=12, FragmentDelimiter=" … "', self::START, self::STOP);

        $columns = ['d.fz_id::text AS id'];
        foreach ($fields as $name) {
            // A short text is shown whole (no fragments: ts_headline's fragment mode would cut "Ergonomic mouse 1001" to "Ergonomic mouse"),
            // a long one as up to two fragments; a typo-found hit is built the same way (TypoMarker). Native prepared statements cannot reuse
            // a placeholder, so each use binds its own copy.
            $text = fn(): string => sprintf("translate(coalesce(d.%s::text, ''), %s, '')", Sql::ident('fld_' . $name), $params->add(self::START . self::STOP));
            if ($index->field($name)?->code === true) {
                // a code is indexed with its separators as spaces (see PostgresSchemaGenerator::codeText()), so a short one is read that way, one space
                // per separator character: the text keeps its length, and spaced() puts the original characters back (a long one stays as it is)
                $plain = $text;
                $text = fn(): string => sprintf(
                    "CASE WHEN char_length(coalesce(d.%s::text, '')) <= %d THEN regexp_replace(%s, '[^[:alnum:][:space:]]', ' ', 'g') ELSE %s END",
                    Sql::ident('fld_' . $name),
                    self::WHOLE_TEXT_CHARS,
                    $plain(),
                    $plain(),
                );
                $columns[] = sprintf(
                    "CASE WHEN char_length(coalesce(d.%1\$s::text, '')) <= %2\$d THEN translate(coalesce(d.%1\$s::text, ''), %3\$s, '') END AS %4\$s",
                    Sql::ident('fld_' . $name),
                    self::WHOLE_TEXT_CHARS,
                    $params->add(self::START . self::STOP),
                    Sql::ident('c_' . $name),
                );
            }
            if ($index->field($name)?->isCjk() === true) {
                // ts_headline reads an unspaced run as one word: the marks of a cjk field are made in PHP (CjkMarker) from the text
                $columns[] = sprintf("left(translate(coalesce(d.%s::text, ''), %s, ''), %d) AS %s", Sql::ident('fld_' . $name), $params->add(self::START . self::STOP), self::MAX_CHARS, Sql::ident('cj_' . $name));
                $columns[] = sprintf("''::text AS %s", Sql::ident('h_' . $name));

                continue;
            }
            $headline = fn(int $fragments): string => sprintf(
                'ts_headline(%s, %s, to_tsquery(%s, %s), %s)',
                $config,
                $text(),
                $config,
                $params->add($tsquery),
                $params->add($options . ', MaxFragments=' . $fragments),
            );
            $columns[] = sprintf(
                "CASE WHEN char_length(coalesce(d.%s::text, '')) <= %d THEN %s ELSE %s END AS %s",
                Sql::ident('fld_' . $name),
                self::WHOLE_TEXT_CHARS,
                $headline(0),
                $headline(2),
                Sql::ident('h_' . $name),
            );
        }
        // the typo marks apply to the typo-tolerant fields the typed words can be in; none: the statement is the strict one
        $typoFields = $typo === null ? [] : array_values(array_filter($fields, static fn(string $name): bool => self::typoField($index, $name, $typo)));
        if ($typo !== null && $typoFields !== [] && $typo->ids !== []) {
            array_push($columns, ...$this->typoColumns($index, $typo, $typoFields, array_slice($typo->ids, 0, self::MAX_HITS), $tsquery, $params));
        } else {
            $typo = null;
        }
        // a multi-source index looks each kind's ids up in its own source (not in the whole union)
        // a many field shows the value that matches best (the first of the best rank), not all its values; a document found by a typo
        // only (no value matches the strict query) keeps the joined values, which the typo marks work on
        $best = [];
        foreach ($fields as $name) {
            $many = $index->field($name)?->many;
            if ($many === null) {
                continue;
            }
            $whole = fn(string $id): string => sprintf(
                'coalesce((SELECT mv.v FROM %1$s AS mv WHERE mv.doc = %2$s AND mv.field = %3$s AND mv.t @@ to_tsquery(%4$s, %5$s) ORDER BY ts_rank_cd(mv.t, to_tsquery(%4$s, %6$s)) DESC, mv.ord LIMIT 1), %7$s)',
                $this->names->values($index),
                $id,
                $params->add($name),
                $config,
                $params->add($tsquery),
                $params->add($tsquery),
                DocumentSql::manyText($index, $many),
            );
            $ords = array_filter(array_map(static fn(array $fields): ?int => $fields[$name] ?? null, $bestValues), static fn(?int $ord): bool => $ord !== null);
            // rank: best: the value the hit was ranked by (its best single value), else the rule above
            $best[$name] = $ords === [] ? $whole : fn(string $id): string => sprintf(
                'coalesce((SELECT mv.v FROM %1$s AS mv WHERE mv.doc = %2$s AND mv.field = %3$s AND mv.ord = (CAST(%4$s AS jsonb) ->> (%2$s)::text)::integer), %5$s)',
                $this->names->values($index),
                $id,
                $params->add($name),
                $params->add((string) json_encode($ords, JSON_FORCE_OBJECT)),
                $whole($id),
            );
        }
        $document = DocumentSql::select($index, $index->isMultiSource() || $index->hasCompositeKey() ? sprintf('CAST(%s AS text[])', $params->add(Sql::arrayLiteral($ids))) : null, $best);
        $sql = sprintf(
            'SELECT %s FROM (%s) AS d WHERE d.fz_id = ANY(CAST(%s AS %s[]))',
            implode(', ', $columns),
            $document,
            $params->add(Sql::arrayLiteral($ids)),
            Types::id($index->idType),
        );

        $rows = $this->connection->fetchAll($sql, $params->all());
        $marked = [];
        foreach ($rows as $row) {
            foreach ($fields as $name) {
                if ($index->field($name)?->isCjk() === true) {
                    $text = Coerce::str($row['cj_' . $name] ?? '');
                    $marked[Coerce::str($row['id'])][$name] = CjkMarker::mark($text, CjkMarker::lexemes($tsquery), mb_strlen($text) <= self::WHOLE_TEXT_CHARS, $index->field($name)->analyzer === Analyzer::CjkZh);

                    continue;
                }
                $marked[Coerce::str($row['id'])][$name] = isset($row['c_' . $name]) ? self::spaced(Coerce::str($row['h_' . $name]), Coerce::str($row['c_' . $name])) : Coerce::str($row['h_' . $name]);
            }
        }
        if ($typo !== null) {
            $marked = $this->typoMarks($index, $typo, $typoFields, $rows, $marked);
        }

        return array_map(static fn(array $field): array => array_map(self::toHtml(...), $field), $marked);
    }

    /**
     * The typo marks of the hits the strict branch did not find. ts_headline marks the words of the strict tsquery, so a
     * document found only through a typo has no mark for the word that was typed wrongly: its snippet is the start of the
     * text, or has only the words that matched exactly. For such a hit (its id is in the plan and the strict tsquery does
     * not match its document: asked in the statement, so a ranking that gives a strict hit no text rank cannot make one of
     * those) and for a field the typed words can be in:
     *
     *  - ts_headline marked something: the snippet stays and the typo matches inside it are marked as well;
     *  - ts_headline marked nothing: the snippet is built around the typo matches (TypoMarker::snippet()), when there are any.
     *
     * Which words match is PostgreSQL's answer to the search's own rule (typoMatches()); this does the text work. A hit
     * that matched strictly is never touched.
     *
     * @param list<string>                         $fields
     * @param list<array<string, mixed>>           $rows
     * @param array<string, array<string, string>> $marked
     *
     * @return array<string, array<string, string>>
     */
    private function typoMarks(IndexDefinition $index, TypoPlan $typo, array $fields, array $rows, array $marked): array
    {
        $marker = new TypoMarker($typo->terms);
        // [id, field, ts_headline's snippet, the text when that snippet has no mark]
        $work = [];
        $words = [];
        $budget = self::MAX_RUNS;
        foreach ($rows as $row) {
            if (!in_array($row[self::TYPO] ?? null, [true, 't', '1', 1], true)) {
                continue;
            }
            $id = Coerce::str($row['id']);
            foreach ($fields as $name) {
                $snippet = $marked[$id][$name];
                $text = str_contains($snippet, self::START) ? null : self::scanned(Coerce::str($row[self::TEXT . $name] ?? ''));
                $cost = $marker->cost($text ?? $snippet, $name);
                // nothing to compare, or the page's budget of work (or of distinct words) is spent: ts_headline's snippet stays
                if ($cost === 0 || $cost > $budget || count($words) >= self::MAX_WORDS) {
                    continue;
                }
                $budget -= $cost;
                foreach ($marker->candidates($text ?? $snippet, $name) as $word) {
                    $words[$word] = true;
                }
                $work[] = [$id, $name, $snippet, $text];
            }
        }
        if ($words === []) {
            return $marked;
        }
        $similarities = $this->typoMatches($index, $typo, array_map(strval(...), array_slice(array_keys($words), 0, self::MAX_WORDS)));
        foreach ($work as [$id, $name, $snippet, $text]) {
            $marked[$id][$name] = $text === null
                ? $marker->extend($snippet, $name, $similarities)
                : ($marker->snippet($text, $name, $similarities) ?? $snippet);
        }

        return $marked;
    }

    /**
     * The words (or runs of words) that reach the similarity their term needs, in one statement: the search's own rule,
     * word_similarity() of the normalised typed words in the normalised candidate, against the similarity the typed word's
     * length needs (or the search's typo.similarity). The normaliser is the search's.
     *
     * @param list<string> $words
     *
     * @return array<string, array<int, float>> candidate => term index => similarity
     */
    private function typoMatches(IndexDefinition $index, TypoPlan $typo, array $words): array
    {
        $params = new ParameterBag();
        $norm = $this->names->normFunction($index->hasCjk());
        $similarity = sprintf('%s.word_similarity', $this->names->extension());
        $selects = [];
        foreach ($typo->terms as $i => $term) {
            $selects[] = sprintf(
                'SELECT w.t AS word, %d AS term, x.s AS sim FROM w CROSS JOIN (SELECT %s(%s) AS nn) AS q CROSS JOIN LATERAL (SELECT %s(q.nn, w.n) AS s) AS x WHERE x.s >= %s',
                $i,
                $norm,
                $params->add($term->needle),
                $similarity,
                $typo->similarity === null ? FuzzyQueryCompiler::similaritySql('q.nn', $term->prefix) : Sql::float($typo->similarity),
            );
        }
        $sql = sprintf(
            "WITH w AS (SELECT u.t, %s(u.t) AS n FROM unnest(CAST(%s AS text[])) AS u(t))\n%s",
            $norm,
            $params->add(Sql::arrayLiteral($words)),
            implode("\nUNION ALL\n", $selects),
        );

        $out = [];
        foreach ($this->connection->fetchAll($sql, $params->all()) as $row) {
            $out[Coerce::str($row['word'])][Coerce::int($row['term'])] = Coerce::float($row['sim']);
        }

        return $out;
    }

    /**
     * The extra columns of the typo marks: whether the hit is one the strict tsquery does not match (TYPO), and the text
     * of every field the marks apply to, for the hits of the plan only (to MAX_CHARS characters: a bound on the work).
     *
     * @param list<string>     $fields
     * @param list<int|string> $ids
     *
     * @return list<string>
     */
    private function typoColumns(IndexDefinition $index, TypoPlan $typo, array $fields, array $ids, string $tsquery, ParameterBag $params): array
    {
        $type = Types::id($index->idType);
        $columns = [sprintf(
            'd.fz_id = ANY(CAST(%s AS %s[])) AND NOT EXISTS (SELECT 1 FROM %s AS s WHERE s.id = d.fz_id AND %s @@ to_tsquery(%s, %s)) AS %s',
            $params->add(Sql::arrayLiteral($ids)),
            $type,
            $this->names->sidecar($index),
            $this->names->visibleVector($index, $typo->allowedFields),
            $this->names->regconfig($index->text),
            $params->add($tsquery),
            Sql::ident(self::TYPO),
        )];
        foreach ($fields as $name) {
            $columns[] = sprintf(
                "CASE WHEN d.fz_id = ANY(CAST(%s AS %s[])) THEN left(coalesce(d.%s::text, ''), %d) END AS %s",
                $params->add(Sql::arrayLiteral($ids)),
                $type,
                Sql::ident('fld_' . $name),
                self::MAX_CHARS,
                Sql::ident(self::TEXT . $name),
            );
        }

        return $columns;
    }

    /** Whether the typed words can be marked in this field: it is typo-tolerant, and no word is scoped to another field only. */
    private static function typoField(IndexDefinition $index, string $name, TypoPlan $typo): bool
    {
        return $index->field($name)?->fuzzy === true
            && !$index->field($name)->isCjk()
            && array_any($typo->terms, static fn(TypoTerm $term): bool => $term->field === null || $term->field === $name);
    }

    /** The text the typo marks look at: when it was cut at the limit, without the word the cut may have split. */
    private static function scanned(string $text): string
    {
        return mb_strlen($text) >= self::MAX_CHARS ? (string) preg_replace('/[\p{L}\p{N}\p{M}]+$/u', '', $text) : $text;
    }

    /**
     * Every name must be a highlightable field of the index; the engine asks it of every requested name up front, so
     * the same request fails or passes for every viewer (a restricted one included) and whatever the result.
     *
     * @param list<string> $fields
     */
    public static function assertHighlightable(IndexDefinition $index, array $fields): void
    {
        foreach ($fields as $name) {
            $field = $index->field($name);
            if ($field === null || !$field->highlight) {
                throw new InvalidQuery(sprintf('Cannot highlight "%s": it is not a highlightable field of index "%s".', $name, $index->name));
            }
        }
    }

    /**
     * A code field's snippet made from its text with every separator turned into a space (same length): the characters of the
     * original go back in, and a mark that a separator alone divided ("INV" "-" "001") is one mark over the whole code. A text that
     * is not the same length (ts_headline cut or changed it) is returned as it is.
     */
    private static function spaced(string $snippet, string $original): string
    {
        $from = preg_split('//u', $original, -1, PREG_SPLIT_NO_EMPTY);
        $from = $from === false ? [] : $from;
        $chars = preg_split('//u', $snippet, -1, PREG_SPLIT_NO_EMPTY);
        $out = '';
        $at = 0;
        foreach ($chars === false ? [] : $chars as $char) {
            if ($char === self::START || $char === self::STOP) {
                $out .= $char;
            } elseif (isset($from[$at])) {
                $out .= $from[$at++];
            } else {
                return $snippet;
            }
        }

        return $at === count($from) ? (string) preg_replace('/' . self::STOP . '([^\p{L}\p{N}\s' . self::START . self::STOP . ']+)' . self::START . '/u', '$1', $out) : $snippet;
    }

    public static function toHtml(string $marked): string
    {
        return str_replace(
            [self::START, self::STOP],
            ['<mark>', '</mark>'],
            htmlspecialchars($marked, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        );
    }
}
