<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Schema;

use Fuzzphony\Core\Definition\DefinitionValidator;
use Fuzzphony\Core\Schema\Statement;
use Fuzzphony\Core\Text\CjkTokenizer;
use Fuzzphony\Engine\Postgres\Sql\Sql;

/**
 * @internal The SQL functions of the `cjk` analyzer, created only when an index has a cjk field. PHP twin: CjkTokenizer (the differential
 * test keeps them equal). The text of a function is a template with @NAME@ placeholders, filled with typed pieces only.
 */
final class CjkFunctions
{
    private const string TAG = DefinitionValidator::DOLLAR_QUOTE_TAG;

    private const string HEAD = 'LANGUAGE sql IMMUTABLE PARALLEL SAFE STRICT SET search_path = pg_catalog, pg_temp AS';

    private const string FOLD = 'SELECT translate(normalize($1, NFKC), @HIRAGANA@, @KATAKANA@)';

    /** Every run of CJK characters (m.g[1]) becomes its bigrams and its last character; the rest (m.g[2]) is left to the parser. */
    private const string TOKENS = 'SELECT coalesce(string_agg(CASE WHEN m.g[1] IS NOT NULL THEN \' \' || (SELECT string_agg(b.t, \' \' ORDER BY b.n) FROM (SELECT s.n, s.c || coalesce(lead(s.c) OVER (ORDER BY s.n), \'\') AS t FROM regexp_split_to_table(m.g[1], \'\') WITH ORDINALITY AS s(c, n)) AS b) || \' \' ELSE m.g[2] END, \'\' ORDER BY m.n), \'\') FROM regexp_matches(regexp_replace(@FOLD@($1), @JOIN@, \'\\1\', \'g\'), @RUNS@, \'g\') WITH ORDINALITY AS m(g, n)';

    /** A Hangul syllable as its conjoining jamo (CjkTokenizer::decomposeHangul()): typo tolerance compares jamo, not whole syllables. */
    private const string JAMO = 'SELECT coalesce(string_agg(CASE WHEN ascii(c) BETWEEN 44032 AND 55203 THEN chr(4352 + (ascii(c) - 44032) / 588) || chr(4449 + ((ascii(c) - 44032) % 588) / 28) || CASE WHEN (ascii(c) - 44032) % 28 > 0 THEN chr(4519 + (ascii(c) - 44032) % 28) ELSE \'\' END ELSE c END, \'\' ORDER BY n), \'\') FROM regexp_split_to_table($1, \'\') WITH ORDINALITY AS s(c, n)';

    private const string NORM = 'SELECT btrim(regexp_replace(lower(@UNACCENT@::regdictionary, @JAMO@(@FOLD@($1)))), \'[^[:alnum:]]+\', \' \', \'g\'))';

    /**
     * @param bool $zh also the fold and the tokens of `cjk_zh` (traditional Han characters folded to simplified ones)
     *
     * @return list<Statement>
     */
    public static function statements(Names $names, bool $zh = false): array
    {
        $schema = Sql::ident($names->extensionSchema);
        $statements = [...self::variant($names, false), self::create($names->cjkJamoFunction(), self::JAMO, 'CJK jamo: Hangul syllables as conjoining jamo, for the typo-tolerant comparison')];
        $statements[] = self::create($names->normFunction(true), strtr(self::NORM, ['@UNACCENT@' => $schema . '.unaccent(' . Sql::string($schema . '.unaccent'), '@FOLD@' => $names->cjkFoldFunction(), '@JAMO@' => $names->cjkJamoFunction()]), 'Normaliser of an index with a cjk field: the CJK fold, Hangul as jamo, lowercase, no accents, alphanumerics only');

        return $zh ? [...$statements, ...self::variant($names, true)] : $statements;
    }

    /** @return list<Statement> the fold and the tokens of the cjk analyzer, or (with $zh) of cjk_zh */
    private static function variant(Names $names, bool $zh): array
    {
        [$from, $to] = CjkTokenizer::translatePair($zh);
        $han = CjkTokenizer::hanKanaClass();
        $run = CjkTokenizer::runClass();
        $fold = $names->cjkFoldFunction($zh);

        return [
            self::create($fold, strtr(self::FOLD, ['@HIRAGANA@' => Sql::string($from), '@KATAKANA@' => Sql::string($to)]), 'CJK fold: NFKC (full-width and half-width forms), hiragana to katakana' . ($zh ? ', traditional to simplified Han' : '')),
            self::create($names->cjkTokensFunction($zh), strtr(self::TOKENS, [
                '@FOLD@' => $fold,
                '@JOIN@' => Sql::string('([' . $han . '])[ \t\n\r\f\v]+(?=[' . $han . '])'),
                '@RUNS@' => Sql::string('([' . $run . ']+)|([^' . $run . ']+)'),
            ]), 'CJK tokens: every run of CJK characters as overlapping two-character tokens, the last character on its own (cjk analyzer)'),
        ];
    }

    private static function create(string $name, string $body, string $comment): Statement
    {
        return new Statement(strtr('CREATE OR REPLACE FUNCTION @NAME@(text) RETURNS text @HEAD@ @TAG@ @BODY@ @TAG@', ['@NAME@' => $name, '@HEAD@' => self::HEAD, '@TAG@' => self::TAG, '@BODY@' => $body]), $comment);
    }
}
