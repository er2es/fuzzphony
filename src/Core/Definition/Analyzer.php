<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Definition;

/**
 * How a field's text is split into search tokens. `none` is the engine's own rule (what every index had before the analyzer existed).
 * `cjk` (experimental) reads Japanese, Chinese and Korean text that is written without spaces: the text is folded (NFKC, hiragana to
 * katakana) and every run of CJK characters becomes overlapping two-character tokens (bigrams); no word segmentation. Needs the
 * index's text language `simple`. `cjk_zh` also folds traditional Han characters to simplified ones (Chinese); `cjk` leaves Han as it is, which
 * keeps Japanese kanji as written.
 */
enum Analyzer: string
{
    case None = 'none';
    case Cjk = 'cjk';
    /** As `cjk`, and traditional Han characters are folded to the simplified ones (a table of the common characters), for Chinese text. */
    case CjkZh = 'cjk_zh';

    public static function parse(self|string $value, string $index, string $field): self
    {
        return $value instanceof self ? $value : EnumOption::parse(self::class, strtolower($value), $index, 'analyzer', sprintf(' of field "%s"', $field));
    }
}
