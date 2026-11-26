<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Parse;

use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Text\Normalizer;

/**
 * @internal Company name = core tokens + legal form. Dotted abbreviations ("K.f.t.") are joined first, "&" is dropped like the stop word
 * "and", multi-word legal forms ("korlátolt felelősségű társaság") are matched longest first.
 */
final class CompanyNameParser
{
    /** @var list<list<string>> legal-form phrases as token lists, longest first */
    private array $phrases = [];

    public function __construct(private readonly LocalePack $pack)
    {
        $phrases = array_keys($pack->legalForms);
        usort($phrases, static fn(string $a, string $b): int => substr_count($b, ' ') <=> substr_count($a, ' '));
        $this->phrases = array_map(static fn(string $p): array => explode(' ', $p), $phrases);
    }

    public function parse(string $raw): CompanyName
    {
        $raw = (string) preg_replace('/(?<=\b\p{L})\.(?=\p{L}\b)/u', '', $raw);
        $tokens = Normalizer::tokens(str_replace('&', ' ', $raw));
        $form = null;
        $core = [];
        for ($i = 0, $n = count($tokens); $i < $n; ++$i) {
            foreach ($this->phrases as $phrase) {
                if (array_slice($tokens, $i, count($phrase)) === $phrase) {
                    $form ??= $this->pack->legalForms[implode(' ', $phrase)];
                    $i += count($phrase) - 1;
                    continue 2;
                }
            }
            if (!in_array($tokens[$i], $this->pack->companyStop, true)) {
                $core[] = $tokens[$i];
            }
        }

        return new CompanyName($core, $form);
    }
}
