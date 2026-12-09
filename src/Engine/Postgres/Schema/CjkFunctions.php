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
    private const string TOKENS = 'SELECT coalesce(string_agg(CASE WHEN m.g[1] IS NOT NULL THEN \' \' || (SELECT string_agg(substr(m.g[1], i, CASE WHEN i < length(m.g[1]) THEN 2 ELSE 1 END), \' \' ORDER BY i) FROM generate_series(1, length(m.g[1])) AS i) || \' \' ELSE m.g[2] END, \'\' ORDER BY m.n), \'\') FROM regexp_matches(regexp_replace(@FOLD@($1), @JOIN@, \'\\1\', \'g\'), @RUNS@, \'g\') WITH ORDINALITY AS m(g, n)';

    private const string NORM = 'SELECT btrim(regexp_replace(lower(@UNACCENT@::regdictionary, @FOLD@($1))), \'[^[:alnum:]]+\', \' \', \'g\'))';

    /** @return list<Statement> */
    public static function statements(Names $names): array
    {
        [$hiragana, $katakana] = CjkTokenizer::kanaPair();
        $han = CjkTokenizer::hanKanaClass();
        $run = CjkTokenizer::runClass();
        $schema = Sql::ident($names->extensionSchema);
        $fold = $names->cjkFoldFunction();

        return [
            self::create($fold, strtr(self::FOLD, ['@HIRAGANA@' => Sql::string($hiragana), '@KATAKANA@' => Sql::string($katakana)]), 'CJK fold: NFKC (full-width and half-width forms), hiragana to katakana'),
            self::create($names->cjkTokensFunction(), strtr(self::TOKENS, [
                '@FOLD@' => $fold,
                '@JOIN@' => Sql::string('([' . $han . '])[ \t\n\r\f\v]+(?=[' . $han . '])'),
                '@RUNS@' => Sql::string('([' . $run . ']+)|([^' . $run . ']+)'),
            ]), 'CJK tokens: every run of CJK characters as overlapping two-character tokens, the last character on its own (cjk analyzer)'),
            self::create($names->normFunction(true), strtr(self::NORM, ['@UNACCENT@' => $schema . '.unaccent(' . Sql::string($schema . '.unaccent'), '@FOLD@' => $fold]), 'Normaliser of an index with a cjk field: the CJK fold, lowercase, no accents, alphanumerics only'),
        ];
    }

    private static function create(string $name, string $body, string $comment): Statement
    {
        return new Statement(strtr('CREATE OR REPLACE FUNCTION @NAME@(text) RETURNS text @HEAD@ @TAG@ @BODY@ @TAG@', ['@NAME@' => $name, '@HEAD@' => self::HEAD, '@TAG@' => self::TAG, '@BODY@' => $body]), $comment);
    }
}
