<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Definition;

/**
 * How a field's text is split into search tokens. `none` is the engine's own rule (what every index had before the analyzer existed).
 * `cjk` (experimental) reads Japanese, Chinese and Korean text that is written without spaces: the text is folded (NFKC, hiragana to
 * katakana) and every run of CJK characters becomes overlapping two-character tokens (bigrams); no word segmentation. Needs the
 * index's text language `simple`.
 */
enum Analyzer: string
{
    case None = 'none';
    case Cjk = 'cjk';

    public static function parse(self|string $value, string $index, string $field): self
    {
        return $value instanceof self ? $value : EnumOption::parse(self::class, strtolower($value), $index, 'analyzer', sprintf(' of field "%s"', $field));
    }
}
