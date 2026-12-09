<?php

declare(strict_types=1);

namespace App\Service;

use Fuzzphony\Core\Definition\IndexDefinition;

/**
 * The third sample of the Config wizard page: the Japanese index of the Languages page (config/packages/fuzzphony.yaml, `lang_ja`) with the
 * experimental `analyzer: cjk` on its text fields. Built with the library's public builder, so it is validated like any definition; the
 * wizard shows it as YAML, builder and attributes.
 */
final class CjkSampleConfig
{
    public const string NAME = 'lang_ja';

    public const string QUERY = "SELECT id, name, description, category FROM lang_product WHERE lang = 'ja'";

    /** The reading guide next to the export: part => [role, why]. */
    public const array NOTES = [
        'source' => ['lang_product, Japanese rows', 'The same small product table as the other languages of the Languages page, one query per language.'],
        'name' => ['weight A, typo tolerant, analyzer: cjk', 'The title is cut into two-character tokens after the fold, so a word inside an unspaced run (ドリル inside コードレスドリル) is found, and a typo is forgiven.'],
        'category, description' => ['analyzer: cjk', 'Every text field that holds Japanese, Chinese or Korean text needs the analyzer; a field without it keeps the normal parser.'],
        'language' => ['simple', 'Required with a cjk field: the bigram tokens must not be stemmed or dropped as stop words.'],
        'ext-intl' => ['optional, PHP side', 'With the extension the words of a search are folded exactly as the stored text (Unicode NFKC); without it a width-form approximation is used. fuzzphony:doctor and the Doctor page report whether it is loaded.'],
        'schema' => ['three SQL functions', 'The first fuzzphony:schema --apply creates fuzzphony_cjk_fold, fuzzphony_cjk_tokens and fuzzphony_norm_cjk. Adding the analyzer to a field changes the definition: reindex.'],
    ];

    public function definition(): IndexDefinition
    {
        return IndexDefinition::builder(self::NAME)
            ->fromQuery(self::QUERY)
            ->field('name', 'A', fuzzy: true, analyzer: 'cjk')
            ->field('category', 'C', analyzer: 'cjk')
            ->field('description', 'D', analyzer: 'cjk')
            ->watch('lang_product', 'SELECT :id')
            ->language('simple')
            ->build();
    }
}
